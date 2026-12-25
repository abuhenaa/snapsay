<?php
/**
 * Unit tests for CommentMediaPrimer (<= 2 SQL queries for 50 comments), MediaRenderer visibility, and CommentMediaDisplay guards.
 *
 * @package Snapsay\Tests\Unit\Rendering
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Rendering;

use Brain\Monkey\Functions;
use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Attachable\Comment\CommentMediaDisplay;
use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Contracts\AttachableInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Delivery\SignedUrlService;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Rendering\CommentMediaPrimer;
use Snapsay\Rendering\MediaRenderer;
use Snapsay\Rendering\TemplateLoader;
use Snapsay\Storage\Local\LocalStorageDriver;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;
use Snapsay\Upload\TokenService;
use Snapsay\Tests\TestCase;

final class CommentMediaPrimerAndRendererTest extends TestCase {

	public function test_priming_50_comments_runs_at_most_two_repository_queries(): void {
		Functions\when( 'wp_cache_get_multiple' )->justReturn( array() );
		Functions\when( 'wp_cache_set_multiple' )->justReturn( array() );

		$media_queries   = 0;
		$variant_queries = 0;

		$media_repo = new class( $media_queries ) extends MediaRepository {
			public int $queries;
			public function __construct( int &$queries ) {
				$this->queries = &$queries;
			}
			public function find_for_attachables( string $type, array $ids ): array {
				++$this->queries;
				$grouped = array();
				foreach ( $ids as $id ) {
					$grouped[ $id ] = array(
						MediaView::from_row(
							array(
								'id'              => $id,
								'uuid'            => sprintf( '00000000-0000-4000-8000-%012d', $id ),
								'attachable_type' => 'comment',
								'attachable_id'   => $id,
								'context_type'    => 'post',
								'context_id'      => 1,
								'owner_user_id'   => 1,
								'kind'            => 'image',
								'source'          => 'upload',
								'mime_type'       => 'image/jpeg',
								'file_ext'        => 'jpg',
								'size_bytes'      => 100,
								'checksum_sha256' => str_repeat( 'a', 64 ),
								'storage_driver'  => 'local',
								'storage_zone'    => 'public',
								'storage_key'     => sprintf( '2026/12/00000000-0000-4000-8000-%012d/original.jpg', $id ),
								'status'          => 'attached',
								'is_hidden'       => 0,
								'created_at'      => '2026-12-14 00:00:00',
								'updated_at'      => '2026-12-14 00:00:00',
							)
						),
					);
				}
				return $grouped;
			}
		};

		$variant_repo = new class( $variant_queries ) extends VariantRepository {
			public int $queries;
			public function __construct( int &$queries ) {
				$this->queries = &$queries;
			}
			public function find_for_media_ids( array $media_ids ): array {
				++$this->queries;
				return array();
			}
		};

		$primer = new CommentMediaPrimer( $media_repo, $variant_repo );
		$ids    = range( 1, 50 );
		$primer->prime( $ids );

		// Reading all 50 comments hits the in-request cache with zero additional queries.
		foreach ( $ids as $id ) {
			$entry = $primer->get( $id );
			$this->assertCount( 1, $entry['items'] );
		}

		$this->assertSame( 1, $media_queries );
		$this->assertSame( 1, $variant_queries );
	}

	public function test_viewer_visibility_and_non_frontend_context_guards(): void {
		Functions\when( 'wp_salt' )->justReturn( 'render-test-salt' );
		Functions\when( 'rest_url' )->alias( static fn( string $p ): string => 'https://example.com/wp-json/' . ltrim( $p, '/' ) );
		Functions\when( 'add_query_arg' )->alias( static fn( array $a, string $u ): string => $u . '?' . http_build_query( $a ) );
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => sys_get_temp_dir(),
				'baseurl' => 'https://example.com/wp-content/uploads',
			)
		);
		Functions\when( 'locate_template' )->justReturn( '' );

		$is_visible = true;
		$is_manager = false;

		$attachable = new class( $is_visible, $is_manager ) implements AttachableInterface {
			public bool $visible;
			public bool $manager;
			public function __construct( bool &$visible, bool &$manager ) {
				$this->visible = &$visible;
				$this->manager = &$manager;
			}
			public function type(): string {
				return 'comment';
			}
			public function resolve( int $attachable_id ): ?AttachableRef {
				return new AttachableRef( 'comment', $attachable_id, 'post', 10, 5 );
			}
			public function is_visible( int $attachable_id ): bool {
				return $this->visible;
			}
			public function user_can_view( int $attachable_id, int $user_id ): bool {
				return 5 === $user_id;
			}
			public function user_can_manage( int $attachable_id, int $user_id ): bool {
				return $this->manager;
			}
		};

		$registry = new AttachableRegistry();
		$registry->register( $attachable );

		$settings = new class() implements SettingsServiceInterface {
			public function all(): array {
				return array( 'storage_driver' => 'local' );
			}
			public function get( string $key, mixed $default = null ): mixed {
				return 'local';
			}
			public function update( array $values ): array {
				return $values;
			}
		};
		$storage  = new StorageRegistry( $settings );
		$storage->register( new LocalStorageDriver( new PrivateZoneGuard(), new StorageKeyFactory() ) );

		$urls      = new UrlResolver( $storage, new SignedUrlService( new TokenService() ) );
		$templates = new TemplateLoader( dirname( __DIR__, 3 ) . '/templates' );
		$renderer  = new MediaRenderer( $registry, $urls, $templates );

		$visible_item = MediaView::from_row(
			array(
				'id'              => 1,
				'uuid'            => '11111111-1111-4111-8111-111111111111',
				'attachable_type' => 'comment',
				'attachable_id'   => 77,
				'context_type'    => 'post',
				'context_id'      => 10,
				'owner_user_id'   => 5,
				'kind'            => 'image',
				'source'          => 'upload',
				'mime_type'       => 'image/jpeg',
				'file_ext'        => 'jpg',
				'size_bytes'      => 500,
				'width'           => 800,
				'height'          => 600,
				'alt_text'        => 'Visible photo',
				'checksum_sha256' => str_repeat( 'a', 64 ),
				'storage_driver'  => 'local',
				'storage_zone'    => 'public',
				'storage_key'     => '2026/12/11111111-1111-4111-8111-111111111111/original.jpg',
				'status'          => 'attached',
				'is_hidden'       => 0,
				'created_at'      => '2026-12-14 00:00:00',
				'updated_at'      => '2026-12-14 00:00:00',
			)
		);
		$hidden_item  = MediaView::from_row(
			array(
				'id'              => 2,
				'uuid'            => '22222222-2222-4222-8222-222222222222',
				'attachable_type' => 'comment',
				'attachable_id'   => 77,
				'context_type'    => 'post',
				'context_id'      => 10,
				'owner_user_id'   => 5,
				'kind'            => 'image',
				'source'          => 'upload',
				'mime_type'       => 'image/jpeg',
				'file_ext'        => 'jpg',
				'size_bytes'      => 500,
				'checksum_sha256' => str_repeat( 'b', 64 ),
				'storage_driver'  => 'local',
				'storage_zone'    => 'private',
				'storage_key'     => '2026/12/22222222-2222-4222-8222-222222222222/original.jpg',
				'status'          => 'attached',
				'is_hidden'       => 1,
				'created_at'      => '2026-12-14 00:00:00',
				'updated_at'      => '2026-12-14 00:00:00',
			)
		);

		// Public visitor sees only non-hidden item.
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$public_items = $renderer->items_for_viewer( 'comment', 77, array( $visible_item, $hidden_item ), array() );
		$this->assertCount( 1, $public_items );
		$this->assertSame( 'public', $public_items[0]['state'] );

		// Moderator sees both visible and hidden (with private signed stream URL).
		$is_manager = true;
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		$mod_items = $renderer->items_for_viewer( 'comment', 77, array( $visible_item, $hidden_item ), array() );
		$this->assertCount( 2, $mod_items );
		$this->assertSame( 'hidden', $mod_items[1]['state'] );
		$this->assertStringContainsString( '/stream?', (string) $mod_items[1]['url'] );

		// Rendered gallery HTML contains lazy loading & explicit width/height.
		$html = $renderer->render( 'comment', 77, $public_items, array( $visible_item ) );
		$this->assertStringContainsString( 'loading="lazy"', $html );
		$this->assertStringContainsString( 'width="800"', $html );

		// Admin context guard prevents raw HTML from polluting WP Admin comments.
		$primer  = new CommentMediaPrimer( new MediaRepository(), new VariantRepository() );
		$display = new CommentMediaDisplay( $primer, $renderer );
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );

		$this->assertSame( 'Hello', $display->append_to_comment_text( 'Hello', new \stdClass() ) );
	}
}
