<?php
/**
 * REST controller for /snapsay/v1/uploads/sessions/* (create, status, chunk PUT/POST, parts, complete, abort).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Hooks;
use Snapsay\Upload\GuestIdentity;
use Snapsay\Upload\UploadService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UploadSessionController extends BaseController {

	private const UUID_PATTERN = '(?P<uuid>[a-f0-9-]{36})';

	/**
	 * Constructor.
	 *
	 * @param UploadService            $uploads  Upload orchestration service.
	 * @param GuestIdentity            $identity Guest & user identity resolver.
	 * @param SettingsServiceInterface $settings Settings service.
	 */
	public function __construct(
		private readonly UploadService $uploads,
		private readonly GuestIdentity $identity,
		private readonly SettingsServiceInterface $settings
	) {
		parent::__construct();
		$this->rest_base = 'uploads/sessions';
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
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_session' ),
					'permission_callback' => array( $this, 'check_upload_ticket_present' ),
					'args'                => array(
						'upload_ticket'        => array(
							'type'     => 'string',
							'required' => true,
						),
						'context_type'         => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => static function ( mixed $value ): bool {
								if ( ! is_string( $value ) ) {
									return false;
								}
								$allowed = apply_filters( Hooks::ALLOWED_CONTEXT_TYPES, array( 'post' ) );
								return is_array( $allowed ) && in_array( sanitize_key( $value ), $allowed, true );
							},
						),
						'context_id'           => array(
							'type'              => 'integer',
							'required'          => true,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
						'kind'                 => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'image', 'audio', 'video' ),
						),
						'source'               => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'upload', 'recording' ),
						),
						'declared_mime'        => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'declared_size'        => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'declared_duration_ms' => array(
							'type'     => array( 'integer', 'null' ),
							'required' => false,
							'minimum'  => 0,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_session' ),
					'permission_callback' => array( $this, 'check_session_token_present' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'abort_session' ),
					'permission_callback' => array( $this, 'check_session_token_present' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// Raw binary PUT /chunks AND multipart/form-data POST fallback for restrictive WAFs (E17).
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN . '/chunks',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'upload_chunk' ),
					'permission_callback' => array( $this, 'check_session_token_present' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN . '/parts',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'sign_parts' ),
					'permission_callback' => array( $this, 'check_session_token_present' ),
					'args'                => array(
						'part_numbers' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN . '/complete',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'complete_session' ),
					'permission_callback' => array( $this, 'check_session_token_present' ),
					'args'                => array(
						'alt_text'       => array(
							'type'              => array( 'string', 'null' ),
							'required'          => false,
							'sanitize_callback' => static fn( mixed $val ): ?string => is_string( $val ) ? sanitize_text_field( $val ) : null,
						),
						'waveform_peaks' => array(
							'type'     => array( 'array', 'null' ),
							'required' => false,
						),
						'parts'          => array(
							'type'     => array( 'array', 'null' ),
							'required' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Verify upload_ticket parameter is provided (full HMAC + policy checks run in UploadService).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return bool|\WP_Error
	 */
	public function check_upload_ticket_present( \WP_REST_Request $request ): bool|\WP_Error {
		$ticket = trim( (string) $request->get_param( 'upload_ticket' ) );
		if ( '' === $ticket ) {
			return new \WP_Error(
				'snapsay_missing_upload_ticket',
				__( 'Missing upload ticket.', 'snapsay' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Verify X-Snapsay-Session-Token header is provided (full hash_equals + owner check runs in UploadService).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return bool|\WP_Error
	 */
	public function check_session_token_present( \WP_REST_Request $request ): bool|\WP_Error {
		$token = trim( (string) $request->get_header( 'X-Snapsay-Session-Token' ) );
		if ( '' === $token ) {
			return new \WP_Error(
				'snapsay_missing_session_token',
				__( 'Missing X-Snapsay-Session-Token header.', 'snapsay' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Handle POST /snapsay/v1/uploads/sessions.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_session( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$allow_guests = (bool) $this->settings->get( 'allow_guests', false );
			$owner        = $this->identity->current( $allow_guests );
			$ip_hash      = $this->identity->ip_hash();

			$params  = array(
				'upload_ticket'        => $request->get_param( 'upload_ticket' ),
				'context_type'         => $request->get_param( 'context_type' ),
				'context_id'           => $request->get_param( 'context_id' ),
				'kind'                 => $request->get_param( 'kind' ),
				'source'               => $request->get_param( 'source' ),
				'declared_mime'        => $request->get_param( 'declared_mime' ),
				'declared_size'        => $request->get_param( 'declared_size' ),
				'declared_duration_ms' => $request->get_param( 'declared_duration_ms' ),
			);
			$payload = $this->uploads->create_session( $params, $owner, $ip_hash );

			return $this->add_no_cache_headers( new \WP_REST_Response( $payload, 201 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle GET /snapsay/v1/uploads/sessions/{uuid}.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_session( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid    = (string) $request->get_param( 'uuid' );
			$token   = trim( (string) $request->get_header( 'X-Snapsay-Session-Token' ) );
			$owner   = $this->identity->current( false );
			$payload = $this->uploads->get_session_status( $uuid, $token, $owner );

			return $this->add_no_cache_headers( new \WP_REST_Response( $payload, 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle PUT (raw binary) or POST (multipart/form-data WAF fallback) /uploads/sessions/{uuid}/chunks.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload_chunk( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid   = (string) $request->get_param( 'uuid' );
			$token  = trim( (string) $request->get_header( 'X-Snapsay-Session-Token' ) );
			$sha256 = $request->get_header( 'X-Chunk-Sha256' );
			$owner  = $this->identity->current( false );
			$files  = $request->get_file_params();

			if ( isset( $files['chunk']['tmp_name'] ) && is_string( $files['chunk']['tmp_name'] ) && '' !== $files['chunk']['tmp_name'] ) {
				$tmp_name = $files['chunk']['tmp_name'];
				if ( ! is_file( $tmp_name ) || ! is_readable( $tmp_name ) ) {
					throw new DomainValidationException( 'snapsay_invalid_chunk', esc_html__( 'Uploaded chunk file could not be read.', 'snapsay' ), 400 );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$binary = file_get_contents( $tmp_name );
				if ( false === $binary ) {
					throw new DomainValidationException( 'snapsay_invalid_chunk', esc_html__( 'Failed to read chunk file.', 'snapsay' ), 400 );
				}
				$raw_offset = $request->get_param( 'offset' ) ?? $request->get_header( 'Upload-Offset' );
			} else {
				$raw_body   = $request->get_body();
				$binary     = is_string( $raw_body ) ? $raw_body : '';
				$raw_offset = $request->get_header( 'Upload-Offset' );
			}

			if ( null === $raw_offset || '' === trim( (string) $raw_offset ) || ! is_numeric( $raw_offset ) ) {
				throw new DomainValidationException( 'snapsay_missing_offset', esc_html__( 'Missing or invalid Upload-Offset.', 'snapsay' ), 400 );
			}

			$payload = $this->uploads->append_chunk(
				$uuid,
				$token,
				$owner,
				(int) $raw_offset,
				$binary,
				is_string( $sha256 ) && '' !== trim( $sha256 ) ? trim( $sha256 ) : null
			);

			return $this->add_no_cache_headers( new \WP_REST_Response( $payload, 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle POST /snapsay/v1/uploads/sessions/{uuid}/parts (Pro presigned parity).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function sign_parts( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid         = (string) $request->get_param( 'uuid' );
			$token        = trim( (string) $request->get_header( 'X-Snapsay-Session-Token' ) );
			$owner        = $this->identity->current( false );
			$part_numbers = $request->get_param( 'part_numbers' );
			$part_list    = is_array( $part_numbers ) ? array_map( 'intval', $part_numbers ) : array();

			$payload = $this->uploads->sign_presigned_parts( $uuid, $token, $owner, $part_list );

			return $this->add_no_cache_headers( new \WP_REST_Response( $payload, 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle POST /snapsay/v1/uploads/sessions/{uuid}/complete.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function complete_session( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid  = (string) $request->get_param( 'uuid' );
			$token = trim( (string) $request->get_header( 'X-Snapsay-Session-Token' ) );
			$owner = $this->identity->current( false );

			$body    = array(
				'alt_text'       => $request->get_param( 'alt_text' ),
				'waveform_peaks' => $request->get_param( 'waveform_peaks' ),
				'parts'          => $request->get_param( 'parts' ),
			);
			$payload = $this->uploads->complete_session( $uuid, $token, $owner, $body );

			return $this->add_no_cache_headers( new \WP_REST_Response( $payload, 201 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle DELETE /snapsay/v1/uploads/sessions/{uuid}.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function abort_session( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid  = (string) $request->get_param( 'uuid' );
			$token = trim( (string) $request->get_header( 'X-Snapsay-Session-Token' ) );
			$owner = $this->identity->current( false );

			$this->uploads->abort_session( $uuid, $token, $owner );

			return $this->add_no_cache_headers( new \WP_REST_Response( array( 'aborted' => true ), 200 ) );
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'snapsay_upload_session',
			'type'       => 'object',
			'properties' => array(
				'session_uuid'   => array( 'type' => 'string' ),
				'strategy'       => array( 'type' => 'string' ),
				'status'         => array( 'type' => 'string' ),
				'chunk_size'     => array( 'type' => 'integer' ),
				'received_bytes' => array( 'type' => 'integer' ),
				'declared_size'  => array( 'type' => 'integer' ),
				'expires_at'     => array( 'type' => 'string' ),
			),
		);
	}
}
