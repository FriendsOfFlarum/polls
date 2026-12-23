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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class EditPollTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        $this->setting('fof-polls.enableGlobalPolls', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'polluser', 'email' => 'polluser@machine.local', 'password' => 'too-obscure', 'is_email_confirmed' => true],
                ['id' => 4, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'password' => 'too-obscure', 'is_email_confirmed' => true],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion 1', 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2021-01-01 00:00:00'],
            ],
            Post::class => [
                ['id' => 1, 'user_id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => '2021-01-01 00:00:00', 'content' => 'Post 1', 'type' => 'comment'],
            ],
            Poll::class => [
                ['id' => 1, 'question' => 'Testing Poll--Global', 'subtitle' => 'Testing subtitle', 'image' => 'pollimage-abcdef.png', 'image_alt' => 'test alt', 'user_id' => 1, 'settings' => ['allow_change_vote' => false]],
                ['id' => 2, 'question' => 'Testing Poll--Group', 'subtitle' => 'Testing subtitle', 'user_id' => 4, 'poll_group_id' => 1, 'settings' => ['allow_change_vote' => false]],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'Option 1', 'poll_id' => 1, 'image_url' => 'pollimage-hijklm.png'],
                ['id' => 2, 'answer' => 'Option 2', 'poll_id' => 1, 'image_url' => 'pollimage-nopqrs.png'],
            ],
            PollGroup::class => [
                ['id' => 1, 'name' => 'Test Group', 'user_id' => 3],
                ['id' => 2, 'name' => 'Another Group', 'user_id' => 4],
            ],
            'group_user' => [
                ['user_id' => 4, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'discussion.polls.start', 'group_id' => 4],
                ['permission' => 'startGlobalPoll', 'group_id' => 4],
                ['permission' => 'uploadPollImages', 'group_id' => 4],
                ['permission' => 'polls.moderate', 'group_id' => 4],
                ['permission' => 'viewPollGroups', 'group_id' => 2],
                ['permission' => 'startPollGroup', 'group_id' => 4],
                ['permission' => 'polls.moderate_group', 'group_id' => 4],
            ],
        ]);
    }

    #[Test]
    public function user_without_permission_cannot_remove_pollimage_from_global_poll()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/polls/pollImage/1', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function user_with_permission_can_remove_pollimage_from_global_poll()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/polls/pollImage/1', [
                'authenticatedAs' => 4,
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
    }

    #[Test]
    public function user_without_permission_cannot_remove_pollimage_by_name_from_global_poll()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/polls/pollImage/name/pollimage-abcdef.png', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function user_with_permission_can_remove_pollimage_by_name_from_global_poll()
    {
        $fileName = 'pollimage-abcdef.png';

        $response = $this->send(
            $this->request('DELETE', '/api/polls/pollImage/name/'.$fileName, [
                'authenticatedAs' => 4,
            ])
        );

        // deleteAllVariants is idempotent — succeeds even if file doesn't exist on disk
        $this->assertEquals(204, $response->getStatusCode());
    }

    #[Test]
    public function user_without_permission_cannot_remove_polloption_image_from_global_poll()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/polls/pollOptionImage/1', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function user_with_permission_can_remove_polloption_image_from_global_poll()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/polls/pollOptionImage/1', [
                'authenticatedAs' => 4,
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
    }

    #[Test]
    public function user_without_permission_cannot_remove_polloption_image_by_name_from_global_poll()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/polls/pollOptionImage/name/pollimage-hijklm.png', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function user_with_permission_can_remove_polloption_image_by_name_from_global_poll()
    {
        $fileName = 'pollimage-hijklm.png';

        $response = $this->send(
            $this->request('DELETE', '/api/polls/pollOptionImage/name/'.$fileName, [
                'authenticatedAs' => 4,
            ])
        );

        // deleteAllVariants is idempotent — succeeds even if file doesn't exist on disk
        $this->assertEquals(204, $response->getStatusCode());
    }

    #[Test]
    public function poll_owner_can_add_poll_to_group()
    {
        AbstractPollGroupTestCase::enablePollGroup();
        $response = $this->send(
            $this->request(
                'PATCH',
                '/api/polls/1',
                [
                    'authenticatedAs' => 1,
                    'json'            => [
                        'data' => [
                            'relationships' => [
                                'pollGroup' => [
                                    'data' => [
                                        'type' => 'poll_groups',
                                        'id'   => '1',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $this->assertEquals(200, $response->getStatusCode());

        $poll = Poll::find(1);
        $this->assertEquals(1, $poll->poll_group_id);
    }

    #[Test]
    public function moderator_can_change_poll_group()
    {
        AbstractPollGroupTestCase::enablePollGroup();
        $this->app();
        $poll = Poll::find(2);
        $this->assertEquals(1, $poll->poll_group_id);

        $response = $this->send(
            $this->request(
                'PATCH',
                '/api/polls/2',
                [
                    'authenticatedAs' => 4,
                    'json'            => [
                        'data' => [
                            'relationships' => [
                                'pollGroup' => [
                                    'data' => [
                                        'type' => 'poll_groups',
                                        'id'   => '2',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $this->assertEquals(200, $response->getStatusCode());

        $poll = Poll::find(2);
        $this->assertEquals(2, $poll->poll_group_id);
    }

    #[Test]
    public function unauthorized_user_cannot_change_poll_group()
    {
        AbstractPollGroupTestCase::enablePollGroup();
        $response = $this->send(
            $this->request(
                'PATCH',
                '/api/polls/1',
                [
                    'authenticatedAs' => 2,
                    'json'            => [
                        'data' => [
                            'relationships' => [
                                'pollGroup' => [
                                    'data' => [
                                        'type' => 'poll_groups',
                                        'id'   => '1',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $this->assertEquals(403, $response->getStatusCode());

        $poll = Poll::find(1);
        $this->assertNull($poll->poll_group_id);
    }

    #[Test]
    public function cannot_assign_poll_to_nonexistent_group()
    {
        AbstractPollGroupTestCase::enablePollGroup();
        $response = $this->send(
            $this->request(
                'PATCH',
                '/api/polls/1',
                [
                    'authenticatedAs' => 1,
                    'json'            => [
                        'data' => [
                            'relationships' => [
                                'pollGroup' => [
                                    'data' => [
                                        'type' => 'poll_groups',
                                        'id'   => '999', // Non-existent ID
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $this->assertEquals(404, $response->getStatusCode());

        $poll = Poll::find(1);
        $this->assertNull($poll->poll_group_id);
    }

    public static function invalidEditProvider(): array
    {
        return [
            'numeric question'   => [['question' => 5], 'question'],
            'too long question'  => [['question' => str_repeat('a', 256)], 'question'],
            'array subtitle'     => [['subtitle' => ['invalid']], 'subtitle'],
            'array image'        => [['pollImage' => ['invalid']], 'pollImage'],
            'too long image alt' => [['imageAlt' => str_repeat('a', 256)], 'imageAlt'],
        ];
    }

    #[Test]
    #[DataProvider('invalidEditProvider')]
    public function invalid_edit_is_rejected(array $attributes, string $field)
    {
        $response = $this->send(
            $this->request('PATCH', '/api/polls/1', [
                'authenticatedAs' => 1,
                'json'            => ['data' => ['attributes' => $attributes]],
            ])
        );

        $body = (string) $response->getBody();
        $this->assertSame(422, $response->getStatusCode(), $body);
        $this->assertSame("/data/attributes/$field", json_decode($body, true)['errors'][0]['source']['pointer']);

        $poll = Poll::findOrFail(1);
        $this->assertSame('Testing Poll--Global', $poll->question);
        $this->assertSame('Testing subtitle', $poll->subtitle);
        $this->assertSame('pollimage-abcdef.png', $poll->image);
        $this->assertSame('test alt', $poll->image_alt);
    }

    #[Test]
    public function subtitle_can_be_edited_without_sending_the_question()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/polls/1', [
                'authenticatedAs' => 1,
                'json'            => ['data' => ['attributes' => ['subtitle' => 'New subtitle']]],
            ])
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $poll = Poll::findOrFail(1);
        $this->assertSame('Testing Poll--Global', $poll->question);
        $this->assertSame('New subtitle', $poll->subtitle);
    }
}
