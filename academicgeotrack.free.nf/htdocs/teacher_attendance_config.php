<?php
// teacher_attendance_config.php - Allows teacher to manage system settings (starting with attendance)

// 1. Start Session and Check Security
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit();
}

require_once 'connection_db.php';

$teacher_user_id = $_SESSION['user_id'];
$teacher_name = $_SESSION['full_name'] ?? 'Teacher';
$role = $_SESSION['role'];
$page_title = "System Settings";

// --- CONSTANTS ---
const DEFAULT_EARLY_MIN = 10; 
const DEFAULT_LATE_START_MIN = 15;
const DEFAULT_ABSENT_MIN = 60; 

// --- INITIALIZE VARIABLES ---
$subjects = [];
$selected_subject_id = $_GET['subject_id'] ?? null;
$message = '';
$message_type = '';

// Default/Current Rules
$rules = [
    'early_min_before' => DEFAULT_EARLY_MIN,
    'late_start_min_after' => DEFAULT_LATE_START_MIN,
    'absent_min_after' => DEFAULT_ABSENT_MIN,
    'rule_exists' => false
];

// ==========================================
// A. FETCH TEACHER'S SUBJECTS AND CURRENT POLICIES
// ==========================================
$query_subjects = "
    SELECT id, subject_code, subject_name, grade_visibility_policy 
    FROM subjects 
    WHERE teacher_id = ? AND status = 'active'
    ORDER BY subject_code
";
$stmt = $conn->prepare($query_subjects);
$stmt->bind_param("i", $teacher_user_id);
$stmt->execute();
$subjects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ==========================================
// B. HANDLE FORM SUBMISSION 
// ==========================================

// 1. SAVE/UPDATE ATTENDANCE RULES
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_rules'])) {
    $selected_subject_id = (int)$_POST['subject_id'];
    $early = (int)$_POST['early_min_before'];
    $late_start = (int)$_POST['late_start_min_after'];
    $absent = (int)$_POST['absent_min_after'];
    
    // Simple Validation
    if ($early < 0 || $late_start < 0 || $absent <= $late_start) {
        $message = "Invalid input: The Absent minute must be greater than the Late minute, and values cannot be negative.";
        $message_type = "danger";
    } else {
        // Check if a rule already exists for this subject
        $check_sql = "SELECT id FROM attendance_windows WHERE subject_id = ?";
        $check_stmt = $conn->prepare($check_sql);
        $check_stmt->bind_param("i", $selected_subject_id);
        $check_stmt->execute();
        $existing_rule = $check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();

        if ($existing_rule) {
            // UPDATE existing rule
            $sql = "UPDATE attendance_windows SET early_min_before = ?, late_start_min_after = ?, absent_min_after = ? WHERE subject_id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("iiii", $early, $late_start, $absent, $selected_subject_id);
            $action = "updated";
        } else {
            // INSERT new rule
            $sql = "INSERT INTO attendance_windows (subject_id, early_min_before, late_start_min_after, absent_min_after) VALUES (?, ?, ?, ?)";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("iiii", $selected_subject_id, $early, $late_start, $absent);
            $action = "created";
        }
        
        if ($stmt && $stmt->execute()) {
            $message = "Attendance rules successfully {$action} for subject ID **{$selected_subject_id}**.";
            $message_type = "success";
            $stmt->close();
            header("Location: teacher_attendance_config.php?subject_id={$selected_subject_id}&message={$message}&type={$message_type}");
            exit();
        } elseif ($stmt) {
             $message = "Database Error while saving rules: " . $stmt->error;
             $message_type = "danger";
        }
    }
}

// 2. SAVE/UPDATE GRADING POLICY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_grade_policy'])) {
    $selected_subject_id = (int)$_POST['grade_subject_id'];
    $grade_policy = $_POST['grade_policy']; // 'show', 'hide', 'lock'

    if (!in_array($grade_policy, ['show', 'hide', 'lock'])) {
        $message = "Invalid grade policy value submitted.";
        $message_type = "danger";
    } else {
        $sql = "UPDATE subjects SET grade_visibility_policy = ? WHERE id = ? AND teacher_id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("sii", $grade_policy, $selected_subject_id, $teacher_user_id);
        
        if ($stmt && $stmt->execute()) {
            $message = "Grade visibility policy successfully updated for subject ID **{$selected_subject_id}** to '{$grade_policy}'.";
            $message_type = "success";
            $stmt->close();
            header("Location: teacher_attendance_config.php?message={$message}&type={$message_type}");
            exit();
        } elseif ($stmt) {
             $message = "Database Error while saving grade policy: " . $stmt->error;
             $message_type = "danger";
        }
    }
}

// 3. SAVE/UPDATE GRADE PROJECTION SETTING
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_grade_projection'])) {
    $selected_subject_id = (int)$_POST['projection_subject_id'];
    $enable_projection = isset($_POST['enable_grade_projection']) ? 1 : 0;

    // Check if setting already exists
    $check_sql = "SELECT id FROM teacher_settings WHERE teacher_id = ? AND subject_id = ? AND setting_key = 'enable_grade_projection'";
    $check_stmt = $conn->prepare($check_sql);
    $check_stmt->bind_param("ii", $teacher_user_id, $selected_subject_id);
    $check_stmt->execute();
    $existing_setting = $check_stmt->get_result()->fetch_assoc();
    $check_stmt->close();

    if ($existing_setting) {
        // UPDATE existing setting
        $sql = "UPDATE teacher_settings SET setting_value = ?, updated_at = NOW() WHERE teacher_id = ? AND subject_id = ? AND setting_key = 'enable_grade_projection'";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("iii", $enable_projection, $teacher_user_id, $selected_subject_id);
        $action = "updated";
    } else {
        // INSERT new setting
        $sql = "INSERT INTO teacher_settings (teacher_id, subject_id, setting_key, setting_value, setting_type, description) VALUES (?, ?, 'enable_grade_projection', ?, 'boolean', 'Enable grade projection for this subject')";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("iii", $teacher_user_id, $selected_subject_id, $enable_projection);
        $action = "created";
    }
    
    if ($stmt && $stmt->execute()) {
        $message = "Grade projection setting successfully {$action} for subject ID **{$selected_subject_id}**.";
        $message_type = "success";
        $stmt->close();
        header("Location: teacher_attendance_config.php?message={$message}&type={$message_type}");
        exit();
    } elseif ($stmt) {
         $message = "Database Error while saving grade projection setting: " . $stmt->error;
         $message_type = "danger";
    }
}

// 4. SAVE/UPDATE PROFILE PHOTO SECURITY POLICY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_photo_policy'])) {
    $allow_update = isset($_POST['allow_profile_pic_update']) ? '1' : '0';

    $check_sql = "SELECT setting_value FROM student_settings WHERE setting_key = 'allow_profile_pic_update'";
    $check_stmt = $conn->prepare($check_sql);
    $check_stmt->execute();
    $existing_setting = $check_stmt->get_result()->fetch_assoc();
    $check_stmt->close();

    if ($existing_setting) {
        $sql = "UPDATE student_settings SET setting_value = ? WHERE setting_key = 'allow_profile_pic_update'";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("s", $allow_update);
    } else {
        $sql = "INSERT INTO student_settings (setting_key, setting_value) VALUES ('allow_profile_pic_update', ?)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("s", $allow_update);
    }

    if ($stmt && $stmt->execute()) {
        $message = "Profile photo security policy successfully updated.";
        $message_type = "success";
        $stmt->close();
        header("Location: teacher_attendance_config.php?message=".urlencode($message)."&type=".$message_type);
        exit();
    } else {
        $message = "Database Error while saving photo policy: " . $conn->error;
        $message_type = "danger";
    }
}

// 5. SAVE/UPDATE FACIAL RECOGNITION POLICY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_facial_recognition'])) {
    $facial_enabled = isset($_POST['facial_recognition_enabled']) ? '1' : '0';

    $check_sql = "SELECT setting_value FROM system_settings WHERE setting_key = 'facial_recognition_enabled'";
    $check_stmt = $conn->prepare($check_sql);
    $check_stmt->execute();
    $existing_setting = $check_stmt->get_result()->fetch_assoc();
    $check_stmt->close();

    if ($existing_setting) {
        $sql = "UPDATE system_settings SET setting_value = ? WHERE setting_key = 'facial_recognition_enabled'";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("s", $facial_enabled);
    } else {
        $sql = "INSERT INTO system_settings (setting_key, setting_value, description) VALUES ('facial_recognition_enabled', ?, 'Toggle Facial Recognition for Attendance (1 = ON, 0 = OFF)')";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("s", $facial_enabled);
    }

    if ($stmt && $stmt->execute()) {
        $message = "Facial recognition setting successfully updated.";
        $message_type = "success";
        $stmt->close();
        header("Location: teacher_attendance_config.php?message=".urlencode($message)."&type=".$message_type);
        exit();
    } else {
        $message = "Database Error while saving facial recognition setting: " . $conn->error;
        $message_type = "danger";
    }
}

// Check for success/error messages passed via GET after redirect
if (isset($_GET['message']) && isset($_GET['type'])) {
    $message = htmlspecialchars($_GET['message']);
    $message_type = htmlspecialchars($_GET['type']);
    
    // Suppress the browser-level success message
    if ($message_type == 'success') {
        $message = ''; 
    }
}

// ==========================================
// C. FETCH CURRENT RULES AND SETTINGS FOR DISPLAY
// ==========================================
$all_subjects_rules = [];
$all_teacher_settings = [];

// Fetch global photo policy
$allow_photo_update = 1; // Default
$photo_sql = "SELECT setting_value FROM student_settings WHERE setting_key = 'allow_profile_pic_update' LIMIT 1";
$photo_res = $conn->query($photo_sql);
if ($photo_res && $photo_row = $photo_res->fetch_assoc()) {
    $allow_photo_update = (int)$photo_row['setting_value'];
}

// Fetch global facial recognition policy
$facial_recognition_enabled = 1; // Default
$facial_sql = "SELECT setting_value FROM system_settings WHERE setting_key = 'facial_recognition_enabled' LIMIT 1";
$facial_res = $conn->query($facial_sql);
if ($facial_res && $facial_row = $facial_res->fetch_assoc()) {
    $facial_recognition_enabled = (int)$facial_row['setting_value'];
}

if (!empty($subjects)) {
    $subject_ids = array_column($subjects, 'id');
    $placeholders = implode(',', array_fill(0, count($subject_ids), '?'));
    $types = str_repeat('i', count($subject_ids));

    // 1. Fetch all existing attendance rules
    $query_all_rules = "
        SELECT subject_id, early_min_before, late_start_min_after, absent_min_after 
        FROM attendance_windows 
        WHERE subject_id IN ({$placeholders})
    ";
    
    $stmt = $conn->prepare($query_all_rules);
    $stmt->bind_param($types, ...$subject_ids);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $all_subjects_rules[$row['subject_id']] = $row;
    }
    $stmt->close();

    // 2. Fetch teacher settings for grade projection
    $query_teacher_settings = "
        SELECT subject_id, setting_value 
        FROM teacher_settings 
        WHERE teacher_id = ? AND subject_id IN ({$placeholders}) AND setting_key = 'enable_grade_projection'
    ";
    
    $stmt = $conn->prepare($query_teacher_settings);
    $params = array_merge([$teacher_user_id], $subject_ids);
    $stmt->bind_param(str_repeat('i', count($params)), ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $all_teacher_settings[$row['subject_id']] = $row['setting_value'];
    }
    $stmt->close();

    // 3. Merge all data into subject list for JS
    foreach ($subjects as $key => $sub) {
        $sub_id = $sub['id'];
        
        // Attendance rules
        $rule_data = $all_subjects_rules[$sub_id] ?? [
            'early_min_before' => DEFAULT_EARLY_MIN,
            'late_start_min_after' => DEFAULT_LATE_START_MIN,
            'absent_min_after' => DEFAULT_ABSENT_MIN,
            'rule_exists' => false
        ];
        
        // Grade policy from subjects table
        $rule_data['grade_policy'] = $sub['grade_visibility_policy'] ?? 'show';
        
        // Grade projection setting from teacher_settings
        $rule_data['enable_grade_projection'] = isset($all_teacher_settings[$sub_id]) ? (int)$all_teacher_settings[$sub_id] : 1; // Default to enabled
        
        $subjects[$key] = array_merge($sub, $rule_data);
    }
}

$all_subjects_data_json = json_encode($subjects);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $page_title; ?> - GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            --primary-color: #4f46e5;
            --primary-hover: #4338ca;
            --secondary-bg: #f8fafc;
            --text-main: #1e293b;
            --text-light: #64748b;
            --card-border: #e2e8f0;
            --bg-page: #f1f5f9;
        }

        body { 
            background-color: var(--bg-page); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: var(--text-main); 
            overflow-x: hidden; 
        }

        /* --- LAYOUT WRAPPER --- */
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        #sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; background: rgba(0,0,0,0.4); z-index: 1040; }
        #sidebar-overlay.active { display: block; }
        @media (max-width: 992px) { #page-content-wrapper { margin-left: 0; } }

        /* --- NAVBAR STYLING --- */
        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }

        /* --- SCALED DOWN CARD DESIGN --- */
        .clean-card {
            background: white; 
            border: 1px solid var(--card-border); 
            border-radius: 14px;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            height: 100%; 
            display: flex; 
            flex-direction: column; 
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
            padding: 1.25rem; 
        }
        
        .clickable-card {
            cursor: pointer;
            position: relative;
        }
        
        .clickable-card:hover { 
            transform: translateY(-3px); 
            box-shadow: 0 6px 12px -4px rgba(0,0,0,0.08); 
            border-color: var(--primary-color);
        }
        
        .card-body { 
            padding: 1rem 0; 
            flex-grow: 1; 
        }
        
        .subject-top-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.75rem;
        }
        
        .subject-code {
            font-size: 0.7rem; 
            font-weight: 700; 
            color: #475569; 
            letter-spacing: 0.5px;
            background: #f1f5f9; 
            padding: 4px 8px; 
            border-radius: 6px; 
            display: inline-block;
        }
        
        .subject-title {
            font-size: 1.1rem; 
            font-weight: 700; 
            color: var(--text-main); 
            margin-bottom: 0.5rem; 
            line-height: 1.3;
        }
        
        .subject-desc {
            font-size: 0.85rem; 
            color: #64748b; 
            line-height: 1.5; 
            display: -webkit-box; 
            -webkit-line-clamp: 3; 
            -webkit-box-orient: vertical; 
            overflow: hidden;
        }
        
        .card-actions {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-top: 1rem;
            border-top: 1px solid #f1f5f9;
        }
        
        .action-btn {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f1f5f9;
            color: var(--primary-color);
            border: none;
            transition: all 0.2s ease;
            font-size: 0.85rem;
        }
        
        .clickable-card:hover .action-btn {
            background: var(--primary-color);
            color: white;
        }

        /* Disabled Card */
        .clean-card.disabled {
            opacity: 0.5;
            pointer-events: none;
        }

        /* Rule Display Style inside Modal */
        .rule-item {
            padding: 0.75rem; 
            border-radius: 10px; 
            background: #f8fafc; 
            border: 1px solid #eef2ff;
            text-align: center;
        }
        
        .rule-item-title { 
            font-size: 0.7rem; 
            font-weight: 700; 
            color: #4f46e5; 
            text-transform: uppercase; 
            margin-bottom: 4px; 
        }
        
        .rule-item-value { 
            font-size: 1.25rem; 
            font-weight: 800; 
            color: var(--text-main); 
            line-height: 1; 
            margin-bottom: 2px;
        }
        
        .rule-item-unit { 
            font-size: 0.7rem; 
            color: var(--text-light); 
        }

        /* --- SCALED DOWN FORM ELEMENTS --- */
        .form-control, .form-select {
            border: 1px solid #e2e8f0; 
            border-radius: 8px; 
            height: 42px; 
            font-size: 0.9rem; 
            background: white;
            padding: 0.5rem 0.75rem;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }

        .input-group { 
            border-radius: 8px; 
            overflow: hidden; 
        }
        
        .input-group:focus-within { 
            border-color: transparent !important; 
            box-shadow: none !important; 
        }

        .input-group-text {
            background: #f8fafc; 
            border: 1px solid #e2e8f0;
            border-right: none;
            color: #64748b; 
            font-size: 0.9rem; 
            justify-content: center;
            padding: 0.5rem 0.75rem;
        }
        
        .input-group > .form-control { 
            border-left: none; 
        }
        
        .input-group > .form-control:focus { 
            border-color: var(--primary-color) !important; 
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1) !important; 
        }
        
        .form-label { 
            font-size: 0.7rem; 
            font-weight: 700; 
            text-transform: uppercase; 
            color: #94a3b8; 
            letter-spacing: 0.5px; 
            margin-bottom: 5px; 
            display: block; 
        }

        /* --- SCALED DOWN MODAL STYLING --- */
        .modal-content { 
            border: none; 
            border-radius: 14px; 
            box-shadow: 0 10px 25px rgba(0,0,0,0.1); 
            overflow: hidden; 
        }
        
        .modal-header-modern {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            padding: 1.25rem;
            border: none; 
            position: relative; 
            color: white;
        }
        
        .modal-header-modern h5 { 
            font-weight: 700; 
            font-size: 1.1rem; 
            margin: 0; 
        }
        
        .modal-header-modern p { 
            opacity: 0.85; 
            font-size: 0.8rem; 
            margin: 3px 0 0; 
        }
        
        .btn-close-white { 
            opacity: 0.8; 
            filter: brightness(0) invert(1);
            font-size: 0.75rem;
        }
        
        .modal-body { 
            padding: 1.25rem; 
        }
        
        .modal-footer { 
            border: none; 
            padding: 0 1.25rem 1.25rem; 
            justify-content: center; 
        }

        /* Scaled Down Button */
        .btn-modal-action { 
            background-color: var(--primary-color); 
            border: none; 
            font-weight: 600; 
            padding: 10px 24px; 
            border-radius: 8px; 
            transition: all 0.2s;
            box-shadow: 0 2px 8px rgba(79, 70, 229, 0.2);
            font-size: 0.9rem;
        }
        
        .btn-modal-action:hover { 
            background-color: var(--primary-hover); 
            transform: translateY(-1px);
        }

        /* Policy Options */
        .policy-option {
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 0.75rem;
            margin-bottom: 0.75rem;
            transition: all 0.2s ease;
            cursor: pointer;
        }
        
        .policy-option:hover {
            border-color: var(--primary-color);
            background: rgba(79, 70, 229, 0.02);
        }
        
        .policy-option.lock-option {
            border-color: #fecaca;
            background: #fef2f2;
        }
        
        .form-check-input {
            margin-top: 0.2rem;
        }
        
        .form-check-label {
            font-size: 0.9rem;
            font-weight: 600;
        }

        /* Switch styling */
        .form-switch .form-check-input {
            width: 3em;
            height: 1.5em;
            margin-top: 0.1em;
        }
        
        .form-switch .form-check-label {
            font-size: 0.9rem;
            font-weight: 600;
        }

        /* Alert Box */
        .alert-box {
            padding: 0.75rem;
            border-radius: 8px;
            margin: 0.75rem 0;
            font-size: 0.8rem;
            border-left: 3px solid;
        }
        
        .alert-box.info {
            background: #eff6ff;
            border-left-color: #3b82f6;
            color: #1e40af;
        }
        
        .alert-box.warning {
            background: #fffbeb;
            border-left-color: #f59e0b;
            color: #92400e;
        }
        
        .alert-box.success {
            background: #f0fdf4;
            border-left-color: #10b981;
            color: #065f46;
        }

        /* Small helper text */
        .small-help-text {
            font-size: 0.75rem;
            color: #64748b;
            display: block;
            margin-top: 4px;
        }
    </style>
</head>
<body>

<div id="sidebar-overlay"></div>
<div class="d-flex" id="wrapper">
    
    <?php include 'sidebar.php'; ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100 gap-3">
                <button class="btn btn-light d-lg-none rounded-circle shadow-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                
                <div>
                    <h5 class="fw-bold m-0 text-dark"><?= $page_title; ?></h5>
                    <p class="text-muted small m-0 d-none d-sm-block">Manage system-wide and subject-specific configurations</p>
                </div>

                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($teacher_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;"><?php echo ucfirst($role); ?></div>
                    </div>
                    <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px;">
                        <?php echo strtoupper(substr($teacher_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="d-flex justify-content-between align-items-end mb-4">
                <div>
                    <h2 class="fw-bold text-dark m-0">Settings Modules</h2>
                    <p class="text-muted small m-0">Select a module to configure its system parameters.</p>
                </div>
            </div>

            <?php if ($message && $message_type == 'danger'): ?>
                <div class="alert alert-danger py-2 small mb-4 rounded-2">
                    <i class="fas fa-info-circle me-2"></i> <?php echo $message; ?>
                </div>
            <?php endif; ?>

            <div class="row g-3">
                <div class="col-md-6 col-lg-4 col-xl-3">
                    <div class="clean-card clickable-card shadow-sm" data-bs-toggle="modal" data-bs-target="#configModal" data-module="attendance">
                        <div class="subject-top-row">
                            <span class="subject-code">MODULE 01</span>
                            <i class="fas fa-cogs text-muted"></i>
                        </div>
                        
                        <h4 class="subject-title">Attendance Policy</h4>
                        
                        <p class="subject-desc">
                            Define dynamic time windows for each subject to automatically classify student clock-ins as On-Time, Late, or Absent.
                        </p>
                        
                        <div class="card-actions">
                            <span class="small text-muted fw-bold">Active</span>
                            <button class="action-btn edit" title="Configure">
                                <i class="fas fa-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                </div>
                
                <div class="col-md-6 col-lg-4 col-xl-3">
                    <div class="clean-card clickable-card shadow-sm" data-bs-toggle="modal" data-bs-target="#gradeConfigModal" data-module="grading_policy">
                        <div class="subject-top-row">
                            <span class="subject-code">MODULE 02</span>
                            <i class="fas fa-graduation-cap text-muted"></i>
                        </div>
                        
                        <h4 class="subject-title">Grading Visibility</h4>
                        
                        <p class="subject-desc">
                            Control when students can see their running grades, and lock grades after final computation.
                        </p>
                        
                        <div class="card-actions">
                            <span class="small text-muted fw-bold">Active</span>
                            <button class="action-btn edit" title="Configure">
                                <i class="fas fa-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                </div>
                
                <div class="col-md-6 col-lg-4 col-xl-3">
                    <div class="clean-card clickable-card shadow-sm" data-bs-toggle="modal" data-bs-target="#gradeProjectionModal" data-module="grade_projection">
                        <div class="subject-top-row">
                            <span class="subject-code">MODULE 03</span>
                            <i class="fas fa-chart-line text-muted"></i>
                        </div>
                        
                        <h4 class="subject-title">Grade Projection</h4>
                        
                        <p class="subject-desc">
                            Enable or disable grade projection feature for your students. This allows them to simulate final grades.
                        </p>
                        
                        <div class="card-actions">
                            <span class="small text-muted fw-bold">Active</span>
                            <button class="action-btn edit" title="Configure">
                                <i class="fas fa-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="col-md-6 col-lg-4 col-xl-3">
                    <div class="clean-card clickable-card shadow-sm" data-bs-toggle="modal" data-bs-target="#photoConfigModal">
                        <div class="subject-top-row">
                            <span class="subject-code">MODULE 04</span>
                            <i class="fas fa-camera text-muted"></i>
                        </div>
                        
                        <h4 class="subject-title">Photo Security</h4>
                        
                        <p class="subject-desc">
                            Toggle whether students are allowed to change their profile pictures to lock Face ID integrity.
                        </p>
                        
                        <div class="card-actions">
                            <span class="small text-muted fw-bold">Active</span>
                            <button class="action-btn edit" title="Configure">
                                <i class="fas fa-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="col-md-6 col-lg-4 col-xl-3">
                    <div class="clean-card clickable-card shadow-sm" data-bs-toggle="modal" data-bs-target="#facialConfigModal">
                        <div class="subject-top-row">
                            <span class="subject-code">MODULE 05</span>
                            <i class="fas fa-id-badge text-muted"></i>
                        </div>
                        
                        <h4 class="subject-title">Facial Recognition</h4>
                        
                        <p class="subject-desc">
                            Enable or disable the system-wide facial recognition requirement for attendance clock-ins.
                        </p>
                        
                        <div class="card-actions">
                            <span class="small text-muted fw-bold">Active</span>
                            <button class="action-btn edit" title="Configure">
                                <i class="fas fa-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="col-md-6 col-lg-4 col-xl-3">
                    <div class="clean-card disabled shadow-sm">
                        <div class="subject-top-row">
                            <span class="subject-code">MODULE 06</span>
                            <i class="fas fa-location-dot text-muted"></i>
                        </div>
                        
                        <h4 class="subject-title">Geofence Settings</h4>
                        
                        <p class="subject-desc">
                            Configure geographical boundaries and radius checks for attendance verification.
                        </p>
                        
                        <div class="card-actions">
                            <span class="small text-muted fw-bold">Coming Soon</span>
                            <button class="action-btn" disabled title="Configure">
                                <i class="fas fa-lock"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="col-md-6 col-lg-4 col-xl-3">
                    <div class="clean-card disabled shadow-sm">
                        <div class="subject-top-row">
                            <span class="subject-code">MODULE 07</span>
                            <i class="fas fa-bell text-muted"></i>
                        </div>
                        
                        <h4 class="subject-title">Notifications</h4>
                        
                        <p class="subject-desc">
                            Configure email and push notification preferences for attendance alerts and grade updates.
                        </p>
                        
                        <div class="card-actions">
                            <span class="small text-muted fw-bold">Coming Soon</span>
                            <button class="action-btn" disabled title="Configure">
                                <i class="fas fa-lock"></i>
                            </button>
                        </div>
                    </div>
                </div>
                
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="configModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title"><i class="fas fa-cogs me-2"></i> Attendance Policy</h5>
                <p>Adjust attendance window policy for a course</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-2" data-bs-dismiss="modal"></button>
            </div>
            
            <form method="POST" action="teacher_attendance_config.php" id="configForm">
                <input type="hidden" name="subject_id" id="modal_subject_id" value="">
                <input type="hidden" name="save_rules" value="1">

                <div class="modal-body">
                    
                    <div class="mb-3">
                        <label class="form-label">SELECT SUBJECT</label>
                        <div class="input-group select-group shadow-sm">
                            <span class="input-group-text"><i class="fas fa-book-open"></i></span>
                            <select class="form-select" id="modal_subject_selector">
                                <option value="" disabled selected>-- Choose a Subject --</option>
                                <?php foreach ($subjects as $sub): ?>
                                    <option 
                                        value="<?php echo $sub['id']; ?>" 
                                        data-code="<?php echo htmlspecialchars($sub['subject_code']); ?>"
                                        data-name="<?php echo htmlspecialchars($sub['subject_name']); ?>"
                                        data-early="<?php echo $sub['early_min_before'] ?? DEFAULT_EARLY_MIN; ?>"
                                        data-late="<?php echo $sub['late_start_min_after'] ?? DEFAULT_LATE_START_MIN; ?>"
                                        data-absent="<?php echo $sub['absent_min_after'] ?? DEFAULT_ABSENT_MIN; ?>"
                                    >
                                        <?php echo htmlspecialchars($sub['subject_code'] . ' - ' . $sub['subject_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div id="configDetailsSection" style="display: none;">
                        <h5 class="fw-bold text-dark mb-3 border-bottom pb-2" id="modalSubjectTitle"></h5>

                        <h6 class="fw-bold text-primary mb-2"><i class="fas fa-clock me-1"></i> Current Policy</h6>
                        <div class="row g-2 mb-3">
                            <div class="col-md-4">
                                <div class="rule-item">
                                    <div class="rule-item-title">On-Time Starts</div>
                                    <div class="rule-item-value text-success" id="display_early_min">--</div>
                                    <div class="rule-item-unit">minutes before</div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="rule-item">
                                    <div class="rule-item-title">Late Window</div>
                                    <div class="rule-item-value text-warning" id="display_late_start_min">--</div>
                                    <div class="rule-item-unit">minutes after</div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="rule-item">
                                    <div class="rule-item-title">Absent Cutoff</div>
                                    <div class="rule-item-value text-danger" id="display_absent_min">--</div>
                                    <div class="rule-item-unit">minutes after</div>
                                </div>
                            </div>
                        </div>

                        <div class="alert-box info mb-3">
                            <i class="fas fa-pencil-alt me-1"></i> Modify settings below
                        </div>

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="early_min_before" class="form-label">On-Time Start</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="far fa-clock"></i></span>
                                    <input type="number" 
                                        class="form-control" 
                                        id="modal_early_min_before" 
                                        name="early_min_before" 
                                        min="0" 
                                        required
                                        placeholder="10">
                                </div>
                                <span class="small-help-text">Minutes before start</span>
                            </div>

                            <div class="col-md-4">
                                <label for="late_start_min_after" class="form-label">Late Window</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-hourglass-start"></i></span>
                                    <input type="number" 
                                        class="form-control" 
                                        id="modal_late_start_min_after" 
                                        name="late_start_min_after" 
                                        min="1" 
                                        required
                                        placeholder="15">
                                </div>
                                <span class="small-help-text">Marked Late after</span>
                            </div>

                            <div class="col-md-4">
                                <label for="absent_min_after" class="form-label">Absent Cutoff</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-ban"></i></span>
                                    <input type="number" 
                                        class="form-control" 
                                        id="modal_absent_min_after" 
                                        name="absent_min_after" 
                                        required
                                        placeholder="60">
                                </div>
                                <span class="small-help-text" id="modal_absent_cutoff_hint">Marked Absent after</span>
                            </div>
                        </div>

                        <div class="alert-box warning mt-3">
                            <i class="fas fa-lightbulb me-1"></i> Absent Cutoff must be greater than Late Window
                        </div>
                    </div>
                    
                </div>
                <div class="modal-footer" id="configModalFooter" style="display: none;">
                    <button type="submit" class="btn btn-primary btn-modal-action">
                        <i class="fas fa-save me-2"></i> Save Policy
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="gradeConfigModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title"><i class="fas fa-graduation-cap me-2"></i> Grade Visibility</h5>
                <p>Configure when students can view grades</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-2" data-bs-dismiss="modal"></button>
            </div>
            
            <form method="POST" action="teacher_attendance_config.php" id="gradeConfigForm">
                <input type="hidden" name="grade_subject_id" id="modal_grade_subject_id" value="">
                <input type="hidden" name="save_grade_policy" value="1">

                <div class="modal-body">
                    
                    <div class="mb-3">
                        <label class="form-label">SELECT SUBJECT</label>
                        <div class="input-group select-group shadow-sm">
                            <span class="input-group-text"><i class="fas fa-book-open"></i></span>
                            <select class="form-select" id="modal_grade_subject_selector">
                                <option value="" disabled selected>-- Choose a Subject --</option>
                                <?php foreach ($subjects as $sub): ?>
                                    <option 
                                        value="<?php echo $sub['id']; ?>" 
                                        data-code="<?php echo htmlspecialchars($sub['subject_code']); ?>"
                                        data-name="<?php echo htmlspecialchars($sub['subject_name']); ?>"
                                        data-policy="<?php echo $sub['grade_visibility_policy']; ?>"
                                    >
                                        <?php echo htmlspecialchars($sub['subject_code'] . ' - ' . $sub['subject_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div id="gradeConfigDetailsSection" style="display: none;">
                            <h5 class="fw-bold text-dark mb-3 border-bottom pb-2" id="modalGradeSubjectTitle"></h5>

                            <h6 class="fw-bold text-primary mb-2"><i class="fas fa-eye me-1"></i> Visibility Option</h6>
                            
                            <div class="mb-3">
                                <div class="policy-option" onclick="selectPolicyOption('show')">
                                    <input class="form-check-input" type="radio" name="grade_policy" id="policy_show" value="show" required>
                                    <label class="form-check-label fw-bold ms-2" for="policy_show">
                                        Show running grades (Default)
                                    </label>
                                    <p class="small text-muted mb-0 mt-1">Students see grades immediately</p>
                                </div>
                                
                                <div class="policy-option" onclick="selectPolicyOption('hide')">
                                    <input class="form-check-input" type="radio" name="grade_policy" id="policy_hide" value="hide" required>
                                    <label class="form-check-label fw-bold ms-2" for="policy_hide">
                                        Hide until published
                                    </label>
                                    <p class="small text-muted mb-0 mt-1">Students can't see until published</p>
                                </div>
                                
                                <div class="policy-option lock-option" onclick="selectPolicyOption('lock')">
                                    <input class="form-check-input" type="radio" name="grade_policy" id="policy_lock" value="lock" required>
                                    <label class="form-check-label fw-bold ms-2" for="policy_lock">
                                        Lock after finalization
                                    </label>
                                    <p class="small mb-0 mt-1 text-danger"><i class="fas fa-exclamation-triangle me-1"></i> No further edits allowed</p>
                                </div>
                            </div>
                            
                            <div class="alert-box warning">
                                <i class="fas fa-exclamation-triangle me-1"></i> Locking prevents all future editing
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer" id="gradeConfigModalFooter" style="display: none;">
                        <button type="submit" class="btn btn-primary btn-modal-action">
                            <i class="fas fa-save me-2"></i> Save Policy
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<div class="modal fade" id="gradeProjectionModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title"><i class="fas fa-chart-line me-2"></i> Grade Projection</h5>
                <p>Enable or disable grade projection for your students</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-2" data-bs-dismiss="modal"></button>
            </div>
            
            <form method="POST" action="teacher_attendance_config.php" id="gradeProjectionForm">
                <input type="hidden" name="projection_subject_id" id="modal_projection_subject_id" value="">
                <input type="hidden" name="save_grade_projection" value="1">

                <div class="modal-body">
                    
                    <div class="mb-3">
                        <label class="form-label">SELECT SUBJECT</label>
                        <div class="input-group select-group shadow-sm">
                            <span class="input-group-text"><i class="fas fa-book-open"></i></span>
                            <select class="form-select" id="modal_projection_subject_selector">
                                <option value="" disabled selected>-- Choose a Subject --</option>
                                <?php foreach ($subjects as $sub): ?>
                                    <option 
                                        value="<?php echo $sub['id']; ?>" 
                                        data-code="<?php echo htmlspecialchars($sub['subject_code']); ?>"
                                        data-name="<?php echo htmlspecialchars($sub['subject_name']); ?>"
                                        data-projection="<?php echo $sub['enable_grade_projection']; ?>"
                                    >
                                        <?php echo htmlspecialchars($sub['subject_code'] . ' - ' . $sub['subject_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div id="projectionConfigDetailsSection" style="display: none;">
                        <h5 class="fw-bold text-dark mb-3 border-bottom pb-2" id="modalProjectionSubjectTitle"></h5>

                        <div class="alert-box info mb-3">
                            <i class="fas fa-info-circle me-2"></i> 
                            <strong>Note:</strong> System-wide grade projection must be enabled by admin first. This setting controls projection for your specific subject only.
                        </div>

                        <h6 class="fw-bold text-primary mb-3"><i class="fas fa-toggle-on me-1"></i> Grade Projection Status</h6>
                        
                        <div class="mb-4">
                            <div class="d-flex align-items-center justify-content-between p-3 border rounded-2 bg-light">
                                <div>
                                    <h6 class="fw-bold mb-1" id="projectionStatusText">Status: Enabled</h6>
                                    <p class="small text-muted mb-0" id="projectionStatusDesc">
                                        Students can simulate their final grades based on current scores
                                    </p>
                                </div>
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" role="switch" 
                                           id="modal_enable_grade_projection" name="enable_grade_projection" value="1">
                                </div>
                            </div>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="text-center p-3 border rounded-2 bg-white">
                                    <i class="fas fa-check-circle text-success fa-2x mb-2"></i>
                                    <h6 class="fw-bold mb-1">When Enabled</h6>
                                    <p class="small text-muted mb-0">
                                        Students can use grade projection tool to estimate final grades
                                    </p>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-center p-3 border rounded-2 bg-white">
                                    <i class="fas fa-times-circle text-danger fa-2x mb-2"></i>
                                    <h6 class="fw-bold mb-1">When Disabled</h6>
                                    <p class="small text-muted mb-0">
                                        Grade projection feature will be hidden from students
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div class="alert-box success mt-3">
                            <i class="fas fa-lightbulb me-1"></i> 
                            This setting only affects your students in this specific subject. Admin controls system-wide settings.
                        </div>
                    </div>
                    
                </div>
                <div class="modal-footer" id="projectionModalFooter" style="display: none;">
                    <button type="submit" class="btn btn-primary btn-modal-action">
                        <i class="fas fa-save me-2"></i> Save Setting
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="photoConfigModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title"><i class="fas fa-camera me-2"></i> Photo Security</h5>
                <p>Lock or unlock profile picture updates globally</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-2" data-bs-dismiss="modal"></button>
            </div>
            
            <form method="POST" action="teacher_attendance_config.php">
                <input type="hidden" name="save_photo_policy" value="1">

                <div class="modal-body">
                    <div class="alert-box info mb-3">
                        <i class="fas fa-info-circle me-2"></i> 
                        <strong>Note:</strong> Disabling this will prevent all students from changing their profile picture. This is highly recommended to maintain Face ID integrity for attendance.
                    </div>

                    <h6 class="fw-bold text-primary mb-3"><i class="fas fa-toggle-on me-1"></i> Photo Update Policy</h6>
                    
                    <div class="mb-4">
                        <div class="d-flex align-items-center justify-content-between p-3 border rounded-2 bg-light">
                            <div>
                                <h6 class="fw-bold mb-1 <?php echo $allow_photo_update ? 'text-success' : 'text-danger'; ?>" id="photoStatusText">
                                    Status: <?php echo $allow_photo_update ? 'Unlocked' : 'Locked'; ?>
                                </h6>
                                <p class="small text-muted mb-0" id="photoStatusDesc">
                                    <?php echo $allow_photo_update ? 'Students can update their profile pictures.' : 'Profile picture updates are disabled.'; ?>
                                </p>
                            </div>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" role="switch" 
                                       id="modal_allow_profile_pic_update" name="allow_profile_pic_update" value="1" <?php echo $allow_photo_update ? 'checked' : ''; ?>>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary btn-modal-action">
                        <i class="fas fa-save me-2"></i> Save Setting
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="facialConfigModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title"><i class="fas fa-id-badge me-2"></i> Facial Recognition</h5>
                <p>Toggle facial recognition for attendance</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-2" data-bs-dismiss="modal"></button>
            </div>
            
            <form method="POST" action="teacher_attendance_config.php">
                <input type="hidden" name="save_facial_recognition" value="1">

                <div class="modal-body">
                    <div class="alert-box info mb-3">
                        <i class="fas fa-info-circle me-2"></i> 
                        <strong>Note:</strong> Disabling this will allow students to clock in without facial verification. 
                    </div>

                    <h6 class="fw-bold text-primary mb-3"><i class="fas fa-toggle-on me-1"></i> Facial Verification Policy</h6>
                    
                    <div class="mb-4">
                        <div class="d-flex align-items-center justify-content-between p-3 border rounded-2 bg-light">
                            <div>
                                <h6 class="fw-bold mb-1 <?php echo $facial_recognition_enabled ? 'text-success' : 'text-danger'; ?>" id="facialStatusText">
                                    Status: <?php echo $facial_recognition_enabled ? 'Enabled' : 'Disabled'; ?>
                                </h6>
                                <p class="small text-muted mb-0" id="facialStatusDesc">
                                    <?php echo $facial_recognition_enabled ? 'Facial recognition is required for attendance.' : 'Facial recognition is bypassed.'; ?>
                                </p>
                            </div>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" role="switch" 
                                       id="modal_facial_recognition_enabled" name="facial_recognition_enabled" value="1" <?php echo $facial_recognition_enabled ? 'checked' : ''; ?>>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary btn-modal-action">
                        <i class="fas fa-save me-2"></i> Save Setting
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        // Data passed from PHP to JavaScript
        const allSubjectsData = <?php echo $all_subjects_data_json; ?>;

        // SIDEBAR TOGGLE
        const toggleButton = document.getElementById("menu-toggle");
        const sidebar = document.getElementById("sidebar-wrapper");
        const overlay = document.getElementById("sidebar-overlay");
        if(toggleButton){
            toggleButton.onclick = function () { 
                sidebar.classList.toggle("toggled"); 
                overlay.classList.toggle("active"); 
            };
            overlay.onclick = function () { 
                sidebar.classList.remove("toggled"); 
                overlay.classList.remove("active"); 
            };
        }

        // ALERTS
        <?php if (isset($_GET['type']) && $_GET['type'] == 'success'): ?>
            Swal.fire({ 
                icon: 'success', 
                title: 'Success', 
                text: 'Settings successfully saved!', 
                toast: true, 
                position: 'top-end', 
                showConfirmButton: false, 
                timer: 3000
            });
        <?php elseif (isset($_GET['type']) && $_GET['type'] == 'danger'): ?>
            Swal.fire({ 
                icon: 'error', 
                title: 'Error', 
                text: '<?php echo $message; ?>',
                confirmButtonColor: '#4f46e5'
            });
        <?php endif; ?>

        // Policy Selection Helper
        function selectPolicyOption(value) {
            document.querySelectorAll('.policy-option').forEach(opt => {
                opt.classList.remove('selected');
            });
            
            const option = document.querySelector(`.policy-option[onclick*="${value}"]`);
            if (option) {
                option.classList.add('selected');
                document.querySelector(`#policy_${value}`).checked = true;
            }
        }

        // MODAL LOGIC AND VALIDATION
        document.addEventListener('DOMContentLoaded', () => {
            
            // --- Shared Utilities ---
            // Function to find subject data by ID
            function getSubjectData(id) {
                return allSubjectsData.find(sub => sub.id == String(id));
            }

            // --- ATTENDANCE MODAL LOGIC (MODULE 01) ---
            const configModal = document.getElementById('configModal');
            const subjectSelector = document.getElementById('modal_subject_selector');
            const configDetailsSection = document.getElementById('configDetailsSection');
            const modalSubjectTitle = document.getElementById('modalSubjectTitle');
            const modalFooter = document.getElementById('configModalFooter');
            
            const lateStartInput = document.getElementById('modal_late_start_min_after');
            const absentCutoffInput = document.getElementById('modal_absent_min_after');
            const absentCutoffHint = document.getElementById('modal_absent_cutoff_hint');
            const form = document.getElementById('configForm');

            const displayEarlyMin = document.getElementById('display_early_min');
            const displayLateStartMin = document.getElementById('display_late_start_min');
            const displayAbsentMin = document.getElementById('display_absent_min');

            const updateAbsentMinConstraint = () => {
                if (!lateStartInput || !absentCutoffInput) return;

                const lateStartValue = parseInt(lateStartInput.value) || 0;
                const minAbsent = lateStartValue + 1;
                
                absentCutoffInput.min = minAbsent;
                
                if (absentCutoffHint) {
                     absentCutoffHint.innerHTML = `Marked Absent after (Must be ≥ ${minAbsent})`;
                }
                
                if (parseInt(absentCutoffInput.value) < minAbsent) {
                     absentCutoffInput.value = minAbsent;
                }
            };

            if (configModal) {
                configModal.addEventListener('show.bs.modal', function (event) {
                    subjectSelector.value = "";
                    configDetailsSection.style.display = 'none';
                    modalFooter.style.display = 'none';
                });
            }
            
            if (subjectSelector) {
                subjectSelector.addEventListener('change', function() {
                    const selectedId = this.value;
                    if (!selectedId) {
                        configDetailsSection.style.display = 'none';
                        modalFooter.style.display = 'none';
                        return;
                    }
                    
                    const data = getSubjectData(selectedId);
                    if (data) {
                        document.getElementById('modal_subject_id').value = data.id;
                        modalSubjectTitle.textContent = data.subject_code + ' - ' + data.subject_name;

                        const selectedOption = subjectSelector.querySelector(`option[value="${selectedId}"]`);
                        document.getElementById('modal_early_min_before').value = selectedOption.dataset.early;
                        document.getElementById('modal_late_start_min_after').value = selectedOption.dataset.late;
                        document.getElementById('modal_absent_min_after').value = selectedOption.dataset.absent;
                        
                        displayEarlyMin.textContent = selectedOption.dataset.early;
                        displayLateStartMin.textContent = selectedOption.dataset.late;
                        displayAbsentMin.textContent = selectedOption.dataset.absent;

                        configDetailsSection.style.display = 'block';
                        modalFooter.style.display = 'flex';
                        
                        updateAbsentMinConstraint();
                    }
                });
            }
            
            if (lateStartInput) {
                lateStartInput.addEventListener('input', updateAbsentMinConstraint);
            }

            if (form) {
                form.addEventListener('submit', function(e) {
                    const subjectId = document.getElementById('modal_subject_id').value;
                    const lateStartVal = parseInt(lateStartInput.value);
                    const absentCutoffVal = parseInt(absentCutoffInput.value);

                    if (!subjectId) {
                        e.preventDefault();
                        Swal.fire({ 
                            icon: 'warning', 
                            title: 'Selection Required', 
                            text: 'Please select a subject from the dropdown before saving.',
                            confirmButtonColor: '#4f46e5'
                        });
                        subjectSelector.focus();
                        return;
                    }
                    
                    if (absentCutoffVal <= lateStartVal) {
                        e.preventDefault();
                        Swal.fire({
                            icon: 'warning',
                            title: 'Invalid Rules',
                            text: 'The Auto-Absent Cutoff must be greater than the Late Window Start.',
                            confirmButtonColor: '#4f46e5'
                        });
                        absentCutoffInput.focus();
                        return;
                    }
                    
                    form.action = 'teacher_attendance_config.php?subject_id=' + subjectId;
                });
            }

            // --- GRADING POLICY MODAL LOGIC (MODULE 02) ---
            const gradeConfigModal = document.getElementById('gradeConfigModal');
            const gradeSubjectSelector = document.getElementById('modal_grade_subject_selector');
            const gradeConfigDetailsSection = document.getElementById('gradeConfigDetailsSection');
            const modalGradeSubjectTitle = document.getElementById('modalGradeSubjectTitle');
            const gradeModalFooter = document.getElementById('gradeConfigModalFooter');
            const radioPolicies = document.querySelectorAll('input[name="grade_policy"]');

            if (gradeSubjectSelector) {
                gradeSubjectSelector.addEventListener('change', function() {
                    const selectedId = this.value;
                    if (!selectedId) {
                        gradeConfigDetailsSection.style.display = 'none';
                        gradeModalFooter.style.display = 'none';
                        return;
                    }
                    
                    const data = getSubjectData(selectedId);
                    const policy = data.grade_visibility_policy;

                    if (data) {
                        document.getElementById('modal_grade_subject_id').value = data.id;
                        modalGradeSubjectTitle.textContent = data.subject_code + ' - ' + data.subject_name;

                        radioPolicies.forEach(radio => {
                            if (radio.value === policy) {
                                radio.checked = true;
                                selectPolicyOption(policy);
                            }
                        });

                        gradeConfigDetailsSection.style.display = 'block';
                        gradeModalFooter.style.display = 'flex';
                    }
                });
            }

            const gradeForm = document.getElementById('gradeConfigForm');
            if (gradeForm) {
                gradeForm.addEventListener('submit', function(e) {
                    const selectedPolicy = document.querySelector('input[name="grade_policy"]:checked');
                    
                    if (selectedPolicy && selectedPolicy.value === 'lock') {
                        e.preventDefault();
                        Swal.fire({
                            title: 'Lock Grades?',
                            text: "Locking prevents all future edits for this subject. This action is irreversible.",
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonColor: '#dc2626',
                            cancelButtonColor: '#6c757d',
                            confirmButtonText: 'Lock Grades',
                            cancelButtonText: 'Cancel',
                            reverseButtons: true
                        }).then((result) => {
                            if (result.isConfirmed) {
                                gradeForm.submit();
                            }
                        });
                    }
                });
            }

            // --- GRADE PROJECTION MODAL LOGIC (MODULE 03) ---
            const projectionModal = document.getElementById('gradeProjectionModal');
            const projectionSubjectSelector = document.getElementById('modal_projection_subject_selector');
            const projectionConfigDetailsSection = document.getElementById('projectionConfigDetailsSection');
            const modalProjectionSubjectTitle = document.getElementById('modalProjectionSubjectTitle');
            const projectionModalFooter = document.getElementById('projectionModalFooter');
            const projectionSwitch = document.getElementById('modal_enable_grade_projection');
            const projectionStatusText = document.getElementById('projectionStatusText');
            const projectionStatusDesc = document.getElementById('projectionStatusDesc');
            const projectionForm = document.getElementById('gradeProjectionForm');

            if (projectionModal) {
                projectionModal.addEventListener('show.bs.modal', function (event) {
                    projectionSubjectSelector.value = "";
                    projectionConfigDetailsSection.style.display = 'none';
                    projectionModalFooter.style.display = 'none';
                });
            }

            if (projectionSubjectSelector) {
                projectionSubjectSelector.addEventListener('change', function() {
                    const selectedId = this.value;
                    if (!selectedId) {
                        projectionConfigDetailsSection.style.display = 'none';
                        projectionModalFooter.style.display = 'none';
                        return;
                    }
                    
                    const data = getSubjectData(selectedId);
                    if (data) {
                        document.getElementById('modal_projection_subject_id').value = data.id;
                        modalProjectionSubjectTitle.textContent = data.subject_code + ' - ' + data.subject_name;

                        const selectedOption = projectionSubjectSelector.querySelector(`option[value="${selectedId}"]`);
                        const projectionEnabled = parseInt(selectedOption.dataset.projection) === 1;

                        if (projectionSwitch) {
                            projectionSwitch.checked = projectionEnabled;
                            
                            if (projectionEnabled) {
                                projectionStatusText.textContent = "Status: Enabled";
                                projectionStatusText.className = "fw-bold mb-1 text-success";
                                projectionStatusDesc.textContent = "Students can simulate their final grades based on current scores";
                            } else {
                                projectionStatusText.textContent = "Status: Disabled";
                                projectionStatusText.className = "fw-bold mb-1 text-danger";
                                projectionStatusDesc.textContent = "Grade projection feature is hidden from students";
                            }
                        }

                        projectionConfigDetailsSection.style.display = 'block';
                        projectionModalFooter.style.display = 'flex';
                    }
                });
            }

            if (projectionSwitch) {
                projectionSwitch.addEventListener('change', function() {
                    if (this.checked) {
                        projectionStatusText.textContent = "Status: Enabled";
                        projectionStatusText.className = "fw-bold mb-1 text-success";
                        projectionStatusDesc.textContent = "Students can simulate their final grades based on current scores";
                    } else {
                        projectionStatusText.textContent = "Status: Disabled";
                        projectionStatusText.className = "fw-bold mb-1 text-danger";
                        projectionStatusDesc.textContent = "Grade projection feature is hidden from students";
                    }
                });
            }

            if (projectionForm) {
                projectionForm.addEventListener('submit', function(e) {
                    const subjectId = document.getElementById('modal_projection_subject_id').value;
                    
                    if (!subjectId) {
                        e.preventDefault();
                        Swal.fire({ 
                            icon: 'warning', 
                            title: 'Selection Required', 
                            text: 'Please select a subject from the dropdown before saving.',
                            confirmButtonColor: '#4f46e5'
                        });
                        projectionSubjectSelector.focus();
                        return;
                    }
                    
                    const isEnabled = projectionSwitch.checked;
                    if (!isEnabled) {
                        e.preventDefault();
                        Swal.fire({
                            title: 'Disable Grade Projection?',
                            text: "Students will no longer be able to use the grade projection feature for this subject.",
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonColor: '#dc2626',
                            cancelButtonColor: '#6c757d',
                            confirmButtonText: 'Disable Feature',
                            cancelButtonText: 'Keep Enabled',
                            reverseButtons: true
                        }).then((result) => {
                            if (result.isConfirmed) {
                                projectionForm.submit();
                            }
                        });
                    }
                });
            }

            // --- PHOTO SECURITY MODAL LOGIC (MODULE 04) ---
            const photoSwitch = document.getElementById('modal_allow_profile_pic_update');
            const photoStatusText = document.getElementById('photoStatusText');
            const photoStatusDesc = document.getElementById('photoStatusDesc');

            if (photoSwitch) {
                photoSwitch.addEventListener('change', function() {
                    if (this.checked) {
                        photoStatusText.textContent = "Status: Unlocked";
                        photoStatusText.className = "fw-bold mb-1 text-success";
                        photoStatusDesc.textContent = "Students can update their profile pictures.";
                    } else {
                        photoStatusText.textContent = "Status: Locked";
                        photoStatusText.className = "fw-bold mb-1 text-danger";
                        photoStatusDesc.textContent = "Profile picture updates are disabled.";
                    }
                });
            }

            // --- FACIAL RECOGNITION MODAL LOGIC (MODULE 05) ---
            const facialSwitch = document.getElementById('modal_facial_recognition_enabled');
            const facialStatusText = document.getElementById('facialStatusText');
            const facialStatusDesc = document.getElementById('facialStatusDesc');

            if (facialSwitch) {
                facialSwitch.addEventListener('change', function() {
                    if (this.checked) {
                        facialStatusText.textContent = "Status: Enabled";
                        facialStatusText.className = "fw-bold mb-1 text-success";
                        facialStatusDesc.textContent = "Facial recognition is required for attendance.";
                    } else {
                        facialStatusText.textContent = "Status: Disabled";
                        facialStatusText.className = "fw-bold mb-1 text-danger";
                        facialStatusDesc.textContent = "Facial recognition is bypassed.";
                    }
                });
            }
        });
    </script>
</body>
</html>
<?php $conn->close(); ?>