<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Service;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Tito10047\ProgressiveImageBundle\Analyzer\ImageAnalyzerInterface;
use Tito10047\ProgressiveImageBundle\DTO\ImageMetadata;
use Tito10047\ProgressiveImageBundle\Event\ImageMetadataDeferredEvent;
use Tito10047\ProgressiveImageBundle\Event\ImageNotFoundEvent;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Exception\PathResolutionException;
use Tito10047\ProgressiveImageBundle\Exception\UnsupportedImageTypeException;
use Tito10047\ProgressiveImageBundle\Loader\LoaderInterface;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataCacheEntry;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataCacheKey;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataRegistry;
use Tito10047\ProgressiveImageBundle\Resolver\PathResolverInterface;

final class MetadataReader implements MetadataReaderInterface
{
    private readonly MetadataRegistry $registry;

    /**
     * @param bool              $deferAnalysis Render sources seen for the first time with their dimensions
     *                                         only and leave the analysis to ImageMetadataDeferredEvent
     *                                         listeners, instead of analyzing them within the request
     * @param int               $pendingTtl    Seconds a deferred source keeps its provisional metadata
     *                                         before it is deferred (and the event dispatched) again
     * @param int               $missingTtl    Seconds an unresolvable or unanalyzable source is remembered
     *                                         as such
     * @param ?MetadataRegistry $registry      Entries the current request already read, consulted
     *                                         before the pool; shared with the metadata preloader
     */
    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly CacheInterface $cache,
        private readonly ImageAnalyzerInterface $analyzer,
        private readonly LoaderInterface $loader,
        private readonly PathResolverInterface $pathResolver,
        private readonly ?int $ttl,
        private readonly ?string $fallbackPath,
        private readonly bool $deferAnalysis = false,
        private readonly int $pendingTtl = 300,
        private readonly int $missingTtl = 300,
        ?MetadataRegistry $registry = null,
    ) {
        $this->registry = $registry ?? new MetadataRegistry();
    }

    public function getMetadata(string $src): ImageMetadata
    {
        $computed = false;
        $entry = $this->fetch($src, function (ItemInterface $item) use ($src, &$computed): MetadataCacheEntry {
            $computed = true;

            return $this->computeOnMiss($src, $item);
        });

        // Dispatched only once the entry is stored, so listeners (which may well call
        // warm() for this very source) never run inside the cache computation.
        if ($computed && $entry->isUnresolvable()) {
            $this->dispatchEvent($src);
        } elseif ($computed && null !== $entry->metadata && !$entry->isComplete()) {
            $this->dispatcher->dispatch(new ImageMetadataDeferredEvent($src), ImageMetadataDeferredEvent::NAME);
        }

        if (null !== $entry->metadata) {
            return $entry->metadata;
        }

        if (null !== $this->fallbackPath) {
            return $this->getFallbackMetadata($this->fallbackPath);
        }

        if (null !== $error = $entry->analysisError()) {
            throw new ImageProcessingException(\sprintf('Source image "%s" cannot be analyzed: %s', $src, $error));
        }

        throw new PathResolutionException(\sprintf('Source image not resolvable "%s"', $src));
    }

    public function warm(string $src, bool $force = false): bool
    {
        $analyzed = false;
        $analyze = function (ItemInterface $item) use ($src, &$analyzed): MetadataCacheEntry {
            $analyzed = true;

            return $this->analyze($this->pathResolver->resolve($src), $item);
        };

        // Straight from the pool: what this request read earlier may be exactly the
        // provisional entry being replaced here.
        $key = MetadataCacheKey::for($src);
        $entry = $force ? $this->refresh($key, $analyze) : $this->load($key, $analyze);
        if (!$entry->isComplete()) {
            // A provisional or unresolvable entry is still within its TTL: replace it now.
            $this->refresh($key, $analyze);
        }

        // Dropped rather than updated, so warming a whole library from one process does
        // not fill the registry; the next read of this source goes to the pool again.
        $this->registry->forget($key);

        return $analyzed;
    }

    public function dispatchEvent(string $src): void
    {
        $this->dispatcher->dispatch(
            new ImageNotFoundEvent($src, get_class($this->loader)),
            ImageNotFoundEvent::NAME
        );
    }

    /**
     * Reads a source for rendering: from the registry when this request already read (or
     * preloaded) it, from the pool otherwise.
     *
     * @param \Closure(ItemInterface): MetadataCacheEntry $compute
     */
    private function fetch(string $src, \Closure $compute): MetadataCacheEntry
    {
        $key = MetadataCacheKey::for($src);
        $entry = $this->registry->get($key);
        if (null === $entry) {
            $entry = $this->load($key, $compute);
        } elseif ($entry->isStale()) {
            $entry = $this->refresh($key, $compute);
        }

        $this->registry->set($key, $entry);

        return $entry;
    }

    /**
     * @param \Closure(ItemInterface): MetadataCacheEntry $compute
     */
    private function load(string $key, \Closure $compute): MetadataCacheEntry
    {
        $entry = $this->cache->get($key, $compute);

        return $entry->isStale() ? $this->refresh($key, $compute) : $entry;
    }

    /**
     * @param \Closure(ItemInterface): MetadataCacheEntry $compute
     */
    private function refresh(string $key, \Closure $compute): MetadataCacheEntry
    {
        // An infinite beta is the cache contract's way to force a recomputation.
        return $this->cache->get($key, $compute, \INF);
    }

    private function computeOnMiss(string $src, ItemInterface $item): MetadataCacheEntry
    {
        try {
            $path = $this->pathResolver->resolve($src);
        } catch (PathResolutionException) {
            // Remembered for a while instead of not at all: otherwise a permanently broken
            // $src would re-run resolve() and re-dispatch ImageNotFoundEvent on every request.
            $item->expiresAfter($this->missingTtl);

            return MetadataCacheEntry::unresolvable();
        }

        if ($this->deferAnalysis && null !== $dimensions = self::readDimensions($path)) {
            $item->expiresAfter($this->pendingTtl);

            return MetadataCacheEntry::forMetadata(new ImageMetadata(null, $dimensions[0], $dimensions[1]), $path);
        }

        // Without readable header dimensions (a remote source, or a format getimagesize()
        // does not know) there is nothing worth rendering provisionally: analyze right away.
        try {
            return $this->analyze($path, $item);
        } catch (ImageProcessingException|UnsupportedImageTypeException $e) {
            // Remembered like a missing source, so a corrupt upload is not decoded again on
            // every render; replacing the file invalidates the entry through its fingerprint.
            $item->expiresAfter($this->missingTtl);

            return MetadataCacheEntry::unanalyzable($path, $e->getMessage());
        }
    }

    private function analyze(string $path, ItemInterface $item): MetadataCacheEntry
    {
        if ($this->ttl) {
            $item->expiresAfter($this->ttl);
        }

        return MetadataCacheEntry::forMetadata($this->analyzer->analyze($this->loader, $path), $path);
    }

    /**
     * @throws PathResolutionException
     */
    private function getFallbackMetadata(string $fallbackPath): ImageMetadata
    {
        // Keyed by the fallback path itself (not by whichever original $src fell back to
        // it), so every broken $src shares this single cache entry instead of each one
        // separately recomputing and storing an identical copy of the fallback image's
        // (potentially expensive, e.g. blurhash) metadata.
        try {
            $entry = $this->fetch($fallbackPath, function (ItemInterface $item) use ($fallbackPath): MetadataCacheEntry {
                return $this->analyze($this->pathResolver->resolve($fallbackPath), $item);
            });
        } catch (PathResolutionException $fallbackException) {
            $this->dispatchEvent($fallbackPath);

            throw $fallbackException;
        }

        if (null === $entry->metadata) {
            // The fallback path itself was rendered (and found missing) as a regular source.
            throw new PathResolutionException(\sprintf('Fallback image not resolvable "%s"', $fallbackPath));
        }

        return $entry->metadata;
    }

    /**
     * Reads the dimensions from the image header only, without decoding any pixel data.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function readDimensions(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        // getimagesize() reports truncated or unknown files through a notice on top of its
        // false return value; the return value is all this method needs.
        set_error_handler(static fn (): bool => true);
        try {
            $size = getimagesize($path);
        } finally {
            restore_error_handler();
        }

        if (false === $size || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        return [$size[0], $size[1]];
    }
}
