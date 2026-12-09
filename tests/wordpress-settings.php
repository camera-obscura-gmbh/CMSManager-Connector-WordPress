<?php
declare(strict_types=1);

use const CMSManager\WordPress\ADMIN_UPDATES;
use const CMSManager\WordPress\SETTINGS;
use function CMSManager\ConnectorV1\newToken;
use function CMSManager\ConnectorV1\tokenHash;
use function CMSManager\WordPress\adminPage;
use function CMSManager\WordPress\changeSettings;
use function CMSManager\WordPress\permission;
use function CMSManager\WordPress\settings;

require getcwd() . '/wp-load.php';

function expect(bool $success, string $message): void
{
    if (!$success) {
        throw new RuntimeException($message);
    }
}

// Commit a competing change after the first request has read its settings and before its SQL write.
function interleave(string $statement, callable $first, callable $competing): void
{
    global $wpdb;
    $ran = false;
    $interleave = static function (string $sql) use ($statement, $competing, $wpdb, &$interleave, &$ran): string {
        if (str_starts_with($sql, $statement) && str_contains($sql, $wpdb->options) && str_contains($sql, SETTINGS)) {
            remove_filter('query', $interleave);
            $ran = true;
            expect($competing(), 'Competing settings write failed');
        }
        return $sql;
    };
    add_filter('query', $interleave);
    try {
        expect($first() && $ran, 'Settings write did not retry after a competing change');
    } finally {
        remove_filter('query', $interleave);
    }
}

$initial = settings();
$rotated = newToken();
try {
    interleave('UPDATE', static fn() => changeSettings('disable', null), static fn() => changeSettings('rotate', $rotated));
    expect(settings() === ['enabled' => false, 'hash' => tokenHash($rotated)], 'Disabling replaced a newly rotated token');

    interleave('UPDATE', static fn() => changeSettings('enable', null), static fn() => changeSettings('revoke', null));
    wp_cache_set(SETTINGS, serialize($initial), 'options');
    expect(settings() === ['enabled' => true], 'Enabling restored a revoked token from storage or cache');
    $_SERVER['HTTPS'] = 'on';
    $request = new WP_REST_Request('GET');
    $request->set_header('Authorization', 'Bearer ' . $rotated);
    $rejected = permission($request);
    expect(is_wp_error($rejected) && $rejected->get_error_code() === 'invalid_token', 'A revoked token passed REST authorization');

    delete_option(SETTINGS);
    interleave('INSERT IGNORE', static fn() => changeSettings('rotate', $rotated), static fn() => changeSettings('disable', null));
    expect(settings() === ['enabled' => false, 'hash' => tokenHash($rotated)], 'First-time setup overwrote a competing change');
    expect(changeSettings('enable', null) && permission($request) === true, 'An enabled connector rejected the new token');

    wp_set_current_user(get_user_by('login', 'sandbox')->ID);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['cmsmanager_action' => 'capture_updates'];
    $_REQUEST['_wpnonce'] = wp_create_nonce('cmsmanager_connector_manage');
    $settingsWrites = 0;
    $observe = static function (string $sql) use (&$settingsWrites): string {
        if (preg_match('/^(UPDATE|INSERT|DELETE) /', $sql) && str_contains($sql, SETTINGS)) {
            ++$settingsWrites;
        }
        return $sql;
    };
    add_filter('query', $observe);
    ob_start();
    try {
        adminPage();
    } finally {
        ob_end_clean();
        remove_filter('query', $observe);
    }
    expect($settingsWrites === 0, 'Importing update data wrote the token configuration');
} finally {
    update_option(SETTINGS, $initial, false);
    delete_option(ADMIN_UPDATES);
}

echo "WordPress concurrent token administration passed.\n";
