<?php
// teacher_dashboard.php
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

// Helper Function for CHED Grading System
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

// Helper Function for "Time Ago" format
function timeAgo($datetime) {
    $time = strtotime($datetime);
    $diff = time() - $time;
    if ($diff < 60) return "Just now";
    $mins = floor($diff / 60);
    if ($mins < 60) return $mins . " min" . ($mins > 1 ? "s" : "") . " ago";
    $hours = floor($diff / 3600);
    if ($hours < 24) return $hours . " hr" . ($hours > 1 ? "s" : "") . " ago";
    return date("g:i A", $time);
}

// ==========================================
// 0. DATA FETCHING
// ==========================================

// Profile Image
$query_image = "SELECT u.profile_pic FROM users u WHERE u.id = ?";
$stmt_img = $conn->prepare($query_image);
$stmt_img->bind_param("i", $teacher_id);
$stmt_img->execute();
$res_img = $stmt_img->get_result()->fetch_assoc();
$profile_image_url = $res_img['profile_pic'] ?? null;

// --- KPI: Subjects & Students ---
$query_subjects = "SELECT COUNT(*) as total FROM subjects WHERE teacher_id = ? AND status = 'active'";
$stmt = $conn->prepare($query_subjects);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$total_subjects = $stmt->get_result()->fetch_assoc()['total'] ?? 0;

$query_students = "SELECT COUNT(DISTINCT e.student_id) as total FROM enrollments e JOIN subjects s ON e.subject_id = s.id WHERE s.teacher_id = ? AND e.status = 'Enrolled'";
$stmt = $conn->prepare($query_students);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$total_students = $stmt->get_result()->fetch_assoc()['total'] ?? 0;

// --- KPI: Today's Attendance ---
$query_attendance = "
    SELECT 
        COUNT(*) as total_records,
        SUM(CASE WHEN ar.status = 'Present' THEN 1 ELSE 0 END) as present_only_count,
        SUM(CASE WHEN ar.status = 'Late' THEN 1 ELSE 0 END) as late_count,
        SUM(CASE WHEN ar.status = 'Absent' THEN 1 ELSE 0 END) as absent_count,
        SUM(CASE WHEN ar.status IN ('Present', 'Late') THEN 1 ELSE 0 END) as present_count
    FROM attendance_records ar
    JOIN subjects s ON ar.subject_id = s.id
    JOIN enrollments e ON (ar.student_id = e.student_id AND ar.subject_id = e.subject_id)
    WHERE s.teacher_id = ? 
    AND ar.attendance_date = CURDATE()
    AND e.status = 'Enrolled'
";
$stmt = $conn->prepare($query_attendance);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$res_att = $stmt->get_result()->fetch_assoc();

$total_records = $res_att['total_records'] ?? 0;
$present_count = $res_att['present_count'] ?? 0; 
$present_only = $res_att['present_only_count'] ?? 0;
$late_count = $res_att['late_count'] ?? 0;
$absent_count = $res_att['absent_count'] ?? 0;
$att_rate = ($total_records > 0) ? round(($present_count / $total_records) * 100, 1) : 0;

// --- KPI: Performance Rate ---
$query_pass_rate = "
    SELECT
        COUNT(*) as total_graded,
        SUM(CASE WHEN final_score >= 75 THEN 1 ELSE 0 END) as passed_count
    FROM (
        SELECT 
            pg.subject_id, pg.student_id,
            (SUM(pg.period_contrib) / NULLIF(SUM(pg.period_div), 0)) * 100 AS final_score
        FROM (
            SELECT 
                e.student_id, gp.subject_id,
                (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN (sg.score / sg.total) * gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_contrib,
                (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_div
            FROM enrollments e
            JOIN grade_periods gp ON e.subject_id = gp.subject_id
            JOIN grade_components gc ON gp.id = gc.period_id
            JOIN subjects s ON gp.subject_id = s.id
            LEFT JOIN student_grades sg ON (gc.id = sg.component_id AND e.student_id = sg.student_id)
            WHERE s.teacher_id = ? AND e.status = 'Enrolled'
            GROUP BY e.student_id, gp.subject_id, gp.id, gp.weight
        ) pg
        GROUP BY pg.student_id, pg.subject_id
    ) as grades
";
$stmt = $conn->prepare($query_pass_rate);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$res_pass = $stmt->get_result()->fetch_assoc();
$total_graded = $res_pass['total_graded'] ?? 0;
$passed_count = $res_pass['passed_count'] ?? 0;
$performance_rate = ($total_graded > 0) ? round(($passed_count / $total_graded) * 100, 1) : 0;

// --- NOTIFICATION 1: Pending Absence Requests ---
$query_pending = "
    SELECT COUNT(*) as cnt 
    FROM absence_requests ar 
    JOIN subjects s ON ar.subject_id = s.id 
    JOIN enrollments e ON (ar.student_id = e.student_id AND ar.subject_id = e.subject_id)
    WHERE s.teacher_id = ? AND ar.status = 'Pending' AND e.status = 'Enrolled'
";
$stmt = $conn->prepare($query_pending);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$pending_requests = $stmt->get_result()->fetch_assoc()['cnt'] ?? 0;

// --- NOTIFICATION 2: New Announcement Submissions (Last 3 days) ---
$query_new_submissions = "
    SELECT 
        s.full_name, 
        a.title, 
        sub.submitted_at
    FROM announcement_submissions sub
    JOIN announcements a ON sub.announcement_id = a.id
    JOIN subjects subj ON a.subject_id = subj.id
    JOIN students s ON sub.student_id = s.id
    WHERE subj.teacher_id = ? 
    AND sub.submitted_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)
    ORDER BY sub.submitted_at DESC
";
$stmt = $conn->prepare($query_new_submissions);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$submission_result = $stmt->get_result();
$new_submissions_count = $submission_result->num_rows;

$total_notifications = $pending_requests + $new_submissions_count;

// --- CHART: Attendance Trend (Last 7 Days) ---
$query_trend = "
    SELECT ar.attendance_date, 
           COUNT(*) as total_att,
           SUM(CASE WHEN ar.status IN ('Present', 'Late') THEN 1 ELSE 0 END) as present_c 
    FROM attendance_records ar 
    JOIN subjects s ON ar.subject_id = s.id 
    JOIN enrollments e ON (ar.student_id = e.student_id AND ar.subject_id = e.subject_id)
    WHERE s.teacher_id = ? AND e.status = 'Enrolled'
    GROUP BY ar.attendance_date 
    ORDER BY ar.attendance_date DESC LIMIT 7
";
$stmt = $conn->prepare($query_trend);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$trend_res = $stmt->get_result();
$trend_labels = []; $trend_data = [];
while($row = $trend_res->fetch_assoc()) {
    $trend_labels[] = date('D, M d', strtotime($row['attendance_date']));
    $pct = ($row['total_att'] > 0) ? round(($row['present_c'] / $row['total_att']) * 100, 1) : 0;
    $trend_data[] = $pct;
}
$trend_labels = array_reverse($trend_labels);
$trend_data = array_reverse($trend_data);

// --- CHART: Subject Rankings ---
$query_ranking = "
    SELECT
        s.subject_code,
        ROUND(AVG(final_score), 1) as subject_avg
    FROM subjects s
    JOIN (
        SELECT 
            pg.subject_id, pg.student_id,
            (SUM(pg.period_contrib) / NULLIF(SUM(pg.period_div), 0)) * 100 AS final_score
        FROM (
            SELECT 
                e.student_id, gp.subject_id,
                (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN (sg.score / sg.total) * gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_contrib,
                (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_div
            FROM enrollments e
            JOIN grade_periods gp ON e.subject_id = gp.subject_id
            JOIN grade_components gc ON gp.id = gc.period_id
            LEFT JOIN student_grades sg ON (gc.id = sg.component_id AND e.student_id = sg.student_id)
            WHERE e.status = 'Enrolled'
            GROUP BY e.student_id, gp.subject_id, gp.id, gp.weight
        ) pg
        GROUP BY pg.student_id, pg.subject_id
    ) grades ON s.id = grades.subject_id
    WHERE s.teacher_id = ?
    GROUP BY s.id
    ORDER BY subject_avg ASC
    LIMIT 5
";
$stmt = $conn->prepare($query_ranking);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$ranking_res = $stmt->get_result();
$rank_labels = []; $rank_data = [];
while($row = $ranking_res->fetch_assoc()) {
    $rank_labels[] = $row['subject_code'];
    $rank_data[] = $row['subject_avg'];
}

// --- DATA: Section Analytics per Subject ---
$query_section_grades = "
    SELECT 
        calculated_grades.subject_id, 
        e.section_id,
        AVG(final_grade) as section_avg
    FROM (
        SELECT 
            pg.subject_id, pg.student_id,
            (SUM(pg.period_contrib) / NULLIF(SUM(pg.period_div), 0)) * 100 AS final_grade
        FROM (
            SELECT 
                e.student_id, gp.subject_id,
                (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN (sg.score / sg.total) * gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_contrib,
                (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_div
            FROM enrollments e
            JOIN grade_periods gp ON e.subject_id = gp.subject_id
            JOIN grade_components gc ON gp.id = gc.period_id
            JOIN subjects s ON gp.subject_id = s.id
            LEFT JOIN student_grades sg ON (gc.id = sg.component_id AND e.student_id = sg.student_id)
            WHERE s.teacher_id = ? AND e.status = 'Enrolled'
            GROUP BY e.student_id, gp.subject_id, gp.id, gp.weight
        ) pg
        GROUP BY pg.student_id, pg.subject_id
    ) as calculated_grades
    JOIN enrollments e ON (calculated_grades.student_id = e.student_id AND calculated_grades.subject_id = e.subject_id)
    WHERE e.status = 'Enrolled'
    GROUP BY calculated_grades.subject_id, e.section_id
";
$stmt_sg = $conn->prepare($query_section_grades);
$stmt_sg->bind_param("i", $teacher_id);
$stmt_sg->execute();
$res_sg = $stmt_sg->get_result();
$section_averages = [];
while($row = $res_sg->fetch_assoc()) {
    $key = $row['subject_id'] . '_' . $row['section_id'];
    $section_averages[$key] = round($row['section_avg'], 1);
}

$query_section_analytics = "
    SELECT 
        s.id as subject_id, sec.id as section_id,
        s.subject_code, s.subject_name, sec.section_name, y.year_name,
        COUNT(DISTINCT e.student_id) as student_count,
        ROUND(AVG(CASE WHEN ar.status IN ('Present', 'Late') THEN 1 ELSE 0 END) * 100, 1) as attendance_rate
    FROM subjects s
    LEFT JOIN enrollments e ON s.id = e.subject_id
    LEFT JOIN sections sec ON e.section_id = sec.id
    LEFT JOIN years y ON e.year_id = y.id
    LEFT JOIN students st ON e.student_id = st.id
    LEFT JOIN (
        SELECT student_id, subject_id, status 
        FROM attendance_records 
        WHERE attendance_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
    ) ar ON (e.student_id = ar.student_id AND s.id = ar.subject_id)
    WHERE s.teacher_id = ? 
      AND st.full_name NOT LIKE '%TESTING%' 
      AND st.full_name NOT LIKE '%Testing%'
      AND e.status = 'Enrolled'
    GROUP BY s.id, sec.id, y.id
    HAVING student_count > 0
    ORDER BY s.subject_code ASC
";
$stmt_sections = $conn->prepare($query_section_analytics);
$stmt_sections->bind_param("i", $teacher_id);
$stmt_sections->execute();
$section_analytics = $stmt_sections->get_result();

$subject_sections = [];
while($row = $section_analytics->fetch_assoc()) {
    $subject_code = $row['subject_code'];
    $key = $row['subject_id'] . '_' . $row['section_id'];
    $row['section_avg'] = isset($section_averages[$key]) ? $section_averages[$key] : 0;

    if(!isset($subject_sections[$subject_code])) {
        $subject_sections[$subject_code] = ['subject_name' => $row['subject_name'], 'sections' => []];
    }
    $subject_sections[$subject_code]['sections'][] = $row;
}

foreach ($subject_sections as $code => &$data) {
    usort($data['sections'], function($a, $b) {
        return $b['section_avg'] <=> $a['section_avg']; 
    });
}
unset($data);

// --- DATA: Top Performers ---
$query_top_sections = "
    WITH StudentPeriodGrades AS (
        SELECT 
            e.student_id, gp.subject_id,
            (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN (sg.score / sg.total) * gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_contrib,
            (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_div
        FROM enrollments e
        JOIN grade_periods gp ON e.subject_id = gp.subject_id
        JOIN grade_components gc ON gp.id = gc.period_id
        JOIN subjects s ON gp.subject_id = s.id
        LEFT JOIN student_grades sg ON (gc.id = sg.component_id AND e.student_id = sg.student_id)
        WHERE s.teacher_id = ? AND e.status = 'Enrolled'
        GROUP BY e.student_id, gp.subject_id, gp.id, gp.weight
    ),
    CalculatedGrades AS (
        SELECT 
            student_id, subject_id,
            ROUND((SUM(period_contrib) / NULLIF(SUM(period_div), 0)) * 100, 2) AS final_score
        FROM StudentPeriodGrades
        GROUP BY student_id, subject_id
    ),
    RankedStudents AS (
        SELECT 
            st.id, st.student_id as school_id, st.email, st.status, st.gender,
            st.full_name, s.subject_code, s.subject_name, sec.section_name, y.year_name,
            cg.final_score, u.profile_pic,
            DENSE_RANK() OVER (PARTITION BY s.id, sec.id ORDER BY cg.final_score DESC) as rnk
        FROM CalculatedGrades cg
        JOIN students st ON cg.student_id = st.id
        LEFT JOIN users u ON st.user_id = u.id
        JOIN subjects s ON cg.subject_id = s.id
        LEFT JOIN enrollments e ON (st.id = e.student_id AND s.id = e.subject_id)
        LEFT JOIN sections sec ON e.section_id = sec.id
        LEFT JOIN years y ON e.year_id = y.id
        WHERE st.full_name NOT LIKE '%TESTING%' AND st.full_name NOT LIKE '%Testing%' 
        AND e.status = 'Enrolled'
    )
    SELECT * FROM RankedStudents 
    WHERE final_score IS NOT NULL
    ORDER BY subject_code ASC, year_name ASC, section_name ASC, final_score DESC
";
$stmt_top_sec = $conn->prepare($query_top_sections);
$stmt_top_sec->bind_param("i", $teacher_id);
$stmt_top_sec->execute();
$top_sec_result = $stmt_top_sec->get_result();

$section_top_performers = [];
while($row = $top_sec_result->fetch_assoc()) {
    $subj = $row['subject_code'];
    $sec = $row['year_name'] . ' - ' . $row['section_name'];
    
    if(!isset($section_top_performers[$subj])) {
        $section_top_performers[$subj] = ['subject_name' => $row['subject_name'], 'sections' => []];
    }
    if(!isset($section_top_performers[$subj]['sections'][$sec])) {
        $section_top_performers[$subj]['sections'][$sec] = [];
    }
    
    $section_top_performers[$subj]['sections'][$sec][] = [
        'rank' => $row['rnk'], 'name' => $row['full_name'], 'score' => $row['final_score'],
        'ched' => getCHEDGrade($row['final_score']), 'pic' => $row['profile_pic'],
        'studentData' => [
            'name' => $row['full_name'], 'id' => $row['school_id'], 'email' => $row['email'],
            'status' => $row['status'], 'gender' => $row['gender'], 'pic' => $row['profile_pic'],
            'year' => $row['year_name'], 'section' => $row['section_name']
        ]
    ];
}
$section_top_performers_json = json_encode($section_top_performers);

// --- DATA: At-Risk Students ---
$query_at_risk_sections = "
    SELECT 
        st.id, st.student_id as school_id, st.email, st.status, st.gender,
        st.full_name, s.subject_code, s.subject_name, sec.section_name, y.year_name,
        COUNT(ar.id) as total_absences, u.profile_pic
    FROM attendance_records ar
    JOIN students st ON ar.student_id = st.id
    LEFT JOIN users u ON st.user_id = u.id 
    JOIN subjects s ON ar.subject_id = s.id
    JOIN enrollments e ON (st.id = e.student_id AND s.id = e.subject_id)
    JOIN sections sec ON e.section_id = sec.id
    JOIN years y ON e.year_id = y.id
    WHERE s.teacher_id = ? 
    AND ar.status = 'Absent' 
    AND st.full_name NOT LIKE '%TESTING%' AND st.full_name NOT LIKE '%Testing%'
    AND e.status = 'Enrolled'
    GROUP BY st.id, s.id, sec.id, y.id
    ORDER BY s.subject_code ASC, y.year_name ASC, sec.section_name ASC, total_absences DESC
";
$stmt_at_risk = $conn->prepare($query_at_risk_sections);
$stmt_at_risk->bind_param("i", $teacher_id);
$stmt_at_risk->execute();
$at_risk_result = $stmt_at_risk->get_result();

$section_at_risk = [];
while($row = $at_risk_result->fetch_assoc()) {
    $subj = $row['subject_code'];
    $sec = $row['year_name'] . ' - ' . $row['section_name'];
    
    if(!isset($section_at_risk[$subj])) {
        $section_at_risk[$subj] = ['subject_name' => $row['subject_name'], 'sections' => []];
    }
    if(!isset($section_at_risk[$subj]['sections'][$sec])) {
        $section_at_risk[$subj]['sections'][$sec] = [];
    }
    
    $section_at_risk[$subj]['sections'][$sec][] = [
        'name' => $row['full_name'], 'absences' => $row['total_absences'], 'pic' => $row['profile_pic'],
        'studentData' => [
            'name' => $row['full_name'], 'id' => $row['school_id'], 'email' => $row['email'],
            'status' => $row['status'], 'gender' => $row['gender'], 'pic' => $row['profile_pic'],
            'year' => $row['year_name'], 'section' => $row['section_name']
        ]
    ];
}

foreach ($subject_sections as $code => $data) {
    if(!isset($section_at_risk[$code])) {
        $section_at_risk[$code] = ['subject_name' => $data['subject_name'], 'sections' => []];
    }
}
$section_at_risk_json = json_encode($section_at_risk);

// ==========================================
// LIVE FEED & MOST VISITED ANALYTICS
// ==========================================

// 1. Live Feed: Audit logs for today
$query_live_feeds = "
    SELECT DISTINCT al.id, al.action, al.details, al.created_at, st.full_name, u.profile_pic,
           (SELECT sec.section_name 
            FROM enrollments e2 
            JOIN sections sec ON e2.section_id = sec.id 
            JOIN subjects s2 ON e2.subject_id = s2.id
            WHERE e2.student_id = st.id AND s2.teacher_id = ? AND e2.status = 'Enrolled' LIMIT 1) as section_name
    FROM audit_logs al
    JOIN users u ON al.user_id = u.id
    JOIN students st ON u.id = st.user_id
    WHERE DATE(al.created_at) = CURDATE()
      AND st.full_name NOT LIKE '%TESTING%' AND st.full_name NOT LIKE '%Testing%'
      AND EXISTS (
          SELECT 1 FROM enrollments e 
          JOIN subjects s ON e.subject_id = s.id 
          WHERE e.student_id = st.id AND s.teacher_id = ? AND e.status = 'Enrolled'
      )
    ORDER BY al.created_at DESC
    LIMIT 20
";
$stmt_live = $conn->prepare($query_live_feeds);
$stmt_live->bind_param("ii", $teacher_id, $teacher_id);
$stmt_live->execute();
$live_feeds_result = $stmt_live->get_result();
$live_feeds = [];
while($row = $live_feeds_result->fetch_assoc()) {
    $live_feeds[] = $row;
}

// 2. Most Visited Pages
$query_most_visited = "
    SELECT al.action, COUNT(*) as visit_count
    FROM audit_logs al
    JOIN users u ON al.user_id = u.id
    JOIN students st ON u.id = st.user_id
    WHERE al.created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
      AND (al.action LIKE 'view_%' OR al.action LIKE '%dashboard%')
      AND st.full_name NOT LIKE '%TESTING%' AND st.full_name NOT LIKE '%Testing%'
      AND EXISTS (
          SELECT 1 FROM enrollments e 
          JOIN subjects s ON e.subject_id = s.id 
          WHERE e.student_id = st.id AND s.teacher_id = ? AND e.status = 'Enrolled'
      )
    GROUP BY al.action
    ORDER BY visit_count DESC
    LIMIT 6
";
$stmt_visited = $conn->prepare($query_most_visited);
$stmt_visited->bind_param("i", $teacher_id);
$stmt_visited->execute();
$most_visited_result = $stmt_visited->get_result();

$visit_labels = [];
$visit_data = [];
while($row = $most_visited_result->fetch_assoc()) {
    $clean_label = ucwords(str_replace(['view_', '_'], ['', ' '], $row['action']));
    $visit_labels[] = $clean_label;
    $visit_data[] = $row['visit_count'];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Analytics | GeoTrack</title>
    
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        :root {
            --primary: #4f46e5;
            --primary-light: #e0e7ff;
            --secondary: #64748b;
            --success: #10b981;
            --success-light: #dcfce7;
            --warning: #f59e0b;
            --warning-light: #fef3c7;
            --danger: #ef4444;
            --danger-light: #fee2e2;
            --bg-body: #f8fafc;
            --bg-surface: #ffffff;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --border-light: #f1f5f9;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: var(--bg-body);
            color: var(--text-main);
            font-size: 0.9rem;
            -webkit-font-smoothing: antialiased;
        }

        #wrapper {
            display: flex;
            min-height: 100vh;
        }

        #page-content-wrapper {
            flex: 1;
            margin-left: 280px;
            transition: all 0.3s ease;
            width: 100%;
        }

        @media (max-width: 992px) {
            #page-content-wrapper {
                margin-left: 0;
            }
        }

        /* Header */
        .dashboard-header {
            background: var(--bg-surface);
            padding: 1rem 1.5rem;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.03);
            border-bottom: 1px solid var(--border-light);
        }

        /* PREMIUM, FLOATING CARDS - Soft Shadows, No Borders */
        .modern-card, .section-card {
            background: var(--bg-surface);
            border-radius: 20px; /* Rounder corners */
            padding: 1.5rem;
            height: 100%;
            border: none !important;
            /* Deep, layered soft shadow to give it a floating appearance */
            box-shadow: 0 10px 30px -10px rgba(0, 0, 0, 0.08), 0 4px 6px -4px rgba(0, 0, 0, 0.04);
            transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
            position: relative;
            overflow: hidden;
        }
        
        .section-card {
            cursor: pointer;
        }

        .modern-card:hover, .section-card:hover {
            transform: translateY(-5px);
            /* Enlarged shadow on hover for interactive floating effect */
            box-shadow: 0 20px 40px -10px rgba(0, 0, 0, 0.12), 0 8px 16px -8px rgba(0, 0, 0, 0.06);
        }

        /* Inner container fix for cards with flush headers */
        .modern-card.p-0 > .p-4 {
            border-top-left-radius: 20px;
            border-top-right-radius: 20px;
        }

        /* KPI Icons */
        .kpi-icon {
            width: 48px;
            height: 48px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
        }

        /* Tables */
        .table-responsive {
            border-radius: 12px;
            overflow: hidden;
        }

        .analytics-table {
            width: 100%;
            font-size: 0.85rem;
            border-collapse: separate;
            border-spacing: 0;
        }

        /* SPACIOUS TABLE ROWS RESTORED */
        .analytics-table td {
            padding: 1rem 0.75rem; 
            border-bottom: 1px solid var(--border-light);
            vertical-align: middle;
            transition: background 0.2s ease;
        }

        .analytics-table tbody tr:hover td {
            background: #f8fafc;
        }

        .analytics-table th {
            padding: 0.85rem 0.75rem;
            font-weight: 600;
            color: var(--text-muted);
            background: #f1f5f9;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border: none;
        }
        
        .analytics-table th:first-child { border-top-left-radius: 8px; border-bottom-left-radius: 8px; }
        .analytics-table th:last-child { border-top-right-radius: 8px; border-bottom-right-radius: 8px; }

        /* Avatars Restored Size */
        .avatar-sm {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            object-fit: cover;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }

        .avatar-circle-sm {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--primary);
            color: white;
            font-weight: 600;
            font-size: 0.9rem;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }

        /* Badges */
        .badge-rank {
            padding: 0.35rem 0.65rem;
            border-radius: 8px;
            font-size: 0.7rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
        }

        .rank-1 { background: var(--warning-light); color: #92400e; }
        .rank-2 { background: var(--border-light); color: var(--text-muted); }
        .rank-3 { background: var(--danger-light); color: #b91c1c; }

        .badge-status {
            padding: 0.35rem 0.75rem;
            border-radius: 8px;
            font-size: 0.7rem;
            font-weight: 600;
            letter-spacing: 0.3px;
        }

        /* Feed */
        .feed-item {
            display: flex;
            gap: 1rem;
            padding: 1rem 0;
            border-bottom: 1px solid var(--border-light);
            transition: all 0.2s;
        }

        .feed-item:hover {
            background: #f8fafc;
            border-radius: 8px;
            padding-left: 0.5rem;
            padding-right: 0.5rem;
        }

        .feed-item:last-child {
            border-bottom: none;
        }

        .feed-avatar {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            object-fit: cover;
        }

        .feed-time {
            font-size: 0.75rem;
            color: var(--secondary);
        }

        /* Modals RESTORED SIZES */
        .modal-content-custom {
            border-radius: 20px;
            border: none;
            box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25);
            overflow: hidden;
        }

        .modal-header-gradient {
            background: linear-gradient(135deg, var(--primary), #818cf8);
            height: 120px; /* Restored height */
            position: relative;
            border: none;
        }

        .modal-close {
            position: absolute;
            top: 1rem;
            right: 1rem;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.2);
            border: none;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            cursor: pointer;
            transition: all 0.2s ease;
            z-index: 1060;
            backdrop-filter: blur(4px);
        }

        .modal-close:hover {
            background: rgba(255, 255, 255, 0.3);
            transform: scale(1.05);
        }

        .modal-close-dark {
            background: var(--border-light);
            color: var(--text-muted);
        }
        .modal-close-dark:hover {
            background: #e2e8f0;
            color: var(--text-main);
        }

        /* LARGE AVATAR RESTORED */
        .profile-avatar-large {
            width: 90px;
            height: 90px;
            border-radius: 50%;
            object-fit: cover;
            border: 4px solid var(--bg-surface);
            box-shadow: 0 8px 16px rgba(0,0,0,0.1);
            position: absolute;
            bottom: -45px;
            left: 50%;
            transform: translateX(-50%);
            background: white;
        }

        /* SPACIOUS ROWS RESTORED */
        .info-row {
            display: flex;
            align-items: center;
            gap: 1.25rem;
            padding: 1rem;
            background: var(--bg-body);
            border-radius: 12px;
            margin-bottom: 0.75rem;
            transition: transform 0.2s;
        }

        .info-row:hover {
            transform: translateX(4px);
        }

        /* Clickable */
        .clickable {
            cursor: pointer;
            transition: all 0.2s ease;
            padding: 0.5rem;
            border-radius: 10px;
        }

        .clickable:hover {
            background: #f1f5f9;
        }

        /* Form */
        .subject-select {
            background: var(--bg-body);
            border: 1px solid transparent;
            border-radius: 10px;
            padding: 0.65rem 1.25rem;
            font-size: 0.9rem;
            font-weight: 500;
            color: var(--text-main);
            min-width: 250px;
            transition: all 0.2s ease;
            cursor: pointer;
            box-shadow: 0 1px 2px rgba(0,0,0,0.05);
        }

        .subject-select:focus, .subject-select:hover {
            outline: none;
            border-color: var(--primary-light);
            background: var(--bg-surface);
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
        }

        /* Progress */
        .progress-sm {
            height: 6px;
            background: var(--border-light);
            border-radius: 3px;
            overflow: hidden;
        }

        .progress-bar-sm {
            height: 100%;
            background: var(--primary);
            border-radius: 3px;
        }

        /* Text */
        .text-muted-light {
            color: var(--secondary);
            font-size: 0.8rem;
        }

        /* Chart containers */
        .chart-container {
            height: 300px;
            position: relative;
        }

        /* Scrollbar */
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }

        ::-webkit-scrollbar-track {
            background: transparent;
        }

        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 10px;
        }

        ::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }
    </style>
</head>
<body>

<div id="wrapper">
    <?php include 'sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        <div class="dashboard-header d-flex justify-content-between align-items-center">
            <div class="d-flex align-items-center gap-3">
                <button class="btn btn-light btn-sm d-lg-none rounded-circle" id="menu-toggle" style="width: 40px; height: 40px;">
                    <i class="fas fa-bars"></i>
                </button>
                <div>
                    <h5 class="mb-0 fw-bold text-dark">Analytics Dashboard</h5>
                    <span class="text-muted-light"><?php echo date('l, F j, Y'); ?></span>
                </div>
            </div>
            
            <div class="d-flex align-items-center gap-4">
                <div class="dropdown">
                    <button class="btn btn-light position-relative p-2 rounded-circle" type="button" data-bs-toggle="dropdown" style="width: 42px; height: 42px; background: #f8fafc; border: none;">
                        <i class="far fa-bell text-secondary fs-5"></i>
                        <?php if($total_notifications > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle p-1 bg-danger rounded-circle border border-2 border-white" style="width: 12px; height: 12px;"></span>
                        <?php endif; ?>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end shadow-lg p-3" style="width: 340px; border-radius: 16px; border: none; margin-top: 10px;">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <span class="fw-bold">Notifications</span>
                            <?php if($total_notifications > 0): ?>
                                <span class="badge bg-primary rounded-pill"><?php echo $total_notifications; ?> new</span>
                            <?php endif; ?>
                        </div>
                        
                        <div style="max-height: 350px; overflow-y: auto; padding-right: 5px;">
                            <?php if($pending_requests > 0): ?>
                                <a class="dropdown-item rounded-3 p-3 mb-2 bg-light text-wrap" href="manage_absences.php">
                                    <div class="d-flex align-items-start gap-3">
                                        <div class="bg-warning bg-opacity-10 p-2 rounded-circle text-warning mt-1">
                                            <i class="fas fa-exclamation-circle"></i>
                                        </div>
                                        <div>
                                            <div class="fw-bold fs-6">Absence Requests</div>
                                            <div class="text-muted small mt-1"><?php echo $pending_requests; ?> student(s) pending approval.</div>
                                        </div>
                                    </div>
                                </a>
                            <?php endif; ?>
                            
                            <?php if($new_submissions_count > 0): ?>
                                <?php 
                                $submission_result->data_seek(0);
                                while($sub = $submission_result->fetch_assoc()): 
                                ?>
                                    <a class="dropdown-item rounded-3 p-3 mb-2 text-wrap" href="announcements.php" style="transition: background 0.2s;">
                                        <div class="d-flex align-items-start gap-3">
                                            <div class="bg-primary bg-opacity-10 p-2 rounded-circle text-primary mt-1">
                                                <i class="fas fa-file-alt"></i>
                                            </div>
                                            <div>
                                                <div class="fw-bold fs-6 text-truncate" style="max-width: 220px;"><?php echo htmlspecialchars($sub['full_name']); ?></div>
                                                <div class="text-muted small mt-1 text-truncate" style="max-width: 220px;"><?php echo htmlspecialchars($sub['title']); ?></div>
                                                <div class="text-muted-light mt-1"><i class="far fa-clock me-1"></i><?php echo timeAgo($sub['submitted_at']); ?></div>
                                            </div>
                                        </div>
                                    </a>
                                <?php endwhile; ?>
                            <?php endif; ?>
                            
                            <?php if($total_notifications == 0): ?>
                                <div class="text-center py-5">
                                    <div class="bg-success bg-opacity-10 rounded-circle d-inline-flex p-3 mb-3 text-success">
                                        <i class="fas fa-check-double fs-4"></i>
                                    </div>
                                    <p class="fw-medium text-muted mb-0">You're all caught up!</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                
                <div class="d-flex align-items-center gap-3">
                    <div class="text-end d-none d-sm-block">
                        <div class="fw-bold fs-6"><?php echo htmlspecialchars($teacher_name); ?></div>
                        <div class="text-muted-light">Instructor</div>
                    </div>
                    <div class="avatar-circle-sm" style="width: 42px; height: 42px;">
                        <?php if($profile_image_url): ?>
                            <img src="<?php echo htmlspecialchars($profile_image_url); ?>" class="avatar-sm" style="width: 42px; height: 42px;">
                        <?php else: ?>
                            <?php echo strtoupper(substr($teacher_name, 0, 1)); ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="p-4 p-md-5">
            
            <div class="row g-4 mb-5">
                <div class="col-md-6 col-xl-3">
                    <div class="modern-card">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <p class="text-muted-light fw-semibold mb-0 text-uppercase">Total Subjects</p>
                            <div class="kpi-icon bg-primary bg-opacity-10 text-primary">
                                <i class="fas fa-book-open"></i>
                            </div>
                        </div>
                        <h3 class="fw-bold mb-0 text-dark"><?php echo $total_subjects; ?></h3>
                    </div>
                </div>
                <div class="col-md-6 col-xl-3">
                    <div class="modern-card">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <p class="text-muted-light fw-semibold mb-0 text-uppercase">Total Students</p>
                            <div class="kpi-icon bg-warning bg-opacity-10 text-warning">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <h3 class="fw-bold mb-0 text-dark"><?php echo $total_students; ?></h3>
                    </div>
                </div>
                <div class="col-md-6 col-xl-3">
                    <div class="modern-card">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <p class="text-muted-light fw-semibold mb-0 text-uppercase">Today's Atten.</p>
                            <div class="kpi-icon bg-success bg-opacity-10 text-success">
                                <i class="fas fa-calendar-check"></i>
                            </div>
                        </div>
                        <div class="d-flex align-items-end gap-3">
                            <h3 class="fw-bold mb-0 text-dark"><?php echo $total_records; ?></h3>
                            <div class="d-flex gap-2 pb-1 small fw-medium">
                                <span class="text-success" title="Present"><i class="fas fa-check-circle me-1"></i><?php echo $present_only; ?></span>
                                <span class="text-warning" title="Late"><i class="fas fa-clock me-1"></i><?php echo $late_count; ?></span>
                                <span class="text-danger" title="Absent"><i class="fas fa-user-times me-1"></i><?php echo $absent_count; ?></span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-xl-3">
                    <div class="modern-card">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <p class="text-muted-light fw-semibold mb-0 text-uppercase">Passing Rate</p>
                            <div class="kpi-icon bg-info bg-opacity-10 text-info">
                                <i class="fas fa-chart-line"></i>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <h3 class="fw-bold mb-0 text-dark"><?php echo $performance_rate; ?>%</h3>
                            <span class="badge bg-light text-muted border">≥ 75</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-4 mb-5">
                <div class="col-lg-7">
                    <div class="modern-card d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-center mb-4">
                            <div>
                                <h5 class="fw-bold mb-1">Live Activity</h5>
                                <span class="text-muted-light">Real-time student actions</span>
                            </div>
                            <span class="badge-status bg-success bg-opacity-10 text-success d-flex align-items-center gap-2">
                                <span class="live-dot" style="width: 8px; height: 8px; background: #10b981; border-radius: 50%; animation: pulse 2s infinite;"></span>
                                Live
                            </span>
                        </div>
                        
                        <div style="flex-grow: 1; max-height: 400px; overflow-y: auto; padding-right: 10px;">
                            <?php if(empty($live_feeds)): ?>
                                <div class="text-center py-5 h-100 d-flex flex-column justify-content-center">
                                    <i class="far fa-clock text-muted fs-1 mb-3 opacity-50"></i>
                                    <p class="text-muted fw-medium mb-0">No recent activity found.</p>
                                </div>
                            <?php else: ?>
                                <?php foreach($live_feeds as $feed): ?>
                                    <div class="feed-item align-items-center">
                                        <?php if(!empty($feed['profile_pic'])): ?>
                                            <img src="<?php echo htmlspecialchars($feed['profile_pic']); ?>" class="feed-avatar shadow-sm">
                                        <?php else: ?>
                                            <div class="avatar-circle-sm shadow-sm" style="width: 40px; height: 40px;">
                                                <?php echo strtoupper(substr($feed['full_name'], 0, 1)); ?>
                                            </div>
                                        <?php endif; ?>
                                        <div class="feed-content flex-grow-1">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <span class="fw-bold text-dark"><?php echo htmlspecialchars($feed['full_name']); ?></span>
                                                <span class="feed-time fw-medium"><i class="far fa-clock me-1"></i><?php echo timeAgo($feed['created_at']); ?></span>
                                            </div>
                                            <p class="small text-muted mb-0">
                                                <span class="fw-medium text-primary bg-primary bg-opacity-10 px-2 py-1 rounded me-2">Action</span>
                                                <?php echo ucwords(str_replace(['view_', '_'], ['', ' '], $feed['action'])); ?>
                                            </p>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-lg-5">
                    <div class="modern-card d-flex flex-column">
                        <div class="mb-4">
                            <h5 class="fw-bold mb-1">Most Visited Pages</h5>
                            <span class="text-muted-light">Student engagement overview</span>
                        </div>
                        <?php if(empty($visit_data)): ?>
                            <div class="text-center py-5 h-100 d-flex flex-column justify-content-center">
                                <i class="fas fa-chart-pie text-muted fs-1 mb-3 opacity-50"></i>
                                <p class="text-muted fw-medium mb-0">Insufficient data</p>
                            </div>
                        <?php else: ?>
                            <div class="chart-container flex-grow-1 d-flex align-items-center">
                                <canvas id="mostVisitedChart"></canvas>
                            </div>
                            <div class="row g-3 mt-4" id="mostVisitedLegend"></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="d-flex align-items-center gap-3 mb-4">
                <div class="bg-primary bg-opacity-10 p-2 rounded-lg text-primary">
                    <i class="fas fa-columns fs-5"></i>
                </div>
                <h5 class="fw-bold mb-0">Section Analytics</h5>
            </div>
            
            <div class="row g-4 mb-5">
                <?php if(!empty($subject_sections)): ?>
                    <?php foreach ($subject_sections as $code => $data): ?>
                        <div class="col-xl-6">
                            <div class="modern-card p-0 overflow-hidden">
                                <div class="p-4 border-bottom border-light bg-light bg-opacity-50">
                                    <div class="d-flex align-items-center gap-3">
                                        <span class="badge-status bg-white shadow-sm text-primary fs-6"><?php echo htmlspecialchars($code); ?></span>
                                        <span class="fw-bold fs-6 text-dark"><?php echo htmlspecialchars($data['subject_name']); ?></span>
                                    </div>
                                </div>
                                
                                <div class="table-responsive px-2 pb-2">
                                    <table class="analytics-table mb-0">
                                        <thead>
                                            <tr>
                                                <th class="ps-4">Section Name</th>
                                                <th class="text-center">Students</th>
                                                <th class="text-center">Attendance</th>
                                                <th class="text-center pe-4">Avg Grade</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php 
                                            $rank = 0; 
                                            $last_score = null;
                                            foreach($data['sections'] as $index => $section): 
                                                if ($last_score !== $section['section_avg']) {
                                                    $rank = $index + 1;
                                                }
                                                $last_score = $section['section_avg'];
                                                $att_rate = $section['attendance_rate'] ?? 0;
                                            ?>
                                            <tr>
                                                <td class="ps-4">
                                                    <div class="fw-bold text-dark"><?php echo htmlspecialchars($section['section_name']); ?></div>
                                                    <span class="text-muted-light small"><?php echo htmlspecialchars($section['year_name']); ?></span>
                                                </td>
                                                <td class="text-center fw-medium"><?php echo $section['student_count']; ?></td>
                                                <td class="text-center">
                                                    <div class="d-flex align-items-center justify-content-center gap-2">
                                                        <span class="small fw-bold <?php echo $att_rate < 75 ? 'text-danger' : 'text-success'; ?>"><?php echo $att_rate; ?>%</span>
                                                        <div class="progress-sm w-50">
                                                            <div class="progress-bar-sm <?php echo $att_rate < 75 ? 'bg-danger' : 'bg-success'; ?>" style="width: <?php echo $att_rate; ?>%"></div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="text-center pe-4">
                                                    <span class="fw-bold fs-6 text-dark"><?php echo number_format($section['section_avg'], 1); ?>%</span>
                                                    <div class="badge-rank rank-<?php echo $rank; ?> mt-1 d-block mx-auto" style="width: fit-content;">
                                                        <?php if($rank == 1): ?><i class="fas fa-trophy text-warning"></i>
                                                        <?php elseif($rank == 2): ?><i class="fas fa-medal text-secondary"></i>
                                                        <?php elseif($rank == 3): ?><i class="fas fa-medal text-danger"></i>
                                                        <?php endif; ?>
                                                        #<?php echo $rank; ?>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="col-12">
                        <div class="modern-card text-center py-5">
                            <i class="fas fa-folder-open text-muted fs-1 mb-3 opacity-50"></i>
                            <p class="text-muted fw-medium fs-5 mb-0">No section data available</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <div class="modern-card mb-5">
                <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-4 mb-4 pb-3 border-bottom border-light">
                    <div>
                        <h5 class="fw-bold mb-1 d-flex align-items-center gap-2">
                            <i class="fas fa-star text-warning"></i> Performance Overview
                        </h5>
                        <span class="text-muted-light">Highlighting top achievers and identifying at-risk students</span>
                    </div>
                    <select id="subjectSelectDropdown" class="subject-select form-select-lg">
                        </select>
                </div>
                
                <h6 class="fw-bold text-success mb-3 ps-2 border-start border-4 border-success">Top Performers</h6>
                <div class="row g-4 mb-5" id="topPerformersContainer"></div>
                
                <h6 class="fw-bold text-danger mb-3 ps-2 border-start border-4 border-danger">At-Risk Students</h6>
                <div class="row g-4" id="atRiskContainer"></div>
            </div>

            <div class="row g-4">
                <div class="col-lg-8">
                    <div class="modern-card">
                        <div class="mb-4">
                            <h5 class="fw-bold mb-1">Attendance Trend</h5>
                            <span class="text-muted-light">Past 7 days overview</span>
                        </div>
                        <div class="chart-container">
                            <canvas id="attendanceTrendChart"></canvas>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="modern-card">
                        <div class="mb-4">
                            <h5 class="fw-bold mb-1">Subject Rankings</h5>
                            <span class="text-muted-light">By overall average score</span>
                        </div>
                        <div class="chart-container">
                            <canvas id="subjectRankChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>


<div class="modal fade" id="sectionTop20Modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content modal-content-custom">
            <div class="p-4 border-bottom border-light bg-light bg-opacity-50 position-relative">
                <button type="button" class="modal-close modal-close-dark" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                </button>
                <h5 class="fw-bold mb-1 d-flex align-items-center gap-2 text-dark">
                    <i class="fas fa-award text-warning fs-4"></i> Top Performers
                </h5>
                <p class="text-muted-light mb-0 fw-medium" id="sectionTop20Subtitle"></p>
            </div>
            
            <div class="modal-body p-0">
                <div style="max-height: 500px; overflow-y: auto;">
                    <table class="analytics-table mb-0">
                        <thead class="sticky-top bg-white shadow-sm">
                            <tr>
                                <th style="width: 100px;" class="ps-4">Rank</th>
                                <th>Student Details</th>
                                <th style="width: 120px;" class="text-end">Final Grade</th>
                                <th style="width: 120px;" class="text-center pe-4">CHED Eq.</th>
                            </tr>
                        </thead>
                        <tbody id="sectionTop20TableBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="sectionAtRiskModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content modal-content-custom">
            <div class="p-4 border-bottom border-light bg-danger bg-opacity-10 position-relative">
                <button type="button" class="modal-close modal-close-dark" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                </button>
                <h5 class="fw-bold text-danger mb-1 d-flex align-items-center gap-2">
                    <i class="fas fa-exclamation-triangle fs-4"></i> At-Risk Students
                </h5>
                <p class="text-muted mb-0 fw-medium" id="sectionAtRiskSubtitle"></p>
            </div>
            
            <div class="modal-body p-0">
                <div style="max-height: 500px; overflow-y: auto;">
                    <table class="analytics-table mb-0">
                        <thead class="sticky-top bg-white shadow-sm">
                            <tr>
                                <th style="width: 80px;" class="ps-4">No.</th>
                                <th>Student Details</th>
                                <th style="width: 150px;" class="text-center pe-4">Total Absences</th>
                            </tr>
                        </thead>
                        <tbody id="sectionAtRiskTableBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="studentProfileModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 420px;">
        <div class="modal-content modal-content-custom">
            <div class="modal-header-gradient">
                <button type="button" class="modal-close" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                </button>
                <img src="" id="modalStudentPic" class="profile-avatar-large" alt="Student">
            </div>
            
            <div class="modal-body p-4 pt-5 text-center mt-3">
                <h4 class="fw-bold mb-1 text-dark" id="modalStudentName"></h4>
                <p class="text-muted fw-medium mb-4" id="modalStudentId"></p>
                
                <div class="text-start">
                    <div class="info-row shadow-sm">
                        <div class="bg-primary bg-opacity-10 p-3 rounded-lg text-primary">
                            <i class="fas fa-graduation-cap fs-5"></i>
                        </div>
                        <div>
                            <span class="text-muted-light d-block mb-1">Year & Section</span>
                            <div class="fw-bold text-dark" id="modalStudentYearSection"></div>
                        </div>
                    </div>
                    <div class="info-row shadow-sm">
                        <div class="bg-info bg-opacity-10 p-3 rounded-lg text-info">
                            <i class="fas fa-envelope fs-5"></i>
                        </div>
                        <div>
                            <span class="text-muted-light d-block mb-1">Email Address</span>
                            <div class="fw-bold text-dark small" id="modalStudentEmail"></div>
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <div class="info-row shadow-sm h-100 m-0">
                                <div class="bg-warning bg-opacity-10 p-3 rounded-lg text-warning">
                                    <i class="fas fa-venus-mars fs-5"></i>
                                </div>
                                <div>
                                    <span class="text-muted-light d-block mb-1">Gender</span>
                                    <div class="fw-bold text-dark" id="modalStudentGender"></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="info-row shadow-sm h-100 m-0">
                                <div class="bg-success bg-opacity-10 p-3 rounded-lg text-success">
                                    <i class="fas fa-user-tag fs-5"></i>
                                </div>
                                <div>
                                    <span class="text-muted-light d-block mb-1">Status</span>
                                    <div><span class="badge-status bg-success text-white shadow-sm" id="modalStudentStatus"></span></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>


<style>
    @keyframes pulse {
        0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.4); }
        70% { box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
        100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
    }
</style>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Data
    const topPerformersData = <?php echo $section_top_performers_json; ?>;
    const atRiskData = <?php echo $section_at_risk_json; ?>;
    
    // Modal instances
    let profileModal, top20Modal, atRiskModal;
    
    document.addEventListener('DOMContentLoaded', function() {
        profileModal = new bootstrap.Modal(document.getElementById('studentProfileModal'));
        top20Modal = new bootstrap.Modal(document.getElementById('sectionTop20Modal'));
        atRiskModal = new bootstrap.Modal(document.getElementById('sectionAtRiskModal'));
        
        initDropdown();
        initCharts();
    });

    // Fix Bootstrap multiple modal stacking (z-index issue fix)
    document.addEventListener('show.bs.modal', function (event) {
        // Increment z-index dynamically for each new modal
        const zIndex = 1050 + (10 * document.querySelectorAll('.modal.show').length);
        event.target.style.zIndex = zIndex;
        
        // Target the backdrop right after it is generated
        setTimeout(function() {
            const backdrops = document.querySelectorAll('.modal-backdrop');
            if (backdrops.length > 0) {
                // The newest backdrop is always the last in the array
                backdrops[backdrops.length - 1].style.zIndex = zIndex - 1;
            }
        }, 10);
    });

    // Student map
    let studentMap = {};

    // View profile
    function viewStudentProfile(studentId) {
        const student = studentMap[studentId];
        if (!student) return;

        document.getElementById('modalStudentName').textContent = student.name;
        document.getElementById('modalStudentId').textContent = student.id;
        document.getElementById('modalStudentEmail').textContent = student.email || 'N/A';
        document.getElementById('modalStudentGender').textContent = student.gender || 'Not specified';
        document.getElementById('modalStudentYearSection').textContent = 
            student.year && student.section ? `${student.year} - ${student.section}` : 'N/A';
        
        const statusEl = document.getElementById('modalStudentStatus');
        statusEl.textContent = student.status || 'Active';
        statusEl.className = `badge-status bg-${student.status === 'Enrolled' ? 'success' : 'secondary'} text-white shadow-sm`;
        
        const picEl = document.getElementById('modalStudentPic');
        picEl.src = student.pic || `https://ui-avatars.com/api/?name=${encodeURIComponent(student.name)}&background=4f46e5&color=fff&size=150`;

        profileModal.show();
    }

    // Dropdown
    function initDropdown() {
        const dropdown = document.getElementById('subjectSelectDropdown');
        
        if (Object.keys(topPerformersData).length > 0) {
            for (const code in topPerformersData) {
                const opt = document.createElement('option');
                opt.value = code;
                opt.textContent = `${code} - ${topPerformersData[code].subject_name}`;
                dropdown.appendChild(opt);
            }
            
            dropdown.addEventListener('change', function() {
                renderCards(this.value);
            });
            
            renderCards(dropdown.value);
        } else {
            dropdown.innerHTML = '<option>No subjects available</option>';
            dropdown.disabled = true;
            document.getElementById('topPerformersContainer').innerHTML = 
                '<div class="col-12"><div class="modern-card text-center py-5"><p class="text-muted fw-medium mb-0">No data available</p></div></div>';
        }
    }

    // Render cards
    function renderCards(subjectCode) {
        renderTopPerformers(subjectCode);
        renderAtRisk(subjectCode);
    }

    function renderTopPerformers(subjectCode) {
        const container = document.getElementById('topPerformersContainer');
        container.innerHTML = '';
        
        if (!topPerformersData[subjectCode]?.sections) {
            container.innerHTML = '<div class="col-12"><p class="text-muted fw-medium text-center py-4">No top performers data available</p></div>';
            return;
        }

        const sections = topPerformersData[subjectCode].sections;
        for (const [sectionName, students] of Object.entries(sections)) {
            if (!students.length) continue;
            
            const topStudent = students.find(s => s.rank === 1) || students[0];
            
            if (topStudent.studentData) {
                studentMap[topStudent.studentData.id] = topStudent.studentData;
            }

            const card = document.createElement('div');
            card.className = 'col-md-6 col-lg-4';
            card.innerHTML = `
                <div class="section-card" onclick="openTop20Modal('${subjectCode}', '${sectionName}')">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <span class="badge-status bg-light text-dark shadow-sm">${sectionName}</span>
                        <span class="badge-rank rank-1 shadow-sm"><i class="fas fa-crown me-1 text-warning"></i>Rank 1</span>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        ${topStudent.pic ? 
                            `<img src="${topStudent.pic}" class="avatar-sm">` :
                            `<div class="avatar-circle-sm">${topStudent.name.charAt(0)}</div>`
                        }
                        <div class="overflow-hidden">
                            <div class="fw-bold text-dark text-truncate" style="max-width: 160px;">${topStudent.name}</div>
                            <div class="text-success fw-bold mt-1 bg-success bg-opacity-10 px-2 py-1 rounded d-inline-block small">${topStudent.score}%</div>
                        </div>
                    </div>
                </div>
            `;
            container.appendChild(card);
        }
    }

    function renderAtRisk(subjectCode) {
        const container = document.getElementById('atRiskContainer');
        container.innerHTML = '';
        
        if (!atRiskData[subjectCode]?.sections) {
            container.innerHTML = '<div class="col-12"><p class="text-muted fw-medium text-center py-4">No at-risk students</p></div>';
            return;
        }

        const sections = atRiskData[subjectCode].sections;
        for (const [sectionName, students] of Object.entries(sections)) {
            if (!students.length) continue;
            
            const topRisk = students[0];
            
            if (topRisk.studentData) {
                studentMap[topRisk.studentData.id] = topRisk.studentData;
            }

            const card = document.createElement('div');
            card.className = 'col-md-6 col-lg-4';
            card.innerHTML = `
                <div class="section-card" onclick="openAtRiskModal('${subjectCode}', '${sectionName}')">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <span class="badge-status bg-light text-dark shadow-sm">${sectionName}</span>
                        <span class="badge-status bg-danger text-white shadow-sm">${students.length} at risk</span>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        ${topRisk.pic ? 
                            `<img src="${topRisk.pic}" class="avatar-sm">` :
                            `<div class="avatar-circle-sm bg-danger shadow-sm">${topRisk.name.charAt(0)}</div>`
                        }
                        <div class="overflow-hidden">
                            <div class="fw-bold text-dark text-truncate" style="max-width: 160px;">${topRisk.name}</div>
                            <div class="text-danger fw-bold mt-1 bg-danger bg-opacity-10 px-2 py-1 rounded d-inline-block small">
                                <i class="fas fa-user-times me-1"></i>${topRisk.absences} Absences
                            </div>
                        </div>
                    </div>
                </div>
            `;
            container.appendChild(card);
        }
    }

    // Modal functions
    function openTop20Modal(subjectCode, sectionName) {
        document.getElementById('sectionTop20Subtitle').textContent = `${subjectCode} | ${sectionName}`;
        const tbody = document.getElementById('sectionTop20TableBody');
        tbody.innerHTML = '';
        
        const students = topPerformersData[subjectCode].sections[sectionName];
        
        const groups = [];
        let currentRank = null;
        let currentGroup = null;
        
        students.forEach(s => {
            if (currentRank !== s.rank) {
                if (currentGroup) groups.push(currentGroup);
                currentRank = s.rank;
                currentGroup = { rank: s.rank, score: s.score, ched: s.ched, members: [] };
            }
            currentGroup.members.push(s);
            
            if (s.studentData) {
                studentMap[s.studentData.id] = s.studentData;
            }
        });
        if (currentGroup) groups.push(currentGroup);
        
        groups.forEach(group => {
            const rankClass = group.rank === 1 ? 'rank-1 shadow-sm' : (group.rank === 2 ? 'rank-2' : 'rank-3');
            const rankIcon = group.rank === 1 ? '<i class="fas fa-trophy text-warning me-1"></i>' : 
                            (group.rank === 2 ? '<i class="fas fa-medal text-secondary me-1"></i>' : '');
            
            const membersHtml = group.members.map((s, idx) => `
                <div class="${idx > 0 ? 'mt-3 pt-3 border-top' : ''}">
                    <div class="d-flex align-items-center gap-3 clickable shadow-sm bg-white" style="border-radius: 12px; max-width: fit-content; padding-right: 1.5rem;" onclick="viewStudentProfile('${s.studentData.id}')">
                        ${s.pic ? 
                            `<img src="${s.pic}" class="avatar-sm">` :
                            `<div class="avatar-circle-sm">${s.name.charAt(0)}</div>`
                        }
                        <div>
                            <span class="fw-bold text-dark d-block">${s.name}</span>
                            <span class="text-muted-light"><i class="far fa-id-card me-1"></i>${s.studentData.id}</span>
                        </div>
                    </div>
                </div>
            `).join('');
            
            const row = document.createElement('tr');
            row.innerHTML = `
                <td class="ps-4"><span class="badge-rank ${rankClass} fs-6 px-3 py-2">${rankIcon}#${group.rank}</span></td>
                <td>${membersHtml}</td>
                <td class="text-end fw-bold fs-5 text-dark">${group.score}%</td>
                <td class="text-center pe-4">
                    <span class="badge-status fs-6 shadow-sm ${parseFloat(group.ched) <= 3.0 ? 'bg-success text-white' : 'bg-danger text-white'}">
                        ${group.ched}
                    </span>
                </td>
            `;
            tbody.appendChild(row);
        });
        
        top20Modal.show();
    }

    function openAtRiskModal(subjectCode, sectionName) {
        document.getElementById('sectionAtRiskSubtitle').textContent = `${subjectCode} | ${sectionName}`;
        const tbody = document.getElementById('sectionAtRiskTableBody');
        tbody.innerHTML = '';
        
        const students = atRiskData[subjectCode].sections[sectionName];
        
        students.forEach((s, index) => {
            if (s.studentData) {
                studentMap[s.studentData.id] = s.studentData;
            }
            
            const row = document.createElement('tr');
            row.innerHTML = `
                <td class="fw-bold text-muted ps-4 fs-6">${index + 1}</td>
                <td>
                    <div class="d-flex align-items-center gap-3 clickable shadow-sm bg-white" style="border-radius: 12px; max-width: fit-content; padding-right: 1.5rem;" onclick="viewStudentProfile('${s.studentData.id}')">
                        ${s.pic ? 
                            `<img src="${s.pic}" class="avatar-sm">` :
                            `<div class="avatar-circle-sm bg-danger">${s.name.charAt(0)}</div>`
                        }
                        <div>
                            <span class="fw-bold text-dark d-block">${s.name}</span>
                            <span class="text-muted-light"><i class="far fa-id-card me-1"></i>${s.studentData.id}</span>
                        </div>
                    </div>
                </td>
                <td class="text-center pe-4">
                    <span class="badge-status bg-danger bg-opacity-10 text-danger border border-danger fs-6 px-3 py-2 shadow-sm">
                        <i class="fas fa-exclamation-circle me-1"></i> ${s.absences}
                    </span>
                </td>
            `;
            tbody.appendChild(row);
        });
        
        atRiskModal.show();
    }

    // Charts
    function initCharts() {
        Chart.defaults.font.family = "'Inter', sans-serif";
        Chart.defaults.color = '#64748b';
        
        // Attendance Trend
        new Chart(document.getElementById('attendanceTrendChart'), {
            type: 'line',
            data: {
                labels: <?php echo json_encode($trend_labels); ?>,
                datasets: [{
                    label: 'Present/Late %',
                    data: <?php echo json_encode($trend_data); ?>,
                    borderColor: '#4f46e5',
                    backgroundColor: 'rgba(79, 70, 229, 0.1)',
                    borderWidth: 3,
                    pointBackgroundColor: '#ffffff',
                    pointBorderColor: '#4f46e5',
                    pointBorderWidth: 2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    fill: true,
                    tension: 0.4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { 
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        padding: 10,
                        cornerRadius: 8,
                        displayColors: false,
                        callbacks: {
                            label: function(context) { return context.parsed.y + '% Attendance'; }
                        }
                    }
                },
                scales: {
                    y: { 
                        beginAtZero: true, 
                        max: 100, 
                        grid: { color: '#f1f5f9', borderDash: [5, 5] },
                        border: { display: false }
                    },
                    x: { 
                        grid: { display: false },
                        border: { display: false }
                    }
                },
                interaction: {
                    mode: 'index',
                    intersect: false,
                }
            }
        });

        // Subject Rankings
        new Chart(document.getElementById('subjectRankChart'), {
            type: 'bar',
            data: {
                labels: <?php echo json_encode(array_reverse($rank_labels)); ?>,
                datasets: [{
                    data: <?php echo json_encode(array_reverse($rank_data)); ?>,
                    backgroundColor: '#10b981',
                    borderRadius: 6,
                    barThickness: 20
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: { 
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        padding: 10,
                        cornerRadius: 8,
                        displayColors: false,
                        callbacks: {
                            label: function(context) { return context.parsed.x + '% Avg'; }
                        }
                    }
                },
                scales: {
                    x: { 
                        beginAtZero: true, 
                        max: 100, 
                        grid: { color: '#f1f5f9', borderDash: [5, 5] },
                        border: { display: false }
                    },
                    y: { 
                        grid: { display: false },
                        border: { display: false }
                    }
                }
            }
        });

        // Most Visited
        <?php if(!empty($visit_data)): ?>
        const ctx = document.getElementById('mostVisitedChart').getContext('2d');
        const colors = ['#4f46e5', '#10b981', '#f59e0b', '#0ea5e9', '#8b5cf6', '#ec4899'];
        
        new Chart(ctx, {
            type: 'doughnut',
            data: {
                labels: <?php echo json_encode($visit_labels); ?>,
                datasets: [{
                    data: <?php echo json_encode($visit_data); ?>,
                    backgroundColor: colors,
                    borderWidth: 0,
                    hoverOffset: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                plugins: { 
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        padding: 12,
                        cornerRadius: 8
                    }
                }
            }
        });

        // Legend
        const legend = document.getElementById('mostVisitedLegend');
        let legendHtml = '';
        <?php echo json_encode($visit_labels); ?>.forEach((label, i) => {
            legendHtml += `
                <div class="col-6 col-sm-4">
                    <div class="d-flex align-items-center gap-2 bg-light rounded px-2 py-1 shadow-sm">
                        <span class="rounded-circle" style="min-width: 10px; height: 10px; background: ${colors[i]};"></span>
                        <span class="small fw-medium text-truncate text-dark" title="${label}">${label}</span>
                    </div>
                </div>
            `;
        });
        legend.innerHTML = legendHtml;
        <?php endif; ?>
    }

    // Mobile toggle support
    document.getElementById('menu-toggle')?.addEventListener('click', function() {
        const sidebar = document.getElementById('sidebar-wrapper');
        if(sidebar) sidebar.classList.toggle('active');
        
        if(window.innerWidth < 992) {
            let overlay = document.getElementById('sidebar-overlay');
            if(!overlay) {
                overlay = document.createElement('div');
                overlay.id = 'sidebar-overlay';
                overlay.style.cssText = 'position:fixed; top:0; left:0; width:100vw; height:100vh; background:rgba(0,0,0,0.5); z-index:99; display:none;';
                document.body.appendChild(overlay);
                
                overlay.addEventListener('click', () => {
                    sidebar.classList.remove('active');
                    overlay.style.display = 'none';
                });
            }
            overlay.style.display = sidebar.classList.contains('active') ? 'block' : 'none';
        }
    });
</script>

</body>
</html>