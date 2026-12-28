<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/Portal.php';

use SesamePortal\App;
use SesamePortal\Config;
use SesamePortal\DB;
use SesamePortal\TokenService;
use SesamePortal\Util;

// All fixtures stay in memory; never open a configured portal database.
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('PRAGMA foreign_keys = ON');
(new ReflectionProperty(DB::class, 'pdo'))->setValue(null, $pdo);
(new ReflectionProperty(DB::class, 'driver'))->setValue(null, 'sqlite');
(new ReflectionProperty(Config::class, 'config'))->setValue(null, [
    'timezone' => 'UTC',
    'app_secret' => 'static-token-test-installation-secret',
    'hidden_archive_player_overlays' => [[
        'type' => 'imageLink',
        'imageUrl' => 'https://example.invalid/logo.png',
    ]],
]);
DB::migrate();

$count = 0;
function check(bool $ok, string $message): void
{
    global $count;
    $count++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function authRequest(array $params): array
{
    $_GET = $params;
    $_SERVER = ['REMOTE_ADDR' => '127.0.0.1'];
    http_response_code(200);
    ob_start();
    try {
        (new ReflectionMethod(App::class, 'authBackend'))->invoke(null);
        return [http_response_code(), (string)ob_get_contents()];
    } finally {
        ob_end_clean();
    }
}

function allowedPtz(array $params, string $userId, bool $ptzAllowed = true): array
{
    [$status, $body] = authRequest($params + ['proto' => 'ptz', 'name' => 'cam-1']);
    check($status === 200, 'Expected PTZ authorization');
    $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    check(($payload['ptz_allowed'] ?? null) === $ptzAllowed, 'PTZ grant must match user permission');
    check(($payload['user_id'] ?? null) === $userId, 'Trusted stable string user ID');
    return $payload;
}

function deniedPtz(array $params, string $reason = "denied\n"): void
{
    [$status, $body] = authRequest($params + ['proto' => 'ptz', 'name' => 'cam-1']);
    check($status === 403 && $body === $reason, 'Denied request must not grant PTZ');
}

$now = Util::now();
foreach ([['admin', 'admin'], ['viewer', 'user']] as [$login, $role]) {
    $pdo->prepare('INSERT INTO users(login, password_hash, role, daily_token, daily_token_date, static_token_hash, created_at) VALUES(?, ?, ?, ?, ?, ?, ?)')
        ->execute([$login, 'unused', $role, 'daily-' . $login, '2026-09-15', password_hash('sp_' . $login, PASSWORD_DEFAULT), $now]);
}
$pdo->prepare('INSERT INTO dvr_servers(name, base_url, created_at) VALUES(?, ?, ?)')
    ->execute(['Fixture', 'https://dvr.example.invalid', $now]);
foreach (['Allowed', 'Private'] as $name) {
    $pdo->prepare('INSERT INTO portal_groups(name, created_at) VALUES(?, ?)')->execute([$name, $now]);
}
$pdo->exec('INSERT INTO user_groups VALUES(2, 1)');
for ($i = 1; $i <= 2; $i++) {
    $pdo->prepare('INSERT INTO cameras(name, source_url, server_id, dvr_stream_name, created_at, updated_at) VALUES(?, ?, 1, ?, ?, ?)')
        ->execute(['Camera ' . $i, 'rtsp://example.invalid/' . $i, 'cam-' . $i, $now, $now]);
    $pdo->prepare('INSERT INTO camera_groups VALUES(?, ?)')->execute([$i, $i]);
}

// Simulate upgrading a database with existing users, then repeat the migration.
$pdo->exec('ALTER TABLE users DROP COLUMN ptz_allowed');
$pdo->exec('ALTER TABLE users DROP COLUMN skip_mp4_watermark');
$pdo->exec('DROP INDEX idx_users_static_token_hmac');
$pdo->exec('ALTER TABLE users DROP COLUMN static_token_hmac');
DB::migrate();
check((int)$pdo->query('SELECT SUM(ptz_allowed) FROM users')->fetchColumn() === 0, 'Existing users default to PTZ off');
check((int)$pdo->query('SELECT COUNT(*) FROM users WHERE skip_mp4_watermark = 0')->fetchColumn() === 2, 'Migration grants no MP4 exemptions');
check((int)$pdo->query('SELECT COUNT(*) FROM users WHERE static_token_hash IS NOT NULL AND static_token_hmac IS NULL')->fetchColumn() === 2, 'Schema upgrade leaves existing tokens usable until presented');
check((int)$pdo->query("SELECT \"unique\" FROM pragma_index_list('users') WHERE name='idx_users_static_token_hmac'")->fetchColumn() === 1, 'Static token digest has a unique index');

$export = ['operation' => 'archive_mp4_export', 'name' => 'cam-1', 'proto' => 'hls', 'dvr' => 'true', 'token' => 'sp_viewer'];
check(authRequest($export) === [200, "ok\n"], 'Unmarked export keeps remux');
$pdo->exec('UPDATE cameras SET watermark_enabled = 1, watermark_intensity = 27 WHERE id = 1');
[$status, $body] = authRequest($export + ['login' => 'spoof', 'watermark' => '0', 'skip_mp4_watermark' => '1', 'skipMp4Watermark' => 'true']);
check($status === 200 && json_decode($body, true) === ['export_watermark' => ['login' => 'viewer', 'intensity' => 27]], 'Only the authorized identity and camera supply the mark');
check(authRequest(array_diff_key($export, ['operation' => 1])) === [200, "ok\n"], 'No export policy on normal playback');
$pdo->exec('UPDATE users SET skip_mp4_watermark = 1 WHERE id = 2');
DB::migrate();
foreach (['daily-viewer', 'sp_viewer'] as $token) {
    check(authRequest(['token' => $token] + $export) === [200, "ok\n"], 'MP4 exemption survives migration and applies to daily and static tokens');
}
check(json_decode(authRequest(['token' => 'daily-admin'] + $export)[1], true)['export_watermark']['login'] === 'admin', 'Other users including admins still receive watermarks');
check(authRequest(['name' => 'cam-2'] + $export)[0] === 403, 'Export respects camera ACL');
$pdo->exec('UPDATE users SET hide_archive = 1 WHERE id = 2');
check(authRequest($export)[0] === 403, 'Export respects hidden archive');
$pdo->exec('UPDATE users SET hide_archive = 0 WHERE id = 2');
$pdo->exec('UPDATE users SET max_sessions = 1 WHERE id = 2');
[$session] = SesamePortal\PortalSessions::admit($pdo->query('SELECT * FROM users WHERE id=2')->fetch(), null, true, null);
check(authRequest(['token' => $session] + $export) === [200, "ok\n"], 'Exemption also applies to a session token');
check(authRequest($export)[0] === 403, 'Exemption cannot bypass the session limit');
$pdo->exec('UPDATE users SET skip_mp4_watermark = 0 WHERE id = 2');
check(authRequest(['token' => $session] + $export) === [$status, $body], 'Session-bound download gets the same trusted login');
check(authRequest($export)[0] === 403, 'Static token cannot bypass a session limit for export');
$pdo->exec('DELETE FROM portal_sessions WHERE user_id = 2');
check(authRequest(['token' => $session] + $export)[0] === 403, 'A revoked session cannot start a download');
$pdo->exec('UPDATE users SET max_sessions = 0 WHERE id = 2');

foreach (['daily-admin', 'sp_admin'] as $token) {
    allowedPtz(['token' => $token], '1');
}
foreach (['daily-viewer', 'sp_viewer'] as $token) {
    allowedPtz(['token' => $token, 'ptz_allowed' => 'true', 'role' => 'admin'], '2', false);
}
$pdo->exec('UPDATE users SET ptz_allowed = 1 WHERE id = 2');
DB::migrate();
check((int)$pdo->query('SELECT ptz_allowed FROM users WHERE id = 2')->fetchColumn() === 1, 'Repeated migration preserves explicit PTZ permission');
foreach (['daily-viewer', 'sp_viewer'] as $token) {
    $payload = allowedPtz(['token' => $token, 'user_id' => 'forged-admin'], '2');
    check(array_keys($payload) === ['ptz_allowed', 'user_id'], 'No credentials in PTZ response');
}
allowedPtz(['token' => 'NonAvailable', 'qs' => 'token=daily-viewer', 'proto' => ' PTZ '], '2');
allowedPtz(['uri' => '/cam-1/ptz.json?token=daily-viewer'], '2');
allowedPtz(['token' => 'sp_admin', 'name' => 'external-stream'], '1');
deniedPtz(['token' => 'daily-admin', 'name' => 'external-stream']);
deniedPtz(['token' => 'sp_viewer', 'name' => 'external-stream']);
deniedPtz(['token' => 'daily-viewer', 'name' => 'cam-2']);
deniedPtz(['token' => 'daily-viewer', 'name' => '']);
deniedPtz(['token' => 'invalid']);
deniedPtz([]);

foreach (['player', 'hls', 'webrtc', ''] as $proto) {
    [$status, $body] = authRequest(['token' => 'daily-viewer', 'name' => 'cam-1', 'proto' => $proto]);
    check($status === 200 && $body === "ok\n", 'Existing playback response is unchanged');
}

$pdo->exec('UPDATE users SET hide_archive = 1 WHERE id = 2');
$rules = SesamePortal\PlaybackIpRanges::normalize("192.0.2.128/25, 2001:db8::/127\n198.51.100.3");
$pdo->prepare('UPDATE users SET playback_ip_ranges = ? WHERE id = 2')->execute([$rules]);
foreach (['sp_viewer', 'daily-viewer'] as $token) {
    foreach (['192.0.2.128', '192.0.2.255', '2001:db8::1', '198.51.100.3'] as $ip) {
        allowedPtz(['token' => $token, 'ip' => $ip], '2');
    }
    foreach (['192.0.2.127', '2001:db8::2', '198.51.100.4', 'unknown', ['192.0.2.128']] as $ip) {
        deniedPtz(['token' => $token, 'ip' => $ip]);
    }
    deniedPtz(['token' => $token, 'qs' => 'ip=192.0.2.128']);
}
foreach (['10.0.0.1/33', '::1/129', '192.0.2.0/-1', '127.1', ',', null] as $invalid) {
    check(SesamePortal\PlaybackIpRanges::normalize($invalid) === null, 'Reject invalid policy input');
}
check(SesamePortal\PlaybackIpRanges::allows('::/0', '2001:db8::2'), 'IPv6 /0');
check(!SesamePortal\PlaybackIpRanges::allows('::/0', '192.0.2.128'), 'IPv6 /0 excludes IPv4');
$pdo->exec("UPDATE users SET playback_ip_ranges = '' WHERE id = 2");
$pdo->exec('UPDATE users SET ptz_allowed = 0 WHERE id = 2');
$payload = allowedPtz(['token' => 'daily-viewer'], '2', false);
check(($payload['allowed_dvr_ranges'] ?? null) === [], 'PTZ denial preserves archive restriction');
allowedPtz(['token' => 'sp_viewer', 'uri' => '/cam-1/timeline_ranges.json'], '2', false);
$pdo->exec('UPDATE users SET ptz_allowed = 1 WHERE id = 2');
$payload = allowedPtz(['token' => 'daily-viewer'], '2');
check(($payload['allowed_dvr_ranges'] ?? null) === [], 'PTZ must preserve archive restriction');
check(!isset($payload['playerOverlays']), 'Player overlays do not belong in PTZ replies');
$payload = allowedPtz(['token' => 'daily-viewer', 'uri' => '/cam-1/timeline_ranges.json'], '2');
check(($payload['allowed_dvr_ranges'] ?? null) === [], 'Metadata capability also preserves PTZ');
[$status, $body] = authRequest(['token' => 'daily-viewer', 'name' => 'cam-1', 'proto' => 'player']);
$payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
check($status === 200 && $payload['allowed_dvr_ranges'] === [] && isset($payload['playerOverlays']), 'Existing player overlays and archive restriction');
check(!array_key_exists('ptz_allowed', $payload) && !array_key_exists('user_id', $payload), 'Normal player reply is unchanged');
deniedPtz(['token' => 'daily-viewer', 'uri' => '/cam-1/archive-1700000000-60.mp4'], "archive_denied\n");
[$status] = authRequest(['token' => 'daily-viewer', 'name' => 'cam-1', 'proto' => 'hls', 'dvr' => 'true']);
check($status === 403, 'Archive HLS is still denied');

$pdo->exec("UPDATE users SET daily_token = 'rotated-viewer', previous_daily_token = NULL WHERE id = 2");
deniedPtz(['token' => 'daily-viewer']);
allowedPtz(['token' => 'rotated-viewer'], '2');
allowedPtz(['token' => 'sp_viewer'], '2');
check((int)$pdo->query('SELECT COUNT(*) FROM users WHERE length(static_token_hmac) = 64 AND static_token_hash IS NULL')->fetchColumn() === 2, 'First use upgrades both legacy tokens');
$oldDigest = $pdo->query('SELECT static_token_hmac FROM users WHERE id = 2')->fetchColumn();
$key = hash_hkdf('sha256', 'static-token-test-installation-secret', 32, 'SesamePortal/static-token/v1');
check(hash_equals(hash_hmac('sha256', 'sp_viewer', $key), $oldDigest), 'Migration uses the installation-specific HMAC');
check((int)TokenService::userByStaticToken('sp_viewer')['id'] === 2, 'Existing link still identifies its owner');
check($pdo->query('SELECT static_token_hmac FROM users WHERE id = 2')->fetchColumn() === $oldDigest, 'Repeated use preserves the migrated digest');
$replacement = TokenService::issueStaticToken(2);
deniedPtz(['token' => 'sp_viewer']);
allowedPtz(['token' => $replacement], '2');
check((int)$pdo->query('SELECT COUNT(*) FROM users WHERE id = 2 AND length(static_token_hmac) = 64 AND static_token_hash IS NULL')->fetchColumn() === 1, 'New issuance stores HMAC only');
TokenService::revokeStaticToken(2);
deniedPtz(['token' => $replacement]);
check(!TokenService::hasStaticToken($pdo->query('SELECT * FROM users WHERE id = 2')->fetch()), 'Revocation clears both formats');
$pdo->prepare('UPDATE users SET static_token_hash = ? WHERE id = 2')->execute([password_hash('sp_race', PASSWORD_BCRYPT, ['cost' => 4])]);
$pdo->exec('CREATE TEMP TRIGGER revoke_on_upgrade BEFORE UPDATE OF static_token_hmac ON users WHEN NEW.id = 2 BEGIN
    UPDATE users SET static_token_hash = NULL WHERE id = 2;
    SELECT RAISE(IGNORE);
END');
deniedPtz(['token' => 'sp_race']);
$pdo->exec('DROP TRIGGER revoke_on_upgrade');
deniedPtz(['token' => 'sp_viewer']);
$pdo->exec('UPDATE users SET blocked = 1');
deniedPtz(['token' => 'rotated-viewer']);
deniedPtz(['token' => 'sp_admin']);
$pdo->exec('UPDATE users SET blocked = 0');
$pdo->exec('UPDATE portal_groups SET blocked = 1 WHERE id = 1');
deniedPtz(['token' => 'rotated-viewer']);
$pdo->exec('UPDATE portal_groups SET blocked = 0 WHERE id = 1');
$pdo->exec('UPDATE cameras SET blocked = 1 WHERE id = 1');
deniedPtz(['token' => 'rotated-viewer']);
deniedPtz(['token' => 'daily-admin']);
deniedPtz(['token' => 'sp_admin']);

echo "auth backend: {$count} checks passed\n";
