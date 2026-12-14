<?php
declare(strict_types=1);

$adminPassword = $argv[1];
$token = $argv[2];
define('WP_INSTALLING', true);
require 'wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_install('CMSManager fixture', 'sandbox', 'sandbox@example.test', false, '', $adminPassword);
$error = activate_plugin('cmsmanager-connector/cmsmanager-connector.php', '', false, true);
if (is_wp_error($error)) {
    throw new RuntimeException($error->get_error_message());
}
update_option('cmsmanager_connector_settings', ['enabled' => true, 'hash' => hash('sha256', $token)], false);

// Persist the synthetic update cache across the installer and the HTTP test processes.
wp_installing(false);
$now = time();
set_site_transient('update_core', (object) [
    'last_checked' => $now,
    'updates' => [(object) ['response' => 'upgrade', 'current' => '99.1.0']],
]);
set_site_transient('update_plugins', (object) [
    'last_checked' => $now,
    'checked' => array_map(static fn($plugin) => $plugin['Version'], get_plugins()),
    'response' => ['cmsmanager-connector/cmsmanager-connector.php' => (object) ['new_version' => '99.0.8']],
    'no_update' => [],
]);
$theme = get_stylesheet();
set_site_transient('update_themes', (object) [
    'last_checked' => $now,
    'response' => [$theme => ['new_version' => '99.2.0']],
]);
