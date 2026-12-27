<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ComplaintWorkflowIntegrationTest extends TestCase
{
    private static mysqli $db;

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
        $identity = $this->identity();
        self::assertSame('hostel_test', $identity['database']);
        self::assertSame('hostel_test_user@127.0.0.1', $identity['current_user']);
    }

    public function testComplaintSubmissionAdminResponseHistoryAndNotification(): void
    {
        $identity = $this->identity();
        self::assertSame('hostel_test', $identity['database'], 'Refusing fixture writes unless the selected database is hostel_test.');
        self::assertSame('hostel_test_user@127.0.0.1', $identity['current_user'], 'Refusing fixture writes unless using the restricted test account.');
        self::assertSame(PHP_SESSION_NONE, session_status(), 'Refusing to alter an already active PHP session.');

        $runId = bin2hex(random_bytes(16));
        $fixtureRooms = [];
        $cleanupCompleted = false;
        qa_register_fixture_shutdown_cleanup($runId, $fixtureRooms, $cleanupCompleted);
        $student = null;
        $admin = null;
        $subject = 'Synthetic QA complaint ' . $runId;
        $description = 'Synthetic complaint details for isolated workflow verification ' . $runId;
        $response = 'Synthetic QA response ' . $runId;

        try {
            $student = $this->createStudent($runId);
            $admin = $this->createAdmin($runId);

            $submission = $this->runPageRequest('student', $student['id'], 'complaints.php', [], [
                'submit_complaint' => '1',
                'category' => 'Maintenance',
                'subject' => $subject,
                'description' => $description,
            ]);
            self::assertTrue($submission['success'], 'A valid synthetic student complaint should be accepted through the student page.');
            self::assertSame('Your complaint was submitted.', $submission['message']);

            $complaints = $this->complaintsForRun($student['id'], $subject);
            self::assertCount(1, $complaints, 'The submitted complaint should persist exactly once.');
            $complaint = $complaints[0];
            $complaintId = (int)$complaint['id'];
            self::assertSame($student['full_name'], $complaint['student_name']);
            self::assertNull($complaint['room_no'], 'No synthetic booking is required; the complaint page supports no active room.');
            self::assertSame('Maintenance', $complaint['category']);
            self::assertSame($subject, $complaint['subject']);
            self::assertSame($description, $complaint['description']);
            self::assertSame('Open', $complaint['status']);
            self::assertNull($complaint['admin_response']);
            self::assertNull($complaint['updated_by']);

            $adminNotifications = $this->adminNotificationsForComplaint($complaintId);
            self::assertCount(1, $adminNotifications, 'Student submission should create one admin complaint notification.');
            $adminNotification = $adminNotifications[0];
            self::assertSame('admin', $adminNotification['recipient_role']);
            self::assertSame('admin_complaint', $adminNotification['notification_type']);
            self::assertSame($complaintId, (int)$adminNotification['complaint_id']);
            self::assertNull($adminNotification['student_id']);
            self::assertNull($adminNotification['read_at'], 'The admin notification starts unread.');

            $decision = $this->runPageRequest('admin', $admin['id'], 'admin/complaint-box.php', ['id' => (string)$complaintId], [
                'save_complaint' => '1',
                'complaint_id' => (string)$complaintId,
                'status' => 'In Progress',
                'response' => $response,
            ]);
            self::assertTrue($decision['success'], 'An authorized synthetic admin should update the complaint through the admin page.');
            self::assertSame('Complaint updated.', $decision['message']);

            $updated = $this->findComplaint($complaintId, $student['id'], $subject);
            self::assertNotNull($updated);
            self::assertSame('In Progress', $updated['status']);
            self::assertSame($response, $updated['admin_response']);
            self::assertSame($admin['id'], (int)$updated['updated_by']);

            $updates = $this->updatesForComplaint($complaintId);
            self::assertCount(3, $updates, 'Submission, response, and status transition should each have a history entry.');
            self::assertSame(['submission', 'response', 'status_change'], array_column($updates, 'action'));
            $responseUpdates = array_values(array_filter(
                $updates,
                static fn (array $event): bool => $event['action'] === 'response'
            ));
            self::assertCount(1, $responseUpdates, 'The admin response should create exactly one response history entry.');
            $update = $responseUpdates[0];
            $updateId = (int)$update['id'];
            self::assertSame('In Progress', $update['status']);
            self::assertSame($response, $update['response']);
            self::assertSame($admin['id'], (int)$update['admin_id']);

            $studentNotifications = $this->studentNotificationsForUpdate($updateId, $student['id']);
            self::assertCount(1, $studentNotifications, 'A status or response change should notify the student.');
            $studentNotification = $studentNotifications[0];
            self::assertSame('student', $studentNotification['recipient_role']);
            self::assertSame('complaint_update', $studentNotification['notification_type']);
            self::assertSame($updateId, (int)$studentNotification['complaint_update_id']);
            self::assertSame($student['id'], (int)$studentNotification['student_id']);
            self::assertNull($studentNotification['read_at'], 'The student notification remains unread until the student opens the complaint detail.');

            $adminNotificationAfterDetail = $this->adminNotificationById((int)$adminNotification['id'], $complaintId);
            self::assertNotNull($adminNotificationAfterDetail);
            self::assertNotNull($adminNotificationAfterDetail['read_at'], 'Opening the complaint detail in the admin page marks its admin notification seen.');
        } finally {
            $cleanupIdentityError = qa_cleanup_identity_error(self::$db);
            if ($cleanupIdentityError !== null) {
                throw new RuntimeException($cleanupIdentityError);
            }

            if ($student !== null) {
                $this->cleanupComplaints($student['id'], $subject);
                $this->deleteExactlyOne(
                    'DELETE FROM userregistration WHERE id = ? AND regNo = ? AND email = ?',
                    'iss',
                    [$student['id'], $student['reg_no'], $student['email']],
                    'synthetic student'
                );
            }
            if ($admin !== null) {
                $this->deleteExactlyOne(
                    'DELETE FROM admin WHERE id = ? AND username = ? AND email = ?',
                    'iss',
                    [$admin['id'], $admin['username'], $admin['email']],
                    'synthetic admin'
                );
            }

            $cleanupError = qa_cleanup_run(self::$db, $runId, $fixtureRooms);
            if ($cleanupError !== null) {
                throw new RuntimeException($cleanupError);
            }
            $cleanupCompleted = true;
        }
    }

    private function identity(): array
    {
        $row = self::$db->query('SELECT DATABASE() AS database_name, CURRENT_USER() AS connected_account')->fetch_assoc();
        return ['database' => $row['database_name'] ?? null, 'current_user' => $row['connected_account'] ?? null];
    }

    private function createStudent(string $runId): array
    {
        $regNo = 'QACOMPLAINT-' . $runId;
        $firstName = 'Synthetic';
        $middleName = 'QA';
        $lastName = 'Complaint Student';
        $email = 'qa-complaint-' . $runId . '@example.invalid';
        $passwordHash = password_hash('synthetic-only-' . $runId, PASSWORD_DEFAULT);
        $stmt = self::$db->prepare('INSERT INTO userregistration (regNo,firstName,middleName,lastName,email,password) VALUES (?,?,?,?,?,?)');
        $stmt->bind_param('ssssss', $regNo, $firstName, $middleName, $lastName, $email, $passwordHash);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();
        return ['id' => $id, 'reg_no' => $regNo, 'email' => $email, 'full_name' => 'Synthetic QA Complaint Student'];
    }

    private function createAdmin(string $runId): array
    {
        $username = 'qa-complaint-admin-' . $runId;
        $email = 'qa-complaint-admin-' . $runId . '@example.invalid';
        $passwordHash = password_hash('synthetic-admin-only-' . $runId, PASSWORD_DEFAULT);
        $updated = date('Y-m-d');
        $stmt = self::$db->prepare('INSERT INTO admin (username,email,password,updation_date) VALUES (?,?,?,?)');
        $stmt->bind_param('ssss', $username, $email, $passwordHash, $updated);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();
        return ['id' => $id, 'username' => $username, 'email' => $email];
    }

    private function runPageRequest(string $role, int $principalId, string $page, array $get, array $post): array
    {
        $csrf = bin2hex(random_bytes(32));
        $payload = [
            'session_id' => 'QACOMPLAINT' . bin2hex(random_bytes(16)),
            'role' => $role,
            'principal_id' => $principalId,
            'csrf' => $csrf,
            'get' => $get,
            'post' => $post + ['csrf' => $csrf],
            'page' => $page,
        ];
        $runner = __DIR__ . '/run_complaint_request.php';
        $process = proc_open([PHP_BINARY, $runner], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the isolated complaint-request harness.');
        }
        fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException('Complaint-request harness failed with exit code ' . $exitCode . '.');
        }
        $result = json_decode((string)$stdout, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($result) || !isset($result['success'], $result['message'], $result['database'], $result['current_user'])) {
            throw new RuntimeException('Complaint-request harness returned an invalid result.');
        }
        self::assertSame('hostel_test', $result['database']);
        self::assertSame('hostel_test_user@127.0.0.1', $result['current_user']);
        return ['success' => (bool)$result['success'], 'message' => (string)$result['message']];
    }

    private function complaintsForRun(int $studentId, string $subject): array
    {
        $stmt = self::$db->prepare('SELECT id,student_name,room_no,category,subject,description,status,admin_response,updated_by FROM hostel_complaints WHERE student_id = ? AND subject = ? ORDER BY id');
        $stmt->bind_param('is', $studentId, $subject);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    private function findComplaint(int $complaintId, int $studentId, string $subject): ?array
    {
        $stmt = self::$db->prepare('SELECT id,status,admin_response,updated_by FROM hostel_complaints WHERE id = ? AND student_id = ? AND subject = ?');
        $stmt->bind_param('iis', $complaintId, $studentId, $subject);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    private function adminNotificationsForComplaint(int $complaintId): array
    {
        $stmt = self::$db->prepare("SELECT id,recipient_role,student_id,notification_type,complaint_id,read_at FROM student_notifications WHERE recipient_role = 'admin' AND notification_type = 'admin_complaint' AND complaint_id = ? ORDER BY id");
        $stmt->bind_param('i', $complaintId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    private function adminNotificationById(int $notificationId, int $complaintId): ?array
    {
        $stmt = self::$db->prepare("SELECT id,read_at FROM student_notifications WHERE id = ? AND recipient_role = 'admin' AND notification_type = 'admin_complaint' AND complaint_id = ?");
        $stmt->bind_param('ii', $notificationId, $complaintId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    private function updatesForComplaint(int $complaintId): array
    {
        $stmt = self::$db->prepare('SELECT id,status,response,admin_id,action FROM hostel_complaint_updates WHERE complaint_id = ? ORDER BY id');
        $stmt->bind_param('i', $complaintId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    private function studentNotificationsForUpdate(int $updateId, int $studentId): array
    {
        $stmt = self::$db->prepare("SELECT id,recipient_role,student_id,notification_type,complaint_update_id,read_at FROM student_notifications WHERE recipient_role = 'student' AND notification_type = 'complaint_update' AND complaint_update_id = ? AND student_id = ? ORDER BY id");
        $stmt->bind_param('ii', $updateId, $studentId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    private function cleanupComplaints(int $studentId, string $subject): void
    {
        foreach ($this->complaintsForRun($studentId, $subject) as $complaint) {
            $complaintId = (int)$complaint['id'];
            $updates = $this->updatesForComplaint($complaintId);
            $updateIds = array_map(static fn(array $row): int => (int)$row['id'], $updates);

            foreach ($this->adminNotificationsForComplaint($complaintId) as $notification) {
                $this->deleteExactlyOne(
                    "DELETE FROM student_notifications WHERE id = ? AND recipient_role = 'admin' AND notification_type = 'admin_complaint' AND complaint_id = ?",
                    'ii',
                    [(int)$notification['id'], $complaintId],
                    'admin complaint notification'
                );
            }
            foreach ($updateIds as $updateId) {
                foreach ($this->studentNotificationsForUpdate($updateId, $studentId) as $notification) {
                    $this->deleteExactlyOne(
                        "DELETE FROM student_notifications WHERE id = ? AND recipient_role = 'student' AND notification_type = 'complaint_update' AND complaint_update_id = ? AND student_id = ?",
                        'iii',
                        [(int)$notification['id'], $updateId, $studentId],
                        'student complaint notification'
                    );
                }
            }
            foreach ($updateIds as $updateId) {
                $this->deleteExactlyOne(
                    'DELETE FROM hostel_complaint_updates WHERE id = ? AND complaint_id = ?',
                    'ii',
                    [$updateId, $complaintId],
                    'complaint history entry'
                );
            }
            $this->deleteExactlyOne(
                'DELETE FROM hostel_complaints WHERE id = ? AND student_id = ? AND subject = ?',
                'iis',
                [$complaintId, $studentId, $subject],
                'complaint'
            );
        }
    }

    private function deleteExactlyOne(string $sql, string $types, array $values, string $recordDescription): void
    {
        $stmt = self::$db->prepare($sql);
        $references = [$types];
        foreach ($values as &$value) {
            $references[] = &$value;
        }
        unset($value);
        call_user_func_array([$stmt, 'bind_param'], $references);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();
        if ($affected !== 1) {
            throw new RuntimeException('Scoped cleanup did not remove exactly one ' . $recordDescription . '.');
        }
    }
}
