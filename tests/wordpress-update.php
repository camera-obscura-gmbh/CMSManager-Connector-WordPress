<?php
declare(strict_types=1);

use function CMSManager\WordPress\ownPluginFile;
use function CMSManager\WordPress\releaseGet;
use function CMSManager\WordPress\validateRelease;
use const CMSManager\WordPress\UPDATE_CACHE;
use const CMSManager\WordPress\UPDATE_FEED;
use const CMSManager\WordPress\UPDATE_REPO;
use const CMSManager\WordPress\UPDATE_RETRY;

define('FS_METHOD', 'direct');
require getcwd() . '/wp-load.php';
require ABSPATH . 'wp-admin/includes/admin.php';
require ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';

function check(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

$metadata = json_decode(file_get_contents($argv[1] . '/update.json'), true, flags: JSON_THROW_ON_ERROR);
$zip = file_get_contents($argv[1] . '/' . basename($metadata['package']));
$feedTag = UPDATE_REPO . '/releases/download/v' . $metadata['version'] . '/update.json';
$asset = 'https://release-assets.githubusercontent.com/github-production-release-asset/1/example';
$redirect = $feedTag;
$failure = false;
$badZip = false;
$requests = [];
add_filter('pre_http_request', static function ($pre, array $args, string $url) use (
    $metadata, $zip, $feedTag, $asset, &$redirect, &$requests, &$failure, &$badZip
) {
    $reply = static fn(int $code, string $body = '', array $headers = []) => [
        'response' => ['code' => $code], 'headers' => $headers, 'body' => $body,
    ];
    if (str_starts_with($url, 'https://api.wordpress.org/plugins/update-check/')) {
        return $reply(200, '{"plugins":{},"no_update":{},"translations":[]}');
    }
    if ($url !== UPDATE_FEED && $url !== $feedTag && $url !== $metadata['package'] && $url !== $asset) {
        return new WP_Error('synthetic_block', 'Unexpected fixture HTTP request');
    }
    $requests[] = $url;
    check($args['user-agent'] === 'CMSManager-Connector' && $args['redirection'] === 0, 'Identifying user agent or automatic redirect');
    check(!$args['cookies'] && !$args['body'] && array_keys($args['headers']) === ['Accept'], 'Unexpected outbound request data');
    return match ($url) {
        UPDATE_FEED => $failure ? $reply(503) : $reply(302, '', ['location' => $redirect]),
        $feedTag => $reply(200, json_encode($metadata)),
        $metadata['package'] => $reply(302, '', ['location' => $asset]),
        $asset => $reply(200, $badZip ? $zip . 'modified' : $zip),
    };
}, PHP_INT_MAX, 3);

$plugin = ownPluginFile();
$headers = get_plugin_data(WP_PLUGIN_DIR . '/' . $plugin, false, false);
check(version_compare($headers['Version'], $metadata['version'], '<'), 'The fixture is not older than the update');
check(validateRelease(array_replace($metadata, ['package' => 'https://example.test/other.zip'])) === null, 'Foreign package accepted');
foreach (['http://github.com/x', 'https://github.com.example.test/x', 'https://github.com/other/releases/download/v1/update.json'] as $redirect) {
    check(is_wp_error(releaseGet(UPDATE_FEED, 16 * 1024)), 'Untrusted redirect accepted');
}
$redirect = $feedTag;
delete_site_transient(UPDATE_CACHE);
delete_site_transient(UPDATE_RETRY);
$failure = true;
$before = count($requests);
check(apply_filters('update_plugins_github.com', false, $headers, $plugin) === false, 'An outage was reported as a successful check');
check(apply_filters('update_plugins_github.com', false, $headers, $plugin) === false && count($requests) === $before + 1, 'No backoff after an outage');
$failure = false;
delete_site_transient(UPDATE_RETRY);

delete_site_transient('update_plugins');
wp_update_plugins();
$offer = get_site_transient('update_plugins')->response[$plugin] ?? null;
check($offer?->new_version === $metadata['version'] && $offer->package === $metadata['package'], 'WordPress did not discover the release');
check(!isset($offer->autoupdate), 'The plugin overrides the administrator automatic update setting');
$details = static fn() => apply_filters('plugins_api', false, 'plugin_information', (object) ['slug' => $offer->slug]);
$history = $details()->sections['changelog'];
check(substr_count($metadata['changelog'], '## ') === 5 && substr_count($history, '<h4>') === 5
    && str_contains($history, '<h4>' . $metadata['version'] . '</h4>')
    && !str_contains($history, 'Installed fixture'), 'The offered changelog was not shown before installation');
$legacy = $metadata;
unset($legacy['changelog']);
foreach ([$legacy, ['changelog' => []] + $legacy, ['changelog' => "## 0.0.2\n- Wrong version"] + $legacy] as $feed) {
    set_site_transient(UPDATE_CACHE, $feed);
    $info = $details();
    check($info->version === $metadata['version'] && str_contains($info->sections['changelog'], 'Installed fixture'),
        'Missing or invalid history should preserve the offer and show the installed changelog');
}
set_site_transient(UPDATE_CACHE, $metadata);
$automatic = new WP_Automatic_Updater();
update_site_option('auto_update_plugins', []);
check(!$automatic->should_update('plugin', $offer, WP_PLUGIN_DIR), 'Automatic updates were enabled without consent');
update_site_option('auto_update_plugins', [$plugin]);
check($automatic->should_update('plugin', $offer, WP_PLUGIN_DIR), 'The WordPress automatic update setting was ignored');
$cachedRequests = count($requests);
apply_filters('update_plugins_github.com', false, $headers, $plugin);
check(count($requests) === $cachedRequests, 'The release metadata was not cached');
check(apply_filters('update_plugins_github.com', 'other', $headers, 'another/another.php') === 'other', 'Another plugin was affected');

$badZip = true;
$invalid = apply_filters('upgrader_pre_download', false, $offer->package, null, ['plugin' => $plugin]);
check(is_wp_error($invalid) && $invalid->get_error_code() === 'cmsmanager_release_checksum', 'An altered ZIP was accepted');
$badZip = false;
$settings = get_option('cmsmanager_connector_settings');
$core = get_site_transient('update_core');
if (is_object($core)) {
    $core->version_checked = wp_get_wp_version();
    set_site_transient('update_core', $core);
}
$upgrader = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());
$result = $upgrader->bulk_upgrade([$plugin]);
check(is_array($result[$plugin] ?? null), 'Native WordPress upgrade did not succeed: ' . print_r($upgrader->skin->get_errors()->get_error_messages(), true));
check(get_plugin_data(WP_PLUGIN_DIR . '/' . $plugin, false, false)['Version'] === $metadata['version'], 'The expected version was not installed');
check(is_plugin_active($plugin) && get_option('cmsmanager_connector_settings') === $settings, 'The activation state or saved token changed');

// Keep the fixture plugin active for the subsequent REST check.
$other = 'another/another.php';
$otherOffer = (object) ['new_version' => '2.0.0'];
set_site_transient('update_plugins', (object) [
    'last_checked' => time(),
    'response' => [$plugin => $offer, $other => $otherOffer],
    'no_update' => [$plugin => $offer, $other => $otherOffer],
]);
set_site_transient(UPDATE_CACHE, $metadata);
set_site_transient(UPDATE_RETRY, 1, MINUTE_IN_SECONDS);
deactivate_plugins($plugin);
$cached = get_site_transient('update_plugins');
check(!isset($cached->response[$plugin]) && !isset($cached->no_update[$plugin]), 'Deactivation left a cached Connector offer');
check(($cached->response[$other] ?? null) == $otherOffer && ($cached->no_update[$other] ?? null) == $otherOffer,
    'Deactivation changed the cached state of another plugin');
check(get_site_transient(UPDATE_CACHE) === false && get_site_transient(UPDATE_RETRY) === false,
    'Deactivation left the Connector release metadata cache');
check(activate_plugin($plugin) === null, 'The Connector could not be reactivated after the deactivation check');
echo "Native WordPress discovery, cache, source checks, ZIP validation and upgrade passed.\n";
