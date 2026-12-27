<?php

$dbuser = 'root';
$dbpass = '';
$host = 'localhost';
$db = 'hostel';

$mysqli = new mysqli($host, $dbuser, $dbpass, $db);
if ($mysqli->connect_error) {
    die('Database connection failed. Check the local database configuration.');
}
$mysqli->set_charset('utf8mb4');
