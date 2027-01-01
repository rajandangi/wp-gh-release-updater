<?php

/**
 * WordPress constant, function, and class stubs for the unit tests
 */

// WordPress constants
define('ABSPATH', '/var/www/html/');
define('WP_PLUGIN_DIR', sys_get_temp_dir());
define('WPINC', 'wp-includes');
define('AUTH_KEY', 'test-auth-key');
define('SECURE_AUTH_KEY', 'test-secure-auth-key');
define('LOGGED_IN_KEY', 'test-logged-in-key');
define('NONCE_KEY', 'test-nonce-key');
define('MINUTE_IN_SECONDS', 60);

class WPGitHubReleaseUpdaterTestWpdb {
  public string $prefix = 'wp_';
  public string $options = 'wp_options';

  public function prepare(string $query, mixed ...$args): string {
    return $query;
  }

  public function query(string $query): int {
    return 0;
  }

  public function get_var(string $query): ?string {
    return '0';
  }

  public function esc_like(string $text): string {
    return addcslashes($text, '_%\\');
  }
}

$GLOBALS['wpdb'] = new WPGitHubReleaseUpdaterTestWpdb();

/**
 * Restore every stub to its default. UpdaterTestCase runs this around each test.
 */
function wp_gh_updater_test_reset(): void {
  foreach ([
    'options', 'option_autoload', 'transients', 'deleted_transients', 'deleted_site_transients', 'set_site_transients',
    'error_log', 'localized_scripts', 'enqueued_scripts', 'enqueued_styles', 'management_pages', 'submenu_pages', 'actions', 'filters',
  ] as $list) {
    $GLOBALS["wp_gh_updater_test_$list"] = [];
  }

  foreach (['http_response', 'json_response', 'current_screen', 'get_plugin_data', 'download_url', 'next_management_hook', 'next_submenu_hook'] as $value) {
    $GLOBALS["wp_gh_updater_test_$value"] = null;
  }

  foreach (['flush_rewrite_rules', 'wp_upload_dir', 'wp_delete_file'] as $counter) {
    $GLOBALS["wp_gh_updater_test_{$counter}_count"] = 0;
  }

  $GLOBALS['wp_gh_updater_test_is_admin'] = true;
  $GLOBALS['wp_gh_updater_test_wp_cli']   = true;
  $_POST                                  = [];

  WP_Upgrader::reset();
  WP_CLI::reset();
}

// WordPress function stubs
function wp_die(string $message = ''): void {
}

function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
  $GLOBALS['wp_gh_updater_test_actions'][] = [
    'hook' => $hook,
    'callback' => $callback,
    'priority' => $priority,
    'accepted_args' => $accepted_args,
  ];

  return true;
}

function add_filter(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
  $GLOBALS['wp_gh_updater_test_filters'][] = [
    'hook' => $hook,
    'callback' => $callback,
    'priority' => $priority,
    'accepted_args' => $accepted_args,
  ];

  return true;
}

function do_action(string $hook, mixed ...$args): void {
  $GLOBALS['wp_gh_updater_test_actions'][] = [
    'hook' => $hook,
    'callback' => null,
    'priority' => 10,
    'accepted_args' => count($args),
  ];
}

function current_user_can(string $capability): bool {
  return true;
}

function get_option(string $option, mixed $default = false): mixed {
  if (array_key_exists($option, $GLOBALS['wp_gh_updater_test_options'])) {
    return $GLOBALS['wp_gh_updater_test_options'][$option];
  }

  return $default;
}

function update_option(string $option, mixed $value, ?bool $autoload = null): bool {
  $GLOBALS['wp_gh_updater_test_options'][$option] = $value;
  $GLOBALS['wp_gh_updater_test_option_autoload'][$option] = $autoload;
  return true;
}

function add_option(string $option, mixed $value): bool {
  if (array_key_exists($option, $GLOBALS['wp_gh_updater_test_options'])) {
    return false;
  }

  $GLOBALS['wp_gh_updater_test_options'][$option] = $value;
  return true;
}

function delete_option(string $option): bool {
  unset($GLOBALS['wp_gh_updater_test_options'][$option]);
  unset($GLOBALS['wp_gh_updater_test_option_autoload'][$option]);
  return true;
}

function wp_salt(string $scheme = 'auth'): string {
  return 'test-salt-' . $scheme;
}

function sanitize_text_field(string $str): string {
  return $str;
}

function esc_attr(string $text): string {
  return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_url(string $url): string {
  return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
}

function esc_html(string $text): string {
  return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_html__(string $text, string $domain = 'default'): string {
  return $text;
}

function __(string $text, string $domain = 'default'): string {
  return $text;
}

function wp_unslash(mixed $value): mixed {
  return $value;
}

function wp_verify_nonce(string $nonce, string $action): bool {
  return true;
}

function wp_create_nonce(string $action): string {
  return 'nonce';
}

function admin_url(string $path = ''): string {
  return 'https://example.com/wp-admin/' . $path;
}

function plugin_dir_path(string $file): string {
  return dirname($file) . '/';
}

function plugin_dir_url(string $file): string {
  return 'https://example.com/wp-content/plugins/' . basename(dirname($file)) . '/';
}

function wp_normalize_path(string $path): string {
  return str_replace('\\', '/', $path);
}

function trailingslashit(string $value): string {
  return rtrim($value, '/\\') . '/';
}

function untrailingslashit(string $value): string {
  return rtrim($value, '/\\');
}

function sanitize_title(string $title): string {
  $title = strtolower($title);
  $title = preg_replace('/[^a-z0-9_-]+/', '-', $title);
  return trim((string) $title, '-');
}

function plugin_basename(string $file): string {
  return basename(dirname($file)) . '/' . basename($file);
}

function get_plugin_data(string $plugin_file, bool $markup = true, bool $translate = true): array {
  $callback = $GLOBALS['wp_gh_updater_test_get_plugin_data'] ?? null;
  if (is_callable($callback)) {
    return $callback($plugin_file, $markup, $translate);
  }

  return [
    'Name' => 'Plugin Name',
    'Version' => '1.0.0',
    'TextDomain' => 'plugin-textdomain'
  ];
}

function wp_upload_dir(): array {
  ++$GLOBALS['wp_gh_updater_test_wp_upload_dir_count'];

  return [
    'path' => '/var/www/html/wp-content/uploads',
    'url' => 'https://example.com/wp-content/uploads',
    'basedir' => '/var/www/html/wp-content/uploads',
    'baseurl' => 'https://example.com/wp-content/uploads',
  ];
}

function wp_delete_file(string $file): bool {
  ++$GLOBALS['wp_gh_updater_test_wp_delete_file_count'];
  return true;
}

function flush_rewrite_rules(bool $hard = true): void {
  ++$GLOBALS['wp_gh_updater_test_flush_rewrite_rules_count'];
}

function current_time(string $type): string {
  return date($type === 'mysql' ? 'Y-m-d H:i:s' : 'U');
}

function wp_send_json(mixed $response): void {
  $GLOBALS['wp_gh_updater_test_json_response'] = $response;
  throw new WPJSONTestException('wp_send_json');
}

function is_wp_error(mixed $thing): bool {
  return $thing instanceof WP_Error;
}

function wp_remote_get(string $url, array $args = []): array|WP_Error {
  if (isset($GLOBALS['wp_gh_updater_test_http_response'])) {
    $response = $GLOBALS['wp_gh_updater_test_http_response'];
    if (is_callable($response)) {
      return $response($url, $args);
    }
    return $response;
  }
  return [];
}

function wp_remote_retrieve_response_code(array|WP_Error $response): int {
  if (is_array($response) && isset($response['response']['code'])) {
    return (int) $response['response']['code'];
  }
  return 200;
}

function wp_remote_retrieve_body(array|WP_Error $response): string {
  if (is_array($response) && isset($response['body'])) {
    return $response['body'];
  }
  return '';
}

function wp_remote_retrieve_header(array|WP_Error $response, string $header): string {
  if (is_array($response) && isset($response['headers'][$header])) {
    return (string) $response['headers'][$header];
  }
  return '';
}

function get_transient(string $transient): mixed {
  return $GLOBALS['wp_gh_updater_test_transients'][$transient] ?? false;
}

function set_transient(string $transient, mixed $value, int $expiration = 0): bool {
  $GLOBALS['wp_gh_updater_test_transients'][$transient] = $value;
  return true;
}

function delete_transient(string $transient): bool {
  $GLOBALS['wp_gh_updater_test_deleted_transients'][] = $transient;
  unset($GLOBALS['wp_gh_updater_test_transients'][$transient]);
  return true;
}

function wp_parse_args(array|string $args, array $defaults = []): array {
  if (is_string($args)) {
    parse_str($args, $args);
  }
  return array_merge($defaults, $args);
}

function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
  return $value;
}

function set_site_transient(string $transient, mixed $value, int $expiration = 0): bool {
  $GLOBALS['wp_gh_updater_test_set_site_transients'][] = [
    'transient' => $transient,
    'value' => $value,
    'expiration' => $expiration,
  ];
  return true;
}

function get_site_transient(string $transient): mixed {
  return false;
}

function delete_site_transient(string $transient): bool {
  $GLOBALS['wp_gh_updater_test_deleted_site_transients'][] = $transient;
  return true;
}

function add_management_page(string $page_title, string $menu_title, string $capability, string $menu_slug, callable|string $callback = '', int|float|null $position = null): string|false {
  $GLOBALS['wp_gh_updater_test_management_pages'][] = [
    'page_title' => $page_title,
    'menu_title' => $menu_title,
    'capability' => $capability,
    'menu_slug' => $menu_slug,
    'callback' => $callback,
    'position' => $position,
  ];

  return $GLOBALS['wp_gh_updater_test_next_management_hook'] ?? 'tools_page_' . $menu_slug;
}

function add_submenu_page(string $parent_slug, string $page_title, string $menu_title, string $capability, string $menu_slug, callable|string $callback = '', int|float|null $position = null): string|false {
  $GLOBALS['wp_gh_updater_test_submenu_pages'][] = [
    'parent_slug' => $parent_slug,
    'page_title' => $page_title,
    'menu_title' => $menu_title,
    'capability' => $capability,
    'menu_slug' => $menu_slug,
    'callback' => $callback,
    'position' => $position,
  ];

  return $GLOBALS['wp_gh_updater_test_next_submenu_hook'] ?? $parent_slug . '_page_' . $menu_slug;
}

function wp_enqueue_script(string $handle, string $src = '', array $deps = [], string|bool|null $ver = false, bool $in_footer = false): void {
  $GLOBALS['wp_gh_updater_test_enqueued_scripts'][] = [
    'handle' => $handle,
    'src' => $src,
    'deps' => $deps,
    'ver' => $ver,
    'in_footer' => $in_footer,
  ];
}

function wp_enqueue_style(string $handle, string $src = '', array $deps = [], string|bool|null $ver = false, string $media = 'all'): void {
  $GLOBALS['wp_gh_updater_test_enqueued_styles'][] = [
    'handle' => $handle,
    'src' => $src,
    'deps' => $deps,
    'ver' => $ver,
    'media' => $media,
  ];
}

function wp_localize_script(string $handle, string $object_name, array $l10n): bool {
  $GLOBALS['wp_gh_updater_test_localized_scripts'][] = [
    'handle' => $handle,
    'object_name' => $object_name,
    'l10n' => $l10n,
  ];

  return true;
}

function get_current_screen(): ?object {
  $screen = $GLOBALS['wp_gh_updater_test_current_screen'] ?? null;

  if (is_string($screen)) {
    return (object) ['id' => $screen];
  }

  return is_object($screen) ? $screen : null;
}

function remove_filter(string $hook, callable $callback, int $priority = 10): bool {
  return true;
}

function download_url(string $url, int $timeout = 300): string|WP_Error {
  $callback = $GLOBALS['wp_gh_updater_test_download_url'] ?? null;
  if (is_callable($callback)) {
    return $callback($url, $timeout);
  }

  if ($callback instanceof WP_Error) {
    return $callback;
  }

  if (is_string($callback)) {
    return $callback;
  }

  $tmp = tempnam(sys_get_temp_dir(), 'wp_gh_test_');
  if (false === $tmp) {
    return new WP_Error('download_failed', 'tempnam failed');
  }
  file_put_contents($tmp, 'stub');
  return $tmp;
}

function wp_tempnam(string $prefix = ''): string {
  $tmp = tempnam(sys_get_temp_dir(), $prefix);
  return false !== $tmp ? $tmp : sys_get_temp_dir() . '/' . $prefix . uniqid('', true);
}

// WordPress classes
class WP_Error {
  private string $code;
  private string $message;
  private mixed $data;

  public function __construct(string $code = '', string $message = '', mixed $data = '') {
    $this->code = $code;
    $this->message = $message;
    $this->data = $data;
  }
  public function get_error_message(): string {
    return $this->message;
  }
  public function get_error_code(): string {
    return $this->code;
  }
}

// WP-CLI test stubs
class WPCLITestException extends \RuntimeException {}

class WP_Upgrader {
  /** @var array<string, true> */
  public static array $active_locks = [];

  /** @var array<int, array{event: string, name: string}> */
  public static array $lock_events = [];

  /** @var bool */
  public static bool $force_lock_failure = false;

  public static function create_lock(string $lock_name, int $release_timeout = 0): bool {
    self::$lock_events[] = ['event' => 'create', 'name' => $lock_name];

    if (self::$force_lock_failure) {
      return false;
    }

    if (isset(self::$active_locks[$lock_name])) {
      return false;
    }

    self::$active_locks[$lock_name] = true;
    return true;
  }

  public static function release_lock(string $lock_name): bool {
    self::$lock_events[] = ['event' => 'release', 'name' => $lock_name];
    unset(self::$active_locks[$lock_name]);
    return true;
  }

  public static function reset(): void {
    self::$active_locks = [];
    self::$lock_events = [];
    self::$force_lock_failure = false;
  }
}

class WPJSONTestException extends \RuntimeException {}

define('WP_CLI', true);
class WP_CLI {
  /** @var array<int, array{method: string, message: string}> */
  public static array $captured = [];

  /** @var object|null */
  public static $runcommand_result = null;

  /** @var array<string, mixed> */
  public static array $runcommand_options = [];

  public static function error(string $message): void {
    self::$captured[] = ['method' => 'error', 'message' => $message];
    throw new WPCLITestException($message);
  }

  public static function success(string $message): void {
    self::$captured[] = ['method' => 'success', 'message' => $message];
  }

  public static function log(string $message): void {
    self::$captured[] = ['method' => 'log', 'message' => $message];
  }

  public static function warning(string $message): void {
    self::$captured[] = ['method' => 'warning', 'message' => $message];
  }

  public static function line(string $message): void {
    self::$captured[] = ['method' => 'line', 'message' => $message];
  }

  public static function add_command(string $name, mixed $callable, array $args = []): bool {
    self::$captured[] = ['method' => 'add_command', 'message' => $name];
    return true;
  }

  public static function runcommand(string $command, array $options = []): mixed {
    self::$captured[] = ['method' => 'runcommand', 'message' => $command];
    self::$runcommand_options = $options;
    return self::$runcommand_result;
  }

  public static function reset(): void {
    self::$captured = [];
    self::$runcommand_result = null;
    self::$runcommand_options = [];
  }
}
