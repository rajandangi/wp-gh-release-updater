<?php
/**
 * Updater class for WP GitHub Release Updater
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updater class
 */
class Updater {

	/**
	 * Config instance
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * GitHub API instance
	 *
	 * @var GitHubAPI|null
	 */
	private $github_api;

	/**
	 * Current plugin version
	 *
	 * @var string
	 */
	private $current_version;

	/**
	 * Whether this request holds the update lock.
	 *
	 * @var bool
	 */
	private bool $holds_update_lock = false;

	/**
	 * Constructor
	 *
	 * @param Config    $config Configuration instance
	 * @param GitHubAPI $github_api GitHub API instance
	 */
	public function __construct( $config, $github_api ) {
		$this->config          = $config;
		$this->github_api      = $github_api;
		$this->current_version = $config->getPluginVersion();

		// Hook into WordPress update transient to inject update information
		add_filter( 'site_transient_update_plugins', array( $this, 'injectUpdateInfo' ), 10, 1 );

		// Resolve authenticated download URL just-in-time before WordPress downloads the package.
		add_filter( 'upgrader_pre_download', array( $this, 'handlePreDownload' ), 10, 3 );

		// Fix extracted directory name when ZIP internal folder doesn't match the plugin directory.
		add_filter( 'upgrader_source_selection', array( $this, 'fixSourceDirectory' ), 10, 4 );

		// Clear update cache after successful plugin upgrade (priority 5 for better compatibility)
		add_action( 'upgrader_process_complete', array( $this, 'clearCacheAfterUpdate' ), 5, 2 );
	}

	/**
	 * Check for updates
	 *
	 * @return array Update check result
	 */
	public function checkForUpdates() {
		return $this->checkForUpdatesWithApi( $this->github_api, true );
	}

	/**
	 * Core update check logic.
	 *
	 * @param GitHubAPI $github_api GitHub API instance.
	 * @param bool      $persist_options Whether to persist update state (latest_version, update_available, release_snapshot).
	 * @return array Update check result.
	 */
	private function checkForUpdatesWithApi( GitHubAPI $github_api, bool $persist_options = true ): array {
		$result = array(
			'success'          => false,
			'current_version'  => $this->current_version,
			'latest_version'   => '',
			'update_available' => false,
			'message'          => '',
			'release_data'     => null,
		);

		try {
			// Get latest release from GitHub
			$release_data = $github_api->getLatestRelease();

			if ( is_wp_error( $release_data ) ) {
				$result['message'] = $release_data->get_error_message();
				Logger::log( $this->config, 'ERROR', 'Updater', $result['message'], array( 'action' => 'Check' ) );
				return $result;
			}

			// Check if this is a pre-release
			$include_prereleases = $this->config->getOption( 'include_prereleases', false );
			$is_prerelease       = $this->isPreRelease( $release_data['tag_name'] );

			if ( $is_prerelease && ! $include_prereleases ) {
				$result['message'] = sprintf(
					'Latest release (%s) is a pre-release. Enable "Include Pre-releases" to use it.',
					$release_data['tag_name']
				);
				return $result;
			}

			$latest_version = $this->extractVersionFromTag( $release_data['tag_name'] );

			if ( empty( $latest_version ) ) {
				$result['message'] = 'Could not extract version from release tag: ' . $release_data['tag_name'];
				Logger::log( $this->config, 'ERROR', 'Updater', $result['message'], array( 'action' => 'Check' ) );
				return $result;
			}

			$result['latest_version']   = $latest_version;
			$result['release_data']     = $release_data;
			$result['update_available'] = $this->isUpdateAvailable( $this->current_version, $latest_version );
			$result['success']          = true;

			if ( $result['update_available'] ) {
				$result['message'] = sprintf(
					'Update available: %s → %s',
					$this->current_version,
					$latest_version
				);
			} else {
				$result['message'] = 'You have the latest version installed.';
			}

			if ( $persist_options ) {
				// Update WordPress options with release snapshot
				$this->config->updateOption( 'latest_version', $latest_version );
				$this->config->updateOption( 'update_available', $result['update_available'] );
				$this->config->updateOption( 'last_checked', time() );
				// Store release data snapshot to prevent race conditions.
				// `is_public` captures the auth mode at fetch time so the
				// download path does not flip if the user later clears the
				// token between check and update.
				$release_snapshot = array(
					'version'      => $latest_version,
					'tag_name'     => $release_data['tag_name'],
					'published_at' => $release_data['published_at'] ?? '',
					'assets'       => $release_data['assets'] ?? array(),
					'html_url'     => $release_data['html_url'] ?? '',
					'is_public'    => ! $github_api->hasAccessToken(),
				);
				$this->config->updateOption( 'release_snapshot', $release_snapshot );
			}
} catch ( \Exception $e ) {
			$result['message'] = 'Error checking for updates: ' . $e->getMessage();
			Logger::log( $this->config, 'ERROR', 'Updater', $result['message'], array( 'action' => 'Check' ) );
		}

		return $result;
	}

	/**
	 * Check for updates after clearing updater cache.
	 *
	 * This is used by admin quick check and CLI so both entry points
	 * execute the same check workflow.
	 *
	 * @return array Update check result
	 */
	public function checkForUpdatesFresh() {
		$this->github_api->clearCache();
		delete_site_transient( 'update_plugins' );

		return $this->checkForUpdatesWithApi( $this->github_api, true );
	}

	/**
	 * Validate the full update pipeline without performing the update.
	 *
	 * Runs every step that `update` would execute — check for updates,
	 * locate the matching release asset, resolve the download URL (including
	 * the authenticated redirect for private repos) — and returns a
	 * structured result.  Use this from CLI commands (`test-repo`,
	 * `update --dry`) to surface problems before an actual upgrade.
	 *
	 * @param string|null $repository_url Optional repository URL override.
	 * @param string|null $access_token   Optional access token override.
	 * @param bool        $persist_options Whether to persist overrides to options.
	 * @return array{
	 *     success: bool,
	 *     current_version: string,
	 *     latest_version: string,
	 *     update_available: bool,
	 *     download_url: string,
	 *     message: string,
	 * }
	 */
	public function validateUpdateReadiness( ?string $repository_url = null, ?string $access_token = null, bool $persist_options = true ): array {
		$result = array(
			'success'          => false,
			'current_version'  => $this->current_version,
			'latest_version'   => '',
			'update_available' => false,
			'download_url'     => '',
			'message'          => '',
		);

		$repo_url = null !== $repository_url ? trim( (string) $repository_url ) : trim( (string) $this->config->getOption( 'repository_url', '' ) );
		$token    = null !== $access_token ? trim( (string) $access_token ) : trim( (string) $this->config->getAccessToken() );
		$api      = $this->github_api;

		// If overrides are provided, validate and use a separate GitHubAPI instance.
		if ( null !== $repository_url || null !== $access_token ) {
			if ( '' === $repo_url ) {
				$result['message'] = 'Repository URL is empty. Save settings first or pass --repository-url.';
				return $result;
			}

			$api = new GitHubAPI( $this->config );
			if ( ! $api->setRepositoryFromUrl( $repo_url, $token ) ) {
				$result['message'] = 'Invalid repository URL format. Use owner/repo or https://github.com/owner/repo';
				return $result;
			}
		}

		// Step 1 — Check for updates (clears cache first).
		$api->clearCache();
		delete_site_transient( 'update_plugins' );
		$check = $this->checkForUpdatesWithApi( $api, $persist_options );

		if ( ! $check['success'] ) {
			$result['message'] = $check['message'];
			return $result;
		}

		$result['current_version']  = $check['current_version'];
		$result['latest_version']   = $check['latest_version'];
		$result['update_available'] = $check['update_available'];

		if ( ! $check['update_available'] ) {
			$result['success'] = true;
			$result['message'] = 'No update available. You have the latest version installed.';
			return $result;
		}

		// Step 2 — Locate matching asset and resolve download URL.
		$release_data = $check['release_data'] ?? array();
		$download_url = $this->findDownloadAsset( $release_data, $token );

		if ( '' === $download_url ) {
			$result['message'] = 'Update available but no downloadable asset found. Check release assets on GitHub.';
			return $result;
		}

		$result['download_url'] = $download_url;
		$result['success']      = true;
		$result['message']      = sprintf(
			'Update available: %s → %s. Download URL resolved successfully.',
			$check['current_version'],
			$check['latest_version']
		);

		return $result;
	}

	/**
	 * Inject update information into WordPress update transient
	 * This allows WordPress to see the update and enable the "Update now" button
	 *
	 * Manual check approach: Only injects data that was manually checked by user
	 * But ensures it's ALWAYS available when WordPress checks the transient
	 *
	 * @param object|false $transient Update plugins transient
	 * @return object|false Modified transient
	 */
	public function injectUpdateInfo( $transient ) {
		// If transient is not an object, return as-is
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		// Ensure response array exists
		if ( ! isset( $transient->response ) ) {
			$transient->response = array();
		}

		// Ensure no_update array exists
		if ( ! isset( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		$plugin_basename = $this->config->getPluginBasename();

		// Get stored update information (from manual check)
		$latest_version   = $this->config->getOption( 'latest_version', '' );
		$update_available = $this->config->getOption( 'update_available', false );
		$release_snapshot = $this->config->getOption( 'release_snapshot', array() );

		// CRITICAL: Only inject if we have data AND it's valid
		// This ensures we don't inject stale or incorrect data
		if ( ! empty( $latest_version ) && ! empty( $release_snapshot ) ) {
			// Verify the version is actually newer than current
			if ( $update_available && $this->isUpdateAvailable( $this->current_version, $latest_version ) ) {
				// Get the package URL for the matching asset.
				// For public repos this is the browser_download_url (ready to use).
				// For private repos this is the API asset URL; the actual
				// pre-signed download URL is resolved just-in-time by
				// handlePreDownload() during the upgrade, avoiding an HTTP
				// call on every admin page load.
				$package_url = $this->getAssetPackageUrl( $release_snapshot );

				if ( ! empty( $package_url ) ) {
					$repo_url = $this->config->getOption( 'repository_url', 'https://github.com' );

					// Inject into response array - this shows the update notification
					$transient->response[ $plugin_basename ] = (object) array(
						'slug'         => $this->config->getPluginSlug(),
						'plugin'       => $plugin_basename,
						'new_version'  => $latest_version,
						'package'      => $package_url,
						'url'          => $repo_url,
						'tested'       => get_bloginfo( 'version' ),
						'requires'     => '6.9',
						'requires_php' => '8.3',
						'icons'        => array(),
						'banners'      => array(),
					);

					// Remove from no_update if it exists there
					if ( isset( $transient->no_update[ $plugin_basename ] ) ) {
						unset( $transient->no_update[ $plugin_basename ] );
					}
				}
			} else {
				// No update available OR current version >= latest version
				// Add to no_update array to prevent "compatibility unknown" warning
				$transient->no_update[ $plugin_basename ] = (object) array(
					'slug'         => $this->config->getPluginSlug(),
					'plugin'       => $plugin_basename,
					'new_version'  => $this->current_version,
					'url'          => $this->config->getOption( 'repository_url', 'https://github.com' ),
					'package'      => '',
					'tested'       => get_bloginfo( 'version' ),
					'requires'     => '6.9',
					'requires_php' => '8.3',
				);

				// Remove from response if it exists there (in case of version rollback)
				if ( isset( $transient->response[ $plugin_basename ] ) ) {
					unset( $transient->response[ $plugin_basename ] );
				}
			}
		}

		return $transient;
	}

	/**
	 * Find the matching ZIP release asset.
	 *
	 * Looks for a ZIP file whose name matches the configured asset prefix.
	 * Returns the raw asset array on success, null on failure.
	 * No HTTP calls — this is a pure data lookup.
	 *
	 * @param array $release_data GitHub release data (full or snapshot).
	 * @return array|null Matching asset entry or null.
	 */
	private function findMatchingAsset( array $release_data ): ?array {
		if ( empty( $release_data['assets'] ) ) {
			return null;
		}

		$prefix   = rtrim( $this->config->getAssetPrefix(), '-' );
		$patterns = array(
			strtolower( $prefix . '.zip' ),
			strtolower( str_replace( '_', '-', $prefix ) . '.zip' ),
			strtolower( str_replace( '-', '_', $prefix ) . '.zip' ),
		);

		foreach ( $release_data['assets'] as $asset ) {
			if ( ! $this->isZipFile( $asset ) ) {
				continue;
			}

			$asset_name = strtolower( $asset['name'] );

			foreach ( $patterns as $pattern ) {
				if ( $asset_name === $pattern ) {
					return $asset;
				}
			}
		}

		return null;
	}

	/**
	 * Locate the release asset and resolve its direct download URL.
	 *
	 * Used by validateUpdateReadiness() to verify the entire download
	 * pipeline (asset selection + pre-signed URL resolution). Makes one
	 * HTTP call for private repos — do NOT use in filters that run on
	 * every admin page load (use getAssetPackageUrl() instead).
	 *
	 * @param array  $release_data GitHub release data (full or snapshot).
	 * @param string $token        Access token for private repos.
	 * @return string Resolved download URL, or empty string on failure.
	 */
	private function findDownloadAsset( array $release_data, string $token = '' ): string {
		if ( empty( $release_data['assets'] ) ) {
			Logger::log( $this->config, 'ERROR', 'Updater', 'No assets found in release. Please upload a proper build ZIP file.', array( 'action' => 'Download' ) );
			return '';
		}

		$asset = $this->findMatchingAsset( $release_data );

		if ( null === $asset ) {
			$prefix = rtrim( $this->config->getAssetPrefix(), '-' );
			Logger::log(
				$this->config,
				'ERROR',
				'Updater',
				sprintf(
					'No matching asset found. Expected: %s.zip. Available: %s',
					$prefix,
					implode( ', ', array_column( $release_data['assets'], 'name' ) )
				),
				array( 'action' => 'Download' )
			);
			return '';
		}

		$token        = trim( $token );
		$download_url = '';

		if ( '' === $token && ! empty( $asset['browser_download_url'] ) ) {
			// Public repo — browser_download_url works without auth.
			$download_url = $asset['browser_download_url'];
		} else {
			$api_url = $asset['url'] ?? '';

			if ( '' === $api_url ) {
				// No API URL — fall back to browser_download_url if present.
				$download_url = $asset['browser_download_url'] ?? '';
			} else {
				// Private (or authenticated) repo — resolve the API 302.
				// WordPress strips Authorization on cross-domain redirects,
				// so we capture the Location header ourselves.
				$response = wp_remote_get(
					$api_url,
					array(
						'timeout'     => 30,
						'redirection' => 0,
						'headers'     => array(
							'Authorization' => 'token ' . $token,
							'Accept'        => 'application/octet-stream',
						),
					)
				);

				if ( is_wp_error( $response ) ) {
					Logger::log( $this->config, 'ERROR', 'Updater', 'Failed to resolve asset redirect.', array( 'action' => 'Download', 'error' => $response->get_error_message() ) );
					return '';
				}

				$status   = wp_remote_retrieve_response_code( $response );
				$location = wp_remote_retrieve_header( $response, 'location' );

				if ( in_array( $status, array( 301, 302 ), true ) && '' !== $location ) {
					$download_url = $location;
				} elseif ( 200 === $status && ! empty( $asset['browser_download_url'] ) ) {
					$download_url = $asset['browser_download_url'];
				} else {
					Logger::log( $this->config, 'WARN', 'Updater', sprintf( 'Unexpected status %d while resolving asset URL.', $status ), array( 'action' => 'Download', 'url' => $api_url ) );
					return '';
				}
			}
		}

		if ( '' === $download_url ) {
			Logger::log( $this->config, 'ERROR', 'Updater', 'Could not resolve download URL for asset.', array( 'action' => 'Download', 'asset' => $asset['name'] ) );
			return '';
		}

		return apply_filters(
			$this->config->getPluginSlug() . '_download_url',
			$download_url,
			$asset,
			$release_data
		);
	}

	/**
	 * Get the package URL for the matching asset without resolving redirects.
	 *
	 * Used by injectUpdateInfo() where we need a URL to store in the transient
	 * but must NOT make HTTP calls (the filter runs on every admin page load).
	 *
	 * Auth mode is read from the release snapshot's `is_public` flag — the
	 * value captured at fetch time — not from the current token. If the user
	 * clears their token between check and update, the package URL still
	 * points at the API asset URL so handlePreDownload() can surface a
	 * `github_no_access_token` WP_Error cleanly instead of leaking a private
	 * download attempt through WP's standard downloader.
	 *
	 * @param array $release_data GitHub release data (full or snapshot).
	 * @return string Package URL or empty string.
	 */
	private function getAssetPackageUrl( array $release_data ): string {
		$asset = $this->findMatchingAsset( $release_data );

		if ( null === $asset ) {
			return '';
		}

		// Honor the auth mode captured at fetch time. Snapshots written before
		// the `is_public` field existed fall back to the current-token check
		// for one cycle; the next refresh repopulates the field.
		if ( array_key_exists( 'is_public', $release_data ) ) {
			$is_public = (bool) $release_data['is_public'];
		} else {
			$is_public = '' === trim( (string) $this->config->getAccessToken() );
		}

		if ( $is_public && ! empty( $asset['browser_download_url'] ) ) {
			return $asset['browser_download_url'];
		}

		// Authenticated path — return the API URL. handlePreDownload() will
		// resolve this to a pre-signed URL at download time, or return a
		// `github_no_access_token` WP_Error if the token was cleared since
		// the snapshot was captured.
		return $asset['url'] ?? '';
	}

	/**
	 * Resolve authenticated download URL just-in-time before WordPress
	 * downloads the update package.
	 *
	 * This filter fires in WP_Upgrader::download_package() BEFORE
	 * WordPress attempts to download the file.  For private repos the
	 * package URL in the transient is a GitHub API asset URL that
	 * requires authentication.
	 *
	 * Uses a two-phase approach to avoid leaking the Authorization
	 * header to the CDN (which causes 401 on servers with older cURL
	 * that forwards auth headers on cross-domain redirects):
	 *
	 *   Phase 1: Send an authenticated request with redirection=0 to
	 *            capture the 302 Location header (pre-signed URL).
	 *   Phase 2: Download from the pre-signed URL using download_url()
	 *            with NO auth headers — the token is baked into the URL.
	 *
	 * This is the same resolve logic used by validateUpdateReadiness()
	 * (test-repo / update --dry), guaranteeing consistency.
	 *
	 * @param bool|\WP_Error $reply   Whether to bail without returning the package (default false).
	 * @param string         $package The package file name or URL.
	 * @param \WP_Upgrader   $upgrader The WP_Upgrader instance.
	 * @return bool|string|\WP_Error Unmodified $reply, or local file path on success, or WP_Error.
	 */
	public function handlePreDownload( $reply, $package, $upgrader ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// Honor any decision an earlier upgrader_pre_download filter already
		// returned (a local file path, a WP_Error, or any non-false value).
		// Only the default `false` means "no one has handled this yet".
		if ( false !== $reply ) {
			return $reply;
		}

		if ( ! is_string( $package ) || '' === $package ) {
			return $reply;
		}

		// Verify this package belongs to our release snapshot. Match against
		// EITHER the API asset URL (private repo path) OR the browser_download_url
		// (public repo path) — both shapes are valid package URLs depending on
		// what getAssetPackageUrl() wrote into the transient.
		$release_snapshot = $this->config->getOption( 'release_snapshot', array() );
		$matched_asset    = null;
		$is_public_path   = false;

		foreach ( $release_snapshot['assets'] ?? array() as $asset ) {
			if ( isset( $asset['url'] ) && $asset['url'] === $package ) {
				$matched_asset = $asset;
				break;
			}
			if ( isset( $asset['browser_download_url'] ) && $asset['browser_download_url'] === $package ) {
				$matched_asset  = $asset;
				$is_public_path = true;
				break;
			}
		}

		if ( null === $matched_asset ) {
			// Not our plugin's asset — let WordPress handle it.
			return $reply;
		}

		// Acquire a cross-request lock so two simultaneous "Update now"
		// clicks (or admin + cron) cannot race on file replacement. The
		// lock is held through extraction: released in clearCacheAfterUpdate
		// on success, or on shutdown if the update fails later. WP core's
		// 5-minute TTL covers a request that dies without shutting down.
		// Local failures inside this handler release explicitly.
		$slug = $this->config->getPluginSlug();

		if ( ! \WP_Upgrader::create_lock( $this->getUpdateLockName(), 5 * MINUTE_IN_SECONDS ) ) {
			Logger::log( $this->config, 'WARN', 'Updater', sprintf( 'Update skipped: another update is in progress for %s.', $slug ), array( 'action' => 'Lock' ) );
			return new \WP_Error(
				'update_in_progress',
				__( 'A plugin update is already in progress. Please wait a few minutes and try again.', 'wp-github-release-updater' )
			);
		}

		$this->holds_update_lock = true;

		// WP_Upgrader::run() skips upgrader_process_complete when unpacking
		// fails, so shutdown is the only hook every failure reaches. Run last:
		// core restores the previous version on shutdown too.
		add_action(
			'shutdown',
			function (): void {
				$this->releaseUpdateLock();
			},
			PHP_INT_MAX
		);

		if ( $is_public_path ) {
			// Public repo — browser_download_url is directly downloadable.
			// WP's standard download_url() handles the rest. Lock stays
			// held for that download + extraction; released by
			// clearCacheAfterUpdate (success) or shutdown (failure).
			return $reply;
		}

		$token = trim( (string) $this->config->getAccessToken() );

		if ( '' === $token ) {
			// Private path requested but no token configured — cannot
			// authenticate. Release lock so the slot frees immediately.
			$this->releaseUpdateLock();
			Logger::log( $this->config, 'ERROR', 'Updater', 'handlePreDownload: private asset URL without access token.', array( 'action' => 'Download' ) );
			return new \WP_Error(
				'github_no_access_token',
				__( 'GitHub access token is required to download this private repository asset.', 'wp-github-release-updater' )
			);
		}

		// ── Phase 1: Resolve the pre-signed download URL ──────────────
		// Send an authenticated request with redirection=0 so cURL does
		// NOT follow the redirect — this prevents the Authorization
		// header from being forwarded to objects.githubusercontent.com
		// (which causes 401 on servers with older cURL < 7.58).
		$auth_header = 'token ' . $token;

		// Guard: Other plugins (e.g. PUC in admin-menu-editor-pro) hook
		// into http_request_args and override the Authorization header for
		// all api.github.com requests with their own token.  We register
		// a late-priority filter that forcibly restores our header.
		$guard_cb = function ( $parsed_args, $url ) use ( $package, $auth_header ) {
			if ( $url === $package ) {
				$parsed_args['headers']['Authorization'] = $auth_header;
				$parsed_args['headers']['Accept']        = 'application/octet-stream';
			}
			return $parsed_args;
		};
		add_filter( 'http_request_args', $guard_cb, PHP_INT_MAX, 2 );

		$resolve_response = wp_remote_get(
			$package,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => $auth_header,
					'Accept'        => 'application/octet-stream',
				),
			)
		);

		remove_filter( 'http_request_args', $guard_cb, PHP_INT_MAX );

		if ( is_wp_error( $resolve_response ) ) {
			$this->releaseUpdateLock();
			Logger::log( $this->config, 'ERROR', 'Updater', 'handlePreDownload: Failed to resolve asset redirect.', array( 'action' => 'Download', 'error' => $resolve_response->get_error_message() ) );
			return $resolve_response;
		}

		$status   = wp_remote_retrieve_response_code( $resolve_response );
		$location = wp_remote_retrieve_header( $resolve_response, 'location' );

		// 302/301 → Location header contains the pre-signed URL.
		if ( in_array( $status, array( 301, 302 ), true ) && '' !== $location ) {
			// ── Phase 2: Download from the pre-signed URL ───────────
			// No auth headers needed — the token is embedded in the URL.
			$tmpfile = download_url( $location, 300 );

			if ( is_wp_error( $tmpfile ) ) {
				$this->releaseUpdateLock();
				Logger::log( $this->config, 'ERROR', 'Updater', 'handlePreDownload: Download from pre-signed URL failed.', array( 'action' => 'Download', 'error' => $tmpfile->get_error_message() ) );
				return $tmpfile;
			}

			// Success — lock continues through extraction. unzip_file() will
			// validate the archive and surface WP_Error on corruption.
			return $tmpfile;
		}

		// 200 → GitHub returned the file body directly (rare, but possible
		// with some transport configurations). Save it to a temp file.
		if ( 200 === $status ) {
			$body = wp_remote_retrieve_body( $resolve_response );

			if ( '' === $body ) {
				$this->releaseUpdateLock();
				Logger::log( $this->config, 'ERROR', 'Updater', 'handlePreDownload: GitHub returned 200 but empty body.', array( 'action' => 'Download' ) );
				return new \WP_Error(
					'github_download_empty',
					'GitHub returned 200 but the response body is empty.'
				);
			}

			$tmpfilename = wp_tempnam( 'github_asset_' );

			if ( ! is_string( $tmpfilename ) || '' === $tmpfilename ) {
				$this->releaseUpdateLock();
				Logger::log( $this->config, 'ERROR', 'Updater', 'handlePreDownload: wp_tempnam() failed to create temp file for direct-200 body.', array( 'action' => 'Download' ) );
				return new \WP_Error(
					'github_tempfile_failed',
					'Could not create a temporary file for the downloaded GitHub asset.'
				);
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$bytes_written = file_put_contents( $tmpfilename, $body );

			if ( false === $bytes_written ) {
				$this->releaseUpdateLock();
				wp_delete_file( $tmpfilename );
				Logger::log( $this->config, 'ERROR', 'Updater', 'handlePreDownload: file_put_contents() failed writing direct-200 body.', array( 'action' => 'Download', 'path' => $tmpfilename ) );
				return new \WP_Error(
					'github_tempfile_write_failed',
					'Could not write the downloaded GitHub asset to a temporary file.'
				);
			}

			// Success — lock continues through extraction. unzip_file() will
			// validate the archive and surface WP_Error on corruption.
			return $tmpfilename;
		}

		// Any other status — error out.
		$this->releaseUpdateLock();
		Logger::log( $this->config, 'ERROR', 'Updater', sprintf( 'handlePreDownload: GitHub returned HTTP %d.', $status ), array( 'action' => 'Download' ) );
		return new \WP_Error(
			'github_download_failed',
			sprintf( 'GitHub asset download failed with HTTP %d.', $status )
		);
	}

	/**
	 * Fix the extracted directory name after a plugin update.
	 *
	 * GitHub release ZIPs often contain a directory name that doesn't
	 * match the installed plugin directory (e.g. "my-plugin-development"
	 * or "my-plugin-1.2.3" instead of "my-plugin"). WordPress uses the
	 * ZIP's internal directory name as the destination, which creates a
	 * duplicate plugin directory and breaks the installation.
	 *
	 * This filter renames the extracted directory to match the expected
	 * plugin directory name derived from plugin_basename().
	 *
	 * @param string       $source        Path to the extracted source directory.
	 * @param string       $remote_source Path to the remote source (parent temp dir).
	 * @param \WP_Upgrader $upgrader      WP_Upgrader instance.
	 * @param array        $hook_extra    Extra arguments passed to hooked filters.
	 * @return string|\WP_Error Corrected source path, or WP_Error on failure.
	 */
	public function fixSourceDirectory( $source, $remote_source, $upgrader, $hook_extra ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// Only act on plugin updates for OUR plugin.
		if ( ! isset( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->config->getPluginBasename() ) {
			return $source;
		}

		// Expected directory name: e.g. "my-plugin" from "my-plugin/my-plugin.php".
		$expected_dir = dirname( $this->config->getPluginBasename() );

		// If plugin_basename has no directory part (single-file plugin), skip.
		if ( '.' === $expected_dir || '' === $expected_dir ) {
			return $source;
		}

		$source_dir = basename( untrailingslashit( $source ) );

		// Already matches — nothing to do.
		if ( $source_dir === $expected_dir ) {
			return $source;
		}

		// Determine the correct parent for the rename.
		//
		// Case 1 — ZIP contains a top-level folder (e.g. "my-plugin-1.2.3/"):
		// $source       = /tmp/upgrade/<working_dir>/my-plugin-1.2.3/
		// $remote_source = /tmp/upgrade/<working_dir>
		// → rename inside the working directory (sibling rename).
		//
		// Case 2 — ZIP has NO top-level folder (flat archive):
		// $source       = /tmp/upgrade/<working_dir>/   (same as remote_source)
		// $remote_source = /tmp/upgrade/<working_dir>
		// → rename the working directory itself; the corrected path must
		// be placed alongside it, NOT inside it.
		$source_normalized = untrailingslashit( $source );
		$remote_normalized = untrailingslashit( $remote_source );

		if ( $source_normalized === $remote_normalized ) {
			// Flat ZIP: place corrected directory next to the working dir.
			$parent = dirname( $remote_normalized );
		} else {
			// ZIP with top-level folder: rename inside the working dir.
			$parent = $remote_normalized;
		}

		$corrected_source = trailingslashit( $parent ) . $expected_dir . '/';

		// If the corrected directory already exists (from a previous
		// interrupted attempt), remove it first to allow the rename.
		if ( is_dir( untrailingslashit( $corrected_source ) ) ) {
			global $wp_filesystem;
			if ( ! $wp_filesystem ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				\WP_Filesystem();
			}
			if ( $wp_filesystem ) {
				$wp_filesystem->delete( $corrected_source, true );
			}
		}

		// Use PHP's rename() directly — $wp_filesystem->move() can fail
		// silently on some hosting configurations.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @rename( $source_normalized, untrailingslashit( $corrected_source ) ) ) {
			Logger::log(
				$this->config,
				'ERROR',
				'Updater',
				sprintf( 'fixSourceDirectory: Failed to rename "%s" to "%s".', $source_dir, $expected_dir ),
				array( 'action' => 'Update' )
			);
			return new \WP_Error(
				'rename_failed',
				sprintf(
					'Could not rename the update directory from "%s" to "%s".',
					$source_dir,
					$expected_dir
				)
			);
		}

		return $corrected_source;
	}

	/**
	 * Check if asset is a ZIP file
	 *
	 * @param array $asset Asset data
	 * @return bool
	 */
	private function isZipFile( $asset ) {
		return 'application/zip' === $asset['content_type'] ||
				'zip' === pathinfo( $asset['name'], PATHINFO_EXTENSION );
	}

	/**
	 * Extract version number from GitHub tag
	 *
	 * Handles various version formats:
	 * - v1.2.3, version-1.2.3, release_1.2.3
	 * - 1.2.3-beta.1, 1.2.3+build.123
	 * - 1.2 (two-part versions)
	 * - 1.2.3.4 (four-part versions)
	 *
	 * @param string $tag Git tag name
	 * @return string Version number (empty string if invalid)
	 */
	private function extractVersionFromTag( $tag ) {
		// Remove common prefixes like 'v', 'version', 'release'
		$version = preg_replace( '/^(v|version|release)[-_]?/i', '', $tag );

		// Validate semantic version format (supports 2-4 part versions)
		// Pattern: X.Y or X.Y.Z or X.Y.Z.W with optional pre-release/build metadata
		if ( preg_match( '/^(\d+\.\d+(?:\.\d+)?(?:\.\d+)?)(?:[-+].*)?$/', $version, $matches ) ) {
			// Return the base version without pre-release/build metadata
			return $matches[1];
		}

		return '';
	}

	/**
	 * Check if version is a pre-release
	 *
	 * @param string $tag Git tag name
	 * @return bool True if pre-release
	 */
	private function isPreRelease( $tag ) {
		// Remove common prefixes
		$version = preg_replace( '/^(v|version|release)[-_]?/i', '', $tag );

		// Check for pre-release identifiers
		return (bool) preg_match( '/[-](alpha|beta|rc|pre|dev|snapshot)/i', $version );
	}

	/**
	 * Compare versions to determine if update is available
	 *
	 * @param string $current Current version
	 * @param string $latest Latest version
	 * @return bool True if update is available
	 */
	private function isUpdateAvailable( $current, $latest ) {
		return version_compare( $latest, $current, '>' );
	}

	/**
	 * Clear update cache and transients
	 *
	 * @return void
	 */
	private function clearUpdateCache() {
		// Clear stored update data
		$this->config->updateOption( 'latest_version', '' );
		$this->config->updateOption( 'update_available', false );
		$this->config->updateOption( 'release_snapshot', array() );

		// Clear WordPress plugin update transient
		delete_site_transient( 'update_plugins' );
	}

	/**
	 * Clear cache and release the lock after WordPress updates this plugin.
	 * Does nothing if the update failed. Relies on WordPress for reactivation
	 *
	 * @param \WP_Upgrader $upgrader WordPress upgrader instance
	 * @param array        $options Update options
	 * @return void
	 */
	public function clearCacheAfterUpdate( $upgrader, $options ) {
		// Only proceed if this is a plugin update
		if ( 'update' !== $options['action'] || 'plugin' !== $options['type'] ) {
			return;
		}

		/*
		 * Check if our plugin was updated. WordPress passes:
		 *   - `plugins` (array) for bulk updates triggered from Updates screen;
		 *   - `plugin`  (string) for the single-plugin "Update now" link on
		 *     plugins.php and the upgrader-API call path.
		 * Accept either shape so the lock release fires on both flows.
		 */
		$plugin_basename = $this->config->getPluginBasename();
		$plugins_updated = $options['plugins'] ?? array();

		if ( isset( $options['plugin'] ) && is_string( $options['plugin'] ) ) {
			$plugins_updated[] = $options['plugin'];
		}

		if ( in_array( $plugin_basename, $plugins_updated, true ) ) {
			// Bulk updates, including the AJAX "Update now" button, fire this
			// hook after failures too. Keep the saved release so the update is
			// still offered; shutdown releases the lock after core's rollback.
			if ( ! $this->hasInstalledVersionChanged() ) {
				return;
			}

			$this->releaseUpdateLock();

			// Clear the update cache after successful update
			$this->clearUpdateCache();

			// Clear GitHub API cache after successful update
			$this->github_api->clearCache();

			// WordPress handles reactivation automatically.
		}
	}

	/**
	 * Check whether the plugin on disk is a different version from the one this request loaded.
	 *
	 * A failed update can leave the plugin missing until core restores it on
	 * shutdown, so an unreadable file counts as unchanged.
	 *
	 * @return bool
	 */
	private function hasInstalledVersionChanged(): bool {
		$plugin_file = WP_PLUGIN_DIR . '/' . $this->config->getPluginBasename();

		if ( ! is_readable( $plugin_file ) ) {
			return false;
		}

		$installed_version = get_plugin_data( $plugin_file, false, false )['Version'];

		return '' !== $installed_version && $installed_version !== $this->current_version;
	}

	/**
	 * Get the name of this plugin's update lock.
	 *
	 * @return string
	 */
	private function getUpdateLockName(): string {
		return 'wp_gh_' . $this->config->getPluginSlug() . '_update';
	}

	/**
	 * Release the update lock if this request holds it.
	 *
	 * @return void
	 */
	private function releaseUpdateLock(): void {
		if ( $this->holds_update_lock ) {
			$this->holds_update_lock = false;
			\WP_Upgrader::release_lock( $this->getUpdateLockName() );
		}
	}
}
