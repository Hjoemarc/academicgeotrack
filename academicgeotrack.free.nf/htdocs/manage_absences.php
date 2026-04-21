<?php
// manage_absences.php
session_start();

// --- CONFIGURATION ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

// --- AUTHENTICATION CHECK ---
// Allow both 'admin' and 'teacher' roles
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

// --- DATABASE CONNECTION ---
require_once 'connection_db.php'; 

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$user_name = $_SESSION['full_name'] ?? 'User';

// --- DATE RANGE & INPUT FILTERING ---
$default_end_date = date('Y-m-d');
$default_start_date = date('Y-m-d', strtotime('first day of previous month')); 

$filter_status = filter_input(INPUT_GET, 'status', FILTER_SANITIZE_SPECIAL_CHARS) ?? 'Pending';
$filter_subject_id = filter_input(INPUT_GET, 'subject_id', FILTER_VALIDATE_INT);
$filter_start_date = filter_input(INPUT_GET, 'start_date', FILTER_SANITIZE_SPECIAL_CHARS) ?? $default_start_date;
$filter_end_date = filter_input(INPUT_GET, 'end_date', FILTER_SANITIZE_SPECIAL_CHARS) ?? $default_end_date;

$valid_statuses = ['Pending', 'Approved', 'Rejected'];
if (!in_array($filter_status, $valid_statuses)) $filter_status = 'Pending';

// --- PROCESS ACTION (Approve/Reject/Cancel) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_id']) && isset($_POST['action'])) {
    $request_id = filter_input(INPUT_POST, 'request_id', FILTER_VALIDATE_INT);
    $action = filter_input(INPUT_POST, 'action', FILTER_SANITIZE_SPECIAL_CHARS); 
    $admin_notes = trim(filter_input(INPUT_POST, 'admin_notes', FILTER_SANITIZE_SPECIAL_CHARS) ?? '');
    
    // Fetch details (AND validate ownership if teacher)
    $sql_fetch = "
        SELECT ar.student_id, ar.subject_id, ar.absence_date, ar.created_at, 
               st.student_id AS student_id_number, s.subject_code, s.teacher_id, 
               st.year_id, st.section_id
        FROM absence_requests ar
        JOIN students st ON ar.student_id = st.id
        JOIN subjects s ON ar.subject_id = s.id
        WHERE ar.id = ?
    ";
    
    // If user is a teacher, restrict fetch to their subjects only for security
    $fetch_params = [$request_id];
    if ($user_role === 'teacher') {
        $sql_fetch .= " AND s.teacher_id = ?";
        $fetch_params[] = $user_id;
    }

    $stmt_fetch = $conn->prepare($sql_fetch);
    // Bind dynamically based on role
    if($user_role === 'teacher') {
        $stmt_fetch->bind_param("ii", $request_id, $user_id);
    } else {
        $stmt_fetch->bind_param("i", $request_id);
    }
    
    $stmt_fetch->execute();
    $request_details = $stmt_fetch->get_result()->fetch_assoc();
    $stmt_fetch->close();

    if ($request_details && in_array($action, ['approve', 'reject'])) {
        $new_status = ($action === 'approve') ? 'Approved' : 'Rejected'; 
        $is_approved = ($action === 'approve'); 
        
        // 1. Update request status
        $stmt_update = $conn->prepare("UPDATE absence_requests SET status = ?, admin_notes = ? WHERE id = ?");
        $stmt_update->bind_param("ssi", $new_status, $admin_notes, $request_id);
        $stmt_update->execute();
        $stmt_update->close();

        // 2. Update/Insert attendance record
        $attendance_status = $is_approved ? 'Excused' : 'Absent'; 
        $log_prefix = $is_approved ? 'EXCUSED: ' : 'REJECTED: ';
        $attendance_note = $log_prefix . ($admin_notes ?: "Request #{$request_id} processed.");
        
        // A. Attempt Update existing record
        $stmt_att_upd = $conn->prepare("
            UPDATE attendance_records 
            SET status = ?, notes = ?
            WHERE student_id = ? AND subject_id = ? AND attendance_date = ? 
                AND (status IN ('Absent', 'Late', 'Excused'))
        ");
        $stmt_att_upd->bind_param("ssiis", $attendance_status, $attendance_note, $request_details['student_id'], $request_details['subject_id'], $request_details['absence_date']);
        $stmt_att_upd->execute();
        
        // B. Insert if not exists
        if ($stmt_att_upd->affected_rows == 0) {
            // Check if record exists first to avoid dupes if update failed due to same values
            $check_exist = $conn->prepare("SELECT id FROM attendance_records WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
            $check_exist->bind_param("iis", $request_details['student_id'], $request_details['subject_id'], $request_details['absence_date']);
            $check_exist->execute();
            if($check_exist->get_result()->num_rows == 0) {
                $stmt_ins = $conn->prepare("INSERT INTO attendance_records (student_id, subject_id, attendance_date, status, notes, year_id, section_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt_ins->bind_param("iissiii", $request_details['student_id'], $request_details['subject_id'], $request_details['absence_date'], $attendance_status, $attendance_note, $request_details['year_id'], $request_details['section_id']);
                $stmt_ins->execute();
                $stmt_ins->close();
            }
            $check_exist->close();
        }
        $stmt_att_upd->close();

        $_SESSION['swal_success'] = $is_approved ? "Request Approved Successfully" : "Request Rejected Successfully";

    } elseif ($action === 'cancel' && $request_details) {
        $stmt_delete = $conn->prepare("DELETE FROM absence_requests WHERE id = ? AND status = 'Pending'");
        $stmt_delete->bind_param("i", $request_id);
        $stmt_delete->execute();
        
        if ($stmt_delete->affected_rows > 0) {
            $_SESSION['swal_info'] = "Request Cancelled & Deleted";
        } else {
            $_SESSION['swal_error'] = "Could not cancel request.";
        }
        $stmt_delete->close();
    } elseif (!$request_details) {
        $_SESSION['swal_error'] = "Action failed: Request not found or access denied.";
    } else {
        $_SESSION['swal_error'] = "Invalid action.";
    }
    
    // Redirect
    $redirect_url = "manage_absences.php?status=" . urlencode($filter_status) . 
                    "&start_date=" . urlencode($filter_start_date) . 
                    "&end_date=" . urlencode($filter_end_date) . 
                    ($filter_subject_id ? "&subject_id={$filter_subject_id}" : '');
    header("Location: " . $redirect_url);
    exit;
}

// --- FETCH SUBJECTS FOR FILTER ---
// If teacher, only fetch their subjects. If admin, fetch all active.
$subjects_list = [];
if ($user_role === 'teacher') {
    $stmt_sub = $conn->prepare("SELECT id, subject_code, subject_name FROM subjects WHERE teacher_id = ? AND status = 'active' ORDER BY subject_code");
    $stmt_sub->bind_param("i", $user_id);
} else {
    $stmt_sub = $conn->prepare("SELECT id, subject_code, subject_name FROM subjects WHERE status = 'active' ORDER BY subject_code");
}
$stmt_sub->execute();
$res_sub = $stmt_sub->get_result();
while ($row = $res_sub->fetch_assoc()) {
    $subjects_list[] = $row;
}
$stmt_sub->close();


// --- FETCH REQUESTS ---
$requests = [];
$sql = "
    SELECT 
        ar.id, s.subject_code, s.subject_name, ar.absence_date, ar.created_at, ar.absence_type, ar.reason, ar.status, ar.admin_notes,
        st.full_name AS student_details, st.student_id AS student_id_number, 
        st.year_id, st.section_id, sec.section_name
    FROM absence_requests ar
    JOIN subjects s ON ar.subject_id = s.id
    JOIN students st ON ar.student_id = st.id
    JOIN sections sec ON st.section_id = sec.id 
    WHERE ar.status = ? 
      AND ar.absence_date BETWEEN ? AND ? 
";

// Setup params for binding
$types = "sss"; // status, start, end
$params = [&$filter_status, &$filter_start_date, &$filter_end_date];

// Filter by Subject (Dropdown)
if ($filter_subject_id) {
    $sql .= " AND ar.subject_id = ?";
    $types .= "i";
    $params[] = &$filter_subject_id;
}

// Filter by Teacher (Role Restriction)
if ($user_role === 'teacher') {
    $sql .= " AND s.teacher_id = ?";
    $types .= "i";
    $params[] = &$user_id;
}

$sql .= " ORDER BY ar.absence_date DESC";

$stmt = $conn->prepare($sql);
// Call bind_param dynamically with spread operator
call_user_func_array([$stmt, 'bind_param'], array_merge([$types], $params));

$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $requests[] = $row;
}
$stmt->close();

// Helper for type display
function formatAbsenceType($type) {
    if (strpos($type, 'Absence') !== false) return 'Excused Absence';
    if (strpos($type, 'Missing') !== false) return 'Missed Filing';
    return $type;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Absences - GeoTrack</title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            --primary-color: #4f46e5;
            --primary-hover: #4338ca;
            --secondary-bg: #f8fafc;
            --text-main: #1e293b;
            --text-light: #64748b;
            --card-border: #e2e8f0;
        }

        body { background-color: #f1f5f9; font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); overflow-x: hidden; }

        /* --- LAYOUT WRAPPER --- */
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        #sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; background: rgba(0,0,0,0.4); z-index: 1040; }
        #sidebar-overlay.active { display: block; }
        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; } }

        /* --- NAVBAR STYLING --- */
        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .search-wrapper { position: relative; width: 100%; max-width: 320px; }
        .search-input {
            width: 100%; padding: 10px 15px 10px 42px; border-radius: 50px; border: 1px solid #e2e8f0;
            background: #f8fafc; font-size: 0.95rem; transition: all 0.2s;
        }
        .search-input:focus { background: white; border-color: var(--primary-color); outline: none; box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 0.9rem; pointer-events: none; }
        
        /* --- CARD DESIGN --- */
        .clean-card {
            background: white; border: 1px solid var(--card-border); border-radius: 16px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02); overflow: hidden;
        }
        
        /* --- FILTERS --- */
        .filter-bar {
            background: #f8fafc; padding: 1.25rem; border-bottom: 1px solid var(--card-border);
        }
        .form-label-sm { font-size: 0.75rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 0.25rem; }
        .form-control-sm, .form-select-sm { border-radius: 8px; border: 1px solid #e2e8f0; padding: 0.5rem 0.75rem; }
        
        /* --- TABLE STYLING --- */
        .table-custom th { 
            background: white; color: #64748b; font-weight: 700; text-transform: uppercase; font-size: 0.75rem; 
            letter-spacing: 0.5px; border-bottom: 2px solid #f1f5f9; padding: 1rem;
        }
        .table-custom td { padding: 1rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; }
        .table-custom tr:last-child td { border-bottom: none; }
        .table-custom tr:hover td { background-color: #f8fafc; cursor: pointer; }
        
        /* --- STATUS BADGES --- */
        .badge-status { padding: 0.5em 0.8em; border-radius: 50px; font-weight: 600; font-size: 0.75rem; display: inline-flex; align-items: center; gap: 6px; }
        .badge-pending { background-color: #fff7ed; color: #c2410c; border: 1px solid #ffedd5; }
        .badge-approved { background-color: #f0fdf4; color: #15803d; border: 1px solid #dcfce7; }
        .badge-rejected { background-color: #fef2f2; color: #b91c1c; border: 1px solid #fee2e2; }

        /* --- MODAL STYLING --- */
        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); overflow: hidden; }
        .modal-header-modern {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            padding: 2rem; border: none; position: relative; color: white;
        }
        .modal-header-modern h5 { font-weight: 800; font-size: 1.5rem; position: relative; z-index: 2; margin: 0; }
        .modal-header-modern::after {
            content: '\f2b9'; font-family: "Font Awesome 6 Free"; font-weight: 900;
            position: absolute; right: -20px; bottom: -30px; font-size: 140px;
            opacity: 0.12; transform: rotate(-15deg); pointer-events: none; z-index: 1;
        }
        .btn-close-white { opacity: 0.8; z-index: 3; }
        .modal-body { padding: 2rem; background: #fff; }
        
        .info-group label { font-size: 0.75rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; display: block; margin-bottom: 4px; }
        .info-group p { font-size: 1rem; font-weight: 600; color: var(--text-main); margin-bottom: 1rem; }
        .reason-box { background: #f8fafc; padding: 1rem; border-radius: 12px; border: 1px solid #e2e8f0; color: #475569; font-style: italic; }

        .btn-action { width: 100%; padding: 10px; border-radius: 50px; font-weight: 700; font-size: 0.95rem; border: none; transition: transform 0.2s; }
        .btn-action:hover { transform: translateY(-2px); }
        .btn-approve { background: #10b981; color: white; }
        .btn-reject { background: #ef4444; color: white; }
        .btn-cancel { background: #f59e0b; color: white; }
        .btn-disabled { background: #e2e8f0; color: #94a3b8; cursor: not-allowed; transform: none !important; }

        @media (max-width: 768px) {
            .table-custom thead { display: none; }
            .table-custom tr { display: block; border-bottom: 1px solid #e2e8f0; padding: 1rem; }
            .table-custom td { display: flex; justify-content: space-between; padding: 0.25rem 0; border: none; }
            .table-custom td::before { content: attr(data-label); font-weight: 700; color: #64748b; font-size: 0.85rem; }
        }
    </style>
</head>
<body>

<div id="sidebar-overlay"></div>
<div class="d-flex" id="wrapper">
    
    <?php include 'sidebar.php'; ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100 gap-3">
                <button class="btn btn-light d-md-none rounded-circle shadow-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                
                <div class="d-none d-md-block">
                    <h5 class="fw-bold m-0 text-dark">Absence Management</h5>
                </div>

                <div class="search-wrapper ms-auto me-3 d-none d-sm-block">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="liveSearch" class="search-input" placeholder="Search student name...">
                </div>

                <div class="d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($user_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;"><?php echo ucfirst($user_role); ?></div>
                    </div>
                    <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px;">
                        <?php echo strtoupper(substr($user_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
            
            <div class="w-100 mt-3 d-sm-none">
                <div class="search-wrapper w-100">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="liveSearchMobile" class="search-input" placeholder="Search student name...">
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="clean-card mb-4">
                <form method="GET" action="manage_absences.php" class="filter-bar">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-3 col-sm-6">
                            <label class="form-label-sm">Start Date</label>
                            <input type="date" name="start_date" class="form-control form-control-sm" value="<?= htmlspecialchars($filter_start_date); ?>">
                        </div>
                        <div class="col-md-3 col-sm-6">
                            <label class="form-label-sm">End Date</label>
                            <input type="date" name="end_date" class="form-control form-control-sm" value="<?= htmlspecialchars($filter_end_date); ?>">
                        </div>
                        <div class="col-md-2 col-sm-6">
                            <label class="form-label-sm">Status</label>
                            <select name="status" class="form-select form-select-sm">
                                <?php foreach ($valid_statuses as $st): ?>
                                    <option value="<?= $st; ?>" <?= $filter_status === $st ? 'selected' : ''; ?>><?= $st; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-6">
                            <label class="form-label-sm">Subject</label>
                            <select name="subject_id" class="form-select form-select-sm">
                                <option value="">All Subjects</option>
                                <?php foreach ($subjects_list as $sub): ?>
                                    <option value="<?= $sub['id']; ?>" <?= (int)$filter_subject_id === (int)$sub['id'] ? 'selected' : ''; ?>>
                                        <?= htmlspecialchars($sub['subject_code']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 col-12 d-grid">
                            <button type="submit" class="btn btn-primary btn-sm fw-bold rounded-pill" style="padding: 0.6rem;">
                                <i class="fas fa-filter me-1"></i> Apply
                            </button>
                        </div>
                    </div>
                </form>

                <div class="table-responsive">
                    <?php if (empty($requests)): ?>
                        <div class="text-center py-5">
                            <i class="fas fa-inbox text-muted opacity-25" style="font-size: 4rem;"></i>
                            <h5 class="fw-bold mt-3 text-muted">No requests found</h5>
                            <p class="small text-muted">Try adjusting your filters.</p>
                        </div>
                    <?php else: ?>
                        <table class="table table-custom mb-0" id="requestsTable">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Subject / Section</th>
                                    <th>Absence Date</th>
                                    <th>Filed</th>
                                    <th>Type</th>
                                    <th>Status</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($requests as $req): 
                                    $statusClass = match($req['status']) {
                                        'Approved' => 'badge-approved',
                                        'Rejected' => 'badge-rejected',
                                        default => 'badge-pending'
                                    };
                                    $iconClass = match($req['status']) {
                                        'Approved' => 'fa-check',
                                        'Rejected' => 'fa-times',
                                        default => 'fa-clock'
                                    };
                                ?>
                                <tr onclick='openModal(<?= htmlspecialchars(json_encode($req), ENT_QUOTES, 'UTF-8'); ?>)'>
                                    <td data-label="Student">
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($req['student_details']); ?></div>
                                        <div class="small text-muted"><?= htmlspecialchars($req['student_id_number']); ?></div>
                                    </td>
                                    <td data-label="Subject">
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($req['subject_code']); ?></div>
                                        <div class="small text-muted"><?= htmlspecialchars($req['section_name']); ?></div>
                                    </td>
                                    <td data-label="Absence Date" class="fw-bold text-dark">
                                        <?= date('M j, Y', strtotime($req['absence_date'])); ?>
                                    </td>
                                    <td data-label="Filed">
                                        <?= date('M j, g:i A', strtotime($req['created_at'])); ?>
                                    </td>
                                    <td data-label="Type">
                                        <span class="badge bg-light text-dark border fw-normal">
                                            <?= htmlspecialchars(formatAbsenceType($req['absence_type'])); ?>
                                        </span>
                                    </td>
                                    <td data-label="Status">
                                        <span class="badge-status <?= $statusClass; ?>">
                                            <i class="fas <?= $iconClass; ?>"></i> <?= $req['status']; ?>
                                        </span>
                                    </td>
                                    <td data-label="Action" class="text-end">
                                        <button class="btn btn-light btn-sm text-primary rounded-circle shadow-sm" style="width:32px; height:32px;">
                                            <i class="fas fa-chevron-right"></i>
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="requestModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title">Review Request</h5>
                <p>Absence justification details</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 mb-4">
                    <div class="col-6">
                        <div class="info-group">
                            <label>Student</label>
                            <p id="m_student"></p>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="info-group">
                            <label>Subject</label>
                            <p id="m_subject"></p>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="info-group">
                            <label>Absence Date</label>
                            <p id="m_date"></p>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="info-group">
                            <label>Current Status</label>
                            <div id="m_status_badge"></div>
                        </div>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="form-label-sm">Student's Reason</label>
                    <div class="reason-box">
                        <i class="fas fa-quote-left me-2 opacity-50"></i>
                        <span id="m_reason"></span>
                    </div>
                </div>

                <form id="actionForm" method="POST">
                    <input type="hidden" name="request_id" id="m_id">
                    <input type="hidden" name="action" id="m_action">
                    
                    <input type="hidden" name="status" value="<?= htmlspecialchars($filter_status); ?>">
                    <input type="hidden" name="subject_id" value="<?= htmlspecialchars($filter_subject_id); ?>">
                    <input type="hidden" name="start_date" value="<?= htmlspecialchars($filter_start_date); ?>">
                    <input type="hidden" name="end_date" value="<?= htmlspecialchars($filter_end_date); ?>">

                    <div class="mb-4">
                        <label class="form-label-sm">Admin Notes / Feedback</label>
                        <textarea name="admin_notes" id="m_admin_notes" class="form-control" rows="3" placeholder="Required if rejecting..."></textarea>
                    </div>

                    <div id="actionButtons" class="row g-2">
                        <div class="col-4">
                            <button type="button" onclick="submitModal('approve')" class="btn-action btn-approve shadow-sm">
                                <i class="fas fa-check me-1"></i> Approve
                            </button>
                        </div>
                        <div class="col-4">
                            <button type="button" onclick="submitModal('reject')" class="btn-action btn-reject shadow-sm">
                                <i class="fas fa-times me-1"></i> Reject
                            </button>
                        </div>
                        <div class="col-4">
                            <button type="button" onclick="submitModal('cancel')" class="btn-action btn-cancel shadow-sm">
                                <i class="fas fa-trash me-1"></i> Cancel
                            </button>
                        </div>
                    </div>
                    <div id="viewOnlyMsg" class="text-center text-muted small mt-3" style="display:none;">
                        <i class="fas fa-lock me-1"></i> This request has been processed. View-only.
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // Sidebar Toggle
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("wrapper");
    const overlay = document.getElementById("sidebar-overlay");
    if(toggleButton){
        toggleButton.onclick = function () { 
            document.getElementById("sidebar-wrapper").classList.toggle("toggled"); 
            overlay.classList.toggle("active"); 
        };
        overlay.onclick = function () { 
            document.getElementById("sidebar-wrapper").classList.remove("toggled"); 
            overlay.classList.remove("active"); 
        };
    }

    // Modal Logic
    const modal = new bootstrap.Modal(document.getElementById('requestModal'));
    
    function openModal(data) {
        document.getElementById('m_id').value = data.id;
        document.getElementById('m_student').textContent = data.student_details;
        document.getElementById('m_subject').textContent = data.subject_code + ' - ' + data.section_name;
        document.getElementById('m_date').textContent = new Date(data.absence_date).toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'});
        document.getElementById('m_reason').textContent = data.reason || 'No reason provided.';
        document.getElementById('m_admin_notes').value = data.admin_notes || '';

        // Status Badge
        const badgeDiv = document.getElementById('m_status_badge');
        let badgeClass = data.status === 'Approved' ? 'badge-approved' : (data.status === 'Rejected' ? 'badge-rejected' : 'badge-pending');
        let icon = data.status === 'Approved' ? 'fa-check' : (data.status === 'Rejected' ? 'fa-times' : 'fa-clock');
        badgeDiv.innerHTML = `<span class="badge-status ${badgeClass}"><i class="fas ${icon}"></i> ${data.status}</span>`;

        // Action Buttons State
        const btnContainer = document.getElementById('actionButtons');
        const viewOnlyMsg = document.getElementById('viewOnlyMsg');
        const notesField = document.getElementById('m_admin_notes');

        if (data.status === 'Pending') {
            btnContainer.style.display = 'flex';
            viewOnlyMsg.style.display = 'none';
            notesField.readOnly = false;
        } else {
            btnContainer.style.display = 'none';
            viewOnlyMsg.style.display = 'block';
            notesField.readOnly = true;
        }

        modal.show();
    }

    function submitModal(action) {
        const notes = document.getElementById('m_admin_notes').value.trim();
        if (action === 'reject' && !notes) {
            Swal.fire({icon: 'warning', title: 'Note Required', text: 'Please provide a reason for rejection.'});
            return;
        }
        if (action === 'cancel') {
            Swal.fire({
                title: 'Are you sure?', text: "This will delete the request permanently.", icon: 'warning',
                showCancelButton: true, confirmButtonColor: '#f59e0b', confirmButtonText: 'Yes, delete it'
            }).then((result) => {
                if (result.isConfirmed) {
                    document.getElementById('m_action').value = action;
                    document.getElementById('actionForm').submit();
                }
            });
            return;
        }

        document.getElementById('m_action').value = action;
        document.getElementById('actionForm').submit();
    }

    // Live Search
    function liveSearch(inputInfo) {
        const input = document.getElementById(inputInfo.id);
        const filter = input.value.toUpperCase();
        const table = document.getElementById("requestsTable");
        const tr = table.getElementsByTagName("tr");

        for (let i = 1; i < tr.length; i++) { // Start at 1 to skip header
            let td = tr[i].getElementsByTagName("td")[0]; // First col is student
            if (td) {
                let txtValue = td.textContent || td.innerText;
                if (txtValue.toUpperCase().indexOf(filter) > -1) {
                    tr[i].style.display = "";
                } else {
                    tr[i].style.display = "none";
                }
            }
        }
    }
    
    document.getElementById('liveSearch').addEventListener('keyup', function() { liveSearch({id: 'liveSearch'}); });
    if(document.getElementById('liveSearchMobile')) {
        document.getElementById('liveSearchMobile').addEventListener('keyup', function() { liveSearch({id: 'liveSearchMobile'}); });
    }

    // SweetAlert2 Triggers from PHP Session
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({icon: 'success', title: 'Success', text: '<?= $_SESSION['swal_success']; ?>', timer: 2000, showConfirmButton: false});
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({icon: 'error', title: 'Error', text: '<?= $_SESSION['swal_error']; ?>'});
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_info'])): ?>
        Swal.fire({icon: 'info', title: 'Info', text: '<?= $_SESSION['swal_info']; ?>'});
        <?php unset($_SESSION['swal_info']); ?>
    <?php endif; ?>

</script>
</body>
</html>