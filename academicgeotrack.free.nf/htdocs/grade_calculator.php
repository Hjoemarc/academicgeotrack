<?php
// grade_calculator.php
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

// --- THEME & BRANDING RETRIEVAL ---
$theme_settings = [
    'primary_color' => '#b51a00', 
    'secondary_color' => '#ebb800', 
    'bg_color' => '#f0f8ff',
    'card_bg' => '#ffffff',
    'institution_name' => 'Student Portal'
];

$theme_sql = "SELECT setting_key, setting_value FROM login_customization WHERE is_active = 1";
$theme_result = $conn->query($theme_sql);
if ($theme_result) {
    while ($row = $theme_result->fetch_assoc()) {
        if (isset($theme_settings[$row['setting_key']])) {
            $theme_settings[$row['setting_key']] = $row['setting_value'];
        }
    }
}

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

function convertToChedEquivalent($percentage, $scale) {
    if (!is_numeric($percentage)) return ['equiv' => 'N/A', 'desc' => 'N/A'];
    
    $perc = (float)$percentage;
    foreach ($scale as $range) {
        if ($perc >= $range['min'] - FLOAT_TOLERANCE && $perc <= $range['max'] + FLOAT_TOLERANCE) {
            return ['equiv' => $range['equiv'], 'desc' => $range['desc']];
        }
    }
    return ['equiv' => 5.0, 'desc' => 'Failing']; 
}

// --- DATA RETRIEVAL SETUP ---
$student_user_id = $_SESSION['user_id'];
$student_id_from_db = null;
$student_full_name = $_SESSION['full_name'];
$profile_pic = 'https://via.placeholder.com/150'; 

$selected_subject_id = filter_input(INPUT_GET, 'subject_id', FILTER_VALIDATE_INT);

// SECURE WAY TO HANDLE THE MODE FLAG
$allowed_modes = ['goal', 'whatif', 'both'];
$display_mode = isset($_GET['mode']) && in_array($_GET['mode'], $allowed_modes) ? $_GET['mode'] : 'both';
$hide_sim = ($display_mode === 'goal');

$subjects = [];
$subject_data = [];
$current_subject_name = '-- Select a Subject --';
$grade_projection_enabled = false;

// A. Fetch Student ID and Profile Picture
$sql_student = "
    SELECT s.id, u.profile_pic 
    FROM students s 
    JOIN users u ON s.user_id = u.id 
    WHERE s.user_id = ? LIMIT 1
";
$stmt = $conn->prepare($sql_student);
if ($stmt) {
    $stmt->bind_param("i", $student_user_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $student_id_from_db = $res['id'] ?? 0;
    $profile_pic = $res['profile_pic'] ?: 'https://via.placeholder.com/150';
    $stmt->close();
}

// B. Fetch Enrolled Subjects for Dropdown
if ($student_id_from_db) {
    $sql_subs = "
        SELECT s.id, s.subject_name, s.subject_code, s.teacher_id 
        FROM enrollments e
        JOIN subjects s ON e.subject_id = s.id
        WHERE e.student_id = ? 
          AND e.status = 'Enrolled' 
          AND s.status = 'active'
    ";
    $stmt_subs = $conn->prepare($sql_subs);
    if ($stmt_subs) {
        $stmt_subs->bind_param("i", $student_id_from_db);
        $stmt_subs->execute();
        $result_subs = $stmt_subs->get_result();
        while ($row = $result_subs->fetch_assoc()) {
            $subjects[] = $row;
            if ($row['id'] == $selected_subject_id) {
                $current_subject_name = htmlspecialchars($row['subject_name']); 
            }
        }
        $stmt_subs->close();
    }
}

// --- LOG PAGE VIEW & SUBJECT SELECTION (AUDIT TRAIL) ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $student_user_id) {
    if ($selected_subject_id && $current_subject_name !== '-- Select a Subject --') {
        log_audit_action($conn, $student_user_id, 'use_grade_calculator', "Used Grade Projector for subject: '{$current_subject_name}' in mode: {$display_mode}");
    } elseif (!$selected_subject_id) {
        log_audit_action($conn, $student_user_id, 'view_grade_calculator', "Viewed the main Grade Projector page");
    }
}
// -------------------------------------------------------

// C. Check Grade Projection Settings
if ($selected_subject_id && $student_id_from_db) {
    $system_sql = "SELECT setting_value FROM student_settings WHERE setting_key = 'enable_grade_projection' AND is_active = 1";
    $system_result = $conn->query($system_sql);
    $system_setting = $system_result->fetch_assoc();
    
    if (!$system_setting || $system_setting['setting_value'] == '0') {
        $grade_projection_enabled = false;
    } else {
        $teacher_sql = "SELECT teacher_id FROM subjects WHERE id = ?";
        $stmt = $conn->prepare($teacher_sql);
        $stmt->bind_param("i", $selected_subject_id);
        $stmt->execute();
        $teacher_result = $stmt->get_result();
        $subject_data_teacher = $teacher_result->fetch_assoc();
        $stmt->close();
        
        $teacher_id = $subject_data_teacher['teacher_id'] ?? 0;
        
        if ($teacher_id) {
            $teacher_sql = "SELECT setting_value FROM teacher_settings WHERE teacher_id = ? AND subject_id = ? AND setting_key = 'enable_grade_projection'";
            $stmt = $conn->prepare($teacher_sql);
            $stmt->bind_param("ii", $teacher_id, $selected_subject_id);
            $stmt->execute();
            $teacher_result = $stmt->get_result();
            $teacher_setting = $teacher_result->fetch_assoc();
            $stmt->close();
            
            if ($teacher_setting && $teacher_setting['setting_value'] == '0') {
                $grade_projection_enabled = false;
            } else {
                $grade_projection_enabled = true;
            }
        } else {
            $grade_projection_enabled = false;
        }
    }
}

// D. Fetch Grade Structure WITH ACTUAL STUDENT SCORES
if ($selected_subject_id && $grade_projection_enabled) {
    $sql_calc = "
        SELECT 
            gp.id AS period_id, 
            gp.period_name, 
            gp.weight AS period_weight,
            gc.id AS component_id, 
            gc.component_name, 
            gc.weight AS component_weight,
            gc.default_total_score,
            sg.score AS actual_score,
            sg.total AS actual_total
        FROM subjects s
        JOIN grade_periods gp ON s.id = gp.subject_id
        JOIN grade_components gc ON gp.id = gc.period_id
        LEFT JOIN student_grades sg ON gc.id = sg.component_id AND sg.student_id = ?
        WHERE s.id = ?
        ORDER BY gp.id, gc.id
    ";
    
    $stmt_calc = $conn->prepare($sql_calc);
    if ($stmt_calc) {
        $stmt_calc->bind_param("ii", $student_id_from_db, $selected_subject_id);
        $stmt_calc->execute();
        $raw_data = $stmt_calc->get_result();

        while ($row = $raw_data->fetch_assoc()) {
            $p_id = $row['period_id'];
            if (!isset($subject_data[$p_id])) {
                $subject_data[$p_id] = [
                    'name' => $row['period_name'],
                    'weight' => (float)$row['period_weight'],
                    'components' => []
                ];
            }
            
            $current_score = ($row['actual_score'] !== null) ? (float)$row['actual_score'] : null;
            $current_total = ($row['actual_total'] !== null) ? (float)$row['actual_total'] : (float)$row['default_total_score'];
            $is_recorded = ($row['actual_score'] !== null);

            $subject_data[$p_id]['components'][] = [
                'id' => $row['component_id'],
                'name' => $row['component_name'],
                'weight' => (float)$row['component_weight'],
                'current_score' => $current_score,
                'current_total' => $current_total,
                'is_recorded' => $is_recorded
            ];
        }
        $stmt_calc->close();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Grade Projector - <?php echo $theme_settings['institution_name']; ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <style>
        :root {
            --primary-color: <?php echo $theme_settings['primary_color']; ?>;
            --secondary-color: <?php echo $theme_settings['secondary_color']; ?>;
            --bg-body: <?php echo $theme_settings['bg_color']; ?>;
            
            --text-main: #1e293b;
            --text-light: #64748b;
            --glass-bg: rgba(255, 255, 255, 0.95);
            --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
            --gradient-primary: linear-gradient(135deg, var(--primary-color) 0%, #8a1300 100%);
        }

        body { 
            background-color: var(--bg-body); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: var(--text-main); 
            overflow-x: hidden;
            background-image: radial-gradient(rgba(181, 26, 0, 0.05) 1px, transparent 1px);
            background-size: 20px 20px;
        }

        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { 
            width: 100%; 
            transition: margin 0.3s ease-in-out; 
            min-height: 100vh; 
            margin-left: 280px; 
        }
        @media (max-width: 991.98px) { 
            #page-content-wrapper { margin-left: 0; } 
        }

        .navbar-glass { 
            background: var(--glass-bg); 
            backdrop-filter: blur(10px); 
            border-bottom: 1px solid rgba(0,0,0,0.05); 
            position: sticky; 
            top: 0; 
            z-index: 1000; 
        }

        .avatar-circle { 
            width: 48px; 
            height: 48px; 
            background: var(--primary-color); 
            color: white; 
            border-radius: 50%; 
            display: flex; 
            align-items: center; 
            justify-content: center; 
            font-weight: 700; 
            font-size: 1rem;
            overflow: hidden; 
            border: 2px solid #fff; 
            box-shadow: 0 2px 8px rgba(0,0,0,0.1); 
            flex-shrink: 0; 
        }
        .avatar-circle img { 
            width: 100%; 
            height: 100%; 
            object-fit: cover; 
        }

        .control-bar {
            position: sticky; top: 0; z-index: 100; background: var(--glass-bg); backdrop-filter: blur(12px);
            border-bottom: 1px solid rgba(0,0,0,0.08); padding: 0.8rem 1.5rem; box-shadow: 0 4px 12px -2px rgba(0, 0, 0, 0.08);
            display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 1rem;
        }

        .subject-selector { flex: 1; min-width: 220px; max-width: 320px; }
        .subject-selector select {
            width: 100%; padding: 0.5rem 1rem; border-radius: 10px; border: 2px solid #e2e8f0; font-size: 0.9rem; font-weight: 600; cursor: pointer;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' fill='%23b51a00' viewBox='0 0 16 16'%3E%3Cpath d='M7.247 11.14 2.451 5.658C1.885 5.013 2.345 4 3.204 4h9.592a1 1 0 0 1 .753 1.659l-4.796 5.48a1 1 0 0 1-1.506 0z'/%3E%3C/svg%3E");
            background-repeat: no-repeat; background-position: right 1rem center; background-size: 14px; appearance: none;
        }

        .desktop-simulator-controls {
            white-space: nowrap;
            flex-shrink: 0;
        }

        .result-pill {
            display: flex; align-items: center; gap: 15px; background: #ffffff; padding: 0.5rem 1rem;
            border-radius: 12px; border: 1px solid #e2e8f0; box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05); min-width: 240px; flex-shrink: 0;
        }
        .result-label { font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px; color: var(--text-light); font-weight: 700; margin-bottom: 2px;}
        .result-value { font-size: 1.6rem; font-weight: 900; line-height: 1; letter-spacing: -0.5px;}
        .result-equiv { border-left: 2px solid #f1f5f9; padding-left: 15px;}
        .result-equiv-number { font-size: 1.4rem; font-weight: 900; line-height: 1;}
        .result-equiv-desc { font-size: 0.65rem; font-weight: 700; text-transform: uppercase; margin-top: 2px;}

        .grade-excellent { color: #059669 !important; }
        .grade-good { color: #2563eb !important; }
        .grade-satisfactory { color: #d97706 !important; }
        .grade-failing { color: #dc2626 !important; }

        .clean-card { background: white; border: 1px solid #e2e8f0; border-radius: 16px; box-shadow: var(--card-shadow); height: 100%; display: flex; flex-direction: column; overflow: hidden; position: relative;}
        .module-header { background: var(--gradient-primary); padding: 1rem 1.25rem; display: flex; justify-content: space-between; align-items: center; color: white;}
        .module-title { font-weight: 700; font-size: 1.05rem; }
        .weight-badge { background: rgba(255, 255, 255, 0.2); font-size: 0.75rem; padding: 4px 10px; border-radius: 8px; font-weight: 700; border: 1px solid rgba(255, 255, 255, 0.3);}

        .comp-row { padding: 0.8rem 1.25rem; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #f1f5f9; gap: 10px; }
        .comp-details { flex: 1; min-width: 0; }
        .comp-name { font-weight: 700; font-size: 0.9rem; color: var(--text-main); display: block; margin-bottom: 2px;}
        .comp-sub { font-size: 0.75rem; color: var(--text-light); font-weight: 500;}

        /* Wider Inputs */
        .comp-inputs { display: flex; align-items: center; gap: 4px; background: #f8fafc; padding: 6px 10px; border-radius: 10px; border: 1px solid #e2e8f0;}
        .comp-inputs input { width: 65px; background: transparent; border: none; text-align: center; font-size: 1rem; font-weight: 700; padding: 2px; -moz-appearance: textfield;}
        .comp-inputs input:focus { outline: none; color: var(--primary-color); }
        .comp-inputs span { color: #94A3B8; font-size: 0.9rem; user-select: none; }

        /* Side-by-side stats for laptop */
        .comp-stats { 
            display: flex; 
            align-items: center; 
            justify-content: flex-end; 
            gap: 12px; 
            min-width: 140px; 
            text-align: right; 
        }
        .comp-percent { font-size: 1rem; font-weight: 800; display: block; margin: 0; }
        .comp-equiv { font-size: 0.8rem; font-weight: 800; padding: 4px 8px; border-radius: 6px; border: 1px solid transparent; display: inline-block; margin: 0; }
        
        .recorded-badge { font-size: 0.6rem; padding: 2px 5px; border-radius: 4px; background-color: rgba(16, 185, 129, 0.1); color: #10b981; margin-left: 4px; vertical-align: middle;}
        .module-footer { background-color: #f8fafc; padding: 1rem 1.25rem; border-top: 1px solid #e2e8f0; font-size: 0.85rem; display: flex; justify-content: space-between; align-items: center; font-weight: 700; border-radius: 0 0 16px 16px;}
        .module-grade { color: var(--primary-color); font-size: 1rem; display: flex; align-items: center; gap: 8px;}

        .periods-grid { display: grid; grid-template-columns: 1fr; gap: 1.5rem; }
        
        .info-note, .warning-note { padding: 1rem 1.25rem; border-radius: 12px; font-size: 0.85rem; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 12px; }
        .info-note { background: linear-gradient(135deg, #fff1f0 0%, #fff8f8 100%); color: var(--primary-color); border: 1px solid rgba(181, 26, 0, 0.1); }
        .warning-note { background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%); color: #92400e; border: 1px solid #fcd34d; }
        .info-note i, .warning-note i { width: 36px; height: 36px; font-size: 1.1rem; border-radius: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; color: white;}
        .info-note i { background: var(--primary-color); }
        .warning-note i { background: var(--secondary-color); }
        
        /* Reset button general styling */
        .reset-btn { background: #fff; border: 1px solid #e2e8f0; color: #475569; padding: 0.4rem 0.8rem; border-radius: 8px; font-size: 0.8rem; font-weight: 700; transition: all 0.2s; white-space: nowrap;}
        .reset-btn:hover { background: #f8fafc; border-color: var(--primary-color); color: var(--primary-color); }

        /* Mobile specific stacking for stats and buttons */
        @media (max-width: 991.98px) {
            .control-bar { padding: 1rem; flex-direction: column; align-items: stretch; gap: 0.5rem;}
            .subject-selector { max-width: 100%; order: 2; }
            .desktop-simulator-controls { display: none !important; }
            .mobile-result-wrapper { order: 3; display: flex; flex-direction: column; width: 100%; gap: 10px; margin-top: 0.5rem; }
            .result-pill { min-width: auto; width: 100%; justify-content: space-between; }
        }
        
        @media (max-width: 767.98px) {
            .comp-stats { flex-direction: column; align-items: flex-end; gap: 4px; min-width: 90px; }
            .comp-inputs input { width: 50px; }
        }
        
        .empty-state { text-align: center; padding: 3rem 1rem; color: #94a3b8; max-width: 400px; margin: 0 auto;}
        .empty-state i { font-size: 3rem; margin-bottom: 1rem; opacity: 0.5; color: var(--primary-color);}
        
        @keyframes fadeInUp { from { opacity: 0; transform: translateY(15px); } to { opacity: 1; transform: translateY(0); } }
        .fade-in-up { animation: fadeInUp 0.5s ease forwards; opacity: 0;}
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-glass px-3 py-3">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm border-0" id="open-sidebar-mobile" style="width: 40px; height: 40px;">
                    <i class="fas fa-bars"></i>
                </button>
                <div class="lh-1">
                    <h5 class="m-0 fw-bold text-dark">Grade Projector</h5>
                    <small class="text-muted" style="font-size: 0.75rem;"><?php echo $current_subject_name; ?></small> 
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($student_full_name); ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">Student</div>
                    </div>
                    <div class="avatar-circle shadow-sm">
                        <?php if (isset($profile_pic) && !empty($profile_pic)): ?>
                            <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile Picture">
                        <?php else: ?>
                            <?php echo strtoupper(substr($student_full_name, 0, 1)); ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </nav>
        
        <div class="control-bar d-lg-flex d-none fade-in-up" style="animation-delay: 0s;">
            <h2 class="fw-bold text-dark m-0" style="font-size: 1.2rem;">Grade Projector</h2>
            
            <div class="subject-selector">
                <select id="subject_id" onchange="handleSubjectSelect(this)">
                    <option value="">-- Select a Subject to Calculate --</option>
                    <?php foreach ($subjects as $s): ?>
                        <option value="<?= $s['id'] ?>" <?= $s['id'] == $selected_subject_id ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s['subject_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="d-flex align-items-center gap-2 flex-wrap justify-content-end">
                <?php if ($selected_subject_id && !empty($subject_data)): ?>
                <div class="d-flex align-items-center bg-light px-3 py-2 rounded-3 border desktop-simulator-controls" id="desktop-sim-controls" style="<?= $hide_sim ? 'display:none !important;' : '' ?>">
                    <i class="fas fa-magic text-warning me-2 fs-5"></i>
                    <div class="me-3 lh-sm">
                        <strong class="d-block text-dark" style="font-size: 0.8rem;">Interactive Simulator</strong>
                        <span class="text-muted" style="font-size: 0.7rem;">Edit scores to simulate</span>
                    </div>
                    <button type="button" class="btn btn-danger btn-sm fw-bold shadow-sm reset-btn-global" onclick="resetAllScores()" style="border-radius: 8px;">
                        <i class="fas fa-undo-alt me-1"></i> Reset
                    </button>
                </div>
                <?php endif; ?>

                <div class="result-pill" id="resultPill" style="<?= $hide_sim ? 'display:none;' : '' ?>">
                    <div>
                        <div class="result-label">Projected Final Grade</div>
                        <div class="result-value" id="final_grade_display">0.00%</div>
                    </div>
                    <div class="result-equiv">
                        <div class="result-equiv-number" id="final_equiv_display">N/A</div>
                        <div class="result-equiv-desc" id="final_desc_display">N/A</div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="container-fluid px-4 py-3 d-lg-none fade-in-up" style="animation-delay: 0s;">
            <div class="d-flex flex-column gap-2">
                <div class="subject-selector w-100">
                    <select id="subject_id_mobile" onchange="handleSubjectSelect(this)">
                        <option value="">-- Select a Subject --</option>
                        <?php foreach ($subjects as $s): ?>
                            <option value="<?= $s['id'] ?>" <?= $s['id'] == $selected_subject_id ? 'selected' : '' ?>>
                                <?= htmlspecialchars($s['subject_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mobile-result-wrapper" id="mobile-result-wrapper" style="<?= $hide_sim ? 'display:none;' : 'display:flex;' ?>">
                    <?php if ($selected_subject_id && !empty($subject_data)): ?>
                    <div class="d-flex justify-content-between align-items-center bg-light p-2 rounded-3 border w-100" id="mobile-sim-controls" style="<?= $hide_sim ? 'display:none !important;' : '' ?>">
                        <div>
                            <i class="fas fa-magic text-warning mx-1"></i>
                            <span class="text-dark fw-bold" style="font-size:0.75rem;">Edit scores to simulate</span>
                        </div>
                        <button type="button" class="btn btn-danger btn-sm py-1 px-3 shadow-sm fw-bold reset-btn-global" onclick="resetAllScores()" style="border-radius: 8px;">
                            <i class="fas fa-undo-alt me-1"></i> Reset
                        </button>
                    </div>
                    <?php endif; ?>

                    <div class="result-pill w-100" id="resultPillMobile">
                        <div>
                            <div class="result-label">Projected Final Grade</div>
                            <div class="result-value" id="final_grade_display_mobile">0.00%</div>
                        </div>
                        <div class="result-equiv">
                            <div class="result-equiv-number" id="final_equiv_display_mobile">N/A</div>
                            <div class="result-equiv-desc" id="final_desc_display_mobile">N/A</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="container-fluid px-4 py-3">
            
            <?php if ($selected_subject_id && !$grade_projection_enabled): ?>
                <div class="warning-note fade-in-up" style="background: #fff5f5; border-color: #feb2b2; color: #c53030; animation-delay: 0.1s;">
                    <i class="fas fa-ban" style="background: #e53e3e;"></i>
                    <div>
                        <strong>Grade Projection Disabled</strong><br>
                        The grade projection feature is currently disabled for this subject by your instructor.
                    </div>
                </div>
                
            <?php elseif ($selected_subject_id && !empty($subject_data)): ?>

                <div class="clean-card fade-in-up mb-4" id="goal_planner_card" style="background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%); color: white; border: none; animation-delay: 0.1s; <?= ($display_mode === 'whatif') ? 'display:none;' : '' ?>">
                    <div class="p-3">
                        <div class="d-flex align-items-center mb-2">
                            <i class="fas fa-bullseye text-warning me-2 fs-5"></i>
                            <h6 class="fw-bold m-0 text-white">Target Grade Goal Planner</h6>
                        </div>
                        <p class="small text-light mb-3" style="opacity: 0.8;">Select your target grade and find out exactly what estimated score you need on your remaining blank items to achieve it.</p>
                        
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="small text-light mb-1 fw-bold" style="font-size: 0.75rem;">Target Grade:</label>
                                <select id="goal_target" class="form-select form-select-sm border-secondary text-white fw-bold" style="background: rgba(255,255,255,0.1);">
                                    <option value="97">1.00 (Excellent - 97%+)</option>
                                    <option value="94">1.25 (Very Good - 94%+)</option>
                                    <option value="91">1.50 (Very Good - 91%+)</option>
                                    <option value="88">1.75 (Good - 88%+)</option>
                                    <option value="85">2.00 (Good - 85%+)</option>
                                    <option value="82">2.25 (Satisfactory - 82%+)</option>
                                    <option value="79">2.50 (Satisfactory - 79%+)</option>
                                    <option value="76">2.75 (Passing - 76%+)</option>
                                    <option value="75" selected>3.00 (Passing - 75%+)</option>
                                </select>
                            </div>
                            <div class="col-md-5">
                                <label class="small text-light mb-1 fw-bold" style="font-size: 0.75rem;">What do I need in:</label>
                                <select id="goal_period" class="form-select form-select-sm border-secondary text-white fw-bold" style="background: rgba(255,255,255,0.1);">
                                    <option value="">-- Select Option --</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <button type="button" class="btn btn-warning btn-sm w-100 fw-bold shadow-sm" onclick="runPeriodGoalSeek()">Calculate</button>
                            </div>
                        </div>
                    </div>
                </div>
                
                <form id="calculator_form" style="<?= $hide_sim ? 'display:none;' : '' ?>">
                    
                    <div class="d-none d-lg-flex justify-content-between align-items-center mb-3 mt-4 px-1">
                        <h6 class="fw-bold text-dark m-0"><i class="fas fa-sliders-h text-primary me-2"></i>What-If Analysis Simulator</h6>
                        <button type="button" class="btn btn-outline-danger btn-sm fw-bold px-3 shadow-sm reset-btn-global" onclick="resetAllScores()" style="border-radius: 8px;">
                            <i class="fas fa-undo-alt me-1"></i> Reset Scores
                        </button>
                    </div>

                    <div class="periods-grid">
                        <?php 
                        $delay = 0.2;
                        foreach ($subject_data as $p_id => $period): ?>
                            <div class="clean-card period-section fade-in-up" data-period-weight="<?= $period['weight'] ?>" style="animation-delay: <?= $delay ?>s;">
                                <div class="module-header">
                                    <span class="module-title period-name-label"><?= htmlspecialchars($period['name']) ?></span>
                                    <span class="weight-badge"><?= $period['weight'] ?>% of Final</span>
                                </div>
                                
                                <div class="module-body">
                                    <?php foreach ($period['components'] as $comp): ?>
                                        <div class="comp-row" data-comp-weight="<?= $comp['weight'] ?>">
                                            <div class="comp-details">
                                                <span class="comp-name">
                                                    <?= htmlspecialchars($comp['name']) ?>
                                                    <?php if($comp['is_recorded']): ?>
                                                        <span class="recorded-badge" title="This grade is saved in the database">RECORDED</span>
                                                    <?php endif; ?>
                                                </span>
                                                <span class="comp-sub">Weight: <?= $comp['weight'] ?>%</span>
                                            </div>
                                            <div class="comp-inputs">
                                                <input type="hidden" class="db-score" value="<?= $comp['current_score'] !== null ? round((float)$comp['current_score']) : '' ?>">
                                                <input type="hidden" class="db-total" value="<?= $comp['current_total'] !== null ? round((float)$comp['current_total']) : '' ?>">

                                                <input type="number" class="calc-input score-input" 
                                                    value="<?= $comp['current_score'] !== null ? round((float)$comp['current_score']) : '' ?>" 
                                                    placeholder="-" min="0" step="1">
                                                <span>/</span>
                                                <input type="number" class="calc-input total-input" 
                                                    value="<?= $comp['current_total'] !== null ? round((float)$comp['current_total']) : '' ?>" 
                                                    placeholder="Total" min="1" step="1">
                                            </div>
                                            <div class="comp-stats">
                                                <span class="comp-percent" data-color-indicator="true">0%</span>
                                                <span class="comp-equiv bg-light text-muted">N/A</span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="module-footer">
                                    <span>Period Contrib: <strong class="period-contribution">0.00</strong>%</span>
                                    <span class="module-grade">
                                        <span class="period-grade-raw">0.00</span>% 
                                        <span class="period-equiv comp-equiv bg-light text-muted" style="font-size:0.75rem;">N/A</span>
                                    </span>
                                </div>
                            </div>
                        <?php 
                        $delay += 0.1;
                        endforeach; ?>
                    </div>
                </form>

            <?php elseif ($selected_subject_id && $grade_projection_enabled): ?>
                <div class="warning-note fade-in-up" style="animation-delay: 0.1s;">
                    <i class="fas fa-exclamation-triangle"></i>
                    <div>
                        <strong>Grading Structure Not Configured</strong><br>
                        Grade projection is enabled for this subject, but the grading periods and components 
                        have not been set up by your instructor yet.
                    </div>
                </div>
            <?php else: ?>
                <div class="empty-state fade-in-up" style="animation-delay: 0.1s;">
                    <i class="fas fa-calculator"></i>
                    <h5 class="fw-bold text-dark">Start Calculating</h5>
                    <p class="small text-muted mb-4">Select a subject to begin projecting your final grade.</p>
                    <button type="button" class="btn btn-primary fw-bold px-4 py-2 shadow-sm" onclick="startWizard()" style="border-radius: 10px;">
                        <i class="fas fa-magic me-2"></i> Start Projection Wizard
                    </button>
                </div>
            <?php endif; ?>
            
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
<script>
    // --- SIDEBAR TOGGLE ---
    const toggle = document.getElementById("open-sidebar-mobile");
    if(toggle) {
        toggle.onclick = (e) => { 
            e.stopPropagation(); 
            document.getElementById("sidebar-wrapper").classList.add("active"); 
        };
    }
    
    // --- WIZARD LOGIC ---
    async function startWizard() {
        const subjects = {
            <?php foreach($subjects as $s): ?>
            "<?= $s['id'] ?>": "<?= addslashes(htmlspecialchars($s['subject_name'])) ?>",
            <?php endforeach; ?>
        };
        
        if (Object.keys(subjects).length === 0) {
            Swal.fire({ icon: 'warning', title: 'No Subjects', text: 'You are not enrolled in any active subjects.', confirmButtonColor: 'var(--primary-color)'});
            return;
        }

        const { value: subjectId } = await Swal.fire({
            title: 'Select Subject',
            input: 'select',
            inputOptions: subjects,
            inputPlaceholder: '-- Select a Subject --',
            showCancelButton: true,
            confirmButtonColor: 'var(--primary-color)',
            cancelButtonColor: '#64748b'
        });

        if (subjectId) {
            triggerModeSelection(subjectId);
        }
    }

    function handleSubjectSelect(selectElement) {
        const subjectId = selectElement.value;
        if (!subjectId) return;
        triggerModeSelection(subjectId);
    }

    function triggerModeSelection(subjectId) {
        Swal.fire({
            title: 'Select Analysis Mode',
            input: 'radio',
            inputOptions: {
                'goal': 'Target Grade Goal Planner',
                'whatif': 'What-If Analysis (Projection)',
                'both': 'Show Both'
            },
            inputValue: 'both',
            showCancelButton: true,
            confirmButtonText: 'Continue <i class="fas fa-arrow-right ms-1"></i>',
            confirmButtonColor: 'var(--primary-color)',
            cancelButtonColor: '#64748b'
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = `grade_calculator.php?subject_id=${subjectId}&mode=${result.value}`;
            } else {
                const ds = document.getElementById('subject_id');
                const ms = document.getElementById('subject_id_mobile');
                if (ds) ds.value = "<?= $selected_subject_id ?? '' ?>";
                if (ms) ms.value = "<?= $selected_subject_id ?? '' ?>";
            }
        });
    }

    // --- GRADING SCALE & CALCULATOR LOGIC ---
    const chedScale = [
        { min: 97.00, equiv: 1.0, label: 'Excellent', color: 'grade-excellent' },
        { min: 94.00, equiv: 1.25, label: 'Very Good', color: 'grade-excellent' },
        { min: 91.00, equiv: 1.5, label: 'Very Good', color: 'grade-excellent' },
        { min: 88.00, equiv: 1.75, label: 'Good', color: 'grade-good' },
        { min: 85.00, equiv: 2.0, label: 'Good', color: 'grade-good' },
        { min: 82.00, equiv: 2.25, label: 'Satisfactory', color: 'grade-satisfactory' },
        { min: 79.00, equiv: 2.5, label: 'Satisfactory', color: 'grade-satisfactory' },
        { min: 76.00, equiv: 2.75, label: 'Passing', color: 'grade-satisfactory' },
        { min: 75.00, equiv: 3.0, label: 'Passing', color: 'grade-satisfactory' },
        { min: 0.00, equiv: 5.0, label: 'Failing', color: 'grade-failing' }
    ];

    function getEquivalent(grade) {
        grade = parseFloat(grade);
        for (let range of chedScale) {
            if (grade >= range.min - 0.001) {
                return {
                    equiv: range.equiv.toFixed(2), 
                    label: range.label,
                    color: range.color
                };
            }
        }
        return {
            equiv: '5.00',
            label: 'Failing',
            color: 'grade-failing'
        };
    }

    function getGradeColor(grade) {
        if (grade >= 90) return 'grade-excellent';
        if (grade >= 80) return 'grade-good';
        if (grade >= 75) return 'grade-satisfactory';
        return 'grade-failing';
    }

    function calculate() {
        let totalSubjectGrade = 0;

        document.querySelectorAll('.period-section').forEach((period, pIndex) => {
            const periodWeight = parseFloat(period.getAttribute('data-period-weight') || 0);
            let periodWeightedScoreSum = 0;
            let totalComponentWeight = 0;

            period.querySelectorAll('.comp-row').forEach(comp => {
                const compWeight = parseFloat(comp.getAttribute('data-comp-weight') || 0);
                const scoreInput = comp.querySelector('.score-input');
                const totalInput = comp.querySelector('.total-input');
                const percentDisplay = comp.querySelector('.comp-percent');
                const equivDisplay = comp.querySelector('.comp-equiv');

                let score = parseInt(scoreInput.value, 10);
                if (isNaN(score)) score = 0;
                
                let total = parseInt(totalInput.value, 10);
                if (isNaN(total) || total <= 0) total = 100; 
                
                let percent = (score / total) * 100;
                if (percent < 0) percent = 0;

                // Display percentages and Component CHED Equivalents
                if (scoreInput.value === '') {
                     percentDisplay.textContent = '-%';
                     percentDisplay.className = 'comp-percent text-muted';
                     equivDisplay.textContent = '-';
                     equivDisplay.className = 'comp-equiv bg-light text-muted border-0';
                } else {
                    percentDisplay.textContent = percent.toFixed(2) + '%';
                    percentDisplay.className = 'comp-percent ' + getGradeColor(percent);
                    
                    const compEq = getEquivalent(percent);
                    equivDisplay.textContent = compEq.equiv;
                    equivDisplay.className = 'comp-equiv ' + compEq.color;
                    equivDisplay.style.backgroundColor = 'rgba(0,0,0,0.03)';
                    equivDisplay.style.borderColor = 'currentColor';
                }

                let weightedContribution = percent * (compWeight / 100);
                periodWeightedScoreSum += weightedContribution;
                totalComponentWeight += compWeight;
            });

            if (totalComponentWeight > 0) {
                periodWeightedScoreSum = periodWeightedScoreSum * (100 / totalComponentWeight);
            }

            // Update Period Footer
            const periodGrade = periodWeightedScoreSum;
            const periodContrib = (periodGrade * periodWeight) / 100;
            
            const periodGradeEl = period.querySelector('.period-grade-raw');
            const periodContribEl = period.querySelector('.period-contribution');
            const periodEquivEl = period.querySelector('.period-equiv');
            
            periodGradeEl.textContent = periodGrade.toFixed(2);
            periodGradeEl.className = 'period-grade-raw ' + getGradeColor(periodGrade);
            periodContribEl.textContent = periodContrib.toFixed(2);

            // Set Period CHED Equivalent
            const pEq = getEquivalent(periodGrade);
            periodEquivEl.textContent = pEq.equiv;
            periodEquivEl.className = 'period-equiv comp-equiv ' + pEq.color;
            periodEquivEl.style.backgroundColor = 'rgba(0,0,0,0.03)';
            periodEquivEl.style.borderColor = 'currentColor';
            
            totalSubjectGrade += periodContrib;
        });

        // Update Final Results
        const resultData = getEquivalent(totalSubjectGrade);
        const displays = [
            { 
                grade: document.getElementById('final_grade_display'), 
                equiv: document.getElementById('final_equiv_display'),
                desc: document.getElementById('final_desc_display')
            },
            { 
                grade: document.getElementById('final_grade_display_mobile'), 
                equiv: document.getElementById('final_equiv_display_mobile'),
                desc: document.getElementById('final_desc_display_mobile')
            }
        ];

        displays.forEach(display => {
            if (display.grade) {
                display.grade.textContent = totalSubjectGrade.toFixed(2) + '%';
                display.grade.className = 'result-value ' + resultData.color;
            }
            if (display.equiv) {
                display.equiv.textContent = resultData.equiv;
                display.equiv.className = 'result-equiv-number ' + resultData.color;
            }
            if (display.desc) {
                display.desc.textContent = resultData.label;
                display.desc.className = 'result-equiv-desc ' + resultData.color;
            }
        });
    }

    function resetAllScores() {
        document.querySelectorAll('.comp-row').forEach(row => {
            const dbScore = row.querySelector('.db-score').value;
            const dbTotal = row.querySelector('.db-total').value;
            
            const scoreInput = row.querySelector('.score-input');
            const totalInput = row.querySelector('.total-input');
            
            scoreInput.value = dbScore;
            totalInput.value = dbTotal;
        });
        
        calculate();
        
        document.querySelectorAll('.reset-btn-global').forEach(resetBtn => {
            const originalHTML = resetBtn.innerHTML;
            resetBtn.innerHTML = '<i class="fas fa-check me-1"></i> Restored';
            
            // Just apply a success color temporarily
            resetBtn.style.setProperty('background-color', '#10b981', 'important');
            resetBtn.style.setProperty('color', '#fff', 'important');
            resetBtn.style.setProperty('border-color', '#10b981', 'important');
            
            setTimeout(() => {
                resetBtn.innerHTML = originalHTML;
                resetBtn.style.removeProperty('background-color');
                resetBtn.style.removeProperty('color');
                resetBtn.style.removeProperty('border-color');
            }, 1500);
        });
    }

    // --- TARGET GRADE PLANNER LOGIC ---
    function populateGoalSelect() {
        const periodSelect = document.getElementById('goal_period');
        if (!periodSelect) return;
        
        periodSelect.innerHTML = '<option value="">-- Select Option --</option>';

        // Add Overall Option
        const overallOption = document.createElement('option');
        overallOption.value = 'overall';
        overallOption.setAttribute('data-name', 'Overall Final Grade');
        overallOption.textContent = 'Overall Final Grade (All Remaining Components)';
        periodSelect.appendChild(overallOption);

        // Add options for each period individually
        document.querySelectorAll('.period-section').forEach((period, pIndex) => {
            const periodName = period.querySelector('.period-name-label').textContent.trim();
            const periodWeight = parseFloat(period.getAttribute('data-period-weight') || 0);
            
            const option = document.createElement('option');
            option.value = 'period_' + pIndex;
            option.setAttribute('data-name', periodName + ' Grade');
            option.setAttribute('data-weight', periodWeight);
            option.textContent = periodName + ' Grade (Remaining Components)';
            periodSelect.appendChild(option);
        });
    }

    function runPeriodGoalSeek() {
        const targetGrade = parseFloat(document.getElementById('goal_target').value);
        const periodSelect = document.getElementById('goal_period');
        const selectedValue = periodSelect.value;

        if (selectedValue === "") {
            Swal.fire({
                icon: 'warning',
                title: 'Missing Selection',
                text: 'Please select what period you want to check.',
                confirmButtonColor: 'var(--primary-color)'
            });
            return;
        }

        const selectedOption = periodSelect.options[periodSelect.selectedIndex];
        const scopeName = selectedOption.getAttribute('data-name');
        let targetGradeText = document.getElementById('goal_target').options[document.getElementById('goal_target').selectedIndex].text.split(' ')[0];

        let earnedScore = 0;
        let availableWeight = 0;
        let emptyComponents = [];

        document.querySelectorAll('.period-section').forEach((period, pIndex) => {
            const periodWeight = parseFloat(period.getAttribute('data-period-weight') || 0); // out of 100
            const pName = period.querySelector('.period-name-label').textContent.trim();
            
            let sumCompWeights = 0;
            period.querySelectorAll('.comp-row').forEach(comp => {
                sumCompWeights += parseFloat(comp.getAttribute('data-comp-weight') || 0);
            });
            if(sumCompWeights === 0) sumCompWeights = 100;

            period.querySelectorAll('.comp-row').forEach((comp) => {
                const compName = comp.querySelector('.comp-name').childNodes[0].textContent.trim();
                const rawCompWeight = parseFloat(comp.getAttribute('data-comp-weight') || 0);
                const normalizedCompWeight = (rawCompWeight / sumCompWeights) * 100; // e.g., 20 out of 100

                const scoreInput = comp.querySelector('.score-input');
                const totalInput = comp.querySelector('.total-input');
                let total = parseInt(totalInput.value, 10) || 100;

                let isTargetScope = (selectedValue === 'overall') || (selectedValue === 'period_' + pIndex);

                if (scoreInput.value === '') {
                    // Blank component
                    if (isTargetScope) {
                        let weightContrib = (selectedValue === 'overall') 
                            ? (normalizedCompWeight / 100) * (periodWeight / 100) * 100
                            : normalizedCompWeight;
                            
                        availableWeight += weightContrib;
                        
                        emptyComponents.push({
                            name: compName + ' (' + pName + ')',
                            total: total,
                            weight: weightContrib,
                            inputRef: scoreInput
                        });
                    }
                } else {
                    // Filled component
                    let score = parseInt(scoreInput.value, 10);
                    if (isNaN(score)) score = 0;
                    let percentage = (score / total) * 100;
                    if(percentage < 0) percentage = 0;

                    let weightContrib = (selectedValue === 'overall') 
                        ? (percentage * (normalizedCompWeight / 100) * (periodWeight / 100))
                        : (percentage * (normalizedCompWeight / 100));

                    if (selectedValue === 'overall' || selectedValue === 'period_' + pIndex) {
                        earnedScore += weightContrib;
                    }
                }
            });
        });

        let neededScore = targetGrade - earnedScore;
        let requiredPercentage = 0;

        if (availableWeight > 0) {
            requiredPercentage = (neededScore / availableWeight) * 100;
        }

        if (emptyComponents.length === 0) {
            Swal.fire({
                icon: 'info',
                title: 'No Empty Fields',
                html: `All components in <strong>${scopeName}</strong> already have scores.<br>Your current calculated grade is <strong>${earnedScore.toFixed(2)}%</strong>.`,
                confirmButtonColor: 'var(--primary-color)'
            });
            return;
        }

        let swalTitle, iconType, htmlContent;
        let confirmBtnText = 'Apply Scores to Simulator';
        let showCancel = true;

        if (neededScore <= 0) {
             iconType = 'success';
             swalTitle = 'Already Achieved!';
             htmlContent = `<p>Based on your existing scores, you have already secured enough points for a <strong>${targetGradeText} (${targetGrade}%)</strong> in your <strong>${scopeName}</strong>, even if you score 0 on the remaining items.</p>`;
             confirmBtnText = 'Awesome!';
             showCancel = false;
        } else if (requiredPercentage > 100) {
             iconType = 'warning';
             swalTitle = 'Mathematically Difficult';
             confirmBtnText = 'Apply Anyway';
             htmlContent = `
                <p>To reach a <strong>${targetGradeText} (${targetGrade}%)</strong> in your <strong>${scopeName}</strong>, you need an average of at least:</p>
                <h1 class="fw-black text-danger mb-0" style="font-size: 2.5rem; letter-spacing: -1px;">${requiredPercentage.toFixed(2)}%</h1>
                <p class="text-muted fw-bold mb-3">on your remaining blank items.</p>
                <p class="text-muted small mb-2">This is over 100% and requires extra credit. Here are the lowest possible scores you need on your blank items to achieve this:</p>
                <div class="text-start bg-light p-3 rounded-3" style="max-height: 200px; overflow-y: auto;">
             `;
             emptyComponents.forEach(ec => {
                 let est = Math.round((requiredPercentage / 100) * ec.total);
                 let displayTotal = Math.round(ec.total);
                 htmlContent += `<div class="d-flex justify-content-between border-bottom pb-2 mb-2"><span class="text-dark fw-bold" style="font-size:0.85rem;">${ec.name}</span><span class="text-danger fw-bold">${est} / ${displayTotal}</span></div>`;
             });
             htmlContent += `</div>`;
        } else {
             iconType = 'success';
             swalTitle = 'Target Achievable!';
             htmlContent = `
                <p>To reach a <strong>${targetGradeText} (${targetGrade}%)</strong> in your <strong>${scopeName}</strong>, you need an average of at least:</p>
                <h1 class="fw-black text-primary mb-0" style="font-size: 2.5rem; letter-spacing: -1px;">${requiredPercentage.toFixed(2)}%</h1>
                <p class="text-primary fw-bold mb-3">on your remaining blank items.</p>
                <p class="text-muted small mb-2">Here are the estimated lowest possible scores you need to achieve this on your remaining activities:</p>
                <div class="text-start bg-light p-3 rounded-3" style="max-height: 200px; overflow-y: auto;">
             `;
             emptyComponents.forEach(ec => {
                 let est = Math.round((requiredPercentage / 100) * ec.total);
                 let displayTotal = Math.round(ec.total);
                 htmlContent += `<div class="d-flex justify-content-between border-bottom pb-2 mb-2"><span class="text-dark fw-bold" style="font-size:0.85rem;">${ec.name}</span><span class="text-primary fw-bold">${est} / ${displayTotal}</span></div>`;
             });
             htmlContent += `</div>`;
        }

        Swal.fire({
            title: swalTitle,
            html: htmlContent,
            icon: iconType,
            showCancelButton: showCancel,
            confirmButtonText: confirmBtnText,
            cancelButtonText: 'Close',
            confirmButtonColor: 'var(--primary-color)',
            cancelButtonColor: '#64748b',
            customClass: { popup: 'rounded-4' }
        }).then((result) => {
            if (result.isConfirmed && neededScore > 0) {
                // Apply the calculated scores to the inputs
                emptyComponents.forEach(ec => {
                    let est = Math.round((requiredPercentage / 100) * ec.total);
                    ec.inputRef.value = est;
                });
                
                // Show the simulator and UI controls by forcing styles to display block/flex
                document.getElementById('calculator_form').style.display = 'block';
                
                let resultPill = document.getElementById('resultPill');
                if(resultPill) resultPill.style.display = 'flex';
                
                let mobileWrapper = document.getElementById('mobile-result-wrapper');
                if(mobileWrapper) mobileWrapper.style.display = 'flex';
                
                let dControls = document.getElementById('desktop-sim-controls');
                if(dControls) dControls.style.setProperty('display', 'flex', 'important');
                
                let mControls = document.getElementById('mobile-sim-controls');
                if(mControls) mControls.style.setProperty('display', 'flex', 'important');
                
                // Update URL to 'both' seamlessly so a page reload doesn't break state
                let newUrl = new URL(window.location.href);
                newUrl.searchParams.set('mode', 'both');
                window.history.pushState({}, '', newUrl);

                // Recalculate everything visually 
                calculate();

                Swal.fire({
                    title: 'Scores Applied!',
                    text: 'The simulator has been updated with the target scores.',
                    icon: 'success',
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 3000
                });
            }
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        // Initialize inputs
        document.querySelectorAll('.calc-input').forEach(input => {
            input.addEventListener('input', calculate);
            
            input.addEventListener('keypress', (event) => {
                if (event.key.match(/[^0-9]/)) {
                    event.preventDefault();
                }
            });
            
            input.addEventListener('focus', function() { 
                this.select(); 
            });
            
            input.addEventListener('wheel', (event) => {
                if (document.activeElement === input) {
                    event.preventDefault();
                    const step = event.shiftKey ? 5 : 1;
                    let value = parseInt(input.value, 10) || 0;
                    if (event.deltaY < 0) value += step;
                    else value -= step;
                    if (value < 0) value = 0;
                    input.value = value;
                    calculate();
                }
            });
        });
        
        // Initial setup
        setTimeout(() => {
            calculate();
            populateGoalSelect();
        }, 50);
    });

    // Keyboard shortcut (Ctrl+R to reset)
    document.addEventListener('keydown', (event) => {
        if (event.ctrlKey && event.key === 'r') {
            event.preventDefault(); 
            resetAllScores();
        }
    });
</script>

</body>
</html>