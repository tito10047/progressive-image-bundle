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

namespace Tito10047\ProgressiveImageBundle\Variant\Infrastructure\Messenger;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Tito10047\ProgressiveImageBundle\Variant\Application\Command\GenerateVariant;
use Tito10047\ProgressiveImageBundle\Variant\Application\Port\GenerationDispatcher;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Service\VariantIdHasher;

/**
 * generation.strategy: async (the default). Queues a variant at most once per
 * generation.pending_ttl, across requests: until a worker has generated it, every render
 * of a page asks for the same variants again, and queueing them again each time would
 * flood the transport (with Doctrine, one INSERT + COMMIT per message, per render). Once
 * that TTL has passed without the variant appearing — the message was lost, or the worker
 * is down — it is queued again.
 *
 * The GenerationLock in GenerateVariantHandler plus its storage-exists check are what
 * protect against duplicate work; a duplicate message here is a no-op job, not a
 * correctness problem.
 */
final class MessengerGenerationDispatcher implements GenerationDispatcher
{
    private const KEY_PREFIX = 'pgi_dispatched_';

    /** @var array<string, true> */
    private array $dispatchedThisRequest = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly VariantIdHasher $hasher,
        private readonly CacheItemPoolInterface $dispatchLog,
        private readonly int $pendingTtlSeconds = 300,
    ) {
    }

    public function dispatch(GenerateVariant $command): void
    {
        $id = $this->hasher->hash($command->source, $command->spec)->value;

        if (isset($this->dispatchedThisRequest[$id])) {
            return;
        }
        $this->dispatchedThisRequest[$id] = true;

        $logEntry = $this->dispatchLog->getItem(self::KEY_PREFIX.$id);
        if ($logEntry->isHit()) {
            return;
        }

        $this->bus->dispatch($command);
        $this->dispatchLog->save($logEntry->set(true)->expiresAfter($this->pendingTtlSeconds));
    }

    /**
     * Called between requests (kernel.reset); the per-request set only spares the shared
     * dispatch log a lookup for a variant this request already handled.
     */
    public function reset(): void
    {
        $this->dispatchedThisRequest = [];
    }
}
