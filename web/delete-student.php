<?php
    require_once "db.php";
    include "auth.php";

    // Helper function to delete a folder and all its contents
    function deleteDirectory($dir) {
        if (!file_exists($dir)) {
            return true;
        }
        if (!is_dir($dir)) {
            return unlink($dir);
        }
        foreach (scandir($dir) as $item) {
            if ($item == '.' || $item == '..') {
                continue;
            }
            if (!deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) {
                return false;
            }
        }
        return rmdir($dir);
    }

    if (isset($_GET['id'])) {
        $user_id = intval($_GET['id']);
        
        // Start a transaction to ensure all deletions succeed or fail together safely
        mysqli_begin_transaction($conn);
        
        try {
            // 1. Fetch the matric_id first (we need this to delete child records tied to the student)
            $query = "SELECT matric_id FROM student WHERE user_id = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, "i", $user_id);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            
            if ($row = mysqli_fetch_assoc($result)) {
                $matric_id = $row['matric_id'];
                
                // 2. Delete from attendance_record
                $stmt_attn = mysqli_prepare($conn, "DELETE FROM attendance_record WHERE matric_id = ?");
                mysqli_stmt_bind_param($stmt_attn, "s", $matric_id);
                mysqli_stmt_execute($stmt_attn);
                mysqli_stmt_close($stmt_attn);
                
                // 3. Delete from registered_course
                $stmt_course = mysqli_prepare($conn, "DELETE FROM registered_course WHERE matric_id = ?");
                mysqli_stmt_bind_param($stmt_course, "s", $matric_id);
                mysqli_stmt_execute($stmt_course);
                mysqli_stmt_close($stmt_course);
            }
            mysqli_stmt_close($stmt);
            
            // 4. Delete from notification
            $stmt_notif = mysqli_prepare($conn, "DELETE FROM notification WHERE user_id = ?");
            mysqli_stmt_bind_param($stmt_notif, "i", $user_id);
            mysqli_stmt_execute($stmt_notif);
            mysqli_stmt_close($stmt_notif);

            // 5. Delete from face_embedding (using 's' for string binding based on varchar(50))
            $stmt_embedding = mysqli_prepare($conn, "DELETE FROM facial_embedding WHERE user_id = ?");
            mysqli_stmt_bind_param($stmt_embedding, "i", $user_id);
            mysqli_stmt_execute($stmt_embedding);
            mysqli_stmt_close($stmt_embedding);
            
            // 5. Delete from student
            $stmt_student = mysqli_prepare($conn, "DELETE FROM student WHERE user_id = ?");
            mysqli_stmt_bind_param($stmt_student, "i", $user_id);
            mysqli_stmt_execute($stmt_student);
            mysqli_stmt_close($stmt_student);
            
            // 6. Delete from users
            $stmt_users = mysqli_prepare($conn, "DELETE FROM users WHERE user_id = ?");
            mysqli_stmt_bind_param($stmt_users, "i", $user_id);
            mysqli_stmt_execute($stmt_users);
            mysqli_stmt_close($stmt_users);
            
            // 7. Commit the transaction if everything was successful
            mysqli_commit($conn);
            
            // 8. Delete the user's face directory from the server
            $target_dir = '/app/shared/temp/' . $user_id;
            deleteDirectory($target_dir);
            
            // Redirect back to the list with success
            header("Location: student-management.php?status=deleted");
            exit();
            
        } catch (mysqli_sql_exception $exception) {
            // If any query fails, rollback all changes so the database isn't corrupted
            mysqli_rollback($conn);
            die("Database deletion error: " . $exception->getMessage());
        }
    } else {
        header("Location: student-management.php");
        exit();
    }
?>