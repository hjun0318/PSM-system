<?php
require_once "db.php";
include "auth.php";

// Ensure only admins can delete exams
$user_role = isset($_SESSION['role']) ? strtolower($_SESSION['role']) : '';
if ($user_role !== 'administrator' && $user_role !== 'admin') {
    die("Unauthorized access.");
}

if (isset($_GET['id']) && !empty($_GET['id'])) {
    $session_id = intval($_GET['id']);

    mysqli_begin_transaction($conn);

    try {
        // 1. Delete associated attendance records first to avoid foreign key constraints
        $stmt_attn = mysqli_prepare($conn, "DELETE FROM attendance_record WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt_attn, "i", $session_id);
        mysqli_stmt_execute($stmt_attn);
        mysqli_stmt_close($stmt_attn);

        // 2. Delete associated generated reports if any
        $stmt_report = mysqli_prepare($conn, "DELETE FROM report WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt_report, "i", $session_id);
        mysqli_stmt_execute($stmt_report);
        mysqli_stmt_close($stmt_report);

        // 3. Delete the actual exam session
        $stmt_exam = mysqli_prepare($conn, "DELETE FROM exam_session WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt_exam, "i", $session_id);
        mysqli_stmt_execute($stmt_exam);
        mysqli_stmt_close($stmt_exam);

        // Commit transaction
        mysqli_commit($conn);
        
        // Redirect back with success flag (you can catch this flag in exam-scheduling.php if you want to show a banner)
        header("Location: exam-scheduling.php?status=deleted");
        exit();

    } catch (mysqli_sql_exception $exception) {
        mysqli_rollback($conn);
        die("Database deletion error: " . $exception->getMessage());
    }
} else {
    header("Location: exam-scheduling.php");
    exit();
}
?>