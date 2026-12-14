<?php
/**
 * Plugin Name: CMSManager Connector
 * Description: Sichere Anbindung dieser WordPress-Website an CMSManager zur zentralen Erfassung von System- und Erweiterungsinformationen.
 * Version: 1.2.2
 * Author: camera obscura
 * Author URI: https://camera-obscura.agency
 * Requires at least: 7.1
 * Tested up to: 7.1.5
 * Requires PHP: 8.3
 * Update URI: https://github.com/camera-obscura-gmbh/CMSManager-Connector-WordPress
 * License: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace CMSManager\WordPress;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use function CMSManager\ConnectorV1\acquireStatusSlot;
use function CMSManager\ConnectorV1\authorize;
use function CMSManager\ConnectorV1\newToken;
use function CMSManager\ConnectorV1\plainText;
use function CMSManager\ConnectorV1\rateError;
use function CMSManager\ConnectorV1\tokenHash;
use function CMSManager\ConnectorV1\utc;

defined('ABSPATH') || exit;
require_once __DIR__ . '/connector-v1.php';
require_once __DIR__ . '/storage.php';

require_once __DIR__ . '/updates.php';
require_once __DIR__ . '/plugin-details.php';

const VERSION = '1.2.2';
const API_VERSION = '1';
const ROUTE = '/cmsmanager/v1/status';

add_action('rest_api_init', static function (): void {
    register_rest_route('cmsmanager/v1', '/status', [
        'methods' => 'GET',
        'permission_callback' => __NAMESPACE__ . '\\permission',
        'callback' => __NAMESPACE__ . '\\serveStatus',
    ]);
});
add_filter('rest_post_dispatch', static function (WP_REST_Response $response, $server, WP_REST_Request $request): WP_REST_Response {
    if ($request->get_route() === ROUTE) {
        $response->header('Cache-Control', 'no-store, private');
        if ($response->get_status() === 429) {
            $response->header('Retry-After', '60');
        }
    }
    return $response;
}, 10, 3);
add_action('admin_menu', static function (): void {
    add_options_page('CMSManager Connector', 'CMSManager Connector', 'manage_options', 'cmsmanager-connector', __NAMESPACE__ . '\\adminPage');
});
foreach (['update-core.php', 'plugins.php', 'themes.php'] as $screen) {
    add_action('admin_footer-' . $screen, static function (): void {
        if (current_user_can('manage_options') && !empty(settings()['enabled'])) {
            captureAdminUpdates();
        }
    });
}
foreach (['wp_version_check' => 'update_core', 'wp_update_plugins' => 'update_plugins', 'wp_update_themes' => 'update_themes'] as $hook => $name) {
    add_action($hook, static function () use ($name): void {
        captureCheckedUpdates($name);
    }, 100);
}

function storedSettings(): ?string
{
    global $wpdb;
    // Credential decisions must see the stored value even with a persistent options cache.
    $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", SETTINGS));
    return $row->option_value ?? null;
}

function settings(): array
{
    return (array) maybe_unserialize(storedSettings());
}

/** Re-read and retry if another request changed the option before this write. */
function changeSettings(string $action, ?string $token): bool
{
    global $wpdb;
    for ($attempt = 0; $attempt < 5; ++$attempt) {
        $stored = storedSettings();
        if ($wpdb->last_error !== '') {
            return false;
        }
        $next = (array) maybe_unserialize($stored);
        if ($action === 'rotate') {
            $next['hash'] = tokenHash($token);
        } elseif ($action === 'revoke') {
            unset($next['hash']);
        } else {
            $next['enabled'] = $action === 'enable';
        }
        $value = maybe_serialize($next);
        if ($value === $stored) {
            return true;
        }
        $changed = $stored === null
            ? $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                SETTINGS, $value
            ))
            : $wpdb->update($wpdb->options, ['option_value' => $value], ['option_name' => SETTINGS, 'option_value' => $stored]);
        if ($changed === false) {
            return false;
        }
        if ($changed === 1) {
            foreach ([SETTINGS, 'notoptions', 'alloptions'] as $key) {
                wp_cache_delete($key, 'options');
            }
            return true;
        }
    }
    return false;
}

function permission(WP_REST_Request $request): bool|WP_Error
{
    $https = is_ssl();
    $settings = $https ? settings() : [];
    [$code, $error, $message] = authorize(
        $https, (bool) ($settings['enabled'] ?? false), (string) ($settings['hash'] ?? ''),
        (string) $request->get_header('authorization'), rateSecret(), (string) ($_SERVER['REMOTE_ADDR'] ?? '')
    );
    return $code === 200 ? true : new WP_Error($error, $message, ['status' => $code]);
}

function serveStatus(): WP_REST_Response|WP_Error
{
    $slot = acquireStatusSlot(rateSecret());
    if (!is_resource($slot)) {
        [$code, $error, $message] = rateError($slot);
        return new WP_Error($error, $message, ['status' => $code]);
    }
    try {
        return status();
    } finally {
        fclose($slot);
    }
}

function candidate(object $update): ?string
{
    return plainText($update->new_version ?? $update->version ?? $update->current ?? null);
}

function coreUpdate(string $version, mixed $cache): array
{
    if (!is_array($cache->updates ?? null)) {
        return [null, null];
    }
    $best = null;
    $latest = false;
    foreach ($cache->updates as $update) {
        if (!is_object($update)) {
            continue;
        }
        $next = candidate($update);
        if (($update->response ?? null) === 'upgrade' && $next && version_compare($next, $version, '>')
            && ($best === null || version_compare($next, $best, '>'))) {
            $best = $next;
        } elseif (($update->response ?? null) === 'latest' && $next === $version
            && ($cache->version_checked ?? $version) === $version) {
            $latest = true;
        }
    }
    return $best !== null ? [$best, true] : ($latest ? [$version, false] : [null, null]);
}

function extension(string $id, string $type, string $label, ?string $version, bool $active, mixed $cache): array
{
    $latest = null;
    $available = null;
    $offers = (array) ($cache->response ?? []);
    $checked = (array) ($cache->checked ?? []);
    $noUpdate = (array) ($cache->no_update ?? []);
    if (isset($offers[$id])) {
        $next = candidate((object) $offers[$id]);
        // WordPress shows an explicit offer by extension ID, even without matching "checked" metadata.
        // Compare with the installed version so a stale offer cannot report an update after installation.
        if ($next !== null && ($version === null || version_compare($next, $version, '>'))) {
            $latest = $next;
            $available = true;
        }
    } elseif ($version !== null && isset($noUpdate[$id])) {
        $knownVersion = candidate((object) $noUpdate[$id]);
        if ($knownVersion === $version || ($knownVersion === null && (string) ($checked[$id] ?? '') === $version)) {
            $latest = $version;
            $available = false;
        }
    }
    $row = ['id' => hash('sha256', $id), 'type' => $type, 'name' => plainText($label, 255) ?? $type,
        'version' => $version, 'active' => $active, 'latest_version' => $latest, 'update_available' => $available];
    $age = time() - (int) ($cache->last_checked ?? 0);
    if ($available === null && $version !== null && ($checked[$id] ?? null) === $version
        && !array_key_exists($id, $offers) && !array_key_exists($id, $noUpdate)
        && is_array($cache->response ?? null) && is_array($cache->no_update ?? null)
        && hasUpdateData($cache) && $age >= 0 && $age <= DAY_IN_SECONDS) {
        $row['update_check'] = 'no_information';
    }
    return $row;
}

function hasUpdateData(mixed $cache): bool
{
    return !empty($cache->updates) || !empty($cache->response) || !empty($cache->no_update) || !empty($cache->coverage_confirmed);
}

function captureCheckedUpdates(string $name): void
{
    if (empty(settings()['enabled'])) {
        return;
    }
    saveCheckedUpdates($name, get_site_transient($name));
}

function saveCheckedUpdates(string $name, mixed $cache, bool $active = false): void
{
    $checked = (int) ($cache->last_checked ?? 0);
    $age = time() - $checked;
    if (!hasUpdateData($cache) || $age < 0 || $age > DAY_IN_SECONDS) {
        return;
    }
    // Keep only the fields used for status reporting. Update payloads can contain download URLs.
    $summary = (object) ['last_checked' => $checked, 'active' => $active];
    if ($name === 'update_core') {
        $summary->version_checked = plainText($cache->version_checked ?? wp_get_wp_version());
        $summary->updates = [];
        foreach ((array) ($cache->updates ?? []) as $offer) {
            if (is_object($offer) && in_array($offer->response ?? '', ['upgrade', 'latest'], true)) {
                $summary->updates[] = (object) ['response' => $offer->response, 'current' => candidate($offer)];
            }
        }
    } else {
        $checkedVersions = array_filter(array_map(plainText(...), (array) ($cache->checked ?? [])));
        $summary->checked = $checkedVersions;
        $summary->coverage_confirmed = !empty($cache->coverage_confirmed);
        foreach (['response', 'no_update'] as $field) {
            $summary->$field = [];
            foreach ((array) ($cache->$field ?? []) as $id => $offer) {
                $version = $field === 'response' ? null : plainText($checkedVersions[$id] ?? null);
                $summary->{$field}[$id] = (object) ['new_version' => candidate((object) $offer) ?? $version];
            }
        }
    }

    $option = CHECKED_UPDATES_PREFIX . $name;
    $previous = get_option($option);
    if ($checked >= (int) ($previous->last_checked ?? 0)) {
        update_option($option, $summary, false);
    }
}

function cacheSummary(mixed $cache): string
{
    if ($cache === false || $cache === null) {
        return 'Fehlt';
    }
    $checked = utc((int) ($cache->last_checked ?? 0)) ?? 'unbekannt';
    $results = !empty($cache->updates)
        ? sprintf('Prüfresultate: %d', count((array) $cache->updates))
        : sprintf('Angebote: %d · Ohne Update: %d', count((array) ($cache->response ?? [])), count((array) ($cache->no_update ?? [])));
    return sprintf('%s · Prüfzeitpunkt: %s', $results, $checked);
}

function updateCache(string $name, ?array &$storedGroups, array &$diagnostics): mixed
{
    $visible = get_site_transient($name);
    if ($storedGroups === null || wp_installing()) {
        return $visible;
    }

    $diagnostics[$name] = ['transient' => cacheSummary($visible)];
    if (hasUpdateData($visible)) {
        return useCheckedUpdates($name, $visible, $diagnostics);
    }
    $hasExternalCache = wp_using_ext_object_cache();
    $stored = $visible;
    if ($hasExternalCache) {
        $cached = wp_cache_get($name, 'site-transient');
        $diagnostics[$name]['object'] = cacheSummary($cached);
        if (is_object($cached) && (int) ($cached->last_checked ?? 0) >= (int) ($stored->last_checked ?? 0)) {
            $stored = $cached;
        }
    }

    if (!hasUpdateData($stored)) {
        // A drop-in can keep transients in site options even while the external cache is active.
        $option = get_site_option('_site_transient_' . $name);
        $diagnostics[$name]['option'] = cacheSummary($option);
        $checked = (int) ($option->last_checked ?? 0);
        // When an external cache is active, site options can also be leftovers from before it was enabled.
        if (is_object($option) && $checked >= (int) ($stored->last_checked ?? 0)
            && (!$hasExternalCache || $checked >= time() - DAY_IN_SECONDS)) {
            $stored = $option;
        }
    }
    if (hasUpdateData($stored)) {
        $storedGroups[] = $name;
    }
    return useCheckedUpdates($name, $stored, $diagnostics);
}

function useCheckedUpdates(string $name, mixed $stored, array &$diagnostics): mixed
{
    $now = time();
    $storedChecked = (int) ($stored->last_checked ?? 0);
    $hasStoredResults = hasUpdateData($stored);
    if ($hasStoredResults && $storedChecked > $now - 12 * HOUR_IN_SECONDS && $storedChecked <= $now) {
        return $stored;
    }
    $snapshot = get_option(CHECKED_UPDATES_PREFIX . $name);
    $diagnostics[$name]['check'] = cacheSummary($snapshot);
    $checked = (int) ($snapshot->last_checked ?? 0);
    $age = $now - $checked;
    if (hasUpdateData($snapshot) && $age >= 0 && $age <= DAY_IN_SECONDS
        && ($checked > $storedChecked || (!$hasStoredResults && $checked === $storedChecked))) {
        $diagnostics[$name]['used_check'] = !empty($snapshot->active) ? 'active' : 'background';
        return $snapshot;
    }
    return $stored;
}

// Only a version inventory can distinguish a new extension from one without an update source.
function installedVersionsChanged(mixed $cache, array $installed): bool
{
    $checked = (array) ($cache->checked ?? []);
    if (!$checked) {
        return false;
    }
    foreach ($installed as $id => $version) {
        $version = plainText($version);
        if ($version !== null && plainText($checked[$id] ?? null) !== $version) {
            return true;
        }
    }
    return false;
}

function refreshUpdateCache(
    string $name, callable $check, mixed $cache, array $statuses, int $deadline,
    array &$diagnostics, bool $changed = false
): mixed {
    $now = time();
    $checked = (int) ($cache->last_checked ?? 0);
    $age = $now - $checked;
    $option = REFRESH_ATTEMPT_PREFIX . $name;
    // A structured value marks an attempt without confirmed results. Legacy timestamps only throttle retries.
    $attempt = get_option($option, 0);
    $lastAttempt = is_array($attempt) ? (int) ($attempt['at'] ?? 0) : (int) $attempt;
    $diagnostics[$name]['unconfirmed'] = is_array($attempt) && $lastAttempt >= $checked;
    $snapshotSource = $diagnostics[$name]['used_check'] ?? null;
    $retryIncompleteSnapshot = in_array(null, $statuses, true) && !in_array(true, $statuses, true)
        && ($snapshotSource === 'background' || ($snapshotSource === 'active' && $age >= HOUR_IN_SECONDS));
    if (!$changed && !$retryIncompleteSnapshot && !$diagnostics[$name]['unconfirmed']
        && hasUpdateData($cache) && $age >= 0 && $age < 12 * HOUR_IN_SECONDS) {
        $diagnostics[$name]['refresh'] = 'Vorhandenen Prüfstand verwendet';
        return $cache;
    }

    if (hrtime(true) >= $deadline) {
        $diagnostics[$name]['refresh'] = 'Zeitbudget ausgeschöpft';
        return $cache;
    }

    if ($lastAttempt > $now - 5 * MINUTE_IN_SECONDS) {
        $diagnostics[$name]['refresh'] = 'Wartezeit nach dem letzten Suchversuch';
        return $cache;
    }
    if (!update_option($option, ['at' => $now], false)) {
        $diagnostics[$name]['refresh'] = 'Suchversuch konnte nicht vorgemerkt werden';
        return $cache;
    }

    $previous = get_site_transient($name);
    if (is_object($previous)) {
        $previous = clone $previous;
    }
    $writes = 0;
    $result = null;
    $received = false;
    $coverageConfirmed = false;
    $capture = static function (mixed $value) use ($previous, &$writes, &$result, &$received, &$coverageConfirmed): mixed {
        // The Connector tracks attempts separately. Keep the native cache until WordPress has usable results.
        if (++$writes === 1 || !$received || (!hasUpdateData($value) && !($coverageConfirmed && !empty($value->checked)
            && is_array($value->response ?? null) && is_array($value->no_update ?? null)))) {
            return $previous;
        }
        $result = $value;
        if ($coverageConfirmed) {
            $result = clone $value;
            $result->coverage_confirmed = true;
        }
        return $value;
    };
    $paths = [
        'update_core' => '/core/version-check/1.7/',
        'update_plugins' => '/plugins/update-check/1.1/',
        'update_themes' => '/themes/update-check/1.1/',
    ];
    $isWordPressCheck = static fn(array $url): bool => strtolower($url['host'] ?? '') === 'api.wordpress.org'
        && in_array($url['path'] ?? '', $paths, true);
    $limit = static function (array $args, string $url) use ($deadline, $isWordPressCheck): array {
        $remaining = ($deadline - hrtime(true)) / 1e9;
        $args['timeout'] = min((float) $args['timeout'], 2.0, max(0.1, $remaining));
        if ($isWordPressCheck((array) wp_parse_url($url))) {
            $args['redirection'] = 0;
        }
        return $args;
    };
    $extensionType = match ($name) {
        'update_plugins' => 'plugins', 'update_themes' => 'themes', default => null,
    };
    $observeResponse = static function (mixed $response, array $args, string $url) use ($extensionType, $paths, $name, &$received, &$coverageConfirmed): mixed {
        $target = wp_parse_url($url);
        if (($target['scheme'] ?? '') !== 'https' || ($target['host'] ?? '') !== 'api.wordpress.org'
            || ($target['path'] ?? '') !== $paths[$name]
            || !is_array($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return $response;
        }
        if ($extensionType === null) {
            $received = true;
        } else {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            $coverageConfirmed = is_array($body[$extensionType] ?? null) && is_array($body['no_update'] ?? null);
            $received = $coverageConfirmed;
        }
        return $response;
    };
    $stop = static function (mixed $response, array $args, string $url) use ($deadline, $isWordPressCheck, $observeResponse): mixed {
        $target = (array) wp_parse_url($url);
        if ($isWordPressCheck($target) && ($target['scheme'] ?? '') !== 'https') {
            return new WP_Error('cmsmanager_update_https_required', 'WordPress.org update checks require HTTPS.');
        }
        return hrtime(true) >= $deadline ? new WP_Error('cmsmanager_update_timeout', 'Update check timed out.')
            : $observeResponse($response, $args, $url);
    };
    $filter = 'pre_set_site_transient_' . $name;
    $readFilter = 'site_transient_' . $name;
    $firstRead = true;
    $forceFirstRead = static function (mixed $value) use (&$firstRead): mixed {
        // Expire the copy read by this check so WordPress does not bail on an incomplete transient.
        if ($firstRead && is_object($value)) {
            $value = clone $value;
            $value->last_checked = 0;
        }
        $firstRead = false;
        return $value;
    };
    if ($name !== 'update_core') {
        add_filter($readFilter, $forceFirstRead, PHP_INT_MAX);
    }
    add_filter($filter, $capture, PHP_INT_MAX);
    add_filter('http_request_args', $limit, PHP_INT_MAX, 2);
    add_filter('pre_http_request', $stop, PHP_INT_MAX, 3);
    add_filter('http_response', $observeResponse, PHP_INT_MAX, 3);
    try {
        $check();
    } finally {
        remove_filter($readFilter, $forceFirstRead, PHP_INT_MAX);
        remove_filter($filter, $capture, PHP_INT_MAX);
        remove_filter('http_request_args', $limit, PHP_INT_MAX);
        remove_filter('pre_http_request', $stop, PHP_INT_MAX);
        remove_filter('http_response', $observeResponse, PHP_INT_MAX);
    }

    $diagnostics[$name]['unconfirmed'] = $result === null;
    $diagnostics[$name]['refresh'] = ($changed ? 'Installation oder Version geändert · ' : '')
        . ($result !== null ? cacheSummary($result) : 'Suche ohne verwertbares Ergebnis');
    if ($result !== null) {
        saveCheckedUpdates($name, $result, true);
        update_option($option, $now, false);
        $diagnostics[$name]['used_check'] = 'active';
        return $result;
    }
    return $cache;
}

function inventory(?array &$storedGroups = null, array &$diagnostics = []): array
{
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $version = wp_get_wp_version();
    $core = updateCache('update_core', $storedGroups, $diagnostics);
    $plugins = updateCache('update_plugins', $storedGroups, $diagnostics);
    $themes = updateCache('update_themes', $storedGroups, $diagnostics);
    $installedPlugins = get_plugins();
    $installedThemes = wp_get_themes();
    $activeTheme = get_stylesheet();
    $pluginRows = static function (mixed $cache) use ($installedPlugins): array {
        $rows = [];
        foreach ($installedPlugins as $file => $plugin) {
            $rows[] = extension($file, 'plugin', (string) $plugin['Name'], plainText($plugin['Version']), is_plugin_active($file), $cache);
        }
        return $rows;
    };
    $themeRows = static function (mixed $cache) use ($installedThemes, $activeTheme): array {
        $rows = [];
        foreach ($installedThemes as $slug => $theme) {
            $rows[] = extension($slug, 'theme', (string) $theme->get('Name'), plainText($theme->get('Version')), $slug === $activeTheme, $cache);
        }
        return $rows;
    };
    [$latest, $available] = coreUpdate($version, $core);
    $pluginInventory = $pluginRows($plugins);
    $themeInventory = $themeRows($themes);
    if ($storedGroups !== null && !wp_installing() && !wp_doing_cron()) {
        $deadline = hrtime(true) + 6_000_000_000;
        $newCore = refreshUpdateCache('update_core', static fn() => wp_version_check([], true), $core, [$available], $deadline, $diagnostics);
        $newPlugins = refreshUpdateCache('update_plugins', 'wp_update_plugins', $plugins,
            array_column($pluginInventory, 'update_available'), $deadline, $diagnostics,
            installedVersionsChanged($plugins, array_map(static fn($plugin) => $plugin['Version'], $installedPlugins)));
        $newThemes = refreshUpdateCache('update_themes', 'wp_update_themes', $themes,
            array_column($themeInventory, 'update_available'), $deadline, $diagnostics,
            installedVersionsChanged($themes, array_map(static fn($theme) => $theme->get('Version'), $installedThemes)));
        if ($newCore !== $core) {
            [$latest, $available] = coreUpdate($version, $newCore);
            $core = $newCore;
        }
        if ($newPlugins !== $plugins) {
            $pluginInventory = $pluginRows($newPlugins);
            $plugins = $newPlugins;
        }
        if ($newThemes !== $themes) {
            $themeInventory = $themeRows($newThemes);
            $themes = $newThemes;
        }
    }
    if (!empty($diagnostics['update_core']['unconfirmed']) && $available === false) {
        [$latest, $available] = [null, null];
    }
    $extensions = array_merge($pluginInventory, $themeInventory);
    foreach ($extensions as &$row) {
        $group = $row['type'] === 'theme' ? 'update_themes' : 'update_plugins';
        if (!empty($diagnostics[$group]['unconfirmed'])) {
            if ($row['update_available'] === false) {
                $row['latest_version'] = $row['update_available'] = null;
            }
            unset($row['update_check']);
        }
    }
    unset($row);
    return [
        'api_version' => API_VERSION, 'connector_version' => VERSION, 'collected_at' => utc(time()),
        'cms' => ['type' => 'wordpress', 'version' => $version, 'latest_version' => $latest, 'update_available' => $available],
        'system' => ['php_version' => PHP_VERSION], 'extensions' => $extensions,
        'update_cache' => ['core_checked_at' => utc((int) ($core->last_checked ?? 0)),
            'extensions_checked_at' => utc((int) ($plugins->last_checked ?? 0)),
            'themes_checked_at' => utc((int) ($themes->last_checked ?? 0))],
    ];
}

function captureAdminUpdates(): int
{
    $inventory = inventory();
    $offers = [];
    foreach ($inventory['extensions'] as $row) {
        if ($row['update_available'] === true && $row['version'] !== null) {
            $offers[$row['type'] . ':' . $row['id']] = [
                'version' => $row['version'], 'latest_version' => $row['latest_version'],
            ];
        }
    }
    $core = $inventory['cms']['update_available'] === true ? $inventory['cms'] : null;
    update_option(ADMIN_UPDATES, [
        'captured_at' => time(), 'cms' => $core, 'extensions' => $offers,
        'update_cache' => $inventory['update_cache'],
    ], false);
    return count($offers) + (int) ($core !== null);
}

function withAdminUpdates(array $inventory, array $saved, int $now, array &$adminOffers): array
{
    $age = $now - (int) ($saved['captured_at'] ?? 0);
    if ($age < 0 || $age > DAY_IN_SECONDS) {
        return $inventory;
    }
    $merge = static function (array $current, ?array $offer, string $category) use (&$inventory, &$adminOffers, $saved): array {
        if ($current['update_available'] !== null || $offer === null || $current['version'] !== $offer['version']) {
            return $current;
        }
        $checked = $inventory['update_cache'][$category];
        if ($checked !== null && strtotime($checked) > (int) $saved['captured_at']) {
            return $current;
        }
        $inventory['update_cache'][$category] ??= $saved['update_cache'][$category] ?? null;
        $adminOffers[] = [
            'type' => $current['type'], 'name' => $current['name'] ?? 'WordPress',
            'version' => $current['version'], 'latest_version' => $offer['latest_version'],
        ];
        return array_replace($current, ['latest_version' => $offer['latest_version'], 'update_available' => true]);
    };
    $inventory['cms'] = $merge($inventory['cms'], $saved['cms'] ?? null, 'core_checked_at');
    foreach ($inventory['extensions'] as &$row) {
        $category = $row['type'] === 'theme' ? 'themes_checked_at' : 'extensions_checked_at';
        $row = $merge($row, $saved['extensions'][$row['type'] . ':' . $row['id']] ?? null, $category);
    }
    unset($row);
    return $inventory;
}

function status(): WP_REST_Response
{
    $now = time();
    $storedGroups = [];
    $diagnostics = [];
    $adminOffers = [];
    $inventory = withAdminUpdates(inventory($storedGroups, $diagnostics), (array) get_option(ADMIN_UPDATES, []), $now, $adminOffers);
    $reported = ['update_core' => [$inventory['cms']['update_available']], 'update_plugins' => [], 'update_themes' => []];
    foreach ($inventory['extensions'] as $row) {
        $reported[$row['type'] === 'theme' ? 'update_themes' : 'update_plugins'][] = $row['update_available'];
    }
    foreach ($reported as $name => $statuses) {
        $counts = [0, 0, 0];
        foreach ($statuses as $available) {
            ++$counts[match ($available) { true => 0, false => 1, null => 2 }];
        }
        $diagnostics[$name]['reported'] = sprintf('Updates: %d · Aktuell: %d · Unbekannt: %d', ...$counts);
    }
    $sources = [];
    $storedGroups = array_filter($storedGroups, static fn(string $name): bool => empty($diagnostics[$name]['used_check']));
    if ($storedGroups) {
        $labels = ['update_core' => 'CMS', 'update_plugins' => 'Plugins', 'update_themes' => 'Themes'];
        $sources[] = 'Gespeicherter WordPress-Cache (' . implode(', ', array_intersect_key($labels, array_flip($storedGroups))) . ')';
    }
    $confirmed = array_filter($diagnostics, static fn(array $group): bool => empty($group['unconfirmed']));
    $checks = array_column($confirmed, 'used_check');
    if (count($confirmed) !== count($diagnostics)) {
        $sources[] = 'Gespeicherter Prüfstand ohne erneute Bestätigung';
    }
    if (in_array('active', $checks, true)) {
        $sources[] = 'Aktive WordPress-Update-Suche';
    }
    if (in_array('background', $checks, true)) {
        $sources[] = 'WordPress-Hintergrundprüfung';
    }
    if ($adminOffers) {
        $sources[] = 'Admin-Kopie';
    }
    $source = $sources ? implode(' · ', $sources) : 'Regulärer WordPress-Cache';
    update_option(LAST_UPDATE_SOURCE, $source, false);
    update_option(LAST_UPDATE_DIAGNOSTICS, [
        'at' => utc($now), 'source' => $source, 'groups' => $diagnostics, 'admin_offers' => $adminOffers,
    ], false);
    // Keep this separate from credential state so a read cannot overwrite a rotation.
    if ((int) get_option(LAST_ACCESS, 0) < $now - 60) {
        update_option(LAST_ACCESS, $now, false);
    }
    return new WP_REST_Response($inventory);
}

function adminPage(): void
{
    if (!current_user_can('manage_options')) {
        wp_die('Keine Berechtigung.', '', ['response' => 403]);
    }
    nocache_headers();
    $plain = null;
    $updateCount = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_admin_referer('cmsmanager_connector_manage');
        $action = isset($_POST['cmsmanager_action']) && is_string($_POST['cmsmanager_action'])
            ? sanitize_key(wp_unslash($_POST['cmsmanager_action'])) : '';
        if ($action === 'capture_updates') {
            $updateCount = captureAdminUpdates();
        } elseif (in_array($action, ['rotate', 'revoke', 'enable', 'disable'], true)) {
            $plain = $action === 'rotate' ? newToken() : null;
            if (!changeSettings($action, $plain)) {
                wp_die('Die Einstellungen konnten nicht gespeichert werden. Bitte versuche es erneut.', '', ['response' => 503]);
            }
        } else {
            wp_die('Unbekannte Aktion.', '', ['response' => 400]);
        }
    }
    $settings = settings();
    $enabled = (bool) ($settings['enabled'] ?? false);
    $diagnostics = (array) get_option(LAST_UPDATE_DIAGNOSTICS, []);
    $source = $diagnostics['source'] ?? (string) get_option(LAST_UPDATE_SOURCE, 'Noch nicht erfasst');
    ?>
    <div class="wrap">
        <h1>CMSManager Connector</h1>
        <p>Connector <?php echo esc_html(VERSION); ?> · API v1 · <?php echo $enabled ? 'Aktiv' : 'Deaktiviert'; ?></p>
        <p>Endpunkt <code><?php echo esc_html(set_url_scheme(rest_url(ltrim(ROUTE, '/')), 'https')); ?></code></p>
        <p>Letzter erfolgreicher Zugriff <code><?php echo esc_html(utc((int) get_option(LAST_ACCESS, 0)) ?? 'Keiner'); ?></code></p>
        <p>Update-Quelle der letzten Abfrage <code><?php echo esc_html($source); ?></code></p>
        <?php if (!empty($diagnostics['groups'])) : ?>
            <details>
                <summary>Cache-Diagnose der letzten Abfrage · <?php echo esc_html($diagnostics['at']); ?></summary>
                <table class="widefat striped">
                    <thead><tr><th>Update-Daten</th><th>WordPress-Transient</th><th>Objekt-Cache</th><th>Site-Option</th><th>Übernommene Prüfung</th><th>Aktive Suche</th><th>An CMSManager gemeldet</th></tr></thead>
                    <tbody>
                        <?php foreach (['update_core' => 'CMS', 'update_plugins' => 'Plugins', 'update_themes' => 'Themes'] as $name => $label) : ?>
                            <tr>
                                <th scope="row"><?php echo esc_html($label); ?></th>
                                <?php foreach (['transient', 'object', 'option', 'check', 'refresh'] as $source) : ?>
                                    <td><?php echo esc_html($diagnostics['groups'][$name][$source] ?? 'Nicht geprüft'); ?></td>
                                <?php endforeach; ?>
                                <td><?php echo esc_html($diagnostics['groups'][$name]['reported'] ?? 'Nicht erfasst'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (!empty($diagnostics['admin_offers'])) : ?>
                    <h2>Aus der Admin-Kopie ergänzte Angebote</h2>
                    <ul>
                        <?php foreach ($diagnostics['admin_offers'] as $offer) : ?>
                            <?php $type = ['wordpress' => 'CMS', 'plugin' => 'Plugin', 'theme' => 'Theme'][$offer['type']]; ?>
                            <li><?php echo esc_html(sprintf('%s · %s · %s → %s', $type, $offer['name'], $offer['version'], $offer['latest_version'])); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </details>
        <?php endif; ?>
        <?php if ($updateCount !== null) : ?>
            <p><?php echo esc_html($updateCount === 0 ? 'Der WordPress-Adminbereich lieferte dem Connector keine Update-Angebote.' : sprintf('%d Update-Angebote für CMSManager übernommen.', $updateCount)); ?></p>
        <?php endif; ?>
        <?php if ($plain !== null) : ?>
            <p>Dieses Token wird einmal angezeigt. Kopiere es nach CMSManager.</p>
            <p><code><?php echo esc_html($plain); ?></code></p>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('options-general.php?page=cmsmanager-connector')); ?>">
            <?php wp_nonce_field('cmsmanager_connector_manage'); ?>
            <button class="button button-primary" name="cmsmanager_action" value="rotate" type="submit"><?php echo empty($settings['hash']) ? 'Token erzeugen' : 'Token ersetzen'; ?></button>
            <?php if (!empty($settings['hash'])) : ?>
                <button class="button" name="cmsmanager_action" value="revoke" type="submit">Token widerrufen</button>
            <?php endif; ?>
            <button class="button" name="cmsmanager_action" value="<?php echo $enabled ? 'disable' : 'enable'; ?>" type="submit"><?php echo $enabled ? 'Deaktivieren' : 'Aktivieren'; ?></button>
            <button class="button" name="cmsmanager_action" value="capture_updates" type="submit">Update-Daten übernehmen</button>
        </form>
    </div>
    <?php
}
