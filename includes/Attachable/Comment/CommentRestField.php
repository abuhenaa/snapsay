<?php
/**
 * Exposes comment media to /wp/v2/comments (read) and documents the snapsay_tokens write field.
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

class CommentRestField {

	/**
	 * Constructor.
	 *
	 * @param CommentMediaPrimer $primer   Per-comment media cache.
	 * @param MediaRenderer      $renderer Presenter.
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
		add_action( 'rest_api_init', array( $this, 'register_fields' ) );
	}

	/**
	 * Register REST fields on the core comment endpoint.
	 *
	 * @return void
	 */
	public function register_fields(): void {
		register_rest_field(
			'comment',
			'snapsay_media',
			array(
				'get_callback' => array( $this, 'get_media' ),
				'schema'       => array(
					'description' => __( 'Media attached to the comment that the current user may see.', 'snapsay' ),
					'type'        => 'array',
					'context'     => array( 'view', 'edit', 'embed' ),
					'readonly'    => true,
					'items'       => array( 'type' => 'object' ),
				),
			)
		);

		// Write-only: consumed by CommentClaimHandler before the comment is created.
		register_rest_field(
			'comment',
			'snapsay_tokens',
			array(
				'schema' => array(
					'description' => __( 'Claim tokens of staged Snapsay media to attach to the new comment.', 'snapsay' ),
					'type'        => 'array',
					'context'     => array(),
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'token'      => array( 'type' => 'string' ),
							'alt_text'   => array( 'type' => 'string' ),
							'sort_order' => array( 'type' => 'integer' ),
						),
						'required'   => array( 'token' ),
					),
				),
			)
		);
	}

	/**
	 * REST read callback.
	 *
	 * @param mixed $comment Prepared comment array.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_media( mixed $comment ): array {
		$id = is_array( $comment ) && isset( $comment['id'] ) ? (int) $comment['id'] : 0;
		if ( $id <= 0 ) {
			return array();
		}

		$entry = $this->primer->get( $id );

		return $this->renderer->items_for_viewer( CommentAttachable::TYPE, $id, $entry['items'], $entry['variants'] );
	}
}
