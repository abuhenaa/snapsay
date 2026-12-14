<?php
/**
 * Domain-separated HMAC-SHA256 token service (upload_ticket, session_token, claim_token, stream_sig).
 *
 * @package Snapsay\Upload
 */

declare(strict_types=1);

namespace Snapsay\Upload;

use Snapsay\Core\Exceptions\InvalidTokenException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TokenService {

	private const PURPOSE_UPLOAD_TICKET = 'upload_ticket';
	private const PURPOSE_CLAIM_TOKEN   = 'claim_token';
	private const PURPOSE_STREAM_SIG    = 'stream_sig';

	/**
	 * Create a stateless signed upload_ticket bound to context and owner.
	 *
	 * @param string $context_type  Context type ('post').
	 * @param int    $context_id    Context ID.
	 * @param string $owner_binding Canonical owner binding ('u:{id}' or 'g:{hash}').
	 * @param int    $ttl_seconds   Token TTL in seconds (default 7200).
	 * @return string
	 */
	public function create_upload_ticket(
		string $context_type,
		int $context_id,
		string $owner_binding,
		int $ttl_seconds = 7200
	): string {
		return $this->sign_payload(
			self::PURPOSE_UPLOAD_TICKET,
			array(
				'v'   => 1,
				'ct'  => $context_type,
				'ci'  => $context_id,
				'ob'  => $owner_binding,
				'exp' => time() + max( 60, $ttl_seconds ),
			)
		);
	}

	/**
	 * Verify an upload_ticket against expected context and owner binding.
	 *
	 * @param string $token                  Signed upload_ticket token.
	 * @param string $expected_context_type  Expected context type.
	 * @param int    $expected_context_id    Expected context ID.
	 * @param string $expected_owner_binding Expected owner binding string.
	 * @return void
	 *
	 * @throws InvalidTokenException When missing, malformed, expired, or mismatched.
	 */
	public function verify_upload_ticket(
		string $token,
		string $expected_context_type,
		int $expected_context_id,
		string $expected_owner_binding
	): void {
		$payload = $this->verify_payload( self::PURPOSE_UPLOAD_TICKET, $token );

		if (
			( $payload['ct'] ?? '' ) !== $expected_context_type
			|| (int) ( $payload['ci'] ?? 0 ) !== $expected_context_id
			|| ! hash_equals( $expected_owner_binding, (string) ( $payload['ob'] ?? '' ) )
		) {
			throw new InvalidTokenException( 'snapsay_invalid_upload_ticket', esc_html__( 'Upload ticket does not match this session.', 'snapsay' ), 403 );
		}
	}

	/**
	 * Generate a cryptographically random 64-hex session token.
	 *
	 * @return string
	 */
	public function generate_session_token(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Hash a raw session token for storage in snapsay_upload_sessions.token_hash.
	 *
	 * @param string $raw_token Raw 64-hex session token.
	 * @return string SHA-256 hex digest.
	 */
	public function hash_session_token( string $raw_token ): string {
		return hash( 'sha256', $raw_token );
	}

	/**
	 * Constant-time check of a presented session token against stored token_hash.
	 *
	 * @param string $raw_token   Token from X-Snapsay-Session-Token header.
	 * @param string $stored_hash Stored SHA-256 hash.
	 * @return bool
	 */
	public function verify_session_token( string $raw_token, string $stored_hash ): bool {
		if ( '' === $raw_token || '' === $stored_hash ) {
			return false;
		}

		return hash_equals( $stored_hash, $this->hash_session_token( $raw_token ) );
	}

	/**
	 * Create a signed claim_token proving ownership & context for a staged media item.
	 *
	 * @param string $uuid          Staged media UUID.
	 * @param string $context_type  Context type.
	 * @param int    $context_id    Context ID.
	 * @param string $owner_binding Canonical owner binding.
	 * @param int    $ttl_seconds   Token TTL in seconds.
	 * @return string
	 */
	public function create_claim_token(
		string $uuid,
		string $context_type,
		int $context_id,
		string $owner_binding,
		int $ttl_seconds = 7200
	): string {
		return $this->sign_payload(
			self::PURPOSE_CLAIM_TOKEN,
			array(
				'v'    => 1,
				'uuid' => $uuid,
				'ct'   => $context_type,
				'ci'   => $context_id,
				'ob'   => $owner_binding,
				'exp'  => time() + max( 60, $ttl_seconds ),
			)
		);
	}

	/**
	 * Verify a claim_token and return its validated claims.
	 *
	 * @param string      $token                  Signed claim_token.
	 * @param string|null $expected_owner_binding Optional expected owner binding.
	 * @return array{uuid: string, context_type: string, context_id: int, owner_binding: string, exp: int}
	 *
	 * @throws InvalidTokenException When invalid, expired, or owner mismatches.
	 */
	public function verify_claim_token( string $token, ?string $expected_owner_binding = null ): array {
		$payload = $this->verify_payload( self::PURPOSE_CLAIM_TOKEN, $token );

		$uuid         = (string) ( $payload['uuid'] ?? '' );
		$context_type = (string) ( $payload['ct'] ?? '' );
		$context_id   = (int) ( $payload['ci'] ?? 0 );
		$owner        = (string) ( $payload['ob'] ?? '' );
		$exp          = (int) ( $payload['exp'] ?? 0 );

		if ( '' === $uuid || '' === $context_type || $context_id <= 0 || '' === $owner ) {
			throw new InvalidTokenException( 'snapsay_invalid_claim_token', esc_html__( 'Claim token is malformed.', 'snapsay' ), 403 );
		}

		if ( null !== $expected_owner_binding && ! hash_equals( $expected_owner_binding, $owner ) ) {
			throw new InvalidTokenException( 'snapsay_invalid_claim_token', esc_html__( 'Claim token owner mismatch.', 'snapsay' ), 403 );
		}

		return array(
			'uuid'          => $uuid,
			'context_type'  => $context_type,
			'context_id'    => $context_id,
			'owner_binding' => $owner,
			'exp'           => $exp,
		);
	}

	/**
	 * Compute HMAC-SHA256 signature for private media streaming URLs.
	 *
	 * @param string $uuid    Media UUID.
	 * @param string $variant Variant key ('original', 'thumb_sm', etc.).
	 * @param string $subject Owner binding ('u:{id}' / 'g:{hash}') or 'mod'.
	 * @param int    $exp     Unix expiry timestamp.
	 * @return string Hex HMAC signature.
	 */
	public function create_stream_signature( string $uuid, string $variant, string $subject, int $exp ): string {
		$message = implode( '|', array( $uuid, $variant, $subject, (string) $exp ) );
		return hash_hmac( 'sha256', $message, $this->derive_key( self::PURPOSE_STREAM_SIG ) );
	}

	/**
	 * Verify a stream URL signature against one or more permitted subjects.
	 *
	 * @param string             $uuid             Media UUID.
	 * @param string             $variant          Variant key.
	 * @param int                $exp              Unix expiry timestamp.
	 * @param string             $sig              Presented hex signature.
	 * @param array<int, string> $allowed_subjects Candidate subjects (e.g., [$owner_binding, 'mod']).
	 * @return bool
	 */
	public function verify_stream_signature(
		string $uuid,
		string $variant,
		int $exp,
		string $sig,
		array $allowed_subjects
	): bool {
		if ( '' === $sig || $exp < time() ) {
			return false;
		}

		foreach ( $allowed_subjects as $subject ) {
			if ( '' === $subject ) {
				continue;
			}
			$expected = $this->create_stream_signature( $uuid, $variant, $subject, $exp );
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Encode and sign a JSON payload with a domain-separated key.
	 *
	 * @param string               $purpose Domain separation purpose string.
	 * @param array<string, mixed> $payload Payload data (must include 'exp').
	 * @return string
	 */
	private function sign_payload( string $purpose, array $payload ): string {
		$json = wp_json_encode( $payload );
		if ( false === $json ) {
			throw new \RuntimeException( 'Snapsay: Failed to encode token payload.' );
		}

		$encoded = $this->base64url_encode( $json );
		$sig     = hash_hmac( 'sha256', $encoded, $this->derive_key( $purpose ) );

		return $encoded . '.' . $sig;
	}

	/**
	 * Verify signature and expiry of a domain-separated signed payload token.
	 *
	 * @param string $purpose Domain separation purpose string.
	 * @param string $token   Token string "<b64>.<hex>".
	 * @return array<string, mixed>
	 *
	 * @throws InvalidTokenException On invalid format, signature mismatch, or expiration.
	 */
	private function verify_payload( string $purpose, string $token ): array {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			throw new InvalidTokenException( 'snapsay_invalid_token', esc_html__( 'Invalid token format.', 'snapsay' ), 403 );
		}

		$expected_sig = hash_hmac( 'sha256', $parts[0], $this->derive_key( $purpose ) );
		if ( ! hash_equals( $expected_sig, $parts[1] ) ) {
			throw new InvalidTokenException( 'snapsay_invalid_token', esc_html__( 'Invalid token signature.', 'snapsay' ), 403 );
		}

		$raw_json = $this->base64url_decode( $parts[0] );
		if ( false === $raw_json ) {
			throw new InvalidTokenException( 'snapsay_invalid_token', esc_html__( 'Corrupted token payload.', 'snapsay' ), 403 );
		}

		$payload = json_decode( $raw_json, true );
		if ( ! is_array( $payload ) ) {
			throw new InvalidTokenException( 'snapsay_invalid_token', esc_html__( 'Malformed token payload.', 'snapsay' ), 403 );
		}

		$exp = isset( $payload['exp'] ) ? (int) $payload['exp'] : 0;
		if ( $exp < time() ) {
			throw new InvalidTokenException( 'snapsay_token_expired', esc_html__( 'Token has expired. Please reload and try again.', 'snapsay' ), 403 );
		}

		return $payload;
	}

	/**
	 * Derive a domain-separated signing key from WordPress auth salt.
	 *
	 * @param string $purpose Key purpose string.
	 * @return string
	 */
	private function derive_key( string $purpose ): string {
		return hash_hmac( 'sha256', 'snapsay:' . $purpose, wp_salt( 'auth' ) );
	}

	/**
	 * URL-safe Base64 encode without padding.
	 *
	 * @param string $data Raw bytes.
	 * @return string
	 */
	private function base64url_encode( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * URL-safe Base64 decode.
	 *
	 * @param string $data Encoded string.
	 * @return string|false
	 */
	private function base64url_decode( string $data ): string|false {
		$remainder = strlen( $data ) % 4;
		if ( $remainder > 0 ) {
			$data .= str_repeat( '=', 4 - $remainder );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return base64_decode( strtr( $data, '-_', '+/' ), true );
	}
}
