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
use Flarum\Mcp\Api\ResourceExposure;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use FoF\Polls\PollVote;
use FoF\Polls\Tests\integration\InspectsQueries;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class ListPollVotersTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InspectsQueries;

    private const GUEST = null;
    private const ADMIN = 1;
    private const MEMBER = 2;
    private const AUTHOR = 3;
    private const MODERATOR = 4;

    private const VOTERS = 45;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');
        $this->setting('fof-polls.enableGlobalPolls', true);

        $published = '2025-01-01 00:00:00';
        $running = Carbon::now()->addWeek();
        $voters = range(101, 100 + self::VOTERS);

        $poll = fn (int $id, array $attributes = []) => $attributes + [
            'id' => $id, 'question' => "Poll $id", 'user_id' => self::AUTHOR, 'published_at' => $published, 'settings' => ['public_poll' => true],
        ];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => self::AUTHOR, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::MODERATOR, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ...array_map(fn (int $id) => ['id' => $id, 'username' => "voter$id", 'email' => "voter$id@machine.local", 'is_email_confirmed' => 1], $voters),
            ],
            'group_user' => [
                ['user_id' => self::MODERATOR, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'discussion.polls.moderate'],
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
                $poll(1),
                $poll(2, ['settings' => ['public_poll' => false]]),
                $poll(3, ['end_date' => $running, 'settings' => ['public_poll' => true, 'hide_votes' => true]]),
                $poll(4, ['published_at' => null]),
                $poll(5, ['post_id' => 1]),
                $poll(6, ['post_id' => 2]),
            ],
            PollOption::class => [
                ...array_map(fn (int $id) => ['id' => $id, 'answer' => 'A', 'poll_id' => $id], range(1, 6)),
                ['id' => 7, 'answer' => 'B', 'poll_id' => 1],
            ],
            PollVote::class => [
                ...array_map(fn (int $id) => ['poll_id' => 1, 'option_id' => 1, 'user_id' => $id], $voters),
                ...array_map(fn (int $id) => ['poll_id' => $id, 'option_id' => $id, 'user_id' => 101], range(2, 6)),
                // Old votes can name an option of another poll.
                ['poll_id' => 2, 'option_id' => 1, 'user_id' => self::MEMBER],
            ],
        ]);
    }

    private function votes(?int $actor, array $query): ResponseInterface
    {
        return $this->send($this->request('GET', '/api/poll_votes', $actor ? ['authenticatedAs' => $actor] : [])->withQueryParams($query));
    }

    private function page(array $query): array
    {
        $response = $this->votes(self::ADMIN, $query);
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true);
    }

    private function included(array $body, string $type): array
    {
        return array_values(array_filter($body['included'] ?? [], fn (array $resource) => $resource['type'] === $type));
    }

    private function voters(array $page): array
    {
        return array_map('intval', Arr::pluck($page['data'], 'relationships.user.data.id'));
    }

    public static function accessProvider(): array
    {
        return [
            'public poll, member'            => [self::MEMBER, 1, 200],
            'public poll, author'            => [self::AUTHOR, 1, 200],
            'public poll, admin'             => [self::ADMIN, 1, 200],
            'public poll, guest'             => [self::GUEST, 1, 200],
            'non-public poll, guest'         => [self::GUEST, 2, 403],
            'non-public poll, member'        => [self::MEMBER, 2, 403],
            'non-public poll, author'        => [self::AUTHOR, 2, 403],
            'non-public poll, moderator'     => [self::MODERATOR, 2, 403],
            'non-public poll, admin'         => [self::ADMIN, 2, 200],
            'hidden results, guest'          => [self::GUEST, 3, 403],
            'hidden results, member'         => [self::MEMBER, 3, 403],
            'hidden results, author'         => [self::AUTHOR, 3, 200],
            'draft, guest'                   => [self::GUEST, 4, 404],
            'draft, member'                  => [self::MEMBER, 4, 404],
            'draft, author'                  => [self::AUTHOR, 4, 200],
            'draft, admin'                   => [self::ADMIN, 4, 200],
            'private discussion, guest'      => [self::GUEST, 5, 404],
            'private discussion, member'     => [self::MEMBER, 5, 404],
            'private discussion, moderator'  => [self::MODERATOR, 5, 404],
            'results after voting, guest'    => [self::GUEST, 6, 403],
            'results after voting, member'   => [self::MEMBER, 6, 403],
            'results after voting, voter'    => [101, 6, 200],
            'option that does not exist'     => [self::ADMIN, 999, 404],
            'option too large for a key'     => [self::ADMIN, 9999999999, 404],
        ];
    }

    #[Test]
    #[DataProvider('accessProvider')]
    public function voters_are_listed_only_for_those_who_may_see_them(?int $actor, int $option, int $status)
    {
        $response = $this->votes($actor, ['filter' => ['option' => $option]]);
        $body = (string) $response->getBody();

        $this->assertSame($status, $response->getStatusCode(), $body);

        if ($status !== 200) {
            $this->assertStringNotContainsString('voter101', $body);
        }
    }

    public static function invalidFilterProvider(): array
    {
        return [
            'no filter'      => [[]],
            'empty'          => [['filter' => ['option' => '']]],
            'not a number'   => [['filter' => ['option' => 'all']]],
            'a list'         => [['filter' => ['option' => ['1', '2']]]],
            'another filter' => [['filter' => ['poll' => '1']]],
        ];
    }

    #[Test]
    #[DataProvider('invalidFilterProvider')]
    public function votes_are_not_listed_without_an_option(array $query)
    {
        $this->assertSame(400, $this->votes(self::ADMIN, $query)->getStatusCode());
    }

    #[Test]
    public function the_pages_hold_every_voter_of_the_option_once()
    {
        $voters = [];

        foreach ([[0, 20, true], [20, 20, true], [40, 5, false]] as [$offset, $count, $hasNext]) {
            $page = $this->page(['filter' => ['option' => 1], 'page' => ['offset' => $offset]]);

            $this->assertCount($count, $page['data']);
            $this->assertSame($hasNext, isset($page['links']['next']));

            $this->assertEqualsCanonicalizing($this->voters($page), array_map('intval', Arr::pluck($this->included($page, 'users'), 'id')));

            array_push($voters, ...$this->voters($page));
        }

        $this->assertSame(range(101, 100 + self::VOTERS), $voters);
    }

    #[Test]
    public function a_page_holds_at_most_fifty_votes()
    {
        $page = $this->page(['filter' => ['option' => 1], 'page' => ['limit' => 1000]]);

        $this->assertSame(50, $page['meta']['page']['limit']);
    }

    #[Test]
    public function an_option_without_votes_has_no_voters()
    {
        $this->assertSame([], $this->page(['filter' => ['option' => 7]])['data']);
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_the_voters()
    {
        $queries = fn (int $limit) => count($this->queriesDuring(fn () => $this->page(['filter' => ['option' => 1], 'page' => ['limit' => $limit]])));

        $queries(1);

        $this->assertSame($queries(2), $queries(40));
    }

    #[Test]
    public function the_list_of_polls_loads_votes_only_when_asked()
    {
        $votes = fn (array $query) => $this->included(json_decode((string) $this->send(
            $this->request('GET', '/api/polls', ['authenticatedAs' => 101])->withQueryParams($query)
        )->getBody(), true), 'poll_votes');

        $own = $votes([]);

        $this->assertNotEmpty($own);
        $this->assertSame([101], PollVote::query()->findMany(Arr::pluck($own, 'id'))->pluck('user_id')->unique()->values()->all());
        $this->assertGreaterThan(count($own), count($votes(['include' => 'votes'])));
    }

    #[Test]
    public function mcp_clients_are_not_offered_votes()
    {
        $this->extension('flarum-oauth-provider', 'flarum-mcp');
        $container = $this->app()->getContainer();

        $exposed = $container->make(ResourceExposure::class)->exposed(User::query()->findOrFail(self::ADMIN));

        $this->assertArrayHasKey('polls', $exposed);
        $this->assertArrayNotHasKey('poll_votes', $exposed);
    }
}
