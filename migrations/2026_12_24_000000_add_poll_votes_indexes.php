<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

$duplicates = function (ConnectionInterface $db): Query {
    // Votes of deleted users have no user_id, so they can't be told apart.
    $first = $db->table('poll_votes')
        ->select('poll_id', 'option_id', 'user_id')
        ->selectRaw('min(id) as first_id')
        ->whereNotNull('user_id')
        ->groupBy('poll_id', 'option_id', 'user_id')
        ->havingRaw('count(*) > 1');

    return $db->table('poll_votes')
        ->joinSub($first, 'first_votes', fn (JoinClause $join) => $join
            ->on('first_votes.poll_id', '=', 'poll_votes.poll_id')
            ->on('first_votes.option_id', '=', 'poll_votes.option_id')
            ->on('first_votes.user_id', '=', 'poll_votes.user_id')
            ->on('first_votes.first_id', '<', 'poll_votes.id'));
};

$recount = function (ConnectionInterface $db, string $table, string $foreignKey, array $ids): void {
    foreach (array_chunk($ids, 500) as $chunk) {
        $counts = $db->table('poll_votes')
            ->whereIn($foreignKey, $chunk)
            ->groupBy($foreignKey)
            ->selectRaw("$foreignKey, count(*) as votes")
            ->pluck('votes', $foreignKey);

        foreach ($chunk as $id) {
            $db->table($table)->where('id', $id)->update(['vote_count' => (int) ($counts[$id] ?? 0)]);
        }
    }
};

return [
    'up' => function (Builder $schema) use ($duplicates, $recount) {
        $db = $schema->getConnection();

        // Old votes can name an option of another poll, so the options' own
        // polls can be others than the votes'.
        $optionIds = $duplicates($db)->distinct()->pluck('poll_votes.option_id')->all();
        $votedPollIds = $duplicates($db)->distinct()->pluck('poll_votes.poll_id')->all();
        $pollIds = $votedPollIds;

        foreach (array_chunk($optionIds, 500) as $ids) {
            array_push($pollIds, ...$db->table('poll_options')->whereIn('id', $ids)->pluck('poll_id'));
        }

        $pollIds = array_unique($pollIds);
        sort($pollIds);

        if ($pollIds !== []) {
            $db->transaction(function () use ($db, $duplicates, $recount, $pollIds, $votedPollIds, $optionIds) {
                // Keeps votes out until the totals are right. Has to come
                // first, as in MultipleVotesPollHandler::lock().
                foreach (array_chunk($pollIds, 500) as $ids) {
                    $polls = $db->table('polls')->whereIn('id', $ids);

                    if ($db->getDriverName() === 'sqlite') {
                        $polls->update(['vote_count' => $db->raw('vote_count')]);
                    } else {
                        $polls->orderBy('id')->lockForUpdate()->pluck('id');
                    }
                }

                foreach ($duplicates($db)->pluck('poll_votes.id')->chunk(500) as $ids) {
                    $db->table('poll_votes')->whereIn('id', $ids)->delete();
                }

                $recount($db, 'poll_options', 'option_id', $optionIds);
                $recount($db, 'polls', 'poll_id', $votedPollIds);
            });
        }

        // Includes the poll, as an old vote for another poll's option mustn't
        // keep the member from voting for that option in its own poll.
        if (!$schema->hasIndex('poll_votes', ['poll_id', 'user_id', 'option_id'], 'unique')) {
            $schema->table('poll_votes', fn (Blueprint $table) => $table->unique(['poll_id', 'user_id', 'option_id']));
        }

        // MySQL and MariaDB index foreign keys by themselves, PostgreSQL and
        // SQLite don't. Comes last: PostgreSQL holds an index's lock until the
        // migration ends, and votes waiting for it would block the one above.
        if (!$schema->hasIndex('poll_votes', ['option_id'])) {
            $schema->table('poll_votes', fn (Blueprint $table) => $table->index('option_id'));
        }
    },
    'down' => function (Builder $schema) {
        $db = $schema->getConnection();

        // By name, to leave an index the forum already had.
        $name = strtolower($db->getTablePrefix()).'poll_votes_';
        $unique = $name.'poll_id_user_id_option_id_unique';
        $option = $name.'option_id_index';

        if (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            // These need an index for each foreign key, and the unique one
            // took over from the one they had made for poll_id.
            if (!$schema->hasIndex('poll_votes', ['poll_id'])) {
                $schema->table('poll_votes', fn (Blueprint $table) => $table->index('poll_id'));
            }
        } elseif ($schema->hasIndex('poll_votes', $option)) {
            $schema->table('poll_votes', fn (Blueprint $table) => $table->dropIndex($option));
        }

        if ($schema->hasIndex('poll_votes', $unique)) {
            $schema->table('poll_votes', fn (Blueprint $table) => $table->dropUnique($unique));
        }
    },
];
