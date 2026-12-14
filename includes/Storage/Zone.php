<?php
/**
 * Storage zone enum (Private vs Public delivery isolation).
 *
 * @package Snapsay\Storage
 */

declare(strict_types=1);

namespace Snapsay\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

enum Zone: string {
	case Private = 'private';
	case Public  = 'public';
}
