<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Commands;

use Carbon\Carbon;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Polls\Events\PollOptionUpdated;
use FoF\Polls\Events\PollWasEdited;
use FoF\Polls\Events\SavingPollAttributes;
use FoF\Polls\Poll;
use FoF\Polls\PollImageAuthorizer;
use FoF\Polls\PollImageUploader;
use FoF\Polls\PollOption;
use FoF\Polls\PollRepository;
use FoF\Polls\Validators\PollOptionValidator;
use FoF\Polls\Validators\PollValidator;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EditPollHandler
{
    use PollGroupRelationTrait;

    public function __construct(
        protected PollRepository $polls,
        protected PollValidator $validator,
        protected PollOptionValidator $optionValidator,
        protected Dispatcher $events,
        protected SettingsRepositoryInterface $settings,
        protected PollImageUploader $uploader,
        protected PollImageAuthorizer $images,
        protected ConnectionInterface $db,
        protected TranslatorInterface $translator,
    ) {
    }

    public function handle(EditPoll $command): Poll
    {
        $poll = $this->polls->findOrFail($command->pollId, $command->actor);

        $command->actor->assertCan('edit', $poll);

        $attributes = (array) Arr::get($command->data, 'attributes');
        $options = collect((array) Arr::get($attributes, 'options', []));

        $this->validator->assertValid($attributes);

        $currentImages = $poll->options()->pluck('image_url')->push($poll->image)->all();
        $newImage = $this->storedImage(Arr::get($attributes, 'pollImage'), $currentImages);
        $optionsData = $options->map(fn ($option) => [
            'answer'   => Arr::get($option, 'attributes.answer'),
            'imageUrl' => $this->storedImage(Arr::get($option, 'attributes.imageUrl'), $currentImages),
        ]);

        $optionsData->each(fn (array $optionData) => $this->optionValidator->assertValid($optionData));
        $this->assertCanUseNewImages($command->actor, $currentImages, $newImage, $optionsData);

        if (isset($attributes['question'])) {
            $poll->question = $attributes['question'];
        }

        if (isset($attributes['subtitle'])) {
            $poll->subtitle = empty($attributes['subtitle']) ? null : $attributes['subtitle'];
        }

        if (isset($attributes['pollImage'])) {
            $poll->image = $newImage ?: null;
        }

        if (isset($attributes['imageAlt'])) {
            $poll->image_alt = empty($attributes['imageAlt']) ? null : $attributes['imageAlt'];
        }

        foreach (['publicPoll', 'allowMultipleVotes', 'hideVotes', 'allowChangeVote'] as $key) {
            if (isset($attributes[$key])) {
                $poll->settings[Str::snake($key)] = (bool) $attributes[$key];
            }
        }

        if (isset($attributes['maxVotes'])) {
            $maxVotes = (int) $attributes['maxVotes'];
            $poll->settings['max_votes'] = min(max($maxVotes, 0), $options->count());
        }

        if (isset($attributes['endDate'])) {
            $endDate = $attributes['endDate'];

            if (is_string($endDate)) {
                $date = Carbon::parse($endDate);

                if (!$poll->hasEnded() && $date->isFuture() && ($poll->isGlobal() || $poll->end_date === null || $poll->end_date->lessThanOrEqualTo($date))) {
                    $poll->end_date = $date->utc();
                }
            } elseif (is_bool($endDate) && !$endDate) {
                $poll->end_date = null;
            }
        }

        $this->setPollGroupRelationData($command->actor, $poll, $command->data);

        $this->events->dispatch(new SavingPollAttributes($command->actor, $poll, $attributes, $command->data));

        if ($poll->public_poll) {
            $this->saveAsPublic($poll);
        } else {
            $poll->save();
        }

        // remove options not passed if 2 or more are
        if ($options->isNotEmpty() && $options->count() >= 2) {
            $ids = $options->pluck('id')->whereNotNull()->toArray();

            // Their votes go with them.
            if ($poll->options()->whereNotIn('id', $ids)->delete()) {
                $poll->refreshVoteCount()->save();
            }
        }

        // update + add new options
        foreach ($options as $key => $opt) {
            $id = Arr::get($opt, 'id');

            /** @var PollOption $option */
            $option = $poll->options()->updateOrCreate([
                'id' => $id,
            ], [
                'answer'    => $optionsData[$key]['answer'],
                'image_url' => $optionsData[$key]['imageUrl'],
            ]);

            $this->events->dispatch(new PollOptionUpdated($option, $command->actor));
        }

        $this->events->dispatch(new PollWasEdited($command->actor, $poll, $command->data));

        // Only once every option is saved: one edit can move an image between them.
        $keptImages = $poll->options()->pluck('image_url')->push($poll->image)->all();
        $this->uploader->deleteUnused(array_diff($currentImages, $keptImages));

        return $poll;
    }

    /**
     * The people who voted in a private poll weren't told their choice would
     * be visible.
     *
     * @throws ValidationException
     */
    protected function saveAsPublic(Poll $poll): void
    {
        $this->db->transaction(function () use ($poll) {
            $this->polls->lock($poll->id);

            // Another edit can have made it private since $poll was loaded.
            $wasPublic = $this->polls->findOrFail($poll->id)->public_poll;

            if (!$wasPublic && $poll->votes()->exists()) {
                throw new ValidationException([
                    'publicPoll' => $this->translator->trans('fof-polls.forum.modal.public_poll_error'),
                ]);
            }

            $poll->save();
        });
    }

    protected function assertCanUseNewImages(User $actor, array $currentImages, mixed $pollImage, Collection $optionsData): void
    {
        $images = ['pollImage' => $pollImage];

        foreach ($optionsData as $key => $optionData) {
            $images["options/$key/attributes/imageUrl"] = $optionData['imageUrl'];
        }

        // The form resends every image, so ones the poll already has always pass.
        $this->images->assertCanUse($actor, array_filter($images, fn ($image) => !in_array($image, $currentImages, true)));
    }

    /**
     * The form resends an option's image as the URL computed from the stored
     * value, which has to be recognised as that value.
     */
    protected function storedImage(mixed $image, array $currentImages): mixed
    {
        foreach (array_filter($currentImages) as $current) {
            if ($image === $current || $image === $this->uploader->url($current)) {
                return $current;
            }
        }

        return $this->uploader->normalize($image);
    }
}
