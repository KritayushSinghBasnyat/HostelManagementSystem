<nav class="ts-sidebar">
			<ul class="ts-sidebar-menu">
			
				<li class="ts-label">Main</li>
				<?php
				$publicStudentPages = ['index.php', 'login.php', 'registration.php', 'forgot-password.php', 'chief-warden-login.php', 'principal-login.php', 'complaint-staff-login.php'];
				$currentStudentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
				$showStudentNavigation = (int)($_SESSION['id'] ?? 0) > 0
					&& ($_SESSION['role'] ?? '') === 'student'
					&& !in_array($currentStudentPage, $publicStudentPages, true);
				if ($showStudentNavigation) { ?>
					<?php
					$studentBadges = [];
					if (isset($mysqli) && $mysqli instanceof mysqli) require_once __DIR__ . '/notifications.php';
					if (($_SESSION['role'] ?? '') === 'student' && isset($mysqli) && $mysqli instanceof mysqli) {
						$studentBadges = hostel_student_notification_counts($mysqli);
					}
					?>
					<li><a href="dashboard.php"><i class="fa fa-desktop"></i>Dashboard</a></li>

<li><a href="book-hostel.php"><i class="fa fa-file-o"></i>Book Hostel</a></li>
<li><a href="my-room.php"><i class="fa fa-bed"></i>My Room / Cancel Booking</a></li>
<li><a href="room-details.php"><i class="fa fa-file-o"></i>Room Details</a></li>
<li><a href="my-fines.php"><i class="fa fa-money"></i>My Fines <?php echo hostel_badge($studentBadges['fines'] ?? 0); ?></a></li>
<li><a href="leave-application.php"><i class="fa fa-calendar"></i>Leave Application <?php echo hostel_badge($studentBadges['leave_decisions'] ?? 0); ?></a></li>
<li><a href="complaints.php"><i class="fa fa-comment"></i>Complaints <?php echo hostel_badge($studentBadges['complaint_updates'] ?? 0); ?></a></li>
<li><a href="my-profile.php"><i class="fa fa-user"></i> My Profile</a></li>
<li><a href="change-password.php"><i class="fa fa-files-o"></i>Change Password</a></li>
<li><a href="access-log.php"><i class="fa fa-file-o"></i>Access log</a></li>
<?php } else { ?>
				
				<li><a href="registration.php"><i class="fa fa-files-o"></i> User Registration</a></li>
				<li><a href="index.php"><i class="fa fa-users"></i> User Login</a></li>
				<li><a href="admin"><i class="fa fa-user"></i> Admin Login</a></li>
				<li><a href="chief-warden-login.php"><i class="fa fa-shield"></i> Chief Warden Login</a></li>
				<li><a href="principal-login.php"><i class="fa fa-shield"></i> Principal Login</a></li>
				<?php } ?>

			</ul>
		</nav>
