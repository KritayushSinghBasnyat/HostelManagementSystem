<?php
session_start();
require_once('includes/config.php');
require_once('includes/checklogin.php');
check_login();
function occupant_h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
$roomId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$room = null;
$occupants = null;
if ($roomId && $roomId > 0) {
    $stmt = $mysqli->prepare('SELECT id, room_no, seater, fees FROM rooms WHERE id = ?');
    $stmt->bind_param('i', $roomId);
    $stmt->execute();
    $room = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($room) {
		$stmt = $mysqli->prepare("SELECT COALESCE(NULLIF(u.regNo,''), CAST(b.regno AS CHAR)) AS regno, CONCAT_WS(' ', NULLIF(COALESCE(u.firstName,b.firstName),''), NULLIF(COALESCE(u.middleName,b.middleName),''), NULLIF(COALESCE(u.lastName,b.lastName),'')) AS student_name, COALESCE(NULLIF(u.email,''), b.emailid) AS email, COALESCE(u.contactNo, b.contactno) AS contact, b.course, b.postingDate, b.booking_status
            FROM registration b
            LEFT JOIN userregistration u ON u.id = b.user_id
            WHERE b.roomno = ? AND b.booking_status = 'active'
            ORDER BY b.postingDate, b.id");
        $stmt->bind_param('i', $room['room_no']);
        $stmt->execute();
        $occupants = $stmt->get_result();
    }
}
?>
<!doctype html>
<html lang="en" class="no-js">
<head>
	<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Room Occupants</title>
	<link rel="stylesheet" href="css/font-awesome.min.css"><link rel="stylesheet" href="css/bootstrap.min.css">
	<link rel="stylesheet" href="css/style.css">
</head>
<body>
	<?php include('includes/header.php'); ?>
	<div class="ts-main-content"><?php include('includes/sidebar.php'); ?>
		<div class="content-wrapper"><div class="container-fluid"><div class="row"><div class="col-md-12">
			<h2 class="page-title" style="margin-top:4%">Room Occupants</h2>
			<?php if (!$room) { ?>
				<div class="alert alert-warning">That room could not be found. <a href="manage-rooms.php">Return to Manage Rooms</a>.</div>
			<?php } else { ?>
				<p><strong>Room <?php echo occupant_h($room['room_no']); ?></strong> &middot; Capacity: <?php echo (int)$room['seater']; ?></p>
				<div class="panel panel-default"><div class="panel-heading">Currently Occupying This Room</div><div class="panel-body table-responsive">
					<?php if ($occupants->num_rows === 0) { ?>
						<div class="alert alert-info">No students currently occupy this room.</div>
					<?php } else { ?>
					<table class="table table-striped table-bordered"><thead><tr><th>Student ID</th><th>Student Name</th><th>Email</th><th>Contact</th><th>Course</th><th>Room</th><th>Booking Date</th><th>Status</th></tr></thead><tbody>
					<?php while ($student = $occupants->fetch_assoc()) { ?>
						<tr><td><?php echo occupant_h($student['regno']); ?></td><td><?php echo occupant_h($student['student_name']); ?></td><td><?php echo occupant_h($student['email']); ?></td><td><?php echo occupant_h($student['contact']); ?></td><td><?php echo occupant_h($student['course']); ?></td><td><?php echo occupant_h($room['room_no']); ?></td><td><?php echo occupant_h($student['postingDate']); ?></td><td><span class="label label-success"><?php echo occupant_h(ucfirst($student['booking_status'])); ?></span></td></tr>
					<?php } ?></tbody></table>
					<?php } ?>
				</div></div>
			<?php } ?>
			<a class="btn btn-default" href="manage-rooms.php">Back to Manage Rooms</a>
		</div></div></div></div>
	</div>
</body>
</html>
