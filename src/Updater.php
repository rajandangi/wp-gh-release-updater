<?php
/**
 * Updater class for WP GitHub Release Updater
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater;

use Exception;
use WP_Upgrader;
use WP_Error;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updater class
 */
class Updater {

	/**
	 * Plugin version this request loaded. Read now, because an update replaces the file.
	 *
	 * @var string
	 */
	private $current_version;

	/**
	 * Whether this request holds the update lock.
	 */
	private bool $holds_update_lock = false;

	/**
	 * Constructor
	 *
	 * @param Config    $config Configuration instance
	 * @param GitHubAPI $github_api GitHub API instance
	 */
	public function __construct( private $config, private $github_api ) {
		$this->current_version = $config->getPluginVersion();

		add_filter( 'site_transient_update_plugins', [ $this, 'injectUpdateInfo' ], 10, 1 );
		add_filter( 'upgrader_pre_download', [ $this, 'handlePreDownload' ], 10, 3 );
		add_filter( 'upgrader_source_selection', [ $this, 'fixSourceDirectory' ], 10, 4 );
		add_action( 'upgrader_process_complete', [ $this, 'clearCacheAfterUpdate' ], 5, 2 );
	}

	/**
	 * Check for updates
	 *
	 * @return array Update check result
	 */
	public function checkForUpdates(): array {
		return $this->checkForUpdatesWithApi( $this->github_api );
	}

	/**
	 * Core update check logic.
	 *
	 * @param GitHubAPI $github_api GitHub API instance.
	 * @param bool      $persist_options Whether to persist update state (latest_version, update_available, release_snapshot).
	 * @return array Update check result.
	 */
	private function checkForUpdatesWithApi( GitHubAPI $github_api, bool $persist_options = true ): array {
		$result = [
			'success'          => false,
			'current_version'  => $this->current_version,
			'latest_version'   => '',
			'update_available' => false,
			'message'          => '',
			'release_data'     => null,
		];

		try {
			$release_data = $github_api->getLatestRelease();

			if ( is_wp_error( $release_data ) ) {
				$result['message'] = $release_data->get_error_message();
				$this->logError( $result['message'], 'Check' );
				return $result;
			}

			$tag = $release_data['tag_name'];

			if ( $this->isPreRelease( $tag ) && ! $this->config->getOption( 'include_prereleases', false ) ) {
				$result['message'] = sprintf( 'Latest release (%s) is a pre-release. Enable "Include Pre-releases" to use it.', $tag );
				return $result;
			}

			$latest_version = $this->extractVersionFromTag( $tag );

			if ( '' === $latest_version ) {
				$result['message'] = 'Could not extract version from release tag: ' . $tag;
				$this->logError( $result['message'], 'Check' );
				return $result;
			}

			$result['success']          = true;
			$result['latest_version']   = $latest_version;
			$result['release_data']     = $release_data;
			$result['update_available'] = version_compare( $latest_version, $this->current_version, '>' );
			$result['message']          = $result['update_available']
				? sprintf( 'Update available: %s → %s', $this->current_version, $latest_version )
				: 'You have the latest version installed.';

			if ( $persist_options ) {
				$this->config->updateOption( 'latest_version', $latest_version );
				$this->config->updateOption( 'update_available', $result['update_available'] );
				$this->config->updateOption( 'last_checked', time() );
				// The download uses this snapshot, not a new request, so a release
				// or token change between check and update cannot alter it.
				$this->config->updateOption(
					'release_snapshot',
					[
						'version'      => $latest_version,
						'tag_name'     => $tag,
						'published_at' => $release_data['published_at'] ?? '',
						'assets'       => $release_data['assets'] ?? [],
						'html_url'     => $release_data['html_url'] ?? '',
						'is_public'    => ! $github_api->hasAccessToken(),
					]
				);
			}
		} catch ( Exception $e ) {
			$result['message'] = 'Error checking for updates: ' . $e->getMessage();
			$this->logError( $result['message'], 'Check' );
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
	public function checkForUpdatesFresh(): array {
		$this->github_api->clearCache();
		delete_site_transient( 'update_plugins' );

		return $this->checkForUpdatesWithApi( $this->github_api );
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
		$result = [
			'success'          => false,
			'current_version'  => $this->current_version,
			'latest_version'   => '',
			'update_available' => false,
			'download_url'     => '',
			'message'          => '',
		];

		$repo_url = trim( $repository_url ?? (string) $this->config->getOption( 'repository_url', '' ) );
		$token    = trim( $access_token ?? $this->config->getAccessToken() );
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

		$api->clearCache();
		delete_site_transient( 'update_plugins' );
		$check  = $this->checkForUpdatesWithApi( $api, $persist_options );
		$result = array_merge( $result, array_intersect_key( $check, $result ) );

		if ( ! $check['success'] ) {
			return $result;
		}

		if ( ! $check['update_available'] ) {
			$result['message'] = 'No update available. You have the latest version installed.';
			return $result;
		}

		$result['download_url'] = $this->findDownloadAsset( $check['release_data'], $token );
		$result['success']      = '' !== $result['download_url'];
		$result['message']      = $result['success']
			? $check['message'] . '. Download URL resolved successfully.'
			: 'Update available but no downloadable asset found. Check release assets on GitHub.';

		return $result;
	}

	/**
	 * Inject update information into WordPress update transient
	 *
	 * Only offers what a manual check stored, but does so every time WordPress
	 * reads the transient.
	 *
	 * @param object|false $transient Update plugins transient
	 * @return object|false Modified transient
	 */
	public function injectUpdateInfo( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$transient->response  ??= [];
		$transient->no_update ??= [];

		$plugin_basename  = $this->config->getPluginBasename();
		$latest_version   = $this->config->getOption( 'latest_version', '' );
		$release_snapshot = $this->config->getOption( 'release_snapshot', [] );

		if ( empty( $latest_version ) || empty( $release_snapshot ) ) {
			return $transient;
		}

		$plugin_info = [
			'slug'         => $this->config->getPluginSlug(),
			'plugin'       => $plugin_basename,
			'new_version'  => $this->current_version,
			'package'      => '',
			'url'          => $this->config->getOption( 'repository_url', 'https://github.com' ),
			'tested'       => get_bloginfo( 'version' ),
			'requires'     => '6.9',
			'requires_php' => '8.3',
		];

		if ( ! $this->config->getOption( 'update_available', false ) || ! version_compare( $latest_version, $this->current_version, '>' ) ) {
			// Listing the plugin here prevents a "compatibility unknown" warning.
			$transient->no_update[ $plugin_basename ] = (object) $plugin_info;
			unset( $transient->response[ $plugin_basename ] );
			return $transient;
		}

		$package_url = $this->getAssetPackageUrl( $release_snapshot );

		if ( '' !== $package_url ) {
			$plugin_info['new_version'] = $latest_version;
			$plugin_info['package']     = $package_url;
			$plugin_info['icons']       = [];
			$plugin_info['banners']     = [];

			$transient->response[ $plugin_basename ] = (object) $plugin_info;
			unset( $transient->no_update[ $plugin_basename ] );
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
		$name  = strtolower( rtrim( $this->config->getAssetPrefix(), '-' ) );
		$names = [ $name . '.zip', str_replace( '-', '_', $name ) . '.zip' ];

		foreach ( $release_data['assets'] ?? [] as $asset ) {
			if ( $this->isZipFile( $asset ) && in_array( strtolower( $asset['name'] ), $names, true ) ) {
				return $asset;
			}
		}

		return null;
	}

	/**
	 * Locate the release asset and resolve its direct download URL.
	 *
	 * Makes an HTTP call for private repos, so do NOT use it in filters that
	 * run on every admin page load (use getAssetPackageUrl() instead).
	 *
	 * @param array  $release_data GitHub release data (full or snapshot).
	 * @param string $token        Access token for private repos.
	 * @return string Resolved download URL, or empty string on failure.
	 */
	private function findDownloadAsset( array $release_data, string $token = '' ): string {
		if ( empty( $release_data['assets'] ) ) {
			$this->logError( 'No assets found in release. Please upload a proper build ZIP file.', 'Download' );
			return '';
		}

		$asset = $this->findMatchingAsset( $release_data );

		if ( null === $asset ) {
			$this->logError(
				sprintf(
					'No matching asset found. Expected: %s.zip. Available: %s',
					rtrim( $this->config->getAssetPrefix(), '-' ),
					implode( ', ', array_column( $release_data['assets'], 'name' ) )
				),
				'Download'
			);
			return '';
		}

		$api_url      = $asset['url'] ?? '';
		$download_url = $asset['browser_download_url'] ?? '';

		// Only an authenticated or API-only asset needs its redirect resolved.
		if ( '' !== $api_url && ( '' !== $token || empty( $download_url ) ) ) {
			$response = $this->requestAsset( $api_url, $token );

			if ( is_wp_error( $response ) ) {
				$this->logError( 'Failed to resolve asset redirect.', 'Download', [ 'error' => $response->get_error_message() ] );
				return '';
			}

			$status   = wp_remote_retrieve_response_code( $response );
			$redirect = $this->getRedirectUrl( $response );

			if ( '' !== $redirect ) {
				$download_url = $redirect;
			} elseif ( 200 !== $status || empty( $download_url ) ) {
				Logger::log( $this->config, 'WARN', 'Updater', sprintf( 'Unexpected status %d while resolving asset URL.', $status ), [ 'action' => 'Download', 'url' => $api_url ] );
				return '';
			}
		}

		if ( '' === $download_url ) {
			$this->logError( 'Could not resolve download URL for asset.', 'Download', [ 'asset' => $asset['name'] ] );
			return '';
		}

		return apply_filters( $this->config->getPluginSlug() . '_download_url', $download_url, $asset, $release_data );
	}

	/**
	 * Request a GitHub API asset URL without following the redirect.
	 *
	 * Following it would forward the Authorization header to the CDN on older
	 * cURL (< 7.58), which then answers 401.
	 *
	 * @param string $url   GitHub API asset URL.
	 * @param string $token Access token.
	 * @return array|\WP_Error HTTP response or error.
	 */
	private function requestAsset( string $url, string $token ) {
		return wp_remote_get(
			$url,
			[
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => [
					'Authorization' => 'token ' . $token,
					'Accept'        => 'application/octet-stream',
				],
			]
		);
	}

	/**
	 * Get the pre-signed URL an asset request redirects to.
	 *
	 * @param array $response HTTP response.
	 * @return string Redirect URL, or empty string if the response is not a redirect.
	 */
	private function getRedirectUrl( array $response ): string {
		return in_array( wp_remote_retrieve_response_code( $response ), [ 301, 302 ], true )
			? (string) wp_remote_retrieve_header( $response, 'location' )
			: '';
	}

	/**
	 * Get the package URL for the matching asset without any HTTP call.
	 *
	 * Auth mode comes from the snapshot, not the current token. If the token was
	 * cleared since the check, handlePreDownload() can then report that instead
	 * of WordPress trying a private download.
	 *
	 * @param array $release_data GitHub release data (full or snapshot).
	 * @return string Package URL or empty string.
	 */
	private function getAssetPackageUrl( array $release_data ): string {
		$asset = $this->findMatchingAsset( $release_data );

		// Snapshots from before 1.8.0 have no `is_public`.
		$is_public = $release_data['is_public'] ?? ( '' === trim( $this->config->getAccessToken() ) );

		if ( $is_public && ! empty( $asset['browser_download_url'] ) ) {
			return $asset['browser_download_url'];
		}

		return $asset['url'] ?? '';
	}

	/**
	 * Lock the update and, for private repos, download the package.
	 *
	 * This filter fires in WP_Upgrader::download_package() BEFORE WordPress
	 * attempts to download the file. A private asset's API URL is first resolved
	 * to its pre-signed URL, which is then downloaded without auth headers.
	 *
	 * @param bool|\WP_Error $reply   Whether to bail without returning the package (default false).
	 * @param string         $package The package file name or URL.
	 * @param \WP_Upgrader   $upgrader The WP_Upgrader instance.
	 * @return bool|string|\WP_Error Unmodified $reply, or local file path on success, or WP_Error.
	 */
	public function handlePreDownload( $reply, $package, $upgrader ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// Any other value means an earlier filter already handled the download.
		if ( false !== $reply || ! is_string( $package ) || '' === $package ) {
			return $reply;
		}

		$release_snapshot = $this->config->getOption( 'release_snapshot', [] );
		$assets           = $release_snapshot['assets'] ?? [];
		$is_private       = in_array( $package, array_column( $assets, 'url' ), true );

		if ( ! $is_private && ! in_array( $package, array_column( $assets, 'browser_download_url' ), true ) ) {
			// Not our plugin's asset — let WordPress handle it.
			return $reply;
		}

		// Stop two simultaneous updates from racing on file replacement. The
		// lock is held through extraction: released in clearCacheAfterUpdate
		// on success, or on shutdown if the update fails later. WP core's
		// 5-minute TTL covers a request that dies without shutting down.
		if ( ! WP_Upgrader::create_lock( $this->getUpdateLockName(), 5 * MINUTE_IN_SECONDS ) ) {
			Logger::log( $this->config, 'WARN', 'Updater', sprintf( 'Update skipped: another update is in progress for %s.', $this->config->getPluginSlug() ), [ 'action' => 'Lock' ] );
			return new WP_Error(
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

		if ( ! $is_private ) {
			// WordPress can download a public asset itself.
			return $reply;
		}

		$file = $this->downloadPrivateAsset( $package );

		if ( is_wp_error( $file ) ) {
			$this->releaseUpdateLock();
		}

		return $file;
	}

	/**
	 * Download a private release asset to a temporary file.
	 *
	 * @param string $package GitHub API asset URL.
	 * @return string|\WP_Error Local file path or error.
	 */
	private function downloadPrivateAsset( string $package ) {
		$token = trim( $this->config->getAccessToken() );

		if ( '' === $token ) {
			$this->logError( 'handlePreDownload: private asset URL without access token.', 'Download' );
			return new WP_Error(
				'github_no_access_token',
				__( 'GitHub access token is required to download this private repository asset.', 'wp-github-release-updater' )
			);
		}

		// Other plugins (e.g. PUC in admin-menu-editor-pro) override the
		// Authorization header for all api.github.com requests with their own
		// token. This late filter restores ours.
		$guard_cb = function ( $parsed_args, $url ) use ( $package, $token ) {
			if ( $url === $package ) {
				$parsed_args['headers']['Authorization'] = 'token ' . $token;
				$parsed_args['headers']['Accept']        = 'application/octet-stream';
			}
			return $parsed_args;
		};
		add_filter( 'http_request_args', $guard_cb, PHP_INT_MAX, 2 );
		$response = $this->requestAsset( $package, $token );
		remove_filter( 'http_request_args', $guard_cb, PHP_INT_MAX );

		if ( is_wp_error( $response ) ) {
			$this->logError( 'handlePreDownload: Failed to resolve asset redirect.', 'Download', [ 'error' => $response->get_error_message() ] );
			return $response;
		}

		$redirect = $this->getRedirectUrl( $response );

		if ( '' !== $redirect ) {
			$file = download_url( $redirect, 300 );

			if ( is_wp_error( $file ) ) {
				$this->logError( 'handlePreDownload: Download from pre-signed URL failed.', 'Download', [ 'error' => $file->get_error_message() ] );
			}

			return $file;
		}

		$status = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $status ) {
			$this->logError( sprintf( 'handlePreDownload: GitHub returned HTTP %d.', $status ), 'Download' );
			return new WP_Error( 'github_download_failed', sprintf( 'GitHub asset download failed with HTTP %d.', $status ) );
		}

		// GitHub may also return the file body directly.
		$body = wp_remote_retrieve_body( $response );

		if ( '' === $body ) {
			$this->logError( 'handlePreDownload: GitHub returned 200 but empty body.', 'Download' );
			return new WP_Error( 'github_download_empty', 'GitHub returned 200 but the response body is empty.' );
		}

		$file = wp_tempnam( 'github_asset_' );

		if ( ! is_string( $file ) || '' === $file ) {
			$this->logError( 'handlePreDownload: wp_tempnam() failed to create temp file for direct-200 body.', 'Download' );
			return new WP_Error( 'github_tempfile_failed', 'Could not create a temporary file for the downloaded GitHub asset.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $file, $body ) ) {
			wp_delete_file( $file );
			$this->logError( 'handlePreDownload: file_put_contents() failed writing direct-200 body.', 'Download', [ 'path' => $file ] );
			return new WP_Error( 'github_tempfile_write_failed', 'Could not write the downloaded GitHub asset to a temporary file.' );
		}

		return $file;
	}

	/**
	 * Rename the extracted directory to match the installed plugin directory.
	 *
	 * GitHub release ZIPs often contain a directory like "my-plugin-1.2.3".
	 * WordPress uses that name as the destination, which would create a
	 * duplicate plugin directory and break the installation.
	 *
	 * @param string       $source        Path to the extracted source directory.
	 * @param string       $remote_source Path to the remote source (parent temp dir).
	 * @param \WP_Upgrader $upgrader      WP_Upgrader instance.
	 * @param array        $hook_extra    Extra arguments passed to hooked filters.
	 * @return string|\WP_Error Corrected source path, or WP_Error on failure.
	 */
	public function fixSourceDirectory( $source, $remote_source, $upgrader, $hook_extra ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$plugin_basename = $this->config->getPluginBasename();
		$expected_dir    = dirname( $plugin_basename );
		$source_path     = untrailingslashit( $source );
		$source_dir      = basename( $source_path );

		// Skip other plugins, single-file plugins, and directories that already match.
		if ( ( $hook_extra['plugin'] ?? null ) !== $plugin_basename || '.' === $expected_dir || $source_dir === $expected_dir ) {
			return $source;
		}

		// A flat ZIP has no top-level folder, so its source is the working
		// directory itself and must be renamed next to it, not inside it.
		$working_dir    = untrailingslashit( $remote_source );
		$parent         = $source_path === $working_dir ? dirname( $working_dir ) : $working_dir;
		$corrected_path = trailingslashit( $parent ) . $expected_dir;

		// Remove leftovers of an interrupted attempt, which would block the rename.
		if ( is_dir( $corrected_path ) ) {
			global $wp_filesystem;
			if ( ! $wp_filesystem ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				\WP_Filesystem();
			}
			if ( $wp_filesystem ) {
				$wp_filesystem->delete( $corrected_path . '/', true );
			}
		}

		// Use PHP's rename() directly — $wp_filesystem->move() can fail
		// silently on some hosting configurations.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @rename( $source_path, $corrected_path ) ) {
			$this->logError( sprintf( 'fixSourceDirectory: Failed to rename "%s" to "%s".', $source_dir, $expected_dir ), 'Update' );
			return new WP_Error( 'rename_failed', sprintf( 'Could not rename the update directory from "%s" to "%s".', $source_dir, $expected_dir ) );
		}

		return $corrected_path . '/';
	}

	/**
	 * Check if asset is a ZIP file
	 *
	 * @param array $asset Asset data
	 */
	private function isZipFile( $asset ): bool {
		return 'application/zip' === $asset['content_type'] ||
				'zip' === pathinfo( $asset['name'], PATHINFO_EXTENSION );
	}

	/**
	 * Extract the version number from a GitHub tag
	 *
	 * Accepts 2 to 4 numeric parts with an optional v, version, or release
	 * prefix, and drops pre-release and build metadata.
	 *
	 * @param string $tag Git tag name
	 * @return string Version number (empty string if invalid)
	 */
	private function extractVersionFromTag( $tag ): string {
		return preg_match( '/^(\d+(?:\.\d+){1,3})(?:[-+].*)?$/', $this->stripTagPrefix( $tag ), $matches ) ? $matches[1] : '';
	}

	/**
	 * Check if version is a pre-release
	 *
	 * @param string $tag Git tag name
	 * @return bool True if pre-release
	 */
	private function isPreRelease( $tag ): bool {
		return (bool) preg_match( '/-(alpha|beta|rc|pre|dev|snapshot)/i', $this->stripTagPrefix( $tag ) );
	}

	/**
	 * Remove a v, version, or release prefix from a tag
	 *
	 * @param string $tag Git tag name
	 */
	private function stripTagPrefix( $tag ): string {
		return (string) preg_replace( '/^(v|version|release)[-_]?/i', '', $tag );
	}

	/**
	 * Log an updater error.
	 *
	 * @param string $message Main message.
	 * @param string $action  Step that failed.
	 * @param array  $context Extra key/value context.
	 */
	private function logError( string $message, string $action, array $context = [] ): void {
		Logger::log( $this->config, 'ERROR', 'Updater', $message, [ 'action' => $action ] + $context );
	}

	/**
	 * Clear cache and release the lock after WordPress updates this plugin.
	 * Does nothing if the update failed. Relies on WordPress for reactivation
	 *
	 * @param \WP_Upgrader $upgrader WordPress upgrader instance
	 * @param array        $options Update options
	 */
	public function clearCacheAfterUpdate( $upgrader, $options ): void {
		if ( 'update' !== $options['action'] || 'plugin' !== $options['type'] ) {
			return;
		}

		// Bulk updates pass `plugins`; the single-plugin upgrade passes `plugin`.
		$plugins_updated = array_merge( $options['plugins'] ?? [], [ $options['plugin'] ?? null ] );

		// Bulk updates, including the AJAX "Update now" button, fire this
		// hook after failures too. Keep the saved release so the update is
		// still offered; shutdown releases the lock after core's rollback.
		if ( ! in_array( $this->config->getPluginBasename(), $plugins_updated, true ) || ! $this->hasInstalledVersionChanged() ) {
			return;
		}

		$this->releaseUpdateLock();

		$this->config->updateOption( 'latest_version', '' );
		$this->config->updateOption( 'update_available', false );
		$this->config->updateOption( 'release_snapshot', [] );
		delete_site_transient( 'update_plugins' );
		$this->github_api->clearCache();
	}

	/**
	 * Check whether the plugin on disk is a different version from the one this request loaded.
	 *
	 * A failed update can leave the plugin missing until core restores it on
	 * shutdown, so an unreadable file counts as unchanged.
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
	 */
	private function getUpdateLockName(): string {
		return 'wp_gh_' . $this->config->getPluginSlug() . '_update';
	}

	/**
	 * Release the update lock if this request holds it.
	 */
	private function releaseUpdateLock(): void {
		if ( $this->holds_update_lock ) {
			$this->holds_update_lock = false;
			WP_Upgrader::release_lock( $this->getUpdateLockName() );
		}
	}
}
