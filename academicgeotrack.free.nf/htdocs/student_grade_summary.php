<?php
// student_grade_summary.php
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

// 3. User Info
$student_user_id = $_SESSION['user_id'];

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

// --- AJAX HANDLER FOR AUDIT TRAIL ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    $response = ['status' => 'error', 'message' => 'Invalid request'];
    
    $action = $_POST['ajax_action'];
    
    if ($action === 'view_grade_breakdown') {
        $subject_id = filter_input(INPUT_POST, 'subject_id', FILTER_VALIDATE_INT);
        if ($subject_id) {
            $subj_title = "Unknown Subject";
            $title_stmt = $conn->prepare("SELECT subject_code, subject_name FROM subjects WHERE id = ?");
            if ($title_stmt) {
                $title_stmt->bind_param("i", $subject_id);
                $title_stmt->execute();
                $title_stmt->bind_result($subj_code, $subj_name);
                if ($title_stmt->fetch()) {
                    $subj_title = "$subj_code - $subj_name";
                }
                $title_stmt->close();
            }
            log_audit_action($conn, $student_user_id, 'view_grade_breakdown', "Viewed grade breakdown for subject: '$subj_title'");
            $response = ['status' => 'success'];
        }
    }
    echo json_encode($response);
    exit; 
}
// -----------------------------------

// --- LOG PAGE VIEW ---
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    log_audit_action($conn, $student_user_id, 'view_grade_summary', "Viewed their main Grade Summary page");
}
// ---------------------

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

// --- GRADING CONSTANTS & LOGIC ---
const FLOAT_TOLERANCE = 0.0001;

$equiv_scale = [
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

function convertToEquivalent($percentage, $scale) {
    if (!is_numeric($percentage)) return ['equiv' => 'N/A', 'desc' => 'N/A', 'color' => 'secondary'];
    if ((float)$percentage >= 999.00) return ['equiv' => 'INC', 'desc' => 'Incomplete', 'color' => 'warning'];
    
    $perc = (float)$percentage;
    foreach ($scale as $range) {
        if ($perc >= $range['min'] - FLOAT_TOLERANCE && $perc <= $range['max'] + FLOAT_TOLERANCE) {
            // STRICTLY 2 COLORS: Green for passing (<= 3.0), Red for failing (> 3.0)
            $color = ($range['equiv'] <= 3.0) ? 'success' : 'danger';
            return ['equiv' => $range['equiv'], 'desc' => $range['desc'], 'color' => $color];
        }
    }
    return ['equiv' => 5.0, 'desc' => 'Failing', 'color' => 'danger']; 
}

// --- DATA RETRIEVAL ---
$student_id_from_db = null;
$student_full_name = 'Student';
$profile_pic = '';
$structured_grades = [];

// A. Fetch Student ID & Profile Pic
$sql_student = "
    SELECT s.id, s.full_name, u.profile_pic 
    FROM students s 
    JOIN users u ON s.user_id = u.id 
    WHERE s.user_id = ? LIMIT 1
";
$stmt = $conn->prepare($sql_student);
if ($stmt) {
    $stmt->bind_param("i", $student_user_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    if ($res) {
        $student_id_from_db = $res['id'];
        $student_full_name = $res['full_name'];
        $profile_pic = $res['profile_pic'];
    }
    $stmt->close();
}

// B. Fetch Grades
$sql_grades = "
    SELECT 
        s.id AS subject_id, s.subject_code, s.subject_name, s.grade_visibility_policy,
        gp.id AS period_id, gp.period_name, gp.weight AS period_weight,
        gc.id AS component_id, gc.component_name, gc.weight AS component_weight,
        e.section_id,
        sg.score AS raw_score, 
        sg.total AS max_score
    FROM enrollments e
    JOIN subjects s ON e.subject_id = s.id
    LEFT JOIN grade_periods gp ON s.id = gp.subject_id
    LEFT JOIN grade_components gc ON gp.id = gc.period_id
    LEFT JOIN student_grades sg ON sg.student_id = e.student_id AND sg.component_id = gc.id
    WHERE e.student_id = ? 
      AND e.status = 'Enrolled' 
      AND s.status = 'active'
    ORDER BY s.subject_name, gp.id, gc.id
";

$grades_data = [];
if ($student_id_from_db) {
    $stmt_g = $conn->prepare($sql_grades);
    if ($stmt_g) {
        $stmt_g->bind_param("i", $student_id_from_db);
        $stmt_g->execute();
        $result_g = $stmt_g->get_result();
        while ($row = $result_g->fetch_assoc()) $grades_data[] = $row;
        $stmt_g->close();
    }
}

// --- RUNNING GRADE CALCULATION LOGIC WITH STRICT DEDUPLICATION ---
foreach ($grades_data as $row) {
    $subject_id = $row['subject_id'];
    $raw_period_name = trim($row['period_name']); 
    // Strict normalization to merge duplicate period names
    $period_key = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $raw_period_name)); 
    
    $section_id = $row['section_id'];
    $component_id = $row['component_id'];
    
    // 1. Initialize Subject
    if (!isset($structured_grades[$subject_id])) {
        $structured_grades[$subject_id] = [
            'name' => $row['subject_name'], 'code' => $row['subject_code'], 
            'policy' => $row['grade_visibility_policy'] ?? 'show', 
            'periods' => [],
            'final_grade' => 0.00, 'final_equiv' => 'N/A', 'final_desc' => 'N/A', 'final_color' => 'secondary',
            'subject_running_contribution' => 0.00, 'subject_running_divisor' => 0.00
        ];
    }
    
    if ($structured_grades[$subject_id]['policy'] !== 'show' && $structured_grades[$subject_id]['policy'] !== 'lock') {
        continue;
    }

    // 2. Initialize Period (Using normalized string key prevents duplicate tabs)
    if (!empty($period_key) && !isset($structured_grades[$subject_id]['periods'][$period_key])) {
        $structured_grades[$subject_id]['periods'][$period_key] = [
            'name' => $raw_period_name, 'weight' => (float)$row['period_weight'], 'components' => [],
            'period_running_contribution' => 0.00, 'period_running_divisor' => 0.00, 'period_grade' => 0.00,
            'total_component_weight' => 0.00, // <--- ADDED HERE
            'effective_contribution' => 0.00, // <--- ADDED HERE
            'period_equiv' => 'N/A', 'period_color' => 'secondary'
        ];
    }

    // 3. Process Component (Strict array key deduplication to prevent 2x scoring)
    if (!empty($period_key) && $component_id && !isset($structured_grades[$subject_id]['periods'][$period_key]['components'][$component_id])) {
        $period = &$structured_grades[$subject_id]['periods'][$period_key];
        
        $raw_score = $row['raw_score'];
        $max_score = $row['max_score'];
        $comp_weight = (float)$row['component_weight'];
        
        $period['total_component_weight'] += $comp_weight; // <--- ADDED HERE
        
        $is_valid = ($raw_score !== null && $max_score > 0);
        $score_display = $is_valid ? number_format($raw_score, 0) : '-';
        $total_display = $is_valid ? number_format($max_score, 0) : '-';
        
        $percentage = $is_valid ? ($raw_score / $max_score) * 100 : 0;
        
        // Detailed Item Breakdown
        $breakdown_html = "";
        if ($is_valid) {
            $sql_details = "
                SELECT si.item_name, si.total, COALESCE(cds.score, 0) as score
                FROM score_items si
                LEFT JOIN component_detail_scores cds 
                    ON si.component_id = cds.component_id 
                    AND si.item_index = cds.score_index 
                    AND cds.student_id = ? 
                WHERE si.component_id = ? 
                  AND si.section_id = ?
                ORDER BY si.item_index ASC
            ";
            $stmt_d = $conn->prepare($sql_details);
            if ($stmt_d) {
                $stmt_d->bind_param("iii", $student_id_from_db, $component_id, $section_id);
                $stmt_d->execute();
                $res_d = $stmt_d->get_result();
                
                if ($res_d->num_rows > 0) {
                    $breakdown_html = "<div class='small text-start'>"; 
                    $breakdown_html .= "<div class='d-flex justify-content-between fw-bold border-bottom pb-1 mb-2'><span>Item</span><span>Score</span></div>";
                    while ($detail = $res_d->fetch_assoc()) {
                        $display_score = ($detail['score'] == floor($detail['score'])) ? number_format($detail['score'], 0) : number_format($detail['score'], 1);
                        $breakdown_html .= "<div class='d-flex justify-content-between mb-1'>";
                        $breakdown_html .= "<span>" . htmlspecialchars($detail['item_name']) . "</span>";
                        $breakdown_html .= "<span class='fw-bold text-dark'>" . $display_score . " <span class='text-muted fw-normal'>/ " . number_format($detail['total'], 0) . "</span></span>";
                        $breakdown_html .= "</div>";
                    }
                    $breakdown_html .= "</div>";
                } else {
                    $breakdown_html = "No itemized breakdown available.";
                }
                $stmt_d->close();
            }
        }

        // Running Grade Math
        if ($is_valid) {
            $weighted_contribution = ($percentage / 100) * $comp_weight;
            $period['period_running_contribution'] += $weighted_contribution;
            $period['period_running_divisor'] += $comp_weight;
        } else {
            $weighted_contribution = 0;
        }

        $comp_equiv = ($is_valid) ? convertToEquivalent($percentage, $equiv_scale) : ['equiv' => '-', 'color' => 'light'];

        $period['components'][$component_id] = [
            'name' => $row['component_name'],
            'weight' => $comp_weight,
            'score_display' => $score_display . ' / ' . $total_display,
            'breakdown_content' => $breakdown_html, 
            'percentage' => $is_valid ? $percentage : 0,
            'weighted_grade' => $weighted_contribution,
            'equiv_val' => $comp_equiv['equiv'],
            'equiv_color' => $comp_equiv['color']
        ];
    }
}
unset($period);

// Finalize Running Subject Averages
foreach ($structured_grades as &$subject) {
    if ($subject['policy'] !== 'show' && $subject['policy'] !== 'lock') {
        $subject['final_grade'] = 0; 
        $subject['final_equiv'] = 'Hidden';
        continue;
    }
    
    foreach ($subject['periods'] as $key => &$period) {
        // If a period has NO components, delete it completely so it doesn't show an empty tab
        if (empty($period['components'])) {
            unset($subject['periods'][$key]);
            continue;
        }

        if ($period['period_running_divisor'] > 0) {
            // Grade inside the period itself based on completed items
            $period['period_grade'] = ($period['period_running_contribution'] / $period['period_running_divisor']) * 100;
            
            // NEW LOGIC: Calculate how much of the period is actually complete
            $total_comp_weight = $period['total_component_weight'] > 0 ? $period['total_component_weight'] : 100;
            $completion_ratio = $period['period_running_divisor'] / $total_comp_weight;
            
            // Scale the weight added to the overall subject based on completion
            $effective_period_weight = $period['weight'] * $completion_ratio;
            $period['effective_contribution'] = ($period['period_grade'] / 100) * $effective_period_weight;
            
            $subject['subject_running_contribution'] += $period['effective_contribution'];
            $subject['subject_running_divisor'] += $effective_period_weight;
            
            // Calculate equivalent for this period
            $p_equiv = convertToEquivalent($period['period_grade'], $equiv_scale);
            $period['period_equiv'] = $p_equiv['equiv'];
            $period['period_color'] = $p_equiv['color'];
        }
    }
    unset($period);
    
    if ($subject['subject_running_divisor'] > 0) {
        $subject['final_grade'] = ($subject['subject_running_contribution'] / $subject['subject_running_divisor']) * 100;
    }
    
    $equivData = ($subject['final_grade'] > 0) ? convertToEquivalent($subject['final_grade'], $equiv_scale) : ['equiv' => 'N/A', 'desc' => '', 'color' => 'secondary'];
    
    $subject['final_equiv'] = $equivData['equiv'];
    $subject['final_desc'] = $equivData['desc'];
    $subject['final_color'] = $equivData['color'];
}
unset($subject);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Grade Summary - Student Portal</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    
    <style>
        :root {
            --primary-color: <?php echo $branding['primary_color']; ?>;
            --primary-hover: color-mix(in srgb, <?php echo $branding['primary_color']; ?>, black 10%);
            --bg-gradient-start: <?php echo $branding['bg_gradient_start']; ?>;
            --bg-gradient-end: <?php echo $branding['bg_gradient_end']; ?>;
            
            --bg-body: #f1f5f9;
            --card-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.05), 0 10px 10px -5px rgba(0, 0, 0, 0.01);
            --card-shadow-hover: 0 25px 30px -5px rgba(0, 0, 0, 0.1), 0 15px 15px -5px rgba(0, 0, 0, 0.02);
            /* Strictly 2 colors for grades */
            --success-color: #10b981; 
            --danger-color: #ef4444;
            --success-subtle: rgba(16, 185, 129, 0.1);
            --danger-subtle: rgba(239, 68, 68, 0.1);
        }

        body { 
            background-color: var(--bg-body); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: #334155; 
            overflow-x: hidden;
        }

        /* --- FIXED LAYOUT ALIGNMENT --- */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { 
            width: calc(100% - 280px); /* Strictly reserve space for sidebar */
            margin-left: 280px; 
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        @media (max-width: 991.98px) { 
            #page-content-wrapper { width: 100%; margin-left: 0; } 
        }

        /* --- NAVBAR AVATAR --- */
        .navbar-avatar-img {
            width: 44px; height: 44px; border-radius: 50%; object-fit: cover;
            border: 2px solid white; box-shadow: 0 4px 8px rgba(0,0,0,0.08);
        }
        .navbar-avatar-fallback {
            width: 44px; height: 44px; border-radius: 50%; background: linear-gradient(135deg, var(--bg-gradient-start) 0%, var(--bg-gradient-end) 100%);
            color: white; font-weight: 700; display: flex; align-items: center; justify-content: center;
            border: 2px solid white; box-shadow: 0 4px 8px rgba(0,0,0,0.08);
            font-size: 1.2rem;
        }

        /* --- CARD DESIGN (PREMIUM) --- */
        .grade-card {
            background: white; border: none; border-radius: 24px; 
            box-shadow: var(--card-shadow); transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            overflow: hidden; display: flex; flex-direction: column; height: 100%;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.5);
        }
        .grade-card:hover { 
            transform: translateY(-6px); 
            box-shadow: var(--card-shadow-hover); 
        }
        
        .card-header-custom { 
            padding: 1.5rem 1.5rem 1rem; 
            background: #fff; 
            border-bottom: 1px solid rgba(241, 245, 249, 0.8); 
        }
        .subject-code { 
            font-size: 0.7rem; font-weight: 800; color: var(--primary-color); 
            background: linear-gradient(135deg, #eef2ff 0%, #e0e7ff 100%); 
            padding: 4px 12px; border-radius: 30px; display: inline-block; margin-bottom: 10px;
            letter-spacing: 0.3px; border: 1px solid rgba(79, 70, 229, 0.2);
        }
        .subject-title { 
            font-size: 1.1rem; font-weight: 800; color: #0f172a; line-height: 1.4; margin-bottom: 0; 
            letter-spacing: -0.02em;
        }
        .card-body-custom { 
            padding: 1rem 1.5rem 1.5rem; 
            flex-grow: 1; 
            display: flex; 
            flex-direction: column; 
            align-items: center; 
            justify-content: center; 
        }
        
        .grade-circle {
            width: 100px; height: 100px; border-radius: 50%; display: flex; flex-direction: column;
            align-items: center; justify-content: center; margin-bottom: 16px;
            border: 3px solid; position: relative;
            background: white;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
        }
        .grade-circle.success { 
            border-color: var(--success-color); 
            color: var(--success-color); 
            background: linear-gradient(135deg, #ffffff 0%, #f0fdf4 100%);
        }
        .grade-circle.danger { 
            border-color: var(--danger-color); 
            color: var(--danger-color); 
            background: linear-gradient(135deg, #ffffff 0%, #fef2f2 100%);
        }
        .grade-circle.secondary { 
            border-color: #94a3b8; 
            color: #475569; 
            background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
        }

        .equiv-value { 
            font-size: 2rem; 
            font-weight: 800; 
            line-height: 1; 
            letter-spacing: -1px; 
        }
        .equiv-label { 
            font-size: 0.7rem; 
            text-transform: uppercase; 
            font-weight: 700; 
            opacity: 0.7; 
            margin-top: -2px; 
            letter-spacing: 0.5px;
        }
        
        .grade-badge {
            font-size: 0.8rem; font-weight: 800; padding: 6px 16px; border-radius: 50px;
            letter-spacing: 0.3px; text-transform: uppercase;
            border: 1px solid transparent;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        .grade-badge.bg-success-subtle { 
            background: var(--success-subtle) !important; 
            color: #065f46 !important; 
            border-color: var(--success-color); 
        }
        .grade-badge.bg-danger-subtle { 
            background: var(--danger-subtle) !important; 
            color: #991b1b !important; 
            border-color: var(--danger-color); 
        }

        .btn-details {
            width: 100%; border: none; padding: 14px; font-weight: 700; font-size: 0.85rem;
            background: #ffffff; color: #64748b; 
            border-top: 1px solid #f1f5f9; 
            transition: all 0.2s;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            position: relative;
            overflow: hidden;
        }
        .btn-details:hover { 
            background: #f8fafc; 
            color: var(--primary-color); 
        }
        .btn-details:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        /* --- MODAL ELEGANCE & OPTIMIZATION (PREMIUM) --- */
        .modal-content { 
            border-radius: 28px; 
            border: none; 
            overflow: hidden; 
            box-shadow: 0 30px 60px -15px rgba(0, 0, 0, 0.3); 
        }
        
        .modal-header-colored {
            background: linear-gradient(135deg, var(--bg-gradient-start) 0%, var(--bg-gradient-end) 100%); 
            padding: 1.75rem 1.75rem 1.5rem; 
            border-bottom: none; 
            color: white;
            position: relative;
            overflow: hidden;
        }
        .modal-header-colored::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -50%;
            width: 200%;
            height: 200%;
            background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 70%);
            pointer-events: none;
        }
        
        .modal-header-colored .badge {
            font-weight: 600;
            letter-spacing: 0.3px;
            border-radius: 30px;
            padding: 4px 12px;
            font-size: 0.7rem;
        }
        
        .modal-header-colored h4 {
            font-size: 1.5rem;
        }
        
        @media (max-width: 768px) {
            .modal-header-colored {
                padding: 1.25rem 1.25rem 1rem;
            }
            .modal-header-colored h4 {
                font-size: 1.25rem;
                line-height: 1.3;
            }
            .modal-header-colored .badge {
                margin-bottom: 0.5rem;
            }
        }
        
        .modal-body { 
            padding: 0; 
            background: #f8fafc; 
        }
        .modal-footer { 
            background: #f8fafc; 
            padding: 1.25rem 1.75rem; 
            border-top: 1px solid #e2e8f0; 
        }
        
        .nav-tabs { 
            background: white; 
            padding: 0 1.25rem; 
            border-bottom: 1px solid #e2e8f0; 
            flex-wrap: nowrap;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: none;
        }
        .nav-tabs::-webkit-scrollbar {
            display: none;
        }
        .nav-link { 
            border: none; 
            color: #64748b; 
            font-weight: 700; 
            padding: 1rem 1.25rem; 
            border-bottom: 3px solid transparent; 
            font-size: 0.85rem;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            white-space: nowrap;
        }
        .nav-link.active { 
            color: var(--primary-color); 
            border-bottom-color: var(--primary-color); 
            background: transparent; 
        }
        
        .table-modern { 
            width: 100%; 
            border-collapse: separate; 
            border-spacing: 0; 
        }
        .table-modern th { 
            background: #f1f5f9; 
            color: #475569; 
            font-size: 0.65rem; 
            text-transform: uppercase; 
            letter-spacing: 0.5px;
            padding: 14px 16px; 
            border-bottom: 1px solid #e2e8f0; 
            font-weight: 800;
        }
        .table-modern td { 
            padding: 16px; 
            border-bottom: 1px solid #e2e8f0; 
            background: white; 
            vertical-align: middle; 
            font-size: 0.85rem;
        }
        .table-modern tr:last-child td { 
            border-bottom: none; 
        }
        
        @media (max-width: 768px) {
            .table-modern td { 
                padding: 12px; 
                font-size: 0.8rem;
            }
            .table-modern th { 
                padding: 10px 12px; 
                font-size: 0.6rem;
            }
        }
        
        /* --- PROGRESS BAR STYLE --- */
        .progress-track {
            height: 6px;
            background-color: #f1f5f9;
            border-radius: 50px;
            width: 100%;
            margin-top: 8px;
            overflow: hidden;
            box-shadow: inset 0 1px 2px rgba(0,0,0,0.05);
        }
        .progress-fill { 
            height: 100%; 
            border-radius: 50px; 
            transition: width 0.6s cubic-bezier(0.4, 0, 0.2, 1);
            position: relative;
        }
        .progress-fill.bg-success { background: linear-gradient(90deg, var(--success-color) 0%, #34d399 100%); }
        .progress-fill.bg-danger { background: linear-gradient(90deg, var(--danger-color) 0%, #f87171 100%); }
        
        .weight-badge { 
            font-size: 0.7rem; 
            background: #e2e8f0; 
            color: #334155; 
            padding: 3px 8px; 
            border-radius: 6px; 
            font-weight: 700;
        }
        
        .equiv-component-badge {
            font-size: 0.65rem; font-weight: 700; padding: 3px 8px; border-radius: 30px;
            display: inline-block; margin-left: 8px;
            border: 1px solid;
        }
        .badge-success-outline { 
            color: var(--success-color); 
            border-color: var(--success-color); 
            background: rgba(16, 185, 129, 0.05); 
        }
        .badge-danger-outline { 
            color: var(--danger-color); 
            border-color: var(--danger-color); 
            background: rgba(239, 68, 68, 0.05); 
        }
        .badge-light-outline { 
            color: #94a3b8; 
            border-color: #e2e8f0; 
            background: #fff; 
        }

        /* Popover Customization */
        .popover { 
            border: none; 
            box-shadow: 0 15px 35px rgba(0,0,0,0.15); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            z-index: 1070; 
            max-width: 90vw; 
            border-radius: 16px;
        }
        .popover-header { 
            background: linear-gradient(135deg, var(--bg-gradient-start) 0%, var(--bg-gradient-end) 100%); 
            color: white; 
            font-weight: 700; 
            border-bottom: none; 
            font-size: 0.85rem; 
            padding: 12px 16px;
            border-radius: 16px 16px 0 0 !important;
        }
        .popover-body { 
            padding: 1rem; 
            color: #334155; 
            font-size: 0.85rem;
            max-height: 300px;
            overflow-y: auto;
        }
        
        .score-link { 
            color: var(--primary-color); 
            text-decoration: none; 
            border-bottom: 1px dashed var(--primary-color); 
            cursor: pointer; 
            transition: all 0.2s; 
            font-weight: 600;
            display: inline-block;
        }
        .score-link:hover, .score-link:focus { 
            color: var(--primary-hover); 
            border-bottom-style: solid; 
            background-color: #eef2ff; 
            outline: none; 
            padding: 0 2px;
        }
    </style>
</head>
<body>

<div id="wrapper">
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        <nav class="navbar navbar-glass px-3 py-3 border-bottom bg-white sticky-top">
            <div class="container-fluid">
                <div class="d-flex align-items-center">
                    <button class="btn btn-light d-lg-none me-3" id="open-sidebar-mobile"><i class="fas fa-bars"></i></button>
                    <h5 class="m-0 fw-bold" style="font-size: 1.25rem;">📊 My Grades</h5>
                </div>
                <div class="d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block">
                        <div class="fw-bold small" style="font-size: 0.9rem;"><?php echo htmlspecialchars($student_full_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Student</div>
                    </div>
                    
                    <div>
                        <?php if (!empty($profile_pic) && $profile_pic != 'https://i.ibb.co/4pDNDk1/default-avatar.png'): ?>
                            <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="navbar-avatar-img">
                        <?php else: ?>
                            <div class="navbar-avatar-fallback">
                                <?php echo strtoupper(substr($student_full_name, 0, 1)); ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid p-4">
            
            <div class="row g-4 align-items-stretch">
                <?php if (empty($structured_grades)): ?>
                    <div class="col-12 text-center py-5">
                        <div class="bg-white rounded-4 p-5 shadow-sm">
                            <i class="fas fa-clipboard-list fa-4x text-muted mb-3" style="opacity: 0.3;"></i>
                            <h5 class="fw-bold text-muted">No Grades Found</h5>
                            <p class="small text-secondary">You are not enrolled in any subjects with active grade records.</p>
                        </div>
                    </div>
                <?php else: ?>
                    <?php foreach ($structured_grades as $subject_id => $subject): 
                        $final_grade = $subject['final_grade'];
                        $final_equiv = $subject['final_equiv'];
                        $final_desc = $subject['final_desc'];
                        $color = $subject['final_color'];
                        $is_visible = ($subject['policy'] === 'show');
                    ?>
                    <div class="col-md-6 col-lg-4 col-xl-3 d-flex">
                        <div class="grade-card w-100">
                            <div class="card-header-custom">
                                <span class="subject-code"><?php echo htmlspecialchars($subject['code']); ?></span>
                                <h5 class="subject-title text-truncate" title="<?php echo htmlspecialchars($subject['name']); ?>"><?php echo htmlspecialchars($subject['name']); ?></h5>
                            </div>
                            
                            <div class="card-body-custom">
                                <?php if ($is_visible): ?>
                                    <div class="grade-circle <?php echo $color; ?>">
                                        <span class="equiv-value"><?php echo $final_equiv; ?></span>
                                        <span class="equiv-label">Equiv</span>
                                    </div>
                                    <div class="text-center w-100 mt-2">
                                        <?php if($final_desc && $final_grade > 0): ?>
                                            <span class="grade-badge bg-<?php echo $color; ?>-subtle"><?php echo strtoupper(htmlspecialchars($final_desc)); ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="text-center py-4 opacity-50">
                                        <i class="fas fa-eye-slash fa-3x mb-3" style="color: #94a3b8;"></i>
                                        <p class="fw-bold mb-1">Hidden</p>
                                        <small class="text-secondary">Grades not visible</small>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <button class="btn-details mt-auto" data-bs-toggle="modal" data-bs-target="#modal-subject-<?php echo $subject_id; ?>" <?php echo (!$is_visible) ? 'disabled' : ''; ?> onclick="logGradeView(<?php echo $subject_id; ?>)">
                                View Details <i class="fas fa-arrow-right ms-2"></i>
                            </button>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        </div>
    </div>
</div>

<?php if (!empty($structured_grades)): ?>
    <?php foreach ($structured_grades as $subject_id => $subject): 
        $final_grade = $subject['final_grade'];
        $final_equiv = $subject['final_equiv'];
        $final_desc = $subject['final_desc'];
    ?>
    <div class="modal fade" id="modal-subject-<?php echo $subject_id; ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                
                <div class="modal-header-colored">
                    <div class="row align-items-center w-100 m-0">
                        <div class="col-12 px-0">
                            <span class="badge bg-white text-primary mb-3 px-3 py-2 shadow-sm"><?php echo htmlspecialchars($subject['code']); ?></span>
                            <h4 class="fw-bold mb-0 text-white lh-sm"><?php echo htmlspecialchars($subject['name']); ?></h4>
                            </div>
                    </div>
                </div>

                <div class="modal-body">
                    <?php if (!empty($subject['periods'])): ?>
                        <ul class="nav nav-tabs" role="tablist">
                            <?php $p_index = 0; foreach ($subject['periods'] as $period_name => $period): ?>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link <?php echo ($p_index === 0) ? 'active' : ''; ?>" id="tab-<?php echo $subject_id.'-'.$p_index; ?>" data-bs-toggle="tab" data-bs-target="#content-<?php echo $subject_id.'-'.$p_index; ?>" type="button" role="tab">
                                        <?php echo htmlspecialchars($period['name']); ?>
                                    </button>
                                </li>
                            <?php $p_index++; endforeach; ?>
                            
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="tab-<?php echo $subject_id; ?>-summary" data-bs-toggle="tab" data-bs-target="#content-<?php echo $subject_id; ?>-summary" type="button" role="tab">
                                    Summary
                                </button>
                            </li>
                        </ul>

                        <div class="tab-content">
                            <?php $p_index = 0; foreach ($subject['periods'] as $period_name => $period): ?>
                                <div class="tab-pane fade <?php echo ($p_index === 0) ? 'show active' : ''; ?>" id="content-<?php echo $subject_id.'-'.$p_index; ?>" role="tabpanel">
                                    <?php if(empty($period['components'])): ?>
                                        <div class="p-5 text-center text-muted small">No components added for this period yet.</div>
                                    <?php else: ?>
                                        <div class="table-responsive">
                                            <table class="table-modern">
                                                <thead>
                                                    <tr>
                                                        <th style="width: 40%;">Component</th>
                                                        <th class="text-center" style="width: 15%;">Weight</th>
                                                        <th style="width: 45%;">Performance</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($period['components'] as $comp): 
                                                        $pct = (float)$comp['percentage'];
                                                        // STRICTLY PASS/FAIL COLORS FOR PROGRESS BARS
                                                        $barColor = ($pct < 75 && $pct > 0) ? 'bg-danger' : 'bg-success';
                                                        $equivBadgeClass = ($comp['equiv_color'] === 'light') ? 'badge-light-outline' : 'badge-'.$comp['equiv_color'].'-outline';
                                                        
                                                        $hasBreakdown = !empty($comp['breakdown_content']) && $comp['breakdown_content'] !== "No itemized breakdown available.";
                                                    ?>
                                                    <tr>
                                                        <td>
                                                            <div class="fw-bold text-dark mb-1" style="font-size: 0.9rem;"><?php echo htmlspecialchars($comp['name']); ?></div>
                                                            
                                                            <?php if($hasBreakdown): ?>
                                                                <a href="javascript:void(0)" 
                                                                   class="score-link" 
                                                                   style="font-size:0.75rem;"
                                                                   tabindex="0"
                                                                   role="button"
                                                                   data-bs-toggle="popover" 
                                                                   data-bs-container="body"
                                                                   data-bs-title="🔍 <?php echo htmlspecialchars($comp['name']); ?> Breakdown" 
                                                                   data-bs-trigger="click" 
                                                                   data-bs-html="true" 
                                                                   data-bs-content="<?php echo htmlspecialchars($comp['breakdown_content']); ?>">
                                                                    <i class="fas fa-chart-pie me-1"></i>Score: <?php echo $comp['score_display']; ?>
                                                                </a>
                                                            <?php else: ?>
                                                                <small class="text-secondary" style="font-size:0.75rem; font-weight:600;">Score: <?php echo $comp['score_display']; ?></small>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-center">
                                                            <span class="weight-badge"><?php echo (int)$comp['weight']; ?>%</span>
                                                        </td>
                                                        <td>
                                                            <?php if($comp['score_display'] !== '- / -'): ?>
                                                                <div class="d-flex align-items-center mb-1">
                                                                    <span class="fw-bold text-dark me-2" style="font-size: 0.9rem;"><?php echo number_format($pct, 1); ?>%</span>
                                                                    <span class="equiv-component-badge <?php echo $equivBadgeClass; ?>">
                                                                        <?php echo $comp['equiv_val']; ?>
                                                                    </span>
                                                                </div>
                                                                <div class="progress-track">
                                                                    <div class="progress-fill <?php echo $barColor; ?>" style="width: <?php echo $pct; ?>%"></div>
                                                                </div>
                                                            <?php else: ?>
                                                                <div class="text-muted small fst-italic">⏳ Awaiting Grade</div>
                                                            <?php endif; ?>
                                                        </td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                    
                                                    <tr style="background: #f8fafc;">
                                                        <td colspan="2" class="text-end fw-bold text-uppercase text-secondary" style="font-size:0.7rem;">Period Total</td>
                                                        <td class="fw-bolder d-flex align-items-center" style="font-size:1.1rem; color: #0f172a;">
                                                            <?php echo number_format($period['period_grade'], 2); ?>%
                                                            <?php if($period['period_grade'] > 0): ?>
                                                                <span class="equiv-component-badge <?php echo ($period['period_color'] === 'success') ? 'badge-success-outline' : 'badge-danger-outline'; ?> ms-2">
                                                                    <?php echo $period['period_equiv']; ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php $p_index++; endforeach; ?>
                            
                            <div class="tab-pane fade" id="content-<?php echo $subject_id; ?>-summary" role="tabpanel">
                                <div class="table-responsive">
                                    <table class="table-modern">
                                        <thead>
                                            <tr>
                                                <th style="width: 40%;">Grading Period</th>
                                                <th class="text-center" style="width: 20%;">Weight</th>
                                                <th class="text-center" style="width: 20%;">Grade</th>
                                                <th class="text-end" style="width: 20%;">Contribution</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($subject['periods'] as $period): ?>
                                            <tr>
                                                <td class="fw-bold text-dark"><?php echo htmlspecialchars($period['name']); ?></td>
                                                <td class="text-center"><span class="weight-badge"><?php echo (int)$period['weight']; ?>%</span></td>
                                                <td class="text-center">
                                                    <span class="fw-bold text-dark"><?php echo number_format($period['period_grade'], 2); ?>%</span>
                                                    <?php if($period['period_grade'] > 0): ?>
                                                        <span class="equiv-component-badge <?php echo ($period['period_color'] === 'success') ? 'badge-success-outline' : 'badge-danger-outline'; ?> ms-1" style="font-size: 0.6rem;">
                                                            <?php echo $period['period_equiv']; ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end fw-bold text-primary"><?php echo number_format($period['effective_contribution'], 2); ?>%</td>
                                            </tr>
                                            <?php endforeach; ?>
                                            <tr style="background: linear-gradient(90deg, #f8fafc 0%, #ffffff 100%);">
                                                <td colspan="3" class="text-end fw-bold text-uppercase text-secondary" style="font-size:0.8rem;">Overall Running Average</td>
                                                <td class="text-end fw-bolder" style="font-size:1.3rem; color: var(--primary-color);">
                                                    <?php echo number_format($subject['final_grade'], 2); ?>%
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            
                        </div>
                    <?php else: ?>
                        <div class="p-5 text-center text-muted">
                            <p>No grading periods have been set up for this subject yet.</p>
                        </div>
                    <?php endif; ?>
                </div>
                
                <div class="modal-footer border-0 bg-light">
                    <button type="button" class="btn btn-outline-secondary px-4 rounded-pill fw-bold" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    function logGradeView(subjectId) {
        const fd = new FormData();
        fd.append('ajax_action', 'view_grade_breakdown');
        fd.append('subject_id', subjectId);
        fetch('student_grade_summary.php', { method: 'POST', body: fd }).catch(err => console.error(err));
    }

    document.addEventListener("DOMContentLoaded", function(){
        // Initialize all popovers
        const popoverTriggerList = document.querySelectorAll('[data-bs-toggle="popover"]');
        const popoverList = [...popoverTriggerList].map(popoverTriggerEl => {
            return new bootstrap.Popover(popoverTriggerEl, { 
                html: true,
                animation: true,
                delay: { show: 0, hide: 100 }
            });
        });

        // Close popovers when clicking outside
        document.body.addEventListener('click', function (e) {
            if (!e.target.closest('[data-bs-toggle="popover"]') && !e.target.closest('.popover')) {
                popoverList.forEach(popover => { 
                    if (popover._isShown) popover.hide(); 
                });
            }
        });

        // Handle multiple popovers - hide others when one is shown
        document.querySelectorAll('[data-bs-toggle="popover"]').forEach(trigger => {
            trigger.addEventListener('show.bs.popover', function () {
                popoverList.forEach(popover => {
                    if (popover._element !== this && popover._isShown) {
                        popover.hide();
                    }
                });
            });
        });

        // Mobile sidebar toggle
        const sidebar = document.getElementById("sidebar-wrapper"); 
        const toggleButton = document.getElementById("open-sidebar-mobile");
        if(toggleButton && sidebar) {
            toggleButton.onclick = (e) => { 
                e.stopPropagation(); 
                sidebar.classList.toggle("active"); 
            };
        }
    });
</script>
</body>
</html>