<?php
/**
 * GDPR personal data eraser: purges user + guest media and anonymizes audit events in batches of 50.
 *
 * @package Snapsay\Compliance
 */

declare(strict_types=1);

namespace Snapsay\Compliance;

use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Audit\EventRepository;
use Snapsay\Contracts\EmailResolvableAttachableInterface;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrivacyEraser {

	public const BATCH_SIZE = 50;

	/**
	 * Constructor.
	 *
	 * @param MediaRepository       $media       Media repository.
	 * @param MediaLifecycleService $lifecycle   Lifecycle service (purges files + variants + row).
	 * @param EventRepository       $events      Audit event repository (anonymization).
	 * @param AttachableRegistry    $attachables Attachable registry.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly MediaLifecycleService $lifecycle,
		private readonly EventRepository $events,
		private readonly AttachableRegistry $attachables
	) {}

	/**
	 * Register WordPress GDPR eraser filter.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Register Snapsay eraser callback.
	 *
	 * @param mixed $erasers Existing erasers.
	 * @return mixed
	 */
	public function register_eraser( mixed $erasers ): mixed {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}

		$erasers['snapsay-media'] = array(
			'eraser_friendly_name' => __( 'Snapsay Comment & Review Media', 'snapsay' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);

		return $erasers;
	}

	/**
	 * Erase one batch of user & guest media and anonymize related snapsay_events rows.
	 *
	 * @param string $email_address User or guest email address.
	 * @param int    $page          1-based batch page number.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public function erase_personal_data( string $email_address, int $page = 1 ): array {
		$page          = max( 1, $page );
		$media_ids     = array();
		$has_more      = false;
		$items_removed = false;

		$user = get_user_by( 'email', $email_address );
		if ( $user instanceof \WP_User ) {
			$user_id = (int) $user->ID;
			// Always query page 1 for user rows because purged items are deleted on each batch; skip already-purging rows.
			$user_items = $this->media->find_for_owner_user( $user_id, 1, self::BATCH_SIZE, true );
			if ( count( $user_items ) === self::BATCH_SIZE ) {
				$has_more = true;
			}
			foreach ( $user_items as $item ) {
				$media_ids[ $item->id ] = $item->id;
			}

			if ( $this->events->anonymize_actor( $user_id ) > 0 ) {
				$items_removed = true;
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
					$media_ids[ $item->id ] = $item->id;
				}
			}
		}

		$id_list = array_values( $media_ids );
		if ( array() !== $id_list ) {
			$this->events->anonymize_for_media_ids( $id_list );
		}

		$retained = false;
		$messages = array();

		foreach ( $id_list as $media_id ) {
			try {
				$this->lifecycle->purge_media( $media_id );
				$items_removed = true;
			} catch ( \Throwable $e ) {
				unset( $e );
				$retained   = true;
				$messages[] = __( 'One or more media files could not be removed from storage and will be retried.', 'snapsay' );
			}
		}

		return array(
			'items_removed'  => $items_removed,
			'items_retained' => $retained,
			'messages'       => array_values( array_unique( $messages ) ),
			'done'           => ! $has_more,
		);
	}
}
