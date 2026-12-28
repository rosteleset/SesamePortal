<?php

declare(strict_types=1);

namespace SesamePortal;

trait AuthBackend
{
    private static function authBackend(): void
    {
        $token = self::playbackTokenFromAuthRequest();
        $mp4Export = ($_GET['operation'] ?? null) === 'archive_mp4_export';
        if (str_starts_with($token, RbtAuthBackend::PREFIX)) {
            [$status, $body] = RbtAuthBackend::playbackResponse($token, self::authBackendPtzRequest());
            if ($status === 200 && $mp4Export && (int)(self::authBackendCamera(self::cameraNameFromAuthRequest())['watermark_enabled'] ?? 0) === 1) {
                // RBT credentials identify a client, not a Portal login.
                [$status, $body] = [403, "watermark_identity_required\n"];
            }
            header('Cache-Control: no-store');
            http_response_code($status);
            echo $body;
            return;
        }
        $cameraName = self::cameraNameFromAuthRequest();
        $session = str_starts_with($token, PortalSessions::PREFIX);
        $staticUser = null;
        if ($session) {
            $user = PortalSessions::lookup($token);
        } else {
            $user = TokenService::userByDailyToken($token) ?? ($staticUser = TokenService::userByStaticToken($token));
        }
        $proto = strtolower(self::usableAuthValue($_GET['proto'] ?? ''));
        if (!$user || $cameraName === '' || (!$session && (int)$user['max_sessions'] > 0)
            || ($session && ($_GET['action'] ?? '') === 'publish')
            || !PlaybackIpRanges::allows($user['playback_ip_ranges'], $_GET['ip'] ?? null)) {
            http_response_code(403);
            echo "denied\n";
            return;
        }
        $ipRestricted = !empty($user['playback_ip_ranges']);
        if ($ipRestricted && in_array($proto, ['hls', 'failover'], true) && ($_GET['protected_segments'] ?? '') !== '1') {
            http_response_code(403);
            echo "protected_segments_required\n";
            return;
        }

        // Blocked cameras must reach the ACL check, not the unknown-stream admin exception.
        $camera = self::authBackendCamera($cameraName);
        if (!$camera && !self::authBackendAllowsUnknownCamera($staticUser)) {
            http_response_code(403);
            echo "denied\n";
            return;
        }

        if ($camera && !Repo::cameraAllowedForUser($user, (int)$camera['id'])) {
            http_response_code(403);
            echo "denied\n";
            return;
        }

        $restricted = $ipRestricted || (int)$user['max_sessions'] > 0;
        $checkDuringPlayback = in_array($proto, ['webrtc', 'rtsp'], true) && ($session || $restricted) && ($_GET['action'] ?? '') !== 'publish';
        $support = $_GET['supports_session_recheck'] ?? null;
        $lease = $checkDuringPlayback && $support === '1';
        // Legacy DVRs pass the opaque token through but only ask once. Never downgrade a restricted user.
        if ($checkDuringPlayback && !$lease && ($restricted || !in_array($support, [null, '0'], true))) {
            http_response_code(403);
            echo "session_recheck_required\n";
            return;
        }
        if (self::userArchiveHidden($user)) {
            $restriction = self::authBackendArchiveRestriction();
            if ($mp4Export || $restriction === 'deny') {
                http_response_code(403);
                echo "archive_denied\n";
                return;
            }
            if ($restriction === 'capability' && !$lease) {
                if ($session) PortalSessions::touch($token, (int)$user['session_last_seen']);
                self::authBackendCapabilityResponse(false, $user);
                return;
            }
        }

        $audit = $camera ? self::authBackendAuditEvent($camera) : null;
        if ($audit !== null) {
            Audit::logForUser((int)$user['id'], $audit['action'], $audit['details']);
        }

        if ($session) PortalSessions::touch($token, (int)$user['session_last_seen']);
        if ($mp4Export) {
            header('Cache-Control: no-store');
        }
        if ($mp4Export && (int)($camera['watermark_enabled'] ?? 0) === 1
            && (int)($user['skip_mp4_watermark'] ?? 0) !== 1) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['export_watermark' => [
                'login' => (string)$user['login'],
                'intensity' => self::watermarkIntensity($camera['watermark_intensity']),
            ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } elseif ($lease) {
            header('X-Sesame-Session-Recheck: 1');
            header('Content-Type: application/json; charset=utf-8');
            echo "{\"session_recheck\":true}\n";
        } elseif (self::authBackendPtzRequest()) {
            self::authBackendCapabilityResponse(!self::userArchiveHidden($user), $user);
        } else {
            echo "ok\n";
        }
    }

    private static function authBackendAllowsUnknownCamera(?array $staticUser): bool
    {
        return $staticUser !== null && ($staticUser['role'] ?? '') === 'admin';
    }

    private static function authBackendCamera(string $name): ?array
    {
        $stmt = DB::pdo()->prepare('SELECT id, name, dvr_stream_name, watermark_enabled, watermark_intensity FROM cameras WHERE (dvr_stream_name = ? OR name = ?) LIMIT 1');
        $stmt->execute([$name, $name]);
        return $stmt->fetch() ?: null;
    }

    private static function userArchiveHidden(array $user): bool
    {
        return (int)($user['hide_archive'] ?? 0) === 1;
    }

    private static function userPtzAllowed(array $user): bool
    {
        return ($user['role'] ?? '') === 'admin' || (int)($user['ptz_allowed'] ?? 0) === 1;
    }

    private static function authBackendArchiveRestriction(): string
    {
        $proto = strtolower(self::usableAuthValue($_GET['proto'] ?? ''));
        $dvr = strtolower(self::usableAuthValue($_GET['dvr'] ?? ''));

        foreach (self::authRequestTargets() as $target) {
            if (self::authTargetIsArchiveMedia($target)) {
                return 'deny';
            }
            if (self::authTargetIsArchiveMetadata($target)) {
                return 'capability';
            }
        }

        if ($proto === 'player') {
            return 'capability';
        }

        if ($dvr === 'true' && in_array($proto, ['hls', 'failover'], true)) {
            return 'deny';
        }

        return 'allow';
    }

    private static function authTargetIsArchiveMetadata(string $target): bool
    {
        $file = basename((string)(parse_url($target, PHP_URL_PATH) ?: ''));
        return in_array($file, [
            'playback_info.json',
            'recording_status.json',
            'timeline_ranges.json',
            'motion_events.json',
            'timelapse_segments.json',
        ], true);
    }

    private static function authTargetIsArchiveMedia(string $target): bool
    {
        $path = '/' . ltrim((string)(parse_url($target, PHP_URL_PATH) ?: ''), '/');
        $file = basename($path);
        if (preg_match('/^archive-\d+-\d+\.mp4$/', $file)) {
            return true;
        }
        if (preg_match('~/dvr(?:/|$)~', $path)) {
            return true;
        }
        if (preg_match('/^(index|motion|timelapse)-.+\.m3u8$/', $file)) {
            return true;
        }
        if (in_array($file, ['dvr.m3u8', 'motion_dvr.m3u8', 'timelapse_dvr.m3u8'], true)) {
            return true;
        }
        return false;
    }

    private static function authBackendCapabilityResponse(bool $allowArchive, array $user): void
    {
        $payload = $allowArchive ? [] : ['allowed_dvr_ranges' => []];

        if (self::authBackendPtzRequest()) {
            $payload['ptz_allowed'] = self::userPtzAllowed($user);
            $payload['user_id'] = (string)$user['id'];
        }

        if (!$allowArchive && self::authBackendPlayerRequest()) {
            $overlays = self::hiddenArchivePlayerOverlays();
            if ($overlays !== []) {
                $payload['playerOverlays'] = $overlays;
            }
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . "\n";
    }

    private static function authBackendPlayerRequest(): bool
    {
        return strtolower(self::usableAuthValue($_GET['proto'] ?? '')) === 'player';
    }

    private static function authBackendPtzRequest(): bool
    {
        return strtolower(self::usableAuthValue($_GET['proto'] ?? '')) === 'ptz';
    }

    private static function hiddenArchivePlayerOverlays(): array
    {
        $configured = Config::get('hidden_archive_player_overlays', []);
        if (!is_array($configured)) {
            return [];
        }

        return array_values(array_filter($configured, static fn(mixed $overlay): bool => is_array($overlay)));
    }

    private static function authBackendAuditEvent(array $camera): ?array
    {
        $target = self::authRequestTarget();
        $path = (string)(parse_url($target, PHP_URL_PATH) ?: '');
        $file = basename($path);
        if (!preg_match('/^archive-(\d+)-(\d+)\.mp4$/', $file, $match)) {
            return null;
        }

        $stream = (string)($camera['dvr_stream_name'] ?? $camera['name'] ?? '');
        return [
            'action' => 'archive.download',
            'details' => implode(' ', [
                'camera_id=' . (int)$camera['id'],
                'stream=' . Audit::cleanValue($stream),
                'from=' . $match[1],
                'duration=' . $match[2],
                'method=' . self::authRequestMethod(),
                'path=' . Audit::cleanValue($path, 240),
                'ip=' . Audit::clientIp(),
            ]),
        ];
    }

    private static function playbackTokenFromAuthRequest(): string
    {
        foreach (['token', 'auth_token', 'playback_token'] as $key) {
            $token = self::usableAuthValue($_GET[$key] ?? '');
            if ($token !== '') {
                return $token;
            }
        }

        $qs = self::usableAuthValue($_GET['qs'] ?? '');
        if ($qs !== '') {
            parse_str($qs, $params);
            foreach (['token', 'auth_token', 'playback_token'] as $key) {
                $token = self::usableAuthValue($params[$key] ?? '');
                if ($token !== '') {
                    return $token;
                }
            }
        }

        foreach (self::authRequestTargets() as $target) {
            $query = parse_url($target, PHP_URL_QUERY);
            if (!$query) {
                continue;
            }
            parse_str($query, $params);
            foreach (['token', 'auth_token', 'playback_token'] as $tokenKey) {
                $token = self::usableAuthValue($params[$tokenKey] ?? '');
                if ($token !== '') {
                    return $token;
                }
            }
        }

        return '';
    }

    private static function usableAuthValue(mixed $value): string
    {
        $value = trim((string)$value);
        return $value === '' || $value === 'NonAvailable' ? '' : $value;
    }

    private static function cameraNameFromAuthRequest(): string
    {
        foreach (['camera', 'stream', 'name'] as $key) {
            if (!empty($_GET[$key])) {
                return basename((string)$_GET[$key]);
            }
        }

        foreach (self::authRequestTargets() as $target) {
            $path = trim((string)parse_url($target, PHP_URL_PATH), '/');
            if ($path !== '') {
                return basename(explode('/', $path)[0] ?? '');
            }
        }

        return '';
    }

    private static function authRequestTarget(): string
    {
        return self::authRequestTargets()[0] ?? '';
    }

    private static function authRequestTargets(): array
    {
        $values = [];
        foreach (['uri', 'path', 'request_uri', 'original_uri'] as $key) {
            if (!empty($_GET[$key])) {
                $values[] = (string)$_GET[$key];
            }
        }
        foreach (['HTTP_X_ORIGINAL_URI', 'HTTP_X_ORIGINAL_URL', 'HTTP_X_FORWARDED_URI', 'HTTP_X_REQUEST_URI'] as $key) {
            if (!empty($_SERVER[$key])) {
                $values[] = (string)$_SERVER[$key];
            }
        }
        return array_values(array_unique(array_filter(array_map('trim', $values), static fn(string $value): bool => $value !== '')));
    }

    private static function authRequestMethod(): string
    {
        $method = (string)(
            $_GET['method']
            ?? $_GET['request_method']
            ?? $_SERVER['HTTP_X_ORIGINAL_METHOD']
            ?? $_SERVER['HTTP_X_FORWARDED_METHOD']
            ?? 'GET'
        );
        $method = strtoupper(preg_replace('/[^A-Z]/i', '', $method) ?: 'GET');
        return substr($method, 0, 12);
    }
}
