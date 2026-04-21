<?php
// admin_grade_components.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'connection_db.php';

// Check if user is admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}

// --- HANDLE CRUD ACTIONS ---

// 1. Add New Template
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_template'])) {
    $name = trim(filter_input(INPUT_POST, 'template_name', FILTER_SANITIZE_STRING));

    if ($name) {
        $stmt = $conn->prepare("INSERT INTO component_templates (template_name) VALUES (?)");
        $stmt->bind_param("s", $name);
        
        if ($stmt->execute()) {
            $_SESSION['success_message'] = "Component type added successfully.";
        } else {
            // Check for duplicate entry error
            if ($conn->errno == 1062) {
                $_SESSION['error_message'] = "Error: '" . htmlspecialchars($name) . "' already exists.";
            } else {
                $_SESSION['error_message'] = "Failed to add component.";
            }
        }
        $stmt->close();
        header("Location: admin_grade_components.php");
        exit();
    }
}

// 2. Update Template
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_template'])) {
    $id = filter_input(INPUT_POST, 'template_id', FILTER_VALIDATE_INT);
    $name = trim(filter_input(INPUT_POST, 'template_name', FILTER_SANITIZE_STRING));

    if ($id && $name) {
        $stmt = $conn->prepare("UPDATE component_templates SET template_name = ? WHERE id = ?");
        $stmt->bind_param("si", $name, $id);
        
        if ($stmt->execute()) {
            $_SESSION['success_message'] = "Component name updated successfully.";
        } else {
            if ($conn->errno == 1062) {
                $_SESSION['error_message'] = "Error: '" . htmlspecialchars($name) . "' already exists.";
            } else {
                $_SESSION['error_message'] = "Failed to update component.";
            }
        }
        $stmt->close();
        header("Location: admin_grade_components.php");
        exit();
    }
}

// 3. Delete Template
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_template'])) {
    $id = filter_input(INPUT_POST, 'template_id', FILTER_VALIDATE_INT);
    
    if ($id) {
        $stmt = $conn->prepare("DELETE FROM component_templates WHERE id = ?");
        $stmt->bind_param("i", $id);
        
        if ($stmt->execute()) {
            $_SESSION['success_message'] = "Component type deleted successfully.";
        } else {
            $_SESSION['error_message'] = "Failed to delete component.";
        }
        $stmt->close();
        header("Location: admin_grade_components.php");
        exit();
    }
}

// --- FETCH DATA ---
$sql = "SELECT * FROM component_templates ORDER BY template_name ASC";
$result = $conn->query($sql);
$templates = $result->fetch_all(MYSQLI_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Grade Components | Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <style>
        :root { 
            --primary-color: #4f46e5; 
            --sidebar-width: 280px;
            --bg-light: #f8fafc;
        }
        
        body { 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            background-color: var(--bg-light); 
            color: #1e293b; 
        }

        #main-content-wrapper { 
            margin-left: var(--sidebar-width); 
            padding: 2.5rem; 
            min-height: 100vh;
        }

        .page-header { margin-bottom: 2rem; }
        .page-title { font-weight: 700; color: #0f172a; letter-spacing: -0.02em; }
        .page-subtitle { color: #64748b; font-size: 0.95rem; }

        .glass-card { 
            background: #fff; 
            border-radius: 16px; 
            border: 1px solid #e2e8f0;
            box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
            overflow: hidden;
            margin-bottom: 2rem;
        }

        .table-modern thead th {
            background-color: #f8fafc; 
            color: #64748b; 
            font-size: 0.75rem;
            text-transform: uppercase; 
            font-weight: 600; 
            letter-spacing: 0.05em; 
            padding: 1rem 1.5rem; 
            border-bottom: 1px solid #e2e8f0;
        }

        .table-modern tbody td { 
            padding: 1rem 1.5rem; 
            vertical-align: middle; 
            border-bottom: 1px solid #f1f5f9; 
            font-size: 0.9rem; 
        }

        .action-btn { 
            width: 36px; 
            height: 36px; 
            border-radius: 10px; 
            display: inline-flex; 
            align-items: center; 
            justify-content: center; 
            transition: all 0.2s; 
            border: 1px solid #e2e8f0; 
            background: white;
            color: #64748b;
            margin-left: 0.25rem;
            cursor: pointer;
        }
        .action-btn:hover { background: #f8fafc; }
        .btn-delete:hover { color: #ef4444; border-color: #ef4444; }
        .btn-edit:hover { color: #3b82f6; border-color: #3b82f6; }

        .search-wrapper {
            position: relative; 
            max-width: 400px;
        }
        .search-wrapper i {
            position: absolute; 
            left: 14px; 
            top: 50%; 
            transform: translateY(-50%);
            color: #94a3b8;
        }
        .search-wrapper .form-control {
            padding-left: 42px; 
            border-radius: 12px; 
            border: 1px solid #e2e8f0;
            height: 44px; 
            font-size: 0.9rem;
        }
        .search-wrapper .form-control:focus {
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1); 
            border-color: var(--primary-color);
        }

        .empty-state {
            text-align: center;
            padding: 3rem;
            color: #94a3b8;
        }
        .empty-state i {
            font-size: 3rem;
            margin-bottom: 1rem;
            opacity: 0.5;
        }

        /* Modal Styles */
        .modal-content {
            border-radius: 16px;
            border: none;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
        }
        .modal-header { padding: 1.5rem; border-bottom: 1px solid #f1f5f9; }
        .modal-body { padding: 1.5rem; }
        .modal-footer { padding: 1.25rem 1.5rem; border-top: 1px solid #f1f5f9; }
        .form-label { font-size: 0.85rem; font-weight: 600; color: #64748b; }
    </style>
</head>
<body>

<div class="d-flex">
    <?php include 'admin_sidebar.php'; ?>

    <main id="main-content-wrapper" class="w-100">
        <header class="page-header d-flex justify-content-between align-items-end">
            <div>
                <h2 class="page-title">Grade Components</h2>
                <p class="page-subtitle mb-0">Define standard component names (e.g., Quiz, Exam) for teachers</p>
            </div>
            <div class="d-flex gap-3">
                <div class="search-wrapper">
                    <i class="fas fa-search"></i>
                    <input type="text" id="liveSearchInput" class="form-control shadow-sm" onkeyup="filterTable()" placeholder="Search components...">
                </div>
                <button class="btn btn-primary fw-medium px-4" style="border-radius: 12px; background: var(--primary-color);" data-bs-toggle="modal" data-bs-target="#addTemplateModal">
                    <i class="fas fa-plus me-2"></i> Add New
                </button>
            </div>
        </header>

        <div class="glass-card shadow-sm">
            <div class="table-responsive">
                <table class="table table-modern mb-0" id="componentTable">
                    <thead>
                        <tr>
                            <th style="width: 60%;">Component Name</th>
                            <th>Date Created</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($templates)): ?>
                            <tr>
                                <td colspan="3" class="text-center py-4">
                                    <div class="empty-state">
                                        <i class="fas fa-list-ul"></i>
                                        <h5>No Components Defined</h5>
                                        <p class="mb-0">Add standard names like 'Quiz' or 'Exam'.</p>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($templates as $t): ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold text-dark fs-6"><?= htmlspecialchars($t['template_name']) ?></div>
                                    </td>
                                    <td>
                                        <div class="text-muted small">
                                            <?= date('M d, Y', strtotime($t['created_at'])) ?>
                                        </div>
                                    </td>
                                    <td class="text-end">
                                        <button type="button" 
                                                class="action-btn btn-edit" 
                                                title="Edit"
                                                onclick='openEditModal(<?= json_encode($t) ?>)'>
                                            <i class="fas fa-pen"></i>
                                        </button>
                                        <button type="button" 
                                                class="action-btn btn-delete" 
                                                title="Delete"
                                                onclick="deleteTemplate(<?= $t['id'] ?>, '<?= addslashes($t['template_name']) ?>')">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>

<div class="modal fade" id="addTemplateModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Add Component Name</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="add_template" value="1">
                    
                    <div class="mb-2">
                        <label class="form-label">Name</label>
                        <input type="text" class="form-control" name="template_name" placeholder="e.g. Laboratory, Project, Quiz" required>
                        <div class="form-text">This will appear in the teacher's selection list.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="background: var(--primary-color);">Add Component</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="editTemplateModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Edit Component Name</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="update_template" value="1">
                    <input type="hidden" name="template_id" id="edit_id">
                    
                    <div class="mb-2">
                        <label class="form-label">Name</label>
                        <input type="text" class="form-control" name="template_name" id="edit_name" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="background: var(--primary-color);">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    function filterTable() {
        const search = document.getElementById("liveSearchInput").value.toUpperCase();
        const rows = document.querySelectorAll("#componentTable tbody tr");

        rows.forEach(row => {
            if (row.querySelector('.empty-state')) return;
            const text = row.innerText.toUpperCase();
            row.style.display = text.includes(search) ? "" : "none";
        });
    }

    function openEditModal(data) {
        document.getElementById('edit_id').value = data.id;
        document.getElementById('edit_name').value = data.template_name;
        
        new bootstrap.Modal(document.getElementById('editTemplateModal')).show();
    }

    function deleteTemplate(id, name) {
        Swal.fire({
            title: 'Delete Component?',
            html: `Are you sure you want to remove <strong>${name}</strong> from the master list?<br><small class="text-muted">Teachers will no longer see this option.</small>`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#94a3b8',
            confirmButtonText: 'Yes, delete it!',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                
                const idInput = document.createElement('input');
                idInput.type = 'hidden';
                idInput.name = 'template_id';
                idInput.value = id;
                
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'delete_template';
                actionInput.value = '1';
                
                form.appendChild(idInput);
                form.appendChild(actionInput);
                document.body.appendChild(form);
                form.submit();
            }
        });
    }

    // Success/Error Toasts
    <?php if(isset($_SESSION['success_message'])): ?>
        Swal.fire({ 
            icon: 'success', 
            title: 'Success', 
            text: '<?= addslashes($_SESSION['success_message']) ?>', 
            timer: 2000, 
            showConfirmButton: false, 
            toast: true, 
            position: 'top-end' 
        });
        <?php unset($_SESSION['success_message']); ?>
    <?php endif; ?>
    
    <?php if(isset($_SESSION['error_message'])): ?>
        Swal.fire({ 
            icon: 'error', 
            title: 'Error', 
            text: '<?= addslashes($_SESSION['error_message']) ?>', 
            timer: 3000, 
            showConfirmButton: false, 
            toast: true, 
            position: 'top-end' 
        });
        <?php unset($_SESSION['error_message']); ?>
    <?php endif; ?>
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>