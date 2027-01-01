<?php

declare(strict_types=1);

namespace SesamePortal;

final class DvrClient
{
    private const CAMERA_SETTINGS = [
        'name' => 'displayName',
        'source_url' => 'source',
        'blocked' => 'enabled',
        'retention_days' => 'retentionDays',
        'archive_enabled' => 'archiveEnabled',
        'webrtc_fast_start' => 'webrtcFastStart',
        'event_archive_retention_enabled' => 'eventArchiveRetentionEnabled',
        'event_archive_max_bytes' => 'eventArchiveMaxBytes',
        'event_archive_max_duration' => 'eventArchiveMaxDuration',
        'event_archive_max_age' => 'eventArchiveMaxAge',
        'timelapse_enabled' => 'timelapseEnabled',
        'timelapse_frames_per_hour' => 'timelapseFramesPerHour',
        'timelapse_retention_days' => 'timelapseRetentionDays',
        'timelapse_playback_fps' => 'timelapsePlaybackFps',
        'direct_archive_video_timeline_repair_mode' => 'directArchiveVideoTimelineRepairMode',
        'audio_codec' => 'audioCodec',
    ];

    public static function loadCameraSettings(array $camera): array
    {
        $name = (string)($camera['dvr_stream_name'] ?: $camera['name']);
        $result = self::apiRequest((int)$camera['server_id'], 'GET', '/api/streams/' . rawurlencode($name), null, 8);
        $stream = $result['data'] ?? null;
        if (empty($result['ok']) || !is_array($stream) || ($stream['name'] ?? null) !== $name) {
            return ['ok' => false, 'camera' => $camera];
        }
        self::cacheCameraListSettings($camera, $stream);
        foreach (self::CAMERA_SETTINGS as $field => $remote) {
            if (!array_key_exists($remote, $stream)) continue;
            // In read-only mode Portal controls access independently of the DVR's enabled flag.
            if (($camera['dvr_control_mode'] ?? '') === 'read_only'
                && in_array($field, ['name', 'retention_days', 'blocked'], true)) continue;
            $value = $stream[$remote];
            if ($field === 'blocked') $value = $value ? 0 : 1;
            elseif (is_bool($value)) $value = (int)$value;
            elseif ($field === 'name') $value = trim((string)$value) ?: $name;
            elseif ($field === 'retention_days') $value = (string)$value;
            $camera[$field] = $value;
        }
        return ['ok' => true, 'camera' => $camera];
    }

    // null means another tab is already refreshing this DVR.
    public static function refreshCameraListSettings(int $serverId): ?bool
    {
        $query = DB::pdo()->prepare('SELECT id, server_id, name, dvr_stream_name, dvr_retention_days, dvr_archive_enabled FROM cameras WHERE server_id=?');
        $query->execute([$serverId]);
        $cameras = $query->fetchAll();
        if (!$cameras) return true;

        $lock = fopen(Config::get('state_dir') . '/camera-refresh-' . $serverId . '.lock', 'c+');
        if (!$lock) return false;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $busy)) return $busy ? null : false;
            $recent = json_decode(stream_get_contents($lock), true);
            if (($recent['at'] ?? 0) > time() - 15) return (bool)$recent['ok'];
            $result = self::apiRequest($serverId, 'GET', '/api/streams', null, 5);
            $data = $result['data'] ?? null;
            $streams = is_array($data) ? (array_is_list($data) ? $data : ($data['streams'] ?? null)) : null;
            $ok = !empty($result['ok']) && is_array($streams) && array_is_list($streams);
            $byName = [];
            foreach ($ok ? $streams : [] as $stream) {
                if (is_array($stream) && is_string($stream['name'] ?? null)) {
                    $byName[$stream['name']] = $stream;
                }
            }
            foreach ($cameras as $camera) {
                $name = (string)($camera['dvr_stream_name'] ?: $camera['name']);
                if (!isset($byName[$name])) {
                    $ok = false;
                    continue;
                }
                self::cacheCameraListSettings($camera, $byName[$name]);
            }
            rewind($lock);
            ftruncate($lock, 0);
            fwrite($lock, json_encode(['at' => time(), 'ok' => $ok], JSON_THROW_ON_ERROR));
            return $ok;
        } finally {
            fclose($lock);
        }
    }

    private static function cacheCameraListSettings(array $camera, array $stream): void
    {
        $changes = [];
        if (isset($stream['retentionDays']) && (is_string($stream['retentionDays']) || is_int($stream['retentionDays']))) {
            $value = (string)$stream['retentionDays'];
            if ($camera['dvr_retention_days'] === null || $value !== (string)$camera['dvr_retention_days']) $changes['dvr_retention_days'] = $value;
        }
        if (isset($stream['archiveEnabled']) && in_array($stream['archiveEnabled'], [true, false, 0, 1], true)) {
            $value = (int)$stream['archiveEnabled'];
            if ($camera['dvr_archive_enabled'] === null || $value !== (int)$camera['dvr_archive_enabled']) $changes['dvr_archive_enabled'] = $value;
        }
        if ($changes === []) return;
        // Observations are separate from editable settings, including unsent API changes.
        $sql = 'UPDATE cameras SET ' . implode(', ', array_map(static fn($field) => $field . '=?', array_keys($changes)))
            . ' WHERE id=? AND server_id=? AND dvr_stream_name=?';
        $params = [...array_values($changes), $camera['id'], $camera['server_id'], $camera['dvr_stream_name']];
        foreach (['dvr_retention_days', 'dvr_archive_enabled'] as $field) {
            $sql .= ' AND ' . $field . ($camera[$field] === null ? ' IS NULL' : '=?');
            if ($camera[$field] !== null) $params[] = $camera[$field];
        }
        DB::pdo()->prepare($sql)->execute($params);
    }

    public static function cameraSettingsPatch(array $before, array $after): array
    {
        $old = self::editableCameraPayload($before);
        $new = self::editableCameraPayload($after);
        $patch = [];
        foreach ($new as $key => $value) {
            if (!array_key_exists($key, $old) || $old[$key] !== $value) {
                $patch[$key] = $value;
            }
        }
        if (($before['dvr_control_mode'] ?? 'managed') !== ($after['dvr_control_mode'] ?? 'managed')) {
            $patch['sourceType'] = 'direct';
            $patch['source'] = (string)$after['source_url'];
            $patch['push'] = null;
        }
        return $patch;
    }

    public static function cameraSettingsInputPatch(array $camera, array $input): array
    {
        // API PATCH/PUT callers express intent by field presence, not by the stale local copy.
        $payload = self::editableCameraPayload($camera);
        $patch = [];
        foreach (self::CAMERA_SETTINGS as $field => $remote) {
            $aliases = [$field, $remote];
            if ($field === 'name') $aliases = ['name', 'displayName', 'display_name'];
            if ($field === 'source_url') $aliases = ['source_url', 'sourceUrl'];
            if ($field === 'blocked') $aliases = ['blocked'];
            if ($field === 'event_archive_max_bytes') $aliases = [...$aliases, 'eventArchiveMaxMb', 'event_archive_max_mb'];
            if (array_intersect($aliases, array_keys($input)) && array_key_exists($remote, $payload)) {
                $patch[$remote] = $payload[$remote];
            }
        }
        return $patch;
    }

    private static function editableCameraPayload(array $camera): array
    {
        return array_merge([
            'displayName' => trim((string)$camera['name']),
            'enabled' => (int)($camera['blocked'] ?? 0) === 0,
            'retentionDays' => (string)($camera['retention_days'] ?? ''),
            'archiveEnabled' => (int)($camera['archive_enabled'] ?? 1) === 1,
            'source' => trim((string)($camera['source_url'] ?? '')),
        ], self::cameraDvrOptionsPayload($camera));
    }

    public static function syncCamera(int $cameraId, ?array $changes = null): array
    {
        $camera = Repo::camera($cameraId);
        if (!$camera || !$camera['server_id']) {
            return self::storeCameraSync($cameraId, false, 'No SesameDVR server selected');
        }

        $server = Repo::server((int)$camera['server_id']);
        if (!$server || (int)$server['blocked'] === 1) {
            return self::storeCameraSync($cameraId, false, 'SesameDVR server is unavailable or blocked');
        }

        $controlMode = (string)($camera['dvr_control_mode'] ?? 'managed');
        if ($controlMode !== 'managed') {
            return self::storeCameraSync($cameraId, true, I18n::t('cameras.readOnlySyncSkipped', 'Read-only mode: DVR management skipped'));
        }
        if ($changes === []) {
            return self::storeCameraSync($cameraId, true, I18n::t('cameras.noDvrChanges', 'No DVR settings changed'));
        }

        $token = Crypto::decrypt($server['management_token_enc'] ?? null);
        if ($token === '') {
            return self::storeCameraSync($cameraId, false, 'SesameDVR management token is missing');
        }

        $name = trim((string)($camera['dvr_stream_name'] ?: $camera['name']));
        $displayName = trim((string)($camera['name'] ?? ''));
        $displayName = $displayName !== '' ? $displayName : $name;
        if (!Util::isDvrStreamName($name)) {
            return self::storeCameraSync($cameraId, false, I18n::t('cameras.invalidStreamName', 'Technical stream name must start with a Latin letter or digit and can contain only Latin letters, digits, dot, hyphen, and underscore, up to 128 characters.'));
        }

        // An imported stream can already have a publisher on the DVR. Never replace
        // its source on a mode change, a full sync or a failed lookup.
        if ($changes === null || array_intersect(['source', 'sourceType', 'push'], array_keys($changes))) {
            $existing = self::apiRequest((int)$camera['server_id'], 'GET', '/api/streams/' . rawurlencode($name), null, 8);
            if ($existing['status'] !== 404) {
                $stream = $existing['data'] ?? null;
                if (!$existing['ok'] || !is_array($stream) || ($stream['name'] ?? null) !== $name) {
                    return self::storeCameraSync($cameraId, false, I18n::t('cameras.settingsReloadRequired', 'Reload the camera settings before saving. No changes were saved.'));
                }
                if (self::hasDedicatedPublisher($stream)) {
                    return self::storeCameraSync($cameraId, false, I18n::t('cameras.publisherProtected', 'This stream is configured on the DVR. Use read-only mode.'));
                }
            }
        }

        if ($changes !== null) {
            $endpoint = rtrim($server['base_url'], '/') . '/api/streams/' . rawurlencode($name);
            $result = self::request('PUT', $endpoint, $token, $changes);
            // An existing stream disappearing is not permission to recreate it from stale settings.
            return self::storeCameraSync($cameraId, $result['status'] >= 200 && $result['status'] < 300, self::responseSummary($result, $endpoint));
        }

        $payload = [
            'name' => $name,
            'displayName' => $displayName,
            'sourceType' => 'direct',
            'source' => $camera['source_url'],
            'push' => null,
            'enabled' => ((int)$camera['blocked'] === 0),
            'retentionDays' => $camera['retention_days'],
            'archiveEnabled' => (int)($camera['archive_enabled'] ?? 1) === 1,
            'authMode' => 'authBackend',
        ];
        $payload = array_merge($payload, self::cameraDvrOptionsPayload($camera));

        $base = rtrim($server['base_url'], '/');
        $endpoint = $base . '/api/streams/' . rawurlencode($name);
        $result = self::request('PUT', $endpoint, $token, $payload);
        if ($result['status'] === 404) {
            $endpoint = $base . '/api/streams';
            $result = self::request('POST', $endpoint, $token, $payload);
        }

        $ok = $result['status'] >= 200 && $result['status'] < 300;
        $message = self::responseSummary($result, $endpoint);
        return self::storeCameraSync($cameraId, $ok, $message);
    }

    private static function cameraDvrOptionsPayload(array $camera): array
    {
        return [
            'webrtcFastStart' => (int)($camera['webrtc_fast_start'] ?? 0) === 1,
            'eventArchiveRetentionEnabled' => (int)($camera['event_archive_retention_enabled'] ?? 0) === 1,
            'eventArchiveMaxBytes' => self::optionalNonNegativeInt($camera['event_archive_max_bytes'] ?? null),
            'eventArchiveMaxDuration' => self::optionalString($camera['event_archive_max_duration'] ?? null),
            'eventArchiveMaxAge' => self::optionalString($camera['event_archive_max_age'] ?? null),
            'timelapseEnabled' => (int)($camera['timelapse_enabled'] ?? 0) === 1,
            'timelapseFramesPerHour' => self::positiveInt($camera['timelapse_frames_per_hour'] ?? null, 60),
            'timelapseRetentionDays' => self::optionalString($camera['timelapse_retention_days'] ?? null),
            'timelapsePlaybackFps' => self::positiveInt($camera['timelapse_playback_fps'] ?? null, 25),
            'directArchiveVideoTimelineRepairMode' => self::optionalTimelineRepairMode($camera['direct_archive_video_timeline_repair_mode'] ?? null),
            'audioCodec' => self::audioCodec($camera['audio_codec'] ?? null),
        ];
    }

    private static function optionalString(mixed $value): ?string
    {
        $value = trim((string)$value);
        return $value !== '' ? $value : null;
    }

    private static function optionalNonNegativeInt(mixed $value): ?int
    {
        if ($value === null || trim((string)$value) === '') {
            return null;
        }
        return max(0, (int)$value);
    }

    private static function positiveInt(mixed $value, int $default): int
    {
        $int = (int)$value;
        return $int > 0 ? $int : $default;
    }

    private static function optionalTimelineRepairMode(mixed $value): ?string
    {
        $value = strtolower(trim((string)$value));
        return in_array($value, ['auto', 'always', 'off'], true) ? $value : null;
    }

    private static function audioCodec(mixed $value): string
    {
        return strtolower(trim((string)$value)) === 'aac' ? 'aac' : 'copy';
    }

    public static function deleteCameraStream(int $cameraId, bool $purgeArchive): array
    {
        $camera = Repo::camera($cameraId);
        if (!$camera) {
            return ['ok' => false, 'message' => 'camera_not_found'];
        }
        if (!$camera['server_id']) {
            return ['ok' => false, 'message' => 'No SesameDVR server selected'];
        }
        if (($camera['dvr_control_mode'] ?? 'managed') === 'read_only') {
            return ['ok' => false, 'message' => I18n::t('cameras.deleteDvrReadOnly', 'Read-only camera: DVR stream deletion is unavailable')];
        }

        $server = Repo::server((int)$camera['server_id']);
        if (!$server || (int)$server['blocked'] === 1) {
            return ['ok' => false, 'message' => 'SesameDVR server is unavailable or blocked'];
        }

        $token = Crypto::decrypt($server['management_token_enc'] ?? null);
        $tokenIssue = self::managementTokenIssue($server, $token);
        if ($tokenIssue !== null) {
            return ['ok' => false, 'message' => self::managementTokenIssueMessage($tokenIssue), 'reason' => $tokenIssue];
        }

        $name = trim((string)($camera['dvr_stream_name'] ?: $camera['name']));
        if ($name === '') {
            return ['ok' => false, 'message' => 'DVR stream name is empty'];
        }
        if (!Util::isDvrStreamName($name)) {
            return ['ok' => false, 'message' => I18n::t('cameras.invalidStreamName', 'Technical stream name must start with a Latin letter or digit and can contain only Latin letters, digits, dot, hyphen, and underscore, up to 128 characters.')];
        }

        $endpoint = rtrim($server['base_url'], '/') . '/api/streams/' . rawurlencode($name);
        if ($purgeArchive) {
            $endpoint .= '?purge=true';
        }
        $result = self::request('DELETE', $endpoint, $token, null, $purgeArchive ? 300 : 12);
        $message = self::responseSummary($result, $endpoint);
        if ((int)$result['status'] === 404) {
            return ['ok' => true, 'message' => $message . ' stream already absent'];
        }

        return [
            'ok' => $result['status'] >= 200 && $result['status'] < 300,
            'message' => $message,
        ];
    }

    public static function checkServer(int $serverId): array
    {
        $server = Repo::server($serverId);
        if (!$server) {
            return ['ok' => false, 'message' => 'server_not_found'];
        }

        $token = Crypto::decrypt($server['management_token_enc'] ?? null);
        $tokenIssue = self::managementTokenIssue($server, $token);
        if ($tokenIssue !== null) {
            $message = self::managementTokenIssueMessage($tokenIssue);
            DB::pdo()->prepare('UPDATE dvr_servers SET last_check_at = ?, last_check_result = ? WHERE id = ?')
                ->execute([Util::now(), $message, $serverId]);
            return ['ok' => false, 'message' => $message, 'reason' => $tokenIssue];
        }

        $result = self::request('GET', rtrim($server['base_url'], '/') . '/api/system/version', $token, null);
        $ok = $result['status'] >= 200 && $result['status'] < 300;
        $message = self::responseSummary($result, rtrim($server['base_url'], '/') . '/api/system/version');
        DB::pdo()->prepare('UPDATE dvr_servers SET last_check_at = ?, last_check_result = ? WHERE id = ?')
            ->execute([Util::now(), $message, $serverId]);
        return ['ok' => $ok, 'message' => $message];
    }

    public static function fetchServerMetrics(int $serverId): array
    {
        $server = Repo::server($serverId);
        if (!$server) {
            return ['ok' => false, 'message' => 'server_not_found'];
        }

        $token = Crypto::decrypt($server['management_token_enc'] ?? null);
        $tokenIssue = self::managementTokenIssue($server, $token);
        if ($tokenIssue !== null) {
            $message = self::managementTokenIssueMessage($tokenIssue);
            $payload = [
                'version' => ['error' => $tokenIssue],
                'status' => ['error' => $tokenIssue],
                'streams' => ['error' => $tokenIssue],
                'fetchedAt' => Util::now(),
            ];
            DB::pdo()->prepare('UPDATE dvr_servers SET last_check_at = ?, last_check_result = ?, last_metrics_at = ?, last_metrics_json = ? WHERE id = ?')
                ->execute([Util::now(), $message, Util::now(), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $serverId]);
            return ['ok' => false, 'message' => $message, 'metrics' => $payload, 'reason' => $tokenIssue];
        }

        $base = rtrim($server['base_url'], '/');
        $version = self::request('GET', $base . '/api/system/version', $token, null);
        $status = self::request('GET', $base . '/api/system/status', $token, null);
        $streams = self::request('GET', $base . '/api/streams', $token, null);
        $ok = $version['status'] >= 200 && $version['status'] < 300
            && $status['status'] >= 200 && $status['status'] < 300
            && $streams['status'] >= 200 && $streams['status'] < 300;
        $payload = [
            'version' => self::jsonOrBody($version),
            'status' => self::jsonOrBody($status),
            'streams' => self::jsonOrBody($streams),
            'fetchedAt' => Util::now(),
        ];
        $message = self::responseSummary($version, $base . '/api/system/version') . '; ' .
            self::responseSummary($status, $base . '/api/system/status') . '; ' .
            self::responseSummary($streams, $base . '/api/streams');
        DB::pdo()->prepare('UPDATE dvr_servers SET last_check_at = ?, last_check_result = ?, last_metrics_at = ?, last_metrics_json = ? WHERE id = ?')
            ->execute([Util::now(), $message, Util::now(), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $serverId]);
        return ['ok' => $ok, 'message' => $message, 'metrics' => $payload];
    }

    public static function listStreams(int $serverId): array
    {
        return self::apiRequest($serverId, 'GET', '/api/streams', null, 20);
    }

    private static function managementTokenIssue(array $server, string $token): ?string
    {
        if ($token !== '') {
            return null;
        }

        $encoded = trim((string)($server['management_token_enc'] ?? ''));
        return $encoded === '' ? 'management_token_missing' : 'management_token_unreadable';
    }

    private static function managementTokenIssueMessage(string $issue): string
    {
        return $issue === 'management_token_unreadable'
            ? 'Management token cannot be decrypted'
            : 'Management token is not configured';
    }

    public static function cameraSetup(int $serverId, int $actorId): CameraSetup
    {
        // Keep the same trusted endpoint and management credential for preflight and write.
        $server = Repo::server($serverId);
        if (!$server || (int)$server['blocked'] !== 0) {
            throw new CameraSetupError('server_unavailable', 403);
        }
        $base = rtrim($server['base_url'], '/');
        $url = parse_url($base);
        if (strtolower($url['scheme'] ?? '') !== 'https' || empty($url['host'])
            || array_intersect(['pass', 'user', 'fragment', 'query'], array_keys($url))) {
            throw new CameraSetupError('https_required', 422);
        }
        $token = Crypto::decrypt($server['management_token_enc'] ?? null);
        if (!$token || preg_match('/[[:cntrl:]]/', $token)) {
            throw new CameraSetupError('no_credential', 422);
        }
        $request = static fn(string $method, string $path, ?array $payload) =>
            self::request($method, $base . $path, $token, $payload, 25);
        return new CameraSetup($request, $serverId, $actorId, $base);
    }

    private static function apiRequest(int $serverId, string $method, string $path, ?array $payload = null, int $timeout = 12): array
    {
        $server = Repo::server($serverId);
        if (!$server || (int)$server['blocked'] === 1) {
            return ['ok' => false, 'status' => 0, 'message' => 'SesameDVR server is unavailable or blocked', 'data' => null];
        }

        $token = Crypto::decrypt($server['management_token_enc'] ?? null);
        $tokenIssue = self::managementTokenIssue($server, $token);
        if ($tokenIssue !== null) {
            return [
                'ok' => false,
                'status' => 0,
                'message' => self::managementTokenIssueMessage($tokenIssue),
                'reason' => $tokenIssue,
                'data' => null,
            ];
        }

        $endpoint = rtrim($server['base_url'], '/') . $path;
        $result = self::request($method, $endpoint, $token, $payload, $timeout);
        $ok = $result['status'] >= 200 && $result['status'] < 300;
        return [
            'ok' => $ok,
            'status' => (int)$result['status'],
            'message' => self::responseSummary($result, $endpoint),
            'data' => self::jsonOrBody($result),
            'contentType' => (string)($result['content_type'] ?? ''),
        ];
    }

    private static function hasDedicatedPublisher(array $stream): bool
    {
        $push = $stream['push'] ?? null;
        if (!is_array($push)) {
            return false;
        }

        return ($stream['sourceType'] ?? $stream['source_type'] ?? '') === 'push'
            && ($push['publisherKind'] ?? $push['publisher_kind'] ?? '') === 'agent';
    }

    private static function request(string $method, string $url, string $token, ?array $payload, int $timeout = 12): array
    {
        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        if ($token !== '') {
            $headers[] = 'X-Management-Token: ' . $token;
        }
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES));
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) ?: 0;
        $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '';
        $error = curl_error($ch);
        curl_close($ch);
        return ['status' => $status, 'body' => $body === false ? $error : (string)$body, 'content_type' => (string)$contentType];
    }

    private static function storeCameraSync(int $cameraId, bool $ok, string $message): array
    {
        DB::pdo()->prepare('UPDATE cameras SET last_sync_at = ?, last_sync_ok = ?, last_sync_message = ? WHERE id = ?')
            ->execute([Util::now(), $ok ? 1 : 0, mb_substr($message, 0, 1000), $cameraId]);
        return ['ok' => $ok, 'message' => $message];
    }

    private static function responseSummary(array $result, string $endpoint): string
    {
        $body = trim((string)($result['body'] ?? ''));
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $body = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $body = preg_replace('/\s+/', ' ', $body);
        return 'HTTP ' . (int)($result['status'] ?? 0) . ' ' . $endpoint . ' ' . mb_substr((string)$body, 0, 420);
    }

    private static function jsonOrBody(array $result): mixed
    {
        $decoded = json_decode((string)($result['body'] ?? ''), true);
        if (is_array($decoded)) {
            return $decoded;
        }
        return [
            'httpStatus' => (int)($result['status'] ?? 0),
            'body' => mb_substr((string)($result['body'] ?? ''), 0, 1000),
        ];
    }
}
