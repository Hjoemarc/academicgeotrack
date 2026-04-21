<?php
// teacher_attendance_summary.php
session_start();

// --- CONFIGURATION ---
ini_set('display_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

// --- AUTHENTICATION ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit();
}

// --- DEPENDENCIES ---
require_once 'connection_db.php';
require_once 'phpmailer/PHPMailer/Exception.php';
require_once 'phpmailer/PHPMailer/PHPMailer.php';
require_once 'phpmailer/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// --- AJAX: FETCH STUDENT ATTENDANCE DATES ---
if (isset($_GET['ajax_student_dates'])) {
    header('Content-Type: application/json');
    $sid = intval($_GET['ajax_student_dates']);
    $sub_id = intval($_GET['subject_id']);
    $start = $_GET['start_date'] ?? '1970-01-01';
    $end = $_GET['end_date'] ?? '2099-12-31';

    $stmt = $conn->prepare("
        SELECT attendance_date, status 
        FROM attendance_records 
        WHERE student_id = ? AND subject_id = ? 
        AND attendance_date BETWEEN ? AND ?
        ORDER BY attendance_date DESC
    ");
    $stmt->bind_param("iiss", $sid, $sub_id, $start, $end);
    $stmt->execute();
    $res = $stmt->get_result();
    $dates = [];
    while ($row = $res->fetch_assoc()) {
        $dates[] = $row;
    }
    $stmt->close();
    echo json_encode($dates);
    exit();
}

// --- VARIABLES ---
$teacher_id = $_SESSION['user_id'];
$teacher_name = $_SESSION['full_name'] ?? 'Teacher';

// Flash Message Handling
$swal_title = '';
$swal_text = '';
$swal_icon = '';

if (isset($_SESSION['flash_msg'])) {
    $swal_text = $_SESSION['flash_msg'];
    $swal_icon = $_SESSION['flash_type']; 
    $swal_title = ($swal_icon == 'success') ? 'Success!' : 'Error!';
    unset($_SESSION['flash_msg']);
    unset($_SESSION['flash_type']);
}

// Filters
$selected_subject = $_GET['subject_id'] ?? '';
$selected_year = $_GET['year_id'] ?? '';
$selected_section = $_GET['section_id'] ?? '';
$start_date = $_GET['start_date'] ?? '';
// Default to yesterday to prevent "implicit absence" for today's ongoing classes
$end_date = $_GET['end_date'] ?? date('Y-m-d', strtotime('-1 day')); 
$sort_by = $_GET['sort'] ?? '';       
$sort_order = $_GET['order'] ?? 'desc'; 

// JS Helper Variables
$js_start_date = !empty($start_date) ? $start_date : '1970-01-01';
$js_end_date = !empty($end_date) ? $end_date : date('Y-m-d', strtotime('-1 day'));

// --- UPDATE LIMIT LOGIC ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_limit'])) {
    $new_limit = intval($_POST['new_max_absences']);
    $sub_id = intval($_POST['limit_subject_id']);
    
    if ($new_limit > 0 && $sub_id > 0) {
        $stmt = $conn->prepare("UPDATE subjects SET max_absences = ? WHERE id = ? AND teacher_id = ?");
        $stmt->bind_param("iii", $new_limit, $sub_id, $teacher_id);
        $stmt->execute();
        $stmt->close();
        $_SESSION['flash_msg'] = "Limit updated.";
        $_SESSION['flash_type'] = "success";
    }
    header("Location: teacher_attendance_summary.php?" . http_build_query($_GET));
    exit();
}

// --- EMAIL LOGIC ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_warning_email'])) {
    $recipient_email = $_POST['student_email'];
    $recipient_name = $_POST['student_name'];
    $email_subject = $_POST['email_subject'];
    $email_body_content = $_POST['email_body']; 

    $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'smtp_%' OR setting_key = 'admin_email'");
    $settings = [];
    while($row = $res->fetch_assoc()) { $settings[$row['setting_key']] = $row['setting_value']; }

    $smtp_host = $settings['smtp_host'] ?? 'smtp.gmail.com';
    $smtp_user = $settings['smtp_user'] ?? ''; 
    $smtp_pass = $settings['smtp_pass'] ?? ''; 
    $smtp_port = $settings['smtp_port'] ?? 587;

    $final_html_body = "
    <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e0e0e0; border-radius: 8px; overflow: hidden;'>
        <div style='background-color: #dc3545; padding: 20px; text-align: center; color: white;'>
            <h2 style='margin:0;'>Attendance Notice</h2>
        </div>
        <div style='padding: 30px; background-color: #ffffff; color: #333;'>
            <p>Dear <strong>{$recipient_name}</strong>,</p>
            <div style='background-color: #fff5f5; border-left: 4px solid #dc3545; padding: 15px; margin: 20px 0; border-radius: 4px;'>
                " . nl2br(htmlspecialchars($email_body_content)) . "
            </div>
            <p>Please acknowledge this email or visit the faculty office during consultation hours.</p>
            <br>
            <p style='font-size: 14px; color: #555;'>Sincerely,<br><strong>{$teacher_name}</strong><br>Instructor</p>
        </div>
    </div>";

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = $smtp_port;
        $mail->setFrom($smtp_user, 'AcademicTrack Notification');
        $mail->addAddress($recipient_email, $recipient_name);
        $mail->isHTML(true);
        $mail->Subject = $email_subject;
        $mail->Body    = $final_html_body;
        $mail->send();
        
        $_SESSION['flash_msg'] = "Email sent to $recipient_name.";
        $_SESSION['flash_type'] = "success";
    } catch (Exception $e) {
        $_SESSION['flash_msg'] = "Mailer Error: " . $mail->ErrorInfo;
        $_SESSION['flash_type'] = "error";
    }
    
    header("Location: teacher_attendance_summary.php?" . http_build_query($_GET));
    exit();
}

// --- DATA FETCHING ---

// 1. Get Subjects
$stmt_subjects = $conn->prepare("SELECT id, subject_code, subject_name, max_absences FROM subjects WHERE teacher_id = ? AND status = 'active'");
$stmt_subjects->bind_param("i", $teacher_id);
$stmt_subjects->execute();
$subjects_raw = $stmt_subjects->get_result();
$subjects = [];
$max_absences = 7; 

while ($row = $subjects_raw->fetch_assoc()) {
    $subjects[] = $row;
    if ($selected_subject == $row['id']) $max_absences = $row['max_absences'];
}
$stmt_subjects->close();

// 2. Get Filters
$years = $conn->query("SELECT id, year_name FROM years ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$sections = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name")->fetch_all(MYSQLI_ASSOC);

$student_data = [];
$total_class_days = 0;
$can_show_data = false;
$display_start_lbl = 'N/A'; // Default

// 3. Strict Validation & Processing
if (!empty($selected_subject) && !empty($selected_year) && !empty($selected_section)) {
    $can_show_data = true;

    // --- A. CALCULATE TOTAL MEETINGS ---
    $valid_days = [];
    $official_start_date = null;

    $sched_sql = "SELECT day_of_week, start_date FROM schedules WHERE subject_id = ? AND section_id = ?";
    $stmt_sched = $conn->prepare($sched_sql);
    $stmt_sched->bind_param("ii", $selected_subject, $selected_section);
    $stmt_sched->execute();
    $res_sched = $stmt_sched->get_result();
    
    while ($row = $res_sched->fetch_assoc()) {
        $valid_days[] = strtolower($row['day_of_week']);
        if (!empty($row['start_date'])) {
            if ($official_start_date === null || $row['start_date'] < $official_start_date) {
                $official_start_date = $row['start_date'];
            }
        }
    }
    $stmt_sched->close();

    // Format the start date for display
    if ($official_start_date) {
        $display_start_lbl = date('M d, Y', strtotime($official_start_date));
    }

    $suspensions = [];
    $sus_sql = "SELECT override_date FROM schedule_overrides 
                WHERE subject_id = ? 
                AND (section_id = ? OR section_id = 0) 
                AND start_time = '00:00:00' AND end_time = '00:00:00'";
    $stmt_sus = $conn->prepare($sus_sql);
    $stmt_sus->bind_param("ii", $selected_subject, $selected_section);
    $stmt_sus->execute();
    $res_sus = $stmt_sus->get_result();
    while ($s_row = $res_sus->fetch_assoc()) {
        $suspensions[] = $s_row['override_date'];
    }
    $stmt_sus->close();

    $calc_start = !empty($start_date) ? $start_date : ($official_start_date ?? date('Y-m-d'));
    $calc_end   = !empty($end_date) ? $end_date : date('Y-m-d', strtotime('-1 day'));

    if (!empty($valid_days) && $calc_start <= $calc_end) {
        $current_ptr = strtotime($calc_start);
        $end_ptr = strtotime($calc_end);
        
        $real_today = strtotime(date('Y-m-d'));

        while ($current_ptr <= $end_ptr) {
            if ($current_ptr > $real_today) {
                break;
            }

            $day_name = strtolower(date('l', $current_ptr)); 
            $date_str = date('Y-m-d', $current_ptr);

            if (in_array($day_name, $valid_days)) {
                if (!in_array($date_str, $suspensions)) {
                    $total_class_days++;
                }
            }
            $current_ptr = strtotime('+1 day', $current_ptr);
        }
    }

    // --- B. FETCH STUDENTS ---
    $sql = "
        SELECT 
            s.id, s.student_id AS school_id, s.full_name, s.email, s.gender,
            u.profile_pic,
            y.year_name, sec.section_name,
            COUNT(CASE WHEN ar.status = 'Present' AND (ar.attendance_date BETWEEN ? AND ?) THEN 1 END) as count_present,
            COUNT(CASE WHEN ar.status = 'Absent' AND (ar.attendance_date BETWEEN ? AND ?) THEN 1 END) as count_absent,
            COUNT(CASE WHEN ar.status = 'Late' AND (ar.attendance_date BETWEEN ? AND ?) THEN 1 END) as count_late,
            COUNT(CASE WHEN ar.status = 'Excused' AND (ar.attendance_date BETWEEN ? AND ?) THEN 1 END) as count_excused
        FROM students s
        JOIN users u ON s.user_id = u.id
        JOIN enrollments e ON s.id = e.student_id
        LEFT JOIN years y ON s.year_id = y.id
        LEFT JOIN sections sec ON s.section_id = sec.id
        LEFT JOIN attendance_records ar ON s.id = ar.student_id AND ar.subject_id = ?
        WHERE e.subject_id = ? AND e.status = 'Enrolled'
        AND s.year_id = ? 
        AND s.section_id = ?
    ";

    $sql_start = !empty($start_date) ? $start_date : '1970-01-01';
    $sql_end   = !empty($end_date) ? $end_date : '2099-12-31';

    $types = "ssssssssiiii"; 
    $params = [
        $sql_start, $sql_end, 
        $sql_start, $sql_end, 
        $sql_start, $sql_end, 
        $sql_start, $sql_end,
        $selected_subject, $selected_subject,
        $selected_year, $selected_section
    ];

    $sql .= " GROUP BY s.id ORDER BY s.gender ASC, s.full_name ASC";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();

    while ($row = $res->fetch_assoc()) {
        $penalty = floor($row['count_late'] / 3);
        $row['late_penalty'] = $penalty;
        
        $attended_credits = $row['count_present'] + $row['count_late'] + $row['count_excused'];
        $row['actual_present'] = $attended_credits;

        $implicit_absent = max(0, $total_class_days - $attended_credits - $row['count_absent']);
        $row['effective_absent'] = $row['count_absent'] + $implicit_absent + $penalty;

        $row['remaining_allowance'] = $max_absences - $row['effective_absent'];

        $risk = 'Good';
        if ($row['effective_absent'] >= $max_absences) {
            $risk = 'Dropped';
        } elseif ($row['effective_absent'] >= ($max_absences - 2)) {
            $risk = 'Warning';
        }
        $row['risk_level'] = $risk;
        
        if (empty($row['profile_pic'])) {
            $row['profile_pic'] = 'https://ui-avatars.com/api/?name=' . urlencode($row['full_name']) . '&background=random&color=fff&size=128';
        }
        $student_data[] = $row;
    }
    $stmt->close();

    // --- SORTING ---
    if ($sort_by === 'absences') {
        usort($student_data, function($a, $b) use ($sort_order) {
            $valA = $a['effective_absent'];
            $valB = $b['effective_absent'];
            if ($valA == $valB) return strcasecmp($a['full_name'], $b['full_name']);
            return ($sort_order === 'desc') ? ($valB <=> $valA) : ($valA <=> $valB);
        });
    } elseif ($sort_by === 'remaining') {
        usort($student_data, function($a, $b) use ($sort_order) {
            $valA = $a['remaining_allowance'];
            $valB = $b['remaining_allowance'];
            if ($valA == $valB) return strcasecmp($a['full_name'], $b['full_name']);
            return ($sort_order === 'desc') ? ($valB <=> $valA) : ($valA <=> $valB);
        });
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Attendance Summary</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <style>
        :root {
            --primary-color: #4f46e5;
            --text-main: #1e293b;
            --text-light: #64748b;
            --card-border: #e2e8f0;
            --bg-color: #f1f5f9;
        }
        body { background-color: var(--bg-color); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); }
        
        #wrapper { display: flex; width: 100%; overflow-x: hidden; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: all 0.3s; min-height: 100vh; }
        @media (max-width: 991.98px) { #page-content-wrapper { margin-left: 0; } }

        .glass-card {
            background: white; border: 1px solid var(--card-border);
            border-radius: 16px; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.02);
            margin-bottom: 24px;
        }
        .filter-section { padding: 1.5rem; background: #fff; border-radius: 16px; }

        .table-custom th {
            background-color: #f8fafc; color: var(--text-light);
            font-weight: 700; font-size: 0.75rem; text-transform: uppercase;
            padding: 16px; border-bottom: 1px solid var(--card-border);
        }
        .table-custom td {
            padding: 14px 16px; vertical-align: middle; background: white;
            border-bottom: 1px solid #f1f5f9; font-size: 0.9rem;
        }
        .table-custom tbody tr:hover td { background-color: #f8fafc; cursor: pointer; }

        .avatar-md { width: 42px; height: 42px; object-fit: cover; border-radius: 50%; border: 2px solid #e2e8f0; }
        .avatar-xl { 
            width: 100px; height: 100px; object-fit: cover; border-radius: 50%; 
            border: 4px solid rgba(255,255,255,0.4); box-shadow: 0 8px 15px rgba(0,0,0,0.1); 
            background: #fff;
        }

        .status-badge { padding: 5px 12px; border-radius: 50px; font-size: 0.7rem; font-weight: 700; display: inline-flex; align-items: center; gap: 5px; text-transform: uppercase; }
        .bg-status-good { background-color: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
        .bg-status-warn { background-color: #ffedd5; color: #c2410c; border: 1px solid #fed7aa; }
        .bg-status-drop { background-color: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
        .bg-status-info { background-color: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }

        .modal-content { border: none; border-radius: 20px; overflow: hidden; }
        .modal-header-profile { background: linear-gradient(135deg, #4f46e5, #3730a3); padding: 2rem; color: white; border-bottom: 0;}
        .modal-stat-box { 
            background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; 
            padding: 15px; text-align: center; height: 100%; box-shadow: 0 2px 4px rgba(0,0,0,0.02);
        }
        .stat-value { font-size: 1.5rem; font-weight: 800; line-height: 1; margin-bottom: 4px; }
        .stat-label { font-size: 0.7rem; text-transform: uppercase; color: #64748b; font-weight: 700; }
        .progress-slim { height: 6px; border-radius: 10px; background-color: #e2e8f0; margin-top: 6px; }
        .sortable-header { cursor: pointer; transition: background 0.2s; }
        .sortable-header:hover { background-color: #f1f5f9 !important; }
        .btn-edit-limit { padding: 0px 5px; font-size: 0.7rem; color: #64748b; cursor: pointer; }
        .btn-edit-limit:hover { color: #4f46e5; }
        
        /* Modal Tabs Styling */
        .nav-tabs .nav-link { border-bottom: 2px solid transparent !important; color: #64748b; padding: 14px 15px; font-size: 0.9rem;}
        .nav-tabs .nav-link.active { color: var(--primary-color) !important; border-bottom: 2px solid var(--primary-color) !important; background: white !important;}
        .nav-tabs .nav-link:hover { color: var(--primary-color); }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'sidebar.php'; ?>

    <div id="page-content-wrapper">
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                <div>
                    <h4 class="m-0 fw-bold text-dark">Attendance Summary</h4>
                    <small class="text-muted d-none d-md-block">Risk analysis & Schedule tracking</small>
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block">
                        <div class="fw-bold text-dark small"><?php echo htmlspecialchars($teacher_name); ?></div>
                        <div class="text-muted" style="font-size:0.7rem;">Instructor</div>
                    </div>
                    <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 42px; height: 42px;">
                        <?php echo strtoupper(substr($teacher_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="glass-card">
                <form method="GET" class="filter-section">
                    <input type="hidden" name="sort" value="<?php echo htmlspecialchars($sort_by); ?>">
                    <input type="hidden" name="order" value="<?php echo htmlspecialchars($sort_order); ?>">

                    <div class="row g-3 align-items-end">
                        <div class="col-lg-4 col-md-6">
                            <label class="form-label text-muted fw-bold small">SELECT SUBJECT</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0"><i class="fas fa-book"></i></span>
                                <select name="subject_id" class="form-select border-start-0 fw-bold" onchange="this.form.submit()">
                                    <?php foreach ($subjects as $s): ?>
                                        <option value="<?php echo $s['id']; ?>" <?php echo $selected_subject == $s['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($s['subject_code'] . ' - ' . $s['subject_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-lg-2 col-md-3">
                            <label class="form-label text-muted fw-bold small">YEAR</label>
                            <select name="year_id" class="form-select" onchange="this.form.submit()" required>
                                <option value="" disabled <?php echo empty($selected_year) ? 'selected' : ''; ?>>Select Year...</option>
                                <?php foreach ($years as $y): ?>
                                    <option value="<?php echo $y['id']; ?>" <?php echo $selected_year == $y['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($y['year_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-lg-2 col-md-3">
                            <label class="form-label text-muted fw-bold small">SECTION</label>
                            <select name="section_id" class="form-select" onchange="this.form.submit()" required>
                                <option value="" disabled <?php echo empty($selected_section) ? 'selected' : ''; ?>>Select Section...</option>
                                <?php foreach ($sections as $sec): ?>
                                    <option value="<?php echo $sec['id']; ?>" <?php echo $selected_section == $sec['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($sec['section_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-lg-4 col-md-12">
                            <label class="form-label text-muted fw-bold small">DATE RANGE</label>
                            <div class="input-group">
                                <input type="date" name="start_date" class="form-control" value="<?php echo $start_date; ?>" onchange="this.form.submit()">
                                <span class="input-group-text bg-white border-start-0 border-end-0 text-muted">to</span>
                                <input type="date" name="end_date" class="form-control" value="<?php echo $_GET['end_date'] ?? date('Y-m-d', strtotime('-1 day')); ?>" onchange="this.form.submit()">
                            </div>
                        </div>
                    </div>
                </form>
            </div>

            <?php if ($can_show_data): ?>
                
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                    <div class="col-md-4 mb-2">
                        <div class="input-group shadow-sm">
                            <span class="input-group-text bg-white border-end-0"><i class="fas fa-search text-muted"></i></span>
                            <input type="text" id="liveSearch" class="form-control border-start-0 ps-0" placeholder="Filter student list...">
                        </div>
                    </div>
                    <div class="d-flex gap-2 align-items-center">
                        <span class="badge bg-white text-dark border px-4 py-2 rounded-pill shadow-sm fs-6 d-flex align-items-center">
                            <i class="fas fa-calendar-alt text-primary me-2"></i>
                            Total Meetings: <strong><?php echo $total_class_days; ?></strong>
                            <span class="text-muted ms-2 small border-start ps-2" title="Class Schedule Start Date">
                                Start: <strong><?php echo $display_start_lbl; ?></strong>
                            </span>
                        </span>
                        
                        <span class="badge bg-white text-dark border px-4 py-2 rounded-pill shadow-sm fs-6 position-relative">
                            <i class="fas fa-ban text-danger me-2"></i>Max Absences: <strong id="displayMaxAbs"><?php echo $max_absences; ?></strong>
                            <a href="#" class="btn-edit-limit ms-2" data-bs-toggle="modal" data-bs-target="#editLimitModal">
                                <i class="fas fa-pencil-alt"></i>
                            </a>
                        </span>
                    </div>
                </div>

                <div class="glass-card p-0 overflow-hidden">
                    <div class="table-responsive">
                        <table class="table table-custom mb-0" id="attendanceTable">
                            <thead>
                                <tr>
                                    <th style="width: 70px;"></th>
                                    <th>Student Details</th>
                                    
                                    <?php 
                                        $new_order_rem = ($sort_by === 'remaining' && $sort_order === 'asc') ? 'desc' : 'asc';
                                        $url_rem = '?' . http_build_query(array_merge($_GET, ['sort' => 'remaining', 'order' => $new_order_rem]));
                                        $icon_rem = ($sort_by === 'remaining') ? ($sort_order === 'asc' ? '<i class="fas fa-sort-up"></i>' : '<i class="fas fa-sort-down"></i>') : '<i class="fas fa-sort text-muted opacity-25"></i>';
                                    ?>
                                    <th class="text-center sortable-header" onclick="window.location.href='<?php echo $url_rem; ?>'" style="width: 150px;">
                                        Remaining Allowed <?php echo $icon_rem; ?>
                                    </th>

                                    <th class="text-center text-success">Present</th>
                                    
                                    <th class="text-center text-info">Excused</th>
                                    
                                    <th class="text-center text-warning">Late <small>(3=1)</small></th>
                                    <th class="text-center bg-light border-start text-muted">Raw Abs</th>
                                    
                                    <?php 
                                        $new_order = ($sort_by === 'absences' && $sort_order === 'desc') ? 'asc' : 'desc';
                                        $url_abs = '?' . http_build_query(array_merge($_GET, ['sort' => 'absences', 'order' => $new_order]));
                                        $icon_abs = ($sort_by === 'absences') ? ($sort_order === 'desc' ? '<i class="fas fa-sort-down"></i>' : '<i class="fas fa-sort-up"></i>') : '<i class="fas fa-sort text-muted opacity-25"></i>';
                                    ?>
                                    <th class="text-center bg-light border-end text-danger fw-bold sortable-header" 
                                        onclick="window.location.href='<?php echo $url_abs; ?>'"
                                        title="Click to sort by Absences">
                                        Total Abs <?php echo $icon_abs; ?>
                                    </th>

                                    <th class="text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($student_data) > 0): ?>
                                    <?php foreach ($student_data as $row): 
                                        $encoded_student = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
                                        $is_critical = $row['risk_level'] === 'Dropped';
                                        
                                        $remaining = $row['remaining_allowance'];
                                        $allowance_pct = ($max_absences > 0) ? max(0, min(100, ($remaining / $max_absences) * 100)) : 0;
                                        
                                        if ($remaining <= 0) { $bar_color = 'bg-danger'; }
                                        elseif ($remaining <= 2) { $bar_color = 'bg-warning'; }
                                        else { $bar_color = 'bg-success'; }
                                    ?>
                                    <tr onclick="openStudentModal(<?php echo $encoded_student; ?>)">
                                        <td class="text-center ps-4">
                                            <img src="<?php echo htmlspecialchars($row['profile_pic']); ?>" 
                                                 class="avatar-md shadow-sm"
                                                 onerror="this.onerror=null;this.src='https://ui-avatars.com/api/?name=<?php echo urlencode($row['full_name']); ?>&background=random&color=fff';">
                                        </td>
                                        <td>
                                            <div class="fw-bold text-dark fs-6"><?php echo htmlspecialchars($row['full_name']); ?></div>
                                            <div class="text-muted small">
                                                <?php echo htmlspecialchars($row['school_id']); ?> 
                                                <span class="text-light-gray mx-1">|</span> 
                                                <?php echo htmlspecialchars($row['year_name'] . ' - ' . $row['section_name']); ?>
                                            </div>
                                        </td>
                                        
                                        <td class="text-center">
                                            <div class="fw-bold fs-6 <?php echo ($remaining < 0) ? 'text-danger' : 'text-dark'; ?>">
                                                <?php echo $remaining; ?> <span class="text-muted fw-normal">/ <?php echo $max_absences; ?></span>
                                            </div>
                                            <div class="progress progress-slim">
                                                <div class="progress-bar <?php echo $bar_color; ?>" role="progressbar" style="width: <?php echo $allowance_pct; ?>%"></div>
                                            </div>
                                        </td>

                                        <td class="text-center fw-bold text-success"><?php echo $row['count_present']; ?></td>
                                        
                                        <td class="text-center fw-bold text-info"><?php echo $row['count_excused']; ?></td>
                                        
                                        <td class="text-center">
                                            <span class="fw-bold text-warning"><?php echo $row['count_late']; ?></span>
                                            <?php if ($row['late_penalty'] > 0): ?>
                                                <div style="font-size:0.65rem; color:#d97706;">+<?php echo $row['late_penalty']; ?> Penalty</div>
                                            <?php endif; ?>
                                        </td>
                                        
                                        <td class="text-center bg-light border-start text-muted"><?php echo $row['count_absent']; ?></td>
                                        
                                        <td class="text-center bg-light border-end">
                                            <span class="fw-bolder fs-5 <?php echo $is_critical ? 'text-danger' : 'text-dark'; ?>">
                                                <?php echo $row['effective_absent']; ?>
                                            </span>
                                        </td>
                                        
                                        <td class="text-center">
                                            <?php if ($is_critical): ?>
                                                <span class="status-badge bg-status-drop"><i class="fas fa-ban"></i> DROPPED</span>
                                            <?php elseif ($row['risk_level'] === 'Warning'): ?>
                                                <span class="status-badge bg-status-warn"><i class="fas fa-exclamation-triangle"></i> WARNING</span>
                                            <?php else: ?>
                                                <span class="status-badge bg-status-good"><i class="fas fa-check-circle"></i> GOOD</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="9" class="text-center py-5 text-muted">No records found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php else: ?>
                <div class="glass-card text-center py-5">
                    <i class="fas fa-chalkboard-teacher fa-3x mb-3 text-light-gray"></i>
                    <h5 class="text-muted">Please select a Year and Section to load attendance data.</h5>
                    <p class="small text-muted">This ensures accurate calculations for specific schedules.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="editLimitModal" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h6 class="modal-title fw-bold">Set Allowed Absences</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="limit_subject_id" value="<?php echo $selected_subject; ?>">
                    <div class="form-group">
                        <label class="small text-muted mb-1">Max Absences Allowed</label>
                        <input type="number" name="new_max_absences" class="form-control fw-bold text-center fs-4" value="<?php echo $max_absences; ?>" min="1" max="50" required>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="update_limit" class="btn btn-sm btn-primary">Save Limit</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="studentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-profile">
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
                <div class="d-flex align-items-center">
                    <div class="me-4">
                        <img src="" id="modalImg" class="avatar-xl" onerror="this.onerror=null;this.src='https://ui-avatars.com/api/?name=Student&background=random&color=fff';">
                    </div>
                    <div>
                        <h4 class="mb-1 fw-bold text-white" id="modalName">Student Name</h4>
                        <div class="text-white-50 small mb-2" id="modalDetails">Details</div>
                        <div id="modalStatusBadge"></div>
                    </div>
                </div>
            </div>
            
            <div class="modal-body p-0">
                <ul class="nav nav-tabs nav-fill bg-light border-bottom-0" id="studentModalTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active border-0 text-dark fw-bold rounded-0" id="overview-tab" data-bs-toggle="tab" data-bs-target="#overview" type="button" role="tab" style="background: transparent;">Overview</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link border-0 text-muted fw-bold rounded-0" id="dates-tab" data-bs-toggle="tab" data-bs-target="#dates" type="button" role="tab" style="background: transparent;">Attendance Log</button>
                    </li>
                </ul>
                
                <div class="tab-content p-4" id="studentModalTabsContent">
                    <div class="tab-pane fade show active" id="overview" role="tabpanel">
                        <div class="row g-3 mb-4">
                            <div class="col-4">
                                <div class="modal-stat-box">
                                    <div class="stat-value text-primary" id="modalRemaining">0</div>
                                    <div class="stat-label">Remaining</div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="modal-stat-box">
                                    <div class="stat-value text-success" id="modalPresent">0</div>
                                    <div class="stat-label">Actual Present</div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="modal-stat-box" style="border-color: #fecaca; background: #fff5f5;">
                                    <div class="stat-value text-danger" id="modalAbsent">0</div>
                                    <div class="stat-label">Total Abs</div>
                                </div>
                            </div>
                        </div>

                        <div class="bg-light p-3 rounded mb-4 border">
                            <div class="d-flex justify-content-between mb-2">
                                <span class="text-muted small fw-bold">TOTAL SCHEDULED MEETINGS</span>
                                <span class="fw-bold text-dark"><?php echo $total_class_days; ?></span>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span class="text-muted small fw-bold">RAW ABSENCES (MISSED/NO RECORD)</span>
                                <span class="fw-bold text-secondary" id="modalRawAbs">0</span>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span class="text-muted small fw-bold">EXCUSED DAYS</span>
                                <span class="fw-bold text-info" id="modalExcused">0</span>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span class="text-muted small fw-bold">ABSENT PENALTY (FROM LATES)</span>
                                <span class="text-danger fw-bold" id="modalPenalty">0</span>
                            </div>
                            <div class="border-top my-2"></div>
                            <div class="d-flex justify-content-between">
                                <span class="text-muted small fw-bold">EMAIL</span>
                                <span class="text-dark small text-truncate" style="max-width: 200px;" id="modalEmail"></span>
                            </div>
                        </div>

                        <button type="button" class="btn btn-danger btn-action shadow-sm w-100" id="btnComposeEmail">
                            <i class="fas fa-envelope"></i> Send Warning Email
                        </button>
                    </div>

                    <div class="tab-pane fade" id="dates" role="tabpanel">
                        <p class="text-muted small text-center mb-3"><i class="fas fa-info-circle me-1"></i>Showing explicit records only. Missing days counted implicitly are not listed.</p>
                        
                        <div id="attendanceDatesLoader" class="text-center py-4 text-muted">
                            <i class="fas fa-spinner fa-spin fa-2x mb-2"></i><br>Loading records...
                        </div>
                        
                        <div id="attendanceDatesContainer" style="display:none; max-height: 300px; overflow-y: auto; padding-right: 5px;">
                            <ul class="list-group list-group-flush" id="attendanceDatesList">
                                </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="emailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold"><i class="fas fa-paper-plane me-2"></i>Compose Email</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <div class="modal-body p-4">
                    <input type="hidden" name="student_email" id="emailRecipientAddr">
                    <input type="hidden" name="student_name" id="emailRecipientName">
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">RECIPIENT</label>
                        <input type="text" class="form-control bg-light fw-bold" id="emailDisplay" readonly>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">SUBJECT</label>
                        <input type="text" name="email_subject" class="form-control" value="Urgent: Attendance Notice">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">MESSAGE</label>
                        <textarea name="email_body" id="emailBody" class="form-control" rows="6" required></textarea>
                        <div class="form-text small">This message will be sent using the official system template.</div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="send_warning_email" class="btn btn-danger px-4 fw-bold">Send Now</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    document.getElementById("menu-toggle").onclick = function(e) {
        e.preventDefault();
        document.getElementById("wrapper").classList.toggle("toggled");
    };

    <?php if (!empty($swal_text)): ?>
        Swal.fire({
            icon: '<?php echo $swal_icon; ?>',
            title: '<?php echo $swal_title; ?>',
            text: '<?php echo addslashes($swal_text); ?>',
            confirmButtonColor: '#4f46e5'
        });
    <?php endif; ?>

    const searchInput = document.getElementById('liveSearch');
    if(searchInput) {
        searchInput.addEventListener('keyup', function() {
            const value = this.value.toLowerCase();
            const rows = document.querySelectorAll('#attendanceTable tbody tr');
            rows.forEach(row => {
                const text = row.textContent.toLowerCase();
                row.style.display = text.includes(value) ? '' : 'none';
            });
        });
    }

    let currentStudent = null;
    const totalMeetings = <?php echo $total_class_days; ?>;
    const maxAbsences = <?php echo $max_absences; ?>;
    
    const filterSubjectId = <?php echo intval($selected_subject); ?>;
    const filterStartDate = "<?php echo $js_start_date; ?>";
    const filterEndDate = "<?php echo $js_end_date; ?>";

    function openStudentModal(student) {
        currentStudent = student;
        
        // Reset tabs to Overview
        const overviewTabBtn = document.querySelector('#studentModalTabs button[data-bs-target="#overview"]');
        if (overviewTabBtn) {
            bootstrap.Tab.getOrCreateInstance(overviewTabBtn).show();
        }
        
        document.getElementById('modalImg').src = student.profile_pic;
        document.getElementById('modalName').textContent = student.full_name;
        document.getElementById('modalDetails').textContent = `${student.gender} • ${student.year_name} • ${student.section_name}`;
        document.getElementById('modalEmail').textContent = student.email;
        
        document.getElementById('modalRemaining').textContent = student.remaining_allowance + "/" + maxAbsences;
        document.getElementById('modalPresent').textContent = student.actual_present;
        document.getElementById('modalAbsent').textContent = student.effective_absent;
        
        let rawAbs = student.effective_absent - student.late_penalty;
        if(rawAbs < 0) rawAbs = 0;
        document.getElementById('modalRawAbs').textContent = rawAbs;
        
        document.getElementById('modalPenalty').textContent = student.late_penalty;
        document.getElementById('modalExcused').textContent = student.count_excused;

        const badgeDiv = document.getElementById('modalStatusBadge');
        if (student.risk_level === 'Dropped') {
            badgeDiv.innerHTML = '<span class="status-badge bg-status-drop px-3 py-1 text-white border-0">DROPPED / CRITICAL</span>';
        } else if (student.risk_level === 'Warning') {
            badgeDiv.innerHTML = '<span class="status-badge bg-status-warn px-3 py-1">WARNING</span>';
        } else {
            badgeDiv.innerHTML = '<span class="status-badge bg-status-good px-3 py-1">GOOD STANDING</span>';
        }

        // Fetch dates logic
        document.getElementById('attendanceDatesLoader').style.display = 'block';
        document.getElementById('attendanceDatesContainer').style.display = 'none';
        const list = document.getElementById('attendanceDatesList');
        list.innerHTML = '';

        fetch(`?ajax_student_dates=${student.id}&subject_id=${filterSubjectId}&start_date=${filterStartDate}&end_date=${filterEndDate}`)
            .then(res => res.json())
            .then(data => {
                document.getElementById('attendanceDatesLoader').style.display = 'none';
                document.getElementById('attendanceDatesContainer').style.display = 'block';

                if(data.length === 0) {
                    list.innerHTML = '<li class="list-group-item text-center text-muted py-4">No explicit attendance records found for this date range.</li>';
                    return;
                }

                data.forEach(record => {
                    let badgeClass = '';
                    let icon = '';
                    if(record.status === 'Present') { badgeClass = 'bg-status-good'; icon = 'fa-check-circle'; }
                    else if(record.status === 'Absent') { badgeClass = 'bg-status-drop'; icon = 'fa-times-circle'; }
                    else if(record.status === 'Late') { badgeClass = 'bg-status-warn'; icon = 'fa-clock'; }
                    else if(record.status === 'Excused') { badgeClass = 'bg-status-info'; icon = 'fa-envelope-open-text'; }

                    const dateObj = new Date(record.attendance_date);
                    const dateStr = dateObj.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });

                    list.innerHTML += `
                        <li class="list-group-item d-flex justify-content-between align-items-center px-2 py-3 border-bottom">
                            <span class="fw-bold text-dark"><i class="fas fa-calendar-day text-muted me-2"></i> ${dateStr}</span>
                            <span class="status-badge ${badgeClass}"><i class="fas ${icon}"></i> ${record.status}</span>
                        </li>
                    `;
                });
            })
            .catch(err => {
                document.getElementById('attendanceDatesLoader').innerHTML = '<span class="text-danger d-block mt-3">Error loading records.</span>';
                console.error(err);
            });

        new bootstrap.Modal(document.getElementById('studentModal')).show();
    }

    document.getElementById('btnComposeEmail').addEventListener('click', function() {
        if(!currentStudent) return;

        document.getElementById('emailRecipientAddr').value = currentStudent.email;
        document.getElementById('emailRecipientName').value = currentStudent.full_name;
        document.getElementById('emailDisplay').value = currentStudent.full_name;

        let msg = `This is a formal notification regarding your attendance in my class.\n\n`;
        msg += `Current Attendance Status:\n`;
        msg += `- Remaining Allowable Absences: ${currentStudent.remaining_allowance} / ${maxAbsences}\n`;
        msg += `- Total Computed Absences: ${currentStudent.effective_absent}\n`;
        msg += `- Total Lates: ${currentStudent.count_late} (Note: 3 Lates = 1 Absent)\n\n`;

        if(currentStudent.effective_absent >= maxAbsences) {
            msg += `CRITICAL NOTICE: You have reached or exceeded the maximum allowed absences (${maxAbsences}). You are currently in DROPPED status. Please report to my office immediately.`;
        } else {
            msg += `WARNING: You have only ${currentStudent.remaining_allowance} allowable absence(s) remaining before being dropped. Please ensure regular attendance moving forward.`;
        }

        document.getElementById('emailBody').value = msg;

        bootstrap.Modal.getInstance(document.getElementById('studentModal')).hide();
        new bootstrap.Modal(document.getElementById('emailModal')).show();
    });
</script>
</body>
</html>