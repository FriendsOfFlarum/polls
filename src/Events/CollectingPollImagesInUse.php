<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Events;

/**
 * Dispatched before unused images are deleted, for extensions that store poll
 * images outside the polls themselves.
 */
class CollectingPollImagesInUse
{
    /** @var array<string, true> */
    protected array $names = [];

    /**
     * Keep every uploaded image this text mentions: a file name, a URL in any
     * form, or a whole document such as JSON.
     */
    public function keep(string $text): void
    {
        foreach ($this->namesIn($text) as $name) {
            $this->names[$name] = true;
        }
    }

    public function isInUse(string $file): bool
    {
        return array_intersect_key(array_flip($this->namesIn($file)), $this->names) !== [];
    }

    /**
     * Without variant and extension, so that one mention keeps all the files of
     * an image.
     *
     * @return string[]
     */
    protected function namesIn(string $text): array
    {
        preg_match_all('/poll(?:option)?image-[a-z0-9]{8}/', strtolower(rawurldecode($text)), $matches);

        return $matches[0];
    }
}
