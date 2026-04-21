<?php
// admin_manage_devices.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

// 1. AUTHENTICATION CHECK: Allow Admin AND Teacher
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

// 2. CONNECT TO DATABASE (MySQLi)
require_once 'connection_db.php'; 

$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['full_name'];
$role = $_SESSION['role'];
$page_title = "Device Management";

$alert_type = "";
$alert_message = "";

// --- DATABASE OPERATIONS ---

// A. HANDLE DELETE (Revoke Device)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_device_id'])) {
    $device_id = (int)$_POST['delete_device_id'];
    
    // Start Transaction
    $conn->begin_transaction();

    try {
        // Get student ID to clear session
        $stmt = $conn->prepare("SELECT student_id FROM student_devices WHERE id = ?");
        $stmt->bind_param("i", $device_id);
        $stmt->execute();
        $res = $stmt->get_result();
        $student_row = $res->fetch_assoc();
        $student_id = $student_row['student_id'] ?? 0;
        $stmt->close();

        // Delete device
        $del = $conn->prepare("DELETE FROM student_devices WHERE id = ?");
        $del->bind_param("i", $device_id);
        $del->execute();
        $del->close();

        // Force logout student (Clear active session)
        if ($student_id) {
            $clear = $conn->prepare("UPDATE students SET active_session_id = NULL WHERE id = ?");
            $clear->bind_param("i", $student_id);
            $clear->execute();
            $clear->close();
        }

        $conn->commit();
        $alert_type = "success";
        $alert_message = "Device removed and session cleared.";
        
    } catch (Exception $e) {
        $conn->rollback();
        $alert_type = "error";
        $alert_message = "Database Error: " . $e->getMessage();
    }
}

// B. FETCH DEVICES (Role-Based)
$all_devices = [];
$student_count = 0;

if ($role === 'admin') {
    // ADMIN: Fetch ALL devices
    $sql = "
        SELECT 
            sd.id AS device_id,
            s.full_name,
            s.student_id AS student_code,
            sd.device_name,
            sd.device_identifier,
            sd.last_used,
            sd.created_at
        FROM student_devices sd
        JOIN students s ON sd.student_id = s.id
        ORDER BY sd.created_at DESC
    ";
    $result = $conn->query($sql);
    if ($result) {
        $all_devices = $result->fetch_all(MYSQLI_ASSOC);
    }
    
    // Count All Students
    $count_res = $conn->query("SELECT COUNT(*) as total FROM students");
    $student_count = $count_res->fetch_assoc()['total'];

} else {
    // TEACHER: Fetch ONLY students enrolled in their subjects
    // Join path: student_devices -> students -> enrollments -> subjects -> teacher_id
    $sql = "
        SELECT DISTINCT
            sd.id AS device_id,
            s.full_name,
            s.student_id AS student_code,
            sd.device_name,
            sd.device_identifier,
            sd.last_used,
            sd.created_at
        FROM student_devices sd
        JOIN students s ON sd.student_id = s.id
        JOIN enrollments e ON s.id = e.student_id
        JOIN subjects sub ON e.subject_id = sub.id
        WHERE sub.teacher_id = ?
        ORDER BY sd.created_at DESC
    ";
    
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $all_devices = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Count My Students
    $count_sql = "
        SELECT COUNT(DISTINCT s.id) as total 
        FROM students s
        JOIN enrollments e ON s.id = e.student_id
        JOIN subjects sub ON e.subject_id = sub.id
        WHERE sub.teacher_id = ?
    ";
    $c_stmt = $conn->prepare($count_sql);
    $c_stmt->bind_param("i", $user_id);
    $c_stmt->execute();
    $student_count = $c_stmt->get_result()->fetch_assoc()['total'];
    $c_stmt->close();
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $page_title; ?> - GeoTrack</title>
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

        /* --- NAVBAR --- */
        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .search-input { border-radius: 50px; border: 1px solid #e2e8f0; padding: 10px 20px 10px 40px; background: #f8fafc url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" fill="%2394a3b8"><path d="M416 208c0 45.9-14.9 88.3-40 122.7L502.6 457.4c12.5 12.5 12.5 32.8 0 45.3s-32.8 12.5-45.3 0L330.7 376c-34.4 25.2-76.8 40-122.7 40C93.1 416 0 322.9 0 208S93.1 0 208 0s208 93.1 208 208zM208 352a144 144 0 1 0 0-288 144 144 0 1 0 0 288z"/></svg>') no-repeat 15px center/14px; }
        .search-input:focus { background-color: white; border-color: var(--primary-color); outline: none; }

        /* --- STATS CARD --- */
        .stat-card { background: white; border: 1px solid var(--card-border); border-radius: 16px; padding: 1.5rem; display: flex; align-items: center; justify-content: space-between; box-shadow: 0 1px 3px rgba(0,0,0,0.02); }
        .stat-icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.25rem; }
        .bg-blue-soft { background: #eff6ff; color: #3b82f6; }
        .bg-purple-soft { background: #f5f3ff; color: #8b5cf6; }

        /* --- DEVICE CARD --- */
        .device-item { transition: all 0.2s; }
        .clean-card {
            background: white; border: 1px solid var(--card-border); border-radius: 16px;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            height: 100%; display: flex; flex-direction: column; overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }
       /* --- MODERN DEVICE CARD --- */
.clean-card {
    background: #ffffff;
    border: 1px solid rgba(226, 232, 240, 0.7); /* Lighter border */
    border-radius: 12px;
    transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
    height: 100%;
    display: flex;
    flex-direction: column;
    position: relative;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.02);
}

.clean-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 12px 24px rgba(79, 70, 229, 0.08); /* Soft primary tint shadow */
    border-color: var(--primary-color);
}

.card-body {
    padding: 1.25rem 1rem !important;
}

/* Subtle Student Badge */
.student-badge { 
    font-size: 0.65rem;
    font-weight: 700;
    color: var(--primary-color);
    background: #f0f0ff;
    padding: 4px 8px;
    border-radius: 4px;
    letter-spacing: 0.02em;
}

/* Modern Typography */
.device-name { 
    font-size: 0.95rem; 
    font-weight: 700; 
    color: #0f172a; 
    margin: 12px 0 4px 0; 
    letter-spacing: -0.01em;
}

.device-meta { 
    font-size: 0.75rem; 
    color: #64748b; 
    display: flex; 
    align-items: center; 
    gap: 6px; 
    margin-bottom: 4px;
}

.device-id-hint { 
    font-family: 'Inter', monospace; 
    color: #94a3b8;
    font-size: 0.7rem;
}

/* Slimmer Action Button */
.card-actions {
    padding: 0 1rem 1.25rem 1rem !important;
    border: none !important;
    background: transparent !important;
}

.action-btn {
    background: #f8fafc;
    color: #64748b;
    border: 1px solid #e2e8f0;
    width: 100%;
    height: 32px;
    font-size: 0.75rem;
    font-weight: 600;
    border-radius: 6px;
    transition: all 0.2s;
}

.action-btn:hover {
    background: #fee2e2;
    color: #ef4444;
    border-color: #fecaca;
}
}
        }
        .action-btn {
            border: none; background: #fef2f2; color: #ef4444; width: 100%; height: 36px;
            display: flex; align-items: center; justify-content: center; border-radius: 8px;
            transition: all 0.2s; cursor: pointer; font-weight: 600; font-size: 0.9rem;
        }
        .action-btn:hover { background: #fee2e2; color: #dc2626; }

        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
    </style>
</head>
<body>

<div id="sidebar-overlay"></div>
<div class="d-flex" id="wrapper">
    
    <?php include 'sidebar.php'; ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100 gap-3">
                <button class="btn btn-light d-lg-none rounded-circle shadow-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                
                <div class="flex-grow-1 d-none d-md-block" style="max-width: 320px;">
                    <input type="text" id="searchInput" class="search-input w-100" placeholder="Search devices...">
                </div>

                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($user_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;"><?php echo ucfirst($role); ?></div>
                    </div>
                    <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px;">
                        <?php echo strtoupper(substr($user_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
            <div class="w-100 mt-3 d-md-none">
                <input type="text" id="mobileSearchInput" class="search-input w-100" placeholder="Search devices...">
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end mb-4 gap-3">
                <div>
                    <h2 class="fw-bold text-dark m-0">Device Management</h2>
                    <p class="text-muted small m-0">Revoke access for lost or old devices.</p>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-6 col-lg-4">
                    <div class="stat-card">
                        <div>
                            <h3 class="fw-bold m-0"><?php echo count($all_devices); ?></h3>
                            <span class="text-muted small fw-bold text-uppercase">Registered Devices</span>
                        </div>
                        <div class="stat-icon bg-blue-soft"><i class="fas fa-mobile-alt"></i></div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-4">
                    <div class="stat-card">
                        <div>
                            <h3 class="fw-bold m-0"><?php echo $student_count; ?></h3>
                            <span class="text-muted small fw-bold text-uppercase"><?php echo ($role == 'admin') ? 'Total' : 'My'; ?> Students</span>
                        </div>
                        <div class="stat-icon bg-purple-soft"><i class="fas fa-users"></i></div>
                    </div>
                </div>
            </div>

            <?php if (empty($all_devices)): ?>
                <div class="empty-state">
                    <i class="fas fa-mobile-alt fa-4x mb-3 text-secondary opacity-25"></i>
                    <h5 class="fw-bold">No Devices Found</h5>
                    <p class="small">Students need to log in to register a device.</p>
                </div>
            <?php else: ?>
<div class="row g-3" id="deviceGrid">
    <?php foreach ($all_devices as $dev): ?>
    <div class="col-md-4 col-lg-3 col-xl-2 device-item"> <div class="clean-card">
            <div class="card-body p-3"> <div class="device-header mb-2">
                    <span class="student-badge" style="font-size: 0.6rem;"><?php echo htmlspecialchars($dev['student_code']); ?></span>
                    <small class="text-muted" style="font-size: 0.7rem;"><?php echo date('M d, y', strtotime($dev['created_at'])); ?></small>
                </div>

                <h4 class="device-name text-truncate" style="font-size: 0.95rem;"><?php echo htmlspecialchars($dev['full_name']); ?></h4>
                
                <div class="mt-2">
                    <div class="device-meta text-dark fw-bold" style="font-size: 0.8rem;">
                        <i class="fas fa-laptop-code text-primary"></i> 
                        <span class="text-truncate"><?php echo htmlspecialchars($dev['device_name']); ?></span>
                    </div>
                    <div class="device-meta" style="font-size: 0.75rem;">
                        <i class="fas fa-fingerprint"></i>
                        <span class="device-id-hint">
                            <?php echo substr($dev['device_identifier'], 0, 8); ?>...
                        </span>
                    </div>
                </div>
            </div>

            <div class="card-actions p-2"> <button class="action-btn" style="font-size: 0.75rem; height: 30px;" onclick="confirmDelete(<?php echo $dev['device_id']; ?>, '<?php echo addslashes($dev['full_name']); ?>')">
                    <i class="fas fa-trash-alt me-1"></i> Revoke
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
    <input type="hidden" name="delete_device_id" id="delete_device_id">
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // SIDEBAR TOGGLE
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar-wrapper");
    const overlay = document.getElementById("sidebar-overlay");
    if(toggleButton){
        toggleButton.onclick = function () { sidebar.classList.toggle("toggled"); overlay.classList.toggle("active"); };
        overlay.onclick = function () { sidebar.classList.remove("toggled"); overlay.classList.remove("active"); };
    }

    // ALERTS
    <?php if ($alert_type == 'success'): ?>
        Swal.fire({ icon: 'success', title: 'Success', text: '<?php echo $alert_message; ?>', timer: 2000, showConfirmButton: false });
    <?php elseif ($alert_type == 'error'): ?>
        Swal.fire({ icon: 'error', title: 'Error', text: '<?php echo $alert_message; ?>' });
    <?php endif; ?>

    // CONFIRM DELETE
    function confirmDelete(id, name) {
        Swal.fire({
            title: 'Revoke Access?', 
            text: `This will log out ${name} and require them to register again.`, 
            icon: 'warning',
            showCancelButton: true, 
            confirmButtonColor: '#ef4444', 
            confirmButtonText: 'Yes, Revoke'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('delete_device_id').value = id;
                document.getElementById('deleteForm').submit();
            }
        });
    }

    // SEARCH FILTER
    const searchInput = document.getElementById('searchInput');
    const mobileSearchInput = document.getElementById('mobileSearchInput');
    
    function filterItems(e) {
        let term = e.target.value.toLowerCase();
        document.querySelectorAll('.device-item').forEach(item => {
            let text = item.textContent.toLowerCase();
            item.style.display = text.includes(term) ? '' : 'none';
        });
    }
    if(searchInput) searchInput.addEventListener('keyup', filterItems);
    if(mobileSearchInput) mobileSearchInput.addEventListener('keyup', filterItems);
</script>
</body>
</html>