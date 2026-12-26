<?php
// 1. Force PHP to use Malaysia time globally for all date() functions
date_default_timezone_set('Asia/Kuala_Lumpur');

$host = "db"; 
$user = "root"; 
$pass = "psm"; 
$dbname = "psm_db"; 

$conn = mysqli_connect($host, $user, $pass, $dbname);

if (!$conn) {
    die("Connection failed: " . mysqli_connect_error());
}

// 2. Force the MariaDB database to use Malaysia time for all NOW() and timestamp inserts
mysqli_query($conn, "SET time_zone = '+08:00'");

function send_notification($conn, $user_id, $message, $type = 'Notice') {
    $created_at = date('Y-m-d H:i:s');
    $stmt = mysqli_prepare($conn, "INSERT INTO notification (user_id, message, type, created_at) VALUES (?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "isss", $user_id, $message, $type, $created_at);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function ensure_attendance_leave_column($conn) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM attendance_record LIKE 'leave_time'");
    if ($res && mysqli_num_rows($res) === 0) {
        @mysqli_query($conn, "ALTER TABLE attendance_record ADD COLUMN leave_time DATETIME NULL DEFAULT NULL AFTER timestamp");
    }
}

function ensure_registered_course_section_column($conn) {
    static $checked = false;
    if ($checked) return true;
    $checked = true;
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM registered_course LIKE 'section_id'");
    if ($res && mysqli_num_rows($res) === 0) {
        @mysqli_query($conn, "ALTER TABLE registered_course ADD COLUMN section_id INT NULL DEFAULT NULL");
        @mysqli_query($conn, "ALTER TABLE registered_course ADD INDEX idx_registered_course_section (section_id)");
    }
    // Ensure real Foreign Key constraint referencing course_section(section_id)
    $fk_res = @mysqli_query($conn, "
        SELECT CONSTRAINT_NAME
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'registered_course'
          AND COLUMN_NAME = 'section_id'
          AND REFERENCED_TABLE_NAME = 'course_section'
        LIMIT 1
    ");
    if ($fk_res && mysqli_num_rows($fk_res) === 0) {
        // Null out any orphaned section_ids so adding the FK never fails
        @mysqli_query($conn, "
            UPDATE registered_course rc
            LEFT JOIN course_section cs ON rc.section_id = cs.section_id
            SET rc.section_id = NULL
            WHERE rc.section_id IS NOT NULL AND cs.section_id IS NULL
        ");
        @mysqli_query($conn, "
            ALTER TABLE registered_course
            ADD CONSTRAINT fk_registered_course_section
            FOREIGN KEY (section_id) REFERENCES course_section(section_id)
            ON DELETE SET NULL ON UPDATE CASCADE
        ");
    }
    return true;
}

function ensure_exam_hall_layout_grid_column($conn) {
    static $checked = false;
    if ($checked) return true;
    $checked = true;
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM exam_hall LIKE 'layout_grid'");
    if ($res && mysqli_num_rows($res) === 0) {
        @mysqli_query($conn, "ALTER TABLE exam_hall ADD COLUMN layout_grid LONGTEXT NULL DEFAULT NULL AFTER layout_cols");
    }
    return true;
}

function ensure_camera_source_type_column($conn) {
    static $checked = false;
    if ($checked) return true;
    $checked = true;
    $res1 = @mysqli_query($conn, "SHOW COLUMNS FROM camera LIKE 'source_type'");
    if ($res1 && mysqli_num_rows($res1) === 0) {
        @mysqli_query($conn, "ALTER TABLE camera ADD COLUMN source_type VARCHAR(20) NOT NULL DEFAULT 'rtsp' AFTER rtsp");
    }
    $res2 = @mysqli_query($conn, "SHOW COLUMNS FROM camera LIKE 'last_seen'");
    if ($res2 && mysqli_num_rows($res2) === 0) {
        @mysqli_query($conn, "ALTER TABLE camera ADD COLUMN last_seen DATETIME NULL DEFAULT NULL AFTER operational_status");
    }
    return true;
}

function psm_demo_mode_flag_path($hall_id) {
    $hall_id = intval($hall_id);
    $shared_root = is_dir('/app/shared') ? '/app/shared' : (dirname(__DIR__) . '/shared');
    $dir = $shared_root . '/demo_mode';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    return $dir . "/hall_{$hall_id}.flag";
}

function is_hall_demo_mode($hall_id) {
    $hall_id = intval($hall_id);
    if ($hall_id <= 0) return false;
    return is_file(psm_demo_mode_flag_path($hall_id)) || is_file("/tmp/psm_demo_mode_hall_{$hall_id}");
}
?>