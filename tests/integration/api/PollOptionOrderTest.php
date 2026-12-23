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

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;

class PollOptionOrderTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        $this->prepareDatabase([
            User::class       => [$this->normalUser()],
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion', 'user_id' => 1, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1, 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2021-01-01 00:00:00'],
            ],
            Post::class => [
                ['id' => 1, 'user_id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => '2021-01-01 00:00:00', 'content' => '<t><p>Post</p></t>', 'type' => 'comment'],
            ],
            Poll::class => [
                ['id' => 1, 'question' => 'Pick one', 'post_id' => 1, 'user_id' => 1, 'settings' => ['allow_change_vote' => true]],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'A', 'poll_id' => 1],
                ['id' => 2, 'answer' => 'B', 'poll_id' => 1],
                ['id' => 3, 'answer' => 'C', 'poll_id' => 1],
            ],
            'group_permission' => [['permission' => 'discussion.polls.vote', 'group_id' => 3]],
        ]);
    }

    private function send200(string $method, string $path, array $options = []): array
    {
        $response = $this->send($this->request($method, $path, $options + ['authenticatedAs' => 2]));
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true);
    }

    private function optionIds(array $poll): array
    {
        return array_map('intval', Arr::pluck($poll['relationships']['options']['data'], 'id'));
    }

    /**
     * PostgreSQL returns an updated row last unless the query sets an order.
     */
    #[Test]
    public function voting_does_not_change_the_order_of_the_options()
    {
        $voted = $this->send200('PATCH', '/api/polls/1/votes', ['json' => ['data' => ['optionIds' => [1]]]]);
        $this->assertSame([1, 2, 3], $this->optionIds($voted['data']));

        $poll = $this->send200('GET', '/api/polls/1');
        $this->assertSame([1, 2, 3], $this->optionIds($poll['data']));

        $discussion = $this->send200('GET', '/api/discussions/1');
        $embedded = Arr::first($discussion['included'], fn (array $resource) => $resource['type'] === 'polls');
        $this->assertSame([1, 2, 3], $this->optionIds($embedded));
    }
}
