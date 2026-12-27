<?php
declare(strict_types=1);

try {
    $payload = json_decode((string)file_get_contents('php://stdin'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !isset($payload['session_id'], $payload['role'], $payload['principal_id'], $payload['csrf'], $payload['get'], $payload['post'], $payload['page'])) {
        throw new RuntimeException('Invalid isolated complaint request payload.');
    }
    if (!in_array($payload['role'], ['student', 'admin', 'chief_warden', 'principal'], true)) {
        throw new RuntimeException('Invalid synthetic session role.');
    }
    $allowedPages = [
        'complaints.php' => 'student',
        'admin/complaint-box.php' => 'admin',
        'complaint-staff-dashboard.php' => ['chief_warden', 'principal'],
    ];
    $mode = (string)($payload['mode'] ?? 'page');
    if ($mode === 'page') {
        $allowedRoles = $allowedPages[$payload['page']] ?? null;
        if (!is_array($allowedRoles)) {
            $allowedRoles = $allowedRoles === null ? [] : [$allowedRoles];
        }
        if (!in_array($payload['role'], $allowedRoles, true)) {
            throw new RuntimeException('Page and synthetic session role do not match.');
        }
    } elseif ($mode !== 'staff_escalation') {
        throw new RuntimeException('Unsupported isolated complaint request mode.');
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
    $_SESSION = ['hostel_csrf' => (string)$payload['csrf']];
    if (in_array($payload['role'], ['chief_warden', 'principal'], true)) {
        $_SESSION['complaint_staff_id'] = (int)$payload['principal_id'];
        $_SESSION['complaint_staff_role'] = (string)$payload['role'];
    } else {
        $_SESSION['id'] = (int)$payload['principal_id'];
        $_SESSION['role'] = (string)$payload['role'];
    }
    if (!session_write_close()) {
        throw new RuntimeException('Could not persist the synthetic role session.');
    }

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = $payload['get'];
    $_POST = $payload['post'];

    if ($mode === 'staff_escalation') {
        require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/complaint_workflow.php';
        try {
            hostel_complaint_escalate_to_principal_as_chief_warden(
                $mysqli,
                (int)($payload['get']['complaint_id'] ?? 0),
                (string)($payload['post']['reason_category'] ?? ''),
                (string)($payload['post']['explanation'] ?? '')
            );
            $success = true;
            $message = 'Complaint escalated to the Principal.';
        } catch (Throwable $exception) {
            $success = false;
            $message = $exception->getMessage();
        }
    } else {
        $appPath = 'C:/xampp/htdocs/HostelManagementsystem-test/hostel';
        $pagePath = $appPath . '/' . $payload['page'];
        if (!chdir(dirname($pagePath))) {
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
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    session_id('');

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
    fwrite(STDERR, 'Isolated complaint request failed: ' . get_class($error));
    exit(1);
}
