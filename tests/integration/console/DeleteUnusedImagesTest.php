<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Tests\integration\console;

use Flarum\Testing\integration\ConsoleTestCase;
use FoF\Drafts\Draft;
use FoF\Polls\Console\DeleteUnusedImagesCommand;
use FoF\Polls\Events\CollectingPollImagesInUse;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use League\Flysystem\UnableToRetrieveMetadata;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;

class DeleteUnusedImagesTest extends ConsoleTestCase
{
    private const KEPT = [
        'pollImage-aaaaaaaa.webp',
        'pollImage-aaaaaaaa@2x.webp',
        'pollOptionImage-bbbbbbbb.webp',
        // Stored under the forum's old address, and with a query string.
        'pollImage-cccccccc.webp',
        'pollImage-dddddddd.webp',
        // Shown through an image proxy, and with a backslash path.
        'pollImage-gggggggg.webp',
        'pollImage-hhhhhhhh.webp',
        // Not uploads of this extension.
        'logo.png',
        'pollImage-custom.webp',
        'pollImage-99999999@2x.png',
    ];

    private const IN_DRAFT = ['pollImage-eeeeeeee.webp', 'pollOptionImage-ffffffff.webp'];

    private const UNUSED = [
        'pollImage-11111111.webp',
        'pollImage-11111111@2x.webp',
        'pollImage-11111111@3x.webp',
        'pollOptionImage-22222222.gif',
        'pollImage-33333333.png',
        // Its base file is already gone.
        'pollImage-44444444@2x.webp',
    ];

    private const RECENT = ['pollImage-55555555.webp'];

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-drafts', 'fof-polls');

        $this->prepareDatabase([
            Poll::class => [
                ['id' => 1, 'question' => 'Q1', 'user_id' => 1, 'image' => 'pollImage-aaaaaaaa.webp', 'settings' => []],
                ['id' => 2, 'question' => 'Q2', 'user_id' => 1, 'image' => 'http://old.example.com/assets/polls/pollImage-cccccccc.webp', 'settings' => []],
                ['id' => 3, 'question' => 'Q3', 'user_id' => 1, 'settings' => []],
            ],
            PollOption::class => [
                ['id' => 1, 'answer' => 'A', 'poll_id' => 1, 'image_url' => 'pollOptionImage-bbbbbbbb.webp'],
                ['id' => 2, 'answer' => 'B', 'poll_id' => 1, 'image_url' => 'https://example.com/pollImage-dddddddd.webp?v=2#top'],
                ['id' => 3, 'answer' => 'C', 'poll_id' => 2, 'image_url' => 'https://images.example.com/?url=https%3A%2F%2Fexample.com%2Fassets%2Fpolls%2FpollImage-gggggggg.webp&w=200'],
                ['id' => 4, 'answer' => 'D', 'poll_id' => 2, 'image_url' => '.\\pollImage-hhhhhhhh.webp'],
            ],
            Draft::class => [
                ['id' => 1, 'user_id' => 1, 'title' => 'Draft', 'content' => '', 'relationships' => '[]', 'updated_at' => '2021-01-01 00:00:00', 'extra' => json_encode(['poll' => ['question' => 'Q', 'pollImage' => 'pollImage-eeeeeeee.webp', 'options' => [['answer' => 'A', 'imageUrl' => 'pollOptionImage-ffffffff.webp']]]])],
                ['id' => 2, 'user_id' => 1, 'title' => 'Draft without a poll', 'content' => '', 'relationships' => '[]', 'updated_at' => '2021-01-01 00:00:00', 'extra' => json_encode(['tags' => [1]])],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->disk()->delete($this->allFiles());

        parent::tearDown();
    }

    private function disk(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('fof-polls');
    }

    private function allFiles(): array
    {
        return [...self::KEPT, ...self::IN_DRAFT, ...self::UNUSED, ...self::RECENT];
    }

    private function runWithFiles(array $options): string
    {
        foreach ($this->allFiles() as $file) {
            $this->disk()->put($file, 'image');

            if (!in_array($file, self::RECENT)) {
                touch($this->disk()->path($file), time() - 2 * 86400);
            }
        }

        return $this->runCommand(['command' => 'fof:polls:delete-unused-images'] + $options);
    }

    private function assertDeleted(array $files): void
    {
        $this->assertSame($files, array_values(array_filter($this->allFiles(), fn (string $file) => !$this->disk()->exists($file))));
    }

    private function assertLists(array $files, string $output): void
    {
        preg_match_all('/^\S+\.(?:webp|gif|png)$/m', $output, $matches);

        $this->assertEqualsCanonicalizing($files, $matches[0]);
    }

    #[Test]
    public function it_deletes_only_old_uploads_that_nothing_uses()
    {
        $output = $this->runWithFiles([]);

        $this->assertDeleted(self::UNUSED);
        $this->assertLists(self::UNUSED, $output);
        $this->assertStringContainsString('Deleted files: 6, Failed: 0', $output);
    }

    #[Test]
    public function a_dry_run_lists_the_files_without_deleting_them()
    {
        $output = $this->runWithFiles(['--dry-run' => true]);

        $this->assertDeleted([]);
        $this->assertLists(self::UNUSED, $output);
    }

    #[Test]
    public function the_age_limit_can_be_changed()
    {
        $this->runWithFiles(['--hours' => '72']);
        $this->assertDeleted([]);

        $this->runWithFiles(['--hours' => '0']);
        $this->assertDeleted([...self::UNUSED, ...self::RECENT]);
    }

    #[Test]
    #[TestWith(['soon'])]
    #[TestWith(['-1'])]
    #[TestWith(['99999999999999999999'])]
    public function an_invalid_age_limit_deletes_nothing(string $hours)
    {
        $output = $this->runWithFiles(['--hours' => $hours]);

        $this->assertStringContainsString('--hours must be a whole number', $output);
        $this->assertDeleted([]);
    }

    #[Test]
    public function an_image_put_to_use_during_the_run_is_kept()
    {
        $collections = 0;
        $this->app()->getContainer()->make('events')->listen(CollectingPollImagesInUse::class, function (CollectingPollImagesInUse $event) use (&$collections) {
            if (++$collections > 1) {
                $event->keep('pollImage-11111111.webp');
            }
        });

        $output = $this->runWithFiles([]);

        $this->assertDeleted(array_slice(self::UNUSED, 3));
        $this->assertStringContainsString('Deleted files: 3, Failed: 0', $output);
    }

    #[Test]
    public function files_that_cannot_be_deleted_or_read_are_reported()
    {
        $disk = $this->createStub(Filesystem::class);
        $disk->method('files')->willReturn(['pollImage-11111111.webp', 'pollImage-22222222.webp', 'pollImage-33333333.webp']);
        $disk->method('exists')->willReturnCallback(fn (string $file) => $file !== 'pollImage-33333333.webp');
        $disk->method('delete')->willReturn(false);
        $disk->method('lastModified')->willReturnCallback(
            fn (string $file) => $file === 'pollImage-11111111.webp' ? 0 : throw UnableToRetrieveMetadata::lastModified($file)
        );

        $factory = $this->createStub(Factory::class);
        $factory->method('disk')->willReturn($disk);

        $command = new DeleteUnusedImagesCommand($this->app()->getContainer()->make('events'), $factory);
        $command->setLaravel($this->app()->getContainer());
        $tester = new CommandTester($command);

        $this->assertSame(1, $tester->execute([]));
        $this->assertStringContainsString('Could not delete pollImage-11111111.webp', $tester->getDisplay());
        $this->assertStringContainsString('Could not read the date of pollImage-22222222.webp', $tester->getDisplay());
        $this->assertStringContainsString('Deleted files: 0, Failed: 2', $tester->getDisplay());
    }
}
