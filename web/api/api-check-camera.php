<?php
    require_once __DIR__ . "/../db.php";
    session_start();
    session_write_close(); // CRITICAL FIX: Releases the session lock immediately so the UI doesn't freeze

    if (!isset($_SESSION['user_id']) || !in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header('Content-Type: application/json');
        echo json_encode(["error" => "Unauthorized"]);
        exit();
    }

    // Since Python handles the actual monitoring, we only need to read the latest DB status
    $statuses = [];
    $query = mysqli_query($conn, "SELECT camera_id, operational_status FROM camera");
    
    while ($row = mysqli_fetch_assoc($query)) {
        $statuses[$row['camera_id']] = strtolower($row['operational_status']);
    }

    header('Content-Type: application/json');
    echo json_encode(["status" => "success", "data" => $statuses]);
    exit();
?>