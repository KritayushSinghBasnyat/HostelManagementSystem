
<?php
$publicStudentPages = ['index.php', 'login.php', 'registration.php', 'forgot-password.php', 'chief-warden-login.php', 'principal-login.php', 'complaint-staff-login.php'];
$currentStudentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
if ((int)($_SESSION['id'] ?? 0) > 0 && ($_SESSION['role'] ?? '') === 'student'
    && !in_array($currentStudentPage, $publicStudentPages, true)) { ?><div class="brand clearfix">
		<a href="#" class="logo" style="font-size:16px; color:#fff">Hostel Management System</a>
		<span class="menu-btn"><i class="fa fa-bars"></i></span>
		<ul class="ts-profile-nav">
			<li class="ts-account">
				<a href="#"><img src="img/ts-avatar.jpg" class="ts-avatar hidden-side" alt=""> Account <i class="fa fa-angle-down hidden-side"></i></a>
				<ul>
					<li><a href="my-profile.php">My Account</a></li>
					<li><a href="logout.php">Logout</a></li>
				</ul>
			</li>
		</ul>
	</div>

<?php
} else { ?>
<div class="brand clearfix">
		<a href="#" class="logo" style="font-size:16px;">Hostel Management System</a>
		<span class="menu-btn"><i class="fa fa-bars"></i></span>
		
	</div>
	<?php } ?>
