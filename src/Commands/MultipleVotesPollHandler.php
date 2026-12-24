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
        $data = $command->data;

        $poll = $this->polls->findOrFail($command->pollId, $actor);

        $actor->assertCan('vote', $poll);

        $optionIds = Arr::get($data, 'optionIds');
        $options = $poll->options;
        $myVotes = $poll->myVotes($actor)->get();

        $maxVotes = $poll->allow_multiple_votes ? $poll->max_votes : 1;

        if ($maxVotes == 0) {
            $maxVotes = $options->count();
        }

        $this->validateInput($optionIds, $maxVotes, $options);

        if ($this->isChangingVotes($optionIds, $myVotes->pluck('option_id')->toArray())) {
            $actor->assertCan('changeVote', $poll);
        }

        $deletedVotes = $myVotes->filter(function ($vote) use ($optionIds) {
            return $vote instanceof PollVote && !in_array((string) $vote->option_id, $optionIds);
        });
        $newOptionIds = collect((array) $optionIds)->filter(function ($optionId) use ($myVotes) {
            return !$myVotes->contains('option_id', $optionId);
        });

        $this->db->transaction(function () use ($myVotes, $newOptionIds, $deletedVotes, $poll, $actor, $options) {
            // Unvote options
            if ($deletedVotes->isNotEmpty()) {
                $poll->myVotes($actor)->whereIn('id', $deletedVotes->pluck('id'))->delete();
                $deletedVotes->each->unsetRelation('option');

                $myVotes->forget($deletedVotes->pluck('id')->toArray());
            }

            // Vote options
            $newOptionIds->each(function ($optionId) use ($myVotes, $poll, $actor) {
                $vote = $poll->votes()->create([
                    'user_id'   => $actor->id,
                    'option_id' => $optionId,
                ]);

                $myVotes->push($vote);
            });

            // Update vote counts of options & poll
            $changedOptionIds = array_merge(
                $deletedVotes->pluck('option_id')->toArray(),
                $newOptionIds->toArray()
            );

            // One grouped count, rather than a query per changed option.
            $counts = PollVote::query()
                ->whereIn('option_id', $changedOptionIds)
                ->groupBy('option_id')
                ->selectRaw('option_id, count(*) as vote_count')
                ->pluck('vote_count', 'option_id');

            foreach ($options->whereIn('id', $changedOptionIds) as $opt) {
                if ($opt instanceof PollOption) {
                    $opt->vote_count = (int) ($counts[$opt->id] ?? 0);
                    $opt->save();
                }
            }

            if ($deletedVotes->isNotEmpty() || $newOptionIds->isNotEmpty()) {
                $poll->refreshVoteCount()->save();
            }
        });

        $deletedVoteOptions = $options->whereIn('id', $deletedVotes->pluck('option_id'));

        // Legacy event for backward compatibility with single-vote polls. Can be removed in breaking release.
        $firstVote = $myVotes->first();

        if (!$poll->allow_multiple_votes && $firstVote instanceof PollVote) {
            $this->events->dispatch(new PollWasVoted($actor, $poll, $firstVote, !$deletedVotes->isEmpty() && !$newOptionIds->isEmpty()));
        }

        $this->events->dispatch(new PollVotesChanged($actor, $poll, $deletedVoteOptions->pluck('id'), $newOptionIds));

        return $poll;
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

    protected function validateInput(?array $optionIds, int $maxVotes, Collection $options): void
    {
        $validator = $this->validation->make([
            'options' => $optionIds,
        ], [
            'options' => [
                'present',
                'array',
                'max:'.$maxVotes,
                function ($attribute, $value, $fail) use ($options) {
                    if (is_array($value)) {
                        foreach ($value as $optionId) {
                            if (!$options->contains('id', $optionId)) {
                                $fail('Invalid option ID.');
                            }
                        }
                    }
                },
            ],
        ]);

        if ($validator->fails()) {
            throw new ValidationException(['options' => $validator->getMessageBag()->first('options')]);
        }
    }
}
