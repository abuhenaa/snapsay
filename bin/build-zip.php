<?php
/**
 * Build a clean, POSIX-compliant WordPress.org release package and ZIP archive.
 *
 * Designed to run via `composer zip` (or `npm run build:zip`):
 *   1. `php bin/build-zip.php --stage`  — Stages production files into `dist/snapsay/`
 *   2. `@composer --working-dir=dist/snapsay install --no-dev ...` — Installs runtime vendor/
 *   3. `php bin/build-zip.php --pack`   — Scrubs dotfiles/docs and writes `dist/snapsay-{version}.zip`
 *
 * @package Snapsay
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

$root_dir    = dirname( __DIR__ );
$slug        = 'snapsay';
$plugin_file = $root_dir . DIRECTORY_SEPARATOR . $slug . '.php';

if ( ! is_file( $plugin_file ) ) {
	fwrite( STDERR, "Error: Main plugin file not found at {$plugin_file}\n" );
	exit( 1 );
}

$plugin_contents = (string) file_get_contents( $plugin_file );
$version         = '1.0.0';
if ( preg_match( '/^\s*\*\s*Version:\s*([^\r\n]+)/m', $plugin_contents, $matches ) ) {
	$version = trim( $matches[1] );
}

$dist_dir  = $root_dir . DIRECTORY_SEPARATOR . 'dist';
$stage_dir = $dist_dir . DIRECTORY_SEPARATOR . $slug;
$zip_path  = $dist_dir . DIRECTORY_SEPARATOR . "{$slug}-{$version}.zip";

$mode = $argv[1] ?? '--all';

/**
 * Recursively delete a file or directory.
 *
 * @param string $path Target path.
 */
function snapsay_build_rm_rf( string $path ): void {
	if ( ! file_exists( $path ) && ! is_link( $path ) ) {
		return;
	}
	if ( is_file( $path ) || is_link( $path ) ) {
		unlink( $path );
		return;
	}
	$items = scandir( $path );
	if ( is_array( $items ) ) {
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			snapsay_build_rm_rf( $path . DIRECTORY_SEPARATOR . $item );
		}
	}
	rmdir( $path );
}

/**
 * Recursively copy production files, skipping `.vite` and `.DS_Store`.
 *
 * @param string $src  Source path.
 * @param string $dest Destination path.
 */
function snapsay_build_copy_recursive( string $src, string $dest ): void {
	if ( is_dir( $src ) ) {
		if ( ! is_dir( $dest ) && ! mkdir( $dest, 0755, true ) && ! is_dir( $dest ) ) {
			fwrite( STDERR, "Error: Failed to create directory {$dest}\n" );
			exit( 1 );
		}
		$entries = scandir( $src );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry || '.vite' === $entry || '.DS_Store' === $entry ) {
					continue;
				}
				snapsay_build_copy_recursive(
					$src . DIRECTORY_SEPARATOR . $entry,
					$dest . DIRECTORY_SEPARATOR . $entry
				);
			}
		}
		return;
	}

	$parent = dirname( $dest );
	if ( ! is_dir( $parent ) && ! mkdir( $parent, 0755, true ) && ! is_dir( $parent ) ) {
		fwrite( STDERR, "Error: Failed to create parent directory {$parent}\n" );
		exit( 1 );
	}
	if ( ! copy( $src, $dest ) ) {
		fwrite( STDERR, "Error: Failed to copy {$src} to {$dest}\n" );
		exit( 1 );
	}
}

/**
 * Recursively remove hidden dotfiles/directories inside a directory.
 *
 * @param string $dir Target directory.
 */
function snapsay_build_remove_dotfiles( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$entries = scandir( $dir );
	if ( ! is_array( $entries ) ) {
		return;
	}
	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$full = $dir . DIRECTORY_SEPARATOR . $entry;
		if ( str_starts_with( $entry, '.' ) ) {
			snapsay_build_rm_rf( $full );
		} elseif ( is_dir( $full ) ) {
			snapsay_build_remove_dotfiles( $full );
		}
	}
}

if ( '--stage' === $mode ) {
	echo "Staging WordPress.org release package for {$slug} {$version}...\n";

	snapsay_build_rm_rf( $stage_dir );
	if ( is_file( $zip_path ) ) {
		unlink( $zip_path );
	}
	if ( ! is_dir( $stage_dir ) && ! mkdir( $stage_dir, 0755, true ) && ! is_dir( $stage_dir ) ) {
		fwrite( STDERR, "Error: Could not create staging directory {$stage_dir}\n" );
		exit( 1 );
	}

	$copy_entries = array(
		'snapsay.php',
		'uninstall.php',
		'readme.txt',
		'LICENSE',
		'composer.json',
		'composer.lock',
		'includes',
		'templates',
		'languages',
		'build',
	);

	foreach ( $copy_entries as $entry ) {
		$src = $root_dir . DIRECTORY_SEPARATOR . $entry;
		if ( file_exists( $src ) ) {
			snapsay_build_copy_recursive( $src, $stage_dir . DIRECTORY_SEPARATOR . $entry );
		}
	}

	exit( 0 );
}

if ( '--pack' === $mode ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		fwrite( STDERR, "Error: PHP ZipArchive extension is required.\n" );
		exit( 1 );
	}

	if ( ! is_dir( $stage_dir ) ) {
		fwrite( STDERR, "Error: Staging directory not found at {$stage_dir}. Run `composer zip`.\n" );
		exit( 1 );
	}

	// Keep composer.json (required by WP.org Plugin Check when vendor/ is bundled); remove lock, dotfiles & non-runtime docs.
	snapsay_build_rm_rf( $stage_dir . DIRECTORY_SEPARATOR . 'composer.lock' );
	foreach ( array( 'AGENTS.md', 'CLAUDE.md' ) as $doc_file ) {
		snapsay_build_rm_rf(
			$stage_dir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'woocommerce' . DIRECTORY_SEPARATOR . 'action-scheduler' . DIRECTORY_SEPARATOR . $doc_file
		);
	}
	snapsay_build_remove_dotfiles( $stage_dir . DIRECTORY_SEPARATOR . 'vendor' );

	$zip = new ZipArchive();
	if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		fwrite( STDERR, "Error: Could not create ZIP archive at {$zip_path}\n" );
		exit( 1 );
	}

	$base_len = strlen( dirname( $stage_dir ) ) + 1;
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $stage_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);

	$file_count = 0;
	foreach ( $iterator as $item ) {
		/** @var SplFileInfo $item */
		$rel = str_replace( '\\', '/', substr( $item->getPathname(), $base_len ) );
		if ( $item->isDir() ) {
			$zip->addEmptyDir( $rel );
		} else {
			$zip->addFile( $item->getPathname(), $rel );
			++$file_count;
		}
	}

	$zip->close();

	$size_kb = round( ( (int) filesize( $zip_path ) ) / 1024, 1 );
	echo "Created {$zip_path} ({$file_count} files, {$size_kb} KB)\n";
	exit( 0 );
}

fwrite( STDERR, "Usage: composer zip (runs --stage, installs --no-dev vendor/, then runs --pack)\n" );
exit( 1 );
