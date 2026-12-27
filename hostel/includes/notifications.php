<?php
require_once __DIR__ . '/feature_security.php';

function hostel_admin_notification_counts(mysqli $db): array
{
    hostel_require_admin($db);
    $result = $db->query("SELECT
        (SELECT COUNT(*) FROM student_notifications WHERE recipient_role='admin' AND notification_type='admin_complaint' AND read_at IS NULL) AS complaints,
        (SELECT COUNT(*) FROM student_notifications WHERE recipient_role='admin' AND notification_type='admin_leave_application' AND read_at IS NULL) AS leave_applications,
        (SELECT COUNT(*) FROM student_notifications WHERE recipient_role='admin' AND notification_type='admin_fine' AND read_at IS NULL) AS fines");
    $counts = $result->fetch_assoc() ?: [];
    return [
        'complaints' => (int)($counts['complaints'] ?? 0),
        'leave_applications' => (int)($counts['leave_applications'] ?? 0),
        'fines' => (int)($counts['fines'] ?? 0),
    ];
}

function hostel_student_notification_counts(mysqli $db): array
{
    $studentId = hostel_require_student($db);
    $stmt = $db->prepare("SELECT
        (SELECT COUNT(*) FROM student_notifications WHERE recipient_role='student' AND student_id=? AND notification_type='fine_update' AND read_at IS NULL) AS fines,
        (SELECT COUNT(*) FROM student_notifications WHERE recipient_role='student' AND student_id=? AND notification_type='leave_decision' AND read_at IS NULL) AS leave_decisions,
        (SELECT COUNT(*) FROM student_notifications WHERE recipient_role='student' AND student_id=? AND notification_type='complaint_update' AND read_at IS NULL) AS complaint_updates");
    $stmt->bind_param('iii', $studentId, $studentId, $studentId);
    $stmt->execute();
    $counts = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();
    return [
        'fines' => (int)($counts['fines'] ?? 0),
        'leave_decisions' => (int)($counts['leave_decisions'] ?? 0),
        'complaint_updates' => (int)($counts['complaint_updates'] ?? 0),
    ];
}

function hostel_mark_notifications_seen(mysqli $db, string $recipientRole, string $notificationType, string $entityColumn, array $entityIds, ?int $studentId = null): int
{
    $allowedEntities = ['fine_id', 'leave_application_id', 'complaint_id', 'complaint_update_id'];
    if (!in_array($entityColumn, $allowedEntities, true) || !in_array($recipientRole, ['student', 'admin'], true)) {
        throw new InvalidArgumentException('Invalid notification scope.');
    }
    if (($recipientRole === 'student' && (!$studentId || $studentId < 1)) || ($recipientRole === 'admin' && $studentId !== null)) {
        throw new InvalidArgumentException('Invalid notification recipient.');
    }
    $entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds), static function ($id) { return $id > 0; })));
    if (!$entityIds) return 0;

    $placeholders = implode(',', array_fill(0, count($entityIds), '?'));
    $sql = "UPDATE student_notifications SET read_at=NOW() WHERE recipient_role=? AND notification_type=? AND read_at IS NULL AND {$entityColumn} IN ({$placeholders})";
    $types = 'ss';
    $values = [$recipientRole, $notificationType];
    foreach ($entityIds as &$entityId) {
        $types .= 'i';
        $values[] = &$entityId;
    }
    unset($entityId);
    if ($recipientRole === 'student') {
        $types .= 'i';
        $values[] = &$studentId;
        $sql .= ' AND student_id=?';
    }
    $stmt = $db->prepare($sql);
    $bind = [$types];
    foreach ($values as &$value) $bind[] = &$value;
    unset($value);
    call_user_func_array([$stmt, 'bind_param'], $bind);
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();
    return $changed;
}

function hostel_record_notification(mysqli $db, string $recipientRole, string $notificationType, ?int $studentId, int $entityId): void
{
    $entities = [
        'student' => [
            'fine_update' => 'fine_id',
            'leave_decision' => 'leave_application_id',
            'complaint_update' => 'complaint_update_id',
        ],
        'admin' => [
            'admin_fine' => 'fine_id',
            'admin_leave_application' => 'leave_application_id',
            'admin_complaint' => 'complaint_id',
        ],
    ];
    if (!isset($entities[$recipientRole][$notificationType]) || $entityId < 1) {
        throw new InvalidArgumentException('Invalid notification event.');
    }
    $entityColumn = $entities[$recipientRole][$notificationType];
    if ($recipientRole === 'student') {
        if (!$studentId || $studentId < 1) throw new InvalidArgumentException('A student recipient is required.');
        $stmt = $db->prepare("INSERT INTO student_notifications (recipient_role,student_id,notification_type,{$entityColumn}) VALUES ('student',?,?,?)");
        $stmt->bind_param('isi', $studentId, $notificationType, $entityId);
    } else {
        if ($studentId !== null) throw new InvalidArgumentException('An admin event cannot target a student.');
        $stmt = $db->prepare("INSERT INTO student_notifications (recipient_role,notification_type,{$entityColumn}) VALUES ('admin',?,?)");
        $stmt->bind_param('si', $notificationType, $entityId);
    }
    $stmt->execute();
    $stmt->close();
}

function hostel_badge(int $count): string
{
    return $count > 0 ? '<span class="label label-danger hostel-notification-badge" aria-label="' . $count . ' notifications">' . $count . '</span>' : '';
}
