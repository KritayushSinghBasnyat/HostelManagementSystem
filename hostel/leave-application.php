<?php
session_start();
date_default_timezone_set('Asia/Kolkata');
require_once('includes/config.php');
require_once('includes/feature_security.php');
require_once(__DIR__ . '/includes/notifications.php');
$studentId = hostel_require_student($mysqli);
$student = hostel_get_student($mysqli, $studentId);
$booking = hostel_get_active_booking($mysqli, $student);
$message = '';
$success = false;
$today = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_decision_seen'])) {
    if (!hostel_verify_csrf($_POST['csrf'] ?? null)) {
        $message = 'Your request expired. Refresh the page and try again.';
    } else {
        $notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT);
        if ($notificationId && $notificationId > 0) {
            $seen = $mysqli->prepare("UPDATE student_notifications SET read_at=NOW() WHERE id=? AND recipient_role='student' AND student_id=? AND notification_type='leave_decision' AND read_at IS NULL");
            $seen->bind_param('ii', $notificationId, $studentId);
            $seen->execute();
            $success = $seen->affected_rows === 1;
            $message = $success ? 'Decision marked as seen.' : 'This decision was already seen or is unavailable.';
            $seen->close();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_leave'])) {
    if (!hostel_verify_csrf($_POST['csrf'] ?? null)) {
        $message = 'Your request expired. Refresh the page and try again.';
    } elseif (!$booking) {
        $message = 'An active room booking is required to apply for leave.';
    } elseif (empty($student['contactNo'])) {
        $message = 'Please add a contact number in My Profile before applying.';
    } else {
        $start = trim((string)($_POST['leave_start'] ?? ''));
        $end = trim((string)($_POST['leave_end'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        $validDate = function($value) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
            return checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4));
        };
        if (!$validDate($start) || !$validDate($end) || $start < $today || $end < $start) {
            $message = 'Choose valid leave dates. The start date cannot be in the past and the end date must be on or after it.';
        } elseif ($reason === '' || strlen($reason) > 3000) {
            $message = 'Enter a reason for leave (up to 3,000 characters).';
        } else {
            try {
                $mysqli->begin_transaction();
                $lock = $mysqli->prepare('SELECT id FROM userregistration WHERE id=? FOR UPDATE');
                $lock->bind_param('i', $studentId);
                $lock->execute(); $lock->get_result()->fetch_assoc(); $lock->close();
                $overlap = $mysqli->prepare("SELECT id FROM leave_applications WHERE student_id=? AND decision_status IN ('Pending','Approved') AND leave_start<=? AND leave_end>=? LIMIT 1 FOR UPDATE");
                $overlap->bind_param('iss', $studentId, $end, $start);
                $overlap->execute();
                $existing = $overlap->get_result()->fetch_assoc();
                $overlap->close();
                if ($existing) throw new RuntimeException('You already have a pending or approved application for overlapping dates.');
                $insert = $mysqli->prepare("INSERT INTO leave_applications (student_id,room_no,contact_no,leave_start,leave_end,reason) VALUES (?,?,?,?,?,?)");
                $contact = (string)$student['contactNo'];
                $roomNo = (int)$booking['roomno'];
                $insert->bind_param('iissss', $studentId, $roomNo, $contact, $start, $end, $reason);
                $insert->execute(); $applicationId=$mysqli->insert_id; $insert->close();
                hostel_record_notification($mysqli,'admin','admin_leave_application',null,$applicationId);
                $mysqli->commit();
                $success = true;
                $message = 'Leave application submitted.';
            } catch (Throwable $error) {
                try { $mysqli->rollback(); } catch (Throwable $ignored) {}
                if ($error instanceof RuntimeException) $message=$error->getMessage();
                else { error_log('Leave application failed: '.$error->getMessage()); $message='The application could not be saved. Please try again.'; }
            }
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['withdraw_leave'])) {
    if (!hostel_verify_csrf($_POST['csrf'] ?? null)) $message='Your request expired. Refresh the page and try again.';
    else {
        $id=filter_var($_POST['application_id'] ?? null,FILTER_VALIDATE_INT);
        if ($id && $id>0) {
            $stmt=$mysqli->prepare("UPDATE leave_applications SET decision_status='Withdrawn' WHERE id=? AND student_id=? AND decision_status='Pending'");
            $stmt->bind_param('ii',$id,$studentId); $stmt->execute();
            $success=$stmt->affected_rows===1; $message=$success?'Pending application withdrawn.':'Only your pending applications can be withdrawn.';
            $stmt->close();
        }
    }
}
$activeLeave=$mysqli->prepare("SELECT id FROM leave_applications WHERE student_id=? AND decision_status='Approved' AND leave_start<=? AND leave_end>=? LIMIT 1");
$activeLeave->bind_param('iss',$studentId,$today,$today);$activeLeave->execute();$isOnLeave=(bool)$activeLeave->get_result()->fetch_assoc();$activeLeave->close();
$unreadLeaveNotifications=[];
$unreadStmt=$mysqli->prepare("SELECT id,leave_application_id FROM student_notifications WHERE student_id=? AND notification_type='leave_decision' AND read_at IS NULL");
$unreadStmt->bind_param('i',$studentId);$unreadStmt->execute();$unreadRows=$unreadStmt->get_result();
while($unread=$unreadRows->fetch_assoc())$unreadLeaveNotifications[(int)$unread['leave_application_id']]=(int)$unread['id'];
$unreadStmt->close();
$list=$mysqli->prepare('SELECT id,room_no,leave_start,leave_end,reason,decision_status,rejection_reason,submitted_at FROM leave_applications WHERE student_id=? ORDER BY submitted_at DESC,id DESC');
$list->bind_param('i',$studentId);$list->execute();$applications=$list->get_result();
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Leave Applications</title>
<link rel="stylesheet" href="css/font-awesome.min.css"><link rel="stylesheet" href="css/bootstrap.min.css"><link rel="stylesheet" href="css/style.css"></head><body>
<?php include('includes/header.php'); ?><div class="ts-main-content"><?php include('includes/sidebar.php'); ?><div class="content-wrapper"><div class="container-fluid">
<h2 class="page-title" style="margin-top:4%">Leave Application</h2>
<?php if($message!==''){ ?><div class="alert alert-<?php echo $success?'success':'warning'; ?>"><?php echo hostel_h($message); ?></div><?php } ?>
<p><strong>Current leave status:</strong> <span class="label label-<?php echo $isOnLeave?'info':'default'; ?>"><?php echo $isOnLeave?'On Leave':'Not on Leave'; ?></span></p>
<?php if(!$booking){ ?><div class="alert alert-warning">You need an active room booking to apply for leave.</div>
<?php } elseif(empty($student['contactNo'])) { ?><div class="alert alert-warning">Add a contact number in <a href="my-profile.php">My Profile</a> before applying.</div>
<?php } else { ?><div class="panel panel-default"><div class="panel-heading">New Application</div><div class="panel-body">
<p><strong>Student:</strong> <?php echo hostel_h(trim($student['firstName'].' '.$student['middleName'].' '.$student['lastName'])); ?> (<?php echo hostel_h($student['regNo']); ?>)
&nbsp; <strong>Room:</strong> <?php echo hostel_h($booking['roomno']); ?> &nbsp; <strong>Contact:</strong> <?php echo hostel_h($student['contactNo']); ?> </p>
<form method="post" class="form-horizontal">
<input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>">
<div class="form-group"><label class="col-sm-3 control-label">Leave start</label><div class="col-sm-6"><input class="form-control" type="date" name="leave_start" min="<?php echo hostel_h($today); ?>" required></div></div>
<div class="form-group"><label class="col-sm-3 control-label">Leave end</label><div class="col-sm-6"><input class="form-control" type="date" name="leave_end" min="<?php echo hostel_h($today); ?>" required></div></div>
<div class="form-group"><label class="col-sm-3 control-label">Reason</label><div class="col-sm-6"><textarea class="form-control" name="reason" maxlength="3000" required></textarea></div></div>
<div class="form-group"><div class="col-sm-offset-3 col-sm-6"><button class="btn btn-primary" name="submit_leave" type="submit">Submit Application</button></div></div></form></div></div><?php } ?>
<div class="panel panel-default"><div class="panel-heading">Application History</div><div class="panel-body table-responsive">
<?php if($applications->num_rows===0){ ?><p>No leave applications yet.</p><?php } else { ?>
<table class="table table-striped table-bordered"><thead><tr><th>ID</th><th>Room</th><th>Start</th><th>End</th><th>Reason</th><th>Submitted</th><th>Decision</th><th>Current status</th><th>Admin note</th><th>Action</th></tr></thead><tbody>
<?php while($app=$applications->fetch_assoc()){ $current=$app['decision_status']==='Approved' && $app['leave_start']<=$today && $app['leave_end']>=$today?'On Leave':$app['decision_status']; $unreadNotificationId=$unreadLeaveNotifications[(int)$app['id']]??0; ?>
<tr><td><?php echo (int)$app['id']; ?></td><td><?php echo hostel_h($app['room_no']); ?></td><td><?php echo hostel_h($app['leave_start']); ?></td><td><?php echo hostel_h($app['leave_end']); ?></td><td><?php echo hostel_h($app['reason']); ?></td><td><?php echo hostel_h($app['submitted_at']); ?></td><td><?php echo hostel_h($app['decision_status']); ?></td><td><?php echo hostel_h($current); ?></td><td><?php echo hostel_h($app['rejection_reason']); ?></td><td><?php if($app['decision_status']==='Pending'){ ?><form method="post" onsubmit="return confirm('Withdraw this pending application?');"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>"><input type="hidden" name="application_id" value="<?php echo (int)$app['id']; ?>"><button class="btn btn-xs btn-warning" name="withdraw_leave" type="submit">Withdraw</button></form><?php } if($unreadNotificationId>0){ ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>"><input type="hidden" name="notification_id" value="<?php echo $unreadNotificationId; ?>"><button class="btn btn-xs btn-info" name="mark_decision_seen" type="submit">Mark decision seen</button></form><?php } ?></td></tr>
<?php } ?></tbody></table><?php } ?></div></div>
</div></div></div></body></html>
