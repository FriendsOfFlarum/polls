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
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface as Request;
use Tobyz\JsonApiServer\Exception\ResourceNotFoundException;

class PollPage
{
    protected string $setting = 'fof-polls.enableGlobalPolls';
    protected string $resource = 'polls';
    protected string $route = 'fof.poll.view';
    protected string $titleAttribute = 'question';

    public function __construct(
        protected Client $api,
        protected SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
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

        $apiDocument = json_decode($response->getBody());

        $document->title = $apiDocument->data->attributes->{$this->titleAttribute};
        $document->canonicalUrl = $this->url->to('forum')->route($this->route, ['id' => $apiDocument->data->id]);
        $document->payload['apiDocument'] = $apiDocument;

        return $document;
    }
}
