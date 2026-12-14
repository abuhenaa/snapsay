# Snapsay: Security Hardening & Production Edge-Case Matrix

> **Status:** Draft for review (v1.0) · **Owner:** Abu Hena · **Companion:** [01-architecture-blueprint.md](./01-architecture-blueprint.md) · [02-upload-lifecycle-and-rest-contracts.md](./02-upload-lifecycle-and-rest-contracts.md)
>
> **Philosophy:** Public multimedia uploads are one of the highest-risk surfaces in WordPress. Every single threat and operational failure mode below is designed into v1.0, not bolted on after a CVE.

---

## 1. Threat Model & File Upload Security

### 1.1 Hard-Coded Master Allowlist (`MimeAllowlist`)
The `Hooks::ALLOWED_MIME_TYPES` filter may ONLY **narrow** this master list (core computes the intersection). An addon or admin setting can never whitelist executable or active-content formats (SVG, HTML, PHP, XML, JS, ICO, SWF, PDF, ZIP).

| Kind | Allowed Server-Detected MIME Types | Canonical Extensions | Magic Bytes Required |
|---|---|---|---|
| `image` | `image/jpeg`, `image/png`, `image/webp`, `image/gif` | `jpg`, `png`, `webp`, `gif` | JPEG (`FF D8 FF`), PNG (`89 50 4E 47 0D 0A 1A 0A`), WebP (`RIFF....WEBP`), GIF (`GIF87a`/`GIF89a`) |
| `audio` | `audio/webm`, `audio/ogg`, `audio/mp4`, `audio/mpeg`, `audio/wav` | `webm`, `ogg`, `m4a`, `mp3`, `wav` | EBML (`1A 45 DF A3`), OggS (`4F 67 67 53`), ISO BMFF (`ftyp`), ID3/MPEG frame sync, RIFF+WAVE |
| `video` | `video/webm`, `video/mp4`, `video/quicktime` | `webm`, `mp4`, `mov` | EBML (`1A 45 DF A3`), ISO BMFF (`ftyp` with valid video brand) |

### 1.2 Multi-Stage Inspection Pipeline (`FileInspector`)
Every uploaded file passes all 5 gates in strict order inside an isolated temp file BEFORE `put_file()`:

1. **Size & Byte Integrity:** Exact byte count verified against `declared_size` and `MediaLimits::max_bytes`. Zero-byte files rejected (`422 snapsay_empty_file`).
2. **Magic-Byte + `finfo` Dual Check:** Both `MagicBytes::detect()` and `finfo_file( FILEINFO_MIME_TYPE )` must agree on an allowlisted type within the requested `kind`. Client `declared_mime` and original filenames are **discarded**.
   - *Subtle note:* `finfo` frequently reports `.webm` audio recordings as `video/webm` or `application/octet-stream` and `.m4a` as `video/mp4` — `MediaProbe` (`getID3`) disambiguates whether the container holds an audio-only stream vs a video stream and maps to the canonical MIME (`audio/webm` vs `video/webm`, `audio/mp4` vs `video/mp4`).
3. **Image Anti-Bomb + Mandatory Re-Encoding (`ImageSanitizer`):**
   - Run `getimagesize()` **before** allocating pixel buffers. Reject if `width * height > 25_000_000` (25 MP) OR `width > 8000` OR `height > 8000` OR invalid dimensions (`422 snapsay_image_dimensions_exceeded`).
   - For GIFs, count Graphic Control Extension frames in raw bytes **before** instantiating Imagick/GD so a 10,000-frame GIF bomb is rejected (> 150 frames) in < 1 ms with zero RAM allocation.
   - Decode and **re-encode** every JPEG, PNG, and WebP through `Imagick` (preferred: `autoOrient()` + `stripImage()` + clamp max edge to `2048px`) or `GD` (read EXIF `Orientation` via `exif_read_data()` on JPEGs and apply `imagerotate()` BEFORE redrawing onto a fresh canvas so portrait phone photos never rotate sideways!).
   - **Security payoff:** Permanently destroys EXIF/GPS coordinates (privacy!), ICC parser exploits, XMP injections, and appended PHP/JS polyglots (`<?php ...` glued after JPEG `FF D9`).
   - *finfo compatibility note:* On older `libmagic` (common on Windows/older Linux PHP 8.1), `finfo` may report valid WebP files as `application/octet-stream`. `FileInspector` rejects any conflicting non-generic `finfo` type (e.g., `text/html`, `text/x-php`, `image/svg+xml`, or JPEG-vs-PNG mismatch) and relies on `MagicBytes` + `getimagesize()` + full pixel decode (`imagecreatefromwebp` / Imagick) as authoritative proof.
4. **Audio/Video Stream Probe (`MediaProbe` using WP Core `getID3`):**
   - Uses WordPress's bundled `ABSPATH . WPINC . '/ID3/getid3.php'` (Guideline 13 compliant).
   - Verifies at least one valid audio stream (for `audio`) or video stream (for `video`); rejects containers with zero valid streams or unrecognized codecs.
   - Measures real duration (`playtime_seconds * 1000`). Rejects if `duration_ms > max_duration_ms + 2000` (2s stop-latency grace) (`422 snapsay_duration_exceeded`).
   - Rejects files claiming `kind=audio` that actually contain a video track (prevents smuggling video through audio limits).
5. **SHA-256 Checksum & Policy Re-Evaluation:**
   - Computes `hash_file( 'sha256', $sanitized_path )`.
   - Re-runs `UploadPolicyEvaluator::evaluate( phase: 'complete' )` with **server-measured** `size_bytes` and `duration_ms`.

### 1.3 Storage Zone Isolation & Execution Prevention (`PrivateZoneGuard`)

| Threat | Public Zone (`uploads/snapsay/`) | Private Zone (`uploads/snapsay-private-{rand12}/` or `SNAPSAY_PRIVATE_DIR`) |
|---|---|---|
| **Direct PHP execution** | `.htaccess` (`php_flag engine off`, `RemoveHandler .php`, `Options -Indexes`) + `web.config` + `index.php` | Same execution blocks + `Require all denied` / `Deny from all` |
| **Direct HTTP access to pending/hidden media** | Only approved, non-hidden media ever enters this zone | Blocked by `.htaccess` (Apache/LiteSpeed), `web.config` (IIS), unguessable 12-char suffix, or placement outside webroot (`SNAPSAY_PRIVATE_DIR`) |
| **Nginx ignores `.htaccess`** | Safe (only approved media, static serving) | **Active Site Health Probe:** `SiteHealthChecks` writes a benign `probe.txt` into private zone and executes a loopback `wp_remote_get()`. If HTTP `200`, Site Health + Snapsay Admin show a **Critical Warning** with the exact copy-paste Nginx `location ^~` deny snippet and `SNAPSAY_PRIVATE_DIR` instructions. |
| **Content-sniffing XSS** | `.htaccess` `Header set X-Content-Type-Options "nosniff"` | `RangeStreamer` emits `X-Content-Type-Options: nosniff` + `Content-Security-Policy: default-src 'none'; sandbox` |
| **Path traversal / filename injection** | Storage keys strictly `{yyyy}/{mm}/{uuid}/{variant}.{ext}` — regex-validated (`^[0-9]{4}/[0-9]{2}/[a-f0-9-]{36}/[a-z0-9_]+\.[a-z0-9]+$`) | Same strict key validator inside `LocalStorageDriver` (`realpath()` prefix assertion before any I/O) |

---

## 2. Abuse, Spam & Storage DoS Defenses

| Vector | Defense |
|---|---|
| **Guest disk-filling attack** | Guests OFF by default (D3). When enabled: `UploadQuotaChecker` enforces quotas directly against indexed `snapsay_upload_sessions` (`ip_created`, `owner_user`, `owner_guest` — zero `wp_options` transient bloat under bot floods!): max sessions/hour per `ip_hash` (default 20), max bytes/hour (default 150 MB), max open sessions per `owner_guest_hash` (default 3), max unclaimed staged items (default 8). `OrphanSweepJob` purges abandoned staged files after `STAGED_TTL` (default 2h). |
| **Disk-full server crash** | Before accepting a session or chunk, `LocalStorageDriver` checks `disk_free_space()` (when available on host) and refuses uploads with `507 Insufficient Storage` (`snapsay_storage_low`) if headroom would drop below `200 MB` (filterable). Optional admin soft cap `max_local_storage_mb`. |
| **Slowloris / chunk flooding** | `chunk_size` floor `256 KB` (except final chunk), max chunks per session = `ceil(declared_size / chunk_size) + 2`. Sessions expire 1 hour after last chunk (hard cap 2 hours from creation). |
| **Claim token replay / hijacking** | `claim_token` HMAC-binds `(uuid, context_type, context_id, owner_binding, exp)`. User B cannot claim User A's UUID; User A cannot attach a staged file from Post #1 to Product #99. Atomic CAS (`WHERE status='staged'`) prevents double-claiming. |
| **Comment spam (Akismet / Antispam Bee / Turnstile)** | Comments marked `spam` on `pre_comment_approved` NEVER get promoted to `Zone::Public`. Media stays in `Zone::Private`. When spam is emptied/deleted (`delete_comment`), `PurgeMediaJob` deletes all objects automatically. |
| **Chunk write race** | `ChunkWriter` acquires an exclusive `flock( $fp, LOCK_EX )` on the `.part` file, verifies `filesize === $offset`, writes chunk, flushes, updates `received_bytes`, then unlocks. Concurrent duplicate retries receive `409 snapsay_offset_mismatch` with `expected_offset`. |
| **CSRF / Cross-origin upload** | Logged-in requests require WP REST cookie + `X-WP-Nonce`. Guest requests require `upload_ticket` (from same-origin `composer/config`) + `SameSite=Lax; HttpOnly` `snapsay_gid` cookie. |

---

## 3. Cross-Browser Recording & Playback Matrix

| Platform / Browser | Preferred Record MIME | Playback Strategy | Known Quirk & Mitigation |
|---|---|---|---|
| **Chrome / Edge (Desktop & Android, 126+)** | Audio: `audio/mp4` (fallback `audio/webm;codecs=opus`) · Video: `video/mp4;codecs=avc1.42E01E,mp4a.40.2` (fallback `video/webm;codecs=vp8,opus`) | Native `<audio>` / `<video>` | `MediaRecorder` WebM sometimes writes missing duration header → server `getID3` probes duration; player handles `Infinity` duration gracefully. |
| **Safari (macOS & iOS 15–18+)** | Audio: `audio/mp4` (AAC) · Video: `video/mp4` (H.264 + AAC) | Native `<audio>` / `<video>` | **1)** Requires `Accept-Ranges: bytes` + `206 Partial Content` on private stream (`RangeStreamer`). **2)** Requires `playsinline` + `webkit-playsinline` + `muted` on live preview `<video>`. **3)** `AudioContext` must resume inside direct user click handler. **4)** iOS Low Power Mode may block canvas/autoplay preview → explicit play tap fallback. |
| **Firefox (Desktop)** | Audio: `audio/ogg;codecs=opus` or `audio/webm;codecs=opus` · Video: `video/webm;codecs=vp8,opus` | Native `<audio>` / `<video>` | WebM videos recorded on Firefox may not play on older iOS Safari (< 17.4). Renderer listens for `error` on `<video>`/`<audio>` and displays a clean fallback card with format notice + Download link (Pro cloud transcoding resolves this universally to H.264/HLS). |
| **Non-HTTPS (`http://`, non-localhost)** | `MediaRecorder` unavailable (`window.isSecureContext === false`) | Normal playback | `isSupported()` cleanly hides Record Audio / Record Video buttons; File Upload remains fully active. Site Health displays an informational notice explaining HTTPS is required for browser recording. |
| **In-App Browsers (Instagram / Facebook / TikTok WebView)** | Often block `getUserMedia` or break `MediaRecorder` | Normal playback | Feature-detect `navigator.mediaDevices?.getUserMedia && typeof MediaRecorder !== 'undefined'`. If recording fails on init (`NotAllowedError` / `NotSupportedError`), immediately offer native `<input type="file" accept="audio/*;capture=microphone">` / `accept="video/*" capture="user"` fallback! |

---

## 4. Operational & Architectural Edge-Case Matrix

| # | Edge Case | Exact System Behavior |
|---|---|---|
| **E1** | **Comment status flips rapidly (`approve → spam → approve`) OR parent post trashed/drafted** | On Local storage, moves happen synchronously post-commit (fallback to `MoveMediaZoneJob` on failure); on remote/async moves, `MoveMediaZoneJob` ignores stale direction hints and re-computes `desired_zone($media)` from live DB state. `CommentStatusListener` ALSO hooks `trashed_post_comments`, `untrashed_post_comments`, and `transition_post_status` (entering/leaving `'publish'`) because WP bulk-updates `comment_approved = 'post-trashed'` without firing `transition_comment_status`. `ZoneReconcileJob` (hourly) catches any residual drift. |
| **E2** | **Comment permanently deleted while `GenerateVariantsJob` is running** | `GenerateVariantsJob` re-checks `status !== 'purging'` before inserting variant row/file. `PurgeMediaJob` deletes the entire `{yyyy}/{mm}/{uuid}/` folder (Local) or all known variant keys (Cloud), and retries on `TransientStorageException`. |
| **E3** | **PHP crash / OOM between `put_file()` and DB `COMMIT`** | Temp file + unreferenced private file have no DB row. `OrphanSweepJob` (hourly) sweeps expired DB rows AND scans `tmp/` for `.part` files older than 24h, deleting them safely. |
| **E4** | **User opens 2 tabs, uploads 1 file, submits comment in both tabs** | `ClaimService` runs atomic CAS `WHERE status='staged'`. First tab claims it (`rows_affected = 1`); second tab gets `rows_affected = 0`, rolls back, and returns clean error ("Attachment was already submitted or expired"). |
| **E5** | **User uploads file, closes tab without submitting comment** | Media sits in `Zone::Private` with `status='staged'` and `expires_at = NOW + 2h`. `OrphanSweepJob` transitions to `purging` and schedules `PurgeMediaJob` — zero orphan bloat. |
| **E6** | **Full-page caching (Cloudflare / LiteSpeed / WP Rocket / Nginx)** | Logged-out HTML contains zero nonces, zero guest cookies, and zero user-specific config. Logged-in HTML emits `wp_rest` nonce (bypassing page cache); stale `403 rest_cookie_invalid_nonce` auto-recovers via WP Core's `admin-ajax.php?action=rest-nonce`. Composer lazy-fetches `GET /composer/config` (`Cache-Control: no-store, private`). On comment approval/hide/purge, Snapsay calls `clean_comment_cache()` + `clean_post_cache()` so page caches invalidate automatically. |
| **E7** | **N+1 SQL queries on posts/products with 100+ comments** | `CommentMediaPrimer` hooks `comments_array` / `the_comments` / `rest_comment_query`, collects all comment IDs on the page, checks `wp_cache_get_multiple()` (group `snapsay_media`), and fetches uncached rows in **2 batch SQL queries** (1 for `snapsay_media`, 1 for `snapsay_media_variants`). Zero per-comment queries. |
| **E8** | **Performance / Core Web Vitals on WooCommerce product pages** | Zero JS loaded until user interacts with comment/review form (or clicks audio waveform / lightbox). Images render with `loading="lazy" decoding="async" width="{w}" height="{h}"` (zero CLS). Videos render with `preload="none"` (poster thumbnail only until clicked). Audio renders with `preload="none"` + pre-computed SVG waveform from `variants.meta` (zero audio bytes downloaded until Play is clicked!). |
| **E9** | **Classic themes, Block themes, Woo Block Reviews, REST/Admin/RSS isolation** | **1) Context guard:** `MediaRenderer`'s `comment_text` hook MUST early-return when `is_admin() \|\| is_feed() \|\| wp_is_serving_rest_request()` so raw HTML never pollutes WP Admin Comments, RSS feeds, or `/wp/v2/comments` JSON. **2) Block theme empty-comment bug:** WP's `core/comment-content` block returns `''` early before `comment_text` when `comment_content` is empty! Hook `render_block_core/comment-content` (and `woocommerce_review_after_comment_text`) with a per-request `$rendered_ids` set so media-only comments render in BOTH Classic and Block themes without duplication. **3) Form injection & `comment-reply.js`:** Inject `.snapsay-composer-shell` inside `<form>` via `comment_form_submit_field` (works for BOTH logged-in & guests, and moves cleanly when `comment-reply.js` relocates `#respond`), plus `render_block_core/post-comments-form` / `render_block_woocommerce/product-review-form` with a single-mount guard. |
| **E10** | **Media-only comments, duplicate check & WooCommerce star ratings** | When `allow_media_only` is ON and valid owned `claim_token`s exist: return `true` on `allow_empty_comment` AND `false` on `duplicate_comment_id` (otherwise WP blocks the 2nd media-only comment on the same post as a duplicate empty string!). WooCommerce's mandatory star rating check remains untouched. When `woo_verified_owners_only` is ON, guests are blocked from uploading (login required so purchase can be verified without email enumeration). |
| **E11** | **Multisite networks** | Every DB table uses `$wpdb->prefix`. Local storage resolves via `wp_upload_dir()` (`uploads/sites/{blog_id}/`). Private suffix option is blog-scoped (`get_option`). `Migrator` lock key includes `$wpdb->prefix`. New subsites migrate on `wp_initialize_site`; deleted subsites clean up on `wp_uninitialize_site` (when opt-in enabled). |
| **E12** | **GDPR Personal Data Export & Erasure** | `PrivacyExporter` / `PrivacyEraser` query both `owner_user_id` (registered users) AND `EmailResolvableAttachableInterface::find_ids_by_email()` (guests!), paginated in batches of 50 to prevent timeouts. Eraser permanently purges media files + anonymizes `snapsay_events` rows. |
| **E13** | **Plugin deactivation vs uninstall** | Deactivation clears scheduled Action Scheduler / WP-Cron actions and leaves all tables and files intact. `uninstall.php` deletes tables, options, and local media files **ONLY** if admin explicitly enabled `delete_data_on_uninstall = true` (default `false`). |
| **E14** | **Action Scheduler unavailable / WP-Cron disabled (`DISABLE_WP_CRON`)** | Action Scheduler runs via async loopback requests (`as_enqueue_async_action`) even on low-traffic sites and supports `wp action-scheduler run` via system cron. If a host disables async loopback, `SiteHealthChecks` detects pending jobs > 15 min old and surfaces an actionable warning + manual "Run Now" button in Admin Tools & `wp snapsay` WP-CLI. |
| **E15** | **Image library missing (neither Imagick nor GD installed)** | `SiteHealthChecks` flags a Critical Warning. `ImageSanitizer` refuses to accept un-reencoded images rather than silently storing raw unsanitized uploads (`503 snapsay_image_processor_unavailable`) — fail-closed security! |
| **E16** | **RTL languages & i18n** | All CSS uses CSS logical properties (`margin-inline-start`, `padding-inline`, `inset-inline-end`) so Arabic/Hebrew/Persian themes align automatically. All strings wrapped in `snapsay` text domain (`__()` in PHP, `@wordpress/i18n` in Admin, localized dictionary in Preact composer). |
| **E17** | **WAF / ModSecurity blocking `PUT` or binary `application/octet-stream`** | Composer automatically detects HTTP `405` / `403` WAF rejection on `PUT /chunks` and retries seamlessly using the `POST /chunks` `multipart/form-data` fallback — zero user-visible failure! |
| **E18** | **Storage driver switched later (Local → Pro R2/S3)** | Because every `snapsay_media` row records its own `storage_driver`, existing local files keep serving from `LocalStorageDriver` while new uploads go to R2/S3! Pro's background offload tool migrates rows one by one (`put_file` to R2 → verify → update `storage_driver` in DB → delete local copy post-commit) with zero downtime. |
