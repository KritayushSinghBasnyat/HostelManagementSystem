<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/feature_security.php';
require_once __DIR__ . '/includes/notifications.php';
require_once __DIR__ . '/includes/complaint_workflow.php';
hostel_complaint_start_session();

if (empty($_SESSION['complaint_staff_id'])) {
    header('Location: complaint-staff-login.php');
    exit;
}
$staff = null;
try {
    $staff = hostel_complaint_require_staff($mysqli);
} catch (Throwable $exception) {
    error_log('Complaint staff session rejected: ' . $exception->getMessage());
    unset($_SESSION['complaint_staff_id'], $_SESSION['complaint_staff_role']);
    $_SESSION['complaint_staff_notice'] = 'Your authority session is no longer active. Please sign in again.';
    session_regenerate_id(true);
    header('Location: complaint-staff-login.php');
    exit;
}
$message = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['save_complaint']) || isset($_POST['escalate_complaint']) || isset($_POST['escalate_to_principal']))) {
    if (!hostel_verify_csrf($_POST['csrf'] ?? null)) {
        $message = 'Your request expired. Refresh and try again.';
    } else {
        $complaintId = filter_var($_POST['complaint_id'] ?? null, FILTER_VALIDATE_INT);
        try {
            if (!$complaintId || $complaintId < 1) throw new InvalidArgumentException('Invalid complaint.');
            if (isset($_POST['escalate_to_principal'])) {
                hostel_complaint_escalate_to_principal_as_chief_warden(
                    $mysqli,
                    $complaintId,
                    hostel_complaint_input_string($_POST['reason_category'] ?? '', 'Reason category'),
                    hostel_complaint_input_string($_POST['explanation'] ?? '', 'Explanation')
                );
                $message = 'Complaint escalated to the Principal.';
            } elseif (isset($_POST['escalate_complaint'])) {
                hostel_complaint_escalate_as_authority($mysqli, $complaintId, hostel_complaint_input_string($_POST['explanation'] ?? '', 'Explanation'));
                $message = 'Complaint escalated to the Principal.';
            } else {
                $response = trim(hostel_complaint_input_string($_POST['response'] ?? '', 'Response'));
                if (strlen($response) > 8000) throw new InvalidArgumentException('Response is too long.');
                hostel_complaint_update_as_authority($mysqli, $complaintId, hostel_complaint_input_string($_POST['status'] ?? '', 'Status'), $response);
                $message = 'Complaint updated.';
            }
            $success = true;
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException || $exception instanceof InvalidArgumentException) $message = $exception->getMessage();
            else { error_log('Complaint staff action failed: ' . $exception->getMessage()); $message = 'Complaint action could not be completed.'; }
        }
    }
}

$unreadStmt = $mysqli->prepare("SELECT COUNT(*) AS total FROM student_notifications WHERE recipient_role=? AND staff_id=? AND notification_type='complaint_escalation' AND read_at IS NULL");
$unreadStmt->bind_param('si', $staff['role'], $staff['id']);
$unreadStmt->execute();
$unreadCount = (int)($unreadStmt->get_result()->fetch_assoc()['total'] ?? 0);
$unreadStmt->close();

$countsStmt = $mysqli->prepare("SELECT
    COALESCE(SUM(c.status='Open'),0) AS pending,
    COALESCE(SUM(c.status='In Progress'),0) AS in_progress,
    COALESCE(SUM(c.status='Resolved'),0) AS resolved,
    COALESCE(SUM(c.status IN ('Open','In Progress') AND c.response_due_at IS NOT NULL AND c.response_due_at<=NOW()),0) AS overdue,
    COALESCE(SUM(c.status IN ('Open','In Progress') AND c.resolution_audit_id IS NOT NULL AND EXISTS (
        SELECT 1 FROM hostel_complaint_updates ru
        WHERE ru.complaint_id=c.id AND ru.action='reopened' AND ru.id>c.resolution_audit_id
    )),0) AS reopened
    FROM hostel_complaints c WHERE c.assigned_role=?");
$countsStmt->bind_param('s', $staff['role']);
$countsStmt->execute();
$queueCounts = $countsStmt->get_result()->fetch_assoc() ?: [];
$countsStmt->close();

$detailId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$detail = null;
$history = [];
if ($detailId) {
    $detailStmt = $mysqli->prepare('SELECT c.*,u.regNo,u.firstName,u.middleName,u.lastName,(c.response_due_at IS NOT NULL AND c.response_due_at<=NOW()) AS is_overdue FROM hostel_complaints c JOIN userregistration u ON u.id=c.student_id WHERE c.id=? AND c.assigned_role=?');
    $detailStmt->bind_param('is', $detailId, $staff['role']);
    $detailStmt->execute();
    $detail = $detailStmt->get_result()->fetch_assoc();
    $detailStmt->close();
    if ($detail) {
        $history = hostel_complaint_history($mysqli, (int)$detail['id']);
        $seen = $mysqli->prepare("UPDATE student_notifications SET read_at=NOW() WHERE recipient_role=? AND staff_id=? AND notification_type='complaint_escalation' AND complaint_id=? AND read_at IS NULL");
        $seen->bind_param('sii', $staff['role'], $staff['id'], $detailId);
        $seen->execute();
        $markedSeen = $seen->affected_rows;
        $seen->close();
        $unreadCount = max(0, $unreadCount - $markedSeen);
    }
}

$queueStmt = $mysqli->prepare("SELECT c.id,c.student_name,c.room_no,c.category,c.subject,c.status,c.created_at,c.response_due_at,(c.response_due_at IS NOT NULL AND c.response_due_at<=NOW() AND c.status IN ('Open','In Progress')) AS is_overdue FROM hostel_complaints c WHERE c.assigned_role=? ORDER BY FIELD(c.status,'Open','In Progress','Resolved','Closed'),c.response_due_at,c.created_at");
$queueStmt->bind_param('s', $staff['role']);
$queueStmt->execute();
$queue = $queueStmt->get_result();
?>
<!doctype html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Complaint Authority Queue</title><link rel="stylesheet" href="css/bootstrap.min.css"><link rel="stylesheet" href="css/style.css"></head><body>
<div class="container-fluid" style="padding:24px"><div class="clearfix"><h2 class="pull-left">Complaint Queue — <?php echo hostel_h(ucwords(str_replace('_', ' ', $staff['role']))); ?></h2><div class="pull-right"><span class="label label-danger">Unread notifications: <?php echo $unreadCount; ?></span> <form method="post" action="complaint-staff-logout.php" style="display:inline"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>"><button class="btn btn-default">Sign out</button></form></div></div>
<?php if ($message !== ''): ?><div class="alert alert-<?php echo $success ? 'success' : 'warning'; ?>"><?php echo hostel_h($message); ?></div><?php endif; ?>
<div class="row" aria-label="Complaint counts"><div class="col-sm-2"><div class="panel panel-default"><div class="panel-body">Open / pending: <strong><?php echo (int)($queueCounts['pending'] ?? 0); ?></strong></div></div></div><div class="col-sm-2"><div class="panel panel-default"><div class="panel-body">In progress: <strong><?php echo (int)($queueCounts['in_progress'] ?? 0); ?></strong></div></div></div><div class="col-sm-2"><div class="panel panel-default"><div class="panel-body">Reopened active: <strong><?php echo (int)($queueCounts['reopened'] ?? 0); ?></strong></div></div></div><div class="col-sm-2"><div class="panel panel-default"><div class="panel-body">Resolved: <strong><?php echo (int)($queueCounts['resolved'] ?? 0); ?></strong></div></div></div><div class="col-sm-2"><div class="panel panel-default"><div class="panel-body">Overdue: <strong><?php echo (int)($queueCounts['overdue'] ?? 0); ?></strong></div></div></div></div>
<?php if ($detail): ?><div class="panel panel-info"><div class="panel-heading">Complaint #<?php echo (int)$detail['id']; ?> — <?php echo hostel_h($detail['subject']); ?></div><div class="panel-body">
<p><strong>Student:</strong> <?php echo hostel_h(trim($detail['firstName'].' '.$detail['middleName'].' '.$detail['lastName'])); ?> (<?php echo hostel_h($detail['regNo']); ?>) &nbsp; <strong>Room:</strong> <?php echo hostel_h($detail['room_no'] ?? '—'); ?></p>
<p><strong>Category:</strong> <?php echo hostel_h($detail['category']); ?> &nbsp; <strong>Status:</strong> <?php echo hostel_h($detail['status']); ?> &nbsp; <strong>Deadline:</strong> <?php echo hostel_h($detail['response_due_at'] ?? 'Not set'); ?><?php if ((int)$detail['is_overdue'] === 1): ?> <span class="label label-danger">Overdue</span><?php endif; ?></p>
<p><?php echo nl2br(hostel_h($detail['description'])); ?></p><p><strong>Current response:</strong><br><?php echo nl2br(hostel_h($detail['admin_response'] ?? '')); ?></p>
<?php if (in_array($detail['status'], ['Open','In Progress'], true)): ?><form method="post"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>"><input type="hidden" name="complaint_id" value="<?php echo (int)$detail['id']; ?>"><div class="form-group"><label>Status</label><select class="form-control" name="status"><?php foreach (['Open','In Progress','Resolved','Closed'] as $status): ?><option <?php echo $detail['status'] === $status ? 'selected' : ''; ?>><?php echo hostel_h($status); ?></option><?php endforeach; ?></select></div><div class="form-group"><label>Response / resolution</label><textarea class="form-control" name="response" maxlength="8000" required></textarea></div><button class="btn btn-primary" name="save_complaint">Save update</button></form>
<?php if ($staff['role'] === 'chief_warden'): ?><hr><form method="post"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>"><input type="hidden" name="complaint_id" value="<?php echo (int)$detail['id']; ?>"><div class="form-group"><label for="escalation-reason-category">Reason category (optional)</label><select class="form-control" id="escalation-reason-category" name="reason_category"><option value="">Select a category</option><?php foreach (hostel_complaint_staff_escalation_categories() as $value => $label): ?><option value="<?php echo hostel_h($value); ?>"><?php echo hostel_h($label); ?></option><?php endforeach; ?></select></div><div class="form-group"><label for="escalation-explanation">Explanation</label><textarea class="form-control" id="escalation-explanation" name="explanation" required maxlength="4000"></textarea></div><button class="btn btn-warning" name="escalate_to_principal" type="submit">Escalate to Principal</button></form><?php endif; endif; ?>
<h4>Complete complaint history</h4><?php if (!$history): ?><p>No workflow history recorded.</p><?php else: ?><ul><?php foreach ($history as $event): ?><li><?php echo hostel_h($event['changed_at']); ?> — <?php echo hostel_h($event['action'] ?? $event['status']); ?> by <?php echo hostel_h(hostel_complaint_actor_label($event)); ?><?php if (!empty($event['response'])): ?><br><?php echo nl2br(hostel_h($event['response'])); ?><?php endif; ?><?php if (!empty($event['explanation'])): ?><br><strong>Reason:</strong> <?php echo nl2br(hostel_h($event['explanation'])); ?><?php endif; ?><?php if (!empty($event['source_role']) && !empty($event['destination_role'])): ?><br><?php echo hostel_h($event['source_role']); ?> &rarr; <?php echo hostel_h($event['destination_role']); ?><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?></div></div><?php elseif ($detailId): ?><div class="alert alert-warning">Complaint not assigned to your authority.</div><?php endif; ?>
<div class="panel panel-default"><div class="panel-heading">All complaints assigned to you (<?php echo $queue->num_rows; ?>)</div><div class="panel-body table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>ID</th><th>Student</th><th>Room</th><th>Category</th><th>Subject</th><th>Submitted</th><th>Deadline</th><th>Status</th><th>Action</th></tr></thead><tbody><?php if ($queue->num_rows === 0): ?><tr><td colspan="9">No complaints assigned to you.</td></tr><?php endif; ?><?php while ($row = $queue->fetch_assoc()): ?><tr><td><?php echo (int)$row['id']; ?></td><td><?php echo hostel_h($row['student_name']); ?></td><td><?php echo hostel_h($row['room_no'] ?? '—'); ?></td><td><?php echo hostel_h($row['category']); ?></td><td><?php echo hostel_h($row['subject']); ?></td><td><?php echo hostel_h($row['created_at']); ?></td><td><?php echo hostel_h($row['response_due_at'] ?? 'Not set'); ?><?php if ((int)$row['is_overdue'] === 1): ?> <span class="label label-danger">Overdue</span><?php endif; ?></td><td><?php echo hostel_h($row['status']); ?></td><td><a class="btn btn-xs btn-info" href="?id=<?php echo (int)$row['id']; ?>">View</a></td></tr><?php endwhile; ?></tbody></table></div></div>
</div></body></html>
