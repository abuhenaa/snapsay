<?php
/**
 * REST controller for GET /snapsay/v1/composer/config (dynamic limits, upload_ticket, guest cookie).
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Hooks;
use Snapsay\Upload\GuestIdentity;
use Snapsay\Upload\UploadService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ComposerConfigController extends BaseController {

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
		$this->rest_base = 'composer/config';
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
					'callback'            => array( $this, 'get_config' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'context_type' => array(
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
						'context_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Handle GET /snapsay/v1/composer/config.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_config( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$context_type = (string) $request->get_param( 'context_type' );
			$context_id   = (int) $request->get_param( 'context_id' );
			$allow_guests = (bool) $this->settings->get( 'allow_guests', false );
			$owner        = $this->identity->current( $allow_guests );

			$payload  = $this->uploads->build_composer_config( $context_type, $context_id, $owner );
			$response = new \WP_REST_Response( $payload, 200 );

			return $this->add_no_cache_headers( $response );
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
			'title'      => 'snapsay_composer_config',
			'type'       => 'object',
			'properties' => array(
				'enabled'             => array( 'type' => 'boolean' ),
				'denied_reason'       => array( 'type' => array( 'object', 'null' ) ),
				'upload_ticket'       => array( 'type' => array( 'string', 'null' ) ),
				'allow_media_only'    => array( 'type' => 'boolean' ),
				'requires_moderation' => array( 'type' => 'boolean' ),
				'consent_text'        => array( 'type' => array( 'string', 'null' ) ),
				'strategy'            => array( 'type' => 'string' ),
				'chunk_size'          => array( 'type' => 'integer' ),
				'limits'              => array( 'type' => array( 'object', 'null' ) ),
			),
		);
	}
}
