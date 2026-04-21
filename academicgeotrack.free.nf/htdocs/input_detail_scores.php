<?php
// input_detail_scores.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once 'connection_db.php'; 
if (!isset($conn) && isset($GLOBALS['conn'])) $conn = $GLOBALS['conn'];

// --- SET TIMEZONE ---
date_default_timezone_set('Asia/Manila');
$conn->query("SET time_zone = '+08:00'");

// --- AUTHENTICATION ---
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];
$user_name = $_SESSION['full_name'];

// Default Generic Avatar URL
$default_avatar = 'https://i.ibb.co/4pDNDk1/default-avatar.png';

// --- 1. FETCH DYNAMIC COLORS FROM DB ---
$theme_colors = [
    'primary_color' => '#b51a00',
    'secondary_color' => '#ebb800',
    'text_color' => '#333333'
];

try {
    $color_sql = "SELECT setting_key, setting_value FROM login_customization WHERE is_active = 1";
    $c_result = $conn->query($color_sql);
    if ($c_result) {
        while ($row = $c_result->fetch_assoc()) {
            if (array_key_exists($row['setting_key'], $theme_colors) || isset($row['setting_key'])) {
                $theme_colors[$row['setting_key']] = $row['setting_value'];
            }
        }
    }
} catch (Exception $e) {
    // Keep defaults
}

function hex2rgb($hex) {
    $hex = str_replace("#", "", $hex);
    if(strlen($hex) == 3) {
        $r = hexdec(substr($hex,0,1).substr($hex,0,1));
        $g = hexdec(substr($hex,1,1).substr($hex,1,1));
        $b = hexdec(substr($hex,2,1).substr($hex,2,1));
    } else {
        $r = hexdec(substr($hex,0,2));
        $g = hexdec(substr($hex,2,2));
        $b = hexdec(substr($hex,4,2));
    }
    return "$r, $g, $b";
}

$primary_rgb = hex2rgb($theme_colors['primary_color']);
$secondary_rgb = hex2rgb($theme_colors['secondary_color']);

// --- GRADING SCALE ---
$ched_scale = [
    ['min' => 97.00, 'max' => 100.00, 'equiv' => 1.0, 'desc' => 'Excellent'],
    ['min' => 94.00, 'max' => 96.99, 'equiv' => 1.25, 'desc' => 'Very Good'],
    ['min' => 91.00, 'max' => 93.99, 'equiv' => 1.5, 'desc' => 'Very Good'],
    ['min' => 88.00, 'max' => 90.99, 'equiv' => 1.75, 'desc' => 'Good'],
    ['min' => 85.00, 'max' => 87.99, 'equiv' => 2.0, 'desc' => 'Good'],
    ['min' => 82.00, 'max' => 84.99, 'equiv' => 2.25, 'desc' => 'Satisfactory'],
    ['min' => 79.00, 'max' => 81.99, 'equiv' => 2.5, 'desc' => 'Satisfactory'],
    ['min' => 76.00, 'max' => 78.99, 'equiv' => 2.75, 'desc' => 'Passing'],
    ['min' => 75.00, 'max' => 75.99, 'equiv' => 3.0, 'desc' => 'Passing'],
    ['min' => 0.00, 'max' => 74.99, 'equiv' => 5.0, 'desc' => 'Failing'],
];

function generateAttendanceCounts($conn, $subject_id, $section_id, $start_date, $end_date) {
    $results = [];
    $sql_sessions = "SELECT DISTINCT attendance_date FROM attendance_records 
                     WHERE subject_id = ? AND section_id = ? AND attendance_date BETWEEN ? AND ? ORDER BY attendance_date";
    $stmt_sessions = $conn->prepare($sql_sessions);
    $stmt_sessions->bind_param("iiss", $subject_id, $section_id, $start_date, $end_date);
    $stmt_sessions->execute();
    $sessions_res = $stmt_sessions->get_result();
    $sessions = [];
    while($row = $sessions_res->fetch_column()) $sessions[] = $row;

    $total_sessions = count($sessions);
    if ($total_sessions === 0) return ['total_sessions' => 0];

    $in_placeholders = implode(',', array_fill(0, count($sessions), '?'));
    // Only count present records for enrolled students
    $sql_counts = "SELECT ar.student_id, COUNT(ar.id) as present_count 
                   FROM attendance_records ar
                   JOIN enrollments e ON ar.student_id = e.student_id AND ar.subject_id = e.subject_id
                   WHERE ar.subject_id = ? AND ar.section_id = ? AND ar.status = 'Present'
                   AND ar.attendance_date IN ($in_placeholders) 
                   AND e.status = 'Enrolled'
                   GROUP BY ar.student_id";
    
    $stmt_counts = $conn->prepare($sql_counts);
    $types = "ii" . str_repeat("s", count($sessions));
    $stmt_counts->bind_param($types, $subject_id, $section_id, ...$sessions);
    $stmt_counts->execute();
    $res_counts = $stmt_counts->get_result();
    
    while($row = $res_counts->fetch_assoc()){
        $results[(int)$row['student_id']] = (int)$row['present_count'];
    }
    
    // Ensure we only initialize result keys for ENROLLED students
    $enroll_sql = "SELECT student_id FROM enrollments WHERE subject_id=? AND section_id=? AND status = 'Enrolled'";
    $e_stmt = $conn->prepare($enroll_sql);
    $e_stmt->bind_param("ii", $subject_id, $section_id);
    $e_stmt->execute();
    $e_res = $e_stmt->get_result();
    while($r = $e_res->fetch_assoc()){
        if(!isset($results[(int)$r['student_id']])) $results[(int)$r['student_id']] = 0;
    }
    
    $results['total_sessions'] = $total_sessions;
    return $results;
}

// --- FILTER INPUTS ---
$subject_id = $_POST['subject_id'] ?? $_GET['subject_id'] ?? '';
$period_id = $_POST['period_id'] ?? $_GET['period_id'] ?? '';
$component_id = $_POST['component_id'] ?? $_GET['component_id'] ?? '';
$section_id = $_POST['section_id'] ?? $_GET['section_id'] ?? '';

// --- CHECK GRADE LOCK STATUS ---
$is_grade_locked = false;
$subject_policy = '';
$current_subject_name = '';
$current_section_name = '';

if ($subject_id) {
    $policy_sql = "SELECT grade_visibility_policy, subject_name FROM subjects WHERE id = ?";
    $stmt_policy = $conn->prepare($policy_sql);
    $stmt_policy->bind_param("i", $subject_id);
    $stmt_policy->execute();
    $policy_res = $stmt_policy->get_result()->fetch_assoc();
    $subject_policy = $policy_res['grade_visibility_policy'] ?? '';
    $current_subject_name = $policy_res['subject_name'] ?? '';
    
    if ($subject_policy === 'lock') {
        $is_grade_locked = true;
    }
}
if ($section_id) {
    $sec_sql = "SELECT section_name FROM sections WHERE id = ?";
    $stmt_sec = $conn->prepare($sec_sql);
    $stmt_sec->bind_param("i", $section_id);
    $stmt_sec->execute();
    $current_section_name = $stmt_sec->get_result()->fetch_assoc()['section_name'] ?? '';
}

// --- HANDLE POST REQUESTS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $subject_id && $period_id && $component_id && $section_id) {
    
    if ($is_grade_locked) {
        $_SESSION['swal_msg'] = "Error: Cannot save scores. Grades for this subject are permanently locked.";
        $_SESSION['swal_type'] = "error";
        header("Location: " . $_SERVER['REQUEST_URI']);
        exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'generate_attendance') {
        $start = $_POST['start_date'];
        $end = $_POST['end_date'];
        try {
            $data = generateAttendanceCounts($conn, $subject_id, $section_id, $start, $end);
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'data' => $data]);
        } catch (Exception $e) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // Read from the bundled JSON payload to bypass max_input_vars limit
    if (isset($_POST['json_data'])) {
        $parsed = json_decode($_POST['json_data'], true);
        $item_names = $parsed['item_name'] ?? [];
        $item_totals = $parsed['item_total'] ?? [];
        $scores_input = $parsed['scores'] ?? [];
        $include_flags = $parsed['include_in_computation'] ?? [];
    } else {
        // Fallback
        $item_names = $_POST['item_name'] ?? [];
        $item_totals = $_POST['item_total'] ?? [];
        $scores_input = $_POST['scores'] ?? [];
        $include_flags = $_POST['include_in_computation'] ?? [];
    }

    $conn->begin_transaction();
    try {
        $old_items_stmt = $conn->prepare("SELECT item_index FROM score_items WHERE component_id=? AND section_id=?");
        $old_items_stmt->bind_param("ii", $component_id, $section_id);
        $old_items_stmt->execute();
        $old_res = $old_items_stmt->get_result();
        $existing_indices = [];
        while($r = $old_res->fetch_assoc()) $existing_indices[] = $r['item_index'];

        $submitted_indices = array_map('intval', array_keys($item_totals));
        $to_delete = array_diff($existing_indices, $submitted_indices);

        if (!empty($to_delete)) {
            $del_in = implode(',', $to_delete);
            $conn->query("DELETE FROM score_items WHERE component_id=$component_id AND section_id=$section_id AND item_index IN ($del_in)");
        }

        $upsert_item = $conn->prepare("INSERT INTO score_items (component_id, item_index, section_id, item_name, total) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE item_name=VALUES(item_name), total=VALUES(total)");
        foreach ($submitted_indices as $idx) {
            $name = trim($item_names[$idx] ?? "Item $idx");
            $tot = (float)($item_totals[$idx] ?? 0);
            $upsert_item->bind_param("iiisd", $component_id, $idx, $section_id, $name, $tot);
            $upsert_item->execute();
        }

        $totals_check = $conn->query("SELECT item_index, total FROM score_items WHERE component_id=$component_id AND section_id=$section_id")->fetch_all(MYSQLI_ASSOC);
        $db_totals = [];
        foreach($totals_check as $r) $db_totals[$r['item_index']] = (float)$r['total'];

        $del_details = $conn->prepare("DELETE FROM component_detail_scores WHERE component_id=? AND student_id=?");
        $ins_detail = $conn->prepare("INSERT INTO component_detail_scores (student_id, component_id, score_index, score, include_in_computation) VALUES (?, ?, ?, ?, ?)");
        $upsert_grade = $conn->prepare("INSERT INTO student_grades (student_id, component_id, score, total) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE score=VALUES(score), total=VALUES(total)");

        foreach ($scores_input as $stud_id => $items) {
            $sum_score = 0;
            $sum_max = 0;
            
            $del_details->bind_param("ii", $component_id, $stud_id);
            $del_details->execute();

            foreach ($items as $idx => $val) {
                if (!isset($db_totals[$idx])) continue;
                
                $score = (float)$val;
                $max = $db_totals[$idx];
                $include = (int)($include_flags[$stud_id][$idx] ?? 1);

                if ($score > $max) continue;

                $ins_detail->bind_param("iiidi", $stud_id, $component_id, $idx, $score, $include);
                $ins_detail->execute();

                if ($include === 1 && $max > 0) {
                    $sum_score += $score;
                    $sum_max += $max;
                }
            }

            $upsert_grade->bind_param("iidd", $stud_id, $component_id, $sum_score, $sum_max);
            $upsert_grade->execute();
        }

        $conn->commit();
        $_SESSION['swal_msg'] = "Scores saved successfully.";
        $_SESSION['swal_type'] = "success";
        header("Location: " . $_SERVER['REQUEST_URI']);
        exit;

    } catch (Exception $e) {
        $conn->rollback();
        $_SESSION['swal_msg'] = "Error: " . $e->getMessage();
        $_SESSION['swal_type'] = "error";
    }
}

// --- FETCH DATA FOR VIEW ---
$subjects = $role === 'admin' 
    ? $conn->query("SELECT id, subject_name FROM subjects WHERE status='active'")->fetch_all(MYSQLI_ASSOC)
    : $conn->query("SELECT id, subject_name FROM subjects WHERE teacher_id=$user_id AND status='active'")->fetch_all(MYSQLI_ASSOC);

$sections = $conn->query("SELECT id, section_name FROM sections")->fetch_all(MYSQLI_ASSOC);

$periods_components = [];
if ($subject_id) {
    $pc_sql = "SELECT gp.id AS period_id, gp.period_name, gc.id AS component_id, gc.component_name, gc.weight 
               FROM grade_periods gp JOIN grade_components gc ON gp.id = gc.period_id 
               WHERE gp.subject_id = ? ORDER BY gp.id, gc.id";
    $stmt = $conn->prepare($pc_sql);
    $stmt->bind_param("i", $subject_id);
    $stmt->execute();
    $periods_components = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Prep data if everything selected
$students = [];
$item_titles = [];
$grouped_scores = [];
$component_name = "";
$component_weight = 0;
$is_attendance = false;

if ($subject_id && $period_id && $component_id && $section_id) {
    foreach ($periods_components as $pc) {
        if ($pc['component_id'] == $component_id) {
            $component_name = $pc['component_name'];
            $component_weight = $pc['weight'];
            if (stripos($component_name, 'Attendance') !== false) $is_attendance = true;
            break;
        }
    }

    // 2. Students & Profile Pic Fetch (FILTERED BY ENROLLED STATUS)
    $s_sql = "SELECT s.id, s.full_name, s.student_id as sid, s.email, u.profile_pic 
              FROM students s 
              JOIN enrollments e ON s.id = e.student_id 
              LEFT JOIN users u ON s.user_id = u.id 
              WHERE e.subject_id=? AND e.section_id=? AND e.status = 'Enrolled'
              ORDER BY s.full_name";
    $stmt = $conn->prepare($s_sql);
    $stmt->bind_param("ii", $subject_id, $section_id);
    $stmt->execute();
    $students = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $i_sql = "SELECT item_index, item_name, total FROM score_items WHERE component_id=? AND section_id=? ORDER BY item_index";
    $stmt = $conn->prepare($i_sql);
    $stmt->bind_param("ii", $component_id, $section_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while($r = $res->fetch_assoc()) {
        $item_titles[$r['item_index']] = ['name' => $r['item_name'], 'total' => $r['total']];
    }
    if (empty($item_titles) && !empty($students)) {
        $def_name = $is_attendance ? "Attendance" : "Item 1";
        $item_titles[1] = ['name' => $def_name, 'total' => 10.00];
    }

    $sc_sql = "SELECT student_id, score_index, score, include_in_computation FROM component_detail_scores 
               WHERE component_id=?";
    $stmt = $conn->prepare($sc_sql);
    $stmt->bind_param("i", $component_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while($r = $res->fetch_assoc()) {
        $grouped_scores[$r['student_id']][$r['score_index']] = [
            'score' => $r['score'],
            'include' => $r['include_in_computation']
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Input Grades | GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <style>
        :root { 
            --primary-main: <?php echo $theme_colors['primary_color']; ?>;
            --primary-rgb: <?php echo $primary_rgb; ?>;
            --secondary-main: <?php echo $theme_colors['secondary_color']; ?>;
            --secondary-rgb: <?php echo $secondary_rgb; ?>;
            
            --bg-page: #f8fafc; 
            --text-main: #334155; 
            --border-color: #e2e8f0;
            
            --pastel-header: rgba(var(--primary-rgb), 0.15); 
            --pastel-hover: rgba(var(--primary-rgb), 0.08);
            --pastel-active: rgba(var(--primary-rgb), 0.25);
            --primary-dark-text: <?php echo $theme_colors['primary_color']; ?>; 
        }
        
        body { 
            background-color: var(--bg-page); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: var(--text-main); 
            font-size: 0.9rem; 
        }
        
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; min-height: 100vh; margin-left: 280px; transition: margin 0.3s; }
        @media (max-width: 992px) { #page-content-wrapper { margin-left: 0; } }
        
        .filter-card { 
            border: 1px solid var(--border-color); 
            border-radius: 10px; 
            box-shadow: 0 2px 4px -1px rgba(0,0,0,0.02); 
            background: white; 
            margin-bottom: 1rem; 
            overflow: hidden;
        }
        .filter-header {
            background: #fff;
            padding: 0.75rem 1.25rem; 
            cursor: pointer;
            border-bottom: 1px solid transparent;
            transition: all 0.2s;
        }
        .filter-header:hover { background: #f8fafc; }
        .filter-header.active { border-bottom: 1px solid var(--border-color); }
        .chevron-icon { transition: transform 0.3s ease; font-size: 0.8rem; }
        .filter-header[aria-expanded="true"] .chevron-icon { transform: rotate(180deg); }
        
        .form-select-sm-custom {
            padding: 0.35rem 0.5rem;
            font-size: 0.85rem;
            border-radius: 6px;
        }
        .form-select-sm-custom:focus {
            border-color: var(--primary-main);
            box-shadow: 0 0 0 3px rgba(var(--primary-rgb), 0.1);
        }

        .content-card { 
            border: none; 
            border-radius: 10px; 
            box-shadow: 0 4px 6px -2px rgba(0,0,0,0.03); 
            background: white; 
            overflow: hidden; 
        }
        
        .table-custom { font-size: 0.8rem; }
        .table-custom thead th { 
            font-weight: 700; 
            text-transform: uppercase; 
            font-size: 0.7rem; 
            letter-spacing: 0.03em;
            color: var(--primary-dark-text); 
            background-color: var(--pastel-header); 
            border: none;
            vertical-align: middle;
            padding: 0.6rem 0.4rem; 
            white-space: nowrap;
        }
        .table-custom tbody tr { transition: background-color 0.2s; }
        .table-custom tbody tr:hover { background-color: var(--pastel-hover); }
        .table-custom td { 
            vertical-align: middle; 
            padding: 0.4rem 0.4rem; 
            border-color: #f1f5f9; 
        }
        
        /* Avatar Image Styling */
        .avatar-circle {
            width: 35px;
            height: 35px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--border-color);
            cursor: pointer;
            transition: transform 0.2s;
        }
        .avatar-circle:hover {
            transform: scale(1.1);
            border-color: var(--primary-main);
        }
        .avatar-placeholder {
            width: 35px;
            height: 35px;
            border-radius: 50%;
            background-color: var(--pastel-active);
            color: var(--primary-main);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 0.8rem;
            border: 2px solid var(--border-color);
            cursor: pointer;
        }
        
        .input-visible {
            width: 100%;
            text-align: center;
            font-weight: 600;
            padding: 4px 2px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background-color: #ffffff;
            transition: all 0.2s ease;
            font-size: 0.8rem;
        }
        .input-visible:focus { 
            border-color: var(--primary-main); 
            outline: none; 
            box-shadow: 0 0 0 2px rgba(var(--primary-rgb), 0.25); 
        }
        .input-visible.error { 
            border-color: #fca5a5; 
            background-color: #fef2f2; 
        }

        .input-header-name {
            font-size: 0.7rem;
            color: var(--primary-main);
            margin-bottom: 3px;
            background-color: rgba(255,255,255, 0.6);
            border: 1px solid rgba(var(--primary-rgb), 0.3);
        }
        .input-header-total {
            width: 45px;
            background-color: rgba(var(--secondary-rgb), 0.1);
            color: #b45309;
            font-size: 0.75rem;
            border: 1px solid rgba(var(--secondary-rgb), 0.4);
        }
        .input-score { width: 60px; color: #1e293b; }

        .col-summary { background-color: #f8fafc; font-weight: 700; text-align: center; color: #475569; width: 60px; font-size: 0.8rem; }
        .col-grade { background-color: #eff6ff; color: #1e40af; width: 60px; text-align: center; font-size: 0.85rem; }
        
        /* Modern Toggle Switch */
        .form-check-input {
            width: 32px; 
            height: 18px; 
            cursor: pointer;
            border: 2px solid #cbd5e1;
            background-color: #f1f5f9;
            transition: all 0.15s ease-in-out;
            margin-top: 0;
        }
        .form-check-input:checked {
            background-color: var(--primary-main);
            border-color: var(--primary-main);
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='-4 -4 8 8'%3e%3ccircle r='3' fill='%23fff'/%3e%3c/svg%3e");
        }
        .form-check-input:focus {
            box-shadow: 0 0 0 3px rgba(var(--primary-rgb), 0.2);
            border-color: var(--primary-main);
        }
        
        .empty-state-box {
            padding: 3rem 1.5rem;
            text-align: center;
            background: white;
            border-radius: 10px;
            border: 2px dashed #e2e8f0;
        }

        .context-badge {
            background: var(--pastel-active);
            color: var(--primary-main);
            padding: 8px 16px; /* Increased padding */
            border-radius: 15px;
            font-size: 0.9rem; /* Increased font size */
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            white-space: nowrap;
        }
        
        /* Fixed Button Hover State */
        .btn-primary-dynamic {
            background-color: var(--primary-main);
            border-color: var(--primary-main);
            color: white;
            transition: all 0.2s ease;
        }
        .btn-primary-dynamic:hover { 
            background-color: var(--primary-main);
            border-color: var(--primary-main);
            color: white !important;
            filter: brightness(0.9); /* Safely darkens color without losing visibility */
            transform: translateY(-1px);
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }
        .btn-outline-dynamic {
            color: var(--primary-main);
            border-color: var(--primary-main);
        }
        .btn-outline-dynamic:hover {
            background-color: var(--primary-main);
            color: white;
        }
        .icon-box-dynamic {
            background-color: var(--pastel-active);
            color: var(--primary-main);
        }

        /* Profile Modal Styles */
        .profile-img-large {
            width: 120px;
            height: 120px;
            border-radius: 50%;
            object-fit: cover;
            border: 4px solid white;
            box-shadow: 0 4px 10px rgba(0,0,0,0.1);
            margin-top: -60px;
            background: white;
        }
        .modal-header-profile {
            background-color: var(--primary-main);
            height: 100px;
            border-radius: 10px 10px 0 0;
        }
    </style>
</head>
<body>

<div id="sidebar-overlay"></div>
<div class="d-flex" id="wrapper">
    
    <?php 
    if ($role === 'admin') include 'admin_sidebar.php'; 
    else include 'sidebar.php'; 
    ?>

    <div id="page-content-wrapper">
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top shadow-sm" style="z-index: 99;">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 btn-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                <div>
                    <h5 class="m-0 fw-bold text-dark">Input Grades</h5>
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold text-dark small"><?php echo htmlspecialchars($user_name); ?></div>
                    </div>
                    <div class="avatar-placeholder shadow-sm" style="background-color: var(--primary-main); color: white;">
                        <?php echo substr($user_name, 0, 1); ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="filter-card">
                <div class="filter-header d-flex justify-content-between align-items-center <?php echo ($subject_id && $section_id) ? 'active' : ''; ?>" 
                     data-bs-toggle="collapse" data-bs-target="#filterBody" aria-expanded="true" aria-controls="filterBody">
                    <div class="d-flex align-items-center gap-2">
                        <div class="icon-box-dynamic rounded px-2 py-1"><i class="fas fa-filter fa-xs"></i></div>
                        <span class="fw-bold text-dark small">Filters</span>
                        <?php if($subject_id && $section_id): ?>
                            <span class="text-muted small ms-2 d-none d-md-inline" style="font-size: 0.75rem;">
                                (<?php echo htmlspecialchars($current_subject_name); ?> - <?php echo htmlspecialchars($current_section_name); ?>)
                            </span>
                        <?php endif; ?>
                    </div>
                    <i class="fas fa-chevron-down text-secondary chevron-icon"></i>
                </div>

                <div id="filterBody" class="collapse <?php echo (!$subject_id) ? 'show' : 'show'; ?>">
                    <div class="card-body p-3 bg-light">
                        <form method="GET" class="row g-2 align-items-end">
                            <div class="col-md-3">
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1" style="font-size: 0.7rem;">Subject</label>
                                <select name="subject_id" class="form-select form-select-sm-custom shadow-sm" onchange="this.form.submit()">
                                    <option value="">Select Subject...</option>
                                    <?php foreach($subjects as $s): ?>
                                        <option value="<?php echo $s['id']; ?>" <?php echo $subject_id == $s['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($s['subject_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1" style="font-size: 0.7rem;">Section</label>
                                <select name="section_id" class="form-select form-select-sm-custom shadow-sm" onchange="this.form.submit()">
                                    <option value="">Select Section...</option>
                                    <?php foreach($sections as $sec): ?>
                                        <option value="<?php echo $sec['id']; ?>" <?php echo $section_id == $sec['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($sec['section_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1" style="font-size: 0.7rem;">Period</label>
                                <select name="period_id" class="form-select form-select-sm-custom shadow-sm" onchange="this.form.submit()">
                                    <option value="">Select Period...</option>
                                    <?php 
                                    $unique_periods = [];
                                    foreach ($periods_components as $pc) {
                                        if(!isset($unique_periods[$pc['period_id']])) 
                                            $unique_periods[$pc['period_id']] = $pc['period_name'];
                                    }
                                    foreach($unique_periods as $pid => $pname): ?>
                                        <option value="<?php echo $pid; ?>" <?php echo $period_id == $pid ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($pname); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1" style="font-size: 0.7rem;">Component</label>
                                <select name="component_id" class="form-select form-select-sm-custom shadow-sm" onchange="this.form.submit()">
                                    <option value="">Select Component...</option>
                                    <?php foreach($periods_components as $pc): 
                                        if ($pc['period_id'] == $period_id): ?>
                                        <option value="<?php echo $pc['component_id']; ?>" <?php echo $component_id == $pc['component_id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($pc['component_name']) . " ({$pc['weight']}%)"; ?>
                                        </option>
                                    <?php endif; endforeach; ?>
                                </select>
                            </div>
                            <noscript><button type="submit" class="btn btn-primary-dynamic btn-sm">Go</button></noscript>
                        </form>
                    </div>
                </div>
            </div>

            <?php if ($subject_id && $period_id && $component_id && $section_id): ?>
                
                <div class="d-flex flex-column gap-2">
                    
                    <?php if ($is_grade_locked): ?>
                        <div class="alert alert-danger fw-bold shadow-sm border-danger py-2 small">
                            <i class="fas fa-lock me-2"></i> Grade Modification Locked.
                        </div>
                    <?php endif; ?>

                    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
                        <div class="d-flex align-items-center gap-2 flex-grow-1">
                            <div class="context-badge shadow-sm">
                                <i class="fas fa-book"></i>
                                <span><?php echo htmlspecialchars($current_subject_name); ?></span>
                                <span class="opacity-50">|</span>
                                <span><?php echo htmlspecialchars($current_section_name); ?></span>
                            </div>

                            <div class="position-relative w-100 w-md-auto" style="width: 220px; max-width: 100%;">
                                <i class="fas fa-search position-absolute text-secondary" style="left: 12px; top: 8px; font-size: 0.8rem;"></i>
                                <input type="text" id="searchInput" class="form-control form-control-sm ps-5 rounded-pill shadow-sm border-0" 
                                       placeholder="Search student..." onkeyup="filterTable()" <?php echo $is_grade_locked ? 'disabled' : ''; ?>
                                       style="font-size: 0.85rem; padding-top: 6px; padding-bottom: 6px;">
                            </div>
                        </div>
                        
                        <?php if (!empty($students)): ?>
                        <div class="d-flex gap-2">
                            <?php if($is_attendance): ?>
                                <button class="btn btn-warning btn-sm text-white fw-bold shadow-sm" onclick="openAttendanceModal()" <?php echo $is_grade_locked ? 'disabled' : ''; ?>>
                                    <i class="fas fa-calendar-check me-1"></i>Attendance
                                </button>
                            <?php endif; ?>
                            
                            <button class="btn btn-white btn-sm bg-white border fw-bold text-secondary shadow-sm" onclick="addItem()" <?php echo $is_grade_locked ? 'disabled' : ''; ?>>
                                <i class="fas fa-plus me-1"></i>Add Item
                            </button>
                            
                            <button type="submit" form="scoresForm" class="btn btn-primary-dynamic btn-sm fw-bold px-4 shadow-sm" 
                                    <?php echo $is_grade_locked ? 'disabled' : ''; ?>>
                                <i class="fas fa-save me-1"></i> Save
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($students)): ?>
                        <div class="empty-state-box">
                            <i class="fas fa-users-slash fa-3x opacity-25 mb-3" style="color: var(--primary-main);"></i>
                            <h5 class="fw-bold text-dark">No Students Found</h5>
                            <p class="text-secondary small mb-2">There are no students enrolled in <strong><?php echo htmlspecialchars($current_section_name); ?></strong>.</p>
                            <a href="manage_enrollment.php" class="btn btn-outline-dynamic mt-2 btn-sm rounded-pill fw-bold">
                                Manage Enrollments
                            </a>
                        </div>
                    <?php else: ?>
                        
                        <div class="content-card position-relative">
                            <?php if ($is_grade_locked): ?>
                                <div class="disabled-overlay" style="position: absolute; top:0; left:0; right:0; bottom:0; z-index:10; background:rgba(255,255,255,0.7);"></div>
                            <?php endif; ?>
                            
                            <form method="POST" id="scoresForm">
                                <input type="hidden" name="subject_id" value="<?php echo $subject_id; ?>">
                                <input type="hidden" name="section_id" value="<?php echo $section_id; ?>">
                                <input type="hidden" name="period_id" value="<?php echo $period_id; ?>">
                                <input type="hidden" name="component_id" value="<?php echo $component_id; ?>">

                                <div class="table-responsive">
                                    <table class="table table-custom m-0" id="gradesTable">
                                        <thead>
                                            <tr>
                                                <th style="width: 40px;" class="ps-3">#</th>
                                                <th style="min-width: 200px;">Student Name</th>
                                                
                                                <?php foreach ($item_titles as $idx => $item): ?>
                                                    <th class="text-center item-col" data-index="<?php echo $idx; ?>" style="min-width: 100px;">
                                                        <div class="d-flex flex-column align-items-center">
                                                            <input type="text" name="item_name[<?php echo $idx; ?>]" 
                                                                   value="<?php echo htmlspecialchars($item['name']); ?>" 
                                                                   class="input-visible input-header-name" 
                                                                   placeholder="Title"
                                                                   <?php echo $is_grade_locked ? 'disabled' : ''; ?>>
                                                            
                                                            <div class="d-flex align-items-center justify-content-center gap-1">
                                                                <span class="small fw-bold text-uppercase opacity-75" style="font-size: 0.6rem;">Max</span>
                                                                <input type="number" name="item_total[<?php echo $idx; ?>]" 
                                                                       value="<?php echo $item['total']; ?>" 
                                                                       class="input-visible input-header-total" 
                                                                       oninput="calculateAll()"
                                                                       placeholder="Max"
                                                                       <?php echo $is_grade_locked ? 'disabled' : ''; ?>>
                                                                       
                                                                <button type="button" class="btn btn-link btn-sm p-0 text-secondary opacity-50 ms-1 hover-opacity-100" 
                                                                        onclick="removeItem(<?php echo $idx; ?>)" title="Remove"
                                                                        <?php echo $is_grade_locked ? 'disabled' : ''; ?>>
                                                                    <i class="fas fa-times-circle"></i>
                                                                </button>
                                                            </div>
                                                        </div>
                                                    </th>
                                                <?php endforeach; ?>
                                                
                                                <th class="col-summary">Total</th>
                                                <th class="col-summary">Avg %</th>
                                                <th class="col-summary">W.Gr</th>
                                                <th class="col-grade">Grade</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php $cnt=1; foreach($students as $stu): 
                                                $sid = $stu['id'];
                                                $pic = !empty($stu['profile_pic']) ? $stu['profile_pic'] : $default_avatar;
                                            ?>
                                            <tr data-student-id="<?php echo $sid; ?>">
                                                <td class="text-secondary fw-bold ps-3"><?php echo $cnt++; ?></td>
                                                <td>
                                                    <div class="d-flex align-items-center">
                                                        <img src="<?php echo htmlspecialchars($pic); ?>" 
                                                             class="avatar-circle me-2 shadow-sm"
                                                             alt="Profile"
                                                             onerror="this.src='<?php echo $default_avatar; ?>'"
                                                             onclick="showStudentDetails(
                                                                 '<?php echo addslashes(htmlspecialchars($stu['full_name'])); ?>', 
                                                                 '<?php echo htmlspecialchars($stu['sid']); ?>', 
                                                                 '<?php echo htmlspecialchars($stu['email'] ?? 'No email provided'); ?>', 
                                                                 this.src
                                                             )">
                                                        <div class="d-flex flex-column">
                                                            <span class="fw-bold text-dark name-text" style="font-size:0.8rem;"><?php echo htmlspecialchars($stu['full_name']); ?></span>
                                                            <span class="text-muted" style="font-size:0.7rem;"><?php echo htmlspecialchars($stu['sid']); ?></span>
                                                        </div>
                                                    </div>
                                                </td>
                                                
                                                <?php foreach ($item_titles as $idx => $item): 
                                                    $val = $grouped_scores[$sid][$idx]['score'] ?? '';
                                                    $inc = $grouped_scores[$sid][$idx]['include'] ?? 1;
                                                    if($val == 0.00 && $val !== '0') $val = ''; 
                                                ?>
                                                <td class="text-center score-cell" data-index="<?php echo $idx; ?>">
                                                    <div class="d-flex align-items-center justify-content-center gap-1">
                                                        <input type="number" step="0.01" min="0" 
                                                            name="scores[<?php echo $sid; ?>][<?php echo $idx; ?>]" 
                                                            value="<?php echo $val; ?>" 
                                                            class="input-visible input-score shadow-sm" 
                                                            oninput="calculateAll()"
                                                            placeholder="-"
                                                            <?php echo $is_grade_locked ? 'disabled' : ''; ?>>
                                                        
                                                        <div class="form-check form-switch" title="Toggle Calculation inclusion">
                                                            <input class="form-check-input include-check" type="checkbox" 
                                                                <?php echo $inc ? 'checked' : ''; ?> 
                                                                onchange="updateInclude(this)"
                                                                <?php echo $is_grade_locked ? 'disabled' : ''; ?>>
                                                            <input type="hidden" name="include_in_computation[<?php echo $sid; ?>][<?php echo $idx; ?>]" 
                                                                value="<?php echo $inc; ?>" class="include-val">
                                                        </div>
                                                    </div>
                                                </td>
                                                <?php endforeach; ?>

                                                <td class="col-summary calc-total">-</td>
                                                <td class="col-summary calc-avg">-</td>
                                                <td class="col-summary calc-weight">-</td>
                                                <td class="col-grade calc-final fw-bold">-</td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>

            <?php else: ?>
                <div class="empty-state-box mt-4">
                    <i class="fas fa-layer-group fa-3x opacity-25 mb-3" style="color: var(--primary-main);"></i>
                    <h5 class="fw-bold text-dark">Ready to Grade?</h5>
                    <p class="text-muted small">Please select a Subject, Section, Period, and Component above to start.</p>
                </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<div class="modal fade" id="attendModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 rounded-4 overflow-hidden shadow">
            <div class="modal-header text-white border-0 py-2" style="background: var(--primary-main);">
                <h6 class="modal-title fw-bold text-white"><i class="fas fa-clock me-2"></i>Generate Attendance</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3 bg-light">
                <div class="row g-2">
                    <div class="col-12">
                        <label class="form-label small fw-bold text-uppercase">Start Date</label>
                        <input type="date" id="attStart" class="form-control form-control-sm shadow-sm">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-bold text-uppercase">End Date</label>
                        <input type="date" id="attEnd" class="form-control form-control-sm shadow-sm">
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0 p-2 bg-white">
                <button type="button" class="btn btn-primary-dynamic w-100 fw-bold btn-sm rounded-pill" onclick="runAttendanceGen()">Generate Column</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="studentDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 rounded-4 overflow-visible">
            <div class="modal-header-profile position-relative">
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center pt-0 pb-4">
                <img src="" id="modalStudentImg" class="profile-img-large bg-white" alt="Student Photo">
                <h5 class="fw-bold mt-3 mb-1 text-dark" id="modalStudentName"></h5>
                <div class="badge bg-light text-secondary border mb-2" id="modalStudentID"></div>
                <p class="text-muted small mb-0"><i class="fas fa-envelope me-1"></i> <span id="modalStudentEmail"></span></p>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // Config
    const compWeight = <?php echo $component_weight ?? 0; ?>;
    const chedScale = <?php echo json_encode($ched_scale); ?>;
    const isGradeLocked = <?php echo $is_grade_locked ? 'true' : 'false'; ?>;
    const defaultAvatar = '<?php echo $default_avatar; ?>';
    
    // Show Student Details
    function showStudentDetails(name, id, email, imgSrc) {
        document.getElementById('modalStudentName').textContent = name;
        document.getElementById('modalStudentID').textContent = id;
        document.getElementById('modalStudentEmail').textContent = email;
        
        const imgEl = document.getElementById('modalStudentImg');
        imgEl.src = imgSrc;
        imgEl.onerror = function() { this.src = defaultAvatar; };
        
        new bootstrap.Modal(document.getElementById('studentDetailsModal')).show();
    }

    // Sidebar Toggle
    const toggle = document.getElementById("menu-toggle");
    if(toggle) {
        toggle.onclick = () => {
            document.getElementById("sidebar-wrapper").classList.toggle("toggled");
            document.getElementById("sidebar-overlay").classList.toggle("active");
        };
        document.getElementById("sidebar-overlay").onclick = () => {
             document.getElementById("sidebar-wrapper").classList.remove("toggled");
             document.getElementById("sidebar-overlay").classList.remove("active");
        };
    }

    // Add a global timer variable for debouncing
    let calcTimeout;

    // Calculations - with Debouncing to prevent freezing
    function calculateAll() {
        clearTimeout(calcTimeout);
        calcTimeout = setTimeout(() => {
            const headers = document.querySelectorAll('th.item-col');
            const itemTotals = {};
            
            headers.forEach(th => {
                const idx = th.dataset.index;
                const val = parseFloat(th.querySelector('.input-header-total').value) || 0;
                itemTotals[idx] = val;
            });

            document.querySelectorAll('#gradesTable tbody tr').forEach(tr => {
                let totalScore = 0;
                let maxScore = 0;

                tr.querySelectorAll('.score-cell').forEach(td => {
                    const idx = td.dataset.index;
                    const input = td.querySelector('.input-score');
                    const include = td.querySelector('.include-check').checked;
                    const val = parseFloat(input.value) || 0;
                    const max = itemTotals[idx] || 0;

                    // Validation visual
                    if (max > 0 && val > max) input.classList.add('error');
                    else input.classList.remove('error');

                    if (include && max > 0) {
                        totalScore += val;
                        maxScore += max;
                    }
                });

                // Update Summaries
                tr.querySelector('.calc-total').innerText = maxScore > 0 ? totalScore.toFixed(0) + '/' + maxScore.toFixed(0) : '-';
                
                let avg = 0;
                if (maxScore > 0) avg = (totalScore / maxScore) * 100;
                tr.querySelector('.calc-avg').innerText = maxScore > 0 ? avg.toFixed(1) + '%' : '-';

                let wGrade = (totalScore / maxScore) * compWeight; 
                if(maxScore === 0) wGrade = 0;
                tr.querySelector('.calc-weight').innerText = maxScore > 0 ? wGrade.toFixed(2) : '-';

                // Equiv Grade
                let eq = '5.0';
                for(let range of chedScale) {
                    if(avg >= range.min && avg <= range.max) {
                        eq = range.equiv;
                        break;
                    }
                }
                if (maxScore === 0) eq = '-';
                
                const eqCell = tr.querySelector('.calc-final');
                eqCell.innerText = eq;
                eqCell.className = 'col-grade calc-final fw-bold'; // reset
                if(eq !== '-' && eq > 3.0) eqCell.classList.add('text-danger');
                else if (eq !== '-') eqCell.classList.add('text-success');
            });
        }, 150); // 150ms delay
    }

    // Include Toggle Logic
    function updateInclude(cb) {
        const hidden = cb.nextElementSibling;
        hidden.value = cb.checked ? 1 : 0;
        calculateAll();
    }

    // Add Item Column
    function addItem() {
        if(isGradeLocked) {
             Swal.fire('Locked', 'Grade modification is locked.', 'warning');
             return;
        }
        
        const table = document.getElementById('gradesTable');
        const heads = table.querySelectorAll('th.item-col');
        let nextIdx = 1;
        if (heads.length > 0) {
            const last = heads[heads.length - 1];
            nextIdx = parseInt(last.dataset.index) + 1;
        }
        
        // Add Header
        const headerRow = table.querySelector('thead tr');
        const insertBeforeTh = table.querySelector('th.col-summary');
        
        const newTh = document.createElement('th');
        newTh.className = 'text-center item-col';
        newTh.dataset.index = nextIdx;
        newTh.style.minWidth = '100px';
        newTh.innerHTML = `
            <div class="d-flex flex-column align-items-center">
                <input type="text" name="item_name[${nextIdx}]" value="Item ${nextIdx}" class="input-visible input-header-name" placeholder="Title">
                <div class="d-flex align-items-center justify-content-center gap-1">
                    <span class="small fw-bold text-uppercase opacity-75" style="font-size: 0.6rem;">Max</span>
                    <input type="number" name="item_total[${nextIdx}]" value="10" class="input-visible input-header-total" oninput="calculateAll()" placeholder="Max">
                    <button type="button" class="btn btn-link btn-sm p-0 text-secondary opacity-50 ms-1 hover-opacity-100" onclick="removeItem(${nextIdx})"><i class="fas fa-times-circle"></i></button>
                </div>
            </div>`;
        headerRow.insertBefore(newTh, insertBeforeTh);

        // Add Cells
        table.querySelectorAll('tbody tr').forEach(tr => {
            const sid = tr.dataset.studentId;
            const insertBeforeTd = tr.querySelector('td.col-summary');
            
            const newTd = document.createElement('td');
            newTd.className = 'text-center score-cell';
            newTd.dataset.index = nextIdx;
            newTd.innerHTML = `
                <div class="d-flex align-items-center justify-content-center gap-1">
                    <input type="number" step="0.01" min="0" name="scores[${sid}][${nextIdx}]" value="" class="input-visible input-score shadow-sm" oninput="calculateAll()" placeholder="-">
                    <div class="form-check form-switch" title="Toggle Calculation">
                        <input class="form-check-input include-check" type="checkbox" checked onchange="updateInclude(this)">
                        <input type="hidden" name="include_in_computation[${sid}][${nextIdx}]" value="1" class="include-val">
                    </div>
                </div>`;
            tr.insertBefore(newTd, insertBeforeTd);
        });
        calculateAll();
    }

    // Remove Item Column
    function removeItem(idx) {
        if(isGradeLocked) {
             Swal.fire('Locked', 'Grade modification is locked.', 'warning');
             return;
        }
        Swal.fire({
            title: 'Remove Column?',
            text: "This will remove this item column. Save to persist.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Remove'
        }).then((result) => {
            if (result.isConfirmed) {
                document.querySelectorAll(`[data-index="${idx}"]`).forEach(el => el.remove());
                calculateAll();
            }
        });
    }

    // Live Search
    function filterTable() {
        const term = document.getElementById('searchInput').value.toLowerCase();
        document.querySelectorAll('#gradesTable tbody tr').forEach(tr => {
            const name = tr.querySelector('.name-text').innerText.toLowerCase();
            tr.style.display = name.includes(term) ? '' : 'none';
        });
    }

    // Attendance Logic
    const attModal = new bootstrap.Modal(document.getElementById('attendModal'));
    function openAttendanceModal() {
        if(isGradeLocked) {
             Swal.fire('Locked', 'Grade modification is locked.', 'warning');
             return;
        }
        attModal.show();
    }
    
    function runAttendanceGen() {
        const start = document.getElementById('attStart').value;
        const end = document.getElementById('attEnd').value;
        
        if(!start || !end) { Swal.fire('Error', 'Please select both dates', 'error'); return; }

        const formData = new FormData();
        formData.append('action', 'generate_attendance');
        formData.append('subject_id', '<?php echo $subject_id; ?>');
        formData.append('section_id', '<?php echo $section_id; ?>');
        formData.append('start_date', start);
        formData.append('end_date', end);

        fetch(window.location.href, { method: 'POST', body: formData })
        .then(r => r.json())
        .then(res => {
            if(res.success) {
                addItem();
                // Find last added column
                const headers = document.querySelectorAll('th.item-col');
                const lastIdx = headers[headers.length-1].dataset.index;
                
                const headInput = document.querySelector(`th[data-index="${lastIdx}"] .input-header-name`);
                const headTotal = document.querySelector(`th[data-index="${lastIdx}"] .input-header-total`);
                
                headInput.value = `Att: ${start}`;
                headTotal.value = res.data.total_sessions;

                for (const [sid, count] of Object.entries(res.data)) {
                    if(sid === 'total_sessions') continue;
                    const input = document.querySelector(`tr[data-student-id="${sid}"] td[data-index="${lastIdx}"] .input-score`);
                    if(input) input.value = count;
                }
                
                calculateAll();
                attModal.hide();
                Swal.fire({title:'Success', text:'Attendance populated.', icon:'success', timer:1500, showConfirmButton:false});
            } else {
                Swal.fire('Error', res.message, 'error');
            }
        });
    }

    // Init
    document.addEventListener("DOMContentLoaded", () => {
        calculateAll();
        
        <?php if (isset($_SESSION['swal_msg'])): ?>
            Swal.fire({
                icon: '<?php echo $_SESSION['swal_type']; ?>',
                title: '<?php echo ucfirst($_SESSION['swal_type'] == 'success' ? 'Saved' : 'Error'); ?>',
                text: '<?php echo $_SESSION['swal_msg']; ?>',
                timer: 3000,
                showConfirmButton: false,
                toast: true,
                position: 'top-end'
            });
            <?php unset($_SESSION['swal_msg'], $_SESSION['swal_type']); ?>
        <?php endif; ?>

        // Fix collapse visual state
        const filterHeader = document.querySelector('.filter-header');
        if(filterHeader) {
            filterHeader.addEventListener('click', function() {
                this.classList.toggle('active');
            });
        }
        
        // Intercept form submission to bundle data into JSON and bypass PHP's max_input_vars limit
        const scoresForm = document.getElementById('scoresForm');
        if (scoresForm) {
            scoresForm.addEventListener('submit', function(e) {
                // 1. PREVENT native submission first to stop the race condition
                e.preventDefault(); 
                
                // Disable the button to prevent double-clicks while saving
                const saveBtn = document.querySelector('button[form="scoresForm"]');
                if(saveBtn) {
                    saveBtn.disabled = true;
                    saveBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving...';
                }

                // 2. Create a data payload object
                const payload = {
                    item_name: {},
                    item_total: {},
                    scores: {},
                    include_in_computation: {}
                };

                // 3. Gather Header Info
                document.querySelectorAll('th.item-col').forEach(th => {
                    const idx = th.dataset.index;
                    payload.item_name[idx] = th.querySelector('.input-header-name').value;
                    payload.item_total[idx] = th.querySelector('.input-header-total').value;
                });

                // 4. Gather Student Scores
                document.querySelectorAll('#gradesTable tbody tr').forEach(tr => {
                    const sid = tr.dataset.studentId;
                    payload.scores[sid] = {};
                    payload.include_in_computation[sid] = {};

                    tr.querySelectorAll('.score-cell').forEach(td => {
                        const idx = td.dataset.index;
                        payload.scores[sid][idx] = td.querySelector('.input-score').value;
                        payload.include_in_computation[sid][idx] = td.querySelector('.include-check').checked ? 1 : 0;
                    });
                });

                // 5. Remove old duplicate payload inputs if they exist (from multiple clicks)
                const oldPayload = document.querySelector('input[name="json_data"]');
                if (oldPayload) oldPayload.remove();

                // 6. Attach the payload as a single hidden input
                const jsonInput = document.createElement('input');
                jsonInput.type = 'hidden';
                jsonInput.name = 'json_data';
                jsonInput.value = JSON.stringify(payload);
                this.appendChild(jsonInput);

                // 7. Remove 'name' attributes from individual inputs so they aren't sent natively
                this.querySelectorAll('.input-header-name, .input-header-total, .input-score, .include-val').forEach(el => {
                    el.removeAttribute('name');
                });
                
                // 8. MANUALLY trigger the native submission now that the DOM is fully prepped
                this.submit();
            });
        }
    });
</script>
</body>
</html>