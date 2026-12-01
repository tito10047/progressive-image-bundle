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
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;
use Tito10047\ProgressiveImageBundle\Service\MetadataPreloaderInterface;
use Tito10047\ProgressiveImageBundle\Service\MetadataReaderInterface;
use Tito10047\ProgressiveImageBundle\Tests\Integration\PGITestCase;
use Twig\Environment;

/**
 * Counts the round-trips a page of images costs the metadata pool: a card list of 12
 * thumbnails plus a logo shared by every card (24 rendered images, 13 distinct sources).
 */
final class MetadataBatchLoadingTest extends PGITestCase
{
    private const CARDS = 12;

    private const LIST_TEMPLATE = <<<'TWIG'
        {% for card in cards %}
            <twig:pgi:Image :src="card.thumbnail" alt="Thumbnail" />
            <twig:pgi:Image :src="card.logo" alt="Logo" />
        {% endfor %}
        TWIG;

    private const PRELOADED_LIST_TEMPLATE = <<<'TWIG'
        {% do pgi_preload_metadata(cards|map(card => card.thumbnail)|merge(cards|map(card => card.logo))) %}
        TWIG.self::LIST_TEMPLATE;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/pgi_metadata_batch_'.bin2hex(random_bytes(6));
        $fs = new Filesystem();
        $fs->copy(__DIR__.'/Fixtures/images/test.png', $this->root.'/logo.png');
        for ($i = 0; $i < self::CARDS; ++$i) {
            $fs->copy(__DIR__.'/Fixtures/images/test.png', $this->root."/thumb_{$i}.png");
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
        parent::tearDown();
    }

    public function testWithoutPreloadEveryDistinctSourceIsLookedUpOncePerRequest(): void
    {
        $this->boot();
        $this->warmAll();
        $this->nextRequest();

        $this->renderList(self::LIST_TEMPLATE);

        $this->assertSame(['get' => self::CARDS + 1], $this->lookups(), 'The shared logo must be read from the pool once, not once per card.');
    }

    public function testPreloadedListCostsASingleRoundTrip(): void
    {
        $this->boot();
        $this->warmAll();
        $this->nextRequest();

        $html = $this->renderList(self::PRELOADED_LIST_TEMPLATE);

        $this->assertSame(['getItems' => 1], $this->lookups());
        $this->assertSame(2 * self::CARDS, substr_count($html, '--img-width: 100px;'));
        $this->assertSame(2 * self::CARDS, preg_match_all('/hash-value="L[^"]{5,}"/', $html));
    }

    public function testPreloadOnAColdCacheStillComputesAndStoresEveryMiss(): void
    {
        $this->boot();

        $html = $this->renderList(self::PRELOADED_LIST_TEMPLATE);

        $this->assertSame(['getItems' => 1, 'get' => self::CARDS + 1], $this->lookups(), 'Each miss is computed (and stored) through the pool once.');
        $this->assertSame(2 * self::CARDS, preg_match_all('/hash-value="L[^"]{5,}"/', $html));

        $this->nextRequest();
        $this->renderList(self::PRELOADED_LIST_TEMPLATE);

        $this->assertSame(['getItems' => 1], $this->lookups(), 'The next request is served from the stored entries.');
    }

    public function testKernelResetForgetsWhatTheLastRequestRead(): void
    {
        $this->boot();
        $this->warmAll();
        $this->nextRequest();
        $this->renderList(self::LIST_TEMPLATE);

        $this->nextRequest();
        $this->renderList(self::LIST_TEMPLATE);

        $this->assertSame(['get' => self::CARDS + 1], $this->lookups(), 'A long-running worker must not serve one request from what an earlier one read.');
    }

    public function testReplacedFileIsReanalyzedEvenWhenPreloaded(): void
    {
        $this->boot();
        $this->warmAll();
        $this->nextRequest();

        (new Filesystem())->copy(__DIR__.'/../Fixtures/test_800x800.png', $this->root.'/logo.png', true);
        touch($this->root.'/logo.png', time() + 10);

        $html = $this->renderList(self::PRELOADED_LIST_TEMPLATE);

        $this->assertSame(self::CARDS, substr_count($html, '--img-width: 800px;'));
    }

    public function testPreloaderIsAPublicService(): void
    {
        $this->boot();

        $this->assertInstanceOf(MetadataPreloaderInterface::class, self::getContainer()->get(MetadataPreloaderInterface::class));
    }

    private function boot(): void
    {
        self::bootKernel([
            'progressive_image' => [
                'resolvers' => ['default' => ['type' => 'filesystem', 'roots' => [$this->root]]],
                'cache' => 'test.traced_metadata_pool',
                // Isolates the metadata pool: a fragment cache hit skips the component (and
                // its metadata lookup) altogether.
                'image_cache_enabled' => false,
            ],
        ], static function (ContainerBuilder $container): void {
            $container->setDefinition('test.traced_metadata_pool', new Definition(TraceableAdapter::class, [new Definition(ArrayAdapter::class)]))
                ->setPublic(true);
        });
    }

    private function warmAll(): void
    {
        $reader = self::getContainer()->get(MetadataReaderInterface::class);
        $this->assertInstanceOf(MetadataReaderInterface::class, $reader);
        foreach ($this->sources() as $src) {
            $reader->warm($src);
        }
    }

    /**
     * What the kernel does between two requests of a long-running worker (and what a
     * Messenger worker does between two messages).
     */
    private function nextRequest(): void
    {
        $resetter = self::getContainer()->get('services_resetter');
        $this->assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        $this->pool()->clearCalls();
    }

    private function renderList(string $template): string
    {
        $twig = self::getContainer()->get('twig');
        $this->assertInstanceOf(Environment::class, $twig);
        $cards = [];
        for ($i = 0; $i < self::CARDS; ++$i) {
            $cards[] = ['thumbnail' => "/thumb_{$i}.png", 'logo' => '/logo.png'];
        }

        return $twig->createTemplate($template)->render(['cards' => $cards]);
    }

    /**
     * @return list<string>
     */
    private function sources(): array
    {
        $sources = ['/logo.png'];
        for ($i = 0; $i < self::CARDS; ++$i) {
            $sources[] = "/thumb_{$i}.png";
        }

        return $sources;
    }

    /**
     * Read calls made to the pool, by method — each is one round-trip to a networked backend.
     *
     * @return array<string, int>
     */
    private function lookups(): array
    {
        $lookups = [];
        foreach ($this->pool()->getCalls() as $call) {
            if (\in_array($call->name, ['get', 'getItem', 'getItems', 'hasItem'], true)) {
                $lookups[$call->name] = ($lookups[$call->name] ?? 0) + 1;
            }
        }

        return $lookups;
    }

    private function pool(): TraceableAdapter
    {
        $pool = self::getContainer()->get('test.traced_metadata_pool');
        $this->assertInstanceOf(TraceableAdapter::class, $pool);

        return $pool;
    }
}
