<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Fixtures;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * In-memory contracts cache whose clock only moves when a test says so, to assert on the
 * TTLs a caller picks per item without sleeping. Values are stored serialized, like any
 * real pool does. A callback's $save veto is not supported (MetadataReader never uses it).
 */
final class ManualClockCache implements CacheInterface
{
    /** @var array<string, array{value: string, expiresAt: int|null}> */
    private array $items = [];
    private int $now = 0;
    private int $getCalls = 0;

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }

    /**
     * Calls to get() so far: each is one round-trip to a real pool.
     */
    public function getCalls(): int
    {
        return $this->getCalls;
    }

    public function resetGetCalls(): void
    {
        $this->getCalls = 0;
    }

    public function count(): int
    {
        return \count($this->items);
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        ++$this->getCalls;
        $stored = $this->items[$key] ?? null;
        if (null !== $stored && \INF !== $beta && (null === $stored['expiresAt'] || $stored['expiresAt'] > $this->now)) {
            return unserialize($stored['value']);
        }

        $item = new class($key, $this->now) implements ItemInterface {
            public mixed $value = null;
            public ?int $expiresAt = null;

            public function __construct(private readonly string $key, private readonly int $now)
            {
            }

            public function getKey(): string
            {
                return $this->key;
            }

            public function get(): mixed
            {
                return $this->value;
            }

            public function isHit(): bool
            {
                return false;
            }

            public function set(mixed $value): static
            {
                $this->value = $value;

                return $this;
            }

            public function expiresAt(?\DateTimeInterface $expiration): static
            {
                $this->expiresAt = $expiration?->getTimestamp();

                return $this;
            }

            public function expiresAfter(int|\DateInterval|null $time): static
            {
                $this->expiresAt = \is_int($time) ? $this->now + $time : null;

                return $this;
            }

            public function tag(string|iterable $tags): static
            {
                return $this;
            }

            /**
             * @return array<string, mixed>
             */
            public function getMetadata(): array
            {
                return [];
            }
        };

        $save = true;
        $value = $callback($item, $save);
        $this->items[$key] = ['value' => serialize($value), 'expiresAt' => $item->expiresAt];

        return $value;
    }

    public function delete(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }
}
