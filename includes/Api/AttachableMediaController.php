<?php
/**
 * REST controller for GET /snapsay/v1/attachables/{type}/{id}/media (headless/AJAX clients).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Rendering\MediaRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AttachableMediaController extends BaseController {

	/**
	 * Constructor.
	 *
	 * @param AttachableRegistry $attachables Attachable registry for access checks.
	 * @param MediaRepository    $media       Media repository.
	 * @param VariantRepository  $variants    Variant repository.
	 * @param MediaRenderer      $renderer    Viewer-aware media presenter.
	 */
	public function __construct(
		private readonly AttachableRegistry $attachables,
		private readonly MediaRepository $media,
		private readonly VariantRepository $variants,
		private readonly MediaRenderer $renderer
	) {
		parent::__construct();
		$this->rest_base = 'attachables';
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/(?P<type>[a-z_]+)/(?P<id>\d+)/media',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_attachable_media' ),
					'permission_callback' => array( $this, 'check_view_permission' ),
				),
			)
		);
	}

	/**
	 * Verify the current viewer is authorized to inspect media for the requested attachable.
	 *
	 * Publicly visible attachables are readable by anyone; non-public attachables require
	 * moderator capabilities, authenticated ownership, or a verified HttpOnly guest session.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return bool|\WP_Error
	 */
	public function check_view_permission( \WP_REST_Request $request ): bool|\WP_Error {
		$type       = sanitize_key( (string) $request->get_param( 'type' ) );
		$id         = (int) $request->get_param( 'id' );
		$attachable = $this->attachables->find( $type );

		if ( null === $attachable || $id <= 0 ) {
			return new \WP_Error(
				'snapsay_unknown_attachable',
				__( 'Requested resource was not found.', 'snapsay' ),
				array( 'status' => 404 )
			);
		}

		$user_id = get_current_user_id();
		if (
			$attachable->is_visible( $id )
			|| $attachable->user_can_manage( $id, $user_id )
			|| $attachable->user_can_view( $id, $user_id )
		) {
			return true;
		}

		return new \WP_Error(
			'snapsay_forbidden',
			__( 'You do not have permission to view media for this item.', 'snapsay' ),
			array( 'status' => $user_id > 0 ? 403 : 401 )
		);
	}

	/**
	 * Return visible attached media DTOs for the requested attachable (moderators see all).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_attachable_media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$type      = sanitize_key( (string) $request->get_param( 'type' ) );
			$id        = (int) $request->get_param( 'id' );
			$items     = $this->media->find_for_attachable( $type, $id );
			$media_ids = array_map( static fn( $item ): int => $item->id, $items );
			$variants  = array() !== $media_ids ? $this->variants->find_for_media_ids( $media_ids ) : array();
			$presented = $this->renderer->items_for_viewer( $type, $id, $items, $variants );

			return new \WP_REST_Response( $presented, 200 );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}
}
