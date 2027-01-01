<?php
/**
 * Loaded with `wp --require`, so it only affects the WP-CLI processes the e2e
 * check starts. Answers GitHub requests from disk and blocks all other HTTP.
 *
 * E2E_PACKAGE is the ZIP served as the release asset.
 */

declare(strict_types=1);

WP_CLI::add_wp_hook(
	'pre_http_request',
	static function ( $pre, array $args, string $url ) {
		$asset_url = 'https://github.com/e2e/wp-gh-e2e-consumer/releases/download/v2.0.0/wp-gh-e2e-consumer.zip';
		$body      = null;

		if ( 'https://api.github.com/repos/e2e/wp-gh-e2e-consumer/releases/latest' === $url ) {
			$body = json_encode(
				array(
					'tag_name' => 'v2.0.0',
					'assets'   => array(
						array(
							'name'                 => 'wp-gh-e2e-consumer.zip',
							'content_type'         => 'application/zip',
							'url'                  => 'https://api.github.com/repos/e2e/wp-gh-e2e-consumer/releases/assets/1',
							'browser_download_url' => $asset_url,
						),
					),
				)
			);
		} elseif ( $asset_url === $url ) {
			$body = file_get_contents( (string) getenv( 'E2E_PACKAGE' ) );
		} elseif ( str_starts_with( $url, 'https://api.wordpress.org/plugins/update-check/' ) ) {
			$body = '{"plugins":{},"no_update":{},"translations":[]}';
		}

		if ( null === $body ) {
			return new WP_Error( 'e2e_http_blocked', 'E2E check blocked an unexpected request to ' . $url );
		}

		if ( ! empty( $args['stream'] ) ) {
			file_put_contents( $args['filename'], $body );
			$body = '';
		}

		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => $args['filename'] ?? null,
		);
	},
	10,
	3
);
