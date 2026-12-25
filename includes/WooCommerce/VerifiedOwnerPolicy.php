<?php
/**
 * WooCommerce Verified Owner upload policy for product reviews.
 *
 * When woo_verified_owners_only is enabled, requires customer login and a verified purchase
 * of the target product (avoids guest email-enumeration oracles).
 *
 * @package Snapsay\WooCommerce
 */

declare(strict_types=1);

namespace Snapsay\WooCommerce;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\UploadPolicyProviderInterface;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VerifiedOwnerPolicy implements UploadPolicyProviderInterface {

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
		return 'woo_verified_owner';
	}

	/**
	 * {@inheritdoc}
	 */
	public function priority(): int {
		return 35;
	}

	/**
	 * {@inheritdoc}
	 */
	public function evaluate( UploadContext $ctx ): PolicyDecision {
		if ( 'post' !== $ctx->context_type || ! (bool) $this->settings->get( 'woo_verified_owners_only', false ) ) {
			return PolicyDecision::abstain();
		}

		if ( 'product' !== get_post_type( $ctx->context_id ) ) {
			return PolicyDecision::abstain();
		}

		if ( $ctx->user_id <= 0 ) {
			return PolicyDecision::deny(
				'snapsay_verified_owner_required',
				__( 'Only verified buyers can attach media to reviews. Please log in to verify your purchase.', 'snapsay' )
			);
		}

		if ( ! function_exists( 'wc_customer_bought_product' ) || ! wc_customer_bought_product( '', $ctx->user_id, $ctx->context_id ) ) {
			return PolicyDecision::deny(
				'snapsay_verified_owner_required',
				__( 'Only verified buyers can attach media to reviews.', 'snapsay' )
			);
		}

		return PolicyDecision::abstain();
	}
}
