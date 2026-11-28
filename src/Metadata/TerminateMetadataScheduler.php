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
use Symfony\Contracts\Service\ResetInterface;
use Tito10047\ProgressiveImageBundle\Event\ImageMetadataDeferredEvent;
use Tito10047\ProgressiveImageBundle\Service\MetadataReaderInterface;

/**
 * metadata.strategy: terminate — collects the sources deferred during a request and
 * analyzes them on kernel.terminate, i.e. after the response has been sent to the client
 * (under PHP-FPM; other SAPIs may keep the connection open until it finishes).
 *
 * Must stay a shared service: it is resolved once as the deferral listener and once as the
 * kernel.terminate listener, and both have to see the same queue.
 */
final class TerminateMetadataScheduler implements ResetInterface
{
    /** @var array<string, true> */
    private array $queued = [];

    public function __construct(
        private readonly MetadataReaderInterface $reader,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onMetadataDeferred(ImageMetadataDeferredEvent $event): void
    {
        $this->queued[$event->getSrc()] = true;
    }

    public function onTerminate(): void
    {
        $queued = array_keys($this->queued);
        $this->queued = [];

        foreach ($queued as $src) {
            try {
                $this->reader->warm((string) $src);
            } catch (\Throwable $e) {
                // One broken image must not keep the rest of the page's images waiting.
                $this->logger->warning('Deferred metadata computation of "{src}" failed on kernel.terminate: {message}', [
                    'src' => $src,
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]);
            }
        }
    }

    public function reset(): void
    {
        $this->queued = [];
    }
}
