<?php
session_start();
require_once('includes/config.php');
require_once('includes/checklogin.php');
check_login();

if (empty($_SESSION['room_csrf'])) {
    $_SESSION['room_csrf'] = bin2hex(random_bytes(32));
}
$notice = '';
$noticeType = 'warning';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_room'])) {
    if (!hash_equals($_SESSION['room_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $notice = 'Your request expired. Refresh this page and try again.';
    } else {
        $roomId = filter_var($_POST['room_id'] ?? null, FILTER_VALIDATE_INT);
        try {
            $mysqli->begin_transaction();
            $stmt = $mysqli->prepare('SELECT room_no FROM rooms WHERE id = ? FOR UPDATE');
            $stmt->bind_param('i', $roomId);
            $stmt->execute();
            $room = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$room) {
                throw new RuntimeException('Room not found.');
            }
            $stmt = $mysqli->prepare('SELECT COUNT(*) FROM registration WHERE roomno = ?');
            $stmt->bind_param('i', $room['room_no']);
            $stmt->execute();
            $stmt->bind_result($bookings);
            $stmt->fetch();
            $stmt->close();
            if ($bookings > 0) {
                throw new RuntimeException('This room has booking history and cannot be deleted.');
            }
            $stmt = $mysqli->prepare('DELETE FROM rooms WHERE id = ?');
            $stmt->bind_param('i', $roomId);
            $stmt->execute();
            $stmt->close();
            $mysqli->commit();
            $notice = 'Room deleted.';
            $noticeType = 'success';
        } catch (Throwable $error) {
            try { $mysqli->rollback(); } catch (Throwable $ignored) {}
            if ($error instanceof RuntimeException) {
                $notice = $error->getMessage();
            } else {
                error_log('Room deletion failed: ' . $error->getMessage());
                $notice = 'Room could not be deleted. Please try again.';
            }
        }
    }
}
function room_h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$sql = "SELECT r.id, r.seater, r.room_no, r.fees, r.posting_date, COALESCE(o.occupied, 0) AS occupied
        FROM rooms r
        LEFT JOIN (
            SELECT roomno, COUNT(*) AS occupied
            FROM registration
            WHERE booking_status = 'active'
            GROUP BY roomno
        ) o ON o.roomno = r.room_no
        ORDER BY r.room_no";
$rooms = $mysqli->query($sql);
?>
<!doctype html>
<html lang="en" class="no-js">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Manage Rooms</title>
	<link rel="stylesheet" href="css/font-awesome.min.css">
	<link rel="stylesheet" href="css/bootstrap.min.css">
	<link rel="stylesheet" href="css/dataTables.bootstrap.min.css">
	<link rel="stylesheet" href="css/bootstrap-social.css">
	<link rel="stylesheet" href="css/bootstrap-select.css">
	<link rel="stylesheet" href="css/fileinput.min.css">
	<link rel="stylesheet" href="css/awesome-bootstrap-checkbox.css">
	<link rel="stylesheet" href="css/style.css">
</head>
<body>
	<?php include('includes/header.php'); ?>
	<div class="ts-main-content">
		<?php include('includes/sidebar.php'); ?>
		<div class="content-wrapper"><div class="container-fluid">
			<div class="row"><div class="col-md-12">
				<h2 class="page-title" style="margin-top:4%">Manage Rooms</h2>
				<?php if ($notice !== '') { ?><div class="alert alert-<?php echo room_h($noticeType); ?>"><?php echo room_h($notice); ?></div><?php } ?>
				<div class="panel panel-default">
					<div class="panel-heading">Room Capacity and Occupancy</div>
					<div class="panel-body table-responsive">
						<table id="zctb" class="display table table-striped table-bordered table-hover" width="100%">
							<thead><tr><th>Room Number</th><th>Total Capacity</th><th>Occupied Seats</th><th>Available Seats</th><th>Monthly Fees</th><th>Occupancy Status</th><th>Actions</th></tr></thead>
							<tbody>
							<?php while ($room = $rooms->fetch_assoc()) {
								$capacity = max(0, (int)$room['seater']);
								$occupied = max(0, (int)$room['occupied']);
								$available = max(0, $capacity - $occupied);
								if ($occupied === 0) { $status = 'Available'; $badge = 'success'; }
								elseif ($available === 0) { $status = 'Full'; $badge = 'danger'; }
								else { $status = 'Partially Occupied'; $badge = 'info'; }
							?>
							<tr>
								<td><?php echo room_h($room['room_no']); ?></td>
								<td><?php echo $capacity; ?></td>
								<td><?php echo $occupied; ?></td>
								<td><?php echo $available; ?></td>
								<td><?php echo room_h($room['fees']); ?></td>
								<td><span class="label label-<?php echo $badge; ?>"><?php echo room_h($status); ?></span></td>
								<td>
									<a class="btn btn-xs btn-info" href="room-occupants.php?id=<?php echo (int)$room['id']; ?>">View Occupants</a>
									<a class="btn btn-xs btn-primary" href="edit-room.php?id=<?php echo (int)$room['id']; ?>">Edit</a>
									<form method="post" style="display:inline" onsubmit="return confirm('Delete this room? Rooms with booking history cannot be deleted.');">
										<input type="hidden" name="csrf" value="<?php echo room_h($_SESSION['room_csrf']); ?>">
										<input type="hidden" name="room_id" value="<?php echo (int)$room['id']; ?>">
										<button class="btn btn-xs btn-danger" type="submit" name="delete_room">Delete</button>
									</form>
								</td>
							</tr>
							<?php } ?>
							</tbody>
						</table>
					</div>
				</div>
			</div></div>
		</div></div>
	</div>
	<script src="js/jquery.min.js"></script><script src="js/bootstrap-select.min.js"></script><script src="js/bootstrap.min.js"></script><script src="js/jquery.dataTables.min.js"></script><script src="js/dataTables.bootstrap.min.js"></script><script src="js/main.js"></script>
</body>
</html>
