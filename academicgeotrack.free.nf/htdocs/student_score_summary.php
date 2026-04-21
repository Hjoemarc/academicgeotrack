<?php
// student_score_summary.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

// 1. Security & Role Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

// 2. Database Connection
require_once 'connection_db.php'; 

// --- AUDIT TRAIL HELPER FUNCTION ---
if (!function_exists('log_audit_action')) {
    function log_audit_action($conn, $user_id, $action, $details) {
        $ip_address = $_SERVER['REMOTE_ADDR'] ?? null;
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $stmt = $conn->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        if ($stmt) {
            $stmt->bind_param("issss", $user_id, $action, $details, $ip_address, $user_agent);
            $stmt->execute();
            $stmt->close();
        }
    }
}
// -----------------------------------

// 3. User Info & Profile
$student_user_id = $_SESSION['user_id'];
$student_full_name = $_SESSION['full_name'] ?? 'Student';
$profile_pic = '';

// --- FETCH PROFILE PICTURE ---
$sql_profile = "SELECT profile_pic FROM users WHERE id = ? LIMIT 1";
if ($stmt = $conn->prepare($sql_profile)) {
    $stmt->bind_param("i", $student_user_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    if ($res && !empty($res['profile_pic']) && $res['profile_pic'] != 'https://i.ibb.co/4pDNDk1/default-avatar.png') {
        $profile_pic = $res['profile_pic'];
    }
    $stmt->close();
}
// -----------------------------

// --- GRADING CONSTANTS & LOGIC ---
const FLOAT_TOLERANCE = 0.0001;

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

// Function Safety Check
if (!function_exists('convertToChedEquivalent')) {
    function convertToChedEquivalent($percentage, $scale) {
        if (!is_numeric($percentage)) return ['equiv' => 'N/A', 'desc' => 'N/A'];
        if ((float)$percentage >= 999.00) return ['equiv' => 'INC', 'desc' => 'Incomplete'];
        
        $perc = (float)$percentage;
        foreach ($scale as $range) {
            if ($perc >= $range['min'] - FLOAT_TOLERANCE && $perc <= $range['max'] + FLOAT_TOLERANCE) {
                return ['equiv' => $range['equiv'], 'desc' => $range['desc']];
            }
        }
        return ['equiv' => 5.0, 'desc' => 'Failing']; 
    }
}

// --- FETCH BRANDING FROM login_customization ---
$branding = [
    'primary_color' => '#4f46e5', 
    'bg_gradient_start' => '#4f46e5',
    'bg_gradient_end' => '#3b82f6',
];

$sql_branding = "SELECT setting_key, setting_value FROM login_customization WHERE is_active = 1";
$res_branding = $conn->query($sql_branding);
if ($res_branding) {
    while ($row = $res_branding->fetch_assoc()) {
        if (array_key_exists($row['setting_key'], $branding)) {
            $branding[$row['setting_key']] = $row['setting_value'];
        }
    }
}
// ------------------------------------------------

// --- DATA INITIALIZATION ---
$student_db_id = null;
$student_section_id = null;
$subjects = [];
$periods = [];
$components = [];
$scores = [];

$selected_subject = filter_input(INPUT_GET, 'subject_id', FILTER_VALIDATE_INT);
$selected_period  = filter_input(INPUT_GET, 'period_id', FILTER_VALIDATE_INT);
// Allow 'all' as a valid input for components
$selected_component = $_GET['component_id'] ?? '';

// A. Fetch Student Record
$sql_student = "SELECT s.id, e.section_id FROM students s JOIN enrollments e ON s.id = e.student_id WHERE s.user_id = ? LIMIT 1";
if ($stmt = $conn->prepare($sql_student)) {
    $stmt->bind_param("i", $student_user_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    if($res) {
        $student_db_id = $res['id'];
        $student_section_id = $res['section_id'];
    }
    $stmt->close();
}

if ($student_db_id) {
    // B. Fetch Enrolled Subjects
    $sql_subs = "SELECT s.id, s.subject_code, s.subject_name FROM enrollments e JOIN subjects s ON e.subject_id = s.id WHERE e.student_id = ? AND s.status = 'active' ORDER BY s.subject_code ASC";
    if($stmt = $conn->prepare($sql_subs)) {
        $stmt->bind_param("i", $student_db_id);
        $stmt->execute();
        $subjects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }

    // C. Fetch Periods
    if ($selected_subject) {
        $sql_periods = "SELECT id, period_name FROM grade_periods WHERE subject_id = ? AND status = 'Active' ORDER BY id ASC";
        if($stmt = $conn->prepare($sql_periods)) {
            $stmt->bind_param("i", $selected_subject);
            $stmt->execute();
            $periods = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }
    }

    // D. Fetch Components
    if ($selected_period) {
        $sql_comps = "SELECT id, component_name, weight FROM grade_components WHERE period_id = ? ORDER BY id ASC";
        if($stmt = $conn->prepare($sql_comps)) {
            $stmt->bind_param("i", $selected_period);
            $stmt->execute();
            $components = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }
    }

    // E. Fetch Detailed Scores (Supports Specific or 'all' components)
    if ($selected_component !== '' && $student_section_id && $selected_period) {
        $sql_scores = "
            SELECT 
                gc.component_name,
                si.item_name,
                si.total AS max_score,
                cds.score AS raw_score_check,
                si.item_index,
                gc.id AS component_id
            FROM score_items si
            JOIN grade_components gc ON si.component_id = gc.id
            LEFT JOIN component_detail_scores cds 
                ON si.component_id = cds.component_id 
                AND si.item_index = cds.score_index
                AND cds.student_id = ?
            WHERE si.section_id = ? AND gc.period_id = ?
        ";
        
        $types = "iii";
        $params = [$student_db_id, $student_section_id, $selected_period];

        if ($selected_component !== 'all') {
            $sql_scores .= " AND si.component_id = ?";
            $types .= "i";
            $params[] = (int)$selected_component;
        }

        $sql_scores .= " ORDER BY gc.id ASC, si.item_index ASC";

        if($stmt = $conn->prepare($sql_scores)) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $scores = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }
    }
}

// --- AUDIT TRAIL LOGGING FOR PAGE VIEWS & FILTERS ---
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_GET)) {
        log_audit_action($conn, $student_user_id, 'view_score_details', "Viewed their main Score Details page");
    } else {
        $log_parts = [];
        
        if ($selected_subject) {
            $subj_name = "ID $selected_subject";
            foreach($subjects as $s) { 
                if($s['id'] == $selected_subject) { 
                    $subj_name = $s['subject_code'].' - '.$s['subject_name']; 
                    break; 
                } 
            }
            $log_parts[] = "Subject: '$subj_name'";
        }
        
        if ($selected_period) {
            $per_name = "ID $selected_period";
            foreach($periods as $p) { 
                if($p['id'] == $selected_period) { 
                    $per_name = $p['period_name']; 
                    break; 
                } 
            }
            $log_parts[] = "Period: '$per_name'";
        }
        
        if ($selected_component === 'all') {
            $log_parts[] = "Component: 'All Components'";
        } elseif ($selected_component) {
            $comp_name = "ID $selected_component";
            foreach($components as $c) { 
                if($c['id'] == $selected_component) { 
                    $comp_name = $c['component_name']; 
                    break; 
                } 
            }
            $log_parts[] = "Component: '$comp_name'";
        }
        
        if (!empty($log_parts)) {
            log_audit_action($conn, $student_user_id, 'view_score_details', "Viewed score details -> " . implode(", ", $log_parts));
        }
    }
}
// ----------------------------------------------------

// Group scores by component if showing "all"
$grouped_scores = [];
if ($selected_component === 'all' && !empty($scores)) {
    foreach ($scores as $score) {
        $comp_name = $score['component_name'];
        if (!isset($grouped_scores[$comp_name])) {
            $grouped_scores[$comp_name] = [];
        }
        $grouped_scores[$comp_name][] = $score;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Score Details | Student Portal</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <style>
        :root {
            --primary-color: <?php echo $branding['primary_color']; ?>;
            --primary-hover: <?php echo $branding['primary_color']; ?>dd;
            --bg-gradient-start: <?php echo $branding['bg_gradient_start']; ?>;
            --bg-gradient-end: <?php echo $branding['bg_gradient_end']; ?>;
            --text-main: #1e293b;
            --text-light: #64748b;
            --bg-body: #f8fafc;
            --card-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.05), 0 4px 6px -2px rgba(0, 0, 0, 0.02);
            --card-shadow-hover: 0 20px 25px -5px rgba(0, 0, 0, 0.05), 0 10px 10px -5px rgba(0, 0, 0, 0.01);
        }

        body { 
            background-color: var(--bg-body); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: var(--text-main); 
            overflow-x: hidden; 
        }

        /* Layout */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { 
            width: calc(100% - 280px); 
            margin-left: 280px; 
            min-height: 100vh;
            transition: margin 0.3s ease-in-out; 
        }
        @media (max-width: 991.98px) { 
            #page-content-wrapper { width: 100%; margin-left: 0; } 
        }

        /* Navbar Premium */
        .navbar-glass { 
            background: rgba(255, 255, 255, 0.95); 
            backdrop-filter: blur(10px); 
            border-bottom: 1px solid rgba(0,0,0,0.03); 
            position: sticky; 
            top: 0; 
            z-index: 1000; 
            padding: 0.75rem 1.5rem;
        }
        
        .navbar-avatar-img {
            width: 44px; height: 44px; border-radius: 50%; object-fit: cover;
            border: 2px solid white; box-shadow: 0 4px 10px rgba(0,0,0,0.1);
        }
        .navbar-avatar-fallback {
            width: 44px; height: 44px; border-radius: 50%; 
            background: linear-gradient(135deg, var(--bg-gradient-start) 0%, var(--bg-gradient-end) 100%);
            color: white; font-weight: 700; display: flex; align-items: center; justify-content: center;
            border: 2px solid white; box-shadow: 0 4px 10px rgba(0,0,0,0.1);
            font-size: 1.2rem;
        }

        /* Filter Card Premium */
        .filter-card { 
            background: white; 
            border-radius: 24px; 
            box-shadow: var(--card-shadow); 
            border: 1px solid rgba(226, 232, 240, 0.6); 
            padding: 1.75rem; 
            margin-bottom: 2rem; 
            transition: box-shadow 0.3s ease;
        }
        .filter-card:hover {
            box-shadow: var(--card-shadow-hover);
        }
        
        .form-label { 
            font-size: 0.7rem; 
            font-weight: 800; 
            text-transform: uppercase; 
            color: var(--text-light); 
            letter-spacing: 0.5px; 
            margin-bottom: 0.5rem;
        }
        .form-select { 
            border-radius: 14px; 
            border: 1.5px solid #e2e8f0; 
            font-size: 0.9rem; 
            padding: 0.7rem 1rem; 
            background-color: #fafbfc;
            transition: all 0.2s ease;
            cursor: pointer;
        }
        .form-select:hover:not(:disabled) {
            border-color: var(--primary-color);
            background-color: white;
        }
        .form-select:focus { 
            border-color: var(--primary-color); 
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1); 
            outline: none;
        }
        .form-select:disabled {
            background-color: #f1f5f9;
            cursor: not-allowed;
            opacity: 0.7;
        }

        /* Table Card Premium */
        .score-card { 
            background: white; 
            border: none; 
            border-radius: 24px; 
            box-shadow: var(--card-shadow); 
            overflow: hidden; 
            transition: box-shadow 0.3s ease;
        }
        .score-card:hover {
            box-shadow: var(--card-shadow-hover);
        }
        
        .table-custom { 
            margin-bottom: 0; 
        }
        .table-custom thead tr { 
            background: linear-gradient(0deg, #f8fafc 0%, #ffffff 100%); 
        }
        .table-custom th { 
            font-size: 0.7rem; 
            text-transform: uppercase; 
            letter-spacing: 0.5px; 
            color: var(--text-light); 
            font-weight: 800; 
            border-bottom: 1px solid #e2e8f0; 
            padding: 1.25rem 1rem; 
            white-space: nowrap;
        }
        .table-custom td { 
            vertical-align: middle; 
            padding: 1.25rem 1rem; 
            font-size: 0.9rem; 
            color: var(--text-main); 
            border-bottom: 1px solid #f1f5f9; 
            background: white;
        }
        .table-custom tr:last-child td { 
            border-bottom: none; 
        }
        .table-custom tbody tr:hover td {
            background-color: #fafbff;
        }

        /* Component Group Header */
        .component-group-header {
            background: linear-gradient(90deg, #f1f5f9 0%, #ffffff 100%);
            padding: 1rem 1.25rem;
            border-bottom: 1px solid #e2e8f0;
            border-top: 2px solid #e2e8f0;
        }
        .component-group-header:first-of-type {
            border-top: none;
        }
        .component-group-title {
            font-size: 0.9rem;
            font-weight: 800;
            color: var(--primary-color);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            display: flex;
            align-items: center;
        }
        .component-group-title i {
            font-size: 1rem;
            margin-right: 8px;
            opacity: 0.8;
        }

        /* Badges & Indicators */
        .score-pill { 
            display: inline-flex; 
            align-items: center; 
            justify-content: center; 
            padding: 4px 14px; 
            border-radius: 50px; 
            font-weight: 700; 
            font-size: 0.8rem; 
            letter-spacing: 0.3px;
            white-space: nowrap;
        }
        .score-pill.pass { 
            background: rgba(22, 163, 74, 0.12); 
            color: #16a34a; 
            border: 1px solid rgba(22, 163, 74, 0.2);
        }
        .score-pill.fail { 
            background: rgba(239, 68, 68, 0.12); 
            color: #ef4444; 
            border: 1px solid rgba(239, 68, 68, 0.2);
        }
        
        .equiv-badge { 
            font-size: 0.8rem; 
            font-weight: 800; 
            padding: 4px 12px; 
            border-radius: 30px; 
            white-space: nowrap;
        }
        .equiv-good { 
            color: #16a34a; 
            background: rgba(22, 163, 74, 0.1); 
            border: 1px solid rgba(22, 163, 74, 0.2);
        }
        .equiv-bad { 
            color: #dc2626; 
            background: rgba(220, 38, 38, 0.1); 
            border: 1px solid rgba(220, 38, 38, 0.2);
        }
        
        .progress-custom {
            height: 8px; 
            background-color: #e2e8f0; 
            border-radius: 50px; 
            overflow: hidden;
            min-width: 100px;
            box-shadow: inset 0 1px 2px rgba(0,0,0,0.05);
        }
        .progress-bar-custom {
            height: 100%; 
            border-radius: 50px; 
            transition: width 0.4s ease;
        }
        .progress-bar-custom.bg-success { 
            background: linear-gradient(90deg, #22c55e 0%, #16a34a 100%); 
        }
        .progress-bar-custom.bg-danger { 
            background: linear-gradient(90deg, #ef4444 0%, #dc2626 100%); 
        }

        /* Empty State */
        .empty-state { 
            text-align: center; 
            padding: 4rem 2rem; 
            color: #94a3b8; 
            background: white;
            border-radius: 24px;
            box-shadow: var(--card-shadow);
        }
        .empty-state i {
            color: #cbd5e1;
        }

        /* Mobile Optimizations */
        @media (max-width: 768px) {
            .filter-card { padding: 1.25rem; }
            .table-custom th { padding: 1rem 0.75rem; font-size: 0.65rem; }
            .table-custom td { padding: 1rem 0.75rem; font-size: 0.8rem; }
            .score-pill { padding: 3px 10px; font-size: 0.7rem; }
            .equiv-badge { padding: 3px 8px; font-size: 0.7rem; }
            .progress-custom { min-width: 80px; }
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-glass">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm border-0" id="open-sidebar-mobile" style="width: 40px; height: 40px; background: white;">
                    <i class="fas fa-bars" style="color: var(--primary-color);"></i>
                </button>
                <div class="lh-1">
                    <h5 class="m-0 fw-bold" style="color: var(--text-main); font-size: 1.2rem;">📋 Score Details</h5>
                    <small class="text-muted" style="font-size: 0.7rem;">View your itemized scores breakdown</small> 
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block">
                        <div class="fw-bold" style="color: var(--text-main); font-size: 0.9rem;"><?php echo htmlspecialchars($student_full_name); ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">Student</div>
                    </div>
                    
                    <?php if (!empty($profile_pic)): ?>
                        <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="navbar-avatar-img">
                    <?php else: ?>
                        <div class="navbar-avatar-fallback">
                            <?php echo strtoupper(substr($student_full_name, 0, 1)); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="filter-card">
                <form id="filterForm" method="GET">
                    <div class="row g-4">
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-book-open me-1 opacity-75"></i> Step 1: Subject</label>
                            <select name="subject_id" class="form-select" onchange="this.form.submit()">
                                <option value="">— Choose a subject —</option>
                                <?php foreach($subjects as $sub): ?>
                                    <option value="<?php echo $sub['id']; ?>" <?php echo $selected_subject == $sub['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($sub['subject_code'] . ' - ' . $sub['subject_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-calendar-alt me-1 opacity-75"></i> Step 2: Period</label>
                            <select name="period_id" class="form-select" onchange="this.form.submit()" <?php echo empty($selected_subject) ? 'disabled' : ''; ?>>
                                <option value="">— Choose a period —</option>
                                <?php foreach($periods as $per): ?>
                                    <option value="<?php echo $per['id']; ?>" <?php echo $selected_period == $per['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($per['period_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-puzzle-piece me-1 opacity-75"></i> Step 3: Component</label>
                            <select name="component_id" class="form-select" onchange="this.form.submit()" <?php echo empty($selected_period) ? 'disabled' : ''; ?>>
                                <option value="">— Choose a component —</option>
                                <option value="all" <?php echo $selected_component === 'all' ? 'selected' : ''; ?>>📊 All Components</option>
                                <?php foreach($components as $comp): ?>
                                    <option value="<?php echo $comp['id']; ?>" <?php echo $selected_component == $comp['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($comp['component_name']) . ' (' . (int)$comp['weight'] . '%)'; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </form>
            </div>

            <?php if ($selected_component !== '' && !empty($scores)): ?>
                <div class="score-card">
                    <?php if ($selected_component === 'all'): ?>
                        <!-- Grouped by component view -->
                        <?php foreach ($grouped_scores as $comp_name => $comp_scores): ?>
                            <div class="component-group-header">
                                <div class="component-group-title">
                                    <i class="fas fa-layer-group"></i> <?php echo htmlspecialchars($comp_name); ?>
                                </div>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-custom mb-0">
                                    <thead>
                                        <tr>
                                            <th>Assessment Item</th>
                                            <th class="text-center">Score</th>
                                            <th class="text-center">Progress</th>
                                            <th class="text-end">Percentage</th>
                                            <th class="text-end">Equivalent</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($comp_scores as $item): 
                                            // Data Processing
                                            $raw_val = $item['raw_score_check'];
                                            $max = (float)$item['max_score'];
                                            $has_grade = ($raw_val !== null);
                                            
                                            $score_display = $has_grade ? number_format((float)$raw_val, 0) : '-';
                                            $total_display = number_format($max, 0);
                                            
                                            $percent = 0;
                                            if ($has_grade && $max > 0) {
                                                $percent = ((float)$raw_val / $max) * 100;
                                            }
                                            
                                            // Colors
                                            $is_passing = $percent >= 75; 
                                            $bar_class = $is_passing ? 'bg-success' : 'bg-danger'; 
                                            $pill_class = $is_passing ? 'pass' : 'fail';
                                            
                                            // Equiv
                                            $ched_res = convertToChedEquivalent($percent, $ched_scale);
                                            $equiv_val = $ched_res['equiv'];
                                            $equiv_class = ($equiv_val <= 3.0) ? 'equiv-good' : 'equiv-bad';

                                            if (!$has_grade) {
                                                $equiv_val = '-';
                                                $equiv_class = 'equiv-badge text-muted border-0';
                                            }
                                        ?>
                                        <tr>
                                            <td class="fw-bold">
                                                <?php echo htmlspecialchars($item['item_name']); ?>
                                            </td>
                                            
                                            <td class="text-center fw-bold" style="white-space: nowrap;">
                                                <?php echo $score_display; ?> <span class="text-muted fw-normal mx-1">/</span> <?php echo $total_display; ?>
                                            </td>
                                            
                                            <td class="text-center align-middle" style="min-width: 120px;">
                                                <?php if ($has_grade): ?>
                                                    <div class="progress-custom mx-auto">
                                                        <div class="progress-bar-custom <?php echo $bar_class; ?>" style="width: <?php echo $percent; ?>%;"></div>
                                                    </div>
                                                <?php else: ?>
                                                    <span class="badge bg-light text-muted px-3 py-1 rounded-pill">Pending</span>
                                                <?php endif; ?>
                                            </td>
                                            
                                            <td class="text-end">
                                                <?php if ($has_grade): ?>
                                                    <span class="score-pill <?php echo $pill_class; ?>">
                                                        <?php echo number_format($percent, 1); ?>%
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-muted">—</span>
                                                <?php endif; ?>
                                            </td>

                                            <td class="text-end">
                                                <span class="equiv-badge <?php echo $equiv_class; ?>">
                                                    <?php echo $equiv_val; ?>
                                                </span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <!-- Single component view -->
                        <div class="table-responsive">
                            <table class="table table-custom mb-0">
                                <thead>
                                    <tr>
                                        <th>Component</th>
                                        <th>Assessment Item</th>
                                        <th class="text-center">Score</th>
                                        <th class="text-center">Progress</th>
                                        <th class="text-end">Percentage</th>
                                        <th class="text-end">Equivalent</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($scores as $item): 
                                        // Data Processing
                                        $raw_val = $item['raw_score_check'];
                                        $max = (float)$item['max_score'];
                                        $has_grade = ($raw_val !== null);
                                        
                                        $score_display = $has_grade ? number_format((float)$raw_val, 0) : '-';
                                        $total_display = number_format($max, 0);
                                        
                                        $percent = 0;
                                        if ($has_grade && $max > 0) {
                                            $percent = ((float)$raw_val / $max) * 100;
                                        }
                                        
                                        // Colors
                                        $is_passing = $percent >= 75; 
                                        $bar_class = $is_passing ? 'bg-success' : 'bg-danger'; 
                                        $pill_class = $is_passing ? 'pass' : 'fail';
                                        
                                        // Equiv
                                        $ched_res = convertToChedEquivalent($percent, $ched_scale);
                                        $equiv_val = $ched_res['equiv'];
                                        $equiv_class = ($equiv_val <= 3.0) ? 'equiv-good' : 'equiv-bad';

                                        if (!$has_grade) {
                                            $equiv_val = '-';
                                            $equiv_class = 'equiv-badge text-muted border-0';
                                        }
                                    ?>
                                    <tr>
                                        <td class="text-muted small fw-bold" style="white-space: nowrap;">
                                            <?php echo htmlspecialchars($item['component_name']); ?>
                                        </td>
                                        <td class="fw-bold">
                                            <?php echo htmlspecialchars($item['item_name']); ?>
                                        </td>
                                        
                                        <td class="text-center fw-bold" style="white-space: nowrap;">
                                            <?php echo $score_display; ?> <span class="text-muted fw-normal mx-1">/</span> <?php echo $total_display; ?>
                                        </td>
                                        
                                        <td class="text-center align-middle" style="min-width: 120px;">
                                            <?php if ($has_grade): ?>
                                                <div class="progress-custom mx-auto">
                                                    <div class="progress-bar-custom <?php echo $bar_class; ?>" style="width: <?php echo $percent; ?>%;"></div>
                                                </div>
                                            <?php else: ?>
                                                <span class="badge bg-light text-muted px-3 py-1 rounded-pill">Pending</span>
                                            <?php endif; ?>
                                        </td>
                                        
                                        <td class="text-end">
                                            <?php if ($has_grade): ?>
                                                <span class="score-pill <?php echo $pill_class; ?>">
                                                    <?php echo number_format($percent, 1); ?>%
                                                </span>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>

                                        <td class="text-end">
                                            <span class="equiv-badge <?php echo $equiv_class; ?>">
                                                <?php echo $equiv_val; ?>
                                            </span>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            <?php elseif ($selected_component !== ''): ?>
                <div class="empty-state">
                    <div class="mb-4">
                        <i class="fas fa-inbox fa-4x"></i>
                    </div>
                    <h5 class="fw-bold mb-2">No Scores Found</h5>
                    <p class="text-muted mb-0">No assessment items have been graded for this selection yet.</p>
                    <p class="text-muted small mt-2">Check back later or contact your instructor.</p>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <div class="mb-4">
                        <i class="fas fa-filter fa-4x"></i>
                    </div>
                    <h5 class="fw-bold mb-2">Select Filters to View Scores</h5>
                    <p class="text-muted mb-0">Please choose a subject, period, and component above</p>
                    <p class="text-muted small mt-2">to see your detailed score breakdown</p>
                </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Mobile sidebar toggle
    const toggle = document.getElementById("open-sidebar-mobile");
    if(toggle) {
        toggle.onclick = (e) => { 
            e.stopPropagation(); 
            const sidebar = document.getElementById("sidebar-wrapper");
            sidebar.classList.add("active");
            
            // Close when clicking outside
            document.addEventListener('click', function closeSidebar(e) {
                if (!sidebar.contains(e.target) && !toggle.contains(e.target)) {
                    sidebar.classList.remove("active");
                    document.removeEventListener('click', closeSidebar);
                }
            });
        };
    }
</script>
</body>
</html>