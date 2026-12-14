#!/usr/bin/env bash
set -euo pipefail
cms=$1
version=$2
output=$3
root=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
sandbox=$(mktemp -d "${TMPDIR:-/tmp}/cmsmanager-site.XXXXXX")
server_pid=''
cleanup() {
  if [[ -n "$server_pid" ]]; then kill "$server_pid" 2>/dev/null || true; fi
  rm -rf "$sandbox"
}
trap cleanup EXIT
php -d "sys_temp_dir=$sandbox" "$root/tests/connector-rate-limit.php"
token=$(php -r 'echo rtrim(strtr(base64_encode(random_bytes(32)), "+/", "-_"), "=");')
admin_password=$(php -r 'echo bin2hex(random_bytes(16)) . "aZ9!";')
  curl -fsSL --retry 2 "https://wordpress.org/wordpress-$version.zip" -o "$sandbox/cms.zip"
  unzip -q "$sandbox/cms.zip" -d "$sandbox"
  cd "$sandbox/wordpress"
  unzip -q "$output"/cmsmanager-wordpress-*.zip -d wp-content/plugins
  php -r 'require $argv[1]; exit(1);' wp-content/plugins/cmsmanager-connector/connector-v1.php
  php -r 'define("ABSPATH", getcwd()); require $argv[1]; exit(1);' wp-content/plugins/cmsmanager-connector/uninstall.php
  cat > wp-config.php <<'PHP'
<?php
define('DB_NAME', 'cmsmanager');
define('DB_USER', 'cmsmanager');
define('DB_PASSWORD', getenv('CMS_DB_PASSWORD'));
define('DB_HOST', '127.0.0.1:' . getenv('CMS_DB_PORT'));
define('DB_CHARSET', 'utf8mb4');
define('WP_HOME', 'https://127.0.0.1:8099');
define('WP_SITEURL', 'https://127.0.0.1:8099');
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISABLE_WP_CRON', true);
$table_prefix = 'cms_';
require_once __DIR__ . '/wp-settings.php';
PHP
  php "$root/tests/wordpress-setup.php" "$admin_password" "$token"
  php -d "sys_temp_dir=$sandbox" "$root/tests/wordpress-settings.php"
  php -r '
    require "wp-load.php";
    foreach (["update_core", "update_plugins", "update_themes"] as $name) {
        update_option("cmsmanager_connector_refresh_" . $name, time(), false);
    }
  '
  mkdir -p wp-content/mu-plugins
  cat > wp-content/mu-plugins/cmsmanager-test-cache.php <<'PHP'
<?php
if (($_SERVER['HTTP_X_CMSMANAGER_TEST_HIDE_UPDATES'] ?? '') === '1') {
    foreach (['update_core', 'update_plugins', 'update_themes'] as $name) {
        add_filter('pre_site_transient_' . $name, static fn() => new stdClass());
    }
}
$externalCache = $_SERVER['HTTP_X_CMSMANAGER_TEST_EXTERNAL_CACHE'] ?? '';
if ($externalCache !== '') {
    // The request-local cache stands in for a drop-in whose update transients live in site options.
    wp_using_ext_object_cache(true);
    if ($externalCache === 'newer') {
        foreach (['update_core', 'update_plugins', 'update_themes'] as $name) {
            $stored = get_site_option('_site_transient_' . $name);
            wp_cache_set($name, (object) ['last_checked' => $stored->last_checked + 1], 'site-transient');
        }
    }
    if ($externalCache === 'checked-only') {
        add_action('rest_api_init', static function (): void {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            $checked = [
                'update_plugins' => array_map(static fn($plugin) => $plugin['Version'], get_plugins()),
                'update_themes' => array_map(static fn($theme) => $theme->get('Version'), wp_get_themes()),
            ];
            foreach ($checked as $name => $versions) {
                wp_cache_set($name, (object) ['last_checked' => time(), 'checked' => $versions], 'site-transient');
            }
        });
    }
}
$liveUpdates = $_SERVER['HTTP_X_CMSMANAGER_TEST_LIVE_UPDATES'] ?? '';
if ($liveUpdates !== '') {
    add_action('wp_maybe_auto_update', static function () {
        update_option('cmsmanager_test_auto_update_started', true, false);
    });
    add_filter('pre_http_request', static function ($response, $args, $url) use ($liveUpdates) {
        if (str_starts_with($url, 'https://api.wordpress.org/core/version-check/')) {
            update_option('cmsmanager_test_live_core', (int) get_option('cmsmanager_test_live_core') + 1, false);
            return ['response' => ['code' => 200], 'body' => wp_json_encode([
                'offers' => [['response' => 'upgrade', 'current' => '99.4.0']],
            ])];
        }
        $type = match ($url) {
            'https://api.wordpress.org/plugins/update-check/1.1/' => 'plugins',
            'https://api.wordpress.org/themes/update-check/1.1/' => 'themes',
            default => null,
        };
        if ($type === null) {
            return $response;
        }
        $option = 'cmsmanager_test_live_' . $type;
        update_option($option, (int) get_option($option) + 1, false);
        if ($liveUpdates === 'failed') {
            return ['response' => ['code' => 503], 'body' => ''];
        }
        $id = $type === 'plugins' ? 'cmsmanager-connector/cmsmanager-connector.php' : get_stylesheet();
        $offers = $liveUpdates === 'empty' ? [] : [$id => ['new_version' => '99.3.0']];
        return [
            'response' => ['code' => 200],
            'body' => wp_json_encode([$type => $offers, 'no_update' => [], 'translations' => []]),
        ];
    }, 10, 3);
}
PHP
  route='/?rest_route=/cmsmanager/v1/status'

mkdir "$sandbox/rate"
php -d "sys_temp_dir=$sandbox/rate" -S 127.0.0.1:8099 "$root/tests/serve.php" > "$sandbox/server.log" 2>&1 &
server_pid=$!
url="http://127.0.0.1:8099$route"
for attempt in {1..15}; do
  if curl -sS -H 'Accept: application/json' -o "$sandbox/failure.json" -w '%{http_code}' "$url" > "$sandbox/code" 2>/dev/null; then
    break
  fi
  sleep 1
done
if [[ $(cat "$sandbox/code") != 401 ]]; then
  cat "$sandbox/server.log"
  cat "$sandbox/failure.json"
  if [[ "$cms" == joomla ]]; then
    curl -sS -H 'Accept: application/vnd.api+json' "$url"
  fi
  exit 1
fi
jq -e '.code == "invalid_token" and (has("system") | not)' "$sandbox/failure.json" >/dev/null

good=$(curl -sS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
  -D "$sandbox/headers" -o "$sandbox/status.json" -w '%{http_code}' "$url")
if [[ "$good" != 200 ]]; then
  cat "$sandbox/server.log"
  cat "$sandbox/status.json"
  exit 1
fi
code=$(curl -sS -X POST -H "Authorization: Bearer $token" -o /dev/null -w '%{http_code}' "$url")
[[ "$code" == 404 || "$code" == 405 ]]
grep -qi '^Cache-Control: .*no-store' "$sandbox/headers"
jq -e --arg cms "$cms" --arg version "$version" \
  '.api_version == "1" and .cms.type == $cms and .cms.version == $version and
   (.system.php_version | length > 0) and (.extensions | length > 0)' "$sandbox/status.json" >/dev/null
"$SCHEMA_PYTHON" "$root/tests/validate-status.py" "$sandbox/status.json"
  assert_updates() {
    if ! jq -e '.cms.update_available == true and .cms.latest_version == "99.1.0" and
    any(.extensions[]; .name == "CMSManager Connector" and .type == "plugin" and
      .update_available == true and .latest_version == "99.0.8") and
    any(.extensions[]; .type == "theme" and .active == true and
      .update_available == true and .latest_version == "99.2.0")' "$sandbox/status.json" >/dev/null; then
      jq '{cms, update_cache, extensions: [.extensions[] | {name, type, active, latest_version, update_available}]}' "$sandbox/status.json"
      exit 1
    fi
  }
  assert_updates
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
    -H 'X-CMSManager-Test-Hide-Updates: 1' "$url" > "$sandbox/status.json"
  assert_updates
  php -r '
    require "wp-load.php";
    if (!str_contains(get_option("cmsmanager_connector_last_update_source", ""), "Gespeicherter WordPress-Cache")) exit(1);
  '
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
    -H 'X-CMSManager-Test-External-Cache: 1' "$url" > "$sandbox/status.json"
  assert_updates
  php -r '
    require "wp-load.php";
    if (get_option("cmsmanager_connector_last_update_source") !== "Gespeicherter WordPress-Cache (CMS, Plugins, Themes)") exit(1);
    $diagnostics = get_option("cmsmanager_connector_last_update_diagnostics");
    $plugins = $diagnostics["groups"]["update_plugins"] ?? [];
    if (!isset($plugins["transient"], $plugins["object"])
        || !str_starts_with($plugins["option"] ?? "", "Angebote: 1 · Ohne Update: 0")) exit(1);
  '
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
    -H 'X-CMSManager-Test-External-Cache: newer' "$url" > "$sandbox/status.json"
  jq -e '.cms.update_available == null and all(.extensions[]; .update_available == null)' "$sandbox/status.json" >/dev/null
  php -r '
    require "wp-load.php";
    if (CMSManager\WordPress\captureAdminUpdates() !== 3) exit(1);
    foreach (["update_core", "update_plugins", "update_themes"] as $name) {
        delete_site_transient($name);
    }
  '
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" "$url" > "$sandbox/status.json"
  assert_updates
  php -r '
    require "wp-load.php";
    if (get_option("cmsmanager_connector_last_update_source") !== "Admin-Kopie") exit(1);
    $offers = get_option("cmsmanager_connector_last_update_diagnostics")["admin_offers"] ?? [];
    if (array_column($offers, "type") !== ["wordpress", "plugin", "theme"]
        || $offers[1]["name"] !== "CMSManager Connector" || $offers[1]["latest_version"] !== "99.0.8") exit(1);
  '
  php -r '
    require "wp-load.php";
    remove_action("wp_update_plugins", "wp_update_plugins");
    add_action("wp_update_plugins", static function () {
        set_site_transient("update_plugins", (object) [
            "last_checked" => time(),
            "response" => ["cmsmanager-connector/cmsmanager-connector.php" => (object) [
                "new_version" => "99.0.9", "package" => "https://example.test/download",
            ]],
        ]);
    });
    do_action("wp_update_plugins");
    $snapshot = get_option("cmsmanager_connector_checked_update_plugins");
    if (!$snapshot || str_contains(serialize($snapshot), "https://")) exit(1);
    delete_site_transient("update_plugins");
  '
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" "$url" > "$sandbox/status.json"
  jq -e 'any(.extensions[]; .name == "CMSManager Connector" and .update_available == true and .latest_version == "99.0.9")' "$sandbox/status.json" >/dev/null
  php -r '
    require "wp-load.php";
    if (!str_contains(get_option("cmsmanager_connector_last_update_source", ""), "WordPress-Hintergrundprüfung")) exit(1);
    $offers = get_option("cmsmanager_connector_last_update_diagnostics")["admin_offers"] ?? [];
    if (array_column($offers, "type") !== ["wordpress", "theme"]) exit(1);
    $snapshot = get_option("cmsmanager_connector_checked_update_plugins");
    $snapshot->last_checked = time() - DAY_IN_SECONDS - 1;
    update_option("cmsmanager_connector_checked_update_plugins", $snapshot, false);
  '
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" "$url" > "$sandbox/status.json"
  assert_updates
  php -r '
    require "wp-load.php";
    foreach (["update_core", "update_plugins", "update_themes"] as $name) {
        delete_option("cmsmanager_connector_refresh_" . $name);
        delete_option("cmsmanager_connector_checked_" . $name);
        update_site_option("_site_transient_" . $name, (object) [
            "last_checked" => time() - 3 * DAY_IN_SECONDS,
            "response" => ["stale" => (object) ["new_version" => "0.0.1"]],
        ]);
    }
  '
  for request in 1 2; do
    curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
      -H 'X-CMSManager-Test-External-Cache: 1' -H 'X-CMSManager-Test-Live-Updates: 1' "$url" > "$sandbox/status.json"
    jq -e '.cms.update_available == true and .cms.latest_version == "99.4.0" and
      any(.extensions[]; .name == "CMSManager Connector" and .latest_version == "99.3.0" and .update_available == true) and
      any(.extensions[]; .type == "theme" and .active == true and .latest_version == "99.3.0" and .update_available == true)' \
      "$sandbox/status.json" >/dev/null
  done
  php -r '
    require "wp-load.php";
    if (!str_contains(get_option("cmsmanager_connector_last_update_source", ""), "Aktive WordPress-Update-Suche")) exit(1);
    if (get_option("cmsmanager_test_auto_update_started")) exit(1);
    foreach (["core", "plugins", "themes"] as $type) {
        if ((int) get_option("cmsmanager_test_live_" . $type) !== 1) exit(1);
        delete_option("cmsmanager_connector_checked_update_" . $type);
    }
  '
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
    -H 'X-CMSManager-Test-External-Cache: 1' -H 'X-CMSManager-Test-Live-Updates: 1' "$url" > "$sandbox/status.json"
  php -r '
    require "wp-load.php";
    if ((int) get_option("cmsmanager_test_live_core") !== 1 || (int) get_option("cmsmanager_test_live_plugins") !== 1
        || (int) get_option("cmsmanager_test_live_themes") !== 1) exit(1);
    $groups = get_option("cmsmanager_connector_last_update_diagnostics")["groups"];
    if (($groups["update_plugins"]["refresh"] ?? "") !== "Wartezeit nach dem letzten Suchversuch") exit(1);
  '

  # Saved background and active checks can refer to versions or extensions that are no longer installed.
  php -r '
    require "wp-load.php";
    $checked = time() - 6 * HOUR_IN_SECONDS;
    delete_option("cmsmanager_connector_admin_updates");
    foreach (["update_core", "update_plugins", "update_themes"] as $name) {
        delete_option("cmsmanager_connector_refresh_" . $name);
        $snapshot = $name === "update_core"
            ? ["updates" => [(object) ["response" => "latest", "current" => "0.1"]]]
            : ["response" => ["removed" => (object) ["new_version" => "99.9.9"]]];
        $snapshot += ["last_checked" => $checked, "active" => $name === "update_plugins"];
        update_option("cmsmanager_connector_checked_" . $name, (object) $snapshot, false);
    }
  '
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
    -H 'X-CMSManager-Test-External-Cache: 1' -H 'X-CMSManager-Test-Live-Updates: 1' "$url" > "$sandbox/status.json"
  jq -e '.cms.latest_version == "99.4.0" and .cms.update_available == true and
    any(.extensions[]; .name == "CMSManager Connector" and .latest_version == "99.3.0" and .update_available == true) and
    any(.extensions[]; .type == "theme" and .active == true and .latest_version == "99.3.0" and .update_available == true)' \
    "$sandbox/status.json" >/dev/null
  php -r '
    require "wp-load.php";
    $groups = get_option("cmsmanager_connector_last_update_diagnostics")["groups"];
    foreach (["core", "plugins", "themes"] as $type) {
        if ((int) get_option("cmsmanager_test_live_" . $type) !== 2
            || !str_starts_with($groups["update_" . $type]["reported"] ?? "", "Updates: 1")) exit(1);
    }
  '

  # WordPress can consider an incomplete transient fresh if it knows all installed versions.
  php -r '
    require "wp-load.php";
    foreach (["update_plugins", "update_themes"] as $name) {
        delete_option("cmsmanager_connector_refresh_" . $name);
        delete_option("cmsmanager_connector_checked_" . $name);
    }
  '
  curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
    -H 'X-CMSManager-Test-External-Cache: checked-only' -H 'X-CMSManager-Test-Live-Updates: 1' "$url" > "$sandbox/status.json"
  jq -e 'any(.extensions[]; .name == "CMSManager Connector" and .latest_version == "99.3.0" and .update_available == true) and
    any(.extensions[]; .type == "theme" and .active == true and .latest_version == "99.3.0" and .update_available == true)' \
    "$sandbox/status.json" >/dev/null
  php -r '
    require "wp-load.php";
    if ((int) get_option("cmsmanager_test_live_plugins") !== 3 || (int) get_option("cmsmanager_test_live_themes") !== 3) exit(1);
  '

  for result in failed empty; do
    php -r '
      require "wp-load.php";
      foreach (["update_plugins", "update_themes"] as $name) {
          delete_option("cmsmanager_connector_refresh_" . $name);
          delete_option("cmsmanager_connector_checked_" . $name);
      }
    '
    curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" \
      -H 'X-CMSManager-Test-External-Cache: checked-only' -H "X-CMSManager-Test-Live-Updates: $result" "$url" > "$sandbox/status.json"
    if [[ "$result" == failed ]]; then
      jq -e 'all(.extensions[]; .update_check == null)' "$sandbox/status.json" >/dev/null
    else
      jq -e 'any(.extensions[]; .type == "plugin" and .update_check == "no_information" and .update_available == null) and
        any(.extensions[]; .type == "theme" and .update_check == "no_information" and .update_available == null)' \
        "$sandbox/status.json" >/dev/null
      "$SCHEMA_PYTHON" "$root/tests/validate-status.py" "$sandbox/status.json"
    fi
  done
php "$root/tests/wordpress-status-transport.php"
release_version=$(jq -er .version "$output/update.json")
"$SCHEMA_PYTHON" - "$release_version" <<'PY'
from pathlib import Path
import sys

plugin = Path("wp-content/plugins/cmsmanager-connector/cmsmanager-connector.php")
plugin.write_text(plugin.read_text().replace(sys.argv[1], "0.0.1"))
plugin.with_name("CHANGELOG.md").write_text("## 0.0.1\n\n- Installed fixture\n")
PY
php "$root/tests/wordpress-update.php" "$output"
# Start the post-update check with fresh, fixture-local rate-limit state.
find "$sandbox/rate" -type f -delete
curl -fsS -H 'Accept: application/json' -H "Authorization: Bearer $token" "$url" > "$sandbox/status.json"
jq -e --arg version "$release_version" '.connector_version == $version and .api_version == "1"' "$sandbox/status.json" >/dev/null
"$SCHEMA_PYTHON" "$root/tests/validate-status.py" "$sandbox/status.json"

kill "$server_pid"
wait "$server_pid" 2>/dev/null || true
server_pid=''
sed 's@https://127.0.0.1:8099@http://127.0.0.1:8099@g' wp-config.php > "$sandbox/wp-config-browser.php"
mv "$sandbox/wp-config-browser.php" wp-config.php
CMSMANAGER_BROWSER=1 php -S 127.0.0.1:8099 "$root/tests/serve.php" > "$sandbox/browser-server.log" 2>&1 &
server_pid=$!
for attempt in {1..15}; do
  if curl -fsS http://127.0.0.1:8099/wp-login.php >/dev/null 2>&1; then
    break
  fi
  sleep 1
done
CMSMANAGER_BROWSER_PASSWORD="$admin_password" node "$root/tests/plugin-details.mjs"

kill "$server_pid"
wait "$server_pid" 2>/dev/null || true
server_pid=''
php -d "sys_temp_dir=$sandbox" "$root/tests/wordpress-uninstall.php" | grep -Fx 'WordPress uninstall passed (single site).'
php "$root/tests/wordpress-uninstall.php" prepare-network
php -d "sys_temp_dir=$sandbox" "$root/tests/wordpress-uninstall.php" multisite | grep -Fx 'WordPress uninstall passed (Multisite).'
