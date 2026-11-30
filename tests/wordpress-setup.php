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
