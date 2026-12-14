<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace CMSManager\WordPress;

defined('ABSPATH') || exit;

add_filter('plugin_action_links_' . ownPluginFile(), static function (array $links): array {
    if (!current_user_can('manage_options')) {
        return $links;
    }
    return ['settings' => '<a href="' . esc_url(admin_url('options-general.php?page=cmsmanager-connector'))
        . '">Einstellungen</a>'] + $links;
});

add_filter('plugin_row_meta', static function (array $meta, string $file): array {
    if ($file !== ownPluginFile() || !current_user_can('install_plugins')) {
        return $meta;
    }
    $url = add_query_arg([
        'tab' => 'plugin-information', 'plugin' => UPDATE_SLUG, 'TB_iframe' => 'true',
        'width' => 600, 'height' => 550,
    ], self_admin_url('plugin-install.php'));
    $link = '<a class="thickbox open-plugin-details-modal" href="' . esc_url($url)
        . '" aria-label="Details zu CMSManager Connector anzeigen">Details anzeigen</a>';
    foreach ($meta as $index => $item) {
        if (str_contains($item, 'open-plugin-details-modal')) {
            $meta[$index] = $link;
            return $meta;
        }
    }
    $meta[] = $link;
    return $meta;
}, 10, 2);

function formatChangelog(mixed $markdown, string $version): string
{
    if (!is_string($markdown)) {
        return '';
    }
    $html = '';
    $count = 0;
    $hasChanges = false;
    foreach (explode("\n", $markdown) as $line) {
        $line = rtrim($line);
        if (str_starts_with($line, '## ')) {
            if ($count === 5) {
                break;
            }
            if (!preg_match('/^## ([0-9]+\.[0-9]+\.[0-9]+)(?: .*)?$/D', $line, $match)
                || ($count === 0 && $match[1] !== $version) || ($count > 0 && !$hasChanges)) {
                return '';
            }
            $count++;
            $hasChanges = false;
            $html .= '<h4>' . esc_html(substr($line, 3)) . '</h4>';
        } elseif ($count && str_starts_with($line, '- ')) {
            $hasChanges = true;
            $html .= '<p>' . esc_html(substr($line, 2)) . '</p>';
        }
    }
    return $hasChanges ? $html : '';
}

add_filter('plugins_api', static function ($result, string $action, $args) {
    if ($action !== 'plugin_information' || ($args->slug ?? '') !== UPDATE_SLUG) {
        return $result;
    }
    $plugin = get_file_data(__DIR__ . '/cmsmanager-connector.php', [
        'name' => 'Plugin Name', 'description' => 'Description', 'author' => 'Author',
        'author_url' => 'Author URI', 'license' => 'License', 'requires' => 'Requires at least',
        'requires_php' => 'Requires PHP', 'tested' => 'Tested up to',
    ]);
    $release = validateRelease(get_site_transient(UPDATE_CACHE));
    if ($release !== null && version_compare($release['version'], VERSION, '<=')) {
        $release = null;
    }
    $author = '<a href="' . esc_url($plugin['author_url']) . '">' . esc_html($plugin['author']) . '</a>';
    $releases = UPDATE_REPO . '/releases';
    $version = $release['version'] ?? VERSION;
    $requires = $release['requires'] ?? $plugin['requires'];
    $requiresPhp = $release['requires_php'] ?? $plugin['requires_php'];
    $tested = $release['tested'] ?? $plugin['tested'];

    $description = '<p>' . esc_html($plugin['description']) . '</p>'
        . '<p>Der Connector erfasst die WordPress- und PHP-Version, installierte Plugins und Themes sowie die von WordPress gemeldeten Updates.</p>'
        . '<h3>Lesende REST-API</h3><p>CMSManager ruft die Daten über <code>GET /wp-json/cmsmanager/v1/status</code>'
        . ' per HTTPS mit einem Bearer-Token ab. Der Endpunkt ermöglicht keine Installation oder Änderung von Erweiterungen.</p>'
        . '<h3>Version und Kompatibilität</h3><ul>'
        . '<li>Installierte Version ' . esc_html(VERSION) . '</li>'
        . ($release === null ? '' : '<li>Neueste Version ' . esc_html($version) . '</li>')
        . '<li>Autor ' . $author . '</li><li>Lizenz ' . esc_html($plugin['license']) . '</li>'
        . '<li>WordPress ab ' . esc_html($requires) . ', getestet bis ' . esc_html($tested)
        . ', PHP ab ' . esc_html($requiresPhp) . '</li>'
        . '<li>CMSManager-API v' . esc_html(API_VERSION) . '</li></ul>'
        . '<p><a href="' . esc_url(UPDATE_REPO) . '">GitHub-Repository</a> · <a href="'
        . esc_url($releases) . '">Releases</a></p>';
    $installation = '<ol><li>Lade das WordPress-ZIP unter <a href="' . esc_url($releases) . '">Releases</a> herunter.</li>'
        . '<li>Wähle in WordPress <strong>Plugins → Installieren → Plugin hochladen</strong> und aktiviere den Connector.</li>'
        . '<li>Öffne <strong>Einstellungen → CMSManager Connector</strong>, aktiviere dort den Zugriff und erzeuge ein Token.</li>'
        . '<li>Hinterlege die HTTPS-Adresse des Endpunkts und das Token in CMSManager.</li></ol>';
    $changelog = formatChangelog($release['changelog'] ?? null, $version);
    if ($changelog === '') {
        $changelog = formatChangelog(file_get_contents(__DIR__ . '/CHANGELOG.md'), VERSION);
    }

    return (object) [
        'name' => $plugin['name'], 'slug' => UPDATE_SLUG, 'version' => $version, 'author' => $author,
        'requires' => $requires, 'requires_php' => $requiresPhp, 'tested' => $tested,
        'homepage' => UPDATE_REPO, 'external' => true,
        'sections' => [
            'description' => $description, 'installation' => $installation,
            'changelog' => '<h3>Versionshistorie</h3>' . $changelog
                . '<p><a href="' . esc_url($releases) . '">Alle Releases auf GitHub</a></p>',
        ],
    ];
}, 10, 3);
