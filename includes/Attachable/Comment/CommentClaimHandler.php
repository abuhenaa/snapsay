<?php
/**
 * Hooks the WordPress comment pipeline (classic POST and REST) to validate tokens and claim staged media.
 *
 * @package Snapsay\Attachable\Comment
 */

declare(strict_types=1);

namespace Snapsay\Attachable\Comment;

use Snapsay\Attachable\ClaimService;
use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Attachable\DTO\ClaimBatch;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Hooks;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Upload\GuestIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CommentClaimHandler {

	public const META_KINDS = '_snapsay_media_kinds';

	private const MAX_PAYLOAD_BYTES = 16384;
	private const KIND_BITS         = array(
		'image' => 1,
		'audio' => 2,
		'video' => 4,
	);

	/**
	 * Tokens supplied by a REST request (null = read the classic POST field).
	 *
	 * @var mixed
	 */
	private mixed $rest_tokens = null;

	/**
	 * Whether $rest_tokens was explicitly set for this request.
	 *
	 * @var bool
	 */
	private bool $has_rest_tokens = false;

	/**
	 * Claim error deferred to rest_request_after_callbacks when a REST claim fails.
	 *
	 * @var \WP_Error|null
	 */
	private ?\WP_Error $rest_error = null;

	/**
	 * Memoized validated batch for this request.
	 *
	 * @var array{key: string, batch: ClaimBatch|null}|null
	 */
	private ?array $memo = null;

	/**
	 * Constructor.
	 *
	 * @param ClaimService             $claims       Claim service.
	 * @param CommentAttachable        $attachable   Comment attachable.
	 * @param GuestIdentity            $identity     Owner identity resolver.
	 * @param SettingsServiceInterface $settings     Settings service.
	 * @param CapabilityManager        $capabilities Moderation capability checker.
	 */
	public function __construct(
		private readonly ClaimService $claims,
		private readonly CommentAttachable $attachable,
		private readonly GuestIdentity $identity,
		private readonly SettingsServiceInterface $settings,
		private readonly CapabilityManager $capabilities
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'capture_rest_tokens' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'finalize_rest_request' ), 10, 3 );
		add_filter( 'rest_pre_insert_comment', array( $this, 'validate_rest_comment' ), 10, 2 );
		add_filter( 'allow_empty_comment', array( $this, 'allow_empty_comment' ), 10, 2 );
		add_filter( 'duplicate_comment_id', array( $this, 'skip_duplicate_check' ), 10, 2 );
		add_filter( 'preprocess_comment', array( $this, 'preprocess_comment' ) );
		add_filter( 'pre_comment_approved', array( $this, 'force_moderation' ), 10, 2 );
		add_action( 'comment_post', array( $this, 'claim_on_comment_post' ), 10, 1 );
		add_action( Hooks::MEDIA_ATTACHED, array( $this, 'write_media_kinds' ), 10, 2 );
	}

	/**
	 * Remember snapsay_tokens from a REST comment-create request before WordPress checks for empty content.
	 *
	 * @param mixed                                  $response Current response.
	 * @param array<string, mixed>                   $handler  Route handler.
	 * @param \WP_REST_Request<array<string, mixed>> $request  REST request.
	 * @return mixed
	 */
	public function capture_rest_tokens( mixed $response, array $handler, \WP_REST_Request $request ): mixed {
		unset( $handler );

		if ( 'POST' === $request->get_method() && '/wp/v2/comments' === $request->get_route() ) {
			$this->rest_tokens     = $request->get_param( 'snapsay_tokens' );
			$this->has_rest_tokens = true;
			$this->rest_error      = null;
			$this->memo            = null;
		}

		return $response;
	}

	/**
	 * Clear per-request REST token state and surface any claim conflict as a JSON WP_Error.
	 *
	 * @param mixed                                  $response Current response.
	 * @param array<string, mixed>                   $handler  Route handler.
	 * @param \WP_REST_Request<array<string, mixed>> $request  REST request.
	 * @return mixed
	 */
	public function finalize_rest_request( mixed $response, array $handler, \WP_REST_Request $request ): mixed {
		unset( $handler, $request );

		if ( ! $this->has_rest_tokens ) {
			return $response;
		}

		$error                 = $this->rest_error;
		$this->rest_tokens     = null;
		$this->has_rest_tokens = false;
		$this->rest_error      = null;
		$this->memo            = null;

		return null !== $error ? $error : $response;
	}

	/**
	 * Reject a REST comment with invalid attachments before anything is inserted.
	 *
	 * @param mixed                                  $prepared_comment Prepared comment data.
	 * @param \WP_REST_Request<array<string, mixed>> $request          REST request.
	 * @return mixed
	 */
	public function validate_rest_comment( mixed $prepared_comment, \WP_REST_Request $request ): mixed {
		unset( $request );

		if ( ! is_array( $prepared_comment ) ) {
			return $prepared_comment;
		}

		try {
			$this->batch_for( (int) ( $prepared_comment['comment_post_ID'] ?? 0 ) );
		} catch ( DomainValidationException $e ) {
			return new \WP_Error( $e->error_code, $e->getMessage(), array_merge( $e->error_data, array( 'status' => $e->http_status ) ) );
		}

		return $prepared_comment;
	}

	/**
	 * Allow empty comment text when valid owned attachments exist (media-only comments).
	 *
	 * @param mixed                $allow       Current decision.
	 * @param array<string, mixed> $commentdata Comment data.
	 * @return bool
	 */
	public function allow_empty_comment( mixed $allow, mixed $commentdata ): bool {
		if ( true === $allow || ! (bool) $this->settings->get( 'allow_media_only_comments', true ) ) {
			return (bool) $allow;
		}

		return $this->has_valid_batch( $commentdata );
	}

	/**
	 * Stop WordPress rejecting a second media-only comment as a duplicate of an empty first one.
	 *
	 * @param mixed $dupe_id     Duplicate comment ID found by WordPress.
	 * @param mixed $commentdata Comment data.
	 * @return mixed
	 */
	public function skip_duplicate_check( mixed $dupe_id, mixed $commentdata ): mixed {
		if ( ! $dupe_id || ! is_array( $commentdata ) || '' !== trim( (string) ( $commentdata['comment_content'] ?? '' ) ) ) {
			return $dupe_id;
		}

		return $this->has_valid_batch( $commentdata ) ? false : $dupe_id;
	}

	/**
	 * Validate tokens before the comment row exists so a bad attachment never leaves an orphan comment.
	 *
	 * @param mixed $commentdata Comment data.
	 * @return mixed
	 */
	public function preprocess_comment( mixed $commentdata ): mixed {
		if ( ! is_array( $commentdata ) ) {
			return $commentdata;
		}

		try {
			$this->batch_for( (int) ( $commentdata['comment_post_ID'] ?? 0 ) );
		} catch ( DomainValidationException $e ) {
			wp_die(
				esc_html( $e->getMessage() ),
				esc_html__( 'Attachment error', 'snapsay' ),
				array(
					'response'  => absint( $e->http_status ),
					'back_link' => true,
				)
			);
		}

		return $commentdata;
	}

	/**
	 * Hold comments for moderation when policy requires it (never upgrades spam/trash or moderators' own comments).
	 *
	 * @param mixed $approved    Current approval value.
	 * @param mixed $commentdata Comment data.
	 * @return mixed
	 */
	public function force_moderation( mixed $approved, mixed $commentdata ): mixed {
		if ( 1 !== $approved && '1' !== $approved ) {
			return $approved;
		}

		if ( ! is_array( $commentdata ) ) {
			return $approved;
		}

		try {
			$batch = $this->batch_for( (int) ( $commentdata['comment_post_ID'] ?? 0 ) );
		} catch ( DomainValidationException $e ) {
			unset( $e );
			return $approved;
		}

		if ( null === $batch || ! $batch->force_moderation ) {
			return $approved;
		}

		if ( $batch->owner->user_id > 0 && $this->capabilities->user_can_moderate( $batch->owner->user_id ) ) {
			return $approved;
		}

		return 0;
	}

	/**
	 * Atomically claim staged media once the comment row exists.
	 *
	 * @param mixed $comment_id New comment ID.
	 * @return void
	 */
	public function claim_on_comment_post( mixed $comment_id ): void {
		$comment_id = (int) $comment_id;
		$ref        = $this->attachable->resolve( $comment_id );
		if ( null === $ref ) {
			return;
		}

		try {
			$batch = $this->batch_for( $ref->context_id );
			if ( null === $batch ) {
				return;
			}
			$this->claims->claim( $batch, $ref );
			$this->memo = null;
		} catch ( \Throwable $e ) {
			// A lost race (two tabs) or expired token: remove the half-created comment and report cleanly.
			wp_delete_comment( $comment_id, true );
			$this->memo = null;

			$code    = $e instanceof DomainValidationException ? $e->error_code : 'snapsay_claim_failed';
			$status  = $e instanceof DomainValidationException ? $e->http_status : 500;
			$message = $e instanceof DomainValidationException ? $e->getMessage() : __( 'Your attachments could not be saved. Please try again.', 'snapsay' );

			if ( $this->has_rest_tokens || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) ) {
				$this->rest_error = new \WP_Error( $code, $message, array( 'status' => $status ) );
				return;
			}

			wp_die(
				esc_html( $message ),
				esc_html__( 'Attachment error', 'snapsay' ),
				array(
					'response'  => absint( $status ),
					'back_link' => true,
				)
			);
		}
	}

	/**
	 * Persist the media-kinds bitmask on the comment (image=1, audio=2, video=4) for cheap review filtering.
	 *
	 * @param mixed         $items Attached MediaView items.
	 * @param AttachableRef $ref   Target attachable.
	 * @return void
	 */
	public function write_media_kinds( mixed $items, AttachableRef $ref ): void {
		if ( CommentAttachable::TYPE !== $ref->type || ! is_array( $items ) ) {
			return;
		}

		self::sync_media_kinds_meta( $ref->id, $items );
	}

	/**
	 * Recompute and save _snapsay_media_kinds comment meta bitmask from current attached items.
	 *
	 * @param int                   $comment_id Comment ID.
	 * @param array<int, mixed>     $items      MediaView items currently attached to the comment.
	 * @return void
	 */
	public static function sync_media_kinds_meta( int $comment_id, array $items ): void {
		if ( $comment_id <= 0 ) {
			return;
		}

		$mask = 0;
		foreach ( $items as $item ) {
			if ( $item instanceof MediaView && ! $item->is_hidden && isset( self::KIND_BITS[ $item->kind ] ) ) {
				$mask |= self::KIND_BITS[ $item->kind ];
			}
		}

		if ( $mask > 0 ) {
			update_comment_meta( $comment_id, self::META_KINDS, $mask );
		} else {
			delete_comment_meta( $comment_id, self::META_KINDS );
		}
		clean_comment_cache( $comment_id );
	}

	/**
	 * Whether the current request carries a valid, owned, claimable token set for the target post.
	 *
	 * @param mixed $commentdata Comment data.
	 * @return bool
	 */
	private function has_valid_batch( mixed $commentdata ): bool {
		if ( ! is_array( $commentdata ) ) {
			return false;
		}

		try {
			return null !== $this->batch_for( (int) ( $commentdata['comment_post_ID'] ?? 0 ) );
		} catch ( DomainValidationException $e ) {
			unset( $e );
			return false;
		}
	}

	/**
	 * Parse and validate tokens for this request (memoized on success).
	 *
	 * @param int $post_id Target post ID.
	 * @return ClaimBatch|null
	 *
	 * @throws DomainValidationException When tokens are invalid.
	 */
	private function batch_for( int $post_id ): ?ClaimBatch {
		$raw = $this->raw_tokens();
		if ( null === $raw || $post_id <= 0 ) {
			return null;
		}

		$key = $post_id . ':' . md5( (string) wp_json_encode( $raw ) );
		if ( null !== $this->memo && $this->memo['key'] === $key ) {
			return $this->memo['batch'];
		}

		$batch      = $this->claims->prepare( $raw, $this->identity->current( false ), 'post', $post_id );
		$this->memo = array(
			'key'   => $key,
			'batch' => $batch,
		);

		return $batch;
	}

	/**
	 * Read the submitted token list from the REST body or the classic hidden form field.
	 *
	 * @return array<int, mixed>|null
	 */
	private function raw_tokens(): ?array {
		if ( $this->has_rest_tokens ) {
			$value = $this->rest_tokens;
			if ( is_string( $value ) ) {
				$value = json_decode( $value, true );
			}

			return is_array( $value ) && array() !== $value ? $value : null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public comment form has no nonce; tokens are HMAC-signed and owner-bound.
		if ( ! isset( $_POST['snapsay_tokens'] ) || ! is_string( $_POST['snapsay_tokens'] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded then every field is validated/sanitized in ClaimService.
		$json = wp_unslash( $_POST['snapsay_tokens'] );
		if ( strlen( $json ) > self::MAX_PAYLOAD_BYTES ) {
			return null;
		}

		$decoded = json_decode( $json, true );

		return is_array( $decoded ) && array() !== $decoded ? $decoded : null;
	}
}
