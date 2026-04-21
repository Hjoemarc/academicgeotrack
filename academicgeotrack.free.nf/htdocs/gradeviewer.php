<?php
// gradeviewer.php - Enhanced UI with Modern Design & Expandable Breakdowns
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

// --- 1. CONFIGURATION & INCLUDES ---
require_once 'connection_db.php'; 
if (!isset($conn) && isset($GLOBALS['conn'])) $conn = $GLOBALS['conn'];

// --- 2. AUTHENTICATION & SESSION DATA ---
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];
$user_name = $_SESSION['full_name'];

// Default avatar fallback
$default_avatar = "https://i.ibb.co/4pDNDk1/default-avatar.png";

// --- 3. FETCH DYNAMIC COLORS FROM DB ---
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
} catch (Exception $e) { }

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

// CHED Grading Scale
const GRADING_SCALE = [
    ['min' => 97.00, 'max' => 100.00, 'equiv' => 1.00, 'desc' => 'Excellent'],
    ['min' => 94.00, 'max' => 96.99, 'equiv' => 1.25, 'desc' => 'Superior'],
    ['min' => 91.00, 'max' => 93.99, 'equiv' => 1.50, 'desc' => 'Very Good'],
    ['min' => 88.00, 'max' => 90.99, 'equiv' => 1.75, 'desc' => 'Good'],
    ['min' => 85.00, 'max' => 87.99, 'equiv' => 2.00, 'desc' => 'Very Satisfactory'],
    ['min' => 82.00, 'max' => 84.99, 'equiv' => 2.25, 'desc' => 'High Average'],
    ['min' => 79.00, 'max' => 81.99, 'equiv' => 2.50, 'desc' => 'Average'],
    ['min' => 76.00, 'max' => 78.99, 'equiv' => 2.75, 'desc' => 'Fair'],
    ['min' => 75.00, 'max' => 75.99, 'equiv' => 3.00, 'desc' => 'Passed'],
    ['min' => 0.00, 'max' => 74.99, 'equiv' => 5.00, 'desc' => 'Failure'],
];


// --- 4. HELPER FUNCTIONS ---

function getEquivalentGrade(float $percentage, array $scale = GRADING_SCALE): array {
    $percentage = round($percentage, 2);
    // Explicit check for NO GRADE
    if ($percentage <= 0.01) return ['grade' => 'N/A', 'description' => 'NO GRADE YET'];

    foreach ($scale as $range) {
        if ($percentage >= $range['min'] && $percentage <= $range['max']) {
            return ['grade' => number_format($range['equiv'], 2), 'description' => $range['desc']];
        }
    }
    // Fallback for valid but failing grades
    return ['grade' => '5.00', 'description' => 'Failure'];
}

function isSelected($current_value, $selected_value): string {
    return (string)$current_value === (string)$selected_value ? 'selected' : '';
}

function fetchLookupData(mysqli $conn, string $table, $user_id = null, $role = 'admin'): array {
    $data = [];
    $sql = "";
    switch ($table) {
        case 'subject':
            if ($role === 'admin') {
                $sql = "SELECT id, subject_code, subject_name, semester FROM subjects WHERE status = 'active' ORDER BY subject_name ASC";
                $stmt = $conn->prepare($sql);
                $stmt->execute();
            } else {
                $sql = "SELECT id, subject_code, subject_name, semester FROM subjects WHERE teacher_id = ? AND status = 'active' ORDER BY subject_name ASC";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
            }
            break;
        case 'year':
            $sql = "SELECT id, year_name FROM years ORDER BY id ASC";
            $stmt = $conn->prepare($sql);
            $stmt->execute();
            break;
        case 'section':
            $sql = "SELECT id, section_name FROM sections ORDER BY id ASC";
            $stmt = $conn->prepare($sql);
            $stmt->execute();
            break;
        default: return [];
    }
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) $data[] = $row;
    $stmt->close();
    return $data;
}

// --- 5. INITIAL DATA FETCH & PRG ---
$current_page = basename($_SERVER['PHP_SELF']); 

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['action'])) { 
    $subject_id = $_POST['subject'] ?? null;
    $year_id = $_POST['year'] ?? null;
    $section_id = $_POST['section'] ?? null;
    if ($subject_id && $year_id && $section_id) {
        header("Location: {$current_page}?subject={$subject_id}&year={$year_id}&section={$section_id}");
        exit();
    }
}

$selected_subject_id = $_GET['subject'] ?? null;
$selected_year_id = $_GET['year'] ?? null;
$selected_section_id = $_GET['section'] ?? null;

// --- 6. LOOKUP DATA FETCH ---
$subjects = fetchLookupData($conn, 'subject', $user_id, $role);
$years = fetchLookupData($conn, 'year');
$sections = fetchLookupData($conn, 'section');

$student_grades = [];
$periods = [];
$students = [];
$component_data = []; 
$filters_submitted = ($selected_subject_id !== null && $selected_year_id !== null && $selected_section_id !== null);

$schedule_info = "TBA";
if($filters_submitted) {
    $stmt_sched = $conn->prepare("SELECT day_of_week, start_time, end_time FROM schedules WHERE subject_id = ? AND year_id = ? AND section_id = ? LIMIT 1");
    $stmt_sched->bind_param("iii", $selected_subject_id, $selected_year_id, $selected_section_id);
    $stmt_sched->execute();
    $result_sched = $stmt_sched->get_result();
    $sched = $result_sched->fetch_assoc();
    $stmt_sched->close();

    if ($sched) {
        $start = date("h:i A", strtotime($sched['start_time']));
        $end = date("h:i A", strtotime($sched['end_time']));
        $schedule_info = "{$sched['day_of_week']} {$start}-{$end}";
    }
}

$selected_subject = array_filter($subjects, fn($s) => $s['id'] == $selected_subject_id);
$subject_info = $selected_subject ? array_shift($selected_subject) : ['subject_name' => 'N/A', 'subject_code' => 'N/A', 'semester' => 'N/A'];
$selected_section = array_filter($sections, fn($s) => $s['id'] == $selected_section_id);
$section_info = $selected_section ? array_shift($selected_section) : ['section_name' => 'N/A'];
$selected_year = array_filter($years, fn($y) => $y['id'] == $selected_year_id);
$year_info = $selected_year ? array_shift($selected_year) : ['year_name' => 'N/A'];


// --- 7. MAIN GRADE CALCULATION LOGIC ---
if ($selected_subject_id && $selected_year_id && $selected_section_id) {
    try {
        // 1. Fetch Periods
        $stmt_periods = $conn->prepare("SELECT id AS period_id, period_name, weight AS period_weight FROM grade_periods WHERE subject_id = ? ORDER BY id ASC");
        $stmt_periods->bind_param("i", $selected_subject_id);
        $stmt_periods->execute();
        $periods = $stmt_periods->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt_periods->close();

        $period_ids = array_column($periods, 'period_id');

        // 2. Fetch Components
        if (!empty($period_ids)) {
            $period_placeholders = implode(',', array_fill(0, count($period_ids), '?'));
            $stmt_components = $conn->prepare("SELECT id AS component_id, period_id, component_name, weight AS component_weight FROM grade_components WHERE period_id IN ({$period_placeholders}) ORDER BY period_id, id");
            $types = str_repeat('i', count($period_ids));
            $stmt_components->bind_param($types, ...$period_ids);
            $stmt_components->execute();
            $result_components = $stmt_components->get_result();
            while ($comp = $result_components->fetch_assoc()) {
                $component_data[$comp['period_id']][] = $comp;
            }
            $stmt_components->close();
        }

        // 3. Fetch Students (WITH ENROLLMENT STATUS FILTER)
        $students_query = "
            SELECT s.id AS student_id_pk, s.student_id, s.full_name, s.gender, 
                   u.email, u.profile_pic,
                   y.year_name, sec.section_name
            FROM students s
            JOIN enrollments e ON s.id = e.student_id
            LEFT JOIN users u ON s.user_id = u.id
            LEFT JOIN years y ON e.year_id = y.id
            LEFT JOIN sections sec ON e.section_id = sec.id
            WHERE e.subject_id = ? AND e.year_id = ? AND e.section_id = ? AND e.status = 'Enrolled'
            ORDER BY s.full_name ASC
        ";
        $stmt_students = $conn->prepare($students_query);
        $stmt_students->bind_param("iii", $selected_subject_id, $selected_year_id, $selected_section_id);
        $stmt_students->execute();
        $students = $stmt_students->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt_students->close();

        if (empty($students)) {
            $_SESSION['swal_type'] = 'error';
            $_SESSION['swal_title'] = 'No Students';
            $_SESSION['swal_msg'] = "No enrolled students found for the selected criteria.";
            $filters_submitted = false; 
            goto skip_grade_calculation; 
        }
        
        $_SESSION['swal_type'] = 'info';
        $_SESSION['swal_title'] = 'Grades Loaded';
        $_SESSION['swal_msg'] = "Loaded data for " . count($students) . " students.";

        $student_ids = array_column($students, 'student_id_pk');
        $all_component_ids = [];
        if(!empty($component_data)) {
             $all_component_ids = array_column(array_merge(...array_values($component_data)), 'component_id');
        }

        // 4. Fetch Component Detail Score Items Definitions
        $items_map = [];
        if (!empty($all_component_ids)) {
            $comp_placeholders = implode(',', array_fill(0, count($all_component_ids), '?'));
            $stmt_items = $conn->prepare("SELECT component_id, item_index, item_name, total FROM score_items WHERE section_id = ? AND component_id IN ({$comp_placeholders})");
            $params = array_merge([$selected_section_id], $all_component_ids);
            $types = 'i' . str_repeat('i', count($all_component_ids));
            $stmt_items->bind_param($types, ...$params);
            $stmt_items->execute();
            $res_items = $stmt_items->get_result();
            while ($row = $res_items->fetch_assoc()) {
                $items_map[$row['component_id']][] = $row;
            }
            $stmt_items->close();
        }

        // 4.5 Fetch Actual Detail Scores per student
        $detail_scores_map = [];
        if (!empty($student_ids) && !empty($all_component_ids)) {
            $id_placeholders = implode(',', array_fill(0, count($student_ids), '?'));
            $comp_placeholders = implode(',', array_fill(0, count($all_component_ids), '?'));
            $stmt_det = $conn->prepare("SELECT student_id, component_id, score_index, score FROM component_detail_scores WHERE student_id IN ({$id_placeholders}) AND component_id IN ({$comp_placeholders})");
            $params = array_merge($student_ids, $all_component_ids);
            $types = str_repeat('i', count($params));
            $stmt_det->bind_param($types, ...$params);
            $stmt_det->execute();
            $res_det = $stmt_det->get_result();
            while ($row = $res_det->fetch_assoc()) {
                $detail_scores_map[$row['student_id']][$row['component_id']][$row['score_index']] = $row;
            }
            $stmt_det->close();
        }

        // 5. Fetch Final Aggregate Grades
        $all_grades_map = [];
        if (!empty($student_ids) && !empty($all_component_ids)) {
            $id_placeholders = implode(',', array_fill(0, count($student_ids), '?'));
            $comp_placeholders = implode(',', array_fill(0, count($all_component_ids), '?'));
            $stmt_grades = $conn->prepare("
                SELECT student_id, component_id, score, total
                FROM student_grades
                WHERE student_id IN ({$id_placeholders}) AND component_id IN ({$comp_placeholders})
            ");
            $params = array_merge($student_ids, $all_component_ids);
            $types = str_repeat('i', count($params));
            $stmt_grades->bind_param($types, ...$params);
            $stmt_grades->execute();
            $result_grades = $stmt_grades->get_result();
            while ($grade = $result_grades->fetch_assoc()) {
                $all_grades_map[$grade['student_id']][$grade['component_id']] = $grade;
            }
            $stmt_grades->close();
        }

        // 6. Calculate Grades & Bind Items
        foreach ($students as $student) {
            $student_id_pk = $student['student_id_pk'];
            $grades = [];
            
            $total_weighted_score = 0;
            $running_weighted_sum = 0;
            $running_weight_divisor = 0;

            foreach ($periods as $period) {
                $period_id = $period['period_id'];
                $period_name = $period['period_name'];
                $period_weight = (float)$period['period_weight']; 

                $current_period_components = $component_data[$period_id] ?? [];
                
                $period_actual_weighted_score_sum = 0; 
                $period_max_component_weight_sum = 0; 

                $period_running_contribution = 0;
                $period_running_divisor = 0;

                $detailed_scores = [];

                if (!empty($current_period_components)) {
                    foreach ($current_period_components as $comp) {
                        $comp_id = $comp['component_id'];
                        $comp_weight = (float)$comp['component_weight']; 

                        $grade_info = $all_grades_map[$student_id_pk][$comp_id] ?? ['score' => 0, 'total' => 0];
                        $score = (float)$grade_info['score'];
                        $total = (float)$grade_info['total'];

                        $component_percentage = 0.00;
                        $weighted_contribution = 0.00;
                        
                        $period_max_component_weight_sum += $comp_weight;

                        if ($total > 0) {
                            $component_percentage = ($score / $total) * 100;
                            $weighted_contribution = ($component_percentage / 100) * $comp_weight;
                            
                            $period_actual_weighted_score_sum += $weighted_contribution;
                            
                            // For Running Grade
                            $period_running_contribution += $weighted_contribution;
                            $period_running_divisor += $comp_weight;
                        } 
                        
                        $comp_equiv_data = getEquivalentGrade($component_percentage);

                        // Attach specific score items if available
                        $comp_items = [];
                        if (isset($items_map[$comp_id])) {
                            foreach ($items_map[$comp_id] as $item) {
                                $idx = $item['item_index'];
                                $s_score = $detail_scores_map[$student_id_pk][$comp_id][$idx] ?? null;
                                $comp_items[] = [
                                    'name' => htmlspecialchars($item['item_name']),
                                    'max' => (float)$item['total'],
                                    'score' => $s_score ? (float)$s_score['score'] : null
                                ];
                            }
                        }

                        $detailed_scores[] = [
                            'name' => $comp['component_name'],
                            'weight' => $comp_weight,
                            'score' => $score,
                            'total' => $total,
                            'percentage' => round($component_percentage, 2),
                            'contribution' => round($weighted_contribution, 2),
                            'equiv_grade' => $comp_equiv_data['grade'],
                            'items' => $comp_items
                        ];
                    }
                }

                // Period Grade Logic
                $period_calculated_grade = 0;
                if ($period_max_component_weight_sum > 0) {
                    $period_calculated_grade = ($period_actual_weighted_score_sum / $period_max_component_weight_sum) * 100;
                    $total_weighted_score += ($period_calculated_grade / 100) * $period_weight;
                    
                    if ($period_running_divisor > 0) {
                        $period_run_grade = ($period_running_contribution / $period_running_divisor) * 100;
                        $total_comp_weight = $period_max_component_weight_sum > 0 ? $period_max_component_weight_sum : 100;
                        $completion_ratio = $period_running_divisor / $total_comp_weight;
                        $effective_period_weight = $period_weight * $completion_ratio;
                        $effective_contribution = ($period_run_grade / 100) * $effective_period_weight;
                        
                        $running_weighted_sum += $effective_contribution;
                        $running_weight_divisor += $effective_period_weight;
                    }
                }
                
                $grade_conversion = getEquivalentGrade($period_calculated_grade);

                $grades[$period_name] = [
                    'percentage' => number_format($period_calculated_grade, 2),
                    'grade_point' => $grade_conversion['grade'],
                    'description' => $grade_conversion['description'],
                    'weight' => $period_weight, 
                    'details' => $detailed_scores
                ];
            }

            // --- FINAL & RUNNING GRADE CALCULATION ---
            $final_percentage = $total_weighted_score; 
            $final_grade_data = getEquivalentGrade($final_percentage);
            
            // Running Grade Calculation
            $running_grade_val = 0;
            $running_grade_ched = 'N/A';
            if ($running_weight_divisor > 0) {
                $running_grade_val = ($running_weighted_sum / $running_weight_divisor) * 100;
                $running_grade_ched = getEquivalentGrade($running_grade_val)['grade'];
            }
            
            $status_data = getEquivalentGrade($running_grade_val);

            $student_grades[] = [
                'student_pk_id' => $student_id_pk,
                'student_id' => $student['student_id'],
                'full_name' => $student['full_name'],
                'gender' => $student['gender'] ?? 'N/A',
                'email' => $student['email'] ?? 'N/A',
                'profile_pic' => $student['profile_pic'],
                'year_section' => ($student['year_name'] ?? '?') . ' - ' . ($student['section_name'] ?? '?'),
                'grades' => $grades,
                'final_percentage' => number_format($final_percentage, 2) . '%',
                'final_grade_point' => $final_grade_data['grade'],
                'final_description' => $status_data['description'],
                'running_grade' => number_format($running_grade_val, 2) . '%',
                'running_grade_ched' => $running_grade_ched
            ];
        }

    } catch (Exception $e) {
        $_SESSION['swal_type'] = 'error';
        $_SESSION['swal_title'] = 'Database Error';
        $_SESSION['swal_msg'] = $e->getMessage();
    }
}
skip_grade_calculation:
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Grade Viewer | Academic Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <script>
        // Pass PHP data to JS for the modal
        const ALL_STUDENT_GRADES_DATA = <?= json_encode($student_grades) ?>;
        const DEFAULT_AVATAR = "<?= $default_avatar ?>";
    </script>
    
    <style>
        :root { 
            --primary-main: <?php echo $theme_colors['primary_color']; ?>;
            --primary-rgb: <?php echo $primary_rgb; ?>;
            --secondary-main: <?php echo $theme_colors['secondary_color']; ?>;
            --bg-page: #f1f5f9; 
            --text-main: #1e293b; 
            --border-color: #e2e8f0;
            --table-header-bg: #f8fafc; 
            --stripe-color: rgba(var(--primary-rgb), 0.02);
            --final-col-bg: transparent;
            --final-separator-color: rgba(var(--primary-rgb), 0.2);
            --table-hover-bg: rgba(var(--primary-rgb), 0.04);
            --primary-dark-text: <?php echo $theme_colors['primary_color']; ?>;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.05);
            --shadow-md: 0 4px 6px -2px rgba(0,0,0,0.05);
            --shadow-lg: 0 10px 15px -3px rgba(0,0,0,0.05);
            
            /* Column Widths for Matrix Scroll Sync */
            --col-num-w: 50px;
            --col-id-w: 120px;
            --col-name-w: 250px;
        }
        
        body { 
            background-color: var(--bg-page); 
            font-family: 'Inter', sans-serif; 
            color: var(--text-main); 
            font-size: 0.9rem;
        }
        
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { 
            width: 100%; 
            min-height: 100vh; 
            margin-left: 280px; 
            transition: margin 0.3s ease;
        }
        
        @media (max-width: 992px) { 
            #page-content-wrapper { margin-left: 0; } 
        }
        
        /* Navbar */
        .navbar-modern {
            background: white;
            border-bottom: 1px solid var(--border-color);
            padding: 0.75rem 1.5rem;
            box-shadow: var(--shadow-sm);
        }
        
        .avatar-circle {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--primary-main);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 1rem;
            box-shadow: var(--shadow-sm);
        }
        
        /* Filter Card */
        .filter-card {
            background: white;
            border: 1px solid var(--border-color);
            border-radius: 16px;
            box-shadow: var(--shadow-md);
            margin-bottom: 1.5rem;
            overflow: hidden;
            transition: all 0.3s ease;
        }
        
        .filter-header {
            background: white;
            padding: 1rem 1.5rem;
            cursor: pointer;
            border-bottom: 1px solid transparent;
            transition: all 0.2s ease;
        }
        
        .filter-header:hover { background: #fafcff; }
        .filter-header.active { border-bottom: 1px solid var(--border-color); }
        
        .filter-header .icon-box-dynamic {
            background: rgba(var(--primary-rgb), 0.1);
            color: var(--primary-main);
            width: 32px;
            height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
        }
        
        .form-select-modern {
            font-size: 0.85rem;
            padding: 0.6rem 1rem;
            border-radius: 10px;
            border: 1px solid var(--border-color);
            background-color: #f8fafc;
            transition: all 0.2s ease;
        }
        
        .form-select-modern:focus {
            border-color: var(--primary-main);
            box-shadow: 0 0 0 3px rgba(var(--primary-rgb), 0.15);
            outline: none;
            background-color: #fff;
        }
        
        .filter-btn { 
            background: var(--primary-main);
            color: white;
            border: none;
            height: 44px;
            padding: 0 1.75rem;
            font-size: 0.9rem;
            font-weight: 600;
            border-radius: 10px;
            transition: all 0.2s ease;
            box-shadow: 0 2px 6px rgba(var(--primary-rgb), 0.25);
        }
        
        .filter-btn:hover { 
            background: var(--primary-main);
            filter: brightness(0.9);
            transform: translateY(-2px);
            box-shadow: 0 4px 10px rgba(var(--primary-rgb), 0.35);
        }
        
        /* Grade Card */
        .grade-card {
            background: white;
            border: 1px solid var(--border-color);
            border-radius: 16px;
            box-shadow: var(--shadow-md);
            overflow: hidden;
        }
        
        .card-header-modern {
            background: white;
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
        }
        
        .badge-info {
            background: rgba(var(--primary-rgb), 0.08);
            color: var(--primary-main);
            padding: 0.4rem 1.2rem;
            border-radius: 30px;
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.3px;
        }
        
        .search-box {
            position: relative;
            width: 320px;
            max-width: 100%;
        }
        
        .search-box input {
            width: 100%;
            padding: 0.6rem 1rem 0.6rem 2.5rem;
            border: 1px solid var(--border-color);
            border-radius: 30px;
            background: #f8fafc;
            font-size: 0.85rem;
            transition: all 0.2s ease;
        }
        
        .search-box input:focus {
            border-color: var(--primary-main);
            box-shadow: 0 0 0 3px rgba(var(--primary-rgb), 0.1);
            outline: none;
            background: #fff;
        }
        
        .search-box i {
            position: absolute;
            left: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            font-size: 0.9rem;
            pointer-events: none;
        }
        
        /* TABLE & RESPONSIVE MATRIX SCROLLING */
        .table-responsive-modern {
            max-height: 70vh;
            overflow: auto; 
            position: relative;
        }
        
        .table-responsive-modern::-webkit-scrollbar { width: 8px; height: 10px; }
        .table-responsive-modern::-webkit-scrollbar-track { background: #f8fafc; border-radius: 0 0 16px 16px; }
        .table-responsive-modern::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; border: 2px solid #f8fafc; }
        .table-responsive-modern::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
        
        .grade-table {
            width: 100%;
            border-collapse: separate; 
            border-spacing: 0;
            font-size: 0.8rem;
            min-width: 1000px;
        }
        
        .grade-table thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--table-header-bg);
            font-weight: 700;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            color: var(--primary-main);
            padding: 0.8rem 0.5rem;
            border-bottom: 2px solid var(--border-color);
            white-space: nowrap;
            text-align: center;
            vertical-align: middle;
        }
        
        .grade-table .sub-header th {
            top: 41px; 
            background: #f1f5f9;
            color: var(--text-main);
            border-bottom: 1px solid var(--border-color);
            z-index: 9;
        }
        
        .grade-table th.num-col, .grade-table td.num-col {
            width: var(--col-num-w); min-width: var(--col-num-w); max-width: var(--col-num-w);
            position: sticky; left: 0; z-index: 5;
        }
        .grade-table th.id-col, .grade-table td.id-col {
            width: var(--col-id-w); min-width: var(--col-id-w); max-width: var(--col-id-w);
            position: sticky; left: var(--col-num-w); z-index: 5;
            font-family: 'Monaco', monospace; font-size: 0.75rem; color: #64748b;
        }
        .grade-table th.name-col, .grade-table td.name-col {
            width: var(--col-name-w); min-width: var(--col-name-w); max-width: var(--col-name-w);
            position: sticky; left: calc(var(--col-num-w) + var(--col-id-w)); z-index: 5;
            text-align: left; font-weight: 600; color: var(--text-main);
            border-right: 2px solid var(--border-color);
            box-shadow: 4px 0 6px -4px rgba(0,0,0,0.1);
        }
        
        .grade-table thead tr:nth-child(1) th.num-col,
        .grade-table thead tr:nth-child(1) th.id-col,
        .grade-table tr:nth-child(1) th.name-col { z-index: 20; }
        
        .grade-table td {
            padding: 0.85rem 0.5rem;
            border-bottom: 1px solid var(--border-color);
            vertical-align: middle;
            text-align: center;
        }
        
        .grade-table tbody tr { background: #ffffff; transition: background-color 0.2s ease; }
        .grade-table tbody tr:nth-child(even) { background: #f8fafc; }
        .grade-table tbody tr:hover { background: var(--table-hover-bg) !important; }
        .grade-table tbody tr:hover td.num-col,
        .grade-table tbody tr:hover td.id-col,
        .grade-table tbody tr:hover td.name-col { background: #f1f5f9; }
        .grade-table tbody tr:nth-child(even) td.num-col,
        .grade-table tbody tr:nth-child(even) td.id-col,
        .grade-table tbody tr:nth-child(even) td.name-col { background: #f8fafc; }
        .grade-table tbody tr:nth-child(odd) td.num-col,
        .grade-table tbody tr:nth-child(odd) td.id-col,
        .grade-table tbody tr:nth-child(odd) td.name-col { background: #ffffff; }
        
        .grade-table th.pct-col, .grade-table td.pct-col { width: 75px; min-width: 75px; }
        .grade-table th.gp-col, .grade-table td.gp-col { width: 65px; min-width: 65px; }
        .grade-table td.pct-col { font-weight: 700; color: var(--primary-main); }
        .grade-table td.gp-col { font-weight: 700; color: var(--text-main); }
        
        .final-separator { border-left: 2px solid var(--final-separator-color) !important; }
        .final-pct, .final-gp { font-weight: 800; font-size: 0.9rem; }
        
        .running-grade { color: var(--primary-main); font-weight: 700; background: rgba(var(--primary-rgb), 0.05); }
        
        .final-status-cell {
            font-weight: 800;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            min-width: 120px;
        }
        
        .status-Excellent, .status-Superior, .status-Very-Good, .status-Good,
        .status-Very-Satisfactory, .status-High-Average, .status-Average, .status-Fair,
        .status-Passed { color: #059669; }
        .status-Failure { color: #dc2626; }
        .status-NO-GRADE-YET { color: #94a3b8; font-style: italic; }
        
        /* Clickable Cells UX */
        .clickable-grade {
            cursor: pointer;
            position: relative;
            background: rgba(var(--primary-rgb), 0.03);
            border-radius: 6px;
            transition: all 0.2s ease;
            box-shadow: inset 0 0 0 1px transparent;
        }
        .clickable-grade:hover {
            background: rgba(var(--primary-rgb), 0.12) !important;
            box-shadow: inset 0 0 0 1px rgba(var(--primary-rgb), 0.3);
            transform: scale(1.08);
            z-index: 2;
        }
        
        /* Modal Styles */
        .modal-modern .modal-content {
            border: none;
            border-radius: 20px;
            overflow: hidden;
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04);
        }
        .modal-header-modern {
            background: var(--primary-main);
            color: white;
            padding: 1.5rem;
            border: none;
            position: relative;
        }
        .modal-header-modern .btn-close { display: none; }
        
        /* Modal Body Scrollbar Styling */
        .modal-body::-webkit-scrollbar { width: 6px; }
        .modal-body::-webkit-scrollbar-track { background: #f1f5f9; }
        .modal-body::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; }
        .modal-body::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
        
        .student-profile-card { background: #f8fafc; border-radius: 16px; padding: 1.5rem; margin-bottom: 1.5rem; }
        .profile-img-modal {
            width: 80px; height: 80px; border-radius: 50%;
            object-fit: cover; border: 3px solid white; box-shadow: var(--shadow-md);
        }
        
        .detail-table { width: 100%; border-collapse: collapse; }
        .detail-table th {
            background: #f1f5f9; padding: 0.75rem 1rem; font-weight: 600;
            font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.3px;
            color: #475569; border-bottom: 2px solid var(--border-color);
        }
        .detail-table td { padding: 0.75rem 1rem; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        
        .badge-component {
            background: rgba(var(--primary-rgb), 0.1);
            color: var(--primary-main);
            padding: 0.2rem 0.5rem; border-radius: 4px; font-size: 0.7rem; font-weight: 600;
        }
        
        .summary-stats {
            background: linear-gradient(135deg, var(--primary-main) 0%, <?php echo $theme_colors['secondary_color']; ?> 100%);
            color: white; padding: 1rem 1.5rem; border-radius: 12px;
        }
        
        .empty-state-box {
            padding: 4rem 1.5rem; text-align: center; background: white;
            border-radius: 16px; border: 2px dashed #e2e8f0; box-shadow: var(--shadow-sm);
        }
        
        .fade-in { animation: fadeIn 0.4s ease forwards; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        
        [data-tooltip] { position: relative; cursor: help; }
        [data-tooltip]:before {
            content: attr(data-tooltip);
            position: absolute; bottom: 100%; left: 50%; transform: translateX(-50%);
            padding: 0.4rem 0.8rem; background: #1e293b; color: white;
            font-size: 0.7rem; border-radius: 6px; white-space: nowrap;
            opacity: 0; visibility: hidden; transition: all 0.2s ease; z-index: 20; box-shadow: var(--shadow-md);
        }
        [data-tooltip]:hover:before { opacity: 1; visibility: visible; bottom: calc(100% + 5px); }
        
        @media (max-width: 768px) {
            .container-fluid { padding-left: 1rem !important; padding-right: 1rem !important; }
            .card-header-modern { flex-direction: column; align-items: flex-start; }
            .search-box { width: 100%; }
            .filter-btn { margin-top: 0.5rem; }
            .grade-table th.num-col, .grade-table td.num-col,
            .grade-table th.id-col, .grade-table td.id-col { display: none; }
            .grade-table th.name-col, .grade-table td.name-col { left: 0; }
        }
    </style>
</head>
<body>

    <div class="modal fade modal-modern" id="detailModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
            <div class="modal-content">
                <div class="modal-header-modern">
                    <h5 class="modal-title fw-bold" id="modalTitle">
                        <i class="fas fa-chart-pie me-2"></i>Detailed Scores
                    </h5>
                </div>
                <div class="modal-body p-4" id="modalBody">
                    </div>
                <div class="modal-footer bg-light border-0 p-3">
                    <button type="button" class="btn btn-light fw-semibold rounded-3 px-4 shadow-sm" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>Close
                    </button>
                </div>
            </div>
        </div>
    </div>
    
    <div id="sidebar-overlay" class="d-lg-none"></div>
    <div class="d-flex" id="wrapper">
    
        <?php if ($role === 'admin') include 'admin_sidebar.php'; else include 'sidebar.php'; ?>

        <div id="page-content-wrapper">
            <nav class="navbar navbar-modern">
                <div class="d-flex align-items-center w-100">
                    <button class="btn btn-light d-lg-none rounded-3 me-3 shadow-sm" id="menu-toggle">
                        <i class="fas fa-bars"></i>
                    </button>
                    <div>
                        <h5 class="m-0 fw-bold" style="color: var(--primary-main);">
                            <i class="fas fa-graduation-cap me-2"></i>Grade Reports
                        </h5>
                    </div>
                    <div class="ms-auto d-flex align-items-center gap-3">
                        <div class="text-end d-none d-md-block">
                            <div class="fw-semibold text-dark"><?= htmlspecialchars($user_name) ?></div>
                            <small class="text-secondary-emphasis"><?= ucfirst($role) ?></small>
                        </div>
                        <div class="avatar-circle">
                            <?= substr($user_name, 0, 1) ?>
                        </div>
                    </div>
                </div>
            </nav>

            <div class="container-fluid px-4 py-4">
                
                <div class="filter-card fade-in">
                    <div class="filter-header d-flex justify-content-between align-items-center" data-bs-toggle="collapse" data-bs-target="#filterBody">
                        <div class="d-flex align-items-center gap-3">
                            <div class="icon-box-dynamic shadow-sm">
                                <i class="fas fa-filter"></i>
                            </div>
                            <div>
                                <h6 class="fw-bold mb-0">Report Filters</h6>
                                <small class="text-secondary-emphasis">Select subject, year and section</small>
                            </div>
                        </div>
                        <i class="fas fa-chevron-down text-secondary chevron-icon"></i>
                    </div>

                    <div id="filterBody" class="collapse show">
                        <div class="card-body p-4 bg-white">
                            <form method="POST" class="row g-3 align-items-end">
                                <div class="col-lg-3 col-md-6">
                                    <label class="form-label small fw-bold text-secondary-emphasis mb-2 text-uppercase" style="font-size:0.7rem;">
                                        <i class="fas fa-book me-1"></i>Subject
                                    </label>
                                    <select name="subject" class="form-select form-select-modern" required>
                                        <option value="">-- Select Subject --</option>
                                        <?php foreach ($subjects as $subject): ?>
                                            <option value="<?= $subject['id'] ?>" <?= isSelected($subject['id'], $selected_subject_id) ?>>
                                                <?= htmlspecialchars("{$subject['subject_code']} - {$subject['subject_name']}") ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-lg-2 col-md-6">
                                    <label class="form-label small fw-bold text-secondary-emphasis mb-2 text-uppercase" style="font-size:0.7rem;">
                                        <i class="fas fa-calendar me-1"></i>Year
                                    </label>
                                    <select name="year" class="form-select form-select-modern" required>
                                        <option value="">-- Select Year --</option>
                                        <?php foreach ($years as $year): ?>
                                            <option value="<?= $year['id'] ?>" <?= isSelected($year['id'], $selected_year_id) ?>>
                                                <?= htmlspecialchars($year['year_name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-lg-2 col-md-6">
                                    <label class="form-label small fw-bold text-secondary-emphasis mb-2 text-uppercase" style="font-size:0.7rem;">
                                        <i class="fas fa-users me-1"></i>Section
                                    </label>
                                    <select name="section" class="form-select form-select-modern" required>
                                        <option value="">-- Select Section --</option>
                                        <?php foreach ($sections as $section): ?>
                                            <option value="<?= $section['id'] ?>" <?= isSelected($section['id'], $selected_section_id) ?>>
                                                <?= htmlspecialchars($section['section_name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-lg-5 col-md-6 d-flex align-items-end">
                                    <button type="submit" class="btn filter-btn w-100">
                                        <i class="fas fa-sync-alt me-2"></i>Load Grades
                                    </button>
                                </div>
                            </form>
                            
                            <?php if ($filters_submitted && $student_grades): ?>
                            <div class="mt-4 pt-3 border-top d-flex flex-wrap gap-2">
                                <div class="badge-info">
                                    <i class="fas fa-clock me-1"></i><?= htmlspecialchars($schedule_info) ?>
                                </div>
                                <div class="badge-info">
                                    <i class="fas fa-layer-group me-1"></i><?= count($students) ?> Students
                                </div>
                                <div class="badge-info">
                                    <i class="fas fa-tag me-1"></i><?= htmlspecialchars($subject_info['semester']) ?>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if ($student_grades): ?>
                    <div class="grade-card fade-in">
                        <div class="card-header-modern">
                            <div>
                                <h5 class="fw-bold mb-1" style="color: var(--primary-main);">
                                    <?= htmlspecialchars($subject_info['subject_code']) ?> - <?= htmlspecialchars($subject_info['subject_name']) ?>
                                </h5>
                                <div class="d-flex align-items-center gap-3 text-secondary-emphasis small fw-semibold">
                                    <span><i class="fas fa-users text-primary opacity-75 me-1"></i><?= htmlspecialchars($section_info['section_name']) ?></span>
                                    <span><i class="fas fa-calendar text-primary opacity-75 me-1"></i><?= htmlspecialchars($year_info['year_name']) ?></span>
                                </div>
                            </div>
                            <div class="search-box">
                                <i class="fas fa-search"></i>
                                <input type="text" id="liveSearchInput" onkeyup="filterGradeTable()" 
                                       placeholder="Search by student name or ID...">
                            </div>
                        </div>

                        <div class="table-responsive-modern">
                            <table class="grade-table" id="gradeTable">
                                <thead>
                                    <tr class="period-header">
                                        <th rowspan="2" class="num-col">#</th>
                                        <th rowspan="2" class="id-col">STUDENT ID</th>
                                        <th rowspan="2" class="name-col">STUDENT NAME</th>
                                        <?php foreach ($periods as $period_def): ?>
                                            <th colspan="2" data-tooltip="Weight: <?= $period_def['period_weight'] ?>%">
                                                <?= htmlspecialchars($period_def['period_name']) ?>
                                            </th>
                                        <?php endforeach; ?>
                                        <th colspan="6" class="final-separator">FINAL GRADE</th>
                                    </tr>
                                    <tr class="sub-header">
                                        <?php foreach ($periods as $period_def): ?>
                                            <th class="pct-col">%</th>
                                            <th class="gp-col">GP</th>
                                        <?php endforeach; ?>
                                        <th class="final-separator pct-col">%</th>
                                        <th class="gp-col">GP</th>
                                        <th class="pct-col" data-tooltip="Running Grade">RUN%</th>
                                        <th class="gp-col" data-tooltip="Click for combined breakdown">RUNGP</th>
                                        <th class="status-col">STATUS</th>
                                    </tr>
                                </thead>
                                <tbody id="gradeTableBody">
                                    <?php $row_number = 1; foreach ($student_grades as $student_grade): 
                                        $status_class = preg_replace('/[^a-zA-Z0-9-]/', '-', str_replace(' ', '-', $student_grade['final_description']));
                                    ?>
                                        <tr data-student-pk="<?= $student_grade['student_pk_id'] ?>">
                                            <td class="num-col fw-semibold text-secondary-emphasis"><?= $row_number++ ?></td>
                                            <td class="id-col"><?= htmlspecialchars($student_grade['student_id']) ?></td>
                                            <td class="name-col">
                                                <div class="d-flex align-items-center gap-2">
                                                    <img src="<?= htmlspecialchars($student_grade['profile_pic'] ?: $default_avatar) ?>" 
                                                         class="rounded-circle shadow-sm" width="28" height="28" style="object-fit: cover;" alt="">
                                                    <span class="text-truncate" style="max-width: 180px;"><?= htmlspecialchars($student_grade['full_name']) ?></span>
                                                </div>
                                            </td>
                                            
                                            <?php foreach ($periods as $period_def):
                                                $grade_data = $student_grade['grades'][$period_def['period_name']] ?? ['percentage' => 'N/A', 'grade_point' => 'N/A'];
                                            ?>
                                                <td class="pct-col clickable-grade" 
                                                    data-period="<?= htmlspecialchars($period_def['period_name']) ?>" 
                                                    data-is-running="false"
                                                    data-bs-toggle="modal" 
                                                    data-bs-target="#detailModal"
                                                    data-tooltip="View Details">
                                                    <?= $grade_data['percentage'] ?>
                                                </td>
                                                <td class="gp-col"><?= $grade_data['grade_point'] ?></td>
                                            <?php endforeach; ?>

                                            <td class="final-separator pct-col final-pct"><?= $student_grade['final_percentage'] ?></td>
                                            <td class="gp-col final-gp"><?= $student_grade['final_grade_point'] ?></td>
                                            
                                            <td class="pct-col running-grade"><?= $student_grade['running_grade'] ?></td>
                                            <td class="gp-col running-grade clickable-grade"
                                                data-is-running="true"
                                                data-bs-toggle="modal" 
                                                data-bs-target="#detailModal"
                                                data-tooltip="View Full Breakdown">
                                                <?= $student_grade['running_grade_ched'] ?>
                                            </td>
                                            
                                            <td class="final-status-cell">
                                                <span class="status-<?= $status_class ?> px-2 py-1 rounded-pill bg-opacity-10 d-inline-block">
                                                    <?= htmlspecialchars($student_grade['final_description']) ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        
                        <div class="card-footer bg-light p-3 border-top">
                            <small class="text-secondary-emphasis fw-semibold">
                                <i class="fas fa-mouse-pointer me-2 text-primary"></i>
                                Click on any period percentage cell or the RUNGP cell to view the detailed component scores breakdown.
                            </small>
                        </div>
                    </div>
                <?php elseif ($filters_submitted): ?>
                    <div class="empty-state-box fade-in mt-3">
                        <div class="mb-4">
                            <div class="icon-box-dynamic mx-auto shadow-sm" style="width: 80px; height: 80px; font-size: 2rem; border-radius: 20px;">
                                <i class="fas fa-folder-open"></i>
                            </div>
                        </div>
                        <h4 class="fw-bold text-dark mb-2">No Records Found</h4>
                        <p class="text-secondary mb-4">We couldn't find any enrolled students or grades for the selected criteria.</p>
                        <button type="button" class="btn btn-outline-secondary rounded-pill px-4" onclick="document.querySelector('select[name=\'subject\']').focus();">
                            Adjust Filters
                        </button>
                    </div>
                <?php else: ?>
                     <div class="empty-state-box fade-in mt-3">
                        <div class="mb-4">
                            <div class="icon-box-dynamic mx-auto shadow-sm" style="width: 80px; height: 80px; font-size: 2rem; border-radius: 20px;">
                                <i class="fas fa-search"></i>
                            </div>
                        </div>
                        <h4 class="fw-bold text-dark mb-2">Ready to View Grades</h4>
                        <p class="text-secondary">Please select a subject, year, and section from the filters above to load the report matrix.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Toggle sidebar
        const toggleButton = document.getElementById("menu-toggle");
        const sidebar = document.getElementById("sidebar-wrapper");
        const overlay = document.getElementById("sidebar-overlay");
        
        if(toggleButton && sidebar) {
            toggleButton.addEventListener('click', function() { 
                sidebar.classList.toggle("toggled");
                if(overlay) overlay.classList.toggle("active");
            });
        }
        if(overlay) {
            overlay.addEventListener('click', function() { 
                if(sidebar) sidebar.classList.remove("toggled");
                overlay.classList.remove("active");
            });
        }

        function filterGradeTable() {
            const input = document.getElementById("liveSearchInput");
            const filter = input.value.toUpperCase();
            const rows = document.getElementById("gradeTableBody").getElementsByTagName("tr");
            
            for (let i = 0; i < rows.length; i++) {
                const nameCol = rows[i].querySelector(".name-col");
                const idCol = rows[i].querySelector(".id-col");
                
                if (nameCol && idCol) {
                    const txtValue = (nameCol.textContent + idCol.textContent).toUpperCase();
                    if (txtValue.indexOf(filter) > -1) {
                        rows[i].style.display = "";
                    } else {
                        rows[i].style.display = "none";
                    }
                }
            }
        }

        // Reusable function to build the Component Tables with expanding items
        function buildComponentTable(details, periodIndex) {
            let html = `
            <div class="table-responsive rounded-3 border bg-white mb-3">
                <table class="detail-table mb-0">
                    <thead>
                        <tr>
                            <th>Component</th>
                            <th class="text-end">Score</th>
                            <th class="text-end">Max</th>
                            <th class="text-end">%</th>
                            <th class="text-end">CHED</th>
                            <th class="text-end">Contrib.</th>
                        </tr>
                    </thead>
                    <tbody>`;

            let totalPercentage = 0;
            let componentCount = 0;

            details.forEach((item, idx) => {
                const scoreClass = (item.percentage !== 'N/A' && parseFloat(item.percentage) < 75) ? 'text-danger fw-bold' : '';
                totalPercentage += parseFloat(item.percentage) || 0;
                componentCount++;
                
                let collapseId = `collapse-${periodIndex}-${idx}`;
                let toggleIcon = '';
                let itemsHtml = '';

                if (item.items && item.items.length > 0) {
                    toggleIcon = `<i class="fas fa-chevron-down ms-2 text-primary opacity-50" style="font-size: 0.7rem;"></i>`;
                    
                    let itemRows = item.items.map(sub => `
                        <tr>
                            <td class="ps-4 py-2 border-0 text-start text-secondary" style="font-size: 0.75rem;">
                                <i class="fas fa-level-up-alt fa-rotate-90 me-2 text-muted opacity-50"></i>${sub.name}
                            </td>
                            <td class="py-2 border-0 text-end text-secondary fw-semibold" style="font-size: 0.75rem;">${sub.score !== null ? sub.score : '-'}</td>
                            <td class="py-2 border-0 text-end text-secondary" style="font-size: 0.75rem;">${sub.max}</td>
                            <td colspan="3" class="py-2 border-0"></td>
                        </tr>
                    `).join('');

                    itemsHtml = `
                        <tr class="collapse" id="${collapseId}">
                            <td colspan="6" class="p-0 border-0 bg-light">
                                <table class="table table-sm table-borderless mb-0 w-100">
                                    <tbody>${itemRows}</tbody>
                                </table>
                            </td>
                        </tr>
                    `;
                }

                // If items exist, make row clickable
                let rowAttrs = '';
                if (item.items && item.items.length > 0) {
                    rowAttrs = `data-bs-toggle="collapse" data-bs-target="#${collapseId}" style="cursor:pointer;" title="Click to view breakdown"`;
                }

                html += `<tr ${rowAttrs}>
                    <td>
                        <span class="fw-semibold text-dark">${item.name}</span>
                        <span class="badge-component ms-2">${item.weight}%</span>
                        ${toggleIcon}
                    </td>
                    <td class="text-end ${scoreClass}">${item.score}</td>
                    <td class="text-end text-secondary-emphasis">${item.total}</td>
                    <td class="text-end fw-bold ${scoreClass}">${item.percentage}%</td>
                    <td class="text-end"><span class="badge bg-light text-dark border px-2 py-1 shadow-sm">${item.equiv_grade}</span></td>
                    <td class="text-end text-secondary-emphasis fw-semibold">${item.contribution}%</td>
                </tr>`;
                
                html += itemsHtml; // Append the collapsible items row
            });

            const averagePercentage = componentCount > 0 ? (totalPercentage / componentCount).toFixed(2) : '0.00';
            
            html += `</tbody></table></div>`;
            return html;
        }

        // Modal Logic
        const detailModalEl = document.getElementById('detailModal');
        const modalBody = document.getElementById("modalBody");
        const modalTitle = document.getElementById("modalTitle");

        if (detailModalEl) {
            detailModalEl.addEventListener('show.bs.modal', function (event) {
                const cell = event.relatedTarget;
                const row = cell.closest('tr');
                if (!row) return;

                const studentPk = row.dataset.studentPk;
                const isRunning = cell.dataset.isRunning === 'true';
                
                const studentData = ALL_STUDENT_GRADES_DATA.find(s => s.student_pk_id == studentPk);
                if (!studentData) return;

                const profilePicSrc = studentData.profile_pic || DEFAULT_AVATAR;

                let content = `
                    <div class="student-profile-card shadow-sm d-flex align-items-center gap-4 border border-light">
                        <img src="${profilePicSrc}" alt="Profile" class="profile-img-modal" onerror="this.src='${DEFAULT_AVATAR}'">
                        <div class="flex-grow-1">
                            <h5 class="fw-bold mb-3" style="color: var(--primary-main);">${studentData.full_name}</h5>
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <div class="d-flex align-items-center gap-2 mb-2">
                                        <i class="fas fa-id-card text-secondary-emphasis" style="width: 16px;"></i>
                                        <span class="small fw-semibold">${studentData.student_id}</span>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <i class="fas fa-layer-group text-secondary-emphasis" style="width: 16px;"></i>
                                        <span class="small text-secondary">${studentData.year_section}</span>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="d-flex align-items-center gap-2 mb-2">
                                        <i class="fas fa-envelope text-secondary-emphasis" style="width: 16px;"></i>
                                        <span class="small text-secondary">${studentData.email}</span>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <i class="fas fa-venus-mars text-secondary-emphasis" style="width: 16px;"></i>
                                        <span class="small text-secondary">${studentData.gender}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>`;

                if (isRunning) {
                    modalTitle.innerHTML = `<i class="fas fa-layer-group me-2 opacity-75"></i>Overall Running Grade Report`;
                    
                    let pIdx = 0;
                    for (const [pName, pGrade] of Object.entries(studentData.grades)) {
                        content += `
                        <h6 class="fw-bold mb-2 mt-4 text-uppercase text-secondary-emphasis d-flex align-items-center justify-content-between" style="font-size: 0.8rem; letter-spacing: 0.5px;">
                            <span><i class="fas fa-calendar-alt me-2 text-primary"></i>${pName} Breakdown</span>
                            <span class="badge bg-primary bg-opacity-10 text-primary px-2 py-1">Period Grade: ${pGrade.grade_point}</span>
                        </h6>`;
                        content += buildComponentTable(pGrade.details, pIdx);
                        pIdx++;
                    }

                    content += `
                    <div class="summary-stats mt-4 shadow-sm">
                        <div class="row align-items-center text-center">
                            <div class="col-6 border-end border-light border-opacity-25">
                                <small class="opacity-75 text-uppercase" style="font-size:0.65rem; letter-spacing: 0.5px;">Running Percentage</small>
                                <div class="h4 mb-0 fw-bold mt-1">${studentData.running_grade}</div>
                            </div>
                            <div class="col-6">
                                <small class="opacity-75 text-uppercase" style="font-size:0.65rem; letter-spacing: 0.5px;">CHED Equivalent</small>
                                <div class="h4 mb-0 fw-bold mt-1">${studentData.running_grade_ched}</div>
                            </div>
                        </div>
                    </div>`;

                } else {
                    const periodName = cell.dataset.period;
                    const periodGrade = studentData.grades[periodName];
                    if (!periodGrade || !periodGrade.details) return;

                    modalTitle.innerHTML = `<i class="fas fa-chart-bar me-2 opacity-75"></i>${periodName} Report`;
                    
                    content += `
                    <h6 class="fw-bold mb-3 mt-4 text-uppercase text-secondary-emphasis" style="font-size: 0.8rem; letter-spacing: 0.5px;">
                        <i class="fas fa-tasks me-2"></i>Component Breakdown
                    </h6>`;
                    
                    content += buildComponentTable(periodGrade.details, 0);

                    // Compute average of components for summary
                    let sumPct = 0; let count = 0;
                    periodGrade.details.forEach(i => { sumPct += parseFloat(i.percentage)||0; count++; });
                    let avg = count > 0 ? (sumPct/count).toFixed(2) : '0.00';

                    content += `
                    <div class="summary-stats mt-4 shadow-sm">
                        <div class="row align-items-center text-center">
                            <div class="col-4 border-end border-light border-opacity-25">
                                <small class="opacity-75 text-uppercase" style="font-size:0.65rem; letter-spacing: 0.5px;">Average Score</small>
                                <div class="h4 mb-0 fw-bold mt-1">${avg}%</div>
                            </div>
                            <div class="col-4 border-end border-light border-opacity-25">
                                <small class="opacity-75 text-uppercase" style="font-size:0.65rem; letter-spacing: 0.5px;">Period Grade</small>
                                <div class="h4 mb-0 fw-bold mt-1">${periodGrade.percentage}%</div>
                            </div>
                            <div class="col-4">
                                <small class="opacity-75 text-uppercase" style="font-size:0.65rem; letter-spacing: 0.5px;">CHED Equivalent</small>
                                <div class="h4 mb-0 fw-bold mt-1">${periodGrade.grade_point}</div>
                            </div>
                        </div>
                    </div>`;
                }

                modalBody.innerHTML = content;
            });
        }

        // Loading state
        const filterForm = document.querySelector('form');
        if (filterForm) {
            filterForm.addEventListener('submit', function() {
                const btn = this.querySelector('button[type="submit"]');
                const originalText = btn.innerHTML;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Loading Matrix...';
                btn.disabled = true;
                setTimeout(() => { btn.innerHTML = originalText; btn.disabled = false; }, 10000);
            });
        }
    </script>
</body>
</html>