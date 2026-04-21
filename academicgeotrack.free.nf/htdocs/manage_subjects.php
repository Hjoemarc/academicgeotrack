<?php
// manage_subjects.php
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

// --- FETCH DYNAMIC SYSTEM COLORS ---
$primary_color = '#4f46e5'; 
$secondary_color = '#06b6d4';
$success_color = '#10b981';
$warning_color = '#f59e0b';
$danger_color = '#ef4444';

$stmt_color = $conn->prepare("SELECT setting_key, setting_value FROM login_customization WHERE setting_key IN ('primary_color', 'secondary_color', 'success_color', 'warning_color', 'danger_color')");
if ($stmt_color) {
    $stmt_color->execute();
    $res_color = $stmt_color->get_result();
    while($row_color = $res_color->fetch_assoc()) {
        ${str_replace('-', '_', $row_color['setting_key'])} = $row_color['setting_value'];
    }
    $stmt_color->close();
}

$alert_type = ""; 
$alert_message = "";
$new_subject_id = ""; 

// --- 1. GET TEACHER SUBJECT LIMITS ---
// A. Check for specific teacher override
$max_subjects = 10; // Fallback default
$stmt_limit = $conn->prepare("SELECT setting_value FROM teacher_settings WHERE teacher_id = ? AND setting_key = 'max_subjects_created'");
$stmt_limit->bind_param("i", $teacher_id);
$stmt_limit->execute();
$res_limit = $stmt_limit->get_result();

if ($res_limit->num_rows > 0) {
    // Use specific override
    $max_subjects = (int)$res_limit->fetch_assoc()['setting_value'];
} else {
    // B. Use Global Default
    $res_global = $conn->query("SELECT setting_value FROM enrollment_settings WHERE setting_key = 'default_teacher_subject_limit'");
    if ($res_global && $res_global->num_rows > 0) {
        $max_subjects = (int)$res_global->fetch_assoc()['setting_value'];
    }
}
$stmt_limit->close();

// C. Count Current Subjects (Total, regardless of status)
$stmt_count = $conn->prepare("SELECT COUNT(*) FROM subjects WHERE teacher_id = ?");
$stmt_count->bind_param("i", $teacher_id);
$stmt_count->execute();
$current_subject_count = (int)$stmt_count->get_result()->fetch_row()[0];
$stmt_count->close();

$limit_reached = ($current_subject_count >= $max_subjects);


// --- FORM HANDLING ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // ADD SUBJECT
    if (isset($_POST['add_subject'])) {
        
        // --- LIMIT CHECK ---
        if ($limit_reached) {
            $alert_type = "error";
            $alert_message = "Limit Reached! You can only create a maximum of $max_subjects subjects. Please delete old subjects or contact admin.";
        } else {
            $code = trim($_POST['subject_code']);
            $name = trim($_POST['subject_name']);
            $sem = $_POST['semester'];
            $year = $_POST['school_year'];
            $desc = trim($_POST['description']);
            $status = 'Active';
    
            if (empty($code) || empty($name)) {
                $alert_type = "error";
                $alert_message = "Code and Name are required.";
            } else {
                $check = $conn->prepare("SELECT id FROM subjects WHERE subject_code = ? AND teacher_id = ?");
                $check->bind_param("si", $code, $teacher_id);
                $check->execute();
                if ($check->get_result()->num_rows > 0) {
                    $alert_type = "error";
                    $alert_message = "Subject code '$code' already exists!";
                } else {
                    $stmt = $conn->prepare("INSERT INTO subjects (subject_code, subject_name, semester, school_year, description, status, teacher_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param("ssssssi", $code, $name, $sem, $year, $desc, $status, $teacher_id);
                    if ($stmt->execute()) {
                        $new_subject_id = $stmt->insert_id; 
                        
                        // --- AUTO-SET LIMIT TO 50 ---
                        $limit_stmt = $conn->prepare("INSERT INTO subject_max_limits (subject_id, max_limit) VALUES (?, 50) ON DUPLICATE KEY UPDATE max_limit = 50");
                        $limit_stmt->bind_param("i", $new_subject_id);
                        $limit_stmt->execute();
                        $limit_stmt->close();
    
                        $alert_type = "success";
                        $alert_message = "Subject created successfully!";
                        
                        // Update count for UI immediately after add
                        $current_subject_count++;
                        $limit_reached = ($current_subject_count >= $max_subjects);
                        
                    } else {
                        $alert_type = "error";
                        $alert_message = "Database error: " . $conn->error;
                    }
                    $stmt->close();
                }
                $check->close();
            }
        }
    }

    // DELETE SUBJECT
    if (isset($_POST['delete_subject'])) {
        $id = $_POST['subject_id'];
        $check_enroll = $conn->prepare("SELECT COUNT(*) FROM enrollments WHERE subject_id = ?");
        $check_enroll->bind_param("i", $id);
        $check_enroll->execute();
        $enroll_count = $check_enroll->get_result()->fetch_row()[0];
        $check_enroll->close();

        if ($enroll_count > 0) {
            $alert_type = "error";
            $alert_message = "Cannot delete! There are $enroll_count students enrolled.";
        } else {
            // Delete limit first
            $conn->query("DELETE FROM subject_max_limits WHERE subject_id = $id");
            
            $stmt = $conn->prepare("DELETE FROM subjects WHERE id = ? AND teacher_id = ?");
            $stmt->bind_param("ii", $id, $teacher_id);
            if ($stmt->execute()) { 
                $alert_type = "success"; 
                $alert_message = "Subject deleted."; 
                // Update count for UI immediately after delete
                $current_subject_count--;
                $limit_reached = ($current_subject_count >= $max_subjects);
            }
            else { $alert_type = "error"; $alert_message = "Could not delete subject."; }
            $stmt->close();
        }
    }

    // UPDATE SUBJECT
    if (isset($_POST['update_subject'])) {
        $id = $_POST['edit_id'];
        $code = trim($_POST['edit_code']);
        $name = trim($_POST['edit_name']);
        $sem = $_POST['edit_semester'];
        $year = $_POST['edit_year'];
        $desc = trim($_POST['edit_desc']);
 
        $status = $_POST['edit_status'] ?? 'Active';

        $stmt = $conn->prepare("UPDATE subjects SET subject_code=?, subject_name=?, semester=?, school_year=?, description=?, status=? WHERE id=? AND teacher_id=?");
        $stmt->bind_param("ssssssii", $code, $name, $sem, $year, $desc, $status, $id, $teacher_id);
        
        if ($stmt->execute()) { $alert_type = "success"; $alert_message = "Subject updated successfully!"; }
        else { $alert_type = "error"; $alert_message = "Update failed."; }
        $stmt->close();
    }
}

// --- FETCH DATA WITH LIMITS & COUNTS ---
$status_filter = $_GET['status_filter'] ?? 'Active';

// Subqueries to get enrolled count and max limit per subject
$sql = "
    SELECT 
        s.*,
        (SELECT COUNT(*) FROM enrollments e WHERE e.subject_id = s.id AND e.status = 'Enrolled') as enrolled_count,
        COALESCE((SELECT max_limit FROM subject_max_limits sml WHERE sml.subject_id = s.id), 50) as max_limit
    FROM subjects s 
    WHERE s.teacher_id = ?
";

$types = "i";
$params = [$teacher_id];

if ($status_filter !== 'All') {
    $sql .= " AND s.status = ?";
    $types .= "s";
    $params[] = $status_filter;
}
$sql .= " ORDER BY s.id DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
$subjects = [];
while ($row = $result->fetch_assoc()) { $subjects[] = $row; }
$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Subjects - GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            /* Dynamic Variables from PHP */
            --primary-color: <?= $primary_color ?>;
            --secondary-color: <?= $secondary_color ?>;
            --success-color: <?= $success_color ?>;
            --warning-color: <?= $warning_color ?>;
            --danger-color: <?= $danger_color ?>;
            
            --primary-hover: color-mix(in srgb, var(--primary-color), black 15%);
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
        .search-input:focus { background: white; border-color: var(--primary-color); outline: none; box-shadow: 0 0 0 3px color-mix(in srgb, var(--primary-color), transparent 90%); }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 0.9rem; pointer-events: none; }
        
        .filter-select {
            border-radius: 8px; border: 1px solid #e2e8f0; padding: 8px 30px 8px 12px;
            font-size: 0.9rem; font-weight: 600; color: var(--text-main); cursor: pointer;
            background-color: white; box-shadow: 0 1px 2px rgba(0,0,0,0.02);
        }
        .filter-select:focus { border-color: var(--primary-color); box-shadow: 0 0 0 3px color-mix(in srgb, var(--primary-color), transparent 90%); }

        /* --- CARD DESIGN --- */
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
        .subject-desc { font-size: 0.875rem; color: #64748b; line-height: 1.5; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; margin-bottom: 15px;}

        /* Progress Bar for Capacity */
        .capacity-section { background: #f8fafc; padding: 10px; border-radius: 8px; margin-top: auto; }
        .capacity-label { font-size: 0.75rem; font-weight: 600; color: var(--text-light); display: flex; justify-content: space-between; margin-bottom: 5px; }
        .progress-custom { height: 6px; border-radius: 10px; background-color: #e2e8f0; overflow: hidden; }
        .progress-bar-custom { background-color: var(--primary-color); height: 100%; border-radius: 10px; transition: width 0.5s ease; }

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
        .action-btn.edit { color: var(--primary-color); background: color-mix(in srgb, var(--primary-color), white 90%); }
        .action-btn.edit:hover { background: color-mix(in srgb, var(--primary-color), white 80%); color: var(--primary-hover); }
        .action-btn.delete { color: var(--danger-color); background: color-mix(in srgb, var(--danger-color), white 90%); }
        .action-btn.delete:hover { background: color-mix(in srgb, var(--danger-color), white 80%); color: color-mix(in srgb, var(--danger-color), black 10%); }

        /* --- MODAL STYLING --- */
        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); overflow: hidden; }
        
        .modal-header-modern {
            background: linear-gradient(135deg, var(--primary-color) 0%, var(--secondary-color) 100%);
            padding: 2.5rem 2rem 2rem; border: none; position: relative; color: white;
        }
        .modal-header-modern h5 { font-weight: 800; font-size: 1.75rem; position: relative; z-index: 2; margin: 0; }
        .modal-header-modern p { opacity: 0.85; font-size: 0.95rem; margin: 5px 0 0; position: relative; z-index: 2; }
        .modal-header-modern::after {
            content: '\f02d'; font-family: "Font Awesome 6 Free"; font-weight: 900;
            position: absolute; right: -20px; bottom: -40px; font-size: 160px;
            opacity: 0.12; transform: rotate(-15deg); pointer-events: none; z-index: 1;
        }
        .btn-close-white { opacity: 0.8; z-index: 3; }

        .modal-body { padding: 2rem; background: #fff; }

        .input-group { border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; transition: all 0.2s; }
        .input-group:focus-within { border-color: var(--primary-color); box-shadow: 0 0 0 3px color-mix(in srgb, var(--primary-color), transparent 90%); }
        
        .input-group-text {
            background: #f8fafc; border: none; border-right: 1px solid #e2e8f0;
            color: #64748b; font-size: 1rem; width: 45px; justify-content: center;
        }
        .form-control, .form-select {
            border: none; padding: 0.75rem 1rem; font-size: 0.95rem; background: white;
        }
        .form-control:focus, .form-select:focus { box-shadow: none; }
        
        .form-label { font-size: 0.75rem; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px; margin-bottom: 6px; display: block; }
        
        textarea.form-control { border: 1px solid #e2e8f0 !important; border-radius: 10px !important; }
        textarea.form-control:focus { border-color: var(--primary-color) !important; }

        .modal-footer { border: none; padding: 0 2rem 2rem; justify-content: center; }
        .btn-modal-action { width: 100%; padding: 12px; border-radius: 12px; font-weight: 700; font-size: 1rem; box-shadow: 0 4px 10px color-mix(in srgb, var(--primary-color), transparent 80%); transition: transform 0.2s; background: var(--primary-color); border:none; color: white; }
        .btn-modal-action:hover { transform: translateY(-2px); background: var(--primary-hover); }

        .btn-modal-cancel { width: 100%; padding: 12px; border-radius: 12px; font-weight: 700; font-size: 1rem; background: #f1f5f9; border: 1px solid #e2e8f0; color: #64748b; transition: all 0.2s; }
        .btn-modal-cancel:hover { background: #e2e8f0; color: var(--text-main); }

        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
        .empty-icon { font-size: 4rem; margin-bottom: 1rem; opacity: 0.5; color: #cbd5e1; }
        
        /* Dynamic Button Main */
        .btn-primary-dynamic {
            background-color: var(--primary-color);
            border-color: var(--primary-color);
            color: white;
        }
        .btn-primary-dynamic:hover {
            background-color: var(--primary-hover);
            border-color: var(--primary-hover);
        }
        .btn-primary-dynamic:disabled {
            background-color: #cbd5e1;
            border-color: #cbd5e1;
            cursor: not-allowed;
            transform: none;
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
                
                <form method="GET" class="d-flex">
                    <select name="status_filter" class="form-select filter-select shadow-sm" onchange="this.form.submit()" style="min-width: 140px;">
                        <option value="Active" <?php echo $status_filter == 'Active' ? 'selected' : ''; ?>>Active</option>
                        <option value="Inactive" <?php echo $status_filter == 'Inactive' ? 'selected' : ''; ?>>Inactive</option>
                        <option value="All" <?php echo $status_filter == 'All' ? 'selected' : ''; ?>>All Status</option>
                    </select>
                </form>

                <div class="search-wrapper d-none d-sm-block ms-3">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search subjects...">
                </div>

                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($teacher_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Teacher</div>
                    </div>
                    <div class="text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px; font-size: 1rem; background-color: var(--primary-color);">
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
            <div class="d-flex justify-content-between align-items-end mb-4">
                <div>
                    <h2 class="fw-bold text-dark m-0">Subjects</h2>
                    <div class="d-flex align-items-center gap-2">
                        <p class="text-muted small m-0">Manage your course catalog</p>
                        <span class="text-muted small">•</span>
                        <span class="badge <?php echo $limit_reached ? 'bg-danger' : 'bg-primary'; ?> bg-opacity-10 text-<?php echo $limit_reached ? 'danger' : 'primary'; ?> border border-<?php echo $limit_reached ? 'danger' : 'primary'; ?> rounded-pill px-2" style="font-size: 0.7rem;">
                            Usage: <?php echo $current_subject_count; ?> / <?php echo $max_subjects; ?>
                        </span>
                    </div>
                </div>
                
                <?php if($limit_reached): ?>
                    <span class="d-inline-block" tabindex="0" data-bs-toggle="tooltip" title="You have reached the maximum number of subjects (<?php echo $max_subjects; ?>). Delete old subjects or contact admin to create more.">
                        <button class="btn btn-primary-dynamic px-4 py-2 rounded-pill fw-bold shadow-sm" disabled>
                            <i class="fas fa-lock me-2"></i> Limit Reached
                        </button>
                    </span>
                <?php else: ?>
                    <button class="btn btn-primary-dynamic px-4 py-2 rounded-pill fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#addSubjectModal">
                        <i class="fas fa-plus me-2"></i> New Subject
                    </button>
                <?php endif; ?>
            </div>

            <?php if (count($subjects) == 0): ?>
            <div class="empty-state">
                <i class="fas fa-folder-open empty-icon"></i>
                <h5 class="fw-bold">No <?php echo strtolower($status_filter); ?> subjects found</h5>
                <p class="small">Try adding a new subject or changing the filter.</p>
            </div>
            <?php endif; ?>

            <div id="subjectsGrid" class="row g-4">
                <?php foreach ($subjects as $sub): 
                    // NORMALIZE STATUS: Clean spaces and standardize capitalization
                    $cleanStatus = ucfirst(strtolower(trim($sub['status'])));
                    $isInactive = ($cleanStatus === 'Inactive');
                    
                    // CAPACITY CALCULATION
                    $enrolled = (int)$sub['enrolled_count'];
                    $limit = (int)$sub['max_limit'];
                    $percentage = ($limit > 0) ? min(100, round(($enrolled / $limit) * 100)) : 0;
                    
                    // Color based on capacity
                    $barColor = 'var(--primary-color)';
                    if ($percentage >= 100) { $barColor = 'var(--danger-color)'; }
                    elseif ($percentage >= 80) { $barColor = 'var(--warning-color)'; }
                ?>
                <div class="col-md-6 col-lg-4 col-xl-3 subject-item">
                    <div class="clean-card <?php echo $isInactive ? 'inactive' : ''; ?>">
                        <div class="card-body d-flex flex-column">
                            <div class="subject-top-row">
                                <span class="subject-code"><?php echo htmlspecialchars($sub['subject_code']); ?></span>
                                
                                <?php if($cleanStatus === 'Active'): ?>
                                    <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-2 py-1 border border-success border-opacity-10 d-flex align-items-center" style="font-size:0.65rem; font-weight:700;">
                                        <i class="fas fa-check-circle me-1"></i> Active
                                    </span>
                                <?php else: ?>
                                    <span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-2 py-1 border border-secondary border-opacity-10 d-flex align-items-center" style="font-size:0.65rem; font-weight:700;">
                                        <i class="fas fa-archive me-1"></i> Inactive
                                    </span>
                                <?php endif; ?>
                                
                            </div>

                            <h4 class="subject-title text-truncate"><?php echo htmlspecialchars($sub['subject_name']); ?></h4>
                            
                            <div class="subject-meta">
                                <i class="far fa-calendar-alt"></i> 
                                <span><?php echo htmlspecialchars($sub['semester']); ?></span>
                                <span class="text-muted">•</span>
                                <span><?php echo htmlspecialchars($sub['school_year']); ?></span>
                            </div>
                            
                            <p class="subject-desc flex-grow-1"><?php echo !empty($sub['description']) ? htmlspecialchars($sub['description']) : 'No description provided.'; ?></p>
                            
                            <div class="capacity-section">
                                <div class="capacity-label">
                                    <span>Enrolled</span>
                                    <span class="fw-bold text-dark"><?php echo $enrolled; ?> <span class="text-muted fw-normal">/ <?php echo $limit; ?></span></span>
                                </div>
                                <div class="progress-custom">
                                    <div class="progress-bar-custom" style="width: <?php echo $percentage; ?>%; background-color: <?php echo $barColor; ?>;"></div>
                                </div>
                            </div>
                        </div>

                        <div class="card-actions">
                            <button class="action-btn edit" onclick='openEditModal(<?php echo htmlspecialchars(json_encode($sub), ENT_QUOTES, 'UTF-8'); ?>)' title="Edit">
                                <i class="fas fa-pen"></i>
                            </button>
                            <button class="action-btn delete" onclick="confirmDelete(<?php echo $sub['id']; ?>)" title="Delete">
                                <i class="fas fa-trash-alt"></i>
                            </button>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<form id="deleteForm" method="POST" style="display:none;">
    <input type="hidden" name="delete_subject" value="1">
    <input type="hidden" name="subject_id" id="delete_subject_id">
</form>

<div class="modal fade" id="addSubjectModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title">New Course</h5>
                <p>Add a new subject to your curriculum.</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <form action="" method="POST">
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-4">
                            <label class="form-label">Code</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-hashtag"></i></span>
                                <input type="text" name="subject_code" class="form-control" placeholder="IT 101" required>
                            </div>
                        </div>
                        <div class="col-8">
                            <label class="form-label">Subject Name</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-book"></i></span>
                                <input type="text" name="subject_name" class="form-control" placeholder="Intro to Computing" required>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Semester</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-layer-group"></i></span>
                                <select name="semester" class="form-select">
                                    <option>1st Semester</option>
                                    <option>2nd Semester</option>
                                    <option>Summer</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label">School Year</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar-alt"></i></span>
                                <input type="text" name="school_year" class="form-control" value="2024-2025">
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Description (Optional)</label>
                            <textarea name="description" class="form-control" rows="3" placeholder="Brief details..."></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <div class="row w-100 g-2">
                        <div class="col-6">
                            <button type="button" class="btn btn-modal-cancel" data-bs-dismiss="modal">Cancel</button>
                        </div>
                        <div class="col-6">
                            <button type="submit" name="add_subject" class="btn btn-modal-action">Create Subject</button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="editSubjectModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title">Edit Subject</h5>
                <p>Update course details and status.</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <form action="" method="POST">
                <input type="hidden" name="edit_id" id="edit_id">
                <div class="modal-body">
                    <div class="mb-4 p-3 bg-light rounded-3 border">
                        <label class="form-label mb-2">Subject Status</label>
                        <select name="edit_status" id="edit_status" class="form-select border shadow-sm">
                            <option value="Active">Active (Visible)</option>
                            <option value="Inactive">Inactive (Hidden)</option>
                        </select>
                    </div>
                    <div class="row g-3">
                        <div class="col-4">
                            <label class="form-label">Code</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-hashtag"></i></span>
                                <input type="text" name="edit_code" id="edit_code" class="form-control" required>
                            </div>
                        </div>
                        <div class="col-8">
                            <label class="form-label">Name</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-book"></i></span>
                                <input type="text" name="edit_name" id="edit_name" class="form-control" required>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Semester</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-layer-group"></i></span>
                                <select name="edit_semester" id="edit_semester" class="form-select">
                                    <option>1st Semester</option>
                                    <option>2nd Semester</option>
                                    <option>Summer</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label">School Year</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="far fa-calendar-alt"></i></span>
                                <input type="text" name="edit_year" id="edit_year" class="form-control">
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Description</label>
                            <textarea name="edit_desc" id="edit_desc" class="form-control" rows="3"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                     <div class="row w-100 g-2">
                        <div class="col-6">
                            <button type="button" class="btn btn-modal-cancel" data-bs-dismiss="modal">Cancel</button>
                        </div>
                        <div class="col-6">
                            <button type="submit" name="update_subject" class="btn btn-modal-action">Save Changes</button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // Initialize Tooltips
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
      return new bootstrap.Tooltip(tooltipTriggerEl)
    })

    // Sidebar Logic
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar-wrapper");
    const overlay = document.getElementById("sidebar-overlay");
    toggleButton.onclick = function () { sidebar.classList.toggle("toggled"); overlay.classList.toggle("active"); };
    overlay.onclick = function () { sidebar.classList.remove("toggled"); overlay.classList.remove("active"); };

    // --- PROMPT LOGIC FOR ADDING SCHEDULE ---
    <?php if ($alert_type == 'success' && strpos($alert_message, 'created') !== false): ?>
        Swal.fire({
            icon: 'success',
            title: 'Subject Created!',
            text: 'Do you want to add a class schedule for this subject now?',
            showCancelButton: true,
            confirmButtonText: 'Yes, Add Schedule',
            cancelButtonText: 'Not Now',
            confirmButtonColor: '<?= $primary_color ?>',
            cancelButtonColor: '#94a3b8',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) {
                // Redirect to Manage Schedules and trigger Modal
                window.location.href = 'manage_schedules.php?action=add&subject_id=<?php echo $new_subject_id; ?>';
            }
        });
    <?php elseif ($alert_type == 'success'): ?>
        Swal.fire({ icon: 'success', title: 'Success', text: '<?php echo $alert_message; ?>', toast: true, position: 'top-end', showConfirmButton: false, timer: 3000 });
    <?php elseif ($alert_type == 'error'): ?>
        Swal.fire({ icon: 'error', title: 'Error', text: '<?php echo $alert_message; ?>' });
    <?php endif; ?>

    // Delete Confirmation
    function confirmDelete(id) {
        Swal.fire({
            title: 'Delete Subject?', text: "This will remove the subject and related data.", icon: 'warning',
            showCancelButton: true, confirmButtonColor: '<?= $danger_color ?>', confirmButtonText: 'Yes, delete it'
        }).then((result) => {
            if (result.isConfirmed) { document.getElementById('delete_subject_id').value = id; document.getElementById('deleteForm').submit(); }
        });
    }

    // Search Filter
    const searchInput = document.getElementById('searchInput');
    const mobileSearchInput = document.getElementById('mobileSearchInput');
    
    function filterItems(e) {
        let filter = e.target.value.toLowerCase();
        document.querySelectorAll('.subject-item').forEach(item => {
            item.style.display = item.textContent.toLowerCase().includes(filter) ? '' : 'none';
        });
    }
    if(searchInput) searchInput.addEventListener('keyup', filterItems);
    if(mobileSearchInput) mobileSearchInput.addEventListener('keyup', filterItems);

    // Edit Modal Logic
    function openEditModal(data) {
        document.getElementById('edit_id').value = data.id;
        document.getElementById('edit_code').value = data.subject_code;
        document.getElementById('edit_name').value = data.subject_name;
        document.getElementById('edit_semester').value = data.semester;
        document.getElementById('edit_year').value = data.school_year;
        document.getElementById('edit_desc').value = data.description || '';
        
        // STATUS NORMALIZATION FIX
        // Ensure status matches the Option Value exactly (e.g. "active" -> "Active")
        if (data.status) {
            let s = data.status.trim();
            // Capitalize first letter, lowercase the rest
            let cleanStatus = s.charAt(0).toUpperCase() + s.slice(1).toLowerCase();
            document.getElementById('edit_status').value = cleanStatus;
        } else {
            // Default to Active if undefined
            document.getElementById('edit_status').value = 'Active';
        }

        new bootstrap.Modal(document.getElementById('editSubjectModal')).show();
    }
</script>
</body>
</html>
<?php $conn->close(); ?>