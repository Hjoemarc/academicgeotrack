<?php
// fetch_pending_count.php
session_start();
require_once 'connection_db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$teacher_id = $_SESSION['user_id'];

$query = "SELECT COUNT(*) as pending_count FROM absence_requests ar 
          JOIN subjects s ON ar.subject_id = s.id 
          WHERE s.teacher_id = ? AND ar.status = 'Pending'";
$stmt = $conn->prepare($query);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$result = $stmt->get_result()->fetch_assoc();

echo json_encode([
    'success' => true,
    'pending_count' => $result['pending_count'] ?? 0
]);
?>