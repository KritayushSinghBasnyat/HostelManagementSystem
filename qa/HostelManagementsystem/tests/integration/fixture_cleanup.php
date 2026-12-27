<?php
declare(strict_types=1);

/**
 * Remove only fixtures carrying a per-test random run token. This is used by
 * normal finally cleanup and as a PHP shutdown recovery path for interrupted
 * tests. Rooms are recorded by both their generated ID and room number.
 */
function qa_cleanup_run(mysqli $db, string $runId, array $rooms = []): ?string
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $runId) !== 1) {
        return 'QA cleanup refused: invalid run token.';
    }

    foreach ($rooms as $room) {
        if (!is_array($room)
            || !isset($room['id'], $room['room_no'])
            || filter_var($room['id'], FILTER_VALIDATE_INT) === false
            || filter_var($room['room_no'], FILTER_VALIDATE_INT) === false) {
            return 'QA cleanup refused: invalid captured room identity.';
        }
    }

    $identityError = qa_cleanup_identity_error($db);
    if ($identityError !== null) {
        return $identityError;
    }

    $pattern = '%' . $runId . '%';
    $staffTable = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hostel_complaint_staff'")->fetch_row();
    $statements = [
        [
            'DELETE FROM student_notifications
             WHERE student_id IN (SELECT id FROM userregistration WHERE regNo LIKE ? OR email LIKE ?)
                OR complaint_id IN (SELECT id FROM hostel_complaints WHERE subject LIKE ?)
                OR complaint_update_id IN (
                    SELECT updates.id FROM hostel_complaint_updates AS updates
                    INNER JOIN hostel_complaints AS complaints ON complaints.id = updates.complaint_id
                    WHERE complaints.subject LIKE ?
                )
                OR fine_id IN (SELECT id FROM student_fines WHERE reason LIKE ?)
                OR leave_application_id IN (SELECT id FROM leave_applications WHERE reason LIKE ?)',
            [$pattern, $pattern, $pattern, $pattern, $pattern, $pattern],
        ],
        [
            'DELETE FROM hostel_complaint_updates
             WHERE complaint_id IN (SELECT id FROM hostel_complaints WHERE subject LIKE ?)',
            [$pattern],
        ],
        ['DELETE FROM hostel_complaints WHERE subject LIKE ?', [$pattern]],
        ['DELETE FROM student_fines WHERE reason LIKE ?', [$pattern]],
        ['DELETE FROM leave_applications WHERE reason LIKE ?', [$pattern]],
        [
            'DELETE FROM registration
             WHERE regno LIKE ?
                OR user_id IN (SELECT id FROM userregistration WHERE regNo LIKE ? OR email LIKE ?)',
            [$pattern, $pattern, $pattern],
        ],
        ['DELETE FROM userregistration WHERE regNo LIKE ? OR email LIKE ?', [$pattern, $pattern]],
        ['DELETE FROM admin WHERE username LIKE ? OR email LIKE ?', [$pattern, $pattern]],
        ['DELETE FROM courses WHERE course_fn LIKE ?', [$pattern]],
    ];
    if ((int)($staffTable[0] ?? 0) === 1) {
        $statements[] = ['DELETE FROM hostel_complaint_staff WHERE username LIKE ?', [$pattern]];
    }

    foreach ($statements as [$sql, $values]) {
        $statement = $db->prepare($sql);
        $types = str_repeat('s', count($values));
        $references = [$types];
        foreach ($values as &$value) {
            $references[] = &$value;
        }
        unset($value);
        call_user_func_array([$statement, 'bind_param'], $references);
        $statement->execute();
        $statement->close();
    }

    foreach ($rooms as $room) {
        $roomId = (int)$room['id'];
        $roomNumber = (int)$room['room_no'];
        $statement = $db->prepare('DELETE FROM rooms WHERE id = ? AND room_no = ?');
        $statement->bind_param('ii', $roomId, $roomNumber);
        $statement->execute();
        $statement->close();
    }

    return null;
}

function qa_cleanup_identity_error(mysqli $db): ?string
{
    try {
        $result = $db->query('SELECT DATABASE(), CURRENT_USER()');
        $identity = $result->fetch_row();
        $result->free();
    } catch (Throwable $exception) {
        return 'QA cleanup refused: database identity verification failed.';
    }

    if (($identity[0] ?? null) !== 'hostel_test'
        || ($identity[1] ?? null) !== 'hostel_test_user@127.0.0.1') {
        return 'QA cleanup refused: database identity verification failed.';
    }

    return null;
}

function qa_register_fixture_shutdown_cleanup(string $runId, array &$rooms, bool &$cleanupCompleted): void
{
    register_shutdown_function(static function () use ($runId, &$rooms, &$cleanupCompleted): void {
        if ($cleanupCompleted) {
            return;
        }

        $mysqli = null;
        try {
            require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/config.php';
            if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
                throw new RuntimeException('QA recovery connection was not initialized.');
            }
            $cleanupError = qa_cleanup_run($mysqli, $runId, $rooms);
            $mysqli->close();
            if ($cleanupError !== null) {
                error_log('QA fixture recovery cleanup refused; details redacted.');
            }
        } catch (Throwable $exception) {
            if ($mysqli instanceof mysqli) {
                $mysqli->close();
            }
            error_log('QA fixture recovery cleanup failed; details redacted.');
        }
    });
}
