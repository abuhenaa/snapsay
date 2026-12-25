<?php
/**
 * Batch-loads and object-caches attached media for many comments (2 SQL queries per page, never per comment).
 *
 * @package Snapsay\Rendering
 */

declare(strict_types=1);

namespace Snapsay\Rendering;

use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CommentMediaPrimer {

	public const CACHE_GROUP = 'snapsay_media';

	/**
	 * In-request store keyed by comment ID.
	 *
	 * @var array<int, array{items: array<int, MediaView>, variants: array<int, array<int, array<string, mixed>>>}>
	 */
	private array $local = array();

	/**
	 * Constructor.
	 *
	 * @param MediaRepository   $media    Media repository.
	 * @param VariantRepository $variants Variant repository.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly VariantRepository $variants
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'the_comments', array( $this, 'prime_comments' ) );
	}

	/**
	 * Prime media for every comment in a WP_Comment_Query result (classic lists and REST collections).
	 *
	 * @param mixed $comments Query results.
	 * @return mixed
	 */
	public function prime_comments( mixed $comments ): mixed {
		if ( ! is_array( $comments ) || array() === $comments ) {
			return $comments;
		}

		$ids = array();
		foreach ( $comments as $comment ) {
			if ( $comment instanceof \WP_Comment ) {
				$ids[] = (int) $comment->comment_ID;
			}
		}

		if ( array() !== $ids ) {
			$this->prime( $ids );
		}

		return $comments;
	}

	/**
	 * Load media for the given comment IDs using at most one media and one variant query.
	 *
	 * @param array<int, int> $comment_ids Comment IDs.
	 * @return void
	 */
	public function prime( array $comment_ids ): void {
		$wanted = array_values( array_unique( array_filter( array_map( 'intval', $comment_ids ), fn( int $id ): bool => $id > 0 && ! isset( $this->local[ $id ] ) ) ) );
		if ( array() === $wanted ) {
			return;
		}

		$keys    = array_map( static fn( int $id ): string => 'comment:' . $id, $wanted );
		$cached  = wp_cache_get_multiple( $keys, self::CACHE_GROUP );
		$missing = array();

		foreach ( $wanted as $id ) {
			$hit = $cached[ 'comment:' . $id ] ?? false;
			if ( is_array( $hit ) && isset( $hit['items'], $hit['variants'] ) && is_array( $hit['items'] ) && is_array( $hit['variants'] ) ) {
				/** @var array{items: array<int, MediaView>, variants: array<int, array<int, array<string, mixed>>>} $hit */
				$this->local[ $id ] = $hit;
			} else {
				$missing[] = $id;
			}
		}

		if ( array() === $missing ) {
			return;
		}

		$grouped   = $this->media->find_for_attachables( 'comment', $missing );
		$media_ids = array();
		foreach ( $grouped as $items ) {
			foreach ( $items as $item ) {
				$media_ids[] = $item->id;
			}
		}

		$variants = array() !== $media_ids ? $this->variants->find_for_media_ids( $media_ids ) : array();
		$to_cache = array();

		foreach ( $missing as $id ) {
			$items = $grouped[ $id ] ?? array();
			$entry = array(
				'items'    => $items,
				'variants' => array(),
			);
			foreach ( $items as $item ) {
				$entry['variants'][ $item->id ] = $variants[ $item->id ] ?? array();
			}
			$this->local[ $id ]            = $entry;
			$to_cache[ 'comment:' . $id ] = $entry;
		}

		wp_cache_set_multiple( $to_cache, self::CACHE_GROUP, HOUR_IN_SECONDS );
	}

	/**
	 * Get the cached media entry for a comment (loads it if it was not primed).
	 *
	 * @param int $comment_id Comment ID.
	 * @return array{items: array<int, MediaView>, variants: array<int, array<int, array<string, mixed>>>}
	 */
	public function get( int $comment_id ): array {
		$this->prime( array( $comment_id ) );

		return $this->local[ $comment_id ] ?? array(
			'items'    => array(),
			'variants' => array(),
		);
	}

	/**
	 * Drop cached media for a comment (call whenever its media, zone, or visibility changes).
	 *
	 * @param int $comment_id Comment ID.
	 * @return void
	 */
	public function forget( int $comment_id ): void {
		unset( $this->local[ $comment_id ] );
		wp_cache_delete( 'comment:' . $comment_id, self::CACHE_GROUP );
	}
}
