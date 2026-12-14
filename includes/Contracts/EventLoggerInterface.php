<?php
/**
 * Contract for append-only audit event logger.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface EventLoggerInterface {

	/**
	 * Record an immutable audit event in snapsay_events.
	 *
	 * @param string               $entity_type Entity type ('media' | 'upload_session' | 'settings').
	 * @param int                  $entity_id   Entity primary key ID.
	 * @param string               $event_type  Event slug ('staged', 'attached', 'hidden', etc.).
	 * @param string               $actor_type  Actor type ('user' | 'guest' | 'moderator' | 'system' | 'cron' | 'api' | 'addon').
	 * @param int                  $actor_id    WP user ID or 0.
	 * @param array<string, mixed> $context     Structured metadata (never raw IP or file bytes).
	 * @return int Inserted event ID.
	 */
	public function log(
		string $entity_type,
		int $entity_id,
		string $event_type,
		string $actor_type = 'system',
		int $actor_id = 0,
		array $context = array()
	): int;
}
