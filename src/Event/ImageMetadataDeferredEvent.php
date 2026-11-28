<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a source was rendered with provisional metadata (dimensions only) and its
 * full analysis is left to whatever listens to this event — the bundle's own terminate or
 * Messenger listener, depending on metadata.strategy, or an application listener.
 */
final class ImageMetadataDeferredEvent extends Event
{
    public const NAME = 'progressive_image.metadata_deferred';

    public function __construct(
        private readonly string $src,
    ) {
    }

    public function getSrc(): string
    {
        return $this->src;
    }
}
