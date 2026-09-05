<?php
    session_start();

    $conn = mysqli_connect("localhost", "root", "", "psm");

    if (!$conn) {
        die("Connection failed");
    }

    $email = $_POST['email'];
    $hashedpassword = hash('sha256', $_POST['password']);

    if (empty($email) && empty($hashedpassword)) {
        exit();
    }

    $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE email=? AND password=?");
    mysqli_stmt_bind_param($stmt, "ss", $email, $hashedpassword);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    if (mysqli_num_rows($result) == 1) {
        $row = mysqli_fetch_assoc($result);
        $_SESSION['email'] = $row['email'];
        // $_SESSION['name'] = $row['name'];
        $_SESSION['role'] = $row['role'];

        header("Location: homepage.php");
    } else {
        echo "Invalid Username or Password";
        echo '<meta http-equiv="refresh" content=3;url=index.php>';
    }
?>