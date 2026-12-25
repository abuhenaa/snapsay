<?php
/**
 * Unit tests for ModerationService (hide, unhide, purge, bulk limit <= 50).
 *
 * @package Snapsay\Tests\Unit\Moderation
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Moderation;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Hooks;
use Snapsay\Database\PostCommitQueue;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Moderation\ModerationService;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Tests\TestCase;

final class ModerationServiceTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_key' )->alias( static fn( string $k ): string => strtolower( preg_replace( '/[^a-z0-9_-]/i', '', $k ) ?? '' ) );
	}

	public function test_hide_unhide_and_bulk_cap_enforced(): void {
		$uuid       = '11111111-1111-4111-8111-111111111111';
		$media_repo = new class( $uuid ) extends MediaRepository {
			/** @var array<int, array<string, mixed>> */
			public array $rows;
			public function __construct( string $uuid ) {
				$now           = '2026-12-23 00:00:00';
				$this->rows[1] = array(
					'id'                => 1,
					'uuid'              => $uuid,
					'upload_session_id' => 1,
					'attachable_type'   => 'comment',
					'attachable_id'     => 10,
					'context_type'      => 'post',
					'context_id'        => 5,
					'owner_user_id'     => 2,
					'owner_guest_hash'  => null,
					'kind'              => 'image',
					'source'            => 'upload',
					'mime_type'         => 'image/jpeg',
					'file_ext'          => 'jpg',
					'size_bytes'        => 1000,
					'checksum_sha256'   => str_repeat( 'a', 64 ),
					'storage_driver'    => 'local',
					'storage_zone'      => 'public',
					'storage_key'       => '2026/12/' . $uuid . '/original.jpg',
					'status'            => 'attached',
					'is_hidden'         => 0,
					'hidden_reason'     => null,
					'created_at'        => $now,
					'updated_at'        => $now,
				);
			}
			public function find_by_uuid( string $uuid ): ?MediaView {
				foreach ( $this->rows as $row ) {
					if ( $row['uuid'] === $uuid ) {
						return MediaView::from_row( $row );
					}
				}
				return null;
			}
			public function find_by_id( int $id ): ?MediaView {
				return isset( $this->rows[ $id ] ) ? MediaView::from_row( $this->rows[ $id ] ) : null;
			}
			public function set_hidden( int $media_id, bool $hidden, ?string $reason ): void {
				$this->rows[ $media_id ]['is_hidden']     = $hidden ? 1 : 0;
				$this->rows[ $media_id ]['hidden_reason'] = $hidden ? $reason : null;
			}
		};

		$reconciled = array();
		$lifecycle  = new class( $reconciled, $media_repo ) extends MediaLifecycleService {
			/** @var array<int, int> */
			public array $reconciled;
			/** @param array<int, int> $reconciled */
			public function __construct( array &$reconciled, MediaRepository $repo ) {
				$this->reconciled = &$reconciled;
				$settings         = new class() implements SettingsServiceInterface {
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
				$queue            = new class() implements JobQueueInterface {
					public function enqueue( string $hook, array $args = array(), int $delay_seconds = 0, string $group = 'snapsay' ): void {}
					public function is_pending( string $hook, array $args = array(), string $group = 'snapsay' ): bool {
						return false;
					}
					public function clear_group( string $group = 'snapsay' ): void {}
				};
				$events           = new class() implements EventLoggerInterface {
					public function log( string $entity_type, int $entity_id, string $event_type, string $actor_type = 'system', int $actor_id = 0, array $context = array() ): int {
						return 1;
					}
				};
				parent::__construct( $repo, new VariantRepository(), new StorageRegistry( $settings ), new StorageKeyFactory(), new AttachableRegistry(), $queue, $events );
			}
			public function reconcile_media( int $media_id ): bool {
				$this->reconciled[] = $media_id;
				return true;
			}
		};

		$tx = new class() implements TransactionManagerInterface {
			private PostCommitQueue $queue;
			public function __construct() {
				$this->queue = new PostCommitQueue();
			}
			public function run( callable $callback ): mixed {
				$res = $callback();
				$this->queue->flush();
				return $res;
			}
			public function in_transaction(): bool {
				return false;
			}
			public function post_commit(): PostCommitQueue {
				return $this->queue;
			}
		};

		$events = new class() implements EventLoggerInterface {
			/** @var array<int, string> */
			public array $logged = array();
			public function log( string $entity_type, int $entity_id, string $event_type, string $actor_type = 'system', int $actor_id = 0, array $context = array() ): int {
				$this->logged[] = $event_type;
				return 1;
			}
		};

		$service = new ModerationService( $media_repo, $lifecycle, $tx, $events );

		Actions\expectDone( Hooks::MEDIA_HIDDEN )->once();
		$hidden = $service->hide( $uuid, 'ai_nsfw', 9, 'addon' );
		$this->assertTrue( $hidden->is_hidden );
		$this->assertSame( 'ai_nsfw', $hidden->hidden_reason );
		$this->assertSame( array( 1 ), $reconciled );

		Actions\expectDone( Hooks::MEDIA_UNHIDDEN )->once();
		$unhidden = $service->unhide( $uuid, 9 );
		$this->assertFalse( $unhidden->is_hidden );
		$this->assertSame( array( 1, 1 ), $reconciled );

		// 51 UUIDs exceeds MAX_BULK_ITEMS (50) -> 422.
		$too_many = array_map( static fn( int $i ): string => sprintf( '00000000-0000-4000-8000-%012d', $i ), range( 1, 51 ) );
		try {
			$service->bulk_action( $too_many, 'hide', 'moderator', 9 );
			$this->fail( 'Expected bulk limit exception.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 422, $e->http_status );
			$this->assertSame( 'snapsay_invalid_bulk_batch', $e->error_code );
		}
	}
}
