<?php
declare(strict_types=1);

use function CMSManager\ConnectorV1\utc;
use function CMSManager\WordPress\refreshUpdateCache;
use function CMSManager\WordPress\status;
use const CMSManager\WordPress\CHECKED_UPDATES_PREFIX;
use const CMSManager\WordPress\LAST_UPDATE_DIAGNOSTICS;
use const CMSManager\WordPress\REFRESH_ATTEMPT_PREFIX;

require getcwd() . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$paths = [
    '/core/version-check/1.7/' => 'core',
    '/plugins/update-check/1.1/' => 'plugins',
    '/themes/update-check/1.1/' => 'themes',
];
$endpoint = static fn(string $url): ?string => wp_parse_url($url, PHP_URL_HOST) === 'api.wordpress.org'
    ? ($paths[wp_parse_url($url, PHP_URL_PATH)] ?? null) : null;
$vendorPlugin = 'cmsmanager-transport-fixture.php';
$vendorUrl = 'https://updates.example.test/check';
$directoryPlugin = 'cmsmanager-connector/cmsmanager-connector.php';
$theme = get_stylesheet();
$mode = 'success';
$requests = [];
$blocked = [];
$vendorCalls = 0;

// Inspect the final result of the HTTP preflight, without sending even fixture requests to the network.
$observeFallback = static function (mixed $pre, array $args, string $url) use ($endpoint, &$blocked): mixed {
    if ($endpoint($url) !== null && wp_parse_url($url, PHP_URL_SCHEME) === 'http') {
        $blocked[$endpoint($url)] = is_wp_error($pre) ? $pre->get_error_code() : null;
    }
    return $pre;
};
add_filter('http_request_args', static function (array $args, string $url) use ($endpoint, $observeFallback): array {
    if ($endpoint($url) !== null && wp_parse_url($url, PHP_URL_SCHEME) === 'http') {
        remove_filter('pre_http_request', $observeFallback, PHP_INT_MAX);
        add_filter('pre_http_request', $observeFallback, PHP_INT_MAX, 3);
    }
    return $args;
}, 10, 2);

add_filter('pre_http_request', static function (mixed $pre, array $args, string $url) use (
    $endpoint, $vendorUrl, $directoryPlugin, $theme, &$mode, &$requests, &$vendorCalls
): mixed {
    if ($url === $vendorUrl) {
        ++$vendorCalls;
        check($args['redirection'] > 0, 'WordPress.org redirect policy affected a third-party source');
        return ['response' => ['code' => 200], 'body' => '{}'];
    }
    $type = $endpoint($url);
    if ($type === null) {
        return $pre;
    }
    $scheme = wp_parse_url($url, PHP_URL_SCHEME);
    $requests[] = [$type, $scheme, $args['redirection']];
    if ($scheme === 'http' || $mode === 'error') {
        return new WP_Error('fixture_transport_error');
    }
    if ($mode === 'redirect') {
        return ['response' => ['code' => 302], 'headers' => ['location' => set_url_scheme($url, 'http')]];
    }
    $body = match ($type) {
        'core' => ['offers' => [['response' => 'upgrade', 'current' => '99.4.0']]],
        'plugins' => ['plugins' => [$directoryPlugin => ['new_version' => '99.1.0']], 'no_update' => [], 'translations' => []],
        'themes' => ['themes' => [$theme => ['new_version' => '99.3.0']], 'no_update' => [], 'translations' => []],
    };
    return ['response' => ['code' => 200], 'body' => wp_json_encode($body)];
}, 10, 3);

file_put_contents(WP_PLUGIN_DIR . '/' . $vendorPlugin, "<?php\n/*\nPlugin Name: Transport fixture\nVersion: 1.0.0\nUpdate URI: $vendorUrl\n*/");
wp_clean_plugins_cache(false);
add_filter('update_plugins_updates.example.test', static function () use ($vendorUrl): array {
    $reply = wp_remote_get($vendorUrl);
    check(wp_remote_retrieve_response_code($reply) === 200, 'The third-party lookup did not run');
    return ['version' => '99.2.0'];
});

$oldCheck = time() - 13 * HOUR_IN_SECONDS;
$plugin = plugin_basename(WP_PLUGIN_DIR . '/' . $vendorPlugin);
$native = [
    'update_core' => (object) [
        'last_checked' => $oldCheck, 'version_checked' => wp_get_wp_version(),
        'updates' => [(object) ['response' => 'latest', 'current' => wp_get_wp_version()]],
    ],
    'update_plugins' => (object) [
        'last_checked' => $oldCheck, 'checked' => [$plugin => '1.0.0'],
        'response' => [], 'no_update' => [$plugin => (object) ['new_version' => '1.0.0']],
    ],
    'update_themes' => (object) [
        'last_checked' => $oldCheck, 'response' => [$theme => (object) ['new_version' => '98.0.0']],
    ],
];

foreach (['error', 'redirect', 'success'] as $mode) {
    $requests = $blocked = [];
    foreach ($native as $name => $stored) {
        set_site_transient($name, $stored);
        delete_option(REFRESH_ATTEMPT_PREFIX . $name);
        delete_option(CHECKED_UPDATES_PREFIX . $name);
    }

    $data = status()->get_data();
    $lookup = array_column($data['extensions'], null, 'id');
    $extension = $lookup[hash('sha256', $plugin)];
    $activeTheme = $lookup[hash('sha256', $theme)];
    $expected = [];
    foreach ($paths as $type) {
        $expected[] = [$type, 'https', 0];
        if ($mode === 'error') {
            $expected[] = [$type, 'http', 0];
        }
    }
    check($requests === $expected, "Unexpected WordPress.org transport settings for $mode");
    check($blocked === ($mode === 'error' ? array_fill_keys($paths, 'cmsmanager_update_https_required') : []),
        "WordPress.org HTTP fallback was not stopped for $mode");

    if ($mode === 'success') {
        check($data['cms']['latest_version'] === '99.4.0' && $extension['latest_version'] === '99.2.0'
            && $lookup[hash('sha256', $directoryPlugin)]['latest_version'] === '99.1.0'
            && $activeTheme['latest_version'] === '99.3.0' && $vendorCalls === 1,
            'HTTPS checks did not find core, vendor plugin and theme offers');
        check($data['update_cache']['core_checked_at'] !== utc($oldCheck), 'Successful check did not refresh the timestamp');
        check(status()->get_data()['cms']['latest_version'] === '99.4.0' && count($requests) === count($expected),
            'The successful check was not reused during the retry wait');
        continue;
    }

    check($data['cms']['update_available'] === null && $extension['update_available'] === null
        && $activeTheme['latest_version'] === '98.0.0' && $activeTheme['update_available'] === true,
        "An unsuccessful check reported current software or discarded a known offer for $mode");
    check(array_unique($data['update_cache']) === ['core_checked_at' => utc($oldCheck)],
        "An unsuccessful check renewed the status timestamps for $mode");
    $groups = get_option(LAST_UPDATE_DIAGNOSTICS)['groups'];
    foreach ($native as $name => $stored) {
        check(get_site_transient($name) == $stored && get_option(CHECKED_UPDATES_PREFIX . $name) === false
            && $groups[$name]['unconfirmed'] === true, "An unsuccessful check replaced the saved $name state for $mode");
    }
    $next = status()->get_data();
    check($next['cms']['update_available'] === null && count($requests) === count($expected),
        "An unsuccessful check was treated as confirmed during the retry wait for $mode");
}

// A recent active snapshot with an installed offer must not block a new search for an hour.
$plugins = get_site_transient('update_plugins');
$themes = get_site_transient('update_themes');
$plugins->checked[$plugin] = '0.9.0';
$plugins->response[$plugin] = (object) ['new_version' => '1.0.0'];
$plugins->active = true;
$plugins->last_checked = time() - 600;
update_option(CHECKED_UPDATES_PREFIX . 'update_plugins', $plugins, false);
delete_site_transient('update_plugins');
$requests = [];
status();
check(!$requests && get_option(LAST_UPDATE_DIAGNOSTICS)['groups']['update_plugins']['refresh']
    === 'Wartezeit nach dem letzten Suchversuch', 'An installation bypassed the five-minute wait');
update_option(REFRESH_ATTEMPT_PREFIX . 'update_plugins', time() - 600, false);
status();
check(array_column($requests, 0) === ['plugins'], 'Stale installed offer with another update did not refresh only plugins');

// A native transient can be fresh while missing a newly installed theme.
unset($themes->checked[$theme]);
$themes->checked['fixture-custom-theme'] = '1.0';
set_site_transient('update_themes', $themes);
delete_option(REFRESH_ATTEMPT_PREFIX . 'update_themes');
$requests = [];
status();
check(array_column($requests, 0) === ['themes'], 'New theme did not refresh only themes');
foreach (['update_plugins', 'update_themes'] as $name) {
    delete_option(REFRESH_ATTEMPT_PREFIX . $name);
}
$requests = [];
status();
check(!$requests, 'Unchanged versions triggered a redundant search');

$requests = [];
$response = wp_remote_post('http://api.wordpress.org/core/version-check/1.7/');
check(is_wp_error($response) && $response->get_error_code() === 'fixture_transport_error'
    && $requests[0][2] > 0, 'Connector HTTP protections leaked outside the active check');

delete_option(REFRESH_ATTEMPT_PREFIX . 'update_core');
$diagnostics = [];
$failure = new LogicException('Synthetic exception during the update check');
try {
    refreshUpdateCache('update_core', static fn() => throw $failure, $native['update_core'],
        [false], hrtime(true) + 2_000_000_000, $diagnostics);
    throw new RuntimeException('The fixture did not run the update check');
} catch (LogicException $caught) {
    check($caught === $failure, 'Unexpected failure during the update check');
}
$requests = [];
$response = wp_remote_post('http://api.wordpress.org/core/version-check/1.7/');
check(is_wp_error($response) && $response->get_error_code() === 'fixture_transport_error'
    && $requests[0][2] > 0, 'Connector HTTP protections leaked after an exception');

unlink(WP_PLUGIN_DIR . '/' . $vendorPlugin);
wp_clean_plugins_cache(false);
echo "Scoped HTTPS transport, cache fallback and third-party update checks passed.\n";
