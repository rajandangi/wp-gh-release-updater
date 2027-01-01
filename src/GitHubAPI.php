<?php
/**
 * GitHub API client for WP GitHub Release Updater
 *
 * @package WPGitHubReleaseUpdater
 */

namespace WPGitHubReleaseUpdater;

use WP_Error;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GitHub API client class
 */
class GitHubAPI {

	/**
	 * GitHub API base URL
	 */
	private const string API_BASE_URL = 'https://api.github.com';

	/**
	 * Config instance
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * Repository owner
	 *
	 * @var string|null
	 */
	private $owner;

	/**
	 * Repository name
	 *
	 * @var string|null
	 */
	private $repo;

	/**
	 * Access token for private repositories
	 *
	 * @var string|null
	 */
	private $access_token;

	/**
	 * Constructor
	 *
	 * @param Config $config Configuration instance
	 */
	public function __construct( $config ) {
		$this->config       = $config;
		$this->access_token = $config->getAccessToken();
		$this->parseRepositoryUrl( (string) $config->getOption( 'repository_url', '' ) );
	}

	/**
	 * Parse owner and repo from owner/repo or a full GitHub URL
	 *
	 * @param string $url Repository URL
	 * @return bool Success status
	 */
	private function parseRepositoryUrl( string $url ): bool {
		$patterns = [
			'/^([a-zA-Z0-9_.-]+)\/([a-zA-Z0-9_.-]+)$/',
			'/github\.com\/([a-zA-Z0-9_.-]+)\/([a-zA-Z0-9_.-]+?)(?:\.git)?(?:\/)?$/',
		];

		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, trim( $url ), $matches ) ) {
				$this->owner = $matches[1];
				$this->repo  = preg_replace( '/\.git$/', '', $matches[2] );
				return true;
			}
		}

		return false;
	}

	/**
	 * Set repository details
	 *
	 * @param string $owner Repository owner
	 * @param string $repo Repository name
	 * @param string $token Access token (optional)
	 */
	public function setRepository( $owner, $repo, $token = '' ): void {
		$this->owner        = $owner;
		$this->repo         = $repo;
		$this->access_token = $token;
	}

	/**
	 * Report whether this API instance is configured with an access token.
	 *
	 * The updater records this with each release snapshot, so the download uses
	 * the auth mode of the check even if the token is cleared in between.
	 *
	 * @return bool True when a non-empty token is configured.
	 */
	public function hasAccessToken(): bool {
		return '' !== trim( (string) $this->access_token );
	}

	/**
	 * Configure repository and token from repository URL input.
	 *
	 * Supports:
	 * - owner/repo
	 * - https://github.com/owner/repo
	 *
	 * @param string $repository_url Repository URL or owner/repo.
	 * @param string $token Optional access token.
	 * @return bool True when repository format is valid.
	 */
	public function setRepositoryFromUrl( string $repository_url, string $token = '' ): bool {
		if ( ! $this->parseRepositoryUrl( $repository_url ) ) {
			return false;
		}

		$this->access_token = trim( $token );
		return true;
	}

	/**
	 * Get latest release from GitHub
	 *
	 * @return array|WP_Error Release data or error
	 */
	public function getLatestRelease() {
		return $this->requestRepository( '/releases/latest' );
	}

	/**
	 * Test repository access
	 *
	 * @return bool|WP_Error Success status or error
	 */
	public function testRepositoryAccess() {
		$result = $this->requestRepository();

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Request an endpoint of the configured repository, using the cache when possible
	 *
	 * @param string $path Path below the repository endpoint
	 * @return array|WP_Error Response data or error
	 */
	private function requestRepository( string $path = '' ) {
		if ( empty( $this->owner ) || empty( $this->repo ) ) {
			return new WP_Error( 'invalid_repo', 'Repository owner and name must be configured' );
		}

		$url       = self::API_BASE_URL . "/repos/{$this->owner}/{$this->repo}{$path}";
		$cache_key = $this->getCacheKey( $url );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return $cached;
		}

		$args = [
			'timeout'    => 30,
			'user-agent' => $this->config->getPluginName() . '/' . $this->config->getPluginVersion(),
			'headers'    => [ 'Accept' => 'application/vnd.github.v3+json' ],
		];

		if ( ! empty( $this->access_token ) ) {
			$args['headers']['Authorization'] = 'token ' . $this->access_token;
		}

		$response = wp_remote_get( $url, apply_filters( $this->config->getPluginSlug() . '_request_args', $args, $url ) );

		if ( is_wp_error( $response ) ) {
			$this->log(
				'ERROR',
				'HTTP transport error while calling GitHub API.',
				[
					'url'   => $url,
					'code'  => $response->get_error_code(),
					'error' => $response->get_error_message(),
				]
			);

			return $response;
		}

		$status  = wp_remote_retrieve_response_code( $response );
		$context = [
			'url'                  => $url,
			'status'               => $status,
			'rate_limit_remaining' => 403 === $status ? wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ) : '',
			'request_id'           => wp_remote_retrieve_header( $response, 'x-github-request-id' ),
		];

		if ( 200 === $status ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( json_last_error() !== JSON_ERROR_NONE ) {
				$this->log( 'ERROR', 'GitHub API returned invalid JSON.', $context );
				return new WP_Error( 'json_error', 'Invalid JSON response from GitHub API' );
			}

			$this->cacheResponse( $cache_key, $data, $this->config->getCacheDuration() );
			return $data;
		}

		if ( 403 === $status && '0' === $context['rate_limit_remaining'] ) {
			$this->log( 'WARN', 'GitHub API rate limit exceeded.', $context );
			$error = new WP_Error( 'rate_limit', 'GitHub API rate limit exceeded. Try again later.' );
			$this->cacheResponse( $cache_key, $error, HOUR_IN_SECONDS );
			return $error;
		}

		[$log_message, $code, $message] = match ( $status ) {
			401     => [ 'GitHub API authentication failed.', 'unauthorized', 'GitHub API authentication failed. Check your access token.' ],
			403     => [ 'GitHub API access forbidden.', 'forbidden', 'Access to GitHub repository is forbidden.' ],
			404     => [ 'GitHub repository or release not found.', 'not_found', 'GitHub repository or release not found.' ],
			default => [ 'Unexpected GitHub API response status.', 'api_error', sprintf( 'GitHub API request failed with status code: %d', $status ) ],
		};

		$this->log( $status >= 500 ? 'ERROR' : 'WARN', $log_message, $context );
		return new WP_Error( $code, $message );
	}

	/**
	 * Log a GitHub API problem. Empty context values are left out of the entry.
	 *
	 * @param string $level Log level
	 * @param string $message Main message
	 * @param array  $context Key/value context
	 */
	private function log( string $level, string $message, array $context ): void {
		Logger::log( $this->config, $level, 'GitHubAPI', $message, $context );
	}

	/**
	 * Generate cache key for a URL
	 *
	 * The hashed token keeps each token's responses, and public ones, apart
	 * without exposing the token.
	 *
	 * @param string $url API endpoint URL
	 * @return string Cache key
	 */
	private function getCacheKey( $url ): string {
		$auth = empty( $this->access_token ) ? 'public' : 'authed_' . hash( 'sha256', $this->access_token );

		return $this->config->getCachePrefix() . md5( $url . '|' . $auth );
	}

	/**
	 * Cache a response and register its key, so clearCache() can find it
	 *
	 * @param string $cache_key Cache key
	 * @param mixed  $data Data to cache
	 * @param int    $duration Cache duration in seconds
	 */
	private function cacheResponse( string $cache_key, $data, int $duration ): void {
		$registry = $this->getCacheRegistry();

		if ( set_transient( $cache_key, $data, $duration ) && ! isset( $registry[ $cache_key ] ) ) {
			$this->saveCacheRegistry( $registry + [ $cache_key => true ] );
		}
	}

	/**
	 * Check if any cache exists
	 *
	 * @return bool True if cache exists
	 */
	public function hasCachedData(): bool {
		return [] !== $this->getCacheRegistry();
	}

	/**
	 * Clear all GitHub API cache
	 *
	 * @param string $endpoint Optional specific endpoint to clear
	 */
	public function clearCache( $endpoint = null ): void {
		$registry = $this->getCacheRegistry();
		$keys     = null === $endpoint ? array_keys( $registry ) : [ $this->getCacheKey( $endpoint ) ];

		array_map( delete_transient(...), $keys );
		$this->saveCacheRegistry( array_diff_key( $registry, array_flip( $keys ) ) );
	}

	/**
	 * Return the exact transient keys created by this package, as a hash set.
	 *
	 * @return array<string, true>
	 */
	private function getCacheRegistry(): array {
		$registry = $this->config->getOption( 'cache_registry', [] );

		return is_array( $registry ) ? $registry : [];
	}

	/**
	 * Save the cache key registry, or delete it when empty.
	 *
	 * @param array<string, true> $registry Cache key registry.
	 */
	private function saveCacheRegistry( array $registry ): void {
		$option_name = $this->config->getOptionName( 'cache_registry' );

		if ( [] === $registry ) {
			delete_option( $option_name );
		} else {
			update_option( $option_name, $registry, false );
		}
	}
}
