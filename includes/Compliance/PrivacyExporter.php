<?php
/**
 * GDPR personal data exporter for registered users and guest commenters (paginated batches of 50).
 *
 * @package Snapsay\Compliance
 */

declare(strict_types=1);

namespace Snapsay\Compliance;

use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Contracts\EmailResolvableAttachableInterface;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrivacyExporter {

	public const BATCH_SIZE = 50;

	/**
	 * Constructor.
	 *
	 * @param MediaRepository    $media       Media repository.
	 * @param AttachableRegistry $attachables Attachable registry.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly AttachableRegistry $attachables
	) {}

	/**
	 * Register WordPress GDPR exporter filter.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
	}

	/**
	 * Register Snapsay exporter callback.
	 *
	 * @param mixed $exporters Existing exporters.
	 * @return mixed
	 */
	public function register_exporter( mixed $exporters ): mixed {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}

		$exporters['snapsay-media'] = array(
			'exporter_friendly_name' => __( 'Snapsay Comment & Review Media', 'snapsay' ),
			'callback'               => array( $this, 'export_personal_data' ),
		);

		return $exporters;
	}

	/**
	 * Export one paginated batch of media items associated with the given email address.
	 *
	 * @param string $email_address User or guest email address.
	 * @param int    $page          1-based batch page number.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export_personal_data( string $email_address, int $page = 1 ): array {
		$page      = max( 1, $page );
		$collected = array();
		$has_more  = false;

		$user = get_user_by( 'email', $email_address );
		if ( $user instanceof \WP_User ) {
			$user_items = $this->media->find_for_owner_user( (int) $user->ID, $page, self::BATCH_SIZE );
			if ( count( $user_items ) === self::BATCH_SIZE ) {
				$has_more = true;
			}
			foreach ( $user_items as $item ) {
				$collected[ $item->id ] = $item;
			}
		}

		foreach ( $this->attachables->all() as $attachable ) {
			if ( ! $attachable instanceof EmailResolvableAttachableInterface ) {
				continue;
			}
			$ids = $attachable->find_ids_by_email( $email_address, $page, self::BATCH_SIZE );
			if ( count( $ids ) === self::BATCH_SIZE ) {
				$has_more = true;
			}
			if ( array() === $ids ) {
				continue;
			}
			$grouped = $this->media->find_for_attachables( $attachable->type(), $ids );
			foreach ( $grouped as $list ) {
				foreach ( $list as $item ) {
					$collected[ $item->id ] = $item;
				}
			}
		}

		$export_items = array();
		foreach ( $collected as $media ) {
			$export_items[] = $this->format_export_item( $media );
		}

		return array(
			'data' => $export_items,
			'done' => ! $has_more,
		);
	}

	/**
	 * Format a single MediaView for WordPress personal data export.
	 *
	 * @param MediaView $media Media item.
	 * @return array<string, mixed>
	 */
	private function format_export_item( MediaView $media ): array {
		return array(
			'group_id'          => 'snapsay-media',
			'group_label'       => __( 'Snapsay Media Attachments', 'snapsay' ),
			'group_description' => __( 'Photos, voice notes, and video clips attached to comments or product reviews.', 'snapsay' ),
			'item_id'           => 'snapsay-media-' . $media->uuid,
			'data'              => array(
				array(
					'name'  => __( 'Media UUID', 'snapsay' ),
					'value' => $media->uuid,
				),
				array(
					'name'  => __( 'Kind', 'snapsay' ),
					'value' => $media->kind,
				),
				array(
					'name'  => __( 'MIME Type', 'snapsay' ),
					'value' => $media->mime_type,
				),
				array(
					'name'  => __( 'Size (bytes)', 'snapsay' ),
					'value' => (string) $media->size_bytes,
				),
				array(
					'name'  => __( 'Alt Text', 'snapsay' ),
					'value' => $media->alt_text ?? '',
				),
				array(
					'name'  => __( 'Created (UTC)', 'snapsay' ),
					'value' => $media->created_at,
				),
			),
		);
	}
}
