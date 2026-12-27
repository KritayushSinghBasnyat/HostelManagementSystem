<?php 
session_start();
$aid=$_SESSION['id'];
require_once("includes/config.php");
require_once("../includes/booking.php");
if(!empty($_POST["roomno"])) 
{
$roomno=filter_var($_POST["roomno"], FILTER_VALIDATE_INT);
$availability=$roomno ? hostel_room_availability($mysqli, (int)$roomno) : null;
if(!$availability)
	echo "<span style='color:red'>Room not found.</span>";
elseif($availability['available']>0)
	echo "<span style='color:green'>".(int)$availability['available']." seat(s) available.</span>";
else
	echo "<span style='color:red'>Room is full.</span>";
}

//For Email
if(!empty($_POST["emailid"])) {
	$email= $_POST["emailid"];
	if (filter_var($email, FILTER_VALIDATE_EMAIL)===false) {

		echo "error : You did not enter a valid email.";
	}
	else {
		$result ="SELECT count(*) FROM userRegistration WHERE email=?";
		$stmt = $mysqli->prepare($result);
		$stmt->bind_param('s',$email);
		$stmt->execute();
$stmt->bind_result($count);
$stmt->fetch();
$stmt->close();
if($count>0)
{
echo "<span style='color:red'> Email already exist. Please try again.</span>";
}
}
}
// For Registration Number
if(!empty($_POST["regno"])) {
	$regno= $_POST["regno"];

		$result ="SELECT count(*) FROM userRegistration WHERE regNo=?";
		$stmt = $mysqli->prepare($result);
		$stmt->bind_param('s',$regno);
		$stmt->execute();
$stmt->bind_result($count);
$stmt->fetch();
$stmt->close();
if($count>0)
{
echo "<span style='color:red'> Registration number already exist. Please try again .</span>";
}

}


?>
