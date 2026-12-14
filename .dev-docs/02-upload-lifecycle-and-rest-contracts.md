# Snapsay: Upload Lifecycle, State Machines & REST v1 Contracts

> **Status:** Draft for review (v1.0) · **Owner:** Abu Hena · **Companion:** [01-architecture-blueprint.md](./01-architecture-blueprint.md)
>
> **Scope:** Exact state transitions, token/guest identity mechanics, two-phase claim flow, private HTTP Range streaming, and every `/snapsay/v1` REST contract (including Pro presigned parity).

---

## 1. Entity State Machines

Invalid transitions MUST throw `DomainValidationException` (HTTP `409 Conflict` or `422`) and NEVER silently overwrite state.

### 1.1 Upload Session State Machine (`snapsay_upload_sessions.status`)

```mermaid
stateDiagram-v2
    [*] --> open: POST /uploads/sessions
    open --> open: PUT /chunks (received_bytes advances)
    open --> completing: POST /complete (atomic CAS)
    open --> aborted: DELETE /sessions/{uuid}
    open --> expired: OrphanSweepJob (expires_at < NOW)
    completing --> completed: Inspection + put_file + DB commit
    completing --> rejected: Magic-byte / policy / image decode failure
    completing --> expired: Stuck lock recovery (>10m in completing)
    completed --> [*]
    aborted --> [*]
    rejected --> [*]
    expired --> [*]
```

- **Terminal states:** `completed`, `aborted`, `rejected`, `expired` (pruned 7 days after `updated_at`).
- **CAS completion lock:** `UPDATE {prefix}snapsay_upload_sessions SET status='completing', updated_at=%s WHERE id=%d AND status='open' AND received_bytes = declared_size AND expires_at > %s`. If `rows_affected === 0`, return `409 session_not_completable` (blocks double-submit races).
- **Temp cleanup:** Any transition into `completed`, `aborted`, `rejected`, or `expired` deletes `temp_key` (or aborts cloud multipart via `abort_multipart()`) after DB commit.

### 1.2 Media State Machine (`snapsay_media.status`) & Storage Zone (`storage_zone`)

```mermaid
stateDiagram-v2
    [*] --> staged: Upload completed (zone = private)
    staged --> attached: ClaimService atomic CAS on comment submit
    staged --> purging: User discards OR OrphanSweepJob (expires_at < NOW)
    attached --> purging: Comment permanently deleted OR Moderator purges OR GDPR Eraser
    purging --> [*]: PurgeMediaJob deletes objects (both zones) + DB rows
```

**Visibility & Zone Invariant (always derived, never stored separately):**

```text
is_visible(media)   := (media.status === 'attached')
                       AND attachable.is_visible(media.attachable_id)
                       AND (media.is_hidden === false)

desired_zone(media) := is_visible(media) ? Zone::Public : Zone::Private
```

| Event | Media Status | `is_hidden` | Desired Zone | Action Triggered (Post-Commit) |
|---|---|---:|---|---|
| Upload completed | `staged` | `0` | `private` | Enqueue `GenerateVariantsJob` (thumbs in `private`) |
| Comment posted (approved) | `attached` | `0` | `public` | Local: sync `move_zone(private → public)` post-commit (fallback to `MoveMediaZoneJob` on error); Cloud: enqueue `MoveMediaZoneJob` + update `_snapsay_media_kinds` |
| Comment posted (held/pending) | `attached` | `0` | `private` | Stays in `private`; update `_snapsay_media_kinds` |
| Moderator approves comment | `attached` | `0` | `public` | Move `private → public` (sync on Local, async `MoveMediaZoneJob` on Cloud) |
| Moderator unapproves / marks spam / trashes comment (or parent post trashed / drafted) | `attached` | `0` | `private` | Move `public → private` (sync on Local, async `MoveMediaZoneJob` on Cloud) |
| Moderator hides single media item (D20) | `attached` | `1` | `private` | Move `public → private` |
| Moderator unhides single media item | `attached` | `0` | `public` (if comment & post visible) | Move `private → public` |
| Comment permanently deleted / moderator purges media | `purging` | any | none | Enqueue `PurgeMediaJob` (deletes original + variants from both zones via `delete_prefix()`, then deletes DB rows) |

> [!IMPORTANT]
> **Why `MoveMediaZoneJob` re-evaluates `desired_zone()` at execution time:**
> Suppose a moderator approves a comment and 2 seconds later marks it as spam before the first job finishes. The job NEVER blindly executes a stale `(from, to)` argument from when it was enqueued — it re-reads the current DB row, computes `desired_zone($media)`, and only moves if `$media->storage_zone !== $desired`. If they already match, the job is a clean no-op.

---

## 2. End-to-End Upload & Claim Flow

```mermaid
sequenceDiagram
    actor User
    participant Island as Preact Composer
    participant API as Snapsay REST v1
    participant Insp as FileInspector + ImageSanitizer
    participant Sto as StorageDriver (Local/Cloud)
    participant WP as WP Comment Submit (HTML or REST)
    participant Clm as ClaimService + TransactionManager
    participant Q as Action Scheduler

    Note over User,Island: Lazy-load on interaction (zero JS until user clicks/focuses)
    Island->>API: GET /snapsay/v1/composer/config?context_type=post&context_id=42
    API-->>Island: Limits, allowed kinds, upload_ticket, guest cookie (if guest)

    User->>Island: Picks photo / records audio or video
    Island->>Island: Client normalize (resize large photo, extract waveform peaks)
    Island->>API: POST /snapsay/v1/uploads/sessions (kind, source, declared_size, declared_mime)
    API-->>Island: session_uuid, session_token (header secret), strategy="chunked", chunk_size=1MB

    loop Each chunk (resumable on network drop)
        Island->>API: PUT /snapsay/v1/uploads/sessions/{uuid}/chunks (X-Snapsay-Session-Token, Upload-Offset, bytes)
        API-->>Island: received_bytes
    end

    Island->>API: POST /snapsay/v1/uploads/sessions/{uuid}/complete (X-Snapsay-Session-Token, alt_text, waveform_peaks)
    API->>API: Atomic CAS session open -> completing
    API->>Insp: Magic bytes + finfo + getID3 + GD/Imagick re-encode (strips EXIF)
    API->>API: Re-run UploadPolicyEvaluator(phase='complete') on server-measured metrics
    API->>Sto: put_file(key, Zone::Private, sanitized_tmp)
    API->>API: TX: INSERT snapsay_media(staged, private) + mark session completed + event
    API-->>Island: uuid, claim_token (HMAC), signed preview_url, metadata
    API-.->Q: Post-commit: GenerateVariantsJob + MEDIA_STAGED

    User->>WP: Submits comment/review form (+ hidden snapsay_tokens JSON)
    WP->>Clm: allow_empty_comment (if media-only enabled & tokens valid)
    WP->>Clm: preprocess_comment (validate tokens + ownership + per-comment count limits)
    WP->>Clm: pre_comment_approved (force 0 if policy requires moderation)
    WP->>Clm: comment_post($comment_id) -> TX: atomic CAS claim staged -> attached
    Clm-.->Q: Post-commit: MoveMediaZoneJob (if approved) + _snapsay_media_kinds + MEDIA_ATTACHED
```

---

## 3. Identity, Tokens & Full-Page Cache Compatibility

### 3.1 Why cached pages never break uploads (Logged-In vs Guest Auth)
Full-page caches (Cloudflare, LiteSpeed, WP Rocket, Nginx FastCGI) cache **logged-out** HTML for hours or days, while logged-in requests (`wordpress_logged_in_*` cookie) bypass full-page cache. However, WordPress's REST API (`rest_cookie_check_errors()`) **forcibly sets `wp_set_current_user( 0 )` if a logged-in request omits `X-WP-Nonce`**.
- **Logged-out (guest) HTML:** Contains **zero** nonces, zero guest cookies, and zero personal data — only static `data-snapsay-context-type="post" data-snapsay-context-id="42"`. Guest pages stay 100% cacheable.
- **Logged-in HTML:** Emits `data-snapsay-rest-nonce` (`wp_create_nonce( 'wp_rest' )`) ONLY when `is_user_logged_in()`. The composer sends `X-WP-Nonce` on `GET /snapsay/v1/composer/config` and updates it from WordPress's refreshed `X-WP-Nonce` response header.
- **Stale-nonce self-healing (tab open > 24h):** If any REST call returns `403 rest_cookie_invalid_nonce`, the composer fetches a fresh nonce once from WordPress Core's built-in `admin-ajax.php?action=rest-nonce` (`wp_ajax_rest_nonce`) and retries the request automatically.
- **Dynamic bootstrap:** `GET /snapsay/v1/composer/config` always sends `Cache-Control: no-store, no-cache, must-revalidate, private` and `X-LiteSpeed-Cache-Control: no-cache`, and is fetched only when the user interacts with the comment form.

### 3.2 Owner Binding (`owner_user_id` & `owner_guest_hash`)
- **Logged-in user:** Authenticated via WP cookie + `X-WP-Nonce` (`wp_rest`) or Application Password. Owner binding is `u:{user_id}`.
- **Guest (only when guest uploads enabled by policy):**
  - On first `composer/config` or `uploads/sessions` call without a cookie, server sets cookie `snapsay_gid` (`bin2hex(random_bytes(32))`, `HttpOnly`, `SameSite=Lax`, `Secure` when `is_ssl()`, path `COOKIEPATH`, TTL 7 days).
  - Server computes `owner_guest_hash = hash_hmac( 'sha256', $gid, wp_salt( 'auth' ) )` and binds ownership to `g:{owner_guest_hash}`. Raw `snapsay_gid` is NEVER stored in the DB or logs.

### 3.3 Signed Tokens (`TokenService`)
All tokens use `HMAC-SHA256` with domain-separated keys derived via `hash_hmac( 'sha256', 'snapsay:' . $purpose, wp_salt( 'auth' ) )`, verified with `hash_equals()`:

| Token | Purpose | Payload Bound | TTL | Stored in DB? |
|---|---|---|---|---|
| `upload_ticket` | Anti-CSRF / bot gate for uncached config → session creation | `context_type, context_id, owner_binding, exp` | 2 hours | No (stateless HMAC) |
| `session_token` | Authenticates chunk upload, status, complete, abort | 32 random bytes (hex) | 1 hour (sliding on chunk up to 2h) | Yes (`token_hash = sha256`) |
| `claim_token` | Proves ownership & context when attaching staged media to comment | `uuid, context_type, context_id, owner_binding, exp` | 2 hours (`STAGED_TTL`) | No (verified against `snapsay_media` row) |
| `stream_sig` | Authorizes private media streaming (`GET /media/{uuid}/stream`) | `uuid, variant, owner_binding_or_mod, exp` | 15 minutes | No (stateless HMAC) |

---

## 4. Comment Submission & Claim Semantics (`Attachable\Comment`)

1. **Form submission channels supported identically:**
   - Standard HTML POST to `wp-comments-post.php` (classic themes, block themes, WooCommerce classic & block reviews): reads `snapsay_tokens` hidden JSON input.
   - REST API `POST /wp/v2/comments` (headless / mobile / AJAX themes): reads registered `snapsay_tokens` schema field.
2. **Media-only comments (`allow_empty_comment` & `duplicate_comment_id` filters):**
   - If `allow_media_only` is enabled and the request supplies at least one valid, unexpired, owned `claim_token` matching the target post's `context_id`:
     - Return `true` on `allow_empty_comment` so users can post voice notes or photos without filler text.
     - Return `false` on `duplicate_comment_id` so WordPress does not reject a second media-only comment on the same post as a duplicate empty string (`comment_content === ''`).
   - For WooCommerce product reviews, rating validation remains strictly enforced by WooCommerce.
3. **Validation on `preprocess_comment`:**
   - Parses `snapsay_tokens` (max items capped by `MediaLimits::max_total_items`, default 6: up to 5 images + 1 recording).
   - Verifies every `claim_token` signature, expiry, `context_type`/`context_id` match, and `owner_binding` match (`owner_user_id` or `owner_guest_hash`).
   - Enforces per-comment counts (`max_images`, `max_audio`, `max_video`, `max_recordings` — default 1 audio OR 1 video recording per comment).
   - If invalid or expired: fails cleanly with `wp_die()` (classic) / `WP_Error` `422` (REST) BEFORE inserting an orphaned comment — never silently drops attachments!
4. **Forced moderation on `pre_comment_approved`:**
   - If `UploadPolicyEvaluator::evaluate(phase='claim')` returns `force_moderation === true` (e.g., guest with media, or setting "Always hold comments with video for moderation"), downgrades `'1'` → `'0'` (never upgrades `'spam'` or `'trash'` to `'0'`).
5. **Atomic Claim on `comment_post`:**
   - Inside `TransactionManager::run()`:
     - Executes CAS update: `UPDATE {prefix}snapsay_media SET status='attached', attachable_type='comment', attachable_id=%d, sort_order=%d, alt_text=%s, attached_at=%s, expires_at=NULL, updated_at=%s WHERE id=%d AND status='staged' AND expires_at > %s AND context_type=%s AND context_id=%d AND ...owner_check...`
     - If `claimed_count !== expected_count`, rolls back cleanly and logs a `claim_mismatch` event (prevents partial or hijacked claims if two tabs raced to claim the same staged UUID).
     - Inserts `attached` event in `snapsay_events`.
   - `post_commit()->defer(...)`:
     - Updates `_snapsay_media_kinds` comment meta bitmask.
     - Invalidates object cache for `("comment", $comment_id)`.
     - If `desired_zone($media) === Zone::Public`: on `LocalStorageDriver` (fast local `rename()`), promotes synchronously inside `post_commit()` so the redirect to `#comment-{id}` displays the public file immediately, falling back to `MoveMediaZoneJob` on error. On remote cloud drivers (Pro), enqueues `MoveMediaZoneJob` and `UrlResolver` serves a signed stream URL until the move finishes.
     - Fires `Hooks::MEDIA_ATTACHED`.

---

## 5. REST API v1 Specification (`/wp-json/snapsay/v1`)

All controllers extend `Snapsay\Api\BaseController` (`WP_REST_Controller` subclass), define full JSON Schema `args` + `get_item_schema()`, never read `$_GET`/`$_POST` directly, use `WP_REST_Server::*` method constants, and return structured `WP_Error` payloads.

### 5.1 Standard Error Envelope

Every error returns WordPress's standard `WP_Error` JSON shape with stable machine-readable codes under `snapsay_*`:

```json
{
  "code": "snapsay_file_too_large",
  "message": "Video exceeds the 100 MB limit for this site.",
  "data": {
    "status": 422,
    "field": "declared_size",
    "max_bytes": 104857600
  }
}
```

### 5.2 Endpoint Catalog

| Method | Route | Auth / Permission | Purpose |
|---|---|---|---|
| `GET` | `/composer/config` | Public (`__return_true`), policy-evaluated | Dynamic capabilities, limits, allowed MIME/kinds, fresh `upload_ticket`, guest cookie bootstrap |
| `POST` | `/uploads/sessions` | `upload_ticket` + policy + rate limit | Create chunked (or Pro presigned) upload session |
| `GET` | `/uploads/sessions/(?P<uuid>[a-f0-9-]{36})` | Owner + `X-Snapsay-Session-Token` header | Check resume offset (`received_bytes`), status, expiry |
| `PUT` | `/uploads/sessions/(?P<uuid>[a-f0-9-]{36})/chunks` | Owner + `X-Snapsay-Session-Token` header | Append raw binary chunk (`Upload-Offset` header); `POST` multipart alias supported for restrictive WAFs |
| `POST` | `/uploads/sessions/(?P<uuid>[a-f0-9-]{36})/parts` | Owner + `X-Snapsay-Session-Token` header | *(Pro presigned)* Return signed cloud URLs for requested part numbers |
| `POST` | `/uploads/sessions/(?P<uuid>[a-f0-9-]{36})/complete` | Owner + `X-Snapsay-Session-Token` header | Finalize, inspect, sanitize, stage file, return `claim_token` + preview URL |
| `DELETE` | `/uploads/sessions/(?P<uuid>[a-f0-9-]{36})` | Owner + `X-Snapsay-Session-Token` header | Abort open upload and delete temp file |
| `PATCH` | `/media/staged/(?P<uuid>[a-f0-9-]{36})` | `X-Snapsay-Claim-Token` header | Update `alt_text` before comment submission |
| `DELETE` | `/media/staged/(?P<uuid>[a-f0-9-]{36})` | `X-Snapsay-Claim-Token` header | Discard staged upload before comment submission |
| `GET` | `/media/(?P<uuid>[a-f0-9-]{36})/stream` | Valid `stream_sig` OR `snapsay_moderate` | Stream private-zone media with `Accept-Ranges: bytes` / `206 Partial Content` |
| `GET` | `/attachables/(?P<type>[a-z_]+)/(?P<id>\d+)/media` | Public (visible items only) / Moderator (all) | Fetch attached media DTOs for headless/AJAX clients |
| `GET` | `/admin/media` | `snapsay_moderate` | Paginated Moderation Inbox list (`per_page <= 100`) |
| `GET` | `/admin/media/(?P<uuid>[a-f0-9-]{36})` | `snapsay_moderate` | Single media detail + variants + recent audit events |
| `POST` | `/admin/media/(?P<uuid>[a-f0-9-]{36})/hide` | `snapsay_moderate` | Hide single media item (D20) → demote to private zone |
| `POST` | `/admin/media/(?P<uuid>[a-f0-9-]{36})/unhide` | `snapsay_moderate` | Unhide media item → promote if attachable visible |
| `DELETE` | `/admin/media/(?P<uuid>[a-f0-9-]{36})` | `snapsay_moderate` | Permanently purge media + variants from storage and DB |
| `POST` | `/admin/media/bulk` | `snapsay_moderate` | Bulk `hide` / `unhide` / `purge` (max 50 UUIDs per request) |
| `GET` | `/admin/stats` | `snapsay_moderate` | Dashboard metrics (totals by kind/status, storage bytes, pending count) |
| `GET` | `/admin/settings` | `snapsay_manage` | Read all settings (secrets masked if Pro driver registered) |
| `PATCH` | `/admin/settings` | `snapsay_manage` | Partial update validated against `SettingsRegistry` schema |
| `GET` | `/admin/health` | `snapsay_manage` | Diagnostics (private-zone leak probe, PHP/WP caps, GD/Imagick, Action Scheduler status, zone drift) |
| `POST` | `/admin/tools/(?P<action>[a-z-]+)` | `snapsay_manage` | Trigger maintenance (`sweep-orphans`, `reconcile-zones`, `rebuild-comment-meta`) |

---

### 5.3 Detailed Request & Response Schemas (Key Endpoints)

#### A. `GET /snapsay/v1/composer/config`
- **Query params:** `context_type` (`'post'`, required), `context_id` (positive int, required).
- **Headers:** `Cache-Control: no-store, private`.
- **Response `200 OK`:**
```json
{
  "enabled": true,
  "denied_reason": null,
  "upload_ticket": "eyJ2IjoxLC...",
  "allow_media_only": true,
  "requires_moderation": false,
  "consent_text": null,
  "strategy": "chunked",
  "chunk_size": 1048576,
  "limits": {
    "max_total_items": 6,
    "image": {
      "enabled": true,
      "max_count": 5,
      "max_bytes": 10485760,
      "accept": ["image/jpeg", "image/png", "image/webp", "image/gif"]
    },
    "audio": {
      "enabled": true,
      "allow_upload": true,
      "allow_record": true,
      "max_count": 1,
      "max_bytes": 26214400,
      "max_duration_ms": 180000,
      "accept": ["audio/webm", "audio/ogg", "audio/mp4", "audio/mpeg", "audio/wav"]
    },
    "video": {
      "enabled": true,
      "allow_upload": true,
      "allow_record": true,
      "max_count": 1,
      "max_bytes": 104857600,
      "max_duration_ms": 60000,
      "accept": ["video/webm", "video/mp4", "video/quicktime"]
    },
    "max_recordings_per_comment": 1
  }
}
```
If policy denies upload (e.g., WooCommerce "verified owners only" and user hasn't bought the product, or guests disabled), returns `200 OK` with `"enabled": false, "denied_reason": { "code": "snapsay_verified_owner_required", "message": "Only verified buyers can attach media to reviews." }` so the UI shows a calm, helpful state instead of throwing a console 403 error.

#### B. `POST /snapsay/v1/uploads/sessions`
- **Request body:**
```json
{
  "upload_ticket": "eyJ2IjoxLC...",
  "context_type": "post",
  "context_id": 42,
  "kind": "audio",
  "source": "recording",
  "declared_mime": "audio/webm;codecs=opus",
  "declared_size": 482310,
  "declared_duration_ms": 24500
}
```
- **Response `201 Created` (Chunked — Local Free):**
```json
{
  "session_uuid": "a1b2c3d4-5e6f-4789-9abc-def012345678",
  "session_token": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
  "strategy": "chunked",
  "chunk_size": 1048576,
  "received_bytes": 0,
  "expires_at": "2026-12-14T14:10:00Z"
}
```
- **Response `201 Created` (Presigned — Pro Cloud):**
```json
{
  "session_uuid": "a1b2c3d4-5e6f-4789-9abc-def012345678",
  "session_token": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
  "strategy": "presigned",
  "chunk_size": 5242880,
  "received_bytes": 0,
  "expires_at": "2026-12-14T14:10:00Z",
  "parts_endpoint": "/wp-json/snapsay/v1/uploads/sessions/a1b2c3d4-5e6f-4789-9abc-def012345678/parts"
}
```

> [!NOTE]
> **Why `session_uuid` is in the URL and `session_token` is in a header:** Keeping bearer secrets (`X-Snapsay-Session-Token`, `X-Snapsay-Claim-Token`) out of URL paths prevents secret leakage in Apache/Nginx access logs, CDN logs, and proxy telemetry.

#### C. `PUT /snapsay/v1/uploads/sessions/{uuid}/chunks`
- **Headers:**
  - `X-Snapsay-Session-Token: <64-hex-token>` (required; verified via `hash_equals` against `token_hash`)
  - `Content-Type: application/octet-stream`
  - `Upload-Offset: 0` (exact byte offset expected)
  - `Content-Length: 482310` (must be `> 0`, `<= session.chunk_size`, and `offset + length <= session.declared_size`)
  - Optional: `X-Chunk-Sha256: <hex>` (verified server-side if provided)
- **Fallback:** Also accepts `POST` to the same route with `multipart/form-data` (`chunk` file field + `offset` form field + `X-Snapsay-Session-Token` header) for hosts/WAFs that strip raw `PUT` bodies.
- **Response `200 OK`:**
```json
{
  "received_bytes": 482310,
  "declared_size": 482310,
  "remaining_bytes": 0,
  "expires_at": "2026-12-14T14:10:30Z"
}
```
- **Error `409 Conflict` (`snapsay_offset_mismatch`):** includes `data.expected_offset` so the client auto-resumes cleanly.

#### D. `POST /snapsay/v1/uploads/sessions/{uuid}/complete`
- **Headers:** `X-Snapsay-Session-Token: <64-hex-token>` (required).
- **Request body:**
```json
{
  "alt_text": "Front view after 2 weeks of use",
  "waveform_peaks": [12, 34, 65, 88, 52, 19],
  "parts": []
}
```
  - `alt_text`: optional, sanitized with `sanitize_text_field`, max 500 chars.
  - `waveform_peaks`: optional for `audio`, validated array of 16–128 integers clamped `0..100` (never trusted as raw HTML/strings).
  - `parts`: used only when `strategy === 'presigned'` (`[{ part_number: int, etag: string }]`).
- **Response `201 Created`:**
```json
{
  "uuid": "c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab",
  "kind": "audio",
  "source": "recording",
  "mime_type": "audio/webm",
  "size_bytes": 482310,
  "duration_ms": 24500,
  "width": null,
  "height": null,
  "alt_text": "",
  "waveform_peaks": [12, 34, 65, 88, 52, 19],
  "claim_token": "eyJ1dWlkIjoiYzRm...",
  "preview_url": "https://example.com/wp-json/snapsay/v1/media/c4f1d2e3-.../stream?variant=original&exp=1797254000&sig=...",
  "thumb_url": null,
  "expires_at": "2026-12-14T15:10:30Z"
}
```

#### E. `GET /snapsay/v1/media/{uuid}/stream`
- **Query params:** `variant` (`'original' | 'thumb_sm' | 'thumb_md' | 'poster'`, default `'original'`), `exp` (unix timestamp), `sig` (HMAC hex).
- **Important streaming behavior:** Hooks `rest_pre_serve_request` so WordPress does **not** JSON-encode the response:
  - Calls `if ( session_status() === PHP_SESSION_ACTIVE ) { session_write_close(); }` BEFORE streaming so buffering video never blocks the user's other tabs.
  - Clears all PHP output buffers (`while ( ob_get_level() > 0 ) { ob_end_clean(); }`) and disables `zlib.output_compression`.
  - Streams binary directly from `StorageDriverInterface::read_stream()` in `64 KB` chunks checking `connection_aborted()` on each loop iteration so aborted seeks exit cleanly without loading large videos into PHP memory.
- **Headers emitted:**
  - `Accept-Ranges: bytes`
  - `Content-Type: {server-detected mime}` (strictly from DB allowlist)
  - `Content-Length: {bytes}` (and `Content-Range: bytes {start}-{end}/{total}` with HTTP `206` when `Range` header present)
  - `Content-Disposition: inline; filename="{uuid}.{ext}"`
  - `X-Content-Type-Options: nosniff`
  - `Content-Security-Policy: default-src 'none'; sandbox`
  - `Cache-Control: private, max-age=300` (never `public`, never CDN-cached!)

#### F. `GET /snapsay/v1/admin/media` (Moderation Inbox)
- **Query params:**
  - `page` (default `1`), `per_page` (default `25`, max `100`)
  - `status`: `'all' | 'attached' | 'staged' | 'purging'` (default `'attached'`)
  - `attachable_status`: `'all' | 'hold' | 'approve' | 'spam' | 'trash'`
  - `kind`: `'all' | 'image' | 'audio' | 'video'`
  - `visibility`: `'all' | 'visible' | 'hidden'`
  - `context_id`: filter by post/product ID
  - `search`: matches UUID, alt_text, or attachable author name/email (via attachable resolver)
  - `orderby`: `'created_at' | 'size_bytes'` (default `'created_at'`), `order`: `'desc' | 'asc'`
- **Response headers:** `X-WP-Total`, `X-WP-TotalPages`.
- **Item schema:** returns `uuid`, `kind`, `source`, `mime_type`, `size_bytes`, `duration_ms`, `width`, `height`, `alt_text`, `status`, `is_hidden`, `hidden_reason`, `storage_driver`, `storage_zone`, `desired_zone`, `url` (public URL or signed private stream URL), `thumb_url`, `variants`, `attachable` (`{ type, id, status, excerpt, author_name, edit_url, view_url }`), `context` (`{ type, id, title, post_type, view_url }`), `created_at`.

#### G. WordPress Core `/wp/v2/comments` Extension (`CommentRestField`)
- **Read (`snapsay_media`):** array of visible public `MediaDTO` objects (for moderators with `?context=edit`, includes hidden/pending items with signed stream URLs). Batched via `CommentMediaPrimer` on `rest_comment_query` so listing 100 comments incurs **2 SQL queries**, never 101!
- **Write (`snapsay_tokens`):** optional array of `{ token: string, alt_text?: string, sort_order?: int }` accepted on `POST /wp/v2/comments`, routed through the exact same `ClaimService` validation and atomic claim transaction.

---

## 6. Server Upload Limit Negotiation & Chunk Sizing

Shared hosts frequently set `upload_max_filesize = 2M` and `post_max_size = 8M`. Snapsay prevents silent failures by computing:

```php
$upload_max = wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) );
$post_max   = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
// In PHP ini, 0 means unlimited — exclude <= 0 before taking min().
$caps       = array_filter( array( $upload_max, $post_max ), static fn( int $v ): bool => $v > 0 );
$php_cap    = array() !== $caps ? min( $caps ) : 8388608;
$safe_chunk = max( 262144, min( 1048576, (int) floor( $php_cap * 0.75 ) ) ); // 256 KB .. 1 MB
```

- Because chunks are uploaded one at a time at `<= 1 MB`, a `100 MB` video uploads cleanly even on a `2M` shared host!
- Server-side `max_bytes` settings are validated against disk headroom and warned in Site Health if `memory_limit` is low for image re-encoding (GD/Imagick).
