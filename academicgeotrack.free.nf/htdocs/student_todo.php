<?php
// student_todo.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

// --- CONFIGURATION & TIMEZONE ---
date_default_timezone_set('Asia/Manila');
require_once 'connection_db.php';

if (isset($conn) && $conn instanceof mysqli) {
    $conn->query("SET time_zone = '+08:00'");
}

// --- ACCESS CONTROL ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$student_name = $_SESSION['full_name'] ?? 'Student';
$first_name = explode(' ', trim($student_name))[0]; 

// --- AUDIT TRAIL HELPER FUNCTION (Kept for backend security/logging only) ---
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

// Log Page View
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['tab'])) {
    log_audit_action($conn, $user_id, 'view_todo_list', "Viewed To-Do List / Master Planner");
}

// --- GET STUDENT DB ID ---
$db_student_id = 0;
$student_no = '';
$stmt = $conn->prepare("SELECT id, student_id FROM students WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result();
if ($row = $res->fetch_assoc()) {
    $db_student_id = $row['id'];
    $student_no = $row['student_id'];
}
$stmt->close();

if ($db_student_id === 0) {
    die("Error: Student record not found.");
}

// --- HELPER FUNCTION: DUE DATE BADGES ---
function getDueBadge($due_date_str, $is_datetime = false) {
    if (empty($due_date_str)) return '';
    
    $due_ts = strtotime($due_date_str);
    $now = time();
    $today_end = strtotime('today 23:59:59');
    $format = $is_datetime ? 'M j, g:i A' : 'M j, Y';
    $date_display = date($format, $due_ts);
    
    if ($due_ts < $now && $is_datetime) {
        return '<span class="badge-custom bg-danger bg-opacity-10 text-danger"><i class="fas fa-exclamation-circle me-1"></i>Overdue (' . $date_display . ')</span>';
    } elseif (!$is_datetime && strtotime('today 00:00:00', $due_ts) < strtotime('today 00:00:00')) {
         return '<span class="badge-custom bg-danger bg-opacity-10 text-danger"><i class="fas fa-exclamation-circle me-1"></i>Overdue (' . $date_display . ')</span>';
    } elseif ($due_ts <= $today_end && $due_ts >= strtotime('today 00:00:00')) {
        return '<span class="badge-custom bg-warning bg-opacity-10 text-warning text-dark"><i class="fas fa-clock me-1"></i>Today (' . $date_display . ')</span>';
    } elseif (date('Y-m-d', $due_ts) == date('Y-m-d', strtotime('+1 day'))) {
        return '<span class="badge-custom bg-info bg-opacity-10 text-info"><i class="fas fa-calendar-day me-1"></i>Tomorrow</span>';
    } else {
        return '<span class="badge-custom bg-secondary bg-opacity-10 text-secondary"><i class="far fa-calendar-alt me-1"></i>' . $date_display . '</span>';
    }
}

// --- HANDLE POST ACTIONS (CRUD for Personal Tasks) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add' && !empty(trim($_POST['task_title']))) {
        $task_title = trim($_POST['task_title']);
        $due_date = !empty($_POST['due_date']) ? $_POST['due_date'] : null;

        $sql = "INSERT INTO student_todos (student_id, task_title, due_date, is_completed, created_at) VALUES (?, ?, ?, 0, NOW())";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("iss", $db_student_id, $task_title, $due_date);
        if($stmt->execute()) {
            $_SESSION['swal_success'] = "Task added to your list!";
            log_audit_action($conn, $user_id, 'add_todo_task', "Added personal task: " . $task_title);
        }
        $stmt->close();
    } 
    elseif ($action === 'toggle' && isset($_POST['task_id'])) {
        $task_id = (int)$_POST['task_id'];
        $check_stmt = $conn->prepare("SELECT is_completed, task_title FROM student_todos WHERE id = ? AND student_id = ?");
        $check_stmt->bind_param("ii", $task_id, $db_student_id);
        $check_stmt->execute();
        $check_res = $check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();

        if ($check_res) {
            $new_status = $check_res['is_completed'] ? 0 : 1;
            $upd_stmt = $conn->prepare("UPDATE student_todos SET is_completed = ? WHERE id = ?");
            $upd_stmt->bind_param("ii", $new_status, $task_id);
            if ($upd_stmt->execute()) {
                $status_txt = $new_status ? 'Completed' : 'Pending';
                log_audit_action($conn, $user_id, 'toggle_todo_task', "Marked personal task '" . $check_res['task_title'] . "' as $status_txt");
            }
            $upd_stmt->close();
        }
    }
    elseif ($action === 'delete' && isset($_POST['task_id'])) {
        $task_id = (int)$_POST['task_id'];
        
        $t_stmt = $conn->prepare("SELECT task_title FROM student_todos WHERE id = ? AND student_id = ?");
        $t_stmt->bind_param("ii", $task_id, $db_student_id);
        $t_stmt->execute();
        $t_res = $t_stmt->get_result()->fetch_assoc();
        $task_title = $t_res ? $t_res['task_title'] : "Unknown Task";
        $t_stmt->close();

        $del_stmt = $conn->prepare("DELETE FROM student_todos WHERE id = ? AND student_id = ?");
        $del_stmt->bind_param("ii", $task_id, $db_student_id);
        if($del_stmt->execute()) {
            $_SESSION['swal_success'] = "Task deleted!";
            log_audit_action($conn, $user_id, 'delete_todo_task', "Deleted personal task: " . $task_title);
        }
        $del_stmt->close();
    }

    header("Location: student_todo.php");
    exit();
}

// --- FETCH 1: PERSONAL TASKS ---
$personal_pending = [];
$personal_completed = [];

$sql_tasks = "SELECT id, task_title, due_date, is_completed FROM student_todos WHERE student_id = ? ORDER BY is_completed ASC, due_date ASC, created_at DESC";
$stmt_tasks = $conn->prepare($sql_tasks);
$stmt_tasks->bind_param("i", $db_student_id);
$stmt_tasks->execute();
$res_tasks = $stmt_tasks->get_result();

while ($row = $res_tasks->fetch_assoc()) {
    if ($row['is_completed'] == 1) {
        $personal_completed[] = $row;
    } else {
        $personal_pending[] = $row;
    }
}
$stmt_tasks->close();

// --- FETCH 2: COURSEWORK (OFFICIAL ASSIGNMENTS) ---
$official_pending = [];
$official_completed = [];

$sql_coursework = "
    SELECT a.id as announcement_id, a.title, a.due_date, sub.subject_code, sub.subject_name, s.id as sub_id 
    FROM announcements a 
    JOIN enrollments e ON a.subject_id = e.subject_id 
    JOIN subjects sub ON a.subject_id = sub.id 
    LEFT JOIN announcement_submissions s ON a.id = s.announcement_id AND s.student_id = e.student_id 
    WHERE e.student_id = ? AND a.allow_submissions = 1 AND e.status != 'Dropped' 
    ORDER BY a.due_date ASC
";
$stmt_cw = $conn->prepare($sql_coursework);
$stmt_cw->bind_param("i", $db_student_id);
$stmt_cw->execute();
$res_cw = $stmt_cw->get_result();

while ($row = $res_cw->fetch_assoc()) {
    if (!empty($row['sub_id'])) {
        $official_completed[] = $row;
    } else {
        $official_pending[] = $row;
    }
}
$stmt_cw->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TO-DO List | GeoTrack</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        :root {
            --primary-color: #4f46e5; 
            --primary-dark: #3730a3; 
            --primary-light: #e0e7ff;
            --bg-body: #f4f7fe; 
            --card-bg: #ffffff;
            --text-main: #1e293b; 
            --text-muted: #64748b; 
            --border-radius: 16px;
            --shadow-soft: 0px 4px 15px rgba(0, 0, 0, 0.03); 
            --shadow-hover: 0px 8px 20px rgba(0, 0, 0, 0.06);
        }

        /* Reduced base font size */
        body { font-family: 'Inter', sans-serif; background-color: var(--bg-body); color: var(--text-main); font-size: 0.875rem; overflow-x: hidden; }
        
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; flex-grow: 1; margin-left: 280px; transition: margin 0.3s; min-height: 100vh; display: flex; flex-direction: column; }
        @media (max-width: 991px) { #page-content-wrapper { margin-left: 0; } }

        /* Premium Navbar */
        .navbar-glass { background: rgba(255, 255, 255, 0.85); backdrop-filter: blur(16px); border-bottom: 1px solid rgba(255,255,255,0.5); position: sticky; top: 0; z-index: 100; padding: 0.8rem 1.5rem; box-shadow: var(--shadow-soft); }

        h1, h2, h3, h4, h5, h6, .font-outfit { font-family: 'Outfit', sans-serif; }

        /* Elevated Banner */
        .welcome-banner { 
            background: linear-gradient(135deg, #4f46e5 0%, #9333ea 100%); 
            border-radius: var(--border-radius); 
            padding: 2rem; 
            color: white; 
            position: relative; 
            overflow: hidden; 
            margin-bottom: 1.5rem; 
            box-shadow: 0 10px 25px -10px rgba(79, 70, 229, 0.4); 
        }
        .welcome-content { position: relative; z-index: 2; }
        .welcome-banner h2 { font-size: 1.5rem; }
        .welcome-decor { position: absolute; top: -50%; right: -5%; width: 300px; height: 300px; background: radial-gradient(circle, rgba(255,255,255,0.15) 0%, rgba(255,255,255,0) 70%); border-radius: 50%; z-index: 1; }

        /* Mac-OS Style Segmented Tabs */
        .nav-pills-custom { 
            background: #e2e8f0; 
            display: inline-flex; 
            margin-bottom: 1.5rem; 
            padding: 5px; 
            border-radius: 12px;
        }
        .nav-pills-custom .nav-item { margin: 0; }
        .nav-pills-custom .nav-link { 
            color: #475569; 
            font-weight: 500; 
            border-radius: 8px; 
            padding: 8px 20px; 
            transition: all 0.3s ease; 
            font-size: 0.85rem; 
            border: none;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .nav-pills-custom .nav-link:hover:not(.active) { color: var(--text-main); }
        .nav-pills-custom .nav-link.active { background: #ffffff; color: var(--primary-color); box-shadow: 0 2px 8px rgba(0,0,0,0.05); }

        /* Premium Cards */
        .card-modern { background: var(--card-bg); border: none; border-radius: var(--border-radius); box-shadow: var(--shadow-soft); overflow: hidden; width: 100%; transition: box-shadow 0.3s ease; }
        .card-modern:hover { box-shadow: var(--shadow-hover); }

        /* Input Area */
        .task-input-wrapper { background: #fff; border: 1px solid #e2e8f0; border-radius: 50px; padding: 6px 6px 6px 20px; display: flex; align-items: center; transition: all 0.3s ease; box-shadow: var(--shadow-soft); gap: 10px; width: 100%; }
        .task-input-wrapper:focus-within { border-color: var(--primary-color); box-shadow: 0 0 0 3px var(--primary-light); }
        .task-input { border: none; outline: none; flex-grow: 1; background: transparent; font-size: 0.875rem; color: var(--text-main); font-family: 'Inter', sans-serif; min-width: 150px; }
        .task-input::placeholder { color: #94a3b8; font-weight: 400; }
        
        .date-input-mini { border: 1px solid #e2e8f0; border-radius: 50px; padding: 8px 16px; font-size: 0.8rem; color: #64748b; outline: none; background: #f8fafc; font-family: 'Inter', sans-serif; transition: all 0.2s;}
        .date-input-mini:focus { border-color: var(--primary-color); background: #fff; color: var(--text-main);}
        
        .btn-add-task { background: var(--primary-color); color: white; border: none; border-radius: 50px; padding: 8px 22px; font-size: 0.85rem; font-weight: 500; transition: all 0.2s; white-space: nowrap;}
        .btn-add-task:hover { background: var(--primary-dark); transform: translateY(-1px); box-shadow: 0 4px 10px rgba(79, 70, 229, 0.2); }

        /* Task List Items */
        .task-item { display: flex; align-items: flex-start; padding: 16px 20px; border-bottom: 1px solid #f1f5f9; transition: background 0.2s; background: #fff; width: 100%; }
        .task-item:last-child { border-bottom: none; }
        .task-item:hover { background: #f8fafc; }
        
        /* Custom Checkbox */
        .task-checkbox { 
            appearance: none; width: 20px; height: 20px; border: 2px solid #cbd5e1; border-radius: 6px; 
            margin-right: 16px; cursor: pointer; transition: all 0.2s; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
            margin-top: 2px;
        }
        .task-checkbox:hover { border-color: var(--primary-color); background: var(--primary-light); }
        .task-checkbox:checked { background-color: var(--primary-color); border-color: var(--primary-color); }
        .task-checkbox:checked::after { content: '\f00c'; font-family: 'Font Awesome 6 Free'; font-weight: 900; color: white; font-size: 10px; }
        
        /* Task Typography */
        .task-content { flex-grow: 1; display: flex; flex-direction: column; gap: 6px; min-width: 0; }
        .task-title-text { font-size: 0.9rem; font-weight: 500; color: var(--text-main); word-break: break-word; line-height: 1.4; transition: color 0.2s; }
        .task-meta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        
        .task-completed .task-title-text { text-decoration: line-through; color: #94a3b8; }
        
        /* Badges */
        .badge-custom { font-size: 0.7rem; padding: 0.35rem 0.6rem; border-radius: 50px; font-weight: 600; letter-spacing: 0.2px; display: inline-flex; align-items: center; border: none; }

        /* Coursework Links */
        .coursework-link { text-decoration: none; color: inherit; flex-grow: 1; display: flex; align-items: flex-start; cursor: pointer; min-width: 0; }
        .coursework-link:hover .task-title-text { color: var(--primary-color); }

        /* Actions */
        .btn-delete-task { background: transparent; border: none; color: #cbd5e1; cursor: pointer; padding: 6px; border-radius: 8px; transition: all 0.2s; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 1rem; }
        .btn-delete-task:hover { color: #ef4444; background: #fee2e2; }

        /* Empty States */
        .empty-state { text-align: center; padding: 50px 20px; color: #94a3b8; }
        .empty-icon { font-size: 3rem; opacity: 0.15; margin-bottom: 16px; }
        .empty-state h5 { font-size: 1.1rem; }
        .empty-state p { font-size: 0.85rem; }

        /* Section Titles */
        .section-title { font-size: 0.75rem; font-weight: 600; text-transform: uppercase; color: #64748b; letter-spacing: 1px; margin-bottom: 12px; display: flex; align-items: center; gap: 10px; }
        .section-title::after { content: ''; flex-grow: 1; height: 1px; background: #e2e8f0; }

        /* MOBILE OPTIMIZATIONS */
        @media (max-width: 768px) {
            .navbar-glass { padding: 0.7rem 1rem; }
            .welcome-banner { padding: 1.5rem; border-radius: 12px; margin-bottom: 1.2rem; }
            
            .nav-pills-custom { width: 100%; display: flex; overflow-x: auto; flex-wrap: nowrap; padding: 4px; border-radius: 10px; }
            .nav-pills-custom .nav-item { flex: 1; min-width: max-content; }
            .nav-pills-custom .nav-link { width: 100%; justify-content: center; padding: 8px 12px; font-size: 0.8rem; }
            
            .task-input-wrapper { flex-direction: column; border-radius: 12px; padding: 12px; gap: 10px; border: none; box-shadow: var(--shadow-soft); }
            .task-input-wrapper:focus-within { box-shadow: var(--shadow-soft); }
            .task-input { border-bottom: 1px solid #e2e8f0; padding: 5px 5px 10px 5px; font-size: 0.875rem; margin: 0; border-radius: 0; }
            
            .task-controls-mobile { display: flex; width: 100%; gap: 8px; align-items: center; }
            .date-input-mini { flex: 1; margin: 0; padding: 8px 12px; border-radius: 8px; font-size: 0.8rem; }
            .btn-add-task { flex: 1; padding: 8px 0; border-radius: 8px; justify-content: center; display: flex; font-size: 0.85rem; }
            
            .task-item { padding: 12px 16px; }
            .task-title-text { font-size: 0.875rem; }
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-glass">
            <div class="d-flex align-items-center justify-content-between w-100">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn btn-light d-lg-none shadow-sm rounded-circle d-flex align-items-center justify-content-center" id="menu-toggle" style="width: 36px; height: 36px;"><i class="fas fa-bars"></i></button>
                    <div>
                        <h5 class="mb-0 fw-bold text-dark font-outfit">TO-DO List</h5>
                    </div>
                </div>
                
                <div class="d-flex align-items-center gap-3">
                    <div class="d-none d-md-block text-end lh-sm">
                        <div class="fw-semibold text-dark" style="font-size: 0.85rem;"><?php echo htmlspecialchars($student_name); ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">ID: <?php echo htmlspecialchars($student_no); ?></div>
                    </div>
                    <?php if (!empty($_SESSION['profile_pic']) && $_SESSION['profile_pic'] != 'https://i.ibb.co/4pDNDk1/default-avatar.png'): ?>
                        <img src="<?php echo htmlspecialchars($_SESSION['profile_pic']); ?>" alt="Profile" class="rounded-circle border border-2 border-white shadow-sm" width="40" height="40" style="object-fit: cover;">
                    <?php else: ?>
                        <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px; border: 2px solid white; font-size: 1rem;">
                            <?php echo strtoupper(substr($student_name, 0, 1)); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </nav>

        <div class="container-fluid p-sm-4 p-3 d-flex flex-column flex-grow-1 w-100">
            
            <div class="welcome-banner">
                <div class="welcome-decor"></div>
                <div class="welcome-content d-flex justify-content-between align-items-center">
                    <div>
                        <h2 class="fw-semibold mb-1 opacity-100 font-outfit">Stay Organized</h2>
                        <p class="mb-0 opacity-75" style="font-size: 0.9rem; font-weight: 300;">Track your personal goals and official coursework in one elegant workspace.</p>
                    </div>
                    <div class="d-none d-md-block">
                        <i class="fas fa-check-double opacity-50" style="font-size: 4rem;"></i>
                    </div>
                </div>
            </div>

            <div class="row mb-2">
                <div class="col-12">
                    <ul class="nav nav-pills-custom" id="plannerTabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="personal-tab" data-bs-toggle="pill" data-bs-target="#personal" type="button" role="tab">
                                <i class="fas fa-user-edit"></i> Personal
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="coursework-tab" data-bs-toggle="pill" data-bs-target="#coursework" type="button" role="tab">
                                <i class="fas fa-university"></i> Coursework 
                                <?php if(count($official_pending) > 0) echo "<span class='badge bg-danger ms-2 rounded-pill px-2' style='font-size: 0.65rem;'>" . count($official_pending) . "</span>"; ?>
                            </button>
                        </li>
                    </ul>
                </div>
            </div>

            <div class="row flex-grow-1">
                <div class="col-12">
                    <div class="tab-content" id="plannerTabsContent">
                        
                        <div class="tab-pane fade show active" id="personal" role="tabpanel">
                            
                            <form method="POST" action="student_todo.php" class="mb-4">
                                <input type="hidden" name="action" value="add">
                                <div class="task-input-wrapper">
                                    <input type="text" name="task_title" class="task-input" placeholder="What needs to be done today?" required autocomplete="off">
                                    <div class="task-controls-mobile">
                                        <input type="text" name="due_date" class="date-input-mini" placeholder="Add Due Date" onfocus="(this.type='date')" onblur="if(this.value==''){this.type='text'}">
                                        <button type="submit" class="btn-add-task"><i class="fas fa-plus me-1"></i> Add Task</button>
                                    </div>
                                </div>
                            </form>

                            <div class="section-title">Pending Tasks (<?php echo count($personal_pending); ?>)</div>
                            <div class="card-modern mb-4 w-100">
                                <?php if (empty($personal_pending)): ?>
                                    <div class="empty-state">
                                        <i class="fas fa-clipboard-check empty-icon text-primary"></i>
                                        <h5 class="fw-semibold text-dark font-outfit">Your list is clear!</h5>
                                        <p class="mb-0 text-muted">Time to relax, or add a new goal above.</p>
                                    </div>
                                <?php else: ?>
                                    <?php foreach ($personal_pending as $task): ?>
                                        <div class="task-item">
                                            <form method="POST" action="student_todo.php" class="m-0 p-0 d-flex align-items-start flex-grow-1" style="min-width:0;">
                                                <input type="hidden" name="action" value="toggle">
                                                <input type="hidden" name="task_id" value="<?php echo $task['id']; ?>">
                                                <input type="checkbox" class="task-checkbox" onchange="this.form.submit()">
                                                <div class="task-content">
                                                    <span class="task-title-text"><?php echo htmlspecialchars($task['task_title']); ?></span>
                                                    <div class="task-meta mt-1">
                                                        <?php echo getDueBadge($task['due_date'], false); ?>
                                                    </div>
                                                </div>
                                            </form>
                                            
                                            <button type="button" class="btn-delete-task ms-3" title="Delete Task" onclick="confirmDelete(<?php echo $task['id']; ?>)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                            
                                            <form id="delete-form-<?php echo $task['id']; ?>" method="POST" action="student_todo.php" style="display:none;">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="task_id" value="<?php echo $task['id']; ?>">
                                            </form>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>

                            <?php if (!empty($personal_completed)): ?>
                                <div class="section-title">Completed (<?php echo count($personal_completed); ?>)</div>
                                <div class="card-modern bg-light border-0 mb-4 w-100" style="opacity: 0.85;">
                                    <?php foreach ($personal_completed as $task): ?>
                                        <div class="task-item task-completed bg-transparent border-bottom">
                                            <form method="POST" action="student_todo.php" class="m-0 p-0 d-flex align-items-start flex-grow-1" style="min-width:0;">
                                                <input type="hidden" name="action" value="toggle">
                                                <input type="hidden" name="task_id" value="<?php echo $task['id']; ?>">
                                                <input type="checkbox" class="task-checkbox" checked onchange="this.form.submit()">
                                                <div class="task-content">
                                                    <span class="task-title-text"><?php echo htmlspecialchars($task['task_title']); ?></span>
                                                </div>
                                            </form>
                                            
                                            <button type="button" class="btn-delete-task ms-3" title="Delete Task" onclick="confirmDelete(<?php echo $task['id']; ?>)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                            <form id="delete-form-<?php echo $task['id']; ?>" method="POST" action="student_todo.php" style="display:none;">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="task_id" value="<?php echo $task['id']; ?>">
                                            </form>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="tab-pane fade" id="coursework" role="tabpanel">
                            
                            <div class="section-title">Pending Assignments (<?php echo count($official_pending); ?>)</div>
                            <div class="card-modern mb-4 w-100">
                                <?php if (empty($official_pending)): ?>
                                    <div class="empty-state">
                                        <i class="fas fa-trophy empty-icon text-warning opacity-50"></i>
                                        <h5 class="fw-semibold text-dark font-outfit">You're all caught up!</h5>
                                        <p class="mb-0 text-muted">No pending coursework. Great job staying on top of your classes!</p>
                                    </div>
                                <?php else: ?>
                                    <?php foreach ($official_pending as $asg): ?>
                                        <div class="task-item">
                                            <div class="task-checkbox" style="opacity: 0.3; border-radius: 6px;" title="Submit assignment to check this off"></div>
                                            
                                            <a href="student_announcements.php?open_modal=<?php echo $asg['announcement_id']; ?>" class="coursework-link">
                                                <div class="task-content">
                                                    <span class="task-title-text"><?php echo htmlspecialchars(strip_tags($asg['title'])); ?></span>
                                                    <div class="task-meta mt-1">
                                                        <span class="badge-custom bg-primary bg-opacity-10 text-primary fw-medium"><?php echo htmlspecialchars($asg['subject_code']); ?></span>
                                                        <?php echo getDueBadge($asg['due_date'], true); ?>
                                                    </div>
                                                </div>
                                            </a>
                                            
                                            <a href="student_announcements.php?open_modal=<?php echo $asg['announcement_id']; ?>" class="btn btn-sm btn-light border fw-medium text-primary rounded-pill px-3 ms-3 d-none d-sm-inline-block shadow-sm" style="font-size: 0.75rem;">
                                                View Task
                                            </a>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>

                            <?php if (!empty($official_completed)): ?>
                                <div class="section-title">Completed Coursework (<?php echo count($official_completed); ?>)</div>
                                <div class="card-modern bg-light border-0 mb-4 w-100" style="opacity: 0.85;">
                                    <?php foreach ($official_completed as $asg): ?>
                                        <div class="task-item task-completed bg-transparent border-bottom">
                                            <div class="task-checkbox" style="background-color: var(--primary-color); border-color: var(--primary-color); position: relative; border-radius: 6px;" title="Submitted">
                                                <i class="fas fa-check" style="color: white; font-size: 10px;"></i>
                                            </div>
                                            <a href="student_announcements.php?open_modal=<?php echo $asg['announcement_id']; ?>" class="coursework-link">
                                                <div class="task-content">
                                                    <span class="task-title-text"><?php echo htmlspecialchars(strip_tags($asg['title'])); ?></span>
                                                    <div class="task-meta mt-1">
                                                        <span class="badge-custom bg-secondary bg-opacity-10 text-secondary"><?php echo htmlspecialchars($asg['subject_code']); ?></span>
                                                        <span class="badge-custom bg-success bg-opacity-10 text-success"><i class="fas fa-check-circle me-1"></i>Submitted</span>
                                                    </div>
                                                </div>
                                            </a>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                    </div>
                </div>
            </div>

        </div> 
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // --- Sidebar Toggle ---
    document.getElementById('menu-toggle').addEventListener('click', function(e) {
        e.preventDefault();
        document.getElementById('wrapper').classList.toggle('toggled');
        const sidebar = document.getElementById("sidebar-wrapper");
        if(sidebar) sidebar.classList.toggle("active");
    });

    // --- SweetAlerts ---
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({
            icon: 'success',
            title: '<?php echo $_SESSION['swal_success']; ?>',
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 2500,
            timerProgressBar: true,
            background: '#ffffff',
            color: '#1e293b',
            iconColor: '#4f46e5',
            customClass: { popup: 'rounded-4 shadow-lg border-0' }
        });
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    // --- SweetAlert Delete Confirmation ---
    function confirmDelete(taskId) {
        Swal.fire({
            title: 'Delete Task?',
            text: "Are you sure you want to remove this from your list?",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#94a3b8',
            confirmButtonText: 'Yes, delete it',
            customClass: { popup: 'rounded-4 shadow-lg border-0' }
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('delete-form-' + taskId).submit();
            }
        });
    }
</script>
</body>
</html>