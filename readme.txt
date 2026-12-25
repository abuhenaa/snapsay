=== Snapsay - Photo, Video & Voice Comments and Reviews for WooCommerce ===
Contributors: codexa
Tags: comments, woocommerce reviews, voice comments, video comments, photo reviews
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Let visitors attach photos, voice notes, and short videos to WordPress comments and WooCommerce product reviews, or record them in the browser.

== Description ==

Text comments only tell half the story. Snapsay adds photo, voice, and video attachments to standard WordPress comment forms and WooCommerce product review forms. Visitors can upload files from their phone or computer, or record audio and video directly inside the browser without leaving the page.

Everything stays attached to native WordPress comments. You do not have to replace your theme's comment layout or move reviews into a third-party service.

= What visitors can share =

* Photos: upload several images at once, drag and drop files, paste screenshots from the clipboard, add alt text, and view them in a keyboard-friendly lightbox.
* Voice notes: record from a microphone with a live level meter, or upload an existing audio clip. Replies play back inline with a clickable waveform and speed controls.
* Video clips: record from a webcam or phone camera (with front/back camera switching on mobile), or upload a video file.

= Built for WooCommerce product reviews =

Snapsay works with both classic WooCommerce review templates and the block-based Product Reviews block, and declares compatibility with High-Performance Order Storage (HPOS). Store owners can also restrict media uploads on products to logged-in verified buyers, and shoppers get filter links above reviews to browse reviews with photos, video, or voice notes.

= Keeps pages fast and uploads safe =

Your post and product pages do not load the composer script until a visitor clicks a media button or starts writing a comment. Displayed photos, audio players, and video elements render as regular server-side HTML.

On the server, every upload goes through strict file checks before it is saved:

* Files are uploaded in small chunks, so visitors can still send video clips even on shared hosting with a 2 MB PHP upload limit.
* Images are re-encoded with Imagick or GD to strip hidden EXIF and GPS location data.
* Audio and video files are checked against real file signatures and duration limits.
* Pending, unapproved, and hidden media stay in a private folder blocked from direct public access. When a comment is approved, its files move to the public folder automatically.

= Moderation, privacy, and tools =

Reviewing attachments does not require digging through individual posts. Snapsay adds a dedicated Moderation inbox under **Snapsay** in WordPress Admin where editors and shop managers can filter by pending review, media type, or hidden items. You can hide a single photo or clip without deleting the customer's written review, or permanently remove the files in one click.

The plugin also includes WordPress Personal Data Export and Erasure support, Site Health checks (including a test that verifies your server blocks direct access to private files), WP-CLI commands (`wp snapsay`), and WordPress 6.9+ Abilities API support.

== Installation ==

1. Upload the `snapsay` folder to `/wp-content/plugins/`, or install the plugin from **Plugins -> Add New** in WordPress.
2. Activate Snapsay from the **Plugins** screen.
3. Open **Snapsay -> Settings** to choose which post types allow media, set duration or photo count limits, and adjust guest or verified-buyer rules.

== Frequently Asked Questions ==

= Will this slow down my blog posts or product pages? =

No. The comment form only outputs a tiny static button bar. The interactive uploader and recorder scripts do not download until someone interacts with the comment form or opens a gallery.

= Does live voice and video recording work without HTTPS? =

Browsers require HTTPS to grant microphone and camera permissions. If your site runs on plain HTTP (for example, a local test install), file uploads still work and Snapsay falls back to file selection cleanly.

= What happens to files attached to unapproved or spam comments? =

Every new upload lands in a private directory first. Only approved comments on public, non-password-protected posts move their files to the public uploads folder. If you spam, trash, or hide a comment or item, its files move back to the private directory.

= My host has a small PHP upload limit (like 2 MB). Can visitors still upload videos? =

Yes. Snapsay reads your server's `upload_max_filesize` and `post_max_size` settings and splits uploads into small chunks automatically, so larger clips can still finish without hitting PHP request size errors.

= Does Snapsay work with Nginx servers? =

Yes, with one extra rule. Apache and LiteSpeed pick up the `.htaccess` rules automatically, while Nginx ignores `.htaccess`. Open **Snapsay -> Health & Tools** (or **Tools -> Site Health**) to run the built-in Private Zone check; if your server allows direct access to private files, Snapsay gives you the exact Nginx `location` block to add.

= Will deleting the plugin erase my comments or media files? =

Not by default. Your tables, settings, and uploaded files are preserved if you uninstall the plugin. If you want a complete cleanup, turn on **Delete all Snapsay tables, settings, and local media files on plugin uninstall** under **Snapsay -> Settings -> Storage & Privacy** before deleting the plugin.

== Screenshots ==

1. Moderation inbox with contact-sheet media grid, pending review counters, and bulk actions.
2. Media detail drawer showing preview, storage zone status, file metadata, and hide or purge controls.
3. Settings screen for post types, photo/audio/video limits, WooCommerce verified-buyer rules, and storage options.
4. Automated Site Health diagnostics and on-demand maintenance tools.

== Source Code ==

Unminified TypeScript, React, Preact, and CSS source files and build instructions are available at:
https://github.com/abuhenaa/snapsay

To compile the frontend and admin assets from source:
`npm install && npm run build`

== Third-Party Libraries ==

* **Action Scheduler** (`woocommerce/action-scheduler`, GPL-3.0-or-later) — Background job queue for thumbnails, zone moves, and cleanup.
* **PSR Container** (`psr/container`, MIT) — Standard container interface used by the plugin's service container.
* **Preact** (`preact`, MIT) — Lightweight runtime for the lazy-loaded frontend composer island.
* **Radix UI Primitives** (`@radix-ui/*`, MIT) — Accessible dialog, sheet, tabs, switch, checkbox, label, and separator primitives for the admin screen.
* **Lucide** (`lucide-react`, ISC) — Line icons used in the admin interface.
* **clsx** (`clsx`, MIT), **tailwind-merge** (`tailwind-merge`, MIT), and **class-variance-authority** (`class-variance-authority`, Apache-2.0) — Component class utilities for the admin interface.
* **Geist & Geist Mono** (`@fontsource-variable/geist`, `@fontsource-variable/geist-mono`, SIL Open Font License 1.1) — Self-hosted admin typography bundled locally inside the plugin.

== Changelog ==

= 1.0.0 =
* Initial release.
