<?php
/**
 * Immutable owner identity value object (registered user or hashed guest cookie).
 *
 * @package Snapsay\Media\DTO
 */

declare(strict_types=1);

namespace Snapsay\Media\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OwnerIdentity {

	/**
	 * Constructor.
	 *
	 * @param int         $user_id    WP user ID (0 if guest).
	 * @param string|null $guest_hash HMAC-SHA256 guest cookie hash (null if logged-in user).
	 */
	public function __construct(
		public readonly int $user_id,
		public readonly ?string $guest_hash
	) {}

	/**
	 * Canonical owner binding string for HMAC tokens.
	 *
	 * @return string
	 */
	public function binding_key(): string {
		if ( $this->user_id > 0 ) {
			return 'u:' . $this->user_id;
		}

		return 'g:' . ( $this->guest_hash ?? '' );
	}
}
