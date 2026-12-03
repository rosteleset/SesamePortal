<?php

declare(strict_types=1);

namespace SesamePortal;

final class PortalSessions
{
    public const PREFIX = 'ps1_';
    private const IDLE_SECONDS = 1800;

    public static function allowsPortal(array $user): bool
    {
        // nginx/FastCGI supplies REMOTE_ADDR. Do not trust browser-supplied headers.
        return PlaybackIpRanges::allows($user['playback_ip_ranges'] ?? '', $_SERVER['REMOTE_ADDR'] ?? null);
    }

    public static function limit(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) return null;
        $n = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        return $n === false ? null : $n;
    }

    // Both admission and remember-cookie restoration take the same per-user lock.
    // A denied login rolls back without invalidating the caller's existing session.
    public static function admit(array $user, ?string $remember, bool $interactive, ?string $replace, array $selected = []): array
    {
        $pdo = DB::pdo();
        $id = (int)$user['id'];
        $pdo->beginTransaction();
        try {
            $sqlite = DB::driver() === 'sqlite';
            if ($sqlite) {
                $pdo->prepare('UPDATE users SET max_sessions=max_sessions WHERE id=?')->execute([$id]);
            }
            $read = $pdo->prepare('SELECT * FROM users WHERE id=? AND blocked=0' . ($sqlite ? '' : ' FOR UPDATE'));
            $read->execute([$id]);
            $current = $read->fetch();
            if (!$current || !hash_equals(Auth::fingerprint($current), Auth::fingerprint($user)) || !self::allowsPortal($current)) {
                $pdo->rollBack();
                return [null, 'denied'];
            }
            $now = time();
            $rememberHash = $remember === null ? null : hash('sha256', $remember);
            if ($rememberHash !== null && !$interactive) {
                $lookup = $pdo->prepare('SELECT r.credential_hash, s.nonce, s.last_seen FROM remembered_logins r
                    LEFT JOIN portal_sessions s ON s.remember_hash=r.token_hash WHERE r.user_id=? AND r.token_hash=?');
                $lookup->execute([$id, $rememberHash]);
                $device = $lookup->fetch();
                if (!$device || !hash_equals($device['credential_hash'], Auth::fingerprint($current))) {
                    $pdo->rollBack();
                    return [null, 'denied'];
                }
                if ($device['nonce'] !== null && (int)$device['last_seen'] > $now - self::IDLE_SECONDS) {
                    $token = self::token($remember, $device['nonce']);
                    self::touch($token, (int)$device['last_seen']);
                    $pdo->commit();
                    return [$token, null];
                }
            }
            $fingerprint = Auth::fingerprint($current);
            $pdo->prepare('DELETE FROM portal_sessions WHERE user_id=? AND (last_seen<=? OR credential_hash<>?)')
                ->execute([$id, $now - self::IDLE_SECONDS, $fingerprint]);
            if ($replace !== null) {
                $pdo->prepare('DELETE FROM portal_sessions WHERE user_id=? AND token_hash=?')->execute([$id, hash('sha256', $replace)]);
            }
            if ((int)$current['max_sessions'] > 0) {
                $q = $pdo->prepare('SELECT nonce,last_seen,login_ip,browser FROM portal_sessions WHERE user_id=?
                    ORDER BY last_seen DESC,nonce' . ($sqlite ? '' : ' FOR UPDATE'));
                $q->execute([$id]);
                $rows = $q->fetchAll();
                $needed = count($rows) + 1 - (int)$current['max_sessions'];
                if ($needed > 0) {
                    if (!$interactive || count($selected) !== $needed
                        || count(array_intersect(array_column($rows, 'nonce'), $selected)) !== $needed) {
                        $pdo->rollBack();
                        return $interactive ? [null, 'limit', ['rows' => $rows, 'needed' => $needed]] : [null, 'limit'];
                    }
                    foreach ($selected as $nonce) self::revokeInTransaction($pdo, $id, $nonce);
                    Audit::logForUser($id, 'auth.sessions_replaced', 'count=' . $needed);
                }
            }
            if ($interactive && $rememberHash !== null) {
                $pdo->prepare('INSERT INTO remembered_logins(token_hash,user_id,credential_hash,created_at) VALUES(?,?,?,?)')
                    ->execute([$rememberHash, $id, Auth::fingerprint($current), $now]);
            }
            $nonce = bin2hex(random_bytes(16));
            $token = self::token($remember ?? random_bytes(32), $nonce);
            $browser = substr(preg_replace('/[^ -~]/', '', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 200);
            $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: '';
            $pdo->prepare('INSERT INTO portal_sessions(token_hash,user_id,nonce,credential_hash,remember_hash,last_seen,login_ip,browser) VALUES(?,?,?,?,?,?,?,?)')
                ->execute([hash('sha256', $token), $id, $nonce, $fingerprint, $rememberHash, $now, $ip, $browser]);
            $pdo->commit();
            return [$token, null];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private static function token(string $secret, string $nonce): string
    {
        return self::PREFIX . hash_hmac('sha256', 'playback:' . $nonce, $secret);
    }

    public static function lookup(string $token): ?array
    {
        if (!preg_match('/\Aps1_[0-9a-f]{64}\z/D', $token)) return null;
        $q = DB::pdo()->prepare('SELECT u.*, s.last_seen AS session_last_seen, s.credential_hash FROM portal_sessions s
            JOIN users u ON u.id=s.user_id WHERE s.token_hash=? AND s.last_seen>? AND u.blocked=0'
            . (Auth::rememberEnabled() ? '' : ' AND s.remember_hash IS NULL'));
        $q->execute([hash('sha256', $token), time() - self::IDLE_SECONDS]);
        $user = $q->fetch();
        return $user && hash_equals($user['credential_hash'], Auth::fingerprint($user)) ? $user : null;
    }

    public static function touch(string $token, int $lastSeen): void
    {
        $now = time();
        if ($lastSeen > $now - 30) return;
        DB::pdo()->prepare('UPDATE portal_sessions SET last_seen=? WHERE token_hash=? AND last_seen=?')
            ->execute([$now, hash('sha256', $token), $lastSeen]);
    }

    public static function close(?string $token): void
    {
        if ($token !== null) DB::pdo()->prepare('DELETE FROM portal_sessions WHERE token_hash=?')->execute([hash('sha256', $token)]);
    }

    public static function activeFor(int $userId): array
    {
        $q = DB::pdo()->prepare('SELECT nonce,last_seen,login_ip,browser FROM portal_sessions WHERE user_id=? AND last_seen>? ORDER BY last_seen DESC');
        $q->execute([$userId, time() - self::IDLE_SECONDS]);
        return $q->fetchAll();
    }

    public static function revoke(int $userId, string $nonce): void
    {
        $pdo = DB::pdo();
        $pdo->beginTransaction();
        try {
            self::revokeInTransaction($pdo, $userId, $nonce);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function revokeInTransaction(\PDO $pdo, int $userId, string $nonce): void
    {
        $pdo->prepare('DELETE FROM remembered_logins WHERE user_id=? AND token_hash IN
            (SELECT remember_hash FROM portal_sessions WHERE user_id=? AND nonce=?)')->execute([$userId, $userId, $nonce]);
        $pdo->prepare('DELETE FROM portal_sessions WHERE user_id=? AND nonce=?')->execute([$userId, $nonce]);
    }
}
