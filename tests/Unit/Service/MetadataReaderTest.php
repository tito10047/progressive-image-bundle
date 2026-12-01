<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Tito10047\ProgressiveImageBundle\Analyzer\GdImageAnalyzer;
use Tito10047\ProgressiveImageBundle\Analyzer\ImageAnalyzerInterface;
use Tito10047\ProgressiveImageBundle\DTO\ImageMetadata;
use Tito10047\ProgressiveImageBundle\Event\ImageMetadataDeferredEvent;
use Tito10047\ProgressiveImageBundle\Event\ImageNotFoundEvent;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Exception\PathResolutionException;
use Tito10047\ProgressiveImageBundle\Loader\FileSystemLoader;
use Tito10047\ProgressiveImageBundle\Loader\LoaderInterface;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataRegistry;
use Tito10047\ProgressiveImageBundle\Resolver\FileSystemResolver;
use Tito10047\ProgressiveImageBundle\Service\MetadataReader;
use Tito10047\ProgressiveImageBundle\Tests\Fixtures\ManualClockCache;

class MetadataReaderTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../Fixtures/test.png';

    private string $root;
    private Filesystem $fs;
    private ManualClockCache $cache;
    private EventDispatcher $dispatcher;
    /** @var list<object> */
    private array $events = [];
    private CountingAnalyzer $analyzer;
    private MetadataRegistry $registry;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->root = sys_get_temp_dir().'/pgi_metadata_reader_'.bin2hex(random_bytes(6));
        $this->fs->mkdir($this->root);
        $this->fs->copy(self::FIXTURE, $this->root.'/image.png');

        $this->cache = new ManualClockCache();
        $this->registry = new MetadataRegistry();
        $this->dispatcher = new EventDispatcher();
        foreach ([ImageNotFoundEvent::NAME, ImageMetadataDeferredEvent::NAME] as $eventName) {
            $this->dispatcher->addListener($eventName, function (object $event): void {
                $this->events[] = $event;
            });
        }
        $this->analyzer = new CountingAnalyzer(new GdImageAnalyzer());
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->root);
    }

    public function testAnalyzesOnceAndServesTheSecondReadFromCache(): void
    {
        $reader = $this->reader();

        $first = $reader->getMetadata('image.png');
        $second = $reader->getMetadata('image.png');

        $this->assertSame(1, $this->analyzer->calls());
        $this->assertSame([100, 100], [$first->width, $first->height]);
        $this->assertNotNull($first->originalHash);
        $this->assertEquals($first, $second);
    }

    public function testRepeatedReadsWithinARequestCostThePoolOneLookup(): void
    {
        $reader = $this->reader();
        $reader->getMetadata('image.png');
        $this->nextRequest(0);
        $this->cache->resetGetCalls();

        $reader->getMetadata('image.png');
        $reader->getMetadata('/image.png');
        $reader->getMetadata('image.png');

        $this->assertSame(1, $this->cache->getCalls());
    }

    public function testFallbackIsReadFromThePoolOncePerRequest(): void
    {
        $this->fs->copy(self::FIXTURE, $this->root.'/fallback.png');
        $reader = $this->reader(fallbackPath: 'fallback.png');
        $reader->getMetadata('missing.png');
        $this->nextRequest(0);
        $this->cache->resetGetCalls();

        $reader->getMetadata('missing.png');
        $reader->getMetadata('missing.png');
        $reader->getMetadata('other-missing.png');

        $this->assertSame(3, $this->cache->getCalls(), 'One lookup each for both sources and one for the shared fallback.');
    }

    public function testWarmReplacesTheProvisionalEntryThisRequestAlreadyRead(): void
    {
        $reader = $this->reader(defer: true);
        $this->assertNull($reader->getMetadata('image.png')->originalHash);

        $reader->warm('image.png');

        $this->assertNotNull($reader->getMetadata('image.png')->originalHash);
        $this->assertSame(1, $this->registry->count(), 'Only the re-read entry is held, warm() itself adds none.');
    }

    public function testWarmDoesNotFillTheRegistry(): void
    {
        $this->fs->copy(self::FIXTURE, $this->root.'/other.png');
        $reader = $this->reader();

        $reader->warm('image.png');
        $reader->warm('other.png', force: true);

        $this->assertSame(0, $this->registry->count());
    }

    public function testCompleteMetadataNeverExpiresWithoutTtl(): void
    {
        $reader = $this->reader();
        $reader->getMetadata('image.png');

        $this->nextRequest(10 * 365 * 86400);
        $reader->getMetadata('image.png');

        $this->assertSame(1, $this->analyzer->calls());
    }

    public function testReplacingTheFileInvalidatesItsCachedMetadata(): void
    {
        $reader = $this->reader();
        $this->assertSame(100, $reader->getMetadata('image.png')->width);

        $this->fs->copy(__DIR__.'/../../Fixtures/test_800x800.png', $this->root.'/image.png', true);
        touch($this->root.'/image.png', time() + 10);

        $this->assertSame(800, $reader->getMetadata('image.png')->width);
        $this->assertSame(2, $this->analyzer->calls());
    }

    public function testLeadingSlashDoesNotSplitTheCache(): void
    {
        $reader = $this->reader();

        $reader->getMetadata('/image.png');
        $reader->getMetadata('image.png');

        $this->assertSame(1, $this->analyzer->calls());
    }

    public function testUnresolvableSourceIsRememberedForMissingTtlOnly(): void
    {
        $reader = $this->reader(missingTtl: 60);

        $this->assertNotResolvable($reader, 'missing.png');
        $this->assertNotResolvable($reader, 'missing.png');
        $this->assertCount(1, $this->events, 'ImageNotFoundEvent must be dispatched once while the miss is remembered.');

        $this->nextRequest(61);
        $this->assertNotResolvable($reader, 'missing.png');
        $this->assertCount(2, $this->events);
        $this->assertInstanceOf(ImageNotFoundEvent::class, $this->events[1]);
    }

    public function testCorruptFileIsAnalyzedOnceAndRememberedUntilReplaced(): void
    {
        file_put_contents($this->root.'/image.png', 'a truncated upload');
        $reader = $this->reader();

        $this->assertUnanalyzable($reader, 'image.png');
        $this->assertUnanalyzable($reader, 'image.png');
        $this->assertSame(1, $this->analyzer->calls(), 'A corrupt file must not be decoded again on every render.');
        $this->assertSame([], $this->events, 'A corrupt file is not a missing one.');

        $this->fs->copy(self::FIXTURE, $this->root.'/image.png', true);
        touch($this->root.'/image.png', time() + 10);

        $this->assertSame(100, $reader->getMetadata('image.png')->width);
    }

    public function testCorruptFileRendersTheFallbackWhenConfigured(): void
    {
        file_put_contents($this->root.'/broken.png', 'a truncated upload');

        $this->assertSame(100, $this->reader(fallbackPath: 'image.png')->getMetadata('broken.png')->width);
    }

    public function testWarmOfACorruptFileReportsTheAnalysisError(): void
    {
        file_put_contents($this->root.'/image.png', 'a truncated upload');

        $this->expectException(ImageProcessingException::class);

        $this->reader()->warm('image.png');
    }

    public function testFallbackMetadataIsComputedOnceAndSharedAcrossDifferentBrokenSources(): void
    {
        $reader = $this->reader(fallbackPath: 'image.png');

        $first = $reader->getMetadata('broken-one.png');
        $second = $reader->getMetadata('broken-two.png');

        $this->assertSame(1, $this->analyzer->calls());
        $this->assertSame(100, $first->width);
        $this->assertEquals($first, $second);
    }

    public function testUnresolvableFallbackDispatchesNotFoundForTheFallbackItself(): void
    {
        $reader = $this->reader(fallbackPath: 'no-fallback.png');

        $this->assertNotResolvable($reader, 'missing.png');

        $paths = array_map(static fn (object $event): ?string => $event instanceof ImageNotFoundEvent ? $event->getPath() : null, $this->events);
        $this->assertSame(['missing.png', 'no-fallback.png'], $paths);
    }

    public function testDeferredReadReturnsHeaderDimensionsWithoutOpeningTheFile(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->never())->method('load');

        $metadata = $this->reader(defer: true, loader: $loader)->getMetadata('image.png');

        $this->assertSame([100, 100], [$metadata->width, $metadata->height]);
        $this->assertNull($metadata->originalHash);
        $this->assertFalse($metadata->hasPlaceholder());
        $this->assertSame(0, $this->analyzer->calls());
        $this->assertCount(1, $this->events);
        $this->assertInstanceOf(ImageMetadataDeferredEvent::class, $this->events[0]);
        $this->assertSame('image.png', $this->events[0]->getSrc());
    }

    public function testDeferredSourceIsScheduledAgainOnlyAfterPendingTtl(): void
    {
        $reader = $this->reader(defer: true, pendingTtl: 120);

        $reader->getMetadata('image.png');
        $reader->getMetadata('image.png');
        $this->assertCount(1, $this->events);

        $this->nextRequest(121);
        $reader->getMetadata('image.png');
        $this->assertCount(2, $this->events);
        $this->assertSame(0, $this->analyzer->calls());
    }

    public function testDeferredSourceIsCompleteOnceWarmed(): void
    {
        $reader = $this->reader(defer: true);
        $reader->getMetadata('image.png');

        $this->assertTrue($reader->warm('image.png'));
        $metadata = $reader->getMetadata('image.png');

        $this->assertNotNull($metadata->originalHash);
        $this->assertSame(1, $this->analyzer->calls());
        $this->assertCount(1, $this->events);
    }

    public function testDeferredSourceWithoutReadableHeaderIsAnalyzedRightAway(): void
    {
        // A format getimagesize() does not know, as far as its header goes.
        file_put_contents($this->root.'/unknown.img', 'neither PNG nor JPEG nor any other header');
        $analyzer = $this->createMock(ImageAnalyzerInterface::class);
        $analyzer->expects($this->once())->method('analyze')->willReturn(new ImageMetadata('hash', 10, 10));

        $metadata = $this->reader(defer: true, analyzer: $analyzer)->getMetadata('unknown.img');

        $this->assertSame('hash', $metadata->originalHash);
        $this->assertSame([], $this->events);
    }

    public function testWarmReportsWhetherItAnalyzed(): void
    {
        $reader = $this->reader();

        $this->assertTrue($reader->warm('image.png'));
        $this->assertFalse($reader->warm('image.png'));
        $this->assertTrue($reader->warm('image.png', force: true));
        $this->assertSame(2, $this->analyzer->calls());
    }

    public function testRenderAfterWarmIsServedFromCache(): void
    {
        $analyzer = $this->createMock(ImageAnalyzerInterface::class);
        $analyzer->expects($this->once())->method('analyze')->willReturn(new ImageMetadata('hash', 100, 100));
        $reader = $this->reader(analyzer: $analyzer);

        $reader->warm('image.png');

        $this->assertSame('hash', $reader->getMetadata('image.png')->originalHash);
    }

    public function testWarmOfUnresolvableSourceThrows(): void
    {
        $this->expectException(PathResolutionException::class);

        $this->reader()->warm('missing.png');
    }

    public function testWarmReplacesARememberedMissOnceTheFileExists(): void
    {
        $reader = $this->reader(missingTtl: 3600);
        $this->assertNotResolvable($reader, 'late.png');

        $this->fs->copy(self::FIXTURE, $this->root.'/late.png');

        $this->assertTrue($reader->warm('late.png'));
        $this->assertSame(100, $reader->getMetadata('late.png')->width);
    }

    private function reader(
        bool $defer = false,
        ?string $fallbackPath = null,
        int $pendingTtl = 300,
        int $missingTtl = 300,
        ?LoaderInterface $loader = null,
        ?ImageAnalyzerInterface $analyzer = null,
    ): MetadataReader {
        return new MetadataReader(
            $this->dispatcher,
            $this->cache,
            $analyzer ?? $this->analyzer,
            $loader ?? new FileSystemLoader(),
            new FileSystemResolver([$this->root]),
            null,
            $fallbackPath,
            $defer,
            $pendingTtl,
            $missingTtl,
            $this->registry,
        );
    }

    /**
     * Lets time pass until a later request: the clock moves and the registry is reset, as
     * kernel.reset does between two requests.
     */
    private function nextRequest(int $seconds): void
    {
        $this->cache->advance($seconds);
        $this->registry->reset();
    }

    private function assertUnanalyzable(MetadataReader $reader, string $src): void
    {
        try {
            $reader->getMetadata($src);
            $this->fail(sprintf('Expected "%s" not to be analyzable.', $src));
        } catch (ImageProcessingException $e) {
            $this->assertStringContainsString('cannot be analyzed', $e->getMessage());
        }
    }

    private function assertNotResolvable(MetadataReader $reader, string $src): void
    {
        try {
            $reader->getMetadata($src);
            $this->fail(sprintf('Expected "%s" not to resolve.', $src));
        } catch (PathResolutionException $e) {
            $this->assertStringContainsString('not resolvable', $e->getMessage());
        }
    }
}

final class CountingAnalyzer implements ImageAnalyzerInterface
{
    private int $calls = 0;

    public function __construct(private readonly ImageAnalyzerInterface $inner)
    {
    }

    public function analyze(LoaderInterface $loader, string $path): ImageMetadata
    {
        ++$this->calls;

        return $this->inner->analyze($loader, $path);
    }

    public function calls(): int
    {
        return $this->calls;
    }
}
