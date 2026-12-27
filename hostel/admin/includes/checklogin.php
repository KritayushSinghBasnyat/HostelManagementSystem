<?php
require_once __DIR__ . '/../../includes/feature_security.php';

function check_login(): int
{
    global $mysqli;
    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        header('Location: index.php');
        exit;
    }

    return hostel_require_admin($mysqli);
}
?>
