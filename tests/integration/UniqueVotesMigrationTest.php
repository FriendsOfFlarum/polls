<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Tests\integration;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Schema\Builder;
use PHPUnit\Framework\Attributes\Test;

class UniqueVotesMigrationTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const MIGRATION = __DIR__.'/../../migrations/2026_12_24_000000_add_poll_votes_indexes.php';
    private const UNIQUE = ['poll_id', 'user_id', 'option_id'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');
        $this->prepareDatabase([User::class => [$this->normalUser()]]);
    }

    protected function schema(): Builder
    {
        return $this->database()->getSchemaBuilder();
    }

    protected function migrate(string $direction): void
    {
        (require self::MIGRATION)[$direction]($this->schema());
    }

    protected function insertPollsWithDuplicates(): void
    {
        $db = $this->database();
        $poll = fn (int $id, int $votes) => ['id' => $id, 'question' => "Poll $id", 'user_id' => 1, 'vote_count' => $votes, 'settings' => '{}'];
        $option = fn (int $id, int $pollId, int $votes) => ['id' => $id, 'answer' => "Option $id", 'poll_id' => $pollId, 'vote_count' => $votes];
        $vote = fn (int $id, int $pollId, int $optionId, ?int $userId) => ['id' => $id, 'poll_id' => $pollId, 'option_id' => $optionId, 'user_id' => $userId];

        // Poll 902 has no duplicates, and a total of its own to recognise.
        $db->table('polls')->insert([$poll(901, 8), $poll(902, 50)]);
        $db->table('poll_options')->insert([$option(911, 901, 7), $option(912, 901, 2), $option(921, 902, 50)]);
        $db->table('poll_votes')->insert([
            $vote(901, 901, 911, 1),
            $vote(902, 901, 911, 1),
            $vote(903, 901, 912, 1),
            $vote(904, 901, 911, 1),
            // Two deleted users.
            $vote(905, 901, 911, null),
            $vote(906, 901, 911, null),
            $vote(907, 901, 911, 2),
            $vote(908, 901, 912, 2),
            $vote(909, 902, 921, 1),
            // Another poll's option.
            $vote(910, 902, 911, 1),
        ]);
    }

    #[Test]
    public function it_keeps_one_vote_per_member_and_option_and_corrects_the_totals()
    {
        $this->app();
        $db = $this->database();

        try {
            $this->migrate('down');
            $this->assertFalse($this->schema()->hasIndex('poll_votes', self::UNIQUE));

            $this->insertPollsWithDuplicates();
            $this->migrate('up');

            $this->assertEquals([901, 903, 905, 906, 907, 908, 909, 910], $db->table('poll_votes')->orderBy('id')->pluck('id')->all());
            $this->assertEquals([911 => 5, 912 => 2, 921 => 50], $db->table('poll_options')->orderBy('id')->pluck('vote_count', 'id')->all());
            $this->assertEquals([901 => 6, 902 => 50], $db->table('polls')->orderBy('id')->pluck('vote_count', 'id')->all());

            $this->assertTrue($this->schema()->hasIndex('poll_votes', self::UNIQUE, 'unique'));
            $this->assertTrue($this->schema()->hasIndex('poll_votes', ['option_id']));
        } finally {
            // MySQL and MariaDB commit the test's transaction when an index
            // changes, so nothing here is rolled back for the next test.
            $db->table('polls')->whereIn('id', [901, 902])->delete();
            $db->table('users')->where('id', 2)->delete();
            $this->migrate('up');
        }
    }
}
