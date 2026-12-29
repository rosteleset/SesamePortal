<?php

declare(strict_types=1);

use SesamePortal\Crypto;
use SesamePortal\DB;
use SesamePortal\DvrClient;
use SesamePortal\TokenService;
use SesamePortal\Util;

$root = dirname(__DIR__);
$stateDir = sys_get_temp_dir() . '/portal-camera-settings-' . bin2hex(random_bytes(8));
mkdir($stateDir, 0700);
putenv('SESAME_PORTAL_STATE_DIR=' . $stateDir);
putenv('SESAME_PORTAL_DB_DSN=sqlite:' . $stateDir . '/portal.sqlite');
putenv('SESAME_PORTAL_SECRET=settings-test-secret');
putenv('SESAME_PORTAL_UPDATE_AUTO_CHECK=0');
putenv('SESAME_PORTAL_DVR_SETTINGS_FIXTURE=' . $stateDir . '/dvr.json');
require $root . '/app/Portal.php';
$processes = [];
$checks = 0;

function expectSettings(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) throw new RuntimeException($message);
}

function fixture(?callable $change = null): array
{
    $file = getenv('SESAME_PORTAL_DVR_SETTINGS_FIXTURE');
    $value = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if ($change) {
        $change($value);
        file_put_contents($file, json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX);
    }
    return $value;
}

function writes(): array
{
    return array_values(array_filter(fixture()['requests'], static fn($r) => $r['method'] !== 'GET'));
}

function lastWrite(): array
{
    $writes = writes();
    return $writes[array_key_last($writes)];
}

function refreshSettings(array $servers = [1, 2]): array
{
    global $stateDir, $csrf;
    $result = [];
    foreach ($servers as $id) {
        // Simulate visiting again outside the short cross-tab reuse window.
        file_put_contents($stateDir . "/camera-refresh-$id.lock", '');
        [$status, $body] = settingsRequest('POST', '/admin/cameras/refresh', ['server_id' => $id, 'csrf' => $csrf]);
        expectSettings($status === 200, 'Background request completes');
        $result[$id] = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['ok'];
    }
    return $result;
}

function startSettingsServer(array $args): string
{
    global $root, $stateDir, $processes;
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open([PHP_BINARY, '-S', $address, ...$args], [
        0 => ['pipe', 'r'], 1 => ['file', $stateDir . '/server.log', 'a'], 2 => ['file', $stateDir . '/server.log', 'a'],
    ], $pipes, $root);
    $processes[] = $process;
    fclose($pipes[0]);
    for ($i = 0; $i < 100; $i++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($socket) { fclose($socket); return 'http://' . $address; }
        usleep(20_000);
    }
    throw new RuntimeException('Server did not start');
}

function settingsRequest(string $method, string $path, ?array $data = null, bool $api = false): array
{
    global $base, $stateDir, $token;
    $curl = curl_init($base . $path);
    $options = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 15,
        CURLOPT_COOKIEFILE => $stateDir . '/cookies', CURLOPT_COOKIEJAR => $stateDir . '/cookies',
    ];
    $headers = [];
    if ($api) $headers[] = 'Authorization: Bearer ' . $token;
    if ($data !== null) {
        $headers[] = $api ? 'Content-Type: application/json' : 'Content-Type: application/x-www-form-urlencoded';
        $options[CURLOPT_POSTFIELDS] = $api ? json_encode($data) : http_build_query($data);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    if ($body === false) throw new RuntimeException(curl_error($curl));
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return [$status, $body];
}

function settingsForm(int $id, ?string $html = null): array
{
    $html ??= settingsRequest('GET', '/admin/cameras?edit=' . $id)[1];
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    $xpath = new DOMXPath($dom);
    $form = $xpath->query('//form[input[@name="action" and @value="save"]]')->item(0);
    if (!$form) throw new RuntimeException('Missing camera form');
    $values = [];
    foreach ($xpath->query('.//input[@name] | .//select[@name]', $form) as $field) {
        $name = $field->getAttribute('name');
        if ($field->hasAttribute('disabled') || str_ends_with($name, '[]')) continue;
        if ($field->tagName === 'select') {
            $selected = $xpath->query('.//option[@selected]', $field)->item(0) ?? $xpath->query('.//option', $field)->item(0);
            $values[$name] = $selected->getAttribute('value');
        } elseif (in_array($field->getAttribute('type'), ['checkbox', 'radio'], true)) {
            if ($field->hasAttribute('checked')) $values[$name] = $field->getAttribute('value') ?: '1';
        } else {
            $values[$name] = $field->getAttribute('value');
        }
    }
    return $values;
}

function saveSettings(array $form): array
{
    return settingsRequest('POST', '/admin/cameras?edit=' . $form['id'], $form);
}

function settingsTable(string $html): array
{
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    $xpath = new DOMXPath($dom);
    $rows = [];
    foreach ($xpath->query('//table[contains(@class,"table-cameras")]/tbody/tr') as $row) {
        $id = $xpath->query('.//input[@name="id"]', $row)->item(0);
        $cells = $xpath->query('./td', $row);
        if ($id) $rows[(int)$id->getAttribute('value')] = array_map(static fn($cell) => trim($cell->textContent), iterator_to_array($cells));
    }
    return $rows;
}

try {
    DB::migrate();
    $pdo = DB::pdo();
    $now = Util::now();
    $pdo->prepare('INSERT INTO users(login,password_hash,role,created_at) VALUES(?,?,?,?)')
        ->execute(['settings-admin', password_hash('test-password', PASSWORD_DEFAULT), 'admin', $now]);
    $token = TokenService::issueStaticToken(DB::lastInsertId('users'));
    $stream = [
        'name' => 'cam', 'displayName' => 'Current DVR title', 'source' => 'rtsp://example.invalid/current',
        'sourceType' => 'direct', 'enabled' => true, 'archiveEnabled' => true, 'retentionDays' => '30m',
        'webrtcFastStart' => true, 'eventArchiveRetentionEnabled' => true,
        'eventArchiveMaxBytes' => 67_108_865, 'eventArchiveMaxDuration' => '6h', 'eventArchiveMaxAge' => '60d',
        'timelapseEnabled' => false, 'timelapseFramesPerHour' => 120, 'timelapseRetentionDays' => null,
        'timelapsePlaybackFps' => 20, 'directArchiveVideoTimelineRepairMode' => null, 'audioCodec' => 'copy',
        'ptzEnabled' => true, 'audioGainDb' => 6, 'authMode' => 'public',
    ];
    $published = array_replace($stream, [
        'sourceType' => 'push', 'source' => 'push://cam', 'displayName' => 'Agent on second DVR',
        'retentionDays' => '2d', 'archiveEnabled' => false,
        'push' => ['transport' => 'srt', 'publisherKind' => 'agent'],
    ]);
    file_put_contents($stateDir . '/dvr.json', json_encode(['servers' => ['one' => ['cam' => $stream], 'two' => ['cam' => $published]], 'errors' => [], 'requests' => []]));
    $columns = $pdo->query('PRAGMA table_info(cameras)')->fetchAll(PDO::FETCH_COLUMN, 1);
    expectSettings(!array_intersect(['agent_id', 'agent_camera_id', 'onvif_events_requested'], $columns), 'Fresh schema omits retired columns');
    // Simulate an existing installation. No device or DVR settings are changed on upgrade.
    $pdo->exec('ALTER TABLE cameras ADD COLUMN agent_id TEXT');
    $pdo->exec('ALTER TABLE cameras ADD COLUMN agent_camera_id TEXT');
    $pdo->exec('ALTER TABLE cameras ADD COLUMN onvif_events_requested INTEGER NOT NULL DEFAULT 0');
    $dvr = startSettingsServer(['tests/camera_settings_dvr_router.php']);
    foreach (['one', 'two'] as $server) {
        $pdo->prepare('INSERT INTO dvr_servers(name,base_url,management_token_enc,created_at) VALUES(?,?,?,?)')
            ->execute([$server, $dvr . '/' . $server, Crypto::encrypt('settings-test-secret'), $now]);
        $serverId = DB::lastInsertId('dvr_servers');
        $pdo->prepare('INSERT INTO cameras(name,source_url,server_id,dvr_stream_name,dvr_control_mode,agent_id,agent_camera_id,retention_days,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute(['Stale ' . $server, 'rtsp://example.invalid/stale', $serverId, 'cam', $server === 'two' ? 'edge_agent' : 'managed', 'old-agent', 'old-camera', '7d', $now, $now]);
    }
    $pdo->prepare('INSERT INTO portal_groups(name,created_at) VALUES(?,?)')->execute(['Parent', $now]);
    $pdo->prepare('INSERT INTO portal_groups(name,parent_group_id,created_at) VALUES(?,1,?)')->execute(['Child', $now]);
    $pdo->exec('INSERT INTO camera_groups(camera_id,group_id) VALUES(1,2)');
    $pdo->prepare('INSERT INTO favorites(user_id, camera_id, created_at) VALUES(1, 2, ?)')->execute([$now]);
    DB::migrate();
    DB::migrate();
    $upgraded = SesamePortal\Repo::camera(2);
    expectSettings($upgraded['dvr_control_mode'] === 'read_only' && (int)$upgraded['server_id'] === 2
        && $upgraded['dvr_stream_name'] === 'cam' && $upgraded['agent_id'] === 'old-agent'
        && (int)$pdo->query('SELECT camera_id FROM favorites WHERE user_id=1')->fetchColumn() === 2,
        'Upgrade preserves published stream identity, local links and rollback data');
    $base = startSettingsServer(['-t', 'public', 'tests/video_walls_router.php']);
    expectSettings(settingsRequest('GET', '/admin/cameras/groups?edit=1')[0] === 303, 'Anonymous users cannot read camera groups');
    expectSettings(settingsRequest('POST', '/login', ['login' => 'settings-admin', 'password' => 'test-password'])[0] === 303, 'Login');

    $initial = settingsRequest('GET', '/admin/cameras')[1];
    expectSettings(str_contains($initial, 'data-camera-groups=') && !str_contains($initial, 'group-tree-checkbox-list')
        && str_contains($initial, 'Parent / Child'), 'Initial response has filters but no group checkbox tree');
    expectSettings(settingsRequest('GET', '/admin/cameras/groups?edit=999')[0] === 404, 'Unknown camera is not an empty selection');
    $tree = settingsRequest('GET', '/admin/cameras/groups?edit=1')[1];
    expectSettings(str_contains($tree, 'name="group_ids_json" value="[2]"') && str_contains($tree, 'value="2" checked'), 'Lazy selection contains the saved child');
    expectSettings(str_contains(settingsRequest('GET', '/admin/cameras?show_groups=1')[1], 'name="group_ids[]"'), 'Non-JS form includes group checkboxes');
    expectSettings(!str_contains($initial, '/admin/agents') && !str_contains($initial, 'edge_agent')
        && !str_contains($initial, 'agent_camera_id'), 'Removed navigation, filters and camera inputs');
    [$status, $rootBody] = settingsRequest('GET', '/api/portal/v1', null, true);
    expectSettings($status === 200 && !in_array('agents', json_decode($rootBody, true)['resources'], true), 'Removed agent API discovery');
    expectSettings(settingsRequest('GET', '/api/portal/v1/agents?serverId=1', null, true)[0] === 404
        && settingsRequest('POST', '/api/portal/v1/agents/demo/revoke', ['serverId' => 1], true)[0] === 404, 'Retired routes do not forward requests');
    $csrf = settingsForm(0, $initial)['csrf'];
    $table = settingsTable($initial);
    expectSettings($table[1][3] === '7d' && $table[2][3] === '7d', 'Cold table uses local values before the first poll');
    expectSettings(settingsRequest('GET', '/admin/cameras/refresh')[0] === 405
        && settingsRequest('POST', '/admin/cameras/refresh', ['server_id' => 1])[0] === 419, 'Background refresh requires POST and CSRF');
    $lock = fopen($stateDir . '/camera-refresh-1.lock', 'c');
    flock($lock, LOCK_EX);
    expectSettings(settingsRequest('POST', '/admin/cameras/refresh', ['csrf' => $csrf, 'server_id' => 1])[0] === 202, 'Overlapping tab gets a pending result');
    fclose($lock);
    expectSettings(fixture()['requests'] === [], 'Neither a table open nor an overlapping job polls the DVR');
    if (getenv('SESAME_CAMERA_BROWSER_TEST') === '1') {
        // More than PHP's default max_input_vars: all memberships must use one form field.
        $pdo->beginTransaction();
        $extraGroup = $pdo->prepare('INSERT INTO portal_groups(name,parent_group_id,created_at) VALUES(?,1,?)');
        for ($i = 3; $i <= 1573; $i++) $extraGroup->execute(["Group $i", $now]);
        $pdo->commit();
        $browser = proc_open(['node', 'tests/camera_list_browser.cjs', $base], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $root);
        expectSettings(proc_close($browser) === 0, 'Camera list browser test');
    } else {
        refreshSettings();
    }
    settingsRequest('POST', '/admin/cameras/refresh', ['csrf' => $csrf, 'server_id' => 1]);
    $partial = settingsRequest('GET', '/admin/cameras/table')[1];
    expectSettings(!str_contains($partial, 'name="display_name"') && str_contains($partial, 'pager-note'), 'Fragment contains rows and pagination but no editable camera form');
    $table = settingsTable($partial);
    expectSettings($table[1][3] === '30m' && $table[2][3] === '2d', 'Table reads the latest background retention observations');
    expectSettings($table[1][4] === 'да' && $table[2][4] === 'нет', 'Table loads current archive recording flags');
    expectSettings(array_column(fixture()['requests'], 'path') === ['/one/api/streams', '/two/api/streams'], 'Only one batch request per DVR, not one request per camera');
    $local = $pdo->query('SELECT * FROM cameras WHERE id=1')->fetch();
    expectSettings($local['name'] === 'Stale one' && $local['source_url'] === 'rtsp://example.invalid/stale' && $local['retention_days'] === '7d'
        && $local['updated_at'] === $now && $local['last_sync_at'] === null, 'Refresh only updates display metadata, not local names, sources or sync status');
    expectSettings(writes() === [], 'Reading table never writes to DVR');
    expectSettings(array_keys(settingsTable(settingsRequest('GET', '/admin/cameras?sort=retention&dir=asc')[1])) === [2, 1], 'Retention sorting uses observed DVR values');
    expectSettings(array_keys(settingsTable(settingsRequest('GET', '/admin/cameras?sort=archive&dir=asc')[1])) === [2, 1], 'Archive sorting uses observed DVR values');

    $startRequests = count(fixture()['requests']);
    $filtered = settingsTable(settingsRequest('GET', '/admin/cameras?archive=off&server_id=2')[1]);
    expectSettings(array_keys($filtered) === [2], 'Archive filter uses live values before pagination');
    expectSettings($startRequests === 2 && count(fixture()['requests']) === $startRequests, 'Sorting and filtering never contact a DVR');
    fixture(function (&$s) {
        $s['servers']['two']['cam']['retentionDays'] = '15m';
        $s['servers']['two']['cam']['archiveEnabled'] = true;
        $s['wrappedLists']['two'] = true;
    });
    $filtered = settingsTable(settingsRequest('GET', '/admin/cameras?archive=off&server_id=2')[1]);
    expectSettings(array_keys($filtered) === [2], 'A table open between polls keeps the last snapshot');
    refreshSettings([2]);
    $filtered = settingsTable(settingsRequest('GET', '/admin/cameras/table?archive=off&server_id=2')[1]);
    expectSettings($filtered === [] && $pdo->query('SELECT dvr_retention_days FROM cameras WHERE id=2')->fetchColumn() === '15m', 'Next poll picks up direct DVR edits, including wrapped list responses');
    [$status, $body] = settingsRequest('GET', '/api/portal/v1/cameras?server_id=2', null, true);
    expectSettings($status === 200 && json_decode($body, true)['cameras'][0]['retentionDays'] === '15m', 'Admin API list uses refreshed table metadata too');
    $row = json_decode($body, true)['cameras'][0];
    expectSettings($row['dvrControlMode'] === 'read_only' && !array_intersect(['agentId', 'agentCameraId', 'onvifEventsRequested'], array_keys($row)), 'No retired fields in camera response');
    expectSettings(array_column(array_slice(fixture()['requests'], $startRequests), 'path') === ['/two/api/streams'], 'Only the selected DVR was polled');

    fixture(function (&$s) { $s['errors']['GET /two/api/streams'] = 503; $s['servers']['one']['cam']['retentionDays'] = '45m'; });
    $availability = refreshSettings();
    $unavailableList = settingsRequest('GET', '/admin/cameras/table')[1];
    $table = settingsTable($unavailableList);
    expectSettings($table[1][3] === '45m' && $table[2][3] === '15m', 'Unavailable DVR keeps cached values while other DVR refreshes');
    expectSettings($availability === [1 => true, 2 => false], 'Background response distinguishes the unavailable DVR');
    fixture(function (&$s) {
        unset($s['errors']['GET /two/api/streams']);
        $s['servers']['one']['cam']['retentionDays'] = '30m';
        $s['servers']['two']['cam']['retentionDays'] = '2d';
        $s['servers']['two']['cam']['archiveEnabled'] = false;
    });
    foreach ([['unexpected' => true], []] as $invalidList) {
        fixture(function (&$s) use ($invalidList) { $s['responses']['GET /two/api/streams'] = $invalidList; });
        $availability = refreshSettings([2]);
        $page = settingsRequest('GET', '/admin/cameras/table?server_id=2')[1];
        expectSettings(settingsTable($page)[2][3] === '15m' && !$availability[2], 'Invalid response or missing stream keeps last known metadata and warns');
    }
    fixture(function (&$s) { unset($s['responses']['GET /two/api/streams']); });
    refreshSettings();
    $startRequests = count(fixture()['requests']);
    expectSettings(!str_contains(settingsRequest('GET', '/admin/cameras?server_id=none')[1], '/assets/camera-list.js'), 'Unassigned filter schedules no polls');
    expectSettings(count(fixture()['requests']) === $startRequests, 'Unassigned camera filter performs no DVR requests');
    settingsRequest('GET', '/admin/cameras');
    $old = SesamePortal\Repo::camera(1);
    $pdo->exec("UPDATE cameras SET retention_days='4h' WHERE id=1");
    (new ReflectionMethod(DvrClient::class, 'cacheCameraListSettings'))->invoke(null, $old, ['retentionDays' => '1h']);
    expectSettings($pdo->query('SELECT retention_days FROM cameras WHERE id=1')->fetchColumn() === '4h', 'In-flight refresh does not overwrite a concurrent save');
    (new ReflectionMethod(DvrClient::class, 'cacheCameraListSettings'))->invoke(null, $old, ['retentionDays' => '10m']);
    expectSettings($pdo->query('SELECT dvr_retention_days FROM cameras WHERE id=1')->fetchColumn() === '1h', 'An older snapshot cannot overwrite a newer observed value');

    $form = settingsForm(1);
    expectSettings($form['display_name'] === $stream['displayName'] && $form['source_url'] === $stream['source'], 'Fresh title and source');
    expectSettings($form['retention_days'] === '30m' && $form['event_archive_max_mb'] === '64' && $form['event_archive_max_age'] === '60d', 'Fresh event archive limits');
    expectSettings(!isset($form['event_archive_max_duration']), 'The unused total duration limit is not offered in the form');
    expectSettings(isset($form['webrtc_fast_start'], $form['event_archive_retention_enabled']), 'Fresh booleans');
    expectSettings($pdo->query('SELECT dvr_retention_days FROM cameras WHERE id=1')->fetchColumn() === '30m'
        && $pdo->query('SELECT retention_days FROM cameras WHERE id=1')->fetchColumn() === '4h' && writes() === [], 'Opening refreshes observations without modifying editable settings or DVR');
    $secondTab = settingsForm(1);
    expectSettings($form['camera_edit_token'] !== $secondTab['camera_edit_token'], 'Independent tab snapshots');
    fixture(function (&$s) {
        $s['servers']['one']['cam']['eventArchiveMaxBytes'] = 268_435_456;
        $s['servers']['one']['cam']['eventArchiveMaxAge'] = '90d';
        $s['servers']['one']['cam']['audioCodec'] = 'aac';
    });
    $form['display_name'] = 'User changed title';
    expectSettings(saveSettings($form)[0] === 200, 'Save form');
    expectSettings(SesamePortal\Repo::camera(1)['event_archive_max_duration'] === '6h', 'Editing the title preserves legacy duration data');
    expectSettings((int)$pdo->query('SELECT group_id FROM camera_groups WHERE camera_id=1')->fetchColumn() === 2, 'Unopened tree preserves membership');
    expectSettings(writes() === [['method' => 'PUT', 'path' => '/one/api/streams/cam', 'body' => ['displayName' => 'User changed title']]], 'Only user-changed title sent, not rounded quota or defaults');
    $actual = fixture()['servers']['one']['cam'];
    expectSettings($actual['eventArchiveMaxAge'] === '90d' && $actual['eventArchiveMaxBytes'] === 268_435_456 && $actual['audioCodec'] === 'aac', 'Concurrent DVR changes preserved');
    expectSettings($actual['authMode'] === 'public' && $actual['audioGainDb'] === 6 && $actual['ptzEnabled'], 'Unexposed DVR fields preserved');
    $secondTab['watermark_enabled'] = '1';
    $secondTab['group_ids_json'] = '[1,2]';
    saveSettings($secondTab);
    expectSettings((int)$pdo->query('SELECT COUNT(*) FROM camera_groups WHERE camera_id=1')->fetchColumn() === 2, 'Submitted group selection replaces links');
    expectSettings(count(writes()) === 1, 'Other tab local-only change sends nothing');
    expectSettings(fixture()['servers']['one']['cam']['displayName'] === 'User changed title', 'Old tab does not restore old title');
    $fresh = settingsForm(1);
    expectSettings($fresh['event_archive_max_mb'] === '256' && $fresh['audio_codec'] === 'aac', 'Next open reads latest DVR values');
    unset($fresh['event_archive_retention_enabled']);
    $fresh['group_ids_json'] = '[]';
    $fresh['event_archive_max_age'] = '';
    saveSettings($fresh);
    expectSettings((int)$pdo->query('SELECT COUNT(*) FROM camera_groups WHERE camera_id=1')->fetchColumn() === 0, 'Explicit empty selection clears links');
    expectSettings(lastWrite()['body'] === ['eventArchiveRetentionEnabled' => false, 'eventArchiveMaxAge' => null], 'False and null are intentional edits');

    $beforeWrites = count(writes());
    $imported = settingsForm(2);
    expectSettings($imported['display_name'] === 'Stale two' && $imported['dvr_control_mode'] === 'read_only'
        && !isset($imported['agent_id']), 'Migrated stream is edited locally');
    $imported['watermark_intensity'] = '12';
    saveSettings($imported);
    expectSettings(DvrClient::syncCamera(2)['ok'] && count(writes()) === $beforeWrites, 'Local edit and full sync keep the publisher untouched');

    $wrong = settingsForm(1);
    $wrong['id'] = 2;
    $wrong['display_name'] = 'Wrong camera token';
    saveSettings($wrong);
    expectSettings(count(writes()) === $beforeWrites, 'Snapshot cannot be used for another camera');
    $missing = settingsForm(1);
    unset($missing['camera_edit_token']);
    $missing['retention_days'] = '999d';
    saveSettings($missing);
    expectSettings(count(writes()) === $beforeWrites, 'Missing snapshot cannot fall back to full sync');

    $rebound = settingsForm(1);
    $pdo->exec('UPDATE cameras SET server_id=2 WHERE id=1');
    $rebound['display_name'] = 'Stale binding';
    saveSettings($rebound);
    expectSettings(count(writes()) === $beforeWrites && (int)$pdo->query('SELECT server_id FROM cameras WHERE id=1')->fetchColumn() === 2, 'Rebinding invalidates previously opened form without restoring old target');
    $pdo->exec('UPDATE cameras SET server_id=1 WHERE id=1');

    foreach ([401, 404] as $status) {
        fixture(function (&$s) use ($status) { $s['errors']['GET /one/api/streams/cam'] = $status; });
        expectSettings(!DvrClient::loadCameraSettings(SesamePortal\Repo::camera(1))['ok'], 'Unauthorized or absent stream cannot supply an edit baseline');
    }
    fixture(function (&$s) { unset($s['errors']['GET /one/api/streams/cam']); $s['servers']['one']['cam']['name'] = 'wrong-stream'; });
    expectSettings(!DvrClient::loadCameraSettings(SesamePortal\Repo::camera(1))['ok'], 'Response identity must match requested stream');
    fixture(function (&$s) { $s['servers']['one']['cam']['name'] = 'cam'; });

    $failed = settingsForm(1);
    $failed['retention_days'] = '2h';
    fixture(function (&$s) { $s['errors']['PUT /one/api/streams/cam'] = 503; });
    $failedPage = saveSettings($failed)[1];
    $retry = settingsForm(1, $failedPage);
    expectSettings($retry['retention_days'] === '2h' && $retry['camera_edit_token'] === $failed['camera_edit_token'], 'Failed write retains user values and original baseline');
    fixture(function (&$s) { unset($s['errors']['PUT /one/api/streams/cam']); $s['servers']['one']['cam']['eventArchiveMaxAge'] = '120d'; });
    saveSettings($retry);
    expectSettings(lastWrite()['body'] === ['retentionDays' => '2h'], 'Retry remains a delta');
    expectSettings(fixture()['servers']['one']['cam']['eventArchiveMaxAge'] === '120d', 'Retry preserves later DVR changes');

    fixture(function (&$s) { $s['errors']['GET /one/api/streams/cam'] = 503; });
    $unavailable = settingsRequest('GET', '/admin/cameras?edit=1')[1];
    expectSettings(str_contains($unavailable, 'Не удалось прочитать настройки с DVR') && str_contains($unavailable, '<button class="primary" disabled>'), 'Unavailable DVR is explicit and save disabled');
    $beforeWrites = count(writes());
    $forged = settingsForm(1, $unavailable);
    $forged['retention_days'] = '100d';
    saveSettings($forged);
    expectSettings(count(writes()) === $beforeWrites, 'Unavailable snapshot rejected on server too');
    fixture(function (&$s) { unset($s['errors']['GET /one/api/streams/cam']); });

    $deleted = settingsForm(1);
    $deleted['retention_days'] = '3h';
    fixture(function (&$s) { $s['errors']['PUT /one/api/streams/cam'] = 404; });
    saveSettings($deleted);
    expectSettings(count(writes()) === $beforeWrites + 1 && lastWrite()['method'] === 'PUT', 'Disappearing stream is not recreated');
    fixture(function (&$s) { unset($s['errors']['PUT /one/api/streams/cam']); });

    $beforeInvalid = SesamePortal\Repo::camera(1);
    $cameraCount = $pdo->query('SELECT COUNT(*) FROM cameras')->fetchColumn();
    foreach (['POST', 'PUT', 'PATCH'] as $method) {
        $path = '/api/portal/v1/cameras' . ($method === 'POST' ? '' : '/1');
        $field = $method === 'PUT' ? 'server_id' : 'serverId';
        [$status, $body] = settingsRequest($method, $path, [
            $field => 99999, 'displayName' => 'Invalid server', 'dvrStreamName' => 'bad-server',
            'sourceUrl' => 'rtsp://example.invalid/unassigned', 'retentionDays' => '1h',
        ], true);
        $error = json_decode($body, true)['error'] ?? [];
        expectSettings($status === 422 && $error['code'] === 'validation_failed'
            && $error['field'] === 'serverId' && $error['missingIds'] === [99999], "$method rejects an unknown server");
    }
    foreach ([-1, true, '1abc', [1]] as $invalidId) {
        [$status, $body] = settingsRequest('PATCH', '/api/portal/v1/cameras/1', ['serverId' => $invalidId], true);
        expectSettings($status === 422 && json_decode($body, true)['error']['field'] === 'serverId', 'Malformed server ID cannot select an existing server');
    }
    expectSettings(SesamePortal\Repo::camera(1) === $beforeInvalid && $pdo->query('SELECT COUNT(*) FROM cameras')->fetchColumn() === $cameraCount
        && count(writes()) === $beforeWrites + 1, 'Invalid server leaves Portal and DVR unchanged');

    settingsRequest('PATCH', '/api/portal/v1/cameras/1', ['watermarkIntensity' => 23], true);
    expectSettings(count(writes()) === $beforeWrites + 1, 'API local-only patch does not sync stale settings');
    settingsRequest('PATCH', '/api/portal/v1/cameras/1', ['retentionDays' => '4h'], true);
    expectSettings(lastWrite()['body'] === ['retentionDays' => '4h'], 'API forwards only explicit DVR settings');
    $beforeWrites = count(writes());
    foreach (['dvrControlMode', 'dvr_control_mode'] as $key) {
        [$status] = settingsRequest('PATCH', '/api/portal/v1/cameras/2', [$key => 'edge_agent', 'sourceUrl' => 'rtsp://example.invalid/blocked'], true);
        expectSettings($status === 422 && SesamePortal\Repo::camera(2)['dvr_control_mode'] === 'read_only'
            && count(writes()) === $beforeWrites, 'Old camera mode is rejected instead of becoming managed');
    }
    settingsRequest('PATCH', '/api/portal/v1/cameras/1', ['audioCodec' => 'copy', 'retentionDays' => '8h', 'skipSync' => true], true);
    expectSettings(count(writes()) === $beforeWrites, 'skipSync preserved');
    refreshSettings();
    $table = settingsTable(settingsRequest('GET', '/admin/cameras')[1]);
    expectSettings($table[1][3] === '4h' && $pdo->query('SELECT retention_days FROM cameras WHERE id=1')->fetchColumn() === '8h', 'Table displays actual DVR depth without discarding unsent skipSync settings');
    expectSettings(count(writes()) === $beforeWrites, 'Refreshing pending settings does not trigger a sync');
    [$status, $body] = settingsRequest('POST', '/api/portal/v1/cameras', [
        'name' => 'Created camera', 'dvrStreamName' => 'new-cam', 'serverId' => 1,
        'sourceUrl' => 'rtsp://example.invalid/new', 'retentionDays' => '5d',
    ], true);
    expectSettings($status === 201 && json_decode($body, true)['sync']['ok'], 'New stream still created');
    expectSettings(lastWrite()['method'] === 'POST' && fixture()['servers']['one']['new-cam']['authMode'] === 'authBackend', 'New stream gets full initial configuration');
    $createdId = (int)json_decode($body, true)['camera']['id'];
    refreshSettings();
    expectSettings($pdo->query('SELECT dvr_retention_days FROM cameras WHERE id=' . $createdId)->fetchColumn() === '5d', 'Created stream receives observed metadata on next background poll');
    settingsRequest('PATCH', '/api/portal/v1/cameras/' . $createdId, ['serverId' => 2, 'skipSync' => true], true);
    expectSettings($pdo->query('SELECT dvr_retention_days FROM cameras WHERE id=' . $createdId)->fetchColumn() === null, 'Rebinding clears observations from the previous DVR');
    settingsRequest('PATCH', '/api/portal/v1/cameras/' . $createdId, ['serverId' => 1, 'skipSync' => true], true);

    $beforeWrites = count(writes());
    $staleForm = settingsForm(1);
    $staleForm['dvr_control_mode'] = 'edge_agent';
    $staleForm['display_name'] = 'Do not save an outdated form';
    saveSettings($staleForm);
    expectSettings(SesamePortal\Repo::camera(1)['dvr_control_mode'] === 'managed'
        && SesamePortal\Repo::camera(1)['name'] !== $staleForm['display_name'] && count(writes()) === $beforeWrites,
        'An old form cannot change camera settings');

    // Keep retry coverage for the supported read-only to managed transition.
    $pdo->exec("UPDATE cameras SET dvr_control_mode='read_only' WHERE id=1");
    $modeChange = settingsForm(1);
    $modeChange['dvr_control_mode'] = 'managed';
    $modeChange['source_url'] = 'rtsp://example.invalid/replacement';
    fixture(function (&$s) { $s['errors']['PUT /one/api/streams/cam'] = 503; });
    $retryMode = settingsForm(1, saveSettings($modeChange)[1]);
    $failedPatch = lastWrite()['body'];
    expectSettings($failedPatch['sourceType'] === 'direct' && $failedPatch['source'] === $modeChange['source_url']
        && array_key_exists('push', $failedPatch) && $failedPatch['push'] === null, 'Explicit mode change initializes direct source');
    expectSettings(array_intersect(['retentionDays', 'authMode', 'eventArchiveMaxBytes'], array_keys($failedPatch)) === [], 'Mode change does not send unrelated cached settings');
    fixture(function (&$s) { unset($s['errors']['PUT /one/api/streams/cam']); });
    $beforeWrites = count(writes());
    saveSettings($retryMode);
    expectSettings(count(writes()) === $beforeWrites + 1 && lastWrite()['body'] === $failedPatch, 'Failed mode change can retry with original baseline and new local identity');

    $pdo->exec("UPDATE cameras SET dvr_control_mode='managed' WHERE id=2");
    fixture(function (&$s) { $s['servers']['two']['cam']['enabled'] = false; });
    expectSettings(isset(settingsForm(2)['blocked']), 'Managed cameras still reflect a disabled DVR stream');
    fixture(function (&$s) { $s['servers']['two']['cam']['enabled'] = true; });
    $beforeWrites = count(writes());
    expectSettings(!DvrClient::syncCamera(2)['ok'] && !DvrClient::syncCamera(2, ['source' => 'rtsp://example.invalid/blocked'])['ok']
        && count(writes()) === $beforeWrites, 'A full sync or source edit cannot replace an existing publisher');
    fixture(function (&$s) { $s['errors']['GET /two/api/streams/cam'] = 503; });
    expectSettings(!DvrClient::syncCamera(2)['ok'] && count(writes()) === $beforeWrites, 'Failed lookup cannot overwrite an existing publisher');
    fixture(function (&$s) { unset($s['errors']['GET /two/api/streams/cam']); });
    $pdo->exec("UPDATE cameras SET dvr_control_mode='read_only' WHERE id=2");
    $otherName = $pdo->query('SELECT name FROM cameras WHERE id=1')->fetchColumn();
    $portalName = $otherName . ' · DVR 2';
    $pdo->prepare('UPDATE cameras SET name=? WHERE id=2')->execute([$portalName]);
    fixture(function (&$s) use ($otherName) { $s['servers']['two']['cam']['displayName'] = $otherName; });
    $readonly = settingsForm(2);
    $beforeWrites = count(writes());
    expectSettings($readonly['display_name'] === $portalName, 'Read-only edit shows the local name even when the DVR title belongs to another camera');
    $readonly['watermark_intensity'] = '27';
    expectSettings(saveSettings($readonly)[0] === 200, 'Unrelated local edits succeed despite a duplicate DVR title');
    $localRow = static fn() => $pdo->query('SELECT name, watermark_intensity FROM cameras WHERE id=2')->fetch();
    expectSettings($localRow()['name'] === $portalName && (int)$localRow()['watermark_intensity'] === 27, 'Local edit saved without renaming the camera');
    $duplicate = settingsForm(2);
    $duplicate['display_name'] = $otherName;
    $duplicate['watermark_intensity'] = '34';
    [$status, $html] = saveSettings($duplicate);
    expectSettings($status === 200 && str_contains($html, 'Камера с таким названием уже есть'), 'Duplicate title produces a form validation message instead of HTTP 500');
    expectSettings($localRow()['name'] === $portalName && (int)$localRow()['watermark_intensity'] === 27 && count(writes()) === $beforeWrites, 'Rejected rename leaves the portal row and DVR unchanged');

    // The local Portal block and the DVR's enabled flag can disagree in either direction.
    $blocked = static fn() => (int)$pdo->query('SELECT blocked FROM cameras WHERE id=2')->fetchColumn();
    fixture(function (&$s) { $s['servers']['two']['cam']['enabled'] = true; });
    $olderTab = settingsForm(2);
    $block = settingsForm(2);
    $block['blocked'] = '1';
    expectSettings(saveSettings($block)[0] === 200 && $blocked() === 1, 'An administrator can block a read-only camera');
    $reopened = settingsForm(2);
    expectSettings(isset($reopened['blocked']), 'An active DVR stream must not clear the Portal block when editing');
    expectSettings(saveSettings($reopened)[0] === 200 && $blocked() === 1, 'Resaving an imported camera keeps it blocked');
    $olderTab['watermark_intensity'] = '28';
    saveSettings($olderTab);
    expectSettings($blocked() === 1 && (int)$localRow()['watermark_intensity'] === 28, 'An older tab can edit other settings without granting access');
    unset($olderTab['camera_edit_token']);
    saveSettings($olderTab);
    expectSettings($blocked() === 1, 'A form without an edit snapshot cannot unblock the camera');

    fixture(function (&$s) { $s['servers']['two']['cam']['enabled'] = false; });
    $blockedTab = settingsForm(2);
    $unblock = settingsForm(2);
    unset($unblock['blocked']);
    expectSettings(saveSettings($unblock)[0] === 200 && $blocked() === 0, 'An explicit unblock changes local access');
    expectSettings(!isset(settingsForm(2)['blocked']), 'A disabled DVR stream must not block a read-only camera');
    saveSettings($blockedTab);
    expectSettings($blocked() === 0 && count(writes()) === $beforeWrites, 'Another tab cannot restore the block and read-only saves never write to DVR');
    fixture(function (&$s) { $s['servers']['two']['cam']['enabled'] = true; });

    $retention = static fn() => $pdo->query('SELECT retention_days FROM cameras WHERE id=2')->fetchColumn();
    $pdo->exec("UPDATE cameras SET retention_days='7d' WHERE id=2");
    foreach ([null, '', '2d'] as $remoteDays) {
        fixture(function (&$s) use ($remoteDays) { $s['servers']['two']['cam']['retentionDays'] = $remoteDays; });
        $form = settingsForm(2);
        expectSettings($form['retention_days'] === '7d', 'Read-only form displays the editable local retention');
        expectSettings(saveSettings($form)[0] === 200 && $retention() === '7d', 'Unchanged save preserves local retention');
    }
    expectSettings($pdo->query('SELECT dvr_retention_days FROM cameras WHERE id=2')->fetchColumn() === '2d', 'DVR retention is still recorded separately');
    $stale = settingsForm(2);
    $edit = settingsForm(2);
    $edit['retention_days'] = '9d';
    expectSettings(saveSettings($edit)[0] === 200 && $retention() === '9d', 'Explicit read-only retention edit stays local');
    expectSettings(saveSettings($stale)[0] === 200 && $retention() === '9d', 'Untouched retention in another tab cannot undo the edit');
    unset($stale['retention_days']);
    expectSettings(saveSettings($stale)[0] === 200 && $retention() === '9d' && count(writes()) === $beforeWrites, 'Omitted retention preserves the local setting without writing to DVR');

    fixture(function (&$s) { $s['errors']['GET /two/api/streams/cam'] = 403; });
    $readonly = settingsForm(2);
    $readonly['display_name'] = 'Read-only local title';
    $beforeWrites = count(writes());
    saveSettings($readonly);
    expectSettings(count(writes()) === $beforeWrites && $pdo->query('SELECT name FROM cameras WHERE id=2')->fetchColumn() === 'Read-only local title', 'Read-only local edit remains possible offline');

    expectSettings(DvrClient::cameraSettingsInputPatch(['name'=>'n'], ['enabled'=>true, 'source'=>'ignored']) === [], 'Unsupported aliases do not send stale fields');
    echo "camera settings: $checks checks passed\n";
} finally {
    foreach (array_reverse($processes) as $process) { proc_terminate($process); proc_close($process); }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stateDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($stateDir);
}
