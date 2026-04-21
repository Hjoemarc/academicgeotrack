<?php
// admin_user_management.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'connection_db.php';

// Access Control
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}

$success_message = '';
$error_message = '';

// --- 1. HANDLE USER ACTIONS ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action'])) {
    $user_id = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    $action = $_POST['action'];

    if ($user_id && $user_id > 0) {
        // --- Action: Revoke Individual Session ---
        if ($action === 'revoke_session') {
            // Clears the specific student's active session
            $stmt = $conn->prepare("UPDATE students SET active_session_id = NULL WHERE user_id = ?");
            $stmt->bind_param("i", $user_id);
            if ($stmt->execute()) {
                $success_message = "Active session for the student has been revoked.";
            } else {
                $error_message = "Database Error: Could not revoke session.";
            }
            $stmt->close();
        } 
        // --- Action: Update Account Status ---
        else {
            $new_status = null;
            if ($action === 'approve' || $action === 'activate') {
                $new_status = 'active';
            } elseif ($action === 'deactivate') {
                $new_status = 'deactivated'; // Matches ENUM in users table
            }

            if ($new_status) {
                if ($user_id == $_SESSION['user_id'] && $new_status == 'deactivated') {
                     $error_message = "Security: You cannot deactivate your own account.";
                } else {
                    $stmt = $conn->prepare("UPDATE users SET status = ? WHERE id = ?");
                    $stmt->bind_param("si", $new_status, $user_id);
                    if ($stmt->execute()) {
                        $success_message = "Account status updated to " . ucfirst($new_status) . ".";
                    } else {
                        $error_message = "Database Error: Could not update user status.";
                    }
                    $stmt->close();
                }
            }
        }
    }
}

// --- 2. FETCH USERS & STATS ---
$users = [];
// Order by admin, teacher, then student
$sql = "SELECT id, full_name, username, email, role, status FROM users ORDER BY FIELD(role, 'admin', 'teacher', 'student'), full_name ASC";
$result = $conn->query($sql);

$stats = ['total' => 0, 'pending' => 0, 'active' => 0];

if ($result) {
    while($row = $result->fetch_assoc()) { 
        $users[] = $row; 
        $stats['total']++;
        if($row['status'] == 'pending') $stats['pending']++;
        if($row['status'] == 'active') $stats['active']++;
    }
}

function getStatusBadge($status) {
    switch ($status) {
        case 'active': 
            return '<span class="badge rounded-pill bg-success-subtle text-success border border-success-subtle px-3">Active</span>';
        case 'pending': 
            return '<span class="badge rounded-pill bg-warning-subtle text-dark border border-warning-subtle px-3">Pending</span>';
        case 'deactivated': 
            return '<span class="badge rounded-pill bg-danger-subtle text-danger border border-danger-subtle px-3">Deactivated</span>';
        default: 
            return '<span class="badge rounded-pill bg-secondary px-3">Unknown</span>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management | Admin Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <style>
        :root { --zp-primary: #4f46e5; --sidebar-width: 260px; }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: #f8fafc; color: #334155; }
        #main-content-wrapper { margin-left: var(--sidebar-width); padding: 2rem; }
        
        .page-header { margin-bottom: 2rem; }
        .glass-card { 
            background: #fff; border-radius: 12px; border: 1px solid #e2e8f0;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); padding: 1.5rem; 
        }

        .stat-card {
            background: #fff; border-radius: 12px; padding: 1.25rem; border: 1px solid #e2e8f0;
            display: flex; align-items: center; gap: 1rem;
        }

        .table-modern thead th {
            background-color: #f1f5f9; color: #64748b; font-size: 0.75rem;
            text-transform: uppercase; letter-spacing: 0.025em; padding: 12px 16px; border: none;
        }

        .table-modern tbody td { padding: 12px 16px; vertical-align: middle; border-bottom: 1px solid #f1f5f9; font-size: 0.875rem; }
        .table-modern tbody tr:hover { background-color: #f8fafc; }

        .btn-action { width: 34px; height: 34px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; transition: 0.2s; border: 1px solid #e2e8f0; background: #fff; }
        .btn-action:hover { border-color: var(--zp-primary); color: var(--zp-primary); }
        
        .search-container { position: relative; max-width: 400px; }
        .search-container i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #94a3b8; }
        .search-container input { padding-left: 35px; border-radius: 10px; border: 1px solid #e2e8f0; height: 42px; }
    </style>
</head>
<body>

<div class="d-flex">
    <?php include 'admin_sidebar.php'; ?>

    <main id="main-content-wrapper" class="w-100">
        <div class="page-header">
            <h3 class="fw-bold text-dark">User Management</h3>
            <p class="text-muted">Control user access, manage account statuses, and revoke active student sessions.</p>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="rounded-circle bg-primary-subtle p-3 text-primary"><i class="fas fa-users fa-lg"></i></div>
                    <div><div class="small text-muted">Total Users</div><div class="h5 fw-bold mb-0"><?= $stats['total'] ?></div></div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="rounded-circle bg-warning-subtle p-3 text-warning"><i class="fas fa-user-clock fa-lg"></i></div>
                    <div><div class="small text-muted">Pending Approval</div><div class="h5 fw-bold mb-0"><?= $stats['pending'] ?></div></div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="rounded-circle bg-success-subtle p-3 text-success"><i class="fas fa-check-circle fa-lg"></i></div>
                    <div><div class="small text-muted">Active Accounts</div><div class="h5 fw-bold mb-0"><?= $stats['active'] ?></div></div>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mb-4">
            <div class="search-container flex-grow-1">
                <i class="fas fa-search"></i>
                <input type="text" id="liveSearchInput" class="form-control" onkeyup="filterTable()" placeholder="Search by name, email, or username...">
            </div>
            <select id="roleFilter" class="form-select w-auto border-0 shadow-sm ms-3" onchange="filterTable()">
                <option value="all">All Roles</option>
                <option value="admin">Admin</option>
                <option value="teacher">Teacher</option>
                <option value="student">Student</option>
            </select>
        </div>

        <div class="glass-card">
            <div class="table-responsive">
                <table class="table table-modern mb-0" id="userTable">
                    <thead>
                        <tr>
                            <th>Full Name</th>
                            <th>Role</th>
                            <th>Username / Email</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $user): ?>
                            <tr data-role="<?= $user['role'] ?>">
                                <td>
                                    <div class="fw-semibold text-dark"><?= htmlspecialchars($user['full_name']) ?></div>
                                    <div class="text-muted extra-small" style="font-size: 0.75rem;">ID: #<?= $user['id'] ?></div>
                                </td>
                                <td><span class="text-capitalize small px-2 py-1 bg-light border rounded"><?= $user['role'] ?></span></td>
                                <td>
                                    <div class="small fw-medium">@<?= htmlspecialchars($user['username']) ?></div>
                                    <div class="text-muted small"><?= htmlspecialchars($user['email']) ?></div>
                                </td>
                                <td><?= getStatusBadge($user['status']) ?></td>
                                <td class="text-end">
                                    <?php if ($user['id'] != $_SESSION['user_id']): ?>
                                        <div class="d-flex justify-content-end gap-2">
                                            
                                            <?php if ($user['role'] === 'student'): ?>
                                                <button class="btn btn-action text-warning" title="Revoke Active Session" 
                                                        onclick="confirmAction(<?= $user['id'] ?>, 'revoke_session', '<?= htmlspecialchars($user['full_name']) ?>')">
                                                    <i class="fas fa-key fa-sm"></i>
                                                </button>
                                            <?php endif; ?>

                                            <?php if ($user['status'] === 'pending'): ?>
                                                <button class="btn btn-action text-success" title="Approve" 
                                                        onclick="confirmAction(<?= $user['id'] ?>, 'approve', '<?= htmlspecialchars($user['full_name']) ?>')">
                                                    <i class="fas fa-check fa-sm"></i>
                                                </button>
                                            <?php endif; ?>

                                            <?php if ($user['status'] === 'active'): ?>
                                                <button class="btn btn-action text-danger" title="Deactivate Account" 
                                                        onclick="confirmAction(<?= $user['id'] ?>, 'deactivate', '<?= htmlspecialchars($user['full_name']) ?>')">
                                                    <i class="fas fa-ban fa-sm"></i>
                                                </button>
                                            <?php else: ?>
                                                <button class="btn btn-action text-success" title="Activate Account" 
                                                        onclick="confirmAction(<?= $user['id'] ?>, 'activate', '<?= htmlspecialchars($user['full_name']) ?>')">
                                                    <i class="fas fa-user-check fa-sm"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted small italic">Main Account</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>

<form id="actionForm" method="POST" style="display:none;">
    <input type="hidden" name="user_id" id="formUserId">
    <input type="hidden" name="action" id="formAction">
</form>

<script>
    // Search & Filter
    function filterTable() {
        const search = document.getElementById("liveSearchInput").value.toUpperCase();
        const role = document.getElementById("roleFilter").value;
        const rows = document.querySelectorAll("#userTable tbody tr");

        rows.forEach(row => {
            const text = row.innerText.toUpperCase();
            const rowRole = row.getAttribute('data-role');
            row.style.display = (text.includes(search) && (role === 'all' || rowRole === role)) ? "" : "none";
        });
    }

    // Confirmation Handler
    function confirmAction(id, action, name) {
        const config = {
            approve: { title: 'Approve User?', text: `Grant system access to ${name}?`, icon: 'question', color: '#10b981' },
            activate: { title: 'Reactivate?', text: `Restore portal access for ${name}?`, icon: 'info', color: '#10b981' },
            deactivate: { title: 'Deactivate Account?', text: `${name} will be blocked from logging in.`, icon: 'warning', color: '#ef4444' },
            revoke_session: { title: 'Revoke Session?', text: `Force ${name} to log out? They can log back in immediately.`, icon: 'info', color: '#f59e0b' }
        };

        const current = config[action];

        Swal.fire({
            title: current.title,
            text: current.text,
            icon: current.icon,
            showCancelButton: true,
            confirmButtonColor: current.color,
            cancelButtonColor: '#94a3b8',
            confirmButtonText: 'Yes, proceed!'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('formUserId').value = id;
                document.getElementById('formAction').value = action;
                document.getElementById('actionForm').submit();
            }
        });
    }

    // Notifications
    <?php if($success_message): ?>
        Swal.fire({ icon: 'success', title: 'Success', text: '<?= $success_message ?>', timer: 2500, showConfirmButton: false, toast: true, position: 'top-end' });
    <?php endif; ?>
    <?php if($error_message): ?>
        Swal.fire({ icon: 'error', title: 'Error', text: '<?= $error_message ?>' });
    <?php endif; ?>
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>