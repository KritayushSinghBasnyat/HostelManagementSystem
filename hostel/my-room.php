<?php
session_start();
date_default_timezone_set('Asia/Kolkata');
require_once('includes/config.php');
require_once('includes/feature_security.php');
require_once(__DIR__ . '/includes/booking.php');
$studentId = hostel_require_student($mysqli);
$student = hostel_get_student($mysqli, $studentId);
$message = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_booking'])) {
    if (!hostel_verify_csrf($_POST['csrf'] ?? null)) {
        $message = 'Your request expired. Refresh the page and try again.';
    } else {
        try {
            $mysqli->begin_transaction();
            $lock = $mysqli->prepare('SELECT id FROM userregistration WHERE id = ? FOR UPDATE');
            $lock->bind_param('i', $studentId);
            $lock->execute();
            $lock->get_result()->fetch_assoc();
            $lock->close();
            $booking = hostel_get_active_booking($mysqli, $student);
            if (!$booking) {
                throw new RuntimeException('You do not have an active room booking to cancel.');
            }
            $update = $mysqli->prepare("UPDATE registration SET booking_status='cancelled' WHERE id=? AND booking_status='active'");
            $update->bind_param('i', $booking['id']);
            $update->execute();
            if ($update->affected_rows !== 1) {
                throw new RuntimeException('This booking has already been cancelled or changed.');
            }
            $update->close();
            $mysqli->commit();
            $success = true;
            $message = 'Booking cancelled. The room seat is now available.';
        } catch (Throwable $error) {
            try { $mysqli->rollback(); } catch (Throwable $ignored) {}
            if ($error instanceof RuntimeException) {
                $message = $error->getMessage();
            } else {
                error_log('Student booking cancellation failed: ' . $error->getMessage());
                $message = 'The booking could not be cancelled. Please try again.';
            }
        }
    }
}
$booking = hostel_get_active_booking($mysqli, $student);
$room = null;
$availability = null;
if ($booking) {
    $stmt = $mysqli->prepare('SELECT id, room_no, seater, fees FROM rooms WHERE room_no=?');
    $stmt->bind_param('i', $booking['roomno']);
    $stmt->execute();
    $room = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $availability = hostel_room_availability($mysqli, (int)$booking['roomno']);
}
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>My Room</title>
<link rel="stylesheet" href="css/font-awesome.min.css"><link rel="stylesheet" href="css/bootstrap.min.css"><link rel="stylesheet" href="css/style.css"></head><body>
<?php include('includes/header.php'); ?><div class="ts-main-content"><?php include('includes/sidebar.php'); ?><div class="content-wrapper"><div class="container-fluid">
<h2 class="page-title" style="margin-top:4%">My Room / Cancel Booking</h2>
<?php if ($message !== '') { ?><div class="alert alert-<?php echo $success ? 'success' : 'warning'; ?>"><?php echo hostel_h($message); ?></div><?php } ?>
<?php if (!$booking || !$room) { ?>
<div class="alert alert-info">You have no active room booking.</div><a class="btn btn-primary" href="book-hostel.php">Browse available rooms</a>
<?php } else { ?>
<div class="panel panel-default"><div class="panel-heading">Active Room Booking</div><div class="panel-body"><div class="table-responsive"><table class="table table-bordered">
<tr><th>Room Number</th><td><?php echo hostel_h($room['room_no']); ?></td></tr>
<tr><th>Room Capacity</th><td><?php echo (int)$room['seater']; ?></td></tr>
<tr><th>Monthly Hostel Fee</th><td><?php echo hostel_h(number_format((float)$room['fees'],2)); ?></td></tr>
<tr><th>Booking Date</th><td><?php echo hostel_h($booking['postingDate']); ?></td></tr>
<tr><th>Booking Status</th><td><span class="label label-success">Active</span></td></tr>
<tr><th>Available Seats</th><td><?php echo (int)($availability['available'] ?? 0); ?></td></tr>
</table></div>
<form method="post" onsubmit="return confirm('Cancel this room booking? The occupied seat will be released and become available to another student.');">
<input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>">
<button class="btn btn-danger" type="submit" name="cancel_booking">Cancel Booking</button>
</form>
</div></div>
<?php } ?>
</div></div></div></body></html>
