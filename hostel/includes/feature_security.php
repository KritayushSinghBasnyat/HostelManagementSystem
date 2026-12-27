<?php
function hostel_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function hostel_csrf_token(): string
{
    if (empty($_SESSION['hostel_csrf'])) {
        $_SESSION['hostel_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['hostel_csrf'];
}

function hostel_verify_csrf($token): bool
{
    return isset($_SESSION['hostel_csrf']) && is_string($token) && hash_equals($_SESSION['hostel_csrf'], $token);
}

function hostel_require_student(mysqli $db): int
{
    $id = (int)($_SESSION['id'] ?? 0);
    if ($id < 1 || ($_SESSION['role'] ?? '') !== 'student') {
        header('Location: index.php');
        exit;
    }
    $stmt = $db->prepare('SELECT id FROM userregistration WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$exists) {
        $_SESSION = [];
        header('Location: index.php');
        exit;
    }
    return $id;
}

function hostel_require_admin(mysqli $db): int
{
    $id = (int)($_SESSION['id'] ?? 0);
    if ($id < 1 || ($_SESSION['role'] ?? '') !== 'admin') {
        header('Location: index.php');
        exit;
    }
    $stmt = $db->prepare('SELECT id FROM admin WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$exists) {
        $_SESSION = [];
        header('Location: index.php');
        exit;
    }
    return $id;
}

function hostel_get_student(mysqli $db, int $id): ?array
{
    $stmt = $db->prepare('SELECT id, regNo, firstName, middleName, lastName, contactNo, email FROM userregistration WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $student = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $student;
}

function hostel_get_active_booking(mysqli $db, array $student): ?array
{
    $regNo = (string)$student['regNo'];
    $email = (string)$student['email'];
    $id = (int)$student['id'];
    $stmt = $db->prepare("SELECT id, roomno, seater, feespm, course, postingDate, stayfrom, duration
        FROM registration
        WHERE booking_status = 'active'
          AND (user_id = ? OR (user_id IS NULL AND (emailid = ? OR CAST(regno AS CHAR) = ?)))
        ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('iss', $id, $email, $regNo);
    $stmt->execute();
    $booking = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $booking;
}
