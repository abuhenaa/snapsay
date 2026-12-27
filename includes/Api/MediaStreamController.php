<?php
/**
 * REST controller for GET /snapsay/v1/media/{uuid}/stream (private binary streaming with HTTP 206 Range).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Compliance\CapabilityManager;
use Snapsay\Core\Hooks;
use Snapsay\Delivery\RangeStreamer;
use Snapsay\Delivery\SignedUrlService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaStreamController extends BaseController {

	private const UUID_PATTERN     = '(?P<uuid>[a-f0-9-]{36})';
	private const ALLOWED_VARIANTS = array( 'original', 'thumb_sm', 'thumb_md', 'poster' );

	/**
	 * Constructor.
	 *
	 * @param MediaRepository   $media        Media repository.
	 * @param VariantRepository $variants     Variant repository.
	 * @param StorageRegistry   $storage      Storage driver registry.
	 * @param SignedUrlService  $signed_urls  Stream signature verifier.
	 * @param RangeStreamer     $streamer     HTTP 206 binary streamer.
	 * @param CapabilityManager $capabilities Moderation capability checker.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly VariantRepository $variants,
		private readonly StorageRegistry $storage,
		private readonly SignedUrlService $signed_urls,
		private readonly RangeStreamer $streamer,
		private readonly CapabilityManager $capabilities
	) {
		parent::__construct();
		$this->rest_base = 'media';
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN . '/stream',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'stream_media' ),
					'permission_callback' => array( $this, 'check_stream_permission' ),
					'args'                => array(
						'variant' => array(
							'type'              => 'string',
							'default'           => 'original',
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => array( $this, 'validate_variant' ),
						),
						'exp'     => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'sig'     => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Validate requested stream variant against core & extension-registered variants.
	 *
	 * @param mixed $value Raw variant query param.
	 * @return bool
	 */
	public function validate_variant( mixed $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$clean   = sanitize_key( $value );
		$allowed = apply_filters( Hooks::ALLOWED_STREAM_VARIANTS, self::ALLOWED_VARIANTS );
		if ( ! is_array( $allowed ) ) {
			$allowed = self::ALLOWED_VARIANTS;
		}
		return '' !== $clean && in_array( $clean, $allowed, true );
	}

	/**
	 * Gate stream endpoint: requires either moderator capability or signed query params (verified in callback).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return bool|\WP_Error
	 */
	public function check_stream_permission( \WP_REST_Request $request ): bool|\WP_Error {
		if ( $this->capabilities->user_can_moderate( get_current_user_id() ) ) {
			return true;
		}

		$exp = (int) $request->get_param( 'exp' );
		$sig = trim( (string) $request->get_param( 'sig' ) );

		if ( $exp <= 0 || '' === $sig ) {
			return new \WP_Error(
				'snapsay_invalid_stream_sig',
				__( 'A valid signed stream URL or moderation permission is required.', 'snapsay' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle GET /snapsay/v1/media/{uuid}/stream via rest_pre_serve_request binary streaming.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function stream_media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid    = (string) $request->get_param( 'uuid' );
			$variant = (string) ( $request->get_param( 'variant' ) ?? 'original' );
			$exp     = (int) $request->get_param( 'exp' );
			$sig     = trim( (string) $request->get_param( 'sig' ) );

			$media = $this->media->find_by_uuid( $uuid );
			if ( null === $media || 'purging' === $media->status ) {
				return new \WP_Error( 'snapsay_not_found', __( 'Media item not found.', 'snapsay' ), array( 'status' => 404 ) );
			}

			$is_mod = $this->capabilities->user_can_moderate( get_current_user_id() );
			if ( ! $is_mod && ! $this->signed_urls->verify_stream_request( $media, $variant, $exp, $sig ) ) {
				return new \WP_Error(
					'snapsay_invalid_stream_sig',
					__( 'Stream signature is expired or invalid.', 'snapsay' ),
					array( 'status' => 403 )
				);
			}

			$driver_id = $media->storage_driver;
			$zone      = $media->storage_zone;
			$key       = $media->storage_key;
			$mime      = $media->mime_type;
			$filename  = $media->uuid . '.' . $media->file_ext;

			if ( 'original' !== $variant ) {
				$variant_row = $this->variants->find_one( $media->id, $variant );
				if (
					null === $variant_row
					|| 'ready' !== (string) ( $variant_row['status'] ?? '' )
					|| empty( $variant_row['storage_key'] )
				) {
					return new \WP_Error( 'snapsay_variant_not_found', __( 'Requested media variant is not available.', 'snapsay' ), array( 'status' => 404 ) );
				}

				$driver_id = (string) ( $variant_row['storage_driver'] ?? $driver_id );
				$zone      = Zone::tryFrom( (string) ( $variant_row['storage_zone'] ?? '' ) ) ?? $zone;
				$key       = (string) $variant_row['storage_key'];
				$mime      = (string) ( $variant_row['mime_type'] ?? $mime );
				$ext       = pathinfo( $key, PATHINFO_EXTENSION );
				$filename  = $media->uuid . '-' . $variant . '.' . ( '' !== $ext ? $ext : $media->file_ext );
			}

			$driver       = $this->storage->get( $driver_id );
			$range_header = $request->get_header( 'Range' );
			$streamer     = $this->streamer;

			// Intercept REST serving so WordPress does not JSON-encode binary media output.
			$serve_callback = static function ( bool $served ) use (
				$streamer,
				$driver,
				$key,
				$zone,
				$mime,
				$filename,
				$range_header,
				&$serve_callback
			): bool {
				remove_filter( 'rest_pre_serve_request', $serve_callback, 10 );
				if ( $served ) {
					return true;
				}
				$streamer->stream( $driver, $key, $zone, $mime, $filename, is_string( $range_header ) ? $range_header : null );
				return true;
			};

			add_filter( 'rest_pre_serve_request', $serve_callback, 10, 1 );

			return new \WP_REST_Response( null, 200 );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}
}
