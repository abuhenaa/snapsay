<?php
/**
 * Unit tests for MediaRepository::claim() and VariantRepository::upsert() NULL safety.
 *
 * @package Snapsay\Tests\Unit\Media
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Media;

use Brain\Monkey\Functions;
use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Media\DTO\ClaimItem;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Tests\TestCase;

final class MediaAndVariantRepositoryTest extends TestCase {

	/**
	 * Captured wpdb calls.
	 *
	 * @var array<int, array{sql: string, params: array<int, mixed>}>
	 */
	private array $captured_prepares = array();

	protected function setUp(): void {
		parent::setUp();
		$this->captured_prepares = array();

		$captured        = &$this->captured_prepares;
		$GLOBALS['wpdb'] = new class( $captured ) {
			public string $prefix = 'wp_';

			/**
			 * Captured prepare calls.
			 *
			 * @var array<int, array{sql: string, params: array<int, mixed>}>
			 */
			private array $captured;

			/**
			 * Constructor.
			 *
			 * @param array<int, array{sql: string, params: array<int, mixed>}> $captured Reference to capture buffer.
			 */
			public function __construct( array &$captured ) {
				$this->captured = &$captured;
			}

			/**
			 * Record prepare call and return SQL string.
			 *
			 * @param string $query  SQL template.
			 * @param mixed  ...$args Bound values.
			 * @return string
			 */
			public function prepare( string $query, mixed ...$args ): string {
				$this->captured[] = array(
					'sql'    => $query,
					'params' => $args,
				);
				return $query;
			}

			/**
			 * Simulate 1 affected row.
			 *
			 * @param string $query Prepared SQL.
			 * @return int
			 */
			public function query( string $query ): int {
				return '' !== $query ? 1 : 0;
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_claim_returns_zero_for_empty_guest_hash(): void {
		$repo  = new MediaRepository();
		$ref   = new AttachableRef( 'comment', 10, 'post', 5, 0 );
		$items = array( new ClaimItem( 1, 0, null ) );

		$this->assertSame( 0, $repo->claim( $items, $ref, new OwnerIdentity( 0, null ) ) );
		$this->assertSame( 0, $repo->claim( $items, $ref, new OwnerIdentity( 0, '' ) ) );
		$this->assertSame( array(), $this->captured_prepares );
	}

	public function test_claim_omits_alt_text_when_null_and_includes_when_provided(): void {
		$repo = new MediaRepository();
		$ref  = new AttachableRef( 'comment', 10, 'post', 5, 7 );
		$user = new OwnerIdentity( 7, null );

		$claimed = $repo->claim(
			array(
				new ClaimItem( 1, 0, null ),
				new ClaimItem( 2, 1, 'Product unboxing' ),
			),
			$ref,
			$user
		);

		$this->assertSame( 2, $claimed );
		$this->assertCount( 2, $this->captured_prepares );
		$this->assertStringContainsString( 'UPDATE %i', $this->captured_prepares[0]['sql'] );
		$this->assertStringContainsString( 'alt_text = CASE WHEN %d = 1 THEN %s ELSE alt_text END', $this->captured_prepares[0]['sql'] );
		$this->assertSame( 'wp_snapsay_media', $this->captured_prepares[0]['params'][0] );
		$this->assertSame( 0, $this->captured_prepares[0]['params'][4] );
		$this->assertSame( 1, $this->captured_prepares[1]['params'][4] );
		$this->assertSame( 'Product unboxing', $this->captured_prepares[1]['params'][5] );
	}

	public function test_variant_upsert_emits_sql_null_for_null_columns(): void {
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string|false => json_encode( $data ) );

		$repo = new VariantRepository();
		$repo->upsert(
			15,
			'waveform',
			array(
				'processor' => 'audio',
				'status'    => 'ready',
				'meta'      => array( 'peaks' => array( 0.1, 0.8, 0.4 ) ),
			)
		);

		$this->assertCount( 1, $this->captured_prepares );
		$sql    = $this->captured_prepares[0]['sql'];
		$params = $this->captured_prepares[0]['params'];

		$this->assertStringContainsString( 'INSERT INTO %i', $sql );
		$this->assertStringContainsString( 'CASE WHEN %d = 1 THEN %s ELSE NULL END', $sql );
		$this->assertSame( 'wp_snapsay_media_variants', $params[0] );
		// All omitted nullable columns pass flag 0 so MySQL stores NULL; provided meta passes flag 1 + JSON string.
		$this->assertSame( 0, $params[5] );  // mime_type
		$this->assertSame( 0, $params[7] );  // size_bytes
		$this->assertSame( 0, $params[22] ); // last_error
		$this->assertSame( 1, $params[24] ); // meta flag
		$this->assertSame( '{"peaks":[0.1,0.8,0.4]}', $params[25] );
		foreach ( $params as $param ) {
			$this->assertNotNull( $param );
		}
	}
}
