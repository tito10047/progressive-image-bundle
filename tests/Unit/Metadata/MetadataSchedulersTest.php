<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Unit\Metadata;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Tito10047\ProgressiveImageBundle\Event\ImageMetadataDeferredEvent;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Metadata\ComputeImageMetadata;
use Tito10047\ProgressiveImageBundle\Metadata\ComputeImageMetadataHandler;
use Tito10047\ProgressiveImageBundle\Metadata\MessengerMetadataScheduler;
use Tito10047\ProgressiveImageBundle\Metadata\TerminateMetadataScheduler;
use Tito10047\ProgressiveImageBundle\Service\MetadataReaderInterface;

final class MetadataSchedulersTest extends TestCase
{
    public function testTerminateSchedulerWarmsEachDeferredSourceOnceAndKeepsGoingAfterAFailure(): void
    {
        $warmed = [];
        $reader = $this->createStub(MetadataReaderInterface::class);
        $reader->method('warm')->willReturnCallback(static function (string $src) use (&$warmed): bool {
            $warmed[] = $src;
            if ('broken.jpg' === $src) {
                throw new ImageProcessingException('corrupt');
            }

            return true;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('failed on kernel.terminate'), $this->callback(static fn (array $context): bool => 'broken.jpg' === $context['src']));

        $scheduler = new TerminateMetadataScheduler($reader, $logger);
        foreach (['a.jpg', 'broken.jpg', 'a.jpg', '123'] as $src) {
            $scheduler->onMetadataDeferred(new ImageMetadataDeferredEvent($src));
        }
        $scheduler->onTerminate();
        $scheduler->onTerminate();

        $this->assertSame(['a.jpg', 'broken.jpg', '123'], $warmed);
    }

    public function testTerminateSchedulerForgetsItsQueueOnReset(): void
    {
        $reader = $this->createMock(MetadataReaderInterface::class);
        $reader->expects($this->never())->method('warm');

        $scheduler = new TerminateMetadataScheduler($reader, $this->createStub(LoggerInterface::class));
        $scheduler->onMetadataDeferred(new ImageMetadataDeferredEvent('a.jpg'));
        $scheduler->reset();
        $scheduler->onTerminate();
    }

    public function testMessengerSchedulerDispatchesAComputeMessage(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')
            ->with($this->callback(static fn (ComputeImageMetadata $message): bool => 'a.jpg' === $message->src))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        (new MessengerMetadataScheduler($bus, $this->createStub(LoggerInterface::class)))(new ImageMetadataDeferredEvent('a.jpg'));
    }

    public function testMessengerSchedulerLogsInsteadOfBreakingTheRenderWhenTheTransportFails(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new TransportException('broker down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->anything(), $this->callback(static fn (array $context): bool => 'a.jpg' === $context['src']));

        (new MessengerMetadataScheduler($bus, $logger))(new ImageMetadataDeferredEvent('a.jpg'));
    }

    public function testHandlerWarmsTheSource(): void
    {
        $reader = $this->createMock(MetadataReaderInterface::class);
        $reader->expects($this->once())->method('warm')->with('a.jpg')->willReturn(true);

        (new ComputeImageMetadataHandler($reader))(new ComputeImageMetadata('a.jpg'));
    }

    public function testHandlerDoesNotLetMessengerRetryAnImageThatCannotBeAnalyzed(): void
    {
        $reader = $this->createStub(MetadataReaderInterface::class);
        $reader->method('warm')->willThrowException(new ImageProcessingException('corrupt'));

        $this->expectException(UnrecoverableMessageHandlingException::class);
        (new ComputeImageMetadataHandler($reader))(new ComputeImageMetadata('a.jpg'));
    }
}
