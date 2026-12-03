<?php

declare(strict_types=1);

namespace SesamePortal;

trait LoginPages
{
    private static function login(): void
    {
        header('Cache-Control: no-store');
        if (Auth::user()) {
            Util::redirect('/');
        }
        $error = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $action = Util::post('action', '');
            if ($action === 'call_cancel') {
                unset($_SESSION['pending_call']);
                Util::redirect('/login');
            }
            if ($action === 'session_cancel') {
                $choice = Auth::pendingSessionChoice();
                if ($choice && hash_equals($choice['nonce'], (string)Util::post('attempt'))) unset($_SESSION['session_choice']);
                Util::redirect('/login');
            }
            $ok = match ($action) {
                'call_check' => Auth::confirmCall((string)Util::post('attempt')),
                'session_replace' => Auth::confirmSessionChoice((string)Util::post('attempt'), (array)Util::post('sessions', [])),
                default => Auth::login((string)Util::post('login'), (string)Util::post('password'), Util::checkbox('remember') === 1),
            };
            if ($ok) {
                Util::redirect('/');
            }
            if ($action !== 'call_check' && Auth::$denial === 'call_pending') Util::redirect('/login');
            if (Auth::$denial === 'limit' && $action !== 'session_replace') Util::redirect('/login');
            $error = match (Auth::$denial) {
                'limit' => self::t('login.reviewSelection', 'Место не освободилось. Проверьте выбор в текущем списке.'),
                'call_pending' => '',
                'call_unavailable' => self::t('call.unavailable', 'Не удалось проверить звонок. Попробуйте ещё раз.'),
                'call_expired', 'attempt_expired' => self::t('call.expired', 'Попытка входа завершена. Введите пароль ещё раз.'),
                default => self::t('login.invalid', 'Неверный логин или пароль'),
            };
        }

        self::layout(self::t('login.title', 'Вход'), function () use ($error) {
            echo '<section class="login-visual"><div><img src="/assets/logo-sesameportal-inverse.svg" alt="SesamePortal"><p>' . self::t('login.subtitle', 'Портал видеонаблюдения SesameWare') . '</p></div>';
            echo '<div class="login-features"><span>' . Util::h(self::t('login.feature.secure', 'Безопасно')) . '</span><span>' . Util::h(self::t('login.feature.reliable', 'Надежно')) . '</span><span>' . Util::h(self::t('login.feature.efficient', 'Производительно')) . '</span></div></section>';
            echo '<section class="login-panel login-card">';
            if ($error) {
                echo '<div class="alert danger">' . Util::h($error) . '</div>';
            }
            echo '<form method="post" class="form">';
            echo Csrf::field();
            if ($pending = Auth::pendingCall()) {
                echo '<h2>' . self::t('call.title', 'Подтверждение звонком') . '</h2>';
                echo '<p>' . self::t('call.instruction', 'Позвоните с привязанного телефона на номер:') . ' <a href="tel:'
                    . Util::h($pending['number']) . '">' . Util::h($pending['number']) . '</a></p>';
                echo '<input type="hidden" name="attempt" value="' . Util::h($pending['nonce']) . '">';
                echo '<button class="primary" data-call-check name="action" value="call_check">' . self::t('call.check', 'Проверить звонок') . '</button>';
                echo '<button name="action" value="call_cancel">' . self::t('action.cancel', 'Отменить') . '</button></form>';
                echo I18n::languageLinks() . '</section>';
                return;
            }
            if ($choice = Auth::pendingSessionChoice()) {
                echo '<h2>' . Util::h(self::t('login.chooseSessions', 'Лимит активных сессий')) . '</h2>';
                echo '<fieldset class="session-choice"><legend>' . Util::h(sprintf(self::t('login.chooseHint',
                    'Выберите сессии для завершения (нужно: %d). На этих устройствах «Запомнить меня» перестанет действовать.'), $choice['needed'])) . '</legend>';
                foreach ($choice['rows'] as $s) {
                    echo '<label class="check"><input type="' . ($choice['needed'] === 1 ? 'radio' : 'checkbox')
                        . '" name="sessions[]" value="' . Util::h($s['nonce']) . '"><span>'
                        . Util::h(self::sessionBrowserLabel($s['browser'])) . '<small>' . Util::h($s['login_ip']) . ' · '
                        . Util::h(self::t('login.lastActive', 'Последняя активность')) . ': '
                        . self::localTime(gmdate('Y-m-d H:i:s', (int)$s['last_seen']) . ' UTC') . '</small></span></label>';
                }
                echo '</fieldset><input type="hidden" name="attempt" value="' . Util::h($choice['nonce']) . '">';
                echo '<button class="primary" name="action" value="session_replace">' . Util::h(self::t('login.replaceAndSignIn', 'Завершить выбранные и войти')) . '</button>';
                echo '<button name="action" value="session_cancel">' . Util::h(self::t('action.cancel', 'Отменить')) . '</button></form>';
                echo I18n::languageLinks() . '</section>';
                return;
            }
            echo '<label>' . self::t('field.login', 'Логин') . '<input name="login" autocomplete="username" required></label>';
            echo '<label>' . self::t('field.password', 'Пароль') . '<input name="password" type="password" autocomplete="current-password" required></label>';
            if (Auth::rememberEnabled()) {
                echo '<label class="check"><input type="checkbox" name="remember" value="1"' . (Util::checkbox('remember') ? ' checked' : '') . '> ' . Util::h(self::t('login.remember', 'Запомнить меня')) . '</label>';
                echo '<p class="muted">' . Util::h(self::t('login.rememberHint', 'Используйте только на личном устройстве. Кнопка «Выход» отменяет сохранение входа.')) . '</p>';
            }
            echo '<button class="primary">' . self::t('action.login', 'Войти') . '</button>';
            echo '</form>';
            self::pwaInstallControl();
            echo I18n::languageLinks() . '</section>';
        }, null);
    }

    private static function sessionBrowserLabel(string $ua): string
    {
        // Chrome and Edge also advertise Safari; prefer the most specific label.
        foreach (['Edge' => 'Edg(?:A|iOS)?', 'Opera' => 'OPR', 'Firefox' => '(?:Firefox|FxiOS)',
            'Chrome' => '(?:Chrome|CriOS)', 'Safari' => 'Version'] as $name => $product) {
            if (!preg_match("~$product/(\\d+)~", $ua, $version)) continue;
            foreach (['Android', 'iPhone', 'iPad', 'Windows', 'Macintosh', 'Linux'] as $platform) {
                if (str_contains($ua, $platform)) return "$name $version[1] · " . ($platform === 'Macintosh' ? 'macOS' : $platform);
            }
            return "$name $version[1]";
        }
        return $ua;
    }

    private static function logout(): void
    {
        Auth::logout();
        Util::redirect('/login');
    }
}
