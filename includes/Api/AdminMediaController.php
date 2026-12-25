<?php
/**
 * REST controller for /snapsay/v1/admin/media/* (Moderation Inbox, detail, hide/unhide, purge, bulk).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Audit\EventRepository;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\ModerationServiceInterface;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminMediaController extends BaseController {

	private const UUID_PATTERN = '(?P<uuid>[a-f0-9-]{36})';

	/**
	 * Constructor.
	 *
	 * @param MediaRepository            $media        Media repository.
	 * @param VariantRepository          $variants     Variant repository.
	 * @param EventRepository            $events       Audit event repository.
	 * @param ModerationServiceInterface $moderation   Moderation service.
	 * @param MediaLifecycleService      $lifecycle    Lifecycle service.
	 * @param UrlResolver                $urls         Delivery URL resolver.
	 * @param CapabilityManager          $capabilities Capability checker.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly VariantRepository $variants,
		private readonly EventRepository $events,
		private readonly ModerationServiceInterface $moderation,
		private readonly MediaLifecycleService $lifecycle,
		private readonly UrlResolver $urls,
		private readonly CapabilityManager $capabilities
	) {
		parent::__construct();
		$this->rest_base = 'admin/media';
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
					'callback'            => array( $this, 'list_media' ),
					'permission_callback' => array( $this, 'can_moderate' ),
					'args'                => array(
						'page'              => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
						'per_page'          => array(
							'type'              => 'integer',
							'default'           => 25,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
						),
						'status'            => array(
							'type'    => 'string',
							'default' => 'attached',
							'enum'    => array( 'all', 'attached', 'staged', 'purging' ),
						),
						'attachable_status' => array(
							'type'    => 'string',
							'default' => 'all',
							'enum'    => array( 'all', 'hold', 'approve', 'spam', 'trash' ),
						),
						'kind'              => array(
							'type'    => 'string',
							'default' => 'all',
							'enum'    => array( 'all', 'image', 'audio', 'video' ),
						),
						'visibility'        => array(
							'type'    => 'string',
							'default' => 'all',
							'enum'    => array( 'all', 'visible', 'hidden' ),
						),
						'context_id'        => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'search'            => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'orderby'           => array(
							'type'    => 'string',
							'default' => 'created_at',
							'enum'    => array( 'created_at', 'size_bytes' ),
						),
						'order'             => array(
							'type'    => 'string',
							'default' => 'desc',
							'enum'    => array( 'desc', 'asc' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/bulk',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bulk_moderate' ),
					'permission_callback' => array( $this, 'can_moderate' ),
					'args'                => array(
						'uuids'  => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'string' ),
						),
						'action' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'hide', 'unhide', 'purge' ),
						),
						'reason' => array(
							'type'              => array( 'string', 'null' ),
							'required'          => false,
							'sanitize_callback' => static fn( mixed $v ): ?string => is_string( $v ) ? sanitize_key( $v ) : null,
						),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_media' ),
					'permission_callback' => array( $this, 'can_moderate' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'purge_media' ),
					'permission_callback' => array( $this, 'can_moderate' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN . '/hide',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'hide_media' ),
					'permission_callback' => array( $this, 'can_moderate' ),
					'args'                => array(
						'reason' => array(
							'type'              => 'string',
							'default'           => 'moderator',
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN . '/unhide',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'unhide_media' ),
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

		return new \WP_Error( 'snapsay_forbidden', __( 'You do not have permission to moderate media.', 'snapsay' ), array( 'status' => 403 ) );
	}

	/**
	 * Handle GET /admin/media.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
			$result   = $this->media->search_admin(
				array(
					'page'              => (int) $request->get_param( 'page' ),
					'per_page'          => $per_page,
					'status'            => (string) $request->get_param( 'status' ),
					'attachable_status' => (string) $request->get_param( 'attachable_status' ),
					'kind'              => (string) $request->get_param( 'kind' ),
					'visibility'        => (string) $request->get_param( 'visibility' ),
					'context_id'        => (int) $request->get_param( 'context_id' ),
					'search'            => (string) $request->get_param( 'search' ),
					'orderby'           => (string) $request->get_param( 'orderby' ),
					'order'             => (string) $request->get_param( 'order' ),
				)
			);

			$media_ids = array_map( static fn( MediaView $m ): int => $m->id, $result['items'] );
			$variants  = array() !== $media_ids ? $this->variants->find_for_media_ids( $media_ids ) : array();
			$payload   = array_map(
				fn( MediaView $m ): array => $this->format_admin_item( $m, $variants[ $m->id ] ?? array(), false ),
				$result['items']
			);

			$total       = $result['total'];
			$total_pages = (int) ceil( $total / $per_page );
			$response    = new \WP_REST_Response( $payload, 200 );
			$response->header( 'X-WP-Total', (string) $total );
			$response->header( 'X-WP-TotalPages', (string) $total_pages );

			return $this->add_no_cache_headers( $response );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle GET /admin/media/{uuid}.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid  = (string) $request->get_param( 'uuid' );
			$media = $this->media->find_by_uuid( $uuid );
			if ( null === $media ) {
				return new \WP_Error( 'snapsay_not_found', __( 'Media item not found.', 'snapsay' ), array( 'status' => 404 ) );
			}

			$grouped = $this->variants->find_for_media_ids( array( $media->id ) );

			return $this->add_no_cache_headers(
				new \WP_REST_Response(
					$this->format_admin_item( $media, $grouped[ $media->id ] ?? array(), true ),
					200
				)
			);
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle POST /admin/media/{uuid}/hide.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function hide_media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid    = (string) $request->get_param( 'uuid' );
			$reason  = (string) ( $request->get_param( 'reason' ) ?? 'moderator' );
			$updated = $this->moderation->hide( $uuid, $reason, get_current_user_id() );
			$grouped = $this->variants->find_for_media_ids( array( $updated->id ) );

			return $this->add_no_cache_headers(
				new \WP_REST_Response( $this->format_admin_item( $updated, $grouped[ $updated->id ] ?? array(), true ), 200 )
			);
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle POST /admin/media/{uuid}/unhide.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unhide_media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid    = (string) $request->get_param( 'uuid' );
			$updated = $this->moderation->unhide( $uuid, get_current_user_id() );
			$grouped = $this->variants->find_for_media_ids( array( $updated->id ) );

			return $this->add_no_cache_headers(
				new \WP_REST_Response( $this->format_admin_item( $updated, $grouped[ $updated->id ] ?? array(), true ), 200 )
			);
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle DELETE /admin/media/{uuid}.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function purge_media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid = (string) $request->get_param( 'uuid' );
			$this->moderation->purge( $uuid, get_current_user_id() );

			return $this->add_no_cache_headers( new \WP_REST_Response( array( 'purged' => true ), 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle POST /admin/media/bulk.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bulk_moderate( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$raw_uuids = $request->get_param( 'uuids' );
			$uuids     = is_array( $raw_uuids ) ? array_map( 'strval', $raw_uuids ) : array();
			$action    = (string) $request->get_param( 'action' );
			$reason    = $request->get_param( 'reason' );
			$result    = $this->moderation->bulk_action( $uuids, $action, is_string( $reason ) ? $reason : null, get_current_user_id() );

			return $this->add_no_cache_headers(
				new \WP_REST_Response(
					array(
						'succeeded' => $result->succeeded,
						'failed'    => $result->failed,
					),
					200
				)
			);
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Shape a MediaView into the Admin Moderation Inbox / Detail Drawer DTO.
	 *
	 * @param MediaView                        $media          Media item.
	 * @param array<int, array<string, mixed>> $variant_rows   Raw variant rows.
	 * @param bool                             $include_events Include recent audit events.
	 * @return array<string, mixed>
	 */
	private function format_admin_item( MediaView $media, array $variant_rows, bool $include_events ): array {
		$thumb_url = null;
		foreach ( $variant_rows as $row ) {
			if ( in_array( $row['variant'] ?? '', array( 'thumb_sm', 'thumb_md', 'poster' ), true ) && 'ready' === ( $row['status'] ?? '' ) && ! empty( $row['storage_key'] ) ) {
				$thumb_url = $this->urls->resolve( $media, (string) $row['variant'], $row, true );
				break;
			}
		}

		$context = null;
		if ( 'post' === $media->context_type && $media->context_id > 0 ) {
			$post = get_post( $media->context_id );
			if ( $post instanceof \WP_Post ) {
				$context = array(
					'type'      => 'post',
					'id'        => (int) $post->ID,
					'title'     => get_the_title( $post ),
					'post_type' => $post->post_type,
					'view_url'  => (string) get_permalink( $post ),
				);
			}
		}

		$attachable = null;
		if ( 'comment' === $media->attachable_type && $media->attachable_id > 0 ) {
			$edit_url   = admin_url( sprintf( 'comment.php?action=editcomment&c=%d', $media->attachable_id ) );
			$attachable = array(
				'type'     => 'comment',
				'id'       => $media->attachable_id,
				'edit_url' => $edit_url,
			);
		}

		$item = array(
			'uuid'            => $media->uuid,
			'kind'            => $media->kind,
			'source'          => $media->source,
			'mime_type'       => $media->mime_type,
			'size_bytes'      => $media->size_bytes,
			'duration_ms'     => $media->duration_ms,
			'width'           => $media->width,
			'height'          => $media->height,
			'alt_text'        => $media->alt_text ?? '',
			'checksum_sha256' => $media->checksum_sha256,
			'status'          => $media->status,
			'is_hidden'       => $media->is_hidden,
			'hidden_reason'   => $media->hidden_reason,
			'storage_driver'  => $media->storage_driver,
			'storage_zone'    => $media->storage_zone->value,
			'desired_zone'    => $this->lifecycle->desired_zone( $media )->value,
			'url'             => $this->urls->resolve( $media, null, null, true ),
			'thumb_url'       => $thumb_url,
			'variants'        => $variant_rows,
			'attachable'      => $attachable,
			'context'         => $context,
			'created_at'      => $media->created_at,
		);

		if ( $include_events ) {
			$item['events'] = $this->events->find_for_entity( 'media', $media->id, 15 );
		}

		return $item;
	}
}
