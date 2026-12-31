<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Database\IntegerKey;
use Flarum\User\User;
use FoF\Polls\PollOption;
use FoF\Polls\PollVote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Tobyz\JsonApiServer\Context as OriginalContext;
use Tobyz\JsonApiServer\Exception\BadRequestException;
use Tobyz\JsonApiServer\Pagination\OffsetPagination;

/**
 * @extends Resource\AbstractDatabaseResource<PollVote>
 */
class PollVoteResource extends Resource\AbstractDatabaseResource
{
    public function type(): string
    {
        return 'poll_votes';
    }

    public function model(): string
    {
        return PollVote::class;
    }

    public function scope(Builder $query, OriginalContext $context): void
    {
        // Votes are visible if their parent poll is visible.
        $query->whereHas('poll', function (Builder $query) use ($context) {
            $query->whereVisibleTo($context->getActor());
        });
    }

    public function endpoints(): array
    {
        return [
            // Who may see the voters is a question for the policy of one poll,
            // so votes are only listed per option.
            Endpoint\Index::make()
                ->paginate()
                ->defaultInclude(['user'])
                ->eagerLoad('user.groups')
                ->query(function (Builder $query, OffsetPagination $pagination, Context $context, array $filters): Context {
                    $actor = $context->getActor();
                    $option = $this->filteredOption($actor, $filters);

                    $actor->assertCan('seeVoters', $option->poll);

                    $query
                        ->where('poll_id', $option->poll_id)
                        ->where('option_id', $option->id)
                        ->orderBy('id');

                    $pagination->apply($query);

                    return $context->withQuery($query);
                }),
        ];
    }

    protected function filteredOption(User $actor, array $filters): PollOption
    {
        $id = filter_var(Arr::get($filters, 'option'), FILTER_VALIDATE_INT);

        if ($id === false) {
            throw (new BadRequestException('filter[option] must be the ID of a poll option'))->setSource(['parameter' => 'filter[option]']);
        }

        if (!IntegerKey::fits(new PollOption(), $id)) {
            throw (new ModelNotFoundException())->setModel(PollOption::class, [$id]);
        }

        return PollOption::query()
            ->whereHas('poll', fn (Builder $query) => $query->whereVisibleTo($actor))
            ->findOrFail($id);
    }

    public function fields(): array
    {
        return [
            Schema\Integer::make('pollId')
                ->get(fn (PollVote $vote) => $vote->poll_id),
            Schema\Integer::make('optionId')
                ->get(fn (PollVote $vote) => $vote->option_id),
            Schema\DateTime::make('createdAt'),
            Schema\DateTime::make('updatedAt'),

            Schema\Relationship\ToOne::make('poll')
                ->includable()
                ->type('polls'),
            Schema\Relationship\ToOne::make('option')
                ->includable()
                ->type('poll_options'),
            Schema\Relationship\ToOne::make('user')
                ->includable()
                ->type('users'),
        ];
    }

    public function sorts(): array
    {
        return [];
    }
}
