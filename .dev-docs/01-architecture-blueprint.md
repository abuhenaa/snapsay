# Snapsay: Architecture Blueprint (v1.0)

> **Status:** Draft for review (Audited v1.1) · **Owner:** Abu Hena · **Companions:** [00-mental-model-and-index.md](./00-mental-model-and-index.md) · [02-upload-lifecycle-and-rest-contracts.md](./02-upload-lifecycle-and-rest-contracts.md) · [03-security-and-edge-cases.md](./03-security-and-edge-cases.md) · [04-ux-flows-composer-and-moderation.md](./04-ux-flows-composer-and-moderation.md) · [05-v1-milestones-and-verification.md](./05-v1-milestones-and-verification.md)
>
> **Mental model:** *Composers capture, the stager holds, attachables decide, storage keeps, and everything else just listens.*

This document turns the locked decisions (D1–D18 in the planning decision record) into exact schemas, contracts, a directory tree, and a frozen hook surface. Anything not written here should not be invented during implementation. Update this doc first.

---

## 0. Additional Approved Blueprint Decisions (D19–D20)

| # | Proposal | Why |
|---|---|---|
| **D19** | **Bundle Action Scheduler** (`woocommerce/action-scheduler`, GPL-3.0) behind `JobQueueInterface`, with a WP-Cron fallback. | Zone moves, variant generation, purges, and all Pro work (cloud offload, AI) must be async, retryable, and observable. WP-Cron alone has no retries, no logs, and no concurrency control. Action Scheduler is already loaded on every WooCommerce site and safely de-duplicates multiple bundled copies (it always loads the newest version). |
| **D20** | **Per-media hide flag** (`is_hidden`), in addition to comment status. **Visible = attachable is visible AND media is not hidden.** | A review's text can be fine while one photo is not. Moderators (and Pro AI moderation) need to hide a single item without unapproving the whole review. Media can only *further restrict* visibility, never grant it, so the comment stays the source of truth. |

---

## 1. Layered Architecture (One-Way Dependencies)

```mermaid
flowchart TD
    subgraph L1["1. EDGE"]
        CMP["Preact Composer Island"]
        ADM["React Admin"]
        REST["REST Controllers /snapsay/v1"]
        WPH["WP Comment Hooks: preprocess_comment, comment_post, transition_comment_status, delete_comment"]
        TPL["Renderer + Overridable Templates"]
    end

    subgraph L2["2. APPLICATION SERVICES"]
        UPL["UploadService: sessions, chunks, complete"]
        CLM["ClaimService: tokens to attachable"]
        LIFE["MediaLifecycleService: visibility, zones, purge"]
        MOD["ModerationService: hide, unhide, purge"]
        POL["UploadPolicyEvaluator + Policy Providers"]
    end

    subgraph L3["3. DOMAIN + UNIT OF WORK"]
        MED["MediaRepository: snapsay_media"]
        VAR["VariantRepository: snapsay_media_variants"]
        SES["UploadSessionRepository: snapsay_upload_sessions"]
        EVT["EventLogger: snapsay_events"]
        TXM["TransactionManager + PostCommitQueue"]
    end

    subgraph L4["4. INFRASTRUCTURE ADAPTERS"]
        STO["StorageRegistry: LocalStorageDriver (Free), R2/S3/Bunny (Pro)"]
        PRC["ProcessorRegistry: ImageVariantProcessor (Free), Transcode/AI (Pro)"]
        INS["FileInspector: finfo + magic bytes + getID3 + GD/Imagick"]
        JOB["JobQueue: Action Scheduler"]
    end

    subgraph L5["5. ATTACHABLES & INTEGRATIONS"]
        CA["CommentAttachable (Free)"]
        WOO["WooCommerce module (Free): reviews, verified owner"]
        EXT["Future: bbPress, BuddyPress, LMS, MemberFlow"]
    end

    CMP --> REST
    ADM --> REST
    REST --> UPL
    REST --> MOD
    WPH --> CLM
    WPH --> LIFE
    TPL --> LIFE
    UPL --> POL
    CLM --> POL
    UPL --> INS
    UPL --> STO
    UPL --> TXM
    CLM --> TXM
    LIFE --> TXM
    MOD --> TXM
    TXM --> MED
    TXM --> VAR
    TXM --> SES
    TXM --> EVT
    LIFE -.->|"post-commit"| JOB
    JOB --> STO
    JOB --> PRC
    CA -->|"registers into"| CLM
    WOO -->|"registers policies + attachable hooks"| POL
    EXT -.->|"REGISTER_ATTACHABLES"| CLM
```

**Litmus tests:**
1. Delete `includes/Storage/Local/` and core still compiles; only `LocalStorageServiceProvider` disappears.
2. Delete `includes/WooCommerce/` and blog comments still work 100%.
3. Nothing outside `includes/Attachable/Comment/` calls `get_comment()` or hooks comment actions.

---

## 2. Directory Tree

```text
snapsay/
├── snapsay.php                         # Header, constants, autoload, activation hooks, Plugin::run on plugins_loaded:20
├── uninstall.php                       # Honors "delete all data" setting only
├── composer.json                       # PSR-4 Snapsay\ → includes/, Strauss config (vendor-prefixed/)
├── package.json  tsconfig.json
├── vite.admin.config.ts                # React (externalized wp-element) → build/admin/
├── vite.composer.config.ts             # Preact island → build/composer/ (code-split, lazy)
├── phpcs.xml.dist  phpstan.neon.dist  phpunit.xml.dist  .wp-env.json  playwright.config.ts
├── readme.txt
├── languages/
├── templates/                          # Theme-overridable: yourtheme/snapsay/*.php
│   ├── media-gallery.php
│   ├── media-item-image.php
│   ├── media-item-audio.php
│   └── media-item-video.php
├── includes/
│   ├── Core/            Plugin.php, Container.php, ServiceProvider.php, Hooks.php, Exceptions/*
│   ├── Contracts/       (all interfaces, §4)
│   ├── Database/        Migrator.php, TransactionManager.php, PostCommitQueue.php, Migrations/*
│   ├── Media/           MediaRepository.php, VariantRepository.php,
│   │                    MediaLifecycleService.php, DTO/*
│   ├── Upload/          UploadService.php, UploadSessionRepository.php, ChunkWriter.php,
│   │                    TokenService.php, GuestIdentity.php, UploadQuotaChecker.php
│   ├── Inspection/      FileInspector.php, MagicBytes.php, MimeAllowlist.php,
│   │                    ImageSanitizer.php, MediaProbe.php (getID3 via WP core)
│   ├── Storage/         StorageRegistry.php, StorageKeyFactory.php, Zone.php, DTO/*,
│   │                    Local/LocalStorageDriver.php, Local/PrivateZoneGuard.php
│   ├── Delivery/        UrlResolver.php, SignedUrlService.php, RangeStreamer.php
│   ├── Policy/          UploadPolicyEvaluator.php, DTO/*, Providers/{Settings,Guest,CommentsOpen,PostType}Policy.php
│   ├── Attachable/      AttachableRegistry.php, ClaimService.php,
│   │                    Comment/{CommentAttachable,CommentClaimHandler,CommentStatusListener,CommentRestField}.php
│   ├── WooCommerce/     WooServiceProvider.php, VerifiedOwnerPolicy.php, ReviewIntegration.php,
│   │                    ReviewMediaFilter.php, FeatureCompatibility.php
│   ├── Processing/      ProcessorRegistry.php, ImageVariantProcessor.php
│   ├── Queue/           JobQueueInterface impl: ActionSchedulerQueue.php, WpCronQueue.php, Jobs/*
│   ├── Scheduler/       OrphanSweepJob.php, ZoneReconcileJob.php, SessionPruningJob.php, EventPruningJob.php
│   ├── Rendering/       MediaRenderer.php, CommentMediaPrimer.php (batch preload per page), TemplateLoader.php
│   ├── Frontend/        ComposerAssets.php (lazy loader), ComposerConfigService.php, FormFieldInjector.php
│   ├── Moderation/      ModerationService.php
│   ├── Api/             BaseController.php + controllers (see doc 02)
│   ├── Admin/           AdminServiceProvider.php, Menu/*, AdminAssets.php
│   ├── Settings/        SettingsRegistry.php, SettingsService.php
│   ├── Compliance/      CapabilityManager.php, PrivacyExporter.php, PrivacyEraser.php
│   ├── Abilities/       AbilitiesRegistrar.php (WP Abilities API, guarded by function_exists)
│   ├── Cli/             CliServiceProvider.php, SnapsayCommand.php (WP-CLI ops: sweep, reconcile, status)
│   ├── Health/          SiteHealthChecks.php (private zone exposure, limits, GD/Imagick)
│   └── Audit/           EventLogger.php, EventRepository.php
├── src/
│   ├── shared/          types.ts (REST DTOs), api.ts, errors.ts, i18n.ts
│   ├── admin/           React app (routes registry, settings tabs registry, moderation inbox)
│   └── composer/        Preact island: state machine, recorder, uploader, tool registry
├── build/               (generated, committed to release zip only)
├── vendor-prefixed/     (Strauss output)
└── tests/               Unit/, Integration/, e2e/ (Playwright), js/ (Vitest)
```

---

## 3. Database Schema (Schema id `core`, version `1.0.0`)

**Global rules:** InnoDB, `{$charset_collate}` (`utf8mb4_unicode_520_ci`), all `datetime` columns UTC (`current_time( 'mysql', true )`), all sizes and durations in unsigned integers, every index ≤ 767 bytes (`varchar(n)` × 4 bytes), strict `dbDelta()` syntax (no inline `--` SQL comments inside migration strings, explicit `DEFAULT NULL`, two spaces after `PRIMARY KEY`, `KEY` never `INDEX`, zero `FOREIGN KEY` constraints), and every table per-site (`$wpdb->prefix`, multisite-isolated by construction).

### 3.1 `{prefix}snapsay_media`

```sql
CREATE TABLE {prefix}snapsay_media (
  id                bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid              char(36)            NOT NULL,
  upload_session_id bigint(20) unsigned DEFAULT NULL,
  attachable_type   varchar(32)         NOT NULL DEFAULT '',
  attachable_id     bigint(20) unsigned NOT NULL DEFAULT 0,
  context_type      varchar(32)         NOT NULL,
  context_id        bigint(20) unsigned NOT NULL,
  owner_user_id     bigint(20) unsigned NOT NULL DEFAULT 0,
  owner_guest_hash  char(64)            DEFAULT NULL,
  kind              varchar(16)         NOT NULL,
  source            varchar(16)         NOT NULL,
  mime_type         varchar(100)        NOT NULL,
  file_ext          varchar(10)         NOT NULL,
  size_bytes        bigint(20) unsigned NOT NULL,
  duration_ms       int(10) unsigned    DEFAULT NULL,
  width             int(10) unsigned    DEFAULT NULL,
  height            int(10) unsigned    DEFAULT NULL,
  alt_text          varchar(500)        DEFAULT NULL,
  checksum_sha256   char(64)            NOT NULL,
  storage_driver    varchar(32)         NOT NULL,
  storage_zone      varchar(16)         NOT NULL,
  storage_key       varchar(255)        NOT NULL,
  status            varchar(20)         NOT NULL,
  is_hidden         tinyint(1) unsigned NOT NULL DEFAULT 0,
  hidden_reason     varchar(64)         DEFAULT NULL,
  variants_state    varchar(16)         NOT NULL DEFAULT 'pending',
  sort_order        smallint(5) unsigned NOT NULL DEFAULT 0,
  meta              longtext            DEFAULT NULL,
  expires_at        datetime            DEFAULT NULL,
  attached_at       datetime            DEFAULT NULL,
  created_at        datetime            NOT NULL,
  updated_at        datetime            NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY attachable (attachable_type, attachable_id, sort_order),
  KEY status_expires (status, expires_at),
  KEY context (context_type, context_id, status),
  KEY moderation (status, is_hidden, kind, created_at),
  KEY driver_zone (storage_driver, storage_zone, status),
  KEY owner_user (owner_user_id, created_at),
  KEY owner_guest (owner_guest_hash),
  KEY session (upload_session_id),
  KEY checksum (checksum_sha256)
);
```

**Column semantics (`snapsay_media`):**
- `uuid`: `wp_generate_uuid4()` — public identifier and storage path segment (never sequential `id`).
- `attachable_type` / `attachable_id`: `''` / `0` while staged; `'comment'` + `comment_ID` once claimed.
- `context_type` / `context_id`: where media is posted (e.g., `'post'` + post/product ID) for policies, stats, and Woo filters.
- `owner_guest_hash`: `HMAC-SHA256` of guest cookie ID (never raw cookie or IP).
- `kind`: `'image' | 'audio' | 'video'`; `source`: `'upload' | 'recording'`; `mime_type`: strictly server-detected.
- `storage_driver`: `'local' | 'r2' | 's3' | ...`; `storage_zone`: **actual** zone `'private' | 'public'`; `storage_key`: relative key, never an absolute path or URL.
- `status`: `'staged' | 'attached' | 'purging'` (see Doc 02 §1). `is_hidden`: D20 per-item moderation flag (`hidden_reason`: `'moderator' | 'ai_nsfw' | ...`).
- `variants_state`: `'pending' | 'ready' | 'partial' | 'failed'`; `expires_at`: staged TTL (UTC), cleared to `NULL` once attached.
- **Max index width:** `driver_zone` = `(32 + 16 + 20) × 4 = 272 bytes`; `owner_guest` / `checksum` = `64 × 4 = 256 bytes` (all ≪ 767 bytes).

> [!NOTE]
> There is **no `visibility` column on purpose**. Visibility is derived (`attachable visible AND NOT is_hidden`) so it can never drift from comment status. `storage_zone` records where the file *actually* is; `ZoneReconcileJob` repairs any drift between the actual zone and the *desired* zone.

### 3.2 `{prefix}snapsay_media_variants`

```sql
CREATE TABLE {prefix}snapsay_media_variants (
  id              bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  media_id        bigint(20) unsigned NOT NULL,
  variant         varchar(32)         NOT NULL,
  processor       varchar(32)         NOT NULL,
  status          varchar(16)         NOT NULL,
  mime_type       varchar(100)        DEFAULT NULL,
  size_bytes      bigint(20) unsigned DEFAULT NULL,
  width           int(10) unsigned    DEFAULT NULL,
  height          int(10) unsigned    DEFAULT NULL,
  duration_ms     int(10) unsigned    DEFAULT NULL,
  storage_driver  varchar(32)         DEFAULT NULL,
  storage_zone    varchar(16)         DEFAULT NULL,
  storage_key     varchar(255)        DEFAULT NULL,
  attempts        smallint(5) unsigned NOT NULL DEFAULT 0,
  last_error      varchar(255)        DEFAULT NULL,
  meta            longtext            DEFAULT NULL,
  created_at      datetime            NOT NULL,
  updated_at      datetime            NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY media_variant (media_id, variant),
  KEY status (status, updated_at)
);
```

**Column semantics (`snapsay_media_variants`):**
- `variant`: `'thumb_sm' | 'thumb_md' | 'poster' | 'waveform'` (Free) or `'mp4_720' | 'captions_vtt' | 'transcript'` (Pro).
- `processor`: `'image' | 'client'` (Free) or `'bunny_stream' | 'whisper'` (Pro).
- `status`: `'pending' | 'ready' | 'failed'`.
- `storage_driver` / `storage_zone` / `storage_key`: `NULL` for data-only variants (e.g., audio waveform peak arrays stored in `meta` JSON).

### 3.3 `{prefix}snapsay_upload_sessions`

```sql
CREATE TABLE {prefix}snapsay_upload_sessions (
  id                  bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid                char(36)            NOT NULL,
  token_hash          char(64)            NOT NULL,
  strategy            varchar(16)         NOT NULL,
  storage_driver      varchar(32)         NOT NULL,
  temp_key            varchar(255)        NOT NULL,
  external_upload_id  varchar(191)        DEFAULT NULL,
  owner_user_id       bigint(20) unsigned NOT NULL DEFAULT 0,
  owner_guest_hash    char(64)            DEFAULT NULL,
  ip_hash             char(64)            NOT NULL,
  context_type        varchar(32)         NOT NULL,
  context_id          bigint(20) unsigned NOT NULL,
  kind                varchar(16)         NOT NULL,
  source              varchar(16)         NOT NULL,
  declared_mime       varchar(100)        NOT NULL,
  declared_size       bigint(20) unsigned NOT NULL,
  received_bytes      bigint(20) unsigned NOT NULL DEFAULT 0,
  chunk_size          int(10) unsigned    NOT NULL,
  status              varchar(16)         NOT NULL,
  media_id            bigint(20) unsigned DEFAULT NULL,
  reject_code         varchar(64)         DEFAULT NULL,
  meta                longtext            DEFAULT NULL,
  expires_at          datetime            NOT NULL,
  created_at          datetime            NOT NULL,
  updated_at          datetime            NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  UNIQUE KEY token_hash (token_hash),
  KEY status_expires (status, expires_at),
  KEY owner_user (owner_user_id, created_at),
  KEY owner_guest (owner_guest_hash, created_at),
  KEY ip_created (ip_hash, created_at)
);
```

**Column semantics (`snapsay_upload_sessions`):**
- `uuid`: public non-sequential session identifier used in REST route paths (`/uploads/sessions/{uuid}/*`).
- `token_hash`: `hash( 'sha256', $raw_token )`; raw secret `session_token` is returned once on creation and sent in the `X-Snapsay-Session-Token` header (never in URLs/access logs).
- `strategy`: `'chunked'` (Free/Local) or `'presigned'` (Pro direct-to-cloud multipart).
- `temp_key`: relative key in private temp area (Local: `tmp/{session_id}.part`; Cloud: object key). `external_upload_id`: cloud multipart `UploadId` (Pro) so `temp_key` is never overloaded. `meta`: JSON for part ETags or chunk bitmap.
- `ip_hash`: `HMAC-SHA256` of client IP using site-salted key; used strictly for rate limiting and pruned with the session.
- `status`: `'open' | 'completing' | 'completed' | 'aborted' | 'expired' | 'rejected'`.

### 3.4 `{prefix}snapsay_events` (append-only, prunable)

```sql
CREATE TABLE {prefix}snapsay_events (
  id           bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  entity_type  varchar(32)         NOT NULL,
  entity_id    bigint(20) unsigned NOT NULL,
  event_type   varchar(48)         NOT NULL,
  actor_type   varchar(16)         NOT NULL,
  actor_id     bigint(20) unsigned NOT NULL DEFAULT 0,
  context      longtext            DEFAULT NULL,
  created_at   datetime            NOT NULL,
  PRIMARY KEY  (id),
  KEY entity (entity_type, entity_id, created_at),
  KEY event_created (event_type, created_at),
  KEY actor (actor_type, actor_id),
  KEY created_at (created_at)
);
```

**Column semantics (`snapsay_events`):**
- `entity_type`: `'media' | 'upload_session' | 'settings'`.
- `event_type`: `'staged' | 'attached' | 'rejected' | 'hidden' | 'unhidden' | 'zone_moved' | 'purged' | 'erased' | ...`.
- `actor_type`: `'user' | 'guest' | 'moderator' | 'system' | 'cron' | 'api' | 'addon'`.
- `context`: JSON metadata; never stores raw IP addresses or raw file contents.
- `KEY actor` enables O(log N) GDPR personal data export/erasure without full-table scans; `KEY created_at` enables fast retention pruning.

**Retention defaults:** sessions pruned 7 days after reaching a terminal status; events pruned after 180 days (filterable); the privacy eraser anonymizes `actor_id` and strips `context` personal data.

### 3.5 Denormalized comment meta (read-path optimization)

| Meta key | Value | Why |
|---|---|---|
| `_snapsay_media_kinds` | bitmask (1 = image, 2 = audio, 4 = video), written post-commit on attach/purge | WooCommerce "with photos/videos" filter and `has media` checks via `WP_Comment_Query` meta_query without joining custom tables. Rebuilt by `ZoneReconcileJob` if missing. |

---

## 4. Contracts (Interface Signatures)

All in `Snapsay\Contracts`. All DTOs are `final class` with `public readonly` properties (strictly **PHP 8.1**-compatible; do **not** use `readonly class`, which requires PHP 8.2).

### 4.1 Kernel (copied from MemberFlow, renamed)

```php
interface ServiceProviderInterface {
    public function register( Container $container ): void; // bindings only, zero WP hooks
    public function boot( Container $container ): void;     // WP hooks, registrations
}

interface TransactionManagerInterface {
    /** Runs callback in one InnoDB transaction (SAVEPOINT when nested). */
    public function run( callable $callback ): mixed;
    public function in_transaction(): bool;
    public function post_commit(): PostCommitQueue;        // defer( callable ) fires only after outermost COMMIT
}

interface SchemaMigratorInterface {
    public function register_schema( string $schema_id, string $target_version, array $migrations ): void;
    public function run_all(): void;
    public function needs_migration( ?string $schema_id = null ): bool;
    public function get_installed_version( string $schema_id = 'core' ): string;
}
```

### 4.2 Storage

```php
interface StorageDriverInterface {
    public function id(): string;                                      // 'local'
    public function capabilities(): StorageCapabilities;
    /** Stores a copy of $local_path without deleting the caller's source file. */
    public function put_file( string $key, Zone $zone, string $local_path, string $mime ): StoredObject;
    public function move_zone( string $key, Zone $from, Zone $to ): void; // idempotent: no-op if already in $to
    public function delete( string $key, Zone $zone ): void;             // idempotent: missing = success
    public function delete_prefix( string $prefix, Zone $zone ): void;   // idempotent: cleans {yyyy}/{mm}/{uuid}/ directory/prefix on purge
    public function exists( string $key, Zone $zone ): bool;
    public function public_url( string $key ): ?string;                  // null when no public zone URL
    public function read_stream( string $key, Zone $zone, ?ByteRange $range = null ): ReadStream;
}

// Narrow optional interfaces (ISP): ask capabilities() first.
interface SignedUrlStorageInterface {
    public function signed_url( string $key, Zone $zone, int $ttl_seconds ): string;
}
interface PresignedUploadStorageInterface {                              // Pro direct-to-cloud
    public function begin_multipart( string $temp_key, string $mime ): MultipartUpload;
    public function sign_part( MultipartUpload $upload, int $part_number, int $ttl_seconds ): string;
    public function complete_multipart( MultipartUpload $upload, array $parts ): void;
    public function abort_multipart( MultipartUpload $upload ): void;
    public function download_to_temp( string $temp_key ): string;      // for server-side inspection
}

final class StorageCapabilities {
    public function __construct(
        public readonly bool $zones = true,
        public readonly bool $signed_urls = false,
        public readonly bool $presigned_uploads = false,
        public readonly bool $server_side_move = true,
    ) {}
}

enum Zone: string { case Private = 'private'; case Public = 'public'; }
```

**Storage key format:** `{yyyy}/{mm}/{uuid}/{name}.{ext}`, where `name` is `original` or a variant id. Keys never include user input (no original filename). Zone is a driver concern. The Local driver maps it as follows:
- public → `wp-content/uploads/snapsay/`
- private → `wp-content/uploads/snapsay-private-{random12}/` (or the `SNAPSAY_PRIVATE_DIR` constant, which can point outside the webroot)

### 4.3 Attachables

```php
interface AttachableInterface {
    public function type(): string;                                       // 'comment'
    /** Validate that media from $context may be claimed into this attachable during creation. */
    public function resolve( int $attachable_id ): ?AttachableRef;        // null = does not exist
    public function is_visible( int $attachable_id ): bool;               // comment approved + parent post viewable
    public function user_can_view( int $attachable_id, int $user_id ): bool; // moderators see pending
    public function user_can_manage( int $attachable_id, int $user_id ): bool;
}

// Optional narrow interface (ISP) for GDPR export/erasure without coupling Compliance to wp_comments.
interface EmailResolvableAttachableInterface {
    /** @return int[] Attachable IDs authored by the given email address (paginated). */
    public function find_ids_by_email( string $email, int $page, int $per_page ): array;
}

final class AttachableRef {
    public function __construct(
        public readonly string $type,
        public readonly int $id,
        public readonly string $context_type,
        public readonly int $context_id,   // e.g. 'post', product ID
        public readonly int $author_user_id,
    ) {}
}
```

The attachable implementation is responsible for listening to its own platform's lifecycle (e.g. `transition_comment_status`) and calling `MediaLifecycleService::attachable_changed( type, id )` or `::attachable_deleted( type, id )`. Core never knows what a comment is.

### 4.4 Upload Policy

```php
interface UploadPolicyProviderInterface {
    public function id(): string;
    public function priority(): int;                                     // lower runs first
    public function evaluate( UploadContext $ctx ): PolicyDecision;
}

final class UploadContext {
    public function __construct(
        public readonly int $user_id,
        public readonly ?string $guest_hash,
        public readonly string $context_type,
        public readonly int $context_id,
        public readonly ?string $kind,            // null = "what may this user do here?" (composer config)
        public readonly ?int $declared_size,
        public readonly ?int $duration_ms,
        public readonly string $phase,            // 'config' | 'session' | 'complete' | 'claim'
    ) {}
}

final class PolicyDecision {
    public static function abstain(): self;                            // no opinion
    public static function deny( string $code, string $message ): self;
    public static function allow( ?MediaLimits $limits = null, bool $force_moderation = false ): self;
}
```

**Combination rules (`UploadPolicyEvaluator`):**
- Any `deny` wins.
- Limits merge by taking the **minimum** per field.
- `force_moderation` is OR'ed.
- If every provider abstains, the result is a deny.

Free providers: `CommentsOpenPolicy`, `PostTypePolicy`, `SettingsPolicy`, `GuestPolicy` (forces moderation for guests), and `WooCommerce\VerifiedOwnerPolicy`.

### 4.5 Processing & Queue

```php
interface MediaProcessorInterface {
    public function id(): string;
    public function variants_for( MediaView $media ): array;             // e.g. ['thumb_sm','thumb_md']
    public function is_async(): bool;
    public function process( MediaView $media, string $variant, ProcessingContext $ctx ): VariantResult;
}

interface JobQueueInterface {
    /**
     * Idempotent by ($hook, $args): duplicates are skipped.
     * Both ActionSchedulerQueue and WpCronQueue deliver ONE associative $payload array to the hook callback.
     */
    public function enqueue( string $hook, array $args, int $delay_seconds = 0, string $group = 'snapsay' ): void;
    public function is_pending( string $hook, array $args, string $group = 'snapsay' ): bool;
}
```

### 4.6 Repositories & Services (key public methods)

```php
interface MediaRepositoryInterface {
    public function find_by_uuid( string $uuid ): ?MediaView;
    /** Batch for render path: one query per page of comments. @return array<int, MediaView[]> keyed by attachable_id */
    public function find_for_attachables( string $type, array $ids ): array;
    /** Context-scoped listing (e.g., all visible media on a WooCommerce product for Pro galleries). */
    public function find_for_context( string $context_type, int $context_id, ?string $kind = null, int $page = 1, int $per_page = 25 ): array;
    /**
     * Atomic CAS claim: WHERE status='staged' AND expires_at > NOW AND context/owner match.
     * @param ClaimItem[] $items Each carries media_id, sort_order, and optional sanitized alt_text.
     */
    public function claim( array $items, AttachableRef $ref, OwnerIdentity $owner ): int;
    public function set_zone( int $media_id, Zone $zone ): void;
    public function set_hidden( int $media_id, bool $hidden, ?string $reason ): void;
    public function find_expired_staged( int $limit ): array;
    public function find_zone_drift( int $limit ): array;
}

interface MediaLifecycleServiceInterface {
    public function attachable_changed( string $type, int $id ): void;   // recompute desired zones, move sync on local / defer async on remote
    public function context_changed( string $context_type, int $context_id ): void; // e.g., post trashed/drafted/published
    public function attachable_deleted( string $type, int $id ): void;   // mark purging, defer purge
    public function desired_zone( MediaView $media ): Zone;              // Public iff attachable visible AND !hidden
}

interface ModerationServiceInterface {
    public function hide( string $uuid, string $reason, int $actor_id, string $actor_type = 'moderator' ): MediaView;
    public function unhide( string $uuid, int $actor_id, string $actor_type = 'moderator' ): MediaView;
    public function purge( string $uuid, int $actor_id, string $actor_type = 'moderator' ): void;
    /** @param string[] $uuids Max 50 per batch. */
    public function bulk_action( array $uuids, string $action, ?string $reason, int $actor_id ): BulkModerationResult;
}
```

### 4.7 Exception Hierarchy (`Snapsay\Core\Exceptions`)

Matches MemberFlow's strict separation between infrastructure failures (`\Exception`) and client/domain validation errors (`\RuntimeException`) so controllers never accidentally convert a `502`/`503` storage outage into a `400` client error:

| Exception Class | Parent | Default HTTP | Meaning |
|---|---|---:|---|
| `StorageException` | `\Exception` | `502` | Storage driver I/O, disk full, or remote S3/R2/Bunny failure |
| `TransientStorageException` | `StorageException` | `503` | Retryable storage timeout/throttling (re-queued by Action Scheduler) |
| `MigrationException` | `\Exception` | `500` | Schema migration or DB lock failure |
| `ServiceNotFoundException` | `\Exception` (PSR-11 `NotFoundExceptionInterface`) | `500` | Container binding missing |
| `DomainValidationException` | `\RuntimeException` | `400` / `422` | Invalid payload, bad MIME/magic bytes, oversized file, invalid chunk offset |
| `PolicyDeniedException` | `\RuntimeException` | `403` | Upload policy or capability check denied |
| `InvalidTokenException` | `\RuntimeException` | `401` / `403` | Expired, tampered, or mismatched session/claim/stream signature |
| `MediaNotFoundException` | `\RuntimeException` | `404` | Media UUID or upload session does not exist |
| `RateLimitException` | `\RuntimeException` | `429` | Per-IP, per-guest, or per-user upload limit exceeded (`Retry-After` header) |
| `UnsupportedCapabilityException` | `\RuntimeException` | `501` | Caller invoked optional ISP feature not declared in `capabilities()` |

---

## 5. Frozen Hook Surface (`Snapsay\Core\Hooks`, v1.0.0)

**Rules:**
- Every *announcement* action fires **after COMMIT** via `PostCommitQueue`.
- Payloads are scalars or `MediaView` DTOs, never SDK objects or raw rows.
- Removing or renaming a hook requires a 2-minor-version deprecation via `do_action_deprecated` / `apply_filters_deprecated`.

### 5.1 Bootstrap & Registration (actions/filters fired by core)

| Constant | Hook | Type | Payload |
|---|---|---|---|
| `SERVICE_PROVIDERS` | `snapsay_service_providers` | filter | `string[]` provider FQCNs |
| `REGISTER_MIGRATIONS` | `snapsay_register_migrations` | action | `SchemaMigratorInterface` |
| `REGISTER_STORAGE_DRIVERS` | `snapsay_register_storage_drivers` | action | `StorageRegistry` |
| `REGISTER_MEDIA_PROCESSORS` | `snapsay_register_media_processors` | action | `ProcessorRegistry` |
| `REGISTER_ATTACHABLES` | `snapsay_register_attachables` | action | `AttachableRegistry` |
| `REGISTER_UPLOAD_POLICIES` | `snapsay_register_upload_policies` | action | `UploadPolicyEvaluator` |
| `REST_API_INIT` | `snapsay_rest_api_init` | action | `string $namespace` |
| `ADMIN_ENQUEUE_SCRIPTS` | `snapsay_admin_enqueue_scripts` | action | `string $hook_suffix` (for Pro admin routes/tabs) |
| `ADMIN_LOCALIZED_DATA` | `snapsay_admin_localized_data` | filter | `array $data` (localized into `window.snapsayAdminConfig`) |
| `COMPOSER_ENQUEUE_SCRIPTS` | `snapsay_composer_enqueue_scripts` | action | `string $context_type, int $context_id` (for Pro composer tools) |

### 5.2 Lifecycle Announcements (post-commit actions)

| Constant | Hook | Payload |
|---|---|---|
| `MEDIA_STAGED` | `snapsay_media_staged` | `MediaView` |
| `MEDIA_REJECTED` | `snapsay_media_rejected` | `int $session_id, string $code` |
| `MEDIA_ATTACHED` | `snapsay_media_attached` | `MediaView[] $items, AttachableRef $ref` |
| `MEDIA_VISIBILITY_CHANGED` | `snapsay_media_visibility_changed` | `MediaView $media, bool $visible` |
| `MEDIA_HIDDEN` | `snapsay_media_hidden` | `MediaView, string $reason, int $actor_id` |
| `MEDIA_UNHIDDEN` | `snapsay_media_unhidden` | `MediaView, int $actor_id` |
| `MEDIA_ZONE_MOVED` | `snapsay_media_zone_moved` | `MediaView, Zone $from, Zone $to` |
| `MEDIA_PURGED` | `snapsay_media_purged` | `string $uuid, string $type, int $attachable_id` |
| `VARIANT_READY` | `snapsay_variant_ready` | `MediaView, string $variant` |
| `VARIANT_FAILED` | `snapsay_variant_failed` | `MediaView, string $variant, string $error` |

### 5.3 Filters (customization)

| Constant | Hook | Filters |
|---|---|---|
| `ALLOWED_MIME_TYPES` | `snapsay_allowed_mime_types` | `array<kind, string[]>`. Can only *narrow* the hard allowlist (core intersects) |
| `MEDIA_LIMITS` | `snapsay_media_limits` | `MediaLimits` per context |
| `COMPOSER_CONFIG` | `snapsay_composer_config` | Array sent to the composer (tools, labels, limits) |
| `RENDER_MEDIA_HTML` | `snapsay_render_media_html` | `string $html, MediaView[] $items, AttachableRef` |
| `MEDIA_URL` | `snapsay_media_url` | `string $url, MediaView, ?string $variant` (CDN rewrite) |
| `STAGED_TTL` | `snapsay_staged_ttl` | `int` seconds (default 7200) |
| `CAN_MODERATE` | `snapsay_user_can_moderate` | `bool, int $user_id` |

### 5.4 JavaScript Extension Surface

```ts
// Admin (React, externalized wp-element), same pattern as MemberFlow
window.snapsayAdmin.registerRoute({ path, title, component, capability });
window.snapsayAdmin.registerSettingsTab({ id, title, component, order });

// Composer (framework-agnostic so Pro tools never depend on our Preact version)
window.snapsay.composer.registerTool({
  id: 'screen-record', label, icon /* SVG string */, kinds: ['video'], order: 40,
  isSupported: () => boolean,
  mount(el: HTMLElement, api: ComposerToolApi): () => void,   // returns unmount
});
// ComposerToolApi: { addFile(file: Blob, meta), getLimits(), getState(), on(event, cb), i18n }
```

### 5.5 Abilities API (WP 6.9+, guarded by `function_exists( 'wp_register_ability' )`)

Registration strictly follows the two-hook order required by WordPress core:
1. `wp_abilities_api_categories_init`: registers category `snapsay` (`wp_register_ability_category`).
2. `wp_abilities_api_init`: registers abilities under `snapsay/*`, each delegating to `MediaService` / `ModerationService` (thin adapters, never duplicating controller logic), with `input_schema`, `output_schema`, `permission_callback`, `meta.show_in_rest => true`, `meta.mcp.public => true`, and **all three** `meta.annotations` booleans populated explicitly (never `null`):

| Ability | `readonly` | `destructive` | `idempotent` | Capability |
|---|---|---|---|---|
| `snapsay/list-media` | `true` | `false` | `true` | `snapsay_moderate` |
| `snapsay/get-media-stats` | `true` | `false` | `true` | `snapsay_moderate` |
| `snapsay/set-media-visibility` | `false` | `false` | `true` | `snapsay_moderate` |
| `snapsay/purge-media` | `false` | `true` | `true` | `snapsay_moderate` |

---

## 6. Capabilities

| Capability | Granted on activation to | Used for |
|---|---|---|
| `snapsay_manage` | administrator | Settings, health, tools |
| `snapsay_moderate` | administrator, editor, shop_manager | Moderation inbox, hide/purge, private stream |

`snapsay_moderate` also passes for anyone with `moderate_comments` (filterable via `CAN_MODERATE`).

---

## 7. Boot Sequence

```mermaid
sequenceDiagram
    participant WP as WordPress
    participant Boot as snapsay.php (top-level)
    participant Add as Addons (Pro, integrations)
    participant K as Snapsay Kernel
    participant M as Migrator

    Boot->>Boot: Load vendor-prefixed/autoload.php + action-scheduler.php
    Boot->>WP: Register activation/deactivation hooks (top-level)
    Boot->>WP: Hook before_woocommerce_init (declare HPOS + cart_checkout_blocks compat)
    WP->>Add: plugins_loaded (10): add_filter SERVICE_PROVIDERS
    WP->>K: plugins_loaded (20): Plugin::run()
    K->>K: Phase 1 register() all providers (bindings only)
    K->>K: Phase 2 boot(): hooks + REGISTER_* actions
    K->>M: REGISTER_MIGRATIONS then run_all() (GET_LOCK per prefix+schema_id)
    Note over K: WooCommerceServiceProvider boots only if class_exists('WooCommerce')
    Note over K: CliServiceProvider boots only if defined('WP_CLI') && WP_CLI
```

**Critical timing rules:**
- `before_woocommerce_init` fires before `plugins_loaded:20`, and Action Scheduler's version-negotiation bootstrap must run on `plugins_loaded` priority `-10` / top-level require. Both live in `snapsay.php`, never inside `Plugin::boot()`.
- During WordPress plugin activation (`register_activation_hook`), `plugins_loaded` has already fired, so `Plugin::activate()` MUST call `self::instance()->run()` first before firing `Hooks::PLUGIN_ACTIVATE` (otherwise `CapabilityManager::grant_defaults()` and initial migrations never run on activation).
- Action Scheduler functions (`as_*`) MUST NOT be called before `did_action( 'init' ) > 0` (triggers `_doing_it_wrong()`); `ActionSchedulerQueue` checks `did_action( 'init' ) > 0` before calling Action Scheduler APIs.

Multisite: network activation iterates site IDs (`switch_to_blog` / `restore_current_blog`) to migrate tables and grant capabilities; `wp_initialize_site` triggers them for newly created subsites; `wp_uninitialize_site` drops that site's tables only when "delete all data" is enabled.

---

## 8. Licensing & WordPress.org Compliance Summary

- **Plugin license:** `GPL-2.0-or-later` (`License URI: https://www.gnu.org/licenses/gpl-2.0.html`).
- **Bundled libraries (Guideline 1 & 13):**
  - `woocommerce/action-scheduler` (GPL-3.0-or-later, compatible with `GPL-2.0-or-later`; never prefixed so version negotiation works across plugins).
  - `psr/container` (MIT, standard PHP-FIG PSR-11 interface; not prefixed to preserve PSR-11 interoperability. Strauss scoping is reserved for non-PSR runtime SDKs if added later, e.g., AWS SDK in Pro).
  - `preact` (MIT, bundled for frontend composer island; not a WP core library).
  - **Core-bundled libraries reused via WP handles (never re-bundled):** `wp-element` (React/ReactDOM for Admin), `wp-api-fetch`, `wp-i18n`, `wp-includes/ID3/getid3.php` (media duration/codec inspection).
- **Source availability (Guideline 4):** `readme.txt` links to the public GitHub repository with build instructions for all compiled JS/CSS.
- **Zero trialware / zero telemetry (Guidelines 5, 7, 8, 10, 11):** All local Free features work with zero license checks, zero remote code, zero default telemetry, zero forced links, and notices scoped strictly to Snapsay screens.

---

## 9. Architecture Leak Red Flags

- `get_comment()` or `add_action( '*comment*' )` outside `includes/Attachable/Comment/` (or `WooCommerce/` for review UI).
- `wp_upload_dir()`, `rename()`, or `unlink()` outside `includes/Storage/Local/`.
- Any `do_action()` / file move / file delete executed inside `TransactionManager::run()` instead of `post_commit()->defer()`.
- Trusting `$_FILES['type']`, a client-declared MIME, duration, or dimensions.
- Building a media URL by hand instead of `UrlResolver`.
- Any query in the render path that runs **per comment** (must batch through `CommentMediaPrimer`).
- `current_time( 'mysql' )` without `true`; floats for sizes or durations.
- Any `is_pro()` branch, license check, or upsell nag that degrades a Free feature (Guideline 5).
