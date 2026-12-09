<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace CMSManager\WordPress;

defined('ABSPATH') || exit;

const SETTINGS = 'cmsmanager_connector_settings';
const LAST_ACCESS = 'cmsmanager_connector_last_access';
const ADMIN_UPDATES = 'cmsmanager_connector_admin_updates';
const LAST_UPDATE_SOURCE = 'cmsmanager_connector_last_update_source';
const LAST_UPDATE_DIAGNOSTICS = 'cmsmanager_connector_last_update_diagnostics';
const CHECKED_UPDATES_PREFIX = 'cmsmanager_connector_checked_';
const REFRESH_ATTEMPT_PREFIX = 'cmsmanager_connector_refresh_';
const UPDATE_CACHE = 'cmsmanager_connector_release_metadata';
const UPDATE_RETRY = 'cmsmanager_connector_release_retry';

function rateSecret(): string
{
    return wp_salt('auth') . ':' . get_current_blog_id();
}

function ownPluginFile(): string
{
    return plugin_basename(__DIR__ . '/cmsmanager-connector.php');
}

function clearReleaseCache(bool $uninstall = false): void
{
    $plugin = ownPluginFile();
    $fields = $uninstall ? ['response', 'no_update', 'checked'] : ['response', 'no_update'];
    $removeEntries = static function (mixed $updates) use ($plugin, $fields): bool {
        $changed = false;
        foreach ($fields as $field) {
            if (isset($updates->{$field}[$plugin])) {
                unset($updates->{$field}[$plugin]);
                $changed = true;
            }
        }
        return $changed;
    };
    $updates = get_site_transient('update_plugins');
    if ($removeEntries($updates)) {
        set_site_transient('update_plugins', $updates);
    }
    foreach ([UPDATE_CACHE, UPDATE_RETRY] as $transient) {
        delete_site_transient($transient);
    }

    if ($uninstall && wp_using_ext_object_cache()) {
        // A persistent cache can hide values left in the database before it was enabled.
        $stored = get_site_option('_site_transient_update_plugins');
        if ($removeEntries($stored)) {
            update_site_option('_site_transient_update_plugins', $stored);
        }
        foreach ([UPDATE_CACHE, UPDATE_RETRY] as $transient) {
            delete_site_option('_site_transient_' . $transient);
            delete_site_option('_site_transient_timeout_' . $transient);
        }
    }
}
