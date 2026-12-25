<?php
/**
 * REST controller for GET & PATCH /snapsay/v1/admin/settings (requires snapsay_manage).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\SettingsServiceInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminSettingsController extends BaseController {

	/**
	 * Constructor.
	 *
	 * @param SettingsServiceInterface $settings Settings service.
	 * @param EventLoggerInterface     $events   Audit logger.
	 */
	public function __construct(
		private readonly SettingsServiceInterface $settings,
		private readonly EventLoggerInterface $events
	) {
		parent::__construct();
		$this->rest_base = 'admin/settings';
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * Manage capability check (strictly snapsay_manage or manage_options; editors/shop_managers receive 403).
	 *
	 * @return bool|\WP_Error
	 */
	public function can_manage(): bool|\WP_Error {
		if ( current_user_can( CapabilityManager::CAP_MANAGE ) || current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error( 'snapsay_forbidden', __( 'You do not have permission to manage Snapsay settings.', 'snapsay' ), array( 'status' => 403 ) );
	}

	/**
	 * Handle GET /admin/settings.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_settings(): \WP_REST_Response|\WP_Error {
		try {
			return $this->add_no_cache_headers( new \WP_REST_Response( $this->settings->all(), 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle PATCH /admin/settings.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_settings( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$body = $request->get_json_params();
			if ( ! is_array( $body ) ) {
				return new \WP_Error( 'snapsay_invalid_payload', __( 'Settings payload must be a JSON object.', 'snapsay' ), array( 'status' => 400 ) );
			}

			$updated = $this->settings->update( $body );
			$this->events->log(
				'settings',
				0,
				'settings_updated',
				'moderator',
				get_current_user_id(),
				array( 'keys' => array_keys( $body ) )
			);

			return $this->add_no_cache_headers( new \WP_REST_Response( $updated, 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}
}
