<?php
/**
 * Daily scheduled job pruning audit events beyond configured retention days.
 *
 * @package Snapsay\Scheduler
 */

declare(strict_types=1);

namespace Snapsay\Scheduler;

use Snapsay\Audit\EventRepository;
use Snapsay\Contracts\SettingsServiceInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EventPruningJob {

	public const HOOK = 'snapsay_cron_event_prune';

	/**
	 * Constructor.
	 *
	 * @param EventRepository          $events   Audit event repository.
	 * @param SettingsServiceInterface $settings Settings service.
	 */
	public function __construct(
		private readonly EventRepository $events,
		private readonly SettingsServiceInterface $settings
	) {}

	/**
	 * Prune audit events older than event_retention_days.
	 *
	 * @return int Number of rows deleted.
	 */
	public function run(): int {
		$days = max( 7, (int) $this->settings->get( 'event_retention_days', 180 ) );
		$days = max( 7, (int) apply_filters( 'snapsay_event_retention_days', $days ) );

		return $this->events->prune_older_than( $days );
	}
}
