<?php
/**
 * Central registry for all Snapsay public actions and filters (Frozen v1.0.0 API).
 *
 * All mutation announcement actions run strictly after DB COMMIT via PostCommitQueue.
 *
 * @package Snapsay\Core
 */

declare(strict_types=1);

namespace Snapsay\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Hooks {

	// Bootstrap & Registration.
	public const SERVICE_PROVIDERS         = 'snapsay_service_providers';
	public const REGISTER_MIGRATIONS       = 'snapsay_register_migrations';
	public const REGISTER_STORAGE_DRIVERS  = 'snapsay_register_storage_drivers';
	public const REGISTER_MEDIA_PROCESSORS = 'snapsay_register_media_processors';
	public const REGISTER_ATTACHABLES      = 'snapsay_register_attachables';
	public const REGISTER_UPLOAD_POLICIES  = 'snapsay_register_upload_policies';
	public const REST_API_INIT             = 'snapsay_rest_api_init';
	public const PLUGIN_ACTIVATE           = 'snapsay_activate';
	public const PLUGIN_DEACTIVATE         = 'snapsay_deactivate';

	// Admin & Frontend Extension Enqueues.
	public const ADMIN_ENQUEUE_SCRIPTS    = 'snapsay_admin_enqueue_scripts';
	public const ADMIN_LOCALIZED_DATA     = 'snapsay_admin_localized_data';
	public const COMPOSER_ENQUEUE_SCRIPTS = 'snapsay_composer_enqueue_scripts';

	// Lifecycle Announcements (Post-Commit).
	public const MEDIA_STAGED             = 'snapsay_media_staged';
	public const MEDIA_REJECTED           = 'snapsay_media_rejected';
	public const MEDIA_ATTACHED           = 'snapsay_media_attached';
	public const MEDIA_VISIBILITY_CHANGED = 'snapsay_media_visibility_changed';
	public const MEDIA_HIDDEN             = 'snapsay_media_hidden';
	public const MEDIA_UNHIDDEN           = 'snapsay_media_unhidden';
	public const MEDIA_ZONE_MOVED         = 'snapsay_media_zone_moved';
	public const MEDIA_PURGED             = 'snapsay_media_purged';
	public const VARIANT_READY            = 'snapsay_variant_ready';
	public const VARIANT_FAILED           = 'snapsay_variant_failed';

	// Customization Filters.
	public const ALLOWED_MIME_TYPES          = 'snapsay_allowed_mime_types';
	public const ALLOWED_STREAM_VARIANTS     = 'snapsay_allowed_stream_variants';
	public const ALLOWED_CONTEXT_TYPES       = 'snapsay_allowed_context_types';
	public const MEDIA_LIMITS                = 'snapsay_media_limits';
	public const COMPOSER_CONFIG             = 'snapsay_composer_config';
	public const PRESIGNED_UPLOAD_KINDS      = 'snapsay_presigned_upload_kinds';
	public const PRESIGNED_INSPECT_AND_STORE = 'snapsay_presigned_inspect_and_store';
	public const PRESENT_MEDIA_ITEM          = 'snapsay_present_media_item';
	public const AFTER_MEDIA_ITEM            = 'snapsay_after_media_item';
	public const RENDER_MEDIA_HTML           = 'snapsay_render_media_html';
	public const MEDIA_URL                   = 'snapsay_media_url';
	public const STAGED_TTL                  = 'snapsay_staged_ttl';
	public const CAN_MODERATE                = 'snapsay_user_can_moderate';
}
