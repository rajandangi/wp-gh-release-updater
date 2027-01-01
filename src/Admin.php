<?php

/**
 * Admin class for WP GitHub Release Updater
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin class
 */
class Admin {

	/**
	 * Settings page hook suffix returned by WordPress.
	 */
	private ?string $settings_hook = null;

	/**
	 * Constructor
	 *
	 * @param Config    $config Configuration instance.
	 * @param GitHubAPI $github_api GitHub API instance.
	 * @param Updater   $updater Updater instance.
	 */
	public function __construct( private $config, private $github_api, private $updater ) {
		add_action( 'admin_menu', $this->addAdminMenu(...) );
		add_action( 'admin_init', $this->registerSettings(...) );
		add_action( 'admin_enqueue_scripts', $this->enqueueScripts(...) );
		add_action( 'admin_notices', $this->showAdminNotices(...) );

		$plugin_basename = $config->getPluginBasename();
		add_filter( 'plugin_action_links_' . $plugin_basename, $this->addPluginActionLinks(...) );
		add_filter( 'network_admin_plugin_action_links_' . $plugin_basename, $this->addPluginActionLinks(...) );

		add_action( 'wp_ajax_' . $this->getQuickCheckAction(), $this->ajaxQuickCheckForUpdates(...) );
		add_action( 'wp_ajax_' . $config->getAjaxTestRepoAction(), $this->ajaxTestRepository(...) );
	}

	/** Get the action, also used as nonce name, of the plugins page update check. */
	private function getQuickCheckAction(): string {
		return $this->config->getPluginSlug() . '_check_updates_quick';
	}

	/**
	 * Add admin menu page
	 */
	public function addAdminMenu(): void {
		$menu_parent = $this->config->getMenuParent();
		$page        = [
			$this->config->getPageTitle(),
			$this->config->getMenuTitle(),
			$this->config->getCapability(),
			$this->config->getSettingsPageSlug(),
			$this->displaySettingsPage(...),
		];

		$settings_hook = 'tools.php' === $menu_parent ? add_management_page( ...$page ) : add_submenu_page( $menu_parent, ...$page );

		$this->settings_hook = is_string( $settings_hook ) ? $settings_hook : null;
	}

	/**
	 * Register plugin settings
	 */
	public function registerSettings(): void {
		$sanitizers = [
			'repository_url' => $this->sanitizeRepositoryUrl(...),
			'access_token'   => $this->sanitizeAccessToken(...),
		];

		foreach ( $sanitizers as $option => $sanitizer ) {
			register_setting(
				$this->config->getSettingsGroup(),
				$this->config->getOptionName( $option ),
				[
					'type'              => 'string',
					'sanitize_callback' => $sanitizer,
					'default'           => '',
				]
			);
		}
	}

	/**
	 * Enqueue admin scripts and styles
	 *
	 * @param string $hook Current admin page hook
	 */
	public function enqueueScripts( $hook ): void {
		$assets_url = $this->config->getUpdaterUrl() . 'admin/';
		$version    = $this->config->getPluginVersion();

		if ( 'plugins.php' === $hook ) {
			wp_enqueue_script( $this->config->getPluginSlug() . '-plugins-page', $assets_url . 'js/plugins-page.js', [], $version, true );
			return;
		}

		if ( null === $this->settings_hook || $hook !== $this->settings_hook ) {
			return;
		}

		wp_enqueue_style( $this->config->getStyleHandle(), $assets_url . 'css/admin.css', [], $version );
		wp_enqueue_script( $this->config->getScriptHandle(), $assets_url . 'js/admin.js', [], $version, true );

		// The variable name is per plugin, so several plugins can use this updater.
		wp_localize_script(
			$this->config->getScriptHandle(),
			str_replace( '-', '_', $this->config->getPluginSlug() ) . '_GitHubUpdater',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( $this->config->getNonceName() ),
				'actions' => ['testRepo' => $this->config->getAjaxTestRepoAction()],
				'strings' => ['error' => 'An error occurred. Please try again.'],
			]
		);
	}

	/**
	 * Display settings page
	 */
	public function displaySettingsPage(): void {
		if ( ! current_user_can( $this->config->getCapability() ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.' ) );
		}

		include $this->config->getUpdaterDir() . 'admin/views/settings.php';
	}

	/**
	 * Settings section description callback
	 */
	public function settingsSectionCallback(): void {
		echo '<p>' . esc_html__( 'Configure your GitHub repository settings.', 'github-updater' ) . '</p>';
	}

	/**
	 * Repository URL field callback
	 */
	public function repositoryUrlFieldCallback(): void {
		$value = $this->config->getOption( 'repository_url', '' );
		echo '<input type="text" id="repository_url" name="' . esc_attr( $this->config->getOptionName( 'repository_url' ) ) . '" value="' . esc_attr( $value ) . '" class="regular-text" placeholder="owner/repo or https://github.com/owner/repo" />';
		echo '<p class="description">Enter the GitHub repository URL or owner/repo format.</p>';
	}

	/**
	 * Access Token field callback
	 */
	public function accessTokenFieldCallback(): void {
		// Show a mask instead of the stored token.
		$value = empty( $this->config->getOption( 'access_token', '' ) ) ? '' : str_repeat( '*', 40 );

		echo '<input type="password" id="access_token" name="' . esc_attr( $this->config->getOptionName( 'access_token' ) ) . '" value="' . esc_attr( $value ) . '" class="regular-text" placeholder="ghp_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" autocomplete="off" />';
		echo '<p class="description"><strong>Required for private repositories.</strong> GitHub Personal Access Token with <code>repo</code> scope. <strong>Highly recommended for public repositories</strong> to avoid API rate limits (60 requests/hour without token, 5000 with token).</p>';
	}

	/**
	 * Sanitize repository URL
	 *
	 * @param string $url Repository URL
	 * @return string Sanitized URL
	 */
	public function sanitizeRepositoryUrl( $url ) {
		$sanitized_url = sanitize_text_field( $url );

		if ( $this->config->getOption( 'repository_url', '' ) !== $sanitized_url ) {
			$this->github_api->clearCache();
		}

		return $sanitized_url;
	}

	/**
	 * Sanitize access token
	 *
	 * @param string $token Access token
	 * @return string Encrypted token
	 */
	public function sanitizeAccessToken( $token ) {
		$token    = is_string( $token ) ? trim( $token ) : '';
		$existing = (string) $this->config->getOption( 'access_token', '' );

		// The field shows a mask when a token is saved; submitting it changes nothing.
		if ( $this->isMasked( $token ) ) {
			return $existing;
		}

		// WordPress can run this on an already encrypted value; do not encrypt it twice.
		if ( '' !== $token && ( hash_equals( $existing, $token ) || '' !== $this->config->decrypt( $token ) ) ) {
			return $token;
		}

		return $this->config->encrypt( sanitize_text_field( $token ) );
	}

	/**
	 * Check whether a submitted token is the mask shown for a saved one
	 *
	 * @param string $token Submitted token
	 */
	private function isMasked( string $token ): bool {
		return 1 === preg_match( '/^\*+$/', $token );
	}

	/**
	 * AJAX handler for testing repository access
	 */
	public function ajaxTestRepository(): void {
		$nonce      = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		$has_access = current_user_can( $this->config->getCapability() );

		if ( ! wp_verify_nonce( $nonce, $this->config->getNonceName() ) || ! $has_access ) {
			$this->logWarning(
				'AJAX test-repository request failed security checks.',
				[
					'user_id'    => get_current_user_id(),
					'has_nonce'  => '' !== $nonce ? 'yes' : 'no',
					'has_access' => $has_access ? 'yes' : 'no',
				]
			);

			wp_die( 'Security check failed' );
		}

		$repository_url = isset( $_POST['repository_url'] ) ? sanitize_text_field( wp_unslash( $_POST['repository_url'] ) ) : '';
		$access_token   = isset( $_POST['access_token'] ) ? sanitize_text_field( wp_unslash( $_POST['access_token'] ) ) : '';

		if ( $this->isMasked( $access_token ) ) {
			$access_token = $this->config->getAccessToken();
		}

		// Test the submitted settings, which may not be saved yet.
		$test_api = new GitHubAPI( $this->config );
		$result   = [
			'success' => false,
			'message' => 'Invalid repository URL format.',
		];

		if ( $test_api->setRepositoryFromUrl( $repository_url, $access_token ) ) {
			$access = $test_api->testRepositoryAccess();
			$result = [
				'success' => ! is_wp_error( $access ),
				'message' => is_wp_error( $access ) ? Logger::redact( $access->get_error_message() ) : 'Repository access successful!',
			];
		}

		wp_send_json( $result );
	}

	/**
	 * Show admin notices
	 */
	public function showAdminNotices(): void {
		if ( null === $this->settings_hook || get_current_screen()?->id !== $this->settings_hook ) {
			return;
		}

		if ( empty( $this->config->getOption( 'repository_url', '' ) ) ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html( $this->config->getPluginName() ) . ':</strong> Please configure your repository URL to enable updates.</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- GET parameter from settings page redirect.
		if ( isset( $_GET['settings-updated'] ) && 'true' === $_GET['settings-updated'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>Settings saved successfully.</p></div>';
		}
	}

	/**
	 * Add "Check for Updates" action link on plugins page
	 *
	 * @param array $links Existing plugin action links
	 * @return array Modified links
	 */
	public function addPluginActionLinks( $links ): array {
		$action = $this->getQuickCheckAction();

		$check_updates_link = sprintf(
			'<a href="#" data-wp-gh-release-updater-check="1" data-plugin="%s" data-action="%s" data-nonce="%s" data-ajax-url="%s">%s</a>',
			esc_attr( $this->config->getPluginBasename() ),
			esc_attr( $action ),
			esc_attr( wp_create_nonce( $action ) ),
			esc_url( admin_url( 'admin-ajax.php' ) ),
			esc_html__( 'Check for Updates', 'default' )
		);

		// Add as first link (before Deactivate)
		return array_merge( ['check_updates' => $check_updates_link], $links );
	}

	/**
	 * Handle quick update check from plugins page (AJAX)
	 */
	public function ajaxQuickCheckForUpdates(): void {
		check_ajax_referer( $this->getQuickCheckAction(), 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			$this->logWarning( 'AJAX quick-check denied due to insufficient permissions.', ['user_id' => get_current_user_id()] );
			wp_send_json_error( ['message' => 'Insufficient permissions.'] );
		}

		$result = $this->updater->checkForUpdatesFresh();

		if ( ! $result['success'] ) {
			$this->logWarning( 'AJAX quick-check returned updater failure.', ['message' => $result['message']] );
			wp_send_json_error( ['message' => Logger::redact( $result['message'] )] );
		}

		wp_send_json_success(
			[
				'message'          => $result['message'],
				'update_available' => $result['update_available'],
				'latest_version'   => $result['latest_version'],
			]
		);
	}

	/**
	 * Log an admin warning
	 *
	 * @param string $message Main message
	 * @param array  $context Key/value context
	 */
	private function logWarning( string $message, array $context ): void {
		Logger::log( $this->config, 'WARN', 'Admin', $message, $context );
	}
}
