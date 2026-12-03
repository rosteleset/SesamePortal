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
            $ok = $action === 'call_check'
                ? Auth::confirmCall((string)Util::post('attempt'))
                : Auth::login((string)Util::post('login'), (string)Util::post('password'), Util::checkbox('remember') === 1);
            if ($ok) {
                Util::redirect('/');
            }
            if ($action !== 'call_check' && Auth::$denial === 'call_pending') Util::redirect('/login');
            $error = match (Auth::$denial) {
                'call_pending' => '',
                'call_unavailable' => self::t('call.unavailable', 'Не удалось проверить звонок. Попробуйте ещё раз.'),
                'call_expired' => self::t('call.expired', 'Попытка входа завершена. Введите пароль ещё раз.'),
                'limit' => self::t('login.sessionLimit', 'Достигнут лимит сессий. Завершите вход на другом устройстве.'),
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

    private static function logout(): void
    {
        Auth::logout();
        Util::redirect('/login');
    }
}
