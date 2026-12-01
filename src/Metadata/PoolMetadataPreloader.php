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

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Tito10047\ProgressiveImageBundle\Service\MetadataPreloaderInterface;

/**
 * Preloads through PSR-6 getItems() — a single backend call for networked adapters (one
 * SELECT ... IN for Doctrine DBAL, one MGET for Redis) — into the registry MetadataReader
 * consults before the pool.
 *
 * Must be given the very pool MetadataReader reads. A metadata cache that only implements
 * the contracts CacheInterface (no PSR-6) cannot be batched: preloading is then a no-op and
 * every source is looked up on its own, as before.
 *
 * @internal
 */
final class PoolMetadataPreloader implements MetadataPreloaderInterface
{
    private bool $unbatchableReported = false;

    public function __construct(
        private readonly CacheInterface|CacheItemPoolInterface $cache,
        private readonly MetadataRegistry $registry,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function preload(iterable $sources): void
    {
        if (!$this->cache instanceof CacheItemPoolInterface) {
            $this->reportUnbatchable();

            return;
        }

        $keys = [];
        foreach ($sources as $src) {
            $src = (string) $src;
            if ('' === $src) {
                continue;
            }

            $key = MetadataCacheKey::for($src);
            if (!$this->registry->has($key)) {
                $keys[$key] = true;
            }
        }

        if ([] === $keys) {
            return;
        }

        foreach ($this->cache->getItems(array_keys($keys)) as $key => $item) {
            // A miss stays out of the registry: MetadataReader then computes and stores it
            // through the pool, with its stampede protection, like any first render.
            if ($item->isHit() && ($entry = $item->get()) instanceof MetadataCacheEntry) {
                $this->registry->set((string) $key, $entry);
            }
        }
    }

    private function reportUnbatchable(): void
    {
        if ($this->unbatchableReported) {
            return;
        }

        $this->unbatchableReported = true;
        $this->logger?->notice('Metadata preloading is disabled: the metadata cache "{class}" does not implement PSR-6 CacheItemPoolInterface, so each image is looked up on its own.', [
            'class' => get_debug_type($this->cache),
        ]);
    }
}
