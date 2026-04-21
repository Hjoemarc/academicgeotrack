<?php
// fetch_pending_requests.php
session_start();
require_once 'connection_db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$teacher_id = $_SESSION['user_id'];

// Get pending requests count
$query_count = "SELECT COUNT(*) as pending_count FROM absence_requests ar 
                JOIN subjects s ON ar.subject_id = s.id 
                WHERE s.teacher_id = ? AND ar.status = 'Pending'";
$stmt = $conn->prepare($query_count);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$count_result = $stmt->get_result()->fetch_assoc();
$pending_count = $count_result['pending_count'] ?? 0;

// Get pending requests details
$query_requests = "SELECT ar.id, st.full_name, s.subject_code, ar.absence_date, ar.absence_type 
                   FROM absence_requests ar 
                   JOIN students st ON ar.student_id = st.id 
                   JOIN subjects s ON ar.subject_id = s.id 
                   WHERE s.teacher_id = ? AND ar.status = 'Pending' 
                   ORDER BY ar.created_at DESC LIMIT 5";
$stmt = $conn->prepare($query_requests);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$requests_result = $stmt->get_result();

$html = "";
if ($requests_result->num_rows > 0) {
    while($row = $requests_result->fetch_assoc()) {
        $html .= "<tr id='request-row-{$row['id']}'>
            <td class='ps-4 fw-bold'>" . htmlspecialchars($row['full_name']) . "</td>
            <td>" . htmlspecialchars($row['subject_code']) . "</td>
            <td>" . date('M d', strtotime($row['absence_date'])) . "</td>
            <td class='text-center'>
                <span class='badge badge-soft " . ($row['absence_type'] == 'Excused Absence (Planned/Illness)' ? 'badge-blue' : 'badge-warning') . "'>
                    " . htmlspecialchars($row['absence_type']) . "
                </span>
            </td>
            <td class='text-center'>
                <button class='btn btn-sm btn-outline-success request-action-btn' 
                        data-id='{$row['id']}' 
                        data-action='approve'
                        data-student='" . htmlspecialchars($row['full_name']) . "'
                        data-subject='" . htmlspecialchars($row['subject_code']) . "'>
                    <i class='fas fa-check'></i>
                </button>
                <button class='btn btn-sm btn-outline-danger ms-1 request-action-btn'
                        data-id='{$row['id']}' 
                        data-action='reject'
                        data-student='" . htmlspecialchars($row['full_name']) . "'
                        data-subject='" . htmlspecialchars($row['subject_code']) . "'>
                    <i class='fas fa-times'></i>
                </button>
            </td>
        </tr>";
    }
}

echo json_encode([
    'success' => true,
    'pending_count' => $pending_count,
    'html' => $html
]);
?>