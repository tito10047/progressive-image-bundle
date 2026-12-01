# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.1.0] - 2026-12-01

### Added

- Metadata of the images on a page is no longer read from the metadata pool once per
  rendered image:
  - Within a request, each source is read once. Entries the request has already read
    are held in memory (`MetadataRegistry`, emptied on `kernel.reset`, so long-running
    workers do not carry them over to the next request).
  - `MetadataPreloaderInterface::preload(iterable $sources)` and the Twig function
    `pgi_preload_metadata(sources)` fetch a whole list in a single PSR-6 `getItems()`
    call, e.g. one `SELECT ... IN` on `cache.adapter.doctrine_dbal`.

  A list of 12 cards with a thumbnail and a shared logo each (24 images) went from 24 pool
  lookups to 13 without preloading and to 1 with it. See *Caching: One round-trip per page*.

### Changed

- Within one request (or between two `kernel.reset`s of a long-running process), a
  source's metadata is read from the pool only once. A file replaced on disk is still
  picked up right away. A pending, missing or `ttl`-limited entry that expires mid-request
  is picked up by the next request instead of the next render.

## [2.0.1-rc1] - 2026-11-29

### Changed

- Blurhash analysis no longer scales with the source resolution. `GdImageAnalyzer`
  shrinks large images with a cheap nearest-neighbour pass to 256 px before the
  area-averaged resample, and `ImagickAnalyzer` lets libjpeg decode JPEGs directly at a
  reduced DCT scale (`jpeg:size`). Both encode the hash over a 32 px sample instead of
  64 px. A 6000x3400 JPEG now takes ~50 ms with GD (was ~170 ms) and ~11 ms with Imagick
  (was ~150 ms). Hashes differ slightly from those of earlier versions (mean
  difference of the decoded placeholder ~1-2 %); dimensions are unchanged.

- `symfony/ux-twig-component` is now `^2.31|^3.0`. It was pinned to `^2.31`, so
  installing this bundle held the whole application on Symfony UX 2 — including
  `ux-live-component`, which is what a UI built on Live Components runs on. No
  source change was needed: the full suite passes unmodified against both
  ux-twig-component 2.36 and 3.5, the constraint was simply narrower than the
  code.

- Image metadata (dimensions + Blurhash) is cached in a pool of its own,
  `progressive_image.metadata_cache`, instead of `cache.app`, so it can be given a
  persistent adapter and survive deploys (see *Caching*). Each entry carries the size and
  modification time of its file and is recomputed when the file changes; entries never
  expire unless `ttl` is set. Existing entries in `cache.app` are not migrated — run
  `progressive-image:metadata:warm` once after upgrading.
- An unresolvable source is remembered as missing for `metadata.missing_ttl` (300 s)
  instead of for `ttl`, so an image uploaded after it was first referenced shows up.
- Leading slashes no longer split the metadata cache: `/uploads/a.jpg` and
  `uploads/a.jpg` share one entry.
- `ImageMetadata::$originalHash` is nullable: `null` while the Blurhash is still being
  computed outside the request. The component's error overlay now checks
  `this.hash is null and not this.placeholderPending` — update overridden
  `Image.html.twig` templates accordingly.
- `MetadataReaderInterface` gained `warm()` [BC BREAK for custom implementations].

### Deprecated

- `hash_resolution`: no analyzer has ever read it. It now triggers a deprecation when
  set and will be removed in 3.0.

### Fixed

- `GdImageAnalyzer` no longer fails on extreme aspect ratios (e.g. a 6000x10 strip),
  whose short side used to round down to a zero-pixel sample.
- In a long-running process (FrankenPHP/RoadRunner worker, a Messenger worker rendering
  templates) a variant once resolved as pending stayed pending for the life of the
  process: `ResolveVariantUrlHandler`/`ResolveFilterUrlHandler` were registered non-shared,
  but their consumers are shared services, so their memo was never discarded — the page
  kept the original-image fallback, `no-store` headers and an uncached fragment. Both
  handlers are now reset on `kernel.reset`.
- `generation.strategy: async` queued every not-yet-generated variant again on every render
  until a worker had caught up (with the Doctrine transport one `INSERT` + `COMMIT` each: a
  homepage with ~430 new variants spent 2.5 s of a 3.2 s render on it). A queued variant is
  now not queued again for `generation.pending_ttl` (300 s), across requests and servers,
  remembered in the new `progressive_image.generation_dispatch_log` pool
  (`generation.dispatch_log` to use another one).
- Variants of a missing or undecodable source were queued again on every render, retried
  three times by Messenger each, and kept the page on `no-store`. Variants of a source no
  resolver can find are no longer queued at all (checked through the new `SourceExistence`
  port, memoized per source and request) until the source appears; a variant whose fail
  marker is fresh is not queued until it expires. Either way its URL resolves to the
  original without counting as pending (the fragment cache still skips the render).
  Permanent failures (`SourceNotFound`, `InvalidSourceImage`, invalid spec) are rethrown as
  `UnrecoverableMessageHandlingException`.
- A corrupt or unsupported image file took the whole page down: the analyzer's
  `ImageProcessingException` escaped `<twig:pgi:Image>`, and with no cache entry written it
  was decoded (and failed) again on every render. `MetadataReader` now remembers such a
  source for `metadata.missing_ttl` (or until the file is replaced) and serves
  `fallback_image` if configured; the component renders the error overlay and logs a
  warning. `warm()` and the warm command still report the error.
- The test suite's kernel imported the bundle's own `config/services.php` as application
  configuration, which overrode every argument the extension sets on `MetadataReader`
  (`ttl`, `fallback_image`, `driver`, `loader`), so none of them was actually tested.

### Added

- `metadata.strategy` (`sync` | `terminate` | `async` | `manual`, default `sync`): compute
  the metadata of a source rendered for the first time in the request (as before), after
  the response, in a Messenger worker, or only on demand. Until then the image renders
  at its correct size (header dimensions via `getimagesize()`) without placeholder and is
  not fragment-cached; it is scheduled at most once per `metadata.pending_ttl`.
- `progressive-image:metadata:warm` command (sources and/or `--dir` scans; skips
  up-to-date entries, `--force` recomputes), `MetadataReaderInterface::warm()`, the
  `ComputeImageMetadata` message with its handler, `ImageMetadataDeferredEvent`, and a
  public `MetadataReaderInterface` alias for autowiring.
- `Image::isPlaceholderPending()` (`this.placeholderPending` in templates).
- A CI job, *Tests (Symfony UX 2.x)*, that pins Symfony UX back to 2.x. Every
  other job resolves to the highest version, so without it the 2.x half of the
  supported range silently stops being tested.

## [2.0.0-rc1] - 2026-08-16 [BC BREAK]

A from-scratch DDD rewrite of the Variant pipeline. First public release candidate —
expect further breaking changes before a final `2.0.0` tag.

### Added

- New **Variant pipeline**: content-addressed, deterministically-hashed image variants
  generated through a layered DDD core (Domain/Application/Infrastructure/Presentation),
  replacing the old runtime-only responsive attribute generator. Every generated size is
  identified by an HMAC hash of source + spec, so the same request from any worker
  produces the same file with no coordination needed.
- Three generation strategies — `sync`, `terminate` (`kernel.terminate`), and `async`
  (Messenger) — configurable via `generation.strategy`.
- `pgi_filter()` Twig function: resolve a `filter_sets` entry to a plain URL string
  outside `<twig:pgi:Image>` (API responses, `og:image`, sitemaps, emails). Also callable
  directly from PHP via `ResolveFilterUrlHandler` — see
  [The Twig Component → Resolving a URL from PHP](https://pgi.blue/guide/twig-component#resolving-a-url-from-php-a-controller-no-twig-at-all).
- On-the-fly HTTP resolve route (`/media/pgi/resolve/{filterSet}/{path}`), Liip-style —
  generates a variant synchronously on first `GET` and redirects to the result.
- `progressive-image:variant:warm` and `progressive-image:variant:remove` CLI commands.
- New filters: `grayscale`, `negative`, `auto_rotate`, `paste`, `relative_resize`.
- `progressive` (progressive JPEG / interlaced PNG) and `strip_metadata` encoding options,
  AVIF/WebP encoding, and format negotiation.
- Real post-processing: `jpegoptim`, `pngquant`, `cwebp`, `avifenc`.
- Optional remote/HTTP source loading (`variant_source.http`), off by default and
  allowlist-only (it's an SSRF surface).
- `FilterModifierInterface` is now actually wired up — was a documented no-op in 1.x.
- SVG sources are detected and served as-is, never rasterized through the Variant pipeline.
- `VariantStorage::list()` and `FilterSetRegistry::names()`.
- [Symfony Flex recipe](https://github.com/symfony/recipes-contrib/pull/2027) submitted —
  zero-config `composer require`, including an AssetMapper resolver chain and automatic
  responsive-stylesheet generation.

### Changed

- Documentation rebuilt around [pgi.blue](https://pgi.blue/), including a
  [migration guide from LiipImagineBundle](https://pgi.blue/guide/migrating-from-liip).

### Removed

- **LiipImagineBundle dependency purged entirely.** The bundle no longer requires or
  integrates with `liip/imagine-bundle` in any way.

### Fixed

- `asset_mapper` resolver no longer breaks container compilation on projects without
  `symfony/asset-mapper` installed — the DI reference is now optional, with a clear
  `LogicException` thrown on first actual use instead of a compile-time failure.
- The bundle's AssetMapper-registered assets now use the correct scoped npm namespace
  (`@tito10047/progressive-image-bundle`), fixing the `style.css` autoimport that silently
  never fired before.
- `generation.transport` is now actually wired into Messenger routing for the `async`
  strategy — previously ignored, silently falling back to synchronous in-process handling.
- Dozens of correctness and hardening fixes across the Variant pipeline surfaced during the
  rewrite's own code review (locking, caching, path encoding, orphaned tmp-file cleanup,
  point-of-interest cropping, preload headers) — see the git history for the full list.

### Requirements

- **PHP 8.3+** (was 8.2+) — required by `intervention/image` `^4.2`, which the Variant
  pipeline is built on.
- **Symfony 6.4, 7.4, or 8.1+**.

## [1.2.0] - 2026-08-14

### Fixed

- **Point of Interest (PoI) cropping now uses pixel coordinates**, not percentages. The `pointInterest` attribute (e.g. `pointInterest="544x320"`) is interpreted as the absolute pixel position of the focal point in the original image.
- **PoI cropping now scales the image instead of cutting at original resolution.** The bundle finds the largest region in the original image whose aspect ratio matches the requested output, centres that region on the focal point (clamping at edges), and scales the result down to the target size. Previously the exact target size was cut from the original without any scaling, which produced crops at full original resolution and often placed the focal point at the wrong position.

## [1.1.0] - 2026-01-17 [BC BREAK]

### Changed

- Changed responsive image rendering to use the `<picture>` element with multiple `<source>` tags instead of a single `<img>` with combined `srcset`.
- **BC Break:** `ResponsiveAttributeGenerator::generate()` now returns `ResponsiveAttributesInterface` instead of an `array`.
- Updated Twig component `Image` to support the new `<picture>` structure.
- Added support for custom modifiers in responsive selectors (e.g., `lg:4|circle`).

### Added

- Added `ResponsiveAttributesInterface`, `ResponsiveSourceInterface` and their default implementations.
- Added `DefaultResponsiveImageUrlGenerator` as a fallback when `LiipImagineBundle` is not available.

## [1.0.3] - 2026-01-14

### Added

- Added Symfony command `progressive-image:generate-custom-css` to generate CSS for custom frameworks.

