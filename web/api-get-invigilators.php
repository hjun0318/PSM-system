<?php
    require_once "db.php";
    session_start();
    session_write_close(); 

    header('Content-Type: application/json');

    $data = json_decode(file_get_contents('php://input'), true);
    $date = $data['date'] ?? '';
    $start_time = $data['start_time'] ?? '';
    $end_time = $data['end_time'] ?? '';
    $hall_id = isset($data['hall_id']) ? intval($data['hall_id']) : 0;
    
    // Pass session_id so we don't accidentally check against our own existing data during an Edit
    $session_id = isset($data['session_id']) && $data['session_id'] !== null ? intval($data['session_id']) : 0;

    if (!$date || !$start_time || !$end_time || !$hall_id) {
        echo json_encode(['status' => 'error', 'message' => 'Missing required parameters']);
        exit();
    }

    // 1. Get ALL available invigilators (Must NOT have ANY overlapping session)
    // FIX: Removed the hall constraint. If they are busy anywhere, they are excluded from the dropdown.
    $query = "
        SELECT i.invigilator_id, u.name 
        FROM invigilator i
        JOIN users u ON i.user_id = u.user_id
        WHERE i.invigilator_id NOT IN (
            SELECT si.invigilator_id 
            FROM session_invigilator si
            JOIN exam_session es ON si.session_id = es.session_id
            WHERE es.exam_date = ? 
              AND es.start_time < CAST(? AS TIME) 
              AND es.end_time > CAST(? AS TIME)
              AND es.session_id != ?
        )
        ORDER BY u.name ASC
    ";
    
    $stmt = mysqli_prepare($conn, $query);
    // Note: Binding the End Time first, then Start Time to match the overlapping logic correctly
    mysqli_stmt_bind_param($stmt, "sssi", $date, $end_time, $start_time, $session_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    
    $invigilators = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $invigilators[] = $row;
    }

    // 2. Identify invigilators ALREADY assigned to THIS exact hall & time (Shared Exam Logic)
    // If two courses share the same room at the same time, this fetches the existing staff so JS can auto-assign them.
    $existing_query = "
        SELECT DISTINCT i.invigilator_id, u.name, si.role
        FROM session_invigilator si
        JOIN exam_session es ON si.session_id = es.session_id
        JOIN invigilator i ON si.invigilator_id = i.invigilator_id
        JOIN users u ON i.user_id = u.user_id
        WHERE es.exam_date = ? 
          AND es.exam_hall_id = ? 
          AND es.start_time < CAST(? AS TIME) 
          AND es.end_time > CAST(? AS TIME)
          AND es.session_id != ?
    ";
    
    $stmt2 = mysqli_prepare($conn, $existing_query);
    mysqli_stmt_bind_param($stmt2, "sissi", $date, $hall_id, $end_time, $start_time, $session_id);
    mysqli_stmt_execute($stmt2);
    $result2 = mysqli_stmt_get_result($stmt2);

    $already_in_hall = [];
    while ($row = mysqli_fetch_assoc($result2)) {
        $already_in_hall[] = $row;
    }
    
    echo json_encode([
        'status' => 'success', 
        'invigilators' => $invigilators,
        'already_in_hall' => $already_in_hall
    ]);
?>