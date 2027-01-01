<?php
/**
 * Admin menu placement tests.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater\Tests;

use ReflectionProperty;
use WPGitHubReleaseUpdater\Admin;

/**
 * Tests for admin settings page menu registration.
 */
class AdminMenuTest extends UpdaterTestCase {

	/**
	 * Default menu placement remains under Tools and stores the returned hook suffix.
	 */
	public function test_default_tools_path_uses_management_page_and_stores_hook_suffix(): void {
		$GLOBALS['wp_gh_updater_test_next_management_hook'] = 'tools_page_admin-menu-hook';

		$config = $this->makeConfig();
		$admin  = $this->makeAdmin();

		$admin->addAdminMenu();

		$this->assertSame( 'tools_page_admin-menu-hook', $this->settingsHook( $admin ) );
		$this->assertCount( 1, $GLOBALS['wp_gh_updater_test_management_pages'] );
		$this->assertSame( $config->getSettingsPageSlug(), $GLOBALS['wp_gh_updater_test_management_pages'][0]['menu_slug'] );
		$this->assertSame( [], $GLOBALS['wp_gh_updater_test_submenu_pages'] );
	}

	/**
	 * Custom menu parents use a submenu under the configured parent.
	 */
	public function test_custom_parent_uses_submenu_page_and_stores_hook_suffix(): void {
		$GLOBALS['wp_gh_updater_test_next_submenu_hook'] = 'settings_page_admin-menu-hook';

		$config = $this->makeConfig(
			[
				'menu_parent' => 'options-general.php',
			]
		);
		$admin  = $this->makeAdmin();

		$admin->addAdminMenu();

		$this->assertSame( 'settings_page_admin-menu-hook', $this->settingsHook( $admin ) );
		$this->assertSame( [], $GLOBALS['wp_gh_updater_test_management_pages'] );
		$this->assertCount( 1, $GLOBALS['wp_gh_updater_test_submenu_pages'] );
		$this->assertSame( 'options-general.php', $GLOBALS['wp_gh_updater_test_submenu_pages'][0]['parent_slug'] );
		$this->assertSame( $config->getSettingsPageSlug(), $GLOBALS['wp_gh_updater_test_submenu_pages'][0]['menu_slug'] );
		$this->assertSame( $config->getCapability(), $GLOBALS['wp_gh_updater_test_submenu_pages'][0]['capability'] );
	}

	/**
	 * Settings assets load only when WordPress reports the stored settings hook.
	 */
	public function test_settings_assets_load_only_for_stored_settings_hook(): void {
		$GLOBALS['wp_gh_updater_test_next_management_hook'] = 'tools_page_admin-menu-hook';

		$config = $this->makeConfig();
		$admin  = $this->makeAdmin();

		$admin->addAdminMenu();
		$admin->enqueueScripts( $this->settingsHook( $admin ) );

		$this->assertSame( $config->getStyleHandle(), $GLOBALS['wp_gh_updater_test_enqueued_styles'][0]['handle'] );
		$this->assertSame( $config->getScriptHandle(), $GLOBALS['wp_gh_updater_test_enqueued_scripts'][0]['handle'] );
		$this->assertSame( $config->getScriptHandle(), $GLOBALS['wp_gh_updater_test_localized_scripts'][0]['handle'] );

		$GLOBALS['wp_gh_updater_test_enqueued_scripts']  = [];
		$GLOBALS['wp_gh_updater_test_enqueued_styles']   = [];
		$GLOBALS['wp_gh_updater_test_localized_scripts'] = [];

		$admin->enqueueScripts( 'some-other-hook' );

		$this->assertSame( [], $GLOBALS['wp_gh_updater_test_enqueued_styles'] );
		$this->assertSame( [], $GLOBALS['wp_gh_updater_test_enqueued_scripts'] );
		$this->assertSame( [], $GLOBALS['wp_gh_updater_test_localized_scripts'] );
	}

	/**
	 * Settings notices render only when the current screen matches the stored settings hook.
	 */
	public function test_settings_notices_render_only_for_stored_settings_hook(): void {
		$GLOBALS['wp_gh_updater_test_next_management_hook'] = 'tools_page_admin-menu-hook';

		$this->makeConfig();
		$admin = $this->makeAdmin();

		$admin->addAdminMenu();
		$GLOBALS['wp_gh_updater_test_current_screen'] = $this->settingsHook( $admin );

		ob_start();
		$admin->showAdminNotices();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Please configure your repository URL to enable updates.', $output );

		$GLOBALS['wp_gh_updater_test_current_screen'] = 'dashboard';

		ob_start();
		$admin->showAdminNotices();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Read the stored settings hook suffix.
	 */
	private function settingsHook( Admin $admin ): ?string {
		$property = new ReflectionProperty( Admin::class, 'settings_hook' );

		return $property->getValue( $admin );
	}
}
