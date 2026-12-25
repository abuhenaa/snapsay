<?php
/**
 * Site Health & Admin Diagnostics: active Private Zone HTTP leak probe, HTTPS, GD/Imagick, upload caps, queue.
 *
 * @package Snapsay\Health
 */

declare(strict_types=1);

namespace Snapsay\Health;

use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\Zone;
use Snapsay\Upload\UploadService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteHealthChecks {

	/**
	 * Constructor.
	 *
	 * @param PrivateZoneGuard $guard   Private zone directory helper.
	 * @param UploadService    $uploads Chunk-size negotiation helper.
	 */
	public function __construct(
		private readonly PrivateZoneGuard $guard,
		private readonly UploadService $uploads
	) {}

	/**
	 * Hook checks into WordPress Tools -> Site Health.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'register_wp_site_health_tests' ) );
	}

	/**
	 * Add Snapsay tests to WP Site Health.
	 *
	 * @param mixed $tests Registered WP site health tests.
	 * @return mixed
	 */
	public function register_wp_site_health_tests( mixed $tests ): mixed {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		$tests['direct']['snapsay_private_zone'] = array(
			'label' => __( 'Snapsay Private Media Zone Protection', 'snapsay' ),
			'test'  => array( $this, 'wp_test_private_zone' ),
		);
		$tests['direct']['snapsay_image_engine'] = array(
			'label' => __( 'Snapsay Image Sanitizer Engine', 'snapsay' ),
			'test'  => array( $this, 'wp_test_image_engine' ),
		);

		return $tests;
	}

	/**
	 * Run all Snapsay diagnostics for GET /snapsay/v1/admin/health.
	 *
	 * @return array<int, array{id: string, label: string, status: string, description: string, remediation: string}>
	 */
	public function run_all(): array {
		return array(
			$this->check_private_zone(),
			$this->check_https(),
			$this->check_image_engine(),
			$this->check_upload_caps(),
			$this->check_queue(),
		);
	}

	/**
	 * Active loopback probe verifying the Private Zone rejects direct HTTP requests (catches Nginx configs).
	 *
	 * @return array{id: string, label: string, status: string, description: string, remediation: string}
	 */
	public function check_private_zone(): array {
		$label = __( 'Private Zone HTTP Protection', 'snapsay' );

		if ( defined( 'SNAPSAY_PRIVATE_DIR' ) && is_string( SNAPSAY_PRIVATE_DIR ) && '' !== SNAPSAY_PRIVATE_DIR ) {
			return array(
				'id'          => 'private_zone',
				'label'       => $label,
				'status'      => 'good',
				'description' => __( 'Private media is stored in custom SNAPSAY_PRIVATE_DIR outside the default uploads path.', 'snapsay' ),
				'remediation' => '',
			);
		}

		$dir        = $this->guard->ensure_zone_hardened( Zone::Private );
		$suffix     = $this->guard->private_suffix();
		$probe_name = 'probe-' . bin2hex( random_bytes( 4 ) ) . '.txt';
		$probe_path = $dir . '/' . $probe_name;
		$uploads    = wp_upload_dir();
		$probe_url  = rtrim( (string) $uploads['baseurl'], '/\\' ) . '/snapsay-private-' . $suffix . '/' . $probe_name;

		$nginx_rule = sprintf(
			"location ^~ /wp-content/uploads/snapsay-private-%s/ {\n    deny all;\n    return 403;\n}",
			$suffix
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = @file_put_contents( $probe_path, 'snapsay-probe' );
		if ( false === $written ) {
			return array(
				'id'          => 'private_zone',
				'label'       => $label,
				'status'      => 'recommended',
				'description' => __( 'Could not write a temporary probe file into the private uploads directory.', 'snapsay' ),
				'remediation' => __( 'Verify filesystem write permissions on wp-content/uploads/.', 'snapsay' ),
			);
		}

		try {
			$response = wp_remote_get(
				$probe_url,
				array(
					'timeout'   => 3,
					'sslverify' => false,
				)
			);
		} finally {
			if ( is_file( $probe_path ) ) {
				wp_delete_file( $probe_path );
			}
		}

		if ( is_wp_error( $response ) ) {
			return array(
				'id'          => 'private_zone',
				'label'       => $label,
				'status'      => 'recommended',
				'description' => __( 'Loopback HTTP check could not complete on this host. If you use Nginx, confirm direct access to the private directory is blocked.', 'snapsay' ),
				'remediation' => $nginx_rule,
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return array(
				'id'          => 'private_zone',
				'label'       => $label,
				'status'      => 'critical',
				'description' => __( 'Your server served a file directly from the Snapsay private zone (HTTP 200). Pending or hidden media may be directly accessible on Nginx servers that ignore .htaccess.', 'snapsay' ),
				'remediation' => $nginx_rule,
			);
		}

		return array(
			'id'          => 'private_zone',
			'label'       => $label,
			'status'      => 'good',
			'description' => sprintf(
				/* translators: %d: HTTP status code returned by probe */
				__( 'Direct HTTP access to the private media zone is blocked (HTTP %d).', 'snapsay' ),
				$code
			),
			'remediation' => '',
		);
	}

	/**
	 * Verify HTTPS / secure context (required by browsers for MediaRecorder mic/camera recording).
	 *
	 * @return array{id: string, label: string, status: string, description: string, remediation: string}
	 */
	public function check_https(): array {
		$is_https = is_ssl() || str_starts_with( home_url(), 'https://' );

		return array(
			'id'          => 'https',
			'label'       => __( 'HTTPS / Secure Context', 'snapsay' ),
			'status'      => $is_https ? 'good' : 'recommended',
			'description' => $is_https
				? __( 'Your site uses HTTPS. Live voice and video recording is supported in modern browsers.', 'snapsay' )
				: __( 'Site is not using HTTPS. Browsers disable microphone and camera recording on non-HTTPS origins; file upload still works.', 'snapsay' ),
			'remediation' => $is_https ? '' : __( 'Enable SSL/HTTPS on your site to unlock live browser recording.', 'snapsay' ),
		);
	}

	/**
	 * Check Imagick / GD availability for mandatory image re-encoding & thumbnail generation.
	 *
	 * @return array{id: string, label: string, status: string, description: string, remediation: string}
	 */
	public function check_image_engine(): array {
		$has_imagick = extension_loaded( 'imagick' ) && class_exists( '\Imagick' );
		$has_gd      = extension_loaded( 'gd' );

		if ( $has_imagick ) {
			return array(
				'id'          => 'image_engine',
				'label'       => __( 'Image Sanitizer Engine', 'snapsay' ),
				'status'      => 'good',
				'description' => __( 'Imagick is active (EXIF stripping, auto-orientation, animated GIF & WebP support).', 'snapsay' ),
				'remediation' => '',
			);
		}

		if ( $has_gd ) {
			return array(
				'id'          => 'image_engine',
				'label'       => __( 'Image Sanitizer Engine', 'snapsay' ),
				'status'      => 'good',
				'description' => __( 'PHP GD is active (mandatory image re-encoding and EXIF orientation enabled).', 'snapsay' ),
				'remediation' => '',
			);
		}

		return array(
			'id'          => 'image_engine',
			'label'       => __( 'Image Sanitizer Engine', 'snapsay' ),
			'status'      => 'critical',
			'description' => __( 'Neither Imagick nor GD is installed. Snapsay refuses raw image uploads for security until an image library is enabled.', 'snapsay' ),
			'remediation' => __( 'Enable the PHP imagick or gd extension in your hosting control panel.', 'snapsay' ),
		);
	}

	/**
	 * Report PHP upload limits and negotiated chunk size.
	 *
	 * @return array{id: string, label: string, status: string, description: string, remediation: string}
	 */
	public function check_upload_caps(): array {
		$chunk_kb   = (int) round( $this->uploads->compute_safe_chunk_size() / 1024 );
		$upload_max = (string) ini_get( 'upload_max_filesize' );
		$post_max   = (string) ini_get( 'post_max_size' );

		return array(
			'id'          => 'upload_caps',
			'label'       => __( 'Chunked Upload Negotiation', 'snapsay' ),
			'status'      => 'good',
			'description' => sprintf(
				/* translators: 1: chunk size KB, 2: upload_max_filesize, 3: post_max_size */
				__( 'Negotiated chunk size: %1$d KB (PHP upload_max_filesize=%2$s, post_max_size=%3$s).', 'snapsay' ),
				$chunk_kb,
				$upload_max,
				$post_max
			),
			'remediation' => '',
		);
	}

	/**
	 * Report Action Scheduler vs WP-Cron background queue status.
	 *
	 * @return array{id: string, label: string, status: string, description: string, remediation: string}
	 */
	public function check_queue(): array {
		$has_as = function_exists( 'as_schedule_single_action' );

		return array(
			'id'          => 'job_queue',
			'label'       => __( 'Background Job Queue', 'snapsay' ),
			'status'      => $has_as ? 'good' : 'recommended',
			'description' => $has_as
				? __( 'Action Scheduler is active for thumbnail generation, zone moves, and cleanup.', 'snapsay' )
				: __( 'Action Scheduler is unavailable; running on WP-Cron fallback.', 'snapsay' ),
			'remediation' => '',
		);
	}

	/**
	 * Format Private Zone check for WP Core Site Health UI.
	 *
	 * @return array<string, mixed>
	 */
	public function wp_test_private_zone(): array {
		return $this->to_wp_site_health_result( $this->check_private_zone() );
	}

	/**
	 * Format Image Engine check for WP Core Site Health UI.
	 *
	 * @return array<string, mixed>
	 */
	public function wp_test_image_engine(): array {
		return $this->to_wp_site_health_result( $this->check_image_engine() );
	}

	/**
	 * Map a Snapsay health item into WP Core Site Health's expected result shape.
	 *
	 * @param array{id: string, label: string, status: string, description: string, remediation: string} $check Check output.
	 * @return array<string, mixed>
	 */
	private function to_wp_site_health_result( array $check ): array {
		$actions = '' !== $check['remediation']
			? '<pre><code>' . esc_html( $check['remediation'] ) . '</code></pre>'
			: '';

		return array(
			'label'       => $check['label'],
			'status'      => $check['status'],
			'badge'       => array(
				'label' => __( 'Snapsay', 'snapsay' ),
				'color' => 'critical' === $check['status'] ? 'red' : ( 'recommended' === $check['status'] ? 'orange' : 'blue' ),
			),
			'description' => '<p>' . esc_html( $check['description'] ) . '</p>',
			'actions'     => $actions,
			'test'        => 'snapsay_' . $check['id'],
		);
	}
}
