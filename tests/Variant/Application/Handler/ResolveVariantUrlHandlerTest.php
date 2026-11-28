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

namespace Tito10047\ProgressiveImageBundle\Tests\Variant\Application\Handler;

use PHPUnit\Framework\TestCase;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\FakeOriginalUrlResolver;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\FakePendingUrlBuilder;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\FakeSourceExistence;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\FakeUrlSigner;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\FrozenClock;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\InMemoryVariantStorage;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\SpyGenerationDispatcher;
use Tito10047\ProgressiveImageBundle\Variant\Application\Command\GenerateVariant;
use Tito10047\ProgressiveImageBundle\Variant\Application\Handler\ResolveVariantUrlHandler;
use Tito10047\ProgressiveImageBundle\Variant\Application\Port\GenerationDispatcher;
use Tito10047\ProgressiveImageBundle\Variant\Application\Query\PendingFallbackStrategy;
use Tito10047\ProgressiveImageBundle\Variant\Application\Query\ResolveVariantUrl;
use Tito10047\ProgressiveImageBundle\Variant\Application\Service\FilterFactory;
use Tito10047\ProgressiveImageBundle\Variant\Application\Service\FilterSetRegistry;
use Tito10047\ProgressiveImageBundle\Variant\Application\Service\PendingGenerationTracker;
use Tito10047\ProgressiveImageBundle\Variant\Application\Service\RecentGenerationFailures;
use Tito10047\ProgressiveImageBundle\Variant\Application\Service\VariantSpecFactory;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\GeneratedImage;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\OutputFormat;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\SourcePath;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\Variant;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Service\AspectCropCalculator;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Service\VariantIdHasher;

final class ResolveVariantUrlHandlerTest extends TestCase
{
    private InMemoryVariantStorage $storage;
    private FrozenClock $clock;
    private FakeSourceExistence $sourceExistence;
    private PendingGenerationTracker $tracker;
    private SpyGenerationDispatcher $dispatcher;
    private VariantIdHasher $hasher;
    private VariantSpecFactory $specFactory;

    protected function setUp(): void
    {
        $this->storage = new InMemoryVariantStorage();
        $this->clock = new FrozenClock();
        $this->sourceExistence = new FakeSourceExistence();
        $this->tracker = new PendingGenerationTracker();
        $this->dispatcher = new SpyGenerationDispatcher();
        $this->hasher = new VariantIdHasher('secret');
        $this->specFactory = new VariantSpecFactory(
            new FilterSetRegistry([], new FilterFactory()),
            new FilterFactory(),
            new AspectCropCalculator()
        );
    }

    private function makeHandler(PendingFallbackStrategy $fallback = PendingFallbackStrategy::Original): ResolveVariantUrlHandler
    {
        return new ResolveVariantUrlHandler(
            $this->specFactory,
            $this->hasher,
            $this->storage,
            $this->tracker,
            $this->dispatcher,
            new FakeOriginalUrlResolver(),
            new FakePendingUrlBuilder(),
            new FakeUrlSigner(),
            $fallback,
            new RecentGenerationFailures($this->storage, $this->clock),
            $this->sourceExistence,
        );
    }

    private function makeQuery(): ResolveVariantUrl
    {
        return new ResolveVariantUrl(new SourcePath('uploads/hero.jpg'), 200, 200);
    }

    public function testHitReturnsThePublicPathWithoutDispatchingGeneration(): void
    {
        $query = $this->makeQuery();
        $spec = $this->specFactory->create($query->width, $query->height, $query->filterSet, $query->poi, $query->originalDimensions, $query->context);
        $variant = Variant::request($query->source, $spec, $this->hasher);
        $this->storage->write($variant->path(), new GeneratedImage('bytes', OutputFormat::Jpeg));

        $resolved = ($this->makeHandler())($query);

        self::assertFalse($resolved->pending);
        self::assertSame($this->storage->publicPath($variant->path()), $resolved->url);
        self::assertCount(0, $this->dispatcher->dispatched());
        self::assertFalse($this->tracker->hasPending());
    }

    public function testMissWithOriginalFallbackReturnsSourceUrlAndDispatchesGeneration(): void
    {
        $query = $this->makeQuery();

        $resolved = ($this->makeHandler(PendingFallbackStrategy::Original))($query);

        self::assertTrue($resolved->pending);
        self::assertSame('/original/uploads/hero.jpg', $resolved->url);
        self::assertCount(1, $this->dispatcher->dispatched());
        self::assertTrue($this->tracker->hasPending());
    }

    public function testMissWithWaitFallbackReturnsSignedWaitUrl(): void
    {
        $query = $this->makeQuery();

        $resolved = ($this->makeHandler(PendingFallbackStrategy::Wait))($query);

        self::assertTrue($resolved->pending);
        self::assertSame('/wait/uploads/hero.jpg?signed=1', $resolved->url);
        self::assertCount(1, $this->dispatcher->dispatched());
    }

    public function testDispatchedCommandCarriesTheResolvedSourceAndSpec(): void
    {
        $query = $this->makeQuery();

        ($this->makeHandler())($query);

        $dispatched = $this->dispatcher->dispatched();
        self::assertSame('uploads/hero.jpg', $dispatched[0]->source->value);
        self::assertSame(85, $dispatched[0]->spec->quality->value, 'the default quality, since no filter set/context overrides it');
    }

    public function testMemoizesWithinTheSameHandlerInstanceForTheSameVariant(): void
    {
        $handler = $this->makeHandler(PendingFallbackStrategy::Original);
        $query = $this->makeQuery();

        $first = $handler($query);
        $second = $handler($query);

        self::assertEquals($first, $second);
        self::assertCount(1, $this->dispatcher->dispatched(), 'must not dispatch generation twice for the same VariantId within one handler lifetime');
    }

    /**
     * generation.strategy: sync runs generation inline — by the time dispatch() returns,
     * the variant may already be in storage, unlike async/terminate which only ever queue
     * it. If resolve() doesn't notice, it serves the "pending" fallback for a variant that
     * is actually already ready, on every single first request for every image on the site.
     */
    public function testSynchronousDispatcherResultIsUsedImmediatelyInsteadOfTheFallback(): void
    {
        $query = $this->makeQuery();
        $spec = $this->specFactory->create($query->width, $query->height, $query->filterSet, $query->poi, $query->originalDimensions, $query->context);
        $variant = Variant::request($query->source, $spec, $this->hasher);
        $storage = $this->storage;

        $dispatcher = new class($storage, $variant) implements GenerationDispatcher {
            public function __construct(
                private readonly InMemoryVariantStorage $storage,
                private readonly Variant $variant,
            ) {
            }

            public function dispatch(GenerateVariant $command): void
            {
                $this->storage->write($this->variant->path(), new GeneratedImage('bytes', OutputFormat::Jpeg));
            }
        };

        $handler = new ResolveVariantUrlHandler(
            $this->specFactory,
            $this->hasher,
            $this->storage,
            $this->tracker,
            $dispatcher,
            new FakeOriginalUrlResolver(),
            new FakePendingUrlBuilder(),
            new FakeUrlSigner(),
            PendingFallbackStrategy::Original,
            new RecentGenerationFailures($this->storage, $this->clock),
            $this->sourceExistence,
        );

        $resolved = $handler($query);

        self::assertFalse($resolved->pending, 'sync generation already completed, this must not report "pending"');
        self::assertSame($this->storage->publicPath($variant->path()), $resolved->url);
        self::assertFalse($this->tracker->hasPending(), 'a page whose sync generation just succeeded has nothing pending and can be cached normally');
    }

    public function testResetForgetsAVariantMemoizedAsPendingOnceItHasBeenGenerated(): void
    {
        $handler = $this->makeHandler();
        $query = $this->makeQuery();
        self::assertTrue($handler($query)->pending);

        $spec = $this->specFactory->create($query->width, $query->height, $query->filterSet, $query->poi, $query->originalDimensions, $query->context);
        $variant = Variant::request($query->source, $spec, $this->hasher);
        $this->storage->write($variant->path(), new GeneratedImage('bytes', OutputFormat::Jpeg));
        self::assertTrue($handler($query)->pending, 'within one request the memoized result stands');

        $handler->reset();

        $resolved = $handler($query);
        self::assertFalse($resolved->pending);
        self::assertSame($this->storage->publicPath($variant->path()), $resolved->url);
    }

    public function testMissingSourceServesTheOriginalWithoutDispatchingOrCountingAsPending(): void
    {
        $this->sourceExistence->markMissing('uploads/hero.jpg');
        $handler = $this->makeHandler();

        $resolved = $handler($this->makeQuery());

        self::assertFalse($resolved->pending, 'a missing source must not force the response to no-store');
        self::assertSame('/original/uploads/hero.jpg', $resolved->url);
        self::assertCount(0, $this->dispatcher->dispatched(), 'a variant of a missing source can only fail');
        self::assertTrue($this->tracker->hasUnavailable(), 'the fragment cache must not freeze the stand-in');
    }

    public function testVariantIsDispatchedOnceItsMissingSourceAppears(): void
    {
        $this->sourceExistence->markMissing('uploads/hero.jpg');
        $handler = $this->makeHandler();
        $handler($this->makeQuery());

        $this->sourceExistence = new FakeSourceExistence();
        $handler = $this->makeHandler();

        self::assertTrue($handler($this->makeQuery())->pending);
        self::assertCount(1, $this->dispatcher->dispatched());
    }

    public function testRecentlyFailedVariantServesTheOriginalWithoutDispatchingOrCountingAsPending(): void
    {
        $query = $this->makeQuery();
        $variant = Variant::request($query->source, $this->specFactory->create($query->width, $query->height, $query->filterSet, $query->poi, $query->originalDimensions, $query->context), $this->hasher);
        $this->storage->writeFailMarker($variant->path(), $this->clock->now());

        $resolved = ($this->makeHandler())($query);

        self::assertFalse($resolved->pending, 'a failed variant must not force the response to no-store');
        self::assertSame('/original/uploads/hero.jpg', $resolved->url);
        self::assertCount(0, $this->dispatcher->dispatched());
        self::assertFalse($this->tracker->hasPending());
        self::assertTrue($this->tracker->hasUnavailable(), 'the fragment cache must still not freeze the stand-in');
    }

    public function testVariantIsDispatchedAgainOnceItsFailMarkerExpired(): void
    {
        $query = $this->makeQuery();
        $variant = Variant::request($query->source, $this->specFactory->create($query->width, $query->height, $query->filterSet, $query->poi, $query->originalDimensions, $query->context), $this->hasher);
        $this->storage->writeFailMarker($variant->path(), $this->clock->now());
        $this->clock->advanceBySeconds(301);

        self::assertTrue(($this->makeHandler())($query)->pending);
        self::assertCount(1, $this->dispatcher->dispatched());
    }

    public function testDifferentQueriesAreNotMemoizedTogether(): void
    {
        $handler = $this->makeHandler(PendingFallbackStrategy::Original);

        $handler(new ResolveVariantUrl(new SourcePath('uploads/a.jpg'), 200, 200));
        $handler(new ResolveVariantUrl(new SourcePath('uploads/b.jpg'), 200, 200));

        self::assertCount(2, $this->dispatcher->dispatched());
    }

    /**
     * SVG sources are never rasterized — Intervention Image can't decode them, and they're
     * already scalable, so generating a "variant" makes no sense. Resolving straight to the
     * original avoids both the pointless repeated failed-generation attempts AND (more
     * importantly) permanently poisoning the page's HTTP cache: without this short-circuit,
     * resolve() would report "pending" forever for an SVG, and ResponseCacheOverrideListener
     * forces every such response to no-store.
     */
    public function testSvgSourceResolvesDirectlyToTheOriginalWithoutDispatchingGeneration(): void
    {
        $query = new ResolveVariantUrl(new SourcePath('uploads/logo.svg'), 200, 200);

        $resolved = ($this->makeHandler())($query);

        self::assertFalse($resolved->pending, 'an SVG passthrough is a permanent, known state, not a transient "still generating" one');
        self::assertSame('/original/uploads/logo.svg', $resolved->url);
        self::assertCount(0, $this->dispatcher->dispatched());
        self::assertFalse($this->tracker->hasPending(), 'must not poison the response into permanent no-store');
    }
}
