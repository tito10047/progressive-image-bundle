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

use Symfony\Contracts\Service\ResetInterface;

/**
 * The metadata entries the current request has already read from (or written to) the
 * metadata pool, so a source rendered several times, or preloaded in a batch, costs the
 * pool no further round-trip.
 *
 * Request-scoped: kernel.reset empties it between two requests of a long-running worker
 * (and between two Messenger messages). Until then it trusts what it holds except for the
 * file fingerprint, which MetadataReader still checks on every read — so an entry's TTL
 * (pending, missing) only lapses for the next request. Bounded, so a long CLI process
 * reading many sources without a reset does not grow without limit.
 *
 * @internal
 */
final class MetadataRegistry implements ResetInterface
{
    /** @var array<string, MetadataCacheEntry> */
    private array $entries = [];

    /**
     * @param positive-int $capacity Entries kept at most; the oldest is dropped first
     */
    public function __construct(
        private readonly int $capacity = 5000,
    ) {
    }

    public function get(string $key): ?MetadataCacheEntry
    {
        return $this->entries[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->entries[$key]);
    }

    public function set(string $key, MetadataCacheEntry $entry): void
    {
        unset($this->entries[$key]);
        $this->entries[$key] = $entry;

        if (\count($this->entries) > $this->capacity) {
            unset($this->entries[array_key_first($this->entries)]);
        }
    }

    public function forget(string $key): void
    {
        unset($this->entries[$key]);
    }

    public function count(): int
    {
        return \count($this->entries);
    }

    public function reset(): void
    {
        $this->entries = [];
    }
}
