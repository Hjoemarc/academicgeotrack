<?php
// manage_component.php
session_start();

// --- CONFIGURATION ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

// --- AUTHENTICATION CHECK ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

require_once 'connection_db.php';

$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['full_name'] ?? 'Teacher';

// --- FETCH DYNAMIC SYSTEM COLORS ---
$primary_color = '#4f46e5'; // Default
$stmt_color = $conn->prepare("SELECT setting_value FROM login_customization WHERE setting_key = 'primary_color'");
if ($stmt_color) {
    $stmt_color->execute();
    $res_color = $stmt_color->get_result();
    if ($row_color = $res_color->fetch_assoc()) {
        $primary_color = $row_color['setting_value'];
    }
    $stmt_color->close();
}

// --- INITIALIZE VARIABLES ---
$selected_subject_id = filter_input(INPUT_GET, 'subject_id', FILTER_VALIDATE_INT);
$selected_period_id = filter_input(INPUT_GET, 'period_id', FILTER_VALIDATE_INT);

// --- HELPER FUNCTIONS ---
function getCurrentTotalWeight($conn, $period_id, $exclude_id = null) {
    $sql = "SELECT SUM(weight) as total FROM grade_components WHERE period_id = ?";
    $params = [$period_id];
    $types = "i";
    if ($exclude_id) {
        $sql .= " AND id != ?";
        $types .= "i";
        $params[] = $exclude_id;
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float)($res['total'] ?? 0);
}

function checkDuplicateComponent($conn, $period_id, $name, $exclude_id = null) {
    $sql = "SELECT id FROM grade_components WHERE period_id = ? AND component_name = ?";
    $params = [$period_id, $name];
    $types = "is";
    if ($exclude_id) {
        $sql .= " AND id != ?";
        $types .= "i";
        $params[] = $exclude_id;
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $stmt->store_result();
    $exists = $stmt->num_rows > 0;
    $stmt->close();
    return $exists;
}

// --- HANDLE POST ACTIONS (CRUD) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirect_base = "manage_component.php?subject_id=" . ($_POST['subject_id'] ?? '') . "&period_id=" . ($_POST['period_id'] ?? '');

    try {
        if (isset($_POST['action'])) {
            $action = $_POST['action'];
            $period_id = filter_input(INPUT_POST, 'period_id', FILTER_VALIDATE_INT);
            
            // 1. ADD COMPONENT
            if ($action === 'add') {
                $name = trim($_POST['component_name']);
                $weight = filter_input(INPUT_POST, 'weight', FILTER_VALIDATE_FLOAT);
                
                if ($name && $weight > 0) {
                    if (checkDuplicateComponent($conn, $period_id, $name)) {
                         $_SESSION['swal_error'] = "The component '{$name}' already exists in this period.";
                    } else {
                        $current_total = getCurrentTotalWeight($conn, $period_id);
                        if (($current_total + $weight) > 100.01) {
                            $_SESSION['swal_error'] = "Total weight cannot exceed 100%. Current: {$current_total}%";
                        } else {
                            $stmt = $conn->prepare("INSERT INTO grade_components (period_id, component_name, weight, default_total_score) VALUES (?, ?, ?, 100)");
                            $stmt->bind_param("isd", $period_id, $name, $weight);
                            if ($stmt->execute()) $_SESSION['swal_success'] = "Component added successfully.";
                            else $_SESSION['swal_error'] = "Error adding component.";
                        }
                    }
                }
            }
            
            // 2. EDIT COMPONENT
            elseif ($action === 'edit') {
                $comp_id = filter_input(INPUT_POST, 'component_id', FILTER_VALIDATE_INT);
                $name = trim($_POST['component_name']);
                $weight = filter_input(INPUT_POST, 'weight', FILTER_VALIDATE_FLOAT);

                if ($comp_id && $name && $weight > 0) {
                    if (checkDuplicateComponent($conn, $period_id, $name, $comp_id)) {
                        $_SESSION['swal_error'] = "The component '{$name}' already exists in this period.";
                    } else {
                        $current_total = getCurrentTotalWeight($conn, $period_id, $comp_id);
                        if (($current_total + $weight) > 100.01) {
                            $_SESSION['swal_error'] = "Total weight cannot exceed 100%.";
                        } else {
                            $stmt = $conn->prepare("UPDATE grade_components SET component_name = ?, weight = ? WHERE id = ? AND period_id = ?");
                            $stmt->bind_param("sdii", $name, $weight, $comp_id, $period_id);
                            if ($stmt->execute()) $_SESSION['swal_success'] = "Component updated successfully.";
                        }
                    }
                }
            }
            
            // 3. DELETE COMPONENT
            elseif ($action === 'delete') {
                $comp_id = filter_input(INPUT_POST, 'component_id', FILTER_VALIDATE_INT);
                if ($comp_id) {
                    $stmt = $conn->prepare("DELETE FROM grade_components WHERE id = ? AND period_id = ?");
                    $stmt->bind_param("ii", $comp_id, $period_id);
                    if ($stmt->execute()) $_SESSION['swal_success'] = "Component deleted successfully.";
                }
            }
        }
    } catch (Exception $e) {
        $_SESSION['swal_error'] = "An unexpected error occurred.";
    }

    header("Location: " . $redirect_base);
    exit;
}

// --- FETCH DATA FOR VIEW ---
// 1. Fetch Subjects
$subjects = [];
$stmt = $conn->prepare("
    SELECT s.id, s.subject_code, s.subject_name 
    FROM subjects s 
    WHERE s.teacher_id = ? AND s.status = 'active' 
    ORDER BY s.subject_code
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$subjects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// 2. Fetch Periods
$periods = [];
if ($selected_subject_id) {
    $stmt = $conn->prepare("SELECT id, period_name, weight FROM grade_periods WHERE subject_id = ? AND teacher_id = ? AND status = 'Active'");
    $stmt->bind_param("ii", $selected_subject_id, $user_id);
    $stmt->execute();
    $periods = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

// 3. Fetch Components
$components = [];
$total_weight = 0;
$remaining_weight = 100;
$current_period_name = "";

if ($selected_period_id) {
    // Period Details
    $stmt = $conn->prepare("SELECT period_name FROM grade_periods WHERE id = ?");
    $stmt->bind_param("i", $selected_period_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    if ($res) $current_period_name = $res['period_name'];
    $stmt->close();

    // Components
    $stmt = $conn->prepare("SELECT * FROM grade_components WHERE period_id = ? ORDER BY id ASC");
    $stmt->bind_param("i", $selected_period_id);
    $stmt->execute();
    $components = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($components as $c) $total_weight += $c['weight'];
    $remaining_weight = 100 - $total_weight;
}

// 4. Fetch Templates
$templates = [];
$res_temp = $conn->query("SELECT template_name FROM component_templates ORDER BY template_name");
if ($res_temp) $templates = $res_temp->fetch_all(MYSQLI_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Components - GeoTrack</title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            --primary-color: <?= $primary_color ?>; 
            --primary-hover: color-mix(in srgb, var(--primary-color), black 10%);
            --primary-light: color-mix(in srgb, var(--primary-color), white 90%);
            --secondary-bg: #f8fafc;
            --text-main: #1e293b;
            --text-light: #64748b;
            --card-border: #e2e8f0;
        }

        body { background-color: #f1f5f9; font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); overflow-x: hidden; }

        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        #sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; background: rgba(0,0,0,0.4); z-index: 1040; }
        #sidebar-overlay.active { display: block; }
        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; } }

        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .clean-card { background: white; border: 1px solid var(--card-border); border-radius: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.02); overflow: hidden; margin-bottom: 1.5rem; }
        
        .filter-bar { background: #f8fafc; padding: 1.5rem; border-bottom: 1px solid var(--card-border); }
        .form-label-sm { font-size: 0.75rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 0.5rem; letter-spacing: 0.5px; }
        .form-select-custom { border-radius: 10px; border: 1px solid #e2e8f0; padding: 0.6rem 1rem; font-size: 0.9rem; background-color: white; }
        .form-select-custom:focus { border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(var(--primary-color), 0.1); }

        /* Component Cards */
        .component-card {
            background: white;
            border: 1px solid var(--card-border);
            border-radius: 16px;
            transition: transform 0.2s, box-shadow 0.2s;
            overflow: hidden;
            height: 100%;
            display: flex;
            flex-direction: column;
        }
        .component-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.05);
            border-color: var(--primary-color);
        }
        /* REMOVED .card-header-stripe CLASS HERE */
        
        .weight-badge {
            background-color: var(--primary-light);
            color: var(--primary-color);
            font-weight: 700;
            padding: 0.35rem 0.75rem;
            border-radius: 50px;
            font-size: 0.85rem;
        }

        /* Buttons */
        .btn-dynamic { background-color: var(--primary-color); border-color: var(--primary-color); color: white; font-weight: 600; }
        .btn-dynamic:hover { background-color: var(--primary-hover); border-color: var(--primary-hover); color: white; }
        
        .btn-dynamic-outline { background-color: transparent; border: 2px solid #e2e8f0; color: #64748b; font-weight: 600; }
        .btn-dynamic-outline:hover { border-color: #cbd5e1; background-color: #f1f5f9; color: #334155; }

        .btn-card-action {
            font-size: 0.85rem;
            font-weight: 600;
            padding: 0.5rem;
            border-radius: 8px;
            transition: all 0.2s;
        }
        .btn-card-edit { background: #f1f5f9; color: #475569; border: none; }
        .btn-card-edit:hover { background: var(--primary-light); color: var(--primary-color); }
        .btn-card-delete { background: #fef2f2; color: #ef4444; border: none; }
        .btn-card-delete:hover { background: #fee2e2; color: #dc2626; }

        /* Progress Bar */
        .progress-slim { height: 8px; border-radius: 10px; background: #e2e8f0; margin-top: 0.5rem; overflow: hidden; }
        .progress-bar-custom { background: linear-gradient(90deg, var(--primary-color), var(--primary-hover)); height: 100%; border-radius: 10px; transition: width 0.5s ease; }

        /* Modal */
        .modal-header-modern { background: linear-gradient(135deg, var(--primary-color) 0%, var(--primary-hover) 100%); padding: 1.5rem 2rem; border: none; position: relative; color: white; }
        .modal-content { border: none; border-radius: 20px; overflow: hidden; box-shadow: 0 20px 40px rgba(0,0,0,0.2); }

        .empty-state { padding: 4rem 2rem; text-center: center; color: #94a3b8; }
        .empty-state i { font-size: 3rem; margin-bottom: 1rem; opacity: 0.5; }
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
                <div><h5 class="fw-bold m-0 text-dark">Grade Components</h5></div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?= htmlspecialchars($user_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Teacher</div>
                    </div>
                    <div class="text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" 
                         style="width: 40px; height: 40px; background-color: var(--primary-color);">
                        <?= strtoupper(substr($user_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="clean-card mb-4">
                <form method="GET" action="manage_component.php" id="filterForm" class="filter-bar">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label-sm">Select Subject</label>
                            <select name="subject_id" class="form-select form-select-custom" onchange="this.form.submit()">
                                <option value="">-- Choose Subject --</option>
                                <?php foreach ($subjects as $s): ?>
                                    <option value="<?= $s['id'] ?>" <?= ($selected_subject_id == $s['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($s['subject_code'] . ' - ' . $s['subject_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label-sm">Select Period</label>
                            <select name="period_id" class="form-select form-select-custom" onchange="this.form.submit()" <?= !$selected_subject_id ? 'disabled' : '' ?>>
                                <option value="">-- Choose Period --</option>
                                <?php foreach ($periods as $p): ?>
                                    <option value="<?= $p['id'] ?>" <?= ($selected_period_id == $p['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($p['period_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <button type="button" class="btn btn-dynamic w-100 py-2 rounded-3" 
                                    style="height: 42px;"
                                    onclick="openAddModal()" 
                                    <?= (!$selected_period_id || $remaining_weight <= 0) ? 'disabled' : '' ?>>
                                <i class="fas fa-plus me-2"></i> Add
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            <?php if ($selected_period_id): ?>
                
                <div class="clean-card p-4 mb-4">
                    <div class="row align-items-center">
                        <div class="col-md-6">
                            <h5 class="fw-bold text-dark mb-1">Weight Distribution</h5>
                            <p class="small text-muted mb-0">Total weight must equal 100%</p>
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between text-muted small fw-bold mb-1">
                                <span>Used: <?= number_format($total_weight, 1) ?>%</span>
                                <span class="<?= $remaining_weight < 0 ? 'text-danger' : 'text-success' ?>">
                                    Remaining: <?= number_format($remaining_weight, 1) ?>%
                                </span>
                            </div>
                            <div class="progress-slim">
                                <div class="progress-bar-custom" style="width: <?= min($total_weight, 100) ?>%; background: <?= $total_weight > 100 ? '#ef4444' : '' ?>;"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if (empty($components)): ?>
                    <div class="clean-card empty-state">
                        <i class="fas fa-clipboard-list"></i>
                        <h5>No Components Yet</h5>
                        <p>Click "Add" to define grading criteria (e.g., Quiz, Exam).</p>
                    </div>
                <?php else: ?>
                    
                    <div class="row g-4">
                        <?php foreach ($components as $comp): ?>
                            <div class="col-md-6 col-xl-4">
                                <div class="component-card">
                                    <div class="card-body p-4 d-flex flex-column h-100">
                                        
                                        <div class="d-flex justify-content-between align-items-start mb-3">
                                            <div>
                                                <h5 class="fw-bold text-dark mb-1"><?= htmlspecialchars($comp['component_name']) ?></h5>
                                                <small class="text-muted"><i class="fas fa-tag me-1"></i>Component ID: #<?= $comp['id'] ?></small>
                                            </div>
                                            <span class="weight-badge">
                                                <?= number_format($comp['weight'], 0) ?>%
                                            </span>
                                        </div>

                                        <p class="text-muted small mb-4">
                                            Default max score: 100 pts
                                        </p>

                                        <div class="mt-auto pt-3 border-top d-flex gap-2">
                                            <button class="btn btn-card-action btn-card-edit flex-grow-1" onclick='openEditModal(<?= json_encode($comp) ?>)'>
                                                <i class="fas fa-pen me-2"></i>Edit
                                            </button>
                                            <button class="btn btn-card-action btn-card-delete flex-grow-1" onclick="deleteComponent(<?= $comp['id'] ?>)">
                                                <i class="fas fa-trash me-2"></i>Delete
                                            </button>
                                        </div>

                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                <?php endif; ?>

            <?php else: ?>
                <div class="clean-card empty-state">
                    <i class="fas fa-arrow-up"></i>
                    <h5>Select Subject & Period</h5>
                    <p>Choose options above to manage grading components.</p>
                </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<div class="modal fade" id="componentModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title" id="modalTitle">Add Component</h5>
            </div>
            <form method="POST" action="manage_component.php">
                <div class="modal-body p-4">
                    <input type="hidden" name="action" id="formAction" value="add">
                    <input type="hidden" name="component_id" id="componentId">
                    <input type="hidden" name="subject_id" value="<?= $selected_subject_id ?>">
                    <input type="hidden" name="period_id" value="<?= $selected_period_id ?>">

                    <div class="mb-4">
                        <label class="form-label-sm">Component Type</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="fas fa-tag text-muted"></i></span>
                            <select name="component_name" id="componentName" class="form-select form-select-custom border-start-0 ps-0" required>
                                <option value="" disabled selected>Select component type...</option>
                                <?php foreach ($templates as $t): ?>
                                    <option value="<?= htmlspecialchars($t['template_name']) ?>">
                                        <?= htmlspecialchars($t['template_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-text small mt-2"><i class="fas fa-info-circle me-1"></i> Duplicates are not allowed.</div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label-sm">Weight Percentage</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="fas fa-percentage text-muted"></i></span>
                            <input type="number" name="weight" id="componentWeight" class="form-control form-select-custom border-start-0 ps-0" step="0.01" min="1" max="100" placeholder="e.g. 20" required>
                        </div>
                        <div class="form-text small mt-2" id="weightHint">
                            Remaining available: <strong><?= number_format($remaining_weight, 2) ?>%</strong>
                        </div>
                    </div>

                    <div class="row g-2">
                        <div class="col-6">
                            <button type="button" class="btn btn-dynamic-outline w-100 py-2 rounded-3" data-bs-dismiss="modal">Cancel</button>
                        </div>
                        <div class="col-6">
                            <button type="submit" class="btn btn-dynamic w-100 py-2 rounded-3">Save</button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<form id="deleteForm" method="POST" action="manage_component.php">
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="component_id" id="deleteId">
    <input type="hidden" name="subject_id" value="<?= $selected_subject_id ?>">
    <input type="hidden" name="period_id" value="<?= $selected_period_id ?>">
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    const toggleButton = document.getElementById("menu-toggle");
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

    const modal = new bootstrap.Modal(document.getElementById('componentModal'));
    const remainingWeight = <?= json_encode($remaining_weight) ?>;

    function openAddModal() {
        document.getElementById('modalTitle').innerText = 'Add Component';
        document.getElementById('formAction').value = 'add';
        document.getElementById('componentId').value = '';
        document.getElementById('componentName').value = '';
        document.getElementById('componentWeight').value = '';
        document.getElementById('componentWeight').max = remainingWeight > 0 ? remainingWeight : 0;
        document.getElementById('weightHint').innerHTML = `Remaining available: <strong>${remainingWeight.toFixed(2)}%</strong>`;
        
        document.querySelectorAll('#componentName option').forEach(opt => opt.disabled = false);
        modal.show();
    }

    function openEditModal(data) {
        document.getElementById('modalTitle').innerText = 'Edit Component';
        document.getElementById('formAction').value = 'edit';
        document.getElementById('componentId').value = data.id;
        document.getElementById('componentName').value = data.component_name;
        document.getElementById('componentWeight').value = data.weight;
        
        const currentMax = remainingWeight + parseFloat(data.weight);
        document.getElementById('componentWeight').max = currentMax.toFixed(2);
        document.getElementById('weightHint').innerHTML = `Max allowed for this item: <strong>${currentMax.toFixed(2)}%</strong>`;
        
        modal.show();
    }

    function deleteComponent(id) {
        Swal.fire({
            title: 'Are you sure?',
            text: "This component and all associated grades will be removed.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Yes, delete it'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('deleteId').value = id;
                document.getElementById('deleteForm').submit();
            }
        });
    }

    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({icon: 'success', title: 'Success', text: '<?= $_SESSION['swal_success'] ?>', timer: 2000, showConfirmButton: false});
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>
    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({icon: 'error', title: 'Error', text: '<?= $_SESSION['swal_error'] ?>'});
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>
</script>
</body>
</html>