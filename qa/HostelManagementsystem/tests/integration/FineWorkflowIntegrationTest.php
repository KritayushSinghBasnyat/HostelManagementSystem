<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class FineWorkflowIntegrationTest extends TestCase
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
        $identity = self::$db->query('SELECT DATABASE(), CURRENT_USER()')->fetch_row();
        self::assertSame('hostel_test', $identity[0] ?? null);
        self::assertSame('hostel_test_user@127.0.0.1', $identity[1] ?? null);
    }

    public function testFineCreationAndPaidStatusUpdateThroughAdminPath(): void
    {
        $identity = self::$db->query('SELECT DATABASE(), CURRENT_USER()')->fetch_row();
        self::assertSame('hostel_test', $identity[0] ?? null, 'Refusing fixture writes unless the selected database is hostel_test.');
        self::assertSame('hostel_test_user@127.0.0.1', $identity[1] ?? null, 'Refusing fixture writes unless using the restricted test account.');
        self::assertSame(PHP_SESSION_NONE, session_status(), 'Refusing to alter an already active PHP session.');

        $runId = bin2hex(random_bytes(16));
        $fixtureRooms = [];
        $cleanupCompleted = false;
        qa_register_fixture_shutdown_cleanup($runId, $fixtureRooms, $cleanupCompleted);
        $student = null;
        $admin = null;
        $fineIds = [];
        $reason = 'Synthetic QA fine ' . $runId;
        $regNo = 'QAFINE-' . $runId;
        $issued = date('Y-m-d');
        $due = date('Y-m-d', strtotime('+7 days'));

        try {
            $student = $this->createStudent($runId, $regNo);
            $admin = $this->createAdmin($runId);

            $createResponse = $this->runAdminRequest($admin, $regNo, [
                'action' => 'create',
                'student_id' => (string)$student['id'],
                'amount' => '25.75',
                'reason' => $reason,
                'issued_on' => $issued,
                'due_on' => $due,
            ]);
            self::assertTrue($createResponse['success'], 'The real admin fine-create path should accept a valid synthetic fine.');
            self::assertSame('Fine issued.', $createResponse['message']);

            $fine = $this->findFine($student['id'], $reason);
            self::assertNotNull($fine, 'The created fine should persist.');
            $fineId = (int)$fine['id'];
            $fineIds[] = $fineId;
            self::assertSame('25.75', (string)$fine['amount']);
            self::assertSame($reason, $fine['reason']);
            self::assertSame('Unpaid', $fine['status']);
            self::assertSame($issued, $fine['issued_on']);
            self::assertSame($due, $fine['due_on']);
            self::assertSame($admin['id'], (int)$fine['created_by']);
            self::assertSame($admin['id'], (int)$fine['updated_by']);

            $afterCreateNotifications = $this->notificationsForFine($fineId);
            self::assertCount(2, $afterCreateNotifications, 'Fine creation should create one student and one admin notification.');
            $this->assertNotification($afterCreateNotifications, 'student', 'fine_update', $student['id'], null);
            $this->assertNotification($afterCreateNotifications, 'admin', 'admin_fine', null, 'read');

            $updateResponse = $this->runAdminRequest($admin, $regNo, [
                'action' => 'paid',
                'fine_id' => (string)$fineId,
            ]);
            self::assertTrue($updateResponse['success'], 'The real admin paid-status path should accept an unpaid synthetic fine.');
            self::assertSame('Fine marked paid.', $updateResponse['message']);

            $updatedFine = $this->findFine($student['id'], $reason);
            self::assertNotNull($updatedFine);
            self::assertSame('Paid', $updatedFine['status']);
            self::assertSame('25.75', (string)$updatedFine['amount']);
            self::assertSame($reason, $updatedFine['reason']);
            self::assertNotNull($updatedFine['paid_at']);
            self::assertSame($admin['id'], (int)$updatedFine['updated_by']);

            $afterUpdateNotifications = $this->notificationsForFine($fineId);
            self::assertCount(3, $afterUpdateNotifications, 'The status change should add a student fine-update notification.');
            self::assertSame(2, $this->notificationCount($afterUpdateNotifications, 'student', 'fine_update'));
            self::assertSame(1, $this->notificationCount($afterUpdateNotifications, 'admin', 'admin_fine'));
            $this->assertAllNotificationsReadState($afterUpdateNotifications);
        } finally {
            $cleanupIdentityError = qa_cleanup_identity_error(self::$db);
            if ($cleanupIdentityError !== null) {
                throw new RuntimeException($cleanupIdentityError);
            }

            if ($student !== null) {
                $ownedFineIds = $this->fineIdsForStudentAndReason($student['id'], $reason);
                foreach ($ownedFineIds as $ownedFineId) {
                    $notificationIds = $this->notificationIdsForFine($ownedFineId);
                    foreach ($notificationIds as $notificationId) {
                        $deleteNotification = self::$db->prepare('DELETE FROM student_notifications WHERE id = ? AND fine_id = ?');
                        $deleteNotification->bind_param('ii', $notificationId, $ownedFineId);
                        $deleteNotification->execute();
                        $deleted = $deleteNotification->affected_rows;
                        $deleteNotification->close();
                        if ($deleted !== 1) {
                            throw new RuntimeException('Scoped fine-notification cleanup did not remove exactly the captured row.');
                        }
                    }

                    $deleteFine = self::$db->prepare('DELETE FROM student_fines WHERE id = ? AND student_id = ? AND reason = ?');
                    $deleteFine->bind_param('iis', $ownedFineId, $student['id'], $reason);
                    $deleteFine->execute();
                    $deleted = $deleteFine->affected_rows;
                    $deleteFine->close();
                    if ($deleted !== 1) {
                        throw new RuntimeException('Scoped fine cleanup did not remove exactly the captured row.');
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

            $cleanupError = qa_cleanup_run(self::$db, $runId, $fixtureRooms);
            if ($cleanupError !== null) {
                throw new RuntimeException($cleanupError);
            }
            $cleanupCompleted = true;
        }
    }

    private function createStudent(string $runId, string $regNo): array
    {
        $firstName = 'Synthetic';
        $lastName = 'Fine Student';
        $gender = 'Other';
        $contact = 9000000000;
        $email = 'qa-fine-' . $runId . '@example.invalid';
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
        $username = 'qa-fine-admin-' . $runId;
        $email = 'qa-fine-admin-' . $runId . '@example.invalid';
        $passwordHash = password_hash('synthetic-admin-only-' . $runId, PASSWORD_DEFAULT);
        $updated = date('Y-m-d');

        $stmt = self::$db->prepare('INSERT INTO admin (username,email,password,updation_date) VALUES (?,?,?,?)');
        $stmt->bind_param('ssss', $username, $email, $passwordHash, $updated);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();

        return ['id' => $id, 'username' => $username, 'email' => $email];
    }

    private function runAdminRequest(array $admin, string $regNo, array $post): array
    {
        $csrf = bin2hex(random_bytes(32));
        $payload = [
            'session_id' => 'QAFINE' . bin2hex(random_bytes(16)),
            'admin_id' => $admin['id'],
            'csrf' => $csrf,
            'search' => $regNo,
            'post' => $post + ['csrf' => $csrf],
        ];
        $runner = __DIR__ . '/run_fine_request.php';
        $process = proc_open(
            [PHP_BINARY, $runner],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the isolated fine-request harness.');
        }

        fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException('Fine-request harness failed with exit code ' . $exitCode . '.');
        }

        $result = json_decode((string)$stdout, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($result) || !isset($result['success'], $result['message'])) {
            throw new RuntimeException('Fine-request harness returned an invalid result.');
        }

        return ['success' => (bool)$result['success'], 'message' => (string)$result['message']];
    }

    private function findFine(int $studentId, string $reason): ?array
    {
        $stmt = self::$db->prepare('SELECT id,amount,reason,issued_on,due_on,status,created_by,updated_by,paid_at FROM student_fines WHERE student_id = ? AND reason = ? LIMIT 1');
        $stmt->bind_param('is', $studentId, $reason);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ?: null;
    }

    private function fineIdsForStudentAndReason(int $studentId, string $reason): array
    {
        $stmt = self::$db->prepare('SELECT id FROM student_fines WHERE student_id = ? AND reason = ?');
        $stmt->bind_param('is', $studentId, $reason);
        $stmt->execute();
        $result = $stmt->get_result();
        $ids = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int)$row['id'];
        }
        $stmt->close();

        return $ids;
    }

    private function notificationsForFine(int $fineId): array
    {
        $stmt = self::$db->prepare('SELECT id,recipient_role,student_id,notification_type,read_at FROM student_notifications WHERE fine_id = ? ORDER BY id');
        $stmt->bind_param('i', $fineId);
        $stmt->execute();
        $result = $stmt->get_result();
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    }

    private function notificationIdsForFine(int $fineId): array
    {
        $stmt = self::$db->prepare('SELECT id FROM student_notifications WHERE fine_id = ?');
        $stmt->bind_param('i', $fineId);
        $stmt->execute();
        $result = $stmt->get_result();
        $ids = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int)$row['id'];
        }
        $stmt->close();

        return $ids;
    }

    private function assertNotification(array $rows, string $role, string $type, ?int $studentId, ?string $readState): void
    {
        foreach ($rows as $row) {
            if ($row['recipient_role'] === $role && $row['notification_type'] === $type) {
                self::assertSame($studentId, $row['student_id'] === null ? null : (int)$row['student_id']);
                if ($readState === 'read') {
                    self::assertNotNull($row['read_at']);
                } elseif ($readState === 'unread') {
                    self::assertNull($row['read_at']);
                }
                return;
            }
        }
        self::fail('Expected notification was not found.');
    }

    private function notificationCount(array $rows, string $role, string $type): int
    {
        return count(array_filter($rows, static function (array $row) use ($role, $type): bool {
            return $row['recipient_role'] === $role && $row['notification_type'] === $type;
        }));
    }

    private function assertAllNotificationsReadState(array $rows): void
    {
        foreach ($rows as $row) {
            if ($row['recipient_role'] === 'admin') {
                self::assertNotNull($row['read_at']);
            } else {
                self::assertNull($row['read_at']);
            }
        }
    }
}
