<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\DTO;

final class ImageMetadata
{
    /**
     * @param string|null $originalHash Blurhash of the image, or null while it is still being
     *                                  computed outside the request (see the metadata.strategy option)
     */
    public function __construct(
        public readonly ?string $originalHash,
        public readonly int $width,
        public readonly int $height,
    ) {
    }

    public function hasPlaceholder(): bool
    {
        return null !== $this->originalHash;
    }
}
