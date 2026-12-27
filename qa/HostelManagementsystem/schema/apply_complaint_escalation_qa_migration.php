<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2 || !in_array($argv[1], ['--preflight', '--apply'], true)) {
    fwrite(STDERR, "Usage: php apply_complaint_escalation_qa_migration.php --preflight|--apply\n");
    exit(2);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/config.php';
if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
    fwrite(STDERR, "Isolated QA database connection is unavailable.\n");
    exit(3);
}

function qa_escalation_assert_identity(mysqli $db): void
{
    $row = $db->query('SELECT DATABASE(),CURRENT_USER(),@@port,VERSION()')->fetch_row();
    if (!$row || $row[0] !== 'hostel_test' || $row[1] !== 'hostel_test_user@127.0.0.1'
        || (int)$row[2] !== 3306 || !preg_match('/^(\d+\.\d+\.\d+)-MariaDB/i', (string)$row[3], $version)
        || version_compare($version[1], '10.4.32', '<')) {
        throw new RuntimeException('Isolated QA identity or MariaDB version check failed.');
    }
}

function qa_escalation_has_column(mysqli $db, string $table, string $column): bool
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $found = (int)$stmt->get_result()->fetch_row()[0] === 1;
    $stmt->close();
    return $found;
}

function qa_escalation_column_type(mysqli $db, string $table, string $column): string
{
    $stmt = $db->prepare('SELECT column_type FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $type = (string)($stmt->get_result()->fetch_row()[0] ?? '');
    $stmt->close();
    return $type;
}

function qa_escalation_has_table(mysqli $db, string $table): bool
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $found = (int)$stmt->get_result()->fetch_row()[0] === 1;
    $stmt->close();
    return $found;
}

function qa_escalation_named_index_columns(mysqli $db, string $table, string $index): array
{
    $stmt = $db->prepare('SELECT column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? ORDER BY seq_in_index');
    $stmt->bind_param('ss', $table, $index);
    $stmt->execute();
    $columns = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'column_name');
    $stmt->close();
    return $columns;
}

function qa_escalation_missing(mysqli $db): array
{
    $missing = [];
    foreach ([
        'hostel_complaint_settings' => [],
        'hostel_complaint_staff' => [],
    ] as $table => $columns) {
        if (!qa_escalation_has_table($db, $table)) $missing[] = 'table ' . $table;
        foreach ($columns as $column) {
            if (!qa_escalation_has_column($db, $table, $column)) $missing[] = $table . '.' . $column;
        }
    }
    $recipientRole = qa_escalation_column_type($db, 'student_notifications', 'recipient_role');
    if (!str_contains($recipientRole, "'chief_warden'") || !str_contains($recipientRole, "'principal'")) {
        $missing[] = 'student_notifications.recipient_role enum values';
    }
    $notificationType = qa_escalation_column_type($db, 'student_notifications', 'notification_type');
    if (!str_contains($notificationType, "'complaint_escalation'")) {
        $missing[] = 'student_notifications.notification_type enum value';
    }
    foreach ([
        'hostel_complaints' => ['assigned_role','response_due_at','resolved_at','resolution_audit_id'],
        'hostel_complaint_updates' => ['actor_role','actor_id','action','source_role','destination_role','explanation'],
        'student_notifications' => ['staff_id'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            if (!qa_escalation_has_column($db, $table, $column)) $missing[] = $table . '.' . $column;
        }
    }
    foreach ([
        ['hostel_complaints','idx_complaints_resolution_audit',['resolution_audit_id']],
        ['hostel_complaints','idx_complaints_assignment_queue',['assigned_role','status','response_due_at']],
        ['student_notifications','idx_staff_notifications_unread',['staff_id','notification_type','read_at']],
    ] as [$table,$name,$columns]) {
        if (qa_escalation_named_index_columns($db, $table, $name) !== $columns) $missing[] = 'index ' . $name;
    }
    if (!qa_escalation_has_table($db, 'hostel_complaint_staff')) $missing[] = 'foreign key fk_student_notifications_staff (after staff table creation)';
    else {
        $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND constraint_name='fk_student_notifications_staff' AND table_name='student_notifications' AND column_name='staff_id' AND referenced_table_name='hostel_complaint_staff' AND referenced_column_name='id'");
        $stmt->execute();
        if ((int)$stmt->get_result()->fetch_row()[0] !== 1) $missing[] = 'foreign key fk_student_notifications_staff';
        $stmt->close();
    }
    return array_values(array_unique($missing));
}

try {
    qa_escalation_assert_identity($mysqli);
    $missing = qa_escalation_missing($mysqli);
    if ($argv[1] === '--preflight') {
        fwrite(STDOUT, "PASS: hostel_test / hostel_test_user@127.0.0.1 identity verified.\n");
        fwrite(STDOUT, count($missing) . " schema object(s) need preparation.\n");
        foreach ($missing as $object) fwrite(STDOUT, "Missing or incompatible: {$object}\n");
        fwrite(STDOUT, "Read-only preflight complete; no schema or records changed.\n");
        exit(0);
    }

    $statements = [
        "CREATE TABLE IF NOT EXISTS hostel_complaint_settings (id TINYINT UNSIGNED NOT NULL, deadline_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 2, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), CONSTRAINT chk_hostel_complaint_settings_singleton CHECK (id=1), CONSTRAINT chk_hostel_complaint_deadline CHECK (deadline_minutes BETWEEN 1 AND 5760)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'INSERT INTO hostel_complaint_settings (id,deadline_minutes) VALUES (1,2) ON DUPLICATE KEY UPDATE id=VALUES(id)',
        "CREATE TABLE IF NOT EXISTS hostel_complaint_staff (id INT(11) NOT NULL AUTO_INCREMENT, username VARCHAR(100) NOT NULL, password_hash VARCHAR(255) NOT NULL, role ENUM('chief_warden','principal') NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_hostel_complaint_staff_username (username), KEY idx_hostel_complaint_staff_role_active (role,is_active)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE hostel_complaints ADD COLUMN IF NOT EXISTS assigned_role ENUM('admin','chief_warden','principal') NOT NULL DEFAULT 'admin', ADD COLUMN IF NOT EXISTS response_due_at DATETIME DEFAULT NULL, ADD COLUMN IF NOT EXISTS resolved_at DATETIME DEFAULT NULL, ADD COLUMN IF NOT EXISTS resolution_audit_id INT(11) DEFAULT NULL",
        "ALTER TABLE hostel_complaint_updates ADD COLUMN IF NOT EXISTS actor_role ENUM('student','admin','chief_warden','principal') DEFAULT NULL, ADD COLUMN IF NOT EXISTS actor_id INT(11) DEFAULT NULL, ADD COLUMN IF NOT EXISTS action ENUM('submission','response','status_change','escalation','resolved','reopened') DEFAULT NULL, ADD COLUMN IF NOT EXISTS source_role ENUM('admin','chief_warden','principal') DEFAULT NULL, ADD COLUMN IF NOT EXISTS destination_role ENUM('admin','chief_warden','principal') DEFAULT NULL, ADD COLUMN IF NOT EXISTS explanation TEXT DEFAULT NULL",
        "ALTER TABLE student_notifications MODIFY COLUMN recipient_role ENUM('student','admin','chief_warden','principal') NOT NULL DEFAULT 'student', MODIFY COLUMN notification_type ENUM('leave_decision','complaint_update','fine_update','admin_fine','admin_leave_application','admin_complaint','complaint_escalation') NOT NULL, ADD COLUMN IF NOT EXISTS staff_id INT(11) DEFAULT NULL",
    ];
    foreach ($statements as $statement) $mysqli->query($statement);

    foreach ([
        ['hostel_complaints','idx_complaints_resolution_audit',['resolution_audit_id']],
        ['hostel_complaints','idx_complaints_assignment_queue',['assigned_role','status','response_due_at']],
        ['student_notifications','idx_staff_notifications_unread',['staff_id','notification_type','read_at']],
    ] as [$table,$name,$columns]) {
        $existing = qa_escalation_named_index_columns($mysqli, $table, $name);
        if ($existing !== [] && $existing !== $columns) throw new RuntimeException('An incompatible named QA index exists.');
        if ($existing === []) $mysqli->query('ALTER TABLE ' . $table . ' ADD INDEX ' . $name . ' (' . implode(',', $columns) . ')');
    }

    $fk = $mysqli->query("SELECT COUNT(*) FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND constraint_name='fk_student_notifications_staff'")->fetch_row();
    if ((int)($fk[0] ?? 0) === 0) {
        $mysqli->query('ALTER TABLE student_notifications ADD CONSTRAINT fk_student_notifications_staff FOREIGN KEY (staff_id) REFERENCES hostel_complaint_staff(id) ON DELETE SET NULL ON UPDATE CASCADE');
    }
    qa_escalation_assert_identity($mysqli);
    $remaining = qa_escalation_missing($mysqli);
    if ($remaining !== []) throw new RuntimeException('Post-migration schema verification did not pass.');
    fwrite(STDOUT, "PASS: complaint escalation schema is ready in hostel_test. Existing complaint deadlines and complaint records were not backfilled or copied.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'QA migration stopped safely: ' . $exception->getMessage() . "\n");
    exit(4);
} finally {
    if (isset($mysqli) && $mysqli instanceof mysqli) $mysqli->close();
}
