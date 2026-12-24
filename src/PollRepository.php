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

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\SQLiteConnection;

class PollRepository
{
    /**
     * @return Builder
     */
    public function query(): Builder
    {
        return Poll::query();
    }

    /**
     * @param User|null $user
     *
     * @return Builder<Poll>
     */
    public function queryVisibleTo(?User $user = null): Builder
    {
        $query = $this->query();

        if ($user !== null) {
            $query->whereVisibleTo($user);
        }

        return $query;
    }

    /**
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function findOrFail(int|string $id, ?User $actor = null): Poll
    {
        return $this->queryVisibleTo($actor)->findOrFail($id);
    }

    public function find(int|string $id, ?User $actor = null): ?Poll
    {
        return $this->queryVisibleTo($actor)->find($id);
    }

    /**
     * Keeps votes in the poll waiting until the transaction ends, so what is
     * read about them holds. It has to be the transaction's first query, and
     * read nothing else: MySQL and MariaDB would show the rest of the
     * transaction the votes as they were before the wait.
     */
    public function lock(int $pollId): void
    {
        $query = $this->query()->whereKey($pollId)->toBase();
        $db = $query->getConnection();

        // SQLite has no row locks, and fails a transaction that reads before
        // another one writes. Starting with a write makes it wait instead.
        if ($db instanceof SQLiteConnection) {
            $query->update(['vote_count' => $db->raw('vote_count')]);
        } else {
            $query->lockForUpdate()->value('id');
        }
    }
}
