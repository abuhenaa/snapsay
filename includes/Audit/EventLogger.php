<?php
/**
 * Audit event logger service.
 *
 * @package Snapsay\Audit
 */

declare(strict_types=1);

namespace Snapsay\Audit;

use Snapsay\Contracts\EventLoggerInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EventLogger implements EventLoggerInterface {

	/**
	 * Constructor.
	 *
	 * @param EventRepository $repository Event repository.
	 */
	public function __construct(
		private readonly EventRepository $repository
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function log(
		string $entity_type,
		int $entity_id,
		string $event_type,
		string $actor_type = 'system',
		int $actor_id = 0,
		array $context = array()
	): int {
		return $this->repository->insert(
			$entity_type,
			$entity_id,
			$event_type,
			$actor_type,
			$actor_id,
			$context
		);
	}
}
