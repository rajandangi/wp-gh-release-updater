<?php
/**
 * Plugin Name: WP GH Updater E2E Consumer
 * Description: Disposable consumer installed and removed by tests/e2e/corrupt-zip-retry.php.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * License: GPL v2 or later
 *
 * @package WPGitHubReleaseUpdater
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'WPGitHubReleaseUpdaterE2EVendor\\WPGitHubReleaseUpdater\\';
		if ( str_starts_with( $class_name, $prefix ) ) {
			require_once __DIR__ . '/updater/' . substr( $class_name, strlen( $prefix ) ) . '.php';
		}
	}
);

new WPGitHubReleaseUpdaterE2EVendor\WPGitHubReleaseUpdater\GitHubUpdaterManager(
	array(
		'plugin_file' => __FILE__,
		'menu_title'  => 'E2E Consumer',
		'page_title'  => 'E2E Consumer Updater',
	)
);
