# Snapsay: v1.0 Implementation Milestones, CI Pipeline & Pro Extensibility Proof

> **Status:** Draft for review (v1.0) · **Owner:** Abu Hena · **Companions:** [00-mental-model-and-index.md](./00-mental-model-and-index.md) · [01-architecture-blueprint.md](./01-architecture-blueprint.md)
>
> **Rule of Execution:** Each milestone ends with a strict, objective **Done Gate**. Do not start Milestone N+1 while Milestone N has failing tests, PHPStan errors, WPCS errors, or open architecture leaks.

---

## 1. Quality & CI Pipeline (Configured in Milestone 0)

| Layer | Tooling | Strict Standard |
|---|---|---|
| **Static Analysis (PHP)** | PHPStan **Level 8** + `szepeviktor/phpstan-wordpress` | Zero errors; zero baseline shortcuts on new code |
| **Coding Standards (PHP)** | PHPCS + WordPress Coding Standards 3 (`WPCS 3`) + `PHPCompatibilityWP` (PHP 8.1+) | Zero errors; strict `declare(strict_types=1);` |
| **PHP Unit Tests** | PHPUnit 9.6 + Brain Monkey + Yoast PHPUnit Polyfills | All domain services, policies, token crypto, magic bytes, state machines |
| **PHP Integration Tests** | PHPUnit inside `@wordpress/env` (`wp-env`) against real MySQL + WP + WooCommerce | Migrations (`dbDelta`), InnoDB transactions/rollbacks, atomic CAS claims, REST routes, GDPR exporter/eraser |
| **TypeScript / JS Tests** | `tsc --noEmit` (strict mode) + Vitest + Testing Library | Composer state machine, chunk uploader retries/WAF fallback, waveform downsampling, admin components |
| **E2E Browser Tests** | Playwright with Chrome `--use-fake-ui-for-media-stream --use-fake-device-for-media-stream` | Photo upload, live voice recording, live video recording, comment approval zone promotion, hide/purge, WooCommerce review filter |
| **WP.org Compliance** | WordPress **Plugin Check (PCP)** CLI (`wp plugin check snapsay`) | Zero errors; warnings reviewed and documented |
| **CI Matrix (GitHub Actions)** | PHP `8.1`, `8.2`, `8.3`, `8.4` × WP `6.7` & `latest` × WooCommerce `9.0` & `latest` | Runs on every PR and push to `main` |

---

## 2. Ordered v1.0 Milestones

### Milestone 0 — Scaffold, Dual Build & CI Pipeline
**Goal:** Empty, clean plugin activates cleanly with zero notices, builds both JS bundles, and passes full CI checks.
- **Deliverables:**
  - `snapsay.php` (valid WP.org header, `License: GPL-2.0-or-later`, `Requires at least: 6.7`, `Requires PHP: 8.1`), `uninstall.php`, `readme.txt`.
  - `composer.json` (PSR-4 `Snapsay\`, `psr/container`, `woocommerce/action-scheduler`, Strauss scoping config to `vendor-prefixed/`).
  - `package.json`, `tsconfig.json`, `vite.admin.config.ts` (React via `wp-element`), `vite.composer.config.ts` (Preact island + tiny lazy loader).
  - `phpstan.neon.dist`, `phpcs.xml.dist`, `phpunit.xml.dist`, `.wp-env.json`, `playwright.config.ts`, `.github/workflows/ci.yml`.
- **Done Gate:** Plugin activates in `wp-env`; `composer test`, `phpstan`, `phpcs`, `npm run build`, `vitest`, and `wp plugin check` all exit `0`.

---

### Milestone 1 — Kernel, Schema, Storage & Security Core
**Goal:** Complete domain foundation, 4 DB tables, hardened local storage, file inspection, and background queue.
- **Deliverables:**
  - Kernel copied & cleanly namespaced from MemberFlow: `Plugin`, `Container`, `ServiceProvider`, `Hooks`, full `Core/Exceptions/*` hierarchy, `TransactionManager` + `PostCommitQueue`, per-schema `Migrator` (`GET_LOCK` per `$wpdb->prefix + schema_id`, Multisite `wp_initialize_site` hook).
  - Migrations (`schema_id = 'core'`, `1.0.0`): `CreateMediaTable`, `CreateMediaVariantsTable`, `CreateUploadSessionsTable`, `CreateEventsTable`.
  - Repositories & Audit: `MediaRepository`, `VariantRepository`, `UploadSessionRepository`, `EventRepository`, `EventLogger`.
  - Settings & Capabilities: `SettingsRegistry`, `SettingsService` (non-autoloaded where appropriate, strict schema), `CapabilityManager` (`snapsay_manage`, `snapsay_moderate`).
  - Storage: `StorageRegistry`, `StorageKeyFactory`, `Zone`, `LocalStorageDriver` (`realpath` prefix guard + `disk_free_space` guard), `PrivateZoneGuard` (`.htaccess`, `web.config`, `index.php`, `SNAPSAY_PRIVATE_DIR`).
  - Security Inspection: `MimeAllowlist`, `MagicBytes`, `ImageSanitizer` (Imagick/GD mandatory re-encode + 25 MP bomb guard + EXIF strip), `MediaProbe` (WP Core `getID3`), `FileInspector`.
  - Queue & Rate Limit: `JobQueueInterface`, `ActionSchedulerQueue`, `WpCronQueue` fallback, `RateLimiter`.
- **Done Gate:**
  - Unit tests verify: magic-byte forgery rejection (PHP disguised as JPG, SVG rejected, JPEG polyglot stripped on re-encode, 25 MP bomb rejected, audio claiming video track rejected), `TransactionManager` rollback discards `PostCommitQueue`, `StorageKeyFactory` blocks path traversal.
  - Integration tests in `wp-env`: `dbDelta()` creates all 4 tables with zero MySQL errors and idempotent re-runs; `LocalStorageDriver` put/move/delete/exists are idempotent.

---

### Milestone 2 — Two-Phase Upload Engine, Policy Engine & Private Streaming
**Goal:** End-to-end chunked upload, policy enforcement, staged preview streaming, thumbnails, and orphan cleanup work via REST.
- **Deliverables:**
  - `TokenService` (domain-separated HMAC tokens: `upload_ticket`, `claim_token`, `stream_sig`), `GuestIdentity` (`snapsay_gid` HttpOnly cookie + HMAC hash).
  - `UploadQuotaChecker` (indexed queries on `snapsay_upload_sessions` for per-IP/per-guest/per-user session & byte quotas — zero `wp_options` transient pollution).
  - `UploadPolicyEvaluator` + Free providers (`CommentsOpenPolicy`, `PostTypePolicy`, `SettingsPolicy`, `GuestPolicy`).
  - `ChunkWriter` (`flock` exclusive lock + offset check + optional SHA-256) + `UploadService` (session create, status, chunk, WAF `POST` fallback, CAS complete saving validated `waveform_peaks` directly via `VariantRepository`, abort).
  - `UrlResolver`, `SignedUrlService`, `RangeStreamer` (RFC 9110 `206 Partial Content`, `416`, `Accept-Ranges: bytes`, `session_write_close()`, `connection_aborted()`, `nosniff`, `CSP: sandbox`, `64 KB` streaming chunks).
  - `ProcessorRegistry` + `ImageVariantProcessor` (`thumb_sm` 320px, `thumb_md` 800px) + `GenerateVariantsJob`.
  - Scheduled jobs: `OrphanSweepJob` (expired sessions + expired staged media + stale `.part` files), `SessionPruningJob`, `EventPruningJob`.
  - REST Controllers: `ComposerConfigController`, `UploadSessionController`, `StagedMediaController`, `MediaStreamController`.
- **Done Gate:**
  - Integration tests: multi-chunk upload → resume from offset → CAS complete → double-complete returns `409` → `Range: bytes=0-1023` returns `206` with exact `Content-Range` → expired/tampered `stream_sig` returns `403` → `OrphanSweepJob` purges expired staged media and deletes physical files.
  - PHPUnit tests verify `UploadPolicyEvaluator` combination rules (any deny wins, min limits, OR `force_moderation`, all-abstain denies).

---

### Milestone 3 — Comment Attachable, Lifecycle & WooCommerce Reviews
**Goal:** Staged uploads attach atomically to WordPress comments & WooCommerce reviews, follow comment status across zones, and render with zero N+1 queries.
- **Deliverables:**
  - `AttachableRegistry`, `ClaimService` (atomic CAS claim + `owner_binding` + `context_id` + per-comment count verification), `MediaLifecycleService` (desired zone evaluation, `MoveMediaZoneJob`, `PurgeMediaJob`, `ZoneReconcileJob`).
  - `Attachable/Comment/`: `CommentAttachable` (implements `AttachableInterface` + `EmailResolvableAttachableInterface`), `CommentClaimHandler` (`allow_empty_comment`, `duplicate_comment_id`, `preprocess_comment`, `pre_comment_approved`, `comment_post`), `CommentStatusListener` (`transition_comment_status`, `delete_comment`, `trashed_post_comments`, `untrashed_post_comments`, `transition_post_status`, cache invalidation), `CommentRestField` (`/wp/v2/comments` read + write).
  - Rendering: `CommentMediaPrimer` (batch preload + object cache), `MediaRenderer` (context-guarded against `is_admin()`/`is_feed()`/`REST_REQUEST` + `render_block_core/comment-content` for block-theme media-only comments), `TemplateLoader` (`yourtheme/snapsay/*.php` override support), `templates/media-*.php`.
  - `WooCommerce/`: `FeatureCompatibility` (top-level `before_woocommerce_init` HPOS + Cart/Checkout Blocks), `WooServiceProvider`, `VerifiedOwnerPolicy`, `ReviewIntegration` (classic + blockified `woocommerce/product-reviews`), `ReviewMediaFilter` (`_snapsay_media_kinds` bitmask query).
- **Done Gate:**
  - Integration tests: approved comment promotes media `private → public`; pending/spam/trashed comment keeps/demotes media in `private`; deleting comment purges files from both zones; rapid `approve → spam → approve` race converges cleanly; double-claim from 2 tabs fails cleanly; WooCommerce verified-owner policy blocks non-buyers and allows buyers; rendering 50 comments runs **≤ 2 media SQL queries** (asserted via `$wpdb->num_queries`).

---

### Milestone 4 — Preact Composer Island & Public Display Polish
**Goal:** Production-grade, fast, accessible frontend composer and media viewers across desktop, mobile, classic themes, block themes, and WooCommerce.
- **Deliverables:**
  - `Frontend/ComposerAssets.php` (`< 1.5 KB` lazy loader), `FormFieldInjector.php` (classic + block comment form + Woo review form, single-mount guard), `ComposerConfigService.php`.
  - `src/composer/`: Preact state machine, `window.snapsay.composer.registerTool()` API, Photo uploader (multi-select, drag-drop, paste, client resize to `2048px`, alt-text editor, reorder/remove), Audio recorder (`AnalyserNode` live waveform, countdown, pause/resume, preview, waveform peak extraction), Video recorder (`playsinline`, camera flip, bitrate cap, preview), Resumable chunk uploader (with `POST` WAF fallback and offline retry), Permission-denied graceful fallback, Submit guard.
  - Public playback enhancements (lazy-loaded on interaction): Accessible Lightbox, SVG waveform voice player (`1x`/`1.5x`/`2x`, keyboard seek), lazy video card with unsupported-codec download fallback.
  - CSS custom properties theming + CSS logical properties (RTL).
- **Done Gate:**
  - Bundle budgets verified in CI: lazy loader `≤ 2 KB` gzipped; Preact composer `≤ 28 KB` gzipped; base display CSS `≤ 4 KB` gzipped; **0 KB** composer JS downloaded on initial page load before interaction.
  - Vitest suite passes for state machine, chunk resume, WAF fallback, and peak extraction.
  - Playwright E2E passes for photo upload, live voice recording, live video recording, media-only comment, permission-denied fallback, and WooCommerce review media filter.

---

### Milestone 5 — React Admin UI, Moderation Inbox, Compliance & Ops
**Goal:** Full MemberFlow-grade admin experience, privacy compliance, Abilities API, Site Health, and WP-CLI.
- **Deliverables:**
  - Admin REST Controllers: `AdminMediaController`, `AdminStatsController`, `AdminSettingsController`, `AdminHealthController`, `AdminToolsController`, `AttachableMediaController`.
  - `ModerationService` (single & bulk hide/unhide/purge, atomic DB + post-commit zone move/purge + audit log).
  - `src/admin/`: React SPA (`wp-element`), `window.snapsayAdmin.registerRoute()` & `registerSettingsTab()`, Moderation Inbox (Grid + TanStack Table + Slide-over Detail Drawer with live private streaming + Bulk actions), 4-tab Settings UI, Health & Maintenance Tools UI.
  - Native WP Admin → Comments / Woo Reviews **Media** column linking directly to the Moderation Drawer.
  - `Compliance/`: `PrivacyExporter` + `PrivacyEraser` (registered users + guests via `EmailResolvableAttachableInterface`, paginated batches of 50).
  - `Health/SiteHealthChecks.php` (active Private Zone loopback HTTP probe, HTTPS check, Imagick/GD check, Action Scheduler & zone drift checks).
  - `Abilities/AbilitiesRegistrar.php` (`wp_abilities_api_categories_init` + `wp_abilities_api_init`, all 3 explicit annotations, `show_in_rest` + `mcp.public`).
  - `Cli/SnapsayCommand.php` (`wp snapsay status`, `sweep`, `reconcile`, `rebuild-meta`).
- **Done Gate:**
  - Integration tests: capability enforcement (`subscriber` gets `403`, `editor`/`shop_manager` can moderate but gets `403` on `/admin/settings`), GDPR export & erasure remove guest + user media and anonymize `snapsay_events`, Abilities API registers cleanly on WP 6.9+ and no-ops safely on WP 6.7–6.8, `uninstall.php` preserves data by default and cleans everything when opted in.

---

### Milestone 6 — Hardening, Performance Audit & WP.org Release Gate
**Goal:** Zero-defect release candidate ready for WordPress.org submission.
- **Deliverables:**
  - Full Playwright E2E matrix: Classic theme (Twenty Twenty-One / Storefront), Block theme (Twenty Twenty-Five), WooCommerce Classic & Blockified Reviews, HPOS enabled, Multisite subsite test.
  - Performance verification (`wp doctor`, `wp profile`, Query Monitor): zero autoload bloat (`snapsay_*` autoloaded options `< 4 KB`), zero N+1 queries, Lighthouse mobile score unchanged on WooCommerce product pages before interaction.
  - Full 18-Guideline WP.org manual + automated Plugin Check (`wp plugin check snapsay`) audit.
  - Clean release build script producing `snapsay-1.0.0.zip` (excludes `.dev-docs/`, `tests/`, `node_modules/`, `src/` dev configs, includes compiled `build/`, `vendor-prefixed/`, `languages/snapsay.pot`).
- **Done Gate:** All CI matrix jobs green, Plugin Check zero errors, `readme.txt` matches plugin header version + documents bundled libraries & public source repo.

---

## 3. Pro v1 Extensibility Proof (Zero Core Rewrites)

Every planned Pro v1 feature plugs cleanly into Free v1.0's frozen extension surface:

| Pro v1 Feature | Free Extension Points Used | Core Code / Schema Changes Required |
|---|---|---|
| **Cloud Offload + Direct-to-Cloud Uploads** (R2, S3, Bunny, DO Spaces, GCS) | `SERVICE_PROVIDERS`, `REGISTER_STORAGE_DRIVERS` (`StorageDriverInterface` + `SignedUrlStorageInterface` + `PresignedUploadStorageInterface`), `snapsay_upload_sessions.external_upload_id`, `window.snapsayAdmin.registerSettingsTab()` | **None** |
| **AI Transcription & Captions** (Whisper / Deepgram → SEO text + VTT) | `REGISTER_MEDIA_PROCESSORS` (`MediaProcessorInterface`, `is_async() = true`), `snapsay_media_variants` (`variant='transcript'` & `'captions_vtt'`), `MEDIA_ATTACHED`, `RENDER_MEDIA_HTML` | **None** |
| **AI Auto-Moderation** (NSFW / violence / spam) | `MEDIA_STAGED` / `MEDIA_ATTACHED` post-commit listener → async Action Scheduler job → `ModerationServiceInterface::hide( $uuid, 'ai_nsfw', 0, 'addon' )` (D20) | **None** |
| **WooCommerce Growth Pack** (Review-request emails + coupons, Customer Media Gallery, Rich Snippets) | `REGISTER_MIGRATIONS` (Pro's own `schema_id = 'pro_woo_growth'`), `MEDIA_ATTACHED`, `MediaRepositoryInterface::find_for_context()`, `ADMIN_ENQUEUE_SCRIPTS`, `window.snapsayAdmin.registerRoute()` | **None** |
| **Future: Screen Recording / BuddyPress / bbPress / LearnDash / MemberFlow** | `COMPOSER_ENQUEUE_SCRIPTS`, `window.snapsay.composer.registerTool()`, `REGISTER_ATTACHABLES` (`AttachableInterface`), `REGISTER_UPLOAD_POLICIES` (`MemberFlowEntitlementPolicy`) | **None** |
