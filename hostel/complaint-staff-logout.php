<?php
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'samesite' => 'Lax', 'path' => '/']);
session_start();
require_once __DIR__ . '/includes/feature_security.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hostel_verify_csrf($_POST['csrf'] ?? null)) {
    http_response_code(400);
    exit('Invalid sign-out request.');
}

unset($_SESSION['complaint_staff_id'], $_SESSION['complaint_staff_role']);
session_regenerate_id(true);
$_SESSION['hostel_csrf'] = bin2hex(random_bytes(32));
header('Location: complaint-staff-login.php');
exit;
