<?php
/**
 * Database Snapshot, Rollback & Reset Helpers for PSM Automated Testing.
 *
 * Dynamically inspects INFORMATION_SCHEMA so VECTOR(512), BLOB/BINARY,
 * NULL values, generated columns, and AUTO_INCREMENT counters are preserved
 * across full snapshot/restore cycles without external CLI tools.
 */

if (!function_exists('psm_test_shared_root')) {
    function psm_test_shared_root(): string
    {
        if (is_dir('/app/shared')) {
            return '/app/shared';
        }
        return realpath(__DIR__ . '/../../shared') ?: (__DIR__ . '/../../shared');
    }

    function psm_test_snapshot_dir(): string
    {
        $dir = psm_test_shared_root() . '/db_snapshots';
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException("Unable to create snapshot directory: {$dir}");
            }
        }
        @chmod($dir, 0777);
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "Deny from all\n");
        }
        return $dir;
    }

    function psm_test_artifact_dirs(): array
    {
        $shared = psm_test_shared_root();
        $reports = realpath(__DIR__ . '/../reports') ?: (__DIR__ . '/../reports');
        return [
            'reports' => $reports,
            'exam_session' => $shared . '/exam_session',
            'temp' => $shared . '/temp',
        ];
    }

    function psm_test_sanitize_name(string $name): string
    {
        $clean = trim($name);
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $clean)) {
            throw new InvalidArgumentException("Invalid snapshot name. Use 1-64 letters, numbers, underscores, or hyphens.");
        }
        return $clean;
    }

    function psm_test_scan_files(string $base_dir): array
    {
        $files = [];
        if (!is_dir($base_dir)) {
            return $files;
        }
        $base_real = realpath($base_dir) ?: $base_dir;
        $base_len = strlen($base_real) + 1;

        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base_real, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iter as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            if ($name === '.gitkeep' || $name === '.htaccess') {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), $base_len));
            $files[] = $rel;
        }
        sort($files);
        return $files;
    }

    function psm_test_prune_empty_dirs(string $base_dir): void
    {
        if (!is_dir($base_dir)) {
            return;
        }
        $items = @scandir($base_dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $base_dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                psm_test_prune_empty_dirs($path);
                $remaining = @scandir($path);
                if ($remaining !== false && count($remaining) <= 2) {
                    @rmdir($path);
                }
            }
        }
    }

    function psm_test_column_encoding(string $data_type, string $column_type): string
    {
        $dt = strtolower($data_type);
        $ct = strtolower($column_type);
        if ($dt === 'vector' || strpos($ct, 'vector') === 0) {
            return 'vector';
        }
        if (in_array($dt, ['blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary'], true)) {
            return 'hex';
        }
        if ($dt === 'bit') {
            return 'bit';
        }
        return 'raw';
    }

    function psm_test_get_schema_inventory(mysqli $conn): array
    {
        $tables = [];
        $sql_tables = "
            SELECT TABLE_NAME, AUTO_INCREMENT
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
            ORDER BY TABLE_NAME ASC
        ";
        $res = mysqli_query($conn, $sql_tables);
        if (!$res) {
            throw new RuntimeException("Failed to inspect tables: " . mysqli_error($conn));
        }

        while ($trow = mysqli_fetch_assoc($res)) {
            $tname = $trow['TABLE_NAME'];
            $safe_table = str_replace('`', '``', $tname);

            $cnt_res = mysqli_query($conn, "SELECT COUNT(*) AS c FROM `{$safe_table}`");
            $cnt_row = $cnt_res ? mysqli_fetch_assoc($cnt_res) : ['c' => 0];
            $row_count = intval($cnt_row['c'] ?? 0);

            $cols = [];
            $col_stmt = mysqli_prepare($conn, "
                SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, EXTRA
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                ORDER BY ORDINAL_POSITION ASC
            ");
            mysqli_stmt_bind_param($col_stmt, "s", $tname);
            mysqli_stmt_execute($col_stmt);
            $col_res = mysqli_stmt_get_result($col_stmt);
            while ($crow = mysqli_fetch_assoc($col_res)) {
                $extra = strtolower($crow['EXTRA'] ?? '');
                $is_generated = (strpos($extra, 'generated') !== false && strpos($extra, 'virtual') !== false)
                    || (strpos($extra, 'generated') !== false && strpos($extra, 'stored') !== false);
                $cols[] = [
                    'name' => $crow['COLUMN_NAME'],
                    'data_type' => $crow['DATA_TYPE'],
                    'column_type' => $crow['COLUMN_TYPE'],
                    'encoding' => psm_test_column_encoding($crow['DATA_TYPE'], $crow['COLUMN_TYPE']),
                    'generated' => $is_generated,
                ];
            }
            mysqli_stmt_close($col_stmt);

            $tables[$tname] = [
                'row_count' => $row_count,
                'auto_increment' => $trow['AUTO_INCREMENT'] !== null ? intval($trow['AUTO_INCREMENT']) : null,
                'columns' => $cols,
            ];
        }
        return $tables;
    }

    function psm_test_create_snapshot(mysqli $conn, string $name = 'baseline', bool $overwrite = true): array
    {
        $clean_name = psm_test_sanitize_name($name);
        $snap_dir = psm_test_snapshot_dir();
        $target_path = $snap_dir . '/' . $clean_name . '.json';

        if (!$overwrite && file_exists($target_path)) {
            throw new RuntimeException("Snapshot '{$clean_name}' already exists.");
        }

        $inventory = psm_test_get_schema_inventory($conn);
        $exported_tables = [];
        $total_rows = 0;

        foreach ($inventory as $table_name => $meta) {
            $safe_table = str_replace('`', '``', $table_name);
            $select_parts = [];
            $stored_cols = [];

            foreach ($meta['columns'] as $col) {
                if (!empty($col['generated'])) {
                    continue;
                }
                $safe_col = str_replace('`', '``', $col['name']);
                if ($col['encoding'] === 'vector') {
                    $select_parts[] = "IF(`{$safe_col}` IS NULL, NULL, VEC_ToText(`{$safe_col}`)) AS `{$safe_col}`";
                } elseif ($col['encoding'] === 'hex') {
                    $select_parts[] = "IF(`{$safe_col}` IS NULL, NULL, HEX(`{$safe_col}`)) AS `{$safe_col}`";
                } else {
                    $select_parts[] = "`{$safe_col}`";
                }
                $stored_cols[] = [
                    'name' => $col['name'],
                    'encoding' => $col['encoding'],
                ];
            }

            $rows = [];
            if (!empty($select_parts)) {
                $sql = "SELECT " . implode(', ', $select_parts) . " FROM `{$safe_table}`";
                $res = mysqli_query($conn, $sql);
                if (!$res) {
                    throw new RuntimeException("Snapshot read failed on `{$table_name}`: " . mysqli_error($conn));
                }
                while ($r = mysqli_fetch_assoc($res)) {
                    $row_vals = [];
                    foreach ($stored_cols as $sc) {
                        $row_vals[] = $r[$sc['name']];
                    }
                    $rows[] = $row_vals;
                }
            }

            $total_rows += count($rows);
            $exported_tables[$table_name] = [
                'auto_increment' => $meta['auto_increment'],
                'columns' => $stored_cols,
                'rows' => $rows,
            ];
        }

        $artifact_manifest = [];
        foreach (psm_test_artifact_dirs() as $key => $dir) {
            $artifact_manifest[$key] = psm_test_scan_files($dir);
        }

        $tables_json = json_encode($exported_tables, JSON_UNESCAPED_UNICODE);
        $payload = [
            'version' => 1,
            'name' => $clean_name,
            'created_at' => date('Y-m-d H:i:s'),
            'database' => 'psm_db',
            'total_rows' => $total_rows,
            'checksum' => hash('sha256', $tables_json),
            'artifact_manifest' => $artifact_manifest,
            'tables' => $exported_tables,
        ];

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new RuntimeException("Failed to serialize snapshot JSON: " . json_last_error_msg());
        }

        $tmp_path = $target_path . '.tmp.' . getmypid();
        if (file_put_contents($tmp_path, $encoded, LOCK_EX) === false) {
            throw new RuntimeException("Failed to write temporary snapshot file.");
        }
        if (!rename($tmp_path, $target_path)) {
            @unlink($tmp_path);
            throw new RuntimeException("Failed to finalize snapshot file.");
        }

        return [
            'name' => $clean_name,
            'created_at' => $payload['created_at'],
            'size_bytes' => filesize($target_path),
            'table_count' => count($exported_tables),
            'total_rows' => $total_rows,
        ];
    }

    function psm_test_list_snapshots(): array
    {
        $dir = psm_test_snapshot_dir();
        $list = [];
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $raw = @file_get_contents($file);
            $meta = $raw ? json_decode($raw, true) : null;
            $base = basename($file, '.json');
            if (is_array($meta) && isset($meta['tables'])) {
                $list[] = [
                    'name' => $meta['name'] ?? $base,
                    'created_at' => $meta['created_at'] ?? date('Y-m-d H:i:s', filemtime($file)),
                    'size_bytes' => filesize($file),
                    'table_count' => count($meta['tables']),
                    'total_rows' => intval($meta['total_rows'] ?? 0),
                    'is_baseline' => ($base === 'baseline'),
                    'is_auto' => (strpos($base, 'auto_') === 0),
                ];
            }
        }
        usort($list, function ($a, $b) {
            if ($a['is_baseline'] !== $b['is_baseline']) {
                return $a['is_baseline'] ? -1 : 1;
            }
            return strcmp($b['created_at'], $a['created_at']);
        });
        return $list;
    }

    function psm_test_sql_literal(mysqli $conn, $val, string $encoding): string
    {
        if ($val === null) {
            return 'NULL';
        }
        if ($encoding === 'vector') {
            $escaped = mysqli_real_escape_string($conn, (string)$val);
            return "VEC_FromText('{$escaped}')";
        }
        if ($encoding === 'hex') {
            $escaped = mysqli_real_escape_string($conn, (string)$val);
            return "UNHEX('{$escaped}')";
        }
        if ($encoding === 'bit') {
            return (string)intval($val);
        }
        $escaped = mysqli_real_escape_string($conn, (string)$val);
        return "'{$escaped}'";
    }

    function psm_test_restore_snapshot(mysqli $conn, string $name = 'baseline', bool $clean_new_files = true): array
    {
        $clean_name = psm_test_sanitize_name($name);
        $path = psm_test_snapshot_dir() . '/' . $clean_name . '.json';
        if (!is_file($path)) {
            throw new RuntimeException("Snapshot '{$clean_name}' does not exist.");
        }

        $raw = file_get_contents($path);
        $snapshot = json_decode($raw, true);
        if (!is_array($snapshot) || !isset($snapshot['tables']) || !is_array($snapshot['tables'])) {
            throw new RuntimeException("Snapshot '{$clean_name}' is corrupted or invalid.");
        }
        if (isset($snapshot['checksum'])) {
            $expected = hash('sha256', json_encode($snapshot['tables'], JSON_UNESCAPED_UNICODE));
            if (!hash_equals($snapshot['checksum'], $expected)) {
                throw new RuntimeException("Snapshot '{$clean_name}' checksum mismatch. Aborting restore.");
            }
        }

        $live_inventory = psm_test_get_schema_inventory($conn);
        $restored_tables = 0;
        $restored_rows = 0;

        // Schema-evolution compatibility maps so older snapshots restore cleanly
        // without wiping newly added tables (e.g., alert_device, faculty, hall_sitting).
        $table_aliases = [
            'short_leave' => 'temporary_leave',
        ];
        $column_aliases = [
            'student' => [
                'faculty' => 'faculty_code',
            ],
        ];

        // Resolve which live tables this snapshot actually covers
        $resolved_tables = [];
        foreach ($snapshot['tables'] as $snap_table => $tdata) {
            $target_table = $snap_table;
            if (!isset($live_inventory[$target_table]) && isset($table_aliases[$snap_table]) && isset($live_inventory[$table_aliases[$snap_table]])) {
                $target_table = $table_aliases[$snap_table];
            }
            if (!isset($live_inventory[$target_table])) {
                continue;
            }
            $resolved_tables[$target_table] = $tdata;
        }

        $auto_increments = [];

        mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 0");
        mysqli_begin_transaction($conn);
        try {
            // Only clear live tables that are present in this snapshot so newly introduced
            // tables (such as alert_device or faculty) are NEVER accidentally wiped!
            foreach (array_keys($resolved_tables) as $target_table) {
                $safe_table = str_replace('`', '``', $target_table);
                if (!mysqli_query($conn, "DELETE FROM `{$safe_table}`")) {
                    throw new RuntimeException("Failed to clear `{$target_table}`: " . mysqli_error($conn));
                }
            }

            foreach ($resolved_tables as $table_name => $tdata) {
                $safe_table = str_replace('`', '``', $table_name);
                $live_col_names = array_flip(array_map(function ($c) {
                    return $c['name'];
                }, $live_inventory[$table_name]['columns']));
                $col_map = $column_aliases[$table_name] ?? [];

                $snap_cols = $tdata['columns'] ?? [];
                $active_indices = [];
                $insert_col_sql = [];
                $mapped_live_cols = [];
                foreach ($snap_cols as $idx => $sc) {
                    $src_name = $sc['name'];
                    $dest_name = isset($live_col_names[$src_name])
                        ? $src_name
                        : (isset($col_map[$src_name]) && isset($live_col_names[$col_map[$src_name]]) ? $col_map[$src_name] : null);
                    if ($dest_name !== null && !isset($mapped_live_cols[$dest_name])) {
                        $mapped_live_cols[$dest_name] = true;
                        $active_indices[] = $idx;
                        $safe_col = str_replace('`', '``', $dest_name);
                        $insert_col_sql[] = "`{$safe_col}`";
                    }
                }

                $rows = $tdata['rows'] ?? [];
                if (!empty($rows) && !empty($insert_col_sql)) {
                    $chunk_size = 50;
                    $chunks = array_chunk($rows, $chunk_size);
                    foreach ($chunks as $chunk) {
                        $values_sql = [];
                        foreach ($chunk as $row) {
                            $tuple = [];
                            foreach ($active_indices as $idx) {
                                $enc = $snap_cols[$idx]['encoding'] ?? 'raw';
                                $val = array_key_exists($idx, $row) ? $row[$idx] : null;
                                $tuple[] = psm_test_sql_literal($conn, $val, $enc);
                            }
                            $values_sql[] = '(' . implode(', ', $tuple) . ')';
                        }
                        $sql_insert = "INSERT INTO `{$safe_table}` (" . implode(', ', $insert_col_sql) . ") VALUES " . implode(', ', $values_sql);
                        if (!mysqli_query($conn, $sql_insert)) {
                            throw new RuntimeException("Failed restoring rows into `{$table_name}`: " . mysqli_error($conn));
                        }
                        $restored_rows += count($chunk);
                    }
                }

                if (isset($tdata['auto_increment']) && $tdata['auto_increment'] !== null) {
                    $auto_increments[$safe_table] = max(1, intval($tdata['auto_increment']));
                }
                $restored_tables++;
            }

            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 1");
            throw $e;
        } finally {
            mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 1");
        }

        // Apply AUTO_INCREMENT counters AFTER commit so DDL does not break transaction atomicity
        foreach ($auto_increments as $safe_table => $ai) {
            mysqli_query($conn, "ALTER TABLE `{$safe_table}` AUTO_INCREMENT = {$ai}");
        }

        $cleaned_files = 0;
        if ($clean_new_files && isset($snapshot['artifact_manifest']) && is_array($snapshot['artifact_manifest'])) {
            $dirs = psm_test_artifact_dirs();
            foreach ($dirs as $key => $dir) {
                if (!is_dir($dir) || !isset($snapshot['artifact_manifest'][$key])) {
                    continue;
                }
                $baseline_set = array_flip($snapshot['artifact_manifest'][$key]);
                $current_files = psm_test_scan_files($dir);
                $base_real = realpath($dir) ?: $dir;
                foreach ($current_files as $rel) {
                    if (!isset($baseline_set[$rel])) {
                        $full = $base_real . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                        if (is_file($full) && @unlink($full)) {
                            $cleaned_files++;
                        }
                    }
                }
                if ($key !== 'reports') {
                    psm_test_prune_empty_dirs($base_real);
                }
            }
        }

        return [
            'name' => $clean_name,
            'restored_tables' => $restored_tables,
            'restored_rows' => $restored_rows,
            'cleaned_files' => $cleaned_files,
        ];
    }

    function psm_test_delete_snapshot(string $name): bool
    {
        $clean_name = psm_test_sanitize_name($name);
        $path = psm_test_snapshot_dir() . '/' . $clean_name . '.json';
        if (!is_file($path)) {
            throw new RuntimeException("Snapshot '{$clean_name}' not found.");
        }
        return @unlink($path);
    }

    /**
     * Shared wipe helper for partial DB resets and associated artifact cleanups.
     */
    function psm_test_wipe_tables_and_artifacts(mysqli $conn, array $tables, array $artifact_keys): array
    {
        $cleared_rows = 0;

        mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 0");
        try {
            foreach ($tables as $tbl) {
                $safe = str_replace('`', '``', $tbl);
                $chk = mysqli_query($conn, "SHOW TABLES LIKE '{$safe}'");
                if ($chk && mysqli_num_rows($chk) > 0) {
                    $cnt_r = mysqli_query($conn, "SELECT COUNT(*) AS c FROM `{$safe}`");
                    $cnt = $cnt_r ? intval(mysqli_fetch_assoc($cnt_r)['c'] ?? 0) : 0;
                    mysqli_query($conn, "DELETE FROM `{$safe}`");
                    mysqli_query($conn, "ALTER TABLE `{$safe}` AUTO_INCREMENT = 1");
                    $cleared_rows += $cnt;
                }
            }
        } finally {
            mysqli_query($conn, "SET FOREIGN_KEY_CHECKS = 1");
        }

        $cleaned_files = 0;
        $dirs = psm_test_artifact_dirs();
        foreach ($artifact_keys as $key) {
            $dir = $dirs[$key] ?? '';
            if ($dir && is_dir($dir)) {
                $base_real = realpath($dir) ?: $dir;
                foreach (psm_test_scan_files($base_real) as $rel) {
                    $full = $base_real . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    if (is_file($full) && @unlink($full)) {
                        $cleaned_files++;
                    }
                }
                if ($key !== 'reports') {
                    psm_test_prune_empty_dirs($base_real);
                }
            }
        }

        return [
            'cleared_tables' => $tables,
            'cleared_rows' => $cleared_rows,
            'cleaned_files' => $cleaned_files,
        ];
    }

    function psm_test_reset_transient(mysqli $conn): array
    {
        return psm_test_wipe_tables_and_artifacts(
            $conn,
            ['temporary_leave', 'recognition_event', 'notification', 'report'],
            ['reports', 'temp']
        );
    }

    /**
     * Clean slate reset for operational/exam activity while keeping master setup
     * (users, students, invigilators, facial embeddings, courses, halls, cameras).
     */
    function psm_test_reset_exam_activity(mysqli $conn): array
    {
        return psm_test_wipe_tables_and_artifacts(
            $conn,
            [
                'temporary_leave',
                'attendance_record',
                'exam_seat',
                'session_invigilator',
                'recognition_event',
                'notification',
                'report',
                'exam_session',
                'hall_sitting',
            ],
            ['reports', 'temp', 'exam_session']
        );
    }
}
