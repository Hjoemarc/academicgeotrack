<?php
// fetch_today_attendance.php
session_start();
require_once 'connection_db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$teacher_id = $_SESSION['user_id'];

$query = "
    SELECT 
        COUNT(*) as total_records,
        SUM(CASE WHEN ar.status IN ('Present', 'Late') THEN 1 ELSE 0 END) as present_count,
        SUM(CASE WHEN ar.status = 'Late' THEN 1 ELSE 0 END) as late_count
    FROM attendance_records ar
    JOIN subjects s ON ar.subject_id = s.id
    WHERE s.teacher_id = ?
    AND ar.attendance_date = CURDATE()
";
$stmt = $conn->prepare($query);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$result = $stmt->get_result()->fetch_assoc();

$att_rate = ($result['total_records'] > 0) ? round(($result['present_count'] / $result['total_records']) * 100, 1) : 0;

echo json_encode([
    'success' => true,
    'att_rate' => $att_rate,
    'present_count' => $result['present_count'] ?? 0,
    'late_count' => $result['late_count'] ?? 0,
    'total_records' => $result['total_records'] ?? 0
]);
?>