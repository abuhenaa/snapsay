<?php
/**
 * Keeps media zones and caches in sync with comment and parent-post lifecycle events.
 *
 * WordPress bulk-updates comment_approved to 'post-trashed' without firing transition_comment_status,
 * so trashed/untrashed post comments and post status transitions are handled explicitly.
 *
 * @package Snapsay\Attachable\Comment
 */

declare(strict_types=1);

namespace Snapsay\Attachable\Comment;

use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Contracts\MediaLifecycleServiceInterface;
use Snapsay\Core\Hooks;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaRepository;
use Snapsay\Rendering\CommentMediaPrimer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CommentStatusListener {

	/**
	 * Constructor.
	 *
	 * @param MediaLifecycleServiceInterface $lifecycle Lifecycle service.
	 * @param CommentMediaPrimer             $primer    Per-comment media cache.
	 * @param MediaRepository                $media     Media repository.
	 */
	public function __construct(
		private readonly MediaLifecycleServiceInterface $lifecycle,
		private readonly CommentMediaPrimer $primer,
		private readonly MediaRepository $media
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'transition_comment_status', array( $this, 'on_comment_status' ), 10, 3 );
		add_action( 'delete_comment', array( $this, 'on_comment_deleted' ), 10, 1 );
		add_action( 'trashed_post_comments', array( $this, 'on_post_comments_changed' ), 10, 1 );
		add_action( 'untrashed_post_comments', array( $this, 'on_post_comments_changed' ), 10, 1 );
		add_action( 'transition_post_status', array( $this, 'on_post_status' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'on_post_updated' ), 10, 3 );

		add_action( Hooks::MEDIA_ATTACHED, array( $this, 'on_media_attached' ), 20, 2 );
		add_action( Hooks::MEDIA_VISIBILITY_CHANGED, array( $this, 'on_visibility_changed' ), 10, 2 );
		add_action( Hooks::MEDIA_HIDDEN, array( $this, 'on_moderation_visibility_toggled' ), 10, 1 );
		add_action( Hooks::MEDIA_UNHIDDEN, array( $this, 'on_moderation_visibility_toggled' ), 10, 1 );
		add_action( Hooks::VARIANT_READY, array( $this, 'on_variant_ready' ), 10, 1 );
		add_action( Hooks::MEDIA_PURGED, array( $this, 'on_media_purged' ), 10, 3 );
	}

	/**
	 * Comment approved/unapproved/spammed/trashed: re-evaluate its media zones.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $comment    Comment object.
	 * @return void
	 */
	public function on_comment_status( mixed $new_status, mixed $old_status, mixed $comment ): void {
		if ( $new_status === $old_status || ! $comment instanceof \WP_Comment ) {
			return;
		}

		$this->lifecycle->attachable_changed( CommentAttachable::TYPE, (int) $comment->comment_ID );
	}

	/**
	 * Comment permanently deleted: purge its media.
	 *
	 * @param mixed $comment_id Comment ID.
	 * @return void
	 */
	public function on_comment_deleted( mixed $comment_id ): void {
		$id = (int) $comment_id;
		$this->lifecycle->attachable_deleted( CommentAttachable::TYPE, $id );
		$this->primer->forget( $id );
	}

	/**
	 * Parent post's comments bulk-trashed or restored.
	 *
	 * @param mixed $post_id Post ID.
	 * @return void
	 */
	public function on_post_comments_changed( mixed $post_id ): void {
		$this->lifecycle->context_changed( 'post', (int) $post_id );
	}

	/**
	 * Parent post entered or left the 'publish' status.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post object.
	 * @return void
	 */
	public function on_post_status( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( $new_status === $old_status || ! $post instanceof \WP_Post ) {
			return;
		}

		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			$this->lifecycle->context_changed( 'post', (int) $post->ID );
		}
	}

	/**
	 * Parent post password added or removed: re-evaluate comment media zones.
	 *
	 * @param mixed $post_id     Post ID.
	 * @param mixed $post_after  Updated post object.
	 * @param mixed $post_before Previous post object.
	 * @return void
	 */
	public function on_post_updated( mixed $post_id, mixed $post_after, mixed $post_before ): void {
		if ( ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post ) {
			return;
		}

		if ( $post_before->post_password !== $post_after->post_password ) {
			$this->lifecycle->context_changed( 'post', (int) $post_id );
		}
	}

	/**
	 * New attachments: refresh caches.
	 *
	 * @param mixed         $items Attached items.
	 * @param AttachableRef $ref   Target attachable.
	 * @return void
	 */
	public function on_media_attached( mixed $items, AttachableRef $ref ): void {
		unset( $items );

		if ( CommentAttachable::TYPE === $ref->type ) {
			$this->flush_caches( $ref->id, $ref->context_id );
		}
	}

	/**
	 * Zone/visibility changed: refresh object and page caches so cached HTML picks up new URLs.
	 *
	 * @param mixed $media   MediaView.
	 * @param mixed $visible Whether media is now publicly visible.
	 * @return void
	 */
	public function on_visibility_changed( mixed $media, mixed $visible ): void {
		unset( $visible );

		if ( $media instanceof MediaView && CommentAttachable::TYPE === $media->attachable_type ) {
			$this->flush_caches( $media->attachable_id, $media->context_id );
		}
	}

	/**
	 * Moderator hid or unhid media: flush caches (even when comment was already Private) and resync bitmask.
	 *
	 * @param mixed $media MediaView.
	 * @return void
	 */
	public function on_moderation_visibility_toggled( mixed $media ): void {
		if ( ! $media instanceof MediaView || CommentAttachable::TYPE !== $media->attachable_type || $media->attachable_id <= 0 ) {
			return;
		}

		$this->flush_caches( $media->attachable_id, $media->context_id );
		CommentClaimHandler::sync_media_kinds_meta(
			$media->attachable_id,
			$this->media->find_for_attachable( CommentAttachable::TYPE, $media->attachable_id )
		);
	}

	/**
	 * Async thumbnail/variant finished generating: drop cached comment media so the new thumb is picked up.
	 *
	 * @param mixed $media MediaView.
	 * @return void
	 */
	public function on_variant_ready( mixed $media ): void {
		if ( $media instanceof MediaView && CommentAttachable::TYPE === $media->attachable_type && $media->attachable_id > 0 ) {
			$this->flush_caches( $media->attachable_id, $media->context_id );
		}
	}

	/**
	 * Media purged: drop the comment's cached media list.
	 *
	 * @param mixed $uuid          Media UUID.
	 * @param mixed $type          Attachable type.
	 * @param mixed $attachable_id Attachable ID.
	 * @return void
	 */
	public function on_media_purged( mixed $uuid, mixed $type, mixed $attachable_id ): void {
		unset( $uuid );

		$id = (int) $attachable_id;
		if ( CommentAttachable::TYPE !== $type || $id <= 0 ) {
			return;
		}

		$this->primer->forget( $id );
		CommentClaimHandler::sync_media_kinds_meta( $id, $this->media->find_for_attachable( CommentAttachable::TYPE, $id ) );
	}

	/**
	 * Clear the media cache and WordPress comment/post caches (triggers page-cache purges).
	 *
	 * @param int $comment_id Comment ID.
	 * @param int $post_id    Parent post ID.
	 * @return void
	 */
	private function flush_caches( int $comment_id, int $post_id ): void {
		$this->primer->forget( $comment_id );
		clean_comment_cache( $comment_id );
		if ( $post_id > 0 ) {
			clean_post_cache( $post_id );
		}
	}
}
