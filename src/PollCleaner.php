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

use FoF\Polls\Jobs\DeletePollImages;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;
use Throwable;

class PollCleaner
{
    public function __construct(
        protected ConnectionInterface $db,
        protected Queue $queue,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * @param Builder<Poll> $polls
     *
     * @return array{int[], array<string|null>} The polls' IDs, and the images of the polls and their options
     */
    public function collect(Builder $polls): array
    {
        $images = (clone $polls)->pluck('image', 'id');

        if ($images->isEmpty()) {
            return [[], []];
        }

        $optionImages = PollOption::query()->whereIn('poll_id', (clone $polls)->select('id'))->pluck('image_url');

        return [$images->keys()->all(), $optionImages->merge($images->values())->all()];
    }

    /**
     * @param int[]              $ids
     * @param array<string|null> $images
     */
    public function clean(array $ids, array $images): void
    {
        // Rows that outlive their poll or post, because foreign keys aren't
        // enforced, would keep the images in use.
        foreach (array_chunk($ids, 1000) as $chunk) {
            PollOption::query()->whereIn('poll_id', $chunk)->delete();
            Poll::query()->whereIn('id', $chunk)->delete();
        }

        // A rollback restores the rows, but not the files.
        foreach (array_chunk(array_unique(array_filter($images)), 100) as $chunk) {
            $this->afterCommit(fn () => $this->queue->push(new DeletePollImages($chunk)));
        }
    }

    /**
     * What was deleted is already gone by then, so a failure is only logged:
     * thrown, it would stop the rest of the request or job.
     */
    public function afterCommit(callable $callback): void
    {
        $this->db->afterCommit(function () use ($callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                $this->logger->error('[fof/polls] Could not clean up after deleted polls: '.$e->getMessage(), ['exception' => $e]);
            }
        });
    }
}
