<?php
/**
 * E2E check: after a corrupt release ZIP, an immediate retry with a good ZIP
 * must update the plugin.
 *
 * Runs real WordPress 7.x and the real Plugin_Upgrader; only HTTP is faked.
 * Installs a disposable plugin and removes it again on exit.
 *
 * Usage: WP_TEST_DIR=/path/to/wordpress php tests/e2e/corrupt-zip-retry.php
 * PACKAGE_SRC overrides the package source directory under test.
 */

declare(strict_types=1);

const SLUG = 'wp-gh-e2e-consumer';

$wp_dir      = rtrim( (string) getenv( 'WP_TEST_DIR' ), '/' );
$package_src = getenv( 'PACKAGE_SRC' ) ?: dirname( __DIR__, 2 ) . '/src';
$plugin_dir  = $wp_dir . '/wp-content/plugins/' . SLUG;
$tmp         = sys_get_temp_dir() . '/' . SLUG . '-' . getmypid();

/** Run a command; return stdout. Throws on a non-zero exit. */
function run( array $command, array $env = array() ): string {
	$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes, null, $env + getenv() );
	$output  = (string) stream_get_contents( $pipes[1] );
	if ( 0 !== proc_close( $process ) ) {
		throw new RuntimeException( 'Command failed: ' . implode( ' ', $command ) . "\n" . $output );
	}
	return $output;
}

function wp( array $args, string $package = '' ): string {
	global $wp_dir;
	return run(
		array( 'wp', '--path=' . $wp_dir, '--require=' . __DIR__ . '/fake-github.php', ...$args ),
		array( 'E2E_PACKAGE' => $package )
	);
}

function attempt( string $mode, string $package = '' ): array {
	$output = wp( array( 'eval-file', __DIR__ . '/attempt.php', $mode ), $package );
	if ( ! preg_match( '/^E2E_STATE (.+)$/m', $output, $matches ) ) {
		throw new RuntimeException( "Attempt reported no state:\n" . $output );
	}
	$state = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );

	// Judge by what the next request sees, after this one's shutdown hooks ran.
	return 'inspect' === $mode ? $state : array( 'errors' => $state['errors'] ) + attempt( 'inspect' );
}

/** Copy the package into the plugin under its own namespace, as PHP-Scoper would. */
function build_plugin( string $target, string $version ): void {
	global $package_src;
	run( array( 'mkdir', '-p', $target ) );
	run( array( 'cp', '-R', $package_src, $target . '/updater' ) );
	foreach ( glob( $target . '/updater/*.php' ) as $file ) {
		file_put_contents( $file, str_replace( 'namespace WPGitHubReleaseUpdater;', 'namespace WPGitHubReleaseUpdaterE2EVendor\\WPGitHubReleaseUpdater;', file_get_contents( $file ) ) );
	}
	$main = file_get_contents( __DIR__ . '/consumer/' . SLUG . '.php' );
	file_put_contents( $target . '/' . SLUG . '.php', str_replace( 'Version: 1.0.0', 'Version: ' . $version, $main ) );
}

function remove_plugin(): void {
	global $plugin_dir;
	if ( ! is_dir( $plugin_dir ) ) {
		return;
	}
	wp( array( 'plugin', 'deactivate', SLUG ) );
	run( array( 'rm', '-rf', $plugin_dir ) );
	wp(
		array(
			'eval',
			'global $wpdb;
			foreach ( (array) get_option( "wp_' . SLUG . '_cache_registry", array() ) as $key ) { if ( is_string( $key ) ) { delete_transient( $key ); } }
			foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE \'wp\_' . SLUG . '\_%\' OR option_name = \'wp_gh_' . SLUG . '_update.lock\'" ) as $name ) { delete_option( $name ); }
			delete_site_transient( "update_plugins" );
			update_option( "active_plugins", array_values( get_option( "active_plugins" ) ) );
			update_option( "recently_activated", array_diff_key( (array) get_option( "recently_activated" ), array( "' . SLUG . '/' . SLUG . '.php" => 1 ) ) );',
		)
	);
}

if ( ! is_file( $wp_dir . '/wp-load.php' ) ) {
	fwrite( STDERR, "Set WP_TEST_DIR to a disposable WordPress install.\n" );
	exit( 2 );
}
preg_match( '/\$wp_version = \'([^\']+)\'/', (string) file_get_contents( $wp_dir . '/wp-includes/version.php' ), $version );
if ( ! str_starts_with( $version[1] ?? '', '7.' ) ) {
	fwrite( STDERR, sprintf( "This check supports WordPress 7.x only; found %s.\n", $version[1] ?? 'unknown' ) );
	exit( 2 );
}
if ( file_exists( $plugin_dir ) ) {
	fwrite( STDERR, "$plugin_dir already exists. Remove it first.\n" );
	exit( 2 );
}

if ( function_exists( 'pcntl_async_signals' ) ) {
	pcntl_async_signals( true );
	pcntl_signal( SIGINT, static fn() => exit( 130 ) );
	pcntl_signal( SIGTERM, static fn() => exit( 143 ) );
}
register_shutdown_function(
	static function () use ( $tmp ): void {
		remove_plugin();
		run( array( 'rm', '-rf', $tmp ) );
	}
);

build_plugin( $tmp . '/' . SLUG, '2.0.0' );
$good    = $tmp . '/good.zip';
$corrupt = $tmp . '/corrupt.zip';
run( array( 'sh', '-c', 'cd "$1" && zip -qr good.zip "$2"', 'sh', $tmp, SLUG ) );
file_put_contents( $corrupt, 'this is not a zip archive' );

echo "WordPress {$version[1]}, package source: $package_src\n";
$failures = 0;

foreach ( array( 'upgrade' => 'update.php page', 'bulk_upgrade' => 'AJAX "Update now"' ) as $mode => $label ) {
	remove_plugin();
	build_plugin( $plugin_dir, '1.0.0' );
	wp( array( 'plugin', 'activate', SLUG ) );
	wp( array( 'option', 'update', 'wp_' . SLUG . '_repository_url', 'e2e/' . SLUG ) );
	wp( array( SLUG, 'check-updates' ) );

	$before  = attempt( 'inspect' );
	$failed  = attempt( $mode, $corrupt );
	$retried = attempt( $mode, $good );

	$checks = array(
		'update is offered before the first attempt'  => '1.0.0' === $before['version'] && $before['offered'],
		'corrupt ZIP is rejected by WordPress'         => in_array( 'incompatible_archive', $failed['errors'], true ),
		'old version survives and stays active'        => '1.0.0' === $failed['version'] && $failed['active'],
		'lock is released after the failure'           => ! $failed['locked'],
		'update is still offered after the failure'    => $failed['offered'],
		'immediate retry installs the new version'     => '2.0.0' === $retried['version'],
		'lock is released after the retry'             => ! $retried['locked'],
	);

	echo "\n$label ($mode)\n";
	foreach ( $checks as $name => $passed ) {
		echo $passed ? '  PASS  ' : '  FAIL  ', $name, "\n";
		$failures += $passed ? 0 : 1;
	}
	if ( in_array( false, $checks, true ) ) {
		echo '  after corrupt ZIP: ', json_encode( $failed ), "\n  after retry:       ", json_encode( $retried ), "\n";
	}
}

echo "\n", 0 === $failures ? 'All checks passed.' : "$failures check(s) failed.", "\n";
exit( 0 === $failures ? 0 : 1 );
