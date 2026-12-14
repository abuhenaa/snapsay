<?php
/**
 * Post-type policy ensuring uploads are only permitted on enabled, viewable post types.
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

final class PostTypePolicy implements UploadPolicyProviderInterface {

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
		return 'post_type';
	}

	/**
	 * {@inheritdoc}
	 */
	public function priority(): int {
		return 20;
	}

	/**
	 * {@inheritdoc}
	 */
	public function evaluate( UploadContext $ctx ): PolicyDecision {
		if ( 'post' !== $ctx->context_type ) {
			return PolicyDecision::abstain();
		}

		$post = get_post( $ctx->context_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return PolicyDecision::deny(
				'snapsay_invalid_context',
				__( 'Uploads are not available for this content.', 'snapsay' )
			);
		}

		$enabled = $this->settings->get( 'enabled_post_types', array( 'post', 'page', 'product' ) );
		if ( ! is_array( $enabled ) || ! in_array( $post->post_type, $enabled, true ) ) {
			return PolicyDecision::deny(
				'snapsay_post_type_disabled',
				__( 'Multimedia attachments are not enabled for this content type.', 'snapsay' )
			);
		}

		return PolicyDecision::abstain();
	}
}
