<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Api\Controllers;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use FoF\Polls\Events\PollImageDeleting;
use FoF\Polls\PollImageAuthorizer;
use FoF\Polls\PollImageUploader;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class DeletePollImageByNameController implements RequestHandlerInterface
{
    public function __construct(
        protected PollImageUploader $uploader,
        protected Dispatcher $events,
        protected PollImageAuthorizer $images,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $fileName = Arr::get($request->getQueryParams(), 'fileName');

        $actor->assertCan('uploadPollImages');

        if (!is_string($fileName) || !$this->uploader->isFileName($fileName)) {
            throw new ValidationException(['fileName' => 'This is not the name of an uploaded file.']);
        }

        // The client uses this to clean up an image it uploaded for a poll that
        // was never saved, so the name usually belongs to no poll yet.
        $this->images->assertCanUse($actor, ['fileName' => $fileName]);

        $this->events->dispatch(
            new PollImageDeleting($fileName, $actor)
        );

        $this->uploader->deleteUnused([$fileName]);

        return new EmptyResponse(204);
    }
}
