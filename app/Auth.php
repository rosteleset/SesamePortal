<?php

declare(strict_types=1);

namespace SesamePortal;

final class Auth
{
    private const REMEMBER_COOKIE = 'sesame_portal_remember';
    // Browser cookie retention is bounded; renew it during use. The server-side
    // device credential has no time limit and remains valid until revoked.
    private const COOKIE_LIFETIME = 400 * 86400;
    public static ?string $denial = null;

    public static function passwordLongEnough(string $password): bool
    {
        // Count UTF-8 code points, including line breaks, as in OpenAPI minLength.
        return preg_match('/\A.{6}/us', $password) === 1;
    }

    public static function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_name('sesame_portal');
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            $options = self::cookieOptions(0);
            unset($options['expires']);
            session_set_cookie_params(['lifetime' => 0] + $options);
            session_start();
        }
    }

    public static function user(): ?array
    {
        self::start();
        $id = $_SESSION['user_id'] ?? null;
        if (!$id) {
            if (self::pendingCall() || self::pendingSessionChoice()) return null;
            $id = self::restoreRememberedLogin();
            if (!$id) {
                return null;
            }
        }

        $stmt = DB::pdo()->prepare('SELECT * FROM users WHERE id = ? AND blocked = 0');
        $stmt->execute([$id]);
        $user = $stmt->fetch() ?: null;
        $stmt->closeCursor();
        if (!$user || (!empty($user['call_phone']) && !isset($_SESSION['auth_fingerprint'])) || (isset($_SESSION['auth_fingerprint'])
            && !hash_equals($_SESSION['auth_fingerprint'], self::fingerprint($user)))) {
            PortalSessions::close($_SESSION['playback_token'] ?? null);
            unset($_SESSION['playback_token']);
            self::forgetDevice();
            unset($_SESSION['user_id'], $_SESSION['auth_fingerprint']);
            return null;
        }
        if (!PortalSessions::allowsPortal($user)) {
            self::$denial = 'ip';
            return null;
        }
        if (isset($_SESSION['remember_token_hash'])) {
            $token = DB::pdo()->prepare('SELECT token_hash FROM remembered_logins WHERE token_hash = ? AND user_id = ?');
            $token->execute([$_SESSION['remember_token_hash'], $id]);
            $knownDevice = $token->fetchColumn();
            $token->closeCursor();
            if (!$knownDevice || !self::rememberEnabled()) {
                PortalSessions::close($_SESSION['playback_token'] ?? null);
                unset($_SESSION['playback_token']);
                self::forgetDevice();
                unset($_SESSION['user_id'], $_SESSION['auth_fingerprint']);
                return null;
            }
            self::refreshRememberCookie();
        }
        $_SESSION['auth_fingerprint'] = self::fingerprint($user);
        if (!isset($_SESSION['playback_token'])) {
            // Existing PHP sessions on upgrade and restored remember cookies use normal admission.
            $remember = isset($_SESSION['remember_token_hash']) && self::rememberHash() === $_SESSION['remember_token_hash']
                ? $_COOKIE[self::REMEMBER_COOKIE] : null;
            [$token, self::$denial] = PortalSessions::admit($user, $remember, false, null);
            if ($token === null) {
                unset($_SESSION['user_id'], $_SESSION['auth_fingerprint']);
                return null;
            }
            $_SESSION['playback_token'] = $token;
        } else {
            $live = PortalSessions::lookup($_SESSION['playback_token']);
            if (!$live || (int)$live['id'] !== (int)$id) {
                unset($_SESSION['user_id'], $_SESSION['auth_fingerprint'], $_SESSION['playback_token']);
                return null;
            }
            PortalSessions::touch($_SESSION['playback_token'], (int)$live['session_last_seen']);
        }
        $user['playback_token'] = $_SESSION['playback_token'];
        return $user;
    }

    public static function requireLogin(): array
    {
        $user = self::user();
        if (!$user) {
            if (self::$denial === 'ip') {
                http_response_code(403);
                exit('Forbidden');
            }
            Util::redirect('/login');
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireLogin();
        if ($user['role'] !== 'admin') {
            http_response_code(403);
            echo 'Forbidden';
            exit;
        }
        return $user;
    }

    public static function login(string $login, string $password, bool $remember = false): bool
    {
        self::$denial = null;
        self::start();
        unset($_SESSION['pending_call'], $_SESSION['session_choice']);
        $stmt = DB::pdo()->prepare('SELECT * FROM users WHERE login = ? AND blocked = 0');
        $stmt->execute([$login]);
        $user = $stmt->fetch();
        $stmt->closeCursor();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            Audit::logForUser($user['id'] ?? null, 'auth.login_failed', 'login=' . Audit::cleanValue($login) . ' ip=' . Audit::clientIp());
            return false;
        }

        if (!empty($user['call_phone'])) {
            $config = PortalSettings::callConfiguration();
            if (!$config['enabled'] || $config['token'] === '' || !PortalSessions::allowsPortal($user)) {
                self::$denial = 'denied';
                return false;
            }
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            $_SESSION['pending_call'] = [
                'id' => (int)$user['id'], 'fingerprint' => self::fingerprint($user),
                'nonce' => bin2hex(random_bytes(16)), 'expires' => time() + 180, 'next' => 0,
                'revision' => $config['revision'], 'number' => $config['number'], 'remember' => $remember,
            ];
            self::$denial = 'call_pending';
            return false;
        }
        return self::finishLogin($user, $remember);
    }

    public static function pendingCall(): ?array
    {
        self::start();
        $pending = $_SESSION['pending_call'] ?? null;
        if ($pending === null || $pending['expires'] <= time()) {
            unset($_SESSION['pending_call']);
            return null;
        }
        return $pending;
    }

    public static function confirmCall(string $nonce): bool
    {
        self::$denial = 'call_expired';
        $p = self::pendingCall();
        if (!$p || !hash_equals($p['nonce'], $nonce)) return false;
        $q = DB::pdo()->prepare('SELECT * FROM users WHERE id=? AND blocked=0');
        $q->execute([$p['id']]);
        $user = $q->fetch();
        $q->closeCursor();
        $config = PortalSettings::callConfiguration();
        if (!$user || empty($user['call_phone']) || !hash_equals($p['fingerprint'], self::fingerprint($user))
            || !$config['enabled'] || $config['revision'] !== $p['revision'] || !PortalSessions::allowsPortal($user)) {
            unset($_SESSION['pending_call']);
            return false;
        }
        self::$denial = 'call_pending';
        if ($p['next'] > time()) return false;
        $_SESSION['pending_call']['next'] = time() + 4;
        $confirmed = IsdnCall::confirmed($config, $user['call_phone']);
        if ($confirmed !== true) {
            self::$denial = $confirmed === null ? 'call_unavailable' : 'call_pending';
            return false;
        }
        // The PHP session lock serializes simultaneous confirmations in this browser.
        unset($_SESSION['pending_call']);
        if ($p['expires'] <= time() || PortalSettings::callConfiguration()['revision'] !== $p['revision']) {
            self::$denial = 'call_expired';
            return false;
        }
        return self::finishLogin($user, $p['remember'], $p['revision']);
    }

    public static function pendingSessionChoice(): ?array
    {
        self::start();
        $p = $_SESSION['session_choice'] ?? null;
        if ($p && $p['expires'] > time()) return $p;
        unset($_SESSION['session_choice']);
        return null;
    }

    public static function confirmSessionChoice(string $nonce, array $selected): bool
    {
        self::$denial = 'attempt_expired';
        $p = self::pendingSessionChoice();
        if (!$p || !hash_equals($p['nonce'], $nonce)) return false;
        $q = DB::pdo()->prepare('SELECT * FROM users WHERE id=? AND blocked=0');
        $q->execute([$p['id']]);
        $user = $q->fetch();
        $q->closeCursor();
        if (!$user || !hash_equals($p['fingerprint'], self::fingerprint($user))
            || ($p['revision'] !== null && PortalSettings::callConfiguration()['revision'] !== $p['revision'])) {
            unset($_SESSION['session_choice']);
            return false;
        }
        $offered = array_column($p['rows'], 'nonce');
        foreach ($selected as $value) {
            if (!is_string($value) || !in_array($value, $offered, true)) {
                $selected = [];
                break;
            }
        }
        return self::finishLogin($user, $p['remember'], $p['revision'], $selected);
    }

    private static function finishLogin(array $user, bool $remember, ?string $revision = null, array $selected = []): bool
    {
        $secret = $remember && self::rememberEnabled() ? bin2hex(random_bytes(32)) : null;
        $admission = PortalSessions::admit($user, $secret, true, $_SESSION['playback_token'] ?? null, $selected);
        [$playback, self::$denial] = $admission;
        if ($playback === null) {
            if (self::$denial === 'limit') {
                $expires = $_SESSION['session_choice']['expires'] ?? null;
                if ($expires === null) {
                    session_regenerate_id(true);
                    unset($_SESSION['csrf']);
                }
                $_SESSION['session_choice'] = $admission[2] + [
                    'id' => (int)$user['id'], 'fingerprint' => self::fingerprint($user),
                    'remember' => $remember, 'revision' => $revision,
                    'expires' => $expires ?? time() + 180, 'nonce' => bin2hex(random_bytes(16)),
                ];
                return false;
            }
            unset($_SESSION['session_choice']);
            Audit::logForUser((int)$user['id'], 'auth.login_denied', 'reason=' . self::$denial);
            return false;
        }
        unset($_SESSION['session_choice']);
        PortalSessions::close($_SESSION['playback_token'] ?? null);
        self::forgetDevice();
        session_regenerate_id(true);
        $_SESSION['playback_token'] = $playback;
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['auth_fingerprint'] = self::fingerprint($user);
        unset($_SESSION['csrf']);
        if ($secret !== null) {
            $_SESSION['remember_token_hash'] = hash('sha256', $secret);
            $_COOKIE[self::REMEMBER_COOKIE] = $secret;
            self::refreshRememberCookie();
        }
        TokenService::ensureUserTokens((int)$user['id']);
        DB::pdo()->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')->execute([Util::now(), $user['id']]);
        Audit::logForUser((int)$user['id'], 'auth.login', 'login=' . Audit::cleanValue((string)$user['login']) . ' ip=' . Audit::clientIp());
        return true;
    }

    public static function logout(): void
    {
        self::start();
        PortalSessions::close($_SESSION['playback_token'] ?? null);
        self::forgetDevice();
        $_SESSION = [];
        setcookie(session_name(), '', self::cookieOptions(time() - 3600));
        session_destroy();
    }

    public static function rememberEnabled(): bool
    {
        return (bool)Config::get('remember_login_enabled', true);
    }

    public static function revokeRememberedLogins(int $userId): void
    {
        DB::pdo()->prepare('DELETE FROM portal_sessions WHERE user_id = ?')->execute([$userId]);
        DB::pdo()->prepare('DELETE FROM remembered_logins WHERE user_id = ?')->execute([$userId]);
    }

    private static function cookieOptions(int $expires): array
    {
        // base_url covers TLS termination at a reverse proxy without trusting client headers.
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)parse_url((string)Config::get('base_url'), PHP_URL_SCHEME)) === 'https';
        return ['expires' => $expires, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax'];
    }

    public static function fingerprint(array $user): string
    {
        // Keep existing sessions unchanged for users without a second factor.
        $credential = (string)$user['password_hash'];
        if (!empty($user['call_phone'])) $credential .= "\0call:" . $user['call_phone'];
        return hash_hmac('sha256', $credential, (string)Config::get('app_secret'));
    }

    private static function rememberHash(): ?string
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? null;
        return is_string($cookie) && preg_match('/\A[a-f0-9]{64}\z/D', $cookie) ? hash('sha256', $cookie) : null;
    }

    private static function forgetDevice(): void
    {
        foreach (array_unique(array_filter([self::rememberHash(), $_SESSION['remember_token_hash'] ?? null])) as $hash) {
            DB::pdo()->prepare('DELETE FROM remembered_logins WHERE token_hash = ?')->execute([$hash]);
        }
        if (isset($_COOKIE[self::REMEMBER_COOKIE]) || isset($_SESSION['remember_token_hash'])) {
            setcookie(self::REMEMBER_COOKIE, '', self::cookieOptions(time() - 3600));
        }
        unset($_COOKIE[self::REMEMBER_COOKIE], $_SESSION['remember_token_hash'], $_SESSION['remember_cookie_refreshed_at']);
    }

    private static function refreshRememberCookie(): void
    {
        if (($_SESSION['remember_cookie_refreshed_at'] ?? 0) > time() - 86400 || headers_sent()) return;
        if (!hash_equals((string)($_SESSION['remember_token_hash'] ?? ''), (string)self::rememberHash())) return;
        setcookie(self::REMEMBER_COOKIE, $_COOKIE[self::REMEMBER_COOKIE], self::cookieOptions(time() + self::COOKIE_LIFETIME));
        $_SESSION['remember_cookie_refreshed_at'] = time();
    }

    private static function restoreRememberedLogin(): ?int
    {
        $hash = self::rememberHash();
        if (!$hash || !self::rememberEnabled()) {
            if (isset($_COOKIE[self::REMEMBER_COOKIE])) self::forgetDevice();
            return null;
        }
        $stmt = DB::pdo()->prepare('SELECT r.*, u.password_hash, u.call_phone, u.blocked FROM remembered_logins r JOIN users u ON u.id = r.user_id WHERE r.token_hash = ?');
        $stmt->execute([$hash]);
        $token = $stmt->fetch();
        if (!$token || (int)$token['blocked'] !== 0
            || !hash_equals((string)$token['credential_hash'], self::fingerprint($token))) {
            self::forgetDevice();
            return null;
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$token['user_id'];
        $_SESSION['auth_fingerprint'] = $token['credential_hash'];
        $_SESSION['remember_token_hash'] = $hash;
        unset($_SESSION['csrf'], $_SESSION['remember_cookie_refreshed_at']);
        // Keep the device token stable until revoked. Concurrent launches and
        // Safari's copy of cookies into an installed PWA must not invalidate each other.
        return (int)$token['user_id'];
    }
}
