<?php
/**
 * Centralized server logger for WP GitHub Release Updater.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logger utility.
 */
class Logger {

	/**
	 * Redaction patterns and replacements, applied in order.
	 *
	 * The Authorization pattern keeps trailing punctuation, captured by the lookbehind.
	 */
	private const array REDACTIONS = [
		'/(Authorization:\s*(?:token|Bearer))\s+\S+(?<=([.,;])|)/i' => '$1 ***$2',
		'/github_pat_[A-Za-z0-9_]+/' => 'github_pat_***',
		'/ghp_[A-Za-z0-9]+/' => 'ghp_***',
		'/(X-Amz-Signature|X-Amz-Credential|access_token|sig|jwt)=[^&\s]+/' => '$1=***',
	];

	/**
	 * Redact tokens, Authorization headers, and signed download URL credentials.
	 *
	 * @param string $message Message to sanitize.
	 * @return string Sanitized message.
	 */
	public static function redact( string $message ): string {
		return preg_replace( array_keys( self::REDACTIONS ), array_values( self::REDACTIONS ), $message ) ?? $message;
	}

	/**
	 * Write a redacted warning/error entry to server logs.
	 *
	 * @param Config $config Config instance.
	 * @param string $level Log level (WARN|ERROR). Other levels are ignored.
	 * @param string $scope Logging scope (e.g. Updater, GitHubAPI, Admin).
	 * @param string $message Main message.
	 * @param array  $context Optional key/value context.
	 */
	public static function log( Config $config, string $level, string $scope, string $message, array $context = [] ): void {
		$level = strtoupper( trim( $level ) );

		if ( ! in_array( $level, [ 'WARN', 'ERROR' ], true ) ) {
			return;
		}

		$parts = [];
		foreach ( $context as $key => $value ) {
			if ( null !== $value && '' !== $value ) {
				$parts[] = $key . '=' . ( preg_match( '/token|password|secret/i', (string) $key ) ? '[redacted]' : $value );
			}
		}

		$entry = sprintf( '[WP GitHub Updater][%s][%s][%s] %s', $config->getPluginSlug(), $level, $scope, $message );

		if ( [] !== $parts ) {
			$entry .= ' [' . implode( ' ', $parts ) . ']';
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational updater warnings/errors should appear in server logs.
		error_log( self::redact( $entry ) );
	}
}
