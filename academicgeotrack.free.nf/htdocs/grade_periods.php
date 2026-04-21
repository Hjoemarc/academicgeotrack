<?php
// grade_periods.php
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

// Default Grading Periods (for quick selection)
$default_periods = ['Pre-Lim', 'Midterm', 'Pre-Final', 'Final'];

// --- HANDLE ALERTS ---
$alert_type = ""; 
$alert_message = "";
if (isset($_SESSION['alert_type']) && isset($_SESSION['alert_message'])) {
    $alert_type = $_SESSION['alert_type'];
    $alert_message = $_SESSION['alert_message'];
    unset($_SESSION['alert_type']);
    unset($_SESSION['alert_message']);
}

// Function to calculate the current total weight for a subject
function getCurrentTotalWeight($conn, $subject_id) {
    $stmt = $conn->prepare("SELECT SUM(weight) as total FROM grade_periods WHERE subject_id = ?");
    $stmt->bind_param("i", $subject_id);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($result['total'] ?? 0);
}

// Function to fetch all periods for a subject
function getPeriodsForSubject($conn, $subject_id, $teacher_id) {
    $period_list = [];
    $sql = "SELECT id, period_name, description, weight, status FROM grade_periods WHERE subject_id = ? AND teacher_id = ? ORDER BY id ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $subject_id, $teacher_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while($row = $res->fetch_assoc()) { $period_list[] = $row; }
    $stmt->close();
    return $period_list;
}

// --- FORM HANDLING ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $base_url = "grade_periods.php";
    $redirect_id = "";

    // 1. ADD NEW PERIOD
    if (isset($_POST['add_period'])) {
        $subject_id = $_POST['modal_subject_id'];
        $redirect_id = $subject_id;
        
        $period_name = trim($_POST['period_name']);
        $weight = (int)$_POST['weight'];
        $description = trim($_POST['description']);
        $status = 'Active'; 

        if (empty($subject_id) || empty($period_name) || $weight <= 0) {
            $_SESSION['alert_type'] = "error"; 
            $_SESSION['alert_message'] = "Period Name and Weight are required, and weight must be greater than 0.";
        } else {
            $current_total = getCurrentTotalWeight($conn, $subject_id);
            $new_total = $current_total + $weight;

            if ($new_total > 100) {
                $_SESSION['alert_type'] = "error";
                $_SESSION['alert_message'] = "Cannot add period. Total weight for this subject is $current_total%. Adding $weight% would result in $new_total%, which exceeds the 100% limit.";
            } else {
                $sql = "INSERT INTO grade_periods (subject_id, teacher_id, period_name, description, weight, status) VALUES (?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                
                if ($stmt === false) {
                     $_SESSION['alert_type'] = "error"; $_SESSION['alert_message'] = "Database error: " . $conn->error;
                } else {
                    $stmt->bind_param("iissis", $subject_id, $teacher_id, $period_name, $description, $weight, $status);
                    
                    if ($stmt->execute()) {
                        $_SESSION['alert_type'] = "success";
                        $_SESSION['alert_message'] = "Grading period '$period_name' added successfully. Current total: " . $new_total . "%.";
                    } else {
                        if ($conn->errno == 1062) { 
                            $_SESSION['alert_type'] = "warning";
                            $_SESSION['alert_message'] = "The period '$period_name' already exists for this subject. Please edit the existing one.";
                        } else {
                            $_SESSION['alert_type'] = "error";
                            $_SESSION['alert_message'] = "Database Error: " . $conn->error;
                        }
                    }
                    $stmt->close();
                }
            }
        }
    }

    // 2. EDIT PERIOD (Weight Update)
    if (isset($_POST['edit_period'])) {
        $id = $_POST['edit_id'];
        $subject_id = $_POST['edit_subject_id'];
        $redirect_id = $subject_id;
        
        $new_weight = (int)$_POST['edit_weight']; 

        $old_weight_q = $conn->prepare("SELECT weight FROM grade_periods WHERE id = ? AND subject_id = ? AND teacher_id = ?");
        $old_weight_q->bind_param("iii", $id, $subject_id, $teacher_id);
        $old_weight_q->execute();
        $result = $old_weight_q->get_result();
        
        if ($result->num_rows === 0) {
            $_SESSION['alert_type'] = "error"; 
            $_SESSION['alert_message'] = "Unauthorized access or period not found.";
            $old_weight_q->close();
        } else {
            $old_weight = $result->fetch_assoc()['weight'] ?? 0;
            $old_weight_q->close();

            $current_total = getCurrentTotalWeight($conn, $subject_id);
            $total_excluding_current = $current_total - $old_weight;
            $new_total = $total_excluding_current + $new_weight;

            if ($new_total > 100) {
                $_SESSION['alert_type'] = "error";
                $_SESSION['alert_message'] = "Cannot adjust weight to $new_weight%. The new total would be $new_total%, exceeding the 100% limit.";
            } else {
                $stmt = $conn->prepare("UPDATE grade_periods SET weight = ? WHERE id = ? AND subject_id = ? AND teacher_id = ?");
                $stmt->bind_param("iiii", $new_weight, $id, $subject_id, $teacher_id);
                if ($stmt->execute()) {
                    $_SESSION['alert_type'] = "success";
                    $_SESSION['alert_message'] = "Weight updated successfully. Current total: " . $new_total . "%.";
                } else {
                    $_SESSION['alert_type'] = "error";
                    $_SESSION['alert_message'] = "Database Error: " . $conn->error;
                }
                $stmt->close();
            }
        }
    }

    // 3. DELETE PERIOD
    if (isset($_POST['delete_period'])) {
        $id = $_POST['delete_id'];
        $subject_id = $_POST['delete_subject_id'];
        $redirect_id = $subject_id;

        $stmt = $conn->prepare("DELETE FROM grade_periods WHERE id = ? AND subject_id = ? AND teacher_id = ?");
        $stmt->bind_param("iii", $id, $subject_id, $teacher_id);
        if ($stmt->execute()) {
            if ($conn->affected_rows > 0) {
                $_SESSION['alert_type'] = "success";
                $_SESSION['alert_message'] = "Grading period deleted successfully.";
            } else {
                $_SESSION['alert_type'] = "error";
                $_SESSION['alert_message'] = "Deletion failed. Period not found or unauthorized.";
            }
        } else {
            $_SESSION['alert_type'] = "error";
            $_SESSION['alert_message'] = "Database Error: " . $conn->error;
        }
    }

    // Construct Redirect URL with ID so modal re-opens
    $final_url = $base_url;
    if (!empty($redirect_id)) {
        $final_url .= "?open_subject_id=" . $redirect_id;
    }
    
    header("Location: $final_url");
    exit();
}

// --- FETCH DATA FOR DISPLAY ---
$subjects_data = [];
$sql = "SELECT id, subject_code, subject_name, semester, school_year, description, status 
        FROM subjects 
        WHERE teacher_id = ? 
        ORDER BY id DESC";
$stmt_sub = $conn->prepare($sql);
$stmt_sub->bind_param("i", $teacher_id);
$stmt_sub->execute();
$sub_res = $stmt_sub->get_result();

while($row = $sub_res->fetch_assoc()) { 
    $subject_id = $row['id'];
    $total_weight = getCurrentTotalWeight($conn, $subject_id);
    $periods = getPeriodsForSubject($conn, $subject_id, $teacher_id);

    $row['total_weight'] = $total_weight;
    $row['periods'] = $periods;
    $subjects_data[] = $row; 
}
$stmt_sub->close();

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Grade Periods - GeoTrack</title>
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

        /* --- LAYOUT WRAPPER (NO CHANGE) --- */
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        #sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; background: rgba(0,0,0,0.4); z-index: 1040; }
        #sidebar-overlay.active { display: block; }
        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; } }

        /* --- NAVBAR STYLING (NO CHANGE) --- */
        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .search-wrapper { position: relative; width: 100%; max-width: 320px; }
        .search-input {
            width: 100%; padding: 10px 15px 10px 42px; border-radius: 50px; border: 1px solid #e2e8f0;
            background: #f8fafc; font-size: 0.95rem; transition: all 0.2s;
        }
        .search-input:focus { background: white; border-color: var(--primary-color); outline: none; box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 0.9rem; pointer-events: none; }
        
        /* --- CARD DESIGN (NO CHANGE) --- */
        .clean-card {
            background: white; border: 1px solid var(--card-border); border-radius: 16px;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            height: 100%; display: flex; flex-direction: column; overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }
        .clean-card:hover { transform: translateY(-4px); box-shadow: 0 10px 20px -5px rgba(0,0,0,0.08); border-color: #cbd5e1; }
        .clean-card.inactive { background: #f9fafb; opacity: 0.9; border-style: dashed; }
        
        .card-body { padding: 1.5rem; flex-grow: 1; }
        
        .subject-top-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
        .subject-code { 
            font-size: 0.75rem; font-weight: 700; color: #475569; letter-spacing: 0.5px;
            background: #f1f5f9; padding: 5px 10px; border-radius: 6px; display: inline-block;
        }
        
        .subject-title { font-size: 1.2rem; font-weight: 800; color: var(--text-main); margin-bottom: 6px; line-height: 1.35; }
        .subject-meta { font-size: 0.85rem; color: var(--text-light); margin-bottom: 12px; display: flex; align-items: center; gap: 6px; }
        .subject-desc { font-size: 0.875rem; color: #64748b; line-height: 1.5; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

        .card-actions {
            margin-top: auto; padding: 1rem 1.5rem; border-top: 1px solid #f1f5f9;
            display: flex; justify-content: flex-end; gap: 8px; background: #ffffff;
        }
        .action-btn {
            border: none; background: transparent; color: #94a3b8; width: 32px; height: 32px;
            display: flex; align-items: center; justify-content: center; border-radius: 8px;
            transition: all 0.2s; cursor: pointer;
        }
        .action-btn:hover { background: #f1f5f9; color: var(--text-main); }
        .action-btn.edit { color: var(--primary-color); background: #eef2ff; }
        .action-btn.edit:hover { background: #e0e7ff; color: #4338ca; }
        .action-btn.delete { color: #ef4444; background: #fef2f2; }
        .action-btn.delete:hover { background: #fee2e2; color: #dc2626; }
        .action-btn-period { padding: 8px 15px; font-size: 0.9rem; border-radius: 8px; }

        /* --- MODAL STYLING (COMPACT CHANGES) --- */
        
        /* 1. Modal Dialog Size */
        #managePeriodsModal .modal-dialog { max-width: 900px; } /* Increased width for side-by-side layout */
        #editPeriodModal .modal-dialog { max-width: 450px; }

        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); overflow: hidden; }
        
        /* 2. Modal Header Compactness and Font Size */
        .modal-header-modern {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); 
            padding: 1.5rem 1.5rem 1.2rem;
            border: none; position: relative; color: white;
        }
        .modal-header-modern h5 { 
            font-weight: 800; font-size: 1.5rem;
            position: relative; z-index: 2; margin: 0; 
        }
        .modal-header-modern p { 
            opacity: 0.85; font-size: 0.9rem;
            margin: 5px 0 0; position: relative; z-index: 2; 
        }
        .modal-header-modern-icon::after {
            content: '\f02d';
            font-family: "Font Awesome 6 Free"; font-weight: 900;
            position: absolute; right: -10px; bottom: -30px; 
            font-size: 120px;
            opacity: 0.12; transform: rotate(-15deg); pointer-events: none; z-index: 1;
        }
        
        /* 3. Modal Body Compactness */
        .modal-body { 
            padding: 1.5rem;
            background: #fff; 
        }
        
        /* Form Element Styling (Input/Select) */
        .input-group { border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; transition: all 0.2s; }
        .input-group:focus-within { border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        
        .input-group-text {
            background: #f8fafc; border: none; border-right: 1px solid #e2e8f0;
            color: #64748b; font-size: 0.9rem; 
            width: 40px; 
            justify-content: center;
        }
        .form-control, .form-select {
            border: none; padding: 0.6rem 0.8rem;
            font-size: 0.9rem;
            background: white;
        }
        .form-control:focus, .form-select:focus { box-shadow: none; }
        
        .form-label { 
            font-size: 0.7rem;
            font-weight: 700; text-transform: uppercase; color: #94a3b8; 
            letter-spacing: 0.5px; margin-bottom: 4px; 
            display: block; 
        }
        
        /* Compact Period List Card */
        #modal-period-list .period-card { 
            border: 1px solid #e2e8f0; 
            border-radius: 8px; 
            margin-bottom: 6px; 
            padding: 8px 12px; 
            background-color: #f8fafc;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        #modal-period-list .period-card h6 {
            font-size: 0.85rem; 
            margin-bottom: 2px;
            font-weight: 600;
        }
        #modal-period-list .period-card small {
            font-size: 0.7rem; 
            display: block;
        }
        
        /* Modal footer */
        .modal-footer { 
            border: none; 
            padding: 0 1.5rem 1.5rem; 
            justify-content: flex-end; 
        }
        .btn-modal-action { 
            padding: 8px 20px; 
            border-radius: 50px; 
            font-weight: 700; 
            font-size: 0.9rem; 
            transition: transform 0.2s; 
            border: none; 
        }
        .btn-modal-cancel {
            background: #f1f5f9;
            color: #64748b;
            border: 1px solid #e2e8f0;
        }
        .btn-modal-cancel:hover {
            background: #e2e8f0;
            color: #475569;
        }

        /* Specific style for the fixed "Add New Period" container */
        .add-period-container {
            background-color: #f7f9fd;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 1.25rem;
            margin-bottom: 1.5rem;
            height: 100%;
        }
        
        /* Side-by-side layout for periods section */
        .periods-side-container {
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        
        .periods-list-container {
            flex-grow: 1;
            overflow-y: auto;
            max-height: 400px;
            padding-right: 5px;
        }
        
        /* Custom scrollbar for periods list */
        .periods-list-container::-webkit-scrollbar {
            width: 6px;
        }
        
        .periods-list-container::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 10px;
        }
        
        .periods-list-container::-webkit-scrollbar-thumb {
            background: #c1c1c1;
            border-radius: 10px;
        }
        
        .periods-list-container::-webkit-scrollbar-thumb:hover {
            background: #a8a8a8;
        }
        
        /* Weight badge styling */
        .weight-badge {
            font-size: 0.7rem;
            padding: 2px 6px;
            border-radius: 4px;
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
                
                <div class="d-flex flex-column me-auto">
                    <h2 class="fw-bold text-dark m-0" style="font-size: 1.5rem;">Grading Periods</h2>
                    <p class="text-muted small m-0">Define the weight percentage for each subject's grading periods.</p>
                </div>
                
                <div class="search-wrapper d-none d-sm-block">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search subjects...">
                </div>

                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($teacher_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Teacher</div>
                    </div>
                    <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px; font-size: 1rem;">
                        <?php echo strtoupper(substr($teacher_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
            <div class="w-100 mt-3 d-sm-none">
                <div class="search-wrapper w-100">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="mobileSearchInput" class="search-input" placeholder="Search subjects...">
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <?php if (empty($subjects_data)): ?>
                <div class="empty-state">
                    <i class="fas fa-folder-open empty-icon"></i>
                    <h5 class="fw-bold">No active subjects found</h5>
                    <p class="small">Please add subjects first in the Manage Subjects section.</p>
                </div>
            <?php else: ?>
                <div id="subjectsGrid" class="row g-4">
                    <?php foreach($subjects_data as $sub): 
                        // Determine status for card look
                        $cleanStatus = ucfirst(strtolower(trim($sub['status'])));
                        $isInactive = ($cleanStatus === 'Inactive');
                        
                        // Determine weight status for badge
                        $weight_class = 'danger';
                        $weight_text = '0% Defined';
                        if ($sub['total_weight'] == 100) { 
                            $weight_class = 'success'; 
                            $weight_text = '100% Complete';
                        } elseif ($sub['total_weight'] > 0) { 
                            $weight_class = 'warning'; 
                            $weight_text = $sub['total_weight'] . '% Defined';
                        }

                        // Determine Button State (Set vs Edit)
                        if ($sub['total_weight'] > 0) {
                            $btn_label = "Edit Grade Periods";
                            $btn_color = "btn-warning text-dark"; // Yellowish for Edit
                            $btn_icon = "fa-edit";
                        } else {
                            $btn_label = "Set Grade Periods";
                            $btn_color = "btn-primary"; // Blue for Set
                            $btn_icon = "fa-balance-scale";
                        }
                    ?>
                    <div class="col-md-6 col-lg-4 col-xl-3 subject-item" data-subject-id="<?php echo $sub['id']; ?>">
                        <div class="clean-card <?php echo $isInactive ? 'inactive' : ''; ?>">
                            <div class="card-body">
                                <div class="subject-top-row">
                                    <span class="subject-code"><?php echo htmlspecialchars($sub['subject_code']); ?></span>
                                    
                                    <span class="badge bg-<?php echo $weight_class; ?> bg-opacity-10 text-<?php echo $weight_class; ?> rounded-pill px-2 py-1 border border-<?php echo $weight_class; ?> border-opacity-10 d-flex align-items-center" style="font-size:0.65rem; font-weight:700;">
                                        <i class="fas fa-chart-pie me-1"></i> <?php echo $weight_text; ?>
                                    </span>
                                </div>

                                <h4 class="subject-title text-truncate"><?php echo htmlspecialchars($sub['subject_name']); ?></h4>
                                
                                <div class="subject-meta">
                                    <i class="far fa-calendar-alt"></i> 
                                    <span><?php echo htmlspecialchars($sub['semester']); ?></span>
                                    <span class="text-muted">•</span>
                                    <span><?php echo htmlspecialchars($sub['school_year']); ?></span>
                                </div>
                                
                                <p class="subject-desc">
                                    <?php echo !empty($sub['description']) ? htmlspecialchars($sub['description']) : 'No description provided.'; ?>
                                </p>
                            </div>

                            <div class="px-4 py-3 border-top small text-muted">
                                <?php if (!empty($sub['periods'])): ?>
                                    <strong class="text-dark d-block mb-1">Defined Periods:</strong>
                                    <div style="max-height: 40px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                        <?php 
                                        $period_labels = array_map(function($p) {
                                            return htmlspecialchars($p['period_name']) . ' ' . $p['weight'] . '%';
                                        }, $sub['periods']);
                                        echo implode(' | ', $period_labels);
                                        ?>
                                    </div>
                                <?php else: ?>
                                    <span class="text-warning fst-italic"><i class="fas fa-exclamation-triangle me-1"></i> Periods not set.</span>
                                <?php endif; ?>
                            </div>

                            <div class="card-actions">
                                <button type="button" 
                                    class="btn <?php echo $btn_color; ?> action-btn-period fw-bold js-open-modal" 
                                    title="<?php echo $btn_label; ?>"
                                    data-id="<?php echo $sub['id']; ?>">
                                    <i class="fas <?php echo $btn_icon; ?> me-1"></i> <?php echo $btn_label; ?>
                                </button>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="managePeriodsModal" tabindex="-1" aria-labelledby="managePeriodsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered"> 
        <div class="modal-content">
            <div class="modal-header-modern modal-header-modern-icon">
                <h5 class="modal-title" id="managePeriodsModalLabel"><i class="fas fa-balance-scale me-2"></i>Manage Grading Periods</h5>
                <p>Define the weighted components for: <span id="modal_subject_name" class="fw-bold"></span></p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            
            <div class="modal-body">
                <input type="hidden" id="modal_subject_id">

                <div class="row g-4">
                    <!-- Left Column: Add New Period Form -->
                    <div class="col-md-6">
                        <div class="add-period-container">
                            <h6 class="fw-bold text-primary mb-3"><i class="fas fa-plus-circle me-2"></i>Add New Period</h6>
                            <h6 class="mb-3 text-muted border-bottom pb-2" style="font-size: 0.85rem;">Total Weight Status: <span id="modal_total_weight_display"></span></h6>
                            
                            <form id="addPeriodForm" method="POST">
                                <input type="hidden" name="add_period" value="1">
                                <input type="hidden" name="modal_subject_id" id="add_modal_subject_id">

                                <div class="mb-3">
                                    <label class="form-label">Period Name</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-tag"></i></span>
                                        <select name="period_name" class="form-select" required>
                                            <option value="">Select Period...</option>
                                            <?php foreach($default_periods as $p): ?>
                                                <option value="<?php echo $p; ?>"><?php echo $p; ?></option>
                                            <?php endforeach; ?>
                                            <option value="Custom">Custom</option>
                                        </select>
                                    </div>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">Description (Optional)</label>
                                    <textarea name="description" class="form-control" rows="2" placeholder="e.g., Covers chapters 1-5"></textarea>
                                </div>

                                <div class="mb-4">
                                    <label class="form-label">Weight Percentage (%)</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-percent"></i></span>
                                        <input type="number" name="weight" id="new_weight_input_modal" class="form-control" min="1" placeholder="Max: 100%" required>
                                    </div>
                                    <small class="text-muted mt-2 d-block">Maximum available weight: <strong id="modal_remaining_weight_text"></strong></small>
                                </div>
                                
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-modal-cancel w-50" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary w-50 fw-bold" id="add_period_button">
                                        <i class="fas fa-save me-1"></i> Add Period
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                    
                    <!-- Right Column: Current Periods Defined -->
                    <div class="col-md-6">
                        <div class="periods-side-container">
                            <h6 class="fw-bold text-dark mb-3"><i class="fas fa-list-alt me-2"></i>Current Periods Defined</h6>
                            <div class="periods-list-container pt-2" id="modal-period-list">
                                <div class="text-center py-5 text-muted" id="modal-list-placeholder">
                                    <i class="far fa-clipboard fa-3x mb-3"></i><br>
                                    No grading periods defined yet.<br>
                                    <small class="mt-2 d-block">Add periods using the form on the left.</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="editPeriodModal" tabindex="-1" aria-labelledby="editPeriodModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern" style="background: linear-gradient(135deg, #0ea5e9 0%, #2563eb 100%);">
                <h5 class="modal-title" id="editPeriodModalLabel"><i class="fas fa-edit me-2"></i>Edit Period Weight</h5>
                <p>Adjust weight for: <span id="modal_edit_period_name" class="fw-bold"></span></p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="edit_period" value="1">
                    <input type="hidden" name="edit_id" id="edit_id">
                    <input type="hidden" name="edit_subject_id" id="edit_subject_id">
                    
                    <div class="mb-3 p-3 bg-light rounded-3 border">
                        <label class="form-label">Current Weight</label>
                        <input type="text" id="current_weight_display" class="form-control" disabled>
                        <small class="text-muted d-block mt-1" id="current_total_display_meta"></small>
                    </div>

                    <div class="mb-4">
                        <label class="form-label">New Weight Percentage (%)</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-percent"></i></span>
                            <input type="number" name="edit_weight" id="edit_weight_input" class="form-control" required min="1" oninput="updateEditLimit()">
                        </div>
                        <div id="edit_weight_feedback" class="form-text mt-2"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-modal-cancel" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-modal-action">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<form id="deleteForm" method="POST" style="display: none;">
    <input type="hidden" name="delete_id" id="delete_id">
    <input type="hidden" name="delete_subject_id" id="delete_subject_id">
    <input type="hidden" name="delete_period" value="1">
</form>


<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    // 1. GLOBAL DATA LOADING
    const SUBJECTS_DATA = <?php echo json_encode($subjects_data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    
    // Safety check in case PHP returned null
    if (!SUBJECTS_DATA) {
        console.error("SUBJECTS_DATA is null. JSON encoding failed.");
    } else {
        console.log("Subjects Loaded:", SUBJECTS_DATA.length);
    }

    let maxGlobalWeight = 100;
    let currentSubjectData = null; 
    let manageModalInstance = null; 

    // 2. EVENT DELEGATION (Modal Click Handler)
    document.body.addEventListener('click', function(e) {
        // Did we click a button with class 'js-open-modal'?
        const btn = e.target.closest('.js-open-modal');
        if (btn) {
            e.preventDefault(); 
            const id = btn.getAttribute('data-id');
            openModalById(id);
        }
    });

    // 3. MAIN OPEN FUNCTION
    function openModalById(id) {
        console.log("Opening modal for ID:", id);
        
        // Use loose comparison (==) so string "5" matches number 5
        const data = SUBJECTS_DATA.find(s => s.id == id);
        
        if (!data) {
            console.error("ID not found in data:", id);
            Swal.fire('Error', 'Subject data not found.', 'error');
            return;
        }

        currentSubjectData = data;
        const modalEl = document.getElementById('managePeriodsModal');
        
        // Initialize Bootstrap Modal only once
        if (!manageModalInstance) {
            manageModalInstance = new bootstrap.Modal(modalEl);
        }

        // Fill UI
        document.getElementById('modal_subject_name').textContent = `${data.subject_code} - ${data.subject_name}`;
        document.getElementById('modal_subject_id').value = data.id;
        document.getElementById('add_modal_subject_id').value = data.id;

        // Weight Logic
        const currentTotal = parseInt(data.total_weight) || 0;
        const remainingWeight = maxGlobalWeight - currentTotal;
        
        let weightClass = 'danger';
        if(currentTotal === 100) weightClass = 'success';
        else if(currentTotal > 0) weightClass = 'warning';
        
        document.getElementById('modal_total_weight_display').innerHTML = 
            `<span class="fw-bold text-${weightClass}">${currentTotal}% / 100%</span>`;
        document.getElementById('modal_remaining_weight_text').textContent = remainingWeight + '%';

        // Add Form Logic
        const newWeightInput = document.getElementById('new_weight_input_modal');
        const addButton = document.getElementById('add_period_button');
        
        newWeightInput.value = '';
        if(remainingWeight <= 0) {
            newWeightInput.disabled = true;
            newWeightInput.placeholder = "Limit Reached";
            addButton.disabled = true;
            addButton.textContent = '100% Reached';
            addButton.classList.replace('btn-primary', 'btn-secondary');
        } else {
            newWeightInput.disabled = false;
            // IMPORTANT: Set the max attribute to prevent over-allocation client-side
            newWeightInput.max = remainingWeight; 
            newWeightInput.placeholder = `Max: ${remainingWeight}%`;
            addButton.disabled = false;
            addButton.innerHTML = '<i class="fas fa-save me-1"></i> Add Period';
            addButton.classList.replace('btn-secondary', 'btn-primary');
        }

        // Re-fetch the current data point in case it was updated by a successful form submission
        const latestData = SUBJECTS_DATA.find(s => s.id == id);
        if (latestData) {
            populatePeriodList(latestData.periods, latestData.id, currentTotal);
        } else {
             populatePeriodList(data.periods, data.id, currentTotal);
        }

        manageModalInstance.show();
    }

    // 4. LIST RENDERER
    function populatePeriodList(periods, subjectId, currentTotalWeight) {
        const container = document.getElementById('modal-period-list');
        container.innerHTML = '';

        if (periods && periods.length > 0) {
            // Hide the placeholder if we have periods
            const placeholder = document.getElementById('modal-list-placeholder');
            if (placeholder) placeholder.style.display = 'none';

            periods.forEach(period => {
                container.innerHTML += createPeriodCardHTML(period, subjectId, currentTotalWeight);
            });
        } else {
            // Show the placeholder if no periods exist
            const placeholder = document.getElementById('modal-list-placeholder');
            if (placeholder) placeholder.style.display = 'block';
            else container.innerHTML = `<div class="text-center py-5 text-muted"><i class="far fa-clipboard fa-3x mb-3"></i><br>No grading periods defined yet. Start adding them above.</div>`;
        }
    }

    // 5. HTML GENERATOR
    function createPeriodCardHTML(period, subjectId, currentTotalWeight) {
        const editData = {
            id: period.id,
            subject_id: subjectId,
            period_name: period.period_name,
            weight: period.weight,
            current_total: currentTotalWeight
        };
        // Encode JSON to Base64 to prevent HTML attribute breakage
        const dataStr = btoa(unescape(encodeURIComponent(JSON.stringify(editData))));

        return `
            <div class="period-card">
                <div>
                    <h6 class="mb-0 fw-bold d-flex align-items-center">
                        ${period.period_name} 
                        <span class="badge bg-primary ms-2 weight-badge">${period.weight}%</span>
                    </h6>
                    <small class="text-muted">${period.description || 'No description'}</small>
                </div>
                <div class="d-flex gap-1 mt-2">
                    <button type="button" class="action-btn edit js-edit-btn" data-base64="${dataStr}" title="Edit">
                        <i class="fas fa-pen"></i>
                    </button>
                    <button type="button" class="action-btn delete" onclick="confirmDelete(${period.id}, ${subjectId}, '${period.period_name}')" title="Delete">
                        <i class="fas fa-trash-alt"></i>
                    </button>
                </div>
            </div>`;
    }

    // 6. EDIT BUTTON HANDLER
    document.body.addEventListener('click', function(e) {
        const btn = e.target.closest('.js-edit-btn');
        if (btn) {
            try {
                const b64 = btn.getAttribute('data-base64');
                const jsonStr = decodeURIComponent(escape(atob(b64)));
                const data = JSON.parse(jsonStr);
                openEditModal(data);
            } catch(err) {
                console.error("Error parsing edit data", err);
                Swal.fire('Error', 'Could not load edit data.', 'error');
            }
        }
    });

    let editState = { oldWeight: 0, totalExcludingOld: 0, maxAllowed: 0 };

    function openEditModal(data) {
        // Hide main modal before showing edit modal
        if(manageModalInstance) manageModalInstance.hide();

        editState.oldWeight = parseInt(data.weight);
        editState.totalExcludingOld = parseInt(data.current_total) - editState.oldWeight;
        editState.maxAllowed = 100 - editState.totalExcludingOld;

        document.getElementById('edit_id').value = data.id;
        document.getElementById('edit_subject_id').value = data.subject_id;
        document.getElementById('modal_edit_period_name').textContent = data.period_name;
        document.getElementById('current_weight_display').value = data.weight + '%';
        document.getElementById('current_total_display_meta').textContent = `Max allow: ${editState.maxAllowed}%`;
        
        const input = document.getElementById('edit_weight_input');
        input.value = data.weight;
        input.max = editState.maxAllowed;
        input.dispatchEvent(new Event('input')); 

        const editModal = new bootstrap.Modal(document.getElementById('editPeriodModal'));
        editModal.show();

        const editEl = document.getElementById('editPeriodModal');
        // Re-open the main modal when the edit modal is closed
        const closeHandler = function() {
            // Check if it's closing and not being submitted (form submission redirects)
            if (!document.getElementById('editPeriodModal').classList.contains('show')) {
                openModalById(data.subject_id);
            }
            editEl.removeEventListener('hidden.bs.modal', closeHandler);
        };
        editEl.addEventListener('hidden.bs.modal', closeHandler);
    }

    window.updateEditLimit = function() {
        const input = document.getElementById('edit_weight_input');
        const feedback = document.getElementById('edit_weight_feedback');
        const btn = document.querySelector('#editPeriodModal button[type="submit"]');
        
        const val = parseInt(input.value) || 0;
        const potentialTotal = editState.totalExcludingOld + val;

        if(val <= 0) {
            feedback.innerHTML = '<span class="text-danger">Weight must be > 0</span>';
            btn.disabled = true;
        } else if(potentialTotal > 100) {
             feedback.innerHTML = `<span class="text-danger">Exceeds 100% (Result: ${potentialTotal}%)</span>`;
             btn.disabled = true;
        } else {
             feedback.innerHTML = `<span class="text-success">Valid. New Total: ${potentialTotal}%</span>`;
             btn.disabled = false;
        }
    }

    window.confirmDelete = function(id, subjectId, name) {
        if(manageModalInstance) manageModalInstance.hide();

        Swal.fire({
            title: 'Delete Period?',
            text: `Remove "${name}"?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            confirmButtonText: 'Yes, delete it'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('delete_id').value = id;
                document.getElementById('delete_subject_id').value = subjectId;
                document.getElementById('deleteForm').submit();
            } else {
                // Re-open main modal if delete is cancelled
                openModalById(subjectId);
            }
        });
    }

    // Sidebar & Search
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar-wrapper");
    const overlay = document.getElementById("sidebar-overlay");
    if(toggleButton){
        toggleButton.onclick = function () { sidebar.classList.toggle("toggled"); overlay.classList.toggle("active"); };
        overlay.onclick = function () { sidebar.classList.remove("toggled"); overlay.classList.remove("active"); };
    }
    
    // --- SEARCH FIX ---
    function filterItems(e) {
        let filter = e.target.value.toLowerCase();
        document.querySelectorAll('.subject-item').forEach(item => {
            // Target the parent element which holds the col-* classes
            const parentCol = item.parentElement;
            
            if (item.textContent.toLowerCase().includes(filter)) {
                // Remove the inline style to let Bootstrap's CSS (display: block/flex/grid) take over
                parentCol.style.display = ''; 
            } else {
                // Hide the column entirely to prevent layout jump
                parentCol.style.display = 'none';
            }
        });
    }
    // --- END SEARCH FIX ---

    const searchInput = document.getElementById('searchInput');
    const mobileSearchInput = document.getElementById('mobileSearchInput');
    if(searchInput) searchInput.addEventListener('keyup', filterItems);
    if(mobileSearchInput) mobileSearchInput.addEventListener('keyup', filterItems);

    // Auto-Open Logic
    document.addEventListener("DOMContentLoaded", function() {
        const urlParams = new URLSearchParams(window.location.search);
        const openId = urlParams.get('open_subject_id');

        <?php if ($alert_type): ?>
        Swal.fire({
            icon: '<?php echo $alert_type; ?>',
            title: '<?php echo $alert_message; ?>',
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000
        });
        <?php endif; ?>

        if (openId) {
            const newUrl = window.location.pathname;
            window.history.replaceState({}, document.title, newUrl);
            setTimeout(() => openModalById(openId), 200);
        }
    });
</script>

</body>
</html>
<?php $conn->close(); ?>