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

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollGroup;
use FoF\Polls\PollOption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class PollGroupPageTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        AbstractPollGroupTestCase::enablePollGroup();
        $this->setting('fof-polls.enablePollGroups', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user'       => [['user_id' => 3, 'group_id' => 4]],
            'group_permission' => [['permission' => 'viewPollGroups', 'group_id' => 4]],
            PollGroup::class   => [['id' => 1, 'name' => 'Release planning', 'user_id' => 1]],
            Poll::class        => [
                ['id' => 1, 'question' => 'Grouped poll', 'poll_group_id' => 1, 'user_id' => 1, 'settings' => [], 'published_at' => '2025-01-01 00:00:00'],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'Yes', 'poll_id' => 1],
            ],
        ]);
    }

    public static function pollGroups(): array
    {
        return [
            'permitted member, visible group'   => [3, '1', 200],
            'permitted member, missing group'   => [3, '99999', 404],
            'permitted member, id not a number' => [3, 'abc', 404],
            'member without permission'         => [2, '1', 404],
            'guest without permission'          => [null, '1', 404],
            'guest, missing group'              => [null, '99999', 404],
        ];
    }

    #[Test]
    #[DataProvider('pollGroups')]
    public function a_direct_visit_answers_404_unless_the_group_is_visible(?int $actorId, string $groupId, int $status)
    {
        $response = $this->send(
            $this->request('GET', "/polls/groups/$groupId", $actorId ? ['authenticatedAs' => $actorId] : [])
        );

        $this->assertEquals($status, $response->getStatusCode());
    }

    #[Test]
    public function a_missing_group_is_reported_as_not_found()
    {
        $body = $this->send($this->request('GET', '/polls/groups/99999', ['authenticatedAs' => 3]))->getBody()->getContents();

        $this->assertStringContainsString('"code":"not_found"', $body);
    }

    #[Test]
    public function a_direct_visit_preloads_the_group_with_its_polls_and_options()
    {
        $body = $this->send($this->request('GET', '/polls/groups/1', ['authenticatedAs' => 3]))->getBody()->getContents();

        $this->assertStringContainsString('"name":"Release planning"', $body);
        $this->assertStringContainsString('"question":"Grouped poll"', $body);
        $this->assertStringContainsString('"answer":"Yes"', $body);
    }

    #[Test]
    public function the_page_answers_404_while_poll_groups_are_switched_off()
    {
        $this->setting('fof-polls.enablePollGroups', false);

        $response = $this->send($this->request('GET', '/polls/groups/1', ['authenticatedAs' => 3]));

        $this->assertEquals(404, $response->getStatusCode());
    }

    #[Test]
    public function the_document_carries_the_title_and_canonical_url_of_the_group()
    {
        $body = $this->send($this->request('GET', '/polls/groups/1', ['authenticatedAs' => 3]))->getBody()->getContents();

        $this->assertMatchesRegularExpression('/<title>Release planning\b/', $body);
        $this->assertStringContainsString('<link rel="canonical" href="http://localhost/polls/groups/1">', $body);
    }
}
