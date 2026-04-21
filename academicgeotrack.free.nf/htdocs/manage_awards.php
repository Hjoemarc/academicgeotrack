<?php
// manage_awards.php
session_start();

// --- CONFIGURATION ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

// --- AUTHENTICATION CHECK ---
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

require_once 'connection_db.php'; 

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$user_name = $_SESSION['full_name'] ?? 'User';

// --- FILTERS ---
$filter_status = filter_input(INPUT_GET, 'status', FILTER_SANITIZE_SPECIAL_CHARS) ?? 'All';
$filter_subject_id = filter_input(INPUT_GET, 'subject_id', FILTER_VALIDATE_INT);

// --- PROCESS CRUD ACTIONS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = filter_input(INPUT_POST, 'action', FILTER_SANITIZE_SPECIAL_CHARS);
    
    if ($action === 'add') {
        $title = trim(filter_input(INPUT_POST, 'title', FILTER_SANITIZE_STRING));
        $description = trim(filter_input(INPUT_POST, 'description', FILTER_SANITIZE_STRING));
        $subject_id = filter_input(INPUT_POST, 'subject_id', FILTER_VALIDATE_INT);
        $poll_type = filter_input(INPUT_POST, 'poll_type', FILTER_SANITIZE_STRING);
        
        $stmt = $conn->prepare("INSERT INTO class_polls (teacher_id, subject_id, title, description, poll_type, is_active) VALUES (?, ?, ?, ?, ?, 1)");
        $stmt->bind_param("iisss", $user_id, $subject_id, $title, $description, $poll_type);
        
        if ($stmt->execute()) {
            $_SESSION['swal_success'] = "Award category created successfully!";
        } else {
            $_SESSION['swal_error'] = "Failed to create award.";
        }
        $stmt->close();

    } elseif ($action === 'edit') {
        $poll_id = filter_input(INPUT_POST, 'poll_id', FILTER_VALIDATE_INT);
        $title = trim(filter_input(INPUT_POST, 'title', FILTER_SANITIZE_STRING));
        $description = trim(filter_input(INPUT_POST, 'description', FILTER_SANITIZE_STRING));
        $poll_type = filter_input(INPUT_POST, 'poll_type', FILTER_SANITIZE_STRING);
        
        $stmt = $conn->prepare("UPDATE class_polls SET title = ?, description = ?, poll_type = ? WHERE id = ?");
        $stmt->bind_param("sssi", $title, $description, $poll_type, $poll_id);
        
        if ($stmt->execute()) {
            $_SESSION['swal_success'] = "Award details updated!";
        } else {
            $_SESSION['swal_error'] = "Failed to update award.";
        }
        $stmt->close();

    } elseif ($action === 'toggle') {
        $poll_id = filter_input(INPUT_POST, 'poll_id', FILTER_VALIDATE_INT);
        $current_status = filter_input(INPUT_POST, 'current_status', FILTER_VALIDATE_INT);
        $new_status = $current_status ? 0 : 1;
        
        $stmt = $conn->prepare("UPDATE class_polls SET is_active = ? WHERE id = ?");
        $stmt->bind_param("ii", $new_status, $poll_id);
        
        if ($stmt->execute()) {
            $_SESSION['swal_success'] = $new_status ? "Voting opened!" : "Voting closed!";
        } else {
            $_SESSION['swal_error'] = "Failed to change status.";
        }
        $stmt->close();

    } elseif ($action === 'delete') {
        $poll_id = filter_input(INPUT_POST, 'poll_id', FILTER_VALIDATE_INT);
        
        $stmt = $conn->prepare("DELETE FROM class_polls WHERE id = ?");
        $stmt->bind_param("i", $poll_id);
        
        if ($stmt->execute()) {
            $_SESSION['swal_info'] = "Award deleted permanently.";
        } else {
            $_SESSION['swal_error'] = "Failed to delete award.";
        }
        $stmt->close();
    }
    
    header("Location: manage_awards.php");
    exit;
}

// --- FETCH SUBJECTS FOR DROPDOWNS ---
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

// --- FETCH POLLS/AWARDS ---
$polls = [];
$sql = "
    SELECT p.*, s.subject_code, s.subject_name 
    FROM class_polls p
    JOIN subjects s ON p.subject_id = s.id
    WHERE 1=1
";
$params = [];
$types = "";

if ($filter_status !== 'All') {
    $sql .= " AND p.is_active = ?";
    $types .= "i";
    $params[] = ($filter_status === 'Active') ? 1 : 0;
}
if ($filter_subject_id) {
    $sql .= " AND p.subject_id = ?";
    $types .= "i";
    $params[] = $filter_subject_id;
}
if ($user_role === 'teacher') {
    $sql .= " AND p.teacher_id = ?";
    $types .= "i";
    $params[] = $user_id;
}

$sql .= " ORDER BY p.created_at DESC";

$stmt = $conn->prepare($sql);
if (!empty($types)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $polls[] = $row;
}
$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Awards & Voting - GeoTrack</title>
    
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
        .search-input { width: 100%; padding: 10px 15px 10px 42px; border-radius: 50px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.95rem; transition: all 0.2s; }
        .search-input:focus { background: white; border-color: var(--primary-color); outline: none; box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 0.9rem; pointer-events: none; }
        
        /* --- CARD DESIGN --- */
        .clean-card { background: white; border: 1px solid var(--card-border); border-radius: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.02); overflow: hidden; }
        
        /* --- FILTERS --- */
        .filter-bar { background: #f8fafc; padding: 1.25rem; border-bottom: 1px solid var(--card-border); }
        .form-label-sm { font-size: 0.75rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 0.25rem; }
        .form-control-sm, .form-select-sm { border-radius: 8px; border: 1px solid #e2e8f0; padding: 0.5rem 0.75rem; }
        
        /* --- TABLE STYLING --- */
        .table-custom th { background: white; color: #64748b; font-weight: 700; text-transform: uppercase; font-size: 0.75rem; letter-spacing: 0.5px; border-bottom: 2px solid #f1f5f9; padding: 1rem; }
        .table-custom td { padding: 1rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; }
        .table-custom tr:last-child td { border-bottom: none; }
        .table-custom tr:hover td { background-color: #f8fafc; }
        
        /* --- STATUS BADGES --- */
        .badge-status { padding: 0.5em 0.8em; border-radius: 50px; font-weight: 600; font-size: 0.75rem; display: inline-flex; align-items: center; gap: 6px; }
        .badge-active { background-color: #f0fdf4; color: #15803d; border: 1px solid #dcfce7; }
        .badge-closed { background-color: #f1f5f9; color: #64748b; border: 1px solid #e2e8f0; }

        /* --- MODAL STYLING --- */
        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); overflow: hidden; }
        .modal-header-modern { background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); padding: 2rem; border: none; position: relative; color: white; }
        .modal-header-modern h5 { font-weight: 800; font-size: 1.5rem; position: relative; z-index: 2; margin: 0; }
        .modal-header-modern::after { content: '\f091'; font-family: "Font Awesome 6 Free"; font-weight: 900; position: absolute; right: -20px; bottom: -30px; font-size: 140px; opacity: 0.12; transform: rotate(-15deg); pointer-events: none; z-index: 1; }
        .btn-close-white { opacity: 0.8; z-index: 3; }
        .modal-body { padding: 2rem; background: #fff; }

        .btn-action-icon { width: 32px; height: 32px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: none; background: #f1f5f9; color: #64748b; transition: all 0.2s; margin-left: 4px; }
        .btn-action-icon:hover { background: #e2e8f0; color: var(--primary-color); }
        .btn-action-delete:hover { background: #fee2e2; color: #ef4444; }

        @media (max-width: 768px) {
            .table-custom thead { display: none; }
            .table-custom tr { display: block; border-bottom: 1px solid #e2e8f0; padding: 1rem; }
            .table-custom td { display: flex; justify-content: space-between; align-items: center; padding: 0.5rem 0; border: none; }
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
                    <h5 class="fw-bold m-0 text-dark">Voting & Awards</h5>
                </div>

                <div class="search-wrapper ms-auto me-3 d-none d-sm-block">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="liveSearch" class="search-input" placeholder="Search awards...">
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
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="clean-card mb-4">
                <div class="filter-bar d-flex flex-wrap justify-content-between align-items-end gap-3">
                    <form method="GET" action="manage_awards.php" class="d-flex flex-wrap gap-3 flex-grow-1">
                        <div>
                            <label class="form-label-sm">Status</label>
                            <select name="status" class="form-select form-select-sm" style="min-width: 140px;">
                                <option value="All" <?= $filter_status === 'All' ? 'selected' : ''; ?>>All Polls</option>
                                <option value="Active" <?= $filter_status === 'Active' ? 'selected' : ''; ?>>Active</option>
                                <option value="Closed" <?= $filter_status === 'Closed' ? 'selected' : ''; ?>>Closed</option>
                            </select>
                        </div>
                        <div>
                            <label class="form-label-sm">Subject</label>
                            <select name="subject_id" class="form-select form-select-sm" style="min-width: 180px;">
                                <option value="">All Subjects</option>
                                <?php foreach ($subjects_list as $sub): ?>
                                    <option value="<?= $sub['id']; ?>" <?= (int)$filter_subject_id === (int)$sub['id'] ? 'selected' : ''; ?>>
                                        <?= htmlspecialchars($sub['subject_code']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="d-flex align-items-end">
                            <button type="submit" class="btn btn-light btn-sm fw-bold rounded-pill px-3 border" style="height: 33px;">
                                <i class="fas fa-filter me-1"></i> Filter
                            </button>
                        </div>
                    </form>

                    <button class="btn btn-primary fw-bold rounded-pill shadow-sm" data-bs-toggle="modal" data-bs-target="#awardModal" onclick="openModal('add')">
                        <i class="fas fa-plus me-1"></i> Create Award
                    </button>
                </div>

                <div class="table-responsive">
                    <?php if (empty($polls)): ?>
                        <div class="text-center py-5">
                            <i class="fas fa-trophy text-muted opacity-25" style="font-size: 4rem;"></i>
                            <h5 class="fw-bold mt-3 text-muted">No awards created yet</h5>
                            <p class="small text-muted">Create a new poll to let students vote!</p>
                        </div>
                    <?php else: ?>
                        <table class="table table-custom mb-0" id="awardsTable">
                            <thead>
                                <tr>
                                    <th>Award Title</th>
                                    <th>Subject</th>
                                    <th>Voting Type</th>
                                    <th>Status</th>
                                    <th>Created On</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($polls as $poll): 
                                    $statusClass = $poll['is_active'] ? 'badge-active' : 'badge-closed';
                                    $statusText = $poll['is_active'] ? 'Active' : 'Closed';
                                    $statusIcon = $poll['is_active'] ? 'fa-bolt' : 'fa-lock';
                                ?>
                                <tr>
                                    <td data-label="Award Title">
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($poll['title']); ?></div>
                                        <div class="small text-muted text-truncate" style="max-width: 200px;"><?= htmlspecialchars($poll['description']); ?></div>
                                    </td>
                                    <td data-label="Subject">
                                        <span class="badge bg-light text-dark border fw-bold"><?= htmlspecialchars($poll['subject_code']); ?></span>
                                    </td>
                                    <td data-label="Voting Type">
                                        <?= ucfirst($poll['poll_type']); ?>
                                    </td>
                                    <td data-label="Status">
                                        <span class="badge-status <?= $statusClass; ?>">
                                            <i class="fas <?= $statusIcon; ?>"></i> <?= $statusText; ?>
                                        </span>
                                    </td>
                                    <td data-label="Created On" class="small text-muted fw-medium">
                                        <?= date('M j, Y', strtotime($poll['created_at'])); ?>
                                    </td>
                                    <td data-label="Actions" class="text-end">
                                        
                                        <?php if ($poll['poll_type'] === 'preselected'): ?>
                                            <a href="manage_nominees.php?poll_id=<?= $poll['id']; ?>" class="btn-action-icon text-decoration-none" title="Manage Nominees">
                                                <i class="fas fa-users"></i>
                                            </a>
                                        <?php endif; ?>

                                        <button class="btn-action-icon" onclick="toggleStatus(<?= $poll['id']; ?>, <?= $poll['is_active']; ?>)" title="<?= $poll['is_active'] ? 'Close Voting' : 'Open Voting'; ?>">
                                            <i class="fas <?= $poll['is_active'] ? 'fa-pause' : 'fa-play'; ?>"></i>
                                        </button>
                                        <button class="btn-action-icon" onclick='openModal("edit", <?= htmlspecialchars(json_encode($poll), ENT_QUOTES, "UTF-8"); ?>)' title="Edit">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <button class="btn-action-icon btn-action-delete" onclick="deletePoll(<?= $poll['id']; ?>)" title="Delete">
                                            <i class="fas fa-trash"></i>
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

<div class="modal fade" id="awardModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title" id="modalTitle">Create Award</h5>
                <p id="modalSubtitle">Configure a new voting poll for your class</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="awardForm" method="POST" action="manage_awards.php">
                    <input type="hidden" name="action" id="formAction" value="add">
                    <input type="hidden" name="poll_id" id="pollId">
                    
                    <div class="mb-3">
                        <label class="form-label-sm">Award Title</label>
                        <input type="text" name="title" id="m_title" class="form-control" placeholder="e.g., Best Programmer" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label-sm">Description / Mechanics</label>
                        <textarea name="description" id="m_description" class="form-control" rows="2" placeholder="Vote for the student who writes the cleanest code..."></textarea>
                    </div>

                    <div class="row g-3 mb-4">
                        <div class="col-md-6" id="subjectCol">
                            <label class="form-label-sm">Target Subject</label>
                            <select name="subject_id" id="m_subject_id" class="form-select" required>
                                <option value="">Select Class...</option>
                                <?php foreach ($subjects_list as $sub): ?>
                                    <option value="<?= $sub['id']; ?>"><?= htmlspecialchars($sub['subject_code'] . ' - ' . $sub['subject_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-sm">Voting Type</label>
                            <select name="poll_type" id="m_poll_type" class="form-select" required>
                                <option value="open">Open (Any Classmate)</option>
                                <option value="preselected">Pre-selected (Nominees)</option>
                            </select>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 rounded-pill fw-bold py-2 shadow-sm" id="btnSubmit">
                        Save Award
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<form id="actionForm" method="POST" action="manage_awards.php" style="display: none;">
    <input type="hidden" name="action" id="quickAction">
    <input type="hidden" name="poll_id" id="quickPollId">
    <input type="hidden" name="current_status" id="quickCurrentStatus">
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // Sidebar Toggle
    const toggleButton = document.getElementById("menu-toggle");
    const overlay = document.getElementById("sidebar-overlay");
    if(toggleButton){
        toggleButton.onclick = function () { 
            document.getElementById("wrapper").classList.toggle("toggled"); 
            overlay.classList.toggle("active"); 
        };
        overlay.onclick = function () { 
            document.getElementById("wrapper").classList.remove("toggled"); 
            overlay.classList.remove("active"); 
        };
    }

    // Modal Handling
    const awardModal = new bootstrap.Modal(document.getElementById('awardModal'));
    
    function openModal(mode, data = null) {
        document.getElementById('formAction').value = mode;
        
        if (mode === 'add') {
            document.getElementById('modalTitle').textContent = 'Create Award';
            document.getElementById('modalSubtitle').textContent = 'Configure a new voting poll';
            document.getElementById('btnSubmit').textContent = 'Create Award';
            document.getElementById('awardForm').reset();
            document.getElementById('subjectCol').style.display = 'block';
            document.getElementById('m_subject_id').setAttribute('required', 'true');
        } else {
            document.getElementById('modalTitle').textContent = 'Edit Award';
            document.getElementById('modalSubtitle').textContent = 'Update poll details';
            document.getElementById('btnSubmit').textContent = 'Save Changes';
            
            document.getElementById('pollId').value = data.id;
            document.getElementById('m_title').value = data.title;
            document.getElementById('m_description').value = data.description;
            document.getElementById('m_poll_type').value = data.poll_type;
            
            // Cannot change class/subject once created to prevent data corruption
            document.getElementById('subjectCol').style.display = 'none';
            document.getElementById('m_subject_id').removeAttribute('required');
        }
        
        awardModal.show();
    }

    // Quick Actions (Toggle Status & Delete)
    function toggleStatus(pollId, currentStatus) {
        document.getElementById('quickAction').value = 'toggle';
        document.getElementById('quickPollId').value = pollId;
        document.getElementById('quickCurrentStatus').value = currentStatus;
        document.getElementById('actionForm').submit();
    }

    function deletePoll(pollId) {
        Swal.fire({
            title: 'Delete Award?',
            text: "This will permanently remove the poll and all submitted votes. This cannot be undone.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#94a3b8',
            confirmButtonText: 'Yes, delete it!'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('quickAction').value = 'delete';
                document.getElementById('quickPollId').value = pollId;
                document.getElementById('actionForm').submit();
            }
        });
    }

    // Live Search
    document.getElementById('liveSearch').addEventListener('keyup', function() {
        const filter = this.value.toUpperCase();
        const rows = document.querySelectorAll("#awardsTable tbody tr");
        
        rows.forEach(row => {
            const text = row.querySelector("td:first-child").textContent;
            row.style.display = text.toUpperCase().indexOf(filter) > -1 ? "" : "none";
        });
    });

    // SweetAlert2 Session Triggers
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({icon: 'success', title: 'Success', text: '<?= $_SESSION['swal_success']; ?>', timer: 2000, showConfirmButton: false});
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({icon: 'error', title: 'Error', text: '<?= $_SESSION['swal_error']; ?>'});
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_info'])): ?>
        Swal.fire({icon: 'info', title: 'Deleted', text: '<?= $_SESSION['swal_info']; ?>', timer: 2000, showConfirmButton: false});
        <?php unset($_SESSION['swal_info']); ?>
    <?php endif; ?>
</script>
</body>
</html>