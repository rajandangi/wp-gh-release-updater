<?php
declare(strict_types=1);

/**
 * GitHub API cache correctness tests.
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater\Tests;

use PHPUnit\Framework\Attributes\Test;
use WPGitHubReleaseUpdater\GitHubAPI;

/**
 * Tests for transient-backed GitHub release cache separation.
 */
class CacheInvalidationTest extends UpdaterTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->makeConfig();
	}

	/**
	 * Repository URL changes must not reuse release payloads cached for the old repo.
	 */
	#[Test]
	public function repository_url_change_does_not_reuse_release_cache(): void {
		$this->config->updateOption( 'repository_url', 'owner/repo-a' );
		$repo_a_payload = $this->releasePayload( 'v1.0.0', 'repo-a release' );
		$this->stubHttpResponse( $repo_a_payload );

		$this->assertSame( $repo_a_payload, $this->makeGitHubApi()->getLatestRelease() );

		$this->config->updateOption( 'repository_url', 'owner/repo-b' );
		$repo_b_payload = $this->releasePayload( 'v2.0.0', 'repo-b release' );
		$this->stubHttpResponse( $repo_b_payload );

		$this->assertSame( $repo_b_payload, $this->makeGitHubApi()->getLatestRelease() );
	}

	/**
	 * Changing from one token to another must not reuse an authenticated response for the old token.
	 */
	#[Test]
	public function access_token_change_does_not_reuse_authenticated_cache(): void {
		$this->config->updateOption( 'repository_url', 'owner/private-repo' );
		$this->assertTrue( $this->config->saveAccessToken( 'ghp_token_one' ) );
		$token_one_payload = $this->releasePayload( 'v1.0.0', 'token-one release' );
		$this->stubHttpResponse( $token_one_payload );

		$this->assertSame( $token_one_payload, $this->makeGitHubApi()->getLatestRelease() );

		$this->assertTrue( $this->config->saveAccessToken( 'ghp_token_two' ) );
		$token_two_payload = $this->releasePayload( 'v2.0.0', 'token-two release' );
		$this->stubHttpResponse( $token_two_payload );

		$this->assertSame( $token_two_payload, $this->makeGitHubApi()->getLatestRelease() );
	}

	/**
	 * Removing a token must move subsequent requests back to the public cache path.
	 */
	#[Test]
	public function token_removal_does_not_reuse_authenticated_cache(): void {
		$this->config->updateOption( 'repository_url', 'owner/repo' );
		$this->assertTrue( $this->config->saveAccessToken( 'ghp_token_to_remove' ) );
		$authenticated_payload = $this->releasePayload( 'v1.0.0', 'authenticated release' );
		$this->stubHttpResponse( $authenticated_payload );

		$this->assertSame( $authenticated_payload, $this->makeGitHubApi()->getLatestRelease() );

		$this->assertTrue( $this->config->saveAccessToken( '' ) );
		$public_payload = $this->releasePayload( 'v2.0.0', 'public release' );
		$this->stubHttpResponse( $public_payload );

		$this->assertSame( $public_payload, $this->makeGitHubApi()->getLatestRelease() );
	}

	/**
	 * Public and authenticated requests for the same repository keep separate cache entries.
	 */
	#[Test]
	public function public_and_authenticated_release_cache_entries_stay_separate(): void {
		$this->config->updateOption( 'repository_url', 'owner/repo' );
		$call_count     = 0;
		$public_payload = $this->releasePayload( 'v1.0.0', 'public release' );
		$authed_payload = $this->releasePayload( 'v2.0.0', 'authenticated release' );

		$GLOBALS['wp_gh_updater_test_http_response'] = static function () use ( &$call_count, $public_payload, $authed_payload ): array {
			++$call_count;

			return $call_count === 1
				? self::httpResponse( $public_payload )
				: self::httpResponse( $authed_payload );
		};

		$this->assertSame( $public_payload, $this->makeGitHubApi()->getLatestRelease() );

		$this->assertTrue( $this->config->saveAccessToken( 'ghp_authenticated_token' ) );
		$this->assertSame( $authed_payload, $this->makeGitHubApi()->getLatestRelease() );

		$this->assertSame( 2, $call_count );
	}

	/**
	 * Cache keys must not expose raw token material in transient names.
	 */
	#[Test]
	public function cache_key_does_not_contain_raw_token_material(): void {
		$token = 'ghp_do_not_put_me_in_transient_name';

		$this->config->updateOption( 'repository_url', 'owner/private-repo' );
		$this->assertTrue( $this->config->saveAccessToken( $token ) );
		$this->stubHttpResponse( $this->releasePayload( 'v1.0.0', 'private release' ) );

		$this->makeGitHubApi()->getLatestRelease();

		$this->assertNotSame( [], $this->transientNames() );
		foreach ( $this->transientNames() as $transient_name ) {
			$this->assertStringNotContainsString( $token, $transient_name );
		}
	}

	/**
	 * Same token across requests must produce a stable key and hit the existing cache entry.
	 */
	#[Test]
	public function same_token_reuses_cached_release_across_requests(): void {
		$this->config->updateOption( 'repository_url', 'owner/private-repo' );
		$this->assertTrue( $this->config->saveAccessToken( 'ghp_stable_token' ) );
		$payload    = $this->releasePayload( 'v1.0.0', 'stable-token release' );
		$call_count = 0;

		$GLOBALS['wp_gh_updater_test_http_response'] = static function () use ( &$call_count, $payload ): array {
			++$call_count;

			return self::httpResponse( $payload );
		};

		$this->assertSame( $payload, $this->makeGitHubApi()->getLatestRelease() );
		$this->assertSame( $payload, $this->makeGitHubApi()->getLatestRelease() );
		$this->assertSame( 1, $call_count );
	}

	/**
	 * Build a GitHub API instance using the current persisted options.
	 */
	private function makeGitHubApi(): GitHubAPI {
		return new GitHubAPI( $this->config );
	}

	/**
	 * Return transient names written by the WordPress test double.
	 *
	 * @return string[]
	 */
	private function transientNames(): array {
		return array_keys( $GLOBALS['wp_gh_updater_test_transients'] );
	}
}
