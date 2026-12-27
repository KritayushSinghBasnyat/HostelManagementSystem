<?php
session_start();
date_default_timezone_set('Asia/Kolkata');
require_once('includes/config.php');
require_once('../includes/feature_security.php');
require_once(__DIR__ . '/../includes/notifications.php');
$adminId = hostel_require_admin($mysqli);
$message=''; $success=false; $today=date('Y-m-d');

function fine_valid_date($date) {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$date) && checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4));
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!hostel_verify_csrf($_POST['csrf'] ?? null)) {
        $message='Your request expired. Refresh this page and try again.';
    } else {
        $action=(string)($_POST['action'] ?? '');
        try {
            if ($action==='create' || $action==='edit') {
                $studentId=filter_var($_POST['student_id'] ?? null,FILTER_VALIDATE_INT);
                $amount=filter_var($_POST['amount'] ?? null,FILTER_VALIDATE_FLOAT);
                $reason=trim((string)($_POST['reason'] ?? ''));
                $issued=trim((string)($_POST['issued_on'] ?? $today));
                $due=trim((string)($_POST['due_on'] ?? ''));
                if (!$studentId || !$amount || $amount<=0 || !is_finite((float)$amount) || $reason==='' || strlen($reason)>4000 || !fine_valid_date($issued) || ($due!=='' && (!fine_valid_date($due) || $due<$issued))) {
                    throw new RuntimeException('Enter a valid student, amount greater than zero, reason, issue date, and optional due date.');
                }
                if ($action==='create') {
                    $mysqli->begin_transaction();
                    $studentStmt=$mysqli->prepare('SELECT id FROM userregistration WHERE id=? FOR UPDATE');
                    $studentStmt->bind_param('i',$studentId);$studentStmt->execute();$studentRow=$studentStmt->get_result()->fetch_assoc();$studentStmt->close();
                    if (!$studentRow) throw new RuntimeException('Select an existing student.');
                    $profile=hostel_get_student($mysqli,$studentId);
                    $active=hostel_get_active_booking($mysqli,$profile);
                    $roomNo=$active ? (int)$active['roomno'] : null;
                    $insert=$mysqli->prepare("INSERT INTO student_fines (student_id,room_no,amount,reason,issued_on,due_on,status,created_by,updated_by) VALUES (?,?,?,?,?,NULLIF(?,''),'Unpaid',?,?)");
                    $amountValue=number_format((float)$amount,2,'.','');
                    $dueValue=$due;
                    $insert->bind_param('iidsssii',$studentId,$roomNo,$amountValue,$reason,$issued,$dueValue,$adminId,$adminId);
                    $insert->execute();$fineId=$mysqli->insert_id;$insert->close();
                    hostel_record_notification($mysqli,'student','fine_update',$studentId,$fineId);
                    hostel_record_notification($mysqli,'admin','admin_fine',null,$fineId);
                    $mysqli->commit();
                    $message='Fine issued.';$success=true;
                } else {
                    $fineId=filter_var($_POST['fine_id'] ?? null,FILTER_VALIDATE_INT);
                    if (!$fineId) throw new RuntimeException('Invalid fine.');
                    $stmt=$mysqli->prepare("UPDATE student_fines SET amount=?,reason=?,issued_on=?,due_on=NULLIF(?,''),updated_by=? WHERE id=? AND student_id=? AND status='Unpaid'");
                    $amountValue=number_format((float)$amount,2,'.','');
                    $stmt->bind_param('dsssiii',$amountValue,$reason,$issued,$due,$adminId,$fineId,$studentId);
                    $mysqli->begin_transaction();
                    $stmt->execute();$changed=$stmt->affected_rows;$stmt->close();
                    if (!$changed) throw new RuntimeException('Only an unsettled fine can be edited.');
                    hostel_record_notification($mysqli,'student','fine_update',$studentId,$fineId);
                    $mysqli->commit();
                    $message='Fine updated.';$success=true;
                }
            } elseif ($action==='paid' || $action==='waive') {
                $fineId=filter_var($_POST['fine_id'] ?? null,FILTER_VALIDATE_INT);
                if (!$fineId) throw new RuntimeException('Invalid fine.');
                $mysqli->begin_transaction();
                $ownerQuery=$mysqli->prepare('SELECT student_id FROM student_fines WHERE id=? FOR UPDATE');
                $ownerQuery->bind_param('i',$fineId);$ownerQuery->execute();$fineOwner=$ownerQuery->get_result()->fetch_assoc();$ownerQuery->close();
                if (!$fineOwner) throw new RuntimeException('Fine not found.');
                if ($action==='paid') {
                    $stmt=$mysqli->prepare("UPDATE student_fines SET status='Paid',paid_at=NOW(),updated_by=? WHERE id=? AND status='Unpaid'");
                    $stmt->bind_param('ii',$adminId,$fineId);
                } else {
                    $waiver=trim((string)($_POST['waiver_reason'] ?? ''));
                    if ($waiver==='') throw new RuntimeException('Enter a reason before waiving a fine.');
                    $stmt=$mysqli->prepare("UPDATE student_fines SET status='Waived',waiver_reason=?,updated_by=? WHERE id=? AND status='Unpaid'");
                    $stmt->bind_param('sii',$waiver,$adminId,$fineId);
                }
                $stmt->execute();$changed=$stmt->affected_rows;$stmt->close();
                if (!$changed) throw new RuntimeException('This fine is no longer unpaid.');
                hostel_record_notification($mysqli,'student','fine_update',(int)$fineOwner['student_id'],$fineId);
                $mysqli->commit();
                $message=$action==='paid'?'Fine marked paid.':'Fine waived.';$success=true;
            }
        } catch (Throwable $error) {
            try { if ($mysqli->errno || $mysqli->connect_errno===0) $mysqli->rollback(); } catch (Throwable $ignored) {}
            if ($error instanceof RuntimeException) $message=$error->getMessage();
            else { error_log('Fine operation failed: '.$error->getMessage());$message='The fine could not be saved. Please try again.'; }
        }
    }
}

$editId=filter_var($_GET['edit'] ?? null,FILTER_VALIDATE_INT);
$editing=null;
if ($editId) {
    $stmt=$mysqli->prepare("SELECT id,student_id,amount,reason,issued_on,due_on FROM student_fines WHERE id=? AND status='Unpaid'");
    $stmt->bind_param('i',$editId);$stmt->execute();$editing=$stmt->get_result()->fetch_assoc();$stmt->close();
    if (!$editing) { $message='Only unpaid fines can be edited.'; }
}
$status=(string)($_GET['status'] ?? '');
if (!in_array($status,['','Unpaid','Paid','Waived'],true)) $status='';
$search=trim((string)($_GET['q'] ?? ''));
$stmt=$mysqli->prepare("SELECT f.*,u.regNo,u.firstName,u.middleName,u.lastName
    FROM student_fines f JOIN userregistration u ON u.id=f.student_id
    WHERE (?='' OR f.status=?) AND (?='' OR CONCAT_WS(' ',u.firstName,u.middleName,u.lastName) LIKE CONCAT('%',?,'%') OR u.regNo LIKE CONCAT('%',?,'%') OR CAST(f.room_no AS CHAR) LIKE CONCAT('%',?,'%'))
    ORDER BY f.issued_on DESC,f.id DESC");
$stmt->bind_param('ssssss',$status,$status,$search,$search,$search,$search);$stmt->execute();$fines=$stmt->get_result();
$fineRows=[];
while($fineRow=$fines->fetch_assoc())$fineRows[]=$fineRow;
hostel_mark_notifications_seen($mysqli,'admin','admin_fine','fine_id',array_column($fineRows,'id'));
$students=$mysqli->query('SELECT id,regNo,firstName,middleName,lastName FROM userregistration ORDER BY firstName,lastName');
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Fines</title><link rel="stylesheet" href="css/font-awesome.min.css"><link rel="stylesheet" href="css/bootstrap.min.css"><link rel="stylesheet" href="css/style.css"></head><body>
<?php include('includes/header.php'); ?><div class="ts-main-content"><?php include('includes/sidebar.php'); ?><div class="content-wrapper"><div class="container-fluid">
<h2 class="page-title" style="margin-top:4%">Student Fines</h2><?php if($message!==''){ ?><div class="alert alert-<?php echo $success?'success':'warning'; ?>"><?php echo hostel_h($message); ?></div><?php } ?>
<div class="panel panel-default"><div class="panel-heading"><?php echo $editing?'Edit Unpaid Fine':'Issue a Fine'; ?></div><div class="panel-body">
<form method="post" class="form-horizontal"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>"><input type="hidden" name="action" value="<?php echo $editing?'edit':'create'; ?>">
<?php if($editing){ ?><input type="hidden" name="fine_id" value="<?php echo (int)$editing['id']; ?>"><?php } ?>
<div class="form-group"><label class="col-sm-2 control-label">Student</label><div class="col-sm-8"><select name="student_id" class="form-control" required <?php echo $editing?'disabled':''; ?>><option value="">Select student</option><?php while($studentRow=$students->fetch_assoc()){ $full=trim($studentRow['firstName'].' '.$studentRow['middleName'].' '.$studentRow['lastName']); ?><option value="<?php echo (int)$studentRow['id']; ?>" <?php echo $editing && (int)$editing['student_id']===(int)$studentRow['id']?'selected':''; ?>><?php echo hostel_h($full.' ('.$studentRow['regNo'].')'); ?></option><?php } ?></select><?php if($editing){ ?><input type="hidden" name="student_id" value="<?php echo (int)$editing['student_id']; ?>"><?php } ?></div></div>
<div class="form-group"><label class="col-sm-2 control-label">Amount</label><div class="col-sm-8"><input type="number" min="0.01" step="0.01" name="amount" class="form-control" required value="<?php echo hostel_h($editing['amount'] ?? ''); ?>"></div></div>
<div class="form-group"><label class="col-sm-2 control-label">Reason</label><div class="col-sm-8"><textarea name="reason" maxlength="4000" class="form-control" required><?php echo hostel_h($editing['reason'] ?? ''); ?></textarea></div></div>
<div class="form-group"><label class="col-sm-2 control-label">Date issued</label><div class="col-sm-8"><input type="date" name="issued_on" class="form-control" value="<?php echo hostel_h($editing['issued_on'] ?? $today); ?>" required></div></div>
<div class="form-group"><label class="col-sm-2 control-label">Due date</label><div class="col-sm-8"><input type="date" name="due_on" class="form-control" value="<?php echo hostel_h($editing['due_on'] ?? ''); ?>"></div></div>
<div class="form-group"><div class="col-sm-offset-2 col-sm-8"><button class="btn btn-primary">Save</button><?php if($editing){ ?> <a class="btn btn-default" href="fines.php">Cancel</a><?php } ?></div></div></form></div></div>
<form method="get" class="form-inline" style="margin-bottom:15px"><input name="q" class="form-control" placeholder="Student, ID, room" value="<?php echo hostel_h($search); ?>"><select name="status" class="form-control"><option value="">All statuses</option><?php foreach(['Unpaid','Paid','Waived'] as $option){ ?><option <?php echo $status===$option?'selected':''; ?>><?php echo $option; ?></option><?php } ?></select><button class="btn btn-default">Search</button></form>
<div class="panel panel-default"><div class="panel-heading">Fine History</div><div class="panel-body table-responsive"><table class="table table-striped table-bordered"><thead><tr><th>ID</th><th>Student</th><th>Student ID</th><th>Room</th><th>Reason</th><th>Amount</th><th>Issued</th><th>Due</th><th>Status</th><th>Admin actions</th></tr></thead><tbody>
<?php if(!$fineRows){ ?><tr><td colspan="10">No fines found.</td></tr><?php } foreach($fineRows as $fine){ $full=trim($fine['firstName'].' '.$fine['middleName'].' '.$fine['lastName']); ?>
<tr><td><?php echo (int)$fine['id']; ?></td><td><?php echo hostel_h($full); ?></td><td><?php echo hostel_h($fine['regNo']); ?></td><td><?php echo hostel_h($fine['room_no']??'—'); ?></td><td><?php echo hostel_h($fine['reason']); ?></td><td>₹<?php echo number_format((float)$fine['amount'],2); ?></td><td><?php echo hostel_h($fine['issued_on']); ?></td><td><?php echo hostel_h($fine['due_on']??'—'); ?></td><td><?php echo hostel_h($fine['status']); ?><?php if($fine['status']==='Waived' && $fine['waiver_reason']){ ?><br><small><?php echo hostel_h($fine['waiver_reason']); ?></small><?php } ?></td><td>
<?php if($fine['status']==='Unpaid'){ ?><a class="btn btn-xs btn-primary" href="fines.php?edit=<?php echo (int)$fine['id']; ?>">Edit</a>
<form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>"><input type="hidden" name="fine_id" value="<?php echo (int)$fine['id']; ?>"><button class="btn btn-xs btn-success" name="action" value="paid">Mark Paid</button></form>
<form method="post" style="display:inline" onsubmit="return confirm('Waive this fine? A reason is required.');"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>"><input type="hidden" name="fine_id" value="<?php echo (int)$fine['id']; ?>"><input name="waiver_reason" placeholder="Waiver reason" required><button class="btn btn-xs btn-warning" name="action" value="waive">Waive</button></form><?php } else { ?>—<?php } ?></td></tr><?php } ?>
</tbody></table></div></div></div></div></div></body></html>
