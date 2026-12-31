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
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use FoF\Polls\PollVote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class VotingTrendsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const GUEST = null;
    private const ADMIN = 1;
    private const MEMBER = 2;
    private const AUTHOR = 3;
    private const ANALYST = 4;
    private const VOTER = 5;

    private const GLOBAL_POLL = 1;
    private const HIDDEN_POLL = 2;
    private const DRAFT = 3;
    private const PRIVATE_POLL = 4;
    private const DISCUSSION_POLL = 5;
    private const WITHOUT_AUTHOR = 6;
    private const WITHOUT_VOTES = 7;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');
        $this->setting('fof-polls.enableGlobalPolls', true);

        $user = fn (int $id, string $name) => ['id' => $id, 'username' => $name, 'email' => "$name@machine.local", 'is_email_confirmed' => 1];
        $poll = fn (int $id, array $attributes = []) => $attributes + [
            'id' => $id, 'question' => "Poll $id", 'user_id' => self::AUTHOR, 'published_at' => '2025-01-01 00:00:00', 'settings' => ['public_poll' => true, 'allow_change_vote' => true],
        ];
        $vote = fn (int $poll, ?int $user, ?string $time) => ['poll_id' => $poll, 'option_id' => $poll, 'user_id' => $user, 'created_at' => $time, 'updated_at' => '2025-06-01 00:00:00'];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                $user(self::AUTHOR, 'author'),
                $user(self::ANALYST, 'analyst'),
                $user(self::VOTER, 'voter'),
            ],
            'group_user' => [
                ['user_id' => self::ANALYST, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'discussion.polls.viewResultsWithoutVoting'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'discussion.polls.vote'],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Private', 'user_id' => self::AUTHOR, 'first_post_id' => 1, 'comment_count' => 1, 'is_private' => true],
                ['id' => 2, 'title' => 'Open', 'user_id' => self::AUTHOR, 'first_post_id' => 2, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Post</p></t>'],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Post</p></t>'],
            ],
            Poll::class => [
                $poll(self::GLOBAL_POLL),
                $poll(self::HIDDEN_POLL, ['end_date' => Carbon::now()->addWeek(), 'settings' => ['public_poll' => true, 'hide_votes' => true]]),
                $poll(self::DRAFT, ['published_at' => null]),
                $poll(self::PRIVATE_POLL, ['post_id' => 1]),
                $poll(self::DISCUSSION_POLL, ['post_id' => 2]),
                $poll(self::WITHOUT_AUTHOR, ['user_id' => null]),
                $poll(self::WITHOUT_VOTES),
            ],
            PollOption::class => [
                ...array_map(fn (int $id) => ['id' => $id, 'answer' => 'A', 'poll_id' => $id], range(1, 7)),
                ['id' => 8, 'answer' => 'B', 'poll_id' => self::GLOBAL_POLL],
            ],
            PollVote::class => [
                $vote(self::GLOBAL_POLL, self::VOTER, '2025-03-30 00:59:59'),
                $vote(self::GLOBAL_POLL, self::MEMBER, '2025-03-30 01:00:00'),
                ['option_id' => 8] + $vote(self::GLOBAL_POLL, self::MEMBER, '2025-03-30 01:30:00'),
                $vote(self::GLOBAL_POLL, null, '2025-04-02 23:15:00'),
                $vote(self::GLOBAL_POLL, null, null),
                $vote(self::HIDDEN_POLL, self::VOTER, '2025-03-30 00:00:00'),
                $vote(self::DISCUSSION_POLL, self::VOTER, '2025-03-30 00:00:00'),
            ],
        ]);
    }

    private function trends(?int $actor, int $poll): ResponseInterface
    {
        return $this->send($this->request('GET', "/api/polls/$poll/voting-trends", $actor ? ['authenticatedAs' => $actor] : []));
    }

    private function data(int $poll): array
    {
        return json_decode((string) $this->trends(self::AUTHOR, $poll)->getBody(), true)['data'];
    }

    public static function accessProvider(): array
    {
        return [
            'public poll, guest'                => [self::GUEST, self::GLOBAL_POLL, 403],
            'public poll, member'               => [self::MEMBER, self::GLOBAL_POLL, 403],
            'public poll, voter'                => [self::VOTER, self::GLOBAL_POLL, 403],
            'public poll, author'               => [self::AUTHOR, self::GLOBAL_POLL, 200],
            'public poll, permission'           => [self::ANALYST, self::GLOBAL_POLL, 200],
            'public poll, admin'                => [self::ADMIN, self::GLOBAL_POLL, 200],
            'hidden results, guest'             => [self::GUEST, self::HIDDEN_POLL, 403],
            'hidden results, voter'             => [self::VOTER, self::HIDDEN_POLL, 403],
            'hidden results, author'            => [self::AUTHOR, self::HIDDEN_POLL, 200],
            'hidden results, permission'        => [self::ANALYST, self::HIDDEN_POLL, 200],
            'draft, guest'                      => [self::GUEST, self::DRAFT, 404],
            'draft, author'                     => [self::AUTHOR, self::DRAFT, 200],
            'draft, permission'                 => [self::ANALYST, self::DRAFT, 404],
            'private discussion, permission'    => [self::ANALYST, self::PRIVATE_POLL, 404],
            'poll in a discussion, guest'       => [self::GUEST, self::DISCUSSION_POLL, 403],
            'poll in a discussion, voter'       => [self::VOTER, self::DISCUSSION_POLL, 403],
            'poll in a discussion, author'      => [self::AUTHOR, self::DISCUSSION_POLL, 200],
            'poll in a discussion, permission'  => [self::ANALYST, self::DISCUSSION_POLL, 200],
            'poll of a deleted author, guest'   => [self::GUEST, self::WITHOUT_AUTHOR, 403],
            'poll that does not exist'          => [self::ADMIN, 999, 404],
        ];
    }

    #[Test]
    #[DataProvider('accessProvider')]
    public function trends_are_shown_only_to_the_author_and_those_with_the_permission(?int $actor, int $poll, int $status)
    {
        $response = $this->trends($actor, $poll);

        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        $poll = $this->send($this->request('GET', "/api/polls/$poll", $actor ? ['authenticatedAs' => $actor] : []));

        // The menu entry follows the same rule.
        if ($poll->getStatusCode() === 200) {
            $this->assertSame($status === 200, json_decode((string) $poll->getBody(), true)['data']['attributes']['canSeeVotingTrends']);
        }
    }

    #[Test]
    public function votes_are_counted_per_hour_and_nothing_else_is_told()
    {
        $this->assertSame([
            ['hour' => '2025-03-30T00:00:00Z', 'votes' => 1],
            ['hour' => '2025-03-30T01:00:00Z', 'votes' => 2],
            ['hour' => '2025-04-02T23:00:00Z', 'votes' => 1],
        ], $this->data(self::GLOBAL_POLL));
    }

    #[Test]
    public function a_poll_without_votes_has_no_hours()
    {
        $this->assertSame([], $this->data(self::WITHOUT_VOTES));
    }

    #[Test]
    public function a_changed_vote_counts_when_it_was_changed()
    {
        $before = Carbon::now('UTC')->startOfHour();

        $response = $this->send($this->request('PATCH', '/api/polls/'.self::GLOBAL_POLL.'/votes', [
            'authenticatedAs' => self::VOTER,
            'json'            => ['data' => ['optionIds' => [8]]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $data = $this->data(self::GLOBAL_POLL);

        $this->assertSame('2025-03-30T01:00:00Z', $data[0]['hour']);
        $this->assertSame(4, array_sum(array_column($data, 'votes')));
        $this->assertTrue(Carbon::parse(end($data)['hour'])->gte($before));
    }
}
