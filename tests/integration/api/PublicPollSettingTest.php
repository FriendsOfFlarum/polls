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

use Carbon\Carbon;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Polls\Events\SavingPollAttributes;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use FoF\Polls\PollVote;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class PublicPollSettingTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const PRIVATE_WITH_VOTE = 1;
    private const PRIVATE_WITHOUT_VOTES = 2;
    private const PUBLIC_WITH_VOTE = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        $poll = fn (int $id, bool $public, int $votes) => ['id' => $id, 'question' => "Poll $id", 'user_id' => 2, 'vote_count' => $votes, 'settings' => ['public_poll' => $public]];
        $option = fn (int $id, int $pollId, int $votes) => ['id' => $id, 'answer' => "Option $id", 'poll_id' => $pollId, 'vote_count' => $votes];

        $this->prepareDatabase([
            User::class        => [$this->normalUser()],
            Poll::class        => [$poll(1, false, 1), $poll(2, false, 0), $poll(3, true, 1)],
            PollOption::class  => [$option(1, 1, 1), $option(2, 2, 0), $option(3, 3, 1)],
            PollVote::class    => [['id' => 1, 'poll_id' => 1, 'option_id' => 1, 'user_id' => 1], ['id' => 2, 'poll_id' => 3, 'option_id' => 3, 'user_id' => 1]],
            'group_permission' => [['permission' => 'polls.selfEdit', 'group_id' => 3]],
        ]);
    }

    private function edit(int $poll, array $attributes, int $actor = 2): int
    {
        return $this->send($this->request('PATCH', "/api/polls/$poll", [
            'authenticatedAs' => $actor,
            'json'            => ['data' => ['attributes' => $attributes]],
        ]))->getStatusCode();
    }

    public static function editors(): array
    {
        return ['the author' => [2], 'an admin' => [1]];
    }

    #[Test]
    #[DataProvider('editors')]
    public function a_private_poll_with_votes_cannot_be_made_public(int $actor)
    {
        $this->app();

        $this->assertSame(422, $this->edit(self::PRIVATE_WITH_VOTE, ['question' => 'Changed', 'publicPoll' => true], $actor));

        $poll = Poll::findOrFail(self::PRIVATE_WITH_VOTE);
        $this->assertFalse($poll->public_poll);
        $this->assertSame('Poll 1', $poll->question);
    }

    #[Test]
    public function other_edits_leave_the_setting_alone()
    {
        $this->app();

        $this->assertSame(200, $this->edit(self::PRIVATE_WITH_VOTE, ['question' => 'Changed', 'publicPoll' => false]));
        $this->assertSame(200, $this->edit(self::PUBLIC_WITH_VOTE, ['question' => 'Changed', 'publicPoll' => true]));

        $this->assertFalse(Poll::findOrFail(self::PRIVATE_WITH_VOTE)->public_poll);
        $this->assertTrue(Poll::findOrFail(self::PUBLIC_WITH_VOTE)->public_poll);
    }

    #[Test]
    public function a_poll_without_votes_can_be_made_public()
    {
        $this->app();

        $this->assertSame(200, $this->edit(self::PRIVATE_WITHOUT_VOTES, ['publicPoll' => true]));
        $this->assertTrue(Poll::findOrFail(self::PRIVATE_WITHOUT_VOTES)->public_poll);
    }

    #[Test]
    public function a_public_poll_with_votes_can_be_made_private_but_not_public_again()
    {
        $this->app();

        $this->assertSame(200, $this->edit(self::PUBLIC_WITH_VOTE, ['publicPoll' => false]));
        $this->assertSame(422, $this->edit(self::PUBLIC_WITH_VOTE, ['publicPoll' => true]));
        $this->assertFalse(Poll::findOrFail(self::PUBLIC_WITH_VOTE)->public_poll);
    }

    #[Test]
    public function a_vote_cast_during_the_edit_counts()
    {
        $this->app()->getContainer()->make(Dispatcher::class)->listen(
            SavingPollAttributes::class,
            fn () => PollVote::build(self::PRIVATE_WITHOUT_VOTES, 1, 2)->save()
        );

        $this->assertSame(422, $this->edit(self::PRIVATE_WITHOUT_VOTES, ['publicPoll' => true]));
        $this->assertFalse(Poll::findOrFail(self::PRIVATE_WITHOUT_VOTES)->public_poll);
    }

    #[Test]
    public function an_edit_does_not_undo_making_the_poll_private_meanwhile()
    {
        $this->app()->getContainer()->make(Dispatcher::class)->listen(SavingPollAttributes::class, function () {
            $poll = Poll::findOrFail(self::PUBLIC_WITH_VOTE);
            $poll->settings['public_poll'] = false;
            $poll->save();
        });

        $this->assertSame(422, $this->edit(self::PUBLIC_WITH_VOTE, ['hideVotes' => true]));
        $this->assertFalse(Poll::findOrFail(self::PUBLIC_WITH_VOTE)->public_poll);
    }

    #[Test]
    public function removing_the_only_answer_with_votes_allows_making_the_poll_public()
    {
        $this->app();

        if ($this->database()->getDriverName() === 'sqlite' && !$this->database()->scalar('PRAGMA foreign_keys')) {
            $this->markTestSkipped('Needs foreign keys, which flarum/testing enforces on SQLite from 2.1.1: https://github.com/flarum/framework/pull/5718');
        }

        PollOption::factory()->count(2)->create(['poll_id' => self::PRIVATE_WITH_VOTE]);
        $kept = PollOption::query()->where('poll_id', self::PRIVATE_WITH_VOTE)->where('id', '!=', 1)->get();

        $this->assertSame(200, $this->edit(self::PRIVATE_WITH_VOTE, [
            'options' => $kept->map(fn (PollOption $option) => ['id' => $option->id, 'attributes' => ['answer' => $option->answer]])->all(),
        ]));

        $this->assertSame(0, (int) Poll::findOrFail(self::PRIVATE_WITH_VOTE)->vote_count);
        $this->assertSame(200, $this->edit(self::PRIVATE_WITH_VOTE, ['publicPoll' => true]));
    }

    #[Test]
    public function editors_are_told_whether_the_poll_can_be_made_public()
    {
        $canMakePublic = function (int $poll, ?int $actor): ?bool {
            $response = $this->send($this->request('GET', "/api/polls/$poll", $actor ? ['authenticatedAs' => $actor] : []));

            return json_decode((string) $response->getBody(), true)['data']['attributes']['canMakePublic'] ?? null;
        };

        $this->assertFalse($canMakePublic(self::PRIVATE_WITH_VOTE, 2));
        $this->assertTrue($canMakePublic(self::PRIVATE_WITHOUT_VOTES, 2));
        $this->assertTrue($canMakePublic(self::PUBLIC_WITH_VOTE, 2));
        $this->assertNull($canMakePublic(self::PRIVATE_WITH_VOTE, null));

        // Says whether there are votes, which only the author may know here.
        Poll::query()->whereKey(self::PRIVATE_WITH_VOTE)->update(['end_date' => Carbon::now()->addDay(), 'settings->hide_votes' => true]);

        $this->assertFalse($canMakePublic(self::PRIVATE_WITH_VOTE, 2));
        $this->assertNull($canMakePublic(self::PRIVATE_WITH_VOTE, 1));
    }
}
