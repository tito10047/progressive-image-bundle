<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Functional\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Tito10047\ProgressiveImageBundle\DependencyInjection\ProgressiveImageExtension;
use Tito10047\ProgressiveImageBundle\Metadata\MessengerMetadataScheduler;
use Tito10047\ProgressiveImageBundle\Metadata\TerminateMetadataScheduler;
use Tito10047\ProgressiveImageBundle\Service\MetadataReader;
use Tito10047\ProgressiveImageBundle\Tests\Integration\PGITestCase;

final class MetadataWiringTest extends PGITestCase
{
    public function testApplicationPoolOfTheSameNameReplacesTheDefaultAdapter(): void
    {
        self::bootKernel(['framework' => ['cache' => ['pools' => [
            ProgressiveImageExtension::METADATA_CACHE_POOL => ['adapter' => 'cache.adapter.filesystem'],
        ]]]]);

        $this->assertInstanceOf(FilesystemAdapter::class, $this->readerCache());
    }

    public function testCacheOptionReplacesTheBundlePool(): void
    {
        self::bootKernel(['progressive_image' => ['cache' => 'my_custom_cache_pool']]);

        $this->assertSame(self::getContainer()->get('my_custom_cache_pool'), $this->readerCache());
        $this->assertFalse(self::getContainer()->has(ProgressiveImageExtension::METADATA_CACHE_POOL));
    }

    /**
     * @return iterable<string, array{string, class-string|null}>
     */
    public static function strategies(): iterable
    {
        yield 'sync' => ['sync', null];
        yield 'terminate' => ['terminate', TerminateMetadataScheduler::class];
        yield 'async' => ['async', MessengerMetadataScheduler::class];
        yield 'manual' => ['manual', null];
    }

    /**
     * @param class-string|null $expectedScheduler
     */
    #[DataProvider('strategies')]
    public function testOnlyTheConfiguredStrategyListensForDeferredMetadata(string $strategy, ?string $expectedScheduler): void
    {
        $schedulers = [TerminateMetadataScheduler::class, MessengerMetadataScheduler::class];
        self::bootKernel(['progressive_image' => ['metadata' => ['strategy' => $strategy]]], static function (ContainerBuilder $container) use ($schedulers): void {
            foreach ($schedulers as $id) {
                if ($container->hasDefinition($id)) {
                    $container->getDefinition($id)->setPublic(true);
                }
            }
        });

        $registered = array_values(array_filter($schedulers, static fn (string $id): bool => self::getContainer()->has($id)));
        $this->assertSame(null === $expectedScheduler ? [] : [$expectedScheduler], $registered);
    }

    private function readerCache(): object
    {
        $reader = self::getContainer()->get(MetadataReader::class);
        $cache = (new \ReflectionProperty(MetadataReader::class, 'cache'))->getValue($reader);
        $this->assertIsObject($cache);

        return $cache;
    }
}
