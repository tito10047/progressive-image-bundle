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

namespace Tito10047\ProgressiveImageBundle\Variant\Infrastructure\Messenger;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Tito10047\ProgressiveImageBundle\Variant\Application\Command\GenerateVariant;
use Tito10047\ProgressiveImageBundle\Variant\Application\Handler\GenerateVariantHandler;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Exception\InvalidFilterDefinition;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Exception\InvalidSourceImage;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Exception\SourceNotFound;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Exception\UnsupportedOutputFormat;

/**
 * Deliberately thin — the generation logic lives once, in the Application handler. The
 * sync and terminate dispatch strategies call that same handler directly.
 */
#[AsMessageHandler]
final readonly class GenerateVariantMessageHandler
{
    public function __construct(private GenerateVariantHandler $handler)
    {
    }

    public function __invoke(GenerateVariant $command): void
    {
        try {
            ($this->handler)($command);
        } catch (SourceNotFound|InvalidSourceImage|InvalidFilterDefinition|UnsupportedOutputFormat $e) {
            // Retrying cannot fix a missing source or an impossible spec. The handler has
            // written a fail marker, which keeps the variant from being dispatched again
            // until variant_store.fail_marker_ttl has passed.
            throw new UnrecoverableMessageHandlingException(sprintf('Variant of "%s" cannot be generated: %s', $command->source->value, $e->getMessage()), 0, $e);
        }
    }
}
