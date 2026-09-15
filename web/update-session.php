<?php
require_once "db.php";
include "auth.php";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['session_id']) && isset($_POST['action'])) {
    
    $session_id = intval($_POST['session_id']);
    $action = $_POST['action'];

    if ($action === 'start') {
        // 1. JUST-IN-TIME CAMERA VERIFICATION
        $hall_query = mysqli_query($conn, "SELECT exam_hall_id FROM exam_session WHERE session_id = $session_id");
        $hall_row = mysqli_fetch_assoc($hall_query);
        
        if ($hall_row && $hall_row['exam_hall_id']) {
            $hall_id = intval($hall_row['exam_hall_id']);
            
            // Ping all cameras assigned to this hall to get their true live status
            $cam_query = mysqli_query($conn, "SELECT camera_id, rtsp FROM camera WHERE exam_hall_id = $hall_id");
            while ($cam = mysqli_fetch_assoc($cam_query)) {
                $cam_id = $cam['camera_id'];
                $url = trim($cam['rtsp']);
                $parsed = parse_url($url);
                $host = $parsed['host'] ?? '';
                
                // Route to the correct default port based on the URL scheme
                $scheme = strtolower($parsed['scheme'] ?? 'http');
                $port = $parsed['port'] ?? ($scheme === 'rtsp' ? 554 : 80);
                
                $actual_status = 'offline';
                if ($host) {
                    $fp = @fsockopen($host, $port, $errno, $errstr, 1); // 1-second fast ping
                    if ($fp) {
                        fclose($fp);
                        $actual_status = 'active';
                    }
                }
                // Update the database so Python knows exactly which cameras are alive right now
                mysqli_query($conn, "UPDATE camera SET operational_status = '$actual_status' WHERE camera_id = $cam_id");
            }
        }

        // 2. Update Database Status to 'starting'
        $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'starting' WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $session_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // 3. Trigger Python via HTTP API
        $payload = json_encode(['session_id' => (int)$session_id]);
        $ch = curl_init('http://python:5000/start-exam');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2); // 2 second timeout so UI doesn't hang
        curl_exec($ch);
        curl_close($ch);

    } elseif ($action === 'end') {
        // 1. Update Database Status to 'ended'
        $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'ended' WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $session_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        
        // 2. Tell the Python container to kill the process via HTTP API
        $payload = json_encode(['session_id' => (int)$session_id]);
        $ch = curl_init('http://python:5000/stop-exam');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_exec($ch);
        curl_close($ch);
        
        // 3. Auto-Generate the Final Snapshot Report
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
        $host = $_SERVER['HTTP_HOST'];
        $path = dirname($_SERVER['REQUEST_URI']);
        $report_url = "$protocol://$host$path/api-generate-report.php?session_id=$session_id";
        
        $ch_pdf = curl_init($report_url);
        // Pass the session cookie so auth.php succeeds during the background request
        curl_setopt($ch_pdf, CURLOPT_COOKIE, session_name() . '=' . session_id());
        curl_setopt($ch_pdf, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch_pdf, CURLOPT_TIMEOUT, 5); // Allow up to 5 seconds for DomPDF to render and save
        curl_exec($ch_pdf);
        curl_close($ch_pdf);
    }

    // Redirect immediately to view the updates
    header("Location: exam-session-management.php");
    exit();
} else {
    header("Location: exam-session-management.php");
    exit();
}
?>