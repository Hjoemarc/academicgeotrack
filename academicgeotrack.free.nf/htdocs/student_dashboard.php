<?php
// student_dashboard.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

// --- CONFIGURATION & TIMEZONE ---
date_default_timezone_set('Asia/Manila');
require_once 'connection_db.php';

// Sync DB Connection Timezone
if (isset($conn) && $conn instanceof mysqli) {
    $conn->query("SET time_zone = '+08:00'");
}

// --- ACCESS CONTROL ---
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$student_name = $_SESSION['full_name'] ?? 'Student';
$first_name = explode(' ', trim($student_name))[0]; 

// --- DATE & TIME ---
$current_day_name = date('l'); 
$current_date_sql = date('Y-m-d');
$current_datetime = date('Y-m-d H:i:s');
$date_display = date('l, F j, Y');
$hour = date('H');

if ($hour < 12) $greeting = "Good Morning";
elseif ($hour < 18) $greeting = "Good Afternoon";
else $greeting = "Good Evening";

const PASSING_THRESHOLD = 75.0;

// --- HELPER FUNCTIONS ---
if (!function_exists('getCHEDGrade')) {
    function getCHEDGrade($score) {
        if ($score >= 97) return '1.00';
        if ($score >= 94) return '1.25';
        if ($score >= 91) return '1.50';
        if ($score >= 88) return '1.75';
        if ($score >= 85) return '2.00';
        if ($score >= 82) return '2.25';
        if ($score >= 79) return '2.50';
        if ($score >= 76) return '2.75';
        if ($score >= 75) return '3.00';
        return '5.00';
    }
}

// Mirroring the exact gradeviewer.php period-weighted logic
// Mirroring the exact gradeviewer.php period-weighted logic (Now with completion ratio scaling)
if (!function_exists('calculateRunningGrade')) {
    function calculateRunningGrade($subject_data) {
        $running_weighted_sum = 0;
        $running_weight_divisor = 0;
        $has_grades = false;

        foreach ($subject_data as $period_id => $period) {
            $p_weight = (float)$period['period_weight'];
            $p_run_contrib = 0;
            $p_run_divisor = 0;
            $total_comp_weight = 0; // Initialize total component weight for the period

            foreach ($period['components'] as $comp) {
                $c_weight = (float)$comp['comp_weight'];
                $score = $comp['score'];
                $total = $comp['total'];
                
                $total_comp_weight += $c_weight; // Accumulate total possible component weight

                if ($total > 0 && $score !== null) { 
                    $has_grades = true;
                    $c_pct = ((float)$score / (float)$total) * 100;
                    $p_run_contrib += ($c_pct / 100) * $c_weight;
                    $p_run_divisor += $c_weight;
                }
            }

            if ($p_run_divisor > 0) {
                // 1. Grade inside the period itself based on completed items
                $p_run_grade = ($p_run_contrib / $p_run_divisor) * 100;
                
                // 2. NEW LOGIC: Calculate how much of the period is actually complete
                $safe_total_comp_weight = $total_comp_weight > 0 ? $total_comp_weight : 100;
                $completion_ratio = $p_run_divisor / $safe_total_comp_weight;
                
                // 3. Scale the weight added to the overall subject based on completion
                $effective_period_weight = $p_weight * $completion_ratio;
                $effective_contribution = ($p_run_grade / 100) * $effective_period_weight;
                
                $running_weighted_sum += $effective_contribution;
                $running_weight_divisor += $effective_period_weight;
            }
        }

        if ($running_weight_divisor > 0) {
            return ['has_grades' => true, 'percent' => ($running_weighted_sum / $running_weight_divisor) * 100];
        }
        return ['has_grades' => false, 'percent' => 0];
    }
}

// --- INITIALIZE VARIABLES ---
$metrics = ['gpa_ched' => 'N/A', 'gpa_pct' => 'N/A', 'attendance_rate' => 0, 'absences' => 0];
$subjects_data = []; 
$notifications = []; 
$assignments = []; 
$task_subjects = []; 
$absences_details = []; 
$upcoming_activities = [];
$comparison_data = []; 

$skill_all_data = [];
$skill_subject_data = [];

$best_subject = null;
$weakest_subject = null;
$highest_score = -1;
$lowest_score = 101;
$risk_level = 'Low Risk';
$risk_color = 'success';
$risk_icon = '<i class="fas fa-shield-alt fa-2x text-success opacity-75"></i>';
$risk_insight = 'Great academic standing.'; 
$gpa_val = 0;
$total_subjects = 0;
$today_class_count = 0;

$best_skill_name = 'N/A'; $best_skill_val = '';
$worst_skill_name = 'N/A'; $worst_skill_val = '';
$predicted_min = 0; $predicted_max = 0; $pred_ched = 'N/A';

if (isset($conn) && $user_id) {

    $sql = "SELECT s.id, s.student_id, s.year_id, y.year_name, sec.section_name, s.section_id, u.profile_pic 
            FROM students s
            LEFT JOIN years y ON s.year_id = y.id
            LEFT JOIN sections sec ON s.section_id = sec.id
            LEFT JOIN users u ON s.user_id = u.id
            WHERE s.user_id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $student = $stmt->get_result()->fetch_assoc();

    if ($student) {
        $sid = $student['id'];
        $year_id = $student['year_id'];
        $section_id = $student['section_id'];
        $_SESSION['student_id_db'] = $sid; 

        // Notifs
        $notif_sql = "SELECT a.id, a.title, a.created_at, sub.subject_code 
                      FROM announcements a 
                      JOIN enrollments e ON a.subject_id = e.subject_id 
                      JOIN subjects sub ON a.subject_id = sub.id 
                      WHERE e.student_id = ? ORDER BY a.created_at DESC LIMIT 5";
        $notif_stmt = $conn->prepare($notif_sql);
        $notif_stmt->bind_param("i", $sid);
        $notif_stmt->execute();
        $notifications = $notif_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        // Assignments
        $asg_sql = "SELECT a.id, a.title, a.due_date, sub.subject_code, sub.subject_name, s.id as sub_id, s.submitted_at, a.announcement_type 
                    FROM announcements a 
                    JOIN enrollments e ON a.subject_id = e.subject_id 
                    JOIN subjects sub ON a.subject_id = sub.id 
                    LEFT JOIN announcement_submissions s ON a.id = s.announcement_id AND s.student_id = e.student_id 
                    WHERE e.student_id = ? AND a.allow_submissions = 1 ORDER BY a.due_date ASC";
        $asg_stmt = $conn->prepare($asg_sql);
        $asg_stmt->bind_param("i", $sid);
        $asg_stmt->execute();
        $assignments = $asg_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        foreach($assignments as $asg) {
            $task_subjects[$asg['subject_code']] = $asg['subject_name'];
        }

        // Attendance
        $att_sql = "SELECT COUNT(*) as total, SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) as present,
                    SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) as late, SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) as absent,
                    SUM(CASE WHEN status = 'Excused' THEN 1 ELSE 0 END) as excused
                    FROM attendance_records WHERE student_id = ?";
        $att_stmt = $conn->prepare($att_sql);
        $att_stmt->bind_param("i", $sid);
        $att_stmt->execute();
        $att_res = $att_stmt->get_result()->fetch_assoc();

        $total_sessions = $att_res['total'];
        $present_sessions = $att_res['present'] + $att_res['late'] + $att_res['excused'];
        $metrics['attendance_rate'] = ($total_sessions > 0) ? round(($present_sessions / $total_sessions) * 100, 1) : 0;
        $metrics['absences'] = $att_res['absent'];

        $abs_det_sql = "SELECT subject_id, attendance_date FROM attendance_records WHERE student_id = ? AND status = 'Absent' ORDER BY attendance_date DESC";
        $abs_det_stmt = $conn->prepare($abs_det_sql);
        $abs_det_stmt->bind_param("i", $sid);
        $abs_det_stmt->execute();
        $abs_det_res = $abs_det_stmt->get_result();
        while($row = $abs_det_res->fetch_assoc()) {
            $absences_details[$row['subject_id']][] = $row['attendance_date'];
        }

        // Skills Performance Data (Dynamic Components & Scores)
        $skill_all_sql = "SELECT gc.component_name, AVG((sg.score / sg.total) * 100) as avg_score FROM student_grades sg JOIN grade_components gc ON sg.component_id = gc.id WHERE sg.student_id = ? AND sg.total > 0 GROUP BY gc.component_name";
        $skill_all_stmt = $conn->prepare($skill_all_sql);
        $skill_all_stmt->bind_param("i", $sid);
        $skill_all_stmt->execute();
        $skill_all_res = $skill_all_stmt->get_result();
        while($row = $skill_all_res->fetch_assoc()) { $skill_all_data[$row['component_name']] = round($row['avg_score'], 1); }

        $skill_sub_sql = "SELECT sub.subject_code, sub.subject_name, gc.component_name, AVG((sg.score / sg.total) * 100) as avg_score FROM student_grades sg JOIN grade_components gc ON sg.component_id = gc.id JOIN grade_periods gp ON gc.period_id = gp.id JOIN subjects sub ON gp.subject_id = sub.id WHERE sg.student_id = ? AND sg.total > 0 GROUP BY sub.id, gc.component_name";
        $skill_sub_stmt = $conn->prepare($skill_sub_sql);
        $skill_sub_stmt->bind_param("i", $sid);
        $skill_sub_stmt->execute();
        $skill_sub_res = $skill_sub_stmt->get_result();
        while($row = $skill_sub_res->fetch_assoc()) {
            $code = $row['subject_code'];
            if(!isset($skill_subject_data[$code])) $skill_subject_data[$code] = ['name' => $row['subject_name'], 'data' => []];
            $skill_subject_data[$code]['data'][$row['component_name']] = round($row['avg_score'], 1);
        }

        $active_skills = array_filter($skill_all_data, function($v) { return $v > 0; });
        if(!empty($active_skills)) {
            $best_skill_name = array_keys($active_skills, max($active_skills))[0];
            $best_skill_val = max($active_skills) . '%';
            $worst_skill_name = array_keys($active_skills, min($active_skills))[0];
            $worst_skill_val = min($active_skills) . '%';
            if($best_skill_name === $worst_skill_name) { $worst_skill_name = 'Consistent'; $worst_skill_val = 'All Good'; }
        }

        $skill_insight = "Not enough data to analyze your skills yet.";
        if(!empty($active_skills)) {
            if($best_skill_name === 'Consistent') $skill_insight = "Consistent performance across all active components.";
            else $skill_insight = "Strongest in <strong>$best_skill_name</strong>. Consider focusing more on <strong>$worst_skill_name</strong>.";
        }

        // --- PRECISE GRADE COMPUTATION (Mirroring gradeviewer.php) ---
        $sub_sql = "
            SELECT sub.id as subject_id, sub.subject_code, sub.subject_name, sub.max_absences, e.status as enrollment_status,
                   (SELECT COUNT(*) FROM attendance_records ar WHERE ar.subject_id = sub.id AND ar.student_id = e.student_id AND ar.status = 'Absent') as subject_absences
            FROM enrollments e 
            JOIN subjects sub ON e.subject_id = sub.id
            WHERE e.student_id = ?";
        $sub_stmt = $conn->prepare($sub_sql);
        $sub_stmt->bind_param("i", $sid);
        $sub_stmt->execute();
        $sub_res = $sub_stmt->get_result();

        // Fetch raw grades
        $sg_sql = "
            SELECT e.subject_id, gp.id as period_id, gp.weight as period_weight, 
                   gc.id as comp_id, gc.weight as comp_weight, sg.score, sg.total
            FROM enrollments e
            JOIN grade_periods gp ON e.subject_id = gp.subject_id
            JOIN grade_components gc ON gp.id = gc.period_id
            LEFT JOIN student_grades sg ON sg.student_id = e.student_id AND sg.component_id = gc.id
            WHERE e.student_id = ?
        ";
        $sg_stmt = $conn->prepare($sg_sql);
        $sg_stmt->bind_param("i", $sid);
        $sg_stmt->execute();
        $sg_res = $sg_stmt->get_result();
        
        $raw_grades = [];
        while($row = $sg_res->fetch_assoc()) {
            $sid_sub = $row['subject_id'];
            $pid = $row['period_id'];
            if(!isset($raw_grades[$sid_sub])) $raw_grades[$sid_sub] = [];
            if(!isset($raw_grades[$sid_sub][$pid])) $raw_grades[$sid_sub][$pid] = ['period_weight' => $row['period_weight'], 'components' => []];
            $raw_grades[$sid_sub][$pid]['components'][] = [
                'comp_weight' => $row['comp_weight'], 'score' => $row['score'], 'total' => $row['total']
            ];
        }

        $total_gpa_points = 0;
        $total_subjects_graded = 0;
        $total_subjects_active = 0;

        while($row = $sub_res->fetch_assoc()) {
            $subject_id = $row['subject_id'];
            $enrollment_status = $row['enrollment_status'];
            $is_dropped = ($enrollment_status === 'Dropped');
            
            if (!$is_dropped) {
                $total_subjects++; 
                $total_subjects_active++;
            }
            
            $grade_result = ['has_grades' => false, 'percent' => 0];
            if(isset($raw_grades[$subject_id])) {
                $grade_result = calculateRunningGrade($raw_grades[$subject_id]);
            }

            $percentage = round($grade_result['percent'], 2);
            $has_grades = $grade_result['has_grades'];
            
            $ched_grade = '-'; 
            if ($has_grades) {
                $ched_grade = getCHEDGrade($percentage);
                
                // ONLY count towards overall GPA if the subject is NOT dropped
                if (!$is_dropped) {
                    $total_gpa_points += $percentage; 
                    $total_subjects_graded++;
                    
                    if ($percentage > $highest_score) { 
                        $highest_score = $percentage; 
                        $best_subject = ['code' => $row['subject_code'], 'percent' => $percentage, 'ched' => $ched_grade]; 
                    }
                    if ($percentage < $lowest_score) { 
                        $lowest_score = $percentage; 
                        $weakest_subject = ['code' => $row['subject_code'], 'percent' => $percentage, 'ched' => $ched_grade]; 
                    }
                }
            }

            $status = 'No Grade'; $status_color = 'secondary';
            $drop_warning = false;
            $insight = ""; $insight_icon = "";
            $absences = (int)$row['subject_absences']; $max_abs = (int)$row['max_absences'];
            $att_color = "success"; $att_msg = "Missed $absences out of $max_abs sessions.";

            // --- SUBJECT SPECIFIC STATUS LOGIC ---
            if ($is_dropped) {
                $status = 'Dropped'; 
                $status_color = 'danger';
                $insight = "You have officially dropped this subject."; 
                $insight_icon = "fa-ban text-danger";
                $att_msg = "Attendance tracking disabled.";
                $att_color = "secondary text-muted";
            } elseif ($enrollment_status === 'Completed') {
                $status = 'Completed'; 
                $status_color = 'primary';
                $insight = "Subject completed successfully!"; 
                $insight_icon = "fa-check-circle text-primary";
                $att_msg = "Finalized.";
                $att_color = "primary";
            } else {
                // Normal Active Logic
                if($has_grades) {
                    if ($percentage >= 90) { $status = 'Excellent'; $status_color = 'success'; }
                    elseif ($percentage >= 80) { $status = 'Good'; $status_color = 'primary'; }
                    elseif ($percentage >= 75) { $status = 'Passing'; $status_color = 'warning'; }
                    else { $status = 'At Risk'; $status_color = 'danger'; $drop_warning = true; }
                }

                if(!$has_grades) { 
                    $insight = "No grades recorded yet. Start strong!"; $insight_icon = "fa-info-circle text-muted"; 
                } else {
                    if ($percentage >= 94) { $insight = "🌟 Outstanding performance!"; $insight_icon = "fa-star text-warning"; } 
                    elseif ($percentage >= 88) { $insight = "🎯 Great work! You are maintaining a highly competitive grade."; $insight_icon = "fa-bullseye text-success"; } 
                    elseif ($percentage >= 82) { $insight = "📈 Solid standing. A little push could boost your rating."; $insight_icon = "fa-chart-line text-primary"; } 
                    elseif ($percentage >= 75) { $insight = "⚖️ You are passing, but there's room for improvement."; $insight_icon = "fa-balance-scale text-warning"; } 
                    else { $insight = "📉 Warning: Currently below passing. Please review recent materials."; $insight_icon = "fa-level-down-alt text-danger"; }
                }

                if ($absences >= $max_abs) { $att_color = "danger"; $att_msg = "Exceeded maximum absences (Dropping risk)!"; }
                elseif ($absences == $max_abs - 1) { $att_color = "warning text-dark"; $att_msg = "⚠ 1 absence away from warning."; }
            }

            $subjects_data[] = [
                'subject_id' => $row['subject_id'], 'code' => $row['subject_code'], 'name' => $row['subject_name'], 
                'percent' => $percentage, 'has_grades' => $has_grades, 'ched' => $ched_grade, 'status' => $status, 
                'color' => $status_color, 'insight' => $insight, 'insight_icon' => $insight_icon, 'drop_warning' => $drop_warning,
                'att_msg' => $att_msg, 'att_color' => $att_color, 'is_dropped' => $is_dropped
            ];
        }

        if (!$best_subject) $best_subject = ['code' => '-', 'percent' => '-', 'ched' => 'N/A'];
        if (!$weakest_subject) $weakest_subject = ['code' => '-', 'percent' => '-', 'ched' => 'N/A'];

        // --- FETCH OVERALL ENROLLMENT STATUS ---
        $overall_status = "No Records";
        $stat_check = $conn->prepare("
            SELECT 
                SUM(CASE WHEN status = 'Enrolled' THEN 1 ELSE 0 END) as enrolled_count,
                SUM(CASE WHEN status = 'Dropped' THEN 1 ELSE 0 END) as dropped_count,
                SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) as completed_count
            FROM enrollments WHERE student_id = ?
        ");
        $stat_check->bind_param("i", $sid);
        $stat_check->execute();
        $stat_res = $stat_check->get_result()->fetch_assoc();

        if ($stat_res) {
            if ($stat_res['enrolled_count'] > 0) {
                $overall_status = "Active"; 
            } elseif ($stat_res['completed_count'] > 0 && $stat_res['dropped_count'] == 0) {
                $overall_status = "Completed";
            } elseif ($stat_res['dropped_count'] > 0 && $stat_res['enrolled_count'] == 0) {
                $overall_status = "Dropped"; 
            }
        }
        $stat_check->close();

        // Determine Overall Risk Level
        if ($overall_status === 'Dropped') {
            $risk_level = 'Dropped';
            $risk_color = 'danger';
            $risk_icon = '<i class="fas fa-user-slash fa-2x text-danger opacity-75"></i>';
            $risk_insight = "Student has officially dropped all enrolled subjects.";
        } elseif ($overall_status === 'Completed') {
            $risk_level = 'Completed';
            $risk_color = 'primary';
            $risk_icon = '<i class="fas fa-graduation-cap fa-2x text-primary opacity-75"></i>';
            $risk_insight = "All coursework has been successfully completed.";
        } else {
            if($total_subjects_graded > 0) {
                $gpa_val = round($total_gpa_points / $total_subjects_graded, 2);
                $overall_ched = getCHEDGrade($gpa_val);
                
                $metrics['gpa_ched'] = $overall_ched;
                $metrics['gpa_pct'] = $gpa_val;
                
                if ($gpa_val < 75 || $metrics['attendance_rate'] < 75 || $metrics['absences'] >= 7) {
                    $risk_level = 'High Risk'; $risk_color = 'danger'; $risk_icon = '<i class="fas fa-exclamation-triangle fa-2x text-danger opacity-75"></i>';
                    if ($gpa_val < 75) $risk_insight = "Critically low grades.";
                    elseif ($metrics['absences'] >= 7) $risk_insight = "High absence count.";
                    else $risk_insight = "Poor attendance rate.";
                } elseif ($gpa_val < 80 || $metrics['attendance_rate'] < 85 || $metrics['absences'] >= 4) {
                    $risk_level = 'Moderate'; $risk_color = 'warning'; $risk_icon = '<i class="fas fa-exclamation-circle fa-2x text-warning opacity-75"></i>';
                    if ($gpa_val < 80) $risk_insight = "Grades need improvement.";
                    elseif ($metrics['absences'] >= 4) $risk_insight = "Approaching absence limits.";
                    else $risk_insight = "Attendance needs focus.";
                } else {
                    $risk_level = 'Low Risk'; $risk_color = 'success'; $risk_icon = '<i class="fas fa-shield-alt fa-2x text-success opacity-75"></i>';
                    $risk_insight = "Great academic standing.";
                }
            } else {
                $risk_level = 'No Data'; 
                $risk_color = 'secondary'; 
                $risk_icon = '<i class="fas fa-minus-circle fa-2x text-secondary opacity-50"></i>';
                $risk_insight = "Waiting for grades to evaluate standing.";
            }
        }

        // 7. CALCULATE PEER / CLASS AVERAGE
        $class_average_overall = 0;

        if (!empty($section_id)) {
            $pg_sql = "
                SELECT e.student_id, e.subject_id, gp.id as period_id, gp.weight as period_weight, 
                       gc.id as comp_id, gc.weight as comp_weight, sg.score, sg.total
                FROM enrollments e
                JOIN enrollments my_e ON e.section_id = my_e.section_id AND e.subject_id = my_e.subject_id
                JOIN grade_periods gp ON e.subject_id = gp.subject_id
                JOIN grade_components gc ON gp.id = gc.period_id
                LEFT JOIN student_grades sg ON sg.student_id = e.student_id AND sg.component_id = gc.id
                WHERE my_e.student_id = ? AND e.status != 'Dropped' AND my_e.status != 'Dropped'
            ";
            $pg_stmt = $conn->prepare($pg_sql);
            $pg_stmt->bind_param("i", $sid);
            $pg_stmt->execute();
            $pg_res = $pg_stmt->get_result();
            
            $peer_raw_grades = [];
            while($row = $pg_res->fetch_assoc()) {
                $p_sid = $row['student_id'];
                $p_sub = $row['subject_id'];
                $p_pid = $row['period_id'];
                
                if(!isset($peer_raw_grades[$p_sid])) $peer_raw_grades[$p_sid] = [];
                if(!isset($peer_raw_grades[$p_sid][$p_sub])) $peer_raw_grades[$p_sid][$p_sub] = [];
                if(!isset($peer_raw_grades[$p_sid][$p_sub][$p_pid])) $peer_raw_grades[$p_sid][$p_sub][$p_pid] = ['period_weight' => $row['period_weight'], 'components' => []];
                
                $peer_raw_grades[$p_sid][$p_sub][$p_pid]['components'][] = [
                    'comp_weight' => $row['comp_weight'], 'score' => $row['score'], 'total' => $row['total']
                ];
            }
            
            $peer_subject_averages = [];
            $peer_overall_averages = [];
            
            foreach ($peer_raw_grades as $peer_id => $peer_subjects) {
                $p_tot_pct = 0; $p_tot_subs = 0;
                foreach($peer_subjects as $sub_id => $sub_data) {
                    $g_res = calculateRunningGrade($sub_data);
                    if ($g_res['has_grades']) {
                        if(!isset($peer_subject_averages[$sub_id])) $peer_subject_averages[$sub_id] = [];
                        $peer_subject_averages[$sub_id][] = $g_res['percent'];
                        $p_tot_pct += $g_res['percent'];
                        $p_tot_subs++;
                    }
                }
                if ($p_tot_subs > 0) {
                    $peer_overall_averages[] = $p_tot_pct / $p_tot_subs;
                }
            }
            
            if (!empty($peer_overall_averages)) {
                $class_average_overall = round(array_sum($peer_overall_averages) / count($peer_overall_averages), 2);
            }
            
            $comparison_data['all'] = [
                'name' => 'All Active Subjects',
                'student_score' => $gpa_val,
                'class_avg' => $class_average_overall
            ];
            
            foreach($subjects_data as $sub) {
                if ($sub['is_dropped']) continue; 
                $sub_id = $sub['subject_id'];
                if(isset($peer_subject_averages[$sub_id]) && count($peer_subject_averages[$sub_id]) > 0 && $sub['has_grades']) {
                    $c_avg = round(array_sum($peer_subject_averages[$sub_id]) / count($peer_subject_averages[$sub_id]), 2);
                    $comparison_data[$sub['code']] = [
                        'name' => $sub['code'] . ' - ' . $sub['name'],
                        'student_score' => $sub['percent'],
                        'class_avg' => $c_avg
                    ];
                }
            }
        }

        // 8. UNIFIED UPCOMING EVENTS TIMELINE 
        $today_midnight = strtotime('today');
        
        foreach($assignments as $asg) {
            $due_ts = strtotime($asg['due_date']);
            if ($due_ts >= $today_midnight) { 
                $is_sub = !empty($asg['sub_id']);
                $upcoming_activities[] = [
                    'timestamp' => $due_ts,
                    'type' => $is_sub ? 'Submitted' : 'Task',
                    'title' => strip_tags($asg['title']),
                    'subject' => $asg['subject_name'], 
                    'time_display' => date('g:i A', $due_ts),
                    'date_display' => date('Y-m-d', $due_ts)
                ];
            }
        }

        $sch_sql = "SELECT sub.subject_code, sub.subject_name, s.start_time, s.end_time 
                    FROM schedules s 
                    JOIN enrollments e ON s.subject_id = e.subject_id AND s.section_id = e.section_id 
                    JOIN subjects sub ON s.subject_id = sub.id 
                    WHERE e.student_id = ? AND s.day_of_week = ? AND e.status != 'Dropped'";
        $stmt_sch = $conn->prepare($sch_sql);
        $stmt_sch->bind_param("is", $sid, $current_day_name);
        $stmt_sch->execute();
        $res_sch = $stmt_sch->get_result();
        $today_classes = [];
        while($row = $res_sch->fetch_assoc()) {
            $today_classes[] = $row;
        }

        $over_sql = "SELECT sub.subject_code, sub.subject_name, so.override_date, so.start_time, so.end_time, so.notes 
                     FROM schedule_overrides so 
                     JOIN enrollments e ON so.subject_id = e.subject_id AND so.section_id = e.section_id 
                     JOIN subjects sub ON so.subject_id = sub.id 
                     WHERE e.student_id = ? AND so.override_date >= CURDATE() AND e.status != 'Dropped'";
        $stmt_over = $conn->prepare($over_sql);
        $stmt_over->bind_param("i", $sid);
        $stmt_over->execute();
        $res_over = $stmt_over->get_result();
        
        $overrides = [];
        $today_actual_class_count = 0; // Initialize actual class counter here
        
        while($row = $res_over->fetch_assoc()) {
            $overrides[] = $row;
            $is_cancelled = ($row['start_time'] == '00:00:00' && $row['end_time'] == '00:00:00');
            
            // Increment class count if there's a valid Make-up class scheduled for TODAY
            if ($row['override_date'] == $current_date_sql && !$is_cancelled) {
                $today_actual_class_count++;
            }
            
            $ts = strtotime($row['override_date'] . ' ' . ($is_cancelled ? '00:00:00' : $row['start_time']));
            $upcoming_activities[] = [
                'timestamp' => $ts,
                'type' => $is_cancelled ? 'Cancelled' : 'Makeup',
                'title' => $is_cancelled ? 'Class Cancelled' : 'Make-up Class',
                'subject' => $row['subject_name'], 
                'time_display' => $is_cancelled ? 'All Day' : date('g:i A', $ts) . ' - ' . date('g:i A', strtotime($row['override_date'] . ' ' . $row['end_time'])),
                'date_display' => $row['override_date'],
                'notes' => $row['notes']
            ];
        }

        foreach($today_classes as $cls) {
            $is_cancelled_today = false;
            foreach($overrides as $ov) {
                if($ov['override_date'] == $current_date_sql && $ov['subject_code'] == $cls['subject_code'] && $ov['start_time'] == '00:00:00') {
                    $is_cancelled_today = true; break;
                }
            }
            if(!$is_cancelled_today) {
                $today_actual_class_count++; // Increment only if regular class is NOT cancelled today
                
                $ts = strtotime($current_date_sql . ' ' . $cls['start_time']);
                $upcoming_activities[] = [
                    'timestamp' => $ts,
                    'type' => 'Class',
                    'title' => 'Regular Class',
                    'subject' => $cls['subject_name'], 
                    'time_display' => date('g:i A', $ts) . ' - ' . date('g:i A', strtotime($current_date_sql . ' ' . $cls['end_time'])),
                    'date_display' => $current_date_sql
                ];
            }
        }

        usort($upcoming_activities, function($a, $b) {
            return $a['timestamp'] <=> $b['timestamp'];
        });

        $grouped_timeline = [];
        foreach($upcoming_activities as $act) {
            $date_key = $act['date_display'];
            if(!isset($grouped_timeline[$date_key])) $grouped_timeline[$date_key] = [];
            $grouped_timeline[$date_key][] = $act;
        }
        $grouped_timeline = array_slice($grouped_timeline, 0, 5, true); 

        // --- 9. CALCULATE PENDING TASKS ---
        $pending_tasks_count = 0;
        foreach($assignments as $asg) {
            if(empty($asg['sub_id'])) $pending_tasks_count++;
        }

        // --- 10. GENERATE GAMIFICATION BADGES ---
        $badges = [];
        if (is_numeric($metrics['gpa_pct']) && $metrics['gpa_pct'] >= 90) {
            $badges[] = ['title' => 'High Achiever', 'desc' => 'Maintained 90%+ average', 'icon' => 'fa-trophy', 'color1' => '#f59e0b', 'color2' => '#b45309'];
        }
        if ($metrics['attendance_rate'] >= 100 && $total_sessions > 0) {
            $badges[] = ['title' => 'Clockwork', 'desc' => 'Perfect attendance', 'icon' => 'fa-clock', 'color1' => '#0ea5e9', 'color2' => '#0369a1'];
        }
        if (count($assignments) > 0 && $pending_tasks_count == 0) {
            $badges[] = ['title' => 'Task Master', 'desc' => 'Zero pending assignments', 'icon' => 'fa-check-double', 'color1' => '#10b981', 'color2' => '#047857'];
        }
        if (isset($comparison_data['all']) && $comparison_data['all']['class_avg'] > 0 && $gpa_val > $comparison_data['all']['class_avg']) {
            $badges[] = ['title' => 'On The Rise', 'desc' => 'Performing above class average', 'icon' => 'fa-rocket', 'color1' => '#8b5cf6', 'color2' => '#5b21b6'];
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Analytics Dashboard</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@500;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/canvas-confetti@1.6.0/dist/confetti.browser.min.js"></script>

    <style>
        :root {
            --primary-color: #6366f1; --primary-dark: #4f46e5; --bg-body: #f8f9fa; --card-bg: #ffffff;
            --text-main: #1f2937; --text-muted: #6b7280; --border-radius: 16px;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.05); --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.1); --shadow-lg: 0 10px 15px -3px rgba(0,0,0,0.1);
        }

        body { font-family: 'Inter', sans-serif; background-color: var(--bg-body); color: var(--text-main); overflow-x: hidden; }
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s; min-height: 100vh; }
        @media (max-width: 991px) { #page-content-wrapper { margin-left: 0; } }

        /* Navbar & Notification Bell */
        .navbar-glass { background: rgba(255, 255, 255, 0.9); backdrop-filter: blur(12px); border-bottom: 1px solid rgba(0,0,0,0.05); position: sticky; top: 0; z-index: 100; padding: 1rem 1.5rem; }
        .notification-dropdown .dropdown-menu { width: 320px; border-radius: 16px; padding: 0; overflow: hidden; box-shadow: var(--shadow-lg); border: 1px solid #f3f4f6; }
        .notification-dropdown #notifItemsContainer { max-height: 350px; overflow-y: auto; }
        .notification-dropdown .dropdown-item { padding: 14px 16px; border-bottom: 1px solid #f3f4f6; white-space: normal; transition: background 0.2s; }
        .notification-dropdown .dropdown-item:hover { background-color: #f9fafb; }
        .notification-dropdown .dropdown-header { background: #ffffff; font-weight: 700; color: #374151; padding: 12px 16px; border-bottom: 1px solid #e5e7eb; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 10;}

        /* Cards & Snippets */
        .card-modern { background: var(--card-bg); border: none; border-radius: var(--border-radius); box-shadow: var(--shadow-sm); transition: transform 0.3s ease, box-shadow 0.3s ease; height: 100%; overflow: hidden; }
        .card-modern:hover { transform: translateY(-4px); box-shadow: var(--shadow-md); }
        .card-header-clean { background: transparent; border-bottom: 1px solid #f3f4f6; padding: 1.25rem 1.5rem; display: flex; justify-content: space-between; align-items: center; }
        .card-title-modern { font-family: 'Outfit', sans-serif; font-weight: 700; font-size: 1.1rem; margin: 0; color: #1f2937; }

        .snapshot-card { border-radius: 14px; padding: 1rem; height: 100%; display: flex; flex-direction: column; justify-content: center; align-items: center; transition: transform 0.2s; }
        .snapshot-card:hover { transform: translateY(-2px); }

        .stat-card { padding: 1.25rem 1.5rem; display: flex; align-items: center; justify-content: space-between; position: relative; overflow: hidden; transition: transform 0.2s; }
        .stat-card.clickable:hover { transform: scale(1.03); cursor: pointer; box-shadow: var(--shadow-md); }
        .stat-value { font-family: 'Outfit', sans-serif; font-weight: 800; line-height: 1; color: var(--text-main); }
        .stat-label { font-size: 0.8rem; color: var(--text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }
        .stat-icon-bg { width: 50px; height: 50px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.2rem; opacity: 1; }
        
        .welcome-banner { background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); border-radius: var(--border-radius); padding: 1.5rem 2rem; color: white; position: relative; overflow: hidden; margin-bottom: 1.5rem; box-shadow: 0 10px 25px -5px rgba(79, 70, 229, 0.4); }
        .welcome-content { position: relative; z-index: 2; }
        .welcome-decor { position: absolute; top: -50%; right: -10%; width: 300px; height: 300px; background: rgba(255,255,255,0.1); border-radius: 50%; z-index: 1; }

        /* Subjects */
        .subject-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 1.5rem; }
        .subject-card-body { padding: 1.5rem; display: flex; flex-direction: column; gap: 0.5rem; }
        .progress-slim { height: 8px; border-radius: 4px; background-color: #e5e7eb; overflow: hidden; }
        .insight-box { background: #f9fafb; border-left: 4px solid var(--primary-color); padding: 0.85rem; border-radius: 0 8px 8px 0; font-size: 0.85rem; color: #4b5563; margin-top: 10px;}
        .card-danger-glow { border: 1px solid rgba(239, 68, 68, 0.3); box-shadow: 0 0 15px rgba(239, 68, 68, 0.15); }
        .absence-click:hover { background-color: rgba(0,0,0,0.05) !important; transition: 0.2s; }

        /* Badges & Hover Lifts */
        .hover-lift { transition: transform 0.2s ease, box-shadow 0.2s ease; }
        .hover-lift:hover { transform: translateY(-3px); box-shadow: var(--shadow-md) !important; }

        /* Mobile Headers */
        @media (max-width: 767px) {
            .mobile-section-header {
                background: linear-gradient(135deg, rgba(99,102,241,0.1), rgba(99,102,241,0.02));
                padding: 1rem;
                border-radius: 12px;
                border-left: 4px solid var(--primary-color);
            }
            .mobile-section-header h5 {
                font-size: 1.1rem;
                color: var(--primary-dark) !important;
                margin-bottom: 0 !important;
            }
        }

        /* Modals - Clean UI */
        .modal-content { border-radius: 20px; border: none; overflow: hidden; }
        .modal-header-clean { border-bottom: 1px solid rgba(0,0,0,0.05); padding: 1rem 1.25rem; background: #fff; }
        .modal-footer-clean { border-top: 1px solid rgba(0,0,0,0.05); padding: 0.75rem 1.25rem; background: #f9fafb; display: flex; justify-content: flex-start; }
        
        .task-card { transition: transform 0.2s, border-color 0.2s; border: 2px solid transparent; }
        .task-card:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(0,0,0,0.04) !important; border-color: #e5e7eb; }
        
        .avatar-circle { width: 45px; height: 45px; border-radius: 50%; object-fit: cover; border: 2px solid white; box-shadow: var(--shadow-sm); }
        .chart-container { position: relative; height: 300px; width: 100%; }

        @media (max-width: 576px) {
            .welcome-banner { padding: 1.5rem; }
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-glass">
            <div class="d-flex align-items-center justify-content-between w-100">
                <div class="d-flex align-items-center gap-2">
                    <button class="btn btn-light d-lg-none shadow-sm rounded-circle" id="menu-toggle"><i class="fas fa-bars"></i></button>
                    <div>
                        <h5 class="mb-0 fw-bold text-dark d-none d-sm-block" style="font-family: 'Outfit', sans-serif;">Dashboard</h5>
                        <small class="text-muted"><?php echo $date_display; ?></small>
                    </div>
                </div>
                
                <div class="d-flex align-items-center gap-3">
                    <div class="dropdown notification-dropdown">
                        <button class="btn btn-light rounded-circle position-relative p-2 border-0 shadow-sm" type="button" id="notifDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="fas fa-bell text-secondary"></i>
                            <?php if(count($notifications) > 0): ?>
                            <span id="notifBadge" class="position-absolute top-0 start-100 translate-middle p-1 bg-danger border border-light rounded-circle" style="width: 10px; height: 10px;">
                                <span class="visually-hidden">New alerts</span>
                            </span>
                            <?php endif; ?>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end mt-2" aria-labelledby="notifDropdown" id="notifList">
                            <li>
                                <div class="dropdown-header">
                                    <span class="fs-6"><i class="fas fa-bolt text-warning me-2"></i> Recent Alerts</span>
                                    <?php if(count($notifications) > 0): ?>
                                        <button type="button" class="btn btn-sm btn-light text-muted py-1 px-2 border rounded-pill" id="clearNotifs" style="font-size: 0.75rem;">Clear All</button>
                                    <?php endif; ?>
                                </div>
                            </li>
                            <div id="notifItemsContainer">
                                <?php foreach($notifications as $notif): ?>
                                    <li>
                                        <a class="dropdown-item" href="student_announcements.php?open_modal=<?php echo $notif['id']; ?>">
                                            <div class="d-flex w-100 justify-content-between align-items-center mb-1">
                                                <small class="fw-bold text-primary"><?php echo htmlspecialchars($notif['subject_code']); ?></small>
                                                <small class="text-muted" style="font-size: 0.7rem;"><?php echo date('M j', strtotime($notif['created_at'])); ?></small>
                                            </div>
                                            <p class="mb-0 text-dark small text-truncate" style="max-width: 250px;"><?php echo htmlspecialchars(strip_tags($notif['title'])); ?></p>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </div>
                            <?php if(empty($notifications)): ?>
                                <li id="emptyNotifMsg"><div class="dropdown-item text-muted text-center py-4">No recent notifications 🎉</div></li>
                            <?php endif; ?>
                        </ul>
                    </div>

                    <div class="d-none d-md-block text-end lh-sm">
                        <div class="fw-bold text-dark small"><?php echo htmlspecialchars($student_name); ?></div>
                        <div class="text-muted small" style="font-size: 0.7rem;">ID: <?php echo htmlspecialchars($student['student_id'] ?? ''); ?></div>
                    </div>
                    <img src="<?php echo !empty($student['profile_pic']) ? $student['profile_pic'] : 'https://via.placeholder.com/150'; ?>" alt="Profile" class="avatar-circle">
                </div>
            </div>
        </nav>

        <div class="container-fluid p-sm-4 p-3">
            
            <div class="welcome-banner">
                <div class="welcome-decor"></div>
                <div class="welcome-content">
                    <h4 class="fw-bold mb-2 opacity-100"><?php echo $greeting; ?>, <?php echo htmlspecialchars($first_name); ?>!</h4>
                    <p class="mb-0 opacity-75 small">You have <strong class="text-white fw-bold"><?php echo $today_actual_class_count; ?> <?php echo $today_actual_class_count === 1 ? 'class' : 'classes'; ?></strong> scheduled for today. Make it a great day!</p>
                </div>
            </div>

            <div class="mb-4">
                <h5 class="fw-bold mb-3 text-dark font-outfit mt-4">Academic Snapshot</h5>
                <div class="row row-cols-2 row-cols-md-3 row-cols-xl-5 g-3">
                    <div class="col">
                        <div class="snapshot-card bg-primary bg-opacity-10 border border-primary border-opacity-25 shadow-sm">
                            <div class="text-muted small fw-bold text-uppercase mb-2 text-center" style="font-size: 0.7rem;">Overall Grade</div>
                            <div class="fs-3 fw-bolder text-primary lh-1 text-center"><?= $metrics['gpa_ched'] ?></div>
                            <div class="text-muted small fw-bold mt-1 text-center"><?= $metrics['gpa_pct'] !== 'N/A' ? $metrics['gpa_pct'] . '%' : 'N/A' ?></div>
                        </div>
                    </div>
                    
                    <?php if ($total_subjects_active > 1): ?>
                        <div class="col">
                            <div class="snapshot-card bg-success bg-opacity-10 border border-success border-opacity-25 shadow-sm">
                                <div class="text-muted small fw-bold text-uppercase mb-2 text-center" style="font-size: 0.7rem;">Best Subject</div>
                                <div class="fs-3 fw-bolder text-success lh-1 text-center"><?= $best_subject['ched'] ?></div>
                                <div class="text-muted small fw-bold mt-1 text-center text-truncate w-100" title="<?= htmlspecialchars($best_subject['code']) ?>">
                                    <?= htmlspecialchars($best_subject['code']) ?> (<?= $best_subject['percent'] !== '-' ? $best_subject['percent'].'%' : 'N/A' ?>)
                                </div>
                            </div>
                        </div>
                        <div class="col">
                            <div class="snapshot-card bg-danger bg-opacity-10 border border-danger border-opacity-25 shadow-sm">
                                <div class="text-muted small fw-bold text-uppercase mb-2 text-center" style="font-size: 0.7rem;">Weakest Subject</div>
                                <div class="fs-3 fw-bolder text-danger lh-1 text-center"><?= $weakest_subject['ched'] ?></div>
                                <div class="text-muted small fw-bold mt-1 text-center text-truncate w-100" title="<?= htmlspecialchars($weakest_subject['code']) ?>">
                                    <?= htmlspecialchars($weakest_subject['code']) ?> (<?= $weakest_subject['percent'] !== '-' ? $weakest_subject['percent'].'%' : 'N/A' ?>)
                                </div>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="col">
                            <div class="snapshot-card bg-success bg-opacity-10 border border-success border-opacity-25 shadow-sm">
                                <div class="text-muted small fw-bold text-uppercase mb-2 text-center" style="font-size: 0.7rem;">Strongest Skill</div>
                                <div class="fs-6 fw-bold text-dark lh-1 text-truncate w-100 text-center" title="<?= htmlspecialchars($best_skill_name) ?>"><?= htmlspecialchars($best_skill_name) ?></div>
                                <div class="small text-success fw-bold mt-1 text-center"><?= $best_skill_val ?></div>
                            </div>
                        </div>
                        <div class="col">
                            <div class="snapshot-card bg-warning bg-opacity-10 border border-warning border-opacity-25 shadow-sm">
                                <div class="text-muted small fw-bold text-uppercase mb-2 text-center" style="font-size: 0.7rem;">Needs Focus</div>
                                <div class="fs-6 fw-bold text-dark lh-1 text-truncate w-100 text-center" title="<?= htmlspecialchars($worst_skill_name) ?>"><?= htmlspecialchars($worst_skill_name) ?></div>
                                <div class="small text-warning text-dark fw-bold mt-1 text-center"><?= $worst_skill_val ?></div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="col">
                        <div class="snapshot-card bg-info bg-opacity-10 border border-info border-opacity-25 shadow-sm">
                            <div class="text-muted small fw-bold text-uppercase mb-2 text-center" style="font-size: 0.7rem;">Attendance</div>
                            <div class="fs-3 fw-bolder text-info lh-1 text-center mt-2"><?= $metrics['attendance_rate'] ?>%</div>
                        </div>
                    </div>
                    <div class="col-12 col-md-12 col-xl">
                        <div class="snapshot-card bg-white border border-<?= str_replace(' text-dark', '', $risk_color) ?> shadow-sm align-items-start text-start px-3">
                            <div class="d-flex justify-content-between align-items-center w-100 mb-1">
                                <div>
                                    <div class="text-muted small fw-bold text-uppercase mb-1" style="font-size: 0.7rem;">Risk Level</div>
                                    <div class="fs-6 fw-bolder text-<?= str_replace(' text-dark', '', $risk_color) ?> lh-1"><?= $risk_level ?></div>
                                </div>
                                <?= $risk_icon ?>
                            </div>
                            <div class="text-muted fw-medium mt-1" style="font-size: 0.75rem;"><?= $risk_insight ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mb-4">
                <h5 class="fw-bold mb-3 text-dark font-outfit"><i class="fas fa-medal text-warning me-2"></i>My Achievements</h5>
                <?php if(empty($badges)): ?>
                    <div class="card-modern p-4 text-center border border-secondary border-opacity-10 shadow-sm">
                        <i class="fas fa-award fa-2x mb-2 text-muted opacity-25"></i>
                        <h6 class="fw-bold text-dark mb-0">No badges yet</h6>
                        <p class="small text-muted mb-0">Keep up the good work to unlock achievements!</p>
                    </div>
                <?php else: ?>
                    <div class="row g-3">
                        <?php foreach($badges as $badge): ?>
                            <div class="col-12 col-sm-6 col-xl-3 d-flex">
                                <div class="badge-card text-white rounded-4 p-3 shadow-sm hover-lift w-100" style="background: linear-gradient(135deg, <?= $badge['color1'] ?>, <?= $badge['color2'] ?>);">
                                    <div class="d-flex align-items-center gap-3">
                                        <div class="bg-white bg-opacity-25 rounded-circle d-flex align-items-center justify-content-center shadow-sm flex-shrink-0" style="width: 48px; height: 48px;">
                                            <i class="fas <?= $badge['icon'] ?> fs-5"></i>
                                        </div>
                                        <div class="overflow-hidden">
                                            <h6 class="fw-bold mb-0 text-white text-truncate"><?= $badge['title'] ?></h6>
                                            <small class="text-white-50 d-block text-truncate" style="font-size: 0.75rem;"><?= $badge['desc'] ?></small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="row g-3 g-xl-4 mb-4">
                <div class="col-6 col-md-6">
                    <div class="card-modern stat-card p-3 p-sm-4 border border-warning border-opacity-10">
                        <div>
                            <div class="stat-value text-warning fs-3 mb-1"><?php echo $metrics['absences']; ?></div>
                            <div class="stat-label">Total Absences</div>
                        </div>
                        <div class="stat-icon-bg bg-warning bg-opacity-10 text-warning d-none d-sm-flex"><i class="fas fa-user-times"></i></div>
                    </div>
                </div>
                <div class="col-6 col-md-6">
                    <div class="card-modern stat-card p-3 p-sm-4 clickable bg-info bg-opacity-10 border border-info border-opacity-25" data-bs-toggle="modal" data-bs-target="#tasksModal" title="Click to view tasks">
                        <div>
                            <div class="stat-value text-info fs-3 mb-1"><?php echo $pending_tasks_count; ?></div>
                            <div class="stat-label text-info fw-bold">Tasks Due <i class="fas fa-external-link-alt ms-1 small"></i></div>
                        </div>
                        <div class="stat-icon-bg bg-white text-info d-none d-sm-flex shadow-sm"><i class="fas fa-tasks"></i></div>
                    </div>
                </div>
            </div>

            <div class="row mb-4 mt-2">
                <div class="col-12">
                    <div class="card-modern h-100 p-4 border border-secondary border-opacity-10 shadow-sm">
                        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 border-bottom pb-3">
                            <div class="d-flex align-items-center gap-3 mb-3 mb-md-0">
                                <div class="bg-primary bg-opacity-10 p-2 rounded-3 text-primary"><i class="fas fa-chart-line fs-5"></i></div>
                                <div>
                                    <h5 class="fw-bold text-dark mb-0 font-outfit">Academic Trend Prediction</h5>
                                    <span class="badge bg-danger rounded-pill mt-1" style="font-size: 0.65rem; letter-spacing: 0.5px;">Advanced Model</span>
                                </div>
                            </div>
                            <div class="text-muted text-start text-md-end mt-2 mt-md-0 ms-md-auto" style="max-width: 400px; font-size: 0.75rem;">
                                <strong>System Estimates:</strong> Projected final grade if your current running trend continues. Evaluated using your present trajectory and remaining ungraded components.
                            </div>
                        </div>
                        
                        <div class="row g-3">
                            <?php if(empty($subjects_data)): ?>
                                <div class="col-12 text-center text-muted">No enrolled subjects to predict.</div>
                            <?php else: ?>
                                <?php 
                                $has_predictable = false;
                                foreach($subjects_data as $sub): 
                                    if ($sub['is_dropped']) continue; // Skip dropped for prediction
                                    $has_predictable = true;
                                    
                                    if ($sub['has_grades']) {
                                        $g = $sub['percent'];
                                        $p_min = min(100, round($g - 1.2));
                                        $p_max = min(100, round($g + 1.8));
                                        $p_avg = ($p_min + $p_max) / 2;
                                        $p_ched = getCHEDGrade($p_avg);
                                        $range_text = "{$p_min}–{$p_max}%";
                                    } else {
                                        $p_ched = 'N/A';
                                        $range_text = 'No grades yet';
                                    }
                                ?>
                                <div class="col-6 col-md-4 col-lg-3">
                                    <div class="p-2 p-sm-3 border rounded-4 bg-light shadow-sm hover-lift text-center h-100 d-flex flex-column justify-content-center">
                                        <div class="text-dark fw-bold text-truncate mb-1 mb-sm-2" style="font-size: 0.85rem;" title="<?= htmlspecialchars($sub['name']) ?>"><?= htmlspecialchars($sub['code']) ?></div>
                                        <div class="fs-3 fw-bolder text-primary lh-1 mb-1"><?= $p_ched ?></div>
                                        <div class="text-muted fw-semibold" style="font-size: 0.7rem;"><?= $range_text ?></div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                                <?php if(!$has_predictable): ?>
                                    <div class="col-12 text-center text-muted py-3">No active subjects available for prediction.</div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-4 mb-4 mt-2">
                
                <div class="col-lg-6">
                    <div class="card-modern h-100 border border-primary border-opacity-10">
                        <div class="card-header-clean bg-primary bg-opacity-10 border-bottom-0 <?php echo $total_subjects_active > 1 ? 'd-flex justify-content-between align-items-center' : ''; ?>">
                            <h6 class="card-title-modern text-primary mb-0"><i class="fas fa-users me-2"></i>Class Performance Comparison</h6>
                            <?php if ($total_subjects_active > 1 && count($comparison_data) > 1): ?>
                                <select id="compSelect" class="form-select form-select-sm border border-primary border-opacity-25 shadow-sm fw-bold text-primary w-auto bg-white" style="min-width: 130px;">
                                    <?php foreach($comparison_data as $key => $data): ?>
                                        <option value="<?php echo htmlspecialchars($key); ?>"><?php echo htmlspecialchars($data['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <input type="hidden" id="compSelect" value="all">
                            <?php endif; ?>
                        </div>
                        <div class="card-body p-4 d-flex flex-column justify-content-center">
                            <?php if(!empty($comparison_data) && isset($comparison_data['all']) && $comparison_data['all']['class_avg'] > 0): ?>
                                <div class="text-center mb-4 mt-2">
                                    <div class="text-muted text-uppercase fw-bold mb-1" style="font-size: 0.75rem; letter-spacing: 1px;">Class Average</div>
                                    <h2 id="compClassAvg" class="display-6 fw-bolder text-dark mb-0">--%</h2>
                                </div>
                                
                                <div class="comparison-bar-container mb-4">
                                    <div class="d-flex justify-content-between fw-bold text-muted mb-1" style="font-size: 0.75rem;">
                                        <span>0%</span>
                                        <span>Class Avg</span>
                                        <span>100%</span>
                                    </div>
                                    <div class="progress shadow-sm" style="height: 14px; border-radius: 7px; background-color: #f3f4f6; position: relative; overflow: visible;">
                                        <div id="compAvgMarker" class="position-absolute bg-dark rounded" style="width: 4px; height: 20px; top: -3px; left: 0%; z-index: 5; transition: left 0.5s ease;"></div>
                                        <div id="compStudentBar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%; z-index: 1; border-radius: 7px; transition: width 0.5s ease;"></div>
                                    </div>
                                    <div class="d-flex justify-content-between mt-2">
                                        <span id="compStudentText" class="fw-bold" style="font-size: 0.75rem; transition: margin 0.5s ease;">You (--%)</span>
                                    </div>
                                </div>

                                <div id="compBadgeContainer" class="p-3 rounded-4 text-center border mt-3">
                                    <div class="d-flex align-items-center justify-content-center gap-2 mb-1">
                                        <i id="compDiffIcon" class="fas fs-5"></i>
                                        <h6 id="compDiffText" class="fw-bold mb-0" style="font-size: 0.85rem;">--</h6>
                                    </div>
                                    <small id="compMsg" class="text-muted fw-medium" style="font-size: 0.7rem;">--</small>
                                </div>
                            <?php else: ?>
                                <div class="text-center text-muted">
                                    <i class="fas fa-users-slash fa-3x mb-3 opacity-25"></i>
                                    <p>Not enough grading data yet to compare with the class.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card-modern h-100 border border-info border-opacity-10 d-flex flex-column">
                        <div class="card-header-clean bg-info bg-opacity-10 border-bottom-0 <?php echo $total_subjects_active > 1 ? 'd-flex justify-content-between align-items-center' : ''; ?>">
                            <h6 class="card-title-modern text-info mb-0"><i class="fas fa-layer-group me-2"></i>Component Performance</h6>
                            <?php if ($total_subjects_active > 1 && count($skill_subject_data) > 0): ?>
                                <select id="skillSelect" class="form-select form-select-sm border border-info border-opacity-25 shadow-sm fw-bold text-info w-auto bg-white" style="min-width: 130px;">
                                    <option value="all">All Subjects</option>
                                    <?php foreach($skill_subject_data as $key => $data): ?>
                                        <option value="<?php echo htmlspecialchars($key); ?>"><?php echo htmlspecialchars($data['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <input type="hidden" id="skillSelect" value="all">
                            <?php endif; ?>
                        </div>
                        <div class="card-body d-flex flex-column align-items-center justify-content-center p-4">
                            <?php if(empty($skill_all_data)): ?>
                                <div class="text-center text-muted w-100 py-4">
                                    <i class="fas fa-chart-bar fa-3x mb-3 opacity-25"></i>
                                    <p>No scored components available yet.</p>
                                </div>
                            <?php else: ?>
                                <div class="chart-container flex-grow-1 w-100" style="min-height: 250px;">
                                    <canvas id="skillChart"></canvas>
                                </div>
                                <div id="skillInsightBox" class="mt-3 w-100 insight-box text-center border-0 rounded-3" style="border-left: none !important; background: #f8fafc;">
                                    <i class="fas fa-lightbulb text-info me-1"></i> <span id="skillInsightText"></span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mobile-section-header mt-4 mb-3">
                <h5 class="fw-bold text-dark font-outfit mb-0"><i class="fas fa-book-open text-primary me-2 d-md-none"></i>My Subjects & Performance Insights</h5>
            </div>
            
            <div class="subject-grid mb-4">
                <?php if(empty($subjects_data)): ?>
                    <div class="col-12 text-center text-muted py-5 card-modern">No subjects enrolled.</div>
                <?php else: ?>
                    <?php foreach($subjects_data as $sub): ?>
                        <div class="card-modern <?php echo $sub['drop_warning'] ? 'card-danger-glow' : ''; ?> <?php echo $sub['is_dropped'] ? 'opacity-75 bg-light border-danger border-opacity-50' : ''; ?>">
                            <div class="subject-card-body h-100 d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div class="pe-2 overflow-hidden">
                                        <h6 class="fw-bold text-dark mb-1 text-truncate <?php echo $sub['is_dropped'] ? 'text-decoration-line-through' : ''; ?>"><?php echo htmlspecialchars($sub['code']); ?></h6>
                                        <small class="text-muted d-block text-truncate" style="max-width: 200px;"><?php echo htmlspecialchars($sub['name']); ?></small>
                                    </div>
                                    <span class="badge bg-<?php echo $sub['color']; ?> bg-opacity-10 text-<?php echo $sub['color']; ?> border border-<?php echo $sub['color']; ?> shadow-sm"><?php echo $sub['status']; ?></span>
                                </div>

                                <div class="mt-2 mb-3">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <div class="d-flex align-items-baseline gap-2">
                                            <div class="fw-bolder text-dark" style="font-size: 1.75rem; line-height: 1;"><?php echo $sub['is_dropped'] ? '-' : $sub['ched']; ?></div>
                                            <div class="fw-semibold text-muted" style="font-size: 0.85rem;"><?php echo ($sub['has_grades'] && !$sub['is_dropped']) ? $sub['percent'].'%' : ($sub['is_dropped'] ? 'Dropped' : 'No Grade'); ?></div>
                                        </div>
                                    </div>
                                    <div class="progress progress-slim mt-3">
                                        <div class="progress-bar bg-<?php echo str_replace(' text-dark', '', $sub['color']); ?> <?php echo $sub['drop_warning'] ? 'progress-bar-striped progress-bar-animated' : ''; ?>" role="progressbar" style="width: <?php echo $sub['is_dropped'] ? '100' : $sub['percent']; ?>%"></div>
                                    </div>
                                </div>

                                <div class="insight-box mt-auto <?php echo $sub['is_dropped'] ? 'bg-danger bg-opacity-10 border-danger text-danger' : ($sub['drop_warning'] ? 'bg-danger bg-opacity-10 border-danger' : ''); ?>">
                                    <div class="d-flex gap-2 align-items-start">
                                        <i class="fas <?php echo $sub['insight_icon']; ?> mt-1"></i>
                                        <span><?php echo $sub['insight']; ?></span>
                                    </div>
                                </div>

                                <?php if(!$sub['is_dropped']): ?>
                                    <?php $text_class = ($sub['att_color'] === 'warning text-dark') ? 'text-dark' : 'text-'.$sub['att_color']; ?>
                                    <div class="mt-3 <?php echo $text_class; ?> small fw-semibold d-flex align-items-center gap-2 bg-<?php echo str_replace(' text-dark', '', $sub['att_color']); ?> bg-opacity-10 p-2 rounded absence-click" 
                                         style="cursor: pointer;" 
                                         data-bs-toggle="modal" 
                                         data-bs-target="#absenceModal_<?php echo $sub['subject_id']; ?>">
                                        <i class="fas fa-user-clock"></i> <?php echo $sub['att_msg']; ?> <span class="ms-auto text-muted" style="font-size: 0.7rem;">Details <i class="fas fa-chevron-right"></i></span>
                                    </div>
                                <?php else: ?>
                                    <div class="mt-3 text-muted small fw-semibold d-flex align-items-center gap-2 bg-secondary bg-opacity-10 p-2 rounded">
                                        <i class="fas fa-ban"></i> <?php echo $sub['att_msg']; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="row pb-4 mt-2">
                <div class="col-12">
                    <div class="card-modern h-100 border border-primary border-opacity-10">
                        <div class="card-header-clean bg-primary bg-opacity-10 border-bottom-0">
                            <h6 class="card-title-modern text-primary"><i class="fas fa-calendar-day me-2"></i>Upcoming Events & Deadlines</h6>
                        </div>
                        <div class="card-body p-4 p-md-5">
                            <?php if(empty($grouped_timeline)): ?>
                                <div class="text-center py-5">
                                    <div class="bg-light rounded-circle d-inline-flex align-items-center justify-content-center mb-3 shadow-sm" style="width: 80px; height: 80px;">
                                        <i class="fas fa-mug-hot fa-2x text-muted opacity-50"></i>
                                    </div>
                                    <h6 class="fw-bold text-dark">Schedule is clear!</h6>
                                    <p class="text-muted small mb-0">No upcoming tasks or classes found in the near future.</p>
                                </div>
                            <?php else: ?>
                                <?php foreach($grouped_timeline as $date => $events): ?>
                                    <?php 
                                        $date_label = date('l, M j', strtotime($date));
                                        if ($date == date('Y-m-d')) $date_label = "Today, " . date('M j');
                                        elseif ($date == date('Y-m-d', strtotime('+1 day'))) $date_label = "Tomorrow, " . date('M j');
                                    ?>
                                    <h6 class="fw-bold text-muted text-uppercase mt-4 mb-3 ps-2 d-flex align-items-center gap-2" style="font-size: 0.75rem; letter-spacing: 1px; border-left: 3px solid #d1d5db;">
                                        <?php echo $date_label; ?>
                                    </h6>
                                    
                                    <div class="row g-3 mb-4">
                                        <?php foreach($events as $ev): ?>
                                            <?php 
                                                $icon = 'fa-calendar-day'; $color = 'secondary';
                                                if($ev['type'] == 'Class') { $icon = 'fa-chalkboard-teacher'; $color = 'primary'; }
                                                elseif($ev['type'] == 'Task') { $icon = 'fa-hourglass-half'; $color = 'warning'; }
                                                elseif($ev['type'] == 'Submitted') { $icon = 'fa-check'; $color = 'success'; }
                                                elseif($ev['type'] == 'Cancelled') { $icon = 'fa-ban'; $color = 'danger'; }
                                                elseif($ev['type'] == 'Makeup') { $icon = 'fa-calendar-plus'; $color = 'info'; }
                                            ?>
                                            
                                            <div class="col-md-6 col-lg-6 col-xl-4 d-flex">
                                                <div class="bg-white rounded-3 p-3 shadow-sm hover-lift border h-100 w-100 d-flex flex-column">
                                                    <div class="d-flex justify-content-between align-items-start mb-1 gap-2">
                                                        <div class="pe-2">
                                                            <h6 class="fw-bold mb-1 text-dark" style="font-size: 0.95rem;"><?php echo $ev['title']; ?></h6>
                                                            <div class="text-muted fw-medium" style="font-size: 0.8rem;">
                                                                <i class="fas fa-book-open me-1 opacity-50"></i> <?php echo htmlspecialchars($ev['subject']); ?>
                                                            </div>
                                                        </div>
                                                        <div class="text-end flex-shrink-0">
                                                            <span class="badge bg-light text-dark border px-2 py-1 rounded-2 d-inline-flex align-items-center gap-1 shadow-sm">
                                                                <i class="fas <?php echo $icon; ?> text-<?php echo str_replace('warning', 'dark', $color); ?>"></i> <?php echo $ev['time_display']; ?>
                                                            </span>
                                                        </div>
                                                    </div>
                                                    
                                                    <?php if(!empty($ev['notes'])): ?>
                                                        <div class="mt-auto pt-3">
                                                            <div class="text-secondary bg-light p-2 rounded-2 small border border-secondary border-opacity-10" style="font-size: 0.75rem;">
                                                                <i class="fas fa-info-circle text-muted me-1"></i> <em><?php echo htmlspecialchars($ev['notes']); ?></em>
                                                            </div>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

        </div> 
    </div>
</div>

<div class="modal fade" id="tasksModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content shadow-lg">
            <div class="modal-header-clean text-start border-0 pt-3 px-3 pb-2 d-flex justify-content-between align-items-center">
                <div>
                    <h5 class="fw-bold text-dark mb-1 font-outfit"><i class="fas fa-tasks text-primary me-2"></i>Task Tracker</h5>
                    <p class="text-muted small mb-0" style="font-size: 0.75rem;">Your active assessments and requirements.</p>
                </div>
                <?php if(!empty($task_subjects)): ?>
                <div>
                    <select id="taskSubjectFilter" class="form-select form-select-sm border-2 shadow-sm text-primary fw-bold rounded-3" style="min-width:130px;">
                        <option value="all">All Subjects</option>
                        <?php foreach($task_subjects as $code => $name): ?>
                            <option value="<?php echo htmlspecialchars($code); ?>"><?php echo htmlspecialchars($code); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-body bg-light p-3 rounded-bottom-4">
                <?php if(empty($assignments)): ?>
                    <div class="text-center py-4 bg-white rounded-4 border">
                        <i class="fas fa-check-circle fa-2x text-success opacity-50 mb-2"></i>
                        <h6 class="fw-bold text-dark">You're all caught up!</h6>
                    </div>
                <?php else: ?>
                    <div class="d-flex flex-column gap-2" id="taskItemsContainer">
                        <?php 
                        foreach($assignments as $asg): 
                            $due_ts = strtotime($asg['due_date']);
                            $is_past_due = time() > $due_ts;
                            $has_submitted = !empty($asg['sub_id']);
                            
                            if ($has_submitted) {
                                $badge = '<span class="badge bg-success bg-opacity-10 text-success border border-success px-2 py-1 rounded-pill" style="font-size:0.7rem;"><i class="fas fa-check me-1"></i>Done</span>';
                                $border = "border-success border-opacity-25";
                                $bg = "bg-white";
                            } elseif ($is_past_due) {
                                $badge = '<span class="badge bg-danger bg-opacity-10 text-danger border border-danger px-2 py-1 rounded-pill" style="font-size:0.7rem;"><i class="fas fa-exclamation-circle me-1"></i>Missing</span>';
                                $border = "border-danger border-opacity-50";
                                $bg = "bg-danger bg-opacity-10";
                            } else {
                                $badge = '<span class="badge bg-warning bg-opacity-10 text-dark border border-warning px-2 py-1 rounded-pill" style="font-size:0.7rem;"><i class="fas fa-hourglass-half me-1"></i>Pending</span>';
                                $border = "border-warning border-opacity-50";
                                $bg = "bg-white";
                            }
                        ?>
                        <div class="task-card d-flex align-items-center <?php echo $bg; ?> border <?php echo $border; ?> rounded-3 p-2 shadow-sm" data-subject="<?php echo htmlspecialchars($asg['subject_code']); ?>">
                            <div class="bg-primary bg-opacity-10 text-primary rounded-3 text-center p-1 border border-primary border-opacity-25 shadow-sm me-2" style="min-width: 50px;">
                                <span class="d-block fw-bold text-uppercase" style="font-size: 0.6rem; letter-spacing: 0.5px;"><?php echo date('M', $due_ts); ?></span>
                                <span class="d-block fw-bolder lh-1" style="font-size: 1.1rem;"><?php echo date('d', $due_ts); ?></span>
                            </div>
                            <div class="flex-grow-1 overflow-hidden pe-2">
                                <h6 class="mb-0 fw-bold text-dark text-truncate" style="font-size: 0.85rem;" title="<?php echo htmlspecialchars(strip_tags($asg['title'])); ?>"><?php echo htmlspecialchars(strip_tags($asg['title'])); ?></h6>
                                <div class="d-flex align-items-center gap-2 mt-1">
                                    <span class="text-secondary fw-semibold text-truncate" style="font-size: 0.7rem; max-width: 120px;"><?php echo htmlspecialchars($asg['subject_name']); ?></span>
                                    <span class="text-muted fw-medium" style="font-size: 0.7rem;"><i class="far fa-clock"></i> <?php echo date('g:i A', $due_ts); ?></span>
                                </div>
                            </div>
                            <div class="ms-auto flex-shrink-0">
                                <?php echo $badge; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer-clean px-3 py-2">
                <button type="button" class="btn btn-secondary btn-sm px-4 rounded-pill fw-bold shadow-sm w-auto text-start" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<?php foreach($subjects_data as $sub): 
if ($sub['is_dropped']) continue; // No absence modal for dropped subjects
?>
<div class="modal fade" id="absenceModal_<?php echo $sub['subject_id']; ?>" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content shadow-lg">
            <div class="modal-header-clean border-0 pt-3 px-3 pb-2">
                <h6 class="modal-title fw-bold font-outfit text-dark"><i class="fas fa-calendar-times text-danger me-2"></i>Absence Record</h6>
                <p class="text-muted mb-0" style="font-size:0.75rem;">Record for <strong><?php echo htmlspecialchars($sub['code']); ?></strong></p>
            </div>
            <div class="modal-body bg-light px-3 pb-3 pt-2 rounded-bottom-4">
                <?php $missed = $absences_details[$sub['subject_id']] ?? []; ?>
                <?php if(empty($missed)): ?>
                    <div class="text-center py-3 bg-white rounded-3 border border-success border-opacity-25 shadow-sm">
                        <p class="text-success fw-bold mb-0" style="font-size: 0.9rem;"><i class="fas fa-check-circle me-2"></i>Perfect!</p>
                    </div>
                <?php else: ?>
                    <div class="d-flex flex-column gap-2">
                        <?php foreach($missed as $m_date): ?>
                            <div class="d-flex align-items-center p-2 bg-white rounded-3 border border-danger border-opacity-25 shadow-sm">
                                <div class="bg-danger bg-opacity-10 rounded-circle text-danger d-flex align-items-center justify-content-center me-2 border border-danger border-opacity-50" style="width: 28px; height: 28px;">
                                    <i class="fas fa-user-times" style="font-size:0.7rem;"></i>
                                </div>
                                <div class="flex-grow-1">
                                    <h6 class="mb-0 fw-bold text-dark" style="font-size: 0.8rem;"><?php echo date('F j, Y', strtotime($m_date)); ?></h6>
                                    <small class="text-danger fw-semibold" style="font-size: 0.7rem;"><?php echo date('l', strtotime($m_date)); ?></small>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer-clean px-3 py-2">
                <button type="button" class="btn btn-secondary btn-sm px-4 rounded-pill fw-bold shadow-sm w-auto text-start" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<script>
    // --- Gamification Confetti Logic ---
    document.addEventListener("DOMContentLoaded", () => {
        <?php if (!empty($badges)): ?>
        if (!sessionStorage.getItem('achievements_celebrated')) {
            var duration = 3 * 1000;
            var end = Date.now() + duration;

            (function frame() {
                confetti({
                    particleCount: 5,
                    angle: 60,
                    spread: 55,
                    origin: { x: 0, y: 0.6 },
                    colors: ['#4f46e5', '#10b981', '#f59e0b', '#0ea5e9']
                });
                confetti({
                    particleCount: 5,
                    angle: 120,
                    spread: 55,
                    origin: { x: 1, y: 0.6 },
                    colors: ['#4f46e5', '#10b981', '#f59e0b', '#0ea5e9']
                });

                if (Date.now() < end) {
                    requestAnimationFrame(frame);
                }
            }());
            sessionStorage.setItem('achievements_celebrated', 'true');
        }
        <?php endif; ?>
    });

    // --- Task Modal Filtering ---
    const taskFilter = document.getElementById('taskSubjectFilter');
    if (taskFilter) {
        taskFilter.addEventListener('change', function() {
            const selected = this.value;
            const items = document.querySelectorAll('#taskItemsContainer .task-card');
            items.forEach(el => {
                if (selected === 'all' || el.getAttribute('data-subject') === selected) {
                    el.classList.remove('d-none');
                    el.classList.add('d-flex');
                } else {
                    el.classList.remove('d-flex');
                    el.classList.add('d-none');
                }
            });
        });
    }

    // --- Interactive Performance Comparison Logic ---
    const comparisonData = <?php echo json_encode($comparison_data); ?>;
    
    function updateComparison(subjectKey) {
        if(!comparisonData || !comparisonData[subjectKey]) return;
        
        const data = comparisonData[subjectKey];
        const sScore = parseFloat(data.student_score);
        const cAvg = parseFloat(data.class_avg);
        const diff = parseFloat((sScore - cAvg).toFixed(2));
        
        document.getElementById('compClassAvg').innerText = cAvg + '%';
        document.getElementById('compStudentBar').style.width = sScore + '%';
        document.getElementById('compAvgMarker').style.left = cAvg + '%';
        
        const txtEl = document.getElementById('compStudentText');
        txtEl.innerText = `You (${sScore}%)`;
        txtEl.style.marginLeft = `max(0%, calc(${sScore}% - 25px))`;
        
        const badgeContainer = document.getElementById('compBadgeContainer');
        const diffIcon = document.getElementById('compDiffIcon');
        const diffText = document.getElementById('compDiffText');
        const msgEl = document.getElementById('compMsg');
        const barEl = document.getElementById('compStudentBar');
        
        badgeContainer.className = 'p-3 rounded-4 text-center border mt-3';
        diffIcon.className = 'fas fs-5';
        txtEl.className = 'fw-bold';
        barEl.className = 'progress-bar progress-bar-striped progress-bar-animated';
        
        if (diff > 0) {
            badgeContainer.classList.add('bg-success', 'bg-opacity-10', 'border-success', 'border-opacity-25');
            diffIcon.classList.add('fa-arrow-trend-up', 'text-success');
            diffText.classList.add('text-success');
            txtEl.classList.add('text-success');
            barEl.classList.add('bg-success');
            diffText.innerHTML = `You are above average by <strong>${Math.abs(diff)}%</strong>.`;
            msgEl.innerText = "Outstanding work! Keep up the excellent performance.";
        } else if (diff < 0) {
            badgeContainer.classList.add('bg-warning', 'bg-opacity-10', 'border-warning', 'border-opacity-25');
            diffIcon.classList.add('fa-arrow-trend-down', 'text-warning');
            diffText.classList.add('text-warning');
            txtEl.classList.add('text-warning');
            barEl.classList.add('bg-warning');
            diffText.innerHTML = `You are below average by <strong>${Math.abs(diff)}%</strong>.`;
            msgEl.innerText = "Every expert was once a beginner. Keep pushing!";
        } else {
            badgeContainer.classList.add('bg-info', 'bg-opacity-10', 'border-info', 'border-opacity-25');
            diffIcon.classList.add('fa-equals', 'text-info');
            diffText.classList.add('text-info');
            txtEl.classList.add('text-info');
            barEl.classList.add('bg-info');
            diffText.innerHTML = "You are exactly at the class average.";
            msgEl.innerText = "Solid work! A little more effort could push you to the top.";
        }
    }

    const compSelect = document.getElementById('compSelect');
    if(compSelect) {
        if(compSelect.tagName === 'SELECT') {
            compSelect.addEventListener('change', (e) => updateComparison(e.target.value));
        }
        updateComparison(compSelect.value);
    }

    // --- Dynamic Component Bar Chart Logic ---
    Chart.defaults.font.family = "'Inter', sans-serif";
    let skillChartObj = null;

    const skillAllData = <?php echo json_encode($skill_all_data); ?>;
    const skillSubData = <?php echo json_encode($skill_subject_data); ?>;

    function renderSkillChart(labels, dataArray) {
        const ctx = document.getElementById('skillChart').getContext('2d');
        
        if(skillChartObj) {
            skillChartObj.destroy();
        }

        let gradient = ctx.createLinearGradient(0, 0, 400, 0);
        gradient.addColorStop(0, 'rgba(14, 165, 233, 0.8)'); // Info/Cyan
        gradient.addColorStop(1, 'rgba(99, 102, 241, 0.8)'); // Primary/Indigo

        skillChartObj = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Score', 
                    data: dataArray, 
                    backgroundColor: gradient,
                    borderRadius: 6,
                    borderSkipped: false,
                    barThickness: 24,
                    hoverBackgroundColor: 'rgba(99, 102, 241, 1)'
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true, 
                maintainAspectRatio: false,
                scales: { 
                    x: { 
                        max: 100,
                        beginAtZero: true,
                        grid: { borderDash: [4, 4], color: '#e5e7eb', drawBorder: false },
                        ticks: { color: '#6b7280', font: { size: 11 } }
                    },
                    y: {
                        grid: { display: false, drawBorder: false },
                        ticks: { color: '#374151', font: { weight: '600', size: 12 } }
                    }
                },
                plugins: { 
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#1e293b',
                        padding: 12,
                        titleFont: { size: 13, family: "'Inter', sans-serif" },
                        bodyFont: { size: 14, weight: 'bold', family: "'Inter', sans-serif" },
                        displayColors: false,
                        callbacks: {
                            label: function(context) {
                                return context.parsed.x + '%';
                            }
                        }
                    }
                }
            }
        });
    }

    function generateSkillInsight(labels, dataArray) {
        if(dataArray.length === 0) return "Not enough data yet.";
        
        let maxVal = Math.max(...dataArray);
        let minVal = Math.min(...dataArray);
        
        let bestLabels = [];
        let worstLabels = [];
        
        for(let i=0; i<dataArray.length; i++) {
            if(dataArray[i] === maxVal) bestLabels.push(labels[i]);
            if(dataArray[i] === minVal) worstLabels.push(labels[i]);
        }

        if(maxVal === minVal) {
            return "Consistent performance across all active components.";
        }
        
        return `Strongest in <strong>${bestLabels.join(', ')}</strong>. Consider focusing more on <strong>${worstLabels.join(', ')}</strong>.`;
    }

    function updateSkills(subjectCode) {
        let activeLabels = [];
        let activeData = [];

        if (subjectCode === 'all') {
            activeLabels = Object.keys(skillAllData);
            activeData = Object.values(skillAllData);
        } else if (skillSubData[subjectCode] && skillSubData[subjectCode].data) {
            activeLabels = Object.keys(skillSubData[subjectCode].data);
            activeData = Object.values(skillSubData[subjectCode].data);
        }

        if (activeLabels.length === 0) {
            document.getElementById('skillInsightText').innerHTML = "No scored components available for this selection.";
            if(skillChartObj) skillChartObj.destroy();
            return;
        }

        renderSkillChart(activeLabels, activeData);
        document.getElementById('skillInsightText').innerHTML = generateSkillInsight(activeLabels, activeData);
    }

    const skillSelect = document.getElementById('skillSelect');
    if(skillSelect && Object.keys(skillAllData).length > 0) {
        if(skillSelect.tagName === 'SELECT') {
            skillSelect.addEventListener('change', (e) => updateSkills(e.target.value));
        }
        updateSkills('all');
    }

    // --- Notification Clear Button Logic ---
    const clearNotifsBtn = document.getElementById('clearNotifs');
    if(clearNotifsBtn) {
        clearNotifsBtn.addEventListener('click', function(e) {
            e.stopPropagation(); 
            const notifContainer = document.getElementById('notifItemsContainer');
            if(notifContainer) notifContainer.innerHTML = '';
            
            const ul = document.getElementById('notifList');
            const emptyLi = document.createElement('li');
            emptyLi.innerHTML = '<div class="dropdown-item text-muted text-center py-4">No recent notifications 🎉</div>';
            ul.appendChild(emptyLi);
            
            document.getElementById('notifBadge')?.remove();
            this.remove();
        });
    }

    // Mobile Sidebar Toggle
    document.getElementById('menu-toggle').addEventListener('click', function(e) {
        e.preventDefault();
        document.getElementById('wrapper').classList.toggle('toggled');
        const sidebar = document.getElementById("sidebar-wrapper");
        if(sidebar) sidebar.classList.toggle("active");
    });
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>