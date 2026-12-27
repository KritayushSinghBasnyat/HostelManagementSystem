<?php
session_start();
date_default_timezone_set('Asia/Kolkata');
require_once('includes/config.php');
require_once('../includes/feature_security.php');
require_once(__DIR__ . '/../includes/notifications.php');
$adminId=hostel_require_admin($mysqli);
$message='';$success=false;$today=date('Y-m-d');
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['decision'])){
    if(!hostel_verify_csrf($_POST['csrf']??null)){$message='Your request expired. Refresh this page and try again.';}
    else{
        $id=filter_var($_POST['application_id']??null,FILTER_VALIDATE_INT);
        $decision=(string)($_POST['decision']??'');
        $rejection=trim((string)($_POST['rejection_reason']??''));
        if(!$id || !in_array($decision,['Approved','Rejected'],true) || ($decision==='Rejected' && $rejection==='')){
            $message='Choose a valid decision. A rejection reason is required.';
        }else{
            try{
                $mysqli->begin_transaction();
                $lock=$mysqli->prepare('SELECT decision_status,student_id FROM leave_applications WHERE id=? FOR UPDATE');
                $lock->bind_param('i',$id);$lock->execute();$row=$lock->get_result()->fetch_assoc();$lock->close();
                if(!$row || $row['decision_status']!=='Pending')throw new RuntimeException('Only pending applications can be decided.');
                $update=$mysqli->prepare('UPDATE leave_applications SET decision_status=?,rejection_reason=NULLIF(?,\'\'),decided_by=?,decided_at=NOW() WHERE id=? AND decision_status=\'Pending\'');
                $update->bind_param('ssii',$decision,$rejection,$adminId,$id);$update->execute();
                if($update->affected_rows!==1)throw new RuntimeException('This application has already been decided.');
                $update->close();
                hostel_record_notification($mysqli,'student','leave_decision',(int)$row['student_id'],$id);
                $mysqli->commit();$success=true;$message='Leave application '.$decision.'.';
            }catch(Throwable $error){
                try{$mysqli->rollback();}catch(Throwable $ignored){}
                if($error instanceof RuntimeException)$message=$error->getMessage();
                else{error_log('Leave decision failed: '.$error->getMessage());$message='The decision could not be saved.';}
            }
        }
    }
}
$filter=(string)($_GET['status']??'');
if(!in_array($filter,['','Pending','Approved','Rejected','Withdrawn'],true))$filter='';
$detailId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
$detail=null;
if($detailId){$q=$mysqli->prepare('SELECT l.*,u.regNo,u.firstName,u.middleName,u.lastName,a.username AS decided_by_name FROM leave_applications l JOIN userregistration u ON u.id=l.student_id LEFT JOIN admin a ON a.id=l.decided_by WHERE l.id=?');$q->bind_param('i',$detailId);$q->execute();$detail=$q->get_result()->fetch_assoc();$q->close();if($detail)hostel_mark_notifications_seen($mysqli,'admin','admin_leave_application','leave_application_id',[(int)$detail['id']]);}
$stmt=$mysqli->prepare("SELECT l.*,u.regNo,u.firstName,u.middleName,u.lastName,a.username AS decided_by_name FROM leave_applications l JOIN userregistration u ON u.id=l.student_id LEFT JOIN admin a ON a.id=l.decided_by WHERE (?='' OR l.decision_status=?) ORDER BY FIELD(l.decision_status,'Pending','Approved','Rejected','Withdrawn'),l.submitted_at DESC");
$stmt->bind_param('ss',$filter,$filter);$stmt->execute();$applications=$stmt->get_result();
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Leave Applications</title><link rel="stylesheet" href="css/font-awesome.min.css"><link rel="stylesheet" href="css/bootstrap.min.css"><link rel="stylesheet" href="css/style.css"></head><body>
<?php include('includes/header.php');?><div class="ts-main-content"><?php include('includes/sidebar.php');?><div class="content-wrapper"><div class="container-fluid">
<h2 class="page-title" style="margin-top:4%">Leave Applications</h2><?php if($message!==''){?><div class="alert alert-<?php echo $success?'success':'warning';?>"><?php echo hostel_h($message);?></div><?php }?>
<?php if($detail){$current=$detail['decision_status']==='Approved'&&$detail['leave_start']<=$today&&$detail['leave_end']>=$today?'On Leave':$detail['decision_status'];?><div class="panel panel-info"><div class="panel-heading">Application #<?php echo (int)$detail['id'];?> Details</div><div class="panel-body">
<p><strong>Student:</strong> <?php echo hostel_h(trim($detail['firstName'].' '.$detail['middleName'].' '.$detail['lastName']));?> (<?php echo hostel_h($detail['regNo']);?>) &nbsp; <strong>Room:</strong> <?php echo hostel_h($detail['room_no']);?> &nbsp; <strong>Contact:</strong> <?php echo hostel_h($detail['contact_no']);?></p>
<p><strong>Leave:</strong> <?php echo hostel_h($detail['leave_start']);?> to <?php echo hostel_h($detail['leave_end']);?> &nbsp; <strong>Decision:</strong> <?php echo hostel_h($detail['decision_status']);?> &nbsp; <strong>Current status:</strong> <?php echo hostel_h($current);?></p><p><strong>Reason:</strong><br><?php echo nl2br(hostel_h($detail['reason']));?></p><p><strong>Submitted:</strong> <?php echo hostel_h($detail['submitted_at']);?></p>
<?php if($detail['decided_at']){?><p><strong>Decision by:</strong> <?php echo hostel_h($detail['decided_by_name']??'Administrator');?> at <?php echo hostel_h($detail['decided_at']);?></p><?php }?><?php if($detail['rejection_reason']){?><p><strong>Rejection reason:</strong> <?php echo nl2br(hostel_h($detail['rejection_reason']));?></p><?php }?></div></div><?php }?>
<form method="get" class="form-inline" style="margin:12px 0"><label>Filter </label> <select name="status" class="form-control"><option value="">All applications</option><?php foreach(['Pending','Approved','Rejected','Withdrawn'] as $s){?><option value="<?php echo hostel_h($s);?>" <?php echo $filter===$s?'selected':'';?>><?php echo hostel_h($s);?></option><?php }?></select> <button class="btn btn-default">Apply</button></form>
<div class="panel panel-default"><div class="panel-heading">Applications</div><div class="panel-body table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>ID</th><th>Student</th><th>ID No.</th><th>Room</th><th>Contact</th><th>Dates</th><th>Reason</th><th>Submitted</th><th>Decision</th><th>Current</th><th>Actions</th></tr></thead><tbody>
<?php if($applications->num_rows===0){?><tr><td colspan="11">No applications found.</td></tr><?php }while($app=$applications->fetch_assoc()){$current=$app['decision_status']==='Approved'&&$app['leave_start']<=$today&&$app['leave_end']>=$today?'On Leave':$app['decision_status'];?>
<tr><td><?php echo (int)$app['id'];?></td><td><?php echo hostel_h(trim($app['firstName'].' '.$app['middleName'].' '.$app['lastName']));?></td><td><?php echo hostel_h($app['regNo']);?></td><td><?php echo hostel_h($app['room_no']);?></td><td><?php echo hostel_h($app['contact_no']);?></td><td><?php echo hostel_h($app['leave_start'].' – '.$app['leave_end']);?></td><td><?php echo hostel_h(mb_strimwidth($app['reason'],0,90,'…'));?></td><td><?php echo hostel_h($app['submitted_at']);?></td><td><?php echo hostel_h($app['decision_status']);?></td><td><?php echo hostel_h($current);?></td><td><a class="btn btn-xs btn-info" href="leave-applications.php?id=<?php echo (int)$app['id'];?>">View</a>
<?php if($app['decision_status']==='Pending'){?><form method="post" style="margin-top:6px"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token());?>"><input type="hidden" name="application_id" value="<?php echo (int)$app['id'];?>"><button class="btn btn-xs btn-success" name="decision" value="Approved" type="submit">Approve</button></form><form method="post" style="margin-top:5px" onsubmit="return confirm('Reject this leave application?');"><input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token());?>"><input type="hidden" name="application_id" value="<?php echo (int)$app['id'];?>"><input name="rejection_reason" class="form-control input-sm" placeholder="Required rejection reason" required><button class="btn btn-xs btn-danger" name="decision" value="Rejected" type="submit">Reject</button></form><?php }?></td></tr><?php }?></tbody></table></div></div>
</div></div></div></body></html>
