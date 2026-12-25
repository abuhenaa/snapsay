<?php
/**
 * WordPress Abilities API registrar (WP 6.9+, safely no-ops on WP 6.7-6.8).
 *
 * Follows WordPress Core's strict two-hook order (wp_abilities_api_categories_init -> wp_abilities_api_init)
 * with explicit boolean readonly/destructive/idempotent annotations and REST + MCP exposure.
 *
 * @package Snapsay\Abilities
 */

declare(strict_types=1);

namespace Snapsay\Abilities;

use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\ModerationServiceInterface;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AbilitiesRegistrar {

	public const CATEGORY_SLUG = 'snapsay';

	/**
	 * Constructor.
	 *
	 * @param MediaRepository            $media        Media repository.
	 * @param ModerationServiceInterface $moderation   Moderation service.
	 * @param CapabilityManager          $capabilities Capability checker.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly ModerationServiceInterface $moderation,
		private readonly CapabilityManager $capabilities
	) {}

	/**
	 * Hook into WP Abilities API when available (WP 6.9+).
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the 'snapsay' ability category.
	 *
	 * @return void
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY_SLUG,
			array(
				'label'       => __( 'Snapsay Media', 'snapsay' ),
				'description' => __( 'Inspect and moderate photos, voice notes, and videos attached to comments and reviews.', 'snapsay' ),
			)
		);
	}

	/**
	 * Register all 4 Snapsay abilities as thin adapters over MediaRepository and ModerationService.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$can_moderate = fn(): bool => $this->capabilities->user_can_moderate( get_current_user_id() );

		wp_register_ability(
			'snapsay/list-media',
			array(
				'label'               => __( 'List Comment & Review Media', 'snapsay' ),
				'description'         => __( 'Return a paginated list of Snapsay media attachments filtered by status, kind, or visibility.', 'snapsay' ),
				'category'            => self::CATEGORY_SLUG,
				'permission_callback' => $can_moderate,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'page'       => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page'   => array(
							'type'    => 'integer',
							'default' => 25,
							'minimum' => 1,
							'maximum' => 100,
						),
						'status'     => array(
							'type'    => 'string',
							'default' => 'attached',
							'enum'    => array( 'all', 'attached', 'staged', 'purging' ),
						),
						'kind'       => array(
							'type'    => 'string',
							'default' => 'all',
							'enum'    => array( 'all', 'image', 'audio', 'video' ),
						),
						'visibility' => array(
							'type'    => 'string',
							'default' => 'all',
							'enum'    => array( 'all', 'visible', 'hidden' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'total' => array( 'type' => 'integer' ),
						'items' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => function ( array $input ): array {
					$result = $this->media->search_admin( $input );
					return array(
						'total' => $result['total'],
						'items' => array_map(
							static fn( MediaView $m ): array => array(
								'uuid'         => $m->uuid,
								'kind'         => $m->kind,
								'status'       => $m->status,
								'is_hidden'    => $m->is_hidden,
								'storage_zone' => $m->storage_zone->value,
								'size_bytes'   => $m->size_bytes,
								'created_at'   => $m->created_at,
							),
							$result['items']
						),
					);
				},
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'snapsay/get-media-stats',
			array(
				'label'               => __( 'Get Media Statistics', 'snapsay' ),
				'description'         => __( 'Return summary counts and total storage bytes for Snapsay media attachments.', 'snapsay' ),
				'category'            => self::CATEGORY_SLUG,
				'permission_callback' => $can_moderate,
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'total'          => array( 'type' => 'integer' ),
						'attached'       => array( 'type' => 'integer' ),
						'staged'         => array( 'type' => 'integer' ),
						'hidden'         => array( 'type' => 'integer' ),
						'pending_review' => array( 'type' => 'integer' ),
						'storage_bytes'  => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => fn(): array => $this->media->stats(),
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'snapsay/set-media-visibility',
			array(
				'label'               => __( 'Set Media Visibility', 'snapsay' ),
				'description'         => __( 'Hide or unhide a specific media item without altering its parent comment text.', 'snapsay' ),
				'category'            => self::CATEGORY_SLUG,
				'permission_callback' => $can_moderate,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'uuid', 'hidden' ),
					'properties' => array(
						'uuid'   => array( 'type' => 'string' ),
						'hidden' => array( 'type' => 'boolean' ),
						'reason' => array(
							'type'    => 'string',
							'default' => 'moderator',
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'uuid'         => array( 'type' => 'string' ),
						'is_hidden'    => array( 'type' => 'boolean' ),
						'storage_zone' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => function ( array $input ): array {
					$uuid   = (string) ( $input['uuid'] ?? '' );
					$hidden = ! empty( $input['hidden'] );
					$reason = (string) ( $input['reason'] ?? 'moderator' );
					$actor  = get_current_user_id();

					$updated = $hidden
						? $this->moderation->hide( $uuid, $reason, $actor )
						: $this->moderation->unhide( $uuid, $actor );

					return array(
						'uuid'         => $updated->uuid,
						'is_hidden'    => $updated->is_hidden,
						'storage_zone' => $updated->storage_zone->value,
					);
				},
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'snapsay/purge-media',
			array(
				'label'               => __( 'Purge Media Item', 'snapsay' ),
				'description'         => __( 'Permanently delete a media item, its variants, and all physical storage files.', 'snapsay' ),
				'category'            => self::CATEGORY_SLUG,
				'permission_callback' => $can_moderate,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'uuid' ),
					'properties' => array(
						'uuid' => array( 'type' => 'string' ),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'purged' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => function ( array $input ): array {
					$uuid = (string) ( $input['uuid'] ?? '' );
					$this->moderation->purge( $uuid, get_current_user_id() );
					return array( 'purged' => true );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					),
				),
			)
		);
	}
}
