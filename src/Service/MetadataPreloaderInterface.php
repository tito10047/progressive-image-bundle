<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Service;

/**
 * Fetches the cached metadata of many sources in one round-trip to the metadata pool, so
 * rendering them afterwards (e.g. a list of cards) costs the pool no further lookup.
 *
 * Unrelated to the `preload` prop of the Image component, which emits
 * <link rel="preload"> for the browser.
 */
interface MetadataPreloaderInterface
{
    /**
     * Sources that are not cached yet are left alone: rendering them computes and stores
     * their metadata exactly as without preloading. Null and empty sources are skipped, so
     * optional image fields can be passed as they are.
     *
     * @param iterable<string|\Stringable|null> $sources The same values later passed as `src`
     */
    public function preload(iterable $sources): void;
}
