<?php
/**
 * Immutable policy decision returned by policy providers and UploadPolicyEvaluator.
 *
 * @package Snapsay\Policy\DTO
 */

declare(strict_types=1);

namespace Snapsay\Policy\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PolicyDecision {

	public const STATUS_ABSTAIN = 'abstain';
	public const STATUS_ALLOW   = 'allow';
	public const STATUS_DENY    = 'deny';

	/**
	 * Private constructor; use static factories.
	 *
	 * @param string           $status           Decision status.
	 * @param MediaLimits|null $limits           Optional merged limits.
	 * @param bool             $force_moderation Whether comments with media must be held for moderation.
	 * @param string|null      $deny_code        Machine-readable snapsay_* deny code.
	 * @param string|null      $deny_message     Human-readable deny reason.
	 */
	private function __construct(
		public readonly string $status,
		public readonly ?MediaLimits $limits = null,
		public readonly bool $force_moderation = false,
		public readonly ?string $deny_code = null,
		public readonly ?string $deny_message = null
	) {}

	/**
	 * Express no opinion on this context.
	 *
	 * @return self
	 */
	public static function abstain(): self {
		return new self( self::STATUS_ABSTAIN );
	}

	/**
	 * Deny uploads in this context (any deny wins across all providers).
	 *
	 * @param string $code    Machine-readable snapsay_* error code.
	 * @param string $message Human-readable explanation.
	 * @return self
	 */
	public static function deny( string $code, string $message ): self {
		return new self( self::STATUS_DENY, null, false, $code, $message );
	}

	/**
	 * Allow uploads with optional limits and moderation flag.
	 *
	 * @param MediaLimits|null $limits           Optional limits override/cap.
	 * @param bool             $force_moderation Whether to force moderation on claim.
	 * @return self
	 */
	public static function allow( ?MediaLimits $limits = null, bool $force_moderation = false ): self {
		return new self( self::STATUS_ALLOW, $limits, $force_moderation );
	}

	/**
	 * Whether this decision allows uploads.
	 *
	 * @return bool
	 */
	public function is_allowed(): bool {
		return self::STATUS_ALLOW === $this->status;
	}

	/**
	 * Whether this decision explicitly denies uploads.
	 *
	 * @return bool
	 */
	public function is_denied(): bool {
		return self::STATUS_DENY === $this->status;
	}

	/**
	 * Whether this provider abstained.
	 *
	 * @return bool
	 */
	public function is_abstain(): bool {
		return self::STATUS_ABSTAIN === $this->status;
	}
}
