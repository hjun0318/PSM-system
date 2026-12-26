<?php
/**
 * Customizable 2-Type Square Exam Hall Seat Map Engine (Seat vs Non-Seat)
 * Supports:
 *   1. Custom saved JSON in exam_hall.layout_grid:
 *      { "rows": 20, "cols": 21, "numbering": "col_ltr_ttb", "front_position": "top", "non_seats": ["6_3", ...] }
 *   2. Built-in official UTHM presets (G3, F2 Bawah, F2 Atas, DSI) when layout_grid is NULL.
 *   3. Generic rows x cols grid fallback.
 */

function psm_detect_hall_layout_type($location) {
    $loc = strtoupper(trim((string)$location));
    if (strpos($loc, 'DSI') !== false || strpos($loc, 'SULTAN IBRAHIM') !== false) {
        return 'dsi';
    }
    if (strpos($loc, 'F2') !== false) {
        if (strpos($loc, 'ATAS') !== false || strpos($loc, 'UPPER') !== false) {
            return 'f2_atas';
        }
        if (strpos($loc, 'BAWAH') !== false || strpos($loc, 'LOWER') !== false) {
            return 'f2_bawah';
        }
    }
    if (strpos($loc, 'G3') !== false) {
        return 'g3';
    }
    return 'generic';
}

function psm_build_from_custom_grid($cfg) {
    $rows = max(1, min(60, intval($cfg['rows'] ?? 10)));
    $cols = max(1, min(60, intval($cfg['cols'] ?? 10)));
    $numbering = (string)($cfg['numbering'] ?? 'col_ltr_ttb');
    $front_pos = (($cfg['front_position'] ?? 'top') === 'bottom') ? 'bottom' : 'top';
    $front_label = trim((string)($cfg['front_label'] ?? 'MEJA PENGAWAS / FRONT')) ?: 'MEJA PENGAWAS / FRONT';

    $non_seat_set = [];
    if (!empty($cfg['non_seats']) && is_array($cfg['non_seats'])) {
        foreach ($cfg['non_seats'] as $k) {
            $non_seat_set[(string)$k] = true;
        }
    }

    // Build ordered coordinate list based on numbering direction
    $coords = [];
    if ($numbering === 'col_rtl_ttb') {
        for ($c = $cols; $c >= 1; $c--) {
            for ($r = 1; $r <= $rows; $r++) $coords[] = [$r, $c];
        }
    } elseif ($numbering === 'col_rtl_btt') {
        for ($c = $cols; $c >= 1; $c--) {
            for ($r = $rows; $r >= 1; $r--) $coords[] = [$r, $c];
        }
    } elseif ($numbering === 'row_ltr_ttb') {
        for ($r = 1; $r <= $rows; $r++) {
            for ($c = 1; $c <= $cols; $c++) $coords[] = [$r, $c];
        }
    } else {
        // Default: col_ltr_ttb (Left->Right, Top->Bottom)
        for ($c = 1; $c <= $cols; $c++) {
            for ($r = 1; $r <= $rows; $r++) $coords[] = [$r, $c];
        }
    }

    $cells = [];
    $seat_order = [];
    $seat = 1;
    foreach ($coords as $rc) {
        $r = $rc[0];
        $c = $rc[1];
        $k = "{$r}_{$c}";
        if (isset($non_seat_set[$k])) {
            $cells[$k] = ['kind' => 'non_seat', 'seat' => null, 'label' => ''];
        } else {
            $cells[$k] = ['kind' => 'seat', 'seat' => $seat, 'label' => (string)$seat];
            $seat_order[] = ['r' => $r, 'c' => $c, 'seat' => $seat];
            $seat++;
        }
    }

    return [
        'type' => 'custom',
        'title' => 'Custom Layout (' . count($seat_order) . ' Seats)',
        'rows' => $rows,
        'cols' => $cols,
        'cells' => $cells,
        'seat_order' => $seat_order,
        'capacity' => count($seat_order),
        'top_landmarks' => $front_pos === 'top' ? [$front_label] : [],
        'bottom_landmarks' => $front_pos === 'bottom' ? [$front_label] : [],
        'left_doors' => [],
        'right_doors' => []
    ];
}

function psm_build_hall_layout($location, $fallback_rows = 10, $fallback_cols = 15, $layout_grid_json = null) {
    // Priority 1: Use saved customizable 2-type square grid if present
    if (!empty($layout_grid_json)) {
        $decoded = is_array($layout_grid_json) ? $layout_grid_json : json_decode((string)$layout_grid_json, true);
        if (is_array($decoded) && !empty($decoded['rows']) && !empty($decoded['cols'])) {
            return psm_build_from_custom_grid($decoded);
        }
    }

    $type = psm_detect_hall_layout_type($location);
    $cells = [];
    $seat_order = [];

    if ($type === 'g3') {
        $rows = 25;
        $cols = 6;
        for ($c = 1; $c <= $cols; $c++) {
            for ($r = 1; $r <= $rows; $r++) {
                $seat = ($cols - $c) * $rows + $r;
                $cells["{$r}_{$c}"] = ['kind' => 'seat', 'seat' => $seat, 'label' => (string)$seat];
                $seat_order[] = ['r' => $r, 'c' => $c, 'seat' => $seat];
            }
        }
        usort($seat_order, function($a, $b) { return $a['seat'] <=> $b['seat']; });
        return [
            'type' => 'g3',
            'title' => 'Blok G3 Layout (150 Seats)',
            'rows' => $rows,
            'cols' => $cols,
            'cells' => $cells,
            'seat_order' => $seat_order,
            'capacity' => count($seat_order),
            'top_landmarks' => ['PAPAN PUTIH', 'MEJA PENGAWAS'],
            'bottom_landmarks' => [],
            'left_doors' => [],
            'right_doors' => []
        ];
    }

    if ($type === 'f2_bawah') {
        $non_seats = [];
        for ($r = 1; $r <= 20; $r++) $non_seats[] = "{$r}_11";
        foreach ([[6,7,3,4], [18,19,3,4], [6,7,18,19], [18,19,18,19]] as $box) {
            for ($r = $box[0]; $r <= $box[1]; $r++) {
                for ($c = $box[2]; $c <= $box[3]; $c++) $non_seats[] = "{$r}_{$c}";
            }
        }
        return psm_build_from_custom_grid([
            'rows' => 20, 'cols' => 21, 'numbering' => 'col_ltr_ttb',
            'front_position' => 'top', 'front_label' => 'MEJA PENGAWAS', 'non_seats' => $non_seats
        ]);
    }

    if ($type === 'f2_atas') {
        $non_seats = [];
        for ($r = 1; $r <= 21; $r++) {
            for ($c = 1; $c <= 21; $c++) {
                if ($c < 8 || $c > 17) $non_seats[] = "{$r}_{$c}";
            }
        }
        return psm_build_from_custom_grid([
            'rows' => 41, 'cols' => 21, 'numbering' => 'col_rtl_btt',
            'front_position' => 'bottom', 'front_label' => 'MEJA PENGAWAS • PAPAN PUTIH', 'non_seats' => $non_seats
        ]);
    }

    if ($type === 'dsi') {
        $non_seats = [];
        for ($r = 1; $r <= 22; $r++) $non_seats[] = "{$r}_14";
        for ($c = 1; $c <= 27; $c++) {
            for ($r = 1; $r <= 22; $r++) {
                if (($c === 1 || $c === 27) && $r >= 17) $non_seats[] = "{$r}_{$c}";
                elseif (($c === 2 || $c === 26) && $r >= 19) $non_seats[] = "{$r}_{$c}";
                elseif (($c === 3 || $c === 25) && $r >= 21) $non_seats[] = "{$r}_{$c}";
                elseif (($c === 13 || $c === 15) && $r === 1) $non_seats[] = "{$r}_{$c}";
                elseif (($r === 11 || $r === 12) && (($c === 7 || $c === 8) || ($c === 20 || $c === 21))) $non_seats[] = "{$r}_{$c}";
            }
        }
        return psm_build_from_custom_grid([
            'rows' => 22, 'cols' => 27, 'numbering' => 'col_ltr_ttb',
            'front_position' => 'top', 'front_label' => 'PENTAS • MEJA PENGAWAS', 'non_seats' => $non_seats
        ]);
    }

    $rows = max(1, intval($fallback_rows));
    $cols = max(1, intval($fallback_cols));
    return psm_build_from_custom_grid([
        'rows' => $rows, 'cols' => $cols, 'numbering' => 'col_ltr_ttb',
        'front_position' => 'top', 'front_label' => 'MEJA PENGAWAS / LECTURER DESK', 'non_seats' => []
    ]);
}
