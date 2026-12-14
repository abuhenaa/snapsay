# Snapsay: Composer, Public Display & Admin Moderation UX Flows

> **Status:** Draft for review (v1.0) · **Owner:** Abu Hena · **Companion:** [01-architecture-blueprint.md](./01-architecture-blueprint.md) · [02-upload-lifecycle-and-rest-contracts.md](./02-upload-lifecycle-and-rest-contracts.md)
>
> **Design Principles:** Zero layout shift on public pages · Native-feeling in every theme · Mobile-first touch targets (≥ 44px) · Keyboard & screen-reader accessible (WCAG 2.1 AA) · Admin matches MemberFlow's clean React + Tailwind + shadcn architecture.

---

## 1. Public Comment / Review Composer (Preact + TypeScript Island)

### 1.1 Zero-Cost Bootstrap (Lazy Mount)
Before any visitor interacts with the comment/review form, WordPress renders ONLY a lightweight, static server-rendered toolbar shell (`<div class="snapsay-composer-shell" data-snapsay-context-type="post" data-snapsay-context-id="42">`) containing simple semantic buttons (`Photo`, `Voice`, `Video`) and `<input type="hidden" name="snapsay_tokens" value="[]">`.
- **Zero JS executed on page load.**
- On first interaction (`pointerdown`, `focus` inside the comment form, or drag-enter over the form), a tiny `< 1.5 KB` loader dynamically imports the Preact composer chunk (`build/composer/composer.js`) AND calls `GET /snapsay/v1/composer/config` in parallel.
- If `config.enabled === false`:
  - When `denied_reason.code === 'snapsay_verified_owner_required'`, replaces toolbar with a subtle, non-alarming inline hint ("Verified buyers can attach photos, voice, or video to reviews").
  - When disabled by policy/guest rule, hides the toolbar cleanly (zero broken buttons).

### 1.2 Composer Client State Machine

```mermaid
stateDiagram-v2
    [*] --> idle: Config loaded
    idle --> picking_file: Click Photo / Upload / Drop / Paste
    idle --> requesting_permission: Click Record Voice or Video
    requesting_permission --> recording: getUserMedia granted
    requesting_permission --> permission_denied: NotAllowedError / NotFoundError
    permission_denied --> picking_file: Fallback to native file upload
    permission_denied --> idle: Dismiss
    recording --> previewing: Stop OR max duration reached
    recording --> idle: Cancel (tracks stopped immediately)
    previewing --> uploading: Confirm "Use recording"
    previewing --> recording: "Re-record"
    picking_file --> uploading: Client validation + image resize passed
    uploading --> attached_tray: Complete -> claim_token stored
    uploading --> upload_error: Network drop / 422 / 429
    upload_error --> uploading: Click "Retry" (resumes from received_bytes!)
    upload_error --> idle: Click "Remove"
    attached_tray --> idle: All items removed OR form submitted
```

**Critical Submit & Back-Navigation Guards:**
- While ANY item is in `recording`, `previewing`, or `uploading`, the native comment form's Submit button is guarded (prevents submitting half-uploaded media): clicking Submit while uploading displays inline feedback ("Finishing upload… 74%") and automatically submits as soon as `complete` finishes (or cancels cleanly if the user aborts).
- **Classic POST failure draft recovery:** Staged tray metadata (`uuid`, `kind`, `claim_token`, `preview_url`, `alt_text`, `expires_at` — never raw blobs) is mirrored to `sessionStorage` under `snapsay_draft:{context_type}:{context_id}` and cleared on successful submit. If a classic `wp-comments-post.php` validation error (e.g., forgot star rating or CAPTCHA) sends the user Back, their already-staged photo/video restores automatically instead of being lost!
- **Hardware cleanup invariant:** Leaving `recording` or unmounting (`pagehide` / Cancel) MUST immediately call `track.stop()` on every `MediaStreamTrack` so the browser's red mic/camera indicator turns off immediately.
- **Nested replies (`comment-reply.js`):** The composer mount lives inside `<form>` (injected via `comment_form_submit_field`) so clicking "Reply" on an existing comment moves the composer smoothly with `#respond`.

### 1.3 Capture UX Flows (Desktop & Mobile)

#### A. Photos (Upload, Drag-and-Drop, Clipboard Paste)
- Multi-select up to remaining `max_count` (default 5).
- Supports drag-and-drop onto the comment form AND `Ctrl+V` / `Cmd+V` image paste directly inside the comment textarea.
- **Client-side pre-processing (before creating upload session):**
  - Rejects obvious size/type violations instantly before wasting bandwidth.
  - Resizes oversized photos (`> 2048px` max edge) via `<canvas>` / `OffscreenCanvas` (keeping aspect ratio, JPEG/WebP quality `0.85`), turning a 12 MB iPhone photo into a crisp ~400 KB upload! (Skipped for animated GIFs so animation is preserved.)
- **Attached Tray Card:** Square thumbnail preview, upload progress ring, optional inline **"Add alt text"** button (expands small input → `PATCH /media/staged/{uuid}`), reorder handles (or left/right buttons for keyboard), and **Remove** (`×`) button (`DELETE /media/staged/{uuid}`).

#### B. Voice Note (In-Browser Recording + File Upload)
- Clicking **Voice** opens a compact inline recorder bar (never a full-screen modal takeover) with two subtle options: primary **Record** mic button + secondary **"or upload audio"** link.
- **During Recording:**
  - Live animated waveform bars driven by `AnalyserNode` (real microphone input level feedback so users know their mic works).
  - Elapsed timer + countdown (`0:14 / 3:00`), gentle visual pulse in final 10 seconds, auto-stop cleanly at `max_duration_ms`.
  - Controls: **Pause/Resume** (when supported by `MediaRecorder`), **Stop**, **Cancel**.
- **Preview Step:**
  - Plays back via local `Blob` URL with computed 64-bar waveform peaks (stored and sent in `POST /complete` as `waveform_peaks`!).
  - Buttons: **Attach Voice Note** (starts upload), **Re-record**, **Discard**.
- **Single-recording rule (D13):** Once 1 audio or video recording is attached, the Voice & Video buttons show a calm tooltip ("1 voice or video clip per comment — remove current clip to replace") instead of failing late on submit.

#### C. Video Clip (Webcam Recording + File Upload)
- Clicking **Video** opens an inline framed camera sheet (16:9 / 4:3 responsive, max height `360px` on mobile) + secondary **"or upload video"** link.
- **Live Camera Preview:**
  - `<video playsinline webkit-playsinline muted autoplay>` (mirrored horizontally on front-facing camera only!).
  - **Camera Flip button** on mobile devices with > 1 video input (`facingMode: 'user' | 'environment'` — essential for WooCommerce customers showing a product in their hands!).
  - Live timer (`0:12 / 1:00`) + subtle bitrate cap (`videoBitsPerSecond: 2_500_000`, `720p` ideal constraint) so a 60-second video stays ~15–20 MB instead of 150 MB.
- **Preview Step:** Replay clip with audio unmuted, **Attach Video**, **Re-record**, **Discard**.

#### D. Permission Denied, In-App WebView & Network Error UX
- **Permission Denied (`NotAllowedError`):** Never show raw browser exception text. Show calm, actionable copy:
  *"Microphone/camera access was blocked. Allow permission in your browser's address bar, or upload a file from your device instead."* + direct **"Upload from device"** button (`<input type="file">`).
- **No Mic/Camera Found (`NotFoundError`):** Automatically switch to file upload mode with brief notice.
- **Network Drop Mid-Upload:** Automatic 3x exponential backoff retry querying `GET /uploads/sessions/{uuid}` (with `X-Snapsay-Session-Token`) to resume from exact `received_bytes`. If still offline, show **"Connection lost — Retry upload"** button on the tray item without losing the local `Blob`!
- **Optional Consent Checkbox (D15):** When configured by site admin, renders inside the composer above Submit and blocks submission until checked.

### 1.4 Theming & Customization (Zero CSS Conflicts)
All frontend styles are scoped under `.snapsay-*` and driven by CSS custom properties inheriting from the active WordPress theme (`theme.json` / classic theme defaults):

```css
.snapsay-root {
  --snapsay-accent: currentColor;
  --snapsay-surface: transparent;
  --snapsay-surface-subtle: rgba(127, 127, 127, 0.08);
  --snapsay-border: rgba(127, 127, 127, 0.25);
  --snapsay-danger: #dc2626;
  --snapsay-radius: 8px;
  --snapsay-font: inherit;
}
```

Theme authors can override templates by copying any file from `plugins/snapsay/templates/` into `yourtheme/snapsay/`.

---

## 2. Public Media Display & WooCommerce Review UX

### 2.1 Rendered Media Layout (Server-Rendered PHP — Zero CLS)
Attached media renders cleanly right below the comment/review text inside `<div class="snapsay-gallery" data-snapsay-gallery>`:
- **Images:** Responsive grid (1 image = clean bounded card `max-width: 360px`; 2–5 images = neat square thumbnail strip `thumb_sm`/`thumb_md` with explicit `width`/`height`, `loading="lazy"`, `decoding="async"`, proper `alt`). Clicking any photo lazy-loads a tiny accessible **Lightbox** (keyboard `Esc` / `←` / `→`, swipe on mobile, focus trap, high-res original).
- **Audio (WhatsApp/Loom-style Voice Pill):** Compact rounded player card showing Play/Pause button, pre-rendered interactive SVG waveform (from `variants.meta` — zero audio downloaded on load!), duration label (`0:24`), and playback speed toggle (`1x → 1.5x → 2x`). Clicking Play loads audio on demand (`preload="none"`).
- **Video:** Clean 16:9 card with play badge and duration pill (`0:42`), `preload="none"`, `playsinline`, native controls on play (or error fallback card with download link if codec unsupported).
- **Pending Comment Preview (Author & Moderators):** When WordPress displays "Your comment is awaiting moderation" to the author right after posting (via WP's unapproved comment hash cookie) or to a logged-in moderator, Snapsay renders the attached media via signed `UrlResolver` private stream URLs with a subtle *"Pending moderation"* badge!

### 2.2 WooCommerce Product Review Enhancements (Free v1.0)
- **Media Filter Pills above Reviews:** Compact filter strip rendered when a product has ≥ 1 review with media:
  `All reviews (42)` · `With photos (14)` · `With video (3)` · `With voice (5)`
  Powered by the denormalized `_snapsay_media_kinds` comment meta bitmask (fast `WP_Comment_Query`, zero custom table joins!).
- **Verified Owner Indicator:** Respects WooCommerce's native "verified owner" badge and enforces `VerifiedOwnerPolicy` when the admin enables "Only verified owners can attach media to product reviews" (requires customer login so purchase status can be checked before upload without exposing an email-enumeration oracle).
- **Classic & Block Reviews:** Works identically in classic WooCommerce product tabs AND WooCommerce 9+ Blockified Product Reviews (`woocommerce/product-reviews`).

---

## 3. Admin Experience (React + TypeScript + Tailwind + shadcn)

Matches MemberFlow's exact React architecture (`window.snapsayAdmin` with `registerRoute` & `registerSettingsTab`, externalized `wp-element`, `@wordpress/api-fetch`, `@wordpress/i18n`, TanStack Table, Sonner toasts). Single top-level menu **Snapsay** (icon: clean SVG waveform/camera mark, capability `snapsay_moderate`) with 4 lean routes:

### 3.1 Route 1: Moderation Inbox (`/media` — Default Landing Screen)
Designed for fast visual triage (admins hate clicking into 30 separate WP comment edit pages to check photos/audio/videos!):
- **Top Metric Strip:** Total Media · Pending Review · Hidden Items · Local Storage Used.
- **Filter Bar:**
  - Status tabs: **Needs Review** (attached to pending comments) · **All Attached** · **Hidden** · **Staged (Temporary)**
  - Kind pills: `All` · `Photos` · `Audio` · `Video`
  - Search input (UUID, alt text, author, post/product) + Context filter (All / Posts & Pages / WooCommerce Reviews).
- **Dual View Toggle:** **Grid View** (visual cards with photo thumb / waveform / video badge + author + post title + status pill) and **Table View** (TanStack Table with sort by Date / Size).
- **Slide-Over Detail Drawer (on click):**
  - Full media player/viewer (streams from `Zone::Private` securely for moderators via `GET /media/{uuid}/stream`!).
  - Quick actions:
    - **Hide Media** / **Unhide Media** (D20 — keeps comment text approved while pulling that specific media item to `Zone::Private`!)
    - **Purge Permanently** (confirmation dialog — removes file + variants + DB row)
    - **Comment Context Card:** Shows comment excerpt, author, star rating (if Woo review), comment status badge, and direct link to edit/approve the comment in WP Admin.
  - Technical metadata accordion: UUID, detected MIME, dimensions/duration, SHA-256 checksum, storage driver, actual vs desired zone, variant statuses, and recent audit events from `snapsay_events`.
- **Bulk Action Bar:** Select up to 50 items → **Hide**, **Unhide**, or **Purge Permanently** (with confirmation modal).

### 3.2 Route 2: Settings (`/settings` — Capability `snapsay_manage`)
Clean tabbed layout (extensible via `window.snapsayAdmin.registerSettingsTab` for Pro Cloud Storage / AI Transcription / AI Moderation / Woo Growth tabs):
1. **General & Placement:** Enable per post type (Posts, Pages, Products / WooCommerce Reviews, CPTs); allow media-only comments toggle; optional privacy consent checkbox text.
2. **Capture & Limits:** Per-kind toggles (Images upload; Audio upload + live record; Video upload + live record); max counts; max file size (shows live PHP/server cap alongside); max audio/video duration; max recordings per comment.
3. **Permissions & Trust:** Logged-in user roles allowed; Guest uploads (OFF by default — shows clear security note + forced moderation notice + rate-limit fields when toggled ON); WooCommerce "Verified owners only" toggle; always hold comments with video/audio for moderation toggle.
4. **Storage & Privacy:** Active storage driver selector (shows **Local Storage** in Free; Pro drivers register here cleanly without upsell locks!); local disk soft cap warning; staged orphan TTL (default 2 hours); audit log retention (default 180 days); **"Delete all data on uninstall"** opt-in toggle (OFF by default).

### 3.3 Route 3: System Health & Tools (`/health` — Capability `snapsay_manage`)
- **Automated Checks Panel (mirrors WP Site Health):**
  - Private Zone HTTP Exposure Test (PASS / CRITICAL with copy-paste Nginx rule & `SNAPSAY_PRIVATE_DIR` guide)
  - HTTPS / Secure Context check (required for live mic/camera recording)
  - Image Sanitizer check (Imagick / GD availability & memory limit)
  - Server Upload / Chunk Negotiation summary
  - Action Scheduler queue status (pending/failed count) + Zone Drift count
- **One-Click Maintenance Tools:**
  - **Sweep Expired Orphans Now** (`POST /admin/tools/sweep-orphans`)
  - **Reconcile Storage Zones Now** (`POST /admin/tools/reconcile-zones`)
  - **Rebuild Comment Media Meta Index** (`POST /admin/tools/rebuild-comment-meta`)

### 3.4 Native WP Comments List Enhancement
In standard **WP Admin → Comments** (and WooCommerce → Reviews), add a compact **Media** column showing tiny count/thumbnail badges (e.g., `2 📷 · 1 🎙️`) clicking straight into the Snapsay Moderation Drawer for that comment, so moderators working in WP's native workflow never miss attached media.

---

## 4. Accessibility Checklist (WCAG 2.1 AA)

- Every icon-only button has `aria-label` and visible focus ring (`:focus-visible`).
- Recording state changes announce via an `aria-live="polite"` status region ("Recording started", "10 seconds remaining", "Recording stopped", "Upload complete").
- Lightbox implements modal dialog semantics (`role="dialog"`, `aria-modal="true"`, Escape to close, restores focus to trigger thumbnail).
- Custom audio waveform slider exposes `role="slider"`, `aria-valuemin="0"`, `aria-valuemax="{duration}"`, `aria-valuenow`, keyboard arrow seeking (`±5s`), and Space/Enter play/pause.
- Image `alt_text` input is encouraged in the composer and defaults safely to descriptive fallback (`alt=""` decorative or `"Comment photo by {author}"` when omitted).
