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

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Tito10047\ProgressiveImageBundle\Event\ImageMetadataDeferredEvent;

/**
 * metadata.strategy: async — hands every deferred source to Messenger as a
 * ComputeImageMetadata message.
 */
final class MessengerMetadataScheduler
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ImageMetadataDeferredEvent $event): void
    {
        try {
            $this->bus->dispatch(new ComputeImageMetadata($event->getSrc()));
        } catch (ExceptionInterface $e) {
            // The page renders fine with the provisional metadata; the source is deferred
            // (and dispatched) again once its provisional entry expires.
            $this->logger->error('Could not dispatch the metadata computation of "{src}": {message}', [
                'src' => $event->getSrc(),
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }
}
