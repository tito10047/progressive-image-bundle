<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Metadata;

use Tito10047\ProgressiveImageBundle\DTO\ImageMetadata;

/**
 * What MetadataReader stores per source: the metadata itself (or the fact that the source
 * could not be resolved) plus a fingerprint of the file it was computed from, so a cache
 * entry outlives deploys yet never outlives the file it describes.
 *
 * @internal
 */
final class MetadataCacheEntry
{
    private function __construct(
        public readonly ?ImageMetadata $metadata,
        private readonly ?string $path,
        private readonly ?string $fingerprint,
    ) {
    }

    public static function forMetadata(ImageMetadata $metadata, string $path): self
    {
        return new self($metadata, $path, self::fingerprintOf($path));
    }

    public static function unresolvable(): self
    {
        return new self(null, null, null);
    }

    public function isComplete(): bool
    {
        return true === $this->metadata?->hasPlaceholder();
    }

    /**
     * Whether the file this entry was computed from has been replaced, modified or removed
     * since. Entries for sources that are not plain local files carry no fingerprint and are
     * only ever invalidated by their TTL.
     */
    public function isStale(): bool
    {
        return null !== $this->fingerprint && null !== $this->path && $this->fingerprint !== self::fingerprintOf($this->path);
    }

    private static function fingerprintOf(string $path): ?string
    {
        clearstatcache(true, $path);
        $file = new \SplFileInfo($path);
        if (!$file->isFile()) {
            return null;
        }

        try {
            return $file->getMTime().'-'.$file->getSize();
        } catch (\RuntimeException) {
            // Removed between isFile() and the stat: report it like any other missing file.
            return null;
        }
    }
}
