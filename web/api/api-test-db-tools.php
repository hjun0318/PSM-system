<?php
ob_start();
ini_set('display_errors', 0);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    ob_clean();
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized: authentication required.']);
    exit();
}

$role = strtolower($_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'administrator'], true)) {
    ob_clean();
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Forbidden: admin access required.']);
    exit();
}

require_once __DIR__ . '/../db.php';
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/test-db-helpers.php';
require_once __DIR__ . '/../includes/test-diagnostics.php';

// Capture session cookie for localhost PDF loopback checks and release file lock immediately
$session_cookie = session_name() . '=' . session_id();
session_write_close();

function psm_api_json_response(array $payload, int $http_code = 200): void
{
    ob_clean();
    http_response_code($http_code);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}

$raw_input = file_get_contents('php://input');
$json_body = json_decode($raw_input, true);
if (!is_array($json_body)) {
    $json_body = [];
}

$action = $_REQUEST['action'] ?? ($json_body['action'] ?? 'status');

try {
    if ($action === 'status') {
        $inventory = psm_test_get_schema_inventory($conn);
        $snapshots = psm_test_list_snapshots();
        $total_rows = 0;
        foreach ($inventory as $meta) {
            $total_rows += intval($meta['row_count']);
        }

        // Non-blocking quick service health probes
        $ai_ok = false;
        $ai_resp = psm_diag_http_get('http://python:5000/', null, 2);
        if ($ai_resp['error'] === '' && $ai_resp['status'] > 0 && $ai_resp['status'] < 500) {
            $ai_ok = true;
        }
        $cam_fp = @fsockopen('camera_preview', 5002, $errno, $errstr, 1);
        $cam_ok = ($cam_fp !== false);
        if ($cam_fp) {
            fclose($cam_fp);
        }

        psm_api_json_response([
            'status' => 'success',
            'data' => [
                'table_count' => count($inventory),
                'total_rows' => $total_rows,
                'tables' => $inventory,
                'snapshots' => $snapshots,
                'services' => [
                    'mariadb' => true,
                    'python_ai' => $ai_ok,
                    'camera_preview' => $cam_ok,
                ],
            ],
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        psm_api_json_response(['status' => 'error', 'message' => 'POST method required for mutating actions.'], 405);
    }

    if ($action === 'create_snapshot') {
        $name = (string)($json_body['name'] ?? $_POST['name'] ?? 'baseline');
        $overwrite = filter_var($json_body['overwrite'] ?? $_POST['overwrite'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $snap = psm_test_create_snapshot($conn, $name, $overwrite);
        psm_api_json_response([
            'status' => 'success',
            'message' => "Snapshot '{$snap['name']}' saved ({$snap['total_rows']} rows across {$snap['table_count']} tables).",
            'data' => $snap,
        ]);
    }

    if ($action === 'restore_snapshot') {
        $name = (string)($json_body['name'] ?? $_POST['name'] ?? 'baseline');
        $clean_files = filter_var($json_body['clean_new_files'] ?? $_POST['clean_new_files'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $restored = psm_test_restore_snapshot($conn, $name, $clean_files);
        psm_api_json_response([
            'status' => 'success',
            'message' => "Restored snapshot '{$restored['name']}' ({$restored['restored_rows']} rows across {$restored['restored_tables']} tables, cleaned {$restored['cleaned_files']} file(s)).",
            'data' => $restored,
        ]);
    }

    if ($action === 'delete_snapshot') {
        $name = (string)($json_body['name'] ?? $_POST['name'] ?? '');
        psm_test_delete_snapshot($name);
        psm_api_json_response([
            'status' => 'success',
            'message' => "Deleted snapshot '{$name}'.",
        ]);
    }

    if ($action === 'reset_transient') {
        $res = psm_test_reset_transient($conn);
        psm_api_json_response([
            'status' => 'success',
            'message' => "Cleared {$res['cleared_rows']} transient row(s) and {$res['cleaned_files']} temporary/report file(s).",
            'data' => $res,
        ]);
    }

    if ($action === 'reset_exam_activity') {
        $res = psm_test_reset_exam_activity($conn);
        psm_api_json_response([
            'status' => 'success',
            'message' => "Cleared {$res['cleared_rows']} exam activity row(s) across " . count($res['cleared_tables']) . " tables and removed {$res['cleaned_files']} generated file(s). Master data preserved.",
            'data' => $res,
        ]);
    }

    if ($action === 'run_diagnostics') {
        $suites = $json_body['suites'] ?? $_POST['suites'] ?? [];
        if (!is_array($suites)) {
            $suites = array_filter(array_map('trim', explode(',', (string)$suites)));
        }
        $diag = psm_test_run_diagnostics($conn, $suites, $session_cookie);
        psm_api_json_response([
            'status' => 'success',
            'data' => $diag,
        ]);
    }

    psm_api_json_response(['status' => 'error', 'message' => 'Unknown action: ' . $action], 400);
} catch (InvalidArgumentException $e) {
    psm_api_json_response(['status' => 'error', 'message' => $e->getMessage()], 400);
} catch (Throwable $e) {
    psm_api_json_response(['status' => 'error', 'message' => $e->getMessage()], 500);
}
