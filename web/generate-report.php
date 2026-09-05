<?php
require_once "db.php";
include "auth.php"; 

// 1. Include the Dompdf library
require_once 'dompdf/autoload.inc.php';
use Dompdf\Dompdf;
use Dompdf\Options;

if (!isset($_GET['session_id'])) {
    die("Invalid Request. No session ID provided.");
}

$session_id = intval($_GET['session_id']);

// 2. Fetch Exam Details
$exam_query = "SELECT es.*, c.course_name 
               FROM exam_session es
               JOIN course c ON es.course_code = c.course_code
               WHERE es.session_id = ?";
$stmt = mysqli_prepare($conn, $exam_query);
mysqli_stmt_bind_param($stmt, "i", $session_id);
mysqli_stmt_execute($stmt);
$exam_result = mysqli_stmt_get_result($stmt);
$exam = mysqli_fetch_assoc($exam_result);

if (!$exam) {
    die("Exam session not found.");
}

// 3. Fetch Attendance Records for this Session
$attn_query = "SELECT ar.timestamp, ar.status, s.matric_id, u.name 
               FROM attendance_record ar
               JOIN student s ON ar.matric_id = s.matric_id
               JOIN users u ON s.user_id = u.user_id
               WHERE ar.session_id = ?
               ORDER BY u.name ASC";
$attn_stmt = mysqli_prepare($conn, $attn_query);
mysqli_stmt_bind_param($attn_stmt, "i", $session_id);
mysqli_stmt_execute($attn_stmt);
$attendance_result = mysqli_stmt_get_result($attn_stmt);

// Calculate Totals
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

// 4. Start capturing the HTML output instead of sending it to the browser
ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Attendance Report - <?= htmlspecialchars($exam['course_code']) ?></title>
    <style>
        body {
            font-family: 'Helvetica', 'Arial', sans-serif;
            color: #000;
            background: #fff;
            margin: 0;
            padding: 20px;
        }
        .header {
            text-align: center;
            border-bottom: 2px solid #000;
            padding-bottom: 10px;
            margin-bottom: 20px;
        }
        .header h1 { margin: 0 0 5px 0; font-size: 20px; text-transform: uppercase; }
        .header p { margin: 0; font-size: 12px; }
        
        table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
        th, td { border: 1px solid #000; padding: 8px; font-size: 12px; text-align: left; }
        th { background-color: #f0f0f0; }
        
        .summary { font-size: 12px; margin-top: 20px; border-top: 1px solid #000; padding-top: 10px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Universiti Tun Hussein Onn Malaysia</h1>
        <p>Official Examination Attendance Report</p>
    </div>

    <p><strong>Course:</strong> <?= htmlspecialchars($exam['course_code']) ?> - <?= htmlspecialchars($exam['course_name']) ?></p>
    <p><strong>Date:</strong> <?= date("d F Y", strtotime($exam['exam_date'])) ?> | <strong>Location:</strong> <?= htmlspecialchars($exam['location']) ?></p>

    <table>
        <thead>
            <tr>
                <th style="width: 5%;">No.</th>
                <th style="width: 20%;">Matric No.</th>
                <th style="width: 45%;">Student Name</th>
                <th style="width: 15%;">Status</th>
                <th style="width: 15%;">Time Entry</th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($records) > 0): ?>
                <?php $count = 1; foreach($records as $rec): ?>
                <tr>
                    <td><?= $count++ ?></td>
                    <td><?= htmlspecialchars($rec['matric_id']) ?></td>
                    <td><?= htmlspecialchars($rec['name']) ?></td>
                    <td><strong><?= htmlspecialchars($rec['status']) ?></strong></td>
                    <td><?= $rec['timestamp'] ? date("g:i:s A", strtotime($rec['timestamp'])) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="5" style="text-align:center;">No students registered.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>

    <div class="summary">
        <p><strong>Total Registered:</strong> <?= $total_students ?> &nbsp;|&nbsp; <strong>Present:</strong> <?= $present_students ?> &nbsp;|&nbsp; <strong>Rate:</strong> <?= $attendance_rate ?>%</p>
        <p>Report Generated On: <?= date('d F Y, g:i A') ?></p>
    </div>
</body>
</html>
<?php
// 5. Store the captured HTML into a variable
$html = ob_get_clean();

// 6. Setup Dompdf
$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$dompdf = new Dompdf($options);

// Load the HTML
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');

// Render the PDF
$dompdf->render();
$pdf_output = $dompdf->output();

// 7. Save the physical PDF file to the server
$reports_dir = __DIR__ . '/reports/';
if (!is_dir($reports_dir)) {
    mkdir($reports_dir, 0755, true); // Create directory safely if missing
}

$file_name = "session_" . $session_id . "_" . time() . ".pdf";
$file_path = "reports/" . $file_name;

// Actually write the file to the folder!
file_put_contents($reports_dir . $file_name, $pdf_output);

// 8. Insert the record into the database
$generated_at = date('Y-m-d H:i:s');
$report_query = "INSERT INTO report (session_id, file_path, generated_at) VALUES (?, ?, ?)";
$report_stmt = mysqli_prepare($conn, $report_query);
mysqli_stmt_bind_param($report_stmt, "iss", $session_id, $file_path, $generated_at);
mysqli_stmt_execute($report_stmt);
mysqli_stmt_close($report_stmt);

// 9. Output the PDF to the browser so the Admin can see it immediately
// Setting Attachment => false makes it open in a new tab instead of forcing a download
$dompdf->stream($file_name, ["Attachment" => false]);
?>