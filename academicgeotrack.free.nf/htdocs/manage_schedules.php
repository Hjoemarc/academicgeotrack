<?php
// manage_schedules.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit();
}

require_once 'connection_db.php';

$teacher_id = $_SESSION['user_id'];
$teacher_name = $_SESSION['full_name'] ?? 'Teacher';

// --- FETCH DYNAMIC SYSTEM COLORS ---
$primary_color = '#10b981'; // Default (Emerald Green)
$stmt_color = $conn->prepare("SELECT setting_value FROM login_customization WHERE setting_key = 'primary_color'");
if ($stmt_color) {
    $stmt_color->execute();
    $res_color = $stmt_color->get_result();
    if ($row_color = $res_color->fetch_assoc()) {
        $primary_color = $row_color['setting_value'];
    }
    $stmt_color->close();
}

// --- HANDLE ALERT SESSIONS ---
$alert_type = ""; 
$alert_message = "";
if (isset($_SESSION['alert_type']) && isset($_SESSION['alert_message'])) {
    $alert_type = $_SESSION['alert_type'];
    $alert_message = $_SESSION['alert_message'];
    unset($_SESSION['alert_type']);
    unset($_SESSION['alert_message']);
}

// --- FORM HANDLING ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    $redirect_url = "manage_schedules.php"; 
    $error_msg = "";
    
    function redirectWithError($msg, $url) {
        $_SESSION['alert_type'] = "error";
        $_SESSION['alert_message'] = $msg;
        header("Location: $url");
        exit();
    }

    // 1. ADD REGULAR SCHEDULE
    if (isset($_POST['add_schedule'])) {
        $subject_id = $_POST['subject_id'];
        $section_id = $_POST['section_id'];
        $year_id    = $_POST['year_id'];
        $day        = $_POST['day_of_week'];
        $start      = $_POST['start_time'];
        $end        = $_POST['end_time'];
        $start_date = !empty($_POST['start_date']) ? $_POST['start_date'] : null;
        $end_date   = !empty($_POST['end_date']) ? $_POST['end_date'] : null;

        if (empty($subject_id) || empty($section_id) || empty($year_id) || empty($day) || empty($start) || empty($end) || empty($start_date)) {
            redirectWithError("All fields marked with * are required.", $redirect_url);
        } 
        
        $startTime = strtotime($start);
        $endTime = strtotime($end);
        $duration = $endTime - $startTime;

        if ($startTime >= $endTime) {
            redirectWithError("Start time must be earlier than End time.", $redirect_url);
        }
        elseif ($duration < 900) { 
            redirectWithError("Class duration is too short (minimum 15 mins).", $redirect_url);
        }
        elseif ($duration > 43200) { 
            redirectWithError("Class duration exceeds 12 hours. Please check AM/PM.", $redirect_url);
        }
        elseif ($start_date && $end_date && strtotime($start_date) > strtotime($end_date)) {
            redirectWithError("Start date cannot be after end date.", $redirect_url);
        }
        else {
            $conflict_sql = "
                SELECT s.id FROM schedules s
                JOIN subjects sub ON s.subject_id = sub.id
                WHERE s.day_of_week = ? 
                AND (s.start_time < ? AND s.end_time > ?) 
                AND (s.section_id = ? OR sub.teacher_id = ?)
                AND (
                    (s.start_date IS NULL AND s.end_date IS NULL) OR
                    (s.start_date IS NULL AND s.end_date >= ?) OR
                    (s.end_date IS NULL AND s.start_date <= ?) OR
                    (s.start_date <= ? AND s.end_date >= ?)
                )
            ";
            $check_start = $start_date; 
            $stmt_check = $conn->prepare($conflict_sql);
            $stmt_check->bind_param("sssiissss", $day, $end, $start, $section_id, $teacher_id, $check_start, $check_start, $end_date, $start_date);
            $stmt_check->execute();
            
            if ($stmt_check->get_result()->num_rows > 0) {
                redirectWithError("Conflict detected! The Section or You already have a class at this time.", $redirect_url);
            } else {
                $stmt = $conn->prepare("INSERT INTO schedules (subject_id, section_id, year_id, day_of_week, start_time, end_time, start_date, end_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("iiisssss", $subject_id, $section_id, $year_id, $day, $start, $end, $start_date, $end_date);
                if ($stmt->execute()) { 
                    $_SESSION['alert_type'] = "success"; 
                    $_SESSION['alert_message'] = "Schedule added successfully!";
                    header("Location: $redirect_url"); 
                    exit();
                } else { 
                    redirectWithError("Database Error: " . $conn->error, $redirect_url);
                }
                $stmt->close();
            }
            $stmt_check->close();
        }
    }

    // 2. ADD OVERRIDE
    if (isset($_POST['add_override'])) {
        $subject_id = $_POST['ov_subject_id'];
        $section_id = $_POST['ov_section_id']; 
        $date = $_POST['override_date'];
        $type = $_POST['adjustment_type'];
        $reason = trim($_POST['notes']);
        $start = !empty($_POST['new_start_time']) ? $_POST['new_start_time'] : '00:00:00';
        $end = !empty($_POST['new_end_time']) ? $_POST['new_end_time'] : '00:00:00';
        
        if ($type === 'Reschedule' || $type === 'Late Start') {
            if (empty($_POST['new_start_time']) || empty($_POST['new_end_time'])) {
                redirectWithError("New Start Time and End Time are required.", $redirect_url);
            } 
            elseif (strtotime($start) >= strtotime($end)) {
                redirectWithError("New Start time must be before New End time.", $redirect_url);
            }
        }

        if (empty($reason)) {
            redirectWithError("A reason/note is required.", $redirect_url);
        }

        $final_note = "[$type] " . $reason;
        $stmt = $conn->prepare("INSERT INTO schedule_overrides (subject_id, section_id, override_date, start_time, end_time, notes, created_by_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param("isssssi", $subject_id, $section_id, $date, $start, $end, $final_note, $teacher_id);
        
        if ($stmt->execute()) { 
            $_SESSION['alert_type'] = "success"; $_SESSION['alert_message'] = "Override set successfully!";
            header("Location: $redirect_url"); exit();
        } else { 
            redirectWithError("Error: " . $conn->error, $redirect_url);
        }
        $stmt->close();
    }

    // 3. DELETE OVERRIDE
    if (isset($_POST['delete_override'])) {
        $stmt = $conn->prepare("DELETE FROM schedule_overrides WHERE id = ?");
        $stmt->bind_param("i", $_POST['override_id']);
        if ($stmt->execute()) { 
            $_SESSION['alert_type'] = "success"; $_SESSION['alert_message'] = "Override removed.";
            header("Location: $redirect_url"); exit();
        }
        $stmt->close();
    }

    // 4. UPDATE SCHEDULE
    if (isset($_POST['update_schedule'])) {
        $id = $_POST['edit_id'];
        $start = $_POST['edit_start'];
        $end = $_POST['edit_end'];
        $day = $_POST['edit_day'];
        $section_id = $_POST['edit_section_id'];
        $year_id = $_POST['edit_year_id'];
        $subject_id = $_POST['edit_subject_id'];
        $start_date = !empty($_POST['edit_start_date']) ? $_POST['edit_start_date'] : null;
        $end_date = !empty($_POST['edit_end_date']) ? $_POST['edit_end_date'] : null;

        if (empty($start_date)) {
            redirectWithError("Start Date is required.", $redirect_url);
        }

        $startTime = strtotime($start);
        $endTime = strtotime($end);
        $duration = $endTime - $startTime;

        if ($startTime >= $endTime) {
            redirectWithError("Start time must be before End time.", $redirect_url);
        } elseif ($duration < 900) { 
            redirectWithError("Class duration is too short (minimum 15 mins).", $redirect_url);
        } elseif ($start_date && $end_date && strtotime($start_date) > strtotime($end_date)) {
            redirectWithError("Start date cannot be after end date.", $redirect_url);
        } else {
            $conflict_sql = "
                SELECT s.id FROM schedules s
                JOIN subjects sub ON s.subject_id = sub.id
                WHERE s.day_of_week = ? AND s.id != ? 
                AND (s.start_time < ? AND s.end_time > ?)
                AND (s.section_id = ? OR sub.teacher_id = ?)
                AND (
                    (s.start_date IS NULL AND s.end_date IS NULL) OR
                    (s.start_date IS NULL AND s.end_date >= ?) OR
                    (s.end_date IS NULL AND s.start_date <= ?) OR
                    (s.start_date <= ? AND s.end_date >= ?)
                )
            ";
            $check_start = $start_date;
            $stmt_check = $conn->prepare($conflict_sql);
            $stmt_check->bind_param("sissiissss", $day, $id, $end, $start, $section_id, $teacher_id, $check_start, $check_start, $end_date, $start_date);
            $stmt_check->execute();
            
            if ($stmt_check->get_result()->num_rows > 0) {
                redirectWithError("Conflict detected! Time overlaps with another class.", $redirect_url);
            } else {
                $stmt = $conn->prepare("UPDATE schedules SET subject_id=?, section_id=?, year_id=?, day_of_week=?, start_time=?, end_time=?, start_date=?, end_date=? WHERE id=?");
                $stmt->bind_param("iiisssssi", $subject_id, $section_id, $year_id, $day, $start, $end, $start_date, $end_date, $id);
                if($stmt->execute()){ 
                    $_SESSION['alert_type'] = "success"; $_SESSION['alert_message'] = "Schedule updated!";
                    header("Location: $redirect_url"); exit();
                }
                $stmt->close();
            }
            $stmt_check->close();
        }
    }

    // 5. DELETE SCHEDULE
    if (isset($_POST['delete_schedule'])) {
        $stmt = $conn->prepare("DELETE FROM schedules WHERE id=?");
        $stmt->bind_param("i", $_POST['schedule_id']);
        if($stmt->execute()){ 
            $_SESSION['alert_type'] = "success"; $_SESSION['alert_message'] = "Schedule deleted.";
            header("Location: $redirect_url"); exit();
        }
        $stmt->close();
    }
}

// --- FETCH DATA ---

$my_subjects = [];
$res_sub = $conn->query("SELECT id, subject_code, subject_name, school_year FROM subjects WHERE teacher_id = $teacher_id AND status = 'Active'");
if($res_sub) { while ($row = $res_sub->fetch_assoc()) { $my_subjects[] = $row; } }

$all_sections = [];
$res_sec = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name ASC");
if($res_sec) { while ($row = $res_sec->fetch_assoc()) { $all_sections[] = $row; } }

$all_years = [];
$res_years = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC");
if($res_years) { while ($row = $res_years->fetch_assoc()) { $all_years[] = $row; } }

$auto_open_add = isset($_GET['action']) && $_GET['action'] == 'add';
$prefill_subject = isset($_GET['subject_id']) ? $_GET['subject_id'] : '';

$status_filter = $_GET['status_filter'] ?? 'Active';
$schedules = [];
$sql = "
    SELECT 
        sch.id, sch.day_of_week, sch.start_time, sch.end_time, sch.subject_id, sch.section_id, sch.year_id,
        sch.start_date, sch.end_date,
        sub.subject_code, sub.subject_name, sub.status as subject_status, sub.school_year,
        sec.section_name,
        y.year_name
    FROM schedules sch
    JOIN subjects sub ON sch.subject_id = sub.id
    LEFT JOIN sections sec ON sch.section_id = sec.id
    LEFT JOIN years y ON sch.year_id = y.id
    WHERE sub.teacher_id = ?
"; 

$params = [$teacher_id]; $types = "i";
if ($status_filter !== 'All') { $sql .= " AND sub.status = ?"; $types .= "s"; $params[] = $status_filter; }
$sql .= " ORDER BY FIELD(sch.day_of_week, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), sch.start_time ASC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) { $schedules[] = $row; }
$stmt->close();

$overrides = [];
$ov_sql = "SELECT ov.*, sub.subject_code, sec.section_name FROM schedule_overrides ov JOIN subjects sub ON ov.subject_id = sub.id LEFT JOIN sections sec ON ov.section_id = sec.id WHERE sub.teacher_id = ? AND ov.override_date >= CURDATE() ORDER BY ov.override_date ASC";
$stmt = $conn->prepare($ov_sql); $stmt->bind_param("i", $teacher_id); $stmt->execute();
$res_ov = $stmt->get_result(); 
while ($row = $res_ov->fetch_assoc()) { 
    if(strpos($row['notes'], '[Suspension]') !== false) $row['type'] = 'Suspension';
    elseif(strpos($row['notes'], '[Late Start]') !== false) $row['type'] = 'Late Start';
    else $row['type'] = 'Reschedule';
    $row['clean_note'] = preg_replace('/\[.*?\] /', '', $row['notes']);
    $overrides[] = $row; 
}
$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Schedules - GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            /* Dynamic Colors from PHP */
            --primary-color: <?= $primary_color ?>; 
            /* Automatically generate a slightly darker hover shade */
            --primary-hover: color-mix(in srgb, var(--primary-color), black 10%);
            /* Automatically generate a very light shade for backgrounds */
            --primary-light: color-mix(in srgb, var(--primary-color), white 90%);
            
            --text-main: #1e293b;
            --text-light: #64748b;
            --card-border: #e2e8f0;
        }

        body { background-color: #f1f5f9; font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); overflow-x: hidden; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        #sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; background: rgba(0,0,0,0.4); z-index: 1040; }
        #sidebar-overlay.active { display: block; }
        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; } }

        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .search-wrapper { position: relative; width: 100%; max-width: 320px; }
        .search-input { width: 100%; padding: 10px 15px 10px 42px; border-radius: 50px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.95rem; transition: all 0.2s; }
        .search-input:focus { background: white; border-color: var(--primary-color); outline: none; box-shadow: 0 0 0 3px rgba(var(--primary-color), 0.1); }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 0.9rem; pointer-events: none; }
        
        .filter-select { border-radius: 8px; border: 1px solid #e2e8f0; padding: 8px 30px 8px 12px; font-size: 0.9rem; font-weight: 600; cursor: pointer; background: white; }

        .clean-card {
            background: white; border: 1px solid var(--card-border); border-radius: 16px;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            height: 100%; display: flex; flex-direction: column; overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }
        .clean-card:hover { transform: translateY(-4px); box-shadow: 0 10px 20px -5px rgba(0,0,0,0.08); border-color: var(--primary-color); }
        .clean-card.inactive { background: #f8fafc; opacity: 0.75; border-style: dashed; }
        
        .card-body { padding: 1.25rem; flex-grow: 1; } 
        .day-badge { font-size: 0.75rem; font-weight: 700; text-transform: uppercase; padding: 4px 8px; border-radius: 6px; display: inline-block; margin-bottom: 10px; }
        .bg-day-Mon { background: #e0f2fe; color: #0284c7; } .bg-day-Tue { background: #f3e8ff; color: #7e22ce; }
        .bg-day-Wed { background: #fce7f3; color: #be185d; } .bg-day-Thu { background: #ffedd5; color: #c2410c; }
        .bg-day-Fri { background: #dcfce7; color: #15803d; } .bg-day-Sat { background: #f3f4f6; color: #4b5563; }

        .subject-title { font-size: 1.15rem; font-weight: 800; color: var(--text-main); margin: 0 0 4px; line-height: 1.3; }
        .subject-code { font-size: 0.85rem; color: var(--text-light); font-weight: 600; margin-bottom: 12px; display: flex; align-items: center; gap: 6px; }
        .time-row { display: flex; align-items: center; gap: 8px; font-size: 0.85rem; color: #475569; font-weight: 600; background: #f1f5f9; padding: 5px 10px; border-radius: 8px; width: fit-content; }

        .card-actions { margin-top: auto; padding: 0.75rem 1.25rem; border-top: 1px solid #f1f5f9; display: flex; justify-content: flex-end; gap: 8px; background: #ffffff; }
        .action-btn { border: none; background: transparent; color: #94a3b8; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 8px; transition: all 0.2s; cursor: pointer; }
        .action-btn:hover { background: #f1f5f9; color: var(--text-main); }
        .action-btn.adjust { color: #d97706; background: #fffbeb; } .action-btn.adjust:hover { background: #fef3c7; }
        /* Dynamic Edit Button */
        .action-btn.edit { color: var(--primary-color); background: var(--primary-light); } 
        .action-btn.edit:hover { background: var(--primary-color); color: white; }
        .action-btn.delete { color: #ef4444; background: #fef2f2; } .action-btn.delete:hover { background: #fee2e2; }

        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); overflow: hidden; }
        /* Dynamic Modal Header */
        .modal-header-modern { background: linear-gradient(135deg, var(--primary-color) 0%, var(--primary-hover) 100%); padding: 2rem 2rem 1.5rem; border: none; position: relative; color: white; }
        .modal-header-modern.warning { background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); }
        .modal-header-modern h5 { font-weight: 800; font-size: 1.5rem; position: relative; z-index: 2; margin: 0; }
        .modal-header-modern p { opacity: 0.85; font-size: 0.9rem; margin: 5px 0 0; position: relative; z-index: 2; }
        .btn-close-white { opacity: 0.8; z-index: 3; }
        .modal-body { padding: 1.5rem 2rem; background: #fff; }

        .input-group { border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; transition: all 0.2s; }
        .input-group:focus-within { border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(var(--primary-color), 0.1); }
        .input-group-text { background: #f8fafc; border: none; border-right: 1px solid #e2e8f0; color: #64748b; width: 45px; justify-content: center; }
        .form-control, .form-select { border: none; padding: 0.6rem 0.8rem; font-size: 0.95rem; background: white; }
        
        textarea.form-control { border: 1px solid #e2e8f0 !important; border-radius: 10px !important; }
        .modal-footer { border: none; padding: 0 2rem 2rem; }
        
        /* Dynamic Primary Button */
        .btn-primary { background-color: var(--primary-color) !important; border-color: var(--primary-color) !important; color: white !important; }
        .btn-primary:hover { background-color: var(--primary-hover) !important; border-color: var(--primary-hover) !important; }

        .btn-modal-action { width: 100%; padding: 10px; border-radius: 50px; font-weight: 700; font-size: 0.95rem; box-shadow: 0 4px 10px rgba(0, 0, 0, 0.1); transition: transform 0.2s; background: var(--primary-color); border:none; color:white; }
        .btn-modal-action:hover { transform: translateY(-2px); background: var(--primary-hover); }
        
        .btn-modal-cancel { width: 100%; padding: 10px; border-radius: 50px; font-weight: 600; font-size: 0.95rem; background: #f1f5f9; border: 1px solid #e2e8f0; color: #64748b; transition: all 0.2s; }
        .btn-modal-cancel:hover { background: #e2e8f0; color: #475569; }

        .ov-box { background: white; border-radius: 12px; padding: 15px; margin-bottom: 12px; border: 1px solid #e2e8f0; box-shadow: 0 2px 5px rgba(0,0,0,0.02); }
        
        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
        .empty-icon { font-size: 4rem; margin-bottom: 1rem; opacity: 0.5; color: #cbd5e1; }
        
        .date-range-badge {
            font-size: 0.7rem;
            padding: 3px 8px;
            border-radius: 4px;
            background: #f3f4f6;
            color: #6b7280;
            margin-top: 8px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }

        .modal-body .row.g-2 { --bs-gutter-y: 0.75rem; }
    </style>
</head>
<body>

<div id="sidebar-overlay"></div>
<div class="d-flex" id="wrapper">
    <?php include 'sidebar.php'; ?>
    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100 gap-3">
                <button class="btn btn-light d-md-none rounded-circle shadow-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                <form method="GET" class="d-flex">
                    <select name="status_filter" class="form-select filter-select shadow-sm" onchange="this.form.submit()" style="min-width: 140px;">
                        <option value="Active" <?php echo $status_filter == 'Active' ? 'selected' : ''; ?>>Active</option>
                        <option value="Inactive" <?php echo $status_filter == 'Inactive' ? 'selected' : ''; ?>>Inactive</option>
                        <option value="All" <?php echo $status_filter == 'All' ? 'selected' : ''; ?>>All Status</option>
                    </select>
                </form>
                <div class="search-wrapper d-none d-sm-block ms-3">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search schedules...">
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($teacher_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Teacher</div>
                    </div>
                    <div class="text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" 
                         style="width: 40px; height: 40px; font-size: 1rem; background-color: var(--primary-color);">
                        <?php echo strtoupper(substr($teacher_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
            <div class="w-100 mt-3 d-sm-none">
                <div class="search-wrapper w-100">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="mobileSearchInput" class="search-input" placeholder="Search...">
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="d-flex justify-content-between align-items-end mb-4">
                <div>
                    <h2 class="fw-bold text-dark m-0">Schedules</h2>
                    <p class="text-muted small m-0">Manage class times and sections</p>
                </div>
                <button class="btn btn-primary px-4 py-2 rounded-pill fw-bold shadow-lg" style="border:none;" data-bs-toggle="modal" data-bs-target="#addScheduleModal">
                    <i class="fas fa-plus me-2"></i> Add Schedule
                </button>
            </div>

            <?php if (count($overrides) > 0): ?>
                <h6 class="text-muted fw-bold small text-uppercase mb-2">Upcoming Adjustments</h6>
                <div class="row g-2 mb-4">
                    <?php foreach ($overrides as $ov): 
                        $typeClass = ($ov['type']=='Suspension') ? 'danger' : (($ov['type']=='Late Start') ? 'warning' : 'info');
                    ?>
                    <div class="col-md-6 col-xl-4">
                        <div class="ov-box d-flex justify-content-between align-items-center">
                            <div>
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <span class="badge bg-<?php echo $typeClass; ?> bg-opacity-10 text-<?php echo $typeClass; ?>"><?php echo $ov['type']; ?></span>
                                    <span class="fw-bold text-dark small"><?php echo $ov['subject_code']; ?></span>
                                    <span class="small text-muted">(<?php echo htmlspecialchars($ov['section_name']); ?>)</span>
                                </div>
                                <div class="small text-muted"><?php echo date("M d", strtotime($ov['override_date'])); ?> • <?php echo htmlspecialchars($ov['clean_note']); ?></div>
                            </div>
                            <button type="button" onclick="confirmDeleteOverride(<?php echo $ov['id']; ?>)" class="btn btn-sm text-danger border-0 bg-transparent p-0"><i class="fas fa-times"></i></button>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (count($schedules) == 0): ?>
            <div class="empty-state">
                <i class="far fa-calendar-times empty-icon"></i>
                <h5 class="fw-bold">No schedules found</h5>
                <p class="small">Try changing the filter or add a new schedule.</p>
            </div>
            <?php endif; ?>

            <div id="scheduleGrid" class="row g-3">
                <?php foreach ($schedules as $sch): 
                    $startDisplay = date("h:i A", strtotime($sch['start_time']));
                    $endDisplay = date("h:i A", strtotime($sch['end_time']));
                    $dayShort = substr($sch['day_of_week'], 0, 3);
                    $badgeClass = "bg-day-" . $dayShort;
                    $cardClass = ($sch['subject_status'] === 'Inactive') ? 'inactive' : '';
                    
                    $dateRangeText = '';
                    if ($sch['start_date'] && $sch['end_date']) {
                        $dateRangeText = date("M d, Y", strtotime($sch['start_date'])) . ' - ' . date("M d, Y", strtotime($sch['end_date']));
                    } elseif ($sch['start_date'] && !$sch['end_date']) {
                        $dateRangeText = 'Start: ' . date("M d, Y", strtotime($sch['start_date']));
                    }
                ?>
                <div class="col-md-6 col-lg-4 col-xl-3 schedule-item">
                    <div class="clean-card <?php echo $cardClass; ?>">
                        <div class="card-body">
                            <span class="day-badge <?php echo $badgeClass; ?>"><?php echo $sch['day_of_week']; ?></span>
                            
                            <h4 class="subject-title text-truncate"><?php echo htmlspecialchars($sch['subject_name']); ?></h4>
                            
                            <div class="subject-code">
                                <?php echo htmlspecialchars($sch['subject_code']); ?>
                                <span class="text-muted fw-normal small ms-1" style="font-size:0.75rem;">(<?php echo htmlspecialchars($sch['school_year']); ?>)</span>
                            </div>

                            <div class="time-row"><i class="far fa-clock"></i> <span><?php echo $startDisplay; ?> - <?php echo $endDisplay; ?></span></div>
                            
                            <div class="mt-2 small fw-bold text-muted d-flex align-items-center gap-1">
                                <i class="fas fa-users"></i> 
                                <?php echo htmlspecialchars($sch['year_name'] ?? 'N/A'); ?> 
                                <span class="mx-1">•</span>
                                <?php echo htmlspecialchars($sch['section_name'] ?? 'N/A'); ?>
                            </div>
                            
                            <?php if ($dateRangeText): ?>
                                <div class="date-range-badge">
                                    <i class="far fa-calendar-alt"></i> <?php echo $dateRangeText; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        
                        <div class="card-actions">
                            <button class="action-btn adjust" title="Override" onclick="openOverrideModal(<?php echo htmlspecialchars(json_encode($sch)); ?>)">
                                <i class="fas fa-exclamation-circle"></i>
                            </button>
                            <button class="action-btn edit" title="Edit" onclick="openEditModal(<?php echo htmlspecialchars(json_encode($sch)); ?>)">
                                <i class="fas fa-pen"></i>
                            </button>
                            <button class="action-btn delete" title="Delete" onclick="confirmDelete(<?php echo $sch['id']; ?>)">
                                <i class="fas fa-trash-alt"></i>
                            </button>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

        </div>
    </div>
</div>

<form id="deleteForm" method="POST" style="display:none;"><input type="hidden" name="delete_schedule" value="1"><input type="hidden" name="schedule_id" id="delete_schedule_id"></form>
<form id="deleteOverrideForm" method="POST" style="display:none;"><input type="hidden" name="delete_override" value="1"><input type="hidden" name="override_id" id="delete_override_id"></form>

<div class="modal fade" id="addScheduleModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title">New Schedule</h5>
                <p>Set a regular class time.</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <form action="" method="POST" onsubmit="return validateRegularScheduleTime('add_start', 'add_end')">
                <div class="modal-body">
                    <div class="row g-2">
                        <div class="col-12">
                            <label class="form-label small fw-bold">Subject <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-book"></i></span>
                                <select name="subject_id" id="addSubject" class="form-select" required>
                                    <option value="">Select Subject</option>
                                    <?php foreach($my_subjects as $s){echo "<option value='{$s['id']}'>{$s['subject_code']} - {$s['subject_name']}</option>";} ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Year Level <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-graduation-cap"></i></span>
                                <select name="year_id" class="form-select" required>
                                    <option value="">Select Year</option>
                                    <?php foreach($all_years as $y){echo "<option value='{$y['id']}'>{$y['year_name']}</option>";} ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Section <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-users"></i></span>
                                <select name="section_id" class="form-select" required>
                                    <option value="">Select Section</option>
                                    <?php foreach($all_sections as $s){echo "<option value='{$s['id']}'>{$s['section_name']}</option>";} ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">Day <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar"></i></span>
                                <select name="day_of_week" class="form-select" required>
                                    <option>Monday</option><option>Tuesday</option><option>Wednesday</option>
                                    <option>Thursday</option><option>Friday</option><option>Saturday</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Start Date <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar-alt"></i></span>
                                <input type="date" name="start_date" class="form-control" required>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">End Date</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar-alt"></i></span>
                                <input type="date" name="end_date" class="form-control">
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Start Time <span class="text-danger">*</span></label>
                            <div class="input-group"><span class="input-group-text"><i class="far fa-clock"></i></span><input type="time" name="start_time" id="add_start" class="form-control" required></div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">End Time <span class="text-danger">*</span></label>
                            <div class="input-group"><span class="input-group-text"><i class="far fa-clock"></i></span><input type="time" name="end_time" id="add_end" class="form-control" required></div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <div class="row w-100 gx-2">
                        <div class="col-6">
                            <button type="button" class="btn btn-modal-cancel" data-bs-dismiss="modal">Cancel</button>
                        </div>
                        <div class="col-6">
                            <button type="submit" name="add_schedule" class="btn btn-primary btn-modal-action">Save</button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="editScheduleModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title">Edit Schedule</h5>
                <p>Modify class details.</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <form action="" method="POST" onsubmit="return validateRegularScheduleTime('edit_start', 'edit_end')">
                <input type="hidden" name="update_schedule" value="1">
                <input type="hidden" name="edit_id" id="edit_id">
                <div class="modal-body">
                    <div class="row g-2">
                        <div class="col-12">
                            <label class="form-label small fw-bold">Subject <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-book"></i></span>
                                <select name="edit_subject_id" id="edit_subject_id" class="form-select" required>
                                    <?php foreach($my_subjects as $s){echo "<option value='{$s['id']}'>{$s['subject_code']} - {$s['subject_name']}</option>";} ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Year Level <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-graduation-cap"></i></span>
                                <select name="edit_year_id" id="edit_year_id" class="form-select" required>
                                    <?php foreach($all_years as $y){echo "<option value='{$y['id']}'>{$y['year_name']}</option>";} ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Section <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-users"></i></span>
                                <select name="edit_section_id" id="edit_section_id" class="form-select" required>
                                    <?php foreach($all_sections as $s){echo "<option value='{$s['id']}'>{$s['section_name']}</option>";} ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">Day <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar"></i></span>
                                <select name="edit_day" id="edit_day" class="form-select" required>
                                    <option>Monday</option><option>Tuesday</option><option>Wednesday</option>
                                    <option>Thursday</option><option>Friday</option><option>Saturday</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Start Date <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar-alt"></i></span>
                                <input type="date" name="edit_start_date" id="edit_start_date" class="form-control" required>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">End Date</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar-alt"></i></span>
                                <input type="date" name="edit_end_date" id="edit_end_date" class="form-control">
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Start <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-clock"></i></span>
                                <input type="time" name="edit_start" id="edit_start" class="form-control" required>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">End <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-clock"></i></span>
                                <input type="time" name="edit_end" id="edit_end" class="form-control" required>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <div class="row w-100 gx-2">
                        <div class="col-6">
                            <button type="button" class="btn btn-modal-cancel" data-bs-dismiss="modal">Cancel</button>
                        </div>
                        <div class="col-6">
                            <button type="submit" name="update_schedule" class="btn btn-primary btn-modal-action">Update</button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="overrideModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern warning">
                <h5 class="modal-title">One-Time Change</h5>
                <p>Suspend or reschedule a specific class.</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <form action="" method="POST" onsubmit="return validateOverrideForm()">
                <input type="hidden" name="add_override" value="1"><input type="hidden" name="ov_subject_id" id="ov_subject_id"><input type="hidden" name="ov_section_id" id="ov_section_id">
                <div class="modal-body">
                    <p class="small text-muted mb-3 fw-bold">Modifying: <span id="ov_subject_display" class="text-dark"></span></p>
                    <div class="row g-2">
                        <div class="col-12">
                            <label class="form-label small fw-bold">Date of Change <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar-alt"></i></span>
                                <input type="date" name="override_date" id="ov_date" class="form-control" required>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">Type <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-exclamation"></i></span>
                                <select name="adjustment_type" id="ov_type" class="form-select" onchange="toggleOv()" required>
                                    <option>Suspension</option>
                                    <option>Late Start</option>
                                    <option>Reschedule</option>
                                </select>
                            </div>
                        </div>
                        <div id="ov_times" class="col-12 row g-2 d-none">
                            <div class="col-6">
                                <label class="form-label small fw-bold">New Start <span class="text-danger">*</span></label>
                                <input type="time" name="new_start_time" id="ov_start" class="form-control">
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-bold">New End <span class="text-danger">*</span></label>
                                <input type="time" name="new_end_time" id="ov_end" class="form-control">
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">Reason <span class="text-danger">*</span></label>
                            <textarea name="notes" id="ov_notes" class="form-control" rows="3" placeholder="e.g. Typhoon Warning, Teacher's Meeting" required></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <div class="row w-100 gx-2">
                        <div class="col-6">
                            <button type="button" class="btn btn-modal-cancel" data-bs-dismiss="modal">Cancel</button>
                        </div>
                        <div class="col-6">
                            <button type="submit" class="btn btn-primary btn-modal-action warning" style="background: #f59e0b; border-color: #f59e0b;">Apply</button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar-wrapper");
    const overlay = document.getElementById("sidebar-overlay");
    toggleButton.onclick = function () { sidebar.classList.toggle("toggled"); overlay.classList.toggle("active"); };
    overlay.onclick = function () { sidebar.classList.remove("toggled"); overlay.classList.remove("active"); };

    <?php if ($alert_type == 'success'): ?>
        Swal.fire({ icon: 'success', title: 'Success', text: '<?php echo $alert_message; ?>', toast: true, position: 'top-end', showConfirmButton: false, timer: 3000 });
    <?php elseif ($alert_type == 'error'): ?>
        Swal.fire({ icon: 'error', title: 'Error', text: '<?php echo $alert_message; ?>' });
    <?php endif; ?>

    document.addEventListener("DOMContentLoaded", function() {
        <?php if($auto_open_add && $prefill_subject): ?>
            let addSubDropdown = document.getElementById('addSubject');
            if(addSubDropdown) {
                addSubDropdown.value = "<?php echo $prefill_subject; ?>";
                new bootstrap.Modal(document.getElementById('addScheduleModal')).show();
            }
        <?php endif; ?>
        const today = new Date().toISOString().split('T')[0];
        const ovDateInput = document.getElementById('ov_date');
        if (ovDateInput) {
             ovDateInput.setAttribute('min', today);
        }
    });

    function confirmDelete(id) {
        Swal.fire({ title: 'Delete Schedule?', text: "Remove this regular schedule permanently?", icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Yes, delete it' }).then((result) => {
            if (result.isConfirmed) { document.getElementById('delete_schedule_id').value = id; document.getElementById('deleteForm').submit(); }
        });
    }

    // New Function for Deleting Overrides via SweetAlert
    function confirmDeleteOverride(id) {
        Swal.fire({ title: 'Remove Override?', text: "This will restore the regular schedule for this date.", icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Yes, remove it' }).then((result) => {
            if (result.isConfirmed) { document.getElementById('delete_override_id').value = id; document.getElementById('deleteOverrideForm').submit(); }
        });
    }

    function validateRegularScheduleTime(startId, endId) {
        const start = document.getElementById(startId).value;
        const end = document.getElementById(endId).value;
        
        if(start && end) {
            if(start >= end) {
                Swal.fire({ icon: 'error', title: 'Invalid Time Range', text: 'Start time must be strictly before End time.' });
                return false;
            }
            let d1 = new Date("2000-01-01 " + start);
            let d2 = new Date("2000-01-01 " + end);
            let diff = (d2 - d1) / 1000 / 60; 
            
            if (diff < 15) {
                Swal.fire({ icon: 'error', title: 'Too Short', text: 'Class must be at least 15 minutes long.' });
                return false;
            }
        } else {
             Swal.fire({ icon: 'error', title: 'Missing Time', text: 'Start and End times are required.' });
             return false;
        }
        return true;
    }

    const searchInput = document.getElementById('searchInput');
    const mobileSearchInput = document.getElementById('mobileSearchInput');
    function filterItems(e) {
        let filter = e.target.value.toLowerCase();
        document.querySelectorAll('.schedule-item').forEach(item => {
            item.style.display = item.textContent.toLowerCase().includes(filter) ? '' : 'none';
        });
    }
    if(searchInput) searchInput.addEventListener('keyup', filterItems);
    if(mobileSearchInput) mobileSearchInput.addEventListener('keyup', filterItems);

    function openEditModal(data) {
        document.getElementById('edit_id').value = data.id;
        document.getElementById('edit_subject_id').value = data.subject_id;
        document.getElementById('edit_section_id').value = data.section_id;
        document.getElementById('edit_year_id').value = data.year_id;
        document.getElementById('edit_day').value = data.day_of_week;
        document.getElementById('edit_start').value = data.start_time.substring(0, 5); 
        document.getElementById('edit_end').value = data.end_time.substring(0, 5);
        document.getElementById('edit_start_date').value = data.start_date || '';
        document.getElementById('edit_end_date').value = data.end_date || '';
        
        new bootstrap.Modal(document.getElementById('editScheduleModal')).show();
    }

    function openOverrideModal(data) {
        document.getElementById('ov_type').value = 'Suspension';
        toggleOv(); 
        document.getElementById('ov_start').value = '';
        document.getElementById('ov_end').value = '';
        document.getElementById('ov_notes').value = '';

        document.getElementById('ov_subject_id').value = data.subject_id;
        document.getElementById('ov_section_id').value = data.section_id;
        document.getElementById('ov_subject_display').innerText = data.subject_code + ' (' + data.day_of_week + ' ' + data.start_time.substring(0, 5) + ' - ' + data.end_time.substring(0, 5) + ')';
        new bootstrap.Modal(document.getElementById('overrideModal')).show();
    }

    function toggleOv() {
        let type = document.getElementById('ov_type').value;
        let timeDiv = document.getElementById('ov_times');
        let startInput = document.getElementById('ov_start');
        let endInput = document.getElementById('ov_end');

        if(type === 'Suspension') {
            timeDiv.classList.add('d-none');
            startInput.removeAttribute('required');
            endInput.removeAttribute('required');
        } else {
            timeDiv.classList.remove('d-none');
            startInput.setAttribute('required', 'required');
            endInput.setAttribute('required', 'required');
        }
    }

    function validateOverrideForm() {
        const type = document.getElementById('ov_type').value;
        
        if (type === 'Reschedule' || type === 'Late Start') {
            const start = document.getElementById('ov_start').value;
            const end = document.getElementById('ov_end').value;

            if (!start || !end) {
                Swal.fire({ icon: 'error', title: 'Missing Time', text: 'New Start and End times are required for Reschedule/Late Start.' });
                return false;
            }

            if(start >= end) {
                Swal.fire({ icon: 'error', title: 'Invalid Time Range', text: 'New Start time must be before New End time.' });
                return false;
            }
        }
        
        return true;
    }
</script>
</body>
</html>
<?php $conn->close(); ?>