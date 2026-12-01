<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Tito10047\ProgressiveImageBundle\Analyzer\GdImageAnalyzer;
use Tito10047\ProgressiveImageBundle\Loader\FileSystemLoader;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataRegistry;
use Tito10047\ProgressiveImageBundle\Metadata\PoolMetadataPreloader;
use Tito10047\ProgressiveImageBundle\Resolver\FileSystemResolver;
use Tito10047\ProgressiveImageBundle\Service\MetadataReader;
use Tito10047\ProgressiveImageBundle\Tests\Fixtures\CountingPdo;

/**
 * Preloading against real Symfony adapters, the SQL one counted in statements actually sent
 * to the database (PdoAdapter shares its query shape with DoctrineDbalAdapter).
 */
final class MetadataPreloadAdaptersTest extends TestCase
{
    private const SOURCES = 12;

    private static string $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir().'/pgi_preload_adapters_'.bin2hex(random_bytes(6));
        $fs = new Filesystem();
        for ($i = 0; $i < self::SOURCES; ++$i) {
            $fs->copy(__DIR__.'/../Fixtures/test.png', self::$root."/images/{$i}.png");
        }
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(self::$root);
    }

    /**
     * @return iterable<string, array{\Closure(): AdapterInterface}>
     */
    public static function adapters(): iterable
    {
        yield 'array' => [static fn (): AdapterInterface => new ArrayAdapter()];
        yield 'filesystem' => [static fn (): AdapterInterface => new FilesystemAdapter('', 0, self::$root.'/cache_'.bin2hex(random_bytes(4)))];
        yield 'tag aware filesystem' => [static fn (): AdapterInterface => new TagAwareAdapter(new FilesystemAdapter('', 0, self::$root.'/cache_'.bin2hex(random_bytes(4))))];
        yield 'array in front of filesystem' => [static fn (): AdapterInterface => new ChainAdapter([new ArrayAdapter(), new FilesystemAdapter('', 0, self::$root.'/cache_'.bin2hex(random_bytes(4)))])];
    }

    /**
     * @param \Closure(): AdapterInterface $adapter
     */
    #[DataProvider('adapters')]
    public function testPreloadedReadsMatchUnbatchedOnesAndCostOneCall(\Closure $adapter): void
    {
        $pool = new TraceableAdapter($adapter());
        $registry = new MetadataRegistry();
        $reader = $this->reader($pool, $registry);
        $preloader = new PoolMetadataPreloader($pool, $registry);

        // Cold: preloading finds nothing, every read computes and stores.
        $preloader->preload($this->sources());
        $computed = array_map($reader->getMetadata(...), $this->sources());

        $registry->reset();
        $pool->clearCalls();

        $preloader->preload($this->sources());
        $preloaded = array_map($reader->getMetadata(...), $this->sources());

        $this->assertSame(['getItems'], array_map(static fn (object $call): string => $call->name, $pool->getCalls()));
        $this->assertEquals($computed, $preloaded);
    }

    /**
     * @param \Closure(): AdapterInterface $adapter
     */
    #[DataProvider('adapters')]
    public function testClearingThePoolInvalidatesTheNextRequest(\Closure $adapter): void
    {
        $pool = new TraceableAdapter($adapter());
        $registry = new MetadataRegistry();
        $reader = $this->reader($pool, $registry);
        $preloader = new PoolMetadataPreloader($pool, $registry);
        $preloader->preload($this->sources());
        array_map($reader->getMetadata(...), $this->sources());

        $pool->clear();
        $registry->reset();
        $preloader->preload($this->sources());

        $this->assertSame(0, $registry->count());
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testSqlPoolAnswersAPreloadedPageWithOneSelect(): void
    {
        $pdo = new CountingPdo('sqlite::memory:');
        $pool = new PdoAdapter($pdo);
        $pool->createTable();
        $registry = new MetadataRegistry();
        $reader = $this->reader($pool, $registry);
        $preloader = new PoolMetadataPreloader($pool, $registry);
        // Every source rendered twice, e.g. a thumbnail and its lightbox version.
        $page = [...$this->sources(), ...$this->sources()];
        array_map($reader->getMetadata(...), $page);

        $registry->reset();
        $pdo->statements = [];
        array_map($reader->getMetadata(...), $page);
        $unbatched = $pdo->statements;

        $registry->reset();
        $pdo->statements = [];
        $preloader->preload($page);
        array_map($reader->getMetadata(...), $page);

        $this->assertCount(self::SOURCES, $unbatched, 'Without preloading: one SELECT per distinct source.');
        $this->assertCount(1, $pdo->statements);
        $this->assertStringStartsWith('SELECT', $pdo->statements[0]);
    }

    private function reader(AdapterInterface $pool, MetadataRegistry $registry): MetadataReader
    {
        return new MetadataReader(
            new EventDispatcher(),
            $pool,
            new GdImageAnalyzer(),
            new FileSystemLoader(),
            new FileSystemResolver([self::$root]),
            null,
            null,
            registry: $registry,
        );
    }

    /**
     * @return list<string>
     */
    private function sources(): array
    {
        return array_map(static fn (int $i): string => "/images/{$i}.png", range(0, self::SOURCES - 1));
    }
}
