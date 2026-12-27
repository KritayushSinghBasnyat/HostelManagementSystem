<nav class="ts-sidebar">
			<ul class="ts-sidebar-menu">
			
				<li class="ts-label">Main</li>
				<li><a href="dashboard.php"><i class="fa fa-dashboard"></i> Dashboard</a></li>
					<li><a href="#"><i class="fa fa-files-o"></i> Courses</a>
					<ul>
						<li><a href="add-courses.php">Add Courses</a></li>
						<li><a href="manage-courses.php">Manage Courses</a></li>
					</ul>
				</li>
					<li><a href="#"><i class="fa fa-desktop"></i> Rooms</a>
					<ul>
						<li><a href="create-room.php">Add a Room</a></li>
						<li><a href="manage-rooms.php">Manage Rooms</a></li>
					</ul>
				</li>

				<li><a href="registration.php"><i class="fa fa-user"></i>Enroll Student &amp; Book Room</a></li>
				<li><a href="manage-students.php"><i class="fa fa-users"></i>Manage Students</a></li>
				<?php
				$adminBadges = [];
				if (isset($mysqli) && $mysqli instanceof mysqli) require_once __DIR__ . '/../../includes/notifications.php';
				if (($_SESSION['role'] ?? '') === 'admin' && isset($mysqli) && $mysqli instanceof mysqli) {
					$adminBadges = hostel_admin_notification_counts($mysqli);
				}
				?>
				<li><a href="fines.php"><i class="fa fa-money"></i>Fines <?php echo hostel_badge($adminBadges['fines'] ?? 0); ?></a></li>
				<li><a href="leave-applications.php"><i class="fa fa-calendar"></i>Leave Applications <?php echo hostel_badge($adminBadges['leave_applications'] ?? 0); ?></a></li>
				<li><a href="complaint-box.php"><i class="fa fa-comments"></i>Complaint Box <?php echo hostel_badge($adminBadges['complaints'] ?? 0); ?></a></li>
				<li><a href="access-log.php"><i class="fa fa-file"></i>User Access logs</a></li>

			
		</nav>
