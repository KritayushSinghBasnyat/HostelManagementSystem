<?php
declare(strict_types=1);

try {
    $payload = json_decode((string)file_get_contents('php://stdin'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !isset($payload['session_id'], $payload['admin_id'], $payload['csrf'], $payload['search'], $payload['post'])) {
        throw new RuntimeException('Invalid test request payload.');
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
        throw new RuntimeException('Could not start the synthetic admin session.');
    }
    $_SESSION = [
        'id' => (int)$payload['admin_id'],
        'role' => 'admin',
        'hostel_csrf' => (string)$payload['csrf'],
    ];
    if (!session_write_close()) {
        throw new RuntimeException('Could not persist the synthetic admin session.');
    }

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = ['q' => (string)$payload['search']];
    $_POST = $payload['post'];

    $appPath = 'C:/xampp/htdocs/HostelManagementsystem-test/hostel';
    if (!chdir($appPath . '/admin')) {
        throw new RuntimeException('Could not set the isolated admin include directory.');
    }

    ob_start();
    try {
        require $appPath . '/admin/fines.php';
        $rendered = ob_get_clean();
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
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    session_id('');
    fwrite(STDERR, 'Isolated fine request failed: ' . get_class($error));
    exit(1);
}