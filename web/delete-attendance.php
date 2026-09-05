<?php
require_once "db.php";
include "auth.php";

if (isset($_GET['id']) && !empty($_GET['id'])) {
    $record_id = intval($_GET['id']);

    $stmt = mysqli_prepare($conn, "DELETE FROM attendance_record WHERE record_id = ?");
    mysqli_stmt_bind_param($stmt, "i", $record_id);
    
    if (mysqli_stmt_execute($stmt)) {
        header("Location: attendance-logging.php?status=deleted");
    } else {
        echo "Error deleting record: " . mysqli_error($conn);
    }
    
    mysqli_stmt_close($stmt);
    exit();
} else {
    header("Location: attendance-logging.php");
    exit();
}
?>