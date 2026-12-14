=== Snapsay - Photo, Video & Voice Comments and Reviews for WooCommerce ===
Contributors: codexa
Tags: comments, woocommerce reviews, voice comments, video comments, photo reviews
Requires at least: 6.7
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add photo, voice, and video attachments and in-browser recording to native WordPress comments and WooCommerce product reviews.

== Description ==

Snapsay extends native WordPress comments and WooCommerce product reviews with modern multimedia capture and playback:

* **Photos:** Multi-photo uploads with drag-and-drop, clipboard paste, client-side resizing, alt-text support, and accessible lightbox viewing.
* **Voice Notes:** In-browser microphone recording with live waveform feedback and audio file uploads.
* **Video Clips:** In-browser webcam recording (with mobile camera flip) and chunked resumable video uploads.
* **WooCommerce Reviews:** Built-in support for classic and blockified product reviews, verified-owner upload gating, and "with photos/videos/voice" review filtering.
* **Security & Privacy First:** Server-side magic-byte and stream verification, mandatory image re-encoding to strip EXIF/GPS metadata, two-zone Private/Public storage isolation, and WordPress Personal Data Exporter/Eraser integration.
* **Fast Frontend:** Server-rendered display markup and a lazy-loaded composer island that loads zero JavaScript until a visitor interacts with the comment form.

== Installation ==

1. Upload the `snapsay` folder to `/wp-content/plugins/`, or install through the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Visit **Snapsay -> Settings** to configure enabled post types, capture limits, and permissions.

== Development & Source Code ==

Unminified TypeScript, React, Preact, and CSS source files and build instructions are publicly available at:
https://github.com/abuhenaa/snapsay

To build assets locally:
`npm install && npm run build`

== Third-Party Libraries ==

* **Action Scheduler** (`woocommerce/action-scheduler`, GPL-3.0-or-later) — Reliable background job queue for asynchronous media zone moves, thumbnails, and purges.
* **PSR Container** (`psr/container`, MIT) — Scoped under `Snapsay\Vendor\`.
* **Preact** (`preact`, MIT) — Lightweight frontend composer island runtime.

== Changelog ==

= 1.0.0 =
* Initial release.
