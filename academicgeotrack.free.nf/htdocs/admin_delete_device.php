<?php
// admin_delete_device.php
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

// Handle device deletion FIRST, before any output
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_device'])) {
    $device_id = filter_input(INPUT_POST, 'device_id', FILTER_VALIDATE_INT);
    
    if ($device_id) {
        // First, get the student_id from the device to clear active_session_id
        $stmt = $conn->prepare("SELECT student_id FROM student_devices WHERE id = ?");
        $stmt->bind_param("i", $device_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $device_info = $result->fetch_assoc();
        $stmt->close();
        
        if ($device_info) {
            $student_id = $device_info['student_id'];
            
            // Delete the device
            $stmt = $conn->prepare("DELETE FROM student_devices WHERE id = ?");
            $stmt->bind_param("i", $device_id);
            
            if ($stmt->execute()) {
                // Clear the active session ID if needed
                $stmt2 = $conn->prepare("UPDATE students SET active_session_id = NULL WHERE id = ?");
                $stmt2->bind_param("i", $student_id);
                $stmt2->execute();
                $stmt2->close();
                
                $_SESSION['success_message'] = "Device deleted successfully.";
            } else {
                $_SESSION['error_message'] = "Failed to delete device.";
            }
            $stmt->close();
        }
        
        // Redirect to avoid form resubmission
        header("Location: admin_delete_device.php");
        exit();
    }
}

// Get all student devices with student info - FIXED QUERY
$sql = "SELECT 
            sd.id as device_id,
            sd.device_name,
            sd.device_identifier,
            sd.last_used,
            sd.created_at,
            s.id as student_id,
            s.student_id as student_number,
            s.full_name as student_name,
            u.email,
            u.status as user_status 
        FROM student_devices sd 
        JOIN students s ON sd.student_id = s.id 
        JOIN users u ON s.user_id = u.id 
        ORDER BY sd.last_used DESC";
$result = $conn->query($sql);
$all_devices = $result->fetch_all(MYSQLI_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Delete Student Device | Admin</title>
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

        .avatar-circle {
            width: 36px; 
            height: 36px; 
            background: #e2e8f0;
            border-radius: 50%; 
            display: flex; 
            align-items: center;
            justify-content: center; 
            font-weight: 600; 
            color: #475569;
            font-size: 0.8rem;
        }

        .btn-delete { 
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
        }
        .btn-delete:hover { 
            background: #f8fafc; 
            color: #ef4444; 
            border-color: #ef4444; 
        }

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

        .device-id {
            font-family: monospace;
            font-size: 0.8rem;
            background: #f1f5f9;
            padding: 0.25rem 0.5rem;
            border-radius: 6px;
            color: #475569;
            word-break: break-all;
            max-width: 200px;
            display: inline-block;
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
    </style>
</head>
<body>

<div class="d-flex">
    <?php include 'admin_sidebar.php'; ?>

    <main id="main-content-wrapper" class="w-100">
        <header class="page-header d-flex justify-content-between align-items-end">
            <div>
                <h2 class="page-title">Delete Student Device</h2>
                <p class="page-subtitle mb-0">View and delete registered student devices</p>
            </div>
            <div class="d-flex gap-3">
                <div class="search-wrapper">
                    <i class="fas fa-search"></i>
                    <input type="text" id="liveSearchInput" class="form-control shadow-sm" onkeyup="filterTable()" placeholder="Search devices...">
                </div>
            </div>
        </header>

        <div class="glass-card shadow-sm">
            <div class="table-responsive">
                <table class="table table-modern mb-0" id="deviceTable">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Device Name</th>
                            <th>Device ID</th>
                            <th>Last Used</th>
                            <th>Registered</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($all_devices)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-4">
                                    <div class="empty-state">
                                        <i class="fas fa-mobile-alt"></i>
                                        <h5>No Devices Found</h5>
                                        <p class="mb-0">No student devices have been registered yet.</p>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($all_devices as $device): 
                                $initials = strtoupper(substr($device['student_name'], 0, 1));
                            ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-3">
                                            <div class="avatar-circle"><?= $initials ?></div>
                                            <div>
                                                <div class="fw-bold text-dark mb-0"><?= htmlspecialchars($device['student_name']) ?></div>
                                                <div class="text-muted small">
                                                    <?= htmlspecialchars($device['student_number']) ?> • 
                                                    <?= htmlspecialchars($device['email']) ?>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fw-medium"><?= htmlspecialchars($device['device_name']) ?></div>
                                    </td>
                                    <td>
                                        <div class="device-id" title="<?= htmlspecialchars($device['device_identifier']) ?>">
                                            <?= substr($device['device_identifier'], 0, 20) ?>...
                                        </div>
                                    </td>
                                    <td>
                                        <div class="text-muted small">
                                            <?= date('M d, Y', strtotime($device['last_used'])) ?><br>
                                            <small><?= date('H:i', strtotime($device['last_used'])) ?></small>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="text-muted small">
                                            <?= date('M d, Y', strtotime($device['created_at'])) ?>
                                        </div>
                                    </td>
                                    <td class="text-end">
                                        <button type="button" 
                                                class="btn btn-delete" 
                                                title="Delete Device"
                                                onclick="deleteDevice(<?= $device['device_id'] ?>, '<?= addslashes($device['student_name']) ?>', '<?= addslashes($device['device_name']) ?>')">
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

<script>
    function filterTable() {
        const search = document.getElementById("liveSearchInput").value.toUpperCase();
        const rows = document.querySelectorAll("#deviceTable tbody tr");

        rows.forEach(row => {
            if (row.querySelector('.empty-state')) return;
            
            const text = row.innerText.toUpperCase();
            row.style.display = text.includes(search) ? "" : "none";
        });
    }

    function deleteDevice(deviceId, studentName, deviceName) {
        Swal.fire({
            title: 'Delete Device?',
            html: `Are you sure you want to delete <strong>${deviceName}</strong> for student <strong>${studentName}</strong>?<br><br>
                  <small class="text-muted">This will force the student to log in again from a new device.</small>`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#94a3b8',
            confirmButtonText: 'Yes, delete it!',
            cancelButtonText: 'Cancel',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) {
                // Create a form and submit it
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                
                const deviceIdInput = document.createElement('input');
                deviceIdInput.type = 'hidden';
                deviceIdInput.name = 'device_id';
                deviceIdInput.value = deviceId;
                
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'delete_device';
                actionInput.value = '1';
                
                form.appendChild(deviceIdInput);
                form.appendChild(actionInput);
                
                document.body.appendChild(form);
                form.submit();
            }
        });
    }

    // Show success/error messages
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