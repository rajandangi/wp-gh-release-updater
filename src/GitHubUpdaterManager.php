<?php
/**
 * Main GitHub Updater Manager
 *
 * GitHub Release Updater UTILITY for WordPress plugins.
 * Automatically extracts plugin info - you only provide unique prefixes!
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GitHub Updater Manager Class
 *
 * This is the ONLY class you need to instantiate.
 * Plugin info (including slug) is extracted automatically from your plugin file!
 *
 * Minimal example:
 * new GitHubUpdaterManager([
 *     'plugin_file' => __FILE__,
 *     'menu_title'  => 'GitHub Updater',
 *     'page_title'  => 'My Plugin Updates',
 * ]);
 */
class GitHubUpdaterManager {

	/** Configuration instance. */
	private readonly Config $config;

	/** GitHub API instance. */
	private ?GitHubAPI $github_api = null;

	/** Updater instance. */
	private ?Updater $updater = null;

	/** Admin instance. */
	private ?Admin $admin = null;

	/** Whether the manager has been initialized. */
	private bool $initialized = false;

	/** CLI instance. */
	private ?CLI $cli = null;

	/**
	 * Constructor
	 *
	 * Plugin info (including slug) is automatically extracted from your plugin file!
	 *
	 * @param array $config_options Configuration options
	 *   Required:
	 *     - plugin_file: string - Your plugin file path (__FILE__)
	 *     - menu_title: string - Menu title (e.g., 'GitHub Updater')
	 *     - page_title: string - Page title (e.g., 'My Plugin Updates')
	 *
	 *   Optional:
	 *     - menu_parent: string (default: 'tools.php')
	 *     - capability: string (default: 'manage_options')
	 *     - cli_command: string (default: '<plugin-directory>')
	 */
	public function __construct( $config_options = [] ) {
		$plugin_file = $config_options['plugin_file'] ?? null;

		if ( ! $plugin_file ) {
			wp_die( 'GitHubUpdaterManager requires plugin_file parameter' );
		}

		$this->config = Config::getInstance( $plugin_file, $config_options );

		add_action( 'plugins_loaded', [ $this, 'init' ] );
	}

	/**
	 * Initialize the updater components
	 *
	 * Called automatically on plugins_loaded hook. Does nothing on the frontend.
	 */
	public function init(): void {
		if ( $this->initialized || ( ! is_admin() && ! $this->isCliContext() ) ) {
			return;
		}

		$this->github_api = new GitHubAPI( $this->config );
		$this->updater    = new Updater( $this->config, $this->github_api );

		if ( is_admin() ) {
			$this->admin = new Admin( $this->config, $this->github_api, $this->updater );
		}

		if ( $this->isCliContext() ) {
			$this->cli = new CLI( $this->config, $this->updater );
			$this->cli->register();
		}

		$this->initialized = true;

		do_action( 'github_updater_initialized', $this );
	}

	/** Check whether execution context is WP-CLI. */
	private function isCliContext(): bool {
		return defined( 'WP_CLI' ) && (bool) constant( 'WP_CLI' ) && class_exists( '\\WP_CLI' );
	}

	/**
	 * Activation callback
	 *
	 * Call this from register_activation_hook in your main plugin file
	 */
	public function activate(): void {
		foreach ( $this->config->getDefaultOptions() as $key => $value ) {
			if ( $this->config->getOption( $key ) === false ) {
				$this->config->addOption( $key, $value );
			}
		}

		do_action( 'github_updater_activated', $this );
	}

	/**
	 * Deactivation callback
	 *
	 * Call this from register_deactivation_hook in your main plugin file
	 */
	public function deactivate(): void {
		do_action( 'github_updater_deactivated', $this );
	}

	/**
	 * Uninstall callback
	 *
	 * Call this from uninstall hook to completely remove all data
	 */
	public function uninstall(): void {
		foreach ( array_keys( $this->config->getDefaultOptions() ) as $key ) {
			$this->config->deleteOption( $key );
		}

		do_action( 'github_updater_uninstalled', $this );
	}

	/** Get Config instance. */
	public function getConfig(): Config {
		return $this->config;
	}

	/** Get GitHub API instance. */
	public function getGitHubAPI(): ?GitHubAPI {
		return $this->github_api;
	}

	/** Get Updater instance. */
	public function getUpdater(): ?Updater {
		return $this->updater;
	}

	/** Get Admin instance. */
	public function getAdmin(): ?Admin {
		return $this->admin;
	}

	/** Get CLI instance. */
	public function getCLI(): ?CLI {
		return $this->cli;
	}

	/** Check if the manager has been initialized. */
	public function isInitialized(): bool {
		return $this->initialized;
	}
}
