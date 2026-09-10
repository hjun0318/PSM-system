<?php
ini_set('memory_limit', '512M'); 
set_time_limit(120);

// Start buffering IMMEDIATELY to swallow any stray spaces or PHP warnings
ob_start();

require_once "db.php";
include "auth.php";
require_once 'dompdf/autoload.inc.php';
use Dompdf\Dompdf;
use Dompdf\Options;

if (!isset($_GET['session_id'])) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "No session ID provided."]);
    exit();
}

$session_id = intval($_GET['session_id']);

// --- 1. Fetch Exam Data ---
$exam_query = "SELECT es.*, c.course_name, eh.location 
               FROM exam_session es 
               JOIN course c ON es.course_code = c.course_code 
               JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
               WHERE es.session_id = ?";
$stmt = mysqli_prepare($conn, $exam_query);
mysqli_stmt_bind_param($stmt, "i", $session_id);
mysqli_stmt_execute($stmt);
$exam = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

if (!$exam) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Exam session not found."]);
    exit();
}

// --- 2. Fetch Attendance Data ---
$attn_query = "SELECT ar.timestamp, ar.status, s.matric_id, u.name 
               FROM attendance_record ar 
               JOIN student s ON ar.matric_id = s.matric_id 
               JOIN users u ON s.user_id = u.user_id 
               WHERE ar.session_id = ? ORDER BY u.name ASC";
$attn_stmt = mysqli_prepare($conn, $attn_query);
mysqli_stmt_bind_param($attn_stmt, "i", $session_id);
mysqli_stmt_execute($attn_stmt);
$attendance_result = mysqli_stmt_get_result($attn_stmt);

$total_students = 0;
$present_students = 0;
$records = [];
while ($row = mysqli_fetch_assoc($attendance_result)) {
    $records[] = $row;
    $total_students++;
    if (strtolower($row['status']) == 'attend' || strtolower($row['status']) == 'present') {
        $present_students++;
    }
}
$attendance_rate = ($total_students > 0) ? round(($present_students / $total_students) * 100) : 0;

// --- 3. Fetch Security Alerts ---
$alerts = [];
$dir = "/app/shared/exam_session/" . $session_id . "/";
if (is_dir($dir)) {
    $files = glob($dir . "{unknown_*,unauthorized_*}.jpg", GLOB_BRACE);
    if ($files) {
        foreach ($files as $file) {
            $filename = basename($file);
            $type = (strpos($filename, 'unauthorized') !== false) ? 'Wrong Hall (Unauthorized)' : 'Unknown Individual';
            $time = date("g:i:s A", filemtime($file));
            
            $img_data = base64_encode(file_get_contents($file));
            $src = 'data:image/jpeg;base64,' . $img_data;
            
            $alerts[] = [
                'type' => $type,
                'time' => $time,
                'src' => $src
            ];
        }
        usort($alerts, function($a, $b) { return strtotime($a['time']) - strtotime($b['time']); });
    }
}

// Ensure the local logo exists and encode it for DomPDF, or leave blank if missing
$logo_path = 'assets/img/Official-Logo-UTHM-2026.png'; // Update this path to where your logo actually is
$logo_base64 = '';
if (file_exists($logo_path)) {
    $logo_base64 = 'data:image/png;base64,' . base64_encode(file_get_contents($logo_path));
}

$generated_time = date('l F d, Y, g:i:s A');

ob_end_clean();
ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Attendance Report - <?= htmlspecialchars($exam['course_code']) ?></title>
    <style>
        @page {
            margin: 40px 40px 60px 40px; /* Top, Right, Bottom, Left */
        }
        body { 
            font-family: 'Helvetica', 'Arial', sans-serif; 
            font-size: 11px;
            color: #111; 
            background: #fff; 
        }
        
        /* Layout Structure */
        .thick-divider {
            border-bottom: 2px solid #000;
            margin: 10px 0;
        }
        
        /* Header Section */
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-table td {
            vertical-align: top;
            border: none;
        }
        .header-logo {
            width: 250px;
        }
        .header-title {
            text-align: right;
            font-size: 10px;
            text-transform: uppercase;
        }
        .header-title h2 {
            margin: 0 0 5px 0;
            font-size: 12px;
            font-weight: bold;
        }

        /* Metadata Section */
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }
        .meta-table td {
            padding: 2px 0;
            border: none;
            vertical-align: top;
        }
        .meta-col-label { width: 120px; }
        .meta-col-colon { width: 15px; }

        /* Main Data Table */
        .data-table { 
            width: 100%; 
            border-collapse: collapse; 
            margin-top: 15px;
            margin-bottom: 15px; 
        }
        .data-table th, .data-table td { 
            border: 1px solid #d1d5db; 
            padding: 6px 8px; 
            font-size: 10px; 
        }
        .data-table th { 
            background-color: #000080; /* UTHM Dark Blue */
            color: #ffffff;
            font-weight: bold;
            text-align: left;
            text-transform: uppercase;
        }
        .data-table th.center, .data-table td.center { text-align: center; }
        .data-table tbody tr:nth-child(even) { background-color: #f9fafb; }
        
        /* Footer row of table */
        .data-table tfoot td {
            background-color: #ffffff;
            font-weight: bold;
            text-align: right;
            padding: 8px;
            border: 1px solid #d1d5db;
        }

        /* Notes Section */
        .note-section {
            font-size: 10px;
            margin-top: 10px;
        }
        .note-section strong {
            font-size: 11px;
        }
        
        /* Fixed Page Footer */
        footer {
            position: fixed;
            bottom: -30px;
            left: 0;
            right: 0;
            font-size: 9px;
            color: #333;
            display: table;
            width: 100%;
        }
        .footer-left { display: table-cell; text-align: left; }
        .footer-right { display: table-cell; text-align: right; }
        
        /* Pagination Trick for DomPDF */
        .page-number:before {
            content: "Page " counter(page);
        }

        /* Security Alert Styles */
        .page-break { page-break-before: always; }
        .alert-card { border: 1px solid #ef4444; margin-bottom: 15px; padding: 10px; width: 100%; box-sizing: border-box; }
        .alert-img { max-height: 150px; display: inline-block; vertical-align: top; }
        .alert-info { display: inline-block; vertical-align: top; margin-left: 15px; }
        .alert-title { color: #b91c1c; font-weight: bold; font-size: 12px; margin-top: 0; }
    </style>
</head>
<body>
    
    <footer>
        <div class="footer-left">Generated by Face Recognition Attendance System on <?= $generated_time ?></div>
        <div class="footer-right"><span class="page-number"></span></div>
    </footer>

    <table class="header-table">
        <tr>
            <td class="header-logo">
                <?php if($logo_base64): ?>
                    <img src="<?= $logo_base64 ?>" style="height: 55px;" alt="UTHM Logo">
                <?php else: ?>
                    <h1 style="color: #000080; margin:0;">UTHM</h1>
                <?php endif; ?>
            </td>
            <td class="header-title">
                <h2>OFFICIAL EXAM ATTENDANCE REPORT</h2>
                SEMESTER : 1<br>
                SESSION : 2026/2027
            </td>
        </tr>
    </table>
    
    <div class="thick-divider"></div>

    <table class="meta-table">
        <tr>
            <td class="meta-col-label">Course Code</td>
            <td class="meta-col-colon">:</td>
            <td><strong><?= htmlspecialchars($exam['course_code']) ?></strong></td>
        </tr>
        <tr>
            <td class="meta-col-label">Course Name</td>
            <td class="meta-col-colon">:</td>
            <td><strong><?= htmlspecialchars(strtoupper($exam['course_name'])) ?></strong></td>
        </tr>
        <tr>
            <td class="meta-col-label">Examination Date</td>
            <td class="meta-col-colon">:</td>
            <td><?= date("d F Y", strtotime($exam['exam_date'])) ?></td>
        </tr>
        <tr>
            <td class="meta-col-label">Time & Location</td>
            <td class="meta-col-colon">:</td>
            <td><?= date("g:i A", strtotime($exam['start_time'])) ?> - <?= date("g:i A", strtotime($exam['end_time'])) ?> @ <?= htmlspecialchars(strtoupper($exam['location'])) ?></td>
        </tr>
    </table>

    <div class="thick-divider"></div>

    <table class="data-table">
        <thead>
            <tr>
                <th class="center" style="width: 5%;">NO.</th>
                <th style="width: 18%;">MATRIC NO</th>
                <th style="width: 45%;">STUDENT NAME</th>
                <th class="center" style="width: 15%;">STATUS</th>
                <th class="center" style="width: 17%;">TIME ENTRY</th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($records) > 0): ?>
                <?php $count = 1; foreach($records as $rec): ?>
                <tr>
                    <td class="center"><?= $count++ ?>.</td>
                    <td><?= strtoupper(htmlspecialchars($rec['matric_id'])) ?></td>
                    <td><?= strtoupper(htmlspecialchars($rec['name'])) ?></td>
                    <td class="center">
                        <?php 
                            $stat = strtoupper(htmlspecialchars($rec['status']));
                            echo ($stat === 'ATTEND' || $stat === 'PRESENT') ? 'PRESENT' : $stat; 
                        ?>
                    </td>
                    <td class="center"><?= $rec['timestamp'] ? date("g:i:s A", strtotime($rec['timestamp'])) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="5" class="center">No students registered for this session.</td></tr>
            <?php endif; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4">TOTAL STUDENTS PRESENT</td>
                <td class="center"><?= $present_students ?> / <?= $total_students ?></td>
            </tr>
        </tfoot>
    </table>

    <div class="note-section">
        <strong>Note :</strong><br>
        If any attendance discrepancies are found, please do amend immediately. Please refer to Appendix A for any unresolved security anomalies detected during this session.
    </div>

    <!-- Appendix: Security Alerts -->
    <?php if (count($alerts) > 0): ?>
    <div class="page-break"></div>
    
    <table class="header-table">
        <tr>
            <td class="header-logo">
                <?php if($logo_base64): ?>
                    <img src="<?= $logo_base64 ?>" style="height: 55px;" alt="UTHM Logo">
                <?php else: ?>
                    <h1 style="color: #000080; margin:0;">UTHM</h1>
                <?php endif; ?>
            </td>
            <td class="header-title">
                <h2>APPENDIX A : SECURITY INCIDENT LOG</h2>
                SESSION : <?= $session_id ?>
            </td>
        </tr>
    </table>
    <div class="thick-divider"></div>
    
    <p style="font-size: 11px; margin-bottom: 20px;">The following individuals were captured by the AI monitoring system and manually verified to be left unresolved by the end of the session.</p>

    <?php foreach($alerts as $alert): ?>
        <div class="alert-card">
            <img src="<?= $alert['src'] ?>" class="alert-img" alt="Security Capture">
            <div class="alert-info">
                <p class="alert-title">Incident Type: <?= $alert['type'] ?></p>
                <p style="font-size: 11px; margin: 5px 0;"><strong>Detection Time:</strong> <?= $alert['time'] ?></p>
                <p style="font-size: 11px; margin: 5px 0; color: #666;">Action: Unresolved at session closure.</p>
            </div>
        </div>
    <?php endforeach; ?>
    <?php endif; ?>

</body>
</html>
<?php
$html = ob_get_clean();

// --- PDF GENERATION ---
ob_start();

$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isPhpEnabled', true);
$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$reports_dir = __DIR__ . '/reports/';
if (!is_dir($reports_dir)) {
    mkdir($reports_dir, 0755, true);
}
$file_name = "session_" . $session_id . "_" . time() . ".pdf";
$file_path = "reports/" . $file_name;
file_put_contents($reports_dir . $file_name, $dompdf->output());

$generated_at = date('Y-m-d H:i:s');
$report_query = "INSERT INTO report (session_id, file_path, generated_at) VALUES (?, ?, ?)";
$report_stmt = mysqli_prepare($conn, $report_query);
mysqli_stmt_bind_param($report_stmt, "iss", $session_id, $file_path, $generated_at);
mysqli_stmt_execute($report_stmt);

ob_end_clean();

header('Content-Type: application/json');
echo json_encode([
    "status" => "success", 
    "message" => "Report generated.",
    "file_url" => $file_path
]);
exit();
?>