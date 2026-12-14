# Snapsay — Milestone 1 Audit & Improvement Spec

> **Purpose:** Actionable list of verified bugs and lean simplifications found after auditing the implemented Milestone 1 code (`includes/`, `composer.json`) against WordPress Core, Action Scheduler 4.2, and PHP 8.1.  
> **Scope:** Execute these changes before starting Milestone 2. Every item below fixes a concrete bug or removes unnecessary complexity — zero speculative refactors.

---

## Part 1 — Verified Bugs in Implemented Milestone 1 Code

### 1. Activation hook runs before providers boot (capabilities & tables skipped on activation)
- **Severity:** Critical
- **Files:** `includes/Core/Plugin.php` (`activate()`), `includes/Database/DatabaseServiceProvider.php`
- **Root cause:** WordPress fires `register_activation_hook` on the activation request *after* `plugins_loaded` has already passed. Because `Plugin::activate()` calls `do_action( Hooks::PLUGIN_ACTIVATE )` without booting the kernel first, `ComplianceServiceProvider::boot()` has never registered its listener — so `CapabilityManager::grant_defaults()` never runs on fresh activation and initial migrations wait until the next request. Multisite `wp_initialize_site` is also not yet wired.
- **Minimal fix:**
  1. In `Plugin::activate( bool $network_wide = false )`: call `self::instance()->run();` before `do_action( Hooks::PLUGIN_ACTIVATE, $network_wide );`.
  2. When `$network_wide && is_multisite()`, iterate site IDs (`get_sites( array( 'fields' => 'ids', 'number' => 0 ) )`) using `switch_to_blog()` / `restore_current_blog()` to run `Migrator::run_all()` and `CapabilityManager::grant_defaults()` per subsite.
  3. In `DatabaseServiceProvider::boot()`: hook `wp_initialize_site` (priority 20) to run `Migrator::run_all()` + `CapabilityManager::grant_defaults()` inside `switch_to_blog( $new_site->blog_id )` / `restore_current_blog()`.
- **Test to add:** Update `PluginTest` to assert `Plugin::activate()` boots providers so listeners attached in `boot()` receive `Hooks::PLUGIN_ACTIVATE`.

---

### 2. Queue callback signature mismatch between `ActionSchedulerQueue` and `WpCronQueue` + pre-`init` `_doing_it_wrong()`
- **Severity:** Critical
- **Files:** `includes/Queue/ActionSchedulerQueue.php`, `includes/Queue/WpCronQueue.php`
- **Root cause (2 stacked bugs):**
  1. Verified in `vendor/woocommerce/action-scheduler/classes/actions/ActionScheduler_Action.php:86`: Action Scheduler executes `do_action_ref_array( $hook, array_values( $this->get_args() ) )`, unpacking associative `$args` into positional parameters (`fn( int $id )`). Meanwhile, `WpCronQueue::enqueue()` calls `wp_schedule_single_event( $ts, $hook, array( $args ) )`, passing ONE associative array (`fn( array $payload )`). Any job callback written for one driver will throw `TypeError` / `ArgumentCountError` on the other.
  2. Verified in `vendor/woocommerce/action-scheduler/classes/abstracts/ActionScheduler.php:301`: calling `as_*()` functions before `did_action( 'init' )` triggers WordPress `_doing_it_wrong()`.
- **Minimal fix:**
  1. Standardize **both** `ActionSchedulerQueue` and `WpCronQueue` to pass `array( $args )` (always wrapping `$args` as a single associative `$payload` parameter) to `as_enqueue_async_action`, `as_schedule_single_action`, `as_has_scheduled_action`, `as_next_scheduled_action`, and `wp_schedule_single_event`.
  2. Update `ActionSchedulerQueue::is_available()` to require `did_action( 'init' ) > 0` in addition to `function_exists( ... )`, falling back safely to `WpCronQueue` if called before `init`.
- **Test to add:** `tests/Unit/Queue/ActionSchedulerQueueTest.php` asserting both drivers wrap `$args` as `array( $args )` identically and that `ActionSchedulerQueue` falls back cleanly before `init`.

---

### 3. WordPress `$wpdb->prepare()` converts PHP `null` to `''` / `0` (data corruption)
- **Severity:** Critical
- **Files:** `includes/Media/MediaRepository.php` (`claim()`), `includes/Media/VariantRepository.php` (`upsert()`)
- **Root cause:** WordPress's `$wpdb->prepare()` does **not** bind SQL `NULL` — passing PHP `null` to `%s` produces `''` and to `%d` produces `0`.
  - In `MediaRepository::claim()` (lines 194 & 226): `alt_text = COALESCE(%s, alt_text)` with `$item->alt_text === null` evaluates to `COALESCE('', alt_text)`, **silently erasing** staged alt text.
  - In `VariantRepository::upsert()` (lines 48–66): passing `null` for `storage_driver`, `storage_zone`, `storage_key`, `size_bytes`, `width`, `height`, `duration_ms`, `last_error`, `meta` writes `''` and `0` instead of `NULL` (breaking data-only variants like audio `waveform`).
  - Also in `MediaRepository::claim()`: if `$owner->user_id === 0` and `$owner->guest_hash` is `null` or `''`, casting `(string) $owner->guest_hash` queries `owner_guest_hash = ''` instead of refusing immediately.
- **Minimal fix:**
  1. In `MediaRepository::claim()`: return `0` immediately when `0 === $owner->user_id && ( null === $owner->guest_hash || '' === $owner->guest_hash )`. Only append `, alt_text = %s` to the `SET` clause when `null !== $item->alt_text`.
  2. In `VariantRepository::upsert()`: build the `VALUES (...)` placeholders dynamically (`null === $val ? 'NULL' : '%s'` / `'%d'`) and pass only non-null values to `$wpdb->prepare()` so PHP `null` writes real SQL `NULL`.
- **Test to add:** Unit tests for `MediaRepository::claim()` (verifying `alt_text` omitted when `null` and empty guest hash returns `0`) and `VariantRepository::upsert()` (verifying data-only waveform variant emits literal `NULL` for `storage_key`/`width`/`height`).

---

### 4. GD image re-encoding loses EXIF portrait orientation + GIF frame bomb loaded into RAM first
- **Severity:** High
- **Files:** `includes/Inspection/ImageSanitizer.php`
- **Root cause:**
  1. Mobile portrait photos (iPhone/Android) store rotated pixel data with an EXIF `Orientation` tag (`3`, `6`, `8`). `reencode_imagick()` calls `$im->autoOrient()`, but `reencode_gd()` strips EXIF without rotating — turning every portrait review photo sideways on GD-only shared hosts (including Laragon).
  2. `reencode_imagick()` checks `$im->getNumberImages() > 150` *after* `new \Imagick( $source_path )` has already decoded all frames into memory.
- **Minimal fix:**
  1. In `reencode_gd()` (when `'image/jpeg' === $mime` and `function_exists( 'exif_read_data' )`): read `@exif_read_data( $source_path )['Orientation']`, call `imagerotate( $src, $angle, 0 )` for orientations `3` (`180`), `6` (`-90`), `8` (`90`), and update `$width = imagesx( $src )`, `$height = imagesy( $src )` before resampling.
  2. In `sanitize()` (when `'image/gif' === $mime`): count GIF Graphic Control Extension markers (`\x00\x21\xF9\x04`) in chunks of the raw file **before** calling Imagick or GD, rejecting `> 150` frames with `422 snapsay_gif_too_many_frames` at ~0 MB RAM cost.
- **Test to add:** Add a GIF frame-count bomb test (155 synthetic GCE markers rejected cleanly) and GD orientation test in `SecurityInspectionTest`.

---

### 5. `FileInspector` false-rejects valid WebP on older `libmagic` + can leak `.clean` temp file
- **Severity:** High
- **Files:** `includes/Inspection/FileInspector.php`
- **Root cause:**
  1. Line 85 rejects any image where `null !== $finfo_mime && $finfo_mime !== $magic_mime`. On older `libmagic` databases (Windows / older Linux PHP 8.1), valid WebP images often report `finfo` = `application/octet-stream` or `image/x-webp`, causing false rejections even though `MagicBytes`, `getimagesize()`, and GD/Imagick all verify the image.
  2. If `hash_file()` throws after `ImageSanitizer::sanitize()` creates `$source_path . '.clean'`, the `.clean` file is left on disk.
- **Minimal fix:**
  1. Allow `finfo` to pass when `$finfo_mime === $magic_mime`, or when `'image/webp' === $magic_mime && in_array( $finfo_mime, array( 'application/octet-stream', 'image/x-webp' ), true )`; still reject all conflicting types (`text/html`, `text/x-php`, `image/svg+xml`, JPEG-vs-PNG mismatch, etc.).
  2. Wrap the post-sanitize block in `try / catch` and delete `$sanitized['path']` if an exception is thrown before returning `InspectionResult`.
- **Test to add:** Test in `SecurityInspectionTest` verifying a real GD-generated WebP passes `FileInspector::inspect()`.

---

### 6. `LocalStorageDriver::put_file()` deletes caller's source file + Windows case-sensitive `realpath` bug
- **Severity:** High
- **Files:** `includes/Storage/Local/LocalStorageDriver.php`
- **Root cause:**
  1. `put_file()` calls `rename( $local_path, $target_path )`, deleting `$local_path`. Cloud drivers (Pro S3/R2) read `$local_path` without deleting it. Having different ownership semantics breaks callers that need `$local_path` after `put_file()` (or run `unlink` in `finally`).
  2. `resolve_safe_path()` uses case-sensitive `str_starts_with()` on `realpath()` vs `wp_upload_dir()`. On Windows (`F:/...` vs `f:/...`), a drive-letter case difference throws a false `Storage path escaped zone boundary` exception.
- **Minimal fix:**
  1. In `put_file()`: copy `$local_path` to a sibling temp file `$target_path . '.tmp.' . bin2hex( random_bytes( 4 ) )` inside `$target_dir`, then `rename()` atomically into `$target_path` (atomic write, never mutates `$local_path`; caller deletes its own temp file in `finally`).
  2. In `resolve_safe_path()`: lowercase drive/path comparison when `'\\' === DIRECTORY_SEPARATOR`.
- **Test to add:** Update `LocalStorageDriverTest` to assert `$src` still exists after `put_file()` and verify Windows-style mixed-case path safety.

---

## Part 2 — Lean Simplifications (Removing Overengineering)

### 7. Remove `includes/RateLimit/RateLimiter.php` (use indexed `snapsay_upload_sessions` quotas in M2)
- **Files:** Remove `includes/RateLimit/RateLimiter.php`; remove binding in `includes/Core/Plugin.php`.
- **Why:** Storing per-IP rate-limit counters in `set_transient()` floods `wp_options` with 2 rows per IP under bot traffic on sites without Redis/Memcached. We already have `snapsay_upload_sessions` with `KEY ip_created (ip_hash, created_at)`, `KEY owner_user`, and `KEY owner_guest`. Milestone 2's `UploadQuotaChecker` will enforce all session and byte quotas directly against those existing indexes — fewer classes, zero `wp_options` bloat, and DB-atomic.

### 8. Memoize `SettingsService::all()` and autoload `snapsay_settings`
- **Files:** `includes/Settings/SettingsService.php`
- **Why:** `snapsay_settings` is `< 1 KB` and read on every singular post/product page (to check `enabled_post_types`). Setting `update_option( self::OPTION_NAME, $merged, true )` saves 1 SQL query on every frontend page load, and caching `private ?array $cache = null;` inside `SettingsService` (reset on `update()`) avoids repeated `array_merge()` calls within a single request.

### 9. Simplify `composer.json` Strauss configuration
- **Files:** `composer.json`
- **Why:** Prefixing `psr/container` breaks standard `Psr\Container\ContainerInterface` interoperability, and `woocommerce/action-scheduler` must never be prefixed. Remove `psr/container` from `extra.strauss.packages` (keeping `extra.strauss` documented/ready only if a real third-party runtime SDK is ever added).

---

## Verification Gate After Applying These Fixes
- `vendor/bin/phpcs -n` — `0 errors`
- `composer phpstan` (PHPStan 2.4, Level 8) — `0 errors`
- `composer test` (PHPUnit + Brain Monkey) — all existing + new regression tests pass
- `composer audit` — `0 advisories`
