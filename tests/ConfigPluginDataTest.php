<?php
declare(strict_types=1);

/**
 * Config plugin data extraction tests.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater\Tests;

use PHPUnit\Framework\Attributes\Test;

/**
 * Tests that Config uses WordPress' plugin header parser.
 */
class ConfigPluginDataTest extends UpdaterTestCase {

	protected const PLUGIN = 'config-data-test-plugin';

	/**
	 * Config should call WordPress' get_plugin_data(), once and only when a value is needed.
	 */
	#[Test]
	public function extract_plugin_data_uses_wordpress_get_plugin_data(): void {
		$calls = [];

		$GLOBALS['wp_gh_updater_test_get_plugin_data'] = static function ( string $plugin_file, bool $markup, bool $translate ) use ( &$calls ): array {
			$calls[] = [
				'plugin_file' => $plugin_file,
				'markup'      => $markup,
				'translate'   => $translate,
			];

			return [
				'Name'       => 'WordPress Parsed Plugin',
				'Version'    => '9.8.7',
				'TextDomain' => 'wordpress-parsed-domain',
			];
		};

		$config = $this->makeConfig();
		$this->assertSame( [], $calls, 'Public page views must not read the plugin file.' );

		$this->assertSame( 'WordPress Parsed Plugin', $config->getPluginName() );
		$this->assertSame( '9.8.7', $config->getPluginVersion() );
		$this->assertSame( 'wordpress-parsed-domain', $config->getTextDomain() );
		$this->assertSame( 'config-data-test-plugin', $config->getPluginSlug() );
		$this->assertSame(
			[
				[
					'plugin_file' => $this->plugin_file,
					'markup'      => false,
					'translate'   => false,
				],
			],
			$calls
		);
	}
}
