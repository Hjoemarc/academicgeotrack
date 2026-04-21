<?php
// student_attendance_history.php
session_start();

// --- CONFIGURATION & ERROR HANDLING ---
ini_set('display_errors', 1);
error_reporting(E_ALL);

// --- 1. SET MANILA TIMEZONE (CRITICAL) ---
date_default_timezone_set('Asia/Manila');

// --- AUTHENTICATION CHECK ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit();
}

// --- DATABASE CONNECTION ---
if (!file_exists('connection_db.php')) {
    die("FATAL ERROR: connection_db.php not found.");
}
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

// --- 2. SYNC DB TIMEZONE ---
if (isset($conn) && $conn instanceof mysqli) {
    $conn->query("SET time_zone = '+08:00'");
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

// --- INITIALIZE VARIABLES ---
$student_user_id = $_SESSION['user_id'];
$student_name = $_SESSION['full_name'] ?? 'Student';

// --- FETCH STUDENT DETAILS ---
$stmt_student = $conn->prepare("SELECT s.id, u.profile_pic FROM students s JOIN users u ON s.user_id = u.id WHERE s.user_id = ?");
$stmt_student->bind_param("i", $student_user_id);
$stmt_student->execute();
$res_student = $stmt_student->get_result();
$student_info = $res_student->fetch_assoc();

if (!$student_info) {
    die("Student record not found. Please contact support.");
}

$current_student_id = $student_info['id'];
$profile_pic = $student_info['profile_pic'] ?? '';
$stmt_student->close();

// --- FETCH ENROLLED SUBJECTS (FIXED) ---
$stmt_subs = $conn->prepare("
    SELECT s.id, s.subject_name, s.subject_code 
    FROM subjects s 
    JOIN enrollments e ON s.id = e.subject_id 
    WHERE e.student_id = ? AND e.status = 'Enrolled'
    ORDER BY s.subject_code ASC
");
$stmt_subs->bind_param("i", $current_student_id);
$stmt_subs->execute();
$res_subs = $stmt_subs->get_result();
$subjects = [];
while ($row = $res_subs->fetch_assoc()) {
    $subjects[] = $row;
}
$stmt_subs->close();

// --- FILTER LOGIC ---
$subject_filter = $_GET['subject_filter'] ?? 'All';
$status_filter = $_GET['status_filter'] ?? 'All';
$start_date = $_GET['start_date'] ?? '';
$end_date = $_GET['end_date'] ?? '';

// --- AUDIT TRAIL LOGGING FOR PAGE VIEW & FILTERS ---
$filter_log_parts = [];
if ($subject_filter !== 'All') {
    $filter_subj_name = "ID " . $subject_filter;
    foreach ($subjects as $s) {
        if ((string)$s['id'] === (string)$subject_filter) {
            $filter_subj_name = $s['subject_code'] . ' - ' . $s['subject_name'];
            break;
        }
    }
    $filter_log_parts[] = "Subject: '{$filter_subj_name}'";
}
if ($status_filter !== 'All') {
    $filter_log_parts[] = "Status: '{$status_filter}'";
}
if (!empty($start_date)) {
    $filter_log_parts[] = "Start Date: '{$start_date}'";
}
if (!empty($end_date)) {
    $filter_log_parts[] = "End Date: '{$end_date}'";
}

if (!empty($filter_log_parts)) {
    $filter_str = implode(', ', $filter_log_parts);
    log_audit_action($conn, $student_user_id, 'view_attendance_history', "Viewed attendance history filtered by {$filter_str}");
} else {
    log_audit_action($conn, $student_user_id, 'view_attendance_history', "Viewed their main Attendance History page");
}
// ---------------------------------------------------

// --- FETCH ATTENDANCE RECORDS ---
$sql = "
    SELECT ar.*, s.subject_name, s.subject_code 
    FROM attendance_records ar 
    JOIN subjects s ON ar.subject_id = s.id 
    WHERE ar.student_id = ?
";

$types = "i";
$params = [$current_student_id];

if ($subject_filter !== 'All') {
    $sql .= " AND ar.subject_id = ?";
    $types .= "i";
    $params[] = $subject_filter;
}

if ($status_filter !== 'All') {
    $sql .= " AND ar.status = ?";
    $types .= "s";
    $params[] = $status_filter;
}

if (!empty($start_date)) {
    $sql .= " AND ar.attendance_date >= ?";
    $types .= "s";
    $params[] = $start_date;
}

if (!empty($end_date)) {
    $sql .= " AND ar.attendance_date <= ?";
    $types .= "s";
    $params[] = $end_date;
}

$sql .= " ORDER BY ar.attendance_date DESC, ar.recorded_at DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
$attendance_records = [];
while ($row = $result->fetch_assoc()) {
    $attendance_records[] = $row;
}
$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Attendance History - Student Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary-color: <?php echo $branding['primary_color']; ?>;
            --primary-light: <?php echo $branding['primary_color']; ?>20;
            --primary-hover: <?php echo $branding['primary_color']; ?>dd;
            --bg-gradient-start: <?php echo $branding['bg_gradient_start']; ?>;
            --bg-gradient-end: <?php echo $branding['bg_gradient_end']; ?>;
            
            --bg-body: #f8fafc;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
            --card-shadow-hover: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            --glass-bg: rgba(255, 255, 255, 0.95);
            
            /* Status Colors */
            --present-bg: #dcfce7;
            --present-color: #16a34a;
            --present-border: rgba(22, 163, 74, 0.2);
            
            --late-bg: #fef9c3;
            --late-color: #ca8a04;
            --late-border: rgba(202, 138, 4, 0.2);
            
            --absent-bg: #fee2e2;
            --absent-color: #ef4444;
            --absent-border: rgba(239, 68, 68, 0.2);
            
            --excused-bg: #dbeafe;
            --excused-color: #2563eb;
            --excused-border: rgba(37, 99, 235, 0.2);
        }

        body { 
            background-color: var(--bg-body); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: var(--text-main); 
            overflow-x: hidden; 
        }

        /* --- LAYOUT (No scaling changes) --- */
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

        /* --- PREMIUM NAVBAR --- */
        .navbar-premium {
            background: var(--glass-bg);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(0,0,0,0.03);
            position: sticky; 
            top: 0; 
            z-index: 1000;
            padding: 0.75rem 1.5rem;
        }
        
        .navbar-avatar-img {
            width: 40px; height: 40px; border-radius: 50%; object-fit: cover;
            border: 2px solid white; box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        .navbar-avatar-fallback {
            width: 40px; height: 40px; border-radius: 50%; 
            background: linear-gradient(135deg, var(--bg-gradient-start) 0%, var(--bg-gradient-end) 100%);
            color: white; font-weight: 700; display: flex; align-items: center; justify-content: center;
            border: 2px solid white; box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            font-size: 1rem;
        }

        /* --- PREMIUM SEARCH & FILTERS (Same scale) --- */
        .search-wrapper {
            position: relative;
            width: 260px;
        }
        .search-input {
            width: 100%;
            padding: 0.6rem 1rem 0.6rem 2.5rem;
            border: 1.5px solid #e2e8f0;
            border-radius: 12px;
            font-size: 0.9rem;
            background: white;
            transition: all 0.2s;
        }
        .search-input:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px var(--primary-light);
            outline: none;
        }
        .search-icon {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            font-size: 0.9rem;
            pointer-events: none;
        }

        .filter-select {
            padding: 0.6rem 2rem 0.6rem 1rem;
            border: 1.5px solid #e2e8f0;
            border-radius: 12px;
            font-size: 0.9rem;
            background: white;
            cursor: pointer;
            appearance: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' fill='%2364748b' viewBox='0 0 16 16'%3E%3Cpath d='M7.247 11.14 2.451 5.658C1.885 5.013 2.345 4 3.204 4h9.592a1 1 0 0 1 .753 1.659l-4.796 5.48a1 1 0 0 1-1.506 0z'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 0.8rem center;
            background-size: 12px;
        }
        .filter-select:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px var(--primary-light);
            outline: none;
        }

        .date-input-group {
            display: flex;
            align-items: center;
            background: white;
            border: 1.5px solid #e2e8f0;
            border-radius: 12px;
            padding: 0 0.5rem;
            height: 42px;
        }
        .date-input-group small {
            color: var(--text-muted);
            font-size: 0.75rem;
            font-weight: 600;
            margin-right: 0.25rem;
        }
        .date-input {
            border: none;
            padding: 0.5rem 0;
            font-size: 0.85rem;
            background: transparent;
            color: var(--text-main);
            width: 110px;
        }
        .date-input:focus {
            outline: none;
        }
        .date-input::-webkit-calendar-picker-indicator {
            opacity: 0.5;
            cursor: pointer;
        }

        .btn-apply {
            background: var(--primary-color);
            color: white;
            border: none;
            border-radius: 12px;
            padding: 0.6rem 1.5rem;
            font-weight: 700;
            font-size: 0.9rem;
            transition: all 0.2s;
        }
        .btn-apply:hover {
            background: var(--primary-hover);
            transform: translateY(-1px);
            box-shadow: 0 4px 8px -2px var(--primary-color);
        }

        .btn-filter-mobile {
            background: white;
            border: 1.5px solid #e2e8f0;
            border-radius: 12px;
            padding: 0.6rem 1rem;
            color: var(--text-main);
            font-weight: 600;
            font-size: 0.9rem;
            transition: all 0.2s;
        }
        .btn-filter-mobile:hover,
        .btn-filter-mobile[aria-expanded="true"] {
            background: #f8fafc;
            border-color: var(--primary-color);
            color: var(--primary-color);
        }

        .filter-tray {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 1.25rem;
            margin-top: 0.5rem;
            box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1);
        }

        /* --- PREMIUM TICKET CARD (Same scale) --- */
        .ticket-card {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            box-shadow: var(--card-shadow);
            transition: all 0.2s;
            height: 100%;
            position: relative;
            overflow: hidden;
        }
        .ticket-card:hover {
            box-shadow: var(--card-shadow-hover);
            border-color: var(--primary-color);
            transform: translateY(-2px);
        }

        .ticket-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, var(--bg-gradient-start) 0%, var(--bg-gradient-end) 100%);
            opacity: 0;
            transition: opacity 0.2s;
        }
        .ticket-card:hover::before {
            opacity: 1;
        }

        .ticket-content {
            padding: 1.25rem;
        }

        .ticket-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 0.75rem;
        }
        .ticket-date {
            font-size: 0.75rem;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.3px;
            background: #f1f5f9;
            padding: 0.25rem 0.75rem;
            border-radius: 30px;
        }
        .ticket-date i {
            margin-right: 0.25rem;
            font-size: 0.7rem;
        }

        .status-badge {
            font-size: 0.7rem;
            font-weight: 800;
            padding: 0.25rem 1rem;
            border-radius: 30px;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            border: 1px solid;
        }
        .status-badge.present {
            background: var(--present-bg);
            color: var(--present-color);
            border-color: var(--present-border);
        }
        .status-badge.late {
            background: var(--late-bg);
            color: var(--late-color);
            border-color: var(--late-border);
        }
        .status-badge.absent {
            background: var(--absent-bg);
            color: var(--absent-color);
            border-color: var(--absent-border);
        }
        .status-badge.excused {
            background: var(--excused-bg);
            color: var(--excused-color);
            border-color: var(--excused-border);
        }

        .subject-name {
            font-size: 1rem;
            font-weight: 800;
            color: var(--text-main);
            margin-bottom: 0.25rem;
            line-height: 1.3;
        }
        .subject-code {
            font-size: 0.75rem;
            font-weight: 700;
            color: var(--primary-color);
            background: var(--primary-light);
            padding: 0.2rem 0.75rem;
            border-radius: 30px;
            display: inline-block;
            margin-bottom: 0.75rem;
        }

        .ticket-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 0.75rem;
            padding-top: 0.75rem;
            border-top: 1px dashed #e2e8f0;
        }
        .time-display {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .time-display i {
            font-size: 0.8rem;
            color: var(--primary-color);
        }

        .gps-verified {
            font-size: 0.7rem;
            font-weight: 700;
            color: var(--present-color);
            background: var(--present-bg);
            padding: 0.2rem 0.75rem;
            border-radius: 30px;
            display: flex;
            align-items: center;
            gap: 0.25rem;
            border: 1px solid var(--present-border);
        }
        .gps-verified i {
            font-size: 0.65rem;
        }

        .notes-preview {
            margin-top: 0.75rem;
            padding-top: 0.5rem;
            border-top: 1px solid #f1f5f9;
            font-size: 0.8rem;
            color: var(--text-muted);
            font-style: italic;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .notes-preview i {
            color: var(--primary-color);
            font-size: 0.7rem;
            opacity: 0.7;
        }

        /* --- EMPTY STATE (Same scale) --- */
        .empty-state {
            text-align: center;
            padding: 4rem 1rem;
            background: white;
            border-radius: 24px;
            border: 1px solid #e2e8f0;
            box-shadow: var(--card-shadow);
            max-width: 400px;
            margin: 2rem auto;
        }
        .empty-state-icon {
            width: 80px;
            height: 80px;
            background: #f1f5f9;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1.5rem;
        }
        .empty-state-icon i {
            font-size: 2rem;
            color: var(--text-muted);
            opacity: 0.5;
        }

        /* --- MOBILE ADJUSTMENTS (No scaling) --- */
        @media (max-width: 991.98px) {
            .desktop-filters {
                display: none !important;
            }
            .container-fluid {
                padding-left: 1rem !important;
                padding-right: 1rem !important;
            }
        }
        @media (min-width: 992px) {
            .mobile-filters {
                display: none !important;
            }
        }

        /* --- ANIMATIONS (Subtle) --- */
        .fade-in {
            animation: fadeIn 0.3s ease forwards;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        
        <!-- Premium Navbar -->
        <nav class="navbar-premium d-flex align-items-center">
            <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm border-0" id="open-sidebar-mobile" style="width: 40px; height: 40px;">
                <i class="fas fa-bars" style="color: var(--primary-color);"></i>
            </button>
            
            <div class="d-flex align-items-center gap-3">
                <div class="d-none d-sm-block bg-primary bg-opacity-10 p-2 rounded-3">
                    <i class="fas fa-clock fs-6" style="color: var(--primary-color);"></i>
                </div>
                <div class="lh-1">
                    <h6 class="m-0 fw-bold" style="color: var(--text-main);">Attendance History</h6>
                    <small class="text-muted" style="font-size: 0.7rem;">Track your class attendance</small> 
                </div>
            </div>

            <!-- Desktop Filters (Same scale) -->
            <div class="desktop-filters ms-4 d-flex align-items-center gap-2">
                <form method="GET" class="d-flex align-items-center gap-2">
                    <select name="subject_filter" class="filter-select" style="width: 140px;" onchange="this.form.submit()">
                        <option value="All">📚 All Subjects</option>
                        <?php foreach($subjects as $sub): ?>
                            <option value="<?php echo $sub['id']; ?>" <?php echo $subject_filter == $sub['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($sub['subject_code']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    
                    <select name="status_filter" class="filter-select" style="width: 130px;" onchange="this.form.submit()">
                        <option value="All">📊 All Status</option>
                        <option value="Present" <?php echo $status_filter == 'Present' ? 'selected' : ''; ?>>✅ Present</option>
                        <option value="Late" <?php echo $status_filter == 'Late' ? 'selected' : ''; ?>>⚠️ Late</option>
                        <option value="Absent" <?php echo $status_filter == 'Absent' ? 'selected' : ''; ?>>❌ Absent</option>
                    </select>
                    
                    <div class="date-input-group">
                        <small>From</small>
                        <input type="date" name="start_date" class="date-input" value="<?php echo htmlspecialchars($start_date); ?>">
                    </div>
                    
                    <div class="date-input-group">
                        <small>To</small>
                        <input type="date" name="end_date" class="date-input" value="<?php echo htmlspecialchars($end_date); ?>">
                    </div>

                    <button type="submit" class="btn-apply">
                        <i class="fas fa-check me-1"></i> Apply
                    </button>
                </form>
                
                <div class="search-wrapper">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search records...">
                </div>
            </div>

            <!-- User Profile (Same scale) -->
            <div class="ms-auto d-flex align-items-center gap-3">
                <div class="text-end d-none d-md-block">
                    <div class="fw-bold small" style="color: var(--text-main);"><?php echo htmlspecialchars($student_name); ?></div>
                    <div class="text-muted" style="font-size: 0.7rem;">Student</div>
                </div>
                
                <?php if (!empty($profile_pic)): ?>
                    <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="navbar-avatar-img">
                <?php else: ?>
                    <div class="navbar-avatar-fallback">
                        <?php echo strtoupper(substr($student_name, 0, 1)); ?>
                    </div>
                <?php endif; ?>
            </div>
        </nav>

        <!-- Mobile Filters (Collapsible) -->
        <div class="mobile-filters px-3 pt-3">
            <div class="d-flex gap-2">
                <div class="search-wrapper flex-grow-1">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="mobileSearchInput" class="search-input" placeholder="Search records...">
                </div>
                <button class="btn-filter-mobile" type="button" data-bs-toggle="collapse" data-bs-target="#mobileFilters">
                    <i class="fas fa-sliders-h"></i>
                </button>
            </div>
            
            <div class="collapse mt-2" id="mobileFilters">
                <div class="filter-tray">
                    <form method="GET">
                        <div class="row g-2">
                            <div class="col-12">
                                <label class="small text-muted fw-bold mb-1">Subject</label>
                                <select name="subject_filter" class="filter-select w-100">
                                    <option value="All">All Subjects</option>
                                    <?php foreach($subjects as $sub): ?>
                                        <option value="<?php echo $sub['id']; ?>" <?php echo $subject_filter == $sub['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($sub['subject_code']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="small text-muted fw-bold mb-1">Status</label>
                                <select name="status_filter" class="filter-select w-100">
                                    <option value="All">All Status</option>
                                    <option value="Present" <?php echo $status_filter == 'Present' ? 'selected' : ''; ?>>Present</option>
                                    <option value="Late" <?php echo $status_filter == 'Late' ? 'selected' : ''; ?>>Late</option>
                                    <option value="Absent" <?php echo $status_filter == 'Absent' ? 'selected' : ''; ?>>Absent</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="small text-muted fw-bold mb-1">From</label>
                                <input type="date" name="start_date" class="filter-select w-100" value="<?php echo htmlspecialchars($start_date); ?>">
                            </div>
                            <div class="col-6">
                                <label class="small text-muted fw-bold mb-1">To</label>
                                <input type="date" name="end_date" class="filter-select w-100" value="<?php echo htmlspecialchars($end_date); ?>">
                            </div>
                            <div class="col-12 mt-3">
                                <button type="submit" class="btn-apply w-100">
                                    <i class="fas fa-check me-2"></i>Apply Filters
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Main Content -->
        <div class="container-fluid px-4 py-4">
            
            <!-- Page Title (Desktop only) -->
            <div class="d-none d-lg-flex align-items-center gap-3 mb-4">
                <h2 class="fw-bold m-0" style="color: var(--text-main); font-size: 1.5rem;">Attendance History</h2>
                <span class="badge bg-primary bg-opacity-10 text-primary px-3 py-1 rounded-pill">
                    <?php echo count($attendance_records); ?> Records
                </span>
            </div>

            <?php if (count($attendance_records) == 0): ?>
                <div class="empty-state fade-in">
                    <div class="empty-state-icon">
                        <i class="fas fa-calendar-times"></i>
                    </div>
                    <h5 class="fw-bold mb-2">No Records Found</h5>
                    <p class="text-muted small mb-3">No attendance records match your current filters.</p>
                    <a href="student_attendance_history.php" class="btn btn-outline-primary btn-sm fw-bold px-4 py-2 rounded-pill">
                        <i class="fas fa-undo me-2"></i>Clear Filters
                    </a>
                </div>
            <?php endif; ?>

            <div class="row g-3" id="attendanceGrid">
                <?php foreach ($attendance_records as $rec): 
                    $statusLower = strtolower($rec['status']);
                    // Format Date
                    $dateObj = new DateTime($rec['attendance_date']);
                    $formattedDate = $dateObj->format('M j, Y');
                    $dayName = $dateObj->format('D');
                    
                    // Format Time
                    $timeObj = new DateTime($rec['recorded_at']);
                    $formattedTime = $timeObj->format('h:i A');
                ?>
                <div class="col-12 col-md-6 col-xl-4 history-item fade-in">
                    <div class="ticket-card">
                        <div class="ticket-content">
                            
                            <div class="ticket-header">
                                <span class="ticket-date">
                                    <i class="far fa-calendar-alt"></i> <?php echo $dayName . ', ' . $formattedDate; ?>
                                </span>
                                <span class="status-badge <?php echo $statusLower; ?>">
                                    <?php echo htmlspecialchars($rec['status']); ?>
                                </span>
                            </div>

                            <h6 class="subject-name text-truncate"><?php echo htmlspecialchars($rec['subject_name']); ?></h6>
                            <span class="subject-code"><?php echo htmlspecialchars($rec['subject_code']); ?></span>

                            <div class="ticket-footer">
                                <div class="time-display">
                                    <i class="far fa-clock"></i> <?php echo $formattedTime; ?>
                                </div>
                                
                                <?php if (!empty($rec['file_latitude'])): ?>
                                    <div class="gps-verified">
                                        <i class="fas fa-map-pin"></i> GPS
                                    </div>
                                <?php endif; ?>
                            </div>
                            
                            <?php if (!empty($rec['notes'])): ?>
                                <div class="notes-preview">
                                    <i class="fas fa-quote-right"></i>
                                    <span class="text-truncate"><?php echo htmlspecialchars($rec['notes']); ?></span>
                                </div>
                            <?php endif; ?>

                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // MOBILE SIDEBAR TOGGLE
    const toggle = document.getElementById("open-sidebar-mobile");
    if(toggle) {
        toggle.onclick = (e) => {
            e.stopPropagation();
            const sidebar = document.getElementById("sidebar-wrapper");
            if(sidebar) sidebar.classList.add("active");
            
            // Close when clicking outside
            document.addEventListener('click', function closeSidebar(e) {
                if (!sidebar.contains(e.target) && !toggle.contains(e.target)) {
                    sidebar.classList.remove("active");
                    document.removeEventListener('click', closeSidebar);
                }
            });
        };
    }

    // CLIENT-SIDE SEARCH FILTERING
    const searchInput = document.getElementById('searchInput');
    const mobileSearchInput = document.getElementById('mobileSearchInput');
    
    function filterItems(e) {
        let filter = e.target.value.toLowerCase();
        document.querySelectorAll('.history-item').forEach(item => {
            let text = item.textContent.toLowerCase();
            item.style.display = text.includes(filter) ? '' : 'none';
        });
        
        // Show/hide empty state message
        const visibleItems = document.querySelectorAll('.history-item[style="display: "]').length;
        const emptyState = document.querySelector('.empty-state');
        if (emptyState) {
            emptyState.style.display = visibleItems === 0 ? 'block' : 'none';
        }
    }
    
    if(searchInput) searchInput.addEventListener('keyup', filterItems);
    if(mobileSearchInput) mobileSearchInput.addEventListener('keyup', filterItems);
</script>
</body>
</html>