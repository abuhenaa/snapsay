<?php
/**
 * Adds a compact Media column to WP Admin -> Comments showing attached media counts linking to Snapsay Moderation.
 *
 * @package Snapsay\Admin
 */

declare(strict_types=1);

namespace Snapsay\Admin;

use Snapsay\Admin\Menu\AdminMenu;
use Snapsay\Rendering\CommentMediaPrimer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CommentsMediaColumn {

	public const COLUMN_KEY = 'snapsay_media';

	/**
	 * Constructor.
	 *
	 * @param CommentMediaPrimer $primer Batch-primed comment media cache.
	 */
	public function __construct(
		private readonly CommentMediaPrimer $primer
	) {}

	/**
	 * Register WP Admin Comments list hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'manage_edit-comments_columns', array( $this, 'add_column' ) );
		add_action( 'manage_comments_custom_column', array( $this, 'render_column' ), 10, 2 );
	}

	/**
	 * Add the Media column header to WP Admin -> Comments.
	 *
	 * @param mixed $columns Existing columns.
	 * @return mixed
	 */
	public function add_column( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$columns[ self::COLUMN_KEY ] = __( 'Media', 'snapsay' );

		return $columns;
	}

	/**
	 * Render compact counts linking directly into the Snapsay Moderation Inbox.
	 *
	 * @param string $column     Column key.
	 * @param int    $comment_id Comment ID.
	 * @return void
	 */
	public function render_column( string $column, int $comment_id ): void {
		if ( self::COLUMN_KEY !== $column ) {
			return;
		}

		$entry = $this->primer->get( $comment_id );
		$items = $entry['items'];
		if ( array() === $items ) {
			echo '&mdash;';
			return;
		}

		$counts = array(
			'image' => 0,
			'audio' => 0,
			'video' => 0,
		);
		foreach ( $items as $item ) {
			if ( isset( $counts[ $item->kind ] ) ) {
				++$counts[ $item->kind ];
			}
		}

		$parts = array();
		if ( $counts['image'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: photo count */
				_n( '%d photo', '%d photos', $counts['image'], 'snapsay' ),
				$counts['image']
			);
		}
		if ( $counts['audio'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: voice clip count */
				_n( '%d voice', '%d voice', $counts['audio'], 'snapsay' ),
				$counts['audio']
			);
		}
		if ( $counts['video'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: video clip count */
				_n( '%d video', '%d videos', $counts['video'], 'snapsay' ),
				$counts['video']
			);
		}

		$first_uuid = $items[0]->uuid;
		$url        = admin_url( 'admin.php?page=' . AdminMenu::MENU_SLUG ) . '#/media/' . rawurlencode( $first_uuid );

		printf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			esc_html( implode( ' · ', $parts ) )
		);
	}
}
