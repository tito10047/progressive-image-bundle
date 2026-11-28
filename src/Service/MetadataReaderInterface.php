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

use Tito10047\ProgressiveImageBundle\DTO\ImageMetadata;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Exception\PathResolutionException;

interface MetadataReaderInterface
{
    /**
     * Returns the metadata of a source for rendering. Depending on metadata.strategy, a
     * source seen for the first time is either analyzed right away or returned with its
     * dimensions only (no placeholder hash) while the analysis runs outside the request.
     *
     * @throws PathResolutionException  If neither the source nor the fallback image resolves
     * @throws ImageProcessingException If the source cannot be analyzed and no fallback image is configured
     */
    public function getMetadata(string $src): ImageMetadata;

    /**
     * Analyzes a source synchronously and caches the result, e.g. from a deploy script or
     * right after an upload, so no request ever has to.
     *
     * @param bool $force Re-analyze even if complete, up-to-date metadata is already cached
     *
     * @return bool Whether the source was analyzed (false: up-to-date metadata was cached already)
     *
     * @throws PathResolutionException  If the source does not resolve
     * @throws ImageProcessingException If the source cannot be analyzed
     */
    public function warm(string $src, bool $force = false): bool;
}
