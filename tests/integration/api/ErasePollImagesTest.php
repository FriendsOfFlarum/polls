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
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class ErasePollImagesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const IMAGES = ['erased.webp', 'erased-option.webp', 'other.webp', 'shared.webp', 'global.webp'];

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr', 'fof-polls');

        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);
        $this->setting('flarum-gdpr.allow-anonymization', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion', 'user_id' => 1, 'first_post_id' => 1, 'last_post_id' => 2, 'last_post_number' => 2, 'comment_count' => 2, 'participant_count' => 2, 'created_at' => '2021-01-01 00:00:00'],
            ],
            Post::class => [
                ['id' => 1, 'user_id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => '2021-01-01 00:00:00', 'content' => '<t><p>Post</p></t>', 'type' => 'comment'],
                ['id' => 2, 'user_id' => 2, 'discussion_id' => 1, 'number' => 2, 'created_at' => '2021-01-01 00:00:00', 'content' => '<t><p>Post</p></t>', 'type' => 'comment'],
            ],
            Poll::class => [
                ['id' => 1, 'question' => 'Other', 'post_id' => 1, 'user_id' => 1, 'image' => 'other.webp', 'settings' => []],
                ['id' => 2, 'question' => 'Erased', 'post_id' => 2, 'user_id' => 2, 'image' => 'erased.webp', 'settings' => []],
                ['id' => 3, 'question' => 'Global', 'user_id' => 2, 'image' => 'global.webp', 'settings' => []],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'A', 'poll_id' => 1, 'image_url' => 'shared.webp'],
                ['id' => 2, 'answer' => 'A', 'poll_id' => 2, 'image_url' => 'erased-option.webp'],
                ['id' => 3, 'answer' => 'B', 'poll_id' => 2, 'image_url' => 'shared.webp'],
            ],
            ErasureRequest::class => [
                ['id' => 1, 'user_id' => 2, 'status' => ErasureRequest::STATUS_USER_CONFIRMED, 'verification_token' => 'token', 'created_at' => '2021-01-01 00:00:00', 'user_confirmed_at' => '2021-01-01 00:00:00'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->disk()->delete(self::IMAGES);

        parent::tearDown();
    }

    private function disk(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('fof-polls');
    }

    public static function modeProvider(): array
    {
        return [
            // A global poll belongs to no post, so it outlives its author.
            'deletion'      => [ErasureRequest::MODE_DELETION, [1, 3], ['other.webp', 'shared.webp', 'global.webp']],
            'anonymization' => [ErasureRequest::MODE_ANONYMIZATION, [1, 2, 3], self::IMAGES],
        ];
    }

    #[Test]
    #[DataProvider('modeProvider')]
    public function erasing_a_user_deletes_only_the_images_of_polls_that_go_with_their_posts(string $mode, array $polls, array $images)
    {
        $container = $this->app()->getContainer();

        foreach (self::IMAGES as $image) {
            $this->disk()->put($image, 'image');
        }

        $request = ErasureRequest::findOrFail(1);
        $request->forceFill(['status' => ErasureRequest::STATUS_PROCESSING, 'processed_mode' => $mode, 'processed_by' => 1])->save();

        $container->call([new ErasureJob($request), 'handle']);

        $this->assertSame($polls, Poll::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame($images, array_values(array_filter(self::IMAGES, fn (string $image) => $this->disk()->exists($image))));
    }

    #[Test]
    public function a_failed_clean_up_does_not_stop_the_erasure()
    {
        $container = $this->app()->getContainer();

        $erased = false;
        $container->make('events')->listen(Erased::class, function () use (&$erased) {
            $erased = true;
        });

        $failed = false;
        $this->database()->listen(function (QueryExecuted $query) use (&$failed) {
            if (preg_match('/^delete from \S*poll_options/', $query->sql)) {
                $failed = true;

                throw new RuntimeException('Connection lost');
            }
        });

        $request = ErasureRequest::findOrFail(1);
        $request->forceFill(['status' => ErasureRequest::STATUS_PROCESSING, 'processed_mode' => ErasureRequest::MODE_DELETION, 'processed_by' => 1])->save();

        $container->call([new ErasureJob($request), 'handle']);

        $this->assertTrue($failed);
        $this->assertTrue($erased);
    }
}
