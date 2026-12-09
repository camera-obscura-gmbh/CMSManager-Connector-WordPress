<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace CMSManager\WordPress;

use function CMSManager\ConnectorV1\rateDirectoryPath;

defined('ABSPATH') && defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/connector-v1.php';

$clearRateFiles = static function (string $secret): void {
    $directory = rateDirectoryPath($secret);
    if (is_link($directory) || !is_dir($directory)) {
        return;
    }
    foreach (@scandir($directory) ?: [] as $file) {
        if (preg_match('/^(?:[a-f0-9]{2}|authenticated|status-[0-3])$/D', $file)) {
            @unlink($directory . '/' . $file);
        }
    }
    @rmdir($directory);
};

$clearSite = static function () use ($clearRateFiles): void {
    foreach ([SETTINGS, LAST_ACCESS, ADMIN_UPDATES, LAST_UPDATE_SOURCE, LAST_UPDATE_DIAGNOSTICS] as $option) {
        delete_option($option);
    }
    foreach (['update_core', 'update_plugins', 'update_themes'] as $name) {
        delete_option(CHECKED_UPDATES_PREFIX . $name);
        delete_option(REFRESH_ATTEMPT_PREFIX . $name);
    }
    $clearRateFiles(rateSecret());
};

if (is_multisite()) {
    $batchSize = 100;
    for ($offset = 0; ; $offset += $batchSize) {
        $sites = get_sites([
            'network_id' => get_current_network_id(), 'fields' => 'ids',
            'number' => $batchSize, 'offset' => $offset,
        ]);
        foreach ($sites as $site) {
            switch_to_blog((int) $site);
            try {
                $clearSite();
            } finally {
                restore_current_blog();
            }
        }
        if (count($sites) < $batchSize) {
            break;
        }
    }
} else {
    $clearSite();
}

$clearRateFiles(wp_salt('auth')); // Rate files from versions before per-site buckets.
clearReleaseCache(true);
