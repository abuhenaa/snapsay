<?php
/**
 * Guest cookie (snapsay_gid) & salted IP/guest identity resolver.
 *
 * Raw guest cookie values and raw IP addresses are never persisted to the database or logs.
 *
 * @package Snapsay\Upload
 */

declare(strict_types=1);

namespace Snapsay\Upload;

use Snapsay\Media\DTO\OwnerIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GuestIdentity {

	public const COOKIE_NAME = 'snapsay_gid';
	public const COOKIE_TTL  = 604800; // 7 days.

	/**
	 * In-request cached issued guest hash (when cookie was just generated on this request).
	 *
	 * @var string|null
	 */
	private ?string $issued_guest_hash = null;

	/**
	 * Resolve current owner identity (logged-in user or existing guest cookie).
	 *
	 * @param bool $issue_if_missing Whether to issue a new HttpOnly guest cookie if logged out and absent.
	 * @return OwnerIdentity
	 */
	public function current( bool $issue_if_missing = false ): OwnerIdentity {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			return new OwnerIdentity( $user_id, null );
		}

		if ( null !== $this->issued_guest_hash ) {
			return new OwnerIdentity( 0, $this->issued_guest_hash );
		}

		$raw_gid = $this->read_cookie();
		if ( null !== $raw_gid ) {
			return new OwnerIdentity( 0, $this->hash_guest_id( $raw_gid ) );
		}

		if ( ! $issue_if_missing ) {
			return new OwnerIdentity( 0, null );
		}

		$new_gid                 = bin2hex( random_bytes( 32 ) );
		$this->issued_guest_hash = $this->hash_guest_id( $new_gid );
		$this->set_cookie( $new_gid );

		return new OwnerIdentity( 0, $this->issued_guest_hash );
	}

	/**
	 * Hash a raw guest cookie value via HMAC-SHA256 using WP auth salt.
	 *
	 * @param string $raw_gid 64-char hex guest identifier.
	 * @return string 64-char hex HMAC digest.
	 */
	public function hash_guest_id( string $raw_gid ): string {
		return hash_hmac( 'sha256', $raw_gid, wp_salt( 'auth' ) );
	}

	/**
	 * Return salted HMAC-SHA256 hash of the current request's client IP address.
	 *
	 * @return string 64-char hex digest.
	 */
	public function ip_hash(): string {
		$raw_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		$ip     = (string) apply_filters( 'snapsay_client_ip', $raw_ip );

		return hash_hmac( 'sha256', '' !== $ip ? $ip : '0.0.0.0', wp_salt( 'auth' ) );
	}

	/**
	 * Read and validate existing snapsay_gid cookie (64-char lowercase hex).
	 *
	 * @return string|null
	 */
	private function read_cookie(): ?string {
		if ( ! isset( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return null;
		}

		$value = sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE_NAME ] ) );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Emit HttpOnly SameSite=Lax guest cookie when headers have not yet been sent.
	 *
	 * @param string $raw_gid Newly generated 64-char hex guest ID.
	 * @return void
	 */
	private function set_cookie( string $raw_gid ): void {
		if ( headers_sent() ) {
			return;
		}

		$path = defined( 'COOKIEPATH' ) && is_string( COOKIEPATH ) && '' !== COOKIEPATH ? COOKIEPATH : '/';

		setcookie(
			self::COOKIE_NAME,
			$raw_gid,
			array(
				'expires'  => time() + self::COOKIE_TTL,
				'path'     => $path,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
}
