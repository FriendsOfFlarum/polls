<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Jobs;

use Flarum\Queue\AbstractJob;
use FoF\Polls\PollImageUploader;

class DeletePollImages extends AbstractJob
{
    /**
     * @param array<string|null> $images
     */
    public function __construct(
        protected array $images,
    ) {
        parent::__construct();
    }

    public function handle(PollImageUploader $uploader): void
    {
        $uploader->deleteUnused($this->images);
    }
}
