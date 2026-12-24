<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Tests\integration\api;

use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Polls\Events\PollWasVoted;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use FoF\Polls\PollVote;
use FoF\Polls\Tests\integration\InspectsQueries;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\TransactionBeginning;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class VoteValidationTest extends TestCase
{
    use InspectsQueries;
    use RetrievesAuthorizedUsers;

    private const MULTIPLE = 1;
    private const SINGLE = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        $option = fn (int $id, int $poll, int $votes = 0) => ['id' => $id, 'answer' => "Option $id", 'poll_id' => $poll, 'vote_count' => $votes];

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Poll::class => [
                ['id' => self::MULTIPLE, 'question' => 'Pick two', 'user_id' => 1, 'vote_count' => 0, 'settings' => ['allow_multiple_votes' => true, 'max_votes' => 2, 'allow_change_vote' => false]],
                ['id' => self::SINGLE, 'question' => 'Pick one', 'user_id' => 1, 'vote_count' => 1, 'settings' => ['allow_multiple_votes' => false, 'allow_change_vote' => true]],
            ],
            PollOption::class  => [$option(1, self::MULTIPLE), $option(2, self::MULTIPLE), $option(3, self::MULTIPLE), $option(4, self::SINGLE, 1), $option(5, self::SINGLE)],
            PollVote::class    => [['id' => 10, 'poll_id' => self::SINGLE, 'option_id' => 4, 'user_id' => 1]],
            'group_permission' => [['permission' => 'discussion.polls.vote', 'group_id' => 3]],
        ]);
    }

    private function vote(int $poll, mixed $optionIds): int
    {
        return $this->send($this->request('PATCH', "/api/polls/$poll/votes", [
            'authenticatedAs' => 2,
            'json'            => ['data' => ['optionIds' => $optionIds]],
        ]))->getStatusCode();
    }

    /**
     * @return int[]
     */
    private function votedFor(int $poll): array
    {
        return PollVote::query()->where('poll_id', $poll)->where('user_id', 2)->orderBy('option_id')->pluck('option_id')->map(intval(...))->all();
    }

    #[Test]
    public function an_option_sent_more_than_once_gets_one_vote()
    {
        $this->assertSame(200, $this->vote(self::MULTIPLE, [1, '1', 2]));

        $this->assertSame([1, 2], $this->votedFor(self::MULTIPLE));
        $this->assertSame(1, (int) PollOption::findOrFail(1)->vote_count);
        $this->assertSame(2, (int) Poll::findOrFail(self::MULTIPLE)->vote_count);
    }

    #[Test]
    #[DataProvider('invalidOptionIds')]
    public function anything_but_the_polls_own_option_ids_is_refused(mixed $optionIds)
    {
        $this->app();

        $this->assertSame(422, $this->vote(self::SINGLE, $optionIds));

        $this->assertSame([], $this->votedFor(self::SINGLE));
        $this->assertSame(1, (int) PollOption::findOrFail(4)->vote_count);
    }

    public static function invalidOptionIds(): array
    {
        return [
            'true'                     => [[true]],
            'null'                     => [[null]],
            'a number with a fraction' => [[4.5]],
            'a string with spaces'     => [[' 4']],
            'a nested list'            => [[[4]]],
            "another poll's option"    => [[1]],
            'two options'              => [[4, 5]],
            'not a list'               => ['4'],
            'a blank string'           => [''],
            'nothing'                  => [null],
        ];
    }

    #[Test]
    public function changing_a_vote_announces_the_new_one()
    {
        $announced = [];

        $this->extend((new Extend\Event())->listen(PollWasVoted::class, function (PollWasVoted $event) use (&$announced) {
            $announced[] = [(int) $event->vote->option_id, $event->changed];
        }));

        $this->assertSame(200, $this->vote(self::SINGLE, ['4']));
        $this->assertSame(200, $this->vote(self::SINGLE, ['5']));
        $this->assertSame([5], $this->votedFor(self::SINGLE));

        // Withdrawing leaves no vote to announce.
        $this->assertSame(200, $this->vote(self::SINGLE, []));
        $this->assertSame([], $this->votedFor(self::SINGLE));

        $this->assertSame([[4, false], [5, true]], $announced);
    }

    #[Test]
    public function a_vote_cast_while_waiting_for_the_lock_is_not_changed_without_permission()
    {
        $waited = false;

        $this->app()->getContainer()->make(Dispatcher::class)->listen(TransactionBeginning::class, function () use (&$waited) {
            if (!$waited) {
                $waited = true;
                PollVote::build(self::MULTIPLE, 2, 1)->save();
            }
        });

        $this->assertSame(403, $this->vote(self::MULTIPLE, [2]));
        $this->assertTrue($waited);
        $this->assertNotContains(2, $this->votedFor(self::MULTIPLE));
    }

    #[Test]
    public function no_more_options_than_allowed_can_be_voted_for()
    {
        $this->assertSame(422, $this->vote(self::MULTIPLE, [1, 2, 3]));
        $this->assertSame([], $this->votedFor(self::MULTIPLE));
    }

    #[Test]
    public function the_transaction_starts_with_the_lock()
    {
        $this->app()->getContainer()->make(Dispatcher::class)->listen(
            TransactionBeginning::class,
            fn () => $this->database()->flushQueryLog()
        );

        $queries = $this->queriesDuring(fn () => $this->vote(self::MULTIPLE, [1]));

        $this->assertMatchesRegularExpression('/^update\b.*polls\b|\bpolls\b.*\bfor update$/i', $queries[0]);
    }
}
