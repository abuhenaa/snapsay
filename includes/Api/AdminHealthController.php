<?php
/**
 * REST controller for GET /snapsay/v1/admin/health (requires snapsay_manage).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Compliance\CapabilityManager;
use Snapsay\Health\SiteHealthChecks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminHealthController extends BaseController {

	/**
	 * Constructor.
	 *
	 * @param SiteHealthChecks $health Health diagnostics service.
	 */
	public function __construct(
		private readonly SiteHealthChecks $health
	) {
		parent::__construct();
		$this->rest_base = 'admin/health';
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
					'callback'            => array( $this, 'get_health' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * Manage capability check.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_manage(): bool|\WP_Error {
		if ( current_user_can( CapabilityManager::CAP_MANAGE ) || current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error( 'snapsay_forbidden', __( 'You do not have permission to view Snapsay diagnostics.', 'snapsay' ), array( 'status' => 403 ) );
	}

	/**
	 * Handle GET /admin/health.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_health(): \WP_REST_Response|\WP_Error {
		try {
			return $this->add_no_cache_headers( new \WP_REST_Response( array( 'checks' => $this->health->run_all() ), 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}
}
