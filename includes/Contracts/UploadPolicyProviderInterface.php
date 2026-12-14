<?php
/**
 * Contract for upload policy providers (Settings, PostType, CommentsOpen, Guest, WooCommerce VerifiedOwner, addons).
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface UploadPolicyProviderInterface {

	/**
	 * Unique policy provider identifier.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Evaluation priority (lower runs first).
	 *
	 * @return int
	 */
	public function priority(): int;

	/**
	 * Evaluate upload permission and limits for the given context.
	 *
	 * @param UploadContext $ctx Upload context.
	 * @return PolicyDecision
	 */
	public function evaluate( UploadContext $ctx ): PolicyDecision;
}
