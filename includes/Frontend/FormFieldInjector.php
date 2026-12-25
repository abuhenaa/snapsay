<?php
/**
 * Injects the static zero-JS Snapsay composer shell into classic, block, and WooCommerce review forms.
 *
 * Uses a single-mount guard so classic and block comment forms never render duplicate toolbars.
 *
 * @package Snapsay\Frontend
 */

declare(strict_types=1);

namespace Snapsay\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FormFieldInjector {

	/**
	 * Constructor.
	 *
	 * @param ComposerConfigService $config Config & shell attribute builder.
	 * @param ComposerAssets        $assets Lazy loader & stylesheet enqueuer.
	 */
	public function __construct(
		private readonly ComposerConfigService $config,
		private readonly ComposerAssets $assets
	) {}

	/**
	 * Register WordPress form hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'comment_form_submit_field', array( $this, 'inject_into_submit_field' ), 10, 2 );
		add_filter( 'render_block_core/post-comments-form', array( $this, 'inject_into_form_block' ), 10, 3 );
		add_filter( 'render_block_woocommerce/product-review-form', array( $this, 'inject_into_form_block' ), 10, 3 );
	}

	/**
	 * Classic themes, WooCommerce classic reviews, and core/post-comments-form (which calls comment_form()).
	 *
	 * Injected inside <form> right above the submit button so comment-reply.js moves it with #respond.
	 *
	 * @param mixed $submit_field Submit field HTML.
	 * @param mixed $args         Comment form arguments.
	 * @return mixed
	 */
	public function inject_into_submit_field( mixed $submit_field, mixed $args = array() ): mixed {
		if ( ! is_string( $submit_field ) || is_admin() || is_feed() || wp_is_serving_rest_request() ) {
			return $submit_field;
		}

		$post_id = is_array( $args ) && isset( $args['post_id'] ) ? (int) $args['post_id'] : (int) get_the_ID();
		$shell   = $this->render_shell( $post_id );
		if ( '' === $shell ) {
			return $submit_field;
		}

		return $shell . $submit_field;
	}

	/**
	 * Fallback for block themes / WooCommerce block review forms if comment_form_submit_field was bypassed.
	 *
	 * Checks for an existing snapsay-composer-shell marker to guarantee single-mount behavior.
	 *
	 * @param mixed $content  Rendered block HTML.
	 * @param mixed $block    Parsed block array.
	 * @param mixed $instance Block instance.
	 * @return mixed
	 */
	public function inject_into_form_block( mixed $content, mixed $block, mixed $instance ): mixed {
		unset( $block );

		if ( ! is_string( $content ) || is_admin() || is_feed() || wp_is_serving_rest_request() ) {
			return $content;
		}

		if ( str_contains( $content, 'snapsay-composer-shell' ) || ! str_contains( $content, '</form>' ) ) {
			return $content;
		}

		$post_id = 0;
		if ( $instance instanceof \WP_Block && isset( $instance->context['postId'] ) ) {
			$post_id = (int) $instance->context['postId'];
		}
		if ( $post_id <= 0 ) {
			$post_id = (int) get_the_ID();
		}

		$shell = $this->render_shell( $post_id );
		if ( '' === $shell ) {
			return $content;
		}

		$pos = strrpos( $content, '</form>' );
		if ( false === $pos ) {
			return $content;
		}

		return substr( $content, 0, $pos ) . $shell . substr( $content, $pos );
	}

	/**
	 * Render the lightweight static composer toolbar shell + hidden snapsay_tokens field.
	 *
	 * @param int $post_id Target post ID.
	 * @return string
	 */
	public function render_shell( int $post_id ): string {
		if ( ! $this->config->is_enabled_for_post( $post_id ) ) {
			return '';
		}

		$this->assets->enqueue( 'post', $post_id );

		$attrs      = $this->config->shell_attributes( 'post', $post_id );
		$kinds      = $this->config->enabled_kinds();
		$attr_parts = array();
		foreach ( $attrs as $name => $value ) {
			$attr_parts[] = sprintf( '%s="%s"', esc_attr( $name ), esc_attr( $value ) );
		}

		$buttons = '';
		if ( $kinds['image'] ) {
			$buttons .= sprintf(
				'<button type="button" class="snapsay-trigger" data-snapsay-action="photo">%s</button>',
				esc_html__( 'Photo', 'snapsay' )
			);
		}
		if ( $kinds['audio'] ) {
			$buttons .= sprintf(
				'<button type="button" class="snapsay-trigger" data-snapsay-action="voice">%s</button>',
				esc_html__( 'Voice', 'snapsay' )
			);
		}
		if ( $kinds['video'] ) {
			$buttons .= sprintf(
				'<button type="button" class="snapsay-trigger" data-snapsay-action="video">%s</button>',
				esc_html__( 'Video', 'snapsay' )
			);
		}

		return sprintf(
			'<div class="snapsay-root snapsay-composer-shell" %s><div class="snapsay-toolbar" role="toolbar" aria-label="%s">%s</div><input type="hidden" name="snapsay_tokens" value="[]" /></div>',
			implode( ' ', $attr_parts ),
			esc_attr__( 'Attach media to your comment', 'snapsay' ),
			$buttons
		);
	}
}
