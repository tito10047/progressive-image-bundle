# Caching

This page covers two caches the bundle keeps: the **metadata cache** (dimensions and
Blurhash of every source image) and the optional **fragment cache** (the rendered HTML of
`<twig:pgi:Image>`). Neither of them is the **Variant Store**
([Storage](/guide/variant-pipeline/storage)), which holds the *generated image files
themselves* and is never called a cache in this codebase.

## Image metadata

Rendering `<twig:pgi:Image>` needs the source's dimensions (to reserve space, zero CLS)
and its Blurhash (the placeholder). Computing them means decoding the image, so they are
cached per source in a pool of their own, `progressive_image.metadata_cache`.

### Keep it across deploys

By default the pool uses the same adapter as `cache.app`, which lives in `var/cache` and is
therefore empty after every `cache:clear` or deploy — and the first visitors of every page
then pay for analyzing all its images. Give the pool a persistent adapter:

```yaml
# config/packages/cache.yaml
framework:
    cache:
        pools:
            progressive_image.metadata_cache:
                adapter: cache.adapter.redis        # or cache.adapter.doctrine_dbal, ...
```

On Symfony versions with a share directory (`%kernel.share_dir%`, set through
`APP_SHARE_DIR`), the filesystem adapter of `cache.app` stores its files there, so pointing
the share directory at one your deploy tool keeps between releases works too. Persistence is safe: every entry carries the size and
modification time of the file it was computed from, so replacing or editing a file
invalidates its entry on the next render. Complete entries never expire unless `ttl` is
set.

To keep using another service altogether, set `progressive_image.cache` to its id.

### One round-trip per page

A source's metadata is read from the pool when the image renders. Each read is one
round-trip to the backend, e.g. one `SELECT` on `cache.adapter.doctrine_dbal` or one `GET`
on Redis. Two things keep a page from paying one per image:

- **Within a request, every source is read once.** Entries the request has already read
  are kept in memory (`MetadataRegistry`), so a logo repeated on every card costs one
  lookup, not one per card. The memory is emptied on `kernel.reset`: between two requests
  of a long-running worker (FrankenPHP worker mode, RoadRunner, ...) and between two
  Messenger messages. An entry held in memory is still checked against its file, so a
  replaced file is picked up right away. TTL-based changes (`pending_ttl`, `missing_ttl`,
  `ttl`) are picked up by the next request.
- **A list can be fetched in one batch.** Preload its sources before rendering it. The
  sources are fetched with a single PSR-6 `getItems()` call (one `SELECT ... IN (...)` on
  DBAL/PDO, one `MGET` on Redis), and rendering them afterwards costs the pool nothing:

```twig
{% do pgi_preload_metadata(restaurants|map(r => r.thumbnail)|merge(restaurants|map(r => r.logo))) %}

{% for restaurant in restaurants %}
    <twig:pgi:Image :src="restaurant.thumbnail" alt="" />
    <twig:pgi:Image :src="restaurant.logo" alt="" />
{% endfor %}
```

or from PHP, e.g. in the controller that loads the list:

```php
use Tito10047\ProgressiveImageBundle\Service\MetadataPreloaderInterface;

public function __construct(private MetadataPreloaderInterface $metadataPreloader) {}

// ...
$this->metadataPreloader->preload(array_map(fn (Restaurant $r) => $r->getThumbnail(), $restaurants));
```

Pass the same values the template passes as `src`. `null` and empty values are skipped,
and so are sources this request has already read. A source that is not cached yet is left
alone. Rendering it computes and stores its metadata exactly as without preloading, so a
cold cache costs one `getItems()` plus one lookup per missing source, and the next request
costs only the `getItems()`. Preloading never changes what is rendered, only how many
round-trips it takes.

Batching needs a PSR-6 pool (`Psr\Cache\CacheItemPoolInterface`). Every Symfony cache pool
is one. If `progressive_image.cache` names a service that only implements the contracts
`CacheInterface`, preloading does nothing (a notice is logged once) and each source is
read on its own.

`preload` here is not the `preload` prop of `<twig:pgi:Image>`, which emits
`<link rel="preload">` for the browser.

### Keep it out of the request

`metadata.strategy` decides what happens when a source is rendered for the first time:

| Strategy | First render | Analysis runs |
|---|---|---|
| `sync` (default) | complete | in the request |
| `terminate` | dimensions only | on `kernel.terminate`, after the response is sent (PHP-FPM) |
| `async` | dimensions only | in a Messenger worker (`ComputeImageMetadata`, routed to `metadata.transport`) |
| `manual` | dimensions only | only through `progressive-image:metadata:warm` or `MetadataReaderInterface::warm()` |

"Dimensions only" means the image renders at its correct size (read from the file header
by `getimagesize()`, without decoding it) but without placeholder until its analysis has
run. Such a source is scheduled once per `metadata.pending_ttl` (default 300 s), not on
every render, and its rendered HTML is never fragment-cached. Every strategy except
`sync` dispatches an `ImageMetadataDeferredEvent` for such a source, so an application can
also schedule the analysis its own way.

### Warm it ahead of time

Compute metadata before any visitor needs it — on deploy, or after a bulk import:

```bash
php bin/console progressive-image:metadata:warm --dir=public/uploads
php bin/console progressive-image:metadata:warm /uploads/hero.jpg /images/logo.png
```

A scanned file's `src` is its path relative to `--base-dir` (default: `public`), with a
leading slash; leading slashes are not significant, `/uploads/a.jpg` and `uploads/a.jpg`
share one entry. Sources whose cached metadata is still up to date are skipped, so the
command only pays for what changed; `--force` recomputes everything.

From application code — e.g. right after an upload — call
`Tito10047\ProgressiveImageBundle\Service\MetadataReaderInterface::warm($src)`, or
dispatch a `Tito10047\ProgressiveImageBundle\Metadata\ComputeImageMetadata` message to
do it in a worker.

### Missing images

A source that does not resolve is remembered as missing for `metadata.missing_ttl`
(default 300 s): it renders with the error overlay (or `fallback_image`), and
`ImageNotFoundEvent` is dispatched once per period instead of on every render.

## Enabling fragment caching

```yaml
progressive_image:
    image_cache_enabled: true
    image_cache_service: 'cache.my_cache' # must be a tag-aware pool
    ttl: 3600
```

```yaml
# config/packages/framework.yaml
framework:
    cache:
        pools:
            cache.my_cache:
                tags: true
```

`image_cache_service` must resolve to a `Symfony\Contracts\Cache\TagAwareCacheInterface`
(or carry the `cache.taggable` tag) — this is checked **at compile time**
(`CheckCacheInterfacePass`), so a misconfigured pool breaks `cache:clear`, not a live
request.

## How it works

`TransparentImageCacheSubscriber` hooks into Symfony UX Twig Component's own render
lifecycle (`PreCreateForRenderEvent`/`PreRenderEvent`) and transparently wraps **every**
`pgi:Image` render, without any change to your templates:

1. **`onPreCreate`** — computes a cache key from an md5 hash of the component's raw input
   props (`src`, `sizes`, `filter`, `context`, ...) and checks the cache. On a hit, the
   cached HTML is used directly and the component never even mounts.
2. **`onPreRender`** (only reached on a miss) — swaps the template for
   `templates/cache_wrapper.html.twig`, which includes the real component output through
   the `pgi_cache_save` Twig filter (`TransparentCacheExtension`). That filter stores the
   rendered HTML under the same key, tagged `pgi_tag_<md5(src)>` — so invalidating a
   specific source's cached HTML is `cache.my_cache->invalidateTags(['pgi_tag_'.md5($src)])`.

Both stages key off the component's *raw input props* (not post-mount defaults), so two
images with the same effective config but props supplied in a different order still hit
the same cache key deterministically (props are always the same associative structure).

## Pending variants are never cached

If a render dispatched a variant generation that's still pending
(`PendingGenerationTracker::hasPending()`), **both** cache paths skip it:

- `pgi_cache_save` returns the content unsaved — caching now would freeze the
  original-image fallback into the fragment cache long after the real variant becomes
  ready.
- `ResponseCacheOverrideListener` (a `kernel.response` listener at priority `-1024`, so it
  runs *after* Symfony's own `#[Cache]` attribute listener and wins) forces the whole HTTP
  response to `Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0` +
  `Surrogate-Control: no-store`, and strips `ETag`/`Last-Modified`/`Expires` — regardless of
  what your controller or `#[Cache]` attribute said. This protects browser caches, reverse
  proxies, and CDNs alike from caching a page that's currently showing a stand-in image.

The same applies to an image whose [metadata](#keep-it-out-of-the-request) is still being
computed: `TransparentImageCacheSubscriber` does not wrap such a render for caching, so the
fragment is cached on the first render that has its placeholder.

This is exactly why [Storage](/guide/variant-pipeline/storage) and this page are separate
concepts: a "pending" state only exists in the Variant pipeline, but it needs to reach
into *this* HTML/HTTP caching layer to avoid freezing a stale render.
