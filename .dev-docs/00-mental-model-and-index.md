# Snapsay — Engineering Mental Model & Planning Index

> **Product:** Snapsay – Photo, Video & Voice Comments and Reviews for WooCommerce  
> **Slug / Text Domain:** `snapsay` · **Namespace:** `Snapsay\` · **Prefix:** `snapsay_` · **License:** `GPL-2.0-or-later`  
> **Platform Minimums:** PHP 8.1+ · WordPress 6.7+ · WooCommerce 9.0+ (optional; HPOS & Blocks compatible)

---

## 1. The One-Sentence Mental Model

> **Composers *capture*, the stager *holds*, attachables *decide*, storage *keeps*, and everything else just *listens*.**

| Concern | Single Owner | The Only Question It Answers |
|---|---|---|
| **Capture & Upload** | `UploadService` + Preact Composer (`snapsay_upload_sessions`) | *"Did this user upload a real, safe, within-limit file?"* |
| **Media Ledger** | `MediaRepository` (`snapsay_media`, `snapsay_media_variants`) | *"What files exist, where are they stored, and what variants are ready?"* |
| **Permissions & Quotas** | `UploadPolicyEvaluator` + Policy Providers | *"May this user/guest attach this media kind in this context?"* |
| **Attachment & Visibility** | `AttachableInterface` (`CommentAttachable`, future LMS/forums) + `is_hidden` | *"Is the parent comment/review visible right now?"* |
| **Physical Storage & Zones** | `StorageDriverInterface` (`LocalStorageDriver` Free; R2/S3/Bunny Pro) | *"Put, move between Private/Public zones, stream, or delete this key."* |
| **Background Reliability** | `JobQueueInterface` (Action Scheduler) + `OrphanSweepJob` / `ZoneReconcileJob` | *"Retry async moves, variants, purges, and repair any drift."* |
| **External Addons & Pro** | Frozen v1 `Hooks` + REST v1 + JS Registries + WP Abilities API | *"React to staged/attached/hidden/purged media or plug in new drivers/processors."* |

---

## 2. Planning Document Suite (`.dev-docs/`)

Read in order before writing any implementation code:

| Doc | File | What It Locks Down |
|---|---|---|
| **00** | [00-mental-model-and-index.md](./00-mental-model-and-index.md) | Permanent mental model, decision summary (D1–D20), golden rules, doc map |
| **01** | [01-architecture-blueprint.md](./01-architecture-blueprint.md) | 5-layer architecture, directory tree, 4-table `dbDelta()` DDL, PHP 8.1 contracts & exceptions, frozen hooks, Abilities API, boot order |
| **02** | [02-upload-lifecycle-and-rest-contracts.md](./02-upload-lifecycle-and-rest-contracts.md) | Session & media state machines, HMAC tokens & guest identity, atomic comment claiming, `/snapsay/v1` REST schemas, HTTP Range streaming |
| **03** | [03-security-and-edge-cases.md](./03-security-and-edge-cases.md) | Hard allowlist, magic-byte + `getID3` + GD/Imagick re-encode pipeline, Private Zone Nginx probe, DoS/rate limits, Safari/iOS matrix, 18 production edge cases |
| **04** | [04-ux-flows-composer-and-moderation.md](./04-ux-flows-composer-and-moderation.md) | Zero-CLS Preact composer flows (photo/audio/video), public players, WooCommerce review filter, React Admin Moderation Inbox, Settings, Health, WCAG 2.1 AA |
| **05** | [05-v1-milestones-and-verification.md](./05-v1-milestones-and-verification.md) | CI matrix (PHPStan L8, WPCS 3, PHPUnit, Vitest, Playwright, Plugin Check), 7 ordered milestones with Done Gates, Pro v1 zero-rewrite extensibility proof |
| **M1** | [m1-audit-and-improvements.md](./m1-audit-and-improvements.md) | Post-M1 audit: real bugs found in M1 code + lean simplifications ready for a follow-up fix pass before M2 |

---

## 3. Complete Decision Ledger (D1–D20)

| ID | Topic | Locked Decision | Status |
|---|---|---|---|
| **D1** | Attachment target | Extend native WP comments + WooCommerce reviews behind `AttachableInterface` | Approved |
| **D2** | Metadata & storage | Own media tables as source of truth + `StorageDriverInterface` (Local Free; Cloud Pro) | Approved |
| **D3** | Trust model | Policy engine: logged-in ON; guests OFF by default (opt-in, forced moderation, rate-limited); Woo verified-owner toggle | Approved |
| **D4** | Upload lifecycle | Two-phase: stage in Private zone → HMAC `claim_token` → atomic CAS claim on comment submit → cron sweeps orphans | Approved |
| **D5** | Media processing | Client normalize + chunked upload; server magic-byte/getID3 + GD/Imagick image re-encode; no FFmpeg in Free; `MediaProcessorInterface` for Pro | Approved |
| **D6** | Frontend stack | Admin: React (`wp-element`) + TS + Vite + Tailwind. Frontend: PHP server-rendered display + lazy-loaded Preact + TS composer island | Approved |
| **D7** | Platform minimums | PHP 8.1+, WordPress 6.7+, WooCommerce 9.0+ (HPOS + Cart/Checkout Blocks compatible) | Approved |
| **D8** | Kernel reuse | Copy MemberFlow's kernel into `Snapsay\` namespace now; extract shared package later; Strauss only when a non-PSR third-party runtime SDK is added (never prefix `action-scheduler` or PSR-11 interfaces) | Approved |
| **D9** | Data model | 4 tables (`snapsay_media`, `snapsay_media_variants`, `snapsay_upload_sessions`, `snapsay_events`); visibility derived from attachable | Approved |
| **D10** | Delivery & protection | Two zones: approved in Public (UUID paths, CDN-friendly); staged/pending/hidden in Private (signed HTTP Range stream) | Approved |
| **D11** | WooCommerce split | Free: media upload+record in reviews, verified-owner gate, classic+block reviews, "with media" filter. Pro: review-request emails+coupons, gallery, rich snippets | Approved |
| **D12** | Pro v1 launch set | Cloud offload + direct-to-cloud uploads, AI transcription/captions, AI auto-moderation, WooCommerce growth pack | Approved |
| **D13** | Free capture limits | Images (5, 10 MB, alt text), Audio (3 min), Video (60s / 100 MB), 1 recording per comment; all admin-configurable & server-capped | Approved |
| **D14** | Extension contract | Frozen `Hooks`, REST v1, JS admin + composer registries, WP Abilities API; SemVer + 2-minor deprecation window | Approved |
| **D15** | Privacy & GDPR | Always strip EXIF/GPS; WP Personal Data Exporter + Eraser (users + guests); cascade on trash/delete; opt-in delete on uninstall | Approved |
| **D16** | Quality & CI | PHPUnit (Brain Monkey + `wp-env`), PHPStan L8, WPCS 3, Vitest, Playwright (fake mic/cam), Plugin Check, GH Actions matrix | Approved |
| **D17–18** | Brand & identifiers | **Snapsay** (`snapsay`, `Snapsay\`, `snapsay_`, `window.snapsay`, `wp-content/plugins/snapsay`) — Guideline 17 compliant | Approved |
| **D19** | Async job queue | Bundle Action Scheduler (`woocommerce/action-scheduler`, GPL-3.0-or-later) behind `JobQueueInterface` with WP-Cron fallback | Approved |
| **D20** | Per-media hide flag | Add `is_hidden` on `snapsay_media` (`visible = attachable visible AND !is_hidden`) so moderators & Pro AI can hide 1 photo without unapproving the whole review | Approved |

---

## 4. Six Golden Rules (Non-Negotiable Code-Review Gates)

1. **Storage is an adapter, not the core.** Zero `wp_upload_dir()`, `rename()`, `unlink()`, or cloud SDK calls outside `includes/Storage/*/`.
2. **Attachables decide visibility; `is_hidden` can only restrict it.** No stored `visibility` column; `desired_zone()` is always recomputed at job execution time.
3. **Mutations are atomic; side effects are post-commit.** DB writes run inside `TransactionManager::run()`; file moves, purges, cache clears, queue enqueues, and `do_action()` run strictly on `PostCommitQueue`.
4. **Never trust uploaded files or client metadata.** Always verify magic bytes + `finfo` + `getID3`, re-encode images to destroy EXIF/polyglots, use UUID storage keys, and re-evaluate policies on server-measured metrics.
5. **Zero N+1 queries and zero unprompted frontend JS.** Batch-load comment media via `CommentMediaPrimer`; lazy-load the Preact composer only on user interaction; `Cache-Control: no-store` on dynamic config so full-page caching never breaks.
6. **Free solves the core job completely (WP.org Guideline 5).** Zero license checks, zero remote code, zero default telemetry, zero `is_pro()` branches in core.
