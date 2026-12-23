<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Listeners;

use FoF\Polls\Events\CollectingPollImagesInUse;
use Illuminate\Database\ConnectionInterface;

/**
 * fof/drafts saves an unposted poll in its own table. Its drafts outlive the
 * extension being disabled, so this looks for the table, not the extension.
 */
class KeepImagesInDrafts
{
    public function __construct(
        protected ConnectionInterface $db,
    ) {
    }

    public function handle(CollectingPollImagesInUse $event): void
    {
        if (!$this->db->getSchemaBuilder()->hasColumn('drafts', 'extra')) {
            return;
        }

        $this->db->table('drafts')->whereNotNull('extra')->select(['id', 'extra'])
            ->eachById(function (object $draft) use ($event) {
                $event->keep($draft->extra);
            });
    }
}
