<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls;

use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\ValidationException;
use Flarum\User\User;

class PollImageAuthorizer
{
    public function __construct(protected PollImageUploader $uploader, protected ExtensionManager $extensions)
    {
    }

    /**
     * File names are public in poll payloads, so naming an uploaded image that
     * polls already use requires permission to edit each of those polls.
     *
     * @param array<string, mixed> $images Image values, keyed by the request path to report errors on.
     */
    public function assertCanUse(User $actor, array $images): void
    {
        $references = [];

        foreach ($images as $path => $image) {
            if (!is_string($image) || $image === '' || $this->uploader->isExternal($image)) {
                continue;
            }

            if (!$this->uploader->isFileName($image)) {
                throw new ValidationException([$path => 'The image must be a URL or the name of an uploaded file.']);
            }

            array_push($references, ...$this->uploader->references($image));
        }

        if (!$references) {
            return;
        }

        $polls = Poll::query()
            ->whereIn('image', $references)
            ->orWhereIn('id', PollOption::query()->select('poll_id')->whereIn('image_url', $references))
            ->with($this->policyRelations())
            ->get();

        foreach ($polls as $poll) {
            $actor->assertCan('edit', $poll);
        }
    }

    /**
     * What the poll and discussion policies read, so checking many polls does
     * not query it for each one.
     *
     * @return string[]
     */
    protected function policyRelations(): array
    {
        return $this->extensions->isEnabled('flarum-tags')
            ? ['post.discussion', 'post.discussion.tags']
            : ['post.discussion'];
    }
}
