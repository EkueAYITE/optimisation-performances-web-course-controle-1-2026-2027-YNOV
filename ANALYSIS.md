# Web Performance Analysis & Optimization Report — `/carousel` (*Galaxie Boissières*)

**Target Route:** `GET /carousel`  
**Stack:** PHP 8.4, Symfony 7.2, Doctrine ORM/DBAL, Tailwind CSS, Symfony AssetMapper, PostgreSQL  
**Production Constraints:** Single VPS (2 vCPU cores, 2 GB RAM) located in Canada (North America), serving primarily French-speaking guitar customers (`Bienvenue dans la Galaxie Boissières`), with access strictly limited to application source code and the database.

---

## 1. Introduction: Why Web Performance Matters

For an e-commerce and custom-luthiery showcase such as *Guitare Boissières*, web performance is not an abstract engineering metric—it directly governs **visibility, visitor retention, and revenue**:

1. **Conversion Rate & Bounce Rate:** Custom electric guitars are high-consideration purchases. When a showcase page stalls for tens of seconds or leaves users staring at a blank screen, visitors abandon the site before seeing a single instrument. Industry research consistently shows that bounce probability rises sharply as page load exceeds 3 seconds.
2. **Search Engine Optimization (SEO) & Core Web Vitals:** Google incorporates Core Web Vitals—**LCP** (Largest Contentful Paint), **INP/TBT** (Interaction to Next Paint / Total Blocking Time), and **CLS** (Cumulative Layout Shift)—alongside crawlability, mobile viewport configuration, and metadata into search rankings. Poor performance suppresses organic traffic ("little to no visitors").
3. **Resource Efficiency on a Constrained VPS (2 vCPU / 2 GB RAM):** Every unnecessary SQL query, ORM entity hydration, or PHP-mediated static file request consumes CPU cycles and memory. Under concurrent traffic, a server spending hundreds of milliseconds of PHP/DB work or streaming hundreds of megabytes per page view quickly exhausts worker capacity and RAM.
4. **Geographic Latency Amplification (Canada → France):** Because the VPS is hosted in North America while the storefront content and target audience are French, every uncached network round-trip pays a ~100–150 ms transatlantic RTT penalty. Minimizing request count, payload size, and enabling HTTP caching is therefore essential.
5. **Digital Sustainability:** Serving 700+ MB of uncompressed DSLR photographs to render a single catalog page wastes massive bandwidth and client battery/CPU on mobile devices.

---

## 2. Hypotheses (What Was Wrong with the Application)

Auditing the codebase, database dump (`app/var/db.sql`), asset directory (`app/assets/img/`), and HTTP behavior revealed six compounding bottlenecks:

### H1 — Unoptimized Raw DSLR Media Payload (702.70 MB on `/carousel`)
- `app/assets/img/` contains **230 files** totaling **917.28 MiB** (145 `.JPG` files = 903.73 MB, up to **18.39 MB** for a single `6000×4000` Sony ILCE-7M3 photo with full EXIF metadata).
- On `/carousel`, `app/templates/carousel/index.html.twig` eagerly renders **all 121 images** across **21 guitar sections** (`21 main images = 150.65 MB` + `100 thumbnails = 552.05 MB` = **702.70 MB / 736,830,765 bytes**).
- Thumbnails displayed at only `max-h-14` (**56 px** tall) were downloading full `6000×4000` ~5–18 MB JPEG files.
- There was **no WebP/AVIF conversion**, **no responsive `srcset`/`sizes`**, and **no `loading="lazy"`** on below-the-fold images or thumbnails.

### H2 — Severe SQL N+1 Query Problem & Missing Database Indexes
- `App\Controller\CarouselController::index()` fetched all `Galaxy` rows (`findAll()`), then inside a `foreach ($galaxies as $galaxy)` loop queried `ModelesRepository::find()`, then `ModelesFilesRepository::findBy()`, and inside an inner `foreach ($modelesFiles)` loop queried `DirectusFilesRepository::find()`.
- For the 21 published guitars and 121 images, this triggered **164 SQL queries per page load** (`1 galaxy + 21 modeles + 21 modeles_files + 121 directus_files`).
- Furthermore, the `Modeles` lookup was completely redundant (`galaxy.modele` directly matches `modeles_files.modeles_id`), all queries executed `SELECT *` across ~40 unused columns, and full Doctrine ORM entities were hydrated into memory—wasting RAM on a 2 GB VPS.
- `app/var/db.sql` defined only primary keys on `galaxy`, `modeles`, `modeles_files`, and `directus_files`: **zero indexes** existed on `galaxy(status, sort)`, `galaxy(modele)`, `modeles_files(modeles_id)`, or `modeles_files(directus_files_id)`, forcing sequential scans (`Seq Scan`).

### H3 — Symfony AssetMapper Scanning 960 MB & Serving Media Through PHP
- `app/templates/carousel/index.html.twig` referenced every image via Symfony AssetMapper (`{{ asset('img/' ~ ...) }}`), and `app/config/packages/asset_mapper.yaml` scanned all of `app/assets/`.
- In `dev` mode (and during compilation), AssetMapper walked and digested all 230 raw image files (~917 MiB) and routed asset requests through PHP, monopolizing single-threaded/worker PHP processes and delaying both HTML and CSS delivery.

### H4 — Zero Application Cache, Zero HTTP Caching, and No Compression
- `CarouselController` returned default uncacheable headers (`Cache-Control: no-cache, private`) with no `ETag` and no conditional `304 Not Modified` support.
- No `CacheInterface` pool cached the assembled carousel dataset, forcing full database + template work on every hit.
- Responses had **no `Content-Encoding: gzip`**, transferring full uncompressed HTML (`66,482 B`) over the transatlantic link.

### H5 — Frontend Core Web Vitals, Accessibility, and SEO Deficiencies
- **CLS & Rendering:** `<img>` tags had no `width` or `height` attributes, causing layout shifts while images decoded; offscreen sections lacked `content-visibility: auto`.
- **LCP Discovery:** The hero/first guitar image had neither `<link rel="preload">` nor `fetchpriority="high"`, and had to wait behind blocking CSS.
- **Unminified CSS:** `app/var/tailwind/app.built.css` was **13,015 bytes** unminified.
- **Interactivity Gap:** Clicking thumbnails did nothing—users could not preview alternate angles in the main frame.
- **Accessibility & SEO:** `app/templates/base.html.twig` lacked `lang="fr"`, `<meta name="viewport">`, and `<meta name="description">`; all 121 `<img>` tags lacked `alt` attributes; `<h2>` wrapped `<p>` tags stored in `galaxy.title` (invalid HTML nesting); and `app/public/robots.txt` was missing.

### H6 — Development Configuration Default (`APP_ENV=dev`)
- `app/.env.dist` ships with `APP_ENV=dev`, enabling Symfony's WebProfiler, debug container checks, uncompiled AssetMapper serving, and `X-Robots-Tag: noindex` (blocking search indexing).

---

## 3. Tests and Measurements (Baseline)

### Measurement Methodology & Tools
- **Lighthouse CLI** (Headless Chrome, Mobile default throttling + `--preset=desktop`, `--max-wait-for-load=120000`) for Core Web Vitals (`FCP`, `LCP`, `CLS`, `TBT`, `Speed Index`) and category scores (`Performance`, `Accessibility`, `Best Practices`, `SEO`).
- **HTTP Timing (`curl` / Python `urllib`)** for TTFB, total transfer time, response headers, wire size, and conditional `304` validation.
- **Symfony Web Profiler** (`time`, `db`, `memory` panels) for exact SQL statement counts, DB query time, framework initialization time, and peak PHP memory.
- **PostgreSQL `EXPLAIN (ANALYZE, BUFFERS)`** via `psql` to inspect query execution plans and buffer hits.
- **Filesystem & SQL Audit** (Python) to quantify exact image counts, dimensions, and byte weights across `app/assets/img/` and `app/var/db.sql`.

> **Environment Note:** Tests ran locally inside the project's Docker setup (`php:8.4-apache` + `postgres` on Docker Desktop for Windows bind-mounts) using `php -S 0.0.0.0:8000 -t public/` as instructed in `README.md`. Because `php -S` is single-threaded and Docker bind-mounts incur filesystem stat overhead, absolute baseline and optimized timings are compared apples-to-apples under identical conditions, and optimized benchmarks are reported in both `dev` mode and `prod` mode (`APP_ENV=prod`, `APP_DEBUG=0`, compiled assets, optimized Composer autoloader).

### Recorded Baseline Metrics (Before Optimization)

| Metric / Audit | Baseline Value (Before) | Evidence / Notes |
| --- | --- | --- |
| **SQL Queries per Request** | **164 queries** (`156.83 ms` DB time) | Symfony Profiler (`6aa080`): 4 distinct statements (`1` galaxy + `21` modeles + `21` modeles_files + `121` directus_files) |
| **DB Query Plan (`modeles_files`)** | `Seq Scan` (`0.051 ms`, cost `0.00..5.05`) | Filtered 159 of 164 rows sequentially; zero secondary indexes |
| **Total `/carousel` Image Weight** | **702.70 MB** (`736,830,765 B`) | 121 eager images: 21 main (`150.65 MB`) + 100 thumbnails (`552.05 MB`) |
| **HTTP TTFB / Total (`curl`)** | **16.99 s** (run 1) / **11.37–13.45 s** (warm) | Single-threaded `php -S` + AssetMapper scanning 917 MiB + 164 SQL queries |
| **CSS Delivery (AssetMapper `dev`)** | **3.77 s** (`13,015 B` unminified) | Served through PHP kernel; unminified Tailwind output |
| **HTML Size & Compression** | **66,482 B** (uncompressed) | No `Content-Encoding: gzip` |
| **HTTP Cache Headers** | `Cache-Control: no-cache, private` | No `ETag`, no `s-maxage`, no `304` support; `X-Robots-Tag: noindex` |
| **Symfony Profiler Execution / RAM** | `12,116 ms` warm (`96,095 ms` cold) / `6–10 MiB` | Profiler `8e3e51` (warm) & `6aa080` (cold) |
| **Lighthouse Mobile — Performance** | **55 / 100** | `FCP: 73.6 s`, `LCP: 110.2 s`, `Speed Index: 99.9 s`, `CLS: 0.016`, `TBT: 0 ms` |
| **Lighthouse Mobile — Network** | **26,001 KiB** downloaded (116/125 incomplete) | `max-wait-for-load=120s` expired while `php -S` choked on 702.7 MB of `.JPG`s |
| **Lighthouse Mobile — Acc / BP / SEO** | **72** / **100** / **42** | Failed `html-has-lang`, `image-alt`, `meta-description`, `is-crawlable`, `robots-txt`, `viewport-insight`, `unsized-images` |
| **Lighthouse Desktop** | **Runtime Error: `NO_FCP`** | Server stalled past FCP timeout before painting content |

Every baseline hypothesis was directly confirmed: AssetMapper scanning + 164 SQL queries produced ~12–14 s server TTFB, and 702.7 MB of raw `.JPG` files stalled the browser and server for minutes.

---

## 4. Immediate Programming Solutions Implemented

All changes strictly respect the project constraint (application source code and database only, without modifying server/infrastructure binaries):

### 4.1 Static Pre-Optimized WebP Pipeline & AssetMapper Exclusion
- **Pre-generated WebP Variants (`app/public/img/{main-960,main-480,thumb}/`):**
  - Converted all **158** unique images referenced by `modeles_files` into three EXIF-oriented, metadata-stripped WebP variants (preserving aspect ratio, no upscaling):
    - `main-960/<uuid>.webp` (max `960×1280`, quality `80`)
    - `main-480/<uuid>.webp` (max `480×960`, quality `78`)
    - `thumb/<uuid>.webp` (max `200×112`, quality `75` — 2× Retina for `56 px` CSS height)
  - Total disk footprint across **all 474 generated WebP files** is **9.78 MB** (`10,251,454 B`). For the **121 images rendered on `/carousel`**, total payload dropped from **702.70 MB** to **1.45 MB** on desktop (`1,280,824 B` main-960 + `237,590 B` thumb) and **0.67 MB** on mobile (`468,480 B` main-480 + `237,590 B` thumb).
  - Recorded exact pixel dimensions in `app/config/image_dimensions.json`.
- **Repeatable Maintenance Command (`app/src/Command/OptimizeImagesCommand.php`):**
  - Added `php bin/console app:images:optimize [--force]` using PHP GD (`imagewebp`) + EXIF orientation handling so future catalog uploads can regenerate WebP variants and `image_dimensions.json`.
- **Bypass PHP/AssetMapper for Images (`app/config/packages/asset_mapper.yaml`):**
  - Added `excluded_patterns: ['*/img/*']` so Symfony AssetMapper stops scanning and hashing 917 MiB of raw DSLR photos, and served `/img/...` directly from `app/public/img/`.

### 4.2 Database Indexing & Single-Query DBAL JOIN
- **PostgreSQL Indexes (`app/migrations/Version20261208000001.php`):**
  - Created 4 targeted B-tree indexes: `idx_galaxy_status_sort`, `idx_galaxy_modele`, `idx_modeles_files_modeles_id`, and `idx_modeles_files_directus_files_id`.
- **Single-Query Repository (`app/src/Repository/GalaxyRepository.php`):**
  - Replaced the 164-query ORM loop with `GalaxyRepository::findCarouselItems()`, executing **1 DBAL SQL `INNER JOIN` query** across `galaxy`, `modeles_files`, and `directus_files` (skipping the redundant `modeles` join and selecting only the 9 required columns, sorted deterministically by `g.sort ASC NULLS LAST, CAST(mf.id AS INTEGER) ASC`).
  - Merged `image_dimensions.json` widths/heights and sanitized plain-text `alt` descriptions in PHP without hydrating Doctrine entity graphs.

### 4.3 Multi-Layer Caching & Gzip Compression
- **Application Cache & HTTP Cache Validation (`app/src/Controller/CarouselController.php`):**
  - Cached the processed `$carousel` payload via Symfony `CacheInterface` (`carousel_items_v1`, TTL `3600 s`), reducing warm requests to **0 SQL queries**.
  - Added public HTTP caching directives (`Cache-Control: max-age=600, public, s-maxage=3600, stale-while-revalidate=86400`) and a deterministic SHA-256 `ETag`.
  - Evaluated `$response->isNotModified($request)` **before** Twig rendering to return an immediate `304 Not Modified` with `0 B` body when `If-None-Match` matches.
- **Application-Level Gzip (`app/src/EventSubscriber/CompressionSubscriber.php`):**
  - Added a low-priority (`-256`) `KernelEvents::RESPONSE` subscriber that compresses eligible `200 OK` text responses (`> 1024 B`) with `gzencode(..., 6)` when `Accept-Encoding: gzip` is present, setting `Content-Encoding: gzip`, `Content-Length`, and `Vary: Accept-Encoding`.

### 4.4 Frontend Core Web Vitals, Accessibility, SEO & Minified CSS
- **Document Head & Metadata (`app/templates/base.html.twig`):**
  - Added `lang="fr"`, `<meta name="viewport" content="width=device-width, initial-scale=1.0">`, `<meta name="description">`, and a `{% block head_preload %}` slot.
- **Template & Image Delivery (`app/templates/carousel/index.html.twig`):**
  - Preloaded the LCP hero image (`<link rel="preload" as="image" imagesrcset="..." imagesizes="..." fetchpriority="high">`).
  - Applied `srcset` (`480w`, `960w`) + `sizes="(max-width: 1024px) 92vw, 42vw"`, explicit `width`/`height` attributes, and descriptive `alt` text on all images.
  - Kept the first guitar's main image eager (`loading="eager"`, `fetchpriority="high"`, `decoding="sync"`) while applying `loading="lazy"` and `decoding="async"` to all subsequent guitars and all 100 thumbnails.
  - Added `carousel-section-deferred` (`content-visibility: auto; contain-intrinsic-size: auto 720px;` in `app/assets/styles/app.css`) on below-the-fold guitar sections.
  - Fixed invalid `<h2><p>...</p></h2>` nesting with `striptags('<strong><em><a>')`, made the grid responsive (`flex-col lg:flex-row`), and wrapped thumbnails in accessible `<button type="button">` elements powered by a 12-line delegated vanilla JS click handler to swap the main photo on demand.
- **SEO & Minified Tailwind (`app/public/robots.txt`, `app/var/tailwind/app.built.css`):**
  - Added `app/public/robots.txt` (`User-agent: *` / `Allow: /`) and rebuilt Tailwind CSS with `--minify`, shrinking `app.built.css` from **13,015 B** to **7,933 B** (**-39.0%**).

---

## 5. Conclusion

### 5.1 New Measurements (After Optimization)

| Metric | Before (`dev`) | After (`dev`, apples-to-apples) | After (`prod`, simulated VPS) | Improvement (Before → Prod) |
| --- | --- | --- | --- | --- |
| **SQL Queries (Cold / Warm)** | `164` / `164` | **`1`** (`19.23 ms`) / **`0`** | **`1`** / **`0`** (cached) | **-99.4%** (cold) / **-100%** (warm) |
| **DB `EXPLAIN ANALYZE`** | `Seq Scan` (`0.051 ms` ×164) | `0.481 ms` total (1 JOIN) | `0.481 ms` total (1 JOIN) | **164 round-trips → 1** |
| **Total `/carousel` Images Weight** | `702.70 MB` | **`1.45 MB`** desktop / **`0.67 MB`** mobile | **`1.45 MB`** desktop / **`0.67 MB`** mobile | **-99.79%** / **-99.90%** |
| **Initial Load Byte Weight (LH)** | `26,001 KiB` (partial) | **`205 KiB`** (31 req, 0 failed) | **`190 KiB`** (29 req, 0 failed) | **-99.27%+** |
| **CSS Size & Delivery Time** | `13,015 B` / `3.77 s` | `7,933 B` / `4.85 s` (dev PHP) | `7,933 B` / **`14.2 ms`** (static) | **-39.0% size** / **-99.6% time** |
| **HTML Wire Size (`gzip`)** | `66,482 B` (raw) | `18,585 B` (from `164,448 B` w/ toolbar) | **`11,172 B`** (from `129,995 B`) | **-83.2% wire size** |
| **HTTP Cache / `304` Support** | `no-cache, private` | `public, max-age=600, s-maxage=3600` + `304` (`0 B`) | `public, max-age=600, s-maxage=3600` + `304` (`0 B`) | Full Edge & Browser validation |
| **Peak PHP Memory (Profiler)** | `6–10 MiB` | **`4.00 MiB`** | `N/A` (profiler off) | **-33% to -60%** |
| **Lighthouse Mobile Performance** | `55` | **`90`** | **`96`** | **+41 pts** |
| **Lighthouse Mobile FCP / LCP** | `73.6 s` / `110.2 s` | `1.0 s` / `1.3 s` | **`0.8 s` / `1.3 s`** | **-98.9%** FCP / **-98.8%** LCP |
| **Lighthouse Mobile Speed Index** | `99.9 s` | `21.3 s` | **`5.4 s`** | **-94.6%** |
| **Lighthouse Desktop Perf / FCP / LCP** | `NO_FCP` (failed) | **`90`** (`0.3 s` / `0.4 s`) | **`96`** (`0.2 s` / `0.4 s`) | **Failed → 96 (0.4 s LCP)** |
| **CLS (Mobile & Desktop)** | `0.016` | **`0.000`** | **`0.000`** | **-100% layout shift** |
| **Accessibility / Best Practices / SEO** | `72` / `100` / `42` | `96` / `100` / `58` (`noindex`) | **`100` / `100` / `100`** | **100 / 100 / 100** |

> **Note on Remaining TTFB in Local Benchmarks:** In local `prod` mode (`php -S` on Windows Docker bind-mounts without OPcache), Symfony still takes ~`2.96 s` warm (`3.4 s` in Lighthouse) due to PHP single-process request handling and cross-OS bind-mount I/O. On a native Linux VPS running PHP-FPM + OPcache + Nginx/Apache, this same code executes in a few milliseconds—which is why deploying proper production runtime and infrastructure settings below will unlock the final ~4 points to reach 99–100 Performance.

### 5.2 Future Improvements (Server, Infrastructure & Long-Term Roadmap)

Once server/infrastructure access is available, the following steps will further reduce latency and increase scalability:

1. **Deploy a CDN / Edge Cache (Cloudflare, Fastly, or CloudFront):** Because `CarouselController` already emits `Cache-Control: max-age=600, public, s-maxage=3600, stale-while-revalidate=86400` and `ETag`, placing a European-PoP CDN in front of the Canadian VPS will serve both HTML and `/img/*` WebP assets from Paris/EU edge nodes (~10–25 ms RTT instead of ~120 ms transatlantic RTT) and absorb traffic spikes with near-zero origin load.
2. **Migrate VPS Hosting Closer to Users (France / EU):** Moving from North America to a French/European datacenter cuts origin TTFB and database round-trips for French visitors by ~100 ms per uncached request.
3. **Production Web Server & PHP Runtime:** Replace the built-in PHP server with **Nginx or Caddy + PHP-FPM** (or **FrankenPHP** worker mode), enable **OPcache** with preloading (`app/config/preload.php`), enable **HTTP/2 & HTTP/3 (QUIC)**, enable **Brotli** compression (15–20% smaller than gzip), and configure long-lived immutable cache headers (`Cache-Control: public, max-age=31536000, immutable`) on `/img/*` and compiled `/assets/*` (which immediately resolves Lighthouse's `cache-insight` audit on static files).
4. **Shared Cache & Cache Invalidation:** Switch `cache.app` to **Redis** or **APCu** (with Symfony cache tags) or add **Varnish** in front of PHP, and trigger cache invalidation webhooks from Directus whenever a guitar is published or edited.
5. **Next-Gen Image Delivery (AVIF + On-Upload Processing):** Serve **AVIF** before WebP via `<picture><source type="image/avif">...</picture>` for an additional ~20–30% byte reduction, and automate resizing/conversion inside Directus or CI/CD on image upload so raw 18 MB JPEGs never reach the web root.
6. **Pagination & Automated Performance Budgets:** As the *Galaxie Boissières* catalog grows beyond 21 guitars, introduce pagination or incremental HTMX/Turbo loading to keep DOM node count bounded, and enforce Lighthouse CI budgets in GitHub Actions to prevent future regressions.
