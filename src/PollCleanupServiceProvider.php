<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls;

use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Post\Post;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;

class PollCleanupServiceProvider extends AbstractServiceProvider
{
    public function boot(Dispatcher $events): void
    {
        // Eloquent names these events after the concrete class (CommentPost, ...),
        // so listening on Post alone would miss every real post.
        $events->listen('eloquent.deleting: *', function (string $event, array $payload) {
            $model = $payload[0];

            // Without an ID the queries would match every global poll.
            if (!$model instanceof AbstractModel || $model->getKey() === null) {
                return;
            }

            if ($model instanceof Post) {
                $this->cleanAfter($model, Poll::query()->where('post_id', $model->getKey()));
            } elseif ($model instanceof Discussion) {
                $posts = Post::query()->allTypes()->where('discussion_id', $model->getKey())->select('id');

                $this->cleanAfter($model, Poll::query()->whereIn('post_id', $posts));
            }
        });
    }

    /**
     * The database removes these polls by cascade, without model events, so
     * their images have to be collected before their post or discussion goes.
     *
     * @param Builder<Poll> $polls
     */
    protected function cleanAfter(AbstractModel $model, Builder $polls): void
    {
        $cleaner = $this->container->make(PollCleaner::class);
        [$ids, $images] = $cleaner->collect($polls);

        if ($ids) {
            $model->afterDelete(fn () => $cleaner->clean($ids, $images));
        }
    }
}
