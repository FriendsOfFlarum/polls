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
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;

class ConvertPollImagesTest extends ConsoleTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-polls');

        $this->prepareDatabase([
            Poll::class => [
                ['id' => 1, 'question' => 'Q1', 'user_id' => 1, 'image' => 'pollImage-old.png', 'settings' => []],
                ['id' => 2, 'question' => 'Q2', 'user_id' => 1, 'image' => 'pollImage-old.png', 'settings' => []],
            ],
            PollOption::class => [
                ['id' => 2, 'answer' => 'B', 'poll_id' => 1, 'image_url' => '../unreadable.png'],
                ['id' => 1, 'answer' => 'A', 'poll_id' => 1, 'image_url' => 'pollImage-old.png'],
            ],
        ]);
    }

    private function disk(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('fof-polls');
    }

    #[Test]
    public function cleanup_converts_every_use_of_a_shared_image_before_deleting_it()
    {
        ob_start();
        imagepng(imagecreatetruecolor(10, 10));
        $this->disk()->put('pollImage-old.png', ob_get_clean());

        $this->runCommand(['command' => 'fof:polls:convert-images', '--cleanup' => true]);

        $converted = [...Poll::query()->pluck('image'), PollOption::find(1)->image_url];

        foreach ($converted as $name) {
            $this->assertStringEndsWith('.webp', $name);
            $this->assertTrue($this->disk()->exists($name));
        }

        $this->assertFalse($this->disk()->exists('pollImage-old.png'));

        $this->disk()->delete($converted);
    }
}
