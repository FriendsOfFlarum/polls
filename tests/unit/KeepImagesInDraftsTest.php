<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Tests\unit;

use Flarum\Testing\unit\TestCase;
use FoF\Polls\Events\CollectingPollImagesInUse;
use FoF\Polls\Listeners\KeepImagesInDrafts;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\Test;

class KeepImagesInDraftsTest extends TestCase
{
    #[Test]
    public function it_keeps_the_images_of_drafts_only_where_the_table_exists()
    {
        $db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $event = new CollectingPollImagesInUse();

        (new KeepImagesInDrafts($db))->handle($event);
        $this->assertFalse($event->isInUse('pollImage-aaaaaaaa.webp'));

        $db->statement('create table drafts (id integer primary key, extra text)');
        $db->table('drafts')->insert([
            ['extra' => null],
            ['extra' => json_encode(['poll' => ['pollImage' => 'pollImage-aaaaaaaa.webp']])],
        ]);

        (new KeepImagesInDrafts($db))->handle($event);
        $this->assertTrue($event->isInUse('pollImage-aaaaaaaa.webp'));
        $this->assertFalse($event->isInUse('pollImage-bbbbbbbb.webp'));
    }
}
