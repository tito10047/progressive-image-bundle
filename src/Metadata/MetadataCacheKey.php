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

/**
 * The cache key a source's MetadataCacheEntry is stored under, shared by everything that
 * reads or writes the metadata pool.
 *
 * @internal
 */
final class MetadataCacheKey
{
    /**
     * Versioned so entries written by earlier releases (plain ImageMetadata values) are
     * never read back as a MetadataCacheEntry. Bump it whenever the entry format changes.
     */
    private const PREFIX = 'pgi_meta_v2_';

    /**
     * Leading slashes are not significant to any built-in resolver ("/uploads/a.jpg" and
     * "uploads/a.jpg" are the same file), so they must not split the cache either — the
     * warm command and templates would otherwise easily warm and read different entries.
     */
    public static function for(string $src): string
    {
        return self::PREFIX.md5(ltrim($src, '/'));
    }
}
