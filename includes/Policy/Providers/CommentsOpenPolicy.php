<?php
/**
 * Comments-open policy denying uploads on posts with closed comments.
 *
 * @package Snapsay\Policy\Providers
 */

declare(strict_types=1);

namespace Snapsay\Policy\Providers;

use Snapsay\Contracts\UploadPolicyProviderInterface;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CommentsOpenPolicy implements UploadPolicyProviderInterface {

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'comments_open';
	}

	/**
	 * {@inheritdoc}
	 */
	public function priority(): int {
		return 30;
	}

	/**
	 * {@inheritdoc}
	 */
	public function evaluate( UploadContext $ctx ): PolicyDecision {
		if ( 'post' !== $ctx->context_type ) {
			return PolicyDecision::abstain();
		}

		if ( ! comments_open( $ctx->context_id ) ) {
			return PolicyDecision::deny(
				'snapsay_comments_closed',
				__( 'Comments are closed for this item.', 'snapsay' )
			);
		}

		return PolicyDecision::abstain();
	}
}
