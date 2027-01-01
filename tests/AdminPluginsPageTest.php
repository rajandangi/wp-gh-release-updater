<?php
/**
 * Plugins page admin tests.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater\Tests;

use WPGitHubReleaseUpdater\Admin;

/**
 * Tests for the plugins.php action link behavior.
 */
class AdminPluginsPageTest extends UpdaterTestCase {

	/**
	 * Admin instance.
	 *
	 * @var Admin
	 */
	private Admin $admin;

	protected function setUp(): void {
		parent::setUp();
		$this->makeConfig();
		$this->admin = $this->makeAdmin();
	}

	/**
	 * Action link carries all AJAX data on the link itself.
	 */
	public function test_add_plugin_action_links_outputs_link_level_ajax_data(): void {
		$links = $this->admin->addPluginActionLinks(
			[
				'deactivate' => '<a href="#">Deactivate</a>',
			]
		);

		$link   = $links['check_updates'];
		$action = $this->config->getPluginSlug() . '_check_updates_quick';

		$this->assertStringContainsString( 'data-wp-gh-release-updater-check="1"', $link );
		$this->assertStringContainsString( 'data-plugin="' . $this->config->getPluginBasename() . '"', $link );
		$this->assertStringContainsString( 'data-action="' . $action . '"', $link );
		$this->assertStringContainsString( 'data-nonce="nonce"', $link );
		$this->assertStringContainsString( 'data-ajax-url="https://example.com/wp-admin/admin-ajax.php"', $link );
	}

	/**
	 * Action link no longer exposes the old slug-specific JS selector.
	 */
	public function test_add_plugin_action_links_omits_old_check_updates_class(): void {
		$links = $this->admin->addPluginActionLinks( [] );
		$link  = $links['check_updates'];

		$this->assertStringNotContainsString( 'class=', $link );
		$this->assertStringNotContainsString( $this->config->getPluginSlug() . '-check-updates', $link );
	}

	/**
	 * Plugins page script does not localize the shared pluginUpdaterConfig global.
	 */
	public function test_enqueue_scripts_plugins_page_does_not_localize_plugin_updater_config(): void {
		$this->admin->enqueueScripts( 'plugins.php' );

		$this->assertSame( [], $GLOBALS['wp_gh_updater_test_localized_scripts'] );
	}
}
