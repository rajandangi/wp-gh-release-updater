<?php
/**
 * WP-CLI integration for WP GitHub Release Updater.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP-CLI command handler.
 */
class CLI {

	/**
  * Whether commands were registered.
  */
 private bool $registered = false;

	/**
	 * Constructor.
	 *
	 * @param Config  $config Config instance.
	 * @param Updater $updater Updater instance.
	 */
	public function __construct( private readonly Config $config, private readonly Updater $updater ) {
	}

	/**
	 * Register WP-CLI commands.
	 */
	public function register(): bool {
		if ( $this->registered ) {
			return true;
		}

		$base_command = $this->config->getCliCommand();
		if ( ! $this->isCliContext() || '' === $base_command ) {
			return false;
		}

		$description      = sprintf( 'GitHub updater commands for %s.', $this->config->getPluginName() );
		$this->registered = true === $this->wpCli( 'add_command', $base_command, $this, ['shortdesc' => $description] );

		if ( ! $this->registered ) {
			$this->say( 'warning', sprintf( 'Command "%s" could not be registered (possibly already registered).', $base_command ) );
		}

		return $this->registered;
	}

	/**
  * Test repository access and validate the full update pipeline.
  *
  * Performs the same validation used by the "Test Repository Access"
  * button in the updater settings page, then runs the complete update
  * pipeline (check for updates, locate release asset, resolve download
  * URL) to surface problems before an actual upgrade.
  *
  * ## OPTIONS
  *
  * [--repository-url=<repository-url>]
  * : Repository in owner/repo or https://github.com/owner/repo format.
  *
  * [--access-token=<access-token>]
  * : GitHub token override. Uses saved token when omitted.
  *
  * ## EXAMPLES
  *
  *     wp my-plugin test-repo
  *     wp my-plugin test-repo --repository-url=owner/repo
  *
  * @subcommand test-repo
  *
  * @param array $args Positional args.
  * @param array $assoc_args Assoc args.
  */
	public function test_repo( array $args, array $assoc_args ): void {
		unset( $args );
		$this->rejectDryRun( $assoc_args );

		$repository_url = trim( $this->getOverride( $assoc_args, 'repository-url' ) ?? (string) $this->config->getOption( 'repository_url', '' ) );
		$access_token   = trim( $this->getOverride( $assoc_args, 'access-token' ) ?? $this->config->getAccessToken() );

		if ( '' === $repository_url ) {
			$this->say( 'error', 'Repository URL is empty. Save settings first or pass --repository-url.' );
		}

		$test_api = new GitHubAPI( $this->config );

		if ( ! $test_api->setRepositoryFromUrl( $repository_url, $access_token ) ) {
			$this->say( 'error', 'Invalid repository URL format. Use owner/repo or https://github.com/owner/repo' );
		}

		$test_result = $test_api->testRepositoryAccess();

		if ( is_wp_error( $test_result ) ) {
			$this->say( 'error', $test_result->get_error_message() );
		}

		$this->say( 'success', 'Repository access successful!' );
		$this->say( 'log', 'Running full update pipeline validation...' );

		// Do not save any update state: the overrides may point at another repository.
		$readiness = $this->updater->validateUpdateReadiness( $repository_url, $access_token, false );

		$this->logVersions( $readiness );

		if ( ! $readiness['success'] ) {
			$this->say( 'error', $readiness['message'] );
		}

		if ( ! empty( $readiness['download_url'] ) ) {
			$this->say( 'log', 'Download URL: ' . $readiness['download_url'] );
		}

		$this->say( 'success', $readiness['message'] );
	}

	/**
	 * Check for updates from GitHub releases.
	 *
	 * ## EXAMPLES
	 *
	 *     wp my-plugin check-updates
	 *
	 * @subcommand check-updates
	 *
	 * @param array $args Positional args.
	 * @param array $assoc_args Assoc args.
	 */
	public function check_updates( array $args, array $assoc_args ): void {
		unset( $args );
		$this->rejectDryRun( $assoc_args );

		$result = $this->updater->checkForUpdatesFresh();

		if ( ! $result['success'] ) {
			$this->say( 'error', $result['message'] );
		}

		$this->logVersions( $result );
		$this->say( 'success', $result['update_available'] ? $result['message'] : 'No update available. You have the latest version installed.' );
	}

	/**
  * Update this plugin from GitHub release package.
  *
  * ## OPTIONS
  *
  * [--dry]
  * : Validate the full update pipeline (check for updates, locate
  * release asset, resolve download URL) but skip the actual upgrade.
  *
  * ## EXAMPLES
  *
  *     wp my-plugin update
  *     wp my-plugin update --dry
  *
  * @param array $args Positional args.
  * @param array $assoc_args Assoc args.
  */
	public function update( array $args, array $assoc_args ): void {
		unset( $args );

		$dry_run   = array_key_exists( 'dry', $assoc_args );
		$readiness = $this->updater->validateUpdateReadiness();

		if ( ! $readiness['success'] ) {
			$this->say( 'error', $readiness['message'] );
		}

		if ( ! $readiness['update_available'] ) {
			$this->say( 'success', $dry_run ? 'Dry run: no update available. Plugin is already up to date.' : 'No update available. You have the latest version installed.' );
			return;
		}

		if ( $dry_run ) {
			$this->logVersions( $readiness );
			$this->say( 'log', 'Download URL: ' . $readiness['download_url'] );
			$this->say( 'success', 'Dry run completed. Update pipeline validated successfully.' );
			return;
		}

		// Run the WordPress plugin updater in a separate WP-CLI process.
		// Updating the plugin that owns the current command inside the same
		// PHP process can leave the parent command holding stale loaded code
		// and updater state after the files have been replaced.
		$command_result = $this->wpCli(
			'runcommand',
			'plugin update ' . escapeshellarg( $this->config->getPluginBasename() ),
			[
				'return'     => 'all',
				'launch'     => true,
				'exit_error' => false,
			]
		);

		if ( ! is_object( $command_result ) ) {
			$this->say( 'error', 'Plugin update command failed.' );
			return;
		}

		$stdout = trim( (string) $command_result->stdout );
		$stderr = trim( (string) $command_result->stderr );

		if ( 0 !== (int) $command_result->return_code ) {
			$output = '' !== $stderr ? $stderr : $stdout;
			$this->say( 'error', '' !== $output ? $output : 'Plugin update command failed.' );
		}

		if ( '' !== $stdout ) {
			$this->say( 'log', $stdout );
		}

		$this->say( 'success', 'Plugin update completed.' );
	}

	/**
	 * Decrypt and print the currently stored access token.
	 *
	 * Use this command for debugging when you need to verify the saved token
	 * can still be decrypted. By default, output shows only the token length.
	 *
	 * ## OPTIONS
	 *
	 * [--raw]
	 * : Print only the plaintext token value. Output is sensitive.
	 *
	 * ## EXAMPLES
	 *
	 *     wp my-plugin decrypt-token
	 *     wp my-plugin decrypt-token --raw
	 *
	 * @subcommand decrypt-token
	 *
	 * @param array $args Positional args.
	 * @param array $assoc_args Assoc args.
	 */
	public function decrypt_token( array $args, array $assoc_args ): void {
		unset( $args );

		$encrypted_token = trim( (string) $this->config->getOption( 'access_token', '' ) );

		if ( '' === $encrypted_token ) {
			$this->say( 'error', 'No access token is currently stored.' );
		}

		$decrypted_token = $this->config->decrypt( $encrypted_token );

		if ( '' === $decrypted_token ) {
			$this->say( 'error', 'Stored access token could not be decrypted. It may be corrupted or encrypted with different salts.' );
		}

		if ( array_key_exists( 'raw', $assoc_args ) ) {
			// Not redacted: printing the token is what --raw is for.
			$this->wpCli( 'line', $decrypted_token );
			return;
		}

		$this->say( 'warning', 'Use --raw to print the plaintext token.' );
		$this->say( 'log', sprintf( 'Token decrypted: %d chars', strlen( $decrypted_token ) ) );
		$this->say( 'success', 'Access token decrypted.' );
	}

	/**
	 * Stop if --dry was passed to a command that changes nothing anyway.
	 *
	 * @param array $assoc_args Assoc CLI args.
	 */
	private function rejectDryRun( array $assoc_args ): void {
		if ( array_key_exists( 'dry', $assoc_args ) ) {
			$this->say( 'error', '--dry is only supported for the update command.' );
		}
	}

	/**
	 * Get a sanitized CLI option, or null when it was not passed.
	 *
	 * @param array  $assoc_args Assoc CLI args.
	 * @param string $name Option name.
	 */
	private function getOverride( array $assoc_args, string $name ): ?string {
		return isset( $assoc_args[ $name ] ) ? sanitize_text_field( (string) $assoc_args[ $name ] ) : null;
	}

	/**
	 * Print the current version, and the latest one when known.
	 *
	 * @param array $result Update check result.
	 */
	private function logVersions( array $result ): void {
		$this->say( 'log', 'Current version: ' . $result['current_version'] );

		if ( ! empty( $result['latest_version'] ) ) {
			$this->say( 'log', 'Latest version: ' . $result['latest_version'] );
		}
	}

	/**
	 * Print a message. All output goes through here, so tokens and signed URLs are always redacted.
	 *
	 * @param string $method  WP-CLI output method: error, success, log, or warning.
	 * @param string $message Message to print.
	 */
	private function say( string $method, string $message ): void {
		$this->wpCli( $method, Logger::redact( $message ) );
	}

	/**
	 * Call a WP_CLI method.
	 *
	 * The class name is a string so PHP-Scoper leaves it alone in consumer builds.
	 *
	 * @param string $method WP-CLI method name.
	 * @param mixed  ...$arguments Method arguments.
	 * @return mixed
	 */
	private function wpCli( string $method, ...$arguments ) {
		$cli_class = '\\WP_CLI';

		return $cli_class::$method( ...$arguments );
	}

	/**
	 * Check whether execution context is WP-CLI.
	 */
	private function isCliContext(): bool {
		return defined( 'WP_CLI' ) && (bool) constant( 'WP_CLI' ) && class_exists( '\\WP_CLI' );
	}
}
