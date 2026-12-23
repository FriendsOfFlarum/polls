<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Console;

use Carbon\Carbon;
use FoF\Polls\Events\CollectingPollImagesInUse;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use Illuminate\Console\Command;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use League\Flysystem\FilesystemException;

class DeleteUnusedImagesCommand extends Command
{
    protected $signature = 'fof:polls:delete-unused-images
        {--dry-run : List the images without deleting them}
        {--hours=24 : Skip images uploaded within this many hours, as their poll may not be saved yet}';

    protected $description = 'Delete uploaded poll images that no poll uses.';

    /** The disk may hold other files, so only names the uploader has ever generated are considered. */
    protected const UPLOAD_PATTERN = '/^(?:pollImage|pollOptionImage)-[a-z0-9]{8}(?:(?:@[23]x)?\.(?:webp|gif)|\.png)$/D';

    /** How long, in seconds, the list of images in use is trusted while deleting. */
    protected const RECHECK_AFTER = 30;

    protected Filesystem $disk;

    protected int $failed = 0;

    public function __construct(
        protected Dispatcher $events,
        Factory $filesystemFactory,
    ) {
        parent::__construct();

        $this->disk = $filesystemFactory->disk('fof-polls');
    }

    public function handle(): int
    {
        $hours = $this->option('hours');

        if (!is_string($hours) || !preg_match('/^\d{1,6}$/D', $hours)) {
            $this->error('--hours must be a whole number of at most 6 digits.');

            return self::FAILURE;
        }

        $this->failed = 0;
        $files = $this->unusedFiles(Carbon::now()->subHours((int) $hours)->getTimestamp());

        if ($this->option('dry-run')) {
            array_map($this->line(...), $files);
            $this->info('Unused files: '.count($files).'. Nothing was deleted.');
        } else {
            $this->info('Deleted files: '.$this->deleteFiles($files).", Failed: $this->failed");
        }

        return $this->failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param string[] $files
     *
     * @return int How many were deleted
     */
    protected function deleteFiles(array $files): int
    {
        $deleted = 0;
        $inUse = null;
        $checkedAt = 0;

        foreach ($files as $file) {
            // A poll or draft may have been saved since the files were chosen.
            if ($inUse === null || time() - $checkedAt >= self::RECHECK_AFTER) {
                $inUse = $this->imagesInUse();
                $checkedAt = time();
            }

            if ($inUse->isInUse($file)) {
                continue;
            }

            if ($this->disk->delete($file)) {
                $deleted++;
                $this->line($file);
            } else {
                $this->fails("Could not delete $file");
            }
        }

        return $deleted;
    }

    protected function fails(string $message): void
    {
        $this->failed++;
        $this->error($message);
    }

    /**
     * @return string[]
     */
    protected function unusedFiles(int $uploadedBefore): array
    {
        $files = preg_grep(self::UPLOAD_PATTERN, $this->disk->files()) ?: [];
        $inUse = $this->imagesInUse();

        return array_values(array_filter(
            $files,
            fn (string $file) => !$inUse->isInUse($file) && $this->isOlderThan($file, $uploadedBefore)
        ));
    }

    protected function isOlderThan(string $file, int $timestamp): bool
    {
        try {
            return $this->disk->lastModified($file) <= $timestamp;
        } catch (FilesystemException) {
            // Not a failure if it was deleted since the files were listed.
            if ($this->disk->exists($file)) {
                $this->fails("Could not read the date of $file");
            }

            return false;
        }
    }

    protected function imagesInUse(): CollectingPollImagesInUse
    {
        $inUse = new CollectingPollImagesInUse();

        foreach ([[Poll::class, 'image'], [PollOption::class, 'image_url']] as [$model, $column]) {
            $model::query()->whereNotNull($column)->select(['id', $column])->toBase()
                ->eachById(function (object $row) use ($inUse, $column) {
                    $inUse->keep($row->$column);
                });
        }

        $this->events->dispatch($inUse);

        return $inUse;
    }
}
