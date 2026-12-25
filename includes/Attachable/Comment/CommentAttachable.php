<?php
/**
 * WordPress comment / WooCommerce review attachable. The only class (with its siblings) that knows what a comment is.
 *
 * @package Snapsay\Attachable\Comment
 */

declare(strict_types=1);

namespace Snapsay\Attachable\Comment;

use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\AttachableInterface;
use Snapsay\Contracts\EmailResolvableAttachableInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CommentAttachable implements AttachableInterface, EmailResolvableAttachableInterface {

	public const TYPE = 'comment';

	/**
	 * Constructor.
	 *
	 * @param CapabilityManager $capabilities Moderation capability checker.
	 */
	public function __construct(
		private readonly CapabilityManager $capabilities
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * {@inheritdoc}
	 */
	public function resolve( int $attachable_id ): ?AttachableRef {
		$comment = get_comment( $attachable_id );
		if ( ! $comment instanceof \WP_Comment ) {
			return null;
		}

		return new AttachableRef(
			self::TYPE,
			(int) $comment->comment_ID,
			'post',
			(int) $comment->comment_post_ID,
			(int) $comment->user_id
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_visible( int $attachable_id ): bool {
		$comment = get_comment( $attachable_id );
		if ( ! $comment instanceof \WP_Comment || '1' !== (string) $comment->comment_approved ) {
			return false;
		}

		$post = get_post( (int) $comment->comment_post_ID );

		return $post instanceof \WP_Post
			&& 'publish' === $post->post_status
			&& '' === $post->post_password
			&& is_post_publicly_viewable( $post );
	}

	/**
	 * {@inheritdoc}
	 */
	public function user_can_view( int $attachable_id, int $user_id ): bool {
		if ( $this->is_visible( $attachable_id ) || $this->user_can_manage( $attachable_id, $user_id ) ) {
			return true;
		}

		$comment = get_comment( $attachable_id );
		if ( ! $comment instanceof \WP_Comment ) {
			return false;
		}

		if ( $user_id > 0 ) {
			return (int) $comment->user_id === $user_id;
		}

		// Guest who just posted: WordPress remembers them via the commenter cookie.
		$commenter = wp_get_current_commenter();
		$email     = (string) $commenter['comment_author_email'];

		return '' !== $email && '' !== (string) $comment->comment_author_email && 0 === strcasecmp( $email, (string) $comment->comment_author_email );
	}

	/**
	 * {@inheritdoc}
	 */
	public function user_can_manage( int $attachable_id, int $user_id ): bool {
		return $user_id > 0 && ( $this->capabilities->user_can_moderate( $user_id ) || user_can( $user_id, 'edit_comment', $attachable_id ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_ids_by_email( string $email, int $page, int $per_page ): array {
		$ids = get_comments(
			array(
				'author_email' => $email,
				'fields'       => 'ids',
				'number'       => max( 1, $per_page ),
				'offset'       => ( max( 1, $page ) - 1 ) * max( 1, $per_page ),
				'status'       => 'all',
				'type'         => 'all',
				'orderby'      => 'comment_ID',
				'order'        => 'ASC',
			)
		);

		return array_map( 'intval', $ids );
	}
}
