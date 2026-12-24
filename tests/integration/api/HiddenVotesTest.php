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
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class HiddenVotesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');
        $this->setting('fof-polls.enableGlobalPolls', true);

        $running = Carbon::now()->addWeek();
        $ended = Carbon::now()->subWeek();

        $poll = fn (int $id, int $author, int $votes, ?Carbon $end, array $settings) => [
            'id' => $id, 'question' => "Poll $id", 'user_id' => $author, 'vote_count' => $votes, 'end_date' => $end, 'settings' => $settings, 'published_at' => '2025-01-01 00:00:00',
        ];

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Poll::class => [
                // Votes are hidden only while a poll with an end date is running.
                $poll(1, 1, 0, null, ['hide_votes' => true]),
                $poll(2, 1, 10, $running, ['hide_votes' => true]),
                $poll(3, 1, 3, $ended, ['hide_votes' => true]),
                $poll(4, 2, 9, $running, ['hide_votes' => true]),
                $poll(5, 1, 4, $running, ['hide_votes' => null]),
                $poll(6, 1, 2, $running, ['hide_votes' => false]),
                $poll(7, 1, 2, null, []),
                $poll(8, 1, 5, null, []),
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'A', 'poll_id' => 1],
                ['id' => 2, 'answer' => 'A', 'poll_id' => 2],
            ],
        ]);
    }

    private function getJson(string $path, ?int $actor, array $query = []): array
    {
        $response = $this->send($this->request('GET', $path, $actor ? ['authenticatedAs' => $actor] : [])->withQueryParams($query));
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true);
    }

    public static function sortProvider(): array
    {
        return [
            'most votes, guest'    => [null, '-voteCount', [8, 5, 3, 7, 6, 1, 4, 2]],
            'fewest votes, guest'  => [null, 'voteCount', [1, 6, 7, 3, 5, 8, 2, 4]],
            'most votes, author'   => [2, '-voteCount', [4, 8, 5, 3, 7, 6, 1, 2]],
            'fewest votes, author' => [2, 'voteCount', [1, 6, 7, 3, 5, 8, 4, 2]],
        ];
    }

    #[Test]
    #[DataProvider('sortProvider')]
    public function polls_with_hidden_votes_come_last_when_sorting_by_votes(?int $actor, string $sort, array $expected)
    {
        $polls = $this->getJson('/api/polls', $actor, ['sort' => $sort]);

        $this->assertSame($expected, array_map('intval', Arr::pluck($polls['data'], 'id')));
    }

    #[Test]
    public function the_time_of_the_last_update_is_visible_only_with_the_votes()
    {
        foreach ([1 => true, 2 => false] as $id => $visible) {
            $poll = $this->getJson("/api/polls/$id", null);
            $option = Arr::first($poll['included'], fn (array $resource) => $resource['type'] === 'poll_options');

            foreach ([$poll['data'], $option] as $resource) {
                $this->assertSame($visible, array_key_exists('voteCount', $resource['attributes']));
                $this->assertSame($visible, array_key_exists('updatedAt', $resource['attributes']), "{$resource['type']} of poll $id");
            }
        }
    }

    #[Test]
    public function the_hide_votes_setting_is_stored_as_a_boolean()
    {
        foreach ([[1, true], ['true', true], [0, false], [null, false]] as [$value, $stored]) {
            $response = $this->send($this->request('POST', '/api/polls', [
                'authenticatedAs' => 1,
                'json'            => ['data' => ['attributes' => ['question' => 'Q', 'hideVotes' => $value, 'options' => [['answer' => 'A'], ['answer' => 'B']]]]],
            ]));
            $body = (string) $response->getBody();

            $this->assertSame(201, $response->getStatusCode(), $body);
            $this->assertSame($stored, Poll::findOrFail(json_decode($body, true)['data']['id'])->settings['hide_votes']);
        }
    }
}
