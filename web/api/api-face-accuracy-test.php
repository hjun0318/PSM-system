<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../db.php';

// Auth check (Admin & Invigilator only)
$role = strtolower(trim($_SESSION['role'] ?? ''));
if (!isset($_SESSION['user_id']) || !in_array($role, ['admin', 'administrator', 'invigilator', 'exam invigilator'], true)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Unauthorized access.']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$ai_base = 'http://central_ai_engine:5005';

$shared_root = is_dir('/app/shared') ? '/app/shared' : (__DIR__ . '/../../shared');
$test_dir = $shared_root . '/accuracy_tests';
$video_dir = $test_dir . '/videos';
$history_file = $test_dir . '/history.json';

if (!is_dir($video_dir)) {
    @mkdir($video_dir, 0777, true);
}

// ==========================================
// 1. MJPEG STREAM PROXY
// ==========================================
if ($action === 'stream') {
    ignore_user_abort(false);
    @ini_set('output_buffering', 'off');
    @ini_set('zlib.output_compression', false);
    @ini_set('implicit_flush', true);
    @ob_implicit_flush(true);
    while (ob_get_level() > 0) { @ob_end_clean(); }
    session_write_close();

    $test_id = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['test_id'] ?? '');
    if ($test_id === '') {
        http_response_code(400);
        exit;
    }

    $url = $ai_base . '/accuracy_test/stream/' . $test_id;
    header('Content-Type: multipart/x-mixed-replace; boundary=frame');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('X-Accel-Buffering: no');

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_HEADER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 0);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_BUFFERSIZE, 128);
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($curl, $data) {
        echo $data;
        @ob_flush();
        @flush();
        if (connection_aborted() || connection_status() != CONNECTION_NORMAL) {
            return 0;
        }
        return strlen($data);
    });
    curl_exec($ch);
    curl_close($ch);
    exit;
}

// ==========================================
// 2. CSV EXPORT
// ==========================================
if ($action === 'export_csv') {
    $trials = [];
    if (file_exists($history_file)) {
        $decoded = json_decode(file_get_contents($history_file), true);
        if (is_array($decoded)) $trials = $decoded;
    }

    $filename = 'face_accuracy_trials_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Trial ID', 'Timestamp', 'Trial Label', 'Notes', 'Source Type', 'Source Name',
        'Ground Truth Mode', 'Target Student(s)', 'Distance Threshold', 'Det Conf Threshold',
        'Min Sharpness', 'Geometry Filter', 'Frame Stride', 'Duration (s)', 'Frames Processed',
        'Total Detections', 'Filtered', 'Evaluated Faces', 'TP', 'FP', 'FN', 'TN',
        'Accuracy (%)', 'Precision (%)', 'Recall (%)', 'F1 (%)', 'FAR (%)', 'FRR (%)',
        'Avg Distance', 'Avg Similarity (%)', 'Avg Sharpness', 'Avg Latency (ms)'
    ]);
    foreach ($trials as $t) {
        fputcsv($out, [
            $t['trial_id'] ?? '',
            $t['saved_at'] ?? '',
            $t['label'] ?? '',
            $t['notes'] ?? '',
            $t['source_type'] ?? '',
            $t['source_label'] ?? '',
            !empty($t['impostor_mode']) ? 'Impostor / Unauthorized' : 'Target Student(s)',
            $t['target_label'] ?? '',
            $t['distance_threshold'] ?? '',
            $t['det_conf_threshold'] ?? '',
            $t['min_sharpness'] ?? '',
            !empty($t['use_geometry_filter']) ? 'ON' : 'OFF',
            $t['frame_stride'] ?? '',
            $t['elapsed_sec'] ?? '',
            $t['frames_processed'] ?? '',
            $t['total_detections'] ?? '',
            $t['filtered_count'] ?? '',
            $t['evaluated_faces'] ?? '',
            $t['tp'] ?? 0,
            $t['fp'] ?? 0,
            $t['fn'] ?? 0,
            $t['tn'] ?? 0,
            $t['accuracy_pct'] ?? 0,
            $t['precision_pct'] ?? 0,
            $t['recall_pct'] ?? 0,
            $t['f1_pct'] ?? 0,
            $t['far_pct'] ?? 0,
            $t['frr_pct'] ?? 0,
            $t['avg_distance'] ?? '',
            $t['avg_similarity_pct'] ?? '',
            $t['avg_sharpness'] ?? '',
            $t['avg_latency_ms'] ?? ''
        ]);
    }
    fclose($out);
    exit;
}

header('Content-Type: application/json');

function list_uploaded_videos($video_dir) {
    $items = [];
    if (is_dir($video_dir)) {
        foreach (scandir($video_dir) as $f) {
            if ($f === '.' || $f === '..') continue;
            if (!preg_match('/\.mp4$/i', $f)) continue;
            $full = $video_dir . '/' . $f;
            if (is_file($full)) {
                $items[] = [
                    'filename' => $f,
                    'size_mb' => round(filesize($full) / (1024 * 1024), 2),
                    'modified' => date('Y-m-d H:i', filemtime($full)),
                    'mtime' => filemtime($full)
                ];
            }
        }
    }
    usort($items, function($a, $b) { return $b['mtime'] <=> $a['mtime']; });
    return $items;
}

function call_ai_engine($method, $url, $payload = null) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload ?? []));
    }
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'http_code' => 502, 'error' => 'Cannot reach Central AI Engine (' . $err . '). Ensure central_ai_engine container is running.'];
    }
    $json = json_decode($body, true);
    if (!is_array($json)) {
        return ['ok' => false, 'http_code' => $code ?: 502, 'error' => 'AI Engine returned invalid response (HTTP ' . $code . '). If you just updated central_ai_engine.py, restart it with: docker compose restart central_ai_engine'];
    }
    $json['http_code'] = $code;
    return $json;
}

function read_history($history_file) {
    if (!file_exists($history_file)) return [];
    $data = json_decode(file_get_contents($history_file), true);
    return is_array($data) ? $data : [];
}

function write_history($history_file, $items) {
    @file_put_contents($history_file, json_encode(array_values($items), JSON_PRETTY_PRINT), LOCK_EX);
}

// ==========================================
// 3. VIDEO MANAGEMENT
// ==========================================
if ($action === 'list_videos') {
    echo json_encode(['ok' => true, 'videos' => list_uploaded_videos($video_dir)]);
    exit;
}

if ($action === 'upload_video') {
    if (empty($_FILES['video_file']) || $_FILES['video_file']['error'] !== UPLOAD_ERR_OK) {
        $err_code = $_FILES['video_file']['error'] ?? -1;
        echo json_encode(['ok' => false, 'error' => 'Video upload failed (code ' . $err_code . '). Max size is 50MB.']);
        exit;
    }
    $orig_name = $_FILES['video_file']['name'];
    $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
    if ($ext !== 'mp4') {
        echo json_encode(['ok' => false, 'error' => 'Only .mp4 video files are supported.']);
        exit;
    }
    $base = preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($orig_name, PATHINFO_FILENAME));
    $base = trim($base, '._-');
    if ($base === '') $base = 'test_video';
    $final_name = $base . '_' . date('Ymd_His') . '.mp4';
    $dest = $video_dir . '/' . $final_name;

    if (!move_uploaded_file($_FILES['video_file']['tmp_name'], $dest)) {
        echo json_encode(['ok' => false, 'error' => 'Failed to save uploaded video to shared storage.']);
        exit;
    }
    @chmod($dest, 0666);
    echo json_encode([
        'ok' => true,
        'filename' => $final_name,
        'videos' => list_uploaded_videos($video_dir)
    ]);
    exit;
}

if ($action === 'delete_video') {
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $fname = basename(trim($input['filename'] ?? ''));
    if ($fname === '' || !preg_match('/\.mp4$/i', $fname)) {
        echo json_encode(['ok' => false, 'error' => 'Invalid filename.']);
        exit;
    }
    $full = $video_dir . '/' . $fname;
    if (is_file($full)) {
        @unlink($full);
    }
    echo json_encode(['ok' => true, 'videos' => list_uploaded_videos($video_dir)]);
    exit;
}

// ==========================================
// 4. AI TEST RUNNER CONTROL
// ==========================================
if ($action === 'start') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $source_type = ($input['source_type'] ?? 'camera') === 'video' ? 'video' : 'camera';

    $req_db = preg_replace('/[^a-zA-Z0-9_]/', '', trim($input['db_name'] ?? ''));
    $payload = [
        'source_type' => $source_type,
        'db_name' => $req_db !== '' ? $req_db : $dbname,
        'impostor_mode' => !empty($input['impostor_mode']),
        'target_matrics' => is_array($input['target_matrics'] ?? null) ? array_values($input['target_matrics']) : [],
        'distance_threshold' => floatval($input['distance_threshold'] ?? 0.55),
        'det_conf_threshold' => floatval($input['det_conf_threshold'] ?? 0.55),
        'min_sharpness' => floatval($input['min_sharpness'] ?? 15.0),
        'use_geometry_filter' => isset($input['use_geometry_filter']) ? (bool)$input['use_geometry_filter'] : true,
        'frame_stride' => max(1, intval($input['frame_stride'] ?? 3)),
        'max_duration_sec' => max(0, floatval($input['max_duration_sec'] ?? 0)),
        'playback_realtime' => isset($input['playback_realtime']) ? (bool)$input['playback_realtime'] : true
    ];

    if ($source_type === 'camera') {
        $cam_id = intval($input['camera_id'] ?? 0);
        if ($cam_id <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Please select a camera.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "SELECT camera_id, rtsp FROM camera WHERE camera_id = ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, "i", $cam_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $cam = mysqli_fetch_assoc($res);
        mysqli_stmt_close($stmt);
        if (!$cam || trim($cam['rtsp'] ?? '') === '') {
            echo json_encode(['ok' => false, 'error' => 'Selected camera was not found or has no RTSP URL.']);
            exit;
        }
        $payload['camera_id'] = intval($cam['camera_id']);
        $payload['rtsp_url'] = trim($cam['rtsp']);
    } else {
        $vfile = basename(trim($input['video_file'] ?? ''));
        if ($vfile === '' || !is_file($video_dir . '/' . $vfile)) {
            echo json_encode(['ok' => false, 'error' => 'Please select or upload a valid .mp4 video file.']);
            exit;
        }
        $payload['video_file'] = $vfile;
    }

    if (!$payload['impostor_mode'] && count($payload['target_matrics']) === 0) {
        echo json_encode(['ok' => false, 'error' => 'Please select at least one target student (or enable Impostor / Unauthorized mode).']);
        exit;
    }

    $resp = call_ai_engine('POST', $ai_base . '/accuracy_test/start', $payload);
    echo json_encode($resp);
    exit;
}

if ($action === 'stop') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $resp = call_ai_engine('POST', $ai_base . '/accuracy_test/stop', ['test_id' => $input['test_id'] ?? '']);
    echo json_encode($resp);
    exit;
}

if ($action === 'pause') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $resp = call_ai_engine('POST', $ai_base . '/accuracy_test/pause', ['test_id' => $input['test_id'] ?? '']);
    echo json_encode($resp);
    exit;
}

if ($action === 'status') {
    $test_id = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['test_id'] ?? '');
    if ($test_id === '') {
        echo json_encode(['ok' => false, 'error' => 'Missing test_id.']);
        exit;
    }
    $resp = call_ai_engine('GET', $ai_base . '/accuracy_test/status/' . $test_id);
    echo json_encode($resp);
    exit;
}

// ==========================================
// 5. TRIAL HISTORY PERSISTENCE
// ==========================================
if ($action === 'list_trials') {
    echo json_encode(['ok' => true, 'trials' => read_history($history_file)]);
    exit;
}

if ($action === 'save_trial') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $trials = read_history($history_file);
    $record = [
        'trial_id' => 'TR-' . date('His') . '-' . substr(md5(uniqid('', true)), 0, 4),
        'saved_at' => date('Y-m-d H:i:s'),
        'label' => trim($input['label'] ?? '') ?: ('Trial #' . (count($trials) + 1)),
        'notes' => trim($input['notes'] ?? ''),
        'source_type' => $input['source_type'] ?? 'camera',
        'source_label' => $input['source_label'] ?? '-',
        'impostor_mode' => !empty($input['impostor_mode']),
        'target_label' => $input['target_label'] ?? '-',
        'distance_threshold' => floatval($input['distance_threshold'] ?? 0.55),
        'det_conf_threshold' => floatval($input['det_conf_threshold'] ?? 0.55),
        'min_sharpness' => floatval($input['min_sharpness'] ?? 15.0),
        'use_geometry_filter' => !empty($input['use_geometry_filter']),
        'frame_stride' => intval($input['frame_stride'] ?? 2),
        'elapsed_sec' => floatval($input['elapsed_sec'] ?? 0),
        'frames_processed' => intval($input['frames_processed'] ?? 0),
        'total_detections' => intval($input['total_detections'] ?? 0),
        'filtered_count' => intval($input['filtered_count'] ?? 0),
        'evaluated_faces' => intval($input['evaluated_faces'] ?? 0),
        'tp' => intval($input['tp'] ?? 0),
        'fp' => intval($input['fp'] ?? 0),
        'fn' => intval($input['fn'] ?? 0),
        'tn' => intval($input['tn'] ?? 0),
        'accuracy_pct' => floatval($input['accuracy_pct'] ?? 0),
        'precision_pct' => floatval($input['precision_pct'] ?? 0),
        'recall_pct' => floatval($input['recall_pct'] ?? 0),
        'f1_pct' => floatval($input['f1_pct'] ?? 0),
        'far_pct' => floatval($input['far_pct'] ?? 0),
        'frr_pct' => floatval($input['frr_pct'] ?? 0),
        'avg_distance' => $input['avg_distance'] ?? null,
        'avg_similarity_pct' => $input['avg_similarity_pct'] ?? null,
        'avg_sharpness' => $input['avg_sharpness'] ?? null,
        'avg_latency_ms' => floatval($input['avg_latency_ms'] ?? 0)
    ];
    array_unshift($trials, $record);
    if (count($trials) > 200) {
        $trials = array_slice($trials, 0, 200);
    }
    write_history($history_file, $trials);
    echo json_encode(['ok' => true, 'trial' => $record, 'trials' => $trials]);
    exit;
}

if ($action === 'delete_trial') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $tid = trim($input['trial_id'] ?? '');
    if ($tid === 'ALL') {
        write_history($history_file, []);
        echo json_encode(['ok' => true, 'trials' => []]);
        exit;
    }
    $trials = array_filter(read_history($history_file), function($t) use ($tid) {
        return ($t['trial_id'] ?? '') !== $tid;
    });
    write_history($history_file, $trials);
    echo json_encode(['ok' => true, 'trials' => array_values($trials)]);
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
