<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Api\Sort;

use Carbon\Carbon;
use Flarum\Api\Sort\SortColumn;
use FoF\Polls\Access\PollPolicy;
use FoF\Polls\Poll;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Tobyz\JsonApiServer\Context;

/**
 * Sorts by the vote counts the actor may see. Polls with a hidden count come
 * last in both directions, because their place among the others would give it away.
 */
class VoteCountSort extends SortColumn
{
    /**
     * @param Builder<Poll> $query
     */
    public function apply(object $query, string $direction, Context $context): void
    {
        $visibleCount = $this->visibleCount($context->getActor()->id)->toBase();
        $hidden = strtolower($direction) === 'desc' ? -1 : PHP_INT_MAX;

        // Not orderByRaw(): core orders ties by the direction of the last sort.
        $query->orderBy(new Expression("coalesce(({$visibleCount->toSql()}), $hidden)"), $direction);
        $query->addBinding($visibleCount->getBindings(), 'order');
    }

    /**
     * The count of the outer query's poll, or no row where it is hidden.
     *
     * @see PollPolicy::seeVoteCount() for a global poll, the only kind that is listed
     *
     * @return Builder<Poll>
     */
    protected function visibleCount(?int $actorId): Builder
    {
        return Poll::query()
            ->from('polls', 'counted_polls')
            ->select('counted_polls.vote_count')
            ->whereColumn('counted_polls.id', 'polls.id')
            ->where(fn (Builder $query) => $query
                ->whereNull('counted_polls.end_date')
                ->orWhere('counted_polls.end_date', '<=', Carbon::now())
                ->orWhere('counted_polls.user_id', $actorId)
                ->orWhereNull('counted_polls.settings->hide_votes')
                ->orWhere('counted_polls.settings->hide_votes', false));
    }
}
