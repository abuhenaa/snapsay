<?php
/**
 * Optional narrow contract letting GDPR export/erasure find attachables by author email.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface EmailResolvableAttachableInterface {

	/**
	 * Return attachable IDs authored by the given email address (paginated).
	 *
	 * @param string $email    Author email.
	 * @param int    $page     1-based page number.
	 * @param int    $per_page Items per page.
	 * @return array<int, int>
	 */
	public function find_ids_by_email( string $email, int $page, int $per_page ): array;
}
