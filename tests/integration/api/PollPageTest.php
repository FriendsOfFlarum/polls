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
use FoF\Polls\PollOption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class PollPageTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        $this->setting('fof-polls.enableGlobalPolls', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Poll::class => [
                ['id' => 1, 'question' => 'Published poll', 'user_id' => 1, 'settings' => [], 'published_at' => '2025-01-01 00:00:00'],
                ['id' => 2, 'question' => 'Draft poll', 'user_id' => 1, 'settings' => [], 'published_at' => null],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'Yes', 'poll_id' => 1],
                ['id' => 2, 'answer' => 'Yes', 'poll_id' => 2],
            ],
        ]);
    }

    public static function polls(): array
    {
        return [
            'guest, visible poll'       => [null, '1', 200],
            'guest, draft'              => [null, '2', 404],
            'guest, missing poll'       => [null, '99999', 404],
            'guest, id not a number'    => [null, 'abc', 404],
            'member, somebody\'s draft' => [2, '2', 404],
            'author, own draft'         => [1, '2', 200],
            'admin, missing poll'       => [1, '99999', 404],
        ];
    }

    #[Test]
    #[DataProvider('polls')]
    public function a_direct_visit_answers_404_unless_the_poll_is_visible(?int $actorId, string $pollId, int $status)
    {
        $response = $this->send(
            $this->request('GET', "/polls/view/$pollId", $actorId ? ['authenticatedAs' => $actorId] : [])
        );

        $this->assertEquals($status, $response->getStatusCode());
    }

    #[Test]
    public function a_missing_poll_is_reported_as_not_found()
    {
        $body = $this->send($this->request('GET', '/polls/view/99999'))->getBody()->getContents();

        $this->assertStringContainsString('"code":"not_found"', $body);
    }

    #[Test]
    public function a_direct_visit_preloads_the_poll_with_its_options()
    {
        $body = $this->send($this->request('GET', '/polls/view/1'))->getBody()->getContents();

        $this->assertStringContainsString('"question":"Published poll"', $body);
        $this->assertStringContainsString('"answer":"Yes"', $body);
    }
}
