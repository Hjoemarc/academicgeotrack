<?php
// realtime_updates.php - SIMPLIFIED VERSION
session_start();
require_once 'connection_db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header('HTTP/1.1 401 Unauthorized');
    exit();
}

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
set_time_limit(0);

$teacher_id = $_SESSION['user_id'];

function sendEvent($event, $data) {
    echo "event: $event\n";
    echo "data: " . json_encode($data) . "\n\n";
    ob_flush();
    flush();
}

// Initial connection
sendEvent('connected', ['message' => 'Connected']);

// Last check times
$lastRequestCheck = 0;
$lastStatusCheck = 0;

while (true) {
    if (connection_aborted()) break;
    
    $now = time();
    
    // Check NEW requests every 3 seconds
    if ($now - $lastRequestCheck >= 3) {
        // Get pending count
        $query = "SELECT COUNT(*) as count FROM absence_requests ar 
                  JOIN subjects s ON ar.subject_id = s.id 
                  WHERE s.teacher_id = ? AND ar.status = 'Pending'";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $teacher_id);
        $stmt->execute();
        $count = $stmt->get_result()->fetch_assoc()['count'];
        
        sendEvent('requests_update', ['count' => $count]);
        $lastRequestCheck = $now;
    }
    
    // Check status changes every 2 seconds
    if ($now - $lastStatusCheck >= 2) {
        $query = "SELECT ar.id, st.full_name, s.subject_code, ar.status 
                  FROM absence_requests ar 
                  JOIN students st ON ar.student_id = st.id
                  JOIN subjects s ON ar.subject_id = s.id 
                  WHERE s.teacher_id = ? 
                  AND ar.updated_at > DATE_SUB(NOW(), INTERVAL 5 SECOND)
                  ORDER BY ar.updated_at DESC";
        
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $teacher_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            if ($row['status'] != 'Pending') {
                sendEvent('request_status', [
                    'request_id' => $row['id'],
                    'student_name' => $row['full_name'],
                    'subject_code' => $row['subject_code'],
                    'status' => $row['status'],
                    'message' => 'Request ' . $row['status']
                ]);
            }
        }
        $lastStatusCheck = $now;
    }
    
    sleep(1);
}
?>