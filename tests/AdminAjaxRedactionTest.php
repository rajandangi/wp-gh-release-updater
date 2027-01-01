<?php
declare(strict_types=1);

/**
 * Admin AJAX redaction tests.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater\Tests;

/**
 * Tests for admin AJAX response redaction.
 */
class AdminAjaxRedactionTest extends UpdaterTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->makeConfig();
	}

	/**
	 * AJAX repository test errors do not expose tokens or signed URL credentials.
	 */
	public function test_test_repository_error_payload_is_redacted(): void {
		$token      = 'ghp_abcdefghijklmnopqrstuvwxyz1234567890';
		$signed_url = 'https://objects.githubusercontent.com/github-production-release-asset-2e65be/12345/plugin.zip?X-Amz-Credential=AKIA_TEST%2F20260516%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Signature=abcdef1234567890';

		$GLOBALS['wp_gh_updater_test_http_response'] = new \WP_Error(
			'http_request_failed',
			'GitHub rejected Authorization: token ' . $token . ' for ' . $signed_url
		);

		$_POST = [
			'nonce'          => 'valid',
			'repository_url' => 'acme/private',
			'access_token'   => $token,
		];

		$admin = $this->makeAdmin();

		try {
			$admin->ajaxTestRepository();
		} catch ( \WPJSONTestException ) {
			// Expected: the WordPress test stub captures the payload and halts.
		}

		$response = $GLOBALS['wp_gh_updater_test_json_response'];

		$this->assertIsArray( $response );
		$this->assertFalse( $response['success'] );
		$this->assertSame(
			'GitHub rejected Authorization: token *** for https://objects.githubusercontent.com/github-production-release-asset-2e65be/12345/plugin.zip?X-Amz-Credential=***&X-Amz-Signature=***',
			$response['message']
		);

		$log_output = implode( "\n", $GLOBALS['wp_gh_updater_test_error_log'] );

		$this->assertStringNotContainsString( $token, $log_output );
		$this->assertStringNotContainsString( 'AKIA_TEST', $log_output );
		$this->assertStringContainsString( 'Authorization: token ***', $log_output );
		$this->assertStringContainsString( 'X-Amz-Credential=***', $log_output );
	}
}
