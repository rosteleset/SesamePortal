<?php
declare(strict_types=1);

use SesamePortal\CameraSetup;
use SesamePortal\CameraSetupError;
use SesamePortal\DB;
use SesamePortal\Util;

$state = sys_get_temp_dir() . '/portal-device-' . bin2hex(random_bytes(8));
mkdir($state, 0700);
putenv('SESAME_PORTAL_STATE_DIR=' . $state);
register_shutdown_function(static function () use ($state): void {
    foreach (glob($state . '/*') as $file) unlink($file);
    rmdir($state);
});
putenv('SESAME_PORTAL_DB_DSN=sqlite::memory:');
putenv('SESAME_PORTAL_UPDATE_AUTO_CHECK=0');
require dirname(__DIR__) . '/app/Portal.php';
DB::migrate();
$db = DB::pdo();
$db->prepare("INSERT INTO users(login,password_hash,role,created_at) VALUES('installer',?,'admin',?)")
   ->execute([password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), Util::now()]);
$user = DB::lastInsertId('users');

function expectDevice(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$mac = '02:00:00:00:00:02';
$device = ['provider' => 'sesame', 'mac' => $mac];
$cameras = '/api/agent-ingress/sesame/cameras';
$pins = '/api/agent-ingress/iris/activation-pins';
$pinId = str_repeat('b', 32);
$pin = ['id' => $pinId, 'status' => 'pending'];
$requestId = ['requestId' => str_repeat('a', 32)];
$online = ['id' => 'camera-1', 'mac' => $mac, 'assignment' => 'this_dvr', 'streamCount' => 0,
    'runtime' => ['online' => true, 'certificateVerified' => true]];
$gateway = ['gateway' => ['enabled' => true, 'running' => true]];
$stream = ['name' => 'entrance', 'displayName' => 'Gate'];
$settings = ['archiveEnabled' => false, 'retentionDays' => '14d', 'authMode' => 'authBackend'];
$remote = $stream + ['source' => 'rtsp://127.0.0.1:554/main via=agent://sesame/camera-1'];
$steps = [
    ['GET', $cameras, null, $gateway + ['cameras' => []]],
    ['GET', $cameras, null, $gateway + ['cameras' => []]],
    ['POST', $cameras, ['mac' => $mac, 'routingMode' => 'auto', 'requireCertificate' => true], ['camera' => $online]],
    ['GET', $cameras, null, $gateway + ['cameras' => [$online]]],
    ['GET', '/api/streams/entrance', null, null],
    ['POST', "$cameras/camera-1/streams", $stream, ['stream' => $stream]],
    ['GET', '/api/streams/entrance', null, $remote],
    ['PUT', '/api/streams/entrance', $settings, $remote + $settings],
    ['POST', $pins, $requestId, $pin + ['pin' => '00000002', 'dvrId' => '14']],
    ['GET', $pins, null, ['pins' => [$pin + ['pin' => '00000002']]]],
    ['DELETE', "$pins/$pinId", null, ['id' => $pinId, 'status' => 'revoked']],
];
$request = static function (string $method, string $path, ?array $payload) use (&$steps): array {
    $step = array_shift($steps);
    expectDevice($step && array_slice($step, 0, 3) === [$method, $path, $payload], "Unexpected $method $path");
    return ['status' => $step[3] === null ? 404 : 200, 'body' => json_encode($step[3], JSON_THROW_ON_ERROR)];
};
$api = new CameraSetup($request, 7, $user, 'https://dvr.invalid');
foreach (['actor' => $user, 'server' => 8, 'url' => 'https://dvr.invalid'] as $key => $value) {
    try {
        $api->run('bind', $device + [$key => $value]);
        throw new RuntimeException("Unexpected field accepted: $key");
    } catch (CameraSetupError $error) {
        expectDevice($error->getCode() === 400, "Wrong status for $key");
    }
}
expectDevice($api->run('status', $device)['state'] === 'absent', 'Status');
expectDevice($api->run('bind', $device) === ['state' => 'pending'], 'Assignment');
$api->createCameraStream($device, 'entrance', 'Gate', false, '14d');
expectDevice(is_file(CameraSetup::receipt(7, 'entrance')), 'Missing pending receipt before SQL commit');
expectDevice($api->run('iris', $requestId)['pin'] === '00000002', 'PIN');
$target = ['pinId' => $pinId];
expectDevice($api->run('pin-status', $target) === $target + ['state' => 'pending'], 'PIN status');
expectDevice($api->run('pin-revoke', $target) === $target + ['state' => 'revoked'], 'PIN revoke');
expectDevice(!$steps, 'Missing DVR request');
$logs = $db->query("SELECT actor_user_id,action,details FROM audit_logs WHERE action LIKE 'device.%' ORDER BY id")->fetchAll();
expectDevice(array_column($logs, 'action') === ['device.bind', 'device.create', 'device.iris', 'device.pin-revoke'], 'Audit');
foreach ($logs as $log) {
    expectDevice((int)$log['actor_user_id'] === $user && in_array($log['details'],
        ['server_id=7 provider=sesame', 'server_id=7 provider=iris'], true), 'Audit identity or details');
}
echo "DVR assignment, stream, Iris and audit passed\n";
