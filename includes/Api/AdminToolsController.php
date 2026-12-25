<?php
/**
 * REST controller for POST /snapsay/v1/admin/tools/{action} (manual maintenance actions).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Attachable\Comment\CommentAttachable;
use Snapsay\Attachable\Comment\CommentClaimHandler;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Media\MediaRepository;
use Snapsay\Scheduler\OrphanSweepJob;
use Snapsay\Scheduler\ZoneReconcileJob;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminToolsController extends BaseController {

	/**
	 * Constructor.
	 *
	 * @param OrphanSweepJob   $orphan_sweep Orphan sweep job.
	 * @param ZoneReconcileJob $reconcile    Zone reconciliation job.
	 * @param MediaRepository  $media        Media repository.
	 */
	public function __construct(
		private readonly OrphanSweepJob $orphan_sweep,
		private readonly ZoneReconcileJob $reconcile,
		private readonly MediaRepository $media
	) {
		parent::__construct();
		$this->rest_base = 'admin/tools';
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/(?P<action>[a-z-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run_tool' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'action' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'sweep-orphans', 'reconcile-zones', 'rebuild-comment-meta' ),
						),
					),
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

		return new \WP_Error( 'snapsay_forbidden', __( 'You do not have permission to run maintenance tools.', 'snapsay' ), array( 'status' => 403 ) );
	}

	/**
	 * Handle POST /admin/tools/{action}.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run_tool( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$action = (string) $request->get_param( 'action' );

			if ( 'sweep-orphans' === $action ) {
				return $this->add_no_cache_headers( new \WP_REST_Response( $this->orphan_sweep->run(), 200 ) );
			}

			if ( 'reconcile-zones' === $action ) {
				return $this->add_no_cache_headers( new \WP_REST_Response( $this->reconcile->run(), 200 ) );
			}

			if ( 'rebuild-comment-meta' === $action ) {
				$rebuilt = $this->rebuild_comment_meta_index();
				return $this->add_no_cache_headers( new \WP_REST_Response( array( 'rebuilt_comments' => $rebuilt ), 200 ) );
			}

			return new \WP_Error( 'snapsay_unknown_tool', __( 'Unknown maintenance tool.', 'snapsay' ), array( 'status' => 404 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Rebuild _snapsay_media_kinds comment meta for all attached comment media in bounded pages.
	 *
	 * @return int Number of comments updated.
	 */
	public function rebuild_comment_meta_index(): int {
		$by_comment = array();
		$cursor     = 0;

		do {
			$page  = $this->media->find_attached_page( $cursor, 200 );
			$count = count( $page );
			foreach ( $page as $item ) {
				$cursor = $item->id;
				if ( CommentAttachable::TYPE === $item->attachable_type && $item->attachable_id > 0 ) {
					$by_comment[ $item->attachable_id ][] = $item;
				}
			}
		} while ( 200 === $count );

		foreach ( $by_comment as $comment_id => $items ) {
			CommentClaimHandler::sync_media_kinds_meta( $comment_id, $items );
		}

		return count( $by_comment );
	}
}
