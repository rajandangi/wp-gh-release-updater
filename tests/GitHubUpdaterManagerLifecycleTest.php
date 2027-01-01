<?php
declare(strict_types=1);

/**
 * GitHubUpdaterManager lifecycle cleanup tests.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater\Tests;

use PHPUnit\Framework\Attributes\Test;
use WPGitHubReleaseUpdater\GitHubUpdaterManager;

/**
 * Tests that lifecycle hooks do not duplicate WordPress-owned work.
 */
class GitHubUpdaterManagerLifecycleTest extends UpdaterTestCase {

	private GitHubUpdaterManager $manager;

	protected function setUp(): void {
		parent::setUp();
		$this->manager = new GitHubUpdaterManager( $this->pluginOptions() );
	}

	/**
	 * Package activation must not flush rewrites when no rewrites are registered.
	 */
	#[Test]
	public function activate_does_not_flush_rewrite_rules(): void {
		$this->manager->activate();

		$this->assertSame( 0, $GLOBALS['wp_gh_updater_test_flush_rewrite_rules_count'] );
	}

	/**
	 * Package deactivation must not scan uploads for temp files it never creates.
	 */
	#[Test]
	public function deactivate_does_not_touch_upload_temp_files(): void {
		$this->manager->deactivate();

		$this->assertSame( 0, $GLOBALS['wp_gh_updater_test_wp_upload_dir_count'] );
		$this->assertSame( 0, $GLOBALS['wp_gh_updater_test_wp_delete_file_count'] );
	}

	/**
	 * Package uninstall deletes its options but does not own upload temp cleanup.
	 */
	#[Test]
	public function uninstall_does_not_touch_upload_temp_files(): void {
		$this->manager->uninstall();

		$this->assertSame( 0, $GLOBALS['wp_gh_updater_test_wp_upload_dir_count'] );
		$this->assertSame( 0, $GLOBALS['wp_gh_updater_test_wp_delete_file_count'] );
	}
}
