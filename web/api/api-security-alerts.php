<?php
session_start();
header('Content-Type: application/json');

// 1. Basic Security
if (!isset($_SESSION['user_id'])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit();
}
session_write_close();

if (!isset($_GET['id']) || empty($_GET['id'])) {
    echo json_encode(["status" => "error", "message" => "Missing session ID"]);
    exit();
}

$session_id = intval($_GET['id']);
$action = isset($_GET['action']) ? $_GET['action'] : 'fetch';
$dir = "/app/shared/exam_session/" . $session_id . "/";

// 1.5 Track dismissed files globally in PHP's writable temp directory
$dismissed_file_tracker = sys_get_temp_dir() . "/psm_dismissed_alerts_" . $session_id . ".json";
$dismissed_alerts = [];
if (file_exists($dismissed_file_tracker)) {
    $dismissed_alerts = json_decode(file_get_contents($dismissed_file_tracker), true) ?? [];
}

// 2. Fetch Alerts
if ($action === 'fetch') {
    $alerts = [];
    if (is_dir($dir)) {
        // Find both unknown and unauthorized capture files
        $files = glob($dir . "{unknown_*,unauthorized_*}.jpg", GLOB_BRACE);
        if ($files) {
            foreach ($files as $file) {
                $filename = basename($file);
                
                // FIX: Instantly hide the file if an admin has already dismissed it
                if (in_array($filename, $dismissed_alerts)) {
                    continue;
                }
                
                // Determine label based on prefix
                $type = (strpos($filename, 'unauthorized') !== false) ? 'Wrong Hall' : 'Unknown Face';
                
                $alerts[] = [
                    'file' => $filename,
                    'type' => $type,
                    'time' => filemtime($file)
                ];
            }
        }
        // Sort by newest first
        usort($alerts, function($a, $b) {
            return $b['time'] - $a['time'];
        });
    }
    
    echo json_encode(["status" => "success", "alerts" => $alerts]);
    exit();
}

// 3. Clear/Dismiss Alert
if ($action === 'delete') {
    // Force PHP to hide HTML warnings so it doesn't break our JSON output
    error_reporting(0); 
    
    $input = json_decode(file_get_contents('php://input'), true);
    if (!isset($input['file'])) {
         echo json_encode(["status" => "error", "message" => "No file specified"]);
         exit();
    }
    
    $file = basename($input['file']); 
    $path = $dir . $file;
    
    if (file_exists($path) && (strpos($file, 'unknown_') === 0 || strpos($file, 'unauthorized_') === 0)) {
        
        // Track as dismissed globally regardless of strict file ownership permissions
        if (!in_array($file, $dismissed_alerts)) {
            $dismissed_alerts[] = $file;
            file_put_contents($dismissed_file_tracker, json_encode($dismissed_alerts));
        }
        
        // Still attempt to delete physically just in case permissions allow it
        @unlink($path); 
        
        echo json_encode(["status" => "success"]);
    } else {
        echo json_encode(["status" => "error", "message" => "File not found or protected"]);
    }
    exit();
}

echo json_encode(["status" => "error", "message" => "Invalid action"]);
?>