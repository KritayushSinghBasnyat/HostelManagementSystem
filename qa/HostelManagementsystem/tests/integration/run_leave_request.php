<?php
declare(strict_types=1);

try {
    $payload = json_decode((string)file_get_contents('php://stdin'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !isset($payload['session_id'], $payload['role'], $payload['principal_id'], $payload['csrf'], $payload['get'], $payload['post'], $payload['page'])) {
        throw new RuntimeException('Invalid isolated leave request payload.');
    }
    if (!in_array($payload['role'], ['student', 'admin'], true)) {
        throw new RuntimeException('Invalid synthetic session role.');
    }
    $allowedPages = ['leave-application.php' => 'student', 'admin/leave-applications.php' => 'admin'];
    if (!isset($allowedPages[$payload['page']]) || $allowedPages[$payload['page']] !== $payload['role']) {
        throw new RuntimeException('Page and synthetic session role do not match.');
    }

    require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/config.php';
    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        throw new RuntimeException('Guarded test connection was not initialized.');
    }
    $identity = $mysqli->query('SELECT DATABASE(), CURRENT_USER()')->fetch_row();
    if (($identity[0] ?? null) !== 'hostel_test' || ($identity[1] ?? null) !== 'hostel_test_user@127.0.0.1') {
        throw new RuntimeException('Guarded database identity verification failed.');
    }

    if (session_status() !== PHP_SESSION_NONE) {
        throw new RuntimeException('A PHP session was already active in the request runner.');
    }
    session_save_path(sys_get_temp_dir());
    session_id((string)$payload['session_id']);
    if (!session_start()) {
        throw new RuntimeException('Could not start the synthetic role session.');
    }
    $_SESSION = [
        'id' => (int)$payload['principal_id'],
        'role' => (string)$payload['role'],
        'hostel_csrf' => (string)$payload['csrf'],
    ];
    if (!session_write_close()) {
        throw new RuntimeException('Could not persist the synthetic role session.');
    }

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = $payload['get'];
    $_POST = $payload['post'];

    $appPath = 'C:/xampp/htdocs/HostelManagementsystem-test/hostel';
    $pagePath = $appPath . '/' . $payload['page'];
    $workingDirectory = dirname($pagePath);
    if (!chdir($workingDirectory)) {
        throw new RuntimeException('Could not set the isolated page include directory.');
    }

    ob_start();
    try {
        require $pagePath;
        ob_get_clean();
    } finally {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        session_id('');
    }

    echo json_encode([
        'success' => (bool)($success ?? false),
        'message' => (string)($message ?? ''),
        'database' => (string)($identity[0] ?? ''),
        'current_user' => (string)($identity[1] ?? ''),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    session_id('');
    fwrite(STDERR, 'Isolated leave request failed: ' . get_class($error));
    exit(1);
}