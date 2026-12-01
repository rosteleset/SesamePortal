<?php

declare(strict_types=1);

namespace SesamePortal;

use DateTimeImmutable;
use DateTimeZone;

final class TokenService
{
    public static function rotateAll(): int
    {
        $pdo = DB::pdo();
        $today = self::today();
        $users = $pdo->query('SELECT id, daily_token FROM users')->fetchAll();
        $stmt = $pdo->prepare(
            'UPDATE users SET previous_daily_token = ?, daily_token = ?, daily_token_date = ? WHERE id = ?'
        );

        foreach ($users as $user) {
            $stmt->execute([
                $user['daily_token'] ?: null,
                Util::randomToken(),
                $today,
                $user['id'],
            ]);
        }

        return count($users);
    }

    public static function ensureUserTokens(int $userId): void
    {
        $pdo = DB::pdo();
        $stmt = $pdo->prepare('SELECT id, daily_token, daily_token_date FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        $stmt->closeCursor();
        if (!$user) {
            return;
        }

        if ($user['daily_token'] && $user['daily_token_date'] === self::today()) {
            return;
        }

        $pdo->prepare(
            'UPDATE users SET previous_daily_token = daily_token, daily_token = ?, daily_token_date = ? WHERE id = ?'
        )->execute([Util::randomToken(), self::today(), $userId]);
    }

    public static function issueStaticToken(int $userId, ?array $actor = null): string
    {
        $user = self::staticTokenUser($userId);
        $hadToken = self::hasStaticToken($user);
        $token = 'sp_' . Util::randomToken();
        DB::pdo()->prepare('UPDATE users SET static_token_hmac = ?, static_token_hash = NULL WHERE id = ?')
            ->execute([self::staticTokenDigest($token), $userId]);
        self::logStaticTokenEvent(
            $actor,
            $hadToken ? 'user.static_token.replace' : 'user.static_token.issue',
            $userId,
            $user,
            ['previous=' . ($hadToken ? 'yes' : 'no')]
        );
        return $token;
    }

    public static function revokeStaticToken(int $userId, ?array $actor = null): void
    {
        $user = self::staticTokenUser($userId);
        $hadToken = self::hasStaticToken($user);
        DB::pdo()->prepare('UPDATE users SET static_token_hmac = NULL, static_token_hash = NULL WHERE id = ?')->execute([$userId]);
        self::logStaticTokenEvent(
            $actor,
            'user.static_token.revoke',
            $userId,
            $user,
            ['previous=' . ($hadToken ? 'yes' : 'no')]
        );
    }

    private static function staticTokenUser(int $userId): ?array
    {
        $stmt = DB::pdo()->prepare('SELECT id, login, static_token_hash, static_token_hmac FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    private static function logStaticTokenEvent(?array $actor, string $action, int $userId, ?array $target, array $parts = []): void
    {
        $details = array_merge([
            'user_id=' . $userId,
            'login=' . Audit::cleanValue((string)($target['login'] ?? '')),
            'ip=' . Audit::clientIp(),
        ], $parts);
        $actorId = $actor['id'] ?? null;
        if ($actorId !== null) {
            Audit::logForUser($actorId, $action, implode(' ', $details));
            return;
        }
        Audit::log($action, implode(' ', $details));
    }

    public static function userByToken(string $token): ?array
    {
        return self::userByDailyToken($token) ?? self::userByStaticToken($token);
    }

    public static function userByDailyToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        $overlap = self::isOverlapWindow();
        $condition = $overlap ? 'daily_token = ? OR previous_daily_token = ?' : 'daily_token = ?';
        $stmt = DB::pdo()->prepare("SELECT * FROM users WHERE blocked = 0 AND ($condition)");
        $stmt->execute($overlap ? [$token, $token] : [$token]);
        while ($user = $stmt->fetch()) {
            // A database collation may compare tokens case-insensitively.
            if (hash_equals((string)$user['daily_token'], $token)
                || ($overlap && hash_equals((string)$user['previous_daily_token'], $token))) {
                return $user;
            }
        }

        return null;
    }

    public static function userByStaticToken(string $token): ?array
    {
        if ($token === '' || str_contains($token, "\0")) {
            return null;
        }

        $pdo = DB::pdo();
        $digest = self::staticTokenDigest($token);
        $lookup = $pdo->prepare('SELECT * FROM users WHERE static_token_hmac = ? AND blocked = 0');
        $lookup->execute([$digest]);
        $user = $lookup->fetch();
        $lookup->closeCursor();
        if ($user) {
            return $user;
        }

        // Release the read cursor before the potentially expensive legacy checks.
        $legacyUsers = $pdo->query('SELECT id, static_token_hash FROM users
            WHERE blocked = 0 AND static_token_hmac IS NULL AND static_token_hash IS NOT NULL ORDER BY id')->fetchAll();
        foreach ($legacyUsers as $candidate) {
            if (!password_verify($token, $candidate['static_token_hash'])) {
                continue;
            }
            // A concurrent replacement, revocation or block takes precedence.
            $pdo->prepare('UPDATE users SET static_token_hmac = ?, static_token_hash = NULL
                WHERE id = ? AND static_token_hash = ? AND static_token_hmac IS NULL AND blocked = 0')
                ->execute([$digest, $candidate['id'], $candidate['static_token_hash']]);
            break;
        }

        // Another request may have finished the migration after our first lookup.
        $lookup->execute([$digest]);
        return $lookup->fetch() ?: null;
    }

    public static function hasStaticToken(?array $user): bool
    {
        return !empty($user['static_token_hmac']) || !empty($user['static_token_hash']);
    }

    private static function staticTokenDigest(string $token): string
    {
        $key = hash_hkdf('sha256', (string)Config::get('app_secret'), 32, 'SesamePortal/static-token/v1');
        return hash_hmac('sha256', $token, $key);
    }

    public static function today(): string
    {
        $tz = new DateTimeZone((string)Config::get('timezone', 'UTC'));
        return (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    }

    public static function isOverlapWindow(): bool
    {
        $tz = new DateTimeZone((string)Config::get('timezone', 'UTC'));
        $hour = (int)(new DateTimeImmutable('now', $tz))->format('G');
        return $hour >= 0 && $hour < 6;
    }
}
