<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tito10047\ProgressiveImageBundle\Variant\Infrastructure\Source;

use Tito10047\ProgressiveImageBundle\Exception\PathResolutionException;
use Tito10047\ProgressiveImageBundle\Resolver\PathResolverInterface;
use Tito10047\ProgressiveImageBundle\Variant\Application\Port\SourceExistence;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\SourcePath;

/**
 * A local source exists when the same resolvers ResolverChainSourceReader reads it through
 * can resolve it. Remote (http/https) sources are assumed to exist: finding out would cost
 * a request per render.
 */
final readonly class ResolverSourceExistence implements SourceExistence
{
    public function __construct(
        private PathResolverInterface $resolver,
    ) {
    }

    public function exists(SourcePath $source): bool
    {
        if (1 === preg_match('#^https?://#i', $source->value)) {
            return true;
        }

        try {
            $this->resolver->resolve($source->value);
        } catch (PathResolutionException) {
            return false;
        }

        return true;
    }
}
