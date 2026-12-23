<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Listeners;

use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Post\Post;
use FoF\Polls\Poll;
use FoF\Polls\PollCleaner;

/**
 * Deletion mode deletes all of a user's posts in one query, without model events.
 */
class CleanUpErasedPolls
{
    public function __construct(
        protected PollCleaner $cleaner,
    ) {
    }

    public function handle(Erasing $event): void
    {
        if ($event->user->processed_mode !== ErasureRequest::MODE_DELETION) {
            return;
        }

        $posts = Post::query()->allTypes()->where('user_id', $event->user->user_id)->select('id');
        [$ids, $images] = $this->cleaner->collect(Poll::query()->whereIn('post_id', $posts));

        if ($ids) {
            $this->cleaner->afterCommit(fn () => $this->cleaner->clean($this->withoutPost($ids), $images));
        }
    }

    /**
     * Posts of a type that is not registered are not erased, and keep their polls.
     *
     * @param int[] $ids
     *
     * @return int[]
     */
    protected function withoutPost(array $ids): array
    {
        $kept = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $kept[] = Poll::query()
                ->whereIn('id', $chunk)
                ->whereIn('post_id', Post::query()->allTypes()->select('id'))
                ->pluck('id')
                ->all();
        }

        return array_values(array_diff($ids, ...$kept));
    }
}
