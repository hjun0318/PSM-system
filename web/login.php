<?php
    session_start();
    require_once "db.php";

    $email = $_POST['email'] ?? '';
    $hashedpassword = hash('sha256', $_POST['password'] ?? '');

    if (empty($email) || empty($hashedpassword)) {
        header("Location: index.php?error=missing_credentials");
        exit();
    }

    $stmt = mysqli_prepare($conn, "SELECT u.*, s.matric_id FROM users u LEFT JOIN student s ON u.user_id = s.user_id WHERE u.email=? AND u.password=?");
    mysqli_stmt_bind_param($stmt, "ss", $email, $hashedpassword);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    if (mysqli_num_rows($result) == 1) {
        $row = mysqli_fetch_assoc($result);
        $_SESSION['user_id'] = $row['user_id'];
        $_SESSION['email'] = $row['email'];
        $_SESSION['name'] = $row['name'];
        $_SESSION['role'] = $row['role'];
        $_SESSION['matric_id'] = $row['matric_id'] ?? null;

        header("Location: homepage.php");
    } else {
        echo "Invalid Username or Password";
        echo '<meta http-equiv="refresh" content=3;url=index.php>';
    }
?>