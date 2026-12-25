<?php
/**
 * Integrates Snapsay media display and review filtering with classic and blockified WooCommerce reviews.
 *
 * @package Snapsay\WooCommerce
 */

declare(strict_types=1);

namespace Snapsay\WooCommerce;

use Snapsay\Attachable\Comment\CommentMediaDisplay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ReviewIntegration {

	/**
	 * Track product IDs whose filter bar was already rendered on this request.
	 *
	 * @var array<int, bool>
	 */
	private array $rendered_filters = array();

	/**
	 * Constructor.
	 *
	 * @param CommentMediaDisplay $display Comment gallery renderer (deduped per comment).
	 * @param ReviewMediaFilter   $filter  Review media filter & pill renderer.
	 */
	public function __construct(
		private readonly CommentMediaDisplay $display,
		private readonly ReviewMediaFilter $filter
	) {}

	/**
	 * Register WooCommerce review hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'pre_get_comments', array( $this->filter, 'filter_comment_query' ) );
		add_action( 'woocommerce_review_after_comment_text', array( $this, 'render_classic_review_media' ), 15, 1 );
		add_filter( 'woocommerce_product_tabs', array( $this, 'wrap_reviews_tab' ), 99, 1 );
		add_filter( 'render_block_woocommerce/product-reviews', array( $this, 'prepend_block_review_filters' ), 15, 3 );
	}

	/**
	 * Fallback hook for classic WooCommerce themes that bypass the comment_text filter in review.php.
	 *
	 * Deduplicated inside CommentMediaDisplay so standard themes never render twice.
	 *
	 * @param mixed $comment Comment object.
	 * @return void
	 */
	public function render_classic_review_media( mixed $comment ): void {
		if ( ! $comment instanceof \WP_Comment ) {
			return;
		}

		$html = $this->display->render_for_comment( $comment );
		if ( '' !== $html ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Snapsay item templates.
			echo $html;
		}
	}

	/**
	 * Wrap the classic WooCommerce Reviews tab callback to print media filter pills above the review list.
	 *
	 * @param mixed $tabs Registered WooCommerce product tabs.
	 * @return mixed
	 */
	public function wrap_reviews_tab( mixed $tabs ): mixed {
		if ( ! is_array( $tabs ) || ! isset( $tabs['reviews']['callback'] ) || ! is_callable( $tabs['reviews']['callback'] ) ) {
			return $tabs;
		}

		$original                    = $tabs['reviews']['callback'];
		$tabs['reviews']['callback'] = function ( mixed ...$args ) use ( $original ): void {
			$product_id = (int) get_the_ID();
			if ( $product_id > 0 && ! isset( $this->rendered_filters[ $product_id ] ) ) {
				$bar = $this->filter->render_filter_bar( $product_id );
				if ( '' !== $bar ) {
					$this->rendered_filters[ $product_id ] = true;
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_filter_bar().
					echo $bar;
				}
			}

			$original( ...$args );
		};

		return $tabs;
	}

	/**
	 * Prepend media filter pills to WooCommerce 9+ Blockified Product Reviews block.
	 *
	 * @param mixed $content  Rendered block HTML.
	 * @param mixed $block    Parsed block.
	 * @param mixed $instance Block instance.
	 * @return mixed
	 */
	public function prepend_block_review_filters( mixed $content, mixed $block, mixed $instance ): mixed {
		unset( $block );

		if ( ! is_string( $content ) || is_admin() || is_feed() || wp_is_serving_rest_request() ) {
			return $content;
		}

		$product_id = 0;
		if ( $instance instanceof \WP_Block && isset( $instance->context['postId'] ) ) {
			$product_id = (int) $instance->context['postId'];
		}
		if ( $product_id <= 0 ) {
			$product_id = (int) get_the_ID();
		}

		if ( $product_id <= 0 || isset( $this->rendered_filters[ $product_id ] ) || 'product' !== get_post_type( $product_id ) ) {
			return $content;
		}

		$bar = $this->filter->render_filter_bar( $product_id );
		if ( '' === $bar ) {
			return $content;
		}

		$this->rendered_filters[ $product_id ] = true;

		return $bar . $content;
	}
}
