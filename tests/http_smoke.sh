#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
php "$ROOT/tests/module_bootstrap.php"
php "$ROOT/tests/floor_plans.php"
php "$ROOT/tests/auth_backend.php"
php "$ROOT/tests/portal_sessions.php"
python3 "$ROOT/tests/call_login.py"
python3 "$ROOT/tests/api_accounts.py"
php "$ROOT/tests/camera_settings.php"
php "$ROOT/tests/camera_setup.php"
STATE_DIR="$(mktemp -d)"
PORT="${SESAME_PORTAL_TEST_PORT:-18089}"
DVR_PORT="${SESAME_PORTAL_TEST_DVR_PORT:-$((PORT + 1))}"
COOKIE_JAR="$STATE_DIR/cookies.txt"
SERVER_LOG="$STATE_DIR/server.log"
DVR_SERVER_LOG="$STATE_DIR/dvr-server.log"

cleanup() {
  if [[ -n "${SERVER_PID:-}" ]]; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
  if [[ -n "${DVR_SERVER_PID:-}" ]]; then
    kill "$DVR_SERVER_PID" 2>/dev/null || true
    wait "$DVR_SERVER_PID" 2>/dev/null || true
  fi
  rm -rf "$STATE_DIR"
}
trap cleanup EXIT

export SESAME_PORTAL_STATE_DIR="$STATE_DIR"
export SESAME_PORTAL_SECRET="test-secret"
export SESAME_PORTAL_UPDATE_AUTO_CHECK=0
export ROOT
export DVR_PORT

cat >"$STATE_DIR/config.php" <<'PHP'
<?php
return [
    'hidden_archive_player_overlays' => [[
        'type' => 'imageLink',
        'href' => 'https://apsny.camera',
        'imageUrl' => 'https://apsny.camera/player/logo.png',
        'target' => '_blank',
        'alt' => 'Apsny Camera',
        'position' => [
            'top' => '0%',
            'right' => '10%',
            'width' => '20%',
            'maxWidth' => '500px',
        ],
    ]],
];
PHP

OLD_UNIQUE_STATE="$STATE_DIR/old-unique"
mkdir -p "$OLD_UNIQUE_STATE"
sqlite_duplicate_group_migration="$(
  SESAME_PORTAL_STATE_DIR="$OLD_UNIQUE_STATE" SESAME_PORTAL_SECRET="test-secret" php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$pdo = \SesamePortal\DB::pdo();
$now = \SesamePortal\Util::now();
$pdo->exec('CREATE TABLE portal_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    parent_group_id INTEGER REFERENCES portal_groups(id) ON DELETE SET NULL,
    name TEXT NOT NULL UNIQUE,
    description TEXT NOT NULL DEFAULT "",
    blocked INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
)');
$pdo->prepare('INSERT INTO portal_groups(name, description, blocked, created_at) VALUES(?, ?, ?, ?)')
    ->execute(['Duplicate Group Name', 'before migration', 0, $now]);
\SesamePortal\DB::migrate();
$pdo->prepare('INSERT INTO portal_groups(name, description, blocked, created_at) VALUES(?, ?, ?, ?)')
    ->execute(['Duplicate Group Name', 'after migration', 0, $now]);
$stmt = $pdo->prepare('SELECT COUNT(*) FROM portal_groups WHERE name = ?');
$stmt->execute(['Duplicate Group Name']);
echo (string)$stmt->fetchColumn();
PHP
)"
test "$sqlite_duplicate_group_migration" = "2"

php "$ROOT/bin/portal" migrate >/dev/null
php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
if (\SesamePortal\PortalSettings::mosaicPreviewRefresh() !== '30') {
    throw new RuntimeException('Unexpected default preview interval');
}
\SesamePortal\DB::pdo()->prepare('INSERT INTO portal_settings(setting_key, setting_value, updated_at) VALUES(?, ?, ?)')
    ->execute(['mosaic_preview_refresh', 'invalid', \SesamePortal\Util::now()]);
if (\SesamePortal\PortalSettings::mosaicPreviewRefresh() !== '30') {
    throw new RuntimeException('Invalid stored preview interval must fall back to 30');
}
\SesamePortal\DB::pdo()->exec("DELETE FROM portal_settings WHERE setting_key = 'mosaic_preview_refresh'");
$messages = (new ReflectionMethod(\SesamePortal\I18n::class, 'messages'))->invoke(null, false);
foreach ($messages as $locale => $items) {
    foreach (['settings.mosaicSaved', 'settings.previewRefreshInvalid', 'settings.personalTitle', 'settings.previewRefreshDefault', 'settings.portalDefault'] as $key) {
        if (empty($items[$key])) {
            throw new RuntimeException("Missing translation: $locale/$key");
        }
    }
}
PHP
php "$ROOT/bin/portal" create-admin admin admin123 >/dev/null

php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';

$class = new ReflectionClass(\SesamePortal\I18n::class);
$locales = $class->getConstant('LOCALES');
$method = $class->getMethod('messages');
$method->setAccessible(true);
$messages = $method->invoke(null, false);
$baseKeys = array_keys($messages['en'] ?? []);
$failed = false;

foreach (array_keys($locales) as $locale) {
    $items = $messages[$locale] ?? [];
    $missing = array_values(array_diff($baseKeys, array_keys($items)));
    $extra = array_values(array_diff(array_keys($items), $baseKeys));
    if ($missing !== [] || $extra !== []) {
        $failed = true;
        fwrite(
            STDERR,
            sprintf(
                "Locale %s is not in sync: missing=%s extra=%s\n",
                $locale,
                $missing === [] ? '-' : implode(',', $missing),
                $extra === [] ? '-' : implode(',', $extra)
            )
        );
    }
}

if ($failed) {
    exit(1);
}
PHP

TOKEN="$(
  php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
\SesamePortal\DB::migrate();
$pdo = \SesamePortal\DB::pdo();
$now = \SesamePortal\Util::now();
$key = hash('sha256', (string)\SesamePortal\Config::get('app_secret'), true);
$iv = random_bytes(12);
$tag = '';
$cipher = openssl_encrypt('legacy-management-secret', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
$legacy = base64_encode($iv . $tag . $cipher);
$metrics = json_encode([
    'version' => ['version' => ['appVersion' => '0.1.0', 'buildId' => 'smoke-build']],
    'status' => [
        'cpu' => ['aggregate' => ['usagePercent' => 12.345]],
        'memory' => ['usedBytes' => 1, 'totalBytes' => 4],
        'archiveOrphans' => ['activeCameraCount' => 2],
    ],
    'streams' => ['streams' => [['name' => 'smoke-cam'], ['name' => 'readonly-cam'], ['name' => 'extra-cam-1', 'running' => false]]],
    'fetchedAt' => $now,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$pdo->prepare('INSERT INTO dvr_servers(name, base_url, management_token_enc, last_check_result, last_metrics_at, last_metrics_json, created_at) VALUES(?, ?, ?, ?, ?, ?, ?)')
    ->execute(['Smoke DVR', 'https://dvr.example.invalid', $legacy, 'HTTP 200 {"version":{"sourceCommit":"abcdef1234567890"}}', $now, $metrics, $now]);
$pdo->prepare('INSERT INTO dvr_servers(name, base_url, management_token_enc, last_check_result, created_at) VALUES(?, ?, ?, ?, ?)')
    ->execute(['No Token DVR', 'https://no-token.example.invalid', null, '', $now]);
$pdo->prepare('INSERT INTO dvr_servers(name, base_url, management_token_enc, last_check_result, created_at) VALUES(?, ?, ?, ?, ?)')
    ->execute(['Import DVR', 'http://127.0.0.1:' . getenv('DVR_PORT'), \SesamePortal\Crypto::encrypt('import-management-secret'), '', $now]);
$pdo->prepare('INSERT INTO cameras(name, source_url, server_id, server_selection, retention_days, dvr_stream_name, latitude, longitude, direction_deg, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute(['Smoke Cam', 'rtsp://192.0.2.77/smoke', 1, 'manual', '1d', 'smoke-cam', 25.2048, 55.2708, 90, $now, $now]);
$pdo->exec('UPDATE cameras SET watermark_enabled = 1 WHERE id = 1');
$pdo->prepare('INSERT INTO cameras(name, source_url, server_id, server_selection, retention_days, dvr_control_mode, dvr_stream_name, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute(['Read Only Cam', '', 1, 'manual', '1d', 'read_only', 'readonly-cam', $now, $now]);
$pdo->prepare('INSERT INTO cameras(name, source_url, server_id, server_selection, retention_days, dvr_control_mode, dvr_stream_name, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute(['ZZ Already in Portal', '', 3, 'manual', '1d', 'read_only', 'already-portal', $now, $now]);
$extraCamera = $pdo->prepare('INSERT INTO cameras(name, source_url, server_id, server_selection, retention_days, dvr_stream_name, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?)');
for ($i = 1; $i <= 30; $i++) {
    $extraCamera->execute([sprintf('Smoke Extra %02d', $i), 'rtsp://example.invalid/extra-' . $i, 1, 'manual', '1d', 'extra-cam-' . $i, $now, $now]);
}
$pdo->prepare('INSERT INTO cameras(name, source_url, server_id, server_selection, retention_days, dvr_stream_name, latitude, longitude, direction_deg, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute(['Двор Камера', 'rtsp://example.invalid/yard', 1, 'manual', '1d', 'unicode-yard-cam', 25.205, 55.271, 135, $now, $now]);
$unicodeCameraId = \SesamePortal\DB::lastInsertId('cameras');
$pdo->prepare('INSERT INTO portal_groups(name, description, blocked, created_at) VALUES(?, ?, ?, ?)')
    ->execute(['Smoke Group', 'smoke test group', 0, $now]);
$pdo->prepare('INSERT INTO portal_groups(parent_group_id, name, description, blocked, created_at) VALUES(?, ?, ?, ?, ?)')
    ->execute([1, 'Smoke Subgroup', 'smoke child group', 0, $now]);
$pdo->prepare('INSERT INTO portal_groups(name, description, blocked, created_at) VALUES(?, ?, ?, ?)')
    ->execute(['Moscow', 'parent city group', 0, $now]);
$pdo->prepare('INSERT INTO portal_groups(parent_group_id, name, description, blocked, created_at) VALUES(?, ?, ?, ?, ?)')
    ->execute([3, 'Test Group 1', 'filtered child group', 0, $now]);
$pdo->prepare('INSERT INTO camera_groups(camera_id, group_id) VALUES(?, ?)')
    ->execute([1, 1]);
$pdo->prepare('INSERT INTO camera_groups(camera_id, group_id) VALUES(?, ?)')
    ->execute([2, 2]);
$pdo->prepare('INSERT INTO camera_groups(camera_id, group_id) VALUES(?, ?)')
    ->execute([$unicodeCameraId, 1]);
$pdo->prepare('INSERT INTO users(login, password_hash, role, blocked, static_token_hash, created_at) VALUES(?, ?, ?, ?, ?, ?)')
    ->execute(['plain-user', password_hash('user123', PASSWORD_DEFAULT), 'user', 0, password_hash('sp_smoke_user_token', PASSWORD_DEFAULT), $now]);
$plainUserId = \SesamePortal\DB::lastInsertId('users');
$pdo->prepare('UPDATE users SET hide_archive = 1 WHERE id = ?')
    ->execute([$plainUserId]);
$pdo->prepare('INSERT INTO user_groups(user_id, group_id) VALUES(?, ?)')
    ->execute([$plainUserId, 1]);
\SesamePortal\DvrClient::syncCamera(2);
$pdo->prepare('INSERT INTO audit_logs(actor_user_id, action, details, created_at) VALUES(?, ?, ?, ?)')
    ->execute([1, 'camera.save', 'camera_id=1 sync=ok', $now]);
$stmt = $pdo->prepare('SELECT daily_token FROM users WHERE login = ?');
$stmt->execute(['admin']);
echo $stmt->fetchColumn();
PHP
)"

rotate_output="$(php "$ROOT/bin/portal" rotate-secrets)"
grep -q "rotated 1 encrypted secrets" <<<"$rotate_output"
crypto_check="$(
  php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$stmt = \SesamePortal\DB::pdo()->query('SELECT management_token_enc FROM dvr_servers WHERE id = 1');
$encoded = (string)$stmt->fetchColumn();
echo str_starts_with($encoded, 'v2:')
    && \SesamePortal\Crypto::decrypt($encoded) === 'legacy-management-secret'
    && !\SesamePortal\Crypto::needsRotation($encoded)
    ? 'crypto ok'
    : 'crypto failed';
PHP
)"
test "$crypto_check" = "crypto ok"

php -S "127.0.0.1:$DVR_PORT" "$ROOT/tests/fake_dvr_router.php" >"$DVR_SERVER_LOG" 2>&1 &
DVR_SERVER_PID="$!"
php -d upload_max_filesize=24M -d post_max_size=25M -S "127.0.0.1:$PORT" -t "$ROOT/public" >"$SERVER_LOG" 2>&1 &
SERVER_PID="$!"
sleep 0.4

login_page="$(curl -fsS -c "$COOKIE_JAR" "http://127.0.0.1:$PORT/login")"
csrf="$(printf "%s" "$login_page" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -n 1)"
test -n "$csrf"
printf "%s" "$login_page" | grep -q "/assets/logo-sesameportal-inverse.svg"
printf "%s" "$login_page" | grep -q "/assets/favicon.svg"
printf "%s" "$login_page" | grep -q 'select name="lang"'
printf "%s" "$login_page" | grep -q 'DE - Deutsch'
printf "%s" "$login_page" | grep -q 'AR - العربية'
curl -fsS "http://127.0.0.1:$PORT/assets/brand-mark.svg" | grep -q "SesameDVR mark"

status="$(
  curl -sS -o /dev/null -w '%{http_code}' -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "login=admin" -d "password=admin123" \
    "http://127.0.0.1:$PORT/login"
)"
test "$status" = "303"

playback_api="http://127.0.0.1:$PORT/api/portal/v1/cameras"
viewer_header="Authorization: Bearer sp_smoke_user_token"
curl -fsS -D "$STATE_DIR/playback.headers" -H "$viewer_header" "$playback_api/1/playback" |
  php -r '
    $r = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if ($r["cameraId"] !== 1 || $r["serverId"] !== 1 || $r["dvrStreamName"] !== "smoke-cam") exit(1);
    $paths = ["embed" => "embed.html", "hls" => "index.m3u8", "hlsFmp4" => "index.fmp4.m3u8",
        "hlsMpegTs" => "index.ts.m3u8", "llHls" => "llhls.m3u8", "whep" => "whep", "previewMp4" => "preview.mp4"];
    foreach ($paths as $key => $path) {
        $url = parse_url($r["urls"][$key]);
        parse_str($url["query"], $query);
        if ($url["scheme"] !== "https" || $url["host"] !== "dvr.example.invalid" || $url["path"] !== "/smoke-cam/" . $path
            || $query["token"] !== "sp_smoke_user_token") exit(1);
        if ($key === "embed" && ($query["dvr"] !== "false" || $query["screenshot"] !== "false")) exit(1);
    }'
grep -iq '^Cache-Control: no-store' "$STATE_DIR/playback.headers"
test "$(curl -sS -o /dev/null -w '%{http_code}' "$playback_api/1/playback")" = 401
test "$(curl -sS -o /dev/null -w '%{http_code}' -H "$viewer_header" "$playback_api/3/playback")" = 404
test "$(curl -sS -o /dev/null -w '%{http_code}' -H "$viewer_header" "$playback_api/smoke-cam/playback")" = 404
curl -fsS -b "$COOKIE_JAR" "$playback_api/1/playback" | php -r '
    $r = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    parse_str(parse_url($r["urls"]["embed"], PHP_URL_QUERY), $q);
    exit($q["dvr"] === "true" && preg_match("/^ps1_[0-9a-f]{64}$/D", $q["token"]) ? 0 : 1);'

CURRENT_SHA="$(git -C "$ROOT" rev-parse HEAD 2>/dev/null || printf 'abcdef1234567890abcdef1234567890abcdef12')"
cat > "$STATE_DIR/portal-update-status.json" <<JSON
{
  "checkedAt": "2026-06-02T00:00:00+00:00",
  "latest": {
    "version": "ffffffffffff",
    "sourceCommit": "ffffffffffffffffffffffffffffffffffffffff",
    "commitDate": "2026-06-02T00:00:00Z",
    "message": "Smoke available update"
  },
  "error": null,
  "currentForSmoke": "$CURRENT_SHA"
}
JSON

while IFS='|' read -r locale title; do
  [[ -z "$locale" ]] && continue
  localized_viewer="$(curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" "http://127.0.0.1:$PORT/?lang=$locale")"
  printf "%s" "$localized_viewer" | grep -F -q "<h1>$title</h1>"
  ! printf "%s" "$localized_viewer" | grep -F -q "<h1>Камеры</h1>"
done <<'LOCALES'
en|List
de|Liste
fr|Liste
es|Lista
it|Elenco
pt|Lista
bg|Списък
pl|Lista
zh|列表
ja|一覧
ko|목록
ar|القائمة
hy|Ցանկ
LOCALES
curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" "http://127.0.0.1:$PORT/?lang=ru" >/dev/null

dashboard_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/dashboard")"
printf "%s" "$dashboard_page" | grep -q "SesameDVR серверы"
printf "%s" "$dashboard_page" | grep -q "technical-result"
printf "%s" "$dashboard_page" | grep -q "0.1.0"
printf "%s" "$dashboard_page" | grep -q "12.35%"
printf "%s" "$dashboard_page" | grep -q "25%"
printf "%s" "$dashboard_page" | grep -q "Management token не указан"
printf "%s" "$dashboard_page" | grep -q "portal-update-banner"
printf "%s" "$dashboard_page" | grep -q "Доступно обновление"
printf "%s" "$dashboard_page" | grep -q 'class="local-time"'
printf "%s" "$dashboard_page" | grep -q 'datetime="'
! printf "%s" "$dashboard_page" | grep -q ">Array<"
dashboard_csrf="$(printf "%s" "$dashboard_page" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -n 1)"
test -n "$dashboard_csrf"
python3 - "$STATE_DIR/plan.png" <<'PY'
import struct, sys, zlib
from pathlib import Path

def chunk(kind, data):
    return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))

# A valid one-bit PNG above both original upload limits.
width, height = 8192, 6144
header = struct.pack('>IIBBBBB', width, height, 1, 0, 0, 0, 0)
rows = bytes((width // 8 + 1) * height)
Path(sys.argv[1]).write_bytes(b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', header) +
                              chunk(b'IDAT', zlib.compress(rows, 0)) + chunk(b'IEND', b''))
PY
plan_url="$(curl -fsS -o /dev/null -w '%{redirect_url}' -b "$COOKIE_JAR" \
  -F "csrf=$dashboard_csrf" -F action=upload -F name=Floor -F min_zoom=18 -F "image=@$STATE_DIR/plan.png" \
  "http://127.0.0.1:$PORT/admin/floor-plans")"
plan_id="${plan_url##*id=}"
[[ "$plan_id" =~ ^[0-9a-f]{24}$ ]]
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/map/plan-image?id=$plan_id" | cmp "$STATE_DIR/plan.png" -
if command -v vips >/dev/null; then
  tile="http://127.0.0.1:$PORT/viewer/map/plan-tile?id=$plan_id"
  curl -fsS -b "$COOKIE_JAR" "$tile&level=8&x=0&y=0" -o "$STATE_DIR/overview.webp" -D "$STATE_DIR/tile-headers"
  test "$(vipsheader -f width "$STATE_DIR/overview.webp")" = 256
  test "$(vipsheader -f height "$STATE_DIR/overview.webp")" = 192
  curl -fsS -b "$COOKIE_JAR" "$tile&level=13&x=15&y=11" -o "$STATE_DIR/detail.webp"
  test "$(vipsheader -f width "$STATE_DIR/detail.webp")" = 512
  etag="$(sed -n 's/^[Ee][Tt][Aa][Gg]: //p' "$STATE_DIR/tile-headers" | tr -d '\r')"
  test "$(curl -s -o /dev/null -w '%{http_code}' -b "$COOKIE_JAR" -H "If-None-Match: $etag" "$tile&level=8&x=0&y=0")" = 304
  test "$(curl -s -o /dev/null -w '%{http_code}' "$tile&level=8&x=0&y=0")" = 303
  test "$(curl -s -o /dev/null -w '%{http_code}' -b "$COOKIE_JAR" "$tile&level=13&x=16&y=11")" = 404
fi
missing_csrf_refresh_status="$(
  curl -sS -o /dev/null -w '%{http_code}' -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "action=refresh_server" -d "id=2" \
    "http://127.0.0.1:$PORT/admin/dashboard"
)"
test "$missing_csrf_refresh_status" = "419"
no_token_refresh="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$dashboard_csrf" -d "action=refresh_server" -d "id=2" \
    "http://127.0.0.1:$PORT/admin/dashboard"
)"
printf "%s" "$no_token_refresh" | grep -q "No Token DVR: Management token не указан"
! printf "%s" "$no_token_refresh" | grep -q "HTTP 200 https://"
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/dashboard?lang=en" | grep -q "SesameDVR servers"
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/dashboard?lang=de" | grep -q "Benutzer"
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/dashboard?lang=ar" | grep -q 'dir="rtl"'
settings_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/settings?lang=ru")"
printf "%s" "$settings_page" | grep -q "Обновления Portal"
printf "%s" "$settings_page" | grep -q "Текущая версия"
printf "%s" "$settings_page" | grep -q "Доступная версия на GitHub"
printf "%s" "$settings_page" | grep -q "Smoke available update"
printf "%s" "$settings_page" | grep -q "Проверить обновления"
printf "%s" "$settings_page" | grep -q "Обновить Portal"
grep -F -q "Настройки карты" <<<"$settings_page"
grep -F -q 'name="map_provider"' <<<"$settings_page"
grep -F -q '<option value="osm" selected>OpenStreetMap (OSM)</option>' <<<"$settings_page"
grep -F -q '<option value="yandex" >Yandex Maps</option>' <<<"$settings_page"
grep -F -q '<option value="google" >Google Maps</option>' <<<"$settings_page"
grep -F -q 'name="map_yandex_api_key"' <<<"$settings_page"
grep -F -q 'name="map_google_api_key"' <<<"$settings_page"
grep -F -q 'name="map_default_latitude"' <<<"$settings_page"
grep -F -q 'name="map_default_longitude"' <<<"$settings_page"
grep -F -q 'name="map_default_zoom"' <<<"$settings_page"
grep -F -q 'value="25.2048"' <<<"$settings_page"
grep -F -q 'value="55.2708"' <<<"$settings_page"
grep -F -q 'value="10"' <<<"$settings_page"
settings_csrf="$(sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' <<<"$settings_page" | head -n 1)"
test -n "$settings_csrf"
grep -F -q 'name="mosaic_preview_refresh"' <<<"$settings_page"
grep -F -q '<option value="30" selected>30 сек.</option>' <<<"$settings_page"
preview_settings_csrf_status="$(
  curl -sS -o /dev/null -w '%{http_code}' -b "$COOKIE_JAR" \
    -d "action=save_mosaic_settings" -d "mosaic_preview_refresh=off" \
    "http://127.0.0.1:$PORT/admin/settings"
)"
test "$preview_settings_csrf_status" = "419"
for refresh in off 10 30 300 60; do
  preview_settings_saved="$(
    curl -fsS -b "$COOKIE_JAR" \
      -d "csrf=$settings_csrf" -d "action=save_mosaic_settings" -d "mosaic_preview_refresh=$refresh" \
      "http://127.0.0.1:$PORT/admin/settings"
  )"
  grep -F -q 'Настройки списка сохранены' <<<"$preview_settings_saved"
  grep -F -q "<option value=\"$refresh\" selected>" <<<"$preview_settings_saved"
done
for invalid_refresh_field in 'mosaic_preview_refresh=1' 'mosaic_preview_refresh=bogus' 'mosaic_preview_refresh=' 'mosaic_preview_refresh[]=10'; do
  preview_settings_invalid="$(
    curl -fsS -b "$COOKIE_JAR" \
      -d "csrf=$settings_csrf" -d "action=save_mosaic_settings" -d "$invalid_refresh_field" \
      "http://127.0.0.1:$PORT/admin/settings"
  )"
  grep -F -q 'Выберите допустимый интервал обновления превью.' <<<"$preview_settings_invalid"
  grep -F -q '<option value="60" selected>' <<<"$preview_settings_invalid"
done
preview_settings_reloaded="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/settings")"
grep -F -q '<option value="60" selected>60 сек.</option>' <<<"$preview_settings_reloaded"
settings_saved="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$settings_csrf" -d "action=save_map_settings" -d "map_provider=osm" \
    -d "map_default_latitude=43.1234567" -d "map_default_longitude=41.7654321" \
    -d "map_default_zoom=12" \
    "http://127.0.0.1:$PORT/admin/settings?lang=ru"
)"
grep -F -q "Настройки карты сохранены" <<<"$settings_saved"
grep -F -q 'value="43.1234567"' <<<"$settings_saved"
grep -F -q 'value="41.7654321"' <<<"$settings_saved"
grep -F -q 'value="12"' <<<"$settings_saved"
settings_invalid="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$settings_csrf" -d "action=save_map_settings" -d "map_provider=osm" \
    -d "map_default_latitude=91" -d "map_default_longitude=41" \
    "http://127.0.0.1:$PORT/admin/settings?lang=ru"
)"
grep -F -q "Укажите широту от -90 до 90 и долготу от -180 до 180." <<<"$settings_invalid"
settings_after_invalid="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/settings?lang=ru")"
grep -F -q 'value="43.1234567"' <<<"$settings_after_invalid"
grep -F -q 'value="41.7654321"' <<<"$settings_after_invalid"
grep -F -q 'value="12"' <<<"$settings_after_invalid"
settings_zoom_invalid="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$settings_csrf" -d "action=save_map_settings" -d "map_provider=osm" \
    -d "map_default_latitude=43.1234567" -d "map_default_longitude=41.7654321" \
    -d "map_default_zoom=25" \
    "http://127.0.0.1:$PORT/admin/settings?lang=ru"
)"
grep -F -q "Укажите масштаб от 0 до 24." <<<"$settings_zoom_invalid"
settings_after_zoom_invalid="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/settings?lang=ru")"
grep -F -q 'value="12"' <<<"$settings_after_zoom_invalid"
settings_yandex_missing_key="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$settings_csrf" -d "action=save_map_settings" -d "map_provider=yandex" \
    -d "map_default_latitude=43.1234567" -d "map_default_longitude=41.7654321" \
    "http://127.0.0.1:$PORT/admin/settings?lang=ru"
)"
grep -F -q "Для провайдера Yandex Maps необходимо указать API key." <<<"$settings_yandex_missing_key"
settings_yandex_saved="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$settings_csrf" -d "action=save_map_settings" -d "map_provider=yandex" \
    -d "map_yandex_api_key=smoke-yandex-map-key" \
    -d "map_default_latitude=43.1234567" -d "map_default_longitude=41.7654321" \
    "http://127.0.0.1:$PORT/admin/settings?lang=ru"
)"
grep -F -q "Настройки карты сохранены" <<<"$settings_yandex_saved"
grep -F -q '<option value="yandex" selected>Yandex Maps</option>' <<<"$settings_yandex_saved"
grep -F -q "API key настроен" <<<"$settings_yandex_saved"
! grep -F -q "smoke-yandex-map-key" <<<"$settings_yandex_saved"
yandex_map_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/map?lang=ru")"
grep -F -q '"provider":"yandex"' <<<"$yandex_map_page"
grep -F -q '"defaultZoom":12' <<<"$yandex_map_page"
grep -F -q 'tiles.api-maps.yandex.ru' <<<"$yandex_map_page"
grep -F -q 'yandex-map-logo-ru.png' <<<"$yandex_map_page"
settings_google_saved="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$settings_csrf" -d "action=save_map_settings" -d "map_provider=google" \
    -d "map_google_api_key=smoke-google-map-key" \
    -d "map_default_latitude=43.1234567" -d "map_default_longitude=41.7654321" \
    "http://127.0.0.1:$PORT/admin/settings?lang=ru"
)"
grep -F -q '<option value="google" selected>Google Maps</option>' <<<"$settings_google_saved"
! grep -F -q "smoke-google-map-key" <<<"$settings_google_saved"
google_map_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/map?lang=en")"
grep -F -q '"provider":"google"' <<<"$google_map_page"
grep -F -q '"sessionUrl":"/viewer/map/google-session"' <<<"$google_map_page"
! grep -F -q "smoke-google-map-key" <<<"$google_map_page"
php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$rows = \SesamePortal\DB::pdo()->query(
    "SELECT setting_key, setting_value FROM portal_settings WHERE setting_key IN ('map_yandex_api_key_enc', 'map_google_api_key_enc')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$expected = [
    'map_yandex_api_key_enc' => 'smoke-yandex-map-key',
    'map_google_api_key_enc' => 'smoke-google-map-key',
];
foreach ($expected as $key => $plain) {
    $encoded = (string)($rows[$key] ?? '');
    if (!str_starts_with($encoded, 'v2:') || str_contains($encoded, $plain)
        || \SesamePortal\Crypto::decrypt($encoded) !== $plain) {
        exit(1);
    }
}
PHP
curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
  -d "csrf=$settings_csrf" -d "action=save_map_settings" -d "map_provider=osm" \
  -d "map_default_latitude=43.1234567" -d "map_default_longitude=41.7654321" \
  "http://127.0.0.1:$PORT/admin/settings?lang=ru" >/dev/null
admin_users_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/users?q=admin&lang=ru")"
printf "%s" "$admin_users_page" | grep -q "admin"
printf "%s" "$admin_users_page" | grep -q "Статический токен"
printf "%s" "$admin_users_page" | grep -q "Выпустить статический токен"
printf "%s" "$admin_users_page" | grep -q ">нет<"
printf "%s" "$admin_users_page" | grep -F -q 'class="row-actions row-actions-icons"'
printf "%s" "$admin_users_page" | grep -F -q 'aria-label="Изменить"'
printf "%s" "$admin_users_page" | grep -F -q 'aria-label="Выпустить статический токен"'
printf "%s" "$admin_users_page" | grep -F -q 'aria-label="Удалить"'
printf "%s" "$admin_users_page" | grep -q "group-tree-checkbox-list"
printf "%s" "$admin_users_page" | grep -F -q 'name="group_ids_json"'
printf "%s" "$admin_users_page" | grep -F -q 'data-group-tree-check-all'
printf "%s" "$admin_users_page" | grep -F -q 'data-group-tree-clear-all'
printf "%s" "$admin_users_page" | grep -F -q 'data-submit-progress="Сохраняем пользователя...'
printf "%s" "$admin_users_page" | grep -F -q 'data-submit-status'
printf "%s" "$admin_users_page" | grep -F -q 'name="admin_comment"'
printf "%s" "$admin_users_page" | grep -F -q 'name="hide_archive"'
printf "%s" "$admin_users_page" | grep -F -q 'name="ptz_allowed"'
! printf "%s" "$admin_users_page" | grep -F -q '<th>PTZ</th>'
printf "%s" "$admin_users_page" | grep -F -q 'name="group_id"'
printf "%s" "$admin_users_page" | grep -q "Все группы"
printf "%s" "$admin_users_page" | grep -F -q '<th>Комментарий администратора</th>'
printf "%s" "$admin_users_page" | grep -F -q '<th>Скрывать архив</th>'
! printf "%s" "$admin_users_page" | grep -F -q '>Удалить</button>'
user_csrf="$(printf "%s" "$admin_users_page" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -n 1)"
test -n "$user_csrf"
user_group_save="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$user_csrf" -d "action=save" -d "id=1" \
    -d "login=admin" -d "password=" -d "role=admin" \
    --data-urlencode "admin_comment=admin-only smoke note" \
    -d "group_ids[]=1" -d "group_ids[]=2" \
    "http://127.0.0.1:$PORT/admin/users?q=admin"
)"
printf "%s" "$user_group_save" | grep -q "admin"
printf "%s" "$user_group_save" | grep -q "Пользователь сохранён"
printf "%s" "$user_group_save" | grep -q "admin-only smoke note"
admin_users_group_filter="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/users?group_id=1")"
printf "%s" "$admin_users_group_filter" | grep -q "admin"
printf "%s" "$admin_users_group_filter" | grep -q "plain-user"
printf "%s" "$admin_users_group_filter" | grep -F -q '<option value="1" selected>'
admin_users_subgroup_filter="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/users?group_id=2")"
printf "%s" "$admin_users_subgroup_filter" | grep -q "admin"
! printf "%s" "$admin_users_subgroup_filter" | grep -q "plain-user"
api_admin_users_group_filter="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/users?groupId=2&pageSize=100")"
printf "%s" "$api_admin_users_group_filter" | grep -q '"login": "admin"'
! printf "%s" "$api_admin_users_group_filter" | grep -q '"login": "plain-user"'
admin_user_edit_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/users?q=admin&edit=1")"
printf "%s" "$admin_user_edit_page" | php -r '$html = stream_get_contents(STDIN); $selected = strpos($html, ">Smoke Group<"); $unselected = strpos($html, ">Moscow<"); exit($selected !== false && $unselected !== false && $selected < $unselected ? 0 : 1);'
api_admin_user="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/users/1")"
printf "%s" "$api_admin_user" | php -r '$d=json_decode(stream_get_contents(STDIN), true); $ids=$d["user"]["groupIds"] ?? []; sort($ids); exit($ids === [1, 2] ? 0 : 1);'
printf "%s" "$api_admin_user" | grep -q '"adminComment": "admin-only smoke note"'
printf "%s" "$api_admin_user" | grep -q '"hideArchive": false'
printf "%s" "$api_admin_user" | grep -q '"ptzAllowed": false'
api_me_no_admin_comment="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/me")"
! printf "%s" "$api_me_no_admin_comment" | grep -q '"adminComment"'
api_duplicate_user_status="$(
  curl -sS -o "$STATE_DIR/api_duplicate_user_login.json" -w '%{http_code}' -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"login":"admin","password":"secret123","role":"admin"}' \
    "http://127.0.0.1:$PORT/api/portal/v1/users"
)"
test "$api_duplicate_user_status" = "409"
grep -q '"code": "login_exists"' "$STATE_DIR/api_duplicate_user_login.json"
admin_groups="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/groups?edit=1")"
printf "%s" "$admin_groups" | grep -q "<th>ID</th>"
printf "%s" "$admin_groups" | grep -q "<th>Родитель</th>"
printf "%s" "$admin_groups" | grep -q "<td>1</td>"
printf "%s" "$admin_groups" | grep -q "Родительская группа"
printf "%s" "$admin_groups" | grep -q "group-tree-select"
printf "%s" "$admin_groups" | grep -q 'name="parent_group_id"'
printf "%s" "$admin_groups" | grep -q "data-group-tree-select-value"
printf "%s" "$admin_groups" | grep -q "Smoke Subgroup"
printf "%s" "$admin_groups" | grep -q "assignment-picker"
printf "%s" "$admin_groups" | grep -q "assignment-search"
printf "%s" "$admin_groups" | grep -q "assignment-selected-only"
printf "%s" "$admin_groups" | grep -q "Smoke Cam"
printf "%s" "$admin_groups" | grep -F -q 'aria-label="Изменить"'
printf "%s" "$admin_groups" | grep -F -q 'aria-label="Удалить"'
printf "%s" "$admin_groups" | grep -F -q 'href="/admin/groups?delete=1"'
admin_group_delete="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/groups?delete=1")"
printf "%s" "$admin_group_delete" | grep -q "Удалить группу"
printf "%s" "$admin_group_delete" | grep -q "Smoke Group"
printf "%s" "$admin_group_delete" | grep -q 'name="confirm_delete"'
printf "%s" "$admin_group_delete" | grep -q "Дочерних групп"
admin_groups_filtered="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/groups?q=tEsT")"
printf "%s" "$admin_groups_filtered" | grep -q "Test Group 1"
printf "%s" "$admin_groups_filtered" | grep -q "Moscow"
printf "%s" "$admin_groups_filtered" | grep -q "<td>Moscow</td><td>Test Group 1</td>"
! printf "%s" "$admin_groups_filtered" | grep -q "<td>Без родителя</td><td>Test Group 1</td>"
admin_cameras_form="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?edit=1")"
printf "%s" "$admin_cameras_form" | grep -q "Изменить камеру"
printf "%s" "$admin_cameras_form" | grep -F -q 'href="/admin/cameras">Новая камера</a>'
printf "%s" "$admin_cameras_form" | grep -q "Название потока"
printf "%s" "$admin_cameras_form" | grep -q "Техническое имя потока"
printf "%s" "$admin_cameras_form" | grep -F -q 'name="dvr_control_mode"'
if grep -Eq 'data-camera-agent-field|value="edge_agent"|/admin/agents' <<<"$admin_cameras_form"; then
  echo "Retired camera controls are still visible" >&2
  exit 1
fi
printf "%s" "$admin_cameras_form" | grep -q "Показывать водяной знак"
printf "%s" "$admin_cameras_form" | grep -q "Интенсивность водяного знака"
printf "%s" "$admin_cameras_form" | grep -F -q 'name="watermark_enabled" data-watermark-toggle checked'
printf "%s" "$admin_cameras_form" | grep -F -q 'data-watermark-dependent'
printf "%s" "$admin_cameras_form" | grep -q "Расположение камеры"
printf "%s" "$admin_cameras_form" | grep -F -q 'data-camera-location-options'
printf "%s" "$admin_cameras_form" | grep -q "Пишет архив"
printf "%s" "$admin_cameras_form" | grep -q "Глубина архива"
printf "%s" "$admin_cameras_form" | grep -q "Настройки потока DVR"
printf "%s" "$admin_cameras_form" | grep -F -q 'data-dvr-stream-options'
printf "%s" "$admin_cameras_form" | grep -F -q 'name="archive_enabled" data-dvr-toggle="archive" checked'
printf "%s" "$admin_cameras_form" | grep -F -q 'data-dvr-dependent="archive"'
printf "%s" "$admin_cameras_form" | grep -q "WebRTC FastStart"
printf "%s" "$admin_cameras_form" | grep -q "Сохранять архив по событиям"
printf "%s" "$admin_cameras_form" | grep -F -q 'name="event_archive_max_mb"'
printf "%s" "$admin_cameras_form" | grep -q "Лимит размера архива событий, MB"
printf "%s" "$admin_cameras_form" | grep -F -q 'data-dvr-dependent="event-archive" hidden'
printf "%s" "$admin_cameras_form" | grep -q "Писать timelapse"
printf "%s" "$admin_cameras_form" | grep -F -q 'data-dvr-dependent="timelapse" hidden'
printf "%s" "$admin_cameras_form" | grep -q "Аудиокодек"
printf "%s" "$admin_cameras_form" | grep -F -q 'pattern="[A-Za-z0-9][A-Za-z0-9._-]*"'
printf "%s" "$admin_cameras_form" | grep -F -q 'data-camera-groups="/admin/cameras/groups?edit=1"'
! printf "%s" "$admin_cameras_form" | grep -q "group-tree-checkbox-list"
admin_camera_groups="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras/groups?edit=1")"
printf "%s" "$admin_camera_groups" | grep -q "group-tree-checkbox-list"
printf "%s" "$admin_camera_groups" | grep -F -q 'name="group_ids_json"'
printf "%s" "$admin_camera_groups" | grep -q "data-group-tree-toggle"
printf "%s" "$admin_cameras_form" | grep -q "Smoke Subgroup"
printf "%s" "$admin_camera_groups" | php -r '$html = stream_get_contents(STDIN); $selected = strpos($html, ">Smoke Group<"); $unselected = strpos($html, ">Moscow<"); exit($selected !== false && $unselected !== false && $selected < $unselected ? 0 : 1);'
admin_cameras_back_form="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?edit=1&back=%2Fviewer%2Fplayer%3Fid%3D1%26back%3D%252F%253Fcols%253D6")"
printf "%s" "$admin_cameras_back_form" | grep -F -q 'href="/viewer/player?id=1&amp;back=%2F%3Fcols%3D6">Назад</a>'
admin_cameras_new_form="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras")"
printf "%s" "$admin_cameras_new_form" | grep -F -q 'data-watermark-dependent hidden'
printf "%s" "$admin_cameras_new_form" | grep -F -q '<option value="auto" selected>автоматический случайный</option>'
printf "%s" "$admin_cameras_new_form" | grep -F -q 'href="/admin/cameras/import">Импорт с DVR</a>'
grep -F -q 'data-default-lat="43.1234567"' <<<"$admin_cameras_new_form"
grep -F -q 'data-default-lng="41.7654321"' <<<"$admin_cameras_new_form"
admin_camera_import="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras/import?server_id=3")"
printf "%s" "$admin_camera_import" | grep -q "Импорт потоков с DVR"
printf "%s" "$admin_camera_import" | grep -F -q 'data-dvr-import-form'
printf "%s" "$admin_camera_import" | grep -F -q 'name="stream_names[]" value="import-cam-1"'
printf "%s" "$admin_camera_import" | grep -F -q 'name="stream_names[]" value="import-cam-2"'
! printf "%s" "$admin_camera_import" | grep -F -q 'name="stream_names[]" value="already-portal"'
printf "%s" "$admin_camera_import" | grep -q "Пропущено потоков с неподдерживаемым техническим именем: 1"
printf "%s" "$admin_camera_import" | grep -F -q 'data-dvr-import-select-all'
printf "%s" "$admin_camera_import" | grep -F -q 'data-dvr-import-clear-all'
printf "%s" "$admin_camera_import" | grep -F -q 'name="group_ids[]"'
camera_import_csrf="$(printf "%s" "$admin_camera_import" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -n 1)"
test -n "$camera_import_csrf"
camera_import_result="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$camera_import_csrf" -d "action=import" -d "server_id=3" \
    -d "stream_names[]=import-cam-1" -d "stream_names[]=import-cam-2" \
    -d "group_ids[]=1" \
    "http://127.0.0.1:$PORT/admin/cameras/import?server_id=3"
)"
printf "%s" "$camera_import_result" | grep -F -q '<div class="alert">Добавлено потоков: 2</div>'
printf "%s" "$camera_import_result" | grep -q "На выбранном DVR нет потоков, отсутствующих в Portal"
imported_camera_check="$(
  php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$rows = \SesamePortal\DB::pdo()->query("SELECT c.dvr_stream_name, c.name, c.dvr_control_mode, c.server_id, c.source_url, c.archive_enabled, c.retention_days, COUNT(cg.group_id) AS groups_count FROM cameras c LEFT JOIN camera_groups cg ON cg.camera_id = c.id WHERE c.dvr_stream_name IN ('import-cam-1', 'import-cam-2') GROUP BY c.id ORDER BY c.dvr_stream_name")->fetchAll();
echo json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
PHP
)"
printf "%s" "$imported_camera_check" | grep -F -q '"dvr_stream_name":"import-cam-1","name":"ZZ Imported Entrance","dvr_control_mode":"read_only","server_id":3,"source_url":"rtsp://example.invalid/import-1","archive_enabled":1,"retention_days":"14d","groups_count":1'
printf "%s" "$imported_camera_check" | grep -F -q '"dvr_stream_name":"import-cam-2","name":"ZZ Imported Yard","dvr_control_mode":"read_only","server_id":3,"source_url":"push://import-cam-2","archive_enabled":0,"retention_days":"3d","groups_count":1'
camera_csrf="$(printf "%s" "$admin_cameras_form" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -n 1)"
test -n "$camera_csrf"
invalid_camera_form="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$camera_csrf" -d "action=save" -d "id=1" \
    --data-urlencode "display_name=Smoke Cam" \
    -d "dvr_control_mode=managed" \
    --data-urlencode "source_url=rtsp://example.invalid/smoke" \
    -d "server_id=1" -d "server_selection=manual" \
    --data-urlencode "dvr_stream_name=Invalid Stream, 1" \
    -d "retention_days=1d" -d "direction_deg=90" -d "view_angle_deg=60" \
    -d "archive_enabled=1" \
    "http://127.0.0.1:$PORT/admin/cameras?edit=1"
)"
printf "%s" "$invalid_camera_form" | grep -q "Техническое имя потока должно начинаться"
readonly_camera_save="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$camera_csrf" -d "action=save" -d "id=2" \
    --data-urlencode "display_name=Read Only Cam" \
    -d "dvr_control_mode=read_only" \
    -d "server_id=1" -d "server_selection=manual" \
    --data-urlencode "dvr_stream_name=readonly-cam" \
    -d "retention_days=1d" -d "direction_deg=0" -d "view_angle_deg=60" \
    -d "archive_enabled=1" \
    -d "group_ids[]=2" \
    "http://127.0.0.1:$PORT/admin/cameras?edit=2"
)"
printf "%s" "$readonly_camera_save" | grep -F -q '<div class="alert">Камера сохранена</div>'
! printf "%s" "$readonly_camera_save" | grep -F -q '<div class="alert">Read-only mode'
failed_camera_save="$(
  curl -fsS -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    -d "csrf=$camera_csrf" -d "action=save" \
    --data-urlencode "display_name=No Sync Notice Cam" \
    -d "dvr_control_mode=managed" \
    --data-urlencode "source_url=rtsp://example.invalid/no-sync-notice" \
    -d "server_selection=manual" \
    --data-urlencode "dvr_stream_name=no-sync-notice-cam" \
    -d "retention_days=1d" -d "direction_deg=0" -d "view_angle_deg=60" \
    -d "archive_enabled=1" \
    -d "event_archive_max_mb=128" \
    -d "blocked=1" \
    "http://127.0.0.1:$PORT/admin/cameras"
)"
printf "%s" "$failed_camera_save" | grep -F -q '<div class="alert">Камера сохранена, но синхронизация с DVR не выполнена</div>'
! printf "%s" "$failed_camera_save" | grep -F -q '<div class="alert">No SesameDVR server selected</div>'
blank_server_camera="$(
  php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$stmt = \SesamePortal\DB::pdo()->prepare('SELECT server_selection || ":" || COALESCE(server_id, 0) || ":" || COALESCE(event_archive_max_bytes, 0) FROM cameras WHERE dvr_stream_name = ?');
$stmt->execute(['no-sync-notice-cam']);
echo (string)$stmt->fetchColumn();
PHP
)"
[[ "$blank_server_camera" =~ ^auto:[1-9][0-9]*:134217728$ ]]
admin_servers="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/servers")"
printf "%s" "$admin_servers" | grep -q "technical-result"
printf "%s" "$admin_servers" | grep -F -q 'aria-label="Изменить"'
printf "%s" "$admin_servers" | grep -F -q 'aria-label="Проверить"'
printf "%s" "$admin_servers" | grep -F -q 'aria-label="Удалить"'
admin_cameras="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?q=read")"
printf "%s" "$admin_cameras" | grep -q "read_only"
printf "%s" "$admin_cameras" | grep -q "Read-only режим"
printf "%s" "$admin_cameras" | grep -q "sync-result-dot-readonly"
printf "%s" "$admin_cameras" | grep -F -q 'class="table-search camera-admin-filters"'
printf "%s" "$admin_cameras" | grep -F -q 'name="server_id"'
printf "%s" "$admin_cameras" | grep -F -q 'name="mode"'
printf "%s" "$admin_cameras" | grep -F -q 'name="archive"'
printf "%s" "$admin_cameras" | grep -F -q 'name="sync"'
printf "%s" "$admin_cameras" | grep -F -q 'name="group_id"'
printf "%s" "$admin_cameras" | grep -F -q 'name="sort"'
printf "%s" "$admin_cameras" | grep -F -q 'name="dir"'
printf "%s" "$admin_cameras" | grep -F -q 'href="/admin/cameras">Сбросить</a>'
printf "%s" "$admin_cameras" | grep -q "table-result"
! printf "%s" "$admin_cameras" | grep -q "technical-result"
printf "%s" "$admin_cameras" | grep -q "table-cameras"
printf "%s" "$admin_cameras" | grep -q "table-wrap"
printf "%s" "$admin_cameras" | grep -F -q 'aria-label="Изменить"'
printf "%s" "$admin_cameras" | grep -F -q 'aria-label="Синхронизировать"'
printf "%s" "$admin_cameras" | grep -F -q 'aria-label="Удалить"'
! printf "%s" "$admin_cameras" | grep -F -q '>Синхронизировать</button>'
! printf "%s" "$admin_cameras" | grep -q 'class="crumb"'
admin_cameras_filtered="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?mode=read_only&archive=on&sync=readonly&server_id=1&sort=server&dir=desc")"
printf "%s" "$admin_cameras_filtered" | grep -q "Read Only Cam"
printf "%s" "$admin_cameras_filtered" | grep -F -q '<option value="read_only" selected>'
printf "%s" "$admin_cameras_filtered" | grep -F -q '<option value="on" selected>'
printf "%s" "$admin_cameras_filtered" | grep -F -q '<option value="readonly" selected>'
printf "%s" "$admin_cameras_filtered" | grep -F -q '<option value="server" selected>'
printf "%s" "$admin_cameras_filtered" | grep -F -q '<option value="desc" selected>'
admin_cameras_group_filter="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?group_id=1")"
printf "%s" "$admin_cameras_group_filter" | grep -q "Smoke Cam"
printf "%s" "$admin_cameras_group_filter" | grep -q "Read Only Cam"
! printf "%s" "$admin_cameras_group_filter" | grep -q "Smoke Extra 01"
admin_cameras_sorted="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?q=Smoke%20Extra&sort=name&dir=desc")"
printf "%s" "$admin_cameras_sorted" | php -r '$html = stream_get_contents(STDIN); $first = strpos($html, "Smoke Extra 30"); $next = strpos($html, "Smoke Extra 29"); exit($first !== false && $next !== false && $first < $next ? 0 : 1);'
admin_cameras_paged="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?q=smoke&page=2")"
printf "%s" "$admin_cameras_paged" | grep -F -q 'href="/admin/cameras?q=smoke&amp;page=2&amp;edit='
printf "%s" "$admin_cameras_paged" | grep -F -q 'href="/admin/cameras?q=smoke&amp;page=2&amp;delete='
printf "%s" "$admin_cameras_paged" | grep -F -q 'action="/admin/cameras?q=smoke&amp;page=2"'
admin_cameras_filtered_paged="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?q=smoke&server_id=1&mode=managed&archive=on&sort=stream&dir=desc&page=2")"
printf "%s" "$admin_cameras_filtered_paged" | grep -F -q 'href="/admin/cameras?q=smoke&amp;server_id=1&amp;mode=managed&amp;archive=on&amp;sort=stream&amp;dir=desc&amp;page=2&amp;edit='
printf "%s" "$admin_cameras_filtered_paged" | grep -F -q 'action="/admin/cameras?q=smoke&amp;server_id=1&amp;mode=managed&amp;archive=on&amp;sort=stream&amp;dir=desc&amp;page=2"'
admin_cameras_paged_form="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/cameras?q=smoke&page=2&edit=1")"
printf "%s" "$admin_cameras_paged_form" | grep -F -q 'href="/admin/cameras?q=smoke&amp;page=2">Новая камера</a>'
printf "%s" "$admin_cameras_paged_form" | grep -q 'value="smoke"'
printf "%s" "$admin_cameras_paged_form" | grep -F -q 'class="active" href="/admin/cameras?q=smoke&amp;page=2"'
printf "%s" "$admin_cameras" | grep -q "camera-position-map"
printf "%s" "$admin_cameras" | grep -q "camera-direction"
audit_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/audit?q=camera&action=camera.save&actor=1")"
printf "%s" "$audit_page" | grep -q "camera_id"
printf "%s" "$audit_page" | grep -q "table-audit"
printf "%s" "$audit_page" | grep -q "audit-action"
printf "%s" "$audit_page" | grep -q 'class="local-time"'
login_audit_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/audit?q=auth.login&action=auth.login&actor=1")"
printf "%s" "$login_audit_page" | grep -q "auth.login"
printf "%s" "$login_audit_page" | grep -q "login=admin"
printf "%s" "$login_audit_page" | grep -q "ip=127.0.0.1"
mosaic_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/")"
printf "%s" "$mosaic_page" | grep -q "/viewer/player"
printf "%s" "$mosaic_page" | grep -q "data-preview-refresh-ms"
grep -F -q 'data-preview-refresh="60"' <<<"$mosaic_page"
grep -F -q 'data-preview-refresh-ms="60000"' <<<"$mosaic_page"
! grep -F -q 'name="refresh"' <<<"$mosaic_page"
! grep -F -q 'name="mosaic_preview_refresh"' <<<"$mosaic_page"
printf "%s" "$mosaic_page" | grep -q 'data-preview-src='
printf "%s" "$mosaic_page" | grep -q 'data-preview-src="/viewer/preview?id='
grep -F -q '<canvas data-preview-src=' <<<"$mosaic_page"
! grep -F -q '<img data-preview-src=' <<<"$mosaic_page"
! printf "%s" "$mosaic_page" | grep -E -q 'data-preview-src="[^"]*token='
printf "%s" "$mosaic_page" | grep -q 'class="preview is-loading"'
printf "%s" "$mosaic_page" | grep -q "stream-unavailable"
printf "%s" "$mosaic_page" | grep -q 'aria-hidden="true" hidden></canvas>'
! printf "%s" "$mosaic_page" | grep -E -q '<img src="[^"]*preview\.jpg'
preview_headers="$(curl -sS -D - -o /dev/null -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/preview?id=1&_=smoke")"
printf "%s" "$preview_headers" | grep -E -q '^HTTP/[0-9.]+ 302'
printf "%s" "$preview_headers" | grep -F -q "Location: https://dvr.example.invalid/smoke-cam/preview.mp4?token="
printf "%s" "$preview_headers" | grep -F -q "_=smoke"
printf "%s" "$preview_headers" | grep -F -q "Cache-Control: no-store"
session_token="$(sed -nE 's#^Location: .*\?token=(ps1_[0-9a-f]{64}).*#\1#p' <<<"$preview_headers")"
test -n "$session_token"
for proto in webrtc rtsp; do
  callback="http://127.0.0.1:$PORT/api/sesamedvr/auth?name=smoke-cam&token=$session_token&proto=$proto"
  body="$(curl -fsS -D "$STATE_DIR/grant.headers" "$callback")"
  test "$body" = ok
  if grep -iq '^X-Sesame-Session-Recheck:' "$STATE_DIR/grant.headers"; then exit 1; fi
  body="$(curl -fsS -D "$STATE_DIR/grant.headers" "$callback&supports_session_recheck=1")"
  test "$body" = '{"session_recheck":true}'
  grep -iq '^X-Sesame-Session-Recheck: 1' "$STATE_DIR/grant.headers"
done
printf "%s" "$mosaic_page" | grep -q "group-filter"
printf "%s" "$mosaic_page" | grep -q "group-tree-picker"
printf "%s" "$mosaic_page" | grep -q "data-group-tree-toggle"
printf "%s" "$mosaic_page" | grep -q 'data-group-tree-children hidden'
printf "%s" "$mosaic_page" | grep -q "Smoke Group"
printf "%s" "$mosaic_page" | grep -q "Smoke Subgroup"
printf "%s" "$mosaic_page" | grep -q 'name="filter"'
printf "%s" "$mosaic_page" | grep -q 'name="q"'
printf "%s" "$mosaic_page" | grep -q "camera-search-input"
printf "%s" "$mosaic_page" | grep -q "camera-search-clear"
printf "%s" "$mosaic_page" | grep -q "density-switch"
printf "%s" "$mosaic_page" | grep -q "camera-grid cols-3"
printf "%s" "$mosaic_page" | grep -q "Показано 1-6"
printf "%s" "$mosaic_page" | grep -q 'data-cols="6"'
printf "%s" "$mosaic_page" | grep -q "cols=6"
printf "%s" "$mosaic_page" | grep -q "pager"
! printf "%s" "$mosaic_page" | grep -q "group_q"
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?cols=5" >/dev/null
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/dashboard" >/dev/null
remembered_columns_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/")"
grep -q "camera-grid cols-5" <<<"$remembered_columns_page"
grep -q "Показано 1-15" <<<"$remembered_columns_page"
grep -F -q 'class="active" href="/?cols=5"' <<<"$remembered_columns_page"
search_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?q=smoke%20extra%2030&cols=5")"
printf "%s" "$search_page" | grep -q "camera-grid cols-5"
printf "%s" "$search_page" | grep -q "Smoke Extra 30"
! printf "%s" "$search_page" | grep -q "Smoke Extra 29"
printf "%s" "$search_page" | grep -q 'value="smoke extra 30"'
printf "%s" "$search_page" | grep -F -q 'class="active" href="/?cols=5">Все</a>'
printf "%s" "$search_page" | grep -F -q 'class="camera-search-clear" href="/?cols=5"'
printf "%s" "$search_page" | grep -F -q "q=smoke+extra+30"
unicode_search_page="$(
  curl -G -fsS -b "$COOKIE_JAR" \
    --data-urlencode "q=дВоР" \
    --data-urlencode "cols=5" \
    "http://127.0.0.1:$PORT/"
)"
printf "%s" "$unicode_search_page" | grep -q "Двор Камера"
! printf "%s" "$unicode_search_page" | grep -q "Smoke Extra 30"
stream_search_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?q=UNICODE-YARD-CAM")"
printf "%s" "$stream_search_page" | grep -q "Двор Камера"
ip_search_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?q=192.0.2.77")"
printf "%s" "$ip_search_page" | grep -q "Smoke Cam"
! printf "%s" "$ip_search_page" | grep -q "Smoke Extra 30"
cols_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?cols=2&page=2")"
printf "%s" "$cols_page" | grep -q "camera-grid cols-2"
printf "%s" "$cols_page" | grep -q "Показано 5-8"
printf "%s" "$cols_page" | grep -q "Smoke Extra 03"
! printf "%s" "$cols_page" | grep -q "Smoke Extra 07"
printf "%s" "$cols_page" | grep -q 'class="active" href="/?page=2&amp;cols=2"'
cols4_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?cols=4")"
printf "%s" "$cols4_page" | grep -q "Показано 1-12"
cols5_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?cols=5")"
printf "%s" "$cols5_page" | grep -q "Показано 1-15"
cols6_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?cols=6")"
printf "%s" "$cols6_page" | grep -q "Показано 1-18"
for path in '/?refresh=off' '/?q=smoke' '/?filter=group:1' '/?page=2&cols=6'; do
  preview_settings_viewer="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT$path")"
  grep -F -q 'data-preview-refresh="60"' <<<"$preview_settings_viewer"
  grep -F -q 'data-preview-refresh-ms="60000"' <<<"$preview_settings_viewer"
done
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/player?id=1&back=%2F" >/dev/null
preview_after_player="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/")"
grep -F -q 'data-preview-refresh="60"' <<<"$preview_after_player"
curl -fsS -b "$COOKIE_JAR" \
  -d "csrf=$settings_csrf" -d "action=save_mosaic_settings" -d "mosaic_preview_refresh=off" \
  "http://127.0.0.1:$PORT/admin/settings" >/dev/null
refresh_off_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?refresh=10")"
grep -F -q 'data-preview-refresh="off"' <<<"$refresh_off_page"
! grep -F -q 'data-preview-refresh-ms' <<<"$refresh_off_page"
curl -fsS -b "$COOKIE_JAR" \
  -d "csrf=$settings_csrf" -d "action=save_mosaic_settings" -d "mosaic_preview_refresh=60" \
  "http://127.0.0.1:$PORT/admin/settings" >/dev/null
preview_settings_audit="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/audit?action=settings.mosaic.save&actor=1")"
grep -F -q 'preview_refresh=60' <<<"$preview_settings_audit"
grep -F -q 'ip=127.0.0.1' <<<"$preview_settings_audit"
group_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/?filter=group:1")"
printf "%s" "$group_page" | grep -q "Smoke Cam"
printf "%s" "$group_page" | grep -q "Read Only Cam"
styles_css_asset="$(curl -fsS "http://127.0.0.1:$PORT/assets/styles.css")"
grep -q "aspect-ratio: 16 / 9" <<<"$styles_css_asset"
map_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/map")"
printf "%s" "$map_page" | grep -q '"/viewer/preview?id=1"'
! printf "%s" "$map_page" | grep -E -q '"preview":"[^"]*token='
printf "%s" "$map_page" | grep -q "leaflet.markercluster"
printf "%s" "$map_page" | grep -q "direction"
printf "%s" "$map_page" | grep -q "viewAngle"
printf "%s" "$map_page" | grep -q "window.SESAME_CSRF"
map_search_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/map?q=smoke%20cam")"
printf "%s" "$map_search_page" | grep -q "Smoke Cam"
! printf "%s" "$map_search_page" | grep -q "Read Only Cam"
map_ip_search_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/map?q=192.0.2.77")"
printf "%s" "$map_ip_search_page" | grep -q "Smoke Cam"
! printf "%s" "$map_ip_search_page" | grep -q "Двор Камера"
map_unicode_search_page="$(
  curl -G -fsS -b "$COOKIE_JAR" \
    --data-urlencode "q=дВоР" \
    "http://127.0.0.1:$PORT/viewer/map"
)"
printf "%s" "$map_unicode_search_page" | grep -q "Двор Камера"
app_js_asset="$(curl -fsS "http://127.0.0.1:$PORT/assets/app.js")"
grep -q "camera-view-cone" <<<"$app_js_asset"
grep -q "markerHitSize" <<<"$app_js_asset"
grep -q "markerClusterGroup" <<<"$app_js_asset"
grep -q "camera-cluster" <<<"$styles_css_asset"
grep -q "camera-marker-icon" <<<"$styles_css_asset"
grep -q "setPlainLeafletAttribution" <<<"$app_js_asset"
grep -q "map-popup-actions" <<<"$app_js_asset"
grep -q "/favorite/toggle" <<<"$app_js_asset"
grep -q 'document.createElement("video")' <<<"$app_js_asset"
grep -q 'drawImage(video' <<<"$app_js_asset"
grep -q "previewLoading" <<<"$app_js_asset"
grep -q "is-loading" <<<"$app_js_asset"
grep -q "initDensitySwitch" <<<"$app_js_asset"
grep -q "updateViewerLinks" <<<"$app_js_asset"
grep -q "initLocalTimes" <<<"$app_js_asset"
grep -q "preview-spin" <<<"$styles_css_asset"
grep -q "local-time" <<<"$styles_css_asset"
player_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/player?id=1")"
printf "%s" "$player_page" | grep -q "back_url="
printf "%s" "$player_page" | grep -q "back_label="
printf "%s" "$player_page" | grep -q "settings_url="
printf "%s" "$player_page" | grep -q "settings_label="
printf "%s" "$player_page" | grep -q "admin%2Fcameras%3Fedit%3D1"
printf "%s" "$player_page" | grep -q "player-watermark"
printf "%s" "$player_page" | grep -q -- "--player-watermark-alpha:0.16"
printf "%s" "$player_page" | grep -q "screenshot=false"
printf "%s" "$player_page" | grep -q ">admin<"
! printf "%s" "$player_page" | grep -q "back-link"
! printf "%s" "$player_page" | grep -q "player-fullscreen"
! printf "%s" "$player_page" | grep -q "player-edge-swipe"
! printf "%s" "$player_page" | grep -q 'class="topbar"'
PLAIN_COOKIE_JAR="$STATE_DIR/plain-cookies.txt"
curl -fsS -c "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/login" >/dev/null
plain_login_status="$(
  curl -sS -o /dev/null -w '%{http_code}' -b "$PLAIN_COOKIE_JAR" -c "$PLAIN_COOKIE_JAR" \
    -d "login=plain-user" -d "password=user123" \
    "http://127.0.0.1:$PORT/login"
)"
test "$plain_login_status" = "303"
plain_mosaic_page="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/")"
grep -F -q 'data-preview-refresh="60"' <<<"$plain_mosaic_page"
plain_csrf="$(sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' <<<"$plain_mosaic_page" | head -n 1)"
test -n "$plain_csrf"
plain_settings_status="$(curl -sS -o /dev/null -w '%{http_code}' -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/admin/settings")"
test "$plain_settings_status" = "403"
plain_settings_save_status="$(
  curl -sS -o /dev/null -w '%{http_code}' -b "$PLAIN_COOKIE_JAR" \
    -d "csrf=$plain_csrf" -d "action=save_mosaic_settings" -d "mosaic_preview_refresh=off" \
    "http://127.0.0.1:$PORT/admin/settings"
)"
test "$plain_settings_save_status" = "403"
plain_refresh_after_denial="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/")"
grep -F -q 'data-preview-refresh="60"' <<<"$plain_refresh_after_denial"
grep -F -q 'href="/settings"' <<<"$plain_mosaic_page"

# Site-local links are loaded on each request, with the same role boundaries as the sidebar.
menu="$STATE_DIR/custom/menu.d"
mkdir -p "$menu"
printf '%s\n' '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><path id="test-report" d="M1 1h14v14H1z"/></svg>' > "$menu/report.svg"
report_icon="$(php -r 'echo base64_encode(file_get_contents($argv[1]));' "$menu/report.svg")"
printf '%s\n' '{"label":{"ru":"Отчёты","en":"Reports"},"href":"/reports/","section":"view","adminOnly":true,"icon":"report.svg"}' > "$menu/20-reports.json"
printf '%s\n' '{"label":"A & <B>","href":"/site/?a=1&b=2#map","section":"view"}' > "$menu/10-site.json"
printf '%s\n' '{"label":"Operations","href":"/ops/","icon":"map"}' > "$menu/30-ops.json"
cp "$menu/report.svg" "$STATE_DIR/custom/private.svg"
ln -s ../private.svg "$menu/linked.svg"
for icon in ../private.svg linked.svg https://example.org/test.svg missing.png; do
  printf '{"label":"Plain link","href":"/plain/","icon":"%s"}\n' "$icon" > "$menu/${icon##*/}.json"
done
printf '%s\n' '{' > "$menu/broken.json"
printf '%s\n' '{"label":"INVALID","href":"//example.org"}' > "$menu/network.json"
printf '%s\n' '{"label":"INVALID","href":"/\\example.org"}' > "$menu/backslash.json"
printf '%s\n' '{"label":"INVALID","href":"javascript:alert(1)"}' > "$menu/script.json"
printf '%s\n' '{"label":"INVALID","href":"/hidden/","section":"view","adminOnly":"false"}' > "$menu/role.json"
admin_menu="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/settings?lang=en")"
[[ "$admin_menu" == *'href="/site/?a=1&amp;b=2#map"'*'<span>A &amp; &lt;B&gt;</span>'*'href="/reports/"'*'<span>Reports</span>'*'href="/settings"'*'href="/ops/"'*'href="/admin/settings"'* ]]
[[ "$admin_menu" != *'INVALID'* ]]
[[ "$admin_menu" == *'href="/reports/"><img src="data:image/svg+xml;base64,'"$report_icon"'"'* && "$admin_menu" != *'id="test-report"'* ]]
[[ "$admin_menu" == *'href="/ops/"><span>Operations</span>'* && "$admin_menu" == *'href="/site/?a=1&amp;b=2#map"><span>'* ]]
test "$(grep -oF 'href="/plain/"><span>Plain link</span>' <<<"$admin_menu" | wc -l)" -eq 4
mv "$menu/report.svg" "$menu/report.svg.disabled"
admin_ru="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/settings?lang=ru")"
[[ "$admin_ru" == *'href="/reports/"><span>Отчёты</span>'* ]]
mv "$menu/report.svg.disabled" "$menu/report.svg"
user_menu="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/settings")"
[[ "$user_menu" == *'href="/site/'* && "$user_menu" != *'href="/reports/"'* && "$user_menu" != *'href="/ops/"'* ]]
[[ "$user_menu" != *"$report_icon"* ]]
login_menu="$(curl -fsS "http://127.0.0.1:$PORT/login")"
[[ "$login_menu" != *'href="/site/'* && "$login_menu" != *'href="/reports/"'* ]]

# Local modules share one access policy across navigation, pages, assets and auth_request.
module_dir="$STATE_DIR/custom/modules/reports"
mkdir -p "$module_dir"
echo '<div id="report-list">Module body</div>' > "$module_dir/index.html"
echo 'export function mount(root) {}' > "$module_dir/app.js"
echo ':host { display:block }' > "$module_dir/style.css"
echo '{"label":"Reports","href":"/reports/","module":"reports","section":"view","adminOnly":true}' > "$menu/20-reports.json"
module_status() {
  curl -sS -b "$1" -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/$2"
}
module_auth() {
  php -r '
    $_SERVER["REMOTE_ADDR"]="127.0.0.1";
    $_SERVER["SESAME_PORTAL_MODULE"]=$argv[1];
    foreach(file($argv[2], FILE_IGNORE_NEW_LINES) as $line) {
        $fields=explode("\t", $line);
        if (($fields[5]??"")==="sesame_portal") $_COOKIE["sesame_portal"]=$fields[6];
    }
    register_shutdown_function(static function(){echo http_response_code();});
    require getenv("ROOT")."/bin/portal-module-auth.php";
  ' "$1" "$2"
}
module_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/reports/?page=3")"
[[ "$module_page" == *'class="active" href="/reports/"'*'id="portal-module"'*'Module body'*'/assets/portal-module.js'* ]]
test "$(module_status /dev/null reports/)" = 303
test "$(module_status "$PLAIN_COOKIE_JAR" reports/)" = 403
for asset in script style; do
  test "$(module_status /dev/null portal-modules/reports/$asset)" = 401
  test "$(module_status "$PLAIN_COOKIE_JAR" portal-modules/reports/$asset)" = 403
  test "$(module_status "$COOKIE_JAR" portal-modules/reports/$asset)" = 200
done
test "$(module_status "$COOKIE_JAR" portal-modules/reports/index.html)" = 404
test "$(module_auth reports /dev/null)" = 401
test "$(module_auth reports "$PLAIN_COOKIE_JAR")" = 403
test "$(module_auth reports "$COOKIE_JAR")" = 204
test "$(module_auth unknown "$COOKIE_JAR")" = 403
# The only executable module file is a fixed, opt-in PHP entry point outside public/.
cat > "$module_dir/api.php" <<'MODULE'
<?php
return static function (string $method, string $path, array $identity): array|string {
    if (session_status() === PHP_SESSION_ACTIVE || array_keys($identity) !== ['id','login','role']) {
        throw new RuntimeException('Session still locked or unexpected user data');
    }
    if ($path === '/broken') {
        echo 'uncommitted output';
        throw new RuntimeException('private error');
    }
    if ($path === '/preview/3') {
        header('Content-Type: image/jpeg');
        return "JPEG fixture";
    }
    return ['path' => $path, 'role' => $identity['role'], 'method' => $method];
};
MODULE
test "$(module_status "$COOKIE_JAR" reports/api)" = 404
echo '{"label":"Reports","href":"/reports/","module":"reports","section":"view","adminOnly":true,"api":true,"mediaOrigin":"https://video.example.org:8443"}' > "$menu/20-reports.json"
test "$(module_status "$COOKIE_JAR" reports)" = 303
test "$(module_status /dev/null reports/api)" = 401
test "$(module_status "$PLAIN_COOKIE_JAR" reports/api/preview/3)" = 403
test "$(module_status "$COOKIE_JAR" portal-modules/reports/api.php)" = 404
api="http://127.0.0.1:$PORT/reports/api"
curl -fsS -b "$COOKIE_JAR" -D "$STATE_DIR/module.headers" -o "$STATE_DIR/module-page" "http://127.0.0.1:$PORT/reports/"
grep -Fq 'frame-src https://video.example.org:8443' "$STATE_DIR/module.headers"
grep -Fq 'script-src' "$STATE_DIR/module.headers"
api_csrf="$(sed -n 's/.*window.SESAME_CSRF = "\([^"]*\)";.*/\1/p' "$STATE_DIR/module-page" | head -n 1)"
test -n "$api_csrf"
curl -fsS -b "$COOKIE_JAR" -D "$STATE_DIR/api.headers" -o "$STATE_DIR/api.jpg" "$api/preview/3?t=42"
grep -Fiq 'Cache-Control: private, no-store' "$STATE_DIR/api.headers"
grep -Fiq 'Content-Type: image/jpeg' "$STATE_DIR/api.headers"
test "$(cat "$STATE_DIR/api.jpg")" = 'JPEG fixture'
api_status() {
  curl -sS -b "$1" -o "$STATE_DIR/api.result" -w '%{http_code}' -X "$2" -H "X-CSRF-Token: $3" -H 'Content-Type: application/json' --data '{}' "$api/change"
}
test "$(api_status /dev/null POST '')" = 401
test "$(api_status "$PLAIN_COOKIE_JAR" POST "$api_csrf")" = 403
test "$(api_status "$COOKIE_JAR" DELETE "$api_csrf")" = 405
test "$(api_status "$COOKIE_JAR" POST '')" = 419
test "$(api_status "$COOKIE_JAR" POST wrong)" = 419
test "$(api_status "$COOKIE_JAR" POST "$api_csrf")" = 200
grep -Fq '"method":"POST"' "$STATE_DIR/api.result"
grep -Fq '"role":"admin"' "$STATE_DIR/api.result"
test "$(curl -sS -b "$COOKIE_JAR" "$api/broken")" = '{"error":"module_error"}'
mv "$module_dir/api.php" "$STATE_DIR/handler.php"
test "$(module_status "$COOKIE_JAR" reports/api)" = 404
ln -s "$STATE_DIR/handler.php" "$module_dir/api.php"
test "$(module_status "$COOKIE_JAR" reports/api)" = 404
mv "$module_dir/api.php" "$STATE_DIR/link.disabled"
mv "$STATE_DIR/handler.php" "$module_dir/api.php"
echo '{"label":"Reports","href":"/reports/","module":"reports","section":"view","api":true}' > "$menu/20-reports.json"
test "$(module_status "$PLAIN_COOKIE_JAR" reports/api)" = 200
test "$(api_status "$PLAIN_COOKIE_JAR" POST "$api_csrf")" = 419
echo '{"label":"Reports","href":"/reports/","module":"reports","section":"view","adminOnly":true,"api":true}' > "$menu/20-reports.json"
echo '{"label":"Duplicate","href":"/reports/","module":"reports","section":"view"}' > "$menu/duplicate.json"
test "$(module_auth reports "$PLAIN_COOKIE_JAR")" = 403
test "$(module_status "$COOKIE_JAR" reports/)" = 404
test "$(module_status "$COOKIE_JAR" reports/api)" = 404
mv "$menu/20-reports.json" "$menu/20-reports.disabled"
test "$(module_status "$PLAIN_COOKIE_JAR" reports/)" = 200
test "$(module_auth reports "$PLAIN_COOKIE_JAR")" = 204
mv "$menu" "$STATE_DIR/menu-disabled"
test "$(module_auth reports "$COOKIE_JAR")" = 403
test "$(module_status "$COOKIE_JAR" reports/)" = 404
test "$(module_status "$COOKIE_JAR" reports/api)" = 404
without_menu="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/settings")"
[[ "$without_menu" != *'href="/reports/"'* ]]

anonymous_preferences_status="$(curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/settings")"
test "$anonymous_preferences_status" = "303"
personal_settings="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/settings")"
grep -F -q 'Личные настройки' <<<"$personal_settings"
grep -F -q '<option value="default" selected>По умолчанию в Portal: 60 сек.</option>' <<<"$personal_settings"
! grep -F -q 'portal-map-settings-panel' <<<"$personal_settings"
! grep -F -q 'portal-update-panel' <<<"$personal_settings"
personal_no_csrf_status="$(
  curl -sS -o /dev/null -w '%{http_code}' -b "$PLAIN_COOKIE_JAR" \
    -d 'action=save_mosaic_settings' -d 'mosaic_preview_refresh=off' \
    "http://127.0.0.1:$PORT/settings"
)"
test "$personal_no_csrf_status" = "419"
personal_update_status="$(
  curl -sS -o /dev/null -w '%{http_code}' -b "$PLAIN_COOKIE_JAR" \
    -d "csrf=$plain_csrf" -d 'action=run_update' \
    "http://127.0.0.1:$PORT/settings"
)"
test "$personal_update_status" = "400"
for refresh in off 10 30 60 300; do
  personal_saved="$(
    curl -fsS -b "$PLAIN_COOKIE_JAR" \
      -d "csrf=$plain_csrf" -d 'action=save_mosaic_settings' -d "mosaic_preview_refresh=$refresh" -d 'user_id=1' \
      "http://127.0.0.1:$PORT/settings"
  )"
  grep -F -q 'Настройки списка сохранены' <<<"$personal_saved"
  grep -F -q "<option value=\"$refresh\" selected>" <<<"$personal_saved"
  personal_mosaic="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/?refresh=60")"
  grep -F -q "data-preview-refresh=\"$refresh\"" <<<"$personal_mosaic"
done
for field in 'mosaic_preview_refresh=1' 'mosaic_preview_refresh=' 'mosaic_preview_refresh[]=off'; do
  personal_invalid="$(
    curl -fsS -b "$PLAIN_COOKIE_JAR" \
      -d "csrf=$plain_csrf" -d 'action=save_mosaic_settings' -d "$field" \
      "http://127.0.0.1:$PORT/settings"
  )"
  grep -F -q 'Выберите допустимый интервал обновления превью.' <<<"$personal_invalid"
  grep -F -q '<option value="300" selected>' <<<"$personal_invalid"
done
php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$rows = \SesamePortal\DB::pdo()->query("SELECT login, mosaic_preview_refresh FROM users WHERE login IN ('admin', 'plain-user')")->fetchAll(PDO::FETCH_KEY_PAIR);
if ($rows['admin'] !== null || $rows['plain-user'] !== '300' || \SesamePortal\PortalSettings::mosaicPreviewRefresh() !== '60') {
    throw new RuntimeException('Personal preview preference changed another user or the portal default');
}
PHP
PERSONAL_SECOND_COOKIE="$STATE_DIR/personal-second-cookies.txt"
curl -fsS -c "$PERSONAL_SECOND_COOKIE" -d 'login=plain-user' -d 'password=user123' "http://127.0.0.1:$PORT/login" >/dev/null
personal_new_session="$(curl -fsS -b "$PERSONAL_SECOND_COOKIE" "http://127.0.0.1:$PORT/")"
grep -F -q 'data-preview-refresh="300"' <<<"$personal_new_session"
curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/player?id=1&back=%2F" >/dev/null
for path in '/' '/?q=smoke' '/?filter=group:1'; do
  personal_return="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT$path")"
  grep -F -q 'data-preview-refresh="300"' <<<"$personal_return"
done
admin_unchanged="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/")"
grep -F -q 'data-preview-refresh="60"' <<<"$admin_unchanged"
curl -fsS -b "$COOKIE_JAR" -d "csrf=$settings_csrf" -d 'action=save_mosaic_settings' -d 'mosaic_preview_refresh=10' \
  "http://127.0.0.1:$PORT/admin/settings" >/dev/null
personal_override="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/")"
grep -F -q 'data-preview-refresh="300"' <<<"$personal_override"
curl -fsS -b "$PLAIN_COOKIE_JAR" -d "csrf=$plain_csrf" -d 'action=save_mosaic_settings' -d 'mosaic_preview_refresh=default' \
  "http://127.0.0.1:$PORT/settings" >/dev/null
personal_inherited="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/")"
grep -F -q 'data-preview-refresh="10"' <<<"$personal_inherited"
curl -fsS -b "$COOKIE_JAR" -d "csrf=$settings_csrf" -d 'action=save_mosaic_settings' -d 'mosaic_preview_refresh=60' \
  "http://127.0.0.1:$PORT/admin/settings" >/dev/null
personal_default_updated="$(curl -fsS -b "$PERSONAL_SECOND_COOKIE" "http://127.0.0.1:$PORT/")"
grep -F -q 'data-preview-refresh="60"' <<<"$personal_default_updated"
grep -q "camera-grid cols-3" <<<"$plain_mosaic_page"
grep -F -q 'class="active" href="/?cols=3"' <<<"$plain_mosaic_page"
plain_player_page="$(curl -fsS -b "$PLAIN_COOKIE_JAR" "http://127.0.0.1:$PORT/viewer/player?id=1")"
! printf "%s" "$plain_player_page" | grep -q "settings_url="
! printf "%s" "$plain_player_page" | grep -q "admin%2Fcameras"

api_unauth="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/portal/v1/me"
)"
test "$api_unauth" = "401"
curl -fsS "http://127.0.0.1:$PORT/api/portal/v1" | grep -q '"name": "SesamePortal API"'
api_me="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/me")"
printf "%s" "$api_me" | grep -q '"login": "admin"'
printf "%s" "$api_me" | grep -q '"groupIds"'
api_dashboard="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/dashboard")"
printf "%s" "$api_dashboard" | grep -q '"counts"'
printf "%s" "$api_dashboard" | grep -q '"lastMetrics"'
api_cameras="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras?pageSize=3")"
printf "%s" "$api_cameras" | grep -q '"pageSize": 3'
printf "%s" "$api_cameras" | grep -q '"Smoke Cam"'
printf "%s" "$api_cameras" | grep -q '"archiveEnabled": true'
printf "%s" "$api_cameras" | grep -q '"watermarkEnabled": true'
printf "%s" "$api_cameras" | grep -q '"watermarkIntensity": 16'
api_cameras_search="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras?q=read")"
printf "%s" "$api_cameras_search" | grep -q '"Read Only Cam"'
api_cameras_unicode_search="$(
  curl -G -fsS -b "$COOKIE_JAR" \
    --data-urlencode "q=дВоР" \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
printf "%s" "$api_cameras_unicode_search" | grep -q '"Двор Камера"'
api_cameras_stream_search="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras?q=UNICODE-YARD-CAM")"
printf "%s" "$api_cameras_stream_search" | grep -q '"dvrStreamName": "unicode-yard-cam"'
api_display_camera="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"displayName":"Display Smoke Cam","sourceUrl":"rtsp://example.invalid/display","serverId":1,"dvrStreamName":"display-smoke-cam","archiveEnabled":false,"webrtcFastStart":true,"eventArchiveRetentionEnabled":true,"eventArchiveMaxBytes":123456,"eventArchiveMaxDuration":"6h","eventArchiveMaxAge":"30d","timelapseEnabled":true,"timelapseFramesPerHour":12,"timelapseRetentionDays":"14d","timelapsePlaybackFps":15,"directArchiveVideoTimelineRepairMode":"auto","audioCodec":"aac","groupIds":[1,2],"skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
printf "%s" "$api_display_camera" | grep -q '"name": "Display Smoke Cam"'
printf "%s" "$api_display_camera" | grep -q '"displayName": "Display Smoke Cam"'
printf "%s" "$api_display_camera" | grep -q '"dvrStreamName": "display-smoke-cam"'
printf "%s" "$api_display_camera" | grep -q '"archiveEnabled": false'
printf "%s" "$api_display_camera" | grep -q '"webrtcFastStart": true'
printf "%s" "$api_display_camera" | grep -q '"eventArchiveRetentionEnabled": true'
printf "%s" "$api_display_camera" | grep -q '"eventArchiveMaxBytes": 123456'
printf "%s" "$api_display_camera" | grep -q '"eventArchiveMaxDuration": "6h"'
printf "%s" "$api_display_camera" | grep -q '"eventArchiveMaxAge": "30d"'
printf "%s" "$api_display_camera" | grep -q '"timelapseEnabled": true'
printf "%s" "$api_display_camera" | grep -q '"timelapseFramesPerHour": 12'
printf "%s" "$api_display_camera" | grep -q '"timelapseRetentionDays": "14d"'
printf "%s" "$api_display_camera" | grep -q '"timelapsePlaybackFps": 15'
printf "%s" "$api_display_camera" | grep -q '"directArchiveVideoTimelineRepairMode": "auto"'
printf "%s" "$api_display_camera" | grep -q '"audioCodec": "aac"'
display_camera_groups="$(printf "%s" "$api_display_camera" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo implode(",", $d["camera"]["groupIds"] ?? []);')"
test "$display_camera_groups" = "1,2"
api_duplicate_camera_status="$(
  curl -sS -o "$STATE_DIR/api_duplicate_camera_name.json" -w '%{http_code}' -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"displayName":"Display Smoke Cam","sourceUrl":"rtsp://example.invalid/display-duplicate","serverId":1,"dvrStreamName":"display-smoke-cam-duplicate","skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
test "$api_duplicate_camera_status" = "409"
grep -q '"code": "camera_name_exists"' "$STATE_DIR/api_duplicate_camera_name.json"
api_display_camera_by_stream="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras/display-smoke-cam")"
printf "%s" "$api_display_camera_by_stream" | grep -q '"displayName": "Display Smoke Cam"'
api_display_camera_patch_by_stream="$(
  curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' \
    -d '{"retentionDays":"9d","skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras/display-smoke-cam"
)"
printf "%s" "$api_display_camera_patch_by_stream" | grep -q '"retentionDays": "9d"'
api_numeric_stream_camera="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"displayName":"Numeric Stream Cam","sourceUrl":"rtsp://example.invalid/numeric","serverId":1,"dvrStreamName":"1","skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
printf "%s" "$api_numeric_stream_camera" | grep -q '"dvrStreamName": "1"'
api_numeric_id_priority="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras/1")"
printf "%s" "$api_numeric_id_priority" | grep -q '"id": 1'
if printf "%s" "$api_numeric_id_priority" | grep -q '"Numeric Stream Cam"'; then
  echo "camera id/name conflict did not prefer id" >&2
  exit 1
fi
api_dotted_stream_camera="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"displayName":"Dotted Stream Cam","sourceUrl":"rtsp://example.invalid/dotted","serverId":1,"dvrStreamName":"camera.test-1","skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
printf "%s" "$api_dotted_stream_camera" | grep -q '"dvrStreamName": "camera.test-1"'
api_dotted_camera_by_stream="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras/camera.test-1")"
printf "%s" "$api_dotted_camera_by_stream" | grep -q '"displayName": "Dotted Stream Cam"'
api_generated_camera="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"displayName":"Домофон. г. Сухум, ул. Киараз 9, п1","sourceUrl":"rtsp://example.invalid/generated","serverId":1,"skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
printf "%s" "$api_generated_camera" | grep -q '"dvrStreamName": "domofon-g-sukhum-ul-kiaraz-9-p1"'
api_leading_dot_stream_status="$(
  curl -sS -o "$STATE_DIR/api_leading_dot_stream.json" -w '%{http_code}' -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"displayName":"Leading Dot Stream","sourceUrl":"rtsp://example.invalid/leading-dot","serverId":1,"dvrStreamName":".hidden","skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
test "$api_leading_dot_stream_status" = "422"
grep -q '"code": "invalid_stream_name"' "$STATE_DIR/api_leading_dot_stream.json"
api_invalid_stream_status="$(
  curl -sS -o "$STATE_DIR/api_invalid_stream.json" -w '%{http_code}' -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"displayName":"Bad Stream","sourceUrl":"rtsp://example.invalid/bad","serverId":1,"dvrStreamName":"Bad Stream, 1","skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
test "$api_invalid_stream_status" = "422"
grep -q '"code": "invalid_stream_name"' "$STATE_DIR/api_invalid_stream.json"
api_invalid_camera_group_status="$(
  curl -sS -o "$STATE_DIR/api_invalid_camera_group.json" -w '%{http_code}' -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"displayName":"Bad Group Cam","sourceUrl":"rtsp://example.invalid/bad-group","serverId":1,"dvrStreamName":"bad-group-cam","groupIds":[99999],"skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
test "$api_invalid_camera_group_status" = "422"
grep -q '"field": "groupIds"' "$STATE_DIR/api_invalid_camera_group.json"
bad_group_cam_count="$(
  php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$stmt = \SesamePortal\DB::pdo()->prepare('SELECT COUNT(*) FROM cameras WHERE dvr_stream_name = ?');
$stmt->execute(['bad-group-cam']);
echo (string)$stmt->fetchColumn();
PHP
)"
test "$bad_group_cam_count" = "0"
api_technical_camera="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"sourceUrl":"rtsp://example.invalid/technical","serverId":1,"dvrStreamName":"technical-only-cam","skipSync":true}' \
    "http://127.0.0.1:$PORT/api/portal/v1/cameras"
)"
printf "%s" "$api_technical_camera" | grep -q '"name": "technical-only-cam"'
printf "%s" "$api_technical_camera" | grep -q '"displayName": "technical-only-cam"'
api_accessible="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras?scope=accessible&filter=group:1")"
printf "%s" "$api_accessible" | grep -q '"Smoke Cam"'
printf "%s" "$api_accessible" | grep -q '"Read Only Cam"'
api_admin_group_filter="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras?filter=group:1&pageSize=100")"
printf "%s" "$api_admin_group_filter" | grep -q '"Smoke Cam"'
printf "%s" "$api_admin_group_filter" | grep -q '"Read Only Cam"'
printf "%s" "$api_admin_group_filter" | grep -q '"Display Smoke Cam"'
! printf "%s" "$api_admin_group_filter" | grep -q '"technical-only-cam"'
api_admin_group_id_filter="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras?groupID=1&pageSize=100")"
printf "%s" "$api_admin_group_id_filter" | grep -q '"Smoke Cam"'
printf "%s" "$api_admin_group_id_filter" | grep -q '"Read Only Cam"'
api_admin_group_ids_filter="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras?groupIds=2,3&pageSize=100")"
printf "%s" "$api_admin_group_ids_filter" | grep -q '"Read Only Cam"'
printf "%s" "$api_admin_group_ids_filter" | grep -q '"Display Smoke Cam"'
! printf "%s" "$api_admin_group_ids_filter" | grep -q '"Smoke Cam"'
api_admin_numeric_group_filter="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/cameras?filter=1&pageSize=100")"
printf "%s" "$api_admin_numeric_group_filter" | grep -q '"Smoke Cam"'
printf "%s" "$api_admin_numeric_group_filter" | grep -q '"Read Only Cam"'
api_group="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/groups/1")"
printf "%s" "$api_group" | grep -q '"id": 1'
printf "%s" "$api_group" | grep -q '"parentGroupId": null'
printf "%s" "$api_group" | grep -q '"childGroupIds"'
printf "%s" "$api_group" | grep -q '"Smoke Subgroup"'
printf "%s" "$api_group" | grep -q '"userIds"'
printf "%s" "$api_group" | grep -q '"cameraIds"'
api_groups_search="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/groups?q=sMoKe%20sUb")"
printf "%s" "$api_groups_search" | grep -q '"Smoke Subgroup"'
api_group_children="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/groups/1/children")"
printf "%s" "$api_group_children" | grep -q '"Smoke Subgroup"'
printf "%s" "$api_group_children" | grep -q '"childGroupIds"'
api_created_group="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"name":"API Smoke Group","description":"api","userIds":[1],"cameraIds":[1]}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups"
)"
api_group_id="$(printf "%s" "$api_created_group" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["group"]["id"] ?? "";')"
test -n "$api_group_id"
api_duplicate_name_group="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"name":"API Smoke Group","description":"api duplicate name","userIds":[1],"cameraIds":[2]}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups"
)"
api_duplicate_name_group_id="$(printf "%s" "$api_duplicate_name_group" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["group"]["id"] ?? "";')"
test -n "$api_duplicate_name_group_id"
test "$api_duplicate_name_group_id" != "$api_group_id"
printf "%s" "$api_duplicate_name_group" | grep -q '"name": "API Smoke Group"'
printf "%s" "$api_duplicate_name_group" | grep -q '"api duplicate name"'
duplicate_name_count="$(
  php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$stmt = \SesamePortal\DB::pdo()->prepare('SELECT COUNT(*) FROM portal_groups WHERE name = ?');
$stmt->execute(['API Smoke Group']);
echo (string)$stmt->fetchColumn();
PHP
)"
test "$duplicate_name_count" = "2"
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_duplicate_name_group_id/cameras" | grep -q '"Read Only Cam"'
api_invalid_group_camera_status="$(
  curl -sS -o "$STATE_DIR/api_invalid_group_camera.json" -w '%{http_code}' -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"name":"API Invalid Camera Link Group","cameraIds":[99999]}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups"
)"
test "$api_invalid_group_camera_status" = "422"
grep -q '"field": "cameraIds"' "$STATE_DIR/api_invalid_group_camera.json"
invalid_group_count="$(
  php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$stmt = \SesamePortal\DB::pdo()->prepare('SELECT COUNT(*) FROM portal_groups WHERE name = ?');
$stmt->execute(['API Invalid Camera Link Group']);
echo (string)$stmt->fetchColumn();
PHP
)"
test "$invalid_group_count" = "0"
api_child_group="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"name":"API Smoke Subgroup","description":"api child"}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/children"
)"
api_child_parent="$(printf "%s" "$api_child_group" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["group"]["parentGroupId"] ?? "";')"
test "$api_child_parent" = "$api_group_id"
api_child_group_id="$(printf "%s" "$api_child_group" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["group"]["id"] ?? "";')"
test -n "$api_child_group_id"
api_explicit_group="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"id":9001,"name":"API Explicit Group","description":"explicit id"}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups"
)"
printf "%s" "$api_explicit_group" | grep -q '"id": 9001'
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/groups/9001" | grep -q '"API Explicit Group"'
api_explicit_child="$(
  curl -fsS -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"id":"9002","name":"API Explicit Subgroup","description":"explicit child id"}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups/9001/children"
)"
printf "%s" "$api_explicit_child" | grep -q '"id": 9002'
printf "%s" "$api_explicit_child" | grep -q '"parentGroupId": 9001'
duplicate_group_id_status="$(
  curl -sS -o "$STATE_DIR/api_duplicate_group_id.json" -w '%{http_code}' -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"id":9001,"name":"API Duplicate Explicit Group"}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups"
)"
test "$duplicate_group_id_status" = "409"
grep -q '"code": "group_id_exists"' "$STATE_DIR/api_duplicate_group_id.json"
invalid_group_id_status="$(
  curl -sS -o "$STATE_DIR/api_invalid_group_id.json" -w '%{http_code}' -b "$COOKIE_JAR" -H 'Content-Type: application/json' \
    -d '{"id":"bad","name":"API Invalid Explicit Group"}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups"
)"
test "$invalid_group_id_status" = "422"
grep -q '"code": "validation_failed"' "$STATE_DIR/api_invalid_group_id.json"
group_id_change_status="$(
  curl -sS -o "$STATE_DIR/api_group_id_change.json" -w '%{http_code}' -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' \
    -d '{"id":9003,"name":"API Explicit Group Renamed"}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups/9001"
)"
test "$group_id_change_status" = "422"
grep -q '"id cannot be changed"' "$STATE_DIR/api_group_id_change.json"
cycle_status="$(
  curl -sS -o /dev/null -w '%{http_code}' -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' \
    -d "{\"parentGroupId\":$api_child_group_id}" \
    "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id"
)"
test "$cycle_status" = "422"
api_group_users="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/users")"
printf "%s" "$api_group_users" | grep -q '"userIds"'
printf "%s" "$api_group_users" | grep -q '"login": "admin"'
api_group_cameras="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/cameras")"
printf "%s" "$api_group_cameras" | grep -q '"cameraIds"'
printf "%s" "$api_group_cameras" | grep -q '"Smoke Cam"'
assert_member_ids() {
  php -r '
    $members = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if ($argv[3] !== "") $members = $members[$argv[3]];
    exit(($members[$argv[1]] ?? null) === json_decode($argv[2], true) ? 0 : 1);
  ' "$1" "$2" "${3:-}"
}
reject_group_members() {
  local status
  status="$(curl -sS -b "$COOKIE_JAR" -X "$1" -H 'Content-Type: application/json' \
    -d "$2" -o "$STATE_DIR/group_error.json" -w '%{http_code}' "$members_url")"
  if [[ "$status" != "${3:-422}" ]] || ! grep -Fq "\"code\": \"${4:-validation_failed}\"" "$STATE_DIR/group_error.json"; then
    echo "Unexpected response to $1 $members_url with body '$2': HTTP $status" >&2
    exit 1
  fi
}
for resource in users cameras; do
  members_url="http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/$resource"
  ids_key="${resource%s}Ids"
  for method in PUT PATCH POST DELETE; do
    reject_group_members "$method" ''
    reject_group_members "$method" '{"typo":[2]}'
    reject_group_members "$method" '{}' 400 invalid_json
    reject_group_members "$method" "{\"$ids_key\":[],\"ids\":[2]}"
    for value in null '""' '{}' '{"0":2}' '[0]' '[true]' '[1.5]' '[2,"bad"]' '[1,null]' '[1,{}]'; do
      reject_group_members "$method" "{\"$ids_key\":$value}"
    done
    if [[ "$method" != DELETE ]]; then
      reject_group_members "$method" "{\"$ids_key\":[1,99999]}"
    fi
    curl -fsS -b "$COOKIE_JAR" "$members_url" | assert_member_ids "$ids_key" '[1]'
  done
  # Removing an absent link is idempotent.
  curl -fsS -b "$COOKIE_JAR" -X DELETE -H 'Content-Type: application/json' \
    -d '{"ids":[99999]}' "$members_url" | assert_member_ids "$ids_key" '[1]'
  # Only an explicit empty list clears membership. Both alternative keys still work.
  reject_group_members POST '{"ids":[]}'
  reject_group_members DELETE '{"ids":[]}'
  curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' \
    -d '{"ids":[]}' "$members_url" | assert_member_ids "$ids_key" '[]'
  curl -fsS -b "$COOKIE_JAR" -X PUT -H 'Content-Type: application/json' \
    -d "{\"${resource%s}_ids\":[1]}" "$members_url" | assert_member_ids "$ids_key" '[1]'
done
# Editing either end of the relationship must reject the entire invalid list.
for resource in users cameras; do
  members_url="http://127.0.0.1:$PORT/api/portal/v1/$resource"
  if [[ "$resource" == users ]]; then
    reject_group_members POST '{"login":"invalid-membership","password":"example","groupIds":{}}'
  else
    reject_group_members POST '{"displayName":"Invalid membership","dvrControlMode":"read_only","groupIds":{}}'
  fi
  members_url="$members_url/1"
  key="${resource%s}"
  original="$(curl -fsS -b "$COOKIE_JAR" "$members_url" | php -r '
    $row = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR)[$argv[1]];
    echo json_encode($row["groupIds"]);
  ' "$key")"
  [[ "$original" != '[]' ]]
  for method in PUT PATCH; do
    reject_group_members "$method" '{"groupIds":[],"group_ids":[1]}'
    for value in null '""' '{}' '{"0":1}' '[0]' '[true]' '[1.5]' '[1,"bad"]' '[1,{}]' '[1,99999]'; do
      reject_group_members "$method" "{\"groupIds\":$value}"
    done
    curl -fsS -b "$COOKIE_JAR" -X "$method" -H 'Content-Type: application/json' \
      -d '{"skipSync":true}' "$members_url" | assert_member_ids groupIds "$original" "$key"
  done
  curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' \
    -d '{"groupIds":[],"skipSync":true}' "$members_url" | assert_member_ids groupIds '[]' "$key"
  curl -fsS -b "$COOKIE_JAR" -X PUT -H 'Content-Type: application/json' \
    -d "{\"group_ids\":$original,\"skipSync\":true}" "$members_url" | assert_member_ids groupIds "$original" "$key"
done
# A failed audit write must roll back even an explicitly requested clear.
members_url="http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/cameras"
php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
\SesamePortal\DB::pdo()->exec("CREATE TRIGGER fail_member_audit BEFORE INSERT ON audit_logs
    WHEN NEW.action = 'group.members.replace' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
PHP
reject_group_members PATCH '{"cameraIds":[]}' 500 internal_error
grep -Fq '"message": "Internal server error"' "$STATE_DIR/group_error.json"
php -r 'require getenv("ROOT") . "/app/Portal.php"; \SesamePortal\DB::pdo()->exec("DROP TRIGGER fail_member_audit");'
curl -fsS -b "$COOKIE_JAR" "$members_url" | assert_member_ids cameraIds '[1]'
members_url="http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id"
reject_group_members PATCH '{"userIds":[],"cameraIds":null}'
curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' \
  -d '{"description":"keep memberships"}' "$members_url" | php -r '
    $group = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR)["group"];
    exit($group["userIds"] === [1] && $group["cameraIds"] === [1] ? 0 : 1);
  '
api_group_users_empty="$(
  curl -fsS -b "$COOKIE_JAR" -X PUT -H 'Content-Type: application/json' \
    -d '{"userIds":[]}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/users"
)"
printf "%s" "$api_group_users_empty" | grep -q '"userIds": \[\]'
api_group_users_added="$(
  curl -fsS -b "$COOKIE_JAR" -X POST -H 'Content-Type: application/json' \
    -d '{"userIds":[1]}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/users"
)"
printf "%s" "$api_group_users_added" | grep -q '"login": "admin"'
api_group_cameras_empty="$(
  curl -fsS -b "$COOKIE_JAR" -X DELETE -H 'Content-Type: application/json' \
    -d '{"cameraIds":[1]}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/cameras"
)"
printf "%s" "$api_group_cameras_empty" | grep -q '"cameraIds": \[\]'
curl -fsS -b "$COOKIE_JAR" -X PUT -H 'Content-Type: application/json' \
  -d '{"cameraIds":[1]}' \
  "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id/cameras" | grep -q '"Smoke Cam"'
api_patched_group="$(
  curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' \
    -d '{"description":"api patched","cameraIds":[1]}' \
    "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id"
)"
printf "%s" "$api_patched_group" | grep -q "api patched"
curl -fsS -b "$COOKIE_JAR" -X DELETE "http://127.0.0.1:$PORT/api/portal/v1/groups/$api_group_id" | grep -q '"ok": true'
api_static="$(
  curl -fsS -b "$COOKIE_JAR" -X POST \
    "http://127.0.0.1:$PORT/api/portal/v1/users/1/static-token"
)"
STATIC_TOKEN="$(printf "%s" "$api_static" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["token"] ?? "";')"
test -n "$STATIC_TOKEN"
curl -fsS -H "Authorization: Bearer $STATIC_TOKEN" "http://127.0.0.1:$PORT/api/portal/v1/me" | grep -q '"login": "admin"'
api_static_replace="$(
  curl -fsS -b "$COOKIE_JAR" -X POST \
    "http://127.0.0.1:$PORT/api/portal/v1/users/1/static-token"
)"
STATIC_TOKEN_REPLACED="$(printf "%s" "$api_static_replace" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["token"] ?? "";')"
test -n "$STATIC_TOKEN_REPLACED"
test "$STATIC_TOKEN_REPLACED" != "$STATIC_TOKEN"
old_static_denied="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    -H "Authorization: Bearer $STATIC_TOKEN" \
    "http://127.0.0.1:$PORT/api/portal/v1/me"
)"
test "$old_static_denied" = "401"
curl -fsS -H "Authorization: Bearer $STATIC_TOKEN_REPLACED" "http://127.0.0.1:$PORT/api/portal/v1/me" | grep -q '"login": "admin"'
STATIC_TOKEN="$STATIC_TOKEN_REPLACED"
api_daily_denied="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    -H "Authorization: Bearer $TOKEN" \
    "http://127.0.0.1:$PORT/api/portal/v1/me"
)"
test "$api_daily_denied" = "401"
admin_users_static="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/users?q=admin&lang=ru")"
printf "%s" "$admin_users_static" | grep -q "Заменить статический токен"
printf "%s" "$admin_users_static" | grep -q "Старый статический токен сразу перестанет работать"
printf "%s" "$admin_users_static" | grep -q ">есть<"
curl -fsS -H "X-Portal-Token: $STATIC_TOKEN" "http://127.0.0.1:$PORT/api/portal/v1/cameras?scope=accessible&pageSize=1" | grep -q '"pageSize": 1'
curl -fsS -b "$COOKIE_JAR" -X PUT "http://127.0.0.1:$PORT/api/portal/v1/favorites/1" | grep -q '"favorite": true'
curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/api/portal/v1/favorites" | grep -q '"cameraIds"'
curl -fsS -b "$COOKIE_JAR" -X DELETE "http://127.0.0.1:$PORT/api/portal/v1/favorites/1" | grep -q '"favorite": false'
curl -fsS -H "Authorization: Bearer sp_smoke_user_token" -X PUT "http://127.0.0.1:$PORT/api/portal/v1/favorites/1" | grep -q '"favorite": true'
plain_user_favorites="$(
  curl -fsS -H "Authorization: Bearer sp_smoke_user_token" \
    "http://127.0.0.1:$PORT/api/portal/v1/favorites"
)"
plain_user_favorite_ids="$(printf "%s" "$plain_user_favorites" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo implode(",", $d["cameraIds"] ?? []);')"
test "$plain_user_favorite_ids" = "1"
curl -fsS -H "Authorization: Bearer sp_smoke_user_token" -X DELETE "http://127.0.0.1:$PORT/api/portal/v1/favorites/1" | grep -q '"favorite": false'
curl -fsS -b "$COOKIE_JAR" -X DELETE "http://127.0.0.1:$PORT/api/portal/v1/users/1/static-token" | grep -q '"ok": true'
revoked_static_denied="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    -H "Authorization: Bearer $STATIC_TOKEN" \
    "http://127.0.0.1:$PORT/api/portal/v1/me"
)"
test "$revoked_static_denied" = "401"
static_token_audit="$(
  php <<'PHP'
<?php
require getenv('ROOT') . '/app/Portal.php';
$rows = \SesamePortal\DB::pdo()->query("SELECT action || ' ' || details FROM audit_logs WHERE action LIKE 'user.static_token.%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
echo implode("\n", $rows);
PHP
)"
grep -q "user.static_token.issue user_id=1 login=admin" <<<"$static_token_audit"
grep -q "user.static_token.replace user_id=1 login=admin" <<<"$static_token_audit"
grep -q "user.static_token.revoke user_id=1 login=admin" <<<"$static_token_audit"
grep -q "previous=yes" <<<"$static_token_audit"
admin_users_revoked="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/users?q=admin&lang=ru")"
printf "%s" "$admin_users_revoked" | grep -q "Выпустить статический токен"
printf "%s" "$admin_users_revoked" | grep -q ">нет<"

denied="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=bad&camera=missing"
)"
test "$denied" = "403"
unknown_plain="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=sp_smoke_user_token&name=rbt-only-stream"
)"
test "$unknown_plain" = "403"
daily_token_qs="$(TOKEN="$TOKEN" php -r 'echo rawurlencode(getenv("TOKEN"));')"
unknown_daily="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=$daily_token_qs&name=rbt-only-stream"
)"
test "$unknown_daily" = "403"
authbackend_admin_static="$(
  curl -fsS -b "$COOKIE_JAR" -X POST "http://127.0.0.1:$PORT/api/portal/v1/users/1/static-token"
)"
admin_authbackend_token="$(printf "%s" "$authbackend_admin_static" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["token"] ?? "";')"
test -n "$admin_authbackend_token"
admin_authbackend_token_qs="$(TOKEN="$admin_authbackend_token" php -r 'echo rawurlencode(getenv("TOKEN"));')"
unknown_admin="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=$admin_authbackend_token_qs&name=rbt-only-stream"
)"
test "$unknown_admin" = "200"

qs="$(TOKEN="$TOKEN" php -r 'echo rawurlencode("token=" . getenv("TOKEN"));')"
allowed="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=NonAvailable&qs=$qs&name=smoke-cam"
)"
test "$allowed" = "200"
ptz_daily="$(
  curl -fsS \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=NonAvailable&qs=$qs&name=smoke-cam&proto=ptz&user_id=forged"
)"
printf "%s" "$ptz_daily" | php -r '$d=json_decode(stream_get_contents(STDIN), true); exit(($d["ptz_allowed"] ?? null) === true && ($d["user_id"] ?? null) === "1" ? 0 : 1);'
ptz_static="$(
  curl -fsS \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=$admin_authbackend_token_qs&name=smoke-cam&proto=ptz"
)"
test "$ptz_static" = "$ptz_daily"
ptz_denied="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=bad&name=smoke-cam&proto=ptz&ptz_allowed=true&user_id=1"
)"
test "$ptz_denied" = "403"
plain_qs="$(php -r 'echo rawurlencode("token=sp_smoke_user_token");')"
hidden_ptz="$(
  curl -fsS \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=NonAvailable&qs=$plain_qs&name=smoke-cam&proto=ptz&dvr=false"
)"
printf "%s" "$hidden_ptz" | php -r '$d=json_decode(stream_get_contents(STDIN), true); exit(($d["ptz_allowed"] ?? null) === false && ($d["user_id"] ?? null) === "2" && ($d["allowed_dvr_ranges"] ?? null) === [] ? 0 : 1);'
user_url="http://127.0.0.1:$PORT/api/portal/v1/users/2"
playback_url="http://127.0.0.1:$PORT/api/sesamedvr/auth?token=sp_smoke_user_token&name=smoke-cam"
curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"playbackIpRanges":"192.0.2.0/24"}' "$user_url" >/dev/null
test "$(curl -s -o /dev/null -w '%{http_code}' -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"playbackIpRanges":"invalid"}' "$user_url")" = 422
curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"adminComment":"keep IP ranges"}' "$user_url" >/dev/null
test "$(curl -s -o /dev/null -w '%{http_code}' "$playback_url&ip=192.0.2.10")" = 200
test "$(curl -s -o /dev/null -w '%{http_code}' "$playback_url&ip=198.51.100.10")" = 403
test "$(curl -s -o /dev/null -w '%{http_code}' -H "$viewer_header" -H 'X-Forwarded-For: 192.0.2.10' "http://127.0.0.1:$PORT/api/portal/v1/me")" = 403
test "$(curl -s -o /dev/null -w '%{http_code}' -H "$viewer_header" -H 'X-Forwarded-For: 192.0.2.10' "$playback_api/1/playback")" = 403
test "$(curl -s -o /dev/null -w '%{http_code}' -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"maxSessions":-1}' "$user_url")" = 422
curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"maxSessions":2}' "$user_url" | grep -q '"maxSessions": 2'
test "$(curl -s -o /dev/null -w '%{http_code}' "$playback_url&ip=192.0.2.10")" = 403
curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"maxSessions":0}' "$user_url" >/dev/null
ptz_user="$(curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"ptzAllowed":true,"playbackIpRanges":""}' "$user_url")"
printf "%s" "$ptz_user" | grep -q '"ptzAllowed": true'
ptz_preserved="$(curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"adminComment":"ptz fixture"}' "http://127.0.0.1:$PORT/api/portal/v1/users/2")"
printf "%s" "$ptz_preserved" | grep -q '"ptzAllowed": true'
ptz_granted="$(curl -fsS "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=sp_smoke_user_token&name=smoke-cam&proto=ptz")"
printf "%s" "$ptz_granted" | php -r '$d=json_decode(stream_get_contents(STDIN), true); exit(($d["ptz_allowed"] ?? null) === true ? 0 : 1);'
ptz_edit="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/users?edit=2")"
printf "%s" "$ptz_edit" | grep -F -q 'name="ptz_allowed" checked'
ptz_revoked="$(curl -fsS -b "$COOKIE_JAR" -X PATCH -H 'Content-Type: application/json' -d '{"ptz_allowed":false}' "http://127.0.0.1:$PORT/api/portal/v1/users/2")"
printf "%s" "$ptz_revoked" | grep -q '"ptzAllowed": false'
ptz_denied_again="$(curl -fsS "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=sp_smoke_user_token&name=smoke-cam&proto=ptz")"
printf "%s" "$ptz_denied_again" | php -r '$d=json_decode(stream_get_contents(STDIN), true); exit(($d["ptz_allowed"] ?? null) === false ? 0 : 1);'
hidden_live="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=NonAvailable&qs=$plain_qs&name=smoke-cam&proto=hls&dvr=false"
)"
test "$hidden_live" = "200"
hidden_player="$(
  curl -fsS \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=NonAvailable&qs=$plain_qs&name=smoke-cam&proto=player&dvr=false"
)"
printf "%s" "$hidden_player" | grep -q '"allowed_dvr_ranges":\[\]'
printf "%s" "$hidden_player" | grep -q '"playerOverlays":\['
printf "%s" "$hidden_player" | grep -q '"imageUrl":"https://apsny.camera/player/logo.png"'
hidden_ranges="$(
  curl -fsS \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=NonAvailable&qs=$plain_qs&name=smoke-cam&proto=player&dvr=true"
)"
printf "%s" "$hidden_ranges" | grep -q '"allowed_dvr_ranges":\[\]'
printf "%s" "$hidden_ranges" | grep -q '"playerOverlays":\['
hidden_archive_hls="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?token=NonAvailable&qs=$plain_qs&name=smoke-cam&proto=hls&dvr=true"
)"
test "$hidden_archive_hls" = "403"
archive_uri="$(TOKEN="$TOKEN" php -r 'echo rawurlencode("/smoke-cam/archive-1700000000-60.mp4?token=" . getenv("TOKEN"));')"
archive_allowed="$(
  curl -sS -o /dev/null -w '%{http_code}' -H 'X-Forwarded-For: 203.0.113.9' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?uri=$archive_uri"
)"
test "$archive_allowed" = "200"
hidden_archive_uri="$(php -r 'echo rawurlencode("/smoke-cam/archive-1700000000-60.mp4?token=sp_smoke_user_token");')"
hidden_archive_allowed="$(
  curl -sS -o /dev/null -w '%{http_code}' \
    "http://127.0.0.1:$PORT/api/sesamedvr/auth?uri=$hidden_archive_uri"
)"
test "$hidden_archive_allowed" = "403"
archive_audit_page="$(curl -fsS -b "$COOKIE_JAR" "http://127.0.0.1:$PORT/admin/audit?q=archive.download&action=archive.download&actor=1")"
printf "%s" "$archive_audit_page" | grep -q "archive.download"
printf "%s" "$archive_audit_page" | grep -q "camera_id=1"
printf "%s" "$archive_audit_page" | grep -q "from=1700000000"
printf "%s" "$archive_audit_page" | grep -q "duration=60"
printf "%s" "$archive_audit_page" | grep -q "ip=203.0.113.9"

php "$ROOT/tests/video_walls_http.php" "$PORT"
echo "http smoke ok"
