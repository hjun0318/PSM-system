<?php
    require_once "db.php";
    session_start();

    if (!isset($_SESSION['user_id']) || !in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        echo json_encode(["error" => "Unauthorized"]);
        exit();
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['camera_id']) && isset($_POST['rtsp'])) {
        $cam_id = intval($_POST['camera_id']);
        $url = trim($_POST['rtsp']);

        // Parse the IP and Port
        $parsed = parse_url($url);
        $host = $parsed['host'] ?? '';
        $port = $parsed['port'] ?? 80;

        $actual_status = 'offline';

        if ($host) {
            // Ping the camera with a fast 1-second timeout
            $fp = @fsockopen($host, $port, $errno, $errstr, 1);
            if ($fp) {
                fclose($fp);
                $actual_status = 'active';
            }
        }

        // Check if the status in the database needs to be updated
        $query = mysqli_query($conn, "SELECT operational_status FROM camera WHERE camera_id = $cam_id");
        $row = mysqli_fetch_assoc($query);
        
        if ($row && strtolower($row['operational_status']) !== $actual_status) {
            mysqli_query($conn, "UPDATE camera SET operational_status = '$actual_status' WHERE camera_id = $cam_id");
        }

        echo json_encode(["status" => $actual_status]);
        exit();
    }
?>