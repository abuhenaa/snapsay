<?php
/**
 * Unit tests verifying v1.0 Free extensibility contracts used by add-ons and Pro.
 *
 * @package Snapsay\Tests\Unit
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\MediaProcessorInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\StorageDriverInterface;
use Snapsay\Core\Hooks;
use Snapsay\Delivery\RangeStreamer;
use Snapsay\Delivery\SignedUrlService;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Api\MediaStreamController;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Processing\DTO\ProcessingContext;
use Snapsay\Processing\DTO\VariantResult;
use Snapsay\Processing\ProcessorRegistry;
use Snapsay\Queue\Jobs\GenerateVariantsJob;
use Snapsay\Rendering\MediaRenderer;
use Snapsay\Rendering\TemplateLoader;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Tests\TestCase;
use Snapsay\Upload\UploadQuotaChecker;
use Snapsay\Upload\UploadSessionRepository;

final class ProExtensibilityTest extends TestCase {

	private function make_media( array $overrides = array() ): MediaView {
		$row = array_merge(
			array(
				'id'                => 21,
				'uuid'              => '22222222-2222-4222-8222-222222222222',
				'upload_session_id' => null,
				'attachable_type'   => 'comment',
				'attachable_id'     => 99,
				'context_type'      => 'post',
				'context_id'        => 12,
				'owner_user_id'     => 4,
				'owner_guest_hash'  => null,
				'kind'              => 'video',
				'source'            => 'upload',
				'mime_type'         => 'video/mp4',
				'file_ext'          => 'mp4',
				'size_bytes'        => 500000,
				'duration_ms'       => 12000,
				'width'             => 1280,
				'height'            => 720,
				'alt_text'          => '',
				'checksum_sha256'   => str_repeat( 'b', 64 ),
				'storage_driver'    => 's3',
				'storage_zone'      => 'public',
				'storage_key'       => '2026/12/26/22222222-2222-4222-8222-222222222222/original.mp4',
				'status'            => 'attached',
				'is_hidden'         => 0,
				'hidden_reason'     => null,
				'sort_order'        => 0,
				'variants_state'    => 'pending',
				'expires_at'        => null,
				'created_at'        => '2026-12-26 00:00:00',
				'updated_at'        => '2026-12-26 00:00:00',
			),
			$overrides
		);

		return MediaView::from_row( $row );
	}

	public function test_generate_variants_job_treats_processing_variant_as_pending_not_failed(): void {
		$media = $this->make_media();

		$media_repo = $this->createMock( MediaRepository::class );
		$media_repo->method( 'find_by_id' )->willReturn( $media );
		$media_repo->expects( $this->once() )->method( 'set_variants_state' )->with( 21, 'pending' );

		$variants_repo = $this->createMock( VariantRepository::class );
		$variants_repo->method( 'find_one' )->willReturn( null );
		$variants_repo->expects( $this->once() )->method( 'upsert' );

		$processor = new class() implements MediaProcessorInterface {
			public function id(): string {
				return 'pro_transcribe';
			}
			public function variants_for( MediaView $media ): array {
				return array( 'captions_vtt' );
			}
			public function is_async(): bool {
				return true;
			}
			public function process( MediaView $media, string $variant, ProcessingContext $ctx ): VariantResult {
				return new VariantResult( status: 'processing' );
			}
		};

		$processors = new ProcessorRegistry();
		$processors->register( $processor );

		$driver = $this->createMock( StorageDriverInterface::class );
		$driver->method( 'id' )->willReturn( 's3' );

		$settings = $this->createMock( SettingsServiceInterface::class );
		$settings->method( 'get' )->willReturn( 's3' );

		$storage = new StorageRegistry( $settings );
		$storage->register( $driver );

		$guard = $this->createMock( PrivateZoneGuard::class );
		$guard->method( 'ensure_temp_dir' )->willReturn( sys_get_temp_dir() );

		Actions\expectDone( Hooks::VARIANT_FAILED )->never();
		Actions\expectDone( Hooks::VARIANT_READY )->never();

		$job = new GenerateVariantsJob(
			$media_repo,
			$variants_repo,
			$processors,
			$storage,
			new StorageKeyFactory(),
			$guard
		);
		$job->handle( array( 'media_id' => 21 ) );
	}

	public function test_quota_checker_skips_local_storage_cap_when_remote_driver_active(): void {
		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
		}

		$sessions = $this->createMock( UploadSessionRepository::class );
		$sessions->method( 'ip_usage_since' )->willReturn( array( 'count' => 0, 'bytes' => 0 ) );
		$sessions->method( 'count_open_for_owner' )->willReturn( 0 );

		$media = $this->createMock( MediaRepository::class );
		$media->method( 'count_staged_for_owner' )->willReturn( 0 );
		$media->expects( $this->never() )->method( 'total_storage_bytes' );

		$settings = $this->createMock( SettingsServiceInterface::class );
		$settings->method( 'get' )->willReturnCallback(
			static fn( string $key, mixed $default = null ): mixed => match ( $key ) {
				'storage_driver'       => 's3',
				'max_local_storage_mb' => 1,
				default                => $default,
			}
		);

		$checker = new UploadQuotaChecker( $sessions, $media, $settings );
		$checker->assert_within_quotas( new OwnerIdentity( 4, null ), str_repeat( 'c', 64 ), 5000000 );
		$this->addToAssertionCount( 1 );
	}

	public function test_media_renderer_present_applies_present_media_item_filter(): void {
		$media = $this->make_media();

		$urls = $this->createMock( UrlResolver::class );
		$urls->method( 'resolve' )->willReturn( 'https://cdn.example.com/video.mp4' );

		Filters\expectApplied( Hooks::PRESENT_MEDIA_ITEM )
			->once()
			->andReturnUsing(
				static function ( array $presented ): array {
					$presented['captions_url'] = 'https://cdn.example.com/captions.vtt';
					return $presented;
				}
			);

		$renderer = new MediaRenderer(
			new AttachableRegistry(),
			$urls,
			new TemplateLoader( __DIR__ )
		);

		$presented = $renderer->present( $media, array(), 'public', false );
		$this->assertSame( 'https://cdn.example.com/captions.vtt', $presented['captions_url'] );
	}

	public function test_media_stream_controller_accepts_filtered_pro_variants(): void {
		Functions\when( 'sanitize_key' )->alias(
			static fn( string $val ): string => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $val ) )
		);

		Filters\expectApplied( Hooks::ALLOWED_STREAM_VARIANTS )
			->once()
			->andReturn( array( 'original', 'thumb_sm', 'thumb_md', 'poster', 'captions_vtt' ) );

		$controller = new MediaStreamController(
			$this->createMock( MediaRepository::class ),
			$this->createMock( VariantRepository::class ),
			new StorageRegistry( $this->createMock( SettingsServiceInterface::class ) ),
			$this->createMock( SignedUrlService::class ),
			$this->createMock( RangeStreamer::class ),
			new CapabilityManager()
		);

		$this->assertTrue( $controller->validate_variant( 'captions_vtt' ) );
	}
}
