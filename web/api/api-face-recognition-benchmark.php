<?php
/**
 * Proxy API for the Face Recognition Benchmark page (face-recognition-benchmark.php).
 * Forwards requests to the recognition_benchmark service (python/recognition_benchmark.py),
 * which evaluates the unchanged central_ai_engine recognition code on videos hosted by
 * python/video_stream_host.py. Read-only with respect to the database.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$role = strtolower(trim($_SESSION['role'] ?? ''));
if (!isset($_SESSION['user_id']) || !in_array($role, ['admin', 'administrator', 'invigilator', 'exam invigilator'], true)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Unauthorized access.']);
    exit;
}

$action = $_GET['action'] ?? '';
$bench_base = getenv('BENCH_URL') ?: 'http://recognition_benchmark:5007';
$shared_root = is_dir('/app/shared') ? '/app/shared' : (__DIR__ . '/../../shared');
$result_dir = $shared_root . '/benchmark/results';

function bench_call($method, $url, $payload = null, $timeout = 15) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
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
        return ['ok' => false, 'error' => 'Cannot reach the recognition_benchmark service (' . $err . '). Start it with: docker compose -f docker-compose.yml -f docker-compose.benchmark.yml up -d video_host recognition_benchmark'];
    }
    $json = json_decode($body, true);
    if (!is_array($json)) {
        return ['ok' => false, 'error' => 'Benchmark service returned an invalid response (HTTP ' . $code . ').'];
    }
    return $json;
}

function safe_id($v) {
    return preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$v);
}

// ---- MJPEG proxy (annotated benchmark view) ----
if ($action === 'stream') {
    @ini_set('output_buffering', 'off');
    @ini_set('zlib.output_compression', false);
    while (ob_get_level() > 0) { @ob_end_clean(); }
    session_write_close();
    $rid = safe_id($_GET['run_id'] ?? '');
    if ($rid === '') { http_response_code(400); exit; }
    header('Content-Type: multipart/x-mixed-replace; boundary=frame');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('X-Accel-Buffering: no');
    $ch = curl_init($bench_base . '/benchmark/stream/' . $rid);
    curl_setopt($ch, CURLOPT_TIMEOUT, 0);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($c, $data) {
        echo $data;
        @flush();
        return (connection_aborted() ? 0 : strlen($data));
    });
    curl_exec($ch);
    curl_close($ch);
    exit;
}

// ---- Track crop images (read directly from the shared volume) ----
if ($action === 'crop') {
    $rid = safe_id($_GET['run_id'] ?? '');
    $name = basename((string)($_GET['name'] ?? ''));
    $path = $result_dir . '/' . $rid . '/tracks/' . $name;
    if ($rid === '' || !preg_match('/^[a-zA-Z0-9_-]+\.jpg$/', $name) || !is_file($path)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: max-age=3600');
    readfile($path);
    exit;
}

// ---- Downloads ----
if ($action === 'download') {
    $rid = safe_id($_GET['run_id'] ?? '');
    $file = $_GET['file'] ?? 'result.json';
    if (!in_array($file, ['result.json', 'faces.csv', 'frames.csv', 'boxes.csv'], true)) { http_response_code(400); exit; }
    $path = $result_dir . '/' . $rid . '/' . $file;
    if ($rid === '' || !is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: ' . (substr($file, -4) === '.csv' ? 'text/csv' : 'application/json'));
    header('Content-Disposition: attachment; filename="' . $rid . '_' . $file . '"');
    readfile($path);
    exit;
}

header('Content-Type: application/json');

switch ($action) {
    case 'health':
        echo json_encode(bench_call('GET', $bench_base . '/benchmark/health'));
        break;
    case 'videos':
        echo json_encode(bench_call('GET', $bench_base . '/benchmark/videos', null, 60));
        break;
    case 'start':
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $payload = [
            'video_file' => basename(trim($in['video_file'] ?? '')),
            'mode' => ($in['mode'] ?? '') === 'realtime' ? 'realtime' : 'every_frame',
            'db_name' => preg_replace('/[^a-zA-Z0-9_]/', '', $in['db_name'] ?? 'psm_db') ?: 'psm_db',
            'distance_threshold' => floatval($in['distance_threshold'] ?? 0.55),
            'det_conf_threshold' => floatval($in['det_conf_threshold'] ?? 0.55),
            'min_sharpness' => floatval($in['min_sharpness'] ?? 15),
            'gt_frame_offset' => intval($in['gt_frame_offset'] ?? 0),
        ];
        if ($payload['video_file'] === '') {
            echo json_encode(['ok' => false, 'error' => 'Please choose a video.']);
            break;
        }
        echo json_encode(bench_call('POST', $bench_base . '/benchmark/start', $payload));
        break;
    case 'stop':
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        echo json_encode(bench_call('POST', $bench_base . '/benchmark/stop', ['run_id' => safe_id($in['run_id'] ?? '')]));
        break;
    case 'status':
        echo json_encode(bench_call('GET', $bench_base . '/benchmark/status/' . safe_id($_GET['run_id'] ?? '')));
        break;
    case 'result':
        // Results are plain files on the shared volume, so they stay viewable even when the service is stopped
        $rid = safe_id($_GET['run_id'] ?? '');
        $path = $result_dir . '/' . $rid . '/result.json';
        if ($rid !== '' && is_file($path)) {
            echo json_encode(['ok' => true, 'result' => json_decode(file_get_contents($path), true)]);
        } else {
            echo json_encode(bench_call('GET', $bench_base . '/benchmark/result/' . $rid, null, 30));
        }
        break;
    case 'results':
        $items = [];
        foreach (glob($result_dir . '/*/result.json') ?: [] as $p) {
            $d = json_decode(@file_get_contents($p), true);
            if (!is_array($d)) continue;
            $fl = $d['pipelines']['flip_tta_quality_template']['face_level'] ?? ($d['face_level'] ?? []);   // improved engine when present
            $pf = $d['performance'] ?? [];
            $items[] = [
                'run_id' => $d['run_id'] ?? basename(dirname($p)),
                'created_at' => $d['created_at'] ?? '',
                'video' => $d['video']['file'] ?? '',
                'mode' => $d['mode'] ?? '',
                'gallery' => $d['gallery']['source'] ?? '',
                'ground_truth' => $d['ground_truth'] ?? null,
                'threshold' => $fl['threshold'] ?? null,
                'accuracy_pct' => $fl['accuracy_pct'] ?? null,
                'identification_rate_pct' => $fl['identification_rate_pct'] ?? null,
                'far_pct' => $fl['far_pct'] ?? null,
                'f1_pct' => $fl['f1_pct'] ?? null,
                'frame_ms_mean' => $pf['frame_total_ms']['mean'] ?? null,
                'e2e_ms_p95' => $pf['end_to_end_ms']['p95'] ?? null,
                'processing_fps' => $pf['processing_fps'] ?? null,
                'providers' => $pf['onnx_providers'] ?? [],
            ];
        }
        usort($items, function ($a, $b) { return strcmp($b['created_at'], $a['created_at']); });
        echo json_encode(['ok' => true, 'results' => $items]);
        break;
    default:
        echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
}
