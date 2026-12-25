<?php
/**
 * Appends attached media to comment output in classic and block themes (never in admin, feeds, or REST).
 *
 * @package Snapsay\Attachable\Comment
 */

declare(strict_types=1);

namespace Snapsay\Attachable\Comment;

use Snapsay\Rendering\CommentMediaPrimer;
use Snapsay\Rendering\MediaRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CommentMediaDisplay {

	/**
	 * Comment IDs already rendered in this request (prevents duplicate galleries).
	 *
	 * @var array<int, bool>
	 */
	private array $rendered = array();

	/**
	 * Constructor.
	 *
	 * @param CommentMediaPrimer $primer   Per-comment media cache.
	 * @param MediaRenderer      $renderer Gallery renderer.
	 */
	public function __construct(
		private readonly CommentMediaPrimer $primer,
		private readonly MediaRenderer $renderer
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'comment_text', array( $this, 'append_to_comment_text' ), 20, 2 );
		add_filter( 'render_block_core/comment-content', array( $this, 'append_to_comment_block' ), 20, 3 );
	}

	/**
	 * Classic themes and WooCommerce classic reviews: append the gallery after the comment text.
	 *
	 * @param mixed $text    Comment text HTML.
	 * @param mixed $comment Comment object.
	 * @return mixed
	 */
	public function append_to_comment_text( mixed $text, mixed $comment = null ): mixed {
		if ( ! is_string( $text ) || ! $comment instanceof \WP_Comment || $this->is_non_frontend_context() ) {
			return $text;
		}

		return $text . $this->gallery_for( (int) $comment->comment_ID );
	}

	/**
	 * Block themes: core/comment-content returns '' for empty (media-only) comments before comment_text fires.
	 *
	 * @param mixed $content  Rendered block HTML.
	 * @param mixed $block    Parsed block.
	 * @param mixed $instance Block instance (carries commentId context).
	 * @return mixed
	 */
	public function append_to_comment_block( mixed $content, mixed $block, mixed $instance ): mixed {
		unset( $block );

		if ( ! is_string( $content ) || ! $instance instanceof \WP_Block || $this->is_non_frontend_context() ) {
			return $content;
		}

		$comment_id = isset( $instance->context['commentId'] ) ? (int) $instance->context['commentId'] : 0;
		if ( $comment_id <= 0 ) {
			return $content;
		}

		$gallery = $this->gallery_for( $comment_id );
		if ( '' === $gallery ) {
			return $content;
		}

		return '' === trim( $content )
			? '<div class="wp-block-comment-content">' . $gallery . '</div>'
			: $content . $gallery;
	}

	/**
	 * Render media HTML for a single comment (safe to call from WooCommerce review hooks; deduped per request).
	 *
	 * @param \WP_Comment $comment Comment object.
	 * @return string
	 */
	public function render_for_comment( \WP_Comment $comment ): string {
		if ( $this->is_non_frontend_context() ) {
			return '';
		}

		return $this->gallery_for( (int) $comment->comment_ID );
	}

	/**
	 * Build gallery HTML once per comment per request.
	 *
	 * @param int $comment_id Comment ID.
	 * @return string
	 */
	private function gallery_for( int $comment_id ): string {
		if ( isset( $this->rendered[ $comment_id ] ) ) {
			return '';
		}

		$entry     = $this->primer->get( $comment_id );
		$presented = $this->renderer->items_for_viewer( CommentAttachable::TYPE, $comment_id, $entry['items'], $entry['variants'] );
		$html      = $this->renderer->render( CommentAttachable::TYPE, $comment_id, $presented, $entry['items'] );

		if ( '' !== $html ) {
			$this->rendered[ $comment_id ] = true;
		}

		return $html;
	}

	/**
	 * Raw gallery HTML must never leak into WP Admin comment screens, RSS feeds, or REST JSON.
	 *
	 * @return bool
	 */
	private function is_non_frontend_context(): bool {
		return is_admin() || is_feed() || wp_is_serving_rest_request();
	}
}
