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
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollImageUploader;
use FoF\Polls\PollOption;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class PollImageOwnershipTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const FILES = [
        'pollImage-other.webp',
        'pollImage-other@2x.webp',
        'pollOptionImage-other.webp',
        'pollImage-own.webp',
        'pollImage-shared.webp',
        'pollOptionImage-own.webp',
        'pollOptionImage-shared.webp',
        'pollImage-new.webp',
    ];

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        $this->setting('fof-polls.enableGlobalPolls', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'pollowner', 'email' => 'pollowner@machine.local', 'password' => 'too-obscure', 'is_email_confirmed' => true],
                ['id' => 4, 'username' => 'otheruser', 'email' => 'otheruser@machine.local', 'password' => 'too-obscure', 'is_email_confirmed' => true],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion 1', 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2021-01-01 00:00:00'],
            ],
            Post::class => [
                ['id' => 1, 'user_id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => '2021-01-01 00:00:00', 'content' => 'Post 1', 'type' => 'comment'],
            ],
            Poll::class => [
                ['id' => 1, 'question' => 'Shares images with poll 2', 'user_id' => 4, 'image' => 'pollImage-shared.webp', 'settings' => []],
                ['id' => 2, 'question' => 'Owned by user 3', 'user_id' => 3, 'image' => 'pollImage-shared.webp', 'settings' => []],
                ['id' => 3, 'question' => 'Also owned by user 3', 'user_id' => 3, 'image' => 'pollImage-other.webp', 'settings' => []],
                ['id' => 4, 'question' => 'Owned by user 4', 'user_id' => 4, 'image' => 'pollImage-own.webp', 'settings' => []],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'Option 1', 'poll_id' => 1, 'image_url' => 'pollOptionImage-shared.webp'],
                ['id' => 2, 'answer' => 'Option 2', 'poll_id' => 1],
                ['id' => 3, 'answer' => 'Option 1', 'poll_id' => 2, 'image_url' => 'pollOptionImage-shared.webp'],
                ['id' => 4, 'answer' => 'Option 1', 'poll_id' => 3, 'image_url' => 'pollOptionImage-other.webp'],
                ['id' => 5, 'answer' => 'Option 1', 'poll_id' => 4, 'image_url' => 'pollOptionImage-own.webp'],
                ['id' => 6, 'answer' => 'Option 2', 'poll_id' => 4],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Poll moderator', 'name_plural' => 'Poll moderators'],
            ],
            'group_user' => [
                ['user_id' => 2, 'group_id' => 10],
                ['user_id' => 3, 'group_id' => 4],
                ['user_id' => 4, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'startGlobalPoll', 'group_id' => 10],
                ['permission' => 'polls.moderate', 'group_id' => 10],
                ['permission' => 'startGlobalPoll', 'group_id' => 4],
                ['permission' => 'discussion.polls.start', 'group_id' => 4],
                ['permission' => 'uploadPollImages', 'group_id' => 4],
                ['permission' => 'polls.selfEdit', 'group_id' => 4],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->disk()->delete(self::FILES);

        parent::tearDown();
    }

    private function disk(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('fof-polls');
    }

    private function sendAs(int $userId, string $method, string $path, array $attributes = []): ResponseInterface
    {
        foreach (self::FILES as $file) {
            $this->disk()->put($file, 'image');
        }

        return $this->send($this->request($method, $path, [
            'authenticatedAs' => $userId,
            'json'            => ['data' => ['attributes' => $attributes]],
        ]));
    }

    private function assertStatus(int $expected, ResponseInterface $response): void
    {
        $this->assertSame($expected, $response->getStatusCode(), (string) $response->getBody());
    }

    private static function options(?string $firstImage = null): array
    {
        return [['answer' => 'Red', 'imageUrl' => $firstImage], ['answer' => 'Blue']];
    }

    public static function foreignImageProvider(): array
    {
        return [
            'poll image'               => ['pollImage-other.webp', 403],
            'HiDPI variant'            => ['pollImage-other@2x.webp', 422],
            'option image'             => ['pollOptionImage-other.webp', 403],
            'shared with another user' => ['pollImage-shared.webp', 403],
            'relative path'            => ['./pollImage-other.webp', 422],
            'traversing path'          => ['a/../pollImage-other.webp', 422],
            'backslash path'           => ['.\\pollImage-other.webp', 422],
            'parent directory'         => ['..', 422],
            'invisible character'      => ["pollImage\u{200B}-other.webp", 422],
            'other URL scheme'         => ['mailto:pollImage-other.webp', 422],
        ];
    }

    #[Test]
    #[DataProvider('foreignImageProvider')]
    public function poll_cannot_be_created_with_an_image_of_a_poll_the_actor_cannot_edit(string $image, int $status)
    {
        $this->assertStatus($status, $this->sendAs(4, 'POST', '/api/polls', [
            'question' => 'Q', 'pollImage' => $image, 'options' => self::options(),
        ]));
        $this->assertSame(4, Poll::query()->count());
    }

    #[Test]
    #[DataProvider('foreignImageProvider')]
    public function poll_cannot_be_created_with_an_option_image_of_a_poll_the_actor_cannot_edit(string $image, int $status)
    {
        $this->assertStatus($status, $this->sendAs(4, 'POST', '/api/polls', [
            'question' => 'Q', 'options' => self::options($image),
        ]));
        $this->assertSame(4, Poll::query()->count());
    }

    #[Test]
    #[DataProvider('foreignImageProvider')]
    public function poll_cannot_be_given_an_image_of_a_poll_the_actor_cannot_edit(string $image, int $status)
    {
        $this->assertStatus($status, $this->sendAs(4, 'PATCH', '/api/polls/4', ['question' => 'Changed', 'pollImage' => $image]));
        $this->assertSame('pollImage-own.webp', Poll::find(4)->image);
        $this->assertSame('Owned by user 4', Poll::find(4)->question);
    }

    #[Test]
    #[DataProvider('foreignImageProvider')]
    public function option_cannot_be_given_an_image_of_a_poll_the_actor_cannot_edit(string $image, int $status)
    {
        $this->assertStatus($status, $this->sendAs(4, 'PATCH', '/api/polls/4', ['question' => 'Changed', 'options' => [
            ['id' => 5, 'attributes' => ['answer' => 'Option 1', 'imageUrl' => $image]],
            ['id' => 6, 'attributes' => ['answer' => 'Option 2']],
        ]]));
        $this->assertSame('pollOptionImage-own.webp', PollOption::find(5)->image_url);
        $this->assertSame('Owned by user 4', Poll::find(4)->question);
    }

    #[Test]
    public function option_image_url_is_checked_by_its_file_name()
    {
        $this->assertStatus(403, $this->sendAs(4, 'PATCH', '/api/polls/4', ['options' => [
            ['id' => 5, 'attributes' => ['answer' => 'Option 1', 'imageUrl' => 'http://localhost/assets/polls/pollImage-other.webp']],
            ['id' => 6, 'attributes' => ['answer' => 'Option 2']],
        ]]));
    }

    #[Test]
    public function reply_is_not_saved_with_an_image_of_a_poll_the_actor_cannot_edit()
    {
        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 4,
            'json'            => ['data' => [
                'attributes'    => ['content' => 'Reply', 'poll' => ['question' => 'Q', 'pollImage' => 'pollImage-other.webp', 'options' => self::options()]],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => 1]]],
            ]],
        ]));

        $this->assertStatus(403, $response);
        $this->assertSame(1, Post::query()->count());
    }

    #[Test]
    public function new_own_and_external_images_are_accepted()
    {
        foreach (['pollImage-new.webp', 'pollImage-own.webp', 'https://example.com/pollImage-other.webp', '', null] as $image) {
            $this->assertStatus(201, $this->sendAs(4, 'POST', '/api/polls', [
                'question' => 'Q', 'pollImage' => $image, 'options' => self::options($image),
            ]));
        }
    }

    #[Test]
    public function moderator_can_reuse_any_image()
    {
        $this->assertStatus(201, $this->sendAs(2, 'POST', '/api/polls', [
            'question' => 'Q', 'pollImage' => 'pollImage-other.webp', 'options' => self::options('pollOptionImage-other.webp'),
        ]));
    }

    #[Test]
    public function unchanged_shared_images_do_not_block_an_edit()
    {
        $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/1', [
            'question'  => 'Changed',
            'pollImage' => 'pollImage-shared.webp',
            'options'   => [
                ['id' => 1, 'attributes' => ['answer' => 'Option 1', 'imageUrl' => 'http://localhost/assets/polls/pollOptionImage-shared.webp']],
                ['id' => 2, 'attributes' => ['answer' => 'Option 2']],
            ],
        ]));
        $this->assertSame('Changed', Poll::find(1)->question);
        $this->assertSame('pollOptionImage-shared.webp', PollOption::find(1)->image_url);
    }

    #[Test]
    public function replacing_images_deletes_only_files_no_longer_in_use()
    {
        $edit = fn (int $first, int $second) => [
            'pollImage' => 'pollImage-new.webp',
            'options'   => [
                ['id' => $first, 'attributes' => ['answer' => 'Option 1', 'imageUrl' => 'pollImage-new.webp']],
                ['id' => $second, 'attributes' => ['answer' => 'Option 2']],
            ],
        ];

        $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/1', $edit(1, 2)));
        $this->assertTrue($this->disk()->exists('pollImage-shared.webp'));
        $this->assertTrue($this->disk()->exists('pollOptionImage-shared.webp'));

        $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/4', $edit(5, 6)));
        $this->assertFalse($this->disk()->exists('pollImage-own.webp'));
        $this->assertFalse($this->disk()->exists('pollOptionImage-own.webp'));
    }

    #[Test]
    public function removing_an_option_deletes_only_files_no_longer_in_use()
    {
        $options = ['options' => [
            ['attributes' => ['answer' => 'New 1']],
            ['attributes' => ['answer' => 'New 2']],
        ]];

        $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/1', $options));
        $this->assertTrue($this->disk()->exists('pollOptionImage-shared.webp'));

        $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/4', $options));
        $this->assertFalse($this->disk()->exists('pollOptionImage-own.webp'));
    }

    #[Test]
    public function deleting_a_poll_deletes_only_files_no_longer_in_use()
    {
        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/1'));
        $this->assertTrue($this->disk()->exists('pollImage-shared.webp'));
        $this->assertTrue($this->disk()->exists('pollOptionImage-shared.webp'));

        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/4'));
        $this->assertFalse($this->disk()->exists('pollImage-own.webp'));
    }

    #[Test]
    public function clearing_images_deletes_only_files_no_longer_in_use()
    {
        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/pollImage/1'));
        $this->assertTrue($this->disk()->exists('pollImage-shared.webp'));
        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/pollOptionImage/1'));
        $this->assertTrue($this->disk()->exists('pollOptionImage-shared.webp'));

        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/pollImage/4'));
        $this->assertFalse($this->disk()->exists('pollImage-own.webp'));
        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/pollOptionImage/5'));
        $this->assertFalse($this->disk()->exists('pollOptionImage-own.webp'));
    }

    #[Test]
    public function images_resent_or_moved_in_one_edit_are_kept()
    {
        // The composer resends options without ids when a draft is saved twice.
        $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/4', ['options' => [
            ['attributes' => ['answer' => 'Option 1', 'imageUrl' => 'pollOptionImage-own.webp']],
            ['attributes' => ['answer' => 'Option 2']],
        ]]));
        $this->assertTrue($this->disk()->exists('pollOptionImage-own.webp'));

        [$first, $second] = PollOption::where('poll_id', 4)->orderBy('id')->pluck('id')->all();

        $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/4', ['pollImage' => 'pollOptionImage-own.webp', 'options' => [
            ['id' => $first, 'attributes' => ['answer' => 'Option 1']],
            ['id' => $second, 'attributes' => ['answer' => 'Option 2', 'imageUrl' => 'pollImage-own.webp']],
        ]]));
        $this->assertTrue($this->disk()->exists('pollImage-own.webp'));
        $this->assertTrue($this->disk()->exists('pollOptionImage-own.webp'));
    }

    #[Test]
    public function external_option_images_are_kept_as_they_are()
    {
        $url = 'https://example.com/pollImage-other.webp';

        foreach ([1, 2] as $edit) {
            $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/4', ['options' => [
                ['id' => 5, 'attributes' => ['answer' => 'Option 1', 'imageUrl' => $url]],
                ['id' => 6, 'attributes' => ['answer' => 'Option 2']],
            ]]));
            $this->assertSame($url, PollOption::find(5)->image_url);
        }
    }

    public static function storedNameProvider(): array
    {
        return [
            'another spelling of the path' => ['./pollImage-other.webp', 'pollImage-other.webp'],
            'variant name'                 => ['pollImage-other@2x.webp', 'pollImage-other@2x.webp'],
        ];
    }

    #[Test]
    #[DataProvider('storedNameProvider')]
    public function names_stored_before_they_were_checked_do_not_delete_other_files(string $stored, string $file)
    {
        $this->app();
        Poll::whereKey(4)->update(['image' => $stored]);

        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/4'));
        $this->assertTrue($this->disk()->exists($file));
    }

    #[Test]
    public function poll_with_an_unreadable_stored_name_can_still_be_shown()
    {
        $this->app();
        Poll::whereKey(4)->update(['image' => '..']);

        $this->assertStatus(200, $this->sendAs(4, 'GET', '/api/polls/4'));
    }

    #[Test]
    public function reusing_an_image_of_many_discussion_polls_loads_their_discussions_once()
    {
        $this->extension('flarum-tags');
        $this->app();

        foreach (range(1, 8) as $i) {
            $discussion = Discussion::query()->insertGetId(['title' => "D$i", 'slug' => "d$i", 'created_at' => '2021-01-01 00:00:00', 'comment_count' => 1]);
            $post = Post::query()->insertGetId(['user_id' => 4, 'discussion_id' => $discussion, 'number' => 1, 'created_at' => '2021-01-01 00:00:00', 'content' => '<t></t>', 'type' => 'comment']);
            Poll::query()->insert(['question' => 'Q', 'post_id' => $post, 'user_id' => 4, 'image' => 'pollImage-many.webp', 'settings' => '{}']);
        }

        $this->assertStatus(201, $this->sendAs(2, 'POST', '/api/polls', [
            'question' => 'Q', 'pollImage' => 'pollImage-many.webp', 'options' => self::options(),
        ]));
    }

    #[Test]
    public function deleting_by_name_keeps_an_image_in_use()
    {
        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/pollImage/name/pollImage-own.webp'));
        $this->assertTrue($this->disk()->exists('pollImage-own.webp'));

        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/pollImage/name/pollImage-new.webp'));
        $this->assertFalse($this->disk()->exists('pollImage-new.webp'));
    }

    private function uploadUrl(string $file): string
    {
        return $this->app()->getContainer()->make(PollImageUploader::class)->url($file);
    }

    #[Test]
    public function url_of_an_uploaded_image_counts_as_its_name()
    {
        $foreign = $this->uploadUrl('pollImage-other.webp');
        $own = $this->uploadUrl('pollImage-own.webp');

        $this->assertStatus(403, $this->sendAs(4, 'POST', '/api/polls', ['question' => 'Q', 'pollImage' => $foreign, 'options' => self::options()]));
        $this->assertStatus(403, $this->sendAs(4, 'POST', '/api/polls', ['question' => 'Q', 'options' => self::options($foreign)]));
        $this->assertStatus(403, $this->sendAs(4, 'PATCH', '/api/polls/4', ['pollImage' => $foreign]));

        $this->assertStatus(201, $this->sendAs(4, 'POST', '/api/polls', ['question' => 'Q', 'pollImage' => $own, 'options' => self::options($own)]));
        $poll = Poll::query()->latest('id')->first();
        $this->assertSame('pollImage-own.webp', $poll->image);
        $this->assertSame('pollImage-own.webp', $poll->options()->orderBy('id')->value('image_url'));
    }

    public static function otherReferenceProvider(): array
    {
        return [
            'full URL'     => [true, 'pollImage-own.webp'],
            'variant name' => [false, 'pollImage-own@2x.webp'],
        ];
    }

    #[Test]
    #[DataProvider('otherReferenceProvider')]
    public function files_stored_under_another_reference_count_as_used(bool $asUrl, string $file)
    {
        $this->app();
        PollOption::whereKey(4)->update(['image_url' => $asUrl ? $this->uploadUrl($file) : $file]);
        $this->disk()->put($file, 'image');

        $this->assertStatus(204, $this->sendAs(4, 'DELETE', '/api/polls/4'));
        $this->assertTrue($this->disk()->exists($file));

        $this->disk()->delete($file);
    }

    public static function storedOptionImageProvider(): array
    {
        return [
            'URL of an upload another user uses' => ['url', 'pollImage-other.webp'],
            'name that makes no valid URL'       => ['name', 'old imagé.png'],
            'external URL named like an own one' => ['external', 'https://example.com/pollImage-own.webp'],
        ];
    }

    #[Test]
    #[DataProvider('storedOptionImageProvider')]
    public function stored_option_images_survive_an_edit(string $type, string $image)
    {
        $this->app();
        $stored = $type === 'url' ? $this->uploadUrl($image) : $image;
        $sent = $type === 'name' ? $this->uploadUrl($image) : $stored;
        PollOption::whereKey(5)->update(['image_url' => $stored]);

        $this->assertStatus(200, $this->sendAs(4, 'PATCH', '/api/polls/4', ['pollImage' => 'pollImage-own.webp', 'options' => [
            ['id' => 5, 'attributes' => ['answer' => 'Option 1', 'imageUrl' => $sent]],
            ['id' => 6, 'attributes' => ['answer' => 'Option 2']],
        ]]));
        $this->assertSame($stored, PollOption::find(5)->image_url);
    }

    #[Test]
    public function edit_with_an_invalid_option_changes_nothing()
    {
        $this->assertStatus(422, $this->sendAs(4, 'PATCH', '/api/polls/4', ['question' => 'Changed', 'options' => [
            ['attributes' => ['answer' => 'New 1']],
            ['attributes' => ['answer' => 'New 2', 'imageUrl' => 'https://example.com/'.str_repeat('a', 255)]],
        ]]));
        $this->assertSame('Owned by user 4', Poll::find(4)->question);
        $this->assertSame([5, 6], PollOption::where('poll_id', 4)->orderBy('id')->pluck('id')->all());
    }

    #[Test]
    public function deleting_by_name_checks_every_poll_using_the_image()
    {
        foreach (['pollImage-shared.webp' => 403, 'pollImage-other@2x.webp' => 422, 'pollOptionImage-other.webp' => 403] as $file => $status) {
            $this->assertStatus($status, $this->sendAs(4, 'DELETE', '/api/polls/pollImage/name/'.$file));
            $this->assertTrue($this->disk()->exists($file));
        }
    }
}
