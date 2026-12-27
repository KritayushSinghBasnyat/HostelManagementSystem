<?php
session_start();
include('includes/config.php');
include('includes/checklogin.php');
check_login();
if (empty($_SESSION['booking_csrf'])) {
	$_SESSION['booking_csrf'] = bin2hex(random_bytes(32));
}
$bookingNotice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_booking'])) {
	if (!hash_equals($_SESSION['booking_csrf'], (string)($_POST['csrf'] ?? ''))) {
		$bookingNotice = 'Your request expired. Refresh this page and try again.';
	} else {
		$id = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT);
		if ($id && $id > 0) {
			$stmt = $mysqli->prepare("UPDATE registration SET booking_status = 'cancelled' WHERE id = ? AND booking_status = 'active'");
			$stmt->bind_param('i', $id);
			$stmt->execute();
			$bookingNotice = $stmt->affected_rows ? 'Booking cancelled; its seat is available again.' : 'That active booking was not found.';
			$stmt->close();
		}
	}
}
?>
<!doctype html>
<html lang="en" class="no-js">

<head>
	<meta charset="UTF-8">
	<meta http-equiv="X-UA-Compatible" content="IE=edge">
	<meta name="viewport" content="width=device-width, initial-scale=1, minimum-scale=1, maximum-scale=1">
	<meta name="description" content="">
	<meta name="author" content="">
	<meta name="theme-color" content="#3e454c">
	<title>Manage Rooms</title>
	<link rel="stylesheet" href="css/font-awesome.min.css">
	<link rel="stylesheet" href="css/bootstrap.min.css">
	<link rel="stylesheet" href="css/dataTables.bootstrap.min.css">
	<link rel="stylesheet" href="css/bootstrap-social.css">
	<link rel="stylesheet" href="css/bootstrap-select.css">
	<link rel="stylesheet" href="css/fileinput.min.css">
	<link rel="stylesheet" href="css/awesome-bootstrap-checkbox.css">
	<link rel="stylesheet" href="css/style.css">
<script language="javascript" type="text/javascript">
var popUpWin=0;
function popUpWindow(URLStr, left, top, width, height)
{
 if(popUpWin)
{
if(!popUpWin.closed) popUpWin.close();
}
popUpWin = open(URLStr,'popUpWin', 'toolbar=no,location=no,directories=no,status=no,menubar=no,scrollbars=yes,resizable=no,copyhistory=yes,width='+510+',height='+430+',left='+left+', top='+top+',screenX='+left+',screenY='+top+'');
}
</script>

</head>

<body>
	<?php include('includes/header.php');?>

	<div class="ts-main-content">
			<?php include('includes/sidebar.php');?>
		<div class="content-wrapper">
			<div class="container-fluid">
				<div class="row">
					<div class="col-md-12">
						<h2 class="page-title" style="margin-top:4%">Manage Registred Students</h2>
						<?php if ($bookingNotice !== '') { ?><div class="alert alert-info"><?php echo htmlentities($bookingNotice, ENT_QUOTES, 'UTF-8'); ?></div><?php } ?>
						<div class="panel panel-default">
							<div class="panel-heading">All Room Details</div>
							<div class="panel-body">
								<table id="zctb" class="display table table-striped table-bordered table-hover" cellspacing="0" width="100%">
									<thead>
										<tr>
											<th>Sno.</th>
											<th>Student Name</th>
											<th>Reg no</th>
											<th>Contact no </th>
											<th>room no  </th>
											<th>Seater </th>
											<th>Staying From </th>
										<th>Booking Status</th>
											<th>Action</th>
										</tr>
									</thead>
									<tfoot>
										<tr>
											<th>Sno.</th>
											<th>Student Name</th>
											<th>Reg no</th>
											<th>Contact no </th>
											<th>Room no  </th>
											<th>Seater </th>
											<th>Staying From </th>
										<th>Booking Status</th>
											<th>Action</th>
										</tr>
									</tfoot>
									<tbody>
<?php	
$aid=$_SESSION['id'];
$ret="select * from registration ORDER BY postingDate DESC, id DESC";
$stmt= $mysqli->prepare($ret) ;
//$stmt->bind_param('i',$aid);
$stmt->execute() ;//ok
$res=$stmt->get_result();
$cnt=1;
while($row=$res->fetch_object())
	  {
	  	?>
<tr><td><?php echo $cnt;;?></td>
<td><?php echo $row->firstName;?><?php echo $row->middleName;?><?php echo $row->lastName;?></td>
<td><?php echo $row->regno;?></td>
<td><?php echo $row->contactno;?></td>
<td><?php echo $row->roomno;?></td>
<td><?php echo $row->seater;?></td>
<td><?php echo $row->stayfrom;?></td>
<td><span class="label label-<?php echo $row->booking_status==='active'?'success':'default'; ?>"><?php echo htmlentities(ucfirst($row->booking_status), ENT_QUOTES, 'UTF-8');?></span></td>
<td>
<a href="student-details.php?regno=<?php echo rawurlencode((string)$row->regno);?>" title="View Full Details"><i class="fa fa-desktop"></i></a>&nbsp;&nbsp;
<?php if ($row->booking_status === 'active') { ?><form method="post" style="display:inline" onsubmit="return confirm('Cancel this booking and free its seat?');"><input type="hidden" name="csrf" value="<?php echo htmlentities($_SESSION['booking_csrf'], ENT_QUOTES, 'UTF-8');?>"><input type="hidden" name="booking_id" value="<?php echo (int)$row->id;?>"><button type="submit" name="cancel_booking" class="btn btn-xs btn-warning" title="Cancel Booking">Cancel Booking</button></form><?php } ?></td>
										</tr>
									<?php
$cnt=$cnt+1;
									 } ?>
											
										
									</tbody>
								</table>

								
							</div>
						</div>

					
					</div>
				</div>

			

			</div>
		</div>
	</div>

	<!-- Loading Scripts -->
	<script src="js/jquery.min.js"></script>
	<script src="js/bootstrap-select.min.js"></script>
	<script src="js/bootstrap.min.js"></script>
	<script src="js/jquery.dataTables.min.js"></script>
	<script src="js/dataTables.bootstrap.min.js"></script>
	<script src="js/Chart.min.js"></script>
	<script src="js/fileinput.js"></script>
	<script src="js/chartData.js"></script>
	<script src="js/main.js"></script>

</body>

</html>
