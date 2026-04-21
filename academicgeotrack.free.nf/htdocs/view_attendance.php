<?php
// view_attendance.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once 'connection_db.php'; 

// --- 1. SET TIMEZONE & DATABASE TIMEZONE ---
date_default_timezone_set('Asia/Manila');
$conn->query("SET time_zone = '+08:00'");

// --- 2. AUTHENTICATION ---
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];
$user_name = $_SESSION['full_name'];

// Default Placeholder Image
$default_avatar = "https://ui-avatars.com/api/?name=Student&background=random&color=fff&size=128";

// --- 3. BATCH FUNCTION: Auto-mark absent ---
function batchAutoMarkAbsent($conn, $subject_id, $section_id_filter = null) {
    // Current timestamp (Now)
    $now = new DateTime('now', new DateTimeZone('Asia/Manila'));
    $today_str = $now->format('Y-m-d');
    
    // Set loop end date to Tomorrow so that 'Today' is INCLUDED in the loop
    $loop_end = clone $now;
    $loop_end->modify('+1 day');
    $loop_end->setTime(0, 0, 0);
    
    // 1. Get Schedule Details (Including START DATE and END DATE)
    $sch_data = []; 
    $s_stmt = $conn->prepare("SELECT day_of_week, start_time, start_date, end_date, section_id FROM schedules WHERE subject_id = ?");
    $s_stmt->bind_param("i", $subject_id);
    $s_stmt->execute();
    $s_res = $s_stmt->get_result();
    
    while ($row = $s_res->fetch_assoc()) {
        $sec_id = $row['section_id'];
        $day = $row['day_of_week'];
        
        if (!isset($sch_data[$sec_id])) {
            $sch_data[$sec_id] = [];
        }
        
        $sch_data[$sec_id][$day] = [
            'start_time' => $row['start_time'],
            'start_date' => $row['start_date'],
            'end_date'   => $row['end_date']
        ];
    }
    
    // 2. Get all enrolled students (Strictly filtering for 'Enrolled' status only)
    $sql = "SELECT student_id, section_id, enrollment_date FROM enrollments WHERE subject_id = ? AND status = 'Enrolled'";
    if ($section_id_filter) {
        $sql .= " AND section_id = " . intval($section_id_filter);
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $subject_id);
    $stmt->execute();
    $students = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    // 3. Loop through students
    foreach ($students as $stu) {
        $enroll_date = new DateTime($stu['enrollment_date'], new DateTimeZone('Asia/Manila'));
        
        // Loop limit: If enrollment is in the future, skip.
        if ($enroll_date > $now) continue;

        $period = new DatePeriod($enroll_date, new DateInterval('P1D'), $loop_end);
        $stu_section_id = $stu['section_id'];

        foreach ($period as $date) {
            $check_date_str = $date->format('Y-m-d');
            
            // --- STEP A: Check if Attendance Already Exists ---
            // If they are already marked Present, Late, or Excused, we STOP here.
            $exist_stmt = $conn->prepare("SELECT id FROM attendance_records WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
            $exist_stmt->bind_param("iis", $stu['student_id'], $subject_id, $check_date_str);
            $exist_stmt->execute();
            if ($exist_stmt->get_result()->num_rows > 0) {
                continue; // Skip to next date/student
            }

            // --- STEP B: Determine if it is a Valid Class Day ---
            $check_day_name = $date->format('l');
            $is_class_day = false;
            $class_start_time = null; 
            
            // Check for Override
            $ov_stmt = $conn->prepare("SELECT start_time, end_time FROM schedule_overrides WHERE subject_id = ? AND section_id = ? AND override_date = ?");
            $ov_stmt->bind_param("iis", $subject_id, $stu_section_id, $check_date_str);
            $ov_stmt->execute();
            $ov = $ov_stmt->get_result()->fetch_assoc();

            if ($ov) {
                if ($ov['start_time'] != '00:00:00' || $ov['end_time'] != '00:00:00') {
                    $is_class_day = true; 
                    $class_start_time = $ov['start_time']; 
                }
            } else {
                // Regular Schedule Check (Now checking End Date)
                if (isset($sch_data[$stu_section_id][$check_day_name])) {
                    $sched_info = $sch_data[$stu_section_id][$check_day_name];
                    $class_start_date = $sched_info['start_date'];
                    $class_end_date = $sched_info['end_date'];
                    
                    if (!empty($class_start_date) && $check_date_str < $class_start_date) {
                        $is_class_day = false; 
                    } elseif (!empty($class_end_date) && $check_date_str > $class_end_date) {
                        $is_class_day = false; 
                    } else {
                        $is_class_day = true;  
                        $class_start_time = $sched_info['start_time']; 
                    }
                }
            }

            // --- STEP C: The 1-Hour Buffer Check (Only for TODAY) ---
            if ($is_class_day && $check_date_str === $today_str && !empty($class_start_time)) {
                
                // Construct the exact timestamp when the class STARTS today
                $class_time_obj = DateTime::createFromFormat('Y-m-d H:i:s', "$today_str $class_start_time", new DateTimeZone('Asia/Manila'));
                
                if ($class_time_obj) {
                    // Add 1 Hour to create the "Auto-Absent Deadline"
                    $class_time_obj->modify('+1 hour');
                    
                    // If the Current Time ($now) is still BEFORE the deadline, we wait.
                    if ($now < $class_time_obj) {
                        $is_class_day = false; 
                    }
                }
            }

            // --- STEP D: Insert Absent if all checks passed ---
            if ($is_class_day) {
                $ins = $conn->prepare("INSERT INTO attendance_records (student_id, subject_id, attendance_date, status, recorded_at, section_id) VALUES (?, ?, ?, 'Absent', NOW(), ?)");
                $ins->bind_param("iisi", $stu['student_id'], $subject_id, $check_date_str, $stu_section_id);
                $ins->execute();
            }
        }
    }
}

// --- 4. HANDLE STATUS UPDATE / DELETE (POST) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    $u_student_id = $_POST['student_id'];
    $u_subject_id = $_POST['subject_id'];
    $u_date = $_POST['attendance_date'];

    // Action: Update
    if ($_POST['action'] === 'update_status') {
        $u_status = $_POST['new_status'];
        
        // Check if record exists
        $check = $conn->prepare("SELECT id FROM attendance_records WHERE student_id=? AND subject_id=? AND attendance_date=?");
        $check->bind_param("iis", $u_student_id, $u_subject_id, $u_date);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        
        if ($exists) {
            $stmt = $conn->prepare("UPDATE attendance_records SET status = ?, recorded_at = NOW() WHERE student_id=? AND subject_id=? AND attendance_date=?");
            $stmt->bind_param("siis", $u_status, $u_student_id, $u_subject_id, $u_date);
        } else {
            $stmt = $conn->prepare("INSERT INTO attendance_records (student_id, subject_id, attendance_date, status, recorded_at, section_id) VALUES (?, ?, ?, ?, NOW(), 
                (SELECT section_id FROM enrollments WHERE student_id = ? AND subject_id = ? LIMIT 1))");
            $stmt->bind_param("iissii", $u_student_id, $u_subject_id, $u_date, $u_status, $u_student_id, $u_subject_id);
        }
        
        if ($stmt->execute()) {
            $_SESSION['swal_type'] = 'success';
            $_SESSION['swal_msg'] = "Attendance updated to <b>$u_status</b>.";
        } else {
            $_SESSION['swal_type'] = 'error';
            $_SESSION['swal_msg'] = "Database Error: " . $stmt->error;
        }

    // Action: Delete
    } elseif ($_POST['action'] === 'delete_status') {
        $stmt = $conn->prepare("DELETE FROM attendance_records WHERE student_id=? AND subject_id=? AND attendance_date=?");
        $stmt->bind_param("iis", $u_student_id, $u_subject_id, $u_date);
        
        if ($stmt->execute()) {
            $_SESSION['swal_type'] = 'info';
            $_SESSION['swal_msg'] = "Attendance record deleted.";
        } else {
            $_SESSION['swal_type'] = 'error';
            $_SESSION['swal_msg'] = "Deletion Error: " . $stmt->error;
        }
    }
    
    header("Location: " . $_SERVER['REQUEST_URI']);
    exit;
}

// --- 5. FETCH FILTER OPTIONS ---
$subjects = [];
$sections = [];
$years = [];

if ($role === 'admin') {
    $sub_sql = "SELECT id, subject_name, subject_code FROM subjects WHERE status = 'active' ORDER BY subject_name";
    $subjects = $conn->query($sub_sql)->fetch_all(MYSQLI_ASSOC);
} else {
    $sub_stmt = $conn->prepare("SELECT id, subject_name, subject_code FROM subjects WHERE teacher_id = ? AND status = 'active' ORDER BY subject_name");
    $sub_stmt->bind_param("i", $user_id);
    $sub_stmt->execute();
    $subjects = $sub_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

$sections = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name")->fetch_all(MYSQLI_ASSOC);
$years = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);

// --- 6. FETCH DATA ---
$selected_subject = $_GET['subject_id'] ?? '';
$selected_year = $_GET['year_id'] ?? '';
$selected_section = $_GET['section_id'] ?? '';
$selected_date = $_GET['attendance_date'] ?? date('Y-m-d');

$today_obj = new DateTime('now', new DateTimeZone('Asia/Manila'));
$current_date_str = $today_obj->format('Y-m-d');
$is_future_date = ($selected_date > $current_date_str);

$attendance_list = [];
$stats = ['Present' => 0, 'Late' => 0, 'Absent' => 0, 'Excused' => 0, 'Total' => 0];

if ($selected_subject && !$is_future_date) {
    batchAutoMarkAbsent($conn, $selected_subject, $selected_section);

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
        LEFT JOIN users u ON s.user_id = u.id
        LEFT JOIN sections sec ON e.section_id = sec.id
        LEFT JOIN years y ON s.year_id = y.id
        LEFT JOIN attendance_records ar 
            ON s.id = ar.student_id 
            AND ar.subject_id = e.subject_id 
            AND ar.attendance_date = ?
        WHERE e.subject_id = ? AND e.status = 'Enrolled'
    ";

    $types = "si";
    $params = [$selected_date, $selected_subject];

    if ($selected_section) {
        $query .= " AND e.section_id = ?";
        $types .= "i";
        $params[] = $selected_section;
    }
    if ($selected_year) {
        $query .= " AND e.year_id = ?";
        $types .= "i";
        $params[] = $selected_year;
    }

    $query .= " ORDER BY s.full_name ASC";

    $stmt = $conn->prepare($query);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();

    while ($row = $res->fetch_assoc()) {
        if (empty($row['status']) || $row['status'] === 'NO RECORD') continue;

        $attendance_list[] = $row;
        
        $st = $row['status'];
        if ($st == 'Present') $stats['Present']++;
        elseif ($st == 'Late') $stats['Late']++;
        elseif ($st == 'Excused') $stats['Excused']++;
        elseif ($st == 'Absent') $stats['Absent']++;
        
        $stats['Total']++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Attendance | GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <style>
        :root { --primary-color: #4f46e5; --secondary-color: #06b6d4; --bg-page: #f1f5f9; --text-main: #1e293b; }
        body { background-color: var(--bg-page); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); }
        
        /* Layout */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; min-height: 100vh; margin-left: 280px; transition: margin 0.3s; }
        @media (max-width: 992px) { #page-content-wrapper { margin-left: 0; } }
        
        /* Elements */
        .filter-card { border: none; border-radius: 16px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); }
        .stat-card { background: white; border-radius: 12px; padding: 1rem; border: 1px solid #e2e8f0; text-align: center; height: 100%; display: flex; flex-direction: column; justify-content: center; }
        .stat-value { font-size: 1.5rem; font-weight: 800; line-height: 1.2; }
        .stat-label { font-size: 0.75rem; text-transform: uppercase; font-weight: 700; color: #64748b; letter-spacing: 0.5px; }
        
        .table-custom th { font-weight: 700; text-transform: uppercase; font-size: 0.75rem; letter-spacing: 0.5px; color: #64748b; background: #f8fafc; border-bottom: 2px solid #e2e8f0; padding: 1rem; }
        .table-custom td { vertical-align: middle; font-size: 0.9rem; padding: 1rem; }
        
        /* Badges */
        .status-badge { padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.75rem; text-transform: uppercase; width: 100px; display: inline-block; text-align: center;}
        .badge-present { background: #dcfce7; color: #166534; }
        .badge-late { background: #ffedd5; color: #9a3412; }
        .badge-excused { background: #e0f2fe; color: #0369a1; }
        .badge-absent { background: #fee2e2; color: #991b1b; }
        .badge-none { background: #f1f5f9; color: #64748b; border: 1px dashed #cbd5e1; }

        .btn-icon { width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 6px; transition: all 0.2s; border: none; }
        .btn-edit { background: #eef2ff; color: var(--primary-color); }
        .btn-edit:hover { background: #e0e7ff; color: #3730a3; }
        
        #sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; background: rgba(0,0,0,0.4); z-index: 1040; }
        #sidebar-overlay.active { display: block; }

        /* Modal Modern Header */
        .modal-header-modern { 
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); 
            color: white; 
            border: none; 
            padding: 1.5rem; 
            position: relative;
        }
        .btn-close-custom {
            position: absolute; top: 1.5rem; right: 1.5rem;
            filter: invert(1) grayscale(100%) brightness(200%);
            opacity: 0.8; transition: opacity 0.2s;
        }
        .btn-close-custom:hover { opacity: 1; }
        
        /* Filter Styles */
        .filter-group { display: flex; gap: 10px; height: 100%; flex-wrap: wrap; }
        .filter-dropdown { 
            border: 2px solid #e2e8f0; border-radius: 10px; transition: all 0.3s ease; 
            background: white; display: flex; align-items: center; flex: 1; min-width: 120px;
        }
        .filter-dropdown:focus-within { border-color: var(--primary-color); }
        .filter-dropdown select { border: none; background: transparent; width: 100%; padding: 10px; cursor: pointer; outline: none; font-size: 0.9rem; }

        /* Real-time Indicator */
        .real-time-indicator { 
            font-size: 0.75rem; color: #10b981; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; 
            display: none; /* Hidden by default */
        }
        .pulse { width: 8px; height: 8px; background: #10b981; border-radius: 50%; animation: pulse 2s infinite; }
        @keyframes pulse { 0% { opacity: 0.5; transform: scale(1); } 50% { opacity: 1; transform: scale(1.2); } 100% { opacity: 0.5; transform: scale(1); } }
        .updated-row { background-color: #f0f9ff !important; transition: background-color 2s ease; }

        /* Modal Profile Enhancements */
        .profile-modal-header { background: radial-gradient(circle at top right, var(--secondary-color), var(--primary-color)); padding: 2rem 1.5rem; text-align: center; color: white; position: relative; }
        .profile-avatar-large { width: 130px; height: 130px; border-radius: 50%; border: 4px solid white; box-shadow: 0 10px 25px rgba(0,0,0,0.15); object-fit: cover; margin-bottom: 1rem; background: white; }
        .profile-detail-item { background: #f8fafc; border-radius: 12px; padding: 1rem; height: 100%; border: 1px solid #e2e8f0; transition: all 0.2s; }
        .profile-detail-item:hover { background: white; border-color: var(--primary-color); box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
        .profile-label { font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 700; margin-bottom: 0.25rem; }
        .profile-value { font-weight: 600; color: var(--text-main); font-size: 1rem; }

        /* Clickable Avatar */
        .view-profile-btn { cursor: pointer; transition: transform 0.2s ease, border-color 0.2s ease; border: 2px solid transparent; }
        .view-profile-btn:hover { transform: scale(1.1); border-color: var(--primary-color) !important; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }

        /* Compact Mode */
        .ultra-compact .stat-card { padding: 0.5rem !important; }
        .ultra-compact .stat-value { font-size: 1.2rem !important; }
        .ultra-compact .table-custom td { padding: 0.5rem !important; font-size: 0.85rem !important; }
        .ultra-compact .view-profile-btn { width: 30px !important; height: 30px !important; }

        /* --- NEW MODAL UI STYLES --- */
        .status-option-card {
            cursor: pointer; border: 2px solid #e2e8f0; border-radius: 12px; padding: 1.25rem 1rem;
            text-align: center; transition: all 0.2s ease; position: relative; background: white;
            height: 100%; display: flex; flex-direction: column; justify-content: center; align-items: center;
        }
        .status-option-card:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
        .status-option-card i { font-size: 1.5rem; margin-bottom: 0.5rem; transition: transform 0.2s; }
        .status-option-card:hover i { transform: scale(1.1); }
        
        .btn-check:checked + .status-option-card { border-width: 2px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }
        .btn-check:checked + .card-present { border-color: #10b981; background-color: #f0fdf4; color: #166534; }
        .card-present i { color: #10b981; }
        .btn-check:checked + .card-late { border-color: #f59e0b; background-color: #fffbeb; color: #b45309; }
        .card-late i { color: #f59e0b; }
        .btn-check:checked + .card-excused { border-color: #3b82f6; background-color: #eff6ff; color: #1e40af; }
        .card-excused i { color: #3b82f6; }
        .btn-check:checked + .card-absent { border-color: #ef4444; background-color: #fef2f2; color: #991b1b; }
        .card-absent i { color: #ef4444; }

    </style>
</head>
<body>

<div id="sidebar-overlay"></div>
<div class="d-flex" id="wrapper">
    
    <?php 
    if ($role === 'admin') {
        include 'admin_sidebar.php'; 
    } else {
        include 'sidebar.php'; 
    }
    ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3" id="menu-toggle"><i class="fas fa-bars"></i></button>
                <div>
                    <h5 class="m-0 fw-bold text-dark">Attendance Records</h5>
                    <small class="text-muted">Manage class attendance and status</small>
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold text-dark"><?php echo htmlspecialchars($user_name); ?></div>
                        <small class="text-secondary"><?php echo ucfirst($role); ?></small>
                    </div>
                    <div class="rounded-circle bg-light border d-flex align-items-center justify-content-center fw-bold text-primary" style="width:40px;height:40px;"><?php echo substr($user_name, 0, 1); ?></div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-3">
            
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h5 class="fw-bold text-dark m-0">Attendance Monitor</h5>
                    <?php if ($selected_subject && !$is_future_date): ?>
                        <div id="realTimeIndicator" class="real-time-indicator">
                            <span class="pulse"></span>
                            <span>Real-time updates active</span>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="d-flex gap-2 align-items-center">
                    <?php if ($selected_subject && !$is_future_date): ?>
                        
                        <div class="form-check form-switch d-flex align-items-center gap-2 m-0 border p-2 rounded-2 bg-white">
                            <input class="form-check-input m-0" type="checkbox" id="autoUpdateToggle" onchange="toggleAutoUpdate()" style="cursor: pointer;">
                            <label class="form-check-label small fw-bold text-secondary m-0" for="autoUpdateToggle" style="cursor: pointer; user-select: none;">Auto-refresh</label>
                        </div>

                        <button class="btn btn-sm btn-outline-secondary" onclick="toggleCompactMode()" id="compactToggle">
                            <i class="fas fa-compress-alt"></i> Compact
                        </button>
                        <button type="button" class="btn btn-sm btn-warning" onclick="forceAutoMarkAbsent()" title="Manually re-scan">
                            <i class="fas fa-robot me-1"></i> Re-scan
                        </button>
                    <?php endif; ?>
                    <button class="btn btn-sm btn-light text-secondary border fw-bold" type="button" data-bs-toggle="collapse" data-bs-target="#filterCollapse">
                        <i class="fas fa-filter me-1"></i> Filters
                    </button>
                </div>
            </div>
            
            <div class="collapse show" id="filterCollapse">
                <div class="card filter-card mb-3">
                    <div class="card-body p-3">
                        <form method="GET">
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <div class="filter-dropdown">
                                        <select name="subject_id" onchange="this.form.submit()" required>
                                            <option value="">Select Subject...</option>
                                            <?php foreach($subjects as $sub): ?>
                                                <option value="<?php echo $sub['id']; ?>" <?php echo ($selected_subject == $sub['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($sub['subject_code'] . ' - ' . $sub['subject_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <div class="filter-dropdown">
                                        <select name="year_id" onchange="this.form.submit()">
                                            <option value="">All Years</option>
                                            <?php foreach($years as $yr): ?>
                                                <option value="<?php echo $yr['id']; ?>" <?php echo ($selected_year == $yr['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($yr['year_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <div class="filter-dropdown">
                                        <select name="section_id" onchange="this.form.submit()">
                                            <option value="">All Sections</option>
                                            <?php foreach($sections as $sec): ?>
                                                <option value="<?php echo $sec['id']; ?>" <?php echo ($selected_section == $sec['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($sec['section_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <div class="filter-dropdown">
                                        <input type="date" name="attendance_date" class="form-control border-0 bg-transparent" value="<?php echo $selected_date; ?>" onchange="this.form.submit()" style="height:46px;">
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <button type="submit" class="btn btn-primary w-100 fw-bold" style="height: 48px; border-radius: 10px;">
                                        Apply
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <?php if (!$selected_subject): ?>
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-clipboard-list fa-4x mb-3 text-secondary opacity-25"></i>
                    <h5 class="fw-bold">No Records Loaded</h5>
                    <p>Select a subject above to view attendance.</p>
                </div>
            <?php else: ?>

                <div class="row g-2 mb-3">
                    <div class="col-6 col-md">
                        <div class="stat-card py-2">
                            <span id="stat-present" class="stat-value text-success"><?php echo $stats['Present']; ?></span>
                            <span class="stat-label">Present</span>
                        </div>
                    </div>
                    <div class="col-6 col-md">
                        <div class="stat-card py-2">
                            <span id="stat-late" class="stat-value text-warning"><?php echo $stats['Late']; ?></span>
                            <span class="stat-label">Late</span>
                        </div>
                    </div>
                    <div class="col-6 col-md">
                        <div class="stat-card py-2">
                             <span id="stat-excused" class="stat-value text-info"><?php echo $stats['Excused']; ?></span>
                            <span class="stat-label">Excused</span>
                        </div>
                    </div>
                    <div class="col-6 col-md">
                        <div class="stat-card py-2">
                             <span id="stat-absent" class="stat-value text-danger"><?php echo $stats['Absent']; ?></span>
                            <span class="stat-label">Absent</span>
                        </div>
                    </div>
                    <div class="col-12 col-md">
                        <div class="stat-card py-2 border-primary bg-primary-subtle">
                             <span id="stat-total" class="stat-value text-primary"><?php echo $stats['Total']; ?></span>
                            <span class="stat-label text-primary">Total Students</span>
                        </div>
                    </div>
                </div>

                <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                    <div class="card-header bg-white border-bottom p-3 d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="m-0 fw-bold text-primary">Class List - <?php echo date('F d, Y', strtotime($selected_date)); ?></h6>
                        </div>
                        <div class="position-relative" style="width:250px;">
                            <i class="fas fa-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                            <input type="text" id="searchInput" onkeyup="filterTable()" class="form-control form-control-sm ps-5 rounded-pill" placeholder="Search student...">
                        </div>
                    </div>
                    <div class="table-responsive" style="max-height: 70vh;">
                        <table class="table table-custom table-hover m-0" id="attendanceTable">
                            <thead>
                                <tr>
                                    <th class="ps-4">Student Name</th>
                                    <th>Year & Section</th>
                                    <th class="text-center">Status</th>
                                    <th>Time In</th>
                                    <th>Location</th>
                                    <th class="text-end pe-4">Action</th>
                                </tr>
                            </thead>
                            <tbody id="attendance-data-container">
                                <?php if ($is_future_date): ?>
                                    <tr>
                                        <td colspan="6" class="text-center py-5">
                                            <div class="text-muted opacity-50 mb-2"><i class="fas fa-calendar-times fa-3x"></i></div>
                                            <h6 class="fw-bold text-secondary">Future Date Selected</h6>
                                            <p class="small text-muted m-0">No records found. Attendance cannot be viewed for future dates.</p>
                                        </td>
                                    </tr>
                                <?php elseif (empty($attendance_list)): ?>
                                    <tr>
                                        <td colspan="6" class="text-center py-5 text-muted">
                                            <div class="mb-2"><i class="fas fa-folder-open fa-2x opacity-25"></i></div>
                                            <span class="fw-bold">No Records Found</span><br>
                                            <small>No attendance has been recorded for this date yet.</small>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($attendance_list as $row): 
                                        $status = $row['status'];
                                        $badgeClass = match($status) {
                                            'Present' => 'badge-present',
                                            'Late' => 'badge-late',
                                            'Excused' => 'badge-excused',
                                            'Absent' => 'badge-absent',
                                            default => 'badge-none'
                                        };
                                        $pic = !empty($row['profile_pic']) ? $row['profile_pic'] : $default_avatar;
                                        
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
                                            <span class="status-badge <?php echo $badgeClass; ?>">
                                                <?php echo htmlspecialchars($status); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php echo $row['recorded_at'] ? date('g:i A', strtotime($row['recorded_at'])) : '<span class="text-muted small">-</span>'; ?>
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
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php endif; ?>

        </div>
    </div>
</div>

<div class="modal fade" id="studentProfileModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 overflow-hidden">
            <div class="profile-modal-header">
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
                <img id="modalProfilePic" src="" class="profile-avatar-large" onerror="this.onerror=null;this.src='<?php echo $default_avatar; ?>';">
                <h4 class="fw-bold mb-1" id="modalStudentName">Student Name</h4>
                <p class="mb-0 opacity-75 small text-uppercase fw-bold" id="modalStudentId">ID-12345</p>
            </div>
            <div class="modal-body p-4 bg-white">
                <div class="row g-3">
                    <div class="col-6">
                        <div class="profile-detail-item">
                            <div class="profile-label"><i class="fas fa-envelope me-1 text-primary"></i> Email</div>
                            <div class="profile-value text-break" id="modalStudentEmail">-</div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="profile-detail-item">
                            <div class="profile-label"><i class="fas fa-venus-mars me-1 text-primary"></i> Gender</div>
                            <div class="profile-value" id="modalStudentGender">-</div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="profile-detail-item">
                            <div class="profile-label"><i class="fas fa-layer-group me-1 text-primary"></i> Year & Section</div>
                            <div class="profile-value" id="modalStudentSection">-</div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="profile-detail-item">
                            <div class="profile-label"><i class="fas fa-info-circle me-1 text-primary"></i> Current Status</div>
                            <div class="profile-value" id="modalStudentStatus">-</div>
                        </div>
                    </div>
                </div>
                <div class="mt-4 d-grid">
                     <button type="button" class="btn btn-light border fw-bold py-2" data-bs-dismiss="modal">Close Profile</button>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="statusModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden shadow-lg">
            <div class="modal-header-modern">
                <h5 class="modal-title fw-bold">Update Attendance</h5>
                <button type="button" class="btn-close btn-close-custom" data-bs-dismiss="modal"></button>
            </div>
            
            <form method="POST" id="statusForm">
                <input type="hidden" name="action" id="statusAction" value="update_status">
                <input type="hidden" name="subject_id" value="<?php echo $selected_subject; ?>">
                <input type="hidden" name="attendance_date" value="<?php echo $selected_date; ?>">
                <input type="hidden" name="student_id" id="modal_status_student_id">
                
                <div class="modal-body p-4">
                    <div class="text-center mb-4">
                        <div class="fw-bold text-dark fs-5" id="modal_status_student_name">Student Name</div>
                        <small class="text-muted">Select new status below</small>
                    </div>
                    
                    <div class="row g-3">
                        <div class="col-6">
                            <input type="radio" class="btn-check" name="new_status" id="opt_present" value="Present">
                            <label class="status-option-card card-present" for="opt_present">
                                <i class="fas fa-check-circle"></i>
                                <span class="fw-bold small">Present</span>
                            </label>
                        </div>
                        
                        <div class="col-6">
                            <input type="radio" class="btn-check" name="new_status" id="opt_late" value="Late">
                            <label class="status-option-card card-late" for="opt_late">
                                <i class="fas fa-clock"></i>
                                <span class="fw-bold small">Late</span>
                            </label>
                        </div>
                        
                        <div class="col-6">
                            <input type="radio" class="btn-check" name="new_status" id="opt_excused" value="Excused">
                            <label class="status-option-card card-excused" for="opt_excused">
                                <i class="fas fa-notes-medical"></i>
                                <span class="fw-bold small">Excused</span>
                            </label>
                        </div>
                        
                        <div class="col-6">
                            <input type="radio" class="btn-check" name="new_status" id="opt_absent" value="Absent">
                            <label class="status-option-card card-absent" for="opt_absent">
                                <i class="fas fa-times-circle"></i>
                                <span class="fw-bold small">Absent</span>
                            </label>
                        </div>
                    </div>
                </div>
                
                <div class="modal-footer d-flex flex-column border-0 px-4 pb-4 pt-0">
                    <button type="submit" class="btn btn-primary fw-bold w-100 py-2 rounded-3 mb-2">
                        Save Changes
                    </button>
                    
                    <button type="button" class="btn btn-link text-danger text-decoration-none small fw-bold w-100" onclick="deleteAttendance()">
                        <i class="fas fa-trash-alt me-1"></i> Remove Attendance Record
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // Sidebar Toggle
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar-wrapper");
    const overlay = document.getElementById("sidebar-overlay");
    if(toggleButton){
        toggleButton.onclick = function () { sidebar.classList.toggle("toggled"); overlay.classList.toggle("active"); };
        overlay.onclick = function () { sidebar.classList.remove("toggled"); overlay.classList.remove("active"); };
    }

    // Filter Table
    function filterTable() {
        var input = document.getElementById("searchInput");
        var filter = input.value.toUpperCase();
        var table = document.getElementById("attendanceTable");
        var tr = table.getElementsByTagName("tr");
        for (var i = 0; i < tr.length; i++) {
            var td = tr[i].getElementsByTagName("td")[0]; 
            if (td) {
                var txtValue = td.textContent || td.innerText;
                if (txtValue.toUpperCase().indexOf(filter) > -1) tr[i].style.display = ""; else tr[i].style.display = "none";
            }       
        }
    }

    // MODIFIED: Use Event Delegation for Profile Modal click
    // This ensures the modal works even after auto-updates via AJAX
    document.body.addEventListener('click', function(event) {
        if (event.target.classList.contains('view-profile-btn')) {
            const img = event.target;
            const defaultAvatar = '<?php echo $default_avatar; ?>';
            const photo = img.dataset.photo || defaultAvatar;

            document.getElementById('modalProfilePic').src = photo;
            document.getElementById('modalStudentName').textContent = img.dataset.name;
            document.getElementById('modalStudentId').textContent = img.dataset.id;
            document.getElementById('modalStudentEmail').textContent = img.dataset.email;
            document.getElementById('modalStudentGender').textContent = img.dataset.gender;
            document.getElementById('modalStudentSection').textContent = img.dataset.year + ' - ' + img.dataset.section;
            document.getElementById('modalStudentStatus').textContent = img.dataset.status;
            
            new bootstrap.Modal(document.getElementById('studentProfileModal')).show();
        }
    });

    // Open Status Update Modal
    function openStatusModal(data) {
        // Reset action to default (update)
        document.getElementById('statusAction').value = 'update_status';
        
        document.getElementById('modal_status_student_id').value = data.id;
        document.getElementById('modal_status_student_name').textContent = data.name;
        
        // Reset radio buttons
        const radios = document.querySelectorAll('input[name="new_status"]');
        radios.forEach(el => el.checked = false);
        
        if(data.status === 'Present') document.getElementById('opt_present').checked = true;
        else if(data.status === 'Late') document.getElementById('opt_late').checked = true;
        else if(data.status === 'Excused') document.getElementById('opt_excused').checked = true;
        else if(data.status === 'Absent') document.getElementById('opt_absent').checked = true;
        
        new bootstrap.Modal(document.getElementById('statusModal')).show();
    }
    
    // Delete Attendance Logic
    function deleteAttendance() {
        Swal.fire({
            title: 'Delete Record?',
            text: "This will remove the attendance status for this student on this date.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Yes, delete it',
            cancelButtonText: 'Cancel'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('statusAction').value = 'delete_status';
                document.getElementById('statusForm').submit();
            }
        });
    }

    // Compact Mode Toggle
    function toggleCompactMode() {
        document.body.classList.toggle('ultra-compact');
        const btn = document.getElementById('compactToggle');
        if(document.body.classList.contains('ultra-compact')) {
            btn.innerHTML = '<i class="fas fa-expand-alt"></i> Normal';
            localStorage.setItem('compactMode', 'true');
        } else {
            btn.innerHTML = '<i class="fas fa-compress-alt"></i> Compact';
            localStorage.setItem('compactMode', 'false');
        }
    }
    if(localStorage.getItem('compactMode') === 'true') toggleCompactMode();

    // Force Re-scan Logic
    function forceAutoMarkAbsent() {
        Swal.fire({
            title: 'Re-scan Attendance?',
            text: 'This will scan previous dates and mark missing attendance as Absent.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Scan Now',
            cancelButtonText: 'Cancel'
        }).then((result) => {
            if (result.isConfirmed) {
                location.reload(); 
            }
        });
    }

    <?php if (isset($_SESSION['swal_msg'])): ?>
        Swal.fire({
            icon: '<?php echo $_SESSION['swal_type']; ?>',
            title: '<?php echo ucfirst($_SESSION['swal_type']); ?>',
            html: '<?php echo $_SESSION['swal_msg']; ?>',
            timer: 2000,
            showConfirmButton: false,
            toast: true,
            position: 'top-end'
        });
        <?php unset($_SESSION['swal_msg'], $_SESSION['swal_type']); ?>
    <?php endif; ?>
</script>

<script>
// --- AUTO UPDATE LOGIC ---
const REFRESH_INTERVAL = 5000; // 5 seconds
let refreshTimer = null;

// Function to update the top metrics dashboard based on current table data
function updateDashboardStats() {
    let counts = {
        'Present': 0,
        'Late': 0,
        'Excused': 0,
        'Absent': 0,
        'Total': 0
    };

    // Grab all student profile buttons - they contain the data-status attribute
    const students = document.querySelectorAll('#attendance-data-container .view-profile-btn');

    students.forEach(img => {
        const status = img.getAttribute('data-status');
        if (counts.hasOwnProperty(status)) {
            counts[status]++;
        }
        counts['Total']++;
    });

    // Update the DOM elements
    if(document.getElementById('stat-present')) document.getElementById('stat-present').textContent = counts['Present'];
    if(document.getElementById('stat-late'))    document.getElementById('stat-late').textContent = counts['Late'];
    if(document.getElementById('stat-excused')) document.getElementById('stat-excused').textContent = counts['Excused'];
    if(document.getElementById('stat-absent'))  document.getElementById('stat-absent').textContent = counts['Absent'];
    if(document.getElementById('stat-total'))   document.getElementById('stat-total').textContent = counts['Total'];
}

function refreshAttendance() {
    const params = new URLSearchParams(window.location.search);
    const subjectId = params.get('subject_id');
    
    if (!subjectId) return;

    fetch(`fetch_attendance_data.php?${params.toString()}`)
        .then(response => response.text())
        .then(html => {
            const container = document.getElementById('attendance-data-container');
            const searchInput = document.getElementById('searchInput');
            
            // Only update if user is NOT searching
            if (searchInput && searchInput.value === "") {
                const oldContent = container.innerHTML;
                if (oldContent !== html) {
                    container.innerHTML = html;
                    highlightUpdatedRows();
                    
                    // --- RECALCULATE STATS IMMEDIATELY ---
                    updateDashboardStats();
                }
            }
        })
        .catch(err => console.warn('Real-time update failed:', err));
}

function highlightUpdatedRows() {
    const rows = document.querySelectorAll('#attendance-data-container tr');
    rows.forEach(row => {
        row.classList.add('updated-row');
        setTimeout(() => {
            row.classList.remove('updated-row');
        }, 2000);
    });
}

// Toggle Switch Handler
function toggleAutoUpdate() {
    const toggle = document.getElementById('autoUpdateToggle');
    const indicator = document.getElementById('realTimeIndicator');

    if (toggle.checked) {
        // TURN ON
        if (indicator) indicator.style.display = 'inline-flex';
        refreshAttendance(); // Fetch immediately
        refreshTimer = setInterval(refreshAttendance, REFRESH_INTERVAL);
    } else {
        // TURN OFF
        if (indicator) indicator.style.display = 'none';
        if (refreshTimer) {
            clearInterval(refreshTimer);
            refreshTimer = null;
        }
    }
}

// Handle Tab Visibility
document.addEventListener('visibilitychange', function() {
    const toggle = document.getElementById('autoUpdateToggle');
    // Only resume if the toggle is actually checked
    if (toggle && toggle.checked) {
        if (document.hidden) {
            clearInterval(refreshTimer);
        } else {
            refreshAttendance();
            clearInterval(refreshTimer); // Prevent duplicates
            refreshTimer = setInterval(refreshAttendance, REFRESH_INTERVAL);
        }
    }
});
</script>
</body>
</html>