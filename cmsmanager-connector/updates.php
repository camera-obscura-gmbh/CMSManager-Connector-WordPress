<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace CMSManager\WordPress;

use WP_Error;

defined('ABSPATH') || exit;

const UPDATE_REPO = 'https://github.com/camera-obscura-gmbh/CMSManager-Connector-WordPress';
const UPDATE_FEED = UPDATE_REPO . '/releases/latest/download/update.json';
const UPDATE_CACHE = 'cmsmanager_connector_release_metadata';
const UPDATE_RETRY = 'cmsmanager_connector_release_retry';
const UPDATE_SLUG = 'cmsmanager-connector';

function releasePackage(string $version): string
{
    return UPDATE_REPO . '/releases/download/v' . $version . '/cmsmanager-wordpress-' . $version . '.zip';
}

/** Follow only the two GitHub release redirects, without forwarding identifying headers. */
function releaseGet(string $url, int $maxBytes): string|WP_Error
{
    for ($hop = 0; $hop < 3; $hop++) {
        $response = wp_safe_remote_get($url, [
            'user-agent' => 'CMSManager-Connector',
            'headers' => ['Accept' => 'application/octet-stream'],
            'redirection' => 0,
            'limit_response_size' => $maxBytes + 1,
            'timeout' => 5,
        ]);
        if (is_wp_error($response)) {
            return $response;
        }
        $status = wp_remote_retrieve_response_code($response);
        if ($status === 200) {
            $body = wp_remote_retrieve_body($response);
            if ($body !== '' && strlen($body) <= $maxBytes) {
                return $body;
            }
            break;
        }
        if (!in_array($status, [301, 302, 303, 307, 308], true)) {
            break;
        }
        $location = wp_remote_retrieve_header($response, 'location');
        if (!is_string($location) || preg_match('/[\x00-\x20\x7f\\\\]/', $location)) {
            break;
        }
        $next = wp_parse_url($location);
        if (!is_array($next) || ($next['scheme'] ?? '') !== 'https'
            || isset($next['user']) || isset($next['pass']) || isset($next['port']) || isset($next['fragment'])) {
            break;
        }
        $host = $next['host'] ?? '';
        $path = $next['path'] ?? '';
        $feedRedirect = $url === UPDATE_FEED && $host === 'github.com' && !isset($next['query'])
            && preg_match('~^' . preg_quote(wp_parse_url(UPDATE_REPO, PHP_URL_PATH), '~')
                . '/releases/download/v[0-9]+\.[0-9]+\.[0-9]+/update\.json$~D', $path);
        $assetRedirect = $host === 'release-assets.githubusercontent.com'
            && str_starts_with($path, '/github-production-release-asset/');
        if (!$feedRedirect && !$assetRedirect) {
            break;
        }
        $url = $location;
    }
    return new WP_Error('cmsmanager_release_unavailable', 'Die CMSManager-Update-Datei konnte nicht sicher geladen werden.');
}

function validateRelease(mixed $release): ?array
{
    if (!is_array($release) || ($release['schema'] ?? null) !== 1) {
        return null;
    }
    foreach (['version', 'requires', 'requires_php', 'tested'] as $key) {
        if (!is_string($release[$key] ?? null) || !preg_match('/^[0-9]{1,6}\.[0-9]{1,6}(?:\.[0-9]{1,6})?$/D', $release[$key])) {
            return null;
        }
    }
    if (substr_count($release['version'], '.') !== 2 || !is_string($release['sha256'] ?? null)
        || !preg_match('/^[a-f0-9]{64}$/D', $release['sha256'])
        || ($release['package'] ?? null) !== releasePackage($release['version'])) {
        return null;
    }
    return $release;
}

function releaseMetadata(): ?array
{
    $cached = validateRelease(get_site_transient(UPDATE_CACHE));
    if ($cached !== null || get_site_transient(UPDATE_RETRY)) {
        return $cached;
    }
    set_site_transient(UPDATE_RETRY, 1, 5 * MINUTE_IN_SECONDS);
    $response = releaseGet(UPDATE_FEED, 16 * 1024);
    $release = is_wp_error($response) ? null : validateRelease(json_decode($response, true, 16));
    if ($release !== null) {
        set_site_transient(UPDATE_CACHE, $release, 6 * HOUR_IN_SECONDS);
    }
    return $release;
}

function ownPluginFile(): string
{
    return plugin_basename(__DIR__ . '/cmsmanager-connector.php');
}

add_filter('update_plugins_github.com', static function ($offer, array $plugin, string $file) {
    if ($file !== ownPluginFile() || ($plugin['UpdateURI'] ?? '') !== UPDATE_REPO) {
        return $offer;
    }
    $release = releaseMetadata();
    if ($release === null) {
        return false;
    }
    return [
        'slug' => UPDATE_SLUG,
        'version' => $release['version'],
        'requires' => $release['requires'],
        'requires_php' => $release['requires_php'],
        'tested' => $release['tested'],
        'url' => UPDATE_REPO . '/releases/tag/v' . $release['version'],
        'package' => $release['package'],
    ];
}, 10, 3);

add_filter('plugins_api', static function ($result, string $action, $args) {
    if ($action !== 'plugin_information' || ($args->slug ?? '') !== UPDATE_SLUG) {
        return $result;
    }
    $release = releaseMetadata();
    if ($release === null) {
        return new WP_Error('cmsmanager_release_unavailable', 'Die CMSManager-Update-Informationen sind vorübergehend nicht verfügbar.');
    }
    return (object) [
        'name' => 'CMSManager Connector',
        'slug' => UPDATE_SLUG,
        'version' => $release['version'],
        'requires' => $release['requires'],
        'requires_php' => $release['requires_php'],
        'tested' => $release['tested'],
        'homepage' => UPDATE_REPO,
        'external' => true,
        'sections' => ['description' => 'Liest die CMS- und Erweiterungsdaten für CMSManager.'],
    ];
}, 10, 3);

add_filter('upgrader_pre_download', static function ($result, string $package, $upgrader, array $context) {
    if (($context['plugin'] ?? '') !== ownPluginFile() && !str_starts_with($package, UPDATE_REPO . '/releases/download/')) {
        return $result;
    }
    $release = releaseMetadata();
    if ($release === null || $package !== $release['package']) {
        return new WP_Error('cmsmanager_release_unavailable', 'Bitte prüfe erneut auf CMSManager-Updates.');
    }
    $body = releaseGet($package, 2 * 1024 * 1024);
    if (is_wp_error($body)) {
        return $body;
    }
    if (!hash_equals($release['sha256'], hash('sha256', $body))) {
        return new WP_Error('cmsmanager_release_checksum', 'Die Prüfsumme des CMSManager-Updates stimmt nicht.');
    }
    $file = wp_tempnam(basename($package));
    if (!$file || file_put_contents($file, $body) !== strlen($body)) {
        if ($file) {
            wp_delete_file($file);
        }
        return new WP_Error('cmsmanager_release_file', 'Die CMSManager-Update-Datei konnte nicht gespeichert werden.');
    }
    return $file;
}, 10, 4);
