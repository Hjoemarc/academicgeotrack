<?php

session_start();

// --- CONFIGURATION ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

// --- AUTHENTICATION CHECK ---
// Allow both 'admin' and 'teacher' roles
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

// --- DATABASE CONNECTION ---
require_once 'connection_db.php'; 

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$user_name = $_SESSION['full_name'] ?? 'User';

// --- DATE RANGE & INPUT FILTERING ---
// Default to TODAY since cheating detection is usually immediate
$default_date = date('Y-m-d');

$filter_subject_id = filter_input(INPUT_GET, 'subject_id', FILTER_VALIDATE_INT);
$filter_date = filter_input(INPUT_GET, 'date', FILTER_SANITIZE_SPECIAL_CHARS) ?? $default_date;

// --- PROCESS ACTIONS (Invalidate Attendance) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'invalidate') {
    $target_lat = filter_input(INPUT_POST, 'lat', FILTER_SANITIZE_SPECIAL_CHARS);
    $target_lon = filter_input(INPUT_POST, 'lon', FILTER_SANITIZE_SPECIAL_CHARS);
    $target_subject = filter_input(INPUT_POST, 'subject_id', FILTER_VALIDATE_INT);
    $target_date = filter_input(INPUT_POST, 'date', FILTER_SANITIZE_SPECIAL_CHARS);

    if ($target_lat && $target_lon && $target_subject && $target_date) {
        // Mark these records as 'Absent' and add a note
        $stmt_update = $conn->prepare("
            UPDATE attendance_records 
            SET status = 'Absent', notes = CONCAT(IFNULL(notes, ''), ' [System: Flagged as Duplicate Location Cheating]')
            WHERE subject_id = ? 
            AND attendance_date = ? 
            AND file_latitude = ? 
            AND file_longitude = ?
            AND status = 'Present'
        ");
        $stmt_update->bind_param("isss", $target_subject, $target_date, $target_lat, $target_lon);
        $stmt_update->execute();
        
        $count = $stmt_update->affected_rows;
        $stmt_update->close();

        if ($count > 0) {
            $_SESSION['swal_success'] = "Invalidated $count attendance records.";
        } else {
            $_SESSION['swal_error'] = "No records were updated (maybe already marked absent).";
        }
    }
    // Redirect to refresh
    header("Location: detect_cheaters.php?date=$filter_date" . ($filter_subject_id ? "&subject_id=$filter_subject_id" : ""));
    exit;
}

// --- FETCH SUBJECTS FOR FILTER ---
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

// --- FETCH SUSPICIOUS CLUSTERS ---
// Logic: Find groups where Latitude + Longitude are EXACTLY the same for > 1 student
$clusters = [];

$sql = "
    SELECT 
        ar.file_latitude, 
        ar.file_longitude, 
        ar.subject_id,
        ar.attendance_date,
        s.subject_code,
        s.subject_name,
        COUNT(DISTINCT ar.student_id) as student_count,
        GROUP_CONCAT(st.full_name SEPARATOR ', ') as student_names,
        GROUP_CONCAT(st.student_id SEPARATOR ', ') as student_ids
    FROM attendance_records ar
    JOIN subjects s ON ar.subject_id = s.id
    JOIN students st ON ar.student_id = st.id
    WHERE ar.attendance_date = ? 
    AND ar.status = 'Present'
    AND ar.file_latitude IS NOT NULL 
    AND ar.file_longitude IS NOT NULL
";

// Setup params
$types = "s"; 
$params = [&$filter_date];

if ($filter_subject_id) {
    $sql .= " AND ar.subject_id = ?";
    $types .= "i";
    $params[] = &$filter_subject_id;
}

if ($user_role === 'teacher') {
    $sql .= " AND s.teacher_id = ?";
    $types .= "i";
    $params[] = &$user_id;
}

// Grouping to find duplicates
$sql .= " GROUP BY ar.subject_id, ar.file_latitude, ar.file_longitude 
          HAVING student_count > 1 
          ORDER BY student_count DESC";

$stmt = $conn->prepare($sql);
call_user_func_array([$stmt, 'bind_param'], array_merge([$types], $params));
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $clusters[] = $row;
}
$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Detect Cheating - GeoTrack</title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            --primary-color: #ef4444; /* Red for alert/cheating */
            --primary-hover: #dc2626;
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
        
        /* --- CARD DESIGN --- */
        .clean-card {
            background: white; border: 1px solid var(--card-border); border-radius: 16px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02); overflow: hidden;
        }
        
        /* --- FILTERS --- */
        .filter-bar {
            background: #fff1f2; /* Light red tint for this page */
            padding: 1.25rem; border-bottom: 1px solid #ffe4e6;
        }
        .form-label-sm { font-size: 0.75rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 0.25rem; }
        .form-control-sm, .form-select-sm { border-radius: 8px; border: 1px solid #e2e8f0; padding: 0.5rem 0.75rem; }
        
        /* --- TABLE STYLING --- */
        .table-custom th { 
            background: white; color: #64748b; font-weight: 700; text-transform: uppercase; font-size: 0.75rem; 
            letter-spacing: 0.5px; border-bottom: 2px solid #f1f5f9; padding: 1rem;
        }
        .table-custom td { padding: 1rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; }
        .table-custom tr:hover td { background-color: #fef2f2; cursor: pointer; } /* Red hover */
        
        /* --- BADGES --- */
        .badge-risk-high { background-color: #fef2f2; color: #b91c1c; border: 1px solid #fee2e2; padding: 0.5em 0.8em; border-radius: 50px; font-weight: 600; font-size: 0.75rem; }
        .badge-risk-med { background-color: #fff7ed; color: #c2410c; border: 1px solid #ffedd5; padding: 0.5em 0.8em; border-radius: 50px; font-weight: 600; font-size: 0.75rem; }

        /* --- MODAL STYLING --- */
        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); overflow: hidden; }
        .modal-header-danger {
            background: linear-gradient(135deg, #ef4444 0%, #b91c1c 100%);
            padding: 2rem; border: none; position: relative; color: white;
        }
        .modal-header-danger h5 { font-weight: 800; font-size: 1.5rem; position: relative; z-index: 2; margin: 0; }
        .modal-header-danger::after {
            content: '\f21b'; font-family: "Font Awesome 6 Free"; font-weight: 900;
            position: absolute; right: -20px; bottom: -30px; font-size: 140px;
            opacity: 0.12; transform: rotate(-15deg); pointer-events: none; z-index: 1;
        }
        .btn-close-white { opacity: 0.8; z-index: 3; }
        .modal-body { padding: 2rem; background: #fff; }
        
        .suspect-list {
            background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 1rem; max-height: 200px; overflow-y: auto;
        }
        .suspect-item { border-bottom: 1px solid #e2e8f0; padding: 8px 0; display: flex; align-items: center; gap: 10px; }
        .suspect-item:last-child { border-bottom: none; }
        .suspect-icon { color: #ef4444; }

        .btn-invalidate { width: 100%; background: #ef4444; color: white; padding: 12px; border-radius: 50px; font-weight: 700; border: none; box-shadow: 0 4px 6px -1px rgba(239, 68, 68, 0.3); transition: transform 0.2s; }
        .btn-invalidate:hover { transform: translateY(-2px); background: #dc2626; }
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
                    <h5 class="fw-bold m-0 text-danger"><i class="fas fa-shield-alt me-2"></i>Fraud Detection</h5>
                </div>

                <div class="d-flex align-items-center gap-3 ms-auto">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($user_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;"><?php echo ucfirst($user_role); ?></div>
                    </div>
                    <div class="bg-danger text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px;">
                        <?php echo strtoupper(substr($user_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="alert alert-warning border-0 shadow-sm d-flex align-items-center mb-4 rounded-4" role="alert">
                <i class="fas fa-exclamation-triangle fs-4 me-3 text-warning"></i>
                <div>
                    <div class="fw-bold">How this works</div>
                    <div class="small">This tool finds "Impossible Clusters" — students whose GPS coordinates are mathematically identical (Exact Match). Real GPS signals always have slight variance. Exact matches usually indicate spoofing or location sharing tools.</div>
                </div>
            </div>

            <div class="clean-card mb-4">
                <form method="GET" action="detect_cheaters.php" class="filter-bar">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label-sm">Filter Date</label>
                            <input type="date" name="date" class="form-control form-control-sm" value="<?= htmlspecialchars($filter_date); ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label-sm">Subject</label>
                            <select name="subject_id" class="form-select form-select-sm">
                                <option value="">All Subjects</option>
                                <?php foreach ($subjects_list as $sub): ?>
                                    <option value="<?= $sub['id']; ?>" <?= (int)$filter_subject_id === (int)$sub['id'] ? 'selected' : ''; ?>>
                                        <?= htmlspecialchars($sub['subject_code']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4 d-grid">
                            <button type="submit" class="btn btn-danger btn-sm fw-bold rounded-pill" style="padding: 0.6rem;">
                                <i class="fas fa-search-location me-1"></i> Scan Records
                            </button>
                        </div>
                    </div>
                </form>

                <div class="table-responsive">
                    <?php if (empty($clusters)): ?>
                        <div class="text-center py-5">
                            <i class="fas fa-check-circle text-success opacity-25" style="font-size: 4rem;"></i>
                            <h5 class="fw-bold mt-3 text-success">Clean Records</h5>
                            <p class="small text-muted">No duplicate location clusters found for this date.</p>
                        </div>
                    <?php else: ?>
                        <table class="table table-custom mb-0">
                            <thead>
                                <tr>
                                    <th>Subject</th>
                                    <th>Exact Coordinates</th>
                                    <th>Student Count</th>
                                    <th>Status / Risk</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($clusters as $row): 
                                    $riskBadge = ($row['student_count'] > 2) ? 'badge-risk-high' : 'badge-risk-med';
                                    $riskText = ($row['student_count'] > 2) ? 'High Risk' : 'Medium Risk';
                                ?>
                                <tr onclick='openCheatModal(<?= json_encode($row); ?>)'>
                                    <td>
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($row['subject_code']); ?></div>
                                        <div class="small text-muted"><?= htmlspecialchars($row['subject_name']); ?></div>
                                    </td>
                                    <td class="text-muted font-monospace small">
                                        <i class="fas fa-map-marker-alt text-danger me-1"></i>
                                        <?= number_format($row['file_latitude'], 6) . ', ' . number_format($row['file_longitude'], 6); ?>
                                    </td>
                                    <td>
                                        <span class="fw-bold fs-5 text-dark"><?= $row['student_count']; ?></span>
                                        <span class="small text-muted">students</span>
                                    </td>
                                    <td>
                                        <span class="<?= $riskBadge; ?>">
                                            <i class="fas fa-biohazard me-1"></i> <?= $riskText; ?>
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <button class="btn btn-light btn-sm text-danger rounded-circle shadow-sm" style="width:32px; height:32px;">
                                            <i class="fas fa-eye"></i>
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

<div class="modal fade" id="cheatModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-danger">
                <h5 class="modal-title">Suspicious Cluster</h5>
                <p class="mb-0 opacity-75">Duplicate Coordinate Group</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="text-center mb-4">
                    <h2 class="fw-bold text-dark" id="m_count">0</h2>
                    <p class="text-muted small">students submitted from EXACTLY:</p>
                    <div class="badge bg-light text-dark border px-3 py-2 font-monospace" id="m_coords">
                        0.000000, 0.000000
                    </div>
                </div>

                <label class="form-label-sm text-muted">Involved Students:</label>
                <div class="suspect-list mb-4" id="m_student_list">
                    </div>

                <form method="POST">
                    <input type="hidden" name="action" value="invalidate">
                    <input type="hidden" name="lat" id="form_lat">
                    <input type="hidden" name="lon" id="form_lon">
                    <input type="hidden" name="subject_id" id="form_subject">
                    <input type="hidden" name="date" id="form_date">
                    
                    <button type="button" onclick="confirmInvalidate()" class="btn-invalidate">
                        <i class="fas fa-ban me-2"></i> Invalidate These Records
                    </button>
                    <div class="text-center mt-2">
                        <small class="text-muted">This will mark them as "Absent" with a note.</small>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // Sidebar Toggle
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("wrapper");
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

    // Open Modal Logic
    const modal = new bootstrap.Modal(document.getElementById('cheatModal'));
    
    function openCheatModal(data) {
        document.getElementById('m_count').innerText = data.student_count;
        document.getElementById('m_coords').innerText = data.file_latitude + ', ' + data.file_longitude;
        
        // Populate form hidden fields
        document.getElementById('form_lat').value = data.file_latitude;
        document.getElementById('form_lon').value = data.file_longitude;
        document.getElementById('form_subject').value = data.subject_id;
        document.getElementById('form_date').value = data.attendance_date;

        // Parse student list
        const names = data.student_names.split(', ');
        const ids = data.student_ids.split(', ');
        const listContainer = document.getElementById('m_student_list');
        listContainer.innerHTML = '';

        names.forEach((name, index) => {
            const div = document.createElement('div');
            div.className = 'suspect-item';
            div.innerHTML = `
                <i class="fas fa-user-circle fs-4 text-muted"></i>
                <div class="lh-1">
                    <div class="fw-bold text-dark" style="font-size:0.9rem;">${name}</div>
                    <div class="small text-muted" style="font-size:0.75rem;">${ids[index]}</div>
                </div>
            `;
            listContainer.appendChild(div);
        });

        modal.show();
    }

    function confirmInvalidate() {
        Swal.fire({
            title: 'Invalidate Attendance?',
            text: "This will mark these students as ABSENT for this class.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Yes, invalidate them'
        }).then((result) => {
            if (result.isConfirmed) {
                document.querySelector('#cheatModal form').submit();
            }
        });
    }

    // SweetAlert2 Triggers
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({icon: 'success', title: 'Action Taken', text: '<?= $_SESSION['swal_success']; ?>', timer: 2000, showConfirmButton: false});
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({icon: 'error', title: 'Error', text: '<?= $_SESSION['swal_error']; ?>'});
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>
</script>
</body>
</html>