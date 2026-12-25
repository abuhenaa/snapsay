<?php
/**
 * REST controller for GET /snapsay/v1/attachables/{type}/{id}/media (headless/AJAX clients).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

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
	 * @param MediaRepository   $media    Media repository.
	 * @param VariantRepository $variants Variant repository.
	 * @param MediaRenderer     $renderer Viewer-aware media presenter.
	 */
	public function __construct(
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
					'permission_callback' => '__return_true',
				),
			)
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
