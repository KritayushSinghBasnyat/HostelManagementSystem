<?php
session_start();
require_once('includes/config.php');
require_once('includes/checklogin.php');
check_login();

$summarySql = "SELECT COUNT(*) AS total_rooms,
    COALESCE(SUM(room_capacity), 0) AS total_capacity,
    COALESCE(SUM(occupied), 0) AS occupied_seats,
    COALESCE(SUM(GREATEST(room_capacity - occupied, 0)), 0) AS available_seats,
    COALESCE(SUM(CASE WHEN room_capacity > 0 AND occupied >= room_capacity THEN 1 ELSE 0 END), 0) AS full_rooms
    FROM (
        SELECT r.id, GREATEST(COALESCE(r.seater, 0), 0) AS room_capacity,
               COALESCE(o.occupied, 0) AS occupied
        FROM rooms r
        LEFT JOIN (
            SELECT roomno, COUNT(*) AS occupied
            FROM registration
            WHERE booking_status = 'active'
            GROUP BY roomno
        ) o ON o.roomno = r.room_no
    ) room_stats";
$summary = $mysqli->query($summarySql)->fetch_assoc();
$summary['active_bookings'] = (int)$summary['occupied_seats'];
$courseCountResult = $mysqli->query('SELECT COUNT(*) AS total FROM courses');
$summary['courses'] = (int)$courseCountResult->fetch_assoc()['total'];
$cards = [
    ['Total Rooms', $summary['total_rooms'], 'primary'],
    ['Total Bed Capacity', $summary['total_capacity'], 'success'],
    ['Occupied Seats', $summary['occupied_seats'], 'info'],
    ['Available Seats', $summary['available_seats'], 'warning'],
    ['Fully Occupied Rooms', $summary['full_rooms'], 'danger'],
    ['Active Room Bookings', $summary['active_bookings'], 'primary'],
    ['Courses', $summary['courses'], 'success']
];
?>
<!doctype html>
<html lang="en" class="no-js">
<head>
	<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Dashboard</title>
	<link rel="stylesheet" href="css/font-awesome.min.css"><link rel="stylesheet" href="css/bootstrap.min.css">
	<link rel="stylesheet" href="css/dataTables.bootstrap.min.css"><link rel="stylesheet" href="css/bootstrap-social.css">
	<link rel="stylesheet" href="css/bootstrap-select.css"><link rel="stylesheet" href="css/fileinput.min.css">
	<link rel="stylesheet" href="css/awesome-bootstrap-checkbox.css"><link rel="stylesheet" href="css/style.css">
</head>
<body>
	<?php include('includes/header.php'); ?>
	<div class="ts-main-content"><?php include('includes/sidebar.php'); ?>
		<div class="content-wrapper"><div class="container-fluid">
			<h2 class="page-title" style="margin-top:4%">Dashboard</h2>
			<div class="row">
			<?php foreach ($cards as $index => $card) { ?>
				<div class="col-md-4 col-sm-6">
					<div class="panel panel-default">
						<div class="panel-body bk-<?php echo htmlspecialchars($card[2], ENT_QUOTES, 'UTF-8'); ?> text-light">
							<div class="stat-panel text-center"><div class="stat-panel-number h1"><?php echo (int)$card[1]; ?></div><div class="stat-panel-title text-uppercase"><?php echo htmlspecialchars($card[0], ENT_QUOTES, 'UTF-8'); ?></div></div>
						</div>
						<a href="<?php echo $index === 6 ? 'manage-courses.php' : 'manage-rooms.php'; ?>" class="block-anchor panel-footer text-center">View details <i class="fa fa-arrow-right"></i></a>
					</div>
				</div>
			<?php } ?>
			</div>
		</div></div>
	</div>
	<script src="js/jquery.min.js"></script><script src="js/bootstrap-select.min.js"></script><script src="js/bootstrap.min.js"></script><script src="js/main.js"></script>
</body>
</html>
