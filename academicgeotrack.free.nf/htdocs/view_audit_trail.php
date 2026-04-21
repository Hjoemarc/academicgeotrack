<?php
// view_audit_trail.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once 'connection_db.php'; 

// --- 1. SET TIMEZONE & DATABASE TIMEZONE ---
date_default_timezone_set('Asia/Manila');
$conn->query("SET time_zone = '+08:00'");

// --- 2. AUTHENTICATION ---
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];
$user_name = $_SESSION['full_name'];

// Default Placeholder Image
$default_avatar = "https://ui-avatars.com/api/?name=Student&background=random&color=fff&size=128";

// --- 3. FETCH FILTER OPTIONS ---
$subjects = [];
$sections = [];
$years = [];

if ($role === 'admin') {
    $sub_sql = "SELECT id, subject_name, subject_code FROM subjects WHERE status = 'active' ORDER BY subject_name";
    $subjects = $conn->query($sub_sql)->fetch_all(MYSQLI_ASSOC);
} else {
    $sub_stmt = $conn->prepare("SELECT id, subject_name, subject_code FROM subjects WHERE teacher_id = ? AND status = 'active' ORDER BY subject_name");
    $sub_stmt->bind_param("i", $user_id);
    $sub_stmt->execute();
    $subjects = $sub_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

$sections = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name")->fetch_all(MYSQLI_ASSOC);
$years = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);

// --- 4. DEFAULT DATE RANGE (1 Week) ---
$today_obj = new DateTime('now', new DateTimeZone('Asia/Manila'));
$default_end = $today_obj->format('Y-m-d');
$today_obj->modify('-1 week'); // Changed from '-1 month' to '-1 week'
$default_start = $today_obj->format('Y-m-d');

// --- 5. FETCH DATA ---
$selected_subject = $_GET['subject_id'] ?? '';
$selected_year = $_GET['year_id'] ?? '';
$selected_section = $_GET['section_id'] ?? '';
$start_date = isset($_GET['start_date']) ? $_GET['start_date'] : $default_start;
$end_date = isset($_GET['end_date']) ? $_GET['end_date'] : $default_end;

$audit_list = [];

if ($selected_subject) {
    
    // We join audit_logs -> users -> students -> enrollments
    // This ensures the teacher only sees logs of students ENROLLED in the selected subject.
    $query = "
        SELECT 
            al.id AS log_id,
            al.action,
            al.details,
            al.ip_address,
            al.user_agent,
            al.created_at,
            s.id AS student_pk,
            s.student_id,
            s.full_name,
            s.email,
            s.gender,
            u.profile_pic,
            sec.section_name,
            y.year_name
        FROM audit_logs al
        JOIN users u ON al.user_id = u.id
        JOIN students s ON u.id = s.user_id
        JOIN enrollments e ON s.id = e.student_id
        LEFT JOIN sections sec ON e.section_id = sec.id
        LEFT JOIN years y ON s.year_id = y.id
        WHERE e.subject_id = ? AND e.status = 'Enrolled'
    ";

    $types = "i";
    $params = [$selected_subject];

    if ($selected_section) {
        $query .= " AND e.section_id = ?";
        $types .= "i";
        $params[] = $selected_section;
    }
    if ($selected_year) {
        $query .= " AND e.year_id = ?";
        $types .= "i";
        $params[] = $selected_year;
    }
    
    // Date Range Logic
    if (!empty($start_date) && !empty($end_date)) {
        // Appending time to ensure full days are captured
        $query .= " AND al.created_at BETWEEN ? AND ?";
        $types .= "ss";
        $params[] = $start_date . " 00:00:00";
        $params[] = $end_date . " 23:59:59";
    } elseif (!empty($start_date)) {
        $query .= " AND al.created_at >= ?";
        $types .= "s";
        $params[] = $start_date . " 00:00:00";
    } elseif (!empty($end_date)) {
        $query .= " AND al.created_at <= ?";
        $types .= "s";
        $params[] = $end_date . " 23:59:59";
    }

    $query .= " ORDER BY al.created_at DESC";

    $stmt = $conn->prepare($query);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();

    while ($row = $res->fetch_assoc()) {
        $audit_list[] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Trails | GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
    <style>
        :root { --primary-color: #4f46e5; --secondary-color: #06b6d4; --bg-page: #f1f5f9; --text-main: #1e293b; }
        body { background-color: var(--bg-page); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); }
        
        /* Layout */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; min-height: 100vh; margin-left: 280px; transition: margin 0.3s; }
        @media (max-width: 992px) { #page-content-wrapper { margin-left: 0; } }
        
        /* Elements */
        .filter-card { border: none; border-radius: 16px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); }
        .table-custom th { font-weight: 700; text-transform: uppercase; font-size: 0.75rem; letter-spacing: 0.5px; color: #64748b; background: #f8fafc; border-bottom: 2px solid #e2e8f0; padding: 1rem; }
        .table-custom td { vertical-align: middle; font-size: 0.9rem; padding: 1rem; }
        
        /* Generic Action Badges */
        .status-badge { padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.75rem; text-transform: uppercase; width: auto; min-width: 120px; display: inline-block; text-align: center;}
        .badge-success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
        .badge-danger { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .badge-warning { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
        .badge-info { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
        .badge-none { background: #f1f5f9; color: #64748b; border: 1px dashed #cbd5e1; }

        #sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; background: rgba(0,0,0,0.4); z-index: 1040; }
        #sidebar-overlay.active { display: block; }

        /* Filter Styles */
        .filter-group { display: flex; gap: 10px; height: 100%; flex-wrap: wrap; }
        .filter-dropdown { 
            border: 2px solid #e2e8f0; border-radius: 10px; transition: all 0.3s ease; 
            background: white; display: flex; align-items: center; flex: 1; min-width: 120px;
        }
        .filter-dropdown:focus-within { border-color: var(--primary-color); }
        .filter-dropdown select, .filter-dropdown input { border: none; background: transparent; width: 100%; padding: 10px; cursor: pointer; outline: none; font-size: 0.9rem; }

        /* Modal Profile Enhancements */
        .profile-modal-header { background: radial-gradient(circle at top right, var(--secondary-color), var(--primary-color)); padding: 2rem 1.5rem; text-align: center; color: white; position: relative; }
        .profile-avatar-large { width: 130px; height: 130px; border-radius: 50%; border: 4px solid white; box-shadow: 0 10px 25px rgba(0,0,0,0.15); object-fit: cover; margin-bottom: 1rem; background: white; }
        .profile-detail-item { background: #f8fafc; border-radius: 12px; padding: 1rem; height: 100%; border: 1px solid #e2e8f0; transition: all 0.2s; }
        .profile-detail-item:hover { background: white; border-color: var(--primary-color); box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
        .profile-label { font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 700; margin-bottom: 0.25rem; }
        .profile-value { font-weight: 600; color: var(--text-main); font-size: 1rem; }

        /* Clickable Avatar */
        .view-profile-btn { cursor: pointer; transition: transform 0.2s ease, border-color 0.2s ease; border: 2px solid transparent; }
        .view-profile-btn:hover { transform: scale(1.1); border-color: var(--primary-color) !important; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }

        /* Compact Mode */
        .ultra-compact .table-custom td { padding: 0.5rem !important; font-size: 0.85rem !important; }
        .ultra-compact .view-profile-btn { width: 30px !important; height: 30px !important; }

        /* Tooltip style for long texts */
        .text-truncate-custom { max-width: 250px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: inline-block; vertical-align: middle; }
    </style>
</head>
<body>

<div id="sidebar-overlay"></div>
<div class="d-flex" id="wrapper">
    
    <?php 
    if ($role === 'admin') {
        include 'admin_sidebar.php'; 
    } else {
        include 'sidebar.php'; 
    }
    ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3" id="menu-toggle"><i class="fas fa-bars"></i></button>
                <div>
                    <h5 class="m-0 fw-bold text-dark">Audit Trails</h5>
                    <small class="text-muted">Monitor student activity within your subject</small>
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold text-dark"><?php echo htmlspecialchars($user_name); ?></div>
                        <small class="text-secondary"><?php echo ucfirst($role); ?></small>
                    </div>
                    <div class="rounded-circle bg-light border d-flex align-items-center justify-content-center fw-bold text-primary" style="width:40px;height:40px;"><?php echo substr($user_name, 0, 1); ?></div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-3">
            
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold text-dark m-0">Student Activity Monitor</h5>
                <div class="d-flex gap-2 align-items-center">
                    <?php if ($selected_subject): ?>
                        <button class="btn btn-sm btn-outline-secondary" onclick="toggleCompactMode()" id="compactToggle">
                            <i class="fas fa-compress-alt"></i> Compact
                        </button>
                    <?php endif; ?>
                    <button class="btn btn-sm btn-light text-secondary border fw-bold" type="button" data-bs-toggle="collapse" data-bs-target="#filterCollapse">
                        <i class="fas fa-filter me-1"></i> Filters
                    </button>
                </div>
            </div>
            
            <div class="collapse show" id="filterCollapse">
                <div class="card filter-card mb-3">
                    <div class="card-body p-3">
                        <form method="GET">
                            <div class="row g-2">
                                <div class="col-md-3">
                                    <div class="filter-dropdown">
                                        <select name="subject_id" onchange="this.form.submit()" required>
                                            <option value="">Select Subject...</option>
                                            <?php foreach($subjects as $sub): ?>
                                                <option value="<?php echo $sub['id']; ?>" <?php echo ($selected_subject == $sub['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($sub['subject_code'] . ' - ' . $sub['subject_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="filter-dropdown">
                                        <select name="section_id" onchange="this.form.submit()">
                                            <option value="">All Sections</option>
                                            <?php foreach($sections as $sec): ?>
                                                <option value="<?php echo $sec['id']; ?>" <?php echo ($selected_section == $sec['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($sec['section_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <div class="filter-dropdown position-relative">
                                        <small class="position-absolute top-0 start-0 translate-middle-y ms-2 px-1 bg-white text-muted" style="font-size: 0.65rem; z-index: 5;">Start Date</small>
                                        <input type="date" name="start_date" class="form-control border-0 bg-transparent" value="<?php echo htmlspecialchars($start_date); ?>" onchange="this.form.submit()" style="height: 46px;" title="Start Date">
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <div class="filter-dropdown position-relative">
                                        <small class="position-absolute top-0 start-0 translate-middle-y ms-2 px-1 bg-white text-muted" style="font-size: 0.65rem; z-index: 5;">End Date</small>
                                        <input type="date" name="end_date" class="form-control border-0 bg-transparent" value="<?php echo htmlspecialchars($end_date); ?>" onchange="this.form.submit()" style="height: 46px;" title="End Date">
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <button type="submit" class="btn btn-primary w-100 fw-bold" style="height: 48px; border-radius: 10px;">
                                        Apply
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <?php if (!$selected_subject): ?>
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-shield-alt fa-4x mb-3 text-secondary opacity-25"></i>
                    <h5 class="fw-bold">No Records Loaded</h5>
                    <p>Select a subject above to view the activity logs of your enrolled students.</p>
                </div>
            <?php else: ?>

                <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                    <div class="card-header bg-white border-bottom p-3 d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="m-0 fw-bold text-primary">Log Records <span class="badge bg-primary ms-2 rounded-pill"><?php echo count($audit_list); ?></span></h6>
                        </div>
                        <div class="position-relative" style="width:250px;">
                            <i class="fas fa-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                            <input type="text" id="searchInput" onkeyup="filterTable()" class="form-control form-control-sm ps-5 rounded-pill" placeholder="Search logs...">
                        </div>
                    </div>
                    <div class="table-responsive" style="max-height: 70vh;">
                        <table class="table table-custom table-hover m-0" id="auditTable">
                            <thead>
                                <tr>
                                    <th class="ps-4" style="width: 15%;">Timestamp</th>
                                    <th style="width: 20%;">Student</th>
                                    <th style="width: 10%;">Action</th>
                                    <th style="width: 35%; min-width: 300px;">Details</th>
                                    <th style="width: 10%;">IP Address</th>
                                    <th style="width: 10%;">Platform / Device</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($audit_list)): ?>
                                    <tr>
                                        <td colspan="6" class="text-center py-5 text-muted">
                                            <div class="mb-2"><i class="fas fa-history fa-2x opacity-25"></i></div>
                                            <span class="fw-bold">No Activity Found</span><br>
                                            <small>There are no audit logs matching your current filters.</small>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($audit_list as $row): 
                                        $action = $row['action'];
                                        $friendly_action = ucwords(str_replace('_', ' ', $action));
                                        
                                        // Dynamic badge assignment based on action keywords
                                        $badgeClass = 'badge-none';
                                        $icon = 'fa-info-circle';

                                        if (stripos($action, 'success') !== false || stripos($action, 'approve') !== false) {
                                            $badgeClass = 'badge-success';
                                            $icon = 'fa-check-circle';
                                        } elseif (stripos($action, 'fail') !== false || stripos($action, 'reject') !== false || stripos($action, 'error') !== false) {
                                            $badgeClass = 'badge-danger';
                                            $icon = 'fa-times-circle';
                                        } elseif (stripos($action, 'register') !== false || stripos($action, 'create') !== false || stripos($action, 'add') !== false) {
                                            $badgeClass = 'badge-info';
                                            $icon = 'fa-plus-circle';
                                        } elseif (stripos($action, 'update') !== false || stripos($action, 'edit') !== false) {
                                            $badgeClass = 'badge-warning';
                                            $icon = 'fa-pen';
                                        } elseif (stripos($action, 'delete') !== false || stripos($action, 'remove') !== false) {
                                            $badgeClass = 'badge-danger';
                                            $icon = 'fa-trash';
                                        }

                                        $pic = !empty($row['profile_pic']) ? $row['profile_pic'] : $default_avatar;
                                    ?>
                                    <tr>
                                        <td class="ps-4 text-nowrap">
                                            <div class="fw-bold text-dark"><?php echo date('M d, Y', strtotime($row['created_at'])); ?></div>
                                            <small class="text-muted"><?php echo date('g:i A', strtotime($row['created_at'])); ?></small>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <img src="<?php echo htmlspecialchars($pic); ?>" 
                                                     class="rounded-circle me-3 view-profile-btn" 
                                                     style="width: 35px; height: 35px; object-fit: cover; border: 1px solid #e2e8f0;"
                                                     onerror="this.onerror=null;this.src='<?php echo $default_avatar; ?>';"
                                                     data-name="<?php echo htmlspecialchars($row['full_name']); ?>"
                                                     data-id="<?php echo htmlspecialchars($row['student_id']); ?>"
                                                     data-photo="<?php echo htmlspecialchars($pic); ?>"
                                                     data-email="<?php echo htmlspecialchars($row['email'] ?? 'N/A'); ?>"
                                                     data-gender="<?php echo htmlspecialchars($row['gender'] ?? 'N/A'); ?>"
                                                     data-year="<?php echo htmlspecialchars($row['year_name'] ?? 'N/A'); ?>"
                                                     data-section="<?php echo htmlspecialchars($row['section_name']); ?>">
                                                <div>
                                                    <div class="fw-bold text-dark name-cell" style="font-size: 0.85rem;"><?php echo htmlspecialchars($row['full_name']); ?></div>
                                                    <small class="text-muted" style="font-size: 0.75rem;"><?php echo htmlspecialchars($row['section_name']); ?></small>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="status-badge <?php echo $badgeClass; ?>">
                                                <i class="fas <?php echo $icon; ?> me-1"></i>
                                                <?php echo htmlspecialchars($friendly_action); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div class="text-muted small" style="white-space: normal; word-wrap: break-word; line-height: 1.5;">
                                                <?php echo htmlspecialchars($row['details']); ?>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="small font-monospace text-secondary bg-light px-2 py-1 rounded border">
                                                <?php echo htmlspecialchars($row['ip_address']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="text-muted small text-truncate-custom" style="max-width: 150px;" title="<?php echo htmlspecialchars($row['user_agent']); ?>">
                                                <?php 
                                                    // Basic User Agent parser for cleaner display
                                                    $ua = $row['user_agent'];
                                                    if (strpos($ua, 'iPhone') !== false) echo '<i class="fab fa-apple text-secondary me-1"></i> iPhone';
                                                    elseif (strpos($ua, 'Android') !== false) echo '<i class="fab fa-android text-success me-1"></i> Android';
                                                    elseif (strpos($ua, 'Windows') !== false) echo '<i class="fab fa-windows text-info me-1"></i> Windows PC';
                                                    elseif (strpos($ua, 'Mac') !== false) echo '<i class="fab fa-apple text-secondary me-1"></i> Mac OS';
                                                    else echo htmlspecialchars($ua);
                                                ?>
                                            </span>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php endif; ?>

        </div>
    </div>
</div>

<div class="modal fade" id="studentProfileModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 overflow-hidden">
            <div class="profile-modal-header">
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
                <img id="modalProfilePic" src="" class="profile-avatar-large" onerror="this.onerror=null;this.src='<?php echo $default_avatar; ?>';">
                <h4 class="fw-bold mb-1" id="modalStudentName">Student Name</h4>
                <p class="mb-0 opacity-75 small text-uppercase fw-bold" id="modalStudentId">ID-12345</p>
            </div>
            <div class="modal-body p-4 bg-white">
                <div class="row g-3">
                    <div class="col-6">
                        <div class="profile-detail-item">
                            <div class="profile-label"><i class="fas fa-envelope me-1 text-primary"></i> Email</div>
                            <div class="profile-value text-break" id="modalStudentEmail">-</div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="profile-detail-item">
                            <div class="profile-label"><i class="fas fa-venus-mars me-1 text-primary"></i> Gender</div>
                            <div class="profile-value" id="modalStudentGender">-</div>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="profile-detail-item">
                            <div class="profile-label"><i class="fas fa-layer-group me-1 text-primary"></i> Year & Section</div>
                            <div class="profile-value" id="modalStudentSection">-</div>
                        </div>
                    </div>
                </div>
                <div class="mt-4 d-grid">
                     <button type="button" class="btn btn-light border fw-bold py-2" data-bs-dismiss="modal">Close Profile</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Sidebar Toggle
    const toggleButton = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar-wrapper");
    const overlay = document.getElementById("sidebar-overlay");
    if(toggleButton){
        toggleButton.onclick = function () { sidebar.classList.toggle("toggled"); overlay.classList.toggle("active"); };
        overlay.onclick = function () { sidebar.classList.remove("toggled"); overlay.classList.remove("active"); };
    }

    // Filter Table
    function filterTable() {
        var input = document.getElementById("searchInput");
        var filter = input.value.toUpperCase();
        var table = document.getElementById("auditTable");
        var tr = table.getElementsByTagName("tr");
        for (var i = 1; i < tr.length; i++) { // Start at 1 to skip table header
            let tdName = tr[i].getElementsByTagName("td")[1]; 
            let tdAction = tr[i].getElementsByTagName("td")[2]; 
            let tdDetails = tr[i].getElementsByTagName("td")[3]; 

            if (tdName || tdAction || tdDetails) {
                let txtName = tdName.textContent || tdName.innerText;
                let txtAction = tdAction.textContent || tdAction.innerText;
                let txtDetails = tdDetails.textContent || tdDetails.innerText;

                if (txtName.toUpperCase().indexOf(filter) > -1 || 
                    txtAction.toUpperCase().indexOf(filter) > -1 || 
                    txtDetails.toUpperCase().indexOf(filter) > -1) {
                    tr[i].style.display = ""; 
                } else {
                    tr[i].style.display = "none";
                }
            }       
        }
    }

    // Profile Modal click listener
    document.body.addEventListener('click', function(event) {
        if (event.target.classList.contains('view-profile-btn')) {
            const img = event.target;
            const defaultAvatar = '<?php echo $default_avatar; ?>';
            const photo = img.dataset.photo || defaultAvatar;

            document.getElementById('modalProfilePic').src = photo;
            document.getElementById('modalStudentName').textContent = img.dataset.name;
            document.getElementById('modalStudentId').textContent = img.dataset.id;
            document.getElementById('modalStudentEmail').textContent = img.dataset.email;
            document.getElementById('modalStudentGender').textContent = img.dataset.gender;
            document.getElementById('modalStudentSection').textContent = img.dataset.year + ' - ' + img.dataset.section;
            
            new bootstrap.Modal(document.getElementById('studentProfileModal')).show();
        }
    });

    // Compact Mode Toggle
    function toggleCompactMode() {
        document.body.classList.toggle('ultra-compact');
        const btn = document.getElementById('compactToggle');
        if(document.body.classList.contains('ultra-compact')) {
            btn.innerHTML = '<i class="fas fa-expand-alt"></i> Normal';
            localStorage.setItem('compactModeAudit', 'true');
        } else {
            btn.innerHTML = '<i class="fas fa-compress-alt"></i> Compact';
            localStorage.setItem('compactModeAudit', 'false');
        }
    }
    if(localStorage.getItem('compactModeAudit') === 'true') toggleCompactMode();
</script>
</body>
</html>