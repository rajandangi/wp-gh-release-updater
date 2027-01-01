<?php
/**
 * Run with `wp eval-file attempt.php <upgrade|bulk_upgrade|inspect>`.
 *
 * Makes one update attempt through the real Plugin_Upgrader and reports the
 * resulting site state. `upgrade` is what wp-admin/update.php calls;
 * `bulk_upgrade` is what the AJAX "Update now" button calls.
 */

declare(strict_types=1);

require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

global $wpdb;

$plugin = 'wp-gh-e2e-consumer/wp-gh-e2e-consumer.php';
$errors = array();

// Both admin entry points refresh this transient before upgrading.
wp_update_plugins();

if ( 'inspect' !== $args[0] ) {
	$skin     = new WP_Ajax_Upgrader_Skin();
	$upgrader = new Plugin_Upgrader( $skin );
	$outcome  = 'upgrade' === $args[0] ? $upgrader->upgrade( $plugin ) : $upgrader->bulk_upgrade( array( $plugin ) );
	$errors   = $skin->get_errors()->get_error_codes();
}

wp_clean_plugins_cache( false );
$updates = get_site_transient( 'update_plugins' );

echo "\nE2E_STATE " . json_encode(
	array(
		'errors'  => $errors,
		'version' => get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin, false, false )['Version'],
		'active'  => is_plugin_active( $plugin ),
		'locked'  => (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = 'wp_gh_wp-gh-e2e-consumer_update.lock'" ),
		'offered' => isset( $updates->response[ $plugin ] ),
	)
) . "\n";
