-- Additive complaint workflow migration for the original hostel database.
-- Do not run this file directly. Use run_complaint_escalation_migration.php,
-- which verifies database identity and checks schema-object definitions first.
-- Target compatibility: MariaDB 10.4.32.
-- Initial default: 2 minutes. The centralized setting may be changed up to 5760 minutes (4 days).
-- Update the singleton settings row through an approved DBA change; changes affect
-- future tickets and future escalation/reopening deadlines, not existing non-NULL deadlines.
-- Existing active rows with NULL deadlines receive one grace deadline below.

CREATE TABLE IF NOT EXISTS hostel_complaint_settings (
    id TINYINT UNSIGNED NOT NULL,
    deadline_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 2,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT chk_hostel_complaint_settings_singleton CHECK (id = 1),
    CONSTRAINT chk_hostel_complaint_deadline
        CHECK (deadline_minutes BETWEEN 1 AND 5760)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Keep an existing configured value when rerunning the migration.
INSERT INTO hostel_complaint_settings (id, deadline_minutes)
VALUES (1, 2)
ON DUPLICATE KEY UPDATE id = VALUES(id);

CREATE TABLE IF NOT EXISTS hostel_complaint_staff (
    id INT(11) NOT NULL AUTO_INCREMENT,
    username VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('chief_warden', 'principal') NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_hostel_complaint_staff_username (username),
    KEY idx_hostel_complaint_staff_role_active (role, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hostel_complaints
    ADD COLUMN IF NOT EXISTS assigned_role
        ENUM('admin', 'chief_warden', 'principal') NOT NULL DEFAULT 'admin',
    ADD COLUMN IF NOT EXISTS response_due_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS resolved_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS resolution_audit_id INT(11) DEFAULT NULL;

ALTER TABLE hostel_complaint_updates
    ADD COLUMN IF NOT EXISTS actor_role
        ENUM('student', 'admin', 'chief_warden', 'principal') DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS actor_id INT(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS action
        ENUM('submission', 'response', 'status_change', 'escalation', 'resolved', 'reopened')
        DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS source_role
        ENUM('admin', 'chief_warden', 'principal') DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS destination_role
        ENUM('admin', 'chief_warden', 'principal') DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS explanation TEXT DEFAULT NULL;

-- Preserve every existing notification enum value and current student/admin columns.
ALTER TABLE student_notifications
    MODIFY COLUMN recipient_role
        ENUM('student', 'admin', 'chief_warden', 'principal')
        NOT NULL DEFAULT 'student',
    MODIFY COLUMN notification_type
        ENUM(
            'leave_decision',
            'complaint_update',
            'fine_update',
            'admin_fine',
            'admin_leave_application',
            'admin_complaint',
            'complaint_escalation'
        ) NOT NULL,
    ADD COLUMN IF NOT EXISTS staff_id INT(11) DEFAULT NULL;

-- These named indexes are checked by the runner for exact definitions before apply.
SET @has_resolution_idx = (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'hostel_complaints'
      AND index_name = 'idx_complaints_resolution_audit'
), @resolution_idx_compatible = (
    SELECT IF(COUNT(*) = 1 AND SUM(CASE WHEN seq_in_index = 1 AND column_name = 'resolution_audit_id'
        AND non_unique = 1 AND sub_part IS NULL AND collation = 'A' AND index_type = 'BTREE'
        AND packed IS NULL AND comment = '' AND index_comment = '' AND nullable = 'YES' THEN 1 ELSE 0 END) = 1, 1, 0)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'hostel_complaints'
      AND index_name = 'idx_complaints_resolution_audit'
);
SET @ddl = IF(@has_resolution_idx = 0,
    'ALTER TABLE hostel_complaints ADD KEY idx_complaints_resolution_audit (resolution_audit_id)',
    IF(@resolution_idx_compatible = 1, 'SELECT 1',
       'ALTER TABLE hostel_complaints ADD KEY idx_complaints_resolution_audit (resolution_audit_id)'));
PREPARE complaint_stmt FROM @ddl;
EXECUTE complaint_stmt;
DEALLOCATE PREPARE complaint_stmt;

SET @has_assignment_queue_idx = (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'hostel_complaints'
      AND index_name = 'idx_complaints_assignment_queue'
), @assignment_queue_idx_compatible = (
    SELECT IF(COUNT(*) = 3 AND SUM(CASE
        WHEN seq_in_index = 1 AND column_name = 'assigned_role' AND nullable = '' THEN 1
        WHEN seq_in_index = 2 AND column_name = 'status' AND nullable = '' THEN 1
        WHEN seq_in_index = 3 AND column_name = 'response_due_at' AND nullable = 'YES' THEN 1
        ELSE 0 END) = 3
        AND MIN(non_unique) = 1 AND MAX(non_unique) = 1
        AND SUM(CASE WHEN sub_part IS NOT NULL OR COALESCE(collation, '') <> 'A' OR index_type <> 'BTREE'
            OR packed IS NOT NULL OR COALESCE(comment, '') <> '' OR COALESCE(index_comment, '') <> '' THEN 1 ELSE 0 END) = 0, 1, 0)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'hostel_complaints'
      AND index_name = 'idx_complaints_assignment_queue'
);
SET @ddl = IF(@has_assignment_queue_idx = 0,
    'ALTER TABLE hostel_complaints ADD KEY idx_complaints_assignment_queue (assigned_role, status, response_due_at)',
    IF(@assignment_queue_idx_compatible = 1, 'SELECT 1',
       'ALTER TABLE hostel_complaints ADD KEY idx_complaints_assignment_queue (assigned_role, status, response_due_at)'));
PREPARE complaint_stmt FROM @ddl;
EXECUTE complaint_stmt;
DEALLOCATE PREPARE complaint_stmt;

SET @has_staff_notification_idx = (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'student_notifications'
      AND index_name = 'idx_staff_notifications_unread'
), @staff_notification_idx_compatible = (
    SELECT IF(COUNT(*) = 3 AND SUM(CASE
        WHEN seq_in_index = 1 AND column_name = 'staff_id' AND nullable = 'YES' THEN 1
        WHEN seq_in_index = 2 AND column_name = 'notification_type' AND nullable = '' THEN 1
        WHEN seq_in_index = 3 AND column_name = 'read_at' AND nullable = 'YES' THEN 1
        ELSE 0 END) = 3
        AND MIN(non_unique) = 1 AND MAX(non_unique) = 1
        AND SUM(CASE WHEN sub_part IS NOT NULL OR COALESCE(collation, '') <> 'A' OR index_type <> 'BTREE'
            OR packed IS NOT NULL OR COALESCE(comment, '') <> '' OR COALESCE(index_comment, '') <> '' THEN 1 ELSE 0 END) = 0, 1, 0)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'student_notifications'
      AND index_name = 'idx_staff_notifications_unread'
);
SET @ddl = IF(@has_staff_notification_idx = 0,
    'ALTER TABLE student_notifications ADD KEY idx_staff_notifications_unread (staff_id, notification_type, read_at)',
    IF(@staff_notification_idx_compatible = 1, 'SELECT 1',
       'ALTER TABLE student_notifications ADD KEY idx_staff_notifications_unread (staff_id, notification_type, read_at)'));
PREPARE complaint_stmt FROM @ddl;
EXECUTE complaint_stmt;
DEALLOCATE PREPARE complaint_stmt;

SET @has_staff_notification_fk = (
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE() AND constraint_name = 'fk_student_notifications_staff'
), @staff_notification_fk_compatible = (
    SELECT IF(COUNT(*) = 1 AND SUM(CASE
        WHEN tc.table_name = 'student_notifications' AND tc.constraint_type = 'FOREIGN KEY'
          AND k.column_name = 'staff_id' AND k.referenced_table_schema = DATABASE()
          AND k.referenced_table_name = 'hostel_complaint_staff' AND k.referenced_column_name = 'id'
          AND r.delete_rule = 'SET NULL' AND r.update_rule = 'CASCADE' THEN 1 ELSE 0 END) = 1, 1, 0)
    FROM information_schema.key_column_usage k
    JOIN information_schema.table_constraints tc
      ON tc.constraint_schema = k.constraint_schema AND tc.table_name = k.table_name
     AND tc.constraint_name = k.constraint_name
    LEFT JOIN information_schema.referential_constraints r
      ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name
    WHERE k.constraint_schema = DATABASE() AND k.constraint_name = 'fk_student_notifications_staff'
);
SET @ddl = IF(@has_staff_notification_fk = 0,
    'ALTER TABLE student_notifications ADD CONSTRAINT fk_student_notifications_staff FOREIGN KEY (staff_id) REFERENCES hostel_complaint_staff (id) ON DELETE SET NULL ON UPDATE CASCADE',
    IF(@staff_notification_fk_compatible = 1, 'SELECT 1',
       'ALTER TABLE student_notifications ADD CONSTRAINT fk_student_notifications_staff FOREIGN KEY (staff_id) REFERENCES hostel_complaint_staff (id) ON DELETE SET NULL ON UPDATE CASCADE'));
PREPARE complaint_stmt FROM @ddl;
EXECUTE complaint_stmt;
DEALLOCATE PREPARE complaint_stmt;

-- Existing active complaints get a one-time grace deadline only if none exists.
-- This does not rewrite existing deadlines or create legacy resolution history.
SET @complaint_deadline_minutes = (
    SELECT deadline_minutes FROM hostel_complaint_settings WHERE id = 1
);
UPDATE hostel_complaints
SET response_due_at = DATE_ADD(NOW(), INTERVAL @complaint_deadline_minutes MINUTE)
WHERE response_due_at IS NULL AND status IN ('Open', 'In Progress');

-- No legacy resolved_at, resolution_audit_id, audit event, or actor metadata is fabricated.
