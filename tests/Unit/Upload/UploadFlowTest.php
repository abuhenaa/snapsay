<?php
/**
 * End-to-end Milestone 2 lifecycle test: chunked upload -> resume -> CAS complete -> double-complete 409
 * -> GenerateVariantsJob thumbnails -> OrphanSweepJob purge.
 *
 * @package Snapsay\Tests\Unit\Upload
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Upload;

use Brain\Monkey\Functions;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Database\PostCommitQueue;
use Snapsay\Delivery\SignedUrlService;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Inspection\FileInspector;
use Snapsay\Inspection\ImageSanitizer;
use Snapsay\Inspection\MagicBytes;
use Snapsay\Inspection\MediaProbe;
use Snapsay\Inspection\MimeAllowlist;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Policy\DTO\MediaLimits;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;
use Snapsay\Policy\UploadPolicyEvaluator;
use Snapsay\Contracts\UploadPolicyProviderInterface;
use Snapsay\Processing\ImageVariantProcessor;
use Snapsay\Processing\ProcessorRegistry;
use Snapsay\Queue\Jobs\GenerateVariantsJob;
use Snapsay\Scheduler\OrphanSweepJob;
use Snapsay\Settings\SettingsRegistry;
use Snapsay\Storage\Local\LocalStorageDriver;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;
use Snapsay\Upload\ChunkWriter;
use Snapsay\Upload\TokenService;
use Snapsay\Upload\UploadQuotaChecker;
use Snapsay\Upload\UploadService;
use Snapsay\Upload\UploadSessionRepository;
use Snapsay\Tests\TestCase;

final class UploadFlowTest extends TestCase {

	private string $temp_root;

	protected function setUp(): void {
		parent::setUp();
		$this->temp_root = sys_get_temp_dir() . '/snapsay_flow_' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_root, 0777, true );

		$root = $this->temp_root;
		Functions\when( 'wp_salt' )->justReturn( 'flow-test-salt-123456789' );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string|false => json_encode( $data ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $str ): string => trim( strip_tags( $str ) ) );
		Functions\when( 'wp_convert_hr_to_bytes' )->justReturn( 8388608 );
		Functions\when( 'wp_generate_uuid4' )->alias(
			static function (): string {
				$b    = random_bytes( 16 );
				$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
				$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
				return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
			}
		);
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
		Functions\when( 'rest_url' )->alias( static fn( string $p ): string => 'https://example.com/wp-json/' . ltrim( $p, '/' ) );
		Functions\when( 'add_query_arg' )->alias( static fn( array $a, string $u ): string => $u . '?' . http_build_query( $a ) );
	}

	protected function tearDown(): void {
		$this->remove_dir_recursive( $this->temp_root );
		parent::tearDown();
	}

	public function test_full_chunked_upload_cas_double_complete_variants_and_orphan_sweep(): void {
		if ( ! extension_loaded( 'gd' ) && ! extension_loaded( 'imagick' ) ) {
			$this->markTestSkipped( 'GD or Imagick extension required.' );
		}

		// Create a real 900x600 JPEG in memory so thumb_sm (320px) & thumb_md (800px) both downscale.
		$sample_path = $this->temp_root . '/sample.jpg';
		$im          = imagecreatetruecolor( 900, 600 );
		$this->assertNotFalse( $im );
		imagejpeg( $im, $sample_path, 85 );
		imagedestroy( $im );
		$jpeg_bytes = (string) file_get_contents( $sample_path );
		$total_size = strlen( $jpeg_bytes );
		$half       = (int) floor( $total_size / 2 );

		// Lightweight in-memory repositories for pure unit isolation.
		$sessions_repo = new class() extends UploadSessionRepository {
			/** @var array<int, array<string, mixed>> */
			public array $rows = array();
			private int $seq   = 0;

			public function create( array $data ): array {
				++$this->seq;
				$now                   = gmdate( 'Y-m-d H:i:s' );
				$row                   = array_merge(
					array(
						'id'             => $this->seq,
						'received_bytes' => 0,
						'status'         => 'open',
						'media_id'       => null,
						'reject_code'    => null,
						'created_at'     => $now,
						'updated_at'     => $now,
					),
					$data
				);
				$this->rows[ $this->seq ] = $row;
				return $row;
			}

			public function find_by_uuid( string $uuid ): ?array {
				foreach ( $this->rows as $row ) {
					if ( $row['uuid'] === $uuid ) {
						return $row;
					}
				}
				return null;
			}

			public function update_progress( int $session_id, int $received_bytes, string $expires_at ): void {
				$this->rows[ $session_id ]['received_bytes'] = $received_bytes;
				$this->rows[ $session_id ]['expires_at']     = $expires_at;
			}

			public function acquire_completion_lock( int $session_id ): bool {
				$row = $this->rows[ $session_id ] ?? null;
				if ( null === $row || 'open' !== $row['status'] || (int) $row['received_bytes'] !== (int) $row['declared_size'] ) {
					return false;
				}
				$this->rows[ $session_id ]['status'] = 'completing';
				return true;
			}

			public function mark_completed( int $session_id, int $media_id ): void {
				$this->rows[ $session_id ]['status']   = 'completed';
				$this->rows[ $session_id ]['media_id'] = $media_id;
			}

			public function mark_terminal( int $session_id, string $status, ?string $reject_code = null ): void {
				$this->rows[ $session_id ]['status']      = $status;
				$this->rows[ $session_id ]['reject_code'] = $reject_code;
			}

			public function ip_usage_since( string $ip_hash, string $since_utc ): array {
				return array(
					'count' => 0,
					'bytes' => 0,
				);
			}

			public function count_open_for_owner( OwnerIdentity $owner ): int {
				return 0;
			}

			public function find_expired_or_stuck( int $limit = 50, int $stuck_minutes = 10 ): array {
				return array();
			}
		};

		$media_repo = new class() extends MediaRepository {
			/** @var array<int, array<string, mixed>> */
			public array $rows = array();
			private int $seq   = 0;

			public function create( array $data ): MediaView {
				++$this->seq;
				$now                      = gmdate( 'Y-m-d H:i:s' );
				$row                      = array_merge(
					array(
						'id'              => $this->seq,
						'attachable_type' => '',
						'attachable_id'   => 0,
						'is_hidden'       => 0,
						'hidden_reason'   => null,
						'sort_order'      => 0,
						'meta'            => null,
						'attached_at'     => null,
						'created_at'      => $now,
						'updated_at'      => $now,
					),
					$data,
					array(
						'storage_zone' => $data['storage_zone'] instanceof Zone ? $data['storage_zone']->value : (string) $data['storage_zone'],
					)
				);
				$this->rows[ $this->seq ] = $row;
				return MediaView::from_row( $row );
			}

			public function find_by_id( int $id ): ?MediaView {
				return isset( $this->rows[ $id ] ) ? MediaView::from_row( $this->rows[ $id ] ) : null;
			}

			public function find_by_uuid( string $uuid ): ?MediaView {
				foreach ( $this->rows as $row ) {
					if ( $row['uuid'] === $uuid ) {
						return MediaView::from_row( $row );
					}
				}
				return null;
			}

			public function count_staged_for_owner( OwnerIdentity $owner ): int {
				return 0;
			}

			public function set_status( int $media_id, string $status ): void {
				if ( isset( $this->rows[ $media_id ] ) ) {
					$this->rows[ $media_id ]['status'] = $status;
				}
			}

			public function set_variants_state( int $media_id, string $state ): void {
				if ( isset( $this->rows[ $media_id ] ) ) {
					$this->rows[ $media_id ]['variants_state'] = $state;
				}
			}

			public function delete( int $media_id ): void {
				unset( $this->rows[ $media_id ] );
			}

			public function find_expired_staged( int $limit = 50 ): array {
				$expired = array();
				foreach ( $this->rows as $row ) {
					if ( 'staged' === $row['status'] ) {
						$expired[] = MediaView::from_row( $row );
					}
				}
				return $expired;
			}
		};

		$variant_repo = new class() extends VariantRepository {
			/** @var array<string, array<string, mixed>> */
			public array $rows = array();

			public function upsert( int $media_id, string $variant, array $data ): void {
				$this->rows[ $media_id . ':' . $variant ] = array_merge(
					array(
						'media_id' => $media_id,
						'variant'  => $variant,
					),
					$data
				);
			}

			public function find_one( int $media_id, string $variant ): ?array {
				return $this->rows[ $media_id . ':' . $variant ] ?? null;
			}

			public function delete_for_media( int $media_id ): void {
				foreach ( array_keys( $this->rows ) as $k ) {
					if ( str_starts_with( $k, $media_id . ':' ) ) {
						unset( $this->rows[ $k ] );
					}
				}
			}
		};

		$tx = new class() implements TransactionManagerInterface {
			private PostCommitQueue $queue;
			public function __construct() {
				$this->queue = new PostCommitQueue();
			}
			public function run( callable $callback ): mixed {
				$result = $callback();
				$this->queue->flush();
				return $result;
			}
			public function in_transaction(): bool {
				return false;
			}
			public function post_commit(): PostCommitQueue {
				return $this->queue;
			}
		};

		$settings = new class() implements SettingsServiceInterface {
			/** @var array<string, mixed> */
			private array $vals;
			public function __construct() {
				$this->vals = ( new SettingsRegistry() )->defaults();
			}
			public function all(): array {
				return $this->vals;
			}
			public function get( string $key, mixed $default = null ): mixed {
				return $this->vals[ $key ] ?? $default;
			}
			public function update( array $values ): array {
				$this->vals = array_merge( $this->vals, $values );
				return $this->vals;
			}
		};

		$events = new class() implements EventLoggerInterface {
			public function log( string $entity_type, int $entity_id, string $event_type, string $actor_type = 'system', int $actor_id = 0, array $context = array() ): int {
				return 1;
			}
		};

		$enqueued_jobs = array();
		$queue         = new class( $enqueued_jobs ) implements JobQueueInterface {
			/** @var array<int, array{hook: string, args: array<string, mixed>}> */
			public array $jobs;
			/**
			 * Constructor.
			 *
			 * @param array<int, array{hook: string, args: array<string, mixed>}> $jobs Capture array.
			 */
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

		$guard       = new PrivateZoneGuard();
		$key_factory = new StorageKeyFactory();
		$local       = new LocalStorageDriver( $guard, $key_factory );
		$storage     = new StorageRegistry( $settings );
		$storage->register( $local );

		$policy = new UploadPolicyEvaluator();
		$policy->register(
			new class() implements UploadPolicyProviderInterface {
				public function id(): string {
					return 'allow_all';
				}
				public function priority(): int {
					return 10;
				}
				public function evaluate( UploadContext $ctx ): PolicyDecision {
					return PolicyDecision::allow( new MediaLimits() );
				}
			}
		);

		$processors = new ProcessorRegistry();
		$processors->register( new ImageVariantProcessor() );

		$tokens      = new TokenService();
		$signed_urls = new SignedUrlService( $tokens );
		$url_res     = new UrlResolver( $storage, $signed_urls );
		$chunks      = new ChunkWriter( $guard );

		$service = new UploadService(
			$sessions_repo,
			$media_repo,
			$variant_repo,
			$tx,
			$events,
			$settings,
			$policy,
			new UploadQuotaChecker( $sessions_repo, $media_repo, $settings ),
			$tokens,
			$chunks,
			new FileInspector( new MimeAllowlist(), new MagicBytes(), new ImageSanitizer(), new MediaProbe() ),
			new MimeAllowlist(),
			$storage,
			$key_factory,
			$url_res,
			$processors,
			$queue
		);

		$owner  = new OwnerIdentity( 42, null );
		$config = $service->build_composer_config( 'post', 100, $owner );
		$this->assertTrue( $config['enabled'] );
		$this->assertIsString( $config['upload_ticket'] );

		// 1. Create upload session.
		$session = $service->create_session(
			array(
				'upload_ticket' => $config['upload_ticket'],
				'context_type'  => 'post',
				'context_id'    => 100,
				'kind'          => 'image',
				'source'        => 'upload',
				'declared_mime' => 'image/jpeg',
				'declared_size' => $total_size,
			),
			$owner,
			str_repeat( 'a', 64 )
		);

		$uuid  = (string) $session['session_uuid'];
		$token = (string) $session['session_token'];

		// 2. Upload chunk 1, verify resume offset, upload chunk 2.
		$p1 = $service->append_chunk( $uuid, $token, $owner, 0, substr( $jpeg_bytes, 0, $half ) );
		$this->assertSame( $half, $p1['received_bytes'] );

		$status = $service->get_session_status( $uuid, $token, $owner );
		$this->assertSame( $half, $status['received_bytes'] );

		$p2 = $service->append_chunk( $uuid, $token, $owner, $half, substr( $jpeg_bytes, $half ) );
		$this->assertSame( $total_size, $p2['received_bytes'] );
		$this->assertSame( 0, $p2['remaining_bytes'] );

		// 3. Complete session (CAS open -> completing -> completed).
		$completed = $service->complete_session( $uuid, $token, $owner, array( 'alt_text' => 'Review photo' ) );
		$this->assertSame( 'image/jpeg', $completed['mime_type'] );
		$this->assertSame( 900, $completed['width'] );
		$this->assertSame( 600, $completed['height'] );
		$this->assertSame( 'Review photo', $completed['alt_text'] );
		$this->assertStringContainsString( '/stream?', (string) $completed['preview_url'] );
		$this->assertCount( 1, $enqueued_jobs );
		$this->assertSame( GenerateVariantsJob::HOOK, $enqueued_jobs[0]['hook'] );

		// 4. Double-complete returns 409 Conflict!
		try {
			$service->complete_session( $uuid, $token, $owner );
			$this->fail( 'Expected 409 on double complete.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 409, $e->http_status );
			$this->assertSame( 'snapsay_session_not_completable', $e->error_code );
		}

		// 5. Run GenerateVariantsJob -> produces thumb_sm (320px) and thumb_md (800px) in Private zone.
		$var_job = new GenerateVariantsJob( $media_repo, $variant_repo, $processors, $storage, $key_factory, $guard );
		$var_job->handle( $enqueued_jobs[0]['args'] );

		$media_id = (int) $enqueued_jobs[0]['args']['media_id'];
		$thumb_sm = $variant_repo->find_one( $media_id, 'thumb_sm' );
		$thumb_md = $variant_repo->find_one( $media_id, 'thumb_md' );

		$this->assertIsArray( $thumb_sm );
		$this->assertSame( 'ready', $thumb_sm['status'] );
		$this->assertSame( 320, $thumb_sm['width'] );
		$this->assertTrue( $local->exists( (string) $thumb_sm['storage_key'], Zone::Private ) );

		$this->assertIsArray( $thumb_md );
		$this->assertSame( 'ready', $thumb_md['status'] );
		$this->assertSame( 800, $thumb_md['width'] );
		$this->assertTrue( $local->exists( (string) $thumb_md['storage_key'], Zone::Private ) );

		$staged_media = $media_repo->find_by_id( $media_id );
		$this->assertNotNull( $staged_media );
		$this->assertSame( 'ready', $staged_media->variants_state );

		// 6. Run OrphanSweepJob -> purges expired staged media + deletes original & thumbnails from disk.
		$sweep  = new OrphanSweepJob( $sessions_repo, $media_repo, $variant_repo, $storage, $key_factory, $chunks, $events );
		$result = $sweep->run();

		$this->assertSame( 1, $result['purged_media'] );
		$this->assertNull( $media_repo->find_by_id( $media_id ) );
		$this->assertFalse( $local->exists( $staged_media->storage_key, Zone::Private ) );
		$this->assertFalse( $local->exists( (string) $thumb_sm['storage_key'], Zone::Private ) );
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
