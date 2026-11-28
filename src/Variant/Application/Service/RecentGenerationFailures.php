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

namespace Tito10047\ProgressiveImageBundle\Variant\Application\Service;

use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\VariantPath;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Port\Clock;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Port\VariantStorage;

/**
 * Whether a variant failed to generate recently enough that trying again is pointless —
 * the one definition of "fresh fail marker" shared by generation and URL resolution.
 */
final readonly class RecentGenerationFailures
{
    public function __construct(
        private VariantStorage $storage,
        private Clock $clock,
        private int $failMarkerTtlSeconds = 300,
    ) {
    }

    public function has(VariantPath $path): bool
    {
        $failedAt = $this->storage->failMarkerTimestamp($path);
        if (null === $failedAt) {
            return false;
        }

        return $this->clock->now()->getTimestamp() - $failedAt->getTimestamp() < $this->failMarkerTtlSeconds;
    }
}
