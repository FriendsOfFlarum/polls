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
use Flarum\Post\PostRepository;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\PermissionDeniedException;
use FoF\Polls\Events\PollOptionCreated;
use FoF\Polls\Events\PollWasCreated;
use FoF\Polls\Events\SavingPollAttributes;
use FoF\Polls\Poll;
use FoF\Polls\PollImageAuthorizer;
use FoF\Polls\PollImageUploader;
use FoF\Polls\PollOption;
use FoF\Polls\Validators\PollOptionValidator;
use FoF\Polls\Validators\PollValidator;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException as LaravelValidationException;

class CreatePollHandler
{
    use PollGroupRelationTrait;

    public function __construct(protected PostRepository $posts, protected PollValidator $validator, protected PollOptionValidator $optionValidator, protected Dispatcher $events, protected SettingsRepositoryInterface $settings, protected PollImageAuthorizer $images, protected PollImageUploader $uploader)
    {
    }

    public function handle(CreatePoll $command): mixed
    {
        if ($command->post) {
            $command->actor->assertCan('startPoll', $command->post);
        } else {
            if (!$this->settings->get('fof-polls.enableGlobalPolls')) {
                throw new PermissionDeniedException('Global polls are not enabled');
            }

            $command->actor->assertCan('startGlobalPoll');
        }

        $attributes = Arr::get($command->data, 'attributes', []);

        $isDraft = (bool) Arr::get($attributes, 'isDraft', false);

        // Drafts are global-only.
        if ($isDraft && $command->post !== null) {
            throw new ValidationException([
                'isDraft' => 'Drafts are only supported for global polls.',
            ]);
        }

        // Ideally we would use some JSON:API relationship syntax, but it's just too complicated with Flarum to generate the correct JSON payload
        // Instead we just pass an array of option objects that are each a set of key-value pairs for the option attributes
        // This is also the same syntax that always used by EditPollHandler
        $rawOptionsData = Arr::get($attributes, 'options');
        $optionsData = [];

        if (is_array($rawOptionsData)) {
            foreach ($rawOptionsData as $index => $rawOptionData) {
                $optionsData[$index] = [
                    'answer'   => Arr::get($rawOptionData, 'answer'),
                    'imageUrl' => $this->uploader->normalize(Arr::get($rawOptionData, 'imageUrl')),
                ];
            }
        }

        // Ensure the required question rule also runs when the key is omitted.
        $this->validator->assertValid($attributes + ['question' => null]);

        foreach ($optionsData as $index => $optionData) {
            // It is guaranteed all keys exist in the array because $optionData is manually created above
            // This ensures every attribute will be validated (Flarum doesn't validate missing keys)
            try {
                $this->optionValidator->assertValid($optionData);
            } catch (LaravelValidationException $exception) {
                $messages = [];
                foreach ($exception->errors() as $field => $details) {
                    $messages["options/$index/$field"] = implode("\n", $details);
                }

                throw new ValidationException($messages);
            }
        }

        $pollImage = $this->uploader->normalize(Arr::get($attributes, 'pollImage'));
        $images = ['pollImage' => $pollImage];

        foreach ($optionsData as $index => $optionData) {
            $images["options/$index/imageUrl"] = $optionData['imageUrl'];
        }

        $this->images->assertCanUse($command->actor, $images);

        $this->setPollGroupRelationData($command->actor, null, $command->data);

        return ($command->savePollOn)(function () use ($optionsData, $attributes, $pollImage, $command, $isDraft) {
            $endDate = Arr::get($attributes, 'endDate');
            $carbonDate = Carbon::parse($endDate);

            if (!$carbonDate->isFuture()) {
                $carbonDate = null;
            }

            $poll = Poll::build(
                Arr::get($attributes, 'question'),
                $command->post ? $command->post->id : null,
                $command->actor->id,
                $carbonDate != null ? $carbonDate->utc() : null,
                Arr::get($attributes, 'publicPoll'),
                Arr::get($attributes, 'allowMultipleVotes'),
                Arr::get($attributes, 'maxVotes'),
                Arr::get($attributes, 'hideVotes'),
                Arr::get($attributes, 'allowChangeVote'),
                Arr::get($attributes, 'subtitle'),
                $pollImage,
                Arr::get($attributes, 'imageAlt'),
                $isDraft ? null : Carbon::now()
            );

            $this->setPollGroupRelationData($command->actor, $poll, $command->data);

            $this->events->dispatch(new SavingPollAttributes($command->actor, $poll, $attributes, $attributes));

            $poll->save();

            foreach ($optionsData as $optionData) {
                $option = PollOption::build(Arr::get($optionData, 'answer'), Arr::get($optionData, 'imageUrl'));

                $poll->options()->save($option);

                $this->events->dispatch(new PollOptionCreated($option, $command->actor));
            }

            $this->events->dispatch(new PollWasCreated($command->actor, $poll));

            return $poll;
        });
    }
}
