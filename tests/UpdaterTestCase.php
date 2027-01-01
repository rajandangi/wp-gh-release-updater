<?php
declare(strict_types=1);

namespace WPGitHubReleaseUpdater\Tests;

use PHPUnit\Framework\TestCase;
use WPGitHubReleaseUpdater\Admin;
use WPGitHubReleaseUpdater\Config;
use WPGitHubReleaseUpdater\GitHubAPI;
use WPGitHubReleaseUpdater\Updater;

/**
 * Gives each test a throwaway plugin and clean WordPress stubs.
 */
abstract class UpdaterTestCase extends TestCase {

	/** Plugin slug, and so the prefix of its options and hooks. */
	protected const PLUGIN = 'test-plugin';

	protected string $plugin_dir;
	protected string $plugin_file;
	protected Config $config;

	protected function setUp(): void {
		parent::setUp();
		$this->resetState();

		$this->plugin_dir  = sys_get_temp_dir() . '/wp-gh-updater-test-' . uniqid( '', true );
		$this->plugin_file = $this->plugin_dir . '/' . static::PLUGIN . '.php';

		mkdir( $this->plugin_dir );
		file_put_contents( $this->plugin_file, "<?php\n/*\nPlugin Name: Test Plugin\nVersion: 1.0.0\n*/\n" );
	}

	protected function tearDown(): void {
		$this->resetState();
		if ( is_file( $this->plugin_file ) ) {
			unlink( $this->plugin_file );
		}
		rmdir( $this->plugin_dir );
		parent::tearDown();
	}

	private function resetState(): void {
		wp_gh_updater_test_reset();
		Config::clearAllInstances();
	}

	/**
	 * Options for GitHubUpdaterManager or Config, with any overrides.
	 */
	protected function pluginOptions( array $overrides = [] ): array {
		return $overrides + [
			'plugin_file' => $this->plugin_file,
			'menu_title'  => 'Test Updater',
			'page_title'  => 'Test Updater Settings',
			'cli_command' => static::PLUGIN,
		];
	}

	protected function makeConfig( array $overrides = [] ): Config {
		return $this->config = Config::getInstance( $this->plugin_file, $this->pluginOptions( $overrides ) );
	}

	protected function makeUpdater(): Updater {
		return new Updater( $this->config, new GitHubAPI( $this->config ) );
	}

	protected function makeAdmin(): Admin {
		$github_api = new GitHubAPI( $this->config );

		return new Admin( $this->config, $github_api, new Updater( $this->config, $github_api ) );
	}

	protected static function httpResponse( array $body, int $code = 200 ): array {
		return [
			'body'     => json_encode( $body ),
			'response' => [ 'code' => $code, 'message' => 'OK' ],
			'headers'  => [],
		];
	}

	protected function stubHttpResponse( array $body ): void {
		$GLOBALS['wp_gh_updater_test_http_response'] = self::httpResponse( $body );
	}

	protected static function releasePayload( string $tag_name, string $name = 'release' ): array {
		return [
			'tag_name' => $tag_name,
			'name'     => $name,
			'assets'   => [],
		];
	}

	/**
	 * Make the plugin file on disk report this version from now on.
	 */
	protected function stubInstalledVersion( string $version ): void {
		$GLOBALS['wp_gh_updater_test_get_plugin_data'] = static fn(): array => [ 'Version' => $version ];
	}
}
