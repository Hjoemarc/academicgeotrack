<?php
// admin_dashboard.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

// 1. Security Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

require_once 'connection_db.php';

// --- FETCH DASHBOARD METRICS ---

// 1. Total Students
$stmt = $conn->query("SELECT COUNT(*) as count FROM students");
$total_students = $stmt->fetch_assoc()['count'];

// 2. Total Teachers
$stmt = $conn->query("SELECT COUNT(*) as count FROM users WHERE role = 'teacher' AND status = 'active'");
$total_teachers = $stmt->fetch_assoc()['count'];

// 3. Active Subjects
$stmt = $conn->query("SELECT COUNT(*) as count FROM subjects WHERE status = 'active'");
$total_subjects = $stmt->fetch_assoc()['count'];

// 4. Attendance Today
$today = date('Y-m-d');
$stmt = $conn->prepare("SELECT COUNT(*) as count FROM attendance_records WHERE attendance_date = ? AND status IN ('Present', 'Late')");
$stmt->bind_param("s", $today);
$stmt->execute();
$attendance_today = $stmt->get_result()->fetch_assoc()['count'];

// 5. NEW: Pending Approvals Count
$stmt = $conn->query("SELECT COUNT(*) as count FROM users WHERE status = 'pending'");
$total_pending = $stmt->fetch_assoc()['count'];

// --- FETCH TODAY'S CLASSES WITH SCHEDULE TIMES ---
$today_classes = [];
$today_day_name = date('l');
$today_date = date('Y-m-d');

$stmt = $conn->query("
    SELECT 
        s.subject_code,
        s.subject_name,
        u.full_name as teacher_name,
        sc.day_of_week,
        DATE_FORMAT(sc.start_time, '%h:%i %p') as start_time_formatted,
        DATE_FORMAT(sc.end_time, '%h:%i %p') as end_time_formatted,
        sc.start_time,
        sc.end_time,
        y.year_name,
        sec.section_name,
        (SELECT COUNT(*) FROM enrollments e WHERE e.subject_id = s.id AND e.status = 'Enrolled') as enrolled_students,
        (SELECT COUNT(*) FROM attendance_records ar 
         WHERE ar.subject_id = s.id 
         AND ar.attendance_date = '$today_date' 
         AND ar.status IN ('Present', 'Late')) as attendance_today,
        (SELECT COUNT(*) FROM non_meeting_dates nmd 
         WHERE nmd.subject_id = s.id 
         AND nmd.non_meeting_date = '$today_date') as is_cancelled
    FROM subjects s
    INNER JOIN schedules sc ON s.id = sc.subject_id
    LEFT JOIN users u ON s.teacher_id = u.id
    LEFT JOIN years y ON sc.year_id = y.id
    LEFT JOIN sections sec ON sc.section_id = sec.id
    WHERE s.status = 'active'
    AND sc.day_of_week = '$today_day_name'
    AND (sc.start_date IS NULL OR sc.start_date <= '$today_date')
    AND (sc.end_date IS NULL OR sc.end_date >= '$today_date')
    ORDER BY sc.start_time ASC
");

if ($stmt) {
    while ($row = $stmt->fetch_assoc()) {
        // Check for schedule overrides
        $override_stmt = $conn->prepare("
            SELECT start_time, end_time, notes 
            FROM schedule_overrides 
            WHERE subject_id = (SELECT id FROM subjects WHERE subject_code = ? LIMIT 1)
            AND override_date = '$today_date'
        ");
        $override_stmt->bind_param("s", $row['subject_code']);
        $override_stmt->execute();
        $override_result = $override_stmt->get_result();
        
        if ($override_result->num_rows > 0) {
            $override = $override_result->fetch_assoc();
            $row['has_override'] = true;
            $row['override_start'] = date('h:i A', strtotime($override['start_time']));
            $row['override_end'] = date('h:i A', strtotime($override['end_time']));
            $row['override_notes'] = $override['notes'];
            
            if ($override['start_time'] == '00:00:00' && $override['end_time'] == '00:00:00') {
                $row['is_cancelled'] = 1;
            }
        } else {
            $row['has_override'] = false;
        }
        $override_stmt->close();
        
        $today_classes[] = $row;
    }
}

// Get current time for status determination
$current_time = date('H:i:s');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        :root {
            --primary-color: #3b82f6;
            --bg-body: #f8fafc;
            --text-main: #1e293b;
            --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        }
        
        body { 
            background-color: var(--bg-body); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: var(--text-main); 
            overflow-x: hidden;
        }
        
        /* Wrapper Layout */
        #wrapper { 
            display: flex; 
            width: 100%; 
            min-height: 100vh;
        }
        
        #page-content-wrapper { 
            width: 100%; 
            margin-left: 280px; 
            transition: margin 0.3s ease-in-out; 
            padding-bottom: 2rem;
        }
        
        @media (max-width: 768px) { 
            #page-content-wrapper { 
                margin-left: 0; 
            } 
        }
        
        /* Container Spacing */
        .container-fluid {
            padding-left: 1.5rem;
            padding-right: 1.5rem;
        }
        
        /* Stats Cards */
        .stat-card {
            background: white; 
            border: none; 
            border-radius: 16px; 
            padding: 1.25rem;
            box-shadow: var(--card-shadow); 
            height: 100%; 
            transition: transform 0.2s, box-shadow 0.2s;
            position: relative; 
            overflow: hidden;
            margin-bottom: 1rem;
        }
        
        .stat-card:hover { 
            transform: translateY(-4px); 
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
        }

        /* Clickable Stat Card Styles */
        a.stat-card-link {
            text-decoration: none;
            display: block;
            height: 100%;
        }
        
        .stat-icon {
            width: 48px; 
            height: 48px; 
            border-radius: 12px; 
            display: flex; 
            align-items: center; 
            justify-content: center;
            font-size: 1.25rem; 
            margin-bottom: 1rem;
        }

        /* Icon Colors */
        .bg-blue-soft { background-color: #dbeafe; color: #1d4ed8; }
        .bg-purple-soft { background-color: #f3e8ff; color: #7e22ce; }
        .bg-orange-soft { background-color: #ffedd5; color: #c2410c; }
        .bg-green-soft { background-color: #dcfce7; color: #15803d; }
        .bg-yellow-soft { background-color: #fef9c3; color: #a16207; }
        
        .stat-label { 
            font-size: 0.8rem; 
            font-weight: 600; 
            color: #64748b; 
            margin-bottom: 0.25rem;
        }
        
        .stat-value { 
            font-size: 1.75rem; 
            font-weight: 800; 
            color: #1e293b; 
            line-height: 1.2;
            margin-bottom: 0.5rem;
        }
        
        /* Content Card */
        .content-card {
            background: white; 
            border-radius: 16px; 
            border: 1px solid #e2e8f0;
            box-shadow: var(--card-shadow); 
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            height: auto;
        }
        
        .card-title { 
            font-size: 0.95rem; 
            font-weight: 700; 
            color: #334155;
            display: flex;
            align-items: center;
        }
        
        /* Today Header */
        .today-header {
            background: linear-gradient(135deg, #3b82f6, #1d4ed8);
            color: white;
            padding: 1.25rem 1.5rem;
            border-radius: 16px;
            margin-bottom: 1.5rem;
        }
        
        /* Table Styling */
        .table-custom { 
            margin-bottom: 0;
        }
        
        .table-custom th { 
            background: #f8fafc; 
            color: #64748b; 
            font-weight: 700; 
            text-transform: uppercase; 
            font-size: 0.7rem; 
            letter-spacing: 0.5px; 
            border-bottom: 2px solid #e2e8f0; 
            padding: 0.875rem;
            white-space: nowrap;
        }
        
        .table-custom td { 
            padding: 0.875rem; 
            vertical-align: middle; 
            border-bottom: 1px solid #f1f5f9; 
            font-size: 0.85rem;
        }
        
        /* Badges */
        .badge-role { 
            padding: 0.3em 0.6em; 
            font-size: 0.7em; 
            font-weight: 600; 
            border-radius: 6px; 
            text-transform: uppercase; 
        }
        
        .badge-subject { 
            padding: 0.35em 0.7em; 
            font-size: 0.75em; 
            font-weight: 600; 
            border-radius: 20px; 
            display: inline-block;
        }
        
        /* Status Badges */
        .status-badge {
            padding: 0.35em 0.7em;
            font-size: 0.75em;
            font-weight: 600;
            border-radius: 20px;
            display: inline-flex;
            align-items: center;
            white-space: nowrap;
        }
        
        .status-upcoming { background: #dbeafe; color: #1e40af; }
        .status-ongoing { background: #fef3c7; color: #92400e; }
        .status-completed { background: #e0e7ff; color: #3730a3; }
        .status-cancelled { background: #f1f5f9; color: #64748b; text-decoration: line-through; }
        
        /* Time Badge */
        .time-badge {
            padding: 0.4em 0.8em;
            font-size: 0.8em;
            font-weight: 600;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            background: white;
            display: inline-flex;
            align-items: center;
        }
        
        .time-current {
            background: linear-gradient(135deg, #fef3c7, #fbbf24);
            color: #92400e;
            border-color: #f59e0b;
            animation: pulse 2s infinite;
        }
        
        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(245, 158, 11, 0.4); }
            70% { box-shadow: 0 0 0 6px rgba(245, 158, 11, 0); }
            100% { box-shadow: 0 0 0 0 rgba(245, 158, 11, 0); }
        }
        
        /* Override Indicator */
        .override-indicator {
            background: #fee2e2;
            color: #991b1b;
            border-left: 3px solid #ef4444;
            padding: 0.4rem 0.5rem;
            font-size: 0.75rem;
            border-radius: 4px;
            margin-top: 0.25rem;
            display: inline-block;
        }
        
        /* Row Spacing */
        .dashboard-row {
            margin-bottom: 1.5rem;
        }
        
        /* Chart Containers */
        .chart-container {
            height: 280px;
            position: relative;
        }
        
        /* Compact View for Empty States */
        .empty-state {
            padding: 2rem 1rem;
            text-align: center;
            color: #64748b;
        }
        
        .empty-state i {
            font-size: 2.5rem;
            margin-bottom: 1rem;
            opacity: 0.3;
        }

        /* Pulse for pending */
        .pending-dot {
            height: 10px;
            width: 10px;
            background-color: #ef4444;
            border-radius: 50%;
            display: inline-block;
            margin-left: 5px;
            animation: blink 2s infinite;
        }
        @keyframes blink {
            0% { opacity: 1; }
            50% { opacity: 0.4; }
            100% { opacity: 1; }
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    
    <?php include 'admin_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        
        <?php 
            $page_title = "Admin Dashboard";
            $page_subtitle = "System Overview & Analytics";
            include 'top_navbar.php'; 
        ?>

        <div class="container-fluid px-4 py-3">
            
            <div class="row dashboard-row g-3">
                <div class="col-12 col-sm-6 col-xl">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="stat-label">Total Students</div>
                                <div class="stat-value"><?php echo number_format($total_students); ?></div>
                            </div>
                            <div class="stat-icon bg-blue-soft"><i class="fas fa-user-graduate"></i></div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-sm-6 col-xl">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="stat-label">Total Teachers</div>
                                <div class="stat-value"><?php echo number_format($total_teachers); ?></div>
                            </div>
                            <div class="stat-icon bg-purple-soft"><i class="fas fa-chalkboard-teacher"></i></div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-sm-6 col-xl">
                    <a href="admin_approve_teacher.php" class="stat-card-link">
                        <div class="stat-card border-2 border-warning border-opacity-25" style="border-style: solid;">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="stat-label text-warning">Pending Approvals</div>
                                    <div class="stat-value text-dark">
                                        <?php echo number_format($total_pending); ?>
                                        <?php if($total_pending > 0): ?><span class="pending-dot"></span><?php endif; ?>
                                    </div>
                                    <small class="text-muted" style="font-size: 0.7rem;">Click to review</small>
                                </div>
                                <div class="stat-icon bg-yellow-soft"><i class="fas fa-user-clock"></i></div>
                            </div>
                        </div>
                    </a>
                </div>

                <div class="col-12 col-sm-6 col-xl">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="stat-label">Active Subjects</div>
                                <div class="stat-value"><?php echo number_format($total_subjects); ?></div>
                            </div>
                            <div class="stat-icon bg-orange-soft"><i class="fas fa-book-open"></i></div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-sm-6 col-xl">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="stat-label">Attendance Today</div>
                                <div class="stat-value"><?php echo number_format($attendance_today); ?></div>
                            </div>
                            <div class="stat-icon bg-green-soft"><i class="fas fa-check-circle"></i></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="dashboard-row">
                <div class="today-header">
                    <div class="d-flex justify-content-between align-items-center flex-wrap">
                        <div class="mb-2 mb-md-0">
                            <h5 class="mb-1"><i class="fas fa-calendar-day me-2"></i>Today's Schedule</h5>
                            <p class="mb-0 opacity-75"><?php echo date('l, F j, Y'); ?></p>
                        </div>
                        <div class="text-md-end">
                            <h4 class="mb-0"><?php echo count($today_classes); ?> Classes</h4>
                            <small class="opacity-75">Current Time: <?php echo date('h:i A'); ?></small>
                        </div>
                    </div>
                </div>
                
                <div class="content-card">
                    <div class="table-responsive">
                        <table class="table table-custom mb-0">
                            <thead>
                                <tr>
                                    <th width="15%">Time</th>
                                    <th width="25%">Subject</th>
                                    <th width="15%">Teacher</th>
                                    <th width="15%">Class</th>
                                    <th width="10%">Status</th>
                                    <th width="10%">Enrolled</th>
                                    <th width="10%">Present</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($today_classes)): ?>
                                    <tr>
                                        <td colspan="7" class="empty-state">
                                            <i class="fas fa-calendar-times"></i>
                                            <h6 class="mt-2 mb-1">No classes scheduled for today</h6>
                                            <p class="mb-0 small">Enjoy the free day!</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($today_classes as $class): 
                                        $start_time = $class['start_time'];
                                        $end_time = $class['end_time'];
                                        
                                        if ($class['is_cancelled'] == 1 || ($class['has_override'] && $class['is_cancelled'] == 1)) {
                                            $status = 'cancelled';
                                            $status_text = 'Cancelled';
                                            $status_class = 'status-cancelled';
                                        } elseif ($current_time < $start_time) {
                                            $status = 'upcoming';
                                            $status_text = 'Upcoming';
                                            $status_class = 'status-upcoming';
                                        } elseif ($current_time >= $start_time && $current_time <= $end_time) {
                                            $status = 'ongoing';
                                            $status_text = 'Ongoing';
                                            $status_class = 'status-ongoing';
                                        } else {
                                            $status = 'completed';
                                            $status_text = 'Completed';
                                            $status_class = 'status-completed';
                                        }
                                        
                                        if ($class['has_override']) {
                                            $time_display = $class['override_start'] . ' - ' . $class['override_end'];
                                            $is_current_time = ($current_time >= $class['override_start'] && $current_time <= $class['override_end']);
                                        } else {
                                            $time_display = $class['start_time_formatted'] . ' - ' . $class['end_time_formatted'];
                                            $is_current_time = ($current_time >= $class['start_time'] && $current_time <= $class['end_time']);
                                        }
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex flex-column">
                                                <span class="time-badge <?php echo $is_current_time && $status != 'cancelled' ? 'time-current' : ''; ?>">
                                                    <i class="far fa-clock me-1"></i> <?php echo $time_display; ?>
                                                </span>
                                                <?php if ($class['has_override']): ?>
                                                    <small class="text-danger mt-1">
                                                        <i class="fas fa-exclamation-triangle me-1"></i> Modified
                                                    </small>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="fw-bold text-dark"><?php echo htmlspecialchars($class['subject_name']); ?></div>
                                            <small class="text-muted"><?php echo htmlspecialchars($class['subject_code']); ?></small>
                                            <?php if ($class['has_override'] && !empty($class['override_notes'])): ?>
                                                <div class="override-indicator mt-1">
                                                    <small><i class="fas fa-info-circle me-1"></i> <?php echo htmlspecialchars($class['override_notes']); ?></small>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($class['teacher_name']): ?>
                                                <span class="text-primary"><?php echo htmlspecialchars($class['teacher_name']); ?></span>
                                            <?php else: ?>
                                                <span class="text-muted small">Not Assigned</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($class['year_name']): ?>
                                                <div class="badge-subject bg-primary bg-opacity-10 text-primary me-1 mb-1">
                                                    <?php echo htmlspecialchars($class['year_name']); ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($class['section_name']): ?>
                                                <div class="badge-subject bg-warning bg-opacity-10 text-warning">
                                                    <?php echo htmlspecialchars($class['section_name']); ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="status-badge <?php echo $status_class; ?>">
                                                <i class="fas fa-circle me-1" style="font-size: 0.5em;"></i> <?php echo $status_text; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge-subject bg-success bg-opacity-10 text-success">
                                                <i class="fas fa-users me-1"></i> <?php echo htmlspecialchars($class['enrolled_students']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($status == 'cancelled'): ?>
                                                <span class="text-muted small">N/A</span>
                                            <?php else: ?>
                                                <span class="fw-bold <?php echo $class['attendance_today'] > 0 ? 'text-success' : 'text-secondary'; ?>">
                                                    <i class="fas fa-user-check me-1"></i> <?php echo htmlspecialchars($class['attendance_today']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="dashboard-row">
                <div class="content-card">
                    <h6 class="card-title"><i class="fas fa-chart-line me-2"></i>Weekly Attendance Trends</h6>
                    <div class="chart-container">
                        <canvas id="attendanceChart"></canvas>
                    </div>
                </div>
            </div>

            <div class="dashboard-row">
                <div class="content-card">
                    <h6 class="card-title"><i class="fas fa-users me-2"></i>User Distribution</h6>
                    <div class="row align-items-center">
                        <div class="col-md-8">
                            <div class="chart-container">
                                <canvas id="userDistChart"></canvas>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="d-flex flex-column">
                                <div class="d-flex align-items-center mb-3">
                                    <div class="rounded-circle bg-primary me-2" style="width: 12px; height: 12px;"></div>
                                    <div>
                                        <div class="fw-bold">Students</div>
                                        <div class="text-muted small"><?php echo number_format($total_students); ?> enrolled</div>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center mb-3">
                                    <div class="rounded-circle bg-purple me-2" style="width: 12px; height: 12px;"></div>
                                    <div>
                                        <div class="fw-bold">Teachers</div>
                                        <div class="text-muted small"><?php echo number_format($total_teachers); ?> active</div>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center">
                                    <div class="rounded-circle bg-dark me-2" style="width: 12px; height: 12px;"></div>
                                    <div>
                                        <div class="fw-bold">Admins</div>
                                        <div class="text-muted small">System Administrators</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    // SweetAlert Notifications for General Errors
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({
            icon: 'success',
            title: 'Success',
            text: '<?php echo $_SESSION['swal_success']; ?>',
            timer: 3000,
            showConfirmButton: false,
            toast: true,
            position: 'top-end'
        });
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({
            icon: 'error',
            title: 'Error',
            text: '<?php echo $_SESSION['swal_error']; ?>',
        });
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>

    // Attendance Chart
    const ctxAtt = document.getElementById('attendanceChart').getContext('2d');
    new Chart(ctxAtt, {
        type: 'line',
        data: {
            labels: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
            datasets: [{
                label: 'Present Students',
                data: [120, 135, 125, 140, 115, 45],
                borderColor: '#3b82f6',
                backgroundColor: 'rgba(59, 130, 246, 0.1)',
                tension: 0.4,
                fill: true,
                borderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { 
                legend: { display: false },
                tooltip: {
                    backgroundColor: 'rgba(0, 0, 0, 0.8)',
                    padding: 10,
                    cornerRadius: 6
                }
            },
            scales: { 
                y: { 
                    beginAtZero: true, 
                    grid: { 
                        borderDash: [5, 5],
                        drawBorder: false
                    },
                    ticks: {
                        font: {
                            size: 11
                        }
                    }
                }, 
                x: { 
                    grid: { display: false },
                    ticks: {
                        font: {
                            size: 11
                        }
                    }
                } 
            }
        }
    });

    // User Distribution Chart
    const ctxDist = document.getElementById('userDistChart').getContext('2d');
    new Chart(ctxDist, {
        type: 'doughnut',
        data: {
            labels: ['Students', 'Teachers', 'Admins'],
            datasets: [{
                data: [<?php echo $total_students; ?>, <?php echo $total_teachers; ?>, 3], 
                backgroundColor: ['#3b82f6', '#9333ea', '#1e293b'],
                borderWidth: 0,
                hoverOffset: 8
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '65%',
            plugins: { 
                legend: { display: false },
                tooltip: {
                    backgroundColor: 'rgba(0, 0, 0, 0.8)',
                    padding: 10,
                    cornerRadius: 6
                }
            }
        }
    });
    
    // Auto-Refresh Removed as requested
</script>

</body>
</html>