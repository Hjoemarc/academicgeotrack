<?php
// fetch_attendance_data.php
session_start();
require_once 'connection_db.php';
date_default_timezone_set('Asia/Manila');

// 1. Validate Session
if (!isset($_SESSION['user_id'])) exit;

// 2. Validate Inputs
$selected_subject = $_GET['subject_id'] ?? '';
$selected_section = $_GET['section_id'] ?? '';
$selected_date = $_GET['attendance_date'] ?? date('Y-m-d');

// Default Avatar
$default_avatar = "https://ui-avatars.com/api/?name=Student&background=random&color=fff&size=128";

if (!$selected_subject) exit;

// 3. Check for Future Date
$is_future = ($selected_date > date('Y-m-d'));

if ($is_future) {
    echo '
    <tr>
        <td colspan="6" class="text-center py-5">
            <div class="text-muted opacity-50 mb-2">
                <i class="fas fa-calendar-times fa-3x"></i>
            </div>
            <h6 class="fw-bold text-secondary">Future Date Selected</h6>
            <p class="small text-muted m-0">No records found. Attendance cannot be viewed for future dates.</p>
        </td>
    </tr>';
    exit;
}

// 4. Prepare Query
// UPDATE: Added LEFT JOIN users and years, and selected profile_pic, email, gender, year_name
$query = "
    SELECT 
        s.id AS student_pk, 
        s.student_id, 
        s.full_name, 
        s.email, 
        s.gender,
        u.profile_pic,
        sec.section_name,
        y.year_name,
        ar.status, 
        ar.recorded_at, 
        ar.file_latitude, 
        ar.file_longitude
    FROM enrollments e
    JOIN students s ON e.student_id = s.id
    LEFT JOIN users u ON s.user_id = u.id        -- Join Users for Avatar
    LEFT JOIN years y ON s.year_id = y.id        -- Join Years for Modal details
    LEFT JOIN sections sec ON e.section_id = sec.id
    LEFT JOIN attendance_records ar 
        ON s.id = ar.student_id AND ar.subject_id = e.subject_id AND ar.attendance_date = ?
    WHERE e.subject_id = ?
";

if ($selected_section) { $query .= " AND e.section_id = ?"; }
$query .= " ORDER BY s.full_name ASC";

$stmt = $conn->prepare($query);
if ($selected_section) { 
    $stmt->bind_param("sii", $selected_date, $selected_subject, $selected_section); 
} else { 
    $stmt->bind_param("si", $selected_date, $selected_subject); 
}

$stmt->execute();
$res = $stmt->get_result();

// 5. Output Rows
$has_records = false;

while ($row = $res->fetch_assoc()): 
    // Strictly SKIP if status is empty
    if (empty($row['status']) || $row['status'] === 'No Record') {
        continue;
    }

    $has_records = true;
    $status = $row['status'];
    
    // Determine Badge Color
    $badgeClass = match($status) {
        'Present' => 'badge-present',
        'Late' => 'badge-late',
        'Excused' => 'badge-excused',
        'Absent' => 'badge-absent',
        default => 'badge-none'
    };
    
    // Avatar Logic
    $pic = !empty($row['profile_pic']) ? $row['profile_pic'] : $default_avatar;

    // Data for Status Modal
    $jsData = htmlspecialchars(json_encode([
        'id' => $row['student_pk'],
        'name' => $row['full_name'],
        'status' => $status
    ]), ENT_QUOTES, 'UTF-8');
?>
<tr id="student-<?php echo $row['student_pk']; ?>">
    <td class="ps-4">
        <div class="d-flex align-items-center">
            <img src="<?php echo htmlspecialchars($pic); ?>" 
                 class="rounded-circle me-3 view-profile-btn" 
                 style="width: 40px; height: 40px; object-fit: cover; border: 1px solid #e2e8f0;"
                 onerror="this.onerror=null;this.src='<?php echo $default_avatar; ?>';"
                 data-name="<?php echo htmlspecialchars($row['full_name']); ?>"
                 data-id="<?php echo htmlspecialchars($row['student_id']); ?>"
                 data-photo="<?php echo htmlspecialchars($pic); ?>"
                 data-email="<?php echo htmlspecialchars($row['email'] ?? 'N/A'); ?>"
                 data-gender="<?php echo htmlspecialchars($row['gender'] ?? 'N/A'); ?>"
                 data-year="<?php echo htmlspecialchars($row['year_name'] ?? 'N/A'); ?>"
                 data-section="<?php echo htmlspecialchars($row['section_name']); ?>"
                 data-status="<?php echo htmlspecialchars($status); ?>">
                 
            <div>
                <div class="fw-bold text-dark name-cell"><?php echo htmlspecialchars($row['full_name']); ?></div>
                <small class="text-muted"><?php echo htmlspecialchars($row['student_id']); ?></small>
            </div>
        </div>
    </td>
    <td>
        <div class="fw-semibold text-dark small"><?php echo htmlspecialchars($row['year_name']); ?></div>
        <small class="text-muted"><?php echo htmlspecialchars($row['section_name']); ?></small>
    </td>
    <td class="text-center">
        <span class="status-badge <?php echo $badgeClass; ?>"><?php echo htmlspecialchars($status); ?></span>
    </td>
    <td>
        <?php if ($row['recorded_at']): ?>
            <div class="fw-semibold text-dark"><?php echo date('g:i A', strtotime($row['recorded_at'])); ?></div>
        <?php else: ?>
            <span class="text-muted small">-</span>
        <?php endif; ?>
    </td>
    <td>
        <?php if ($row['file_latitude']): ?>
            <a href="http://maps.google.com/?q=<?php echo $row['file_latitude']; ?>,<?php echo $row['file_longitude']; ?>" target="_blank" class="text-decoration-none small fw-bold text-danger">
                <i class="fas fa-map-marker-alt me-1"></i> Map
            </a>
        <?php else: ?>
            <span class="text-muted small">-</span>
        <?php endif; ?>
    </td>
    <td class="text-end pe-4">
        <button class="btn btn-icon btn-edit d-inline-flex" onclick='openStatusModal(<?php echo $jsData; ?>)'>
            <i class="fas fa-pen"></i>
        </button>
    </td>
</tr>
<?php endwhile; ?>

<?php
// 6. Handle "No Records" State
if (!$has_records) {
    echo '
    <tr>
        <td colspan="6" class="text-center py-5 text-muted">
            <div class="mb-2"><i class="fas fa-folder-open fa-2x opacity-25"></i></div>
            <span class="fw-bold">No Records Found</span><br>
            <small>No attendance has been recorded for this date yet.</small>
        </td>
    </tr>';
}
?>