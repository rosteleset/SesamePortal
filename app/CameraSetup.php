<?php

declare(strict_types=1);

namespace SesamePortal;

final class CameraSetupError extends \RuntimeException {}

/** Fixed DVR operations. Never forward a client-supplied path, DVR response or credential. */
final class CameraSetup
{
    private const PATHS = [
        'sesame' => '/api/agent-ingress/sesame/cameras',
        'ipeye' => '/api/agent-ingress/ipeye/cameras',
        'flussonic' => '/api/agent-ingress/flussonic/agents',
        'umeye' => '/api/agent-ingress/umeye/agents',
        'dahua' => '/api/agent-ingress/dahua/agents',
        'larga' => '/api/larga/agents',
    ];
    private const IRIS = '/api/agent-ingress/iris/activation-pins';
    private const IPEYE = '/api/agent-ingress/ipeye/streams';

    public function __construct(
        private readonly \Closure $request,
        private readonly int $server,
        private readonly int $actor,
        private readonly string $base
    ) {}

    private function call(string $path, string $method = 'GET', ?array $payload = null): array
    {
        $response = ($this->request)($method, $path, $payload);
        $data = json_decode($response['body'], true);
        $code = $response['status'];
        if ($code === 409) throw new CameraSetupError('conflict', 409);
        if ($code === 403) throw new CameraSetupError('feature_disabled', 403);
        if ($code === 422 || $code === 400) throw new CameraSetupError('dvr_rejected', 422);
        if ($code < 200 || $code >= 300 || !is_array($data) || !$data || isset($data['error'])) {
            throw new CameraSetupError($method === 'GET' ? 'dvr_unavailable' : 'check_status', 502);
        }
        return $data;
    }

    private function audit(string $action, string $provider): void
    {
        Audit::logForUser($this->actor, 'device.' . $action, "server_id=$this->server provider=$provider");
    }

    private static function fields(array $body, array $required, array $optional = []): void
    {
        if (array_diff($required, array_keys($body)) || array_diff(array_keys($body), $required, $optional)) {
            throw new CameraSetupError('invalid_input', 400);
        }
    }

    private static function matches(mixed $value, string $pattern): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }

    private static function rows(array $data, string $key): array
    {
        $rows = $data[$key] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) throw new CameraSetupError('dvr_unavailable', 502);
        foreach ($rows as $item) {
            if (!is_array($item) || array_is_list($item)) throw new CameraSetupError('dvr_unavailable', 502);
        }
        return $rows;
    }

    private static function mac(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value = strtoupper(str_replace([':', '-'], '', $value));
        if ($value === '000000000000' || !preg_match('/^[0-9A-F][02468ACE][0-9A-F]{10}$/D', $value)) return null;
        return implode(':', str_split($value, 2));
    }

    private function iris(string $action, array $body): array
    {
        $field = $action === 'iris' ? 'requestId' : 'pinId';
        self::fields($body, [$field]);
        $id = $body[$field];
        if (!self::matches($id, '/^[a-f0-9]{32}$/D')) throw new CameraSetupError('invalid_input', 400);
        if ($action === 'pin-status') {
            $pins = self::rows($this->call(self::IRIS), 'pins');
            $item = null;
            foreach ($pins as $pin) {
                if (($pin['id'] ?? null) === $id) $item = $pin;
            }
        } else {
            $this->audit($action, 'iris');
            $item = $action === 'iris' ? $this->call(self::IRIS, 'POST', $body)
                : $this->call(self::IRIS . '/' . $id, 'DELETE');
        }
        $state = $item['status'] ?? '';
        if (!self::matches($item['id'] ?? null, '/^[a-f0-9]{32}$/D')
            || ($action !== 'iris' && $item['id'] !== $id)
            || ($action === 'pin-revoke' && $state !== 'revoked')
            || !in_array($state, ['pending', 'connecting', 'used', 'revoked'], true)) {
            throw new CameraSetupError('pin_unavailable', 502);
        }
        $result = ['pinId' => $item['id'], 'state' => $state];
        if ($state === 'used') $result['mac'] = self::mac($item['cameraId'] ?? null);
        if ($action === 'iris' && $state === 'pending') {
            if (!self::matches($item['dvrId'] ?? null, '/^[1-9][0-9]{0,18}$/D')
                || !self::matches($item['pin'] ?? null, '/^[0-9]{8}$/D')) {
                throw new CameraSetupError('pin_unavailable', 502);
            }
            $result += ['dvrId' => $item['dvrId'], 'pin' => $item['pin']];
        }
        return $result;
    }

    private static function validate(string $action, string $provider, array $body): void
    {
        $required = ['provider'];
        $optional = [];
        if ($provider === 'dahua') {
            $required[] = 'deviceId';
            if (!self::matches($body['deviceId'] ?? null, '/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,30}$/D')) {
                throw new CameraSetupError('invalid_camera', 400);
            }
            if ($action === 'bind') {
                foreach (['username', 'password'] as $field) {
                    $required[] = $field;
                    if (!self::matches($body[$field] ?? null, '/^[^\x00-\x1f\x7f]{1,63}$/D')) {
                        throw new CameraSetupError('invalid_input', 400);
                    }
                }
                $optional[] = 'peerIp';
                if (array_key_exists('peerIp', $body) && (!is_string($body['peerIp'])
                    || !filter_var($body['peerIp'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))) {
                    throw new CameraSetupError('invalid_input', 400);
                }
            }
        } elseif ($provider === 'flussonic' && $action === 'bind' && isset($body['cameraId'])) {
            $required[] = 'cameraId';
            if (!self::matches($body['cameraId'], '/^[a-f0-9]{16}$/Di')) throw new CameraSetupError('invalid_camera', 400);
        } else {
            $required[] = 'mac';
            if (!isset($body['mac']) || self::mac($body['mac']) !== $body['mac']) {
                throw new CameraSetupError('invalid_camera', 400);
            }
        }
        if ($provider === 'umeye') {
            $required[] = 'vendorId';
            if (!is_int($body['vendorId'] ?? null) || $body['vendorId'] < 0 || $body['vendorId'] > 4294967295) {
                throw new CameraSetupError('invalid_camera', 400);
            }
        }
        if ($action === 'create') {
            if (in_array($provider, ['dahua', 'ipeye'], true)) {
                $required[] = 'channel';
                if (!is_int($body['channel'] ?? null) || $body['channel'] < 1 || $body['channel'] > 256) {
                    throw new CameraSetupError('invalid_channel', 400);
                }
            }
            if (!in_array($provider, ['sesame', 'dahua'], true)) {
                $required[] = 'source';
                // The device agent connects to its own RTSP service. No route suffixes or LAN proxy.
                if (!self::matches($body['source'] ?? null, '#^rtsp://(?:[^/@\s\x00-\x1f\x7f]+@)?127\.0\.0\.1:554/[^\s\x00-\x1f\x7f]*$#D')
                    || strlen($body['source']) > 4096) {
                    throw new CameraSetupError('invalid_stream', 400);
                }
            }
        }
        self::fields($body, $required, $optional);
    }

    private static function findDevice(array $list, string $provider, array $body): ?array
    {
        $rows = self::rows($list, in_array($provider, ['sesame', 'ipeye'], true) ? 'cameras' : 'agents');
        $device = null;
        foreach ($rows as $row) {
            if ($provider === 'dahua') {
                if (($row['id'] ?? null) !== $body['deviceId']) continue;
            } else {
                $key = $provider === 'larga' ? 'clientId' : 'mac';
                $mac = self::mac($row[$key] ?? null);
                if ($mac === null && $provider === 'sesame') {
                    // An incomplete list must never authorize a device assignment.
                    throw new CameraSetupError('dvr_unavailable', 502);
                }
                if ($mac !== $body['mac']) continue;
                if ($provider === 'umeye' && ($row['vendorId'] ?? null) !== $body['vendorId']) continue;
            }
            if ($device !== null) throw new CameraSetupError('ambiguous_camera', 409);
            $device = $row;
        }
        return $device;
    }

    private static function state(string $provider, array $gateway, ?array $row): string
    {
        if (($gateway['enabled'] ?? false) !== true || ($gateway['running'] ?? false) !== true
            || ($gateway['available'] ?? true) !== true) return 'gateway_off';
        if (!$row || ($provider === 'larga' && ($row['allowed'] ?? false) !== true)) return 'absent';
        if (($row['assignment'] ?? '') === 'assigned_elsewhere') return 'conflict';
        if (($row['enabled'] ?? true) !== true) {
            // Peeklio exposes disabled credentials while License is still provisioning a claim.
            if ($provider === 'flussonic' && ($row['pending'] ?? false) === true
                && ($row['state'] ?? '') !== 'disabled') return 'pending';
            return 'disabled';
        }
        if (($row['status'] ?? '') === 'auth_error') return 'auth_error';
        if (in_array($provider, ['sesame', 'ipeye'], true) && ($row['assignment'] ?? '') !== 'this_dvr') return 'pending';
        if ($provider === 'flussonic' && (($row['managedByLicense'] ?? false) !== true
            || ($row['releasePending'] ?? true) !== false)) return 'pending';
        $online = match ($provider) {
            'sesame' => ($row['runtime']['online'] ?? false) === true && ($row['runtime']['certificateVerified'] ?? false) === true,
            'ipeye' => ($row['onlineStreamCount'] ?? 0) > 0,
            'flussonic' => ($row['streampointOnline'] ?? false) === true,
            'umeye' => ($row['status'] ?? '') === 'online',
            default => ($row['online'] ?? false) === true,
        };
        return $online ? 'online' : 'assigned';
    }

    /** A configured IPEYE video tunnel is not necessarily a recorded DVR stream. */
    private function ipeyeChannels(array $row, array $gateway): array
    {
        $device = $row['deviceId'] ?? null;
        if (!self::matches($device, '/^[a-zA-Z0-9][a-zA-Z0-9._-]{7,49}$/D')) {
            throw new CameraSetupError('dvr_unavailable', 502);
        }
        $linked = [];
        foreach (self::rows($this->call('/api/streams'), 'streams') as $stream) {
            $sources = [$stream['source'] ?? '', $stream['fallbackSource'] ?? ''];
            foreach ($stream['fallbackSources'] ?? [] as $fallback) $sources[] = $fallback['source'] ?? '';
            foreach ($sources as $source) {
                if (is_string($source) && preg_match('~\s+via=agent://ipeye/([^/\s?#]+)$~iD', $source, $match)
                    && str_starts_with($match[1], $device . '~')) {
                    $linked[$match[1]] = true;
                }
            }
        }
        $channels = [];
        foreach (self::rows($gateway, 'streams') as $stream) {
            $number = $stream['channel'] ?? 0;
            $id = $stream['id'] ?? '';
            if (!is_int($number) || $number < 1 || $number > 256 || $id !== $device . '~' . $number
                || isset($linked[$id]) || ($stream['configured'] ?? false) !== true
                || ($stream['enabled'] ?? false) !== true || ($stream['online'] ?? false) !== true) continue;
            $uri = $stream['uri'] ?? '';
            // Avoid returning credentials or query values from the agent.
            $channels[$number] = self::matches($uri, '#^/?[A-Za-z0-9_/.-]{1,256}$#D') ? '/' . ltrim($uri, '/') : '/';
        }
        return [count($linked), $channels];
    }

    private function dahuaChannels(array $row, string $path): array
    {
        $total = $row['channelCount'] ?? 0;
        $channels = is_int($total) && $total >= 1 && $total <= 256 ? array_fill(1, $total, '') : [];
        $streams = self::rows($this->call($path), 'streams');
        foreach ($streams as $stream) {
            if (!is_array($stream['channels'] ?? null)) throw new CameraSetupError('dvr_unavailable', 502);
            foreach ($stream['channels'] as $used) {
                if (!is_int($used)) throw new CameraSetupError('dvr_unavailable', 502);
                unset($channels[$used]);
            }
        }
        return [count($streams), $channels];
    }

    private function bind(string $provider, array $body): array
    {
        $path = self::PATHS[$provider];
        $mac = $body['mac'] ?? null;
        $payload = match ($provider) {
            'sesame' => ['mac' => $mac, 'routingMode' => 'auto', 'requireCertificate' => true],
            'larga' => ['clientId' => $mac],
            'umeye' => ['central' => true, 'mac' => $mac, 'vendorId' => $body['vendorId'],
                'name' => 'KENO ' . $mac, 'targets' => ['127.0.0.1:554']],
            'dahua' => ['id' => $body['deviceId']] + array_intersect_key($body, array_flip(['username', 'password', 'peerIp'])),
            default => $mac === null ? ['cameraId' => $body['cameraId']] : ['mac' => $mac],
        };
        if (in_array($provider, ['ipeye', 'flussonic'], true)) $path .= '/claim';
        $this->audit('bind', $provider);
        $reply = $this->call($path, 'POST', $payload);
        $confirmed = match ($provider) {
            'sesame', 'ipeye' => self::mac($reply['camera']['mac'] ?? null) === $mac,
            'larga' => self::mac($reply['agent']['clientId'] ?? null) === $mac,
            'dahua', 'umeye' => isset($reply['agents']) && self::findDevice($reply, $provider, $body) !== null,
            'flussonic' => ($reply['pending'] ?? false) === true,
        };
        if (!$confirmed) throw new CameraSetupError('check_status', 502);
        if ($provider === 'flussonic') {
            $assigned = self::mac($reply['mac'] ?? null);
            if (!$assigned || ($mac && $mac !== $assigned)) throw new CameraSetupError('check_status', 502);
            return ['state' => 'pending', 'mac' => $assigned];
        }
        return ['state' => 'pending'];
    }

    public function run(string $action, array $body): array
    {
        if (in_array($action, ['iris', 'pin-status', 'pin-revoke'], true)) return $this->iris($action, $body);
        if (!in_array($action, ['status', 'bind'], true)) throw new CameraSetupError('not_found', 404);
        return $this->process($action, $body);
    }

    /** Called only by POST /cameras after Portal has validated the name, server and groups. */
    public function createCameraStream(array $device, string $name, string $display, bool $archive, string $retention): void
    {
        if (!Util::isDvrStreamName($name) || !self::matches($display, '/^[^\x00-\x1f\x7f]{1,256}$/D')) {
            throw new CameraSetupError('invalid_stream', 400);
        }
        $this->process('create', $device, [
            'name' => $name, 'displayName' => $display, 'archiveEnabled' => $archive, 'retentionDays' => $retention,
        ]);
    }

    private function process(string $action, array $body, array $camera = []): array
    {
        $provider = $body['provider'] ?? '';
        if (!is_string($provider) || !isset(self::PATHS[$provider])) throw new CameraSetupError('invalid_camera', 400);
        self::validate($action, $provider, $body);
        $path = self::PATHS[$provider];
        $list = $this->call($path);
        $gateway = match ($provider) {
            'sesame' => $list['gateway'] ?? [],
            'ipeye' => $this->call(self::IPEYE),
            default => $list,
        };
        // Peeklio's central registry resolves a 16-digit camera ID to a MAC only during a claim.
        $row = isset($body['cameraId']) ? null : self::findDevice($list, $provider, $body);
        $state = self::state($provider, $gateway, $row);
        if ($action === 'bind') {
            if ($state === 'gateway_off') throw new CameraSetupError($state, 409);
            if ($state !== 'absent') throw new CameraSetupError('already_known', 409);
            return $this->bind($provider, $body);
        }

        $streams = (int)($row['streamCount'] ?? 0);
        $channels = [];
        $id = $row['id'] ?? $row['clientId'] ?? '';
        if ($provider === 'ipeye') {
            $streams = 0;
            if ($row && $state !== 'gateway_off') {
                [$streams, $channels] = $this->ipeyeChannels($row, $gateway);
            }
        } elseif ($provider === 'dahua' && $state === 'online') {
            [$streams, $channels] = $this->dahuaChannels($row, "$path/$id/streams");
        }
        if ($action === 'status') {
            ksort($channels);
            $result = ['state' => $state, 'streams' => $streams, 'channels' => []];
            if ($provider === 'dahua' && is_int($gateway['port'] ?? null)
                && $gateway['port'] >= 1024 && $gateway['port'] <= 65535) {
                $result['registerPort'] = $gateway['port'];
            }
            foreach ($channels as $number => $uri) $result['channels'][] = ['number' => $number, 'path' => $uri];
            return $result;
        }

        if ($state !== 'online') throw new CameraSetupError('not_ready', 409);
        $payload = ['name' => $camera['name'], 'displayName' => $camera['displayName']];
        if (isset($body['source'])) $payload['source'] = $body['source'];
        if ($provider === 'dahua') $payload['channel'] = $body['channel'];
        if ($provider === 'ipeye') {
            $id = $row['deviceId'] . '~' . $body['channel'];
            $path = self::IPEYE . '/' . rawurlencode($id);
        } else {
            if (!self::matches($id, '/^[a-zA-Z0-9][a-zA-Z0-9._:~-]*$/D')) throw new CameraSetupError('not_ready', 409);
            $path .= '/' . rawurlencode($id) . '/streams';
        }

        // A failed archive update or SQL commit may leave a stream on the DVR.
        // Resume only our own pending operation, never take over a namesake.
        $endpoint = '/api/streams/' . rawurlencode($camera['name']);
        $previous = ($this->request)('GET', $endpoint, null);
        $receipt = self::receipt($this->server, $camera['name']);
        $operation = hash('sha256', $this->base . "\n" . $path . "\n" . $camera['displayName'] . "\n" . ($body['channel'] ?? ''));
        if ($previous['status'] === 404) {
            if (isset($body['channel'])) {
                if (!isset($channels[$body['channel']])) throw new CameraSetupError('invalid_channel', 409);
            } elseif ($streams !== 0 || !isset($row['streamCount'])) {
                throw new CameraSetupError('already_known', 409);
            }
            $this->audit('create', $provider);
            $reply = $this->call($path, 'POST', $payload);
            if (($reply['stream']['name'] ?? null) !== $camera['name']) throw new CameraSetupError('check_status', 502);
            if (file_put_contents($receipt, $operation, LOCK_EX) === false) throw new CameraSetupError('check_status', 502);
        } elseif ($previous['status'] === 200) {
            if (!is_file($receipt) || file_get_contents($receipt) !== $operation) {
                throw new CameraSetupError('stream_exists', 409);
            }
            $this->audit('resume', $provider);
        } else {
            throw new CameraSetupError('dvr_unavailable', 502);
        }
        $current = $this->call($endpoint);
        $route = $provider === 'larga' ? 'omny/' . str_replace(':', '', $id) : "$provider/$id";
        $source = $current['source'] ?? '';
        if (($current['name'] ?? null) !== $camera['name'] || !is_string($source)
            || !str_ends_with($source, ' via=agent://' . $route)
            || (isset($body['source']) && $source !== $body['source'] . ' via=agent://' . $route)
            || ($provider === 'dahua' && !str_contains($source, '?channel=' . $body['channel'] . '&'))) {
            throw new CameraSetupError('stream_mismatch', 409);
        }
        // The agent endpoints always enable recording and do not accept retention options.
        $settings = ['archiveEnabled' => $camera['archiveEnabled'], 'retentionDays' => $camera['retentionDays'],
            'authMode' => 'authBackend'];
        try {
            $updated = $this->call($endpoint, 'PUT', $settings);
        } catch (CameraSetupError $error) {
            throw new CameraSetupError('archive_failed', $error->getCode());
        }
        if (($updated['name'] ?? null) !== $camera['name'] || ($updated['source'] ?? null) !== $source
            || ($updated['archiveEnabled'] ?? null) !== $settings['archiveEnabled']
            || ($updated['retentionDays'] ?? null) !== $settings['retentionDays']
            || ($updated['authMode'] ?? null) !== $settings['authMode']) {
            throw new CameraSetupError('check_status', 502);
        }
        return [];
    }

    public static function receipt(int $server, string $name): string
    {
        return Config::stateDir() . "/device-pending-$server-" . hash('sha256', $name);
    }
}
