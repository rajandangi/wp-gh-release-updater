<?php
declare(strict_types=1);

/**
 * Updater cache cleanup tests.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater\Tests;

use PHPUnit\Framework\Attributes\Test;
use WPGitHubReleaseUpdater\Updater;

/**
 * Tests that updater cache cleanup uses WordPress invalidation APIs.
 */
class UpdaterClearCacheTest extends UpdaterTestCase {

	private Updater $updater;

	protected function setUp(): void {
		parent::setUp();
		$this->makeConfig();
		$this->updater = $this->makeUpdater();
	}

	/**
	 * clearUpdateCache() should delete the whole update transient via WP API, not edit its shape.
	 */
	#[Test]
	public function clear_update_cache_calls_delete_site_transient_only(): void {
		$this->stubInstalledVersion( '1.1.0' );
		$this->saveReleaseAndCompleteUpdate();

		$this->assertSame( '', $this->config->getOption( 'latest_version', 'sentinel' ) );
		$this->assertFalse( $this->config->getOption( 'update_available', true ) );
		$this->assertSame( [], $this->config->getOption( 'release_snapshot', [ 'sentinel' ] ) );
		$this->assertSame( [ 'update_plugins' ], $GLOBALS['wp_gh_updater_test_deleted_site_transients'] );
		$this->assertSame( [], $GLOBALS['wp_gh_updater_test_set_site_transients'] );
	}

	/**
	 * A failed update must keep the saved release, so a retry is still offered.
	 */
	#[Test]
	public function failed_update_keeps_the_update_offer(): void {
		$this->stubInstalledVersion( '1.0.0' );
		$this->saveReleaseAndCompleteUpdate();

		$this->assertUpdateOfferKept();
	}

	/**
	 * Core restores the old files on shutdown, after upgrader_process_complete,
	 * so the plugin can be missing here. That is a failure, not a new version.
	 */
	#[Test]
	public function missing_plugin_file_keeps_the_update_offer(): void {
		$this->stubInstalledVersion( '' );
		unlink( $this->plugin_file );
		$this->saveReleaseAndCompleteUpdate();

		$this->assertUpdateOfferKept();
	}

	private function saveReleaseAndCompleteUpdate(): void {
		$this->config->updateOption( 'latest_version', '1.1.0' );
		$this->config->updateOption( 'update_available', true );
		$this->config->updateOption( 'release_snapshot', [ 'tag_name' => 'v1.1.0' ] );

		$this->updater->clearCacheAfterUpdate(
			null,
			[
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => $this->config->getPluginBasename(),
			]
		);
	}

	private function assertUpdateOfferKept(): void {
		$this->assertSame( '1.1.0', $this->config->getOption( 'latest_version' ) );
		$this->assertTrue( $this->config->getOption( 'update_available' ) );
		$this->assertSame( [ 'tag_name' => 'v1.1.0' ], $this->config->getOption( 'release_snapshot' ) );
		$this->assertSame( [], $GLOBALS['wp_gh_updater_test_deleted_site_transients'] );
	}
}
