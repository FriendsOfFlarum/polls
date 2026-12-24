<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Commands;

use Flarum\Foundation\ValidationException;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use FoF\Polls\Events\PollVotesChanged;
use FoF\Polls\Events\PollWasVoted;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use FoF\Polls\PollRepository;
use FoF\Polls\PollVote;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Validation\Factory;

class MultipleVotesPollHandler
{
    public function __construct(private PollRepository $polls, private Dispatcher $events, private Factory $validation, private DatabaseManager $db)
    {
    }

    /**
     * @throws PermissionDeniedException
     * @throws ValidationException
     */
    public function handle(MultipleVotesPoll $command): Poll
    {
        $actor = $command->actor;

        [$poll, $votes, $votedOptionIds, $unvotedOptionIds] = $this->db->transaction(function () use ($command, $actor) {
            $this->lock($command->pollId);

            $poll = $this->polls->findOrFail($command->pollId, $actor);

            $actor->assertCan('vote', $poll);

            return [$poll, ...$this->castVotes($poll, $actor, Arr::get($command->data, 'optionIds'))];
        });

        // Legacy event for backward compatibility with single-vote polls. Can be removed in breaking release.
        $firstVote = $votes->first();

        if (!$poll->allow_multiple_votes && $firstVote instanceof PollVote) {
            $this->events->dispatch(new PollWasVoted($actor, $poll, $firstVote, $unvotedOptionIds->isNotEmpty() && $votedOptionIds->isNotEmpty()));
        }

        $this->events->dispatch(new PollVotesChanged($actor, $poll, $unvotedOptionIds, $votedOptionIds));

        return $poll;
    }

    /**
     * Makes votes in the same poll wait for each other, so the vote limit and
     * the counts hold. It has to be the transaction's first query, and read
     * nothing else: MySQL and MariaDB would show the rest of the transaction
     * the votes as they were before the wait.
     */
    protected function lock(int $pollId): void
    {
        $query = $this->polls->query()->whereKey($pollId)->toBase();

        // SQLite has no row locks, and fails a transaction that reads before
        // another one writes. Starting with a write makes it wait instead.
        if ($this->db->connection()->getDriverName() === 'sqlite') {
            $query->update(['vote_count' => $this->db->raw('vote_count')]);
        } else {
            $query->lockForUpdate()->value('id');
        }
    }

    /**
     * @return array{Collection<int, PollVote>, SupportCollection<int, int>, SupportCollection<int, int>} The actor's votes, and the IDs of the options voted for and withdrawn from.
     */
    protected function castVotes(Poll $poll, User $actor, mixed $optionIds): array
    {
        $options = $poll->options;
        $myVotes = $poll->myVotes($actor)->get();

        $maxVotes = $poll->allow_multiple_votes ? $poll->max_votes : 1;

        if ($maxVotes == 0) {
            $maxVotes = $options->count();
        }

        $optionIds = $this->validateInput($optionIds, $maxVotes, $options);

        if ($this->isChangingVotes($optionIds, $myVotes->pluck('option_id')->toArray())) {
            $actor->assertCan('changeVote', $poll);
        }

        $deletedVotes = $myVotes->whereNotIn('option_id', $optionIds);
        $newOptionIds = collect($optionIds)->diff($myVotes->pluck('option_id'))->values();

        if ($deletedVotes->isNotEmpty()) {
            $poll->myVotes($actor)->whereIn('id', $deletedVotes->modelKeys())->delete();
        }

        $votes = $myVotes->except($deletedVotes->modelKeys())->values();

        foreach ($newOptionIds as $optionId) {
            $votes->push($poll->votes()->create([
                'user_id'   => $actor->id,
                'option_id' => $optionId,
            ]));
        }

        $changedOptions = $options->whereIn('id', $newOptionIds->concat($deletedVotes->pluck('option_id')));

        // One grouped count, rather than a query per changed option.
        $counts = PollVote::query()
            ->whereIn('option_id', $changedOptions->modelKeys())
            ->groupBy('option_id')
            ->selectRaw('option_id, count(*) as vote_count')
            ->pluck('vote_count', 'option_id');

        foreach ($changedOptions as $option) {
            $option->vote_count = (int) ($counts[$option->id] ?? 0);
            $option->save();
        }

        if ($deletedVotes->isNotEmpty() || $newOptionIds->isNotEmpty()) {
            $poll->refreshVoteCount()->save();
        }

        return [
            $votes,
            $newOptionIds,
            $options->whereIn('id', $deletedVotes->pluck('option_id'))->toBase()->map(fn (PollOption $option): int => $option->id)->values(),
        ];
    }

    protected function isChangingVotes(array $optionIds, array $myVotes): bool
    {
        // Cast the values to integers
        foreach ($optionIds as $optionId => $value) {
            $optionIds[$optionId] = (int) $value;
        }

        foreach ($myVotes as $voteId => $value) {
            $myVotes[$voteId] = (int) $value;
        }

        // Check the arrays have the same values
        $same = (count(array_diff($optionIds, $myVotes)) === 0 && count(array_diff($myVotes, $optionIds)) === 0);

        // Only when we have already voted that we are changing votes
        return count($myVotes) !== 0 && !$same;
    }

    /**
     * @throws ValidationException
     *
     * @return int[] The option IDs, each once.
     */
    protected function validateInput(mixed $optionIds, int $maxVotes, Collection $options): array
    {
        // API clients send IDs as strings or integers. Null fails the rules
        // below, which Laravel would skip for a blank string.
        $optionIds = is_array($optionIds)
            ? array_values(array_unique(array_map(
                fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null,
                $optionIds
            )))
            : null;

        $validator = $this->validation->make([
            'options' => $optionIds,
        ], [
            'options' => [
                'present',
                'array',
                'max:'.$maxVotes,
                function ($attribute, $value, $fail) use ($options) {
                    if (is_array($value) && array_diff($value, $options->modelKeys())) {
                        $fail('Invalid option ID.');
                    }
                },
            ],
        ]);

        if ($validator->fails()) {
            throw new ValidationException(['options' => $validator->getMessageBag()->first('options')]);
        }

        return $optionIds;
    }
}
