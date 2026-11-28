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
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\FakeSourceExistence;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\FrozenClock;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\InMemoryVariantStorage;
use Tito10047\ProgressiveImageBundle\Tests\Variant\Double\SpyGenerationDispatcher;
use Tito10047\ProgressiveImageBundle\Variant\Application\Handler\ResolveFilterUrlHandler;
use Tito10047\ProgressiveImageBundle\Variant\Application\Query\ResolveFilterUrl;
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

final class ResolveFilterUrlHandlerTest extends TestCase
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
            new FilterSetRegistry(['thumb_small' => ['filters' => ['thumbnail' => ['size' => [100, 100], 'mode' => 'outbound']]]], new FilterFactory()),
            new FilterFactory(),
            new AspectCropCalculator()
        );
    }

    private function makeHandler(): ResolveFilterUrlHandler
    {
        return new ResolveFilterUrlHandler(
            $this->specFactory,
            $this->hasher,
            $this->storage,
            $this->tracker,
            $this->dispatcher,
            new FakeOriginalUrlResolver(),
            new RecentGenerationFailures($this->storage, $this->clock),
            $this->sourceExistence,
        );
    }

    private function makeQuery(): ResolveFilterUrl
    {
        return new ResolveFilterUrl(new SourcePath('uploads/hero.jpg'), 'thumb_small');
    }

    public function testHitReturnsThePublicPathWithoutDispatchingGeneration(): void
    {
        $query = $this->makeQuery();
        $spec = $this->specFactory->createFromFilterSet($query->filterSet, $query->context);
        $variant = Variant::request($query->source, $spec, $this->hasher);
        $this->storage->write($variant->path(), new GeneratedImage('bytes', OutputFormat::Jpeg));

        $resolved = ($this->makeHandler())($query);

        self::assertFalse($resolved->pending);
        self::assertSame($this->storage->publicPath($variant->path()), $resolved->url);
        self::assertCount(0, $this->dispatcher->dispatched());
        self::assertFalse($this->tracker->hasPending());
    }

    public function testMissReturnsOriginalUrlAndDispatchesGeneration(): void
    {
        $query = $this->makeQuery();

        $resolved = ($this->makeHandler())($query);

        self::assertTrue($resolved->pending);
        self::assertSame('/original/uploads/hero.jpg', $resolved->url);
        self::assertCount(1, $this->dispatcher->dispatched());
        self::assertTrue($this->tracker->hasPending());
    }

    public function testDispatchedCommandCarriesTheResolvedSourceAndSpec(): void
    {
        $query = $this->makeQuery();

        ($this->makeHandler())($query);

        $dispatched = $this->dispatcher->dispatched();
        self::assertSame('uploads/hero.jpg', $dispatched[0]->source->value);
    }

    public function testMemoizesWithinTheSameHandlerInstanceForTheSameVariant(): void
    {
        $handler = $this->makeHandler();
        $query = $this->makeQuery();

        $first = $handler($query);
        $second = $handler($query);

        self::assertEquals($first, $second);
        self::assertCount(1, $this->dispatcher->dispatched(), 'must not dispatch generation twice for the same VariantId within one handler lifetime');
    }

    public function testResetForgetsAVariantMemoizedAsPendingOnceItHasBeenGenerated(): void
    {
        $handler = $this->makeHandler();
        $query = $this->makeQuery();
        self::assertTrue($handler($query)->pending);

        $spec = $this->specFactory->createFromFilterSet($query->filterSet, $query->context);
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
        $variant = Variant::request($query->source, $this->specFactory->createFromFilterSet($query->filterSet, $query->context), $this->hasher);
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
        $variant = Variant::request($query->source, $this->specFactory->createFromFilterSet($query->filterSet, $query->context), $this->hasher);
        $this->storage->writeFailMarker($variant->path(), $this->clock->now());
        $this->clock->advanceBySeconds(301);

        self::assertTrue(($this->makeHandler())($query)->pending);
        self::assertCount(1, $this->dispatcher->dispatched());
    }

    public function testDifferentQueriesAreNotMemoizedTogether(): void
    {
        $handler = $this->makeHandler();

        $handler(new ResolveFilterUrl(new SourcePath('uploads/a.jpg'), 'thumb_small'));
        $handler(new ResolveFilterUrl(new SourcePath('uploads/b.jpg'), 'thumb_small'));

        self::assertCount(2, $this->dispatcher->dispatched());
    }

    public function testSvgSourceResolvesDirectlyToTheOriginalWithoutDispatchingGeneration(): void
    {
        $query = new ResolveFilterUrl(new SourcePath('uploads/logo.svg'), 'thumb_small');

        $resolved = ($this->makeHandler())($query);

        self::assertFalse($resolved->pending);
        self::assertSame('/original/uploads/logo.svg', $resolved->url);
        self::assertCount(0, $this->dispatcher->dispatched());
        self::assertFalse($this->tracker->hasPending());
    }
}
