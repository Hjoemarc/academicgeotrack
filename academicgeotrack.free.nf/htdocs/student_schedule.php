<?php
// student_schedule.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once 'connection_db.php';
if (!isset($conn) && isset($GLOBALS['conn'])) $conn = $GLOBALS['conn'];

// --- SET TIMEZONE ---
date_default_timezone_set('Asia/Manila');
if (isset($conn) && $conn instanceof mysqli) {
    $conn->query("SET time_zone = '+08:00'");
}

// --- AUTHENTICATION ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['full_name'];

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

// --- GET STUDENT DETAILS ---
$stmt = $conn->prepare("
    SELECT s.id, s.student_id, s.section_id, u.profile_pic 
    FROM students s 
    JOIN users u ON s.user_id = u.id 
    WHERE s.user_id = ?
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$student_pk = $student['id'];
$section_id = $student['section_id'];
$profile_pic = $student['profile_pic'] ?: 'https://via.placeholder.com/150'; // Fallback if empty

// --- VIEW MODE ---
$view_mode = $_GET['view'] ?? 'today'; // 'today' or 'week'

// --- LOG PAGE VIEW (AUDIT TRAIL) ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $user_id) {
    if ($view_mode === 'week') {
        log_audit_action($conn, $user_id, 'view_schedule', "Viewed their Weekly Class Schedule");
    } else {
        log_audit_action($conn, $user_id, 'view_schedule', "Viewed their Today's Class Schedule");
    }
}
// -----------------------------------

// --- DATE CONFIGURATION ---
$today_date = date('Y-m-d'); 
$day_of_week = date('l', strtotime($today_date)); 
$formatted_date = date('F d, Y');

// --- FETCH DATA ---
$schedule_data = [];

if ($view_mode === 'week') {
    // --- WEEKLY SCHEDULE LOGIC ---
    
    // Calculate week dates (Monday to Sunday)
    $day_of_week_num = date('N', strtotime($today_date)); // 1 (Mon) - 7 (Sun)
    $monday = date('Y-m-d', strtotime('-' . ($day_of_week_num - 1) . ' days', strtotime($today_date)));
    $sunday = date('Y-m-d', strtotime('+' . (7 - $day_of_week_num) . ' days', strtotime($today_date)));
    
    $week_days = [
        'Monday'    => $monday,
        'Tuesday'   => date('Y-m-d', strtotime($monday . ' +1 day')),
        'Wednesday' => date('Y-m-d', strtotime($monday . ' +2 days')),
        'Thursday'  => date('Y-m-d', strtotime($monday . ' +3 days')),
        'Friday'    => date('Y-m-d', strtotime($monday . ' +4 days')),
        'Saturday'  => date('Y-m-d', strtotime($monday . ' +5 days')),
        'Sunday'    => $sunday,
    ];

    // 1. Fetch Regular Schedules
    $sql_week = "
        SELECT 
            sch.day_of_week,
            sch.start_time,
            sch.end_time,
            sub.subject_code,
            sub.subject_name,
            sec.section_name,
            u.full_name as teacher_name,
            e.status as enrollment_status,
            'Regular' as type,
            '' as notes
        FROM enrollments e
        JOIN subjects sub ON e.subject_id = sub.id
        JOIN schedules sch ON sub.id = sch.subject_id AND sch.section_id = e.section_id
        LEFT JOIN sections sec ON e.section_id = sec.id
        LEFT JOIN users u ON sub.teacher_id = u.id
        WHERE e.student_id = ?
    ";
    $stmt = $conn->prepare($sql_week);
    $stmt->bind_param("i", $student_pk);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $regular_schedules = [];
    while ($row = $result->fetch_assoc()) {
        $regular_schedules[$row['day_of_week']][$row['subject_code']] = $row;
    }

    // 2. Fetch Overrides for the Week
    $sql_over_week = "
        SELECT 
            so.override_date,
            so.start_time,
            so.end_time,
            sub.subject_code,
            sub.subject_name,
            sec.section_name,
            u.full_name as teacher_name,
            e.status as enrollment_status,
            'Rescheduled' as type,
            so.notes
        FROM enrollments e
        JOIN subjects sub ON e.subject_id = sub.id
        JOIN schedule_overrides so ON sub.id = so.subject_id AND so.section_id = e.section_id
        LEFT JOIN sections sec ON e.section_id = sec.id
        LEFT JOIN users u ON sub.teacher_id = u.id
        WHERE e.student_id = ? AND so.override_date BETWEEN ? AND ?
    ";
    $stmt = $conn->prepare($sql_over_week);
    $stmt->bind_param("iss", $student_pk, $monday, $sunday);
    $stmt->execute();
    $res_over_week = $stmt->get_result();

    $overrides = [];
    while ($row = $res_over_week->fetch_assoc()) {
        $overrides[$row['override_date']][$row['subject_code']] = $row;
    }

    // 3. Merge and Sort
    foreach ($week_days as $day_name => $date_ymd) {
        $day_classes = [];
        
        // Populate Regular Classes First
        if (isset($regular_schedules[$day_name])) {
            foreach ($regular_schedules[$day_name] as $subj_code => $class) {
                $day_classes[$subj_code] = $class;
            }
        }
        
        // Override with Rescheduled Classes (if any exist for that day)
        if (isset($overrides[$date_ymd])) {
            foreach ($overrides[$date_ymd] as $subj_code => $class) {
                $class['day_of_week'] = $day_name; // Set the proper day of the week
                $day_classes[$subj_code] = $class;
            }
        }

        // Apply to the final schedule block if classes exist
        if (!empty($day_classes)) {
            $day_classes_list = array_values($day_classes);
            // Sort classes chronologically
            usort($day_classes_list, function($a, $b) {
                return strtotime($a['start_time']) - strtotime($b['start_time']);
            });
            $schedule_data[$day_name] = $day_classes_list;
        }
    }

} else {
    // --- TODAY'S SCHEDULE LOGIC ---
    // 1. Recurring
    $sql_recurring = "
        SELECT 
            sch.id, sub.subject_code, sub.subject_name, sec.section_name, u.full_name as teacher_name,
            sch.start_time, sch.end_time, 'Regular' as type, '' as notes, e.status as enrollment_status
        FROM enrollments e
        JOIN subjects sub ON e.subject_id = sub.id
        LEFT JOIN schedules sch ON sub.id = sch.subject_id AND sch.section_id = e.section_id
        LEFT JOIN sections sec ON e.section_id = sec.id
        LEFT JOIN users u ON sub.teacher_id = u.id
        WHERE e.student_id = ? AND sch.day_of_week = ?
    ";
    $stmt = $conn->prepare($sql_recurring);
    $stmt->bind_param("is", $student_pk, $day_of_week);
    $stmt->execute();
    $res_reg = $stmt->get_result();
    $temp_map = [];
    while ($row = $res_reg->fetch_assoc()) {
        $temp_map[$row['subject_code']] = $row;
    }

    // 2. Overrides
    $sql_over = "
        SELECT 
            so.id, sub.subject_code, sub.subject_name, sec.section_name, u.full_name as teacher_name,
            so.start_time, so.end_time, 'Rescheduled' as type, so.notes, e.status as enrollment_status
        FROM enrollments e
        JOIN subjects sub ON e.subject_id = sub.id
        JOIN schedule_overrides so ON sub.id = so.subject_id AND so.section_id = e.section_id
        LEFT JOIN sections sec ON e.section_id = sec.id
        LEFT JOIN users u ON sub.teacher_id = u.id
        WHERE e.student_id = ? AND so.override_date = ?
    ";
    $stmt = $conn->prepare($sql_over);
    $stmt->bind_param("is", $student_pk, $today_date);
    $stmt->execute();
    $res_over = $stmt->get_result();
    while ($row = $res_over->fetch_assoc()) {
        $temp_map[$row['subject_code']] = $row;
    }

    $schedule_data = array_values($temp_map);
    usort($schedule_data, function($a, $b) {
        return strtotime($a['start_time']) - strtotime($b['start_time']);
    });
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Class Schedule | GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary-color: #4f46e5;
            --primary-hover: #4338ca;
            --text-main: #1e293b;
            --text-light: #64748b;
            --bg-body: #f8fafc;
            --glass-bg: rgba(255, 255, 255, 0.95);
            --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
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

        body { 
            background-color: var(--bg-body); 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: var(--text-main); 
            overflow-x: hidden; 
        }

        /* --- LAYOUT --- */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        @media (max-width: 991.98px) { #page-content-wrapper { margin-left: 0; } }

        /* --- NAVBAR --- */
        .navbar-glass {
            background: var(--glass-bg);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(0,0,0,0.05);
            position: sticky; top: 0; z-index: 1000;
        }

        /* --- TOGGLE BUTTONS --- */
        .view-toggle {
            background: #f1f5f9; border-radius: 50px; padding: 4px; display: inline-flex;
            box-shadow: inset 0 2px 4px rgba(0,0,0,0.03);
        }
        .toggle-btn {
            border: none; background: transparent; padding: 6px 16px; border-radius: 50px;
            font-size: 0.85rem; font-weight: 600; color: var(--text-light); text-decoration: none;
            transition: all 0.2s;
        }
        .toggle-btn.active {
            background: white; color: var(--primary-color); box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        .toggle-btn:hover:not(.active) { color: var(--text-main); }

        /* --- CARD DESIGN --- */
        .clean-card {
            background: white; border: none; border-radius: 12px;
            box-shadow: var(--card-shadow);
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            height: 100%; display: flex; flex-direction: column; 
            position: relative; overflow: hidden;
        }
        .clean-card:hover { transform: translateY(-4px); box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); }
        .card-body { padding: 1.25rem; display: flex; flex-direction: column; height: 100%; }

        /* Card Elements - More Compact */
        .card-top { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px; }
        .scope-badge {
            font-size: 0.65rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;
            padding: 4px 8px; border-radius: 6px;
        }
        .badge-regular { background: #e0f2fe; color: #0284c7; } 
        .badge-rescheduled { background: #fff7ed; color: #c2410c; border: 1px solid #fed7aa; } 
        .badge-dropped { background: #fee2e2; color: #dc2626; border: 1px solid #fecaca; }
        .badge-completed { background: #dcfce7; color: #16a34a; border: 1px solid #bbf7d0; }
        .start-time-large { font-weight: 800; font-size: 1rem; color: var(--text-main); }
        
        .subject-title { font-size: 1rem; font-weight: 800; color: var(--text-main); margin-bottom: 2px; line-height: 1.3; }
        .subject-name { font-size: 0.85rem; color: var(--text-light); font-weight: 500; margin-bottom: 0.75rem; }
        .meta-row { display: flex; align-items: center; gap: 6px; font-size: 0.8rem; color: var(--text-light); margin-bottom: 6px; }
        
        /* Week Header */
        .day-header {
            font-weight: 800; font-size: 1.2rem; color: var(--text-main); margin-bottom: 1rem;
            display: flex; align-items: center; gap: 10px;
        }
        .day-header::after { content: ''; flex: 1; height: 1px; background: #e2e8f0; }

        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
        
        /* Notes box - More compact */
        .notes-box {
            background: #f8fafc; 
            border-left: 3px solid var(--primary-color);
            padding: 8px 10px;
            margin-top: 10px;
            border-radius: 4px;
            font-size: 0.8rem;
            color: #475569;
        }
        
        /* Status indicator for dropped/completed classes */
        .status-indicator {
            position: absolute;
            top: 10px;
            right: 10px;
            width: 8px;
            height: 8px;
            border-radius: 50%;
        }
        .status-dropped { background-color: #dc2626; }
        .status-completed { background-color: #16a34a; }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    
    <?php include 'student_sidebar.php'; ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-glass px-3 py-3">
            <div class="d-flex align-items-center w-100 justify-content-between">
                
                <div class="d-flex align-items-center">
                    <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm border-0" id="open-sidebar-mobile" style="width: 40px; height: 40px;">
                        <i class="fas fa-bars"></i>
                    </button>
                    
                    <div class="lh-1">
                        <h5 class="m-0 fw-bold text-dark" style="font-size: 1.1rem;">Class Schedule</h5>
                        <small class="text-muted" style="font-size: 0.75rem;">
                            <?php echo ($view_mode === 'week') ? 'Weekly Overview' : 'Today, ' . $formatted_date; ?>
                        </small>
                    </div>
                </div>

                <div class="view-toggle d-none d-md-flex mx-auto">
                    <a href="?view=today" class="toggle-btn <?php echo $view_mode === 'today' ? 'active' : ''; ?>">Today</a>
                    <a href="?view=week" class="toggle-btn <?php echo $view_mode === 'week' ? 'active' : ''; ?>">This Week</a>
                </div>

                <div class="d-flex align-items-center gap-3">
                    <div class="text-end lh-1 d-none d-md-block">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($user_name); ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">Student</div>
                    </div>
                    <div class="avatar-circle shadow-sm">
                        <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile Picture">
                    </div>
                </div>
            </div>
            
            <div class="d-md-none mt-3 text-center">
                <div class="view-toggle">
                    <a href="?view=today" class="toggle-btn <?php echo $view_mode === 'today' ? 'active' : ''; ?>">Today</a>
                    <a href="?view=week" class="toggle-btn <?php echo $view_mode === 'week' ? 'active' : ''; ?>">This Week</a>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <?php if ($view_mode === 'today'): ?>
                <?php if (empty($schedule_data)): ?>
                    <div class="empty-state">
                        <div class="bg-light rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width: 80px; height: 80px;">
                            <i class="fas fa-mug-hot fa-2x text-secondary opacity-50"></i>
                        </div>
                        <h5 class="fw-bold text-dark">No Classes Today</h5>
                        <p class="small">Enjoy your free time!</p>
                    </div>
                <?php else: ?>
                    <div class="row g-3"> <?php foreach ($schedule_data as $class): 
                            $isResched = ($class['type'] === 'Rescheduled');
                            $isDropped = ($class['enrollment_status'] === 'Dropped');
                            $isCompleted = ($class['enrollment_status'] === 'Completed');
                            
                            if ($isDropped) {
                                $badgeClass = 'badge-dropped';
                                $badgeText = 'Dropped';
                            } elseif ($isCompleted) {
                                $badgeClass = 'badge-completed';
                                $badgeText = 'Completed';
                            } elseif ($isResched) {
                                $badgeClass = 'badge-rescheduled';
                                $badgeText = 'Rescheduled';
                            } else {
                                $badgeClass = 'badge-regular';
                                $badgeText = 'Regular Class';
                            }
                            
                            $startTime = date('h:i A', strtotime($class['start_time']));
                            $endTime = date('h:i A', strtotime($class['end_time']));
                        ?>
                        <div class="col-md-6 col-xl-4">
                            <div class="clean-card">
                                <?php if ($isDropped || $isCompleted): ?>
                                    <div class="status-indicator status-<?php echo $isDropped ? 'dropped' : 'completed'; ?>"></div>
                                <?php endif; ?>
                                <div class="card-body">
                                    <div class="card-top">
                                        <span class="scope-badge <?php echo $badgeClass; ?>">
                                            <?php echo $badgeText; ?>
                                        </span>
                                        <span class="start-time-large"><?php echo $startTime; ?></span>
                                    </div>
                                    <h4 class="subject-title text-truncate"><?php echo htmlspecialchars($class['subject_code']); ?></h4>
                                    <div class="subject-name text-truncate"><?php echo htmlspecialchars($class['subject_name']); ?></div>
                                    <div class="mt-2">
                                        <div class="meta-row"><i class="far fa-clock"></i> <span><?php echo $startTime . ' - ' . $endTime; ?></span></div>
                                        <div class="meta-row"><i class="fas fa-users"></i> <span><?php echo htmlspecialchars($class['section_name']); ?></span></div>
                                        <div class="meta-row"><i class="fas fa-chalkboard-teacher"></i> <span><?php echo htmlspecialchars($class['teacher_name'] ?? 'TBA'); ?></span></div>
                                    </div>
                                    <?php if ($isResched && !empty($class['notes'])): ?>
                                        <div class="notes-box mt-2"><i class="fas fa-comment-alt me-1"></i> "<?php echo htmlspecialchars($class['notes']); ?>"</div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

            <?php else: ?>
                <?php if (empty($schedule_data)): ?>
                    <div class="empty-state">
                        <i class="fas fa-calendar-times fa-3x mb-3 opacity-25"></i>
                        <h5 class="fw-bold">No Schedule Found</h5>
                        <p class="small">You don't have any enrolled classes with schedules yet.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($schedule_data as $day => $classes): ?>
                        <div class="day-header text-primary"><i class="fas fa-calendar-day"></i> <?php echo $day; ?></div>
                        <div class="row g-3 mb-4"> <?php foreach ($classes as $class): 
                                $isResched = ($class['type'] === 'Rescheduled');
                                $isDropped = ($class['enrollment_status'] === 'Dropped');
                                $isCompleted = ($class['enrollment_status'] === 'Completed');
                                
                                if ($isDropped) {
                                    $badgeClass = 'badge-dropped';
                                    $badgeText = 'Dropped';
                                } elseif ($isCompleted) {
                                    $badgeClass = 'badge-completed';
                                    $badgeText = 'Completed';
                                } elseif ($isResched) {
                                    $badgeClass = 'badge-rescheduled';
                                    $badgeText = 'Rescheduled';
                                } else {
                                    $badgeClass = 'badge-regular';
                                    $badgeText = 'Regular Class';
                                }
                                
                                $startTime = date('h:i A', strtotime($class['start_time']));
                                $endTime = date('h:i A', strtotime($class['end_time']));
                            ?>
                            <div class="col-md-6 col-xl-4">
                                <div class="clean-card">
                                    <?php if ($isDropped || $isCompleted): ?>
                                        <div class="status-indicator status-<?php echo $isDropped ? 'dropped' : 'completed'; ?>"></div>
                                    <?php endif; ?>
                                    <div class="card-body">
                                        <div class="card-top">
                                            <span class="scope-badge <?php echo $badgeClass; ?>">
                                                <?php echo $badgeText; ?>
                                            </span>
                                            <span class="start-time-large"><?php echo $startTime; ?></span>
                                        </div>
                                        <h4 class="subject-title text-truncate"><?php echo htmlspecialchars($class['subject_code']); ?></h4>
                                        <div class="subject-name text-truncate"><?php echo htmlspecialchars($class['subject_name']); ?></div>
                                        <div class="mt-2">
                                            <div class="meta-row"><i class="far fa-clock"></i> <span><?php echo $startTime . ' - ' . $endTime; ?></span></div>
                                            <div class="meta-row"><i class="fas fa-users"></i> <span><?php echo htmlspecialchars($class['section_name']); ?></span></div>
                                            <div class="meta-row"><i class="fas fa-chalkboard-teacher"></i> <span><?php echo htmlspecialchars($class['teacher_name'] ?? 'TBA'); ?></span></div>
                                        </div>
                                        <?php if ($isResched && !empty($class['notes'])): ?>
                                            <div class="notes-box mt-2"><i class="fas fa-comment-alt me-1"></i> "<?php echo htmlspecialchars($class['notes']); ?>"</div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>

        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const toggle = document.getElementById("open-sidebar-mobile");
    if(toggle) {
        toggle.onclick = (e) => {
            e.stopPropagation();
            const sidebar = document.getElementById("sidebar-wrapper");
            if(sidebar) sidebar.classList.add("active");
        };
    }
</script>
</body>
</html>