<?php
    require_once "db.php";
    
    $error_msg = "";

    if(isset($_POST['email']) && isset($_POST['password'])) {
        session_start();
        $email = trim($_POST['email']);
        $hashedpassword = hash('sha256', $_POST['password']);

        if (empty($email) && empty($hashedpassword)) {
            exit();
        } else {
            if (isset($_POST['email'])) {
                if (!str_ends_with(strtolower($email), '@student.uthm.edu.my') && !str_ends_with(strtolower($email), '@uthm.edu.my') && ($email !== 'admin') && ($email !== 'exam')) {
                    $error_msg = "Invalid email domain. Please use a UTHM email address.";
                } else {
                    // LEFT JOIN the student table to fetch matric_id if the user is a student
                    $query = "SELECT u.*, s.matric_id 
                              FROM users u 
                              LEFT JOIN student s ON u.user_id = s.user_id 
                              WHERE u.email=? AND u.password=?";
                              
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, "ss", $email, $hashedpassword);
                    mysqli_stmt_execute($stmt);

                    $result = mysqli_stmt_get_result($stmt);

                    if (mysqli_num_rows($result) == 1) {
                        $row = mysqli_fetch_assoc($result);
                        $_SESSION['user_id'] = $row['user_id'];
                        $_SESSION['name'] = $row['name'];
                        $_SESSION['email'] = $row['email'];
                        $_SESSION['role'] = $row['role'];
                        // Set matric_id if it exists, otherwise null
                        $_SESSION['matric_id'] = $row['matric_id'] ?? null; 
                                         
                        header("Location: homepage.php");
                        exit();
                    } else {
                        $error_msg = "Invalid email or password";
                    }
                }
            }
        }
        mysqli_close($conn);
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/login.css">
</head>
<body>

    <div style="display: flex; flex-direction: column;">
        <div class="login-card">
            <div class="login-header">
                <h1>System Login</h1>
                <p>Sign in with your UTHM account</p>
            </div>
    
            <?php if (!empty($error_msg)): ?>
            <div class="error-message">
                <?php echo $error_msg; ?>
            </div>
            <?php endif; ?>
    
            <form method="POST" action="index.php" class="login-form">
                <div class="form-group">
                    <label for="email">Email</label>
                    <input required type="text" name="email" id="email" 
                           placeholder="xxxxxxx@student.uthm.edu.my" 
                           value="<?php echo isset($_POST['email']) ? htmlspecialchars($_POST['email']) : ''; ?>">
                </div>
                                     
                <div class="form-group">
                    <label for="password">Password</label>
                    <div style="position: relative; display: flex; align-items: center;">
                        <input required type="password" name="password" id="password" 
                               placeholder="••••••••" 
                               style="width: 100%; padding-right: 2.5rem; box-sizing: border-box;">
                        
                        <button type="button" id="togglePassword" tabindex="-1" style="position: absolute; right: 0.75rem; background: transparent; border: none; cursor: pointer; color: #6b7280; display: flex; align-items: center; justify-content: center; padding: 0;">
                            <svg id="eyeIcon" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                            </svg>
                        </button>
                    </div>
                </div>
    
                <button type="submit" class="btn-submit">
                    Login
                </button>
            </form>
        </div>

        <?php 
        $quickAdminEmail = "admin";
        $quickAdminPwd = "admin";
        $quickInvigilatorEmail = "exam";
        $quickInvigilatorPwd = "exam";
        $quickStudentEmail = "demo1@student.uthm.edu.my";
        $quickStudentPwd = "1234";
        ?>
    
        <div class="login-card" style="display: flex; flex-direction: column; row-gap: 10px;">
            <div>
                <p>Quick Login</p>
            </div>

            <div  style="display: flex; flex-direction: row; column-gap: 10px;">
                <div class="form-group">
                    <form action="index.php" method="post">
                        <input type="text" name="email" value="<?= $quickAdminEmail ?>" style="display: none;">
                        <input type="password" name="password" value="<?= $quickAdminPwd ?>" style="display: none;">
                        <button type="submit" class="btn-submit">
                            Admin
                        </button>
                    </form>
                </div>
        
                <div class="form-group">
                    <form action="index.php" method="post">
                        <input type="text" name="email" value="<?= $quickInvigilatorEmail ?>" style="display: none;">
                        <input type="password" name="password" value="<?= $quickInvigilatorPwd ?>" style="display: none;">
                        <button type="submit" class="btn-submit">
                            Invigilator
                        </button>
                    </form>
                </div>
        
                <div class="form-group">
                    <form action="index.php" method="post">
                        <input type="text" name="email" value="<?= $quickStudentEmail ?>" style="display: none;">
                        <input type="password" name="password" value="<?= $quickStudentPwd ?>" style="display: none;">
                        <button type="submit" class="btn-submit">
                            Student
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const togglePassword = document.getElementById('togglePassword');
            const passwordInput = document.getElementById('password');
            const eyeIcon = document.getElementById('eyeIcon');

            // SVGs for the two states
            const svgEyeOpen = '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>';
            const svgEyeClosed = '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"></path>';

            togglePassword.addEventListener('click', function () {
                // Toggle the type attribute
                const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
                passwordInput.setAttribute('type', type);
                
                // Toggle the eye icon
                if (type === 'password') {
                    eyeIcon.innerHTML = svgEyeOpen;
                    togglePassword.style.color = '#6b7280'; // gray
                } else {
                    eyeIcon.innerHTML = svgEyeClosed;
                    togglePassword.style.color = '#2563eb'; // blue highlight when exposed
                }
            });
        });
    </script>
</body>
</html>