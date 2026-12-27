<?php
session_start();
include('includes/config.php');
require_once __DIR__ . '/../includes/password_security.php';
if(isset($_POST['login']))
{
$username=$_POST['username'];
$password=$_POST['password'];
$stmt=$mysqli->prepare("SELECT username,email,password,id FROM admin WHERE username=? OR email=? LIMIT 1");
                $stmt->bind_param('ss',$username,$username);
                $stmt->execute();
                $stmt->bind_result($accountUsername,$accountEmail,$storedPassword,$id);
                $rs=$stmt->fetch();
                $stmt->close();
                if($rs && hostel_authenticate_and_upgrade_password($mysqli, 'admin', (int)$id, (string)$storedPassword, (string)$password) && session_regenerate_id(true))
                {
                $_SESSION['id']=(int)$id;
				$_SESSION['role']='admin';
                //  $insert="INSERT into admin(adminid,ip)VALUES(?,?)";
   // $stmtins = $mysqli->prepare($insert);
   // $stmtins->bind_param('sH',$id,$uip);
    //$res=$stmtins->execute();
					header("location:dashboard.php");
				}

				else
				{
					echo "<script>alert('Invalid Username/Email or password');</script>";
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

	<title>Admin login</title>

	<link rel="stylesheet" href="css/font-awesome.min.css">
	<link rel="stylesheet" href="css/bootstrap.min.css">
	<link rel="stylesheet" href="css/dataTables.bootstrap.min.css">
	<link rel="stylesheet" href="css/bootstrap-social.css">
	<link rel="stylesheet" href="css/bootstrap-select.css">
	<link rel="stylesheet" href="css/fileinput.min.css">
	<link rel="stylesheet" href="css/awesome-bootstrap-checkbox.css">
	<link rel="stylesheet" href="css/style.css">
    <style>
        .login-page {
            position: relative;
            min-height: 100vh;
            height: auto;
            background-position: center;
            background-size: cover;
        }

        .login-shell {
            display: grid;
            grid-template-columns: 276px minmax(0, 1fr);
            min-height: 100vh;
        }

        .login-role-nav {
            padding: 34px 20px;
            background: rgba(18, 31, 48, 0.94);
            color: #fff;
        }

        .login-role-nav h2 {
            margin: 0 0 24px;
            color: #fff;
            font-size: 19px;
            font-weight: 600;
        }

        .login-role-links {
            display: grid;
            gap: 8px;
        }

        .login-role-link {
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 48px;
            padding: 12px 14px;
            border-left: 3px solid transparent;
            border-radius: 4px;
            color: #e7edf5;
            text-decoration: none;
            transition: background-color 150ms ease, color 150ms ease;
        }

        .login-role-link:hover,
        .login-role-link:focus {
            background: rgba(255, 255, 255, 0.12);
            color: #fff;
            text-decoration: none;
        }

        .login-role-link.is-active {
            border-left-color: #55b8f2;
            background: #1769aa;
            color: #fff;
            font-weight: 600;
        }

        .login-role-link .fa {
            width: 18px;
            text-align: center;
        }

        .login-page .form-content {
            display: flex;
            min-width: 0;
            align-items: center;
            justify-content: center;
            padding: 32px 24px;
        }

        .login-page .form-content > .container {
            width: 100%;
            max-width: 1000px;
        }

        .login-page .login-title {
            margin-top: 0;
            margin-bottom: 28px;
        }

        @media (max-width: 767px) {
            .login-shell {
                grid-template-columns: minmax(0, 1fr);
                align-content: start;
            }

            .login-role-nav {
                padding: 18px 20px;
            }

            .login-role-nav h2 {
                margin-bottom: 12px;
            }

            .login-role-links {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .login-page .form-content {
                padding: 28px 16px;
            }
        }

        @media (max-width: 420px) {
            .login-role-links {
                grid-template-columns: minmax(0, 1fr);
            }
        }
    </style>
</head>
<body>
	
	<div class="login-page bk-img" style="background-image: url(img/login-bg.jpg);">
		<div class="login-shell">
			<aside class="login-role-nav" aria-label="Login options">
				<h2>Sign in as</h2>
				<nav class="login-role-links">
					<a class="login-role-link" href="../index.php">
						<i class="fa fa-user" aria-hidden="true"></i><span>Student Login</span>
					</a>
					<a class="login-role-link is-active" href="./index.php" aria-current="page">
						<i class="fa fa-lock" aria-hidden="true"></i><span>Administrator Login</span>
					</a>
					<a class="login-role-link" href="../chief-warden-login.php">
						<i class="fa fa-shield" aria-hidden="true"></i><span>Chief Warden Login</span>
					</a>
					<a class="login-role-link" href="../principal-login.php">
						<i class="fa fa-university" aria-hidden="true"></i><span>Principal Login</span>
					</a>
				</nav>
			</aside>
			<main class="form-content">
			<div class="container">
				<div class="row">
					<div class="col-md-6 col-md-offset-3">
						<h1 class="login-title text-center text-bold text-light mt-4x">Hostel Management System</h1>
						<div class="well row pt-2x pb-3x bk-light">
							<div class="col-md-8 col-md-offset-2">
							
								<form action="" class="mt" method="post">
									<label for="" class="text-uppercase text-sm">Your Username or Email</label>
									<input type="text" placeholder="Username" name="username" class="form-control mb">
									<label for="" class="text-uppercase text-sm">Password</label>
									<input type="password" placeholder="Password" name="password" class="form-control mb">
									

									<input type="submit" name="login" class="btn btn-primary btn-block" value="login" >
								</form>
							</div>
						</div>
					</div>
				</div>
			</div>
			</main>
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
