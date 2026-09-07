<?php
session_start();
header('Content-Type: application/json');

// 1. Basic Security
if (!isset($_SESSION['user_id'])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit();
}

if (!isset($_GET['id']) || empty($_GET['id'])) {
    echo json_encode(["status" => "error", "message" => "Missing session ID"]);
    exit();
}

$session_id = intval($_GET['id']);
$action = isset($_GET['action']) ? $_GET['action'] : 'fetch';
$dir = "/app/shared/exam_session/" . $session_id . "/";

// 2. Fetch Alerts
if ($action === 'fetch') {
    $alerts = [];
    if (is_dir($dir)) {
        // Find both unknown and unauthorized capture files
        $files = glob($dir . "{unknown_*,unauthorized_*}.jpg", GLOB_BRACE);
        if ($files) {
            foreach ($files as $file) {
                $filename = basename($file);
                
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
        // Use @ to suppress system-level warnings, capture boolean result
        if (@unlink($path)) {
            echo json_encode(["status" => "success"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Permission denied to delete file."]);
        }
    } else {
        echo json_encode(["status" => "error", "message" => "File not found or protected"]);
    }
    exit();
}

echo json_encode(["status" => "error", "message" => "Invalid action"]);
?>