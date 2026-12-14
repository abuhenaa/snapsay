<?php
/**
 * Guest upload policy (D3): guests disabled by default; when enabled, force moderation.
 *
 * @package Snapsay\Policy\Providers
 */

declare(strict_types=1);

namespace Snapsay\Policy\Providers;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\UploadPolicyProviderInterface;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class GuestPolicy implements UploadPolicyProviderInterface {

	/**
	 * Constructor.
	 *
	 * @param SettingsServiceInterface $settings Settings service.
	 */
	public function __construct(
		private readonly SettingsServiceInterface $settings
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'guest';
	}

	/**
	 * {@inheritdoc}
	 */
	public function priority(): int {
		return 40;
	}

	/**
	 * {@inheritdoc}
	 */
	public function evaluate( UploadContext $ctx ): PolicyDecision {
		if ( $ctx->user_id > 0 ) {
			return PolicyDecision::abstain();
		}

		if ( ! (bool) $this->settings->get( 'allow_guests', false ) ) {
			return PolicyDecision::deny(
				'snapsay_login_required',
				__( 'Please log in to attach photos, voice notes, or videos.', 'snapsay' )
			);
		}

		// Guest media uploads always hold the comment for moderation (D3).
		return PolicyDecision::allow( null, true );
	}
}
