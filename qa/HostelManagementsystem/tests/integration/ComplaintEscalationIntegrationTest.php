<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ComplaintEscalationIntegrationTest extends TestCase
{
    private static mysqli $db;
    private string $runId = '';
    private array $fixtureRooms = [];
    private bool $cleanupCompleted = false;
    private ?array $student = null;
    private ?array $otherStudent = null;
    private ?array $admin = null;
    private ?array $warden = null;
    private ?array $principal = null;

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
        if (isset(self::$db) && self::$db instanceof mysqli) self::$db->close();
    }

    protected function setUp(): void
    {
        $this->assertIdentity();
        self::assertSame(PHP_SESSION_NONE, session_status(), 'Refusing to alter an already active PHP session.');
        $this->runId = bin2hex(random_bytes(16));
        qa_register_fixture_shutdown_cleanup($this->runId, $this->fixtureRooms, $this->cleanupCompleted);
    }

    protected function tearDown(): void
    {
        if ($this->runId === '') return;
        $cleanupError = qa_cleanup_run(self::$db, $this->runId, $this->fixtureRooms);
        if ($cleanupError !== null) throw new RuntimeException($cleanupError);
        $this->cleanupCompleted = true;
        self::assertSame(0, $this->tokenCounts()['complaints'], 'All synthetic complaint records must be removed.');
        self::assertSame(0, $this->tokenCounts()['students'], 'All synthetic student accounts must be removed.');
        self::assertSame(0, $this->tokenCounts()['admins'], 'All synthetic admin accounts must be removed.');
        self::assertSame(0, $this->tokenCounts()['staff'], 'All synthetic staff accounts must be removed.');
        $this->assertIdentity();
    }

    public function testStudentCanEscalateOwnEligibleComplaintAndReceivesHistoryAndNotifications(): void
    {
        $this->student = $this->createStudent('student');
        $this->warden = $this->createStaff('chief_warden');
        $this->principal = $this->createStaff('principal');
        $complaintId = $this->createComplaint($this->student['id'], 'admin', 'past');
        $reason = 'Synthetic student escalation explanation ' . $this->runId;

        $response = $this->pageRequest('student', $this->student['id'], 'complaints.php', [], [
            'request_escalation' => '1', 'complaint_id' => (string)$complaintId, 'explanation' => $reason,
        ]);

        self::assertTrue($response['success'], $response['message']);
        $complaint = $this->complaint($complaintId);
        self::assertSame('chief_warden', $complaint['assigned_role']);
        self::assertSame(1, (int)$complaint['deadline_is_future'], 'Successful escalation must start the next authority response window.');
        $audit = $this->auditFor($complaintId, 'escalation');
        self::assertSame('student', $audit['actor_role']);
        self::assertSame($this->student['id'], (int)$audit['actor_id']);
        self::assertSame('admin', $audit['source_role']);
        self::assertSame('chief_warden', $audit['destination_role']);
        self::assertSame($reason, $audit['explanation']);
        self::assertTrue($this->hasStudentUpdateNotification($complaintId, $this->student['id']));
        self::assertTrue($this->hasStaffNotification($complaintId, 'chief_warden', $this->warden['id']));
    }

    public function testStudentCannotEscalateAnotherStudentsComplaint(): void
    {
        $this->student = $this->createStudent('student');
        $this->otherStudent = $this->createStudent('other');
        $this->warden = $this->createStaff('chief_warden');
        $complaintId = $this->createComplaint($this->otherStudent['id'], 'admin', 'past');

        $response = $this->pageRequest('student', $this->student['id'], 'complaints.php', [], [
            'request_escalation' => '1', 'complaint_id' => (string)$complaintId, 'explanation' => 'Synthetic unauthorized request.',
        ]);

        self::assertFalse($response['success']);
        self::assertSame('Complaint not found for this student.', $response['message']);
        self::assertSame('admin', $this->complaint($complaintId)['assigned_role']);
        self::assertSame([], $this->auditsFor($complaintId, 'escalation'));
    }

    public function testMissingExplanationAndPrematureStudentEscalationAreRejected(): void
    {
        $this->student = $this->createStudent('student');
        $this->warden = $this->createStaff('chief_warden');
        $missingExplanationId = $this->createComplaint($this->student['id'], 'admin', 'past');
        $missing = $this->pageRequest('student', $this->student['id'], 'complaints.php', [], [
            'request_escalation' => '1', 'complaint_id' => (string)$missingExplanationId, 'explanation' => '   ',
        ]);
        self::assertFalse($missing['success']);
        self::assertSame('A valid escalation explanation is required.', $missing['message']);
        self::assertSame('admin', $this->complaint($missingExplanationId)['assigned_role']);

        $futureDeadlineId = $this->createComplaint($this->student['id'], 'admin', 'future');
        $early = $this->pageRequest('student', $this->student['id'], 'complaints.php', [], [
            'request_escalation' => '1', 'complaint_id' => (string)$futureDeadlineId, 'explanation' => 'Synthetic early escalation attempt.',
        ]);
        self::assertFalse($early['success']);
        self::assertSame('The complaint deadline has not passed yet.', $early['message']);
        self::assertSame('admin', $this->complaint($futureDeadlineId)['assigned_role']);
        self::assertSame([], $this->auditsFor($missingExplanationId, 'escalation'));
        self::assertSame([], $this->auditsFor($futureDeadlineId, 'escalation'));
    }

    public function testChiefWardenEscalatesAssignedComplaintToPrincipalWithExplanationAndNotifications(): void
    {
        $this->student = $this->createStudent('student');
        $this->warden = $this->createStaff('chief_warden');
        $this->principal = $this->createStaff('principal');
        $complaintId = $this->createComplaint($this->student['id'], 'chief_warden', 'future');
        $explanation = 'Synthetic Principal escalation explanation ' . $this->runId;

        $response = $this->pageRequest('chief_warden', $this->warden['id'], 'complaint-staff-dashboard.php', [], [
            'escalate_to_principal' => '1', 'complaint_id' => (string)$complaintId,
            'reason_category' => 'beyond_chief_warden_authority', 'explanation' => $explanation,
        ]);

        self::assertTrue($response['success'], $response['message']);
        self::assertSame('principal', $this->complaint($complaintId)['assigned_role']);
        $audit = $this->auditFor($complaintId, 'escalation');
        self::assertSame('chief_warden', $audit['actor_role']);
        self::assertSame($this->warden['id'], (int)$audit['actor_id']);
        self::assertSame('chief_warden', $audit['source_role']);
        self::assertSame('principal', $audit['destination_role']);
        self::assertSame("Reason category: Beyond the Chief Warden's authority\n\nExplanation: " . $explanation, $audit['explanation']);
        self::assertTrue($this->hasStudentUpdateNotification($complaintId, $this->student['id']));
        self::assertTrue($this->hasStaffNotification($complaintId, 'principal', $this->principal['id']));
    }

    public function testStaffEscalationRejectsMissingExplanationWrongAssignmentAndUnauthorizedRoles(): void
    {
        $this->student = $this->createStudent('student');
        $this->admin = $this->createAdmin();
        $this->warden = $this->createStaff('chief_warden');
        $this->principal = $this->createStaff('principal');
        $complaintId = $this->createComplaint($this->student['id'], 'admin', 'future');

        $missing = $this->workflowRequest('chief_warden', $this->warden['id'], $complaintId, '', '');
        self::assertFalse($missing['success']);
        self::assertSame('A valid escalation explanation is required.', $missing['message']);
        $wrongAssignment = $this->workflowRequest('chief_warden', $this->warden['id'], $complaintId, 'other', 'Synthetic reason.');
        self::assertFalse($wrongAssignment['success']);
        self::assertSame('Complaint is not assigned to the Chief Warden.', $wrongAssignment['message']);

        foreach ([
            ['student', $this->student['id']],
            ['admin', $this->admin['id']],
            ['principal', $this->principal['id']],
        ] as [$role,$id]) {
            $unauthorized = $this->workflowRequest($role, $id, $complaintId, '', 'Synthetic unauthorized escalation.');
            self::assertFalse($unauthorized['success'], $role . ' must not staff-escalate.');
        }
        self::assertSame('admin', $this->complaint($complaintId)['assigned_role']);
        self::assertSame([], $this->auditsFor($complaintId, 'escalation'));
    }

    public function testReopeningWindowAndResolutionHistoryRemainConsistent(): void
    {
        $this->student = $this->createStudent('student');
        $this->admin = $this->createAdmin();
        $withinWindowId = $this->createResolvedComplaint($this->student['id'], 2);
        $reopen = $this->pageRequest('student', $this->student['id'], 'complaints.php', [], [
            'reopen_complaint' => '1', 'complaint_id' => (string)$withinWindowId, 'explanation' => 'Synthetic reopening reason.',
        ]);
        self::assertTrue($reopen['success'], $reopen['message']);
        self::assertSame('Open', $this->complaint($withinWindowId)['status']);
        self::assertSame(1, count($this->auditsFor($withinWindowId, 'reopened')));
        self::assertTrue($this->hasAdminComplaintNotification($withinWindowId));
        self::assertTrue($this->hasStudentUpdateNotification($withinWindowId, $this->student['id']));

        $decision = $this->pageRequest('admin', $this->admin['id'], 'admin/complaint-box.php', ['id' => (string)$withinWindowId], [
            'save_complaint' => '1', 'complaint_id' => (string)$withinWindowId,
            'status' => 'Resolved', 'response' => 'Synthetic resolution after reopening.',
        ]);
        self::assertTrue($decision['success'], $decision['message']);
        $resolved = $this->complaint($withinWindowId);
        self::assertSame('Resolved', $resolved['status']);
        self::assertNotNull($resolved['resolved_at']);
        $resolutionEvents = $this->auditsFor($withinWindowId, 'resolved');
        self::assertCount(2, $resolutionEvents, 'Original and later resolution events must both remain in history.');
        self::assertSame((int)$resolutionEvents[1]['id'], (int)$resolved['resolution_audit_id']);
        self::assertSame(1, count($this->auditsFor($withinWindowId, 'reopened')));

        $expiredId = $this->createResolvedComplaint($this->student['id'], 8);
        $expired = $this->pageRequest('student', $this->student['id'], 'complaints.php', [], [
            'reopen_complaint' => '1', 'complaint_id' => (string)$expiredId, 'explanation' => 'Synthetic late reopening attempt.',
        ]);
        self::assertFalse($expired['success']);
        self::assertSame('Seven-day reopening window has expired.', $expired['message']);
        self::assertSame('Resolved', $this->complaint($expiredId)['status']);
        self::assertSame([], $this->auditsFor($expiredId, 'reopened'));
    }

    private function assertIdentity(): void
    {
        $row = self::$db->query('SELECT DATABASE(),CURRENT_USER()')->fetch_row();
        self::assertSame('hostel_test', $row[0] ?? null);
        self::assertSame('hostel_test_user@127.0.0.1', $row[1] ?? null);
    }

    private function createStudent(string $kind): array
    {
        $regNo = 'QACOMPLAINT-' . $this->runId . '-' . $kind;
        $email = 'qa-complaint-' . $this->runId . '-' . $kind . '@example.invalid';
        $first = 'Synthetic'; $middle = 'QA'; $last = 'Escalation Student';
        $hash = password_hash('synthetic-test-' . $this->runId, PASSWORD_DEFAULT);
        $stmt = self::$db->prepare('INSERT INTO userregistration (regNo,firstName,middleName,lastName,email,password) VALUES (?,?,?,?,?,?)');
        $stmt->bind_param('ssssss', $regNo, $first, $middle, $last, $email, $hash);
        $stmt->execute(); $id = (int)self::$db->insert_id; $stmt->close();
        return ['id' => $id, 'reg_no' => $regNo, 'email' => $email];
    }

    private function createAdmin(): array
    {
        $username = 'qa-complaint-admin-' . $this->runId;
        $email = $username . '@example.invalid'; $updated = date('Y-m-d');
        $hash = password_hash('synthetic-admin-' . $this->runId, PASSWORD_DEFAULT);
        $stmt = self::$db->prepare('INSERT INTO admin (username,email,password,updation_date) VALUES (?,?,?,?)');
        $stmt->bind_param('ssss', $username, $email, $hash, $updated);
        $stmt->execute(); $id = (int)self::$db->insert_id; $stmt->close();
        return ['id' => $id, 'username' => $username];
    }

    private function createStaff(string $role): array
    {
        $username = 'qa-complaint-' . $role . '-' . $this->runId;
        $hash = password_hash('synthetic-staff-' . $this->runId, PASSWORD_DEFAULT);
        $stmt = self::$db->prepare('INSERT INTO hostel_complaint_staff (username,password_hash,role,is_active) VALUES (?,?,?,1)');
        $stmt->bind_param('sss', $username, $hash, $role);
        $stmt->execute(); $id = (int)self::$db->insert_id; $stmt->close();
        return ['id' => $id, 'username' => $username, 'role' => $role];
    }

    private function createComplaint(int $studentId, string $assignedRole, string $deadline): int
    {
        $deadlineSql = match ($deadline) {
            'past' => 'DATE_SUB(NOW(), INTERVAL 10 MINUTE)',
            'future' => 'DATE_ADD(NOW(), INTERVAL 30 MINUTE)',
            default => throw new InvalidArgumentException('Unsupported synthetic deadline.'),
        };
        $name = 'Synthetic QA Escalation Student';
        $subject = 'Synthetic QA escalation ' . $this->runId . ' ' . bin2hex(random_bytes(3));
        $description = 'Synthetic details for complaint escalation integration testing.';
        $sql = "INSERT INTO hostel_complaints (student_id,student_name,category,subject,description,status,assigned_role,response_due_at) VALUES (?,?, 'Maintenance', ?, ?, 'Open', ?, {$deadlineSql})";
        $stmt = self::$db->prepare($sql);
        $stmt->bind_param('issss', $studentId, $name, $subject, $description, $assignedRole);
        $stmt->execute(); $id = (int)self::$db->insert_id; $stmt->close();
        return $id;
    }

    private function createResolvedComplaint(int $studentId, int $ageDays): int
    {
        $name = 'Synthetic QA Escalation Student';
        $subject = 'Synthetic QA reopening ' . $this->runId . ' ' . bin2hex(random_bytes(3));
        $description = 'Synthetic details for reopening integration testing.';
        $stmt = self::$db->prepare("INSERT INTO hostel_complaints (student_id,student_name,category,subject,description,status,assigned_role,response_due_at) VALUES (?,?, 'Maintenance', ?, ?, 'Resolved', 'admin', DATE_SUB(NOW(),INTERVAL 10 MINUTE))");
        $stmt->bind_param('isss', $studentId, $name, $subject, $description);
        $stmt->execute(); $id = (int)self::$db->insert_id; $stmt->close();
        $response = 'Synthetic initial resolution.'; $adminId = (int)($this->admin['id'] ?? 0);
        $event = self::$db->prepare("INSERT INTO hostel_complaint_updates (complaint_id,status,response,admin_id,actor_role,actor_id,action,changed_at) VALUES (?,'Resolved',?,?,'admin',?,'resolved',DATE_SUB(NOW(),INTERVAL ? DAY))");
        $event->bind_param('isiii', $id, $response, $adminId, $adminId, $ageDays);
        $event->execute(); $resolutionId = (int)self::$db->insert_id; $event->close();
        $stamp = self::$db->prepare('SELECT changed_at FROM hostel_complaint_updates WHERE id=? AND complaint_id=?');
        $stamp->bind_param('ii', $resolutionId, $id); $stamp->execute();
        $resolvedAt = (string)$stamp->get_result()->fetch_assoc()['changed_at']; $stamp->close();
        $update = self::$db->prepare('UPDATE hostel_complaints SET resolved_at=?,resolution_audit_id=? WHERE id=? AND student_id=?');
        $update->bind_param('siii', $resolvedAt, $resolutionId, $id, $studentId); $update->execute(); $update->close();
        return $id;
    }

    private function pageRequest(string $role, int $principalId, string $page, array $get, array $post): array
    {
        return $this->request(['role'=>$role,'principal_id'=>$principalId,'page'=>$page,'get'=>$get,'post'=>$post]);
    }

    private function workflowRequest(string $role, int $principalId, int $complaintId, string $category, string $explanation): array
    {
        return $this->request([
            'mode'=>'staff_escalation','role'=>$role,'principal_id'=>$principalId,'page'=>'',
            'get'=>['complaint_id'=>$complaintId],
            'post'=>['reason_category'=>$category,'explanation'=>$explanation],
        ]);
    }

    private function request(array $fields): array
    {
        $csrf = bin2hex(random_bytes(32));
        $payload = $fields + ['session_id'=>'QACOMPLAINT' . bin2hex(random_bytes(16)),'csrf'=>$csrf];
        $payload['post'] = ($payload['post'] ?? []) + ['csrf'=>$csrf];
        $runner = __DIR__ . '/run_complaint_request.php';
        $process = proc_open([PHP_BINARY,$runner],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
        if (!is_resource($process)) throw new RuntimeException('Could not start isolated complaint request.');
        fwrite($pipes[0],json_encode($payload,JSON_THROW_ON_ERROR)); fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) throw new RuntimeException('Complaint request harness failed with exit code ' . $exitCode . '.');
        $result = json_decode((string)$stdout,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($result) || !isset($result['success'],$result['message'],$result['database'],$result['current_user'])) {
            throw new RuntimeException('Complaint request harness returned an invalid result.');
        }
        self::assertSame('hostel_test',$result['database']);
        self::assertSame('hostel_test_user@127.0.0.1',$result['current_user']);
        return ['success'=>(bool)$result['success'],'message'=>(string)$result['message']];
    }

    private function complaint(int $id): array
    {
        $stmt = self::$db->prepare('SELECT id,student_id,status,assigned_role,response_due_at,(response_due_at>NOW()) AS deadline_is_future,resolved_at,resolution_audit_id FROM hostel_complaints WHERE id=?');
        $stmt->bind_param('i',$id); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$row) throw new RuntimeException('Synthetic complaint fixture was not found.');
        return $row;
    }

    private function auditsFor(int $id, string $action): array
    {
        $stmt = self::$db->prepare('SELECT id,status,response,admin_id,actor_role,actor_id,action,source_role,destination_role,explanation,changed_at FROM hostel_complaint_updates WHERE complaint_id=? AND action=? ORDER BY id');
        $stmt->bind_param('is',$id,$action); $stmt->execute(); $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        return $rows;
    }

    private function auditFor(int $id, string $action): array
    {
        $rows = $this->auditsFor($id,$action);
        if (!$rows) throw new RuntimeException('Expected synthetic audit event was not recorded.');
        return $rows[count($rows)-1];
    }

    private function hasStudentUpdateNotification(int $complaintId, int $studentId): bool
    {
        $stmt = self::$db->prepare("SELECT COUNT(*) FROM student_notifications n JOIN hostel_complaint_updates u ON u.id=n.complaint_update_id WHERE n.recipient_role='student' AND n.notification_type='complaint_update' AND n.student_id=? AND u.complaint_id=? AND u.action IN ('escalation','reopened','response','resolved')");
        $stmt->bind_param('ii',$studentId,$complaintId); $stmt->execute(); $found = (int)$stmt->get_result()->fetch_row()[0] > 0; $stmt->close();
        return $found;
    }

    private function hasStaffNotification(int $complaintId, string $role, int $staffId): bool
    {
        $stmt = self::$db->prepare("SELECT COUNT(*) FROM student_notifications WHERE recipient_role=? AND staff_id=? AND notification_type='complaint_escalation' AND complaint_id=?");
        $stmt->bind_param('sii',$role,$staffId,$complaintId); $stmt->execute(); $found = (int)$stmt->get_result()->fetch_row()[0] > 0; $stmt->close();
        return $found;
    }

    private function hasAdminComplaintNotification(int $complaintId): bool
    {
        $stmt = self::$db->prepare("SELECT COUNT(*) FROM student_notifications WHERE recipient_role='admin' AND notification_type='admin_complaint' AND complaint_id=?");
        $stmt->bind_param('i',$complaintId); $stmt->execute(); $found = (int)$stmt->get_result()->fetch_row()[0] > 0; $stmt->close();
        return $found;
    }

    private function tokenCounts(): array
    {
        $pattern = '%' . $this->runId . '%';
        $counts = [];
        foreach ([
            'complaints'=>['SELECT COUNT(*) FROM hostel_complaints WHERE subject LIKE ?'],
            'students'=>['SELECT COUNT(*) FROM userregistration WHERE regNo LIKE ? OR email LIKE ?'],
            'admins'=>['SELECT COUNT(*) FROM admin WHERE username LIKE ? OR email LIKE ?'],
            'staff'=>['SELECT COUNT(*) FROM hostel_complaint_staff WHERE username LIKE ?'],
        ] as $key=>$definition) {
            $stmt = self::$db->prepare($definition[0]);
            if ($key === 'complaints' || $key === 'staff') $stmt->bind_param('s',$pattern);
            else $stmt->bind_param('ss',$pattern,$pattern);
            $stmt->execute(); $counts[$key] = (int)$stmt->get_result()->fetch_row()[0]; $stmt->close();
        }
        return $counts;
    }
}
