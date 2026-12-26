<?php
session_start();
require_once __DIR__ . "/../db.php";

header('Content-Type: application/json');
ensure_exam_hall_layout_grid_column($conn);

$data = json_decode(file_get_contents('php://input'), true);
$mode = trim((string)($data['mode'] ?? ''));
$hall_id = intval($data['hall_id'] ?? 0);
$location = trim((string)($data['location'] ?? ''));
$rows = intval($data['layout_rows'] ?? 0);
$cols = intval($data['layout_cols'] ?? 0);
$layout_grid_raw = $data['layout_grid'] ?? null;

// Mode: edit_info only renames the hall without overwriting its grid or auto-calculated capacity
if ($mode === 'edit_info' && $hall_id > 0) {
    if ($location === '') {
        echo json_encode(["status" => "error", "message" => "Hall name / location is required."]);
        exit();
    }
    $stmt = mysqli_prepare($conn, "UPDATE exam_hall SET location = ? WHERE exam_hall_id = ?");
    mysqli_stmt_bind_param($stmt, "si", $location, $hall_id);
    if (mysqli_stmt_execute($stmt)) {
        echo json_encode(["status" => "success"]);
    } else {
        echo json_encode(["status" => "error", "message" => "Database error: " . mysqli_error($conn)]);
    }
    mysqli_stmt_close($stmt);
    exit();
}

// Parse & sanitize layout_grid JSON and auto-calculate exact seat capacity
$layout_grid_json = null;
$valid_non_seats = [];
if ($layout_grid_raw !== null && $layout_grid_raw !== '') {
    $parsed = is_array($layout_grid_raw) ? $layout_grid_raw : json_decode((string)$layout_grid_raw, true);
    if (is_array($parsed)) {
        if (!empty($parsed['rows'])) $rows = intval($parsed['rows']);
        if (!empty($parsed['cols'])) $cols = intval($parsed['cols']);
        $rows = max(1, min(60, $rows));
        $cols = max(1, min(60, $cols));

        $seen = [];
        if (!empty($parsed['non_seats']) && is_array($parsed['non_seats'])) {
            foreach ($parsed['non_seats'] as $coord) {
                $parts = explode('_', (string)$coord);
                if (count($parts) === 2) {
                    $r = intval($parts[0]);
                    $c = intval($parts[1]);
                    if ($r >= 1 && $r <= $rows && $c >= 1 && $c <= $cols) {
                        $k = "{$r}_{$c}";
                        if (!isset($seen[$k])) {
                            $seen[$k] = true;
                            $valid_non_seats[] = $k;
                        }
                    }
                }
            }
        }
        $numbering = in_array($parsed['numbering'] ?? '', ['col_ltr_ttb', 'col_rtl_ttb', 'col_rtl_btt', 'row_ltr_ttb'], true)
            ? $parsed['numbering']
            : 'col_ltr_ttb';
        $front_pos = (($parsed['front_position'] ?? 'top') === 'bottom') ? 'bottom' : 'top';
        $front_label = trim((string)($parsed['front_label'] ?? 'MEJA PENGAWAS / FRONT')) ?: 'MEJA PENGAWAS / FRONT';

        $layout_grid_json = json_encode([
            'rows' => $rows,
            'cols' => $cols,
            'numbering' => $numbering,
            'front_position' => $front_pos,
            'front_label' => $front_label,
            'non_seats' => $valid_non_seats
        ]);
    }
}

$rows = max(1, min(60, $rows));
$cols = max(1, min(60, $cols));
// Always ensure layout_grid is saved as valid JSON
if ($layout_grid_json === null) {
    $layout_grid_json = json_encode([
        'rows' => $rows,
        'cols' => $cols,
        'numbering' => 'col_ltr_ttb',
        'front_position' => 'top',
        'front_label' => 'MEJA PENGAWAS / FRONT',
        'non_seats' => []
    ]);
}
// Total capacity is always auto-calculated from the active Seat squares in the grid
$capacity = ($rows * $cols) - count($valid_non_seats);

if (empty($location) || $rows <= 0 || $cols <= 0 || $capacity <= 0) {
    echo json_encode(["status" => "error", "message" => "Invalid input data. Hall must have a name and at least 1 active seat."]);
    exit();
}

if ($hall_id > 0) {
    $stmt = mysqli_prepare($conn, "UPDATE exam_hall SET location=?, capacity=?, layout_rows=?, layout_cols=?, layout_grid=? WHERE exam_hall_id=?");
    mysqli_stmt_bind_param($stmt, "siiisi", $location, $capacity, $rows, $cols, $layout_grid_json, $hall_id);
} else {
    $stmt = mysqli_prepare($conn, "INSERT INTO exam_hall (location, capacity, layout_rows, layout_cols, layout_grid) VALUES (?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "siiis", $location, $capacity, $rows, $cols, $layout_grid_json);
}

if (mysqli_stmt_execute($stmt)) {
    echo json_encode(["status" => "success", "capacity" => $capacity]);
} else {
    echo json_encode(["status" => "error", "message" => "Database error: " . mysqli_error($conn)]);
}
mysqli_stmt_close($stmt);
?>
