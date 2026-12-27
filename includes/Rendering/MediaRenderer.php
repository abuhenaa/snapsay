<?php
/**
 * Turns attached MediaView items into viewer-aware presentation arrays and server-rendered gallery HTML.
 *
 * @package Snapsay\Rendering
 */

declare(strict_types=1);

namespace Snapsay\Rendering;

use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Core\Hooks;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Media\DTO\MediaView;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaRenderer {

	/**
	 * Constructor.
	 *
	 * @param AttachableRegistry $attachables Attachable registry.
	 * @param UrlResolver        $urls        URL resolver.
	 * @param TemplateLoader     $templates   Template loader.
	 */
	public function __construct(
		private readonly AttachableRegistry $attachables,
		private readonly UrlResolver $urls,
		private readonly TemplateLoader $templates
	) {}

	/**
	 * Present the media the current viewer is allowed to see for one attachable.
	 *
	 * Public visitors see only approved, non-hidden media. The author and moderators also see pending media
	 * (badged), and moderators additionally see hidden media.
	 *
	 * @param string                                         $type     Attachable type.
	 * @param int                                            $id       Attachable ID.
	 * @param array<int, MediaView>                          $items    Attached media.
	 * @param array<int, array<int, array<string, mixed>>>   $variants Variant rows keyed by media ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function items_for_viewer( string $type, int $id, array $items, array $variants ): array {
		if ( array() === $items ) {
			return array();
		}

		$attachable = $this->attachables->find( $type );
		if ( null === $attachable ) {
			return array();
		}

		$user_id = get_current_user_id();
		$public  = $attachable->is_visible( $id );
		$manager = $attachable->user_can_manage( $id, $user_id );

		if ( ! $public && ! $manager && ! $attachable->user_can_view( $id, $user_id ) ) {
			return array();
		}

		$out = array();
		foreach ( $items as $media ) {
			if ( $media->is_hidden && ! $manager ) {
				continue;
			}

			$state = $media->is_hidden ? 'hidden' : ( $public ? 'public' : 'pending' );
			$out[] = $this->present( $media, $variants[ $media->id ] ?? array(), $state, $manager );
		}

		return $out;
	}

	/**
	 * Build the presentation array for one media item (shared by templates and REST).
	 *
	 * @param MediaView                      $media         Media item.
	 * @param array<int, array<string, mixed>> $variant_rows  Variant rows for this media.
	 * @param string                         $state         'public' | 'pending' | 'hidden'.
	 * @param bool                           $for_moderator Whether URLs are generated for a moderator.
	 * @return array<string, mixed>
	 */
	public function present( MediaView $media, array $variant_rows, string $state, bool $for_moderator ): array {
		$by_name = array();
		foreach ( $variant_rows as $row ) {
			if ( isset( $row['variant'] ) && is_string( $row['variant'] ) ) {
				$by_name[ $row['variant'] ] = $row;
			}
		}

		$full_url = $this->urls->resolve( $media, null, null, $for_moderator );
		$src      = $full_url;
		$thumb    = null;

		foreach ( array( 'thumb_md', 'thumb_sm', 'poster' ) as $name ) {
			if ( isset( $by_name[ $name ] ) && 'ready' === ( $by_name[ $name ]['status'] ?? '' ) && ! empty( $by_name[ $name ]['storage_key'] ) ) {
				$url = $this->urls->resolve( $media, $name, $by_name[ $name ], $for_moderator );
				if ( 'thumb_md' === $name ) {
					$src = $url;
				}
				$thumb = $thumb ?? $url;
			}
		}

		$peaks = null;
		if ( 'audio' === $media->kind && isset( $by_name['waveform']['meta'] ) && is_string( $by_name['waveform']['meta'] ) ) {
			$decoded = json_decode( $by_name['waveform']['meta'], true );
			if ( is_array( $decoded ) && isset( $decoded['peaks'] ) && is_array( $decoded['peaks'] ) ) {
				$peaks = array_map( 'intval', array_values( $decoded['peaks'] ) );
			}
		}

		$presented = array(
			'uuid'           => $media->uuid,
			'kind'           => $media->kind,
			'source'         => $media->source,
			'mime_type'      => $media->mime_type,
			'size_bytes'     => $media->size_bytes,
			'duration_ms'    => $media->duration_ms,
			'width'          => $media->width,
			'height'         => $media->height,
			'alt_text'       => $media->alt_text ?? '',
			'url'            => $full_url,
			'src'            => $src,
			'thumb_url'      => $thumb,
			'waveform_peaks' => $peaks,
			'state'          => $state,
		);

		$filtered = apply_filters( Hooks::PRESENT_MEDIA_ITEM, $presented, $media, $by_name, $state, $for_moderator );

		return is_array( $filtered ) ? $filtered : $presented;
	}

	/**
	 * Render the gallery HTML for already-presented items.
	 *
	 * @param string                           $type      Attachable type.
	 * @param int                              $id        Attachable ID.
	 * @param array<int, array<string, mixed>> $presented Presented items.
	 * @param array<int, MediaView>            $items     Raw media (passed to the render filter).
	 * @return string
	 */
	public function render( string $type, int $id, array $presented, array $items ): string {
		if ( array() === $presented ) {
			return '';
		}

		$item_html = array();
		foreach ( $presented as $item ) {
			$template = match ( (string) $item['kind'] ) {
				'audio' => 'media-item-audio',
				'video' => 'media-item-video',
				default => 'media-item-image',
			};
			$item_html[] = $this->templates->render( $template, array( 'item' => $item ) );
		}

		$html = $this->templates->render(
			'media-gallery',
			array(
				'items_html' => $item_html,
				'count'      => count( $item_html ),
			)
		);

		$attachable = $this->attachables->find( $type );
		$ref        = null !== $attachable ? $attachable->resolve( $id ) : null;
		$filtered   = apply_filters( Hooks::RENDER_MEDIA_HTML, $html, $items, $ref );

		$this->enqueue_styles();

		return is_string( $filtered ) ? $filtered : $html;
	}

	/**
	 * Enqueue the tiny base display stylesheet when it has been built.
	 *
	 * @return void
	 */
	private function enqueue_styles(): void {
		if ( ! defined( 'SNAPSAY_DIR' ) || ! defined( 'SNAPSAY_URL' ) || ! defined( 'SNAPSAY_VERSION' ) ) {
			return;
		}

		if ( is_file( SNAPSAY_DIR . 'build/composer/display.css' ) ) {
			wp_enqueue_style( 'snapsay-display', SNAPSAY_URL . 'build/composer/display.css', array(), SNAPSAY_VERSION );
		}
	}
}
