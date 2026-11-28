<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Functional\Variant;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;
use Tito10047\ProgressiveImageBundle\DependencyInjection\ProgressiveImageExtension;
use Tito10047\ProgressiveImageBundle\Tests\Integration\PGITestCase;
use Tito10047\ProgressiveImageBundle\Variant\Application\Command\GenerateVariant;
use Tito10047\ProgressiveImageBundle\Variant\Application\Service\PendingGenerationTracker;
use Tito10047\ProgressiveImageBundle\Variant\Infrastructure\Messenger\GenerateVariantMessageHandler;

/**
 * A page rendered while its variants are still being generated references stand-in URLs;
 * the fragment cache must hold off until a render references the generated files only.
 */
final class PendingVariantFragmentCacheTest extends PGITestCase
{
    use InteractsWithTwigComponents;

    private string $root;
    private int $queuedInEarlierRequests = 0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/pgi_pending_variant_cache_'.bin2hex(random_bytes(6));
        $fs = new SymfonyFilesystem();
        $fs->copy(__DIR__.'/../../Fixtures/test_800x800.png', $this->root.'/public/photo.png');
        $fs->mkdir($this->root.'/storage');

        $storage = $this->root.'/storage';
        self::bootKernel([
            // The test kernel's cache.app is an ArrayAdapter, which services_resetter empties
            // between requests; a real pool (filesystem, Redis, DBAL) keeps its entries.
            'framework' => ['cache' => ['pools' => [
                ProgressiveImageExtension::GENERATION_DISPATCH_LOG_POOL => ['adapter' => 'cache.adapter.filesystem'],
            ]]],
            'progressive_image' => [
                'resolvers' => ['default' => ['type' => 'filesystem', 'roots' => [$this->root.'/public']]],
                'variant_store' => ['storage' => 'test.variant_storage'],
                'generation' => ['strategy' => 'async'],
                'responsive_strategy' => ['grid' => ['columns' => 12, 'layouts' => [
                    'mobile' => ['min_viewport' => 0, 'max_container' => 480],
                ]]],
            ],
        ], static function (ContainerBuilder $container) use ($storage): void {
            $container->register('test.variant_storage.adapter', LocalFilesystemAdapter::class)->setArgument('$location', $storage);
            $container->register('test.variant_storage', Filesystem::class)
                ->setArgument('$adapter', new Reference('test.variant_storage.adapter'))
                ->setPublic(true);
            $container->setAlias('test.generate_variant_handler', GenerateVariantMessageHandler::class)->setPublic(true);
            $container->setAlias('test.pending_generation_tracker', PendingGenerationTracker::class)->setPublic(true);
        });
    }

    protected function tearDown(): void
    {
        (new SymfonyFilesystem())->remove($this->root);
        parent::tearDown();
    }

    public function testFragmentIsCachedOnlyOnceItReferencesGeneratedVariants(): void
    {
        $pending = $this->renderRequest();
        $this->assertStringNotContainsString('/media/pgi/', $pending, 'While pending, srcset falls back to the original.');
        $this->assertSame([], $this->fragmentCacheKeys());

        $this->generateQueuedVariants();

        $ready = $this->renderRequest();
        $this->assertStringContainsString('/media/pgi/', $ready);
        $this->assertCount(1, $this->fragmentCacheKeys());
        $this->assertSame($ready, $this->renderRequest(), 'The cached fragment is the one with the generated variants.');
    }

    public function testPendingVariantsAreQueuedOnlyOnceAcrossRequests(): void
    {
        $this->renderRequest();
        $queued = $this->queuedSoFar();
        $this->assertGreaterThan(0, $queued);

        $this->renderRequest();
        $this->renderRequest();

        $this->assertSame($queued, $this->queuedSoFar(), 'Renders before a worker caught up must not queue the same variants again.');
    }

    public function testVariantsOfAMissingSourceStopBeingQueuedAndDoNotKeepThePagePending(): void
    {
        $this->renderRequest('/missing.png');
        $sent = $this->transport()->getSent();
        $this->assertNotEmpty($sent);
        foreach ($sent as $envelope) {
            $message = $envelope->getMessage();
            $this->assertInstanceOf(GenerateVariant::class, $message);
            try {
                $this->generateVariantHandler()($message);
                $this->fail('Generating a variant of a missing source must fail.');
            } catch (UnrecoverableMessageHandlingException $e) {
                $this->assertStringContainsString('missing.png', $e->getMessage());
            }
        }

        // Past the dispatch throttle: only the fail markers may keep it from being queued.
        $pool = self::getContainer()->get(ProgressiveImageExtension::GENERATION_DISPATCH_LOG_POOL);
        $this->assertInstanceOf(CacheItemPoolInterface::class, $pool);
        $pool->clear();

        $html = $this->renderRequest('/missing.png');

        $this->assertSame(\count($sent), $this->queuedSoFar(), 'Recently failed variants must not be queued again.');
        $tracker = self::getContainer()->get('test.pending_generation_tracker');
        $this->assertInstanceOf(PendingGenerationTracker::class, $tracker);
        $this->assertFalse($tracker->hasPending(), 'A failed variant must not force the response to no-store.');
        $this->assertStringContainsString('/missing.png', $html);
    }

    /**
     * Each render stands for a request of its own, which starts with reset services.
     */
    private function renderRequest(string $src = '/photo.png'): string
    {
        $resetter = self::getContainer()->get('services_resetter');
        $this->assertInstanceOf(ResetInterface::class, $resetter);
        // Resetting also empties the in-memory transport: keep count of what it held.
        $this->queuedInEarlierRequests += \count($this->transport()->getSent());
        $resetter->reset();

        return (string) $this->renderTwigComponent('pgi:Image', ['src' => $src, 'sizes' => 'mobile:12']);
    }

    private function queuedSoFar(): int
    {
        return $this->queuedInEarlierRequests + \count($this->transport()->getSent());
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async_images');
        $this->assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function generateVariantHandler(): GenerateVariantMessageHandler
    {
        $handler = self::getContainer()->get('test.generate_variant_handler');
        $this->assertInstanceOf(GenerateVariantMessageHandler::class, $handler);

        return $handler;
    }

    private function generateQueuedVariants(): void
    {
        $handler = $this->generateVariantHandler();

        $sent = $this->transport()->getSent();
        $this->assertNotEmpty($sent);
        foreach ($sent as $envelope) {
            $message = $envelope->getMessage();
            $this->assertInstanceOf(GenerateVariant::class, $message);
            $handler($message);
        }
    }

    /**
     * @return list<string>
     */
    private function fragmentCacheKeys(): array
    {
        $pool = self::getContainer()->get('my_custom_cache_pool');
        $this->assertInstanceOf(TagAwareAdapter::class, $pool);
        $inner = (new \ReflectionProperty($pool, 'pool'))->getValue($pool);
        $this->assertInstanceOf(ArrayAdapter::class, $inner);
        // ArrayAdapter also records misses (as null values), and TagAwareAdapter stores the
        // tags of an item under a key of its own.
        $stored = array_filter($inner->getValues(), static fn (mixed $value): bool => null !== $value);

        return array_values(array_filter(array_keys($stored), static fn (string $key): bool => str_starts_with($key, 'pgi_comp_')));
    }
}
