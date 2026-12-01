<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Twig;

use Tito10047\ProgressiveImageBundle\Service\MetadataPreloaderInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * {% do pgi_preload_metadata(cards|map(card => card.image)) %} before a list renders its
 * images, so their metadata is fetched in one round-trip instead of one per image.
 */
final class MetadataPreloadExtension extends AbstractExtension
{
    public function __construct(
        private readonly MetadataPreloaderInterface $preloader,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('pgi_preload_metadata', $this->preload(...)),
        ];
    }

    /**
     * @param iterable<string|\Stringable|null> $sources
     */
    public function preload(iterable $sources): string
    {
        $this->preloader->preload($sources);

        return '';
    }
}
