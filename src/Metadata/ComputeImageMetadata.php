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
 * Messenger message asking for a source's metadata (dimensions + Blurhash) to be analyzed
 * and cached. Dispatched by the bundle under metadata.strategy: async; applications can
 * dispatch it themselves too, e.g. right after an upload.
 */
final class ComputeImageMetadata
{
    public function __construct(
        public readonly string $src,
    ) {
    }
}
