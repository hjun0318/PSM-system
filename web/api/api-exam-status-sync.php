<?php
require_once __DIR__ . "/../db.php";
session_start();
session_write_close();
header('Content-Type: application/json');

$query = "SELECT session_id, status FROM exam_session";
$result = mysqli_query($conn, $query);

$statuses = [];
if ($result) {
    while($row = mysqli_fetch_assoc($result)) {
        $statuses[$row['session_id']] = strtolower($row['status']);
    }
}
echo json_encode($statuses);
?>