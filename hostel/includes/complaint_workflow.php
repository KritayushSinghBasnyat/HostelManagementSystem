<?php
declare(strict_types=1);

require_once __DIR__ . '/feature_security.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/password_security.php';

const HOSTEL_COMPLAINT_STAFF_ROLES = ['chief_warden', 'principal'];

function hostel_complaint_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function hostel_complaint_is_staff_role(string $role): bool
{
    return in_array($role, HOSTEL_COMPLAINT_STAFF_ROLES, true);
}

function hostel_complaint_assert_database(mysqli $db): void
{
    $result = $db->query('SELECT DATABASE()');
    if (!$result) {
        throw new RuntimeException('Unable to verify the application database.');
    }
    $row = $result->fetch_row();
    $result->free();
    if (!$row || $row[0] !== 'hostel') {
        throw new RuntimeException('Complaint workflow requires the hostel database.');
    }
}

function hostel_complaint_deadline_minutes(mysqli $db): int
{
    $stmt = $db->prepare('SELECT deadline_minutes FROM hostel_complaint_settings WHERE id = 1');
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $minutes = (int)($row['deadline_minutes'] ?? 0);
    if ($minutes < 1 || $minutes > 5760) {
        throw new RuntimeException('Complaint deadline configuration is invalid.');
    }
    return $minutes;
}

function hostel_complaint_db_now(mysqli $db): string
{
    $result = $db->query('SELECT NOW() AS event_time');
    if (!$result) {
        throw new RuntimeException('Unable to read the database timestamp.');
    }
    $row = $result->fetch_assoc();
    $result->free();
    if (!$row || !is_string($row['event_time'] ?? null)) {
        throw new RuntimeException('The database timestamp is unavailable.');
    }
    return $row['event_time'];
}

function hostel_complaint_execute(mysqli_stmt $stmt, string $failureMessage): void
{
    if (!$stmt->execute()) {
        throw new RuntimeException($failureMessage);
    }
}

function hostel_complaint_input_string($value, string $field): string
{
    if (!is_string($value)) {
        throw new InvalidArgumentException($field . ' must be text.');
    }
    return $value;
}

function hostel_complaint_text_length(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $length = preg_match_all('/./us', $value, $matches);
    if ($length === false) {
        throw new InvalidArgumentException('Complaint text must be valid UTF-8.');
    }
    return $length;
}

function hostel_complaint_submission_error(string $category, string $subject, string $description): ?string
{
    if (!in_array($category, ['Maintenance','Cleanliness','Food','Facilities','Staff','Safety','Other'], true)) {
        return 'Choose a valid complaint category.';
    }

    $subjectLength = hostel_complaint_text_length(trim($subject));
    if ($subjectLength < 4 || $subjectLength > 200) {
        return 'Subject must be between 4 and 200 characters.';
    }

    $descriptionLength = hostel_complaint_text_length(trim($description));
    if ($descriptionLength < 10 || $descriptionLength > 8000) {
        return 'Description must contain 10 to 8,000 characters.';
    }

    return null;
}

function hostel_complaint_next_role(string $role): ?string
{
    return match ($role) {
        'admin' => 'chief_warden',
        'chief_warden' => 'principal',
        default => null,
    };
}

function hostel_complaint_escalation_eligibility(array $complaint, string $actorRole): array
{
    $status = (string)($complaint['workflow_status'] ?? $complaint['status'] ?? '');
    $assignedRole = (string)($complaint['assigned_role'] ?? '');
    $overdue = (int)($complaint['is_overdue'] ?? 0) === 1;

    if (!in_array($status, ['Open', 'In Progress'], true)) {
        return ['eligible' => false, 'destination' => null, 'message' => 'Only open or in-progress complaints may be escalated.'];
    }
    if (!$overdue) {
        return ['eligible' => false, 'destination' => null, 'message' => 'The complaint deadline has not passed yet.'];
    }

    $destination = hostel_complaint_next_role($assignedRole);
    if ($destination === null) {
        $message = $assignedRole === 'principal'
            ? 'The Principal is the final escalation level; no further escalation is available.'
            : 'No valid next escalation authority is configured for this complaint.';
        return ['eligible' => false, 'destination' => null, 'message' => $message];
    }
    if (!in_array($actorRole, ['student', 'admin', 'chief_warden'], true)
        || ($actorRole !== 'student' && $actorRole !== $assignedRole)) {
        return ['eligible' => false, 'destination' => null, 'message' => 'Escalation is not authorized at this stage.'];
    }

    $buttonLabel = $destination === 'chief_warden'
        ? 'Escalate to Chief Warden'
        : 'Escalate to Principal';
    return ['eligible' => true, 'destination' => $destination, 'button_label' => $buttonLabel, 'message' => ''];
}

function hostel_complaint_staff_escalation_categories(): array
{
    return [
        'requires_principal_approval' => "Requires Principal's approval",
        'beyond_chief_warden_authority' => "Beyond the Chief Warden's authority",
        'affects_multiple_residents' => 'Affects multiple residents',
        'other' => 'Other',
    ];
}

function hostel_complaint_staff_escalation_audit_explanation(string $reasonCategory, string $explanation): string
{
    $explanation = trim($explanation);
    if ($explanation === '' || hostel_complaint_text_length($explanation) > 4000) {
        throw new InvalidArgumentException('A valid escalation explanation is required.');
    }
    $categories = hostel_complaint_staff_escalation_categories();
    if ($reasonCategory !== '' && !isset($categories[$reasonCategory])) {
        throw new InvalidArgumentException('Choose a valid escalation reason category.');
    }
    return ($reasonCategory === '' ? '' : 'Reason category: ' . $categories[$reasonCategory] . "\n\n")
        . 'Explanation: ' . $explanation;
}

function hostel_complaint_staff_escalation_error(array $complaint, string $actorRole, string $explanation): ?string
{
    if ($actorRole !== 'chief_warden') {
        return 'Only the Chief Warden can use this escalation action.';
    }
    if ((string)($complaint['assigned_role'] ?? '') !== 'chief_warden') {
        return 'Complaint is not assigned to the Chief Warden.';
    }
    if (!in_array((string)($complaint['status'] ?? ''), ['Open', 'In Progress'], true)) {
        return 'Only open or in-progress complaints may be escalated.';
    }
    $explanation = trim($explanation);
    if ($explanation === '' || hostel_complaint_text_length($explanation) > 4000) {
        return 'A valid escalation explanation is required.';
    }
    return null;
}

function hostel_complaint_escalation_destination(
    string $assignedRole,
    string $status,
    bool $overdue,
    string $actorRole
): string {
    $eligibility = hostel_complaint_escalation_eligibility([
        'assigned_role' => $assignedRole,
        'status' => $status,
        'is_overdue' => $overdue ? 1 : 0,
    ], $actorRole);
    if (!$eligibility['eligible']) {
        throw new RuntimeException((string)$eligibility['message']);
    }
    return (string)$eligibility['destination'];
}

function hostel_complaint_add_audit(
    mysqli $db,
    int $complaintId,
    string $status,
    ?string $response,
    ?int $adminId,
    string $actorRole,
    ?int $actorId,
    string $action,
    ?string $sourceRole = null,
    ?string $destinationRole = null,
    ?string $explanation = null,
    ?string $eventTime = null
): int {
    $stmt = $db->prepare(
        'INSERT INTO hostel_complaint_updates
            (complaint_id,status,response,admin_id,actor_role,actor_id,action,
             source_role,destination_role,explanation,changed_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,COALESCE(?,NOW()))'
    );
    $stmt->bind_param(
        'issisisssss',
        $complaintId,
        $status,
        $response,
        $adminId,
        $actorRole,
        $actorId,
        $action,
        $sourceRole,
        $destinationRole,
        $explanation,
        $eventTime
    );
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Complaint audit event could not be recorded.');
    }
    $id = (int)$db->insert_id;
    $stmt->close();
    if ($id < 1) {
        throw new RuntimeException('Complaint audit event did not receive an ID.');
    }
    return $id;
}

function hostel_complaint_notify_staff(mysqli $db, string $role, int $complaintId): int
{
    if (!in_array($role, HOSTEL_COMPLAINT_STAFF_ROLES, true)) {
        throw new InvalidArgumentException('Invalid complaint staff role.');
    }
    $active = $db->prepare('SELECT id FROM hostel_complaint_staff WHERE role=? AND is_active=1 FOR UPDATE');
    $active->bind_param('s', $role);
    if (!$active->execute()) {
        $active->close();
        throw new RuntimeException('Could not verify active complaint authorities.');
    }
    $activeRows = $active->get_result()->fetch_all(MYSQLI_ASSOC);
    $active->close();
    $expectedRecipients = count($activeRows);
    if ($expectedRecipients === 0) {
        throw new RuntimeException('No active account exists for the destination authority.');
    }

    $type = 'complaint_escalation';
    $stmt = $db->prepare(
        'INSERT INTO student_notifications (recipient_role,staff_id,notification_type,complaint_id)
         SELECT ?,id,?,? FROM hostel_complaint_staff WHERE role=? AND is_active=1'
    );
    $stmt->bind_param('ssis', $role, $type, $complaintId, $role);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Complaint authority notifications could not be created.');
    }
    $inserted = $stmt->affected_rows;
    $stmt->close();
    if ($inserted !== $expectedRecipients) {
        throw new RuntimeException('Not all active complaint authorities received a notification.');
    }
    return $inserted;
}

function hostel_complaint_record_notification(
    mysqli $db,
    string $recipientRole,
    string $notificationType,
    ?int $studentId,
    int $entityId
): void {
    if ($recipientRole === 'student' && $notificationType === 'complaint_update' && $studentId !== null) {
        $stmt = $db->prepare("SELECT COUNT(*) AS total FROM student_notifications
            WHERE recipient_role='student' AND student_id=? AND notification_type='complaint_update' AND complaint_update_id=?");
        $stmt->bind_param('ii', $studentId, $entityId);
    } elseif ($recipientRole === 'admin' && $notificationType === 'admin_complaint' && $studentId === null) {
        $stmt = $db->prepare("SELECT COUNT(*) AS total FROM student_notifications
            WHERE recipient_role='admin' AND notification_type='admin_complaint' AND complaint_id=?");
        $stmt->bind_param('i', $entityId);
    } else {
        throw new InvalidArgumentException('Invalid complaint notification scope.');
    }
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Complaint notification could not be checked.');
    }
    $before = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0);
    $stmt->close();

    hostel_record_notification($db, $recipientRole, $notificationType, $studentId, $entityId);

    if ($recipientRole === 'student') {
        $stmt = $db->prepare("SELECT COUNT(*) AS total FROM student_notifications
            WHERE recipient_role='student' AND student_id=? AND notification_type='complaint_update' AND complaint_update_id=?");
        $stmt->bind_param('ii', $studentId, $entityId);
    } else {
        $stmt = $db->prepare("SELECT COUNT(*) AS total FROM student_notifications
            WHERE recipient_role='admin' AND notification_type='admin_complaint' AND complaint_id=?");
        $stmt->bind_param('i', $entityId);
    }
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Complaint notification could not be verified.');
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((int)($row['total'] ?? 0) <= $before) {
        throw new RuntimeException('Required complaint notification was not created.');
    }
}

function hostel_complaint_staff_login(mysqli $db, string $username, string $password, ?string $requiredRole = null): bool
{
    hostel_complaint_assert_database($db);
    if ($requiredRole !== null && !hostel_complaint_is_staff_role($requiredRole)) {
        return false;
    }
    if ($username === '' || strlen($username) > 100 || $password === '' || strlen($password) > 4096) {
        return false;
    }
    $stmt = $db->prepare(
        'SELECT id,username,password_hash,role FROM hostel_complaint_staff
         WHERE username=? AND is_active=1 AND (? IS NULL OR role=?) LIMIT 1'
    );
    $stmt->bind_param('sss', $username, $requiredRole, $requiredRole);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$account || !hostel_complaint_is_staff_role((string)$account['role'])
        || !password_verify($password, (string)$account['password_hash'])) {
        return false;
    }
    if (password_needs_rehash((string)$account['password_hash'], hostel_password_algorithm())) {
        $hash = hostel_password_hash($password);
        $id = (int)$account['id'];
        $update = $db->prepare('UPDATE hostel_complaint_staff SET password_hash=? WHERE id=? AND is_active=1');
        $update->bind_param('si', $hash, $id);
        hostel_complaint_execute($update, 'Staff password could not be refreshed.');
        $update->close();
    }
    hostel_complaint_start_session();
    // A valid authority login replaces any student/admin identity in this browser session.
    // Clear all prior session values before rotating the session ID so roles cannot mix.
    $_SESSION = [];
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Secure staff session could not be established.');
    }
    $_SESSION['complaint_staff_id'] = (int)$account['id'];
    $_SESSION['complaint_staff_role'] = (string)$account['role'];
    return true;
}

function hostel_complaint_require_staff(mysqli $db): array
{
    hostel_complaint_assert_database($db);
    if (isset($_SESSION['id']) || isset($_SESSION['role'])) {
        throw new RuntimeException('Staff session cannot be combined with a student or administrator session.');
    }
    $id = filter_var($_SESSION['complaint_staff_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        throw new RuntimeException('Staff authentication is required.');
    }
    $stmt = $db->prepare('SELECT id,username,role FROM hostel_complaint_staff WHERE id=? AND is_active=1 LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $staff = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$staff || !hostel_complaint_is_staff_role((string)$staff['role'])
        || ($_SESSION['complaint_staff_role'] ?? '') !== $staff['role']) {
        throw new RuntimeException('Staff authorization failed.');
    }
    return ['id' => (int)$staff['id'], 'username' => (string)$staff['username'], 'role' => (string)$staff['role']];
}

function hostel_complaint_current_authority(mysqli $db): array
{
    hostel_complaint_assert_database($db);
    if (($_SESSION['role'] ?? '') === 'admin') {
        return ['id' => hostel_require_admin($db), 'role' => 'admin'];
    }
    $staff = hostel_complaint_require_staff($db);
    return ['id' => $staff['id'], 'role' => $staff['role']];
}

function hostel_complaint_submit(mysqli $db, string $studentName, ?int $roomNo,
    string $category, string $subject, string $description): int
{
    hostel_complaint_assert_database($db);
    $studentId = hostel_require_student($db);
    $studentName = trim($studentName); $subject = trim($subject); $description = trim($description);
    if ($studentName === '' || hostel_complaint_text_length($studentName) > 511) {
        throw new InvalidArgumentException('Student name is invalid.');
    }
    $validationError = hostel_complaint_submission_error($category, $subject, $description);
    if ($validationError !== null) {
        throw new InvalidArgumentException($validationError);
    }
    $db->begin_transaction();
    try {
        $minutes = hostel_complaint_deadline_minutes($db);
        $stmt = $db->prepare("INSERT INTO hostel_complaints
            (student_id,student_name,room_no,category,subject,description,status,assigned_role,response_due_at)
            VALUES (?,?,?,?,?,?,'Open','admin',DATE_ADD(NOW(),INTERVAL ? MINUTE))");
        $stmt->bind_param('isisssi', $studentId, $studentName, $roomNo, $category, $subject, $description, $minutes);
        hostel_complaint_execute($stmt, 'Complaint could not be submitted.'); $id = (int)$db->insert_id; $stmt->close();
        hostel_complaint_add_audit($db,$id,'Open',$description,null,'student',$studentId,'submission');
        hostel_complaint_record_notification($db,'admin','admin_complaint',null,$id);
        $db->commit();
        return $id;
    } catch (Throwable $e) { $db->rollback(); throw $e; }
}

function hostel_complaint_escalate_locked(mysqli $db, int $id, string $actorRole,
    int $actorId, ?int $adminId, string $reason): void
{
    $reason = trim($reason);
    if ($reason === '' || strlen($reason) > 4000) throw new InvalidArgumentException('A valid escalation explanation is required.');
    if ($actorRole === 'student') {
        if (hostel_require_student($db) !== $actorId) throw new RuntimeException('Student escalation authorization failed.');
    } else {
        $authenticated = hostel_complaint_current_authority($db);
        if ($authenticated['role'] !== $actorRole || $authenticated['id'] !== $actorId) {
            throw new RuntimeException('Authority escalation authorization failed.');
        }
    }
    $stmt = $db->prepare("SELECT student_id,status,assigned_role,response_due_at,
        (response_due_at IS NOT NULL AND response_due_at<=NOW()) AS overdue
        FROM hostel_complaints WHERE id=? FOR UPDATE");
    $stmt->bind_param('i',$id); $stmt->execute(); $c=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$c) {
        throw new RuntimeException('Complaint is not eligible for escalation.');
    }
    $source=(string)$c['assigned_role'];
    $destination=hostel_complaint_escalation_destination(
        $source,
        (string)$c['status'],
        (int)$c['overdue'] === 1,
        $actorRole
    );
    $minutes=hostel_complaint_deadline_minutes($db);
    $u=$db->prepare("UPDATE hostel_complaints SET assigned_role=?,response_due_at=DATE_ADD(NOW(),INTERVAL ? MINUTE)
        WHERE id=? AND assigned_role=? AND status IN ('Open','In Progress') AND response_due_at<=NOW()");
    $u->bind_param('siis',$destination,$minutes,$id,$source);
    try { hostel_complaint_execute($u, 'Complaint escalation update failed.'); }
    catch (Throwable $error) { $u->close(); throw $error; }
    if($u->affected_rows!==1){$u->close();throw new RuntimeException('Complaint changed concurrently.');}$u->close();
    $audit=hostel_complaint_add_audit($db,$id,(string)$c['status'],null,$adminId,$actorRole,$actorId,'escalation',$source,$destination,$reason);
    hostel_complaint_notify_staff($db,$destination,$id);
    hostel_complaint_record_notification($db,'student','complaint_update',(int)$c['student_id'],$audit);
}

function hostel_complaint_escalate_as_authority(mysqli $db,int $complaintId,string $reason): void
{
    $a=hostel_complaint_current_authority($db); $adminId=$a['role']==='admin'?$a['id']:null;
    $db->begin_transaction(); try { hostel_complaint_escalate_locked($db,$complaintId,$a['role'],$a['id'],$adminId,$reason);$db->commit(); }
    catch(Throwable $e){$db->rollback();throw $e;}
}

function hostel_complaint_escalate_to_principal_as_chief_warden(
    mysqli $db,
    int $complaintId,
    string $reasonCategory,
    string $explanation
): void {
    $authority = hostel_complaint_current_authority($db);
    if ($authority['role'] !== 'chief_warden') {
        throw new RuntimeException('Only the Chief Warden can use this escalation action.');
    }
    $auditExplanation = hostel_complaint_staff_escalation_audit_explanation($reasonCategory, $explanation);

    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT student_id,status,assigned_role FROM hostel_complaints WHERE id=? FOR UPDATE');
        $stmt->bind_param('i', $complaintId);
        $stmt->execute();
        $complaint = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$complaint) {
            throw new RuntimeException('Complaint is not assigned to the Chief Warden.');
        }
        $validationError = hostel_complaint_staff_escalation_error($complaint, $authority['role'], $explanation);
        if ($validationError !== null) {
            throw new RuntimeException($validationError);
        }

        $minutes = hostel_complaint_deadline_minutes($db);
        $update = $db->prepare("UPDATE hostel_complaints
            SET assigned_role='principal',response_due_at=DATE_ADD(NOW(),INTERVAL ? MINUTE)
            WHERE id=? AND assigned_role='chief_warden' AND status IN ('Open','In Progress')");
        $update->bind_param('ii', $minutes, $complaintId);
        hostel_complaint_execute($update, 'Complaint escalation update failed.');
        if ($update->affected_rows !== 1) {
            $update->close();
            throw new RuntimeException('Complaint changed concurrently. Refresh and try again.');
        }
        $update->close();

        $auditId = hostel_complaint_add_audit(
            $db,
            $complaintId,
            (string)$complaint['status'],
            null,
            null,
            'chief_warden',
            (int)$authority['id'],
            'escalation',
            'chief_warden',
            'principal',
            $auditExplanation
        );
        hostel_complaint_notify_staff($db, 'principal', $complaintId);
        hostel_complaint_record_notification($db, 'student', 'complaint_update', (int)$complaint['student_id'], $auditId);
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function hostel_complaint_request_student_escalation(mysqli $db,int $complaintId,string $reason): void
{
    $studentId=hostel_require_student($db);$db->begin_transaction();
    try{$s=$db->prepare('SELECT student_id FROM hostel_complaints WHERE id=? FOR UPDATE');$s->bind_param('i',$complaintId);$s->execute();$c=$s->get_result()->fetch_assoc();$s->close();
        if(!$c||(int)$c['student_id']!==$studentId)throw new RuntimeException('Complaint not found for this student.');
        hostel_complaint_escalate_locked($db,$complaintId,'student',$studentId,null,$reason);$db->commit();}
    catch(Throwable $e){$db->rollback();throw $e;}
}

function hostel_complaint_update_as_authority(mysqli $db,int $id,string $status,string $response): void
{
    $a=hostel_complaint_current_authority($db);$response=trim($response);
    if(strlen($response)>8000||!in_array($status,['Open','In Progress','Resolved','Closed'],true))throw new InvalidArgumentException('Response or status is invalid.');
    $db->begin_transaction();try{
        $s=$db->prepare('SELECT student_id,status,assigned_role,admin_response FROM hostel_complaints WHERE id=? FOR UPDATE');$s->bind_param('i',$id);$s->execute();$c=$s->get_result()->fetch_assoc();$s->close();
        if(!$c||$c['assigned_role']!==$a['role']||!in_array($c['status'],['Open','In Progress'],true))throw new RuntimeException('Complaint is not assigned to this authority.');
        $adminId=$a['role']==='admin'?$a['id']:null;$old=(string)$c['status'];$statusChanged=$status!==$old;$notifyId=0;
        $responseChanged=$response!==''&&$response!==trim((string)($c['admin_response']??''));
        if($status==='Resolved'&&$response==='')throw new InvalidArgumentException('A resolution note is required.');
        if(!$statusChanged&&!$responseChanged)throw new InvalidArgumentException('Provide a new response or change the complaint status.');
        if($status==='Resolved'&&$old!=='Resolved'){
            $time=hostel_complaint_db_now($db);
            $notifyId=hostel_complaint_add_audit($db,$id,'Resolved',$response,$adminId,$a['role'],$a['id'],'response',null,null,null,$time);
            $resolutionId=hostel_complaint_add_audit($db,$id,'Resolved',null,$adminId,$a['role'],$a['id'],'resolved',null,null,null,$time);
            if($notifyId===0)$notifyId=$resolutionId;
            $u=$db->prepare("UPDATE hostel_complaints SET status=?,admin_response=CASE WHEN ?='' THEN admin_response ELSE ? END,updated_by=?,resolved_at=?,resolution_audit_id=? WHERE id=?");
            $u->bind_param('sssisii',$status,$response,$response,$adminId,$time,$resolutionId,$id);hostel_complaint_execute($u,'Resolution update failed.');$u->close();
        }else{
            $u=$db->prepare("UPDATE hostel_complaints SET status=?,admin_response=CASE WHEN ?='' THEN admin_response ELSE ? END,updated_by=? WHERE id=?");$u->bind_param('sssii',$status,$response,$response,$adminId,$id);hostel_complaint_execute($u,'Complaint update failed.');$u->close();
            if($responseChanged)$notifyId=hostel_complaint_add_audit($db,$id,$status,$response,$adminId,$a['role'],$a['id'],'response');
            if($statusChanged){$statusAuditId=hostel_complaint_add_audit($db,$id,$status,null,$adminId,$a['role'],$a['id'],'status_change');if($notifyId===0)$notifyId=$statusAuditId;}
        }
        hostel_complaint_record_notification($db,'student','complaint_update',(int)$c['student_id'],$notifyId);
        $db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
}

function hostel_complaint_reopen(mysqli $db,int $id,string $explanation): void
{
    $studentId=hostel_require_student($db);$explanation=trim($explanation);if($explanation===''||strlen($explanation)>4000)throw new InvalidArgumentException('A valid reopening explanation is required.');
    $db->begin_transaction();try{
        $s=$db->prepare('SELECT student_id,status,assigned_role,resolved_at,resolution_audit_id FROM hostel_complaints WHERE id=? FOR UPDATE');$s->bind_param('i',$id);$s->execute();$c=$s->get_result()->fetch_assoc();$s->close();
        if(!$c||(int)$c['student_id']!==$studentId)throw new RuntimeException('Complaint not found for this student.');
        if($c['status']!=='Resolved'||$c['resolved_at']===null||$c['resolution_audit_id']===null)throw new RuntimeException('No reliable linked resolution is available.');
        $rid=(int)$c['resolution_audit_id'];
        $latest=$db->prepare("SELECT u.id,u.changed_at,(u.changed_at=c.resolved_at) AS timestamp_matches,
                (NOW()<=DATE_ADD(u.changed_at,INTERVAL 7 DAY)) AS in_window
            FROM hostel_complaint_updates u
            INNER JOIN hostel_complaints c ON c.id=u.complaint_id
            WHERE u.complaint_id=? AND u.status='Resolved' AND u.action='resolved'
              AND u.actor_role IN ('admin','chief_warden','principal') AND u.actor_id IS NOT NULL
            ORDER BY u.changed_at DESC,u.id DESC LIMIT 1 FOR UPDATE");
        $latest->bind_param('i',$id);$latest->execute();$event=$latest->get_result()->fetch_assoc();$latest->close();
        if(!$event||(int)$event['id']!==$rid)throw new RuntimeException('Stored resolution link is stale or invalid.');
        if((int)$event['timestamp_matches']!==1)throw new RuntimeException('Stored resolution timestamp does not match its audit event.');
        if((int)$event['in_window']!==1)throw new RuntimeException('Seven-day reopening window has expired.');
        $minutes=hostel_complaint_deadline_minutes($db);$u=$db->prepare("UPDATE hostel_complaints SET status='Open',response_due_at=DATE_ADD(NOW(),INTERVAL ? MINUTE) WHERE id=? AND status='Resolved' AND resolution_audit_id=?");$u->bind_param('iii',$minutes,$id,$rid);hostel_complaint_execute($u,'Complaint reopening update failed.');
        if($u->affected_rows!==1){$u->close();throw new RuntimeException('Complaint changed concurrently.');}$u->close();
        $role=(string)$c['assigned_role'];$audit=hostel_complaint_add_audit($db,$id,'Open',null,null,'student',$studentId,'reopened',$role,$role,$explanation);
        if($role==='admin')hostel_complaint_record_notification($db,'admin','admin_complaint',null,$id);else hostel_complaint_notify_staff($db,$role,$id);
        hostel_complaint_record_notification($db,'student','complaint_update',$studentId,$audit);$db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
}

function hostel_complaint_actor_label(array $event): string
{
    foreach (['staff_name', 'admin_name'] as $field) {
        $name = trim((string)($event[$field] ?? ''));
        if ($name !== '') {
            return $name;
        }
    }

    $role = (string)($event['actor_role'] ?? '');
    $actorId = filter_var($event['actor_id'] ?? null, FILTER_VALIDATE_INT);
    $label = match ($role) {
        'student' => 'Student',
        'admin' => 'Administrator',
        'chief_warden' => 'Chief Warden',
        'principal' => 'Principal',
        default => 'Unknown actor',
    };
    return $actorId && $actorId > 0 ? $label . ' (account #' . $actorId . ')' : $label;
}

function hostel_complaint_history(mysqli $db,int $complaintId): array
{
    $s=$db->prepare("SELECT u.*,CONCAT(a.username, ' (Administrator)') AS admin_name,
            CASE WHEN u.actor_role IN ('chief_warden','principal') THEN CONCAT(cs.username, ' (', REPLACE(u.actor_role,'_',' '), ')') END AS staff_name
        FROM hostel_complaint_updates u LEFT JOIN admin a ON a.id=u.admin_id
        LEFT JOIN hostel_complaint_staff cs ON cs.id=u.actor_id AND u.actor_role IN ('chief_warden','principal')
        WHERE u.complaint_id=? ORDER BY u.changed_at,u.id");
    $s->bind_param('i',$complaintId);$s->execute();$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();return $rows;
}
