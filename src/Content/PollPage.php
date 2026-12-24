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
use Flarum\Http\Exception\RouteNotFoundException;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface as Request;
use Tobyz\JsonApiServer\Exception\ResourceNotFoundException;

class PollPage
{
    protected string $setting = 'fof-polls.enableGlobalPolls';
    protected string $resource = 'polls';

    public function __construct(
        protected Client $api,
        protected SettingsRepositoryInterface $settings,
    ) {
    }

    public function __invoke(Document $document, Request $request): Document
    {
        if (!$this->settings->get($this->setting)) {
            throw new RouteNotFoundException();
        }

        $id = Arr::get($request->getQueryParams(), 'id');

        try {
            $response = $this->api
                ->withoutErrorHandling()
                ->withParentRequest($request)
                ->get("/$this->resource/$id");
        } catch (ResourceNotFoundException) {
            throw new RouteNotFoundException();
        }

        $document->payload['apiDocument'] = json_decode($response->getBody());

        return $document;
    }
}
