<?php
// fetch_teacher_dashboard_data.php - ENHANCED VERSION
session_start();
require_once 'connection_db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    exit('Unauthorized');
}

$teacher_id = $_SESSION['user_id'];

// Get last update timestamp from request (for real-time updates)
$lastUpdate = isset($_GET['last_update']) ? $_GET['last_update'] : null;

// 1. KPI DATA
$query_kpi = "
    SELECT 
        (SELECT COUNT(*) FROM subjects WHERE teacher_id = ?) as total_subjects,
        (SELECT COUNT(DISTINCT e.student_id) FROM enrollments e JOIN subjects s ON e.subject_id = s.id WHERE s.teacher_id = ?) as total_students
";
$stmt = $conn->prepare($query_kpi);
$stmt->bind_param("ii", $teacher_id, $teacher_id);
$stmt->execute();
$res_kpi = $stmt->get_result()->fetch_assoc();

$query_att = "
    SELECT 
        COUNT(*) as total_records,
        SUM(CASE WHEN ar.status IN ('Present', 'Late') THEN 1 ELSE 0 END) as present_count,
        SUM(CASE WHEN ar.status = 'Late' THEN 1 ELSE 0 END) as late_count
    FROM attendance_records ar
    JOIN subjects s ON ar.subject_id = s.id
    WHERE s.teacher_id = ?
";
$stmt = $conn->prepare($query_att);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$res_att = $stmt->get_result()->fetch_assoc();

$att_rate = ($res_att['total_records'] > 0) ? round(($res_att['present_count'] / $res_att['total_records']) * 100, 1) : 0;

// 2. AT-RISK STUDENTS (HTML snippet)
$query_risk = "
    SELECT st.full_name, s.subject_code, COUNT(ar.id) as absent_count
    FROM attendance_records ar
    JOIN students st ON ar.student_id = st.id
    JOIN subjects s ON ar.subject_id = s.id
    WHERE ar.status = 'Absent' AND s.teacher_id = ?
    GROUP BY st.id, s.id
    HAVING absent_count >= 1 
    ORDER BY absent_count DESC LIMIT 5
";
$stmt = $conn->prepare($query_risk);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$risk_res = $stmt->get_result();

$risk_html = "";
if ($risk_res->num_rows > 0) {
    while($row = $risk_res->fetch_assoc()) {
        $risk_html .= "<tr>
            <td class='ps-4 fw-bold'>".htmlspecialchars($row['full_name'])."</td>
            <td><small class='text-muted'>".htmlspecialchars($row['subject_code'])."</small></td>
            <td class='text-center fw-bold text-danger'>{$row['absent_count']}</td>
        </tr>";
    }
} else {
    $risk_html = "<tr><td colspan='3' class='text-center py-4 text-muted'>No students flagged.</td></tr>";
}

// 3. REAL-TIME UPDATES (only if lastUpdate provided)
$updates = [
    'new_attendance' => false,
    'new_grades' => false,
    'new_requests' => false
];

if ($lastUpdate) {
    // Check for new attendance records
    $query_new_att = "
        SELECT COUNT(*) as count FROM attendance_records ar 
        JOIN subjects s ON ar.subject_id = s.id 
        WHERE s.teacher_id = ? AND ar.recorded_at > ?
    ";
    $stmt = $conn->prepare($query_new_att);
    $stmt->bind_param("is", $teacher_id, $lastUpdate);
    $stmt->execute();
    $new_att = $stmt->get_result()->fetch_assoc();
    $updates['new_attendance'] = $new_att['count'] > 0;
    
    // Check for new absence requests
    $query_new_requests = "
        SELECT COUNT(*) as count FROM absence_requests ar 
        JOIN subjects s ON ar.subject_id = s.id 
        WHERE s.teacher_id = ? AND ar.created_at > ? AND ar.status = 'Pending'
    ";
    $stmt = $conn->prepare($query_new_requests);
    $stmt->bind_param("is", $teacher_id, $lastUpdate);
    $stmt->execute();
    $new_req = $stmt->get_result()->fetch_assoc();
    $updates['new_requests'] = $new_req['count'] > 0;
}

// 4. GRADE COMPONENTS (for progress bars update)
$query_grade_comp = "
    SELECT s.subject_code, gc.component_name, 
           AVG(sg.score) as avg_score, 
           AVG(sg.total) as avg_total_score 
    FROM student_grades sg 
    JOIN grade_components gc ON sg.component_id = gc.id 
    JOIN grade_periods gp ON gc.period_id = gp.id 
    JOIN subjects s ON gp.subject_id = s.id 
    WHERE s.teacher_id = ? 
    GROUP BY s.id, gc.id 
    ORDER BY s.subject_code, gc.component_name
";
$stmt = $conn->prepare($query_grade_comp);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$grade_comp_res = $stmt->get_result();

$grade_html = "";
if ($grade_comp_res->num_rows > 0) {
    while($row = $grade_comp_res->fetch_assoc()) {
        $avg_pct = ($row['avg_total_score'] > 0) ? round(($row['avg_score'] / $row['avg_total_score']) * 100, 1) : 0;
        $p_class = ($avg_pct < 60) ? 'bg-danger' : (($avg_pct < 80) ? 'bg-warning' : 'bg-success');
        
        $grade_html .= "<tr>
            <td class='ps-4 fw-bold'>
                <span class='badge badge-soft badge-blue'>".htmlspecialchars($row['subject_code'])."</span>
            </td>
            <td>".htmlspecialchars($row['component_name'])."</td>
            <td class='text-center'>
                <div class='d-flex align-items-center'>
                    <div class='progress flex-grow-1 me-2'>
                        <div class='progress-bar $p_class' style='width: {$avg_pct}%'></div>
                    </div>
                    <small class='fw-bold'>{$avg_pct}%</small>
                </div>
            </td>
        </tr>";
    }
}

// 5. LATEST ACTIVITY FEED
$query_activity = "
    (
        SELECT 
            'attendance' as type,
            st.full_name,
            s.subject_code,
            ar.status,
            ar.recorded_at as timestamp,
            CONCAT(st.full_name, ' marked as ', ar.status, ' in ', s.subject_code) as description
        FROM attendance_records ar
        JOIN students st ON ar.student_id = st.id
        JOIN subjects s ON ar.subject_id = s.id
        WHERE s.teacher_id = ?
        ORDER BY ar.recorded_at DESC
        LIMIT 5
    )
    UNION
    (
        SELECT 
            'grade' as type,
            st.full_name,
            s.subject_code,
            '' as status,
            NOW() as timestamp, -- Placeholder, add actual grade timestamp if available
            CONCAT('Grade updated for ', st.full_name, ' in ', s.subject_code) as description
        FROM student_grades sg
        JOIN students st ON sg.student_id = st.id
        JOIN grade_components gc ON sg.component_id = gc.id
        JOIN grade_periods gp ON gc.period_id = gp.id
        JOIN subjects s ON gp.subject_id = s.id
        WHERE s.teacher_id = ?
        ORDER BY sg.id DESC
        LIMIT 5
    )
    ORDER BY timestamp DESC
    LIMIT 10
";
$stmt = $conn->prepare($query_activity);
$stmt->bind_param("ii", $teacher_id, $teacher_id);
$stmt->execute();
$activity_res = $stmt->get_result();

$activity_html = "";
if ($activity_res->num_rows > 0) {
    while($row = $activity_res->fetch_assoc()) {
        $time_ago = timeAgo($row['timestamp']);
        $badge_color = $row['type'] == 'attendance' ? 
            ($row['status'] == 'Present' ? 'success' : ($row['status'] == 'Late' ? 'warning' : 'danger')) : 
            'info';
        
        $activity_html .= "
        <div class='activity-item mb-3 pb-3 border-bottom'>
            <div class='d-flex justify-content-between align-items-start'>
                <div class='flex-grow-1'>
                    <span class='badge bg-$badge-color me-2'>" . ucfirst($row['type']) . "</span>
                    <span class='fw-semibold'>{$row['description']}</span>
                </div>
                <small class='text-muted ms-2'>$time_ago</small>
            </div>
        </div>";
    }
} else {
    $activity_html = "<div class='text-center py-3 text-muted'>No recent activity</div>";
}

// Helper function for time display
function timeAgo($datetime) {
    $time = strtotime($datetime);
    $time_diff = time() - $time;
    
    if ($time_diff < 60) return 'Just now';
    if ($time_diff < 3600) return round($time_diff / 60) . ' mins ago';
    if ($time_diff < 86400) return round($time_diff / 3600) . ' hours ago';
    if ($time_diff < 2592000) return round($time_diff / 86400) . ' days ago';
    return date('M d, Y', $time);
}

// Return JSON for all data
echo json_encode([
    'att_rate' => $att_rate . '%',
    'total_students' => $res_kpi['total_students'],
    'total_subjects' => $res_kpi['total_subjects'],
    'total_lates' => $res_att['late_count'] ?? 0,
    'risk_html' => $risk_html,
    'grade_html' => $grade_html,
    'activity_html' => $activity_html,
    'updates' => $updates,
    'timestamp' => date('Y-m-d H:i:s')
]);
?>