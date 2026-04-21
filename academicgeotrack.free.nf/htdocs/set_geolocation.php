<?php
// admin_set_geolocation.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

// --- 1. AUTHENTICATION CHECK ---
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

require_once 'connection_db.php'; 

// --- 2. FLASH MESSAGE LOGIC (THE FIX) ---
// Check if there is a message stored in the session from a previous action
$alert_type = "";
$alert_message = "";

if (isset($_SESSION['alert_type']) && isset($_SESSION['alert_message'])) {
    $alert_type = $_SESSION['alert_type'];
    $alert_message = $_SESSION['alert_message'];
    
    // Clear them so the message doesn't appear again on manual refresh
    unset($_SESSION['alert_type']);
    unset($_SESSION['alert_message']);
}
// ----------------------------------------

$user_id   = $_SESSION['user_id'];
$user_name = $_SESSION['full_name'] ?? 'User';
$user_role = $_SESSION['role']; 

// --- 3. FETCH DATA BASED ON ROLE ---
$subjects = [];
$fences = [];

if ($user_role === 'admin') {
    $subjects = $conn->query("SELECT id, subject_name, subject_code FROM subjects WHERE status = 'active' ORDER BY subject_name")->fetch_all(MYSQLI_ASSOC);
    $fences = $conn->query("
        SELECT gf.*, s.subject_code, s.subject_name, sec.section_name
        FROM geolocation_fences gf
        LEFT JOIN subjects s ON gf.target_subject_id = s.id
        LEFT JOIN sections sec ON gf.target_section_id = sec.id
        ORDER BY gf.id DESC
    ")->fetch_all(MYSQLI_ASSOC);

} else {
    $stmt = $conn->prepare("SELECT id, subject_name, subject_code FROM subjects WHERE teacher_id = ? AND status = 'active' ORDER BY subject_name");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $subjects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $stmt = $conn->prepare("
        SELECT gf.*, s.subject_code, s.subject_name, sec.section_name
        FROM geolocation_fences gf
        LEFT JOIN subjects s ON gf.target_subject_id = s.id
        LEFT JOIN sections sec ON gf.target_section_id = sec.id
        WHERE s.teacher_id = ? OR gf.target_type = 'all_school'
        ORDER BY gf.id DESC
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $fences = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

$sections = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name")->fetch_all(MYSQLI_ASSOC);


// --- 4. HANDLE FORM ACTIONS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $fence_id = filter_input(INPUT_POST, 'fence_id', FILTER_VALIDATE_INT);

    try {
        if ($action === 'set_fence') {
            $fence_name = trim($_POST['fence_name']);
            $target_type = $_POST['target_type'];
            $lat = $_POST['latitude'];
            $lon = $_POST['longitude'];
            $rad = $_POST['radius_meters'];
            $active = isset($_POST['is_active']) ? 1 : 0;
            
            $sub_id = !empty($_POST['target_subject_id']) ? $_POST['target_subject_id'] : NULL;
            $sec_id = !empty($_POST['target_section_id']) ? $_POST['target_section_id'] : NULL;

            if ($target_type === 'subject' && !$sub_id) throw new Exception("Subject is required.");
            if ($target_type === 'section' && (!$sub_id || !$sec_id)) throw new Exception("Subject and Section required.");

            $stmt = $conn->prepare("INSERT INTO geolocation_fences (fence_name, target_type, target_subject_id, target_section_id, latitude, longitude, radius_meters, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("ssiidddi", $fence_name, $target_type, $sub_id, $sec_id, $lat, $lon, $rad, $active);
            
            if($stmt->execute()){
                // Store success in Session
                $_SESSION['alert_type'] = "success";
                $_SESSION['alert_message'] = "Geofence created successfully!";
            } else {
                throw new Exception($stmt->error);
            }
        }

        if ($action === 'edit_fence_details') {
            $fence_name = trim($_POST['edit_fence_name']);
            $target_type = $_POST['edit_target_type'];
            $lat = $_POST['edit_latitude'];
            $lon = $_POST['edit_longitude'];
            $rad = $_POST['edit_radius_meters'];
            $active = isset($_POST['edit_is_active']) ? 1 : 0;

            $sub_id = !empty($_POST['edit_target_subject_id']) ? $_POST['edit_target_subject_id'] : NULL;
            $sec_id = !empty($_POST['edit_target_section_id']) ? $_POST['edit_target_section_id'] : NULL;

            if ($target_type === 'all_school') { $sub_id = NULL; $sec_id = NULL; }
            elseif ($target_type === 'subject') { $sec_id = NULL; }

            $stmt = $conn->prepare("UPDATE geolocation_fences SET fence_name=?, target_type=?, target_subject_id=?, target_section_id=?, latitude=?, longitude=?, radius_meters=?, is_active=? WHERE id=?");
            $stmt->bind_param("ssiidddii", $fence_name, $target_type, $sub_id, $sec_id, $lat, $lon, $rad, $active, $fence_id);
            
            if($stmt->execute()) {
                $_SESSION['alert_type'] = "success";
                $_SESSION['alert_message'] = "Geofence updated successfully!";
            } else {
                throw new Exception($stmt->error);
            }
        }

        if ($action === 'delete_fence') {
            $stmt = $conn->prepare("DELETE FROM geolocation_fences WHERE id = ?");
            $stmt->bind_param("i", $fence_id);
            if($stmt->execute()) {
                $_SESSION['alert_type'] = "success";
                $_SESSION['alert_message'] = "Geofence deleted.";
            }
        }

        if ($action === 'toggle_status') {
            $stmt = $conn->prepare("UPDATE geolocation_fences SET is_active = NOT is_active WHERE id = ?");
            $stmt->bind_param("i", $fence_id);
            if($stmt->execute()) {
                $_SESSION['alert_type'] = "success";
                $_SESSION['alert_message'] = "Status updated.";
            }
        }

    } catch (Exception $e) {
        // Store Error in Session
        $_SESSION['alert_type'] = "error";
        $_SESSION['alert_message'] = $e->getMessage();
    }

    // --- REDIRECT TO SELF (PRG Pattern) ---
    // This prevents the "Confirm Form Resubmission" popup and ensures alerts persist
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Geolocation | GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            --primary-color: #4f46e5;
            --primary-hover: #4338ca;
            --text-main: #1e293b;
            --text-light: #64748b;
            --card-border: #e2e8f0;
            --bg-page: #f1f5f9;
        }

        body { background-color: var(--bg-page); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); overflow-x: hidden; }

        /* --- LAYOUT --- */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; transition: margin 0.3s ease-in-out; min-height: 100vh; margin-left: 280px; }
        @media (max-width: 992px) { #page-content-wrapper { margin-left: 0; } }
        
        #sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; background: rgba(0,0,0,0.4); z-index: 1040; }
        #sidebar-overlay.active { display: block; }

        /* --- CARDS --- */
        .clean-card {
            background: white; border: 1px solid var(--card-border); border-radius: 16px;
            transition: all 0.2s ease; height: 100%; display: flex; flex-direction: column;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }
        .clean-card:hover { transform: translateY(-4px); box-shadow: 0 10px 20px -5px rgba(0,0,0,0.08); border-color: #cbd5e1; }
        
        .card-top { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 12px; }
        .scope-badge {
            font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;
            padding: 5px 10px; border-radius: 6px;
        }
        .scope-global { background: #e0f2fe; color: #0284c7; } /* Blue */
        .scope-subject { background: #f3e8ff; color: #9333ea; } /* Purple */
        .scope-section { background: #ffedd5; color: #ea580c; } /* Orange */

        .fence-title { font-size: 1.1rem; font-weight: 800; color: var(--text-main); margin-bottom: 5px; line-height: 1.3; }
        
        .meta-row { display: flex; align-items: center; gap: 8px; font-size: 0.85rem; color: var(--text-light); margin-bottom: 4px; }
        .meta-row i { width: 16px; text-align: center; color: #94a3b8; }

        .card-actions {
            margin-top: auto; padding: 1rem 1.5rem; border-top: 1px solid #f1f5f9;
            display: flex; justify-content: flex-end; gap: 8px;
        }
        .action-btn {
            border: none; background: transparent; width: 32px; height: 32px;
            display: flex; align-items: center; justify-content: center; border-radius: 8px;
            transition: all 0.2s; cursor: pointer;
        }
        .action-btn.edit { color: var(--primary-color); background: #eef2ff; }
        .action-btn.edit:hover { background: #e0e7ff; color: #4338ca; }
        .action-btn.delete { color: #ef4444; background: #fef2f2; }
        .action-btn.delete:hover { background: #fee2e2; color: #dc2626; }
        .action-btn.toggle { color: #10b981; background: #ecfdf5; }
        .action-btn.toggle.off { color: #64748b; background: #f1f5f9; }

        /* --- MODAL --- */
        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); overflow: hidden; }
        .modal-header-modern {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            padding: 2rem; border: none; position: relative; color: white;
        }
        .modal-header-modern h5 { font-weight: 800; font-size: 1.5rem; position: relative; z-index: 2; margin: 0; }
        .modal-header-modern p { opacity: 0.85; font-size: 0.9rem; margin: 5px 0 0; position: relative; z-index: 2; }
        .modal-header-modern::after {
            content: '\f3c5'; font-family: "Font Awesome 6 Free"; font-weight: 900;
            position: absolute; right: -20px; bottom: -30px; font-size: 140px;
            opacity: 0.12; transform: rotate(-15deg); pointer-events: none; z-index: 1;
        }

        .input-group-text { background: #f8fafc; border: 1px solid #e2e8f0; color: #64748b; }
        .form-control, .form-select { border: 1px solid #e2e8f0; padding: 0.75rem 1rem; }
        .form-label { font-size: 0.75rem; font-weight: 700; text-transform: uppercase; color: #94a3b8; margin-bottom: 5px; }
        
        .btn-modal-action { width: 100%; padding: 12px; border-radius: 50px; font-weight: 700; background: var(--primary-color); border:none; color: white; }
        .btn-modal-action:hover { background: var(--primary-hover); }

        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
        
        .search-input {
            border-radius: 50px; border: 1px solid #e2e8f0; padding: 10px 20px 10px 40px;
            background: #fff url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" fill="%2394a3b8"><path d="M416 208c0 45.9-14.9 88.3-40 122.7L502.6 457.4c12.5 12.5 12.5 32.8 0 45.3s-32.8 12.5-45.3 0L330.7 376c-34.4 25.2-76.8 40-122.7 40C93.1 416 0 322.9 0 208S93.1 0 208 0s208 93.1 208 208zM208 352a144 144 0 1 0 0-288 144 144 0 1 0 0 288z"/></svg>') no-repeat 15px center/14px;
        }
    </style>
</head>
<body>

<div id="sidebar-overlay"></div>
<div class="d-flex" id="wrapper">
    
    <?php 
    if ($user_role === 'admin') {
        include 'admin_sidebar.php'; 
    } else {
        include 'sidebar.php'; // Teachers usually use this one
    }
    ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100 gap-3">
                <button class="btn btn-light d-lg-none rounded-circle shadow-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                
                <div class="flex-grow-1 d-none d-md-block" style="max-width: 320px;">
                    <input type="text" id="searchInput" class="form-control search-input" placeholder="Search fences...">
                </div>

                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($user_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;"><?php echo ucfirst($user_role); ?></div>
                    </div>
                    <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px;">
                        <?php echo strtoupper(substr($user_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
            <div class="w-100 mt-3 d-md-none">
                <input type="text" id="mobileSearchInput" class="form-control search-input" placeholder="Search fences...">
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="d-flex flex-column flex-sm-row justify-content-between align-items-start align-items-sm-end mb-4 gap-3">
                <div>
                    <h2 class="fw-bold text-dark m-0">Geolocation</h2>
                    <p class="text-muted small m-0">Manage attendance zones and fencing rules.</p>
                </div>
                <button class="btn btn-primary px-4 py-2 rounded-pill fw-bold shadow-sm" onclick="openAddModal()">
                    <i class="fas fa-plus me-2"></i> New Geofence
                </button>
            </div>

            <?php if (empty($fences)): ?>
                <div class="empty-state">
                    <i class="fas fa-map-marked-alt fa-4x mb-3 text-secondary opacity-25"></i>
                    <h5 class="fw-bold">No Geofences Found</h5>
                    <p class="small">Create your first rule to start tracking attendance locations.</p>
                </div>
            <?php else: ?>
                <div class="row g-4" id="fenceGrid">
                    <?php foreach ($fences as $fence): 
                        $isActive = $fence['is_active'] == 1;
                        $scopeClass = 'scope-global';
                        $scopeText = 'Global';
                        if ($fence['target_type'] === 'subject') { $scopeClass = 'scope-subject'; $scopeText = 'Subject'; }
                        if ($fence['target_type'] === 'section') { $scopeClass = 'scope-section'; $scopeText = 'Section'; }
                    ?>
                    <div class="col-md-6 col-lg-4 col-xl-3 fence-item">
                        <div class="clean-card <?php echo !$isActive ? 'bg-light border-dashed' : ''; ?>">
                            <div class="card-body p-4">
                                <div class="card-top">
                                    <span class="scope-badge <?php echo $scopeClass; ?>">
                                        <i class="fas fa-crosshairs me-1"></i> <?php echo $scopeText; ?>
                                    </span>
                                    <?php if ($isActive): ?>
                                        <i class="fas fa-circle text-success" style="font-size: 8px;" title="Active"></i>
                                    <?php else: ?>
                                        <i class="fas fa-circle text-secondary" style="font-size: 8px;" title="Inactive"></i>
                                    <?php endif; ?>
                                </div>

                                <h4 class="fence-title text-truncate"><?php echo htmlspecialchars($fence['fence_name']); ?></h4>
                                
                                <div class="mt-3">
                                    <?php if ($fence['target_type'] === 'subject' || $fence['target_type'] === 'section'): ?>
                                        <div class="meta-row text-primary">
                                            <i class="fas fa-book"></i> 
                                            <span class="fw-semibold"><?php echo htmlspecialchars($fence['subject_code'] ?? 'N/A'); ?></span>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <?php if ($fence['target_type'] === 'section'): ?>
                                        <div class="meta-row text-dark">
                                            <i class="fas fa-users"></i> 
                                            <span><?php echo htmlspecialchars($fence['section_name'] ?? 'N/A'); ?></span>
                                        </div>
                                    <?php endif; ?>

                                    <div class="meta-row mt-2">
                                        <i class="fas fa-map-pin"></i>
                                        <span><?php echo number_format($fence['latitude'], 6) . ', ' . number_format($fence['longitude'], 6); ?></span>
                                    </div>
                                    <div class="meta-row">
                                        <i class="fas fa-ruler-combined"></i>
                                        <span><?php echo $fence['radius_meters']; ?> meters radius</span>
                                    </div>
                                </div>
                            </div>

                            <div class="card-actions bg-white">
                                <form method="POST" style="margin:0;">
                                    <input type="hidden" name="action" value="toggle_status">
                                    <input type="hidden" name="fence_id" value="<?php echo $fence['id']; ?>">
                                    <button type="submit" class="action-btn toggle <?php echo $isActive ? '' : 'off'; ?>" title="Toggle Status">
                                        <i class="fas fa-power-off"></i>
                                    </button>
                                </form>

                                <button class="action-btn edit" onclick='openEditModal(<?php echo htmlspecialchars(json_encode($fence), ENT_QUOTES); ?>)' title="Edit">
                                    <i class="fas fa-pen"></i>
                                </button>
                                
                                <button class="action-btn delete" onclick="confirmDelete(<?php echo $fence['id']; ?>)" title="Delete">
                                    <i class="fas fa-trash-alt"></i>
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

<form id="deleteForm" method="POST" style="display:none;">
    <input type="hidden" name="action" value="delete_fence">
    <input type="hidden" name="fence_id" id="delete_fence_id">
</form>

<div class="modal fade" id="addFenceModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title">New Geofence</h5>
                <p>Define a new allowed location.</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="set_fence">
                <div class="modal-body p-4">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Fence Name</label>
                            <input type="text" name="fence_name" class="form-control" placeholder="e.g. Main Campus Gate" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Scope</label>
                            <select name="target_type" class="form-select" onchange="toggleFields('add', this.value)" required>
                                <option value="all_school">Global (All School)</option>
                                <option value="subject">Specific Subject</option>
                                <option value="section">Specific Section</option>
                            </select>
                        </div>
                        
                        <div class="col-12 dynamic-field add-subject-row" style="display:none;">
                            <label class="form-label">Subject</label>
                            <select name="target_subject_id" class="form-select">
                                <option value="">Select Subject...</option>
                                <?php foreach($subjects as $s): ?>
                                    <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['subject_code'].' - '.$s['subject_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 dynamic-field add-section-row" style="display:none;">
                            <label class="form-label">Section</label>
                            <select name="target_section_id" class="form-select">
                                <option value="">Select Section...</option>
                                <?php foreach($sections as $s): ?>
                                    <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['section_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-6">
                            <label class="form-label">Latitude</label>
                            <input type="number" step="any" name="latitude" class="form-control" placeholder="7.12345" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Longitude</label>
                            <input type="number" step="any" name="longitude" class="form-control" placeholder="125.12345" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Radius (Meters)</label>
                            <input type="number" step="0.1" name="radius_meters" class="form-control" value="50" required>
                        </div>
                        <div class="col-6 d-flex align-items-end">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="is_active" checked>
                                <label class="form-check-label small">Active immediately</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 px-4 pb-4">
                    <button type="submit" class="btn btn-primary btn-modal-action">Create Rule</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="editFenceModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern" style="background: linear-gradient(135deg, #0ea5e9 0%, #2563eb 100%);">
                <h5 class="modal-title">Edit Geofence</h5>
                <p>Update location parameters.</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="edit_fence_details">
                <input type="hidden" name="fence_id" id="edit_fence_id">
                
                <div class="modal-body p-4">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Fence Name</label>
                            <input type="text" name="edit_fence_name" id="edit_fence_name" class="form-control" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Scope</label>
                            <select name="edit_target_type" id="edit_target_type" class="form-select" onchange="toggleFields('edit', this.value)" required>
                                <option value="all_school">Global (All School)</option>
                                <option value="subject">Specific Subject</option>
                                <option value="section">Specific Section</option>
                            </select>
                        </div>
                        
                        <div class="col-12 dynamic-field edit-subject-row" style="display:none;">
                            <label class="form-label">Subject</label>
                            <select name="edit_target_subject_id" id="edit_target_subject_id" class="form-select">
                                <option value="">Select Subject...</option>
                                <?php foreach($subjects as $s): ?>
                                    <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['subject_code'].' - '.$s['subject_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 dynamic-field edit-section-row" style="display:none;">
                            <label class="form-label">Section</label>
                            <select name="edit_target_section_id" id="edit_target_section_id" class="form-select">
                                <option value="">Select Section...</option>
                                <?php foreach($sections as $s): ?>
                                    <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['section_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-6">
                            <label class="form-label">Latitude</label>
                            <input type="number" step="any" name="edit_latitude" id="edit_latitude" class="form-control" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Longitude</label>
                            <input type="number" step="any" name="edit_longitude" id="edit_longitude" class="form-control" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Radius (Meters)</label>
                            <input type="number" step="0.1" name="edit_radius_meters" id="edit_radius_meters" class="form-control" required>
                        </div>
                        <div class="col-6 d-flex align-items-end">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="edit_is_active" id="edit_is_active">
                                <label class="form-check-label small">Is Active</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 px-4 pb-4">
                    <button type="submit" class="btn btn-primary btn-modal-action" style="background: #0ea5e9;">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // --- SIDEBAR LOGIC ---
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar-wrapper");
    const overlay = document.getElementById("sidebar-overlay");
    if(toggleButton){
        toggleButton.onclick = function () { sidebar.classList.toggle("toggled"); overlay.classList.toggle("active"); };
        overlay.onclick = function () { sidebar.classList.remove("toggled"); overlay.classList.remove("active"); };
    }

    // --- ALERT LOGIC (FIXED) ---
    // This will now work because $alert_type is populated from Session
    <?php if ($alert_type == 'success'): ?>
        Swal.fire({ icon: 'success', title: 'Success', text: '<?php echo $alert_message; ?>', timer: 2000, showConfirmButton: false });
    <?php elseif ($alert_type == 'error'): ?>
        Swal.fire({ icon: 'error', title: 'Error', text: '<?php echo $alert_message; ?>' });
    <?php endif; ?>

    // --- MODAL & FORM LOGIC ---
    function openAddModal() {
        toggleFields('add', 'all_school'); 
        new bootstrap.Modal(document.getElementById('addFenceModal')).show();
    }

    function openEditModal(data) {
        document.getElementById('edit_fence_id').value = data.id;
        document.getElementById('edit_fence_name').value = data.fence_name;
        document.getElementById('edit_target_type').value = data.target_type;
        document.getElementById('edit_latitude').value = data.latitude;
        document.getElementById('edit_longitude').value = data.longitude;
        document.getElementById('edit_radius_meters').value = data.radius_meters;
        document.getElementById('edit_is_active').checked = (data.is_active == 1);
        
        document.getElementById('edit_target_subject_id').value = data.target_subject_id || '';
        document.getElementById('edit_target_section_id').value = data.target_section_id || '';

        toggleFields('edit', data.target_type);
        new bootstrap.Modal(document.getElementById('editFenceModal')).show();
    }

    function toggleFields(mode, type) {
        const subRow = document.querySelector(`.${mode}-subject-row`);
        const secRow = document.querySelector(`.${mode}-section-row`);
        
        subRow.style.display = 'none';
        secRow.style.display = 'none';

        if (type === 'subject') {
            subRow.style.display = 'block';
        } else if (type === 'section') {
            subRow.style.display = 'block';
            secRow.style.display = 'block';
        }
    }

    function confirmDelete(id) {
        Swal.fire({
            title: 'Delete Geofence?', text: "This will remove this rule permanently.", icon: 'warning',
            showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Yes, delete it'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('delete_fence_id').value = id;
                document.getElementById('deleteForm').submit();
            }
        });
    }

    // --- SEARCH FILTER ---
    const searchInput = document.getElementById('searchInput');
    const mobileSearchInput = document.getElementById('mobileSearchInput');
    
    function filterFences(e) {
        let term = e.target.value.toLowerCase();
        document.querySelectorAll('.fence-item').forEach(item => {
            let text = item.textContent.toLowerCase();
            item.style.display = text.includes(term) ? '' : 'none';
        });
    }
    if(searchInput) searchInput.addEventListener('keyup', filterFences);
    if(mobileSearchInput) mobileSearchInput.addEventListener('keyup', filterFences);
</script>
</body>
</html>