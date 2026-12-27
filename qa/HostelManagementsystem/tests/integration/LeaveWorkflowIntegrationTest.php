<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class LeaveWorkflowIntegrationTest extends TestCase
{
    private static mysqli $db;
    private array $fixtureRooms = [];

    public static function setUpBeforeClass(): void
    {
        require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/config.php';
        if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
            throw new RuntimeException('Guarded test connection was not initialized.');
        }
        self::$db = $mysqli;
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$db) && self::$db instanceof mysqli) {
            self::$db->close();
        }
    }

    public function testGuardedConnectionIdentityWithoutFixtureWrites(): void
    {
        $identity = self::$db->query('SELECT DATABASE(), CURRENT_USER()')->fetch_row();
        self::assertSame('hostel_test', $identity[0] ?? null);
        self::assertSame('hostel_test_user@127.0.0.1', $identity[1] ?? null);
    }

    public function testStudentLeaveDecisionAndMarkSeenWorkflow(): void
    {
        $identity = self::$db->query('SELECT DATABASE(), CURRENT_USER()')->fetch_row();
        self::assertSame('hostel_test', $identity[0] ?? null, 'Refusing fixture writes unless the selected database is hostel_test.');
        self::assertSame('hostel_test_user@127.0.0.1', $identity[1] ?? null, 'Refusing fixture writes unless using the restricted test account.');
        self::assertSame(PHP_SESSION_NONE, session_status(), 'Refusing to alter an already active PHP session.');

        $runId = bin2hex(random_bytes(16));
        $this->fixtureRooms = [];
        $cleanupCompleted = false;
        qa_register_fixture_shutdown_cleanup($runId, $this->fixtureRooms, $cleanupCompleted);
        $student = null;
        $admin = null;
        $room = null;
        $bookingId = null;
        $reason = 'Synthetic QA leave ' . $runId;
        $regNo = 'QALEAVE-' . $runId;
        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
        $leaveStart = $today->modify('+3 days')->format('Y-m-d');
        $leaveEnd = $today->modify('+5 days')->format('Y-m-d');
        $overlapStart = $today->modify('+4 days')->format('Y-m-d');
        $overlapEnd = $today->modify('+6 days')->format('Y-m-d');
        $leaveIds = [];

        try {
            $student = $this->createStudent($runId, $regNo);
            $admin = $this->createAdmin($runId);
            $room = $this->createRoom();
            $bookingId = $this->createActiveBooking($student, $room, $runId);

            $submit = $this->runPageRequest('student', $student['id'], 'leave-application.php', [], [
                'submit_leave' => '1',
                'leave_start' => $leaveStart,
                'leave_end' => $leaveEnd,
                'reason' => $reason,
            ]);
            self::assertTrue($submit['success'], 'A valid synthetic leave request should be accepted.');
            self::assertSame('Leave application submitted.', $submit['message']);

            $leaveRows = $this->leaveRowsForStudentAndReason($student['id'], $reason);
            self::assertCount(1, $leaveRows, 'The valid leave request should persist exactly once.');
            $leave = $leaveRows[0];
            $leaveId = (int)$leave['id'];
            $leaveIds[] = $leaveId;
            self::assertSame('Pending', $leave['decision_status']);
            self::assertSame($leaveStart, $leave['leave_start']);
            self::assertSame($leaveEnd, $leave['leave_end']);
            self::assertSame($reason, $leave['reason']);
            self::assertSame($room['room_no'], (int)$leave['room_no']);
            self::assertSame('9000000000', (string)$leave['contact_no']);
            self::assertNull($leave['decided_by']);
            self::assertNull($leave['decided_at']);

            $adminNotifications = $this->notificationsForLeave($leaveId);
            self::assertCount(1, $adminNotifications);
            $this->assertNotification($adminNotifications, 'admin', 'admin_leave_application', null, 'unread');

            $overlap = $this->runPageRequest('student', $student['id'], 'leave-application.php', [], [
                'submit_leave' => '1',
                'leave_start' => $overlapStart,
                'leave_end' => $overlapEnd,
                'reason' => $reason,
            ]);
            self::assertFalse($overlap['success'], 'A pending overlapping request should be rejected.');
            self::assertSame('You already have a pending or approved application for overlapping dates.', $overlap['message']);
            self::assertCount(1, $this->leaveRowsForStudentAndReason($student['id'], $reason), 'The rejected overlap should not create another leave row.');

            $decision = $this->runPageRequest('admin', $admin['id'], 'admin/leave-applications.php', ['id' => (string)$leaveId], [
                'decision' => 'Approved',
                'application_id' => (string)$leaveId,
            ]);
            self::assertTrue($decision['success'], 'The guarded admin decision path should approve a pending synthetic request.');
            self::assertSame('Leave application Approved.', $decision['message']);

            $approved = $this->findLeave($leaveId, $student['id'], $reason);
            self::assertNotNull($approved);
            self::assertSame('Approved', $approved['decision_status']);
            self::assertSame($admin['id'], (int)$approved['decided_by']);
            self::assertNotNull($approved['decided_at']);
            self::assertNull($approved['rejection_reason']);

            $decisionNotifications = $this->notificationsForLeave($leaveId);
            self::assertCount(2, $decisionNotifications, 'The admin application notification and student decision notification should both persist.');
            $this->assertNotification($decisionNotifications, 'admin', 'admin_leave_application', null, 'read');
            $studentNotification = $this->findNotification($decisionNotifications, 'student', 'leave_decision', $student['id']);
            self::assertNotNull($studentNotification);
            self::assertNull($studentNotification['read_at']);

            $seen = $this->runPageRequest('student', $student['id'], 'leave-application.php', [], [
                'mark_decision_seen' => '1',
                'notification_id' => (string)$studentNotification['id'],
            ]);
            self::assertTrue($seen['success'], 'The student should be able to mark the decision notification as seen.');
            self::assertSame('Decision marked as seen.', $seen['message']);

            $finalNotification = $this->notificationById((int)$studentNotification['id'], $leaveId, $student['id']);
            self::assertNotNull($finalNotification);
            self::assertNotNull($finalNotification['read_at']);
        } finally {
            $cleanupIdentityError = qa_cleanup_identity_error(self::$db);
            if ($cleanupIdentityError !== null) {
                throw new RuntimeException($cleanupIdentityError);
            }

            if ($student !== null) {
                $ownedLeaveIds = $this->leaveIdsForStudentAndReason($student['id'], $reason);
                foreach ($ownedLeaveIds as $ownedLeaveId) {
                    foreach ($this->notificationIdsForLeave($ownedLeaveId) as $notificationId) {
                        $deleteNotification = self::$db->prepare('DELETE FROM student_notifications WHERE id = ? AND leave_application_id = ?');
                        $deleteNotification->bind_param('ii', $notificationId, $ownedLeaveId);
                        $deleteNotification->execute();
                        $deleted = $deleteNotification->affected_rows;
                        $deleteNotification->close();
                        if ($deleted !== 1) {
                            throw new RuntimeException('Scoped leave-notification cleanup did not remove exactly the captured row.');
                        }
                    }

                    $deleteLeave = self::$db->prepare('DELETE FROM leave_applications WHERE id = ? AND student_id = ? AND reason = ?');
                    $deleteLeave->bind_param('iis', $ownedLeaveId, $student['id'], $reason);
                    $deleteLeave->execute();
                    $deleted = $deleteLeave->affected_rows;
                    $deleteLeave->close();
                    if ($deleted !== 1) {
                        throw new RuntimeException('Scoped leave cleanup did not remove exactly the captured row.');
                    }
                }

                if ($bookingId !== null) {
                    $deleteBooking = self::$db->prepare('DELETE FROM registration WHERE id = ? AND user_id = ? AND regno = ? AND booking_status = ?');
                    $bookingStatus = 'active';
                    $deleteBooking->bind_param('iiss', $bookingId, $student['id'], $student['reg_no'], $bookingStatus);
                    $deleteBooking->execute();
                    $deleted = $deleteBooking->affected_rows;
                    $deleteBooking->close();
                    if ($deleted !== 1) {
                        throw new RuntimeException('Scoped active booking cleanup did not remove exactly the captured row.');
                    }
                }

                $deleteStudent = self::$db->prepare('DELETE FROM userregistration WHERE id = ? AND regNo = ? AND email = ?');
                $deleteStudent->bind_param('iss', $student['id'], $student['reg_no'], $student['email']);
                $deleteStudent->execute();
                $deleted = $deleteStudent->affected_rows;
                $deleteStudent->close();
                if ($deleted !== 1) {
                    throw new RuntimeException('Scoped synthetic student cleanup did not remove exactly the captured row.');
                }
            }

            if ($room !== null) {
                $deleteRoom = self::$db->prepare('DELETE FROM rooms WHERE id = ? AND room_no = ?');
                $deleteRoom->bind_param('ii', $room['id'], $room['room_no']);
                $deleteRoom->execute();
                $deleted = $deleteRoom->affected_rows;
                $deleteRoom->close();
                if ($deleted !== 1) {
                    throw new RuntimeException('Scoped synthetic room cleanup did not remove exactly the captured row.');
                }
            }

            if ($admin !== null) {
                $deleteAdmin = self::$db->prepare('DELETE FROM admin WHERE id = ? AND username = ? AND email = ?');
                $deleteAdmin->bind_param('iss', $admin['id'], $admin['username'], $admin['email']);
                $deleteAdmin->execute();
                $deleted = $deleteAdmin->affected_rows;
                $deleteAdmin->close();
                if ($deleted !== 1) {
                    throw new RuntimeException('Scoped synthetic admin cleanup did not remove exactly the captured row.');
                }
            }

            $cleanupError = qa_cleanup_run(self::$db, $runId, $this->fixtureRooms);
            if ($cleanupError !== null) {
                throw new RuntimeException($cleanupError);
            }
            $cleanupCompleted = true;
        }
    }

    private function createStudent(string $runId, string $regNo): array
    {
        $firstName = 'Synthetic';
        $lastName = 'Leave Student';
        $gender = 'Other';
        $contact = 9000000000;
        $email = 'qa-leave-' . $runId . '@example.invalid';
        $passwordHash = password_hash('synthetic-only-' . $runId, PASSWORD_DEFAULT);

        $stmt = self::$db->prepare('INSERT INTO userregistration (regNo,firstName,lastName,gender,contactNo,email,password) VALUES (?,?,?,?,?,?,?)');
        $stmt->bind_param('ssssiss', $regNo, $firstName, $lastName, $gender, $contact, $email, $passwordHash);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();

        return ['id' => $id, 'reg_no' => $regNo, 'email' => $email];
    }

    private function createAdmin(string $runId): array
    {
        $username = 'qa-leave-admin-' . $runId;
        $email = 'qa-leave-admin-' . $runId . '@example.invalid';
        $passwordHash = password_hash('synthetic-admin-only-' . $runId, PASSWORD_DEFAULT);
        $updated = date('Y-m-d');

        $stmt = self::$db->prepare('INSERT INTO admin (username,email,password,updation_date) VALUES (?,?,?,?)');
        $stmt->bind_param('ssss', $username, $email, $passwordHash, $updated);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();

        return ['id' => $id, 'username' => $username, 'email' => $email];
    }

    private function createRoom(): array
    {
        do {
            $roomNo = random_int(1500000000, 2000000000);
            $check = self::$db->prepare('SELECT id FROM rooms WHERE room_no = ? LIMIT 1');
            $check->bind_param('i', $roomNo);
            $check->execute();
            $exists = $check->get_result()->fetch_assoc() !== null;
            $check->close();
        } while ($exists);

        $capacity = 1;
        $fees = 1;
        $stmt = self::$db->prepare('INSERT INTO rooms (seater,room_no,fees) VALUES (?,?,?)');
        $stmt->bind_param('iii', $capacity, $roomNo, $fees);
        $stmt->execute();
        $id = (int)self::$db->insert_id;
        if ($id > 0) {
            $this->fixtureRooms[] = ['id' => $id, 'room_no' => $roomNo];
        }
        $stmt->close();

        return ['id' => $id, 'room_no' => $roomNo];
    }

    private function createActiveBooking(array $student, array $room, string $runId): int
    {
        $course = 'QA leave fixture ' . $runId;
        $fields = [
            $room['room_no'], 1, 1, 0, date('Y-m-d', strtotime('+7 days')), 1, $course,
            $student['reg_no'], 'Synthetic', '', 'Leave Student', 'Other', '9000000000',
            $student['email'], $student['id'], 'active',
        ];
        $stmt = self::$db->prepare('INSERT INTO registration (roomno,seater,feespm,foodstatus,stayfrom,duration,course,regno,firstName,middleName,lastName,gender,contactno,emailid,user_id,booking_status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $types = str_repeat('s', count($fields));
        $references = [$types];
        foreach ($fields as &$value) {
            $references[] = &$value;
        }
        unset($value);
        call_user_func_array([$stmt, 'bind_param'], $references);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();

        return $id;
    }

    private function runPageRequest(string $role, int $principalId, string $page, array $get, array $post): array
    {
        $csrf = bin2hex(random_bytes(32));
        $payload = [
            'session_id' => 'QALEAVE' . bin2hex(random_bytes(16)),
            'role' => $role,
            'principal_id' => $principalId,
            'csrf' => $csrf,
            'get' => $get,
            'post' => $post + ['csrf' => $csrf],
            'page' => $page,
        ];
        $runner = __DIR__ . '/run_leave_request.php';
        $process = proc_open(
            [PHP_BINARY, $runner],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the isolated leave-request harness.');
        }

        fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException('Leave-request harness failed with exit code ' . $exitCode . '.');
        }

        $result = json_decode((string)$stdout, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($result) || !isset($result['success'], $result['message'], $result['database'], $result['current_user'])) {
            throw new RuntimeException('Leave-request harness returned an invalid result.');
        }
        self::assertSame('hostel_test', $result['database']);
        self::assertSame('hostel_test_user@127.0.0.1', $result['current_user']);

        return ['success' => (bool)$result['success'], 'message' => (string)$result['message']];
    }

    private function leaveRowsForStudentAndReason(int $studentId, string $reason): array
    {
        $stmt = self::$db->prepare('SELECT id,room_no,contact_no,leave_start,leave_end,reason,decision_status,decided_by,decided_at,rejection_reason FROM leave_applications WHERE student_id = ? AND reason = ? ORDER BY id');
        $stmt->bind_param('is', $studentId, $reason);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    }

    private function leaveIdsForStudentAndReason(int $studentId, string $reason): array
    {
        return array_map(static function (array $row): int {
            return (int)$row['id'];
        }, $this->leaveRowsForStudentAndReason($studentId, $reason));
    }

    private function findLeave(int $leaveId, int $studentId, string $reason): ?array
    {
        $stmt = self::$db->prepare('SELECT id,decision_status,decided_by,decided_at,rejection_reason FROM leave_applications WHERE id = ? AND student_id = ? AND reason = ?');
        $stmt->bind_param('iis', $leaveId, $studentId, $reason);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ?: null;
    }

    private function notificationsForLeave(int $leaveId): array
    {
        $stmt = self::$db->prepare('SELECT id,recipient_role,student_id,notification_type,leave_application_id,read_at FROM student_notifications WHERE leave_application_id = ? ORDER BY id');
        $stmt->bind_param('i', $leaveId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    }

    private function notificationIdsForLeave(int $leaveId): array
    {
        return array_map(static function (array $row): int {
            return (int)$row['id'];
        }, $this->notificationsForLeave($leaveId));
    }

    private function findNotification(array $rows, string $role, string $type, ?int $studentId): ?array
    {
        foreach ($rows as $row) {
            if ($row['recipient_role'] === $role && $row['notification_type'] === $type) {
                if ($studentId === null || (int)$row['student_id'] === $studentId) {
                    return $row;
                }
            }
        }

        return null;
    }

    private function assertNotification(array $rows, string $role, string $type, ?int $studentId, string $readState): void
    {
        $notification = $this->findNotification($rows, $role, $type, $studentId);
        self::assertNotNull($notification);
        self::assertSame($studentId, $notification['student_id'] === null ? null : (int)$notification['student_id']);
        if ($readState === 'read') {
            self::assertNotNull($notification['read_at']);
        } else {
            self::assertNull($notification['read_at']);
        }
    }

    private function notificationById(int $notificationId, int $leaveId, int $studentId): ?array
    {
        $stmt = self::$db->prepare("SELECT id,read_at FROM student_notifications WHERE id = ? AND leave_application_id = ? AND student_id = ? AND recipient_role = 'student' AND notification_type = 'leave_decision'");
        $stmt->bind_param('iii', $notificationId, $leaveId, $studentId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ?: null;
    }
}
