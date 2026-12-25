<?php
/**
 * Unit tests for GDPR PrivacyExporter/PrivacyEraser, Admin capability checks, and AbilitiesRegistrar.
 *
 * @package Snapsay\Tests\Unit\Compliance
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Compliance;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Snapsay\Abilities\AbilitiesRegistrar;
use Snapsay\Api\AdminSettingsController;
use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Audit\EventRepository;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Compliance\PrivacyEraser;
use Snapsay\Compliance\PrivacyExporter;
use Snapsay\Contracts\AttachableInterface;
use Snapsay\Contracts\EmailResolvableAttachableInterface;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Contracts\ModerationServiceInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Moderation\DTO\BulkModerationResult;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Tests\TestCase;

final class PrivacyAndCapabilitiesTest extends TestCase {

	public function test_gdpr_exporter_and_eraser_cover_guest_media_and_anonymize_events(): void {
		Functions\when( 'get_user_by' )->justReturn( false );

		$guest_media = MediaView::from_row(
			array(
				'id'              => 77,
				'uuid'            => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
				'attachable_type' => 'comment',
				'attachable_id'   => 301,
				'context_type'    => 'post',
				'context_id'      => 10,
				'owner_user_id'   => 0,
				'kind'            => 'audio',
				'source'          => 'recording',
				'mime_type'       => 'audio/webm',
				'file_ext'        => 'webm',
				'size_bytes'      => 4096,
				'checksum_sha256' => str_repeat( 'a', 64 ),
				'storage_driver'  => 'local',
				'storage_zone'    => 'public',
				'storage_key'     => '2026/12/aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa/original.webm',
				'status'          => 'attached',
				'is_hidden'       => 0,
				'created_at'      => '2026-12-23 00:00:00',
				'updated_at'      => '2026-12-23 00:00:00',
			)
		);

		$media_repo = new class( $guest_media ) extends MediaRepository {
			public function __construct( private MediaView $item ) {}
			public function find_for_attachables( string $type, array $ids ): array {
				return in_array( 301, $ids, true ) ? array( 301 => array( $this->item ) ) : array();
			}
		};

		$attachable = new class() implements AttachableInterface, EmailResolvableAttachableInterface {
			public function type(): string {
				return 'comment';
			}
			public function resolve( int $attachable_id ): ?AttachableRef {
				return null;
			}
			public function is_visible( int $attachable_id ): bool {
				return true;
			}
			public function user_can_view( int $attachable_id, int $user_id ): bool {
				return true;
			}
			public function user_can_manage( int $attachable_id, int $user_id ): bool {
				return false;
			}
			public function find_ids_by_email( string $email, int $page, int $per_page ): array {
				return 'guest@example.com' === $email ? array( 301 ) : array();
			}
		};

		$registry = new AttachableRegistry();
		$registry->register( $attachable );

		// 1. Export finds the guest's comment attachment via EmailResolvableAttachableInterface.
		$exporter = new PrivacyExporter( $media_repo, $registry );
		$exported = $exporter->export_personal_data( 'guest@example.com', 1 );

		$this->assertTrue( $exported['done'] );
		$this->assertCount( 1, $exported['data'] );
		$this->assertSame( 'snapsay-media-' . $guest_media->uuid, $exported['data'][0]['item_id'] );

		// 2. Eraser purges the guest's media and anonymizes its audit events.
		$purged     = array();
		$anonymized = array();

		$lifecycle = new class( $purged, $media_repo ) extends MediaLifecycleService {
			/** @var array<int, int> */
			public array $purged;
			/** @param array<int, int> $purged */
			public function __construct( array &$purged, MediaRepository $repo ) {
				$this->purged = &$purged;
				$settings     = new class() implements SettingsServiceInterface {
					public function all(): array {
						return array();
					}
					public function get( string $key, mixed $default = null ): mixed {
						return $default;
					}
					public function update( array $values ): array {
						return $values;
					}
				};
				$queue        = new class() implements JobQueueInterface {
					public function enqueue( string $hook, array $args = array(), int $delay_seconds = 0, string $group = 'snapsay' ): void {}
					public function is_pending( string $hook, array $args = array(), string $group = 'snapsay' ): bool {
						return false;
					}
					public function clear_group( string $group = 'snapsay' ): void {}
				};
				$events       = new class() implements EventLoggerInterface {
					public function log( string $entity_type, int $entity_id, string $event_type, string $actor_type = 'system', int $actor_id = 0, array $context = array() ): int {
						return 1;
					}
				};
				parent::__construct( $repo, new VariantRepository(), new StorageRegistry( $settings ), new StorageKeyFactory(), new AttachableRegistry(), $queue, $events );
			}
			public function purge_media( int $media_id ): void {
				$this->purged[] = $media_id;
			}
		};

		$event_repo = new class( $anonymized ) extends EventRepository {
			/** @var array<int, int> */
			public array $anonymized;
			/** @param array<int, int> $anonymized */
			public function __construct( array &$anonymized ) {
				$this->anonymized = &$anonymized;
			}
			public function anonymize_for_media_ids( array $media_ids ): int {
				$this->anonymized = $media_ids;
				return count( $media_ids );
			}
		};

		$eraser = new PrivacyEraser( $media_repo, $lifecycle, $event_repo, $registry );
		$erased = $eraser->erase_personal_data( 'guest@example.com', 1 );

		$this->assertTrue( $erased['items_removed'] );
		$this->assertFalse( $erased['items_retained'] );
		$this->assertTrue( $erased['done'] );
		$this->assertSame( array( 77 ), $purged );
		$this->assertSame( array( 77 ), $anonymized );
	}

	public function test_admin_settings_blocks_moderators_without_manage_cap(): void {
		// Editor / Shop Manager has snapsay_moderate but NOT snapsay_manage or manage_options.
		Functions\when( 'current_user_can' )->justReturn( false );

		$settings = new class() implements SettingsServiceInterface {
			public function all(): array {
				return array();
			}
			public function get( string $key, mixed $default = null ): mixed {
				return $default;
			}
			public function update( array $values ): array {
				return $values;
			}
		};
		$events   = new class() implements EventLoggerInterface {
			public function log( string $entity_type, int $entity_id, string $event_type, string $actor_type = 'system', int $actor_id = 0, array $context = array() ): int {
				return 1;
			}
		};

		if ( ! class_exists( '\WP_REST_Controller' ) ) {
			$this->markTestSkipped( 'WP_REST_Controller not loaded in isolated unit mode.' );
		}

		$controller = new AdminSettingsController( $settings, $events );
		$result     = $controller->can_manage();
		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_abilities_registrar_noops_safely_when_wp_abilities_api_absent(): void {
		$moderation = new class() implements ModerationServiceInterface {
			public function hide( string $uuid, string $reason, int $actor_id, string $actor_type = 'moderator' ): MediaView {
				throw new \LogicException();
			}
			public function unhide( string $uuid, int $actor_id, string $actor_type = 'moderator' ): MediaView {
				throw new \LogicException();
			}
			public function purge( string $uuid, int $actor_id, string $actor_type = 'moderator' ): void {}
			public function bulk_action( array $uuids, string $action, ?string $reason, int $actor_id ): BulkModerationResult {
				return new BulkModerationResult( array(), array() );
			}
		};

		// Neither wp_register_ability nor wp_register_ability_category exist -> must NOT register hooks.
		Actions\expectAdded( 'wp_abilities_api_init' )->never();

		$registrar = new AbilitiesRegistrar( new MediaRepository(), $moderation, new CapabilityManager() );
		$registrar->register();
		$this->assertTrue( true );
	}
}
