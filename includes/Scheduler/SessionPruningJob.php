<?php
/**
 * Daily scheduled job pruning terminal upload sessions older than 7 days.
 *
 * @package Snapsay\Scheduler
 */

declare(strict_types=1);

namespace Snapsay\Scheduler;

use Snapsay\Upload\UploadSessionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SessionPruningJob {

	public const HOOK           = 'snapsay_cron_session_prune';
	public const RETENTION_DAYS = 7;

	/**
	 * Constructor.
	 *
	 * @param UploadSessionRepository $sessions Upload sessions repository.
	 */
	public function __construct(
		private readonly UploadSessionRepository $sessions
	) {}

	/**
	 * Prune terminal upload sessions beyond retention window.
	 *
	 * @return int Number of rows deleted.
	 */
	public function run(): int {
		$days = max( 1, (int) apply_filters( 'snapsay_session_retention_days', self::RETENTION_DAYS ) );

		return $this->sessions->prune_terminal_older_than( $days );
	}
}
