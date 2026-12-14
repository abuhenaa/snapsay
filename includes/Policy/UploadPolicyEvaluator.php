<?php
/**
 * Upload policy evaluator combining registered UploadPolicyProviderInterface providers.
 *
 * Combination rules:
 *  - Providers execute in ascending priority() order.
 *  - Any explicit deny wins immediately.
 *  - Limits merge by taking the minimum per field (logical AND for booleans).
 *  - force_moderation is OR'ed across all allowing providers.
 *  - If every provider abstains, the final decision is a deny (fail-closed).
 *
 * @package Snapsay\Policy
 */

declare(strict_types=1);

namespace Snapsay\Policy;

use Snapsay\Contracts\UploadPolicyProviderInterface;
use Snapsay\Core\Hooks;
use Snapsay\Policy\DTO\MediaLimits;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UploadPolicyEvaluator {

	private const DURATION_GRACE_MS = 2000;

	/**
	 * Registered providers keyed by provider ID.
	 *
	 * @var array<string, UploadPolicyProviderInterface>
	 */
	private array $providers = array();

	/**
	 * Register a policy provider.
	 *
	 * @param UploadPolicyProviderInterface $provider Policy provider instance.
	 * @return void
	 */
	public function register( UploadPolicyProviderInterface $provider ): void {
		$this->providers[ $provider->id() ] = $provider;
	}

	/**
	 * Return all registered providers sorted by priority (ascending).
	 *
	 * @return array<int, UploadPolicyProviderInterface>
	 */
	public function providers(): array {
		$list = array_values( $this->providers );
		usort(
			$list,
			static fn( UploadPolicyProviderInterface $a, UploadPolicyProviderInterface $b ): int => $a->priority() <=> $b->priority()
		);

		return $list;
	}

	/**
	 * Evaluate all providers for the given upload context.
	 *
	 * @param UploadContext $ctx Upload context.
	 * @return PolicyDecision
	 */
	public function evaluate( UploadContext $ctx ): PolicyDecision {
		$has_allow        = false;
		$merged_limits    = null;
		$force_moderation = false;

		foreach ( $this->providers() as $provider ) {
			$decision = $provider->evaluate( $ctx );

			if ( $decision->is_denied() ) {
				return $decision;
			}

			if ( $decision->is_abstain() ) {
				continue;
			}

			$has_allow        = true;
			$force_moderation = $force_moderation || $decision->force_moderation;

			if ( null !== $decision->limits ) {
				$merged_limits = null === $merged_limits
					? $decision->limits
					: $merged_limits->merge_min( $decision->limits );
			}
		}

		if ( ! $has_allow ) {
			return PolicyDecision::deny(
				'snapsay_policy_denied',
				__( 'Media uploads are not allowed in this context.', 'snapsay' )
			);
		}

		$effective_limits = $merged_limits ?? new MediaLimits();
		$filtered_limits  = apply_filters( Hooks::MEDIA_LIMITS, $effective_limits, $ctx );
		if ( $filtered_limits instanceof MediaLimits ) {
			$effective_limits = $filtered_limits;
		}

		// Enforce merged limits against concrete kind/size/duration when specified.
		if ( null !== $ctx->kind ) {
			if ( ! $effective_limits->is_kind_enabled( $ctx->kind, $ctx->source ) ) {
				return PolicyDecision::deny(
					'snapsay_kind_disabled',
					__( 'This media type is disabled for this form.', 'snapsay' )
				);
			}

			$max_bytes = $effective_limits->max_bytes_for( $ctx->kind );
			if ( null !== $ctx->declared_size && $ctx->declared_size > $max_bytes ) {
				return PolicyDecision::deny(
					'snapsay_file_too_large',
					__( 'File exceeds the maximum allowed size for this site.', 'snapsay' )
				);
			}

			$max_duration = $effective_limits->max_duration_for( $ctx->kind );
			if ( null !== $max_duration && null !== $ctx->duration_ms && $ctx->duration_ms > ( $max_duration + self::DURATION_GRACE_MS ) ) {
				return PolicyDecision::deny(
					'snapsay_duration_exceeded',
					__( 'Media duration exceeds the maximum allowed length.', 'snapsay' )
				);
			}
		}

		return PolicyDecision::allow( $effective_limits, $force_moderation );
	}
}
