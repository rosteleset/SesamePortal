<?php

declare(strict_types=1);

use SesamePortal\Auth;
use SesamePortal\CustomMenu;

// FastCGI endpoint outside public/. The internal nginx location selects the module.
require dirname(__DIR__) . '/app/Portal.php';
header('Cache-Control: no-store');
$id = $_SERVER['SESAME_PORTAL_MODULE'] ?? '';
if ($id === '' || empty($_COOKIE['sesame_portal'])) {
    http_response_code($id === '' ? 403 : 401);
    exit;
}

// Never create a remembered login inside a subrequest that cannot deliver its cookies.
Auth::start();
$user = isset($_SESSION['user_id']) ? Auth::user() : null;
session_write_close();
if (!$user) {
    http_response_code(Auth::$denial === 'ip' ? 403 : 401);
    exit;
}
$module = CustomMenu::module($id);
http_response_code($module && CustomMenu::allowed($module, $user['role']) ? 204 : 403);
