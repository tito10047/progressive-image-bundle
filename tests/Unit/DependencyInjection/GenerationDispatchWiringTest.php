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

namespace Tito10047\ProgressiveImageBundle\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Tito10047\ProgressiveImageBundle\DependencyInjection\ProgressiveImageExtension;
use Tito10047\ProgressiveImageBundle\Variant\Infrastructure\Messenger\MessengerGenerationDispatcher;

final class GenerationDispatchWiringTest extends TestCase
{
    /**
     * @param array<string, mixed> $generation
     */
    private function buildContainer(array $generation = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['TwigBundle' => true]);
        $container->setParameter('kernel.bundles_metadata', []);
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir());
        $container->setParameter('kernel.secret', 'test-secret');

        $config = [
            'resolvers' => ['default' => ['type' => 'filesystem', 'roots' => ['/tmp']]],
            'variant_store' => ['storage' => 'test.variant_storage'],
            'generation' => $generation,
        ];
        $container->prependExtensionConfig('progressive_image', $config);
        $extension = new ProgressiveImageExtension();
        $extension->prepend($container);
        $extension->load([$config], $container);

        return $container;
    }

    public function testDispatcherRemembersQueuedVariantsInTheBundlePoolAndIsResetPerRequest(): void
    {
        $container = $this->buildContainer();
        $definition = $container->getDefinition(MessengerGenerationDispatcher::class);

        $this->assertEquals(new Reference(ProgressiveImageExtension::GENERATION_DISPATCH_LOG_POOL), $definition->getArgument('$dispatchLog'));
        $this->assertSame(300, $definition->getArgument('$pendingTtlSeconds'));
        $this->assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));

        $this->assertContains(ProgressiveImageExtension::GENERATION_DISPATCH_LOG_POOL, self::prependedPools($container));
    }

    public function testDispatchLogAndPendingTtlAreConfigurable(): void
    {
        $container = $this->buildContainer(['dispatch_log' => 'cache.redis_shared', 'pending_ttl' => 60]);
        $definition = $container->getDefinition(MessengerGenerationDispatcher::class);

        $this->assertEquals(new Reference('cache.redis_shared'), $definition->getArgument('$dispatchLog'));
        $this->assertSame(60, $definition->getArgument('$pendingTtlSeconds'));

        $this->assertNotContains(ProgressiveImageExtension::GENERATION_DISPATCH_LOG_POOL, self::prependedPools($container));
    }

    /**
     * @return list<string>
     */
    private static function prependedPools(ContainerBuilder $container): array
    {
        $pools = [];
        foreach ($container->getExtensionConfig('framework') as $config) {
            $cache = $config['cache'] ?? null;
            if (\is_array($cache) && \is_array($cache['pools'] ?? null)) {
                array_push($pools, ...array_map('strval', array_keys($cache['pools'])));
            }
        }

        return $pools;
    }
}
