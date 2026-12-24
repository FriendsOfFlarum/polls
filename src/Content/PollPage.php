<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Content;

use Flarum\Api\Client;
use Flarum\Frontend\Document;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface as Request;

class PollPage
{
    protected string $resource = 'polls';

    public function __construct(
        protected Client $api,
    ) {
    }

    public function __invoke(Document $document, Request $request): Document
    {
        $id = Arr::get($request->getQueryParams(), 'id');

        $document->payload['apiDocument'] = json_decode(
            json: $this->api
                ->withoutErrorHandling()
                ->withParentRequest($request)
                ->get("/$this->resource/$id")
                ->getBody(),
            associative: false,
        );

        return $document;
    }
}
