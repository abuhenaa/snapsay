<?php
/**
 * REST controller for GET /snapsay/v1/admin/stats (Moderation dashboard metrics).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Compliance\CapabilityManager;
use Snapsay\Media\MediaRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminStatsController extends BaseController {

	/**
	 * Constructor.
	 *
	 * @param MediaRepository   $media        Media repository.
	 * @param CapabilityManager $capabilities Capability checker.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly CapabilityManager $capabilities
	) {
		parent::__construct();
		$this->rest_base = 'admin/stats';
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
					'callback'            => array( $this, 'get_stats' ),
					'permission_callback' => array( $this, 'can_moderate' ),
				),
			)
		);
	}

	/**
	 * Moderation capability check.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_moderate(): bool|\WP_Error {
		if ( $this->capabilities->user_can_moderate( get_current_user_id() ) ) {
			return true;
		}

		return new \WP_Error( 'snapsay_forbidden', __( 'You do not have permission to view Snapsay stats.', 'snapsay' ), array( 'status' => 403 ) );
	}

	/**
	 * Handle GET /admin/stats.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_stats(): \WP_REST_Response|\WP_Error {
		try {
			return $this->add_no_cache_headers( new \WP_REST_Response( $this->media->stats(), 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}
}
