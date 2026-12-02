<?php

declare(strict_types=1);

namespace SesamePortal;

final class DvrClient
{
    public static function syncCamera(int $cameraId): array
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
        if ($controlMode === 'read_only') {
            return self::storeCameraSync($cameraId, true, I18n::t('cameras.readOnlySyncSkipped', 'Read-only mode: DVR management skipped'));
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

        if ($controlMode === 'edge_agent') {
            $agentId = trim((string)($camera['agent_id'] ?? ''));
            $agentCameraId = trim((string)($camera['agent_camera_id'] ?? ''));
            if ($name === '' || $agentId === '' || $agentCameraId === '') {
                return self::storeCameraSync($cameraId, false, I18n::t('cameras.agentRequired', 'Edge-agent mode requires server, Agent ID, and Agent camera ID'));
            }

            $payload = [
                'name' => $name,
                'displayName' => $displayName,
                'sourceType' => 'push',
                'source' => 'push://' . $name,
                'enabled' => ((int)$camera['blocked'] === 0),
                'retentionDays' => $camera['retention_days'],
                'archiveEnabled' => (int)($camera['archive_enabled'] ?? 1) === 1,
                'authMode' => 'authBackend',
                'push' => [
                    'transport' => 'rtmp',
                    'publisherKind' => 'agent',
                    'streamName' => $name,
                    'requested' => true,
                    'agentId' => $agentId,
                    'agentCameraId' => $agentCameraId,
                    'onvifEventsRequested' => (int)($camera['onvif_events_requested'] ?? 0) === 1,
                ],
            ];
        } else {
            $existing = self::fetchStream($server, $token, $name);
            if (is_array($existing) && self::streamUsesAgentPublisher($existing)) {
                return self::storeCameraSync($cameraId, false, I18n::t('cameras.agentOverwriteBlocked', 'This DVR stream is already managed by Edge Agent. Switch the Portal camera to Edge Agent or read-only mode to avoid overwriting push configuration.'));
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
        }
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

        if ($ok && $controlMode === 'managed' && trim((string)($camera['onvif_host'] ?? '')) !== '') {
            $onvifPayload = [
                'id' => $name,
                'name' => $displayName,
                'host' => trim((string)$camera['onvif_host']),
                'port' => max(1, min(65535, (int)($camera['onvif_port'] ?: 80))),
                'username' => trim((string)($camera['onvif_username'] ?? '')),
                'password' => trim((string)($camera['onvif_password'] ?? '')),
                'enabled' => ((int)$camera['blocked'] === 0),
                'eventsEnabled' => true,
                'sourceStreams' => [$name],
            ];
            $eventsRetentionDays = self::retentionDaysToDays($camera['retention_days'] ?? null);
            if ($eventsRetentionDays !== null) {
                $onvifPayload['eventsRetentionDays'] = $eventsRetentionDays;
            }
            $onvifResult = self::upsertOnvifDevice((int)$camera['server_id'], $onvifPayload);
            $onvifPath = $onvifResult['deviceId'] ?? $name;
            $onvifMsg = self::responseSummary(['status' => $onvifResult['status'] ?? 0, 'body' => json_encode($onvifResult['data'] ?? null)], '/api/onvif/devices/' . rawurlencode((string)$onvifPath));
            $message .= ' | ONVIF: ' . $onvifMsg;
            if (($onvifResult['status'] ?? 0) >= 200 && ($onvifResult['status'] ?? 0) < 300 && $onvifPath !== null && $onvifPath !== '') {
                $caps = self::checkOnvifCapabilities((int)$camera['server_id'], [(string)$onvifPath]);
                $message .= ' | ONVIF caps: ' . self::responseSummary($caps, '/api/onvif/devices/capabilities/check');
                if ($caps['ok']) {
                    $subscribe = self::apiRequest((int)$camera['server_id'], 'POST', '/api/onvif/devices/' . rawurlencode((string)$onvifPath) . '/events/subscribe');
                    $message .= ' | ONVIF subscribe: ' . self::responseSummary($subscribe, '/api/onvif/devices/' . rawurlencode((string)$onvifPath) . '/events/subscribe');
                } else {
                    $message .= ' | ONVIF subscribe: skipped (capabilities check failed)';
                }
            }
        }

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

    private static function retentionDaysToDays(mixed $value): ?int
    {
        $value = strtolower(trim((string)$value));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(d|day|days|h|hour|hours|m|min|mins|minutes)?$/', $value, $matches) !== 1) {
            return null;
        }
        $amount = (float)$matches[1];
        $unit = $matches[2] ?? 'd';
        if ($unit === '') {
            $unit = 'd';
        }
        $days = match ($unit) {
            'h', 'hour', 'hours' => $amount / 24,
            'm', 'min', 'mins', 'minutes' => $amount / 1440,
            default => $amount,
        };
        if ($days <= 0) {
            return null;
        }
        return max(1, (int)ceil($days));
    }

    private static function audioCodec(mixed $value): string
    {
        $codec = strtolower(trim((string)$value));
        return match ($codec) {
            'disabled', 'none', 'off' => 'disabled',
            'aac' => 'aac',
            'passthrough', 'source' => 'passthrough',
            default => 'copy',
        };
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

        $onvifResult = null;
        $status = (int)$result['status'];
        if (($status >= 200 && $status < 300) || $status === 404) {
            $onvifResult = self::deleteOnvifDevice((int)$camera['server_id'], $name);
            $onvifMsg = self::responseSummary(['status' => $onvifResult['status'] ?? 0, 'body' => json_encode($onvifResult['data'] ?? null)], '/api/onvif/devices/' . rawurlencode($name));
            $message .= ' | ONVIF: ' . $onvifMsg;
        }

        if ($status === 404) {
            return ['ok' => true, 'message' => $message . ' stream already absent', 'onvif' => $onvifResult];
        }

        return [
            'ok' => $status >= 200 && $status < 300,
            'message' => $message,
            'onvif' => $onvifResult,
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

    /**
     * Живые статусы потоков сервера для таблицы камер. Использует /api/streams
     * и кэширует только этот блок в last_metrics_json, не выдавая старые
     * version/status за свежие данные.
     *
     * @return list<array<string,mixed>>
     */
    public static function serverStreamStatuses(int $serverId, int $ttlSeconds = 45): array
    {
        $server = Repo::server($serverId);
        if (!$server || (int)($server['blocked'] ?? 0) === 1) {
            return [];
        }

        $token = Crypto::decrypt($server['management_token_enc'] ?? null);
        if ($token === '') {
            return [];
        }

        $metrics = json_decode((string)($server['last_metrics_json'] ?? ''), true);
        $metrics = is_array($metrics) ? $metrics : [];
        $cachedStreams = $metrics['streams']['streams'] ?? null;
        $streamsFetchedAt = (int)($metrics['streamsFetchedAt'] ?? 0);
        if (is_array($cachedStreams) && $streamsFetchedAt > 0 && (time() - $streamsFetchedAt) <= max(1, $ttlSeconds)) {
            return $cachedStreams;
        }

        $result = self::request('GET', rtrim((string)$server['base_url'], '/') . '/api/streams', $token, null, 8);
        if ((int)$result['status'] < 200 || (int)$result['status'] >= 300) {
            return is_array($cachedStreams) ? $cachedStreams : [];
        }

        $decoded = json_decode((string)$result['body'], true);
        $streams = is_array($decoded) && is_array($decoded['streams'] ?? null) ? $decoded['streams'] : null;
        if (!is_array($streams)) {
            return is_array($cachedStreams) ? $cachedStreams : [];
        }

        $metrics['streams'] = $decoded;
        $metrics['streamsFetchedAt'] = time();
        DB::pdo()->prepare('UPDATE dvr_servers SET last_metrics_json = ? WHERE id = ?')
            ->execute([json_encode($metrics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $serverId]);

        return $streams;
    }

    public static function listAgents(int $serverId): array
    {
        return self::apiRequest($serverId, 'GET', '/api/agents');
    }

    public static function createAgent(int $serverId, array $payload): array
    {
        return self::apiRequest($serverId, 'POST', '/api/agents', $payload);
    }

    public static function updateAgent(int $serverId, string $agentId, array $payload): array
    {
        return self::apiRequest($serverId, 'PATCH', '/api/agents/' . rawurlencode($agentId), $payload);
    }

    public static function deleteAgent(int $serverId, string $agentId): array
    {
        return self::apiRequest($serverId, 'DELETE', '/api/agents/' . rawurlencode($agentId));
    }

    public static function setAgentEnrollmentPassword(int $serverId, string $agentId, string $password): array
    {
        return self::apiRequest($serverId, 'POST', '/api/agents/' . rawurlencode($agentId) . '/enrollment-password', ['password' => $password]);
    }

    public static function revokeAgent(int $serverId, string $agentId): array
    {
        return self::apiRequest($serverId, 'POST', '/api/agents/' . rawurlencode($agentId) . '/revoke');
    }

    public static function rotateAgentSecret(int $serverId, string $agentId): array
    {
        return self::apiRequest($serverId, 'POST', '/api/agents/' . rawurlencode($agentId) . '/rotate-secret');
    }

    public static function agentCameras(int $serverId, string $agentId): array
    {
        return self::apiRequest($serverId, 'GET', '/api/agents/' . rawurlencode($agentId) . '/cameras');
    }

    public static function scanAgentCameras(int $serverId, string $agentId): array
    {
        return self::apiRequest($serverId, 'POST', '/api/agents/' . rawurlencode($agentId) . '/cameras/scan');
    }

    public static function agentDiagnostics(int $serverId, string $agentId): array
    {
        return self::apiRequest($serverId, 'POST', '/api/agents/' . rawurlencode($agentId) . '/diagnostics');
    }

    public static function agentCommands(int $serverId, string $agentId): array
    {
        return self::apiRequest($serverId, 'GET', '/api/agents/' . rawurlencode($agentId) . '/commands');
    }

    public static function agentCommand(int $serverId, string $agentId, string $command, array $payload, ?int $timeoutMs = null): array
    {
        $body = [
            'command' => $command,
            'payload' => $payload === [] ? new \stdClass() : $payload,
        ];
        if ($timeoutMs !== null && $timeoutMs > 0) {
            $body['timeoutMs'] = $timeoutMs;
        }
        return self::apiRequest($serverId, 'POST', '/api/agents/' . rawurlencode($agentId) . '/commands', $body);
    }

    public static function agentLogs(int $serverId, string $agentId): array
    {
        return self::apiRequest($serverId, 'GET', '/api/agents/' . rawurlencode($agentId) . '/logs');
    }

    public static function agentSnapshot(int $serverId, string $agentId, string $cameraId, bool $fresh = false): array
    {
        $path = '/api/agents/' . rawurlencode($agentId) . '/cameras/' . rawurlencode($cameraId) . '/snapshot.jpg';
        $path .= '?timeoutMs=2500' . ($fresh ? '&fresh=true' : '');
        return self::apiRequest($serverId, 'GET', $path, null, 5, false);
    }

    public static function listOnvifDevices(int $serverId): array
    {
        return self::apiRequest($serverId, 'GET', '/api/onvif/devices');
    }

    public static function getOnvifDevice(int $serverId, string $id): array
    {
        return self::apiRequest($serverId, 'GET', '/api/onvif/devices/' . rawurlencode($id));
    }

    public static function subscribeOnvifEvents(int $serverId, string $streamName): array
    {
        $deviceId = self::resolveOnvifDeviceId($serverId, $streamName);
        if ($deviceId === null) {
            return ['ok' => false, 'status' => 404, 'message' => 'ONVIF device is not synced yet for stream ' . $streamName, 'data' => null];
        }
        return self::apiRequest($serverId, 'POST', '/api/onvif/devices/' . rawurlencode($deviceId) . '/events/subscribe');
    }

    public static function motionEvents(int $serverId, string $streamName, int $from, int $to): array
    {
        if ($streamName === '') {
            return ['ok' => false, 'status' => 0, 'message' => 'DVR stream name is empty', 'data' => null, 'intervals' => []];
        }
        if (!Util::isDvrStreamName($streamName)) {
            return ['ok' => false, 'status' => 0, 'message' => 'DVR stream name is not valid', 'data' => null, 'intervals' => []];
        }

        $from = max(0, $from);
        $to = max($from, $to);
        $endpoint = '/' . rawurlencode($streamName) . '/motion_events.json?' . http_build_query(['from' => $from, 'to' => $to]);
        $result = self::apiRequest($serverId, 'GET', $endpoint, null, 15);
        $result['intervals'] = is_array($result['data']) ? self::normalizeMotionIntervals($result['data']) : [];
        return $result;
    }

    public static function timestampPreview(int $cameraId, int $timestamp): array
    {
        $camera = Repo::camera($cameraId);
        if (!$camera || !$camera['server_id']) {
            return ['status' => 0, 'body' => '', 'contentType' => '', 'message' => 'Camera has no DVR server'];
        }

        $server = Repo::server((int)$camera['server_id']);
        $stream = trim((string)($camera['dvr_stream_name'] ?? '') ?: (string)($camera['name'] ?? ''));
        if (!$server || (int)$server['blocked'] === 1 || $stream === '') {
            return ['status' => 0, 'body' => '', 'contentType' => '', 'message' => 'DVR server is unavailable or stream is empty'];
        }
        if (!Util::isDvrStreamName($stream)) {
            return ['status' => 0, 'body' => '', 'contentType' => '', 'message' => 'DVR stream name is not valid'];
        }

        $token = Crypto::decrypt($server['management_token_enc'] ?? null);
        if ($token === '') {
            return ['status' => 0, 'body' => '', 'contentType' => '', 'message' => 'Management token is not configured'];
        }

        $url = rtrim((string)$server['base_url'], '/') . '/' . rawurlencode($stream) . '/' . max(1, $timestamp) . '-preview.jpg';
        $result = self::request('GET', $url, $token, null, 15);
        $contentType = (string)($result['content_type'] ?? '');
        if ($contentType === '' || str_starts_with(strtolower($contentType), 'application/json')) {
            $contentType = 'image/jpeg';
        }
        return [
            'status' => (int)$result['status'],
            'body' => (string)($result['body'] ?? ''),
            'contentType' => $contentType,
        ];
    }

    private static function resolveOnvifDeviceId(int $serverId, string $streamName): ?string
    {
        if ($streamName === '') {
            return null;
        }

        $page = 1;
        $pageSize = 1000;
        $byId = null;
        while (true) {
            $result = self::apiRequest($serverId, 'GET', '/api/onvif/devices?page=' . $page . '&pageSize=' . $pageSize);
            if (!$result['ok'] || !is_array($result['data'])) {
                break;
            }
            $devices = $result['data']['devices'] ?? $result['data'] ?? null;
            if (!is_array($devices)) {
                break;
            }
            foreach ($devices as $device) {
                if (!is_array($device)) {
                    continue;
                }
                $id = trim((string)($device['id'] ?? ''));
                if ($id === $streamName && $byId === null) {
                    $byId = $id;
                }
                $streams = $device['sourceStreams'] ?? $device['source_streams'] ?? $device['streams'] ?? [];
                if (is_array($streams) && in_array($streamName, $streams, true)) {
                    if ($id !== '') {
                        return $id;
                    }
                }
            }
            if (count($devices) < $pageSize) {
                break;
            }
            $page++;
            if ($page > 64) {
                break;
            }
        }
        return $byId;
    }

    public static function upsertOnvifDevice(int $serverId, array $payload): array
    {
        $streamName = trim((string)($payload['id'] ?? ''));
        if ($streamName === '') {
            return ['ok' => false, 'status' => 0, 'message' => 'ONVIF stream name is empty', 'data' => null, 'deviceId' => null];
        }

        $resolvedId = self::resolveOnvifDeviceId($serverId, $streamName);
        if ($resolvedId !== null) {
            $result = self::apiRequest($serverId, 'PUT', '/api/onvif/devices/' . rawurlencode($resolvedId), $payload);
            $result['deviceId'] = $resolvedId;
            return $result;
        }

        $result = self::apiRequest($serverId, 'POST', '/api/onvif/devices', $payload);
        if ($result['ok'] && is_array($result['data'])) {
            $result['deviceId'] = trim((string)($result['data']['id'] ?? $streamName));
        } else {
            $result['deviceId'] = null;
        }
        return $result;
    }

    public static function deleteOnvifDevice(int $serverId, string $streamName): array
    {
        if ($streamName === '') {
            return ['ok' => false, 'status' => 0, 'message' => 'ONVIF stream name is empty', 'data' => null];
        }
        $resolvedId = self::resolveOnvifDeviceId($serverId, $streamName);
        if ($resolvedId === null) {
            return ['ok' => true, 'status' => 200, 'message' => 'ONVIF device already absent for stream ' . $streamName, 'data' => null];
        }
        return self::apiRequest($serverId, 'DELETE', '/api/onvif/devices/' . rawurlencode($resolvedId));
    }

    public static function scanOnvifDevices(int $serverId): array
    {
        return self::apiRequest($serverId, 'POST', '/api/onvif/devices/scan');
    }

    public static function checkOnvifDevice(int $serverId, string $id): array
    {
        return self::apiRequest($serverId, 'POST', '/api/onvif/devices/' . rawurlencode($id) . '/check');
    }

    public static function checkOnvifCapabilities(int $serverId, array $ids): array
    {
        $ids = array_slice(array_unique(array_map('strval', $ids)), 0, 200);
        $ids = array_values(array_filter($ids, 'strlen'));
        if ($ids === []) {
            return ['ok' => false, 'status' => 0, 'message' => 'ONVIF device id list is empty', 'data' => null];
        }
        return self::apiRequest($serverId, 'POST', '/api/onvif/devices/capabilities/check', ['ids' => $ids], 30);
    }

    public static function verifyCameraOnvif(int $cameraId): array
    {
        $camera = Repo::camera($cameraId);
        if (!$camera || !$camera['server_id']) {
            return ['ok' => false, 'message' => 'Camera has no DVR server', 'capabilities' => 'error', 'events' => 'error'];
        }

        $server = Repo::server((int)$camera['server_id']);
        if (!$server || (int)$server['blocked'] === 1) {
            return ['ok' => false, 'message' => 'SesameDVR server is unavailable or blocked', 'capabilities' => 'error', 'events' => 'error'];
        }

        $controlMode = (string)($camera['dvr_control_mode'] ?? 'managed');
        $onvifHost = trim((string)($camera['onvif_host'] ?? ''));
        if ($controlMode === 'read_only') {
            return ['ok' => false, 'message' => I18n::t('cameras.readOnlySyncSkipped', 'Read-only mode: DVR management skipped'), 'capabilities' => 'skipped', 'events' => 'skipped'];
        }
        if ($controlMode === 'edge_agent') {
            return ['ok' => false, 'message' => I18n::t('cameras.onvifEdgeAgentUnavailable', 'Edge-agent mode: ONVIF is managed by the agent'), 'capabilities' => 'skipped', 'events' => 'skipped'];
        }
        if ($onvifHost === '') {
            return ['ok' => false, 'message' => 'ONVIF host is not configured for this camera', 'capabilities' => 'skipped', 'events' => 'skipped'];
        }

        $streamName = trim((string)($camera['dvr_stream_name'] ?: $camera['name']));
        if (!Util::isDvrStreamName($streamName)) {
            return ['ok' => false, 'message' => I18n::t('cameras.invalidStreamName', 'Technical stream name must start with a Latin letter or digit and can contain only Latin letters, digits, dot, hyphen, and underscore, up to 128 characters.'), 'capabilities' => 'error', 'events' => 'error'];
        }

        $deviceId = self::resolveOnvifDeviceId((int)$camera['server_id'], $streamName);
        if ($deviceId === null) {
            return ['ok' => false, 'message' => 'ONVIF device is not synced yet for stream ' . $streamName . '. Run camera sync first.', 'capabilities' => 'error', 'events' => 'error'];
        }

        $capsResult = self::checkOnvifCapabilities((int)$camera['server_id'], [$deviceId]);
        if (!$capsResult['ok']) {
            return ['ok' => false, 'message' => $capsResult['message'], 'capabilities' => 'error', 'events' => 'error'];
        }

        $caps = self::extractCapabilitiesStatus($capsResult['data']);
        $events = self::describeOnvifEventsStatus(self::apiRequest((int)$camera['server_id'], 'GET', '/api/onvif/devices/' . rawurlencode($deviceId) . '/events/status'));

        if (str_starts_with($events, 'error') && $caps['ok']) {
            $subscribe = self::subscribeOnvifEvents((int)$camera['server_id'], $streamName);
            if ($subscribe['ok']) {
                $events = self::describeOnvifEventsStatus(self::apiRequest((int)$camera['server_id'], 'GET', '/api/onvif/devices/' . rawurlencode($deviceId) . '/events/status'));
            } else {
                $events = 'error (' . $subscribe['message'] . ')';
            }
        }

        $message = 'ONVIF caps: ' . ($caps['label'] ?? 'unknown') . ' | events: ' . $events;
        return ['ok' => $caps['ok'] ?? false, 'message' => $message, 'capabilities' => $caps['label'] ?? 'unknown', 'events' => $events];
    }

    private static function extractCapabilitiesStatus(mixed $data): array
    {
        $devices = null;
        if (is_array($data)) {
            if (isset($data['devices']) && is_array($data['devices'])) {
                $devices = $data['devices'];
            } elseif (isset($data[0]) && is_array($data[0])) {
                $devices = $data;
            } elseif (is_array($data) && array_key_exists('capabilitiesStatus', $data)) {
                $devices = [$data];
            }
        }
        $first = is_array($devices) ? ($devices[0] ?? null) : null;
        if (!is_array($first)) {
            return ['ok' => false, 'label' => 'unknown'];
        }
        $status = trim((string)($first['capabilitiesStatus'] ?? ''));
        if ($status !== '') {
            return ['ok' => strtolower($status) === 'ok', 'label' => $status];
        }
        $caps = $first['capabilities'] ?? null;
        $onvif = is_array($caps) ? ($caps['onvif'] ?? null) : null;
        $ready = is_array($onvif) ? ((int)($onvif['ready'] ?? 0) === 1) : false;
        return ['ok' => $ready, 'label' => $ready ? 'ok' : 'N/A'];
    }

    private static function describeOnvifEventsStatus(array $result): string
    {
        if (!$result['ok']) {
            return 'error';
        }
        $data = is_array($result['data']) ? $result['data'] : [];
        $sub = is_array($data['subscription'] ?? null) ? $data['subscription'] : $data;
        $state = trim((string)($sub['state'] ?? ''));
        $connection = trim((string)($sub['connectionState'] ?? ''));
        $received = (int)($sub['received'] ?? 0);
        if ($state === '') {
            $state = 'error';
        }
        if ($connection === '') {
            $connection = 'unknown';
        }
        return $state . '/' . $connection . ', received=' . $received;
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

    private static function apiRequest(int $serverId, string $method, string $path, ?array $payload = null, int $timeout = 12, bool $decodeJson = true): array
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
            'data' => $decodeJson ? self::jsonOrBody($result) : $result['body'],
            'contentType' => (string)($result['content_type'] ?? ''),
        ];
    }

    private static function fetchStream(array $server, string $token, string $name): ?array
    {
        if ($name === '') {
            return null;
        }

        $endpoint = rtrim($server['base_url'], '/') . '/api/streams/' . rawurlencode($name);
        $result = self::request('GET', $endpoint, $token, null, 8);
        if ((int)$result['status'] < 200 || (int)$result['status'] >= 300) {
            return null;
        }

        $decoded = json_decode((string)$result['body'], true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function streamUsesAgentPublisher(array $stream): bool
    {
        $push = $stream['push'] ?? null;
        if (!is_array($push)) {
            return false;
        }

        return ($stream['sourceType'] ?? $stream['source_type'] ?? '') === 'push'
            && ($push['publisherKind'] ?? $push['publisher_kind'] ?? '') === 'agent';
    }

    private static function normalizeMotionIntervals(array $data): array
    {
        $intervals = $data['intervals'] ?? [];
        if (!is_array($intervals)) {
            return [];
        }

        $out = [];
        foreach ($intervals as $item) {
            if (!is_array($item)) {
                continue;
            }
            $from = (int)($item['from'] ?? $item['start'] ?? $item['startTime'] ?? $item['minTime'] ?? 0);
            $to = (int)($item['to'] ?? $item['end'] ?? $item['endTime'] ?? $item['maxTime'] ?? $from);
            if ($from <= 0 || $to < $from) {
                continue;
            }
            $out[] = [
                'from' => $from,
                'to' => $to,
                'duration' => max(0, (int)($item['duration'] ?? ($to - $from))),
                'state' => trim((string)($item['state'] ?? 'motion')) !== '' ? trim((string)$item['state']) : 'motion',
                'deviceId' => trim((string)($item['deviceId'] ?? '')),
            ];
        }
        return $out;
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
