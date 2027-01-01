<?php
/**
 * Configuration class for GitHub Release Updater Utility
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-plugin configuration.
 *
 * Reads plugin info from the consuming plugin's file and derives every option,
 * AJAX, asset, and nonce name from its slug, so plugins never share state.
 */
class Config {

	private const string CIPHER = 'AES-256-CBC';

	/** Slug taken from the main plugin file name. */
	private readonly string $plugin_slug;

	/** Name from the plugin header. */
	private readonly string $plugin_name;

	/** Version from the plugin header. */
	private readonly string $plugin_version;

	/** Text domain from the plugin header. */
	private readonly string $text_domain;

	/** URL of the plugin directory. */
	private readonly string $plugin_url;

	/** Path of the main file relative to the plugins directory. */
	private readonly string $plugin_basename;

	/** URL of this package's source directory. */
	private readonly string $updater_url;

	/** Database prefix plus plugin slug. */
	private readonly string $option_prefix;

	/** Parent menu slug. */
	private readonly string $menu_parent;

	/** Admin menu title. */
	private readonly string $menu_title;

	/** Admin page title. */
	private readonly string $page_title;

	/** Capability required to open the settings page. */
	private readonly string $capability;

	/** Base WP-CLI command, e.g. my-plugin. */
	private readonly string $cli_command;

	/**
	 * Instances keyed by plugin file path, so plugins using this updater do not collide.
	 *
	 * @var array<string, Config>
	 */
	private static array $instances = [];

	/**
	 * Get instance for a specific plugin
	 *
	 * @param string $plugin_file Main plugin file path
	 * @param array  $config Configuration options
	 */
	public static function getInstance( $plugin_file = null, $config = [] ): self {
		if ( ! $plugin_file ) {
			wp_die( 'GitHub Updater: Plugin file is required to get Config instance' );
		}

		return self::$instances[ self::resolvePath( $plugin_file ) ] ??= new self( $plugin_file, $config );
	}

	/**
	 * Clear instance for a specific plugin (useful for testing)
	 *
	 * @param string $plugin_file Main plugin file path
	 */
	public static function clearInstance( $plugin_file ): void {
		unset( self::$instances[ self::resolvePath( $plugin_file ) ] );
	}

	/** Clear all instances (useful for testing). */
	public static function clearAllInstances(): void {
		self::$instances = [];
	}

	/**
	 * Constructor
	 *
	 * @param string $plugin_file Main plugin file path (__FILE__ from consuming plugin)
	 * @param array  $config Configuration options, as documented on GitHubUpdaterManager.
	 */
	private function __construct( $plugin_file = null, $config = [] ) {
		if ( ! $plugin_file || ! file_exists( $plugin_file ) ) {
			wp_die( 'GitHub Updater: Invalid plugin file provided' );
		}

		if ( empty( $config['menu_title'] ) ) {
			wp_die( 'GitHub Updater Configuration Error: "menu_title" is required' );
		}

		if ( empty( $config['page_title'] ) ) {
			wp_die( 'GitHub Updater Configuration Error: "page_title" is required' );
		}

		// WP-CLI may boot this package before admin includes are loaded.
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_data = get_plugin_data( $plugin_file, false, false );

		$this->plugin_slug     = sanitize_title( basename( $plugin_file, '.php' ) );
		$this->plugin_name     = $plugin_data['Name'] ?? 'Unknown Plugin';
		$this->plugin_version  = $plugin_data['Version'] ?? '1.0.0';
		$this->text_domain     = $plugin_data['TextDomain'] ?? $this->plugin_slug;
		$this->plugin_url      = plugin_dir_url( $plugin_file );
		$this->plugin_basename = plugin_basename( $plugin_file );
		$this->updater_url     = $this->resolveUpdaterUrl( $plugin_file );
		$this->option_prefix   = $GLOBALS['wpdb']->prefix . $this->plugin_slug . '_';
		$this->menu_parent     = $config['menu_parent'] ?? 'tools.php';
		$this->menu_title      = $config['menu_title'];
		$this->page_title      = $config['page_title'];
		$this->capability      = $config['capability'] ?? 'manage_options';
		$this->cli_command     = $this->resolveCliCommand( (string) ( $config['cli_command'] ?? '' ) );
	}

	/**
	 * Sanitize the requested WP-CLI command path, which may have several words.
	 *
	 * Falls back to the plugin directory name, which keeps environments like
	 * "my-plugin" and "my-plugin-development" apart, and then to the slug.
	 *
	 * @param string $requested Requested command path.
	 */
	private function resolveCliCommand( string $requested ): string {
		$sanitize  = static fn( string $segment ): string => trim( (string) preg_replace( '/[^a-z0-9_-]+/', '-', strtolower( $segment ) ), '-_' );
		$segments  = array_map( $sanitize, (array) preg_split( '/\s+/', $requested ) );
		$directory = dirname( $this->plugin_basename );

		$candidates = [
			implode( ' ', array_filter( $segments, static fn( string $segment ): bool => '' !== $segment ) ),
			$sanitize( '.' === $directory ? $this->plugin_slug : $directory ),
		];

		foreach ( $candidates as $candidate ) {
			if ( '' !== $candidate ) {
				return $candidate;
			}
		}

		return $this->plugin_slug;
	}

	/** Get plugin slug. */
	public function getPluginSlug(): string {
		return $this->plugin_slug;
	}

	/** Get plugin name. */
	public function getPluginName(): string {
		return $this->plugin_name;
	}

	/** Get plugin version. */
	public function getPluginVersion(): string {
		return $this->plugin_version;
	}

	/** Get plugin URL. */
	public function getPluginUrl(): string {
		return $this->plugin_url;
	}

	/** Get updater manager directory. */
	public function getUpdaterDir(): string {
		return trailingslashit( __DIR__ );
	}

	/** Get updater manager URL. */
	public function getUpdaterUrl(): string {
		return $this->updater_url;
	}

	/** Get plugin basename. */
	public function getPluginBasename(): string {
		return $this->plugin_basename;
	}

	/** Get option prefix. */
	public function getOptionPrefix(): string {
		return $this->option_prefix;
	}

	/**
	 * Get full option name
	 *
	 * @param string $option_name Option name without prefix
	 * @return string Full option name with prefix
	 */
	public function getOptionName( string $option_name ): string {
		return $this->option_prefix . $option_name;
	}

	/** Get menu parent. */
	public function getMenuParent(): string {
		return $this->menu_parent;
	}

	/** Get menu title. */
	public function getMenuTitle(): string {
		return $this->menu_title;
	}

	/** Get page title. */
	public function getPageTitle(): string {
		return $this->page_title;
	}

	/** Get capability required. */
	public function getCapability(): string {
		return $this->capability;
	}

	/** Get base WP-CLI command path. */
	public function getCliCommand(): string {
		return $this->cli_command;
	}

	/** Get settings page slug. */
	public function getSettingsPageSlug(): string {
		return $this->getAssetPrefix() . 'updater-settings';
	}

	/** Get settings group. */
	public function getSettingsGroup(): string {
		return $this->plugin_slug . '_updater_settings';
	}

	/** Get settings section. */
	public function getSettingsSection(): string {
		return $this->plugin_slug . '_main';
	}

	/** Get AJAX check action. */
	public function getAjaxCheckAction(): string {
		return $this->plugin_slug . '_check';
	}

	/** Get AJAX update action. */
	public function getAjaxUpdateAction(): string {
		return $this->plugin_slug . '_update';
	}

	/** Get AJAX test repo action. */
	public function getAjaxTestRepoAction(): string {
		return $this->plugin_slug . '_test_repo';
	}

	/** Get AJAX clear cache action. */
	public function getAjaxClearCacheAction(): string {
		return $this->plugin_slug . '_clear_cache';
	}

	/** Get nonce name. */
	public function getNonceName(): string {
		return $this->plugin_slug . '_nonce';
	}

	/** Get text domain. */
	public function getTextDomain(): string {
		return $this->text_domain;
	}

	/** Get script handle. The suffix avoids clashes with the plugin's own admin scripts. */
	public function getScriptHandle(): string {
		return $this->getAssetPrefix() . 'updater-admin';
	}

	/** Get style handle. */
	public function getStyleHandle(): string {
		return $this->getAssetPrefix() . 'updater-admin';
	}

	/** Get asset prefix. */
	public function getAssetPrefix(): string {
		return str_replace( '_', '-', $this->plugin_slug ) . '-';
	}

	/** Get all default options. */
	public function getDefaultOptions(): array {
		return [
			'repository_url'   => '',
			'access_token'     => '',
			'last_checked'     => 0,
			'latest_version'   => '',
			'update_available' => false,
		];
	}

	/**
	 * Get option value
	 *
	 * @param string $option_name Option name without prefix
	 * @param mixed  $default_value Default value
	 * @return mixed Option value
	 */
	public function getOption( string $option_name, mixed $default_value = false ) {
		return get_option( $this->getOptionName( $option_name ), $default_value );
	}

	/**
	 * Update option value
	 *
	 * @param string $option_name Option name without prefix
	 * @param mixed  $value Option value
	 * @return bool Success status
	 */
	public function updateOption( string $option_name, mixed $value ) {
		return update_option( $this->getOptionName( $option_name ), $value );
	}

	/**
	 * Add option value
	 *
	 * @param string $option_name Option name without prefix
	 * @param mixed  $value Option value
	 * @return bool Success status
	 */
	public function addOption( string $option_name, mixed $value ) {
		return add_option( $this->getOptionName( $option_name ), $value );
	}

	/**
	 * Delete option value
	 *
	 * @param string $option_name Option name without prefix
	 * @return bool Success status
	 */
	public function deleteOption( string $option_name ) {
		return delete_option( $this->getOptionName( $option_name ) );
	}

	/**
	 * Encrypt sensitive data, keyed from the WordPress salts
	 *
	 * @param string $data Data to encrypt
	 * @return string Encrypted data (base64: encrypted::iv) or empty string on failure
	 */
	public function encrypt( $data ): string {
		if ( empty( $data ) ) {
			return '';
		}

		$iv        = openssl_random_pseudo_bytes( openssl_cipher_iv_length( self::CIPHER ) );
		$encrypted = openssl_encrypt( $data, self::CIPHER, $this->getEncryptionKey(), 0, $iv );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Used for encryption, not code obfuscation
		return $encrypted ? base64_encode( $encrypted . '::' . base64_encode( $iv ) ) : '';
	}

	/**
	 * Decrypt sensitive data
	 *
	 * @param string $encrypted_data Encrypted data (base64 encoded)
	 * @return string Decrypted data or empty string on failure
	 */
	public function decrypt( $encrypted_data ): string {
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Used for decryption, not code obfuscation
		$decoded = (string) base64_decode( (string) $encrypted_data, true );
		if ( ! str_contains( $decoded, '::' ) ) {
			return '';
		}

		[$encrypted, $iv_encoded] = explode( '::', $decoded, 2 );
		$iv                       = (string) base64_decode( $iv_encoded, true );
		// phpcs:enable

		if ( '' === $iv || '0' === $iv ) {
			return '';
		}

		return (string) openssl_decrypt( $encrypted, self::CIPHER, $this->getEncryptionKey(), 0, $iv );
	}

	/** Derive the 32-byte AES-256 key from this site's WordPress salts. */
	private function getEncryptionKey(): string {
		$key_material = '';
		foreach ( ['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY'] as $salt_key ) {
			if ( defined( $salt_key ) ) {
				$key_material .= constant( $salt_key );
			}
		}

		if ( '' === $key_material || '0' === $key_material ) {
			$key_material = wp_salt( 'auth' );
		}

		return hash( 'sha256', $key_material, true );
	}

	/**
	 * Save encrypted access token. An empty token deletes the option.
	 *
	 * @param string $token Access token to encrypt and save
	 * @return bool Success status
	 */
	public function saveAccessToken( $token ) {
		$token = is_string( $token ) ? trim( $token ) : '';

		if ( '' === $token || '0' === $token ) {
			return $this->deleteOption( 'access_token' );
		}

		$existing_encrypted = (string) $this->getOption( 'access_token', '' );
		if ( '' !== $existing_encrypted && hash_equals( $existing_encrypted, $token ) ) {
			return true;
		}

		// Store an already encrypted value as it is.
		return $this->updateOption( 'access_token', '' !== $this->decrypt( $token ) ? $token : $this->encrypt( $token ) );
	}

	/** Get decrypted access token. */
	public function getAccessToken(): string {
		return $this->decrypt( $this->getOption( 'access_token', '' ) );
	}

	/** Get cache key prefix for GitHub API caching. */
	public function getCachePrefix(): string {
		return $this->option_prefix . 'github_cache_';
	}

	/** Get cache duration in seconds. */
	public function getCacheDuration(): int {
		return 60;
	}

	/**
	 * Resolve symlinks in a path, or return it unchanged if it does not exist.
	 *
	 * @param string $path File or directory path.
	 */
	private static function resolvePath( $path ): string {
		$real_path = realpath( $path );

		return false === $real_path ? $path : $real_path;
	}

	/**
	 * Resolve this package's URL from its location inside the plugin.
	 *
	 * Works whether the package lives in vendor/ or vendor_prefixed/.
	 *
	 * @param string $plugin_file Main plugin file path.
	 */
	private function resolveUpdaterUrl( string $plugin_file ): string {
		$plugin_dir  = trailingslashit( wp_normalize_path( self::resolvePath( dirname( $plugin_file ) ) ) );
		$updater_dir = trailingslashit( wp_normalize_path( self::resolvePath( __DIR__ ) ) );

		if ( str_starts_with( $updater_dir, $plugin_dir ) ) {
			return plugin_dir_url( $plugin_file ) . substr( $updater_dir, strlen( $plugin_dir ) );
		}

		return trailingslashit( plugin_dir_url( __FILE__ ) );
	}
}
