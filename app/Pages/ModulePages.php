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
