<?php
/**
 * REST controller for PATCH & DELETE /snapsay/v1/media/staged/{uuid} (pre-submit edits & discard).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Upload\GuestIdentity;
use Snapsay\Upload\UploadService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StagedMediaController extends BaseController {

	private const UUID_PATTERN = '(?P<uuid>[a-f0-9-]{36})';

	/**
	 * Constructor.
	 *
	 * @param UploadService $uploads  Upload orchestration service.
	 * @param GuestIdentity $identity Owner identity resolver.
	 */
	public function __construct(
		private readonly UploadService $uploads,
		private readonly GuestIdentity $identity
	) {
		parent::__construct();
		$this->rest_base = 'media/staged';
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . $this->rest_base . '/' . self::UUID_PATTERN,
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_staged' ),
					'permission_callback' => array( $this, 'check_claim_token_present' ),
					'args'                => array(
						'alt_text' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_staged' ),
					'permission_callback' => array( $this, 'check_claim_token_present' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Verify X-Snapsay-Claim-Token header is provided.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return bool|\WP_Error
	 */
	public function check_claim_token_present( \WP_REST_Request $request ): bool|\WP_Error {
		$token = trim( (string) $request->get_header( 'X-Snapsay-Claim-Token' ) );
		if ( '' === $token ) {
			return new \WP_Error(
				'snapsay_missing_claim_token',
				__( 'Missing X-Snapsay-Claim-Token header.', 'snapsay' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Handle PATCH /snapsay/v1/media/staged/{uuid}.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_staged( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid     = (string) $request->get_param( 'uuid' );
			$token    = trim( (string) $request->get_header( 'X-Snapsay-Claim-Token' ) );
			$alt_text = (string) $request->get_param( 'alt_text' );
			$owner    = $this->identity->current( false );

			$updated = $this->uploads->update_staged_alt_text( $uuid, $token, $owner, $alt_text );

			return $this->add_no_cache_headers(
				new \WP_REST_Response(
					array(
						'uuid'     => $updated->uuid,
						'alt_text' => $updated->alt_text ?? '',
					),
					200
				)
			);
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Handle DELETE /snapsay/v1/media/staged/{uuid}.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_staged( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$uuid  = (string) $request->get_param( 'uuid' );
			$token = trim( (string) $request->get_header( 'X-Snapsay-Claim-Token' ) );
			$owner = $this->identity->current( false );

			$this->uploads->discard_staged_media( $uuid, $token, $owner );

			return $this->add_no_cache_headers( new \WP_REST_Response( array( 'discarded' => true ), 200 ) );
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
			'title'      => 'snapsay_staged_media',
			'type'       => 'object',
			'properties' => array(
				'uuid'     => array( 'type' => 'string' ),
				'alt_text' => array( 'type' => 'string' ),
			),
		);
	}
}
