<?php
/**
 * Regression tests for full-codebase audit fixes (password-protected posts, hidden bitmask,
 * mid-flight variant zone sync, and GDPR eraser excluding purging rows).
 *
 * @package Snapsay\Tests\Unit
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit;

use Brain\Monkey\Functions;
use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Attachable\Comment\CommentAttachable;
use Snapsay\Attachable\Comment\CommentClaimHandler;
use Snapsay\Audit\EventRepository;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Compliance\PrivacyEraser;
use Snapsay\Contracts\MediaProcessorInterface;
use Snapsay\Contracts\StorageDriverInterface;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Processing\DTO\ProcessingContext;
use Snapsay\Processing\DTO\VariantResult;
use Snapsay\Processing\ProcessorRegistry;
use Snapsay\Queue\Jobs\GenerateVariantsJob;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;
use Snapsay\Tests\TestCase;

final class AuditFixesTest extends TestCase {

	private function make_media( array $overrides = array() ): MediaView {
		$row = array_merge(
			array(
				'id'                => 10,
				'uuid'              => '11111111-1111-4111-8111-111111111111',
				'upload_session_id' => null,
				'attachable_type'   => 'comment',
				'attachable_id'     => 77,
				'context_type'      => 'post',
				'context_id'        => 5,
				'owner_user_id'     => 3,
				'owner_guest_hash'  => null,
				'kind'              => 'image',
				'source'            => 'upload',
				'mime_type'         => 'image/jpeg',
				'file_ext'          => 'jpg',
				'size_bytes'        => 1234,
				'duration_ms'       => null,
				'width'             => 800,
				'height'            => 600,
				'alt_text'          => '',
				'checksum_sha256'   => str_repeat( 'a', 64 ),
				'storage_driver'    => 'local',
				'storage_zone'      => 'private',
				'storage_key'       => '2026/12/11/11111111-1111-4111-8111-111111111111/original.jpg',
				'status'            => 'attached',
				'is_hidden'         => 0,
				'hidden_reason'     => null,
				'sort_order'        => 0,
				'variants_state'    => 'pending',
				'expires_at'        => null,
				'created_at'        => '2026-12-23 00:00:00',
				'updated_at'        => '2026-12-23 00:00:00',
			),
			$overrides
		);

		return MediaView::from_row( $row );
	}

	public function test_password_protected_post_comment_is_not_publicly_visible(): void {
		if ( ! class_exists( '\WP_Comment' ) ) {
			eval( 'class WP_Comment { public int $comment_ID = 0; public int $comment_post_ID = 0; public string $comment_approved = "1"; public int $user_id = 0; public string $comment_author_email = ""; }' );
		}
		if ( ! class_exists( '\WP_Post' ) ) {
			eval( 'class WP_Post { public int $ID = 0; public string $post_status = "publish"; public string $post_password = ""; }' );
		}

		$comment                   = new \WP_Comment();
		$comment->comment_ID       = 77;
		$comment->comment_post_ID  = 5;
		$comment->comment_approved = '1';

		$post                = new \WP_Post();
		$post->ID            = 5;
		$post->post_status   = 'publish';
		$post->post_password = 'secret';

		Functions\when( 'get_comment' )->justReturn( $comment );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'is_post_publicly_viewable' )->justReturn( true );

		$attachable = new CommentAttachable( new CapabilityManager() );
		$this->assertFalse( $attachable->is_visible( 77 ) );

		$post->post_password = '';
		$this->assertTrue( $attachable->is_visible( 77 ) );
	}

	public function test_sync_media_kinds_meta_excludes_hidden_items(): void {
		$deleted = false;
		$updated = null;

		Functions\when( 'update_comment_meta' )->alias(
			static function ( int $id, string $key, mixed $val ) use ( &$updated ): bool {
				$updated = array( $id, $key, $val );
				return true;
			}
		);
		Functions\when( 'delete_comment_meta' )->alias(
			static function () use ( &$deleted ): bool {
				$deleted = true;
				return true;
			}
		);
		Functions\when( 'clean_comment_cache' )->justReturn( true );

		$hidden_photo = $this->make_media( array( 'kind' => 'image', 'is_hidden' => 1 ) );
		CommentClaimHandler::sync_media_kinds_meta( 77, array( $hidden_photo ) );
		$this->assertTrue( $deleted );
		$this->assertNull( $updated );

		$visible_audio = $this->make_media( array( 'id' => 11, 'kind' => 'audio', 'is_hidden' => 0 ) );
		CommentClaimHandler::sync_media_kinds_meta( 77, array( $hidden_photo, $visible_audio ) );
		$this->assertSame( array( 77, CommentClaimHandler::META_KINDS, 2 ), $updated );
	}

	public function test_generate_variants_moves_variant_when_parent_zone_changed_mid_flight(): void {
		$private_media = $this->make_media( array( 'storage_zone' => 'private' ) );
		$public_media  = $this->make_media( array( 'storage_zone' => 'public' ) );

		$media_repo = $this->createMock( MediaRepository::class );
		$media_repo->method( 'find_by_id' )
			->willReturnOnConsecutiveCalls( $private_media, $private_media, $public_media );
		$media_repo->expects( $this->once() )->method( 'set_variants_state' )->with( 10, 'ready' );

		$variants_repo = $this->createMock( VariantRepository::class );
		$variants_repo->method( 'find_one' )->willReturn( null );
		$variants_repo->expects( $this->once() )->method( 'upsert' )->with(
			10,
			'thumb_sm',
			$this->callback( static fn( array $data ): bool => 'public' === ( $data['storage_zone'] ?? '' ) )
		);

		$driver = $this->createMock( StorageDriverInterface::class );
		$driver->method( 'id' )->willReturn( 'local' );
		$driver->expects( $this->once() )
			->method( 'move_zone' )
			->with( '2026/12/11/11111111-1111-4111-8111-111111111111/thumb_sm.jpg', Zone::Private, Zone::Public );

		$storage = $this->createMock( StorageRegistry::class );
		$storage->method( 'get' )->willReturn( $driver );

		$processor = new class() implements MediaProcessorInterface {
			public function id(): string {
				return 'test_thumbs';
			}
			public function supports( MediaView $media ): bool {
				return 'image' === $media->kind;
			}
			public function is_async(): bool {
				return true;
			}
			public function variants_for( MediaView $media ): array {
				return array( 'thumb_sm' );
			}
			public function process( MediaView $media, string $variant, ProcessingContext $context ): VariantResult {
				return new VariantResult(
					status: 'ready',
					mime_type: 'image/jpeg',
					size_bytes: 500,
					width: 320,
					height: 240,
					storage_driver: 'local',
					storage_zone: 'private',
					storage_key: '2026/12/11/11111111-1111-4111-8111-111111111111/thumb_sm.jpg'
				);
			}
		};

		$processors = new ProcessorRegistry();
		$processors->register( $processor );

		$guard = $this->createMock( PrivateZoneGuard::class );
		$guard->method( 'ensure_temp_dir' )->willReturn( sys_get_temp_dir() );

		$job = new GenerateVariantsJob( $media_repo, $variants_repo, $processors, $storage, new StorageKeyFactory(), $guard );
		$job->handle( array( 'media_id' => 10 ) );
	}

	public function test_privacy_eraser_excludes_already_purging_user_rows_to_avoid_loop(): void {
		if ( ! class_exists( '\WP_User' ) ) {
			eval( 'class WP_User { public int $ID = 0; }' );
		}
		$user     = new \WP_User();
		$user->ID = 3;

		Functions\when( 'get_user_by' )->justReturn( $user );

		$media_repo = $this->createMock( MediaRepository::class );
		$media_repo->expects( $this->once() )
			->method( 'find_for_owner_user' )
			->with( 3, 1, PrivacyEraser::BATCH_SIZE, true )
			->willReturn( array() );

		$lifecycle = $this->createMock( MediaLifecycleService::class );
		$events    = $this->createMock( EventRepository::class );
		$events->method( 'anonymize_actor' )->willReturn( 0 );

		$eraser = new PrivacyEraser( $media_repo, $lifecycle, $events, new AttachableRegistry() );
		$res    = $eraser->erase_personal_data( 'user@example.com', 1 );

		$this->assertTrue( $res['done'] );
	}

	public function test_mark_as_module_targets_src_script_tag_when_before_inline_script_is_prepended(): void {
		$settings = $this->createMock( \Snapsay\Contracts\SettingsServiceInterface::class );
		$assets   = new \Snapsay\Frontend\ComposerAssets( new \Snapsay\Frontend\ComposerConfigService( $settings ) );

		$tag = "<script id=\"snapsay-composer-loader-js-before\">\nwindow.snapsayConfig = {};\n</script>\n"
			. "<script type=\"text/javascript\" src=\"https://example.com/build/composer/loader.js?ver=1.0.0\" id=\"snapsay-composer-loader-js\" defer=\"defer\"></script>\n";

		$out = $assets->mark_as_module( $tag, \Snapsay\Frontend\ComposerAssets::LOADER_HANDLE );

		$this->assertIsString( $out );
		$this->assertStringContainsString( '<script id="snapsay-composer-loader-js-before">', $out );
		$this->assertStringContainsString( '<script type="module" src="https://example.com/build/composer/loader.js?ver=1.0.0"', $out );
		$this->assertStringNotContainsString( 'type="text/javascript"', $out );
	}
}
