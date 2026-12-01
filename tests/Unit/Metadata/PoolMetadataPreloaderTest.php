<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Unit\Metadata;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Tito10047\ProgressiveImageBundle\DTO\ImageMetadata;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataCacheEntry;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataCacheKey;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataRegistry;
use Tito10047\ProgressiveImageBundle\Metadata\PoolMetadataPreloader;
use Tito10047\ProgressiveImageBundle\Tests\Fixtures\ManualClockCache;

final class PoolMetadataPreloaderTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../Fixtures/test.png';

    private TraceableAdapter $pool;
    private MetadataRegistry $registry;

    protected function setUp(): void
    {
        $this->pool = new TraceableAdapter(new ArrayAdapter());
        $this->registry = new MetadataRegistry();
    }

    public function testFetchesEverySourceInOneGetItemsCall(): void
    {
        $this->store('a.png', 'b.png', 'c.png');

        (new PoolMetadataPreloader($this->pool, $this->registry))->preload(['/a.png', 'b.png', 'c.png']);

        $this->assertSame(['getItems'], $this->calls());
        $this->assertSame(3, $this->registry->count());
        $this->assertSame(100, $this->registry->get(MetadataCacheKey::for('a.png'))?->metadata?->width);
    }

    public function testLeavesMissesToTheReader(): void
    {
        $this->store('a.png');

        (new PoolMetadataPreloader($this->pool, $this->registry))->preload(['a.png', 'missing.png']);

        $this->assertTrue($this->registry->has(MetadataCacheKey::for('a.png')));
        $this->assertFalse($this->registry->has(MetadataCacheKey::for('missing.png')));
    }

    public function testIgnoresValuesThatAreNoMetadataEntry(): void
    {
        $item = $this->pool->getItem(MetadataCacheKey::for('a.png'));
        $this->pool->save($item->set('something else'));

        (new PoolMetadataPreloader($this->pool, $this->registry))->preload(['a.png']);

        $this->assertSame(0, $this->registry->count());
    }

    public function testSkipsEmptySourcesDuplicatesAndWhatTheRequestAlreadyHolds(): void
    {
        $this->store('a.png', 'b.png');
        $this->registry->set(MetadataCacheKey::for('a.png'), MetadataCacheEntry::unresolvable());
        $this->pool->clearCalls();

        (new PoolMetadataPreloader($this->pool, $this->registry))->preload(['a.png', null, '', 'b.png', '/b.png', new class implements \Stringable {
            public function __toString(): string
            {
                return 'b.png';
            }
        }]);

        $calls = $this->pool->getCalls();
        $this->assertCount(1, $calls);
        $this->assertSame([MetadataCacheKey::for('b.png') => true], $calls[0]->result);
    }

    public function testMakesNoCallWhenNothingIsLeftToFetch(): void
    {
        (new PoolMetadataPreloader($this->pool, $this->registry))->preload([null, '']);

        $this->assertSame([], $this->calls());
    }

    public function testIsANoOpForACacheWithoutPsr6AndSaysSoOnce(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $preloader = new PoolMetadataPreloader(new ManualClockCache(), $this->registry, $logger);

        $preloader->preload(['a.png']);
        $preloader->preload(['b.png']);

        $this->assertSame(0, $this->registry->count());
        $this->assertCount(1, $logger->messages);
    }

    private function store(string ...$sources): void
    {
        foreach ($sources as $src) {
            $item = $this->pool->getItem(MetadataCacheKey::for($src));
            $this->pool->save($item->set(MetadataCacheEntry::forMetadata(new ImageMetadata('hash', 100, 50), self::FIXTURE)));
        }
        $this->pool->clearCalls();
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        return array_map(static fn (object $call): string => $call->name, $this->pool->getCalls());
    }
}
