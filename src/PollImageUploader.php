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

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Str;
use Intervention\Image\Interfaces\ImageInterface;

class PollImageUploader
{
    protected Cloud $uploadDir;

    /** Srcset suffixes — empty string is the base (1×). */
    protected const SUFFIXES = ['', '@2x', '@3x'];

    public function __construct(
        Factory $filesystemFactory,
        protected SettingsRepositoryInterface $settings,
    ) {
        $this->uploadDir = $filesystemFactory->disk('fof-polls');
    }

    /**
     * Upload an image, generating WebP (or GIF for animated) variants at 1×, 2×, and 3× sizes.
     * Variants that would require upscaling are skipped.
     *
     * @return string The base filename (e.g. "pollImage-aBcDeFgH.webp")
     */
    public function upload(string $filenamePrefix, ImageInterface $image): string
    {
        $isAnimated = $image->isAnimated();
        $extension = $isAnimated ? 'gif' : 'webp';
        $baseName = $filenamePrefix.'-'.Str::lower(Str::random(8)).'.'.$extension;

        $sourceWidth = $image->width();
        $sourceHeight = $image->height();

        foreach ($this->getSizes() as $suffix => [$targetWidth, $targetHeight]) {
            // Always generate the base variant. For HiDPI variants, skip if
            // the source is too small (never upscale).
            if ($suffix !== '' && ($sourceWidth < $targetWidth || $sourceHeight < $targetHeight)) {
                continue;
            }

            $resized = clone $image;
            $resized->scaleDown($targetWidth, $targetHeight);

            $encoded = $isAnimated ? $resized->toGif() : $resized->toWebp();

            $this->uploadDir->put($this->variantPath($baseName, $suffix), (string) $encoded);
        }

        return $baseName;
    }

    /**
     * Delete the base file and all HiDPI variants for a given base path.
     * Safe to call with external URLs — the exists() check guards against it.
     */
    public function deleteAllVariants(string $basePath): void
    {
        foreach ($this->variantPaths($basePath) as $path) {
            if ($this->uploadDir->exists($path)) {
                $this->uploadDir->delete($path);
            }
        }
    }

    /**
     * Call this after saving the change that dropped the images.
     *
     * @param array<string|null> $images
     */
    public function deleteUnused(array $images): void
    {
        $references = [];

        foreach (array_unique(array_map($this->normalize(...), array_filter($images))) as $image) {
            // Another spelling of a path can point at a file some other poll uses.
            if ($this->isFileName($image)) {
                $references[$image] = $this->references($image);
            }
        }

        if (!$references) {
            return;
        }

        $values = array_merge(...array_values($references));
        $used = Poll::query()->whereIn('image', $values)->pluck('image')
            ->merge(PollOption::query()->whereIn('image_url', $values)->pluck('image_url'))
            ->all();

        foreach ($references as $image => $values) {
            if (!array_intersect($values, $used)) {
                $this->deleteAllVariants($image);
            }
        }
    }

    /**
     * Every stored value that shows one of this image's files. Older polls may
     * hold the full URL of an upload instead of its name.
     *
     * @return string[]
     */
    public function references(string $name): array
    {
        $paths = $this->variantPaths($name);

        return [...$paths, ...array_map(fn (string $path) => $this->url($path), $paths)];
    }

    /**
     * Reduce the URL of an uploaded image to the name it is stored under.
     * Anything else is returned as it is.
     */
    public function normalize(mixed $image): mixed
    {
        if (!is_string($image) || !$this->isExternal($image)) {
            return $image;
        }

        $name = basename((string) parse_url($image, PHP_URL_PATH));

        return $this->isFileName($name) && $this->url($name) === $image ? $name : $image;
    }

    /**
     * Whether this could be the name of an uploaded image. Variant names are
     * not: only the base name is ever stored.
     */
    public function isFileName(string $image): bool
    {
        return preg_match('/^[\w-]+(\.[a-z0-9]+)?$/iD', $image) === 1;
    }

    public function isExternal(string $image): bool
    {
        return preg_match('#^https?://#i', $image) === 1 && filter_var($image, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Return the srcset string for a given base path, including only variants that exist on disk.
     * Returns null if only the base file exists (no HiDPI variants) or for external URLs.
     */
    public function srcsetFor(string $basePath): ?string
    {
        // Only uploads have variants, and the disk throws on some other values.
        if (!$this->isFileName($basePath)) {
            return null;
        }

        $existing = [];

        foreach ($this->getSizes() as $suffix => [$width, $height]) {
            $path = $this->variantPath($basePath, $suffix);

            if ($this->uploadDir->exists($path)) {
                $multiplier = $suffix === '' ? 1 : (int) str_replace(['@', 'x'], '', $suffix);
                $existing[$path] = $multiplier;
            }
        }

        // Only meaningful if we have more than just the 1× base.
        if (count($existing) <= 1) {
            return null;
        }

        $entries = [];

        foreach ($existing as $path => $multiplier) {
            $url = $this->uploadDir->url($path);
            $entries[] = "$url {$multiplier}x";
        }

        return implode(', ', $entries);
    }

    /**
     * Get the public URL for a stored image file.
     */
    public function url(string $basePath): string
    {
        return $this->uploadDir->url($basePath);
    }

    /**
     * Compute the target sizes from admin settings.
     *
     * @return array<string, array{int, int}> Map of suffix => [width, height]
     */
    public function getSizes(): array
    {
        $baseWidth = (int) ($this->settings->get('fof-polls.image_width') ?: 250);
        $baseHeight = (int) ($this->settings->get('fof-polls.image_height') ?: 250);

        return [
            ''    => [$baseWidth, $baseHeight],
            '@2x' => [$baseWidth * 2, $baseHeight * 2],
            '@3x' => [$baseWidth * 3, $baseHeight * 3],
        ];
    }

    /**
     * Derive a variant path from the base path and a suffix.
     * e.g. "pollImage-abc.webp" + "@2x" => "pollImage-abc@2x.webp".
     */
    public function variantPath(string $basePath, string $suffix): string
    {
        if ($suffix === '') {
            return $basePath;
        }

        $dot = strrpos($basePath, '.');

        return $dot !== false
            ? substr($basePath, 0, $dot).$suffix.substr($basePath, $dot)
            : $basePath.$suffix;
    }

    /**
     * Return all variant paths (base + @2x + @3x) for a given base path.
     */
    public function variantPaths(string $basePath): array
    {
        return array_map(
            fn (string $suffix) => $this->variantPath($basePath, $suffix),
            self::SUFFIXES
        );
    }
}
