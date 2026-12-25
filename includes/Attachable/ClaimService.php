<?php
/**
 * Validates claim tokens and atomically attaches staged media to an attachable.
 *
 * @package Snapsay\Attachable
 */

declare(strict_types=1);

namespace Snapsay\Attachable;

use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Attachable\DTO\ClaimBatch;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\MediaLifecycleServiceInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Exceptions\InvalidTokenException;
use Snapsay\Core\Exceptions\PolicyDeniedException;
use Snapsay\Core\Hooks;
use Snapsay\Media\DTO\ClaimItem;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Media\MediaRepository;
use Snapsay\Policy\DTO\UploadContext;
use Snapsay\Policy\UploadPolicyEvaluator;
use Snapsay\Upload\TokenService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ClaimService {

	private const MAX_ALT_TEXT_LENGTH = 500;

	/**
	 * Constructor.
	 *
	 * @param MediaRepository                $media     Media repository.
	 * @param TokenService                   $tokens    HMAC token service.
	 * @param UploadPolicyEvaluator          $policy    Policy evaluator.
	 * @param TransactionManagerInterface    $tx        Transaction manager.
	 * @param EventLoggerInterface           $events    Audit logger.
	 * @param MediaLifecycleServiceInterface $lifecycle Lifecycle service.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly TokenService $tokens,
		private readonly UploadPolicyEvaluator $policy,
		private readonly TransactionManagerInterface $tx,
		private readonly EventLoggerInterface $events,
		private readonly MediaLifecycleServiceInterface $lifecycle
	) {}

	/**
	 * Validate submitted tokens before the attachable exists.
	 *
	 * Verifies signature, expiry, owner binding, context, staged state, per-comment counts and policy.
	 * Returns null when no tokens were submitted.
	 *
	 * @param mixed         $raw_tokens   Decoded snapsay_tokens payload (list of {token, alt_text?, sort_order?}).
	 * @param OwnerIdentity $owner        Current owner identity.
	 * @param string        $context_type Context type ('post').
	 * @param int           $context_id   Context ID.
	 * @return ClaimBatch|null
	 *
	 * @throws DomainValidationException On any invalid, expired, foreign, or over-limit token.
	 * @throws InvalidTokenException     On bad token signature or owner mismatch.
	 * @throws PolicyDeniedException     When policy now denies the upload.
	 */
	public function prepare( mixed $raw_tokens, OwnerIdentity $owner, string $context_type, int $context_id ): ?ClaimBatch {
		if ( ! is_array( $raw_tokens ) || array() === $raw_tokens ) {
			return null;
		}

		$config_ctx = new UploadContext( $owner->user_id, $owner->guest_hash, $context_type, $context_id, null, null, null, 'claim' );
		$config     = $this->policy->evaluate( $config_ctx );
		$this->assert_allowed( $config );
		$limits = $config->limits;

		$max_total = null !== $limits ? $limits->max_total_items : 6;
		if ( count( $raw_tokens ) > $max_total ) {
			throw new DomainValidationException(
				'snapsay_too_many_items',
				esc_html__( 'Too many attachments for one comment.', 'snapsay' ),
				422,
				array( 'max_total_items' => absint( $max_total ) )
			);
		}

		$now         = gmdate( 'Y-m-d H:i:s' );
		$seen        = array();
		$items       = array();
		$counts      = array(
			'image'     => 0,
			'recording' => 0,
		);
		$force_moder = $config->force_moderation;
		$position    = 0;

		foreach ( $raw_tokens as $entry ) {
			$token = is_array( $entry ) ? (string) ( $entry['token'] ?? '' ) : '';
			if ( '' === $token ) {
				throw new DomainValidationException( 'snapsay_invalid_claim_token', esc_html__( 'Attachment token is missing.', 'snapsay' ), 422 );
			}

			$claims = $this->tokens->verify_claim_token( $token, $owner->binding_key() );
			if ( $claims['context_type'] !== $context_type || $claims['context_id'] !== $context_id ) {
				throw new InvalidTokenException( 'snapsay_claim_context_mismatch', esc_html__( 'Attachment belongs to different content.', 'snapsay' ), 403 );
			}

			if ( isset( $seen[ $claims['uuid'] ] ) ) {
				throw new DomainValidationException( 'snapsay_duplicate_attachment', esc_html__( 'The same attachment was submitted twice.', 'snapsay' ), 422 );
			}
			$seen[ $claims['uuid'] ] = true;

			$media = $this->media->find_by_uuid( $claims['uuid'] );
			$this->assert_claimable( $media, $owner, $context_type, $context_id, $now );
			/** @var MediaView $media */

			if ( 'image' === $media->kind ) {
				++$counts['image'];
			} else {
				++$counts['recording'];
			}

			$decision = $this->policy->evaluate(
				new UploadContext( $owner->user_id, $owner->guest_hash, $context_type, $context_id, $media->kind, $media->size_bytes, $media->duration_ms, 'claim', $media->source )
			);
			$this->assert_allowed( $decision );
			$force_moder = $force_moder || $decision->force_moderation;

			$alt = isset( $entry['alt_text'] ) && is_string( $entry['alt_text'] )
				? $this->clean_alt( $entry['alt_text'] )
				: null;

			$order = isset( $entry['sort_order'] ) && is_numeric( $entry['sort_order'] )
				? max( 0, min( 65535, (int) $entry['sort_order'] ) )
				: $position;

			$items[] = new ClaimItem( $media->id, $order, $alt );
			++$position;
		}

		if ( null !== $limits ) {
			if ( $counts['image'] > $limits->max_images ) {
				throw new DomainValidationException( 'snapsay_too_many_images', esc_html__( 'Too many photos attached.', 'snapsay' ), 422, array( 'max_images' => absint( $limits->max_images ) ) );
			}
			if ( $counts['recording'] > $limits->max_recordings_per_comment ) {
				throw new DomainValidationException( 'snapsay_too_many_recordings', esc_html__( 'Too many audio or video recordings attached.', 'snapsay' ), 422, array( 'max_recordings' => absint( $limits->max_recordings_per_comment ) ) );
			}
		}

		return new ClaimBatch( $items, $owner, $context_type, $context_id, $force_moder );
	}

	/**
	 * Atomically attach a prepared batch to a newly created attachable.
	 *
	 * @param ClaimBatch    $batch Prepared batch.
	 * @param AttachableRef $ref   Target attachable.
	 * @return void
	 *
	 * @throws DomainValidationException With HTTP 409 when any item was already claimed or expired (all rolled back).
	 */
	public function claim( ClaimBatch $batch, AttachableRef $ref ): void {
		$expected = count( $batch->items );

		try {
			$this->tx->run(
				function () use ( $batch, $ref, $expected ): void {
					$claimed = $this->media->claim( $batch->items, $ref, $batch->owner );
					if ( $claimed !== $expected ) {
						throw new DomainValidationException(
							'snapsay_claim_conflict',
							esc_html__( 'An attachment was already submitted or has expired. Please re-add it and try again.', 'snapsay' ),
							409
						);
					}

					$actor = $batch->owner->user_id > 0 ? 'user' : 'guest';
					foreach ( $batch->items as $item ) {
						$this->events->log(
							'media',
							$item->media_id,
							'attached',
							$actor,
							$batch->owner->user_id,
							array(
								'attachable_type' => $ref->type,
								'attachable_id'   => $ref->id,
							)
						);
					}

					$this->tx->post_commit()->defer(
						function () use ( $ref ): void {
							$attached = $this->media->find_for_attachable( $ref->type, $ref->id );
							$this->lifecycle->attachable_changed( $ref->type, $ref->id );
							do_action( Hooks::MEDIA_ATTACHED, $attached, $ref );
						}
					);
				}
			);
		} catch ( DomainValidationException $e ) {
			if ( 'snapsay_claim_conflict' === $e->error_code && array() !== $batch->items ) {
				$this->events->log(
					'media',
					$batch->items[0]->media_id,
					'claim_mismatch',
					$batch->owner->user_id > 0 ? 'user' : 'guest',
					$batch->owner->user_id,
					array(
						'attachable_type' => $ref->type,
						'attachable_id'   => $ref->id,
					)
				);
			}
			throw $e;
		}
	}

	/**
	 * Assert a staged media row can be claimed by this owner in this context.
	 *
	 * @param MediaView|null $media        Media row.
	 * @param OwnerIdentity  $owner        Claiming owner.
	 * @param string         $context_type Context type.
	 * @param int            $context_id   Context ID.
	 * @param string         $now          Current UTC datetime.
	 * @return void
	 *
	 * @throws DomainValidationException When media cannot be claimed.
	 */
	private function assert_claimable( ?MediaView $media, OwnerIdentity $owner, string $context_type, int $context_id, string $now ): void {
		$unavailable = new DomainValidationException(
			'snapsay_attachment_unavailable',
			esc_html__( 'An attachment expired or was already submitted. Please re-add it and try again.', 'snapsay' ),
			409
		);

		if ( null === $media || 'staged' !== $media->status || null === $media->expires_at || $media->expires_at <= $now ) {
			throw $unavailable;
		}

		if ( $media->context_type !== $context_type || $media->context_id !== $context_id ) {
			throw new InvalidTokenException( 'snapsay_claim_context_mismatch', esc_html__( 'Attachment belongs to different content.', 'snapsay' ), 403 );
		}

		$owned = $owner->user_id > 0
			? $media->owner_user_id === $owner->user_id
			: ( 0 === $media->owner_user_id && null !== $owner->guest_hash && null !== $media->owner_guest_hash && hash_equals( $media->owner_guest_hash, $owner->guest_hash ) );

		if ( ! $owned ) {
			throw new InvalidTokenException( 'snapsay_claim_owner_mismatch', esc_html__( 'Attachment belongs to another user.', 'snapsay' ), 403 );
		}
	}

	/**
	 * Throw when a policy decision denies the claim.
	 *
	 * @param \Snapsay\Policy\DTO\PolicyDecision $decision Decision.
	 * @return void
	 *
	 * @throws PolicyDeniedException When denied.
	 */
	private function assert_allowed( \Snapsay\Policy\DTO\PolicyDecision $decision ): void {
		if ( $decision->is_denied() ) {
			throw new PolicyDeniedException(
				esc_html( $decision->deny_code ?? 'snapsay_policy_denied' ),
				esc_html( $decision->deny_message ?? __( 'Attachments are not allowed here.', 'snapsay' ) )
			);
		}
	}

	/**
	 * Sanitize alt text (max 500 chars).
	 *
	 * @param string $raw Raw alt text.
	 * @return string
	 */
	private function clean_alt( string $raw ): string {
		$clean = sanitize_text_field( $raw );

		return function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, self::MAX_ALT_TEXT_LENGTH ) : substr( $clean, 0, self::MAX_ALT_TEXT_LENGTH );
	}
}
