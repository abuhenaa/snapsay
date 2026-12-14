<?php
/**
 * Base REST controller for /snapsay/v1 endpoints with standardized exception mapping and cache headers.
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Exceptions\RateLimitException;
use Snapsay\Core\Exceptions\StorageException;
use Snapsay\Core\Exceptions\TransientStorageException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class BaseController extends \WP_REST_Controller {

	public const REST_NAMESPACE = 'snapsay/v1';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace = self::REST_NAMESPACE;
	}

	/**
	 * Convert a domain or infrastructure exception into a standard WP_Error or 429 WP_REST_Response.
	 *
	 * @param \Throwable $e Thrown exception.
	 * @return \WP_Error|\WP_REST_Response
	 */
	protected function handle_exception( \Throwable $e ): \WP_Error|\WP_REST_Response {
		if ( $e instanceof RateLimitException ) {
			$response = new \WP_REST_Response(
				array(
					'code'    => $e->error_code,
					'message' => $e->getMessage(),
					'data'    => array_merge(
						$e->error_data,
						array( 'status' => 429 )
					),
				),
				429
			);
			$response->header( 'Retry-After', (string) $e->retry_after );
			return $this->add_no_cache_headers( $response );
		}

		if ( $e instanceof DomainValidationException ) {
			return new \WP_Error(
				$e->error_code,
				$e->getMessage(),
				array_merge(
					$e->error_data,
					array( 'status' => $e->http_status )
				)
			);
		}

		if ( $e instanceof TransientStorageException ) {
			return new \WP_Error(
				'snapsay_storage_unavailable',
				__( 'Media storage is temporarily unavailable. Please retry shortly.', 'snapsay' ),
				array( 'status' => 503 )
			);
		}

		if ( $e instanceof StorageException ) {
			return new \WP_Error(
				'snapsay_storage_error',
				__( 'Failed to persist media file to storage.', 'snapsay' ),
				array( 'status' => 502 )
			);
		}

		return new \WP_Error(
			'snapsay_internal_error',
			__( 'An unexpected server error occurred.', 'snapsay' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Attach strict non-cacheable headers for dynamic upload/config responses.
	 *
	 * @param \WP_REST_Response $response REST response.
	 * @return \WP_REST_Response
	 */
	protected function add_no_cache_headers( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );

		return $response;
	}
}
