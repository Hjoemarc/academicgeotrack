<?php
// student_announcements.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

require_once 'connection_db.php'; 

// 1. Security Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$student_full_name = $_SESSION['full_name'];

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

// --- GET STUDENT ID FIRST ---
$student_id = 0; 
$year_id = 0; 
$section_id = 0; 
$subjects_enrolled = []; 
$profile_pic = 'https://via.placeholder.com/150';

$stmt = $conn->prepare("SELECT s.id, s.year_id, s.section_id, u.profile_pic FROM students s JOIN users u ON s.user_id = u.id WHERE s.user_id = ? LIMIT 1");
if ($stmt) {
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    if ($res) {
        $student_id = $res['id']; // This is the ID used in recipient_id
        $year_id = $res['year_id']; 
        $section_id = $res['section_id']; 
        $profile_pic = $res['profile_pic'] ?: 'https://via.placeholder.com/150';
    }
    $stmt->close();
}

// --- AJAX HANDLER ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    $response = ['status' => 'error', 'message' => 'Invalid request'];
    
    $action = $_POST['ajax_action'];
    
    if ($action === 'add_comment') {
        $ann_id = filter_input(INPUT_POST, 'announcement_id', FILTER_VALIDATE_INT);
        $comment = trim($_POST['comment']);
        $is_private = (isset($_POST['is_private']) && $_POST['is_private'] == '1') ? 1 : 0;

        if ($ann_id && !empty($comment)) {
            $stmt = $conn->prepare("INSERT INTO announcement_comments (announcement_id, user_id, comment, is_private, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())");
            $stmt->bind_param("iisi", $ann_id, $user_id, $comment, $is_private);
            
            if ($stmt->execute()) {
                $new_id = $stmt->insert_id;
                
                // Fetch Announcement Title for Audit Log
                $ann_title = "Unknown Announcement";
                $title_stmt = $conn->prepare("SELECT title FROM announcements WHERE id = ?");
                if ($title_stmt) {
                    $title_stmt->bind_param("i", $ann_id);
                    $title_stmt->execute();
                    $title_stmt->bind_result($fetched_title);
                    if ($title_stmt->fetch()) {
                        $ann_title = $fetched_title;
                    }
                    $title_stmt->close();
                }

                // Audit Trail Logging
                $privacy_status = $is_private ? "private " : "";
                log_audit_action($conn, $user_id, 'add_comment', "Added a {$privacy_status}comment to announcement: '$ann_title'");

                $u_stmt = $conn->prepare("SELECT full_name, profile_pic, role FROM users WHERE id = ?");
                $u_stmt->bind_param("i", $user_id);
                $u_stmt->execute();
                $u_res = $u_stmt->get_result()->fetch_assoc();
                
                $response = [
                    'status' => 'success', 
                    'data' => [
                        'id' => $new_id,
                        'comment' => htmlspecialchars($comment),
                        'time' => date('M j, g:i A'),
                        'full_name' => $u_res['full_name'],
                        'profile_pic' => $u_res['profile_pic'],
                        'role' => $u_res['role'],
                        'user_id' => $user_id,
                        'is_private' => $is_private
                    ]
                ];
            }
            $stmt->close();
        }
    } 
    elseif ($action === 'edit_comment') {
        $comm_id = filter_input(INPUT_POST, 'comment_id', FILTER_VALIDATE_INT);
        $comment = trim($_POST['comment']);
        $check = $conn->prepare("SELECT id FROM announcement_comments WHERE id = ? AND user_id = ?");
        $check->bind_param("ii", $comm_id, $user_id);
        $check->execute();
        if ($check->get_result()->num_rows > 0 && !empty($comment)) {
            $update = $conn->prepare("UPDATE announcement_comments SET comment = ?, updated_at = NOW() WHERE id = ?");
            $update->bind_param("si", $comment, $comm_id);
            if ($update->execute()) {
                
                // Audit Trail Logging
                log_audit_action($conn, $user_id, 'edit_comment', "Edited their comment");

                $response = ['status' => 'success', 'comment' => htmlspecialchars($comment)];
            }
        }
    } 
    elseif ($action === 'delete_comment') {
        $comm_id = filter_input(INPUT_POST, 'comment_id', FILTER_VALIDATE_INT);
        $check = $conn->prepare("SELECT id FROM announcement_comments WHERE id = ? AND user_id = ?");
        $check->bind_param("ii", $comm_id, $user_id);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            $del = $conn->prepare("DELETE FROM announcement_comments WHERE id = ?");
            $del->bind_param("i", $comm_id);
            if ($del->execute()) {
                
                // Audit Trail Logging
                log_audit_action($conn, $user_id, 'delete_comment', "Deleted their comment");

                $response = ['status' => 'success'];
            }
        }
    }
    elseif ($action === 'view_announcement') {
        $ann_id = filter_input(INPUT_POST, 'announcement_id', FILTER_VALIDATE_INT);
        if ($ann_id) {
            // Fetch Announcement Title for Audit Log
            $ann_title = "Unknown Announcement";
            $title_stmt = $conn->prepare("SELECT title FROM announcements WHERE id = ?");
            if ($title_stmt) {
                $title_stmt->bind_param("i", $ann_id);
                $title_stmt->execute();
                $title_stmt->bind_result($fetched_title);
                if ($title_stmt->fetch()) {
                    $ann_title = $fetched_title;
                }
                $title_stmt->close();
            }

            // Audit Trail Logging
            log_audit_action($conn, $user_id, 'view_announcement', "Viewed announcement: '$ann_title'");
            $response = ['status' => 'success'];
        }
    }
    echo json_encode($response);
    exit; 
}

// --- PAGE LOAD CONT... ---

if ($student_id > 0) {
    $stmt_subjects = $conn->prepare("SELECT s.id, s.subject_name, s.subject_code FROM subjects s JOIN enrollments e ON s.id = e.subject_id WHERE e.status = 'Enrolled' AND e.student_id = ? ORDER BY s.subject_code");
    if ($stmt_subjects) {
        $stmt_subjects->bind_param("i", $student_id);
        $stmt_subjects->execute();
        $res_subjects = $stmt_subjects->get_result();
        while ($row = $res_subjects->fetch_assoc()) { $subjects_enrolled[] = $row; }
        $stmt_subjects->close();
    }
}

// Filters
$current_date_only = date('Y-m-d');
$filter_subject = filter_input(INPUT_GET, 'subject_filter', FILTER_VALIDATE_INT);
$filter_type = filter_input(INPUT_GET, 'type_filter', FILTER_SANITIZE_SPECIAL_CHARS); 
$allowed_types = ['All', 'Schedule Update', 'Assessment / Exam', 'Requirement / Instruction', 'Important Notice', 'General Announcement'];
$db_filter_type = ($filter_type === 'All') ? null : $filter_type;
if (!in_array($filter_type, $allowed_types)) { $filter_type = 'All'; }

// Fetch Announcements
$announcements = [];
$ann_ids = [];

if ($student_id > 0) {
    // Basic logic: Fetch announcements targeted at this student's scope (Year/Section/Subject) OR specifically targeted to them
    // Corrected SQL and Parameters to fix ArgumentCountError
    $sql_announcements = "
        SELECT 
            a.id, a.title, a.content, a.announcement_type, a.publish_date, a.created_at, a.expire_date, a.due_date,
            u.full_name as author,
            s.subject_code, s.subject_name,
            sub.id as submission_id, sub.submitted_at, sub.file_path as submission_file
        FROM announcements a
        LEFT JOIN users u ON a.created_by = u.id
        LEFT JOIN subjects s ON a.subject_id = s.id
        LEFT JOIN announcement_submissions sub ON a.id = sub.announcement_id AND sub.student_id = ?
        WHERE a.status = 'Active' AND (a.publish_date <= ? AND (a.expire_date IS NULL OR a.expire_date >= ?))
        AND (
            -- General targeting logic
            (a.subject_id IS NOT NULL AND a.subject_id IN (SELECT e.subject_id FROM enrollments e WHERE e.student_id = ? AND e.status = 'Enrolled' AND e.subject_id = a.subject_id)
                AND (a.link_year_id IS NULL OR a.link_year_id = ?) AND (a.link_section_id IS NULL OR a.link_section_id = ?))
            OR (a.subject_id IS NULL AND (
                (a.link_year_id IS NULL AND a.link_section_id IS NULL) OR 
                (a.link_year_id = ? AND a.link_section_id IS NULL) OR 
                (a.link_section_id = ? AND a.link_year_id IS NULL) OR 
                (a.link_year_id = ? AND a.link_section_id = ?)
            ))
            -- Specific targeting logic (if student is in the specific list)
            OR (a.id IN (SELECT announcement_id FROM announcement_specific_recipients WHERE student_id = ?))
        )
    ";
    
    // Total 11 standard parameters (removed the duplicates)
    $params_values = [
        $student_id,         // sub.student_id
        $current_date_only,  // publish_date
        $current_date_only,  // expire_date
        $student_id,         // enroll.student_id
        $year_id,            // link_year_id (subject context)
        $section_id,         // link_section_id (subject context)
        $year_id,            // link_year_id (year only)
        $section_id,         // link_section_id (section only)
        $year_id,            // link_year_id (year+section)
        $section_id,         // link_section_id (year+section)
        $student_id          // specific_recipients
    ];
    
    // Dynamic Types string
    $types = "issiiiiiiii"; // 11 base parameters

    if ($filter_subject && $filter_subject > 0) { 
        $sql_announcements .= " AND (a.subject_id = ?)"; 
        $params_values[] = $filter_subject; 
        $types .= "i";
    }
    if ($db_filter_type !== null) { 
        $sql_announcements .= " AND a.announcement_type = ?"; 
        $params_values[] = $db_filter_type; 
        $types .= "s";
    }

    $sql_announcements .= " GROUP BY a.id ORDER BY a.publish_date DESC, a.created_at DESC";

    if ($stmt_ann = $conn->prepare($sql_announcements)) {
        $stmt_ann->bind_param($types, ...$params_values);
        $stmt_ann->execute();
        $result_ann = $stmt_ann->get_result();
        while ($row = $result_ann->fetch_assoc()) {
            $announcements[] = $row;
            $ann_ids[] = $row['id']; 
        }
        $stmt_ann->close();
    }
}

// Fetch Attachments & Comments
$attachments_map = [];
$comments_map = [];

if (!empty($ann_ids)) {
    $ids_placeholder = implode(',', array_fill(0, count($ann_ids), '?'));
    
    // Attachments
    $sql_att = "SELECT announcement_id, file_name, file_path FROM announcement_attachments WHERE announcement_id IN ($ids_placeholder)";
    if ($stmt_att = $conn->prepare($sql_att)) {
        $types = str_repeat('i', count($ann_ids));
        $stmt_att->bind_param($types, ...$ann_ids);
        $stmt_att->execute();
        $res = $stmt_att->get_result();
        while ($row = $res->fetch_assoc()) { $attachments_map[$row['announcement_id']][] = $row; }
        $stmt_att->close();
    }
    
    // Comments
    $sql_comm = "SELECT ac.id, ac.announcement_id, ac.comment, ac.created_at, ac.user_id, ac.is_private, ac.recipient_id,
                 u.full_name, u.role, u.profile_pic 
                 FROM announcement_comments ac 
                 JOIN users u ON ac.user_id = u.id 
                 WHERE ac.announcement_id IN ($ids_placeholder)
                 AND (
                    ac.is_private = 0 
                    OR ac.user_id = ? 
                    OR (u.role = 'teacher' AND ac.recipient_id = ?)
                 )
                 ORDER BY ac.created_at ASC";
                 
    if ($stmt_comm = $conn->prepare($sql_comm)) {
        $params = array_merge($ann_ids, [$user_id, $student_id]);
        $types = str_repeat('i', count($ann_ids)) . "ii";
        
        $stmt_comm->bind_param($types, ...$params);
        $stmt_comm->execute();
        $res = $stmt_comm->get_result();
        while ($row = $res->fetch_assoc()) {
            $row['time_formatted'] = date('M j, g:i A', strtotime($row['created_at']));
            $comments_map[$row['announcement_id']][] = $row;
        }
        $stmt_comm->close();
    }
}

function create_html_preview($html, $len=80) {
    return mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($html))), 0, $len) . '...';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Announcements</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <style>
        :root {
            --primary-color: #4f46e5; --primary-hover: #4338ca; --text-main: #1e293b;
            --text-light: #64748b; --bg-body: #f1f5f9; --card-border: #e2e8f0;
        }
        body { background-color: var(--bg-body); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); }
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; margin-left: 280px; min-height: 100vh; }
        @media (max-width: 991.98px) { #page-content-wrapper { margin-left: 0; } }

        .navbar { background: white; box-shadow: 0 0 5px rgba(0,0,0,0.05); }
        .filter-select { border-radius: 8px; border: 1px solid #e2e8f0; font-weight: 600; height: 40px; }
        .search-wrapper { position: relative; width: 100%; max-width: 300px; }
        .search-input { width: 100%; padding: 10px 15px 10px 45px; border-radius: 50px; border: 1px solid #e2e8f0; background: #f8fafc; }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; pointer-events: none; z-index: 10; font-size: 1rem; }
        .avatar-circle { width: 48px; height: 48px; background: var(--primary-color); border-radius: 50%; overflow: hidden; border: 2px solid #fff; }
        .avatar-circle img { width: 100%; height: 100%; object-fit: cover; }
        .mobile-tools { display: none !important; } .desktop-tools { display: flex !important; }
        @media (max-width: 991.98px) { .mobile-tools { display: flex !important; margin-top: 1rem; gap: 8px; } .desktop-tools { display: none !important; } }
        .clean-card { background: white; border: 1px solid var(--card-border); border-radius: 16px; height: 100%; display: flex; flex-direction: column; box-shadow: 0 1px 3px rgba(0,0,0,0.02); cursor: pointer; transition: all 0.2s; }
        .clean-card:hover { transform: translateY(-4px); box-shadow: 0 10px 20px -5px rgba(0,0,0,0.08); border-color: var(--primary-color); }
        .card-body { padding: 1.25rem; flex-grow: 1; }
        .card-top-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }
        .request-date { font-size: 0.75rem; font-weight: 700; color: var(--text-light); display: flex; align-items: center; gap: 6px; }
        .announcement-title { font-size: 0.95rem; font-weight: 800; margin-bottom: 4px; line-height: 1.3; color: var(--text-main); }
        .author-info { font-size: 0.75rem; color: var(--text-light); margin-bottom: 8px; display: block; }
        .content-preview { font-size: 0.8rem; color: #64748b; background: #f8fafc; padding: 10px; border-radius: 8px; border: 1px dashed #e2e8f0; margin-bottom: 8px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .badge-due-date { background: #fff1f2; color: #e11d48; border: 1px solid #fda4af; padding: 3px 8px; border-radius: 6px; font-size: 0.7rem; font-weight: 700; display: inline-flex; align-items: center; gap: 4px; margin-top: 5px; }
        .badge-submitted { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; padding: 3px 8px; border-radius: 6px; font-size: 0.7rem; font-weight: 700; display: inline-flex; align-items: center; gap: 4px; }
        .modal-dialog { display: flex; align-items: center; min-height: calc(100% - 1rem); }
        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 60px rgba(0,0,0,0.3); display: flex; flex-direction: column; overflow: hidden; height: auto; max-height: 85vh; }
        .modal-header-modern { background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); padding: 1.25rem; color: white; flex-shrink: 0; }
        .modal-header-modern h5 { font-size: 1.1rem; }
        .modal-body { padding: 0; background: #fff; overflow: hidden; display: flex; flex-direction: column; }
        .nav-tabs { padding: 0 1rem; border-bottom: 1px solid #e2e8f0; background: #f8fafc; flex-shrink: 0; }
        .nav-link { color: var(--text-light); font-weight: 600; border: none; padding: 10px 15px; border-bottom: 3px solid transparent; font-size: 0.85rem; }
        .nav-link.active { color: var(--primary-color); border-bottom-color: var(--primary-color); background: transparent; }
        .tab-content { overflow-y: auto; flex-grow: 1; display: flex; flex-direction: column; }
        .tab-pane { padding: 1.25rem; flex-grow: 1; display: flex; flex-direction: column; }
        .meta-container { display: flex; gap: 0.5rem; margin-bottom: 1rem; flex-wrap: wrap; }
        .meta-block { flex: 1; background: #f8fafc; padding: 8px; border-radius: 8px; border: 1px solid #e2e8f0; min-width: 120px; }
        .meta-label { font-size: 0.6rem; font-weight: 700; text-transform: uppercase; color: #64748b; display: block; margin-bottom: 2px; }
        .meta-value { font-size: 0.85rem; font-weight: 600; color: #1e293b; }
        .attach-link { display: block; font-size: 0.8rem; padding: 4px 8px; background: white; border: 1px solid #e2e8f0; border-radius: 6px; margin-top: 4px; text-decoration: none; color: #334155; }
        .attach-link:hover { border-color: var(--primary-color); color: var(--primary-color); }
        #modal-content-text { font-size: 0.85rem; line-height: 1.6; color: #334155; margin-bottom: 1rem; }
        #submission-section { margin-top: 15px; padding-top: 15px; border-top: 1px dashed #e2e8f0; }
        .submission-status-card { background: #f0fdf4; border: 1px solid #bbf7d0; padding: 10px; border-radius: 8px; text-align: center; color: #166534; font-weight: 600; margin-bottom: 10px; font-size: 0.85rem; }
        .upload-card { background: #ffffff; border: 2px dashed #cbd5e1; border-radius: 10px; padding: 15px; text-align: center; transition: border-color 0.2s; }
        .upload-card:hover { border-color: var(--primary-color); }
        .status-deadline-passed { background: #fef2f2; border: 1px solid #fecaca; padding: 10px; border-radius: 10px; text-align: center; color: #b91c1c; font-weight: 600; margin-bottom: 10px; font-size: 0.85rem; }
        .chat-area { flex-grow: 1; overflow-y: auto; display: flex; flex-direction: column; gap: 8px; padding: 0 0 1rem 0; }
        .chat-bubble { max-width: 85%; padding: 8px 12px; border-radius: 12px; font-size: 0.8rem; position: relative; }
        .chat-bubble .sender { font-size: 0.65rem; font-weight: 700; margin-bottom: 2px; display: block; }
        .chat-bubble .time { font-size: 0.6rem; opacity: 0.7; float: right; margin-top: 4px; margin-left: 8px; }
        .msg-me { align-self: flex-end; background: var(--primary-color); color: white; border-bottom-right-radius: 2px; }
        .msg-me .sender { color: #e0e7ff; }
        .msg-other { align-self: flex-start; background: #f1f5f9; color: #1e293b; border-bottom-left-radius: 2px; }
        .msg-teacher { border-left: 3px solid #dc2626; background: #fef2f2; }
        .msg-teacher .sender { color: #dc2626; }
        .msg-private { border: 1px solid #f59e0b; background: #fffbeb; color: #92400e; }
        .msg-private .sender { color: #b45309; }
        .chat-input-wrapper { display: flex; flex-direction: column; gap: 8px; border-top: 1px solid #e2e8f0; padding-top: 1rem; margin-top: auto; }
        .chat-actions { position: absolute; top: 2px; right: 5px; display: none; gap: 4px; }
        .chat-bubble:hover .chat-actions { display: flex; }
        .c-btn { width: 20px; height: 20px; border-radius: 50%; border: none; background: rgba(0,0,0,0.2); color: white; display: flex; align-items: center; justify-content: center; font-size: 0.6rem; cursor: pointer; }
        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
        .footer-item { font-size: 0.8rem; font-weight: 700; display: flex; align-items: center; gap: 5px; }
        .text-attach { color: #2563eb; }
        .text-comment { color: #64748b; }
        .card-footer-row { display: flex; gap: 12px; margin-top: auto; }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm" id="open-sidebar-mobile"><i class="fas fa-bars"></i></button>
                <div class="d-lg-none d-flex align-items-center justify-content-between flex-grow-1">
                    <h5 class="m-0 fw-bold text-dark">Announcements</h5>
                    <div class="avatar-circle shadow-sm"><img src="<?php echo htmlspecialchars($profile_pic); ?>"></div>
                </div>
                <div class="desktop-tools d-none d-lg-flex align-items-center w-100">
                    <h2 class="fw-bold text-dark m-0">Announcements Feed</h2>
                    <div class="d-flex align-items-center gap-3 ms-4 me-auto">
                        <div class="search-wrapper">
                            <i class="fas fa-search search-icon"></i>
                            <input type="text" id="searchAnnouncements" class="search-input" placeholder="Search announcements...">
                        </div>
                        <form method="GET"><select name="subject_filter" class="form-select filter-select shadow-sm" onchange="this.form.submit()">
                            <option value="0">All Subjects</option>
                            <?php foreach ($subjects_enrolled as $sub): ?>
                                <option value="<?php echo $sub['id']; ?>" <?php echo $filter_subject == $sub['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($sub['subject_name']); ?></option>
                            <?php endforeach; ?>
                        </select></form>
                        <form method="GET"><select name="type_filter" class="form-select filter-select shadow-sm" onchange="this.form.submit()">
                            <?php foreach ($allowed_types as $type): ?>
                                <option value="<?php echo $type; ?>" <?php echo $filter_type == $type ? 'selected' : ''; ?>><?php echo $type; ?></option>
                            <?php endforeach; ?>
                        </select></form>
                    </div>
                </div>
            </div>

            <div class="d-block d-lg-none mt-3 w-100">
                <form method="GET">
                <div class="row g-2">
                    <div class="col-12"><div class="search-wrapper w-100"><i class="fas fa-search search-icon"></i><input type="text" id="mobileSearchInput" class="search-input" placeholder="Search..."></div></div>
                    <div class="col-6"><select name="subject_filter" class="form-select filter-select h-100 shadow-sm ps-2" onchange="this.form.submit()"><option value="0">All Subjects</option><?php foreach ($subjects_enrolled as $sub): ?><option value="<?php echo $sub['id']; ?>" <?php echo $filter_subject == $sub['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($sub['subject_name']); ?></option><?php endforeach; ?></select></div>
                    <div class="col-6"><select name="type_filter" class="form-select filter-select h-100 shadow-sm ps-2" onchange="this.form.submit()"><?php foreach ($allowed_types as $type): ?><option value="<?php echo $type; ?>" <?php echo $filter_type == $type ? 'selected' : ''; ?>><?php echo $type; ?></option><?php endforeach; ?></select></div>
                </div>
                </form>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            <div class="row justify-content-center">
                <div class="col-lg-12">
                    <?php if(empty($announcements)): ?>
                        <div class="empty-state">
                            <i class="fas fa-bullhorn empty-icon"></i>
                            <h5>No Announcements Found</h5>
                        </div>
                    <?php else: ?>
                        <div id="announcementFeed" class="row g-4">
                        <?php foreach($announcements as $ann): 
                            $badge_color = match(explode(' / ', $ann['announcement_type'])[0]) {
                                'Schedule Update' => 'info', 'Assessment' => 'danger', 'Requirement' => 'success', 'Important' => 'warning', default => 'secondary'
                            };
                            
                            $my_comments = $comments_map[$ann['id']] ?? [];
                            // Count valid comments for the card preview
                            $comment_count = 0;
                            foreach($my_comments as $cm) {
                                if($cm['is_private'] == 0 || $cm['user_id'] == $user_id || ($cm['role'] == 'teacher' && $cm['recipient_id'] == $student_id)) {
                                    $comment_count++;
                                }
                            }
                            
                            $attach_count = count($attachments_map[$ann['id']] ?? []);

                            $ann_data = [
                                'id' => $ann['id'],
                                'title' => $ann['title'], 'content' => $ann['content'], 'author' => $ann['author'] ?? 'Admin', 'type' => $ann['announcement_type'],
                                'date' => date('M j, Y', strtotime($ann['publish_date'])), 'full_date' => date('M j, Y h:i A', strtotime($ann['publish_date'])),
                                'due_date_display' => !empty($ann['due_date']) ? date('M j, Y h:i A', strtotime($ann['due_date'])) : null,
                                'due_date_iso' => !empty($ann['due_date']) ? date('c', strtotime($ann['due_date'])) : null,
                                'is_submitted' => !empty($ann['submission_id']),
                                'submitted_at' => !empty($ann['submission_id']) ? date('M j, Y h:i A', strtotime($ann['submitted_at'])) : null,
                                'attachments' => $attachments_map[$ann['id']] ?? [],
                            ];
                        ?>
                        <div class="col-md-6 col-lg-6 col-xl-4 announcement-item">
                            <div class="clean-card" onclick="showModal(<?php echo htmlspecialchars(json_encode($ann_data), ENT_QUOTES, 'UTF-8'); ?>)">
                                <div class="card-body">
                                    <div class="card-top-row">
                                        <span class="request-date"><i class="far fa-calendar"></i> <?php echo $ann_data['date']; ?></span>
                                        <span class="badge bg-<?php echo $badge_color; ?> bg-opacity-10 text-<?php echo $badge_color; ?> rounded-pill px-2 py-1 border border-<?php echo $badge_color; ?> border-opacity-10"><?php echo htmlspecialchars($ann['announcement_type']); ?></span>
                                    </div>
                                    <h4 class="announcement-title text-truncate"><?php echo htmlspecialchars($ann['title']); ?></h4>
                                    
                                    <div class="mb-2">
                                        <?php if($ann_data['due_date_display']): ?>
                                            <span class="badge-due-date me-1"><i class="fas fa-clock"></i> Due: <?php echo date('M j, h:i A', strtotime($ann['due_date'])); ?></span>
                                        <?php endif; ?>
                                        <?php if($ann_data['is_submitted']): ?>
                                            <span class="badge-submitted"><i class="fas fa-check-circle"></i> Submitted</span>
                                        <?php endif; ?>
                                    </div>

                                    <span class="author-info">Posted by: <?php echo htmlspecialchars($ann['author'] ?? 'Admin'); ?></span>
                                    
                                    <div class="content-preview"><?php echo create_html_preview($ann['content'], 120); ?></div>
                                    
                                    <div class="card-footer-row">
                                        <?php if($attach_count > 0): ?>
                                            <div class="footer-item text-attach"><i class="fas fa-paperclip"></i> <?php echo $attach_count; ?> Attachment(s)</div>
                                        <?php endif; ?>
                                        <div class="footer-item text-comment">
                                            <i class="fas fa-comment-dots"></i> <span id="count-val-<?php echo $ann['id']; ?>"><?php echo $comment_count; ?></span> Comments
                                        </div>
                                    </div>

                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="announcementDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title" id="m-title"></h5>
                <p class="m-0 small opacity-75 d-none d-md-block" id="m-meta"></p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <ul class="nav nav-tabs" id="modalTabs">
                    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-overview">Overview</button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-chat">Discussion <span class="badge bg-danger rounded-pill ms-1" id="chat-badge" style="display:none">0</span></button></li>
                </ul>
                <div class="tab-content">
                    <div class="tab-pane fade show active" id="tab-overview">
                        <div class="meta-container">
                            <div class="meta-block"><span class="meta-label">Type</span><span class="meta-value" id="m-type"></span></div>
                            <div class="meta-block"><span class="meta-label">Due Date</span><span class="meta-value" id="m-due"></span></div>
                            <div class="meta-block" id="att-block" style="display:none"><span class="meta-label">Attachments</span><div id="m-attachments"></div></div>
                        </div>
                        <div id="modal-content-text"></div>
                        <div id="submission-section" style="display:none;">
                            <h5 class="mb-3 fw-bold text-dark"><i class="fas fa-file-upload me-2 text-success"></i> Submission <span id="modal-due-label" class="ms-2 badge bg-danger-subtle text-danger" style="display:none; font-size: 0.75rem;"></span></h5>
                            <div id="view-deadline-passed" style="display:none;"><div class="status-deadline-passed"><i class="fas fa-history fa-2x mb-2"></i><br>Deadline Passed<br><small class="text-muted">You can no longer submit work.</small></div></div>
                            <div id="view-submitted-ui" style="display:none;"><div class="submission-status-card"><i class="fas fa-check-circle fa-2x mb-2"></i><br>You have submitted your work.<br><small class="text-muted" id="submission-timestamp"></small></div><div class="text-center mt-3" id="submission-actions"><button type="button" class="btn btn-primary btn-sm me-2" onclick="toggleReupload()"><i class="fas fa-sync-alt me-1"></i> Replace File</button><button type="button" class="btn btn-danger btn-sm" onclick="confirmDelete()"><i class="fas fa-trash me-1"></i> Delete</button></div></div>
                            <form id="upload-form" action="submit_assessment.php" method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="announcement_id" id="form-ann-id">
                                <input type="hidden" name="action" value="upload">
                                <div class="upload-card mb-3"><label class="form-label fw-bold d-block text-start">Upload PDF File <span class="text-danger">*</span></label><input type="file" name="pdf_file" class="form-control" accept=".pdf" required><small class="text-muted d-block text-start mt-1">Maximum file size: 5MB</small></div>
                                <div class="mb-3"><label class="form-label fw-bold">Remarks / Comments (Optional)</label><textarea name="remarks" class="form-control" rows="2" placeholder="Add any specific notes..."></textarea></div>
                                <div class="text-end"><button type="button" class="btn btn-secondary btn-sm me-2" id="cancel-replace-btn" style="display:none;" onclick="cancelReplace()">Cancel</button><button type="submit" class="btn btn-success fw-bold px-4 py-2">Submit Work <i class="fas fa-paper-plane ms-2"></i></button></div>
                            </form>
                            <form id="delete-form" action="submit_assessment.php" method="POST" style="display:none;"><input type="hidden" name="action" value="delete"><input type="hidden" name="announcement_id" id="delete-ann-id"></form>
                        </div>
                    </div>
                    <div class="tab-pane fade" id="tab-chat">
                        <div class="chat-area" id="chat-list"></div>
                        <div class="chat-input-wrapper">
                            <form id="chat-form" class="w-100" onsubmit="sendComment(event)">
                                <div class="d-flex gap-2 align-items-center mb-2">
                                    <textarea name="comment" id="c-input" class="form-control" rows="1" placeholder="Type a comment..." style="resize:none" required></textarea>
                                    <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i></button>
                                </div>
                                <div class="form-check form-switch small">
                                    <input class="form-check-input" type="checkbox" id="privateSwitch" name="is_private" value="1">
                                    <label class="form-check-label text-muted" for="privateSwitch"><i class="fas fa-lock me-1"></i>Private Message (Teacher Only)</label>
                                </div>
                                <input type="hidden" name="ajax_action" id="c-action" value="add_comment">
                                <input type="hidden" name="announcement_id" id="c-ann-id">
                                <input type="hidden" name="comment_id" id="c-edit-id">
                                <button type="button" id="c-cancel" class="btn btn-secondary btn-sm mt-2" style="display:none" onclick="cancelEdit()">Cancel Edit</button>
                            </form>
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
    if (window.history.replaceState) {
        const url = new URL(window.location.href);
        if (url.searchParams.has('status')) {
            const status = url.searchParams.get('status');
            if(status === 'success') { Swal.fire({ icon: 'success', title: 'Success', text: 'Work submitted successfully!', timer: 2000, showConfirmButton: false }); }
            else if(status === 'deleted') { Swal.fire({ icon: 'success', title: 'Deleted', text: 'Submission deleted successfully.', timer: 2000, showConfirmButton: false }); }
            else if(status === 'error') { Swal.fire({ icon: 'error', title: 'Error', text: 'An error occurred.' }); }
            url.searchParams.delete('status');
            window.history.replaceState(null, '', url.toString());
        }
    }

    const commentsMap = <?php echo json_encode($comments_map); ?>;
    const myId = <?php echo $user_id; ?>;
    const studentId = <?php echo $student_id; ?>; // Needed for filtering
    let currAnn = 0;

    const searchInput = document.getElementById('searchAnnouncements');
    const mobileSearchInput = document.getElementById('mobileSearchInput');
    function filterItems(e) {
        let filter = e.target.value.toLowerCase();
        document.querySelectorAll('.announcement-item').forEach(item => {
            let text = item.textContent.toLowerCase();
            item.style.display = text.includes(filter) ? 'block' : 'none';
        });
    }
    if(searchInput) searchInput.addEventListener('keyup', filterItems);
    if(mobileSearchInput) mobileSearchInput.addEventListener('keyup', filterItems);

    function showModal(data) {
        currAnn = data.id;

        // --- AUDIT TRAIL: VIEW ANNOUNCEMENT ---
        const fd = new FormData();
        fd.append('ajax_action', 'view_announcement');
        fd.append('announcement_id', data.id);
        fetch('student_announcements.php', { method: 'POST', body: fd }).catch(err => console.error(err));
        // --------------------------------------

        const m = new bootstrap.Modal(document.getElementById('announcementDetailModal'));
        document.getElementById('m-title').textContent = data.title;
        document.getElementById('m-meta').textContent = `Posted by ${data.author} • ${data.full_date}`;
        document.getElementById('m-type').innerHTML = `<span class="badge bg-secondary">${data.type}</span>`;
        document.getElementById('m-due').textContent = data.due_date_display || 'None';
        document.getElementById('m-due').className = data.due_date_display ? 'meta-value text-danger' : 'meta-value text-muted';
        
        const attDiv = document.getElementById('m-attachments');
        attDiv.innerHTML = '';
        if(data.attachments.length > 0) {
            document.getElementById('att-block').style.display = 'block';
            data.attachments.forEach(f => { attDiv.innerHTML += `<a href="${f.file_path}" target="_blank" class="attach-link text-truncate"><i class="fas fa-file-pdf me-1 text-danger"></i>${f.file_name}</a>`; });
        } else { document.getElementById('att-block').style.display = 'none'; }

        document.getElementById('modal-content-text').innerHTML = data.content;

        const subSec = document.getElementById('submission-section');
        const uploadForm = document.getElementById('upload-form');
        const viewUi = document.getElementById('view-submitted-ui');
        const deadlineUi = document.getElementById('view-deadline-passed');
        const modalDueLabel = document.getElementById('modal-due-label');
        
        document.getElementById('form-ann-id').value = data.id;
        document.getElementById('delete-ann-id').value = data.id;

        if (data.type.includes('Assessment')) {
            subSec.style.display = 'block';
            modalDueLabel.style.display = data.due_date_display ? 'inline-block' : 'none';
            let isPastDue = false;
            if (data.due_date_iso) {
                if (new Date() > new Date(data.due_date_iso)) isPastDue = true;
            }
            modalDueLabel.textContent = isPastDue ? 'Deadline Passed' : (data.due_date_display ? 'Due: ' + data.due_date_display : '');
            viewUi.style.display = 'none'; uploadForm.style.display = 'none'; deadlineUi.style.display = 'none';

            if (data.is_submitted) {
                viewUi.style.display = 'block';
                document.getElementById('submission-timestamp').textContent = 'Submitted on: ' + data.submitted_at;
                if (isPastDue) document.getElementById('submission-actions').style.display = 'none';
                else document.getElementById('submission-actions').style.display = 'block';
            } else {
                if (isPastDue) deadlineUi.style.display = 'block';
                else uploadForm.style.display = 'block';
            }
        } else { subSec.style.display = 'none'; }

        document.getElementById('c-ann-id').value = data.id;
        renderChat(data.id);
        const triggerFirstTabEl = document.querySelector('button[data-bs-target="#tab-overview"]');
        bootstrap.Tab.getInstance(triggerFirstTabEl)?.show() || new bootstrap.Tab(triggerFirstTabEl).show();
        m.show();
    }

    function renderChat(id) {
        const list = document.getElementById('chat-list');
        const badge = document.getElementById('chat-badge');
        const comments = commentsMap[id] || [];
        list.innerHTML = '';
        
        // Filter logic for badge/display
        let validComments = comments.filter(c => {
            if (c.is_private == 0) return true; // Public
            if (parseInt(c.user_id) === myId) return true; // My comment
            if (c.role === 'teacher' && parseInt(c.recipient_id) === studentId) return true; // Teacher reply to ME
            return false;
        });

        badge.textContent = validComments.length;
        badge.style.display = validComments.length ? 'inline-block' : 'none';

        if(validComments.length === 0) { list.innerHTML = '<div class="text-center text-muted small mt-4">No comments yet.</div>'; return; }
        validComments.forEach(c => { appendBubble(c); });
        setTimeout(() => list.scrollTop = list.scrollHeight, 200);
    }

    function appendBubble(c) {
        // Double check safety filter (redundant but good)
        if(c.is_private == 1) {
            const isMe = parseInt(c.user_id) === myId;
            const isTeacherReply = (c.role === 'teacher' && parseInt(c.recipient_id) === studentId);
            if (!isMe && !isTeacherReply) return;
        }

        const isMe = parseInt(c.user_id) === myId;
        const isTeacher = c.role === 'teacher';
        const isPrivate = c.is_private == 1;
        
        const div = document.createElement('div');
        div.className = `chat-bubble ${isMe ? 'msg-me' : (isTeacher ? 'msg-other msg-teacher' : 'msg-other')} ${isPrivate ? 'msg-private' : ''}`;
        div.id = `bubble-${c.id}`;

        let actions = '';
        if(isMe) {
            actions = `<div class="chat-actions">
                <button class="c-btn" onclick="editMode(${c.id}, '${c.comment.replace(/'/g, "\\'")}')"><i class="fas fa-pencil-alt"></i></button>
                <button class="c-btn" onclick="deleteComm(${c.id})"><i class="fas fa-trash"></i></button>
            </div>`;
        }
        let privateIcon = isPrivate ? '<i class="fas fa-lock me-1" title="Private"></i>' : '';
        div.innerHTML = `${actions}<span class="sender">${privateIcon} ${isTeacher ? '<i class="fas fa-chalkboard-teacher me-1"></i>' : ''}${c.full_name}</span><div id="txt-${c.id}">${c.comment}</div><span class="time">${c.time_formatted || 'Just now'}</span>`;
        document.getElementById('chat-list').appendChild(div);
    }

    function sendComment(e) {
        e.preventDefault();
        const fd = new FormData(document.getElementById('chat-form'));
        fetch('student_announcements.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if(res.status === 'success') {
                if(document.getElementById('c-action').value === 'add_comment') {
                    if(!commentsMap[currAnn]) commentsMap[currAnn] = [];
                    commentsMap[currAnn].push(res.data);
                    
                    renderChat(currAnn); // Re-render to sort and count correctly
                    
                    // Real-Time Update on Main Card
                    const cardCount = document.getElementById(`count-val-${currAnn}`);
                    if(cardCount) cardCount.textContent = parseInt(cardCount.textContent || 0) + 1;

                } else {
                    const id = document.getElementById('c-edit-id').value;
                    document.getElementById(`txt-${id}`).textContent = res.comment;
                    // Persist Edit
                    const cObj = commentsMap[currAnn].find(c => c.id == id);
                    if(cObj) cObj.comment = res.comment;
                    cancelEdit();
                }
                document.getElementById('c-input').value = '';
            }
        });
    }

    function editMode(id, txt) {
        document.getElementById('c-action').value = 'edit_comment';
        document.getElementById('c-edit-id').value = id;
        document.getElementById('c-input').value = txt;
        document.getElementById('c-cancel').style.display = 'inline-block';
        document.getElementById('c-input').focus();
    }
    function cancelEdit() {
        document.getElementById('c-action').value = 'add_comment';
        document.getElementById('c-input').value = '';
        document.getElementById('c-cancel').style.display = 'none';
    }
    function deleteComm(id) {
        Swal.fire({ title: 'Delete comment?', text: "You can't undo this!", icon: 'warning', showCancelButton: true, confirmButtonColor: '#d33', confirmButtonText: 'Delete' }).then((result) => {
            if (result.isConfirmed) {
                const fd = new FormData();
                fd.append('ajax_action', 'delete_comment');
                fd.append('comment_id', id);
                fetch('student_announcements.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if(res.status === 'success') {
                        // Persist Delete
                        commentsMap[currAnn] = commentsMap[currAnn].filter(c => c.id != id);
                        renderChat(currAnn); // Re-render

                        // Real-Time Update on Main Card
                        const cardCount = document.getElementById(`count-val-${currAnn}`);
                        if(cardCount) cardCount.textContent = Math.max(0, parseInt(cardCount.textContent || 0) - 1);
                    }
                });
            }
        });
    }

    function toggleReupload() { document.getElementById('upload-form').style.display = 'block'; document.getElementById('view-submitted-ui').style.display = 'none'; document.getElementById('cancel-replace-btn').style.display = 'inline-block'; }
    function cancelReplace() { document.getElementById('upload-form').style.display = 'none'; document.getElementById('view-submitted-ui').style.display = 'block'; document.getElementById('cancel-replace-btn').style.display = 'none'; }
    function confirmDelete() { Swal.fire({ title: 'Are you sure?', text: "You won't be able to revert this!", icon: 'warning', showCancelButton: true, confirmButtonColor: '#d33', confirmButtonText: 'Yes, delete it!' }).then((result) => { if (result.isConfirmed) { document.getElementById('delete-form').submit(); } }); }
    document.getElementById("open-sidebar-mobile").onclick = () => { document.getElementById("sidebar-wrapper").classList.toggle("active"); };
</script>
</body>
</html>