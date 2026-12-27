<?php
session_start();
require_once('includes/config.php');
require_once('includes/feature_security.php');
require_once(__DIR__ . '/includes/notifications.php');
$studentId = hostel_require_student($mysqli);
$stmt = $mysqli->prepare('SELECT id, reason, amount, issued_on, due_on, status, waiver_reason FROM student_fines WHERE student_id=? ORDER BY issued_on DESC, id DESC');
$stmt->bind_param('i', $studentId);
$stmt->execute();
$fines = $stmt->get_result();
$fineRows=$fines->fetch_all(MYSQLI_ASSOC);
hostel_mark_notifications_seen($mysqli,'student','fine_update','fine_id',array_column($fineRows,'id'),$studentId);
$totalStmt = $mysqli->prepare("SELECT COALESCE(SUM(amount),0) FROM student_fines WHERE student_id=? AND status='Unpaid'");
$totalStmt->bind_param('i', $studentId);
$totalStmt->execute();
$totalStmt->bind_result($outstanding);
$totalStmt->fetch();
$totalStmt->close();
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>My Fines</title>
<link rel="stylesheet" href="css/font-awesome.min.css"><link rel="stylesheet" href="css/bootstrap.min.css"><link rel="stylesheet" href="css/style.css"></head><body>
<?php include('includes/header.php'); ?><div class="ts-main-content"><?php include('includes/sidebar.php'); ?><div class="content-wrapper"><div class="container-fluid">
<h2 class="page-title" style="margin-top:4%">My Fines</h2><div class="alert alert-info"><strong>Outstanding total:</strong> ₹<?php echo number_format((float)$outstanding,2); ?></div>
<div class="panel panel-default"><div class="panel-heading">Fine History</div><div class="panel-body table-responsive">
<?php if (!$fineRows) { ?><p>You have no fines.</p><?php } else { ?>
<table class="table table-bordered table-striped"><thead><tr><th>S.No.</th><th>Reason</th><th>Amount</th><th>Issued</th><th>Due</th><th>Status</th><th>Note</th></tr></thead><tbody>
<?php $serialNumber=1; foreach($fineRows as $fine) { $badge=$fine['status']==='Paid'?'success':($fine['status']==='Waived'?'default':'warning'); ?>
<tr><td><?php echo $serialNumber++; ?></td><td><?php echo hostel_h($fine['reason']); ?></td><td>₹<?php echo number_format((float)$fine['amount'],2); ?></td><td><?php echo hostel_h($fine['issued_on']); ?></td><td><?php echo hostel_h($fine['due_on'] ?: '—'); ?></td><td><span class="label label-<?php echo $badge; ?>"><?php echo hostel_h($fine['status']); ?></span></td><td><?php echo $fine['status']==='Waived' ? hostel_h($fine['waiver_reason']) : ''; ?></td></tr>
<?php } ?></tbody></table><?php } ?></div></div>
</div></div></div></body></html>
