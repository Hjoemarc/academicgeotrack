<?php
// handle_absence_request.php - ENHANCED VERSION
session_start();
require_once 'connection_db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);
$request_id = $data['request_id'] ?? null;
$action = $data['action'] ?? null;

if (!$request_id || !in_array($action, ['approve', 'reject'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit();
}

// Verify teacher owns this request
$query = "SELECT ar.id, st.full_name, s.subject_code 
          FROM absence_requests ar 
          JOIN subjects s ON ar.subject_id = s.id 
          JOIN students st ON ar.student_id = st.id
          WHERE ar.id = ? AND s.teacher_id = ?";
$stmt = $conn->prepare($query);
$stmt->bind_param("ii", $request_id, $_SESSION['user_id']);
$stmt->execute();
$request_info = $stmt->get_result()->fetch_assoc();

if (!$request_info) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

// Update with current timestamp (IMPORTANT: This triggers SSE)
$status = $action === 'approve' ? 'Approved' : 'Rejected';
$update = "UPDATE absence_requests SET status = ?, updated_at = NOW() WHERE id = ?";
$stmt = $conn->prepare($update);
$stmt->bind_param("si", $status, $request_id);

if ($stmt->execute()) {
    // Return info that can be used in the UI
    echo json_encode([
        'success' => true, 
        'message' => "Request $action",
        'request_id' => $request_id,
        'status' => $status,
        'student_name' => $request_info['full_name'],
        'subject_code' => $request_info['subject_code']
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'Database error']);
}
?>