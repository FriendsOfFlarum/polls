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
use Flarum\Post\CommentPost;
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
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

class DeletePollImagesWithPollTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const IMAGES = ['first', 'first-option', 'reply', 'reply-option', 'shared', 'global', 'global-option'];

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        $post = fn (int $id, int $discussion, int $number) => ['id' => $id, 'user_id' => 1, 'discussion_id' => $discussion, 'number' => $number, 'created_at' => '2021-01-01 00:00:00', 'content' => '<t><p>Post</p></t>', 'type' => 'comment'];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion 1', 'first_post_id' => 1, 'last_post_id' => 2, 'last_post_number' => 2, 'comment_count' => 2, 'participant_count' => 1, 'created_at' => '2021-01-01 00:00:00'],
                ['id' => 2, 'title' => 'Discussion 2', 'first_post_id' => 3, 'last_post_id' => 3, 'last_post_number' => 1, 'comment_count' => 1, 'participant_count' => 1, 'created_at' => '2021-01-01 00:00:00'],
            ],
            Post::class => [$post(1, 1, 1), $post(2, 1, 2), $post(3, 2, 1)],
            Poll::class => [
                ['id' => 1, 'question' => 'First post', 'post_id' => 1, 'user_id' => 1, 'image' => 'first.webp', 'settings' => []],
                ['id' => 2, 'question' => 'Reply', 'post_id' => 2, 'user_id' => 1, 'image' => 'reply.webp', 'settings' => []],
                ['id' => 3, 'question' => 'Other discussion', 'post_id' => 3, 'user_id' => 1, 'image' => 'shared.webp', 'settings' => []],
                ['id' => 4, 'question' => 'Global', 'user_id' => 1, 'image' => 'global.webp', 'settings' => []],
                ['id' => 5, 'question' => 'Global without an image', 'user_id' => 1, 'settings' => []],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'A', 'poll_id' => 1, 'image_url' => 'first-option.webp'],
                ['id' => 2, 'answer' => 'A', 'poll_id' => 2, 'image_url' => 'reply-option.webp'],
                ['id' => 3, 'answer' => 'B', 'poll_id' => 2, 'image_url' => 'shared.webp'],
                ['id' => 4, 'answer' => 'A', 'poll_id' => 4, 'image_url' => 'global-option.webp'],
                ['id' => 5, 'answer' => 'B', 'poll_id' => 4, 'image_url' => 'shared.webp'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->disk()->delete(array_map(fn (string $image) => $image.'.webp', self::IMAGES));

        parent::tearDown();
    }

    private function disk(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('fof-polls');
    }

    private function assertImagesDeletedBy(callable $delete, array $polls, array $deleted): void
    {
        foreach (self::IMAGES as $image) {
            $this->disk()->put($image.'.webp', 'image');
        }

        $delete();

        $remaining = array_filter(self::IMAGES, fn (string $image) => $this->disk()->exists($image.'.webp'));

        $this->assertSame($deleted, array_values(array_diff(self::IMAGES, $remaining)));
        $this->assertSame(0, Poll::query()->whereIn('id', $polls)->count());
        $this->assertSame(0, PollOption::query()->whereIn('poll_id', $polls)->count());
        $this->assertSame(5 - count($polls), Poll::query()->count());
    }

    public static function endpointProvider(): array
    {
        return [
            'poll'       => ['/api/polls/4', [4], ['global', 'global-option']],
            'post'       => ['/api/posts/2', [2], ['reply', 'reply-option']],
            'discussion' => ['/api/discussions/1', [1, 2], ['first', 'first-option', 'reply', 'reply-option']],
        ];
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function deleting_through_the_api_deletes_images_no_longer_in_use(string $path, array $polls, array $deleted)
    {
        $this->assertImagesDeletedBy(function () use ($path) {
            $response = $this->send($this->request('DELETE', $path, ['authenticatedAs' => 1]));
            $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        }, $polls, $deleted);
    }

    #[Test]
    public function deleting_models_deletes_images_no_longer_in_use()
    {
        $this->app();

        $this->assertImagesDeletedBy(fn () => CommentPost::findOrFail(2)->delete(), [2], ['reply', 'reply-option']);
        $this->assertImagesDeletedBy(fn () => Discussion::findOrFail(1)->delete(), [1, 2], ['first', 'first-option']);
    }

    #[Test]
    public function an_image_stored_as_its_full_url_is_deleted()
    {
        $this->app();
        Poll::query()->whereKey(4)->update(['image' => $this->disk()->url('global.webp')]);

        $this->assertImagesDeletedBy(fn () => Poll::findOrFail(4)->delete(), [4], ['global', 'global-option']);
    }

    #[Test]
    public function polls_of_a_post_type_that_is_not_registered_are_included()
    {
        $this->app();
        Post::query()->whereKey(2)->update(['type' => 'fromDisabledExtension']);

        $this->assertImagesDeletedBy(fn () => Discussion::findOrFail(1)->delete(), [1, 2], ['first', 'first-option', 'reply', 'reply-option']);
    }

    #[Test]
    public function a_delete_that_is_cancelled_keeps_everything()
    {
        $this->app()->getContainer()->make('events')->listen('eloquent.deleting: '.Poll::class, fn () => false);

        $this->assertImagesDeletedBy(fn () => $this->assertFalse(Poll::findOrFail(4)->delete()), [], []);
        $this->assertSame(2, PollOption::query()->where('poll_id', 4)->count());
    }

    #[Test]
    public function deleting_a_post_loaded_without_its_id_keeps_global_polls()
    {
        $this->app();

        $this->assertImagesDeletedBy(fn () => CommentPost::query()->select('type')->firstOrFail()->delete(), [], []);
    }

    public static function modelProvider(): array
    {
        return [
            'poll' => [Poll::class, 4],
            'post' => [CommentPost::class, 2],
        ];
    }

    #[Test]
    #[DataProvider('modelProvider')]
    public function a_delete_that_is_rolled_back_keeps_the_images(string $model, int $id)
    {
        $this->app();

        $this->assertImagesDeletedBy(function () use ($model, $id) {
            $this->database()->beginTransaction();
            $model::findOrFail($id)->delete();
            $this->database()->rollBack();
        }, [], []);
    }

    #[Test]
    #[TestWith(['/api/polls/4', [4]])]
    #[TestWith(['/api/posts/2', [2]])]
    #[TestWith(['/api/discussions/1', [1, 2]])]
    public function a_storage_failure_does_not_stop_the_delete(string $path, array $polls)
    {
        $uploader = $this->createMock(PollImageUploader::class);
        $uploader->expects($this->once())->method('deleteUnused')->willThrowException(new RuntimeException('Disk unavailable'));
        $this->app()->getContainer()->instance(PollImageUploader::class, $uploader);

        $this->assertImagesDeletedBy(function () use ($path) {
            $response = $this->send($this->request('DELETE', $path, ['authenticatedAs' => 1]));
            $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        }, $polls, []);
    }

    #[Test]
    public function clearing_the_image_of_a_poll_without_one_does_nothing()
    {
        $response = $this->send($this->request('DELETE', '/api/polls/pollImage/5', ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
    }
}
