<?php
require_once "db.php";
include "auth.php";

if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
    header("Location: dashboard.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['device_id'])) {
    $device_id = intval($_POST['device_id']);
    if ($device_id > 0) {
        $stmt = mysqli_prepare($conn, "DELETE FROM alert_device WHERE device_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $device_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

header("Location: alert-device-management.php?status=deleted");
exit();
