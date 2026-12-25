<?php
/**
 * WooCommerce product review media filter pills and _snapsay_media_kinds bitmask query filter.
 *
 * Bitmask values: 1 = image, 2 = audio, 4 = video.
 *
 * @package Snapsay\WooCommerce
 */

declare(strict_types=1);

namespace Snapsay\WooCommerce;

use Snapsay\Attachable\Comment\CommentClaimHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ReviewMediaFilter {

	public const QUERY_VAR = 'snapsay_media';

	/**
	 * Valid filter slugs mapped to matching 3-bit _snapsay_media_kinds values.
	 *
	 * @var array<string, array<int, int>>
	 */
	private const FILTER_MASKS = array(
		'photos' => array( 1, 3, 5, 7 ),
		'voice'  => array( 2, 3, 6, 7 ),
		'video'  => array( 4, 5, 6, 7 ),
		'any'    => array( 1, 2, 3, 4, 5, 6, 7 ),
	);

	/**
	 * Read the currently requested media filter slug (or '' when unfiltered).
	 *
	 * @return string
	 */
	public function active_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only GET filter.
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) || ! is_string( $_GET[ self::QUERY_VAR ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$slug = sanitize_key( wp_unslash( $_GET[ self::QUERY_VAR ] ) );

		return isset( self::FILTER_MASKS[ $slug ] ) ? $slug : '';
	}

	/**
	 * Return matching bitmask integers for a filter slug, or empty array when invalid.
	 *
	 * @param string $slug Filter slug ('photos' | 'voice' | 'video' | 'any').
	 * @return array<int, int>
	 */
	public function masks_for( string $slug ): array {
		return self::FILTER_MASKS[ $slug ] ?? array();
	}

	/**
	 * Apply _snapsay_media_kinds meta_query to product review queries when a filter is active.
	 *
	 * @param \WP_Comment_Query $query Comment query instance.
	 * @return void
	 */
	public function filter_comment_query( \WP_Comment_Query $query ): void {
		if ( is_admin() ) {
			return;
		}

		$filter = $this->active_filter();
		if ( '' === $filter ) {
			return;
		}

		$post_id = isset( $query->query_vars['post_id'] ) ? (int) $query->query_vars['post_id'] : 0;
		if ( $post_id <= 0 || 'product' !== get_post_type( $post_id ) ) {
			return;
		}

		$existing = isset( $query->query_vars['meta_query'] ) && is_array( $query->query_vars['meta_query'] )
			? $query->query_vars['meta_query']
			: array();

		$existing[] = array(
			'key'     => CommentClaimHandler::META_KINDS,
			'value'   => self::FILTER_MASKS[ $filter ],
			'compare' => 'IN',
			'type'    => 'NUMERIC',
		);

		$query->query_vars['meta_query'] = $existing;
	}

	/**
	 * Count approved reviews and reviews per media kind for a product using one indexed SQL query.
	 *
	 * @param int $product_id Product post ID.
	 * @return array{all: int, photos: int, voice: int, video: int}
	 */
	public function counts_for_product( int $product_id ): array {
		global $wpdb;

		if ( $product_id <= 0 ) {
			return array(
				'all'    => 0,
				'photos' => 0,
				'voice'  => 0,
				'video'  => 0,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS all_count,
					SUM(CASE WHEN (CAST(cm.meta_value AS UNSIGNED) & 1) > 0 THEN 1 ELSE 0 END) AS photos_count,
					SUM(CASE WHEN (CAST(cm.meta_value AS UNSIGNED) & 2) > 0 THEN 1 ELSE 0 END) AS voice_count,
					SUM(CASE WHEN (CAST(cm.meta_value AS UNSIGNED) & 4) > 0 THEN 1 ELSE 0 END) AS video_count
				FROM {$wpdb->comments} c
				LEFT JOIN {$wpdb->commentmeta} cm
					ON cm.comment_id = c.comment_ID AND cm.meta_key = %s
				WHERE c.comment_post_ID = %d
					AND c.comment_approved = '1'
					AND c.comment_type IN ('review', 'comment', '')",
				CommentClaimHandler::META_KINDS,
				$product_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return array(
				'all'    => 0,
				'photos' => 0,
				'voice'  => 0,
				'video'  => 0,
			);
		}

		return array(
			'all'    => (int) ( $row['all_count'] ?? 0 ),
			'photos' => (int) ( $row['photos_count'] ?? 0 ),
			'voice'  => (int) ( $row['voice_count'] ?? 0 ),
			'video'  => (int) ( $row['video_count'] ?? 0 ),
		);
	}

	/**
	 * Render accessible review filter pills when at least one review on the product has media.
	 *
	 * @param int         $product_id Product post ID.
	 * @param string|null $base_url   Optional product permalink override.
	 * @return string
	 */
	public function render_filter_bar( int $product_id, ?string $base_url = null ): string {
		$counts = $this->counts_for_product( $product_id );
		if ( ( $counts['photos'] + $counts['voice'] + $counts['video'] ) <= 0 ) {
			return '';
		}

		$permalink = $base_url ?? get_permalink( $product_id );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return '';
		}

		$active = $this->active_filter();
		$pills  = array(
			array(
				'slug'  => '',
				'label' => sprintf(
					/* translators: %d: total approved reviews */
					__( 'All reviews (%d)', 'snapsay' ),
					$counts['all']
				),
				'url'   => remove_query_arg( self::QUERY_VAR, $permalink ) . '#reviews',
			),
		);

		if ( $counts['photos'] > 0 ) {
			$pills[] = array(
				'slug'  => 'photos',
				'label' => sprintf(
					/* translators: %d: reviews with photos */
					__( 'With photos (%d)', 'snapsay' ),
					$counts['photos']
				),
				'url'   => add_query_arg( self::QUERY_VAR, 'photos', $permalink ) . '#reviews',
			);
		}

		if ( $counts['video'] > 0 ) {
			$pills[] = array(
				'slug'  => 'video',
				'label' => sprintf(
					/* translators: %d: reviews with video */
					__( 'With video (%d)', 'snapsay' ),
					$counts['video']
				),
				'url'   => add_query_arg( self::QUERY_VAR, 'video', $permalink ) . '#reviews',
			);
		}

		if ( $counts['voice'] > 0 ) {
			$pills[] = array(
				'slug'  => 'voice',
				'label' => sprintf(
					/* translators: %d: reviews with voice notes */
					__( 'With voice (%d)', 'snapsay' ),
					$counts['voice']
				),
				'url'   => add_query_arg( self::QUERY_VAR, 'voice', $permalink ) . '#reviews',
			);
		}

		$links = '';
		foreach ( $pills as $pill ) {
			$is_current = $active === $pill['slug'];
			$classes    = $is_current ? 'snapsay-filter-pill is-active' : 'snapsay-filter-pill';
			$aria       = $is_current ? ' aria-current="true"' : '';
			$links     .= sprintf(
				'<a class="%s" href="%s"%s>%s</a>',
				esc_attr( $classes ),
				esc_url( $pill['url'] ),
				$aria,
				esc_html( $pill['label'] )
			);
		}

		return sprintf(
			'<nav class="snapsay-root snapsay-review-filters" aria-label="%s">%s</nav>',
			esc_attr__( 'Filter product reviews by media', 'snapsay' ),
			$links
		);
	}
}
