<?php

declare(strict_types=1);

namespace SesamePortal;

trait ModulePages
{
    private static function modulePage(string $id): void
    {
        $user = Auth::requireLogin();
        $module = CustomMenu::module($id);
        if (!$module) {
            http_response_code(404);
            return;
        }
        if (!CustomMenu::allowed($module, $user['role'])) {
            http_response_code(403);
            return;
        }
        if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
            http_response_code(405);
            return;
        }
        $dir = Config::stateDir() . '/custom/modules/' . $id;
        $html = @file_get_contents($dir . '/index.html');
        if ($html === false) {
            http_response_code(404);
            return;
        }
        header('Cache-Control: private, no-store');
        if ($module['mediaOrigin'] !== null) {
            $origin = $module['mediaOrigin'];
            if (!is_string($origin) || !preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?$~D', $origin)) {
                $origin = "'none'";
            }
            header("Content-Security-Policy: connect-src 'self'; img-src 'self' data: blob:; media-src $origin; frame-src $origin");
        }
        $title = CustomMenu::label($module, I18n::locale()) ?: $id;
        self::layout($title, static function () use ($dir, $id, $html) {
            echo '<div id="portal-module" data-module="' . Util::h($id) . '"';
            foreach (['style' => 'style.css', 'script' => 'app.js'] as $type => $file) {
                $path = $dir . '/' . $file;
                if (!is_link($path) && is_file($path) && is_readable($path)) {
                    echo ' data-' . $type . '="/portal-modules/' . $id . '/' . $type . '?v=' . filemtime($path) . '"';
                }
            }
            // Only trusted, locally installed modules may supply this fragment.
            echo '><template>' . $html . '</template></div>';
            echo '<script type="module" src="' . Util::h(self::assetUrl('/assets/portal-module.js')) . '"></script>';
        }, bodyClass: 'module-page');
    }

    private static function moduleApiError(int $status, string $reason): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $reason]);
    }

    private static function moduleApi(string $id, string $route): void
    {
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        $module = CustomMenu::module($id);
        if (!$module || !$module['api']) {
            header('Cache-Control: private, no-store');
            self::moduleApiError(404, 'not_found');
            return;
        }
        $user = Auth::user();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $csrf = $method !== 'POST' || Csrf::matches($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        // Long-running requests must not block other tabs or the logout request.
        session_write_close();
        header('Cache-Control: private, no-store');
        if (!$user || !CustomMenu::allowed($module, $user['role'])) {
            $denied = $user !== null || Auth::$denial === 'ip';
            self::moduleApiError($denied ? 403 : 401, $denied ? 'forbidden' : 'unauthorized');
            return;
        }
        if (!in_array($method, ['GET', 'POST'], true)) {
            header('Allow: GET, POST');
            self::moduleApiError(405, 'method_not_allowed');
            return;
        }
        if (!$csrf) {
            self::moduleApiError(419, 'csrf_mismatch');
            return;
        }

        // Only a trusted, explicitly enabled entry point. The route is data, never a filename.
        $file = Config::stateDir() . '/custom';
        foreach (['', '/modules', '/' . $id, '/api.php'] as $part) {
            $file .= $part;
            if (is_link($file) || (PHP_SAPI === 'fpm-fcgi' && is_writable($file))) {
                self::moduleApiError(404, 'not_found');
                return;
            }
        }
        if (!is_file($file) || !is_readable($file)) {
            self::moduleApiError(404, 'not_found');
            return;
        }

        $identity = ['id' => (int)$user['id'], 'login' => $user['login'], 'role' => $user['role']];
        $level = ob_get_level();
        ob_start();
        try {
            $handler = (static fn(string $entry) => require $entry)($file);
            if (!$handler instanceof \Closure) {
                throw new \UnexpectedValueException('Expected an API handler');
            }
            $result = $handler($method, $route, $identity);
            if (is_array($result)) {
                $result = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                header('Content-Type: application/json; charset=utf-8');
            }
            if (!is_string($result) || ob_get_length() !== 0) {
                throw new \UnexpectedValueException('Invalid API response');
            }
            ob_end_clean();
            echo $result;
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            error_log('Module API ' . $id . ': ' . get_class($e) . ' at line ' . $e->getLine());
            self::moduleApiError(500, 'module_error');
        }
    }

    private static function moduleAsset(string $path): void
    {
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        if (!preg_match('~^/portal-modules/([a-z][a-z0-9_-]{0,62})/(style|script)$~D', $path, $match)) {
            http_response_code(404);
            return;
        }
        if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
            http_response_code(405);
            return;
        }
        $user = Auth::user();
        if (!$user) {
            http_response_code(Auth::$denial === 'ip' ? 403 : 401);
            return;
        }
        $module = CustomMenu::module($match[1]);
        if (!$module || !CustomMenu::allowed($module, $user['role'])) {
            http_response_code($module ? 403 : 404);
            return;
        }
        $style = $match[2] === 'style';
        $file = Config::stateDir() . '/custom/modules/' . $match[1] . ($style ? '/style.css' : '/app.js');
        if (is_link($file) || !is_file($file) || !is_readable($file)) {
            http_response_code(404);
            return;
        }
        session_write_close();
        header('Content-Type: ' . ($style ? 'text/css' : 'text/javascript') . '; charset=utf-8');
        readfile($file);
    }
}
