<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Functional;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;
use Tito10047\ProgressiveImageBundle\DependencyInjection\ProgressiveImageExtension;
use Tito10047\ProgressiveImageBundle\Metadata\ComputeImageMetadata;
use Tito10047\ProgressiveImageBundle\Metadata\ComputeImageMetadataHandler;
use Tito10047\ProgressiveImageBundle\Service\MetadataReader;
use Tito10047\ProgressiveImageBundle\Service\MetadataReaderInterface;
use Tito10047\ProgressiveImageBundle\Tests\Integration\PGITestCase;

/**
 * metadata.strategy end to end: what a page renders before the analysis ran, who runs it,
 * and that the fragment cache never freezes the placeholder-less render.
 */
final class DeferredMetadataTest extends PGITestCase
{
    use InteractsWithTwigComponents;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/pgi_deferred_metadata_'.bin2hex(random_bytes(6));
        (new Filesystem())->copy(__DIR__.'/Fixtures/images/test.png', $this->root.'/uploads/photo.png');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
        parent::tearDown();
    }

    public function testMetadataIsCachedInTheBundlesOwnPoolByDefault(): void
    {
        $this->boot('sync');

        $this->assertTrue(self::getContainer()->has(ProgressiveImageExtension::METADATA_CACHE_POOL));
        $cache = (new \ReflectionProperty(MetadataReader::class, 'cache'))->getValue(self::getContainer()->get(MetadataReader::class));
        $this->assertSame(self::getContainer()->get(ProgressiveImageExtension::METADATA_CACHE_POOL), $cache);
        $this->assertSame(self::getContainer()->get(MetadataReader::class), self::getContainer()->get(MetadataReaderInterface::class));
    }

    public function testManualStrategyRendersAtTheRightSizeWithoutPlaceholderOrErrorUntilWarmed(): void
    {
        $this->boot('manual');

        $html = $this->render();
        $this->assertStringContainsString('--img-aspect: 1; --img-width: 100px;', $html);
        $this->assertStringNotContainsString('progressive-image-error-overlay', $html);
        $this->assertStringNotContainsString('hash-value="L', $html);
        $this->assertSame([], $this->fragmentCacheKeys(), 'A render without placeholder must not be fragment-cached.');

        $this->reader()->warm('/uploads/photo.png');

        $this->assertMatchesRegularExpression('/hash-value="L[^"]{5,}"/', $this->render());
        $this->assertCount(1, $this->fragmentCacheKeys());
    }

    public function testTerminateStrategyComputesAfterTheResponse(): void
    {
        $this->boot('terminate');
        $this->render();

        $kernel = self::$kernel;
        $this->assertNotNull($kernel);
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatch(
            new TerminateEvent($kernel, new Request(), new Response()),
            KernelEvents::TERMINATE,
        );

        $this->assertFalse($this->reader()->warm('/uploads/photo.png'), 'kernel.terminate should already have analyzed the source.');
    }

    public function testAsyncStrategyDispatchesOneMessagePerSourceAndItsHandlerCompletesIt(): void
    {
        $this->boot('async');

        $this->render();
        $this->render();

        $transport = self::getContainer()->get('messenger.transport.async_images');
        $this->assertInstanceOf(InMemoryTransport::class, $transport);
        $sent = $transport->getSent();
        $this->assertCount(1, $sent, 'A pending source must not be dispatched again on every render.');
        $message = $sent[0]->getMessage();
        $this->assertInstanceOf(ComputeImageMetadata::class, $message);
        $this->assertSame('/uploads/photo.png', $message->src);

        $handler = self::getContainer()->get(ComputeImageMetadataHandler::class);
        $this->assertInstanceOf(ComputeImageMetadataHandler::class, $handler);
        $handler($message);

        $this->assertMatchesRegularExpression('/hash-value="L[^"]{5,}"/', $this->render());
    }

    public function testCorruptUploadRendersTheErrorOverlayInsteadOfFailingThePage(): void
    {
        file_put_contents($this->root.'/uploads/photo.png', 'a truncated upload');
        $this->boot('sync');

        $this->assertStringContainsString('progressive-image-error-overlay', $this->render());
    }

    private function boot(string $strategy): void
    {
        self::bootKernel([
            'progressive_image' => [
                'resolvers' => ['default' => ['type' => 'filesystem', 'roots' => [$this->root]]],
                'metadata' => ['strategy' => $strategy],
            ],
        ], static function (ContainerBuilder $container): void {
            $container->setAlias('test.'.ComputeImageMetadataHandler::class, ComputeImageMetadataHandler::class)->setPublic(true);
        });
    }

    private function reader(): MetadataReaderInterface
    {
        $reader = self::getContainer()->get(MetadataReaderInterface::class);
        $this->assertInstanceOf(MetadataReaderInterface::class, $reader);

        return $reader;
    }

    private function render(): string
    {
        return (string) $this->renderTwigComponent('pgi:Image', ['src' => '/uploads/photo.png', 'alt' => 'Photo']);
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
