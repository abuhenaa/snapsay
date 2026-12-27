<?php
/**
 * Indexed database quota enforcer against snapsay_upload_sessions and snapsay_media.
 *
 * Replaces transient-based rate limiting to prevent wp_options bloat under bot floods.
 *
 * @package Snapsay\Upload
 */

declare(strict_types=1);

namespace Snapsay\Upload;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Exceptions\RateLimitException;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Media\MediaRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UploadQuotaChecker {

	public const DEFAULT_IP_SESSIONS_PER_HOUR    = 20;
	public const DEFAULT_IP_BYTES_PER_HOUR       = 157286400; // 150 MB.
	public const DEFAULT_GUEST_MAX_OPEN_SESSIONS = 3;
	public const DEFAULT_USER_MAX_OPEN_SESSIONS  = 10;
	public const DEFAULT_GUEST_MAX_STAGED_ITEMS  = 8;
	public const DEFAULT_USER_MAX_STAGED_ITEMS   = 20;

	/**
	 * Constructor.
	 *
	 * @param UploadSessionRepository  $sessions Upload sessions repository.
	 * @param MediaRepository          $media    Media repository.
	 * @param SettingsServiceInterface $settings Settings service.
	 */
	public function __construct(
		private readonly UploadSessionRepository $sessions,
		private readonly MediaRepository $media,
		private readonly SettingsServiceInterface $settings
	) {}

	/**
	 * Enforce all session, byte, concurrency, staged-item, and local-storage soft caps.
	 *
	 * @param OwnerIdentity $owner         Requesting owner identity.
	 * @param string        $ip_hash       Salted HMAC hash of client IP.
	 * @param int           $declared_size Declared file size in bytes.
	 * @return void
	 *
	 * @throws RateLimitException        When IP or owner upload quota is exceeded (HTTP 429).
	 * @throws DomainValidationException When site soft storage cap is exceeded (HTTP 507).
	 */
	public function assert_within_quotas( OwnerIdentity $owner, string $ip_hash, int $declared_size ): void {
		$since_hour = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$is_guest   = 0 === $owner->user_id;

		$max_ip_sessions = max( 1, (int) apply_filters( 'snapsay_quota_ip_sessions_per_hour', self::DEFAULT_IP_SESSIONS_PER_HOUR, $owner ) );
		$ip_stats        = $this->sessions->ip_usage_since( $ip_hash, $since_hour );
		if ( $ip_stats['count'] >= $max_ip_sessions ) {
			throw new RateLimitException( 3600, esc_html__( 'Too many upload attempts from your connection. Please try again later.', 'snapsay' ) );
		}

		$max_ip_bytes = max( 1048576, (int) apply_filters( 'snapsay_quota_ip_bytes_per_hour', self::DEFAULT_IP_BYTES_PER_HOUR, $owner ) );
		if ( ( $ip_stats['bytes'] + $declared_size ) > $max_ip_bytes ) {
			throw new RateLimitException( 3600, esc_html__( 'Hourly upload bandwidth limit reached. Please try again later.', 'snapsay' ) );
		}

		$max_open = max(
			1,
			(int) apply_filters(
				'snapsay_quota_max_open_sessions',
				$is_guest ? self::DEFAULT_GUEST_MAX_OPEN_SESSIONS : self::DEFAULT_USER_MAX_OPEN_SESSIONS,
				$owner
			)
		);
		if ( $this->sessions->count_open_for_owner( $owner ) >= $max_open ) {
			throw new RateLimitException( 60, esc_html__( 'You have too many uploads in progress. Please wait for current uploads to finish.', 'snapsay' ) );
		}

		$max_staged = max(
			1,
			(int) apply_filters(
				'snapsay_quota_max_staged_items',
				$is_guest ? self::DEFAULT_GUEST_MAX_STAGED_ITEMS : self::DEFAULT_USER_MAX_STAGED_ITEMS,
				$owner
			)
		);
		if ( $this->media->count_staged_for_owner( $owner ) >= $max_staged ) {
			throw new RateLimitException( 300, esc_html__( 'You have too many unsubmitted media items. Please submit or remove existing attachments first.', 'snapsay' ) );
		}

		$active_driver = (string) $this->settings->get( 'storage_driver', 'local' );
		$max_local_mb  = (int) $this->settings->get( 'max_local_storage_mb', 0 );
		if ( 'local' === $active_driver && $max_local_mb > 0 ) {
			$cap_bytes = $max_local_mb * 1048576;
			$used      = $this->media->total_storage_bytes( 'local' );
			if ( ( $used + $declared_size ) > $cap_bytes ) {
				throw new DomainValidationException(
					'snapsay_storage_low',
					esc_html__( 'Site media storage limit has been reached.', 'snapsay' ),
					507
				);
			}
		}
	}
}
