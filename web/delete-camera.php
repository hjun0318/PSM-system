<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['camera_id'])) {
        $camera_id = intval($_POST['camera_id']);
        
        $stmt = mysqli_prepare($conn, "DELETE FROM camera WHERE camera_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $camera_id);
        
        if (mysqli_stmt_execute($stmt)) {
            header("Location: camera-management.php?status=deleted");
        } else {
            header("Location: camera-management.php?status=error");
        }
        
        mysqli_stmt_close($stmt);
        exit();
    }
    
    header("Location: camera-management.php");
    exit();
?>