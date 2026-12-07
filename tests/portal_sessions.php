<?php
declare(strict_types=1);

use SesamePortal\{App,Auth,DB,PortalSessions,TokenService};

require dirname(__DIR__) . '/app/Portal.php';

function expectSession(bool $ok, string $what): void {
    if (!$ok) throw new RuntimeException($what);
}

$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
if (($argv[1] ?? '') === 'worker') {
    // Independent PHP processes, cookies and PDO connections, same database.
    session_save_path(getenv('SESAME_PORTAL_STATE_DIR'));
    DB::pdo();
    fwrite(STDOUT, "ready\n");
    fgets(STDIN);
    $ok = Auth::login('user', 'test-only-password', true);
    echo json_encode([$ok, Auth::$denial, $_SESSION['playback_token'] ?? null, $_COOKIE['sesame_portal_remember'] ?? null]);
    exit;
}

$dir = sys_get_temp_dir() . '/portal-sessions-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
putenv('SESAME_PORTAL_STATE_DIR=' . $dir);
putenv('SESAME_PORTAL_DB_DSN=sqlite:' . $dir . '/portal.sqlite');
session_save_path($dir);
register_shutdown_function(static function () use ($dir) {
    session_write_close();
    foreach (glob($dir . '/*') as $path) unlink($path);
    rmdir($dir);
});
DB::migrate();
$pdo = DB::pdo();
$pdo->prepare("INSERT INTO users(login,password_hash,role,created_at,daily_token) VALUES(?,?,'admin','now','legacy')")
    ->execute(['user', password_hash('test-only-password', PASSWORD_DEFAULT)]);
$user = $pdo->query('SELECT * FROM users')->fetch();
expectSession((int)$user['max_sessions'] === 0 && PortalSessions::allowsPortal($user), 'Unrestricted defaults');
$pdo->exec("UPDATE users SET max_sessions=1,playback_ip_ranges='192.0.2.0/24'");
$pdo->exec("INSERT INTO cameras(name,source_url,dvr_stream_name,created_at,updated_at) VALUES('cam','fixture','cam','now','now')");

$workers = [];
for ($i=0; $i<2; $i++) {
    $p = proc_open([PHP_BINARY, __FILE__, 'worker'], [['pipe','r'],['pipe','w'],STDERR], $pipes);
    expectSession(trim(fgets($pipes[1])) === 'ready', 'Worker started');
    $workers[] = [$p, $pipes];
}
foreach ($workers as [, $pipes]) { fwrite($pipes[0], "\n"); fclose($pipes[0]); }
$wins = $losses = 0;
foreach ($workers as [$p, $pipes]) {
    [$ok,$reason,$token,$cookie] = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
    fclose($pipes[1]);
    expectSession(proc_close($p) === 0, 'Worker exited normally');
    if ($ok) { $wins++; $winner=$token; $device=$cookie; }
    elseif ($reason === 'limit') $losses++;
}
expectSession($wins === 1 && $losses === 1, 'Exactly one concurrent login admitted');

function playbackResponse(string $token, string $ip, string $proto, array $capabilities): array {
    $_GET = ['name'=>'cam','ip'=>$ip,'token'=>$token,'proto'=>$proto] + $capabilities;
    http_response_code(200);
    ob_start();
    (new ReflectionMethod(App::class,'authBackend'))->invoke(null);
    return [http_response_code(), trim(ob_get_clean())];
}
function playbackStatus(string $token, string $ip, string $proto='hls', array $capabilities=['protected_segments'=>'1','supports_session_recheck'=>'1']): int {
    return playbackResponse($token, $ip, $proto, $capabilities)[0];
}
expectSession(playbackStatus($winner, '192.0.2.5') === 200, 'Incumbent still plays');
expectSession(playbackResponse($winner, '192.0.2.5','hls',[]) === [403, 'protected_segments_required'], 'IP policy still requires protected segments with a session cap');
foreach (['webrtc','rtsp'] as $protocol) {
    expectSession(playbackStatus($winner, '192.0.2.5',$protocol) === 200, 'Revocable streaming grant');
    expectSession(playbackStatus($winner, '192.0.2.5',$protocol,[]) === 403, 'Legacy DVR must not open an irrevocable session');
}
expectSession(playbackStatus($winner, '198.51.100.1') === 403, 'Wrong playback IP rejected');
expectSession(playbackStatus('legacy', '192.0.2.5') === 403, 'No legacy token for limited users');
$static = TokenService::issueStaticToken(1);
expectSession(playbackStatus($static, '192.0.2.5') === 403, 'A static playback credential cannot bypass the cap');
$_COOKIE['sesame_portal_remember'] = $device;
expectSession(Auth::user()['playback_token'] === $winner, 'Remember-cookie restore reuses the active slot');
$_SERVER['REMOTE_ADDR']='198.51.100.1';
$_SERVER['HTTP_X_FORWARDED_FOR']='192.0.2.1';
expectSession(Auth::user() === null && !Auth::login('user','test-only-password'), 'Existing session and login denied outside CIDR');
$_SERVER['REMOTE_ADDR']='192.0.2.40';
expectSession(Auth::user()['playback_token'] === $winner, 'Same session works again in allowed network');
Auth::logout();
expectSession(playbackStatus($winner, '192.0.2.1') === 403, 'Logout revokes the browser token');
expectSession(Auth::login('user','test-only-password'), 'Slot released on logout');
$first = Auth::user()['playback_token'];
$pdo->exec('UPDATE users SET max_sessions=0');
foreach (['hls','failover'] as $protocol) {
    foreach ([[], ['protected_segments'=>'0']] as $unprotected) {
        expectSession(playbackResponse($first, '192.0.2.1', $protocol, $unprotected) === [403, 'protected_segments_required'], 'IP-only policy requires protected segments');
    }
    expectSession(playbackStatus($first, '192.0.2.1', $protocol, ['protected_segments'=>'1']) === 200, 'Protected playback from an allowed IP');
}
foreach (['webrtc','rtsp'] as $protocol) {
    // IP-only and session-limit-only policies must each fail closed on their own.
    expectSession(playbackResponse($first, '192.0.2.1', $protocol, []) === [403, 'session_recheck_required'], 'IP-only policy requires a renewable grant');
}
$pdo->exec("UPDATE users SET playback_ip_ranges=''");
foreach (['webrtc','rtsp'] as $protocol) {
    foreach ([[], ['supports_session_recheck'=>'0']] as $legacy) {
        expectSession(playbackResponse($first, '192.0.2.1', $protocol, $legacy) === [200, 'ok'], 'Old DVR accepts the session token with a plain grant');
    }
    expectSession(playbackResponse($first, '192.0.2.1', $protocol, ['supports_session_recheck'=>'1']) === [200, '{"session_recheck":true}'], 'Capable DVR must still renew unrestricted browser sessions');
    expectSession(playbackStatus($winner, '192.0.2.1', $protocol, []) === 403, 'Old DVR cannot start a session with a logged-out token');
    expectSession(playbackStatus($first, '192.0.2.1', $protocol, ['supports_session_recheck'=>'invalid']) === 403, 'Malformed capability is not a legacy grant');
}
expectSession(playbackStatus($first, '192.0.2.1', 'hls', []) === 200, 'Unrestricted HLS remains compatible');
$user = $pdo->query('SELECT * FROM users')->fetch();
[$second] = PortalSessions::admit($user, null, false, null);
expectSession($second && $first !== $second && count(PortalSessions::activeFor(1)) === 2, 'Unlimited sessions get distinct tokens');
$pdo->exec('UPDATE users SET max_sessions=1');
foreach (['hls','failover'] as $protocol) {
    foreach ([[], ['protected_segments'=>'0'], ['protected_segments'=>'1']] as $capabilities) {
        foreach (['true','false'] as $archive) {
            expectSession(playbackResponse($first, '192.0.2.1', $protocol, $capabilities + ['dvr'=>$archive]) === [200, 'ok'],
                'Session cap alone admits live and archive playlists regardless of segment protection');
        }
    }
    foreach ([$winner, $static] as $notActiveSession) {
        expectSession(playbackResponse($notActiveSession, '192.0.2.1', $protocol, ['dvr'=>'true']) === [403, 'denied'],
            'Unprotected archive playlists still require an active session when capped');
    }
}
foreach (['webrtc','rtsp'] as $protocol) {
    expectSession(playbackResponse($first, '192.0.2.1', $protocol, []) === [403, 'session_recheck_required'], 'Session cap alone requires a renewable grant');
}
expectSession(PortalSessions::lookup($first) && PortalSessions::lookup($second), 'Lowering cap does not evict');
$pdo->exec('UPDATE portal_sessions SET last_seen=0');
expectSession(!PortalSessions::lookup($second) && Auth::login('user','test-only-password',true), 'Idle slots expire');
$current = Auth::user()['playback_token'];
$active = PortalSessions::activeFor(1);
$saved = $_COOKIE['sesame_portal_remember'];
$pdo->exec("CREATE TRIGGER reject_test_session BEFORE INSERT ON portal_sessions BEGIN SELECT RAISE(ABORT,'test admission failure'); END");
try {
    PortalSessions::admit($user, null, true, null, [$active[0]['nonce']]);
    throw new RuntimeException('Expected session insertion to fail');
} catch (PDOException $e) {
    expectSession(str_contains($e->getMessage(), 'test admission failure'), 'Expected insertion failure');
}
$pdo->exec('DROP TRIGGER reject_test_session');
expectSession(PortalSessions::lookup($current) && PortalSessions::admit($user, $saved, false, null)[0] === $current,
    'Failed replacement rolls back both the session revocation and remembered credential revocation');

// New anonymous browser; expiry must not turn a verified password into an indefinite admission grant.
$_SESSION = $_COOKIE = [];
expectSession(!Auth::login('user', 'test-only-password') && Auth::$denial === 'limit', 'Interactive login gets a choice');
$attempt = Auth::pendingSessionChoice()['nonce'];
$_SESSION['session_choice']['expires'] = time() - 1;
expectSession(!Auth::confirmSessionChoice($attempt, [$active[0]['nonce']]) && !Auth::pendingSessionChoice()
    && PortalSessions::lookup($current), 'Expired choice cannot evict the incumbent');
$_COOKIE['sesame_portal_remember'] = $saved;
expectSession(Auth::user()['playback_token'] === $current, 'Incumbent device is still remembered');
PortalSessions::revoke(1,$active[0]['nonce']);
expectSession(Auth::user() === null && !PortalSessions::lookup($current) && Auth::user() === null, 'Revocation also invalidates remembered login');
\SesamePortal\PortalSettings::setCallConfiguration(true, 'https://fixture.invalid/isdn', 'fixture', '+12025550199');
$oldPolicy = $pdo->query('SELECT * FROM users')->fetch();
$pdo->exec("UPDATE users SET call_phone='+12025550123'");
expectSession(PortalSessions::admit($oldPolicy, null, false, null)[0] === null, 'Admission rechecks concurrent enrollment under the user lock');
expectSession(!Auth::login('user', 'test-only-password') && Auth::$denial === 'call_pending', 'Password starts a limited call challenge');
$nonce = Auth::pendingCall()['nonce'];
$_SESSION['pending_call']['expires'] = time() - 1;
expectSession(!Auth::confirmCall($nonce) && Auth::$denial === 'call_expired' && !Auth::pendingCall(), 'Expired call attempt is discarded without contacting ISDN');
expectSession(Auth::user() === null && !PortalSessions::activeFor(1), 'Expiry cannot admit a session');
echo "portal session policy and concurrent admission: ok\n";
