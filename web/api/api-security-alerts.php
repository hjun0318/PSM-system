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
    
    if (strpos($file, 'unknown_') === 0 || strpos($file, 'unauthorized_') === 0) {
        // Track as dismissed globally regardless of strict file ownership permissions
        if (!in_array($file, $dismissed_alerts)) {
            $dismissed_alerts[] = $file;
            file_put_contents($dismissed_file_tracker, json_encode($dismissed_alerts));
        }
        $project_root = dirname(dirname(__DIR__));
        $candidate_paths = [
            $path,
            $project_root . "/shared/exam_session/" . $session_id . "/" . $file
        ];
        foreach ($candidate_paths as $cp) {
            if (file_exists($cp)) {
                @unlink($cp);
            }
        }
        @touch(sys_get_temp_dir() . "/psm_report_dirty_" . $session_id);

        // Shared-Hall Consistency: also dismiss the same incident in concurrent sessions
        // sharing the same exam hall, exam date, and overlapping time window.
        require_once dirname(__DIR__) . "/db.php";
        $cur_stmt = mysqli_prepare($conn, "
            SELECT hs.exam_hall_id, hs.exam_date, hs.start_time, es.end_time
            FROM exam_session es
            JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
            WHERE es.session_id = ?
        ");
        if ($cur_stmt) {
            mysqli_stmt_bind_param($cur_stmt, "i", $session_id);
            mysqli_stmt_execute($cur_stmt);
            $cur_sess = mysqli_fetch_assoc(mysqli_stmt_get_result($cur_stmt));
            mysqli_stmt_close($cur_stmt);

            if ($cur_sess && !empty($cur_sess['exam_hall_id'])) {
                $sib_stmt = mysqli_prepare($conn, "
                    SELECT es.session_id
                    FROM exam_session es
                    JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                    WHERE hs.exam_hall_id = ? AND hs.exam_date = ?
                      AND hs.start_time < ? AND es.end_time > ?
                      AND es.session_id != ?
                ");
                if ($sib_stmt) {
                    mysqli_stmt_bind_param($sib_stmt, "isssi", $cur_sess['exam_hall_id'], $cur_sess['exam_date'], $cur_sess['end_time'], $cur_sess['start_time'], $session_id);
                    mysqli_stmt_execute($sib_stmt);
                    $sib_res = mysqli_stmt_get_result($sib_stmt);
                    while ($sib = mysqli_fetch_assoc($sib_res)) {
                        $sib_id = intval($sib['session_id']);
                        $sib_tracker = sys_get_temp_dir() . "/psm_dismissed_alerts_" . $sib_id . ".json";
                        $sib_dismissed = file_exists($sib_tracker) ? (json_decode(file_get_contents($sib_tracker), true) ?? []) : [];
                        if (!in_array($file, $sib_dismissed)) {
                            $sib_dismissed[] = $file;
                            file_put_contents($sib_tracker, json_encode($sib_dismissed));
                        }
                        foreach (["/app/shared/exam_session/" . $sib_id . "/" . $file, $project_root . "/shared/exam_session/" . $sib_id . "/" . $file] as $sib_path) {
                            if (file_exists($sib_path)) {
                                @unlink($sib_path);
                            }
                        }
                        @touch(sys_get_temp_dir() . "/psm_report_dirty_" . $sib_id);
                    }
                    mysqli_stmt_close($sib_stmt);
                }
            }
        }
        
        echo json_encode(["status" => "success"]);
    } else {
        echo json_encode(["status" => "error", "message" => "File not found or protected"]);
    }
    exit();
}

echo json_encode(["status" => "error", "message" => "Invalid action"]);
?>