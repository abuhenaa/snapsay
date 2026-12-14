<?php
/**
 * Short-lived HMAC-signed private stream URL builder and verifier.
 *
 * @package Snapsay\Delivery
 */

declare(strict_types=1);

namespace Snapsay\Delivery;

use Snapsay\Media\DTO\MediaView;
use Snapsay\Upload\TokenService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SignedUrlService {

	public const DEFAULT_TTL = 900; // 15 minutes.

	/**
	 * Constructor.
	 *
	 * @param TokenService $tokens HMAC token service.
	 */
	public function __construct(
		private readonly TokenService $tokens
	) {}

	/**
	 * Generate a short-lived signed REST stream URL for a private media item or variant.
	 *
	 * @param MediaView   $media       Target media item.
	 * @param string      $variant     Variant key ('original', 'thumb_sm', 'thumb_md', 'poster').
	 * @param string|null $subject     Optional explicit subject ('mod' or owner binding). Defaults to media owner.
	 * @param int         $ttl_seconds Signature TTL in seconds (default 900).
	 * @return string
	 */
	public function sign_stream_url(
		MediaView $media,
		string $variant = 'original',
		?string $subject = null,
		int $ttl_seconds = self::DEFAULT_TTL
	): string {
		$exp     = time() + max( 60, $ttl_seconds );
		$binding = $subject ?? $this->owner_binding_for( $media );
		$sig     = $this->tokens->create_stream_signature( $media->uuid, $variant, $binding, $exp );

		$base = rest_url( sprintf( 'snapsay/v1/media/%s/stream', rawurlencode( $media->uuid ) ) );

		return add_query_arg(
			array(
				'variant' => $variant,
				'exp'     => $exp,
				'sig'     => $sig,
			),
			$base
		);
	}

	/**
	 * Verify a stream URL signature against either the media owner binding or moderator subject.
	 *
	 * @param MediaView $media   Target media item.
	 * @param string    $variant Requested variant key.
	 * @param int       $exp     Expiry timestamp from query param.
	 * @param string    $sig     HMAC hex signature from query param.
	 * @return bool
	 */
	public function verify_stream_request( MediaView $media, string $variant, int $exp, string $sig ): bool {
		$subjects = array( 'mod' );
		$owner    = $this->owner_binding_for( $media );
		if ( '' !== $owner ) {
			$subjects[] = $owner;
		}

		return $this->tokens->verify_stream_signature( $media->uuid, $variant, $exp, $sig, $subjects );
	}

	/**
	 * Derive canonical owner binding string from a MediaView row.
	 *
	 * @param MediaView $media Media item.
	 * @return string
	 */
	private function owner_binding_for( MediaView $media ): string {
		if ( $media->owner_user_id > 0 ) {
			return 'u:' . $media->owner_user_id;
		}

		if ( null !== $media->owner_guest_hash && '' !== $media->owner_guest_hash ) {
			return 'g:' . $media->owner_guest_hash;
		}

		return '';
	}
}
