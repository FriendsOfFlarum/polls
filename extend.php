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

use Flarum\Api\Context;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Event\Saving as PostSaving;
use Flarum\Post\Post;
use Flarum\Settings\Event\Saved as SettingsSaved;
use FoF\Polls\Api\Controllers;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/resources/less/forum.less')
        ->route('/polls', 'fof.polls.showcase')
        ->route('/polls/all', 'fof.polls.list', Content\PollsDirectory::class)
        ->route('/polls/view/{id}', 'fof.poll.view')
        ->route('/polls/composer', 'fof.polls.composer')
        ->jsDirectory(__DIR__.'/js/dist/forum'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/resources/less/admin.less'),

    new Extend\Locales(__DIR__.'/resources/locale'),

    // Image upload/delete routes (non-JSON:API endpoints)
    (new Extend\Routes('api'))
        ->post('/polls/pollImage', 'fof.polls.upload-image', Controllers\UploadPollImageController::class)
        ->delete('/polls/pollImage/name/{fileName}', 'fof.polls.delete-image-name', Controllers\DeletePollImageByNameController::class)
        ->post('/polls/pollImage/{pollId:\d+}', 'fof.polls.upload-image-poll', Controllers\UploadPollImageController::class)
        ->delete('/polls/pollImage/{pollId:\d+}', 'fof.polls.delete-image-poll', Controllers\DeletePollImageController::class)
        ->post('/polls/pollOptionImage', 'fof.polls.upload-option-image-option', Controllers\UploadPollOptionImageController::class)
        ->delete('/polls/pollOptionImage/name/{fileName}', 'fof.polls.delete-option-image-name', Controllers\DeletePollImageByNameController::class)
        ->post('/polls/pollOptionImage/{optionId:\d+}', 'fof.polls.upload-option-image', Controllers\UploadPollOptionImageController::class)
        ->delete('/polls/pollOptionImage/{optionId:\d+}', 'fof.polls.delete-option-image', Controllers\DeletePollOptionImageController::class),

    (new Extend\Event())
        ->listen(SettingsSaved::class, Listeners\ClearFormatterCache::class)
        ->listen(Events\CollectingPollImagesInUse::class, Listeners\KeepImagesInDrafts::class),

    (new Extend\Middleware('api'))
        ->add(Api\Middleware\SetPollViewer::class),

    // Add poll-related attributes to Forum resource (always loaded)
    (new Extend\ApiResource(Resource\ForumResource::class))
        ->fields(function () {
            return [
                Schema\Boolean::make('canStartGlobalPolls')
                    ->get(fn ($forum, Context $context) => $context->getActor()->can('startGlobalPoll')),
                Schema\Boolean::make('canUploadPollImages')
                    ->get(fn ($forum, Context $context) => $context->getActor()->can('uploadPollImages')),
                Schema\Boolean::make('canStartPollGroup')
                    ->get(function ($forum, Context $context) {
                        $settings = resolve(\Flarum\Settings\SettingsRepositoryInterface::class);

                        return (bool) $settings->get('fof-polls.enablePollGroups', false) && $context->getActor()->can('startPollGroup');
                    }),
                Schema\Boolean::make('canViewPollGroups')
                    ->get(function ($forum, Context $context) {
                        $settings = resolve(\Flarum\Settings\SettingsRepositoryInterface::class);

                        return (bool) $settings->get('fof-polls.enablePollGroups', false) && $context->getActor()->can('viewPollGroups');
                    }),
            ];
        }),

    (new Extend\Console())
        ->command(Console\RefreshVoteCountCommand::class)
        ->command(Console\ConvertPollImagesCommand::class)
        ->command(Console\DeleteUnusedImagesCommand::class)
        ->command(Console\PublishScheduledPollsCommand::class)
        ->schedule(Console\PublishScheduledPollsCommand::class, Console\PublishScheduledPollsSchedule::class),

    (new Extend\Policy())
        ->modelPolicy(Poll::class, Access\PollPolicy::class),

    (new Extend\Settings())
        ->default('fof-polls.maxOptions', 10)
        ->default('fof-polls.optionsColorBlend', true)
        ->default('fof-polls.directory-default-sort', '-createdAt')
        ->default('fof-polls.enableDiscussionPolls', true)
        ->default('fof-polls.enableGlobalPolls', false)
        ->default('fof-polls.image_height', 250)
        ->default('fof-polls.image_width', 250)
        ->default('fof-polls.maxImageUploadSize', 10240)
        ->serializeToForum('discussionPollsEnabled', 'fof-polls.enableDiscussionPolls', 'boolval')
        ->serializeToForum('pollsDirectoryDefaultSort', 'fof-polls.directory-default-sort', 'strval')
        ->serializeToForum('globalPollsEnabled', 'fof-polls.enableGlobalPolls', 'boolval')
        ->serializeToForum('pollGroupsEnabled', 'fof-polls.enablePollGroups', 'boolval')
        ->serializeToForum('pollMaxOptions', 'fof-polls.maxOptions', 'intval')
        ->registerLessConfigVar('fof-polls-options-color-blend', 'fof-polls.optionsColorBlend', function ($value) {
            return $value ? 'true' : 'false';
        }),

    (new Extend\ModelVisibility(Poll::class))
        ->scope(Access\ScopePollVisibility::class),

    (new Extend\ModelVisibility(PollGroup::class))
        ->scope(Access\ScopePollGroupVisibility::class),

    (new Extend\View())
        ->namespace('fof-polls', __DIR__.'/resources/views'),

    (new Extend\Filesystem())
        ->disk('fof-polls', PollImageDisk::class),

    (new Extend\ServiceProvider())
        ->register(PollCleanupServiceProvider::class),

    // Resources (always registered — endpoints within handle their own access control)
    new Extend\ApiResource(Api\Resource\PollResource::class),
    new Extend\ApiResource(Api\Resource\PollOptionResource::class),
    new Extend\ApiResource(Api\Resource\PollVoteResource::class),
    new Extend\ApiResource(Api\Resource\PollGroupResource::class),

    // Search drivers
    (new Extend\SearchDriver(\Flarum\Search\Database\DatabaseSearchDriver::class))
        ->addSearcher(Poll::class, Filter\GlobalPollSearcher::class)
        ->addFilter(Filter\GlobalPollSearcher::class, Filter\PollIsEndedFilter::class)
        ->addFilter(Filter\GlobalPollSearcher::class, Filter\PollIsDraftFilter::class)
        ->addSearcher(PollGroup::class, Filter\PollGroupSearcher::class)
        ->addFilter(Filter\PollGroupSearcher::class, Filter\PollGroupHasPollsFilter::class),

    (new Extend\Conditional())
        // Discussion-based polls
        ->whenSetting('fof-polls.enableDiscussionPolls', true, function () {
            return [
                // chaperone(): a poll's `post` is the post it was loaded
                // through, so the policies reading poll.post.discussion find
                // both in memory instead of fetching them per poll.
                // orderBy(): without it, PostgreSQL moves a poll that gets a vote.
                (new Extend\Model(Post::class))
                    ->relationship('polls', fn (Post $post) => $post->hasMany(Poll::class, 'post_id', 'id')->chaperone('post')->orderBy('id')),

                (new Extend\Model(Discussion::class))
                    ->hasMany('polls', Poll::class, 'post_id', 'first_post_id'),

                (new Extend\Event())
                    ->listen(PostSaving::class, Listeners\SavePollsToDatabase::class),

                (new Extend\ApiResource(Resource\DiscussionResource::class))
                    ->fields(fn () => [
                        Schema\Boolean::make('hasPoll')
                            ->get(Api\DiscussionHasPoll::get(...)),
                        Schema\Boolean::make('canStartPoll')
                            ->get(fn (Discussion $discussion, Context $context) => $context->getActor()->can('polls.start', $discussion)),
                        Schema\Arr::make('poll')
                            ->writableOnCreate()
                            ->visible(false)
                            ->set(function (Discussion $discussion, ?array $value) {
                                Listeners\SavePollsToDatabase::$pendingPollData = $value;
                            }),
                    ])
                    ->endpoint('index', function ($endpoint) {
                        return $endpoint
                            // Batch-load the first post's polls for every discussion in the
                            // page in a single query. Without this, serializing the
                            // `firstPost.polls` include resolves the relation one post at a
                            // time, producing an N+1 on the discussion list (issue #124).
                            // Poll visibility is still enforced: the discussion list only
                            // contains discussions (and therefore first posts) the actor can
                            // already see, and discussion-scoped polls inherit that post's
                            // visibility (see Access\ScopePollVisibility).
                            // No default include: the list UI reads only
                            // hasPoll, and including firstPost.polls forced
                            // every first post to be fully serialized and ran
                            // every poll's policy attributes — one lazy post
                            // fetch per poll. Explicit includers get complete,
                            // batch-loaded polls (see Api\PollEagerLoads),
                            // only when the polls themselves are included.
                            ->eagerLoadWhenIncluded(['firstPost' => ['firstPost.discussion']] + Api\PollEagerLoads::under('firstPost.polls'));
                    })
                    ->endpoint('show', function ($endpoint) {
                        return $endpoint
                            ->addDefaultInclude([
                                'firstPost.polls', 'firstPost.polls.options', 'firstPost.polls.myVotes', 'firstPost.polls.myVotes.option',
                            ])
                            ->eagerLoadWhenIncluded(Api\PollEagerLoads::under('firstPost.polls'));
                    }),

                (new Extend\ApiResource(Resource\PostResource::class))
                    ->fields(fn () => [
                        Schema\Boolean::make('canStartPoll')
                            ->get(fn (Post $post, Context $context) => $context->getActor()->can('startPoll', $post)),
                        Schema\Arr::make('poll')
                            ->writableOnCreate()
                            ->visible(false)
                            ->set(fn () => null),
                        Schema\Relationship\ToMany::make('polls')
                            ->includable()
                            ->type('polls'),
                    ])
                    ->endpoint(['create', 'index', 'show'], function ($endpoint) {
                        return $endpoint
                            ->addDefaultInclude([
                                'polls', 'polls.options', 'polls.myVotes', 'polls.myVotes.option',
                            ])
                            ->eagerLoadWhenIncluded(Api\PollEagerLoads::under('polls'));
                    }),

                (new Extend\ApiResource(Resource\ForumResource::class))
                    ->fields(fn () => [
                        Schema\Boolean::make('canStartPolls')
                            ->get(fn ($forum, Context $context) => $context->getActor()->can('discussion.polls.start')),
                    ]),

                (new Extend\Policy())
                    ->modelPolicy(Post::class, Access\PostPolicy::class),
            ];
        })
        // Poll groups
        ->when(new Extender\IsPollGroupEnabled(), function () {
            return [
                (new Extend\Policy())
                    ->modelPolicy(PollGroup::class, Access\PollGroupPolicy::class),

                (new Extend\Frontend('forum'))
                    ->route('/polls/groups/composer', 'fof.polls.groups.composer')
                    ->route('/polls/groups', 'fof.polls.groups.list')
                    ->route('/polls/groups/{id}', 'fof.polls.groups.view'),
            ];
        })
        // flarum/tags: its policy reads a discussion's tags on every permission
        // check, so a group's discussion polls load them with their discussions.
        ->whenExtensionEnabled('flarum-tags', fn () => [
            (new Extend\ApiResource(Api\Resource\PollGroupResource::class))
                ->endpoint(['index', 'show'], fn ($endpoint) => $endpoint->eagerLoadWhenIncluded(['polls' => ['polls.post.discussion.tags']])),
        ])
        // flarum/mcp learns the filters of a type from its searcher. Votes have
        // none and are only listed with a filter, so it could never list them.
        ->whenExtensionEnabled('flarum-mcp', fn () => [
            (new \Flarum\Mcp\Extend\Mcp())
                ->hide('poll_votes'),
        ])
        // flarum/gdpr
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            (new Extend\Event())
                ->listen(\Flarum\Gdpr\Events\Erasing::class, Listeners\CleanUpErasedPolls::class),
        ])
        // flarum/audit
        ->whenExtensionEnabled('flarum-audit', fn () => [
            (new \Flarum\Audit\Extend\Audit())
                ->listen(Events\PollWasCreated::class, 'poll.created', fn (Events\PollWasCreated $event) => Audit\Payloads::poll($event->poll))
                ->listen(Events\PollWasEdited::class, 'poll.updated', fn (Events\PollWasEdited $event) => Audit\Payloads::poll($event->poll))
                ->listen(Events\PollWasDeleted::class, 'poll.deleted', fn (Events\PollWasDeleted $event) => Audit\Payloads::poll($event->poll))
                ->listen(Events\PollWasPublished::class, 'poll.published', fn (Events\PollWasPublished $event) => Audit\Payloads::poll($event->poll))
                ->listen(Events\PollWasUnpublished::class, 'poll.unpublished', fn (Events\PollWasUnpublished $event) => Audit\Payloads::poll($event->poll))
                ->listen(Events\PollVotesChanged::class, 'poll.voted', fn (Events\PollVotesChanged $event) => Audit\Payloads::vote($event))
                ->listen(Events\SavedPollGroup::class, 'poll_group.created', fn (Events\SavedPollGroup $event) => $event->pollGroup->wasRecentlyCreated ? Audit\Payloads::pollGroup($event->pollGroup) : null)
                ->listen(Events\SavedPollGroup::class, 'poll_group.updated', fn (Events\SavedPollGroup $event) => $event->pollGroup->wasRecentlyCreated ? null : Audit\Payloads::pollGroup($event->pollGroup))
                ->listen(Events\DeletedPollGroup::class, 'poll_group.deleted', fn (Events\DeletedPollGroup $event) => Audit\Payloads::pollGroup($event->pollGroup)),
        ]),
];
