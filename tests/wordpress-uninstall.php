<?php
declare(strict_types=1);

use function CMSManager\ConnectorV1\rateDirectory;
use function CMSManager\WordPress\rateSecret;

$_SERVER['HTTP_HOST'] = 'connector.example.test';
$_SERVER['REQUEST_URI'] = '/';
$mode = $argv[1] ?? '';
if ($mode === 'prepare-network') {
    define('WP_INSTALLING_NETWORK', true);
}
require 'wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

function expect(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

if ($mode === 'prepare-network') {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    foreach ($wpdb->tables('ms_global') as $table => $prefixedTable) {
        $wpdb->$table = $prefixedTable;
    }
    install_network();
    expect(populate_network(1, 'connector.example.test', 'sandbox@example.test', 'Connector fixture') === true,
        'Could not create the fixture network');
    expect((int) $wpdb->get_var("SELECT site_id FROM $wpdb->blogs WHERE blog_id = 1") === 1,
        'The primary site was not registered in the fixture network');
    $defines = <<<'PHP'
define('MULTISITE', true);
define('SUBDOMAIN_INSTALL', false);
define('DOMAIN_CURRENT_SITE', 'connector.example.test');
define('PATH_CURRENT_SITE', '/');
define('SITE_ID_CURRENT_SITE', 1);
define('BLOG_ID_CURRENT_SITE', 1);
PHP;
    $config = file_get_contents('wp-config.php');
    $config = str_replace("require_once __DIR__", $defines . "\nrequire_once __DIR__", $config, $changed);
    expect($changed === 1 && file_put_contents('wp-config.php', $config) !== false, 'Could not enable Multisite in the fixture');
    return;
}

expect(is_multisite() === ($mode === 'multisite'), 'WordPress booted in the wrong site mode');
$plugin = 'cmsmanager-connector/cmsmanager-connector.php';
expect(activate_plugin($plugin, '', is_multisite(), true) === null, 'Could not activate the test connector');

$sites = [get_current_blog_id()];
if (is_multisite()) {
    $subsite = wp_insert_site(['domain' => 'connector.example.test', 'path' => '/secondary/', 'network_id' => 1]);
    expect(is_int($subsite), 'Could not create the test subsite');
    $sites[] = $subsite;
}
$options = [
    'cmsmanager_connector_settings' => ['enabled' => true, 'hash' => hash('sha256', random_bytes(32))],
    'cmsmanager_connector_last_access' => time(),
    'cmsmanager_connector_admin_updates' => ['fixture'],
    'cmsmanager_connector_last_update_source' => 'fixture',
    'cmsmanager_connector_last_update_diagnostics' => ['fixture'],
];
foreach (['update_core', 'update_plugins', 'update_themes'] as $name) {
    $options['cmsmanager_connector_checked_' . $name] = ['fixture'];
    $options['cmsmanager_connector_refresh_' . $name] = time();
}
$directories = [];
$eachSite = static function (callable $check) use ($sites): void {
    foreach ($sites as $site) {
        if (!is_multisite()) {
            $check();
            return;
        }
        switch_to_blog($site);
        try {
            $check();
        } finally {
            restore_current_blog();
        }
    }
};
$eachSite(static function () use ($options, &$directories): void {
    foreach ($options as $name => $value) {
        update_option($name, $value);
    }
    update_option('cmsmanager_connector_unrelated_fixture', 'keep');
    $directories[] = rateDirectory(rateSecret());
});
$directories[] = rateDirectory(wp_salt('auth'));
foreach ($directories as $directory) {
    expect(is_string($directory) && touch($directory . '/ab'), 'Could not seed the temporary rate state');
}
set_site_transient('cmsmanager_connector_release_metadata', ['fixture'], 3600);
set_site_transient('cmsmanager_connector_release_retry', 1, 3600);
set_site_transient('update_core', (object) ['last_checked' => 123]);
set_site_transient('update_themes', (object) ['last_checked' => 456]);
$updates = (object) [
    'response' => [$plugin => (object) ['new_version' => '99.0.0'], 'other/other.php' => (object) ['new_version' => '99.1.0']],
    'no_update' => [$plugin => (object) ['new_version' => '1.0.0'], 'other/other.php' => (object) ['new_version' => '1.0.0']],
    'checked' => [$plugin => '1.0.0', 'other/other.php' => '1.0.0'],
];
set_site_transient('update_plugins', $updates);

deactivate_plugins($plugin, false, is_multisite());
$eachSite(static function () use ($options): void {
    expect(get_option('cmsmanager_connector_settings') === $options['cmsmanager_connector_settings'], 'Deactivation removed settings');
    expect(get_option('cmsmanager_connector_last_update_diagnostics') === ['fixture'], 'Deactivation removed diagnostics');
});
// Uninstall must also work if the update cache was repopulated after deactivation.
set_site_transient('update_plugins', $updates);
set_site_transient('cmsmanager_connector_release_metadata', ['fixture'], 3600);
set_site_transient('cmsmanager_connector_release_retry', 1, 3600);
if (is_multisite()) {
    wp_using_ext_object_cache(true);
    set_site_transient('update_plugins', clone $updates);
    set_site_transient('cmsmanager_connector_release_metadata', ['object-cache fixture'], 3600);
    set_site_transient('cmsmanager_connector_release_retry', 1, 3600);
}
$initialSite = get_current_blog_id();
expect(uninstall_plugin($plugin) === true, 'WordPress did not invoke the uninstall file');
expect(get_current_blog_id() === $initialSite, 'Uninstall did not restore the site context');
$eachSite(static function () use ($options): void {
    foreach ($options as $name => $_) {
        expect(get_option($name) === false, 'Uninstall left a connector option: ' . $name);
    }
    expect(get_option('cmsmanager_connector_unrelated_fixture') === 'keep', 'Uninstall removed an unrelated option');
});
foreach ($directories as $directory) {
    expect(!is_dir($directory), 'Uninstall left the temporary rate state');
}
expect(get_site_transient('cmsmanager_connector_release_metadata') === false
    && get_site_transient('cmsmanager_connector_release_retry') === false, 'Uninstall left release transients');
$checkOffers = static function (): void {
    $remaining = get_site_transient('update_plugins');
    foreach (['response', 'no_update', 'checked'] as $field) {
        expect(array_keys($remaining->{$field}) === ['other/other.php'], 'Uninstall altered unrelated plugin check entries');
    }
};
$checkOffers();
if (is_multisite()) {
    wp_using_ext_object_cache(false);
    expect(get_site_transient('cmsmanager_connector_release_metadata') === false
        && get_site_transient('cmsmanager_connector_release_retry') === false, 'Uninstall left release transients in the database');
    $checkOffers();
}
expect(get_site_transient('update_core')->last_checked === 123
    && get_site_transient('update_themes')->last_checked === 456, 'Uninstall removed regular CMS caches');

echo 'WordPress uninstall passed (' . (is_multisite() ? 'Multisite' : 'single site') . ").\n";
