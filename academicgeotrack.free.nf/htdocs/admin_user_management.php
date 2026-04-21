<?php
// admin_user_management.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'connection_db.php';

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
        $new_status = null;
        if ($action === 'approve' || $action === 'activate') {
            $new_status = 'active';
        } elseif ($action === 'deactivate') {
            $new_status = 'deactivated';
        }

        if ($new_status) {
            if ($user_id == $_SESSION['user_id'] && $new_status == 'deactivated') {
                 $error_message = "Security: You cannot deactivate your own account.";
            } else {
                $stmt = $conn->prepare("UPDATE users SET status = ? WHERE id = ?");
                $stmt->bind_param("si", $new_status, $user_id);
                if ($stmt->execute()) {
                    $success_message = "Status updated successfully.";
                } else {
                    $error_message = "Database Error: Could not update user.";
                }
                $stmt->close();
            }
        }
    }
}

// --- 2. FETCH USERS & STATS ---
$users = [];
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
            return '<span class="badge-custom badge-active"><i class="fas fa-circle me-1" style="font-size: 8px;"></i> Active</span>';
        case 'pending': 
            return '<span class="badge-custom badge-pending"><i class="fas fa-clock me-1" style="font-size: 8px;"></i> Pending</span>';
        case 'deactivated': 
            return '<span class="badge-custom badge-inactive"><i class="fas fa-ban me-1" style="font-size: 8px;"></i> Deactivated</span>';
        default: 
            return '<span class="badge bg-secondary">Unknown</span>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Directory | Admin Control</title>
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

        /* Header Styles */
        .page-header { margin-bottom: 2rem; }
        .page-title { font-weight: 700; color: #0f172a; letter-spacing: -0.02em; }
        .page-subtitle { color: #64748b; font-size: 0.95rem; }

        /* Stat Cards */
        .stat-card {
            background: #fff;
            border-radius: 16px;
            padding: 1.25rem;
            border: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            gap: 1rem;
        }
        .stat-icon {
            width: 48px; height: 48px;
            border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.25rem;
        }

        /* Table & Cards */
        .glass-card { 
            background: #fff; border-radius: 16px; border: 1px solid #e2e8f0;
            box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
            overflow: hidden;
        }

        .table-modern thead th {
            background-color: #f8fafc; color: #64748b; font-size: 0.75rem;
            text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em; 
            padding: 1rem 1.5rem; border-bottom: 1px solid #e2e8f0;
        }

        .table-modern tbody td { 
            padding: 1rem 1.5rem; vertical-align: middle; 
            border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; 
        }

        /* Avatar Circle */
        .avatar-circle {
            width: 38px; height: 38px; background: #e2e8f0;
            border-radius: 50%; display: flex; align-items: center;
            justify-content: center; font-weight: 600; color: #475569;
            font-size: 0.8rem;
        }

        /* Custom Badges */
        .badge-custom {
            padding: 6px 12px; border-radius: 8px; font-weight: 600; font-size: 0.75rem;
            display: inline-flex; align-items: center;
        }
        .badge-active { background: #f0fdf4; color: #166534; }
        .badge-pending { background: #fffbeb; color: #92400e; }
        .badge-inactive { background: #fef2f2; color: #991b1b; }

        /* Action Buttons */
        .btn-action { 
            width: 36px; height: 36px; border-radius: 10px; 
            display: inline-flex; align-items: center; justify-content: center; 
            transition: all 0.2s; border: 1px solid #e2e8f0; background: white;
            color: #64748b;
        }
        .btn-action:hover { background: #f8fafc; color: var(--primary-color); border-color: var(--primary-color); }
        .btn-action.btn-approve:hover { color: #10b981; border-color: #10b981; }
        .btn-action.btn-deactivate:hover { color: #ef4444; border-color: #ef4444; }

        /* Search Bar */
        .search-wrapper {
            position: relative; max-width: 400px;
        }
        .search-wrapper i {
            position: absolute; left: 14px; top: 50%; transform: translateY(-50%);
            color: #94a3b8;
        }
        .search-wrapper .form-control {
            padding-left: 42px; border-radius: 12px; border: 1px solid #e2e8f0;
            height: 44px; font-size: 0.9rem;
        }
        .search-wrapper .form-control:focus {
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1); border-color: var(--primary-color);
        }
    </style>
</head>
<body>

<div class="d-flex">
    <?php include 'admin_sidebar.php'; ?>

    <main id="main-content-wrapper" class="w-100">
        <header class="page-header d-flex justify-content-between align-items-end">
            <div>
                <h2 class="page-title">User Management</h2>
                <p class="page-subtitle mb-0">Review, approve, and manage system access for all registered accounts.</p>
            </div>
            <div class="d-flex gap-3">
                <div class="search-wrapper">
                    <i class="fas fa-search"></i>
                    <input type="text" id="liveSearchInput" class="form-control shadow-sm" onkeyup="filterTable()" placeholder="Search users...">
                </div>
                <select id="roleFilter" class="form-select border-0 shadow-sm" style="border-radius:12px; width: 160px;" onchange="filterTable()">
                    <option value="all">All Roles</option>
                    <option value="admin">Admins</option>
                    <option value="teacher">Teachers</option>
                    <option value="student">Students</option>
                </select>
            </div>
        </header>

        <div class="row g-4 mb-4">
            <div class="col-md-4">
                <div class="stat-card shadow-sm">
                    <div class="stat-icon bg-primary text-white"><i class="fas fa-users"></i></div>
                    <div>
                        <div class="text-muted small fw-medium">Total Users</div>
                        <div class="fs-4 fw-bold"><?= $stats['total'] ?></div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card shadow-sm">
                    <div class="stat-icon bg-warning-subtle text-warning"><i class="fas fa-user-clock"></i></div>
                    <div>
                        <div class="text-muted small fw-medium">Pending Approval</div>
                        <div class="fs-4 fw-bold text-warning"><?= $stats['pending'] ?></div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card shadow-sm">
                    <div class="stat-icon bg-success-subtle text-success"><i class="fas fa-user-check"></i></div>
                    <div>
                        <div class="text-muted small fw-medium">Active Accounts</div>
                        <div class="fs-4 fw-bold text-success"><?= $stats['active'] ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="glass-card shadow-sm">
            <div class="table-responsive">
                <table class="table table-modern mb-0" id="userTable">
                    <thead>
                        <tr>
                            <th>User Info</th>
                            <th>Role</th>
                            <th>Username</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $user): 
                            $initials = strtoupper(substr($user['full_name'], 0, 1));
                        ?>
                            <tr data-role="<?= $user['role'] ?>">
                                <td>
                                    <div class="d-flex align-items-center gap-3">
                                        <div class="avatar-circle"><?= $initials ?></div>
                                        <div>
                                            <div class="fw-bold text-dark mb-0"><?= htmlspecialchars($user['full_name']) ?></div>
                                            <div class="text-muted small"><?= htmlspecialchars($user['email']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <span class="text-capitalize py-1 px-2 bg-light border rounded small fw-medium"><?= $user['role'] ?></span>
                                </td>
                                <td><code class="text-indigo"><?= htmlspecialchars($user['username']) ?></code></td>
                                <td><?= getStatusBadge($user['status']) ?></td>
                                <td class="text-end">
                                    <?php if ($user['id'] != $_SESSION['user_id']): ?>
                                        <div class="d-flex justify-content-end gap-2">
                                            <?php if ($user['status'] === 'pending'): ?>
                                                <button class="btn btn-action btn-approve" title="Approve" onclick="confirmAction(<?= $user['id'] ?>, 'approve', '<?= $user['full_name'] ?>')">
                                                    <i class="fas fa-check"></i>
                                                </button>
                                            <?php endif; ?>

                                            <?php if ($user['status'] === 'active'): ?>
                                                <button class="btn btn-action btn-deactivate" title="Deactivate" onclick="confirmAction(<?= $user['id'] ?>, 'deactivate', '<?= $user['full_name'] ?>')">
                                                    <i class="fas fa-user-slash"></i>
                                                </button>
                                            <?php elseif ($user['status'] === 'deactivated'): ?>
                                                <button class="btn btn-action btn-approve" title="Activate" onclick="confirmAction(<?= $user['id'] ?>, 'activate', '<?= $user['full_name'] ?>')">
                                                    <i class="fas fa-user-check"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="badge bg-light text-muted border py-2 px-3">Primary Admin</span>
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

    function confirmAction(id, action, name) {
        const configs = {
            approve: { title: 'Approve Access', text: `Grant system access to ${name}?`, color: '#4f46e5' },
            activate: { title: 'Reactivate Account', text: `Restore log-in permissions for ${name}?`, color: '#10b981' },
            deactivate: { title: 'Suspend User', text: `This will prevent ${name} from logging into the portal.`, color: '#ef4444' }
        };
        const config = configs[action];

        Swal.fire({
            title: config.title,
            text: config.text,
            icon: action === 'deactivate' ? 'warning' : 'question',
            showCancelButton: true,
            confirmButtonColor: config.color,
            cancelButtonColor: '#94a3b8',
            confirmButtonText: 'Confirm'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('formUserId').value = id;
                document.getElementById('formAction').value = action;
                document.getElementById('actionForm').submit();
            }
        });
    }

    <?php if($success_message): ?>
        Swal.fire({ icon: 'success', title: 'Action Completed', text: '<?= $success_message ?>', timer: 2000, showConfirmButton: false });
    <?php endif; ?>
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>