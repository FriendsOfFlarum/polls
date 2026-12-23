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
use FoF\Polls\PollGroup;
use FoF\Polls\PollOption;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;

/**
 * PostgreSQL returns an updated row last unless the query sets an order.
 */
class PollOrderTest extends TestCase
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
            PollGroup::class => [
                ['id' => 1, 'name' => 'Group', 'user_id' => 1],
            ],
            Poll::class => [
                ['id' => 1, 'question' => 'Pick one', 'post_id' => 1, 'user_id' => 1, 'settings' => ['allow_change_vote' => true]],
                ['id' => 2, 'question' => 'Pick another', 'post_id' => 1, 'user_id' => 1, 'settings' => []],
                ['id' => 3, 'question' => 'In a group', 'poll_group_id' => 1, 'user_id' => 1, 'settings' => []],
                ['id' => 4, 'question' => 'Also in the group', 'poll_group_id' => 1, 'user_id' => 1, 'settings' => []],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'A', 'poll_id' => 1],
                ['id' => 2, 'answer' => 'B', 'poll_id' => 1],
                ['id' => 3, 'answer' => 'C', 'poll_id' => 1],
                ['id' => 4, 'answer' => 'A', 'poll_id' => 3],
            ],
            'group_permission' => [
                ['permission' => 'discussion.polls.vote', 'group_id' => 3],
                ['permission' => 'viewPollGroups', 'group_id' => 3],
            ],
        ]);
    }

    private function send200(string $method, string $path, array $options = []): array
    {
        $response = $this->send($this->request($method, $path, $options + ['authenticatedAs' => 2]));
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true);
    }

    private function relatedIds(array $resource, string $relationship): array
    {
        return array_map('intval', Arr::pluck($resource['relationships'][$relationship]['data'], 'id'));
    }

    private function vote(int $poll, int $option): array
    {
        return $this->send200('PATCH', "/api/polls/$poll/votes", ['json' => ['data' => ['optionIds' => [$option]]]]);
    }

    #[Test]
    public function voting_does_not_change_the_order_of_the_options()
    {
        $voted = $this->vote(1, 1);
        $this->assertSame([1, 2, 3], $this->relatedIds($voted['data'], 'options'));

        $poll = $this->send200('GET', '/api/polls/1');
        $this->assertSame([1, 2, 3], $this->relatedIds($poll['data'], 'options'));

        $discussion = $this->send200('GET', '/api/discussions/1');
        $embedded = Arr::first($discussion['included'], fn (array $resource) => $resource['type'] === 'polls' && $resource['id'] === '1');
        $this->assertSame([1, 2, 3], $this->relatedIds($embedded, 'options'));
    }

    #[Test]
    public function voting_does_not_change_the_order_of_the_polls_in_a_post()
    {
        $this->vote(1, 1);

        $post = $this->send200('GET', '/api/posts/1');
        $this->assertSame([1, 2], $this->relatedIds($post['data'], 'polls'));

        $discussion = $this->send200('GET', '/api/discussions/1');
        $embedded = Arr::first($discussion['included'], fn (array $resource) => $resource['type'] === 'posts');
        $this->assertSame([1, 2], $this->relatedIds($embedded, 'polls'));
    }

    #[Test]
    public function voting_does_not_change_the_order_of_the_polls_in_a_group()
    {
        $this->setting('fof-polls.enablePollGroups', true);

        $this->vote(3, 4);

        $group = $this->send200('GET', '/api/poll_groups/1');
        $this->assertSame([3, 4], $this->relatedIds($group['data'], 'polls'));
    }
}
