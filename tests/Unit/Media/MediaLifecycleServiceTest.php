<?php
/**
 * Unit tests for MediaLifecycleService (zone promotion, demotion, D20 hide, rapid flips, purge).
 *
 * @package Snapsay\Tests\Unit\Media
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Media;

use Brain\Monkey\Functions;
use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Contracts\AttachableInterface;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Queue\Jobs\PurgeMediaJob;
use Snapsay\Storage\Local\LocalStorageDriver;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;
use Snapsay\Tests\TestCase;

final class MediaLifecycleServiceTest extends TestCase {

	private string $temp_root;

	protected function setUp(): void {
		parent::setUp();
		$this->temp_root = sys_get_temp_dir() . '/snapsay_life_' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_root, 0777, true );

		$root = $this->temp_root;
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $root,
				'baseurl' => 'https://example.com/wp-content/uploads',
			)
		);
		Functions\when( 'get_option' )->justReturn( 'abcdef012345' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $d ): bool => is_dir( $d ) || mkdir( $d, 0777, true ) );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $f ): void {
				if ( is_file( $f ) ) {
					unlink( $f );
				}
			}
		);
	}

	protected function tearDown(): void {
		$this->remove_dir_recursive( $this->temp_root );
		parent::tearDown();
	}

	public function test_promote_demote_rapid_flip_and_purge_move_files_and_variants_cleanly(): void {
		$keys     = new StorageKeyFactory();
		$guard    = new PrivateZoneGuard();
		$local    = new LocalStorageDriver( $guard, $keys );
		$settings = new class() implements SettingsServiceInterface {
			public function all(): array {
				return array( 'storage_driver' => 'local' );
			}
			public function get( string $key, mixed $default = null ): mixed {
				return 'storage_driver' === $key ? 'local' : $default;
			}
			public function update( array $values ): array {
				return $values;
			}
		};
		$storage  = new StorageRegistry( $settings );
		$storage->register( $local );

		$uuid       = 'c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab';
		$orig_key   = $keys->make( $uuid, 'original', 'jpg', '2026-12-14 00:00:00' );
		$thumb_key  = $keys->make( $uuid, 'thumb_sm', 'jpg', '2026-12-14 00:00:00' );
		$sample_src = $this->temp_root . '/img.jpg';
		file_put_contents( $sample_src, 'fake-image-bytes' );

		$local->put_file( $orig_key, Zone::Private, $sample_src, 'image/jpeg' );
		$local->put_file( $thumb_key, Zone::Private, $sample_src, 'image/jpeg' );

		$media_repo = new class( $uuid, $orig_key ) extends MediaRepository {
			/** @var array<int, array<string, mixed>> */
			public array $rows = array();
			public function __construct( string $uuid, string $orig_key ) {
				$now            = gmdate( 'Y-m-d H:i:s' );
				$this->rows[1] = array(
					'id'                => 1,
					'uuid'              => $uuid,
					'upload_session_id' => 1,
					'attachable_type'   => 'comment',
					'attachable_id'     => 50,
					'context_type'      => 'post',
					'context_id'        => 10,
					'owner_user_id'     => 2,
					'owner_guest_hash'  => null,
					'kind'              => 'image',
					'source'            => 'upload',
					'mime_type'         => 'image/jpeg',
					'file_ext'          => 'jpg',
					'size_bytes'        => 16,
					'duration_ms'       => null,
					'width'             => 100,
					'height'            => 100,
					'alt_text'          => null,
					'checksum_sha256'   => str_repeat( 'a', 64 ),
					'storage_driver'    => 'local',
					'storage_zone'      => 'private',
					'storage_key'       => $orig_key,
					'status'            => 'attached',
					'is_hidden'         => 0,
					'hidden_reason'     => null,
					'variants_state'    => 'ready',
					'sort_order'        => 0,
					'meta'              => null,
					'expires_at'        => null,
					'attached_at'       => $now,
					'created_at'        => $now,
					'updated_at'        => $now,
				);
			}
			public function find_by_id( int $id ): ?MediaView {
				return isset( $this->rows[ $id ] ) ? MediaView::from_row( $this->rows[ $id ] ) : null;
			}
			public function find_for_attachable( string $type, int $id ): array {
				return isset( $this->rows[1] ) ? array( MediaView::from_row( $this->rows[1] ) ) : array();
			}
			public function set_zone( int $media_id, Zone $zone ): void {
				$this->rows[ $media_id ]['storage_zone'] = $zone->value;
			}
			public function set_status( int $media_id, string $status ): void {
				$this->rows[ $media_id ]['status'] = $status;
			}
			public function delete( int $media_id ): void {
				unset( $this->rows[ $media_id ] );
			}
		};

		$variant_repo = new class( $thumb_key ) extends VariantRepository {
			/** @var array<int, array<int, array<string, mixed>>> */
			public array $rows;
			public function __construct( string $thumb_key ) {
				$this->rows = array(
					1 => array(
						array(
							'media_id'       => 1,
							'variant'        => 'thumb_sm',
							'storage_driver' => 'local',
							'storage_zone'   => 'private',
							'storage_key'    => $thumb_key,
							'status'         => 'ready',
						),
					),
				);
			}
			public function find_for_media_ids( array $media_ids ): array {
				return $this->rows;
			}
			public function set_zone( int $media_id, string $variant, Zone $zone ): void {
				$this->rows[ $media_id ][0]['storage_zone'] = $zone->value;
			}
			public function delete_for_media( int $media_id ): void {
				unset( $this->rows[ $media_id ] );
			}
		};

		$comment_visible = true;
		$attachable      = new class( $comment_visible ) implements AttachableInterface {
			public bool $visible;
			public function __construct( bool &$visible ) {
				$this->visible = &$visible;
			}
			public function type(): string {
				return 'comment';
			}
			public function resolve( int $attachable_id ): ?AttachableRef {
				return new AttachableRef( 'comment', $attachable_id, 'post', 10, 2 );
			}
			public function is_visible( int $attachable_id ): bool {
				return $this->visible;
			}
			public function user_can_view( int $attachable_id, int $user_id ): bool {
				return true;
			}
			public function user_can_manage( int $attachable_id, int $user_id ): bool {
				return false;
			}
		};

		$registry = new AttachableRegistry();
		$registry->register( $attachable );

		$queued = array();
		$queue  = new class( $queued ) implements JobQueueInterface {
			/** @var array<int, array{hook: string, args: array<string, mixed>}> */
			public array $jobs;
			/** @param array<int, array{hook: string, args: array<string, mixed>}> $jobs */
			public function __construct( array &$jobs ) {
				$this->jobs = &$jobs;
			}
			public function enqueue( string $hook, array $args = array(), int $delay_seconds = 0, string $group = 'snapsay' ): void {
				$this->jobs[] = array(
					'hook' => $hook,
					'args' => $args,
				);
			}
			public function is_pending( string $hook, array $args = array(), string $group = 'snapsay' ): bool {
				return false;
			}
			public function clear_group( string $group = 'snapsay' ): void {}
		};

		$events = new class() implements EventLoggerInterface {
			public function log( string $entity_type, int $entity_id, string $event_type, string $actor_type = 'system', int $actor_id = 0, array $context = array() ): int {
				return 1;
			}
		};

		$service = new MediaLifecycleService( $media_repo, $variant_repo, $storage, $keys, $registry, $queue, $events );

		// 1. Approved comment -> promotes Private to Public (original + thumbnail).
		$service->attachable_changed( 'comment', 50 );
		$this->assertTrue( $local->exists( $orig_key, Zone::Public ) );
		$this->assertTrue( $local->exists( $thumb_key, Zone::Public ) );
		$this->assertFalse( $local->exists( $orig_key, Zone::Private ) );

		// 2. Rapid approve -> spam -> approve converges cleanly.
		$comment_visible = false;
		$service->attachable_changed( 'comment', 50 );
		$this->assertTrue( $local->exists( $orig_key, Zone::Private ) );
		$this->assertFalse( $local->exists( $orig_key, Zone::Public ) );

		$comment_visible = true;
		$service->attachable_changed( 'comment', 50 );
		$this->assertTrue( $local->exists( $orig_key, Zone::Public ) );

		// 3. Per-media D20 hide forces Private even when comment is approved.
		$media_repo->rows[1]['is_hidden'] = 1;
		$service->attachable_changed( 'comment', 50 );
		$this->assertTrue( $local->exists( $orig_key, Zone::Private ) );
		$this->assertFalse( $local->exists( $orig_key, Zone::Public ) );

		// 4. Comment deleted -> marks purging, enqueues PurgeMediaJob, purge_media removes everything.
		$service->attachable_deleted( 'comment', 50 );
		$this->assertCount( 1, $queued );
		$this->assertSame( PurgeMediaJob::HOOK, $queued[0]['hook'] );

		$service->purge_media( 1 );
		$this->assertNull( $media_repo->find_by_id( 1 ) );
		$this->assertFalse( $local->exists( $orig_key, Zone::Private ) );
		$this->assertFalse( $local->exists( $thumb_key, Zone::Private ) );
		$this->assertFalse( $local->exists( $orig_key, Zone::Public ) );
	}

	private function remove_dir_recursive( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) ?: array() as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $path ) ) {
				$this->remove_dir_recursive( $path );
			} else {
				unlink( $path );
			}
		}
		rmdir( $dir );
	}
}
