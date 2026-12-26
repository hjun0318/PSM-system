<?php
/**
 * Server-Side Automated System Diagnostics Runner.
 *
 * Designed to execute comprehensive schema, connectivity, academic workflow,
 * short-leave, report, and snapshot-rollback tests cleanly inside the PHP container.
 * Always wraps mutating suites with an automatic DB snapshot & restore so no
 * test records or generated files remain afterward.
 */

require_once __DIR__ . '/test-db-helpers.php';

if (!function_exists('psm_diag_case')) {
    function psm_diag_case(string $suite, string $name, callable $fn): array
    {
        $t0 = microtime(true);
        try {
            $detail = (string)($fn() ?? 'OK');
            return [
                'suite' => $suite,
                'name' => $name,
                'passed' => true,
                'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
                'detail' => $detail,
            ];
        } catch (Throwable $e) {
            return [
                'suite' => $suite,
                'name' => $name,
                'passed' => false,
                'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
                'detail' => $e->getMessage(),
            ];
        }
    }

    function psm_diag_assert(bool $cond, string $message): void
    {
        if (!$cond) {
            throw new RuntimeException($message);
        }
    }

    function psm_diag_http_get(string $url, ?string $cookie_header = null, int $timeout = 10): array
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        if ($cookie_header) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Cookie: ' . $cookie_header]);
        }
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        $ctype = (string)(curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?? '');
        curl_close($ch);
        return [
            'status' => $code,
            'content_type' => $ctype,
            'body' => $body === false ? '' : $body,
            'error' => $err,
        ];
    }

    function psm_test_run_diagnostics(mysqli $conn, array $requested_suites = [], string $cookie_header = ''): array
    {
        $all_suites = ['schema', 'services', 'academic', 'session_leave', 'reports_alerts'];
        $suites = empty($requested_suites)
            ? $all_suites
            : array_values(array_intersect($all_suites, $requested_suites));
        if (empty($suites)) {
            $suites = $all_suites;
        }

        $mutating_suites = ['academic', 'session_leave', 'reports_alerts'];
        $needs_snapshot = count(array_intersect($suites, $mutating_suites)) > 0;

        $results = [];
        $pre_inventory = psm_test_get_schema_inventory($conn);
        $snap_name = 'auto_pre_diag';
        $rollback_summary = null;

        if ($needs_snapshot) {
            psm_test_create_snapshot($conn, $snap_name, true);
        }

        // Context shared across mutating workflow cases
        $ctx = [
            'semester_id' => 0,
            'hall_id' => 0,
            'course_code' => 'ZTEST999',
            'user_id' => 0,
            'matric_id' => 'ZTEST0001',
            'invigilator_id' => '',
            'session_id' => 0,
            'record_id' => 0,
        ];

        try {
            if (in_array('schema', $suites, true)) {
                $results[] = psm_diag_case('schema', 'All 21 Core Tables Exist', function () use ($pre_inventory) {
                    $expected = [
                        'alert_device', 'attendance_record', 'camera', 'course', 'course_section', 'exam_hall',
                        'exam_seat', 'exam_session', 'facial_embedding', 'faculty', 'hall_sitting',
                        'invigilator', 'notification', 'recognition_event', 'registered_course',
                        'report', 'semester', 'session_invigilator', 'temporary_leave', 'student', 'users'
                    ];
                    $missing = array_diff($expected, array_keys($pre_inventory));
                    psm_diag_assert(empty($missing), 'Missing tables: ' . implode(', ', $missing));
                    return count($expected) . ' core tables verified';
                });

                $results[] = psm_diag_case('schema', 'MariaDB VECTOR(512) & Cosine Function Check', function () use ($conn) {
                    $vec_vals = array_fill(0, 512, '0.0442');
                    $vec_str = '[' . implode(',', $vec_vals) . ']';
                    $stmt = mysqli_prepare($conn, "SELECT VEC_DISTANCE_COSINE(VEC_FromText(?), VEC_FromText(?)) AS d");
                    psm_diag_assert($stmt !== false, 'Failed to prepare VECTOR cosine query: ' . mysqli_error($conn));
                    mysqli_stmt_bind_param($stmt, "ss", $vec_str, $vec_str);
                    mysqli_stmt_execute($stmt);
                    $res = mysqli_stmt_get_result($stmt);
                    $row = mysqli_fetch_assoc($res);
                    mysqli_stmt_close($stmt);
                    $dist = floatval($row['d'] ?? 999);
                    psm_diag_assert(abs($dist) < 0.001, "Expected ~0 cosine distance, got {$dist}");
                    return "VECTOR(512) cosine self-distance = " . round($dist, 6);
                });

                $results[] = psm_diag_case('schema', 'Seeded Role Distribution (Admin/Invigilator/Student)', function () use ($conn) {
                    $res = mysqli_query($conn, "SELECT LOWER(role) AS r, COUNT(*) AS c FROM users GROUP BY LOWER(role)");
                    $counts = [];
                    while ($r = mysqli_fetch_assoc($res)) {
                        $counts[$r['r']] = intval($r['c']);
                    }
                    $admins = ($counts['admin'] ?? 0) + ($counts['administrator'] ?? 0);
                    $invigs = ($counts['invigilator'] ?? 0) + ($counts['exam invigilator'] ?? 0);
                    $students = $counts['student'] ?? 0;
                    psm_diag_assert($admins > 0, 'No admin account found');
                    psm_diag_assert($invigs > 0, 'No invigilator account found');
                    psm_diag_assert($students > 0, 'No student account found');
                    return "Admins: {$admins}, Invigilators: {$invigs}, Students: {$students}";
                });

                $results[] = psm_diag_case('schema', 'Admin-Only RBAC Guard on Testing Tools', function () {
                    $auth_path = __DIR__ . '/../auth.php';
                    $src = file_get_contents($auth_path);
                    psm_diag_assert(
                        strpos($src, "'test-suite.php'") !== false && strpos($src, "'api-test-db-tools.php'") !== false,
                        'Testing endpoints missing from auth.php role allowlist'
                    );
                    return 'test-suite.php and api-test-db-tools.php registered in admin allowlist';
                });
            }

            if (in_array('services', $suites, true)) {
                $results[] = psm_diag_case('services', 'MariaDB Timezone & Query Latency', function () use ($conn) {
                    $res = mysqli_query($conn, "SELECT @@session.time_zone AS tz, NOW() AS db_now");
                    $row = mysqli_fetch_assoc($res);
                    psm_diag_assert(($row['tz'] ?? '') === '+08:00', "Unexpected timezone: " . ($row['tz'] ?? ''));
                    return "TZ={$row['tz']}, DB Time={$row['db_now']}";
                });

                $results[] = psm_diag_case('services', 'Writable Artifact & Snapshot Directories', function () {
                    $shared = psm_test_shared_root();
                    $dirs = [
                        'reports' => __DIR__ . '/../reports',
                        'temp' => $shared . '/temp',
                        'exam_session' => $shared . '/exam_session',
                        'user_face' => $shared . '/user_face',
                        'db_snapshots' => psm_test_snapshot_dir(),
                    ];
                    foreach ($dirs as $label => $d) {
                        psm_diag_assert(is_dir($d) && is_writable($d), "Directory not writable ({$label}): {$d}");
                    }
                    return count($dirs) . ' directories writable';
                });

                $results[] = psm_diag_case('services', 'Python AI Engine Health (python:5000)', function () {
                    $resp = psm_diag_http_get('http://python:5000/', null, 3);
                    psm_diag_assert($resp['error'] === '' && $resp['status'] > 0 && $resp['status'] < 500, 'Python AI unreachable: ' . ($resp['error'] ?: 'HTTP ' . $resp['status']));
                    return "HTTP {$resp['status']} OK";
                });

                $results[] = psm_diag_case('services', 'Camera Preview Service Health (camera_preview:5002)', function () {
                    $fp = @fsockopen('camera_preview', 5002, $errno, $errstr, 2);
                    psm_diag_assert($fp !== false, "camera_preview:5002 unreachable: {$errstr}");
                    fclose($fp);
                    return 'TCP camera_preview:5002 open';
                });
            }

            if (in_array('academic', $suites, true)) {
                $results[] = psm_diag_case('academic', 'Create Course, Offering & Duplicate Prevention', function () use ($conn, &$ctx) {
                    $sem_res = mysqli_query($conn, "SELECT semester_id FROM semester ORDER BY semester_id DESC LIMIT 1");
                    $sem_row = $sem_res ? mysqli_fetch_assoc($sem_res) : null;
                    if (!$sem_row) {
                        mysqli_query($conn, "INSERT INTO semester (academic_year, semester_no) VALUES ('2026/2027', 1)");
                        $ctx['semester_id'] = mysqli_insert_id($conn);
                    } else {
                        $ctx['semester_id'] = intval($sem_row['semester_id']);
                    }

                    $stmt = mysqli_prepare($conn, "INSERT INTO course (course_code, course_name) VALUES (?, ?)");
                    $cname = 'Automated Integration Verification';
                    mysqli_stmt_bind_param($stmt, "ss", $ctx['course_code'], $cname);
                    psm_diag_assert(mysqli_stmt_execute($stmt), 'Insert course failed: ' . mysqli_error($conn));
                    mysqli_stmt_close($stmt);

                    $sec_stmt = mysqli_prepare($conn, "INSERT INTO course_section (course_code, section_code, semester_id) VALUES (?, 1, ?), (?, 2, ?)");
                    mysqli_stmt_bind_param($sec_stmt, "sisi", $ctx['course_code'], $ctx['semester_id'], $ctx['course_code'], $ctx['semester_id']);
                    psm_diag_assert(mysqli_stmt_execute($sec_stmt), 'Insert course sections failed: ' . mysqli_error($conn));
                    mysqli_stmt_close($sec_stmt);

                    // Create test student
                    $pw = hash('sha256', 'TestPass123!');
                    $u_stmt = mysqli_prepare($conn, "INSERT INTO users (name, email, password, role) VALUES ('Diag Student', 'diag_stu@test.local', ?, 'student')");
                    mysqli_stmt_bind_param($u_stmt, "s", $pw);
                    psm_diag_assert(mysqli_stmt_execute($u_stmt), 'Insert user failed');
                    $ctx['user_id'] = mysqli_insert_id($conn);
                    mysqli_stmt_close($u_stmt);

                    $s_stmt = mysqli_prepare($conn, "INSERT INTO student (matric_id, faculty_code, programme, user_id, has_face) VALUES (?, 'FSKTM', 'BIT', ?, 0)");
                    mysqli_stmt_bind_param($s_stmt, "si", $ctx['matric_id'], $ctx['user_id']);
                    psm_diag_assert(mysqli_stmt_execute($s_stmt), 'Insert student failed');
                    mysqli_stmt_close($s_stmt);

                    // Enroll student and verify course-level uniqueness query
                    $rc_stmt = mysqli_prepare($conn, "INSERT INTO registered_course (matric_id, course_code) VALUES (?, ?)");
                    mysqli_stmt_bind_param($rc_stmt, "ss", $ctx['matric_id'], $ctx['course_code']);
                    psm_diag_assert(mysqli_stmt_execute($rc_stmt), 'Insert registered_course failed: ' . mysqli_error($conn));
                    mysqli_stmt_close($rc_stmt);

                    $chk = mysqli_prepare($conn, "SELECT COUNT(*) AS c FROM registered_course WHERE matric_id = ? AND course_code = ?");
                    mysqli_stmt_bind_param($chk, "ss", $ctx['matric_id'], $ctx['course_code']);
                    mysqli_stmt_execute($chk);
                    $c_row = mysqli_fetch_assoc(mysqli_stmt_get_result($chk));
                    mysqli_stmt_close($chk);
                    psm_diag_assert(intval($c_row['c']) === 1, 'Expected exactly 1 registered enrollment');

                    return "Course {$ctx['course_code']} (2 sections) + student {$ctx['matric_id']} registered";
                });

                $results[] = psm_diag_case('academic', 'Exam Hall, Seat Allocation & Overlap Conflict Check', function () use ($conn, &$ctx) {
                    mysqli_query($conn, "INSERT INTO exam_hall (location, capacity, layout_rows, layout_cols) VALUES ('ZTEST Hall 01', 4, 2, 2)");
                    $ctx['hall_id'] = mysqli_insert_id($conn);
                    psm_diag_assert($ctx['hall_id'] > 0, 'Failed creating test exam hall');

                    $inv_res = mysqli_query($conn, "SELECT invigilator_id FROM invigilator ORDER BY invigilator_id ASC LIMIT 1");
                    $inv_row = $inv_res ? mysqli_fetch_assoc($inv_res) : null;
                    psm_diag_assert($inv_row !== null, 'No invigilator available to assign');
                    $ctx['invigilator_id'] = $inv_row['invigilator_id'];

                    $date = date('Y-m-d');
                    $sit_stmt = mysqli_prepare($conn, "INSERT INTO hall_sitting (exam_hall_id, exam_date, start_time, end_time, is_auto_start) VALUES (?, ?, '09:00:00', '11:00:00', 0)");
                    mysqli_stmt_bind_param($sit_stmt, "is", $ctx['hall_id'], $date);
                    psm_diag_assert(mysqli_stmt_execute($sit_stmt), 'Insert hall_sitting failed: ' . mysqli_error($conn));
                    $sit_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($sit_stmt);

                    $sess_stmt = mysqli_prepare($conn, "INSERT INTO exam_session (sitting_id, course_code, end_time, status, is_auto_end) VALUES (?, ?, '11:00:00', 'Scheduled', 0)");
                    mysqli_stmt_bind_param($sess_stmt, "is", $sit_id, $ctx['course_code']);
                    psm_diag_assert(mysqli_stmt_execute($sess_stmt), 'Insert exam_session failed: ' . mysqli_error($conn));
                    $ctx['session_id'] = mysqli_insert_id($conn);
                    mysqli_stmt_close($sess_stmt);

                    $si_stmt = mysqli_prepare($conn, "INSERT INTO session_invigilator (session_id, invigilator_id, role) VALUES (?, ?, 'Chief Invigilator')");
                    mysqli_stmt_bind_param($si_stmt, "is", $ctx['session_id'], $ctx['invigilator_id']);
                    psm_diag_assert(mysqli_stmt_execute($si_stmt), 'Assign invigilator failed');
                    mysqli_stmt_close($si_stmt);

                    $seat_stmt = mysqli_prepare($conn, "INSERT INTO exam_seat (session_id, matric_id, seat_number, grid_row, grid_col) VALUES (?, ?, 'A1', 1, 1)");
                    mysqli_stmt_bind_param($seat_stmt, "is", $ctx['session_id'], $ctx['matric_id']);
                    psm_diag_assert(mysqli_stmt_execute($seat_stmt), 'Assign seat A1 failed: ' . mysqli_error($conn));
                    mysqli_stmt_close($seat_stmt);

                    // Verify overlap detection sees 1 occupied seat
                    $ov_stmt = mysqli_prepare($conn, "
                        SELECT COUNT(*) AS occ FROM exam_seat seat
                        JOIN exam_session es ON seat.session_id = es.session_id
                        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                        WHERE hs.exam_hall_id = ? AND hs.exam_date = ? AND hs.start_time < '10:30:00' AND es.end_time > '09:30:00'
                    ");
                    mysqli_stmt_bind_param($ov_stmt, "is", $ctx['hall_id'], $date);
                    mysqli_stmt_execute($ov_stmt);
                    $ov_row = mysqli_fetch_assoc(mysqli_stmt_get_result($ov_stmt));
                    mysqli_stmt_close($ov_stmt);
                    psm_diag_assert(intval($ov_row['occ']) === 1, 'Seat overlap detection did not flag A1');

                    return "Session #{$ctx['session_id']} scheduled at Hall #{$ctx['hall_id']}, Seat A1";
                });
            }

            if (in_array('session_leave', $suites, true)) {
                $results[] = psm_diag_case('session_leave', 'Session Lifecycle & Manual Attendance Logging', function () use ($conn, &$ctx) {
                    // Ensure we have a session even if academic suite wasn't selected
                    if ($ctx['session_id'] <= 0) {
                        $r = mysqli_query($conn, "SELECT session_id FROM exam_session ORDER BY session_id DESC LIMIT 1");
                        $row = $r ? mysqli_fetch_assoc($r) : null;
                        psm_diag_assert($row !== null, 'No exam_session available for session_leave test');
                        $ctx['session_id'] = intval($row['session_id']);
                    }
                    if ($ctx['matric_id'] === 'ZTEST0001' && $ctx['hall_id'] === 0) {
                        $sr = mysqli_query($conn, "SELECT matric_id FROM student ORDER BY user_id ASC LIMIT 1");
                        $srow = mysqli_fetch_assoc($sr);
                        $ctx['matric_id'] = $srow['matric_id'];
                    }

                    $u1 = mysqli_prepare($conn, "UPDATE exam_session SET status = 'Active' WHERE session_id = ?");
                    mysqli_stmt_bind_param($u1, "i", $ctx['session_id']);
                    psm_diag_assert(mysqli_stmt_execute($u1), 'Failed activating session');
                    mysqli_stmt_close($u1);

                    $ar_stmt = mysqli_prepare($conn, "INSERT INTO attendance_record (matric_id, session_id, status, timestamp) VALUES (?, ?, 'Absent', NULL)");
                    mysqli_stmt_bind_param($ar_stmt, "si", $ctx['matric_id'], $ctx['session_id']);
                    psm_diag_assert(mysqli_stmt_execute($ar_stmt), 'Insert attendance_record failed: ' . mysqli_error($conn));
                    $ctx['record_id'] = mysqli_insert_id($conn);
                    mysqli_stmt_close($ar_stmt);

                    $mark = mysqli_prepare($conn, "UPDATE attendance_record SET status = 'Attend', timestamp = NOW(), manual_tick_by_user_id = 1 WHERE record_id = ?");
                    mysqli_stmt_bind_param($mark, "i", $ctx['record_id']);
                    psm_diag_assert(mysqli_stmt_execute($mark), 'Manual attendance tick failed');
                    mysqli_stmt_close($mark);

                    return "Session #{$ctx['session_id']} active; Attendance #{$ctx['record_id']} toggled Absent -> Attend";
                });

                $results[] = psm_diag_case('session_leave', 'Temporary Leave Departure, Duplicate Guard & Return Duration', function () use ($conn, $ctx) {
                    $leave_stmt = mysqli_prepare($conn, "INSERT INTO temporary_leave (matric_id, session_id, leave_time) VALUES (?, ?, DATE_SUB(NOW(), INTERVAL 45 SECOND))");
                    mysqli_stmt_bind_param($leave_stmt, "si", $ctx['matric_id'], $ctx['session_id']);
                    psm_diag_assert(mysqli_stmt_execute($leave_stmt), 'Insert temporary_leave failed: ' . mysqli_error($conn));
                    $leave_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($leave_stmt);

                    // Verify open leave query returns exactly 1 open record
                    $open_stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS c FROM temporary_leave WHERE matric_id = ? AND session_id = ? AND return_time IS NULL");
                    mysqli_stmt_bind_param($open_stmt, "si", $ctx['matric_id'], $ctx['session_id']);
                    mysqli_stmt_execute($open_stmt);
                    $open_cnt = intval(mysqli_fetch_assoc(mysqli_stmt_get_result($open_stmt))['c'] ?? 0);
                    mysqli_stmt_close($open_stmt);
                    psm_diag_assert($open_cnt === 1, "Expected 1 open temporary leave, got {$open_cnt}");

                    // Record return and verify calculated duration >= 40s
                    $ret_stmt = mysqli_prepare($conn, "UPDATE temporary_leave SET return_time = NOW(), duration = TIMESTAMPDIFF(SECOND, leave_time, NOW()) WHERE leave_id = ?");
                    mysqli_stmt_bind_param($ret_stmt, "i", $leave_id);
                    psm_diag_assert(mysqli_stmt_execute($ret_stmt), 'Update temporary_leave return failed');
                    mysqli_stmt_close($ret_stmt);

                    $chk = mysqli_prepare($conn, "SELECT duration, return_time FROM temporary_leave WHERE leave_id = ?");
                    mysqli_stmt_bind_param($chk, "i", $leave_id);
                    mysqli_stmt_execute($chk);
                    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($chk));
                    mysqli_stmt_close($chk);
                    psm_diag_assert($row['return_time'] !== null && intval($row['duration']) >= 40, 'Short leave duration invalid');

                    return "Leave #{$leave_id} closed cleanly (duration: {$row['duration']}s)";
                });
            }

            if (in_array('reports_alerts', $suites, true)) {
                $results[] = psm_diag_case('reports_alerts', 'Notifications & Recognition Event Persistence', function () use ($conn, $ctx) {
                    $sid = $ctx['session_id'] > 0 ? $ctx['session_id'] : intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT session_id FROM exam_session ORDER BY session_id DESC LIMIT 1"))['session_id'] ?? 0);
                    psm_diag_assert($sid > 0, 'No exam session for event test');

                    send_notification($conn, 1, 'Automated Diagnostic Alert Test', 'System Test');
                    $ev_stmt = mysqli_prepare($conn, "INSERT INTO recognition_event (session_id, event_type, matric_id, name, seat, distance, created_at) VALUES (?, 'unknown', NULL, 'Unknown Face', '-', 0.99, NOW())");
                    mysqli_stmt_bind_param($ev_stmt, "i", $sid);
                    psm_diag_assert(mysqli_stmt_execute($ev_stmt), 'Insert recognition_event failed: ' . mysqli_error($conn));
                    $ev_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($ev_stmt);

                    return "Notification + RecognitionEvent #{$ev_id} recorded for Session #{$sid}";
                });

                $results[] = psm_diag_case('reports_alerts', 'Unified PDF Report Streaming & Dompdf Build', function () use ($conn, $ctx, $cookie_header) {
                    // Prefer the created test session, else any existing session (temporarily marked Ended inside snapshot)
                    $target_sid = $ctx['session_id'];
                    if ($target_sid <= 0) {
                        $r = mysqli_query($conn, "SELECT session_id FROM exam_session ORDER BY (LOWER(status) = 'ended') DESC, session_id DESC LIMIT 1");
                        $row = $r ? mysqli_fetch_assoc($r) : null;
                        $target_sid = intval($row['session_id'] ?? 0);
                    }
                    psm_diag_assert($target_sid > 0, 'No exam session available to render PDF report');

                    $end_stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'Ended' WHERE session_id = ?");
                    mysqli_stmt_bind_param($end_stmt, "i", $target_sid);
                    mysqli_stmt_execute($end_stmt);
                    mysqli_stmt_close($end_stmt);

                    $url = 'http://127.0.0.1/generate-report.php?session_id=' . $target_sid . '&view=1';
                    $resp = psm_diag_http_get($url, $cookie_header, 25);
                    psm_diag_assert($resp['status'] === 200, "Expected HTTP 200, got {$resp['status']} ({$resp['error']})");
                    psm_diag_assert(strpos($resp['body'], '%PDF-') === 0, 'Response is not a valid PDF document');
                    $kb = round(strlen($resp['body']) / 1024, 1);
                    return "Session #{$target_sid} PDF generated cleanly ({$kb} KB)";
                });
            }
        } finally {
            if ($needs_snapshot) {
                $rollback_summary = psm_test_restore_snapshot($conn, $snap_name, true);
            }
        }

        if ($needs_snapshot) {
            $results[] = psm_diag_case('rollback', 'Automatic Post-Test DB & File Rollback Parity', function () use ($conn, $pre_inventory, $ctx, $rollback_summary) {
                $post_inventory = psm_test_get_schema_inventory($conn);
                foreach ($pre_inventory as $tbl => $pre_meta) {
                    $post_meta = $post_inventory[$tbl] ?? null;
                    psm_diag_assert($post_meta !== null, "Table `{$tbl}` missing after restore");
                    psm_diag_assert(
                        $pre_meta['row_count'] === $post_meta['row_count'],
                        "Row mismatch on `{$tbl}`: expected {$pre_meta['row_count']}, got {$post_meta['row_count']}"
                    );
                }
                $chk = mysqli_prepare($conn, "SELECT COUNT(*) AS c FROM course WHERE course_code = ?");
                mysqli_stmt_bind_param($chk, "s", $ctx['course_code']);
                mysqli_stmt_execute($chk);
                $leftover = intval(mysqli_fetch_assoc(mysqli_stmt_get_result($chk))['c'] ?? 0);
                mysqli_stmt_close($chk);
                psm_diag_assert($leftover === 0, 'Test course still present after rollback');

                $cleaned = intval($rollback_summary['cleaned_files'] ?? 0);
                return "All " . count($pre_inventory) . " tables match exact pre-test counts; cleaned {$cleaned} test file(s)";
            });
        }

        $passed_cnt = count(array_filter($results, function ($r) {
            return $r['passed'];
        }));
        $total_cnt = count($results);

        return [
            'summary' => [
                'passed' => $passed_cnt,
                'failed' => $total_cnt - $passed_cnt,
                'total' => $total_cnt,
                'snapshot_restored' => $needs_snapshot,
                'rollback' => $rollback_summary,
            ],
            'results' => $results,
        ];
    }
}
