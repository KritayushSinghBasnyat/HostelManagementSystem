<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/feature_security.php';
require_once __DIR__ . '/includes/complaint_workflow.php';
hostel_complaint_start_session();
$requiredRole = isset($hostel_complaint_required_login_role) && hostel_complaint_is_staff_role($hostel_complaint_required_login_role)
    ? $hostel_complaint_required_login_role : null;

if (($_SESSION['complaint_staff_id'] ?? 0) > 0) {
    header('Location: complaint-staff-dashboard.php');
    exit;
}

$error = (string)($_SESSION['complaint_staff_notice'] ?? '');
unset($_SESSION['complaint_staff_notice']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hostel_verify_csrf($_POST['csrf'] ?? null)) {
        $error = 'Your request expired. Refresh and try again.';
    } else {
        try {
            $username = trim(hostel_complaint_input_string($_POST['username'] ?? '', 'Username'));
            $password = hostel_complaint_input_string($_POST['password'] ?? '', 'Password');
            if (hostel_complaint_staff_login($mysqli, $username, $password, $requiredRole)) {
                $_SESSION['hostel_csrf'] = bin2hex(random_bytes(32));
                header('Location: complaint-staff-dashboard.php');
                exit;
            }
            $error = 'Invalid username or password.';
        } catch (Throwable $exception) {
            error_log('Complaint staff login failed: ' . $exception->getMessage());
            $error = 'Staff sign in is temporarily unavailable.';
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
	<meta name="theme-color" content="#3e454c">
	<title><?php echo $requiredRole === null ? 'Complaint Authority' : hostel_h(ucwords(str_replace('_', ' ', $requiredRole))); ?> Login</title>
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
	<?php include __DIR__ . '/includes/header.php'; ?>
	<div class="ts-main-content">
		<?php include __DIR__ . '/includes/sidebar.php'; ?>
		<div class="content-wrapper">
			<div class="container-fluid">
				<div class="row">
					<div class="col-md-12">
						<h2 class="page-title"><?php echo $requiredRole === null ? 'Complaint Authority' : hostel_h(ucwords(str_replace('_', ' ', $requiredRole))); ?> Login</h2>
						<div class="row">
							<div class="col-md-6 col-md-offset-3">
								<div class="well row pt-2x pb-3x bk-light">
									<div class="col-md-10 col-md-offset-1">
										<?php if ($error !== ''): ?><div class="alert alert-warning" role="alert"><?php echo hostel_h($error); ?></div><?php endif; ?>
										<form method="post" class="mt" autocomplete="on">
											<input type="hidden" name="csrf" value="<?php echo hostel_h(hostel_csrf_token()); ?>">
											<label for="username" class="text-uppercase text-sm">Username</label>
											<input class="form-control mb" id="username" name="username" autocomplete="username" required maxlength="100">
											<label for="password" class="text-uppercase text-sm">Password</label>
											<input class="form-control mb" id="password" name="password" type="password" autocomplete="current-password" required>
											<button class="btn btn-primary btn-block" type="submit">Sign in</button>
										</form>
										<p class="text-center" style="margin-top:18px">
											<a href="chief-warden-login.php">Chief Warden Login</a> &middot;
											<a href="principal-login.php">Principal Login</a> &middot;
											<a href="complaint-staff-login.php">Complaint Authority Login</a>
										</p>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
	</div>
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
