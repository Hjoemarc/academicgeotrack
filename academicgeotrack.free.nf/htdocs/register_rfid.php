<?php
// register_rfid.php - Fixed Scanner "Enter" Key Issue, Added Student Profile Modal & NFC Tools Writer
session_start();
ob_start();

// --- CONFIGURATION ---
ini_set('display_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

// --- AUTHENTICATION ---
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

require_once 'connection_db.php';

// --- VARIABLES ---
$teacher_name = $_SESSION['full_name'] ?? 'User';
$role = $_SESSION['role'] ?? 'teacher';

// --- STATS ---
$total_assigned = $conn->query("SELECT COUNT(*) as c FROM students WHERE rfid_uid IS NOT NULL AND rfid_uid != ''")->fetch_assoc()['c'];
$total_students = $conn->query("SELECT COUNT(*) as c FROM students WHERE status = 'active'")->fetch_assoc()['c'];
$pending_assignment = $total_students - $total_assigned;

// =========================================================
// AJAX HANDLERS
// =========================================================

// 1. Check Duplicate
if (isset($_POST['action']) && $_POST['action'] == 'check_duplicate') {
    ob_clean();
    header('Content-Type: application/json');
    
    $uid = trim($_POST['rfid_uid']);
    $current_student_id = $_POST['current_student_id'] ?? 0;

    $stmt = $conn->prepare("SELECT full_name, student_id FROM students WHERE rfid_uid = ? AND id != ?");
    $stmt->bind_param("si", $uid, $current_student_id);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($row = $res->fetch_assoc()) {
        echo json_encode([
            'status' => 'duplicate', 
            'message' => "<div class='fs-6 text-start text-dark'>This card is currently assigned to:<br><b>" . $row['full_name'] . "</b><br><small class='text-muted'>ID: " . $row['student_id'] . "</small></div>"
        ]);
    } else {
        echo json_encode(['status' => 'ok']);
    }
    exit;
}

// 2. Get Sections
if (isset($_GET['action']) && $_GET['action'] == 'get_sections') {
    ob_clean();
    header('Content-Type: application/json');
    $res = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name ASC");
    $data = [];
    if($res) { while ($row = $res->fetch_assoc()) { $data[] = $row; } }
    echo json_encode($data);
    exit;
}

// 3. Get Students
if (isset($_GET['action']) && $_GET['action'] == 'get_students') {
    ob_clean();
    header('Content-Type: application/json');
    $year_id = $_GET['year_id'] ?? '';
    $section_id = $_GET['section_id'] ?? '';
    
    $sql = "SELECT id, student_id, full_name, rfid_uid FROM students WHERE status = 'active'";
    $types = "";
    $params = [];

    if (!empty($year_id)) {
        $sql .= " AND year_id = ?";
        $types .= "i";
        $params[] = $year_id;
    }
    if (!empty($section_id)) {
        $sql .= " AND section_id = ?";
        $types .= "i";
        $params[] = $section_id;
    }
    $sql .= " ORDER BY full_name ASC";

    $stmt = $conn->prepare($sql);
    if (!empty($types)) {
        $stmt->bind_param($types, ...$params);
    }
    
    if ($stmt->execute()) {
        $result = $stmt->get_result();
        $students = [];
        while ($row = $result->fetch_assoc()) {
            $has_rfid = !empty($row['rfid_uid']);
            $displayText = $row['full_name'];
            $students[] = [
                'id' => $row['id'],
                'text' => $displayText . " (" . $row['student_id'] . ")" . ($has_rfid ? " [Has RFID]" : ""),
                'rfid' => $row['rfid_uid'],
                'has_rfid' => $has_rfid
            ];
        }
        echo json_encode($students);
    }
    exit;
}

// =========================================================
// CRUD OPERATIONS
// =========================================================

// SAVE
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action']) && $_POST['action'] == 'save_rfid') {
    $student_id = $_POST['student_id'];
    $rfid_uid = trim($_POST['rfid_uid']);

    if (empty($student_id) || empty($rfid_uid)) {
        $_SESSION['flash_msg'] = "Please select a student and scan a card.";
        $_SESSION['flash_type'] = "warning";
    } else {
        $check = $conn->prepare("SELECT full_name FROM students WHERE rfid_uid = ? AND id != ?");
        $check->bind_param("si", $rfid_uid, $student_id);
        $check->execute();
        $res = $check->get_result();

        if ($res->num_rows > 0) {
            $existing = $res->fetch_assoc();
            $_SESSION['flash_msg'] = "Failed! Card is already used by: " . $existing['full_name'];
            $_SESSION['flash_type'] = "error";
        } else {
            $stmt = $conn->prepare("UPDATE students SET rfid_uid = ? WHERE id = ?");
            $stmt->bind_param("si", $rfid_uid, $student_id);
            
            if ($stmt->execute()) {
                $n = $conn->query("SELECT full_name FROM students WHERE id = $student_id")->fetch_assoc();
                $_SESSION['flash_msg'] = "RFID assigned to <b>" . $n['full_name'] . "</b>";
                $_SESSION['flash_type'] = "success";
            } else {
                $_SESSION['flash_msg'] = "Error: " . $conn->error;
                $_SESSION['flash_type'] = "error";
            }
        }
    }
    header("Location: register_rfid.php");
    exit;
}

// DELETE
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action']) && $_POST['action'] == 'delete_rfid') {
    $student_id = $_POST['student_id'];
    if (!empty($student_id)) {
        $stmt = $conn->prepare("UPDATE students SET rfid_uid = NULL WHERE id = ?");
        $stmt->bind_param("i", $student_id);
        if ($stmt->execute()) {
             $n = $conn->query("SELECT full_name FROM students WHERE id = $student_id")->fetch_assoc();
            $_SESSION['flash_msg'] = "Card removed from " . $n['full_name'];
            $_SESSION['flash_type'] = "success";
        } else {
            $_SESSION['flash_msg'] = "Error: " . $conn->error;
            $_SESSION['flash_type'] = "error";
        }
    }
    header("Location: register_rfid.php");
    exit;
}

// List Data - UPDATED JOIN TO GET PROFILE PICTURE
$list_sql = "
    SELECT s.id, s.student_id AS school_id, s.full_name, s.rfid_uid, s.email, s.gender, s.status,
           y.year_name, sec.section_name, u.profile_pic
    FROM students s
    LEFT JOIN years y ON s.year_id = y.id
    LEFT JOIN sections sec ON s.section_id = sec.id
    LEFT JOIN users u ON s.user_id = u.id
    WHERE s.rfid_uid IS NOT NULL AND s.rfid_uid != '' AND s.status = 'active'
    ORDER BY s.full_name ASC
";
$assigned_students = $conn->query($list_sql);
$years = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC");
ob_end_flush();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>RFID Management | ZPPSU</title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.4/css/dataTables.bootstrap5.min.css" rel="stylesheet">

    <style>
        :root {
            --primary: #b51a00;
            --primary-dark: #8a1400;
            --secondary: #ebb800;
            --bg-body: #f8fafc;
            --text-dark: #1e293b;
            --text-light: #64748b;
        }

        body { background-color: var(--bg-body); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-dark); }
        #wrapper { display: flex; width: 100%; overflow-x: hidden; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: all 0.3s; min-height: 100vh; }
        @media (max-width: 991.98px) { #page-content-wrapper { margin-left: 0; } }

        /* Clean Stats Cards */
        .stat-card {
            background: white; border: none; border-radius: 16px; 
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
            transition: transform 0.2s; overflow: hidden;
        }
        .stat-card:hover { transform: translateY(-3px); }
        .icon-box { 
            width: 48px; height: 48px; border-radius: 12px; 
            display: flex; align-items: center; justify-content: center; font-size: 1.25rem; 
        }

        /* ZPPSU Buttons */
        .btn-zppsu-add {
            background: linear-gradient(135deg, var(--primary) 0%, #d93025 100%);
            border: none; color: white; padding: 12px 24px; border-radius: 12px;
            font-weight: 700; box-shadow: 0 4px 10px rgba(181, 26, 0, 0.3);
            transition: all 0.2s;
        }
        .btn-zppsu-add:hover { transform: translateY(-2px); box-shadow: 0 6px 15px rgba(181, 26, 0, 0.4); color: white; }
        
        .btn-nfc-tool {
            background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);
            border: none; color: white; padding: 12px 24px; border-radius: 12px;
            font-weight: 700; box-shadow: 0 4px 10px rgba(2, 132, 199, 0.3);
            transition: all 0.2s;
        }
        .btn-nfc-tool:hover { transform: translateY(-2px); box-shadow: 0 6px 15px rgba(2, 132, 199, 0.4); color: white; }

        /* Table */
        .main-card {
            background: white; border-radius: 20px; border: none;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.05); padding: 1.5rem;
        }
        table.dataTable thead th {
            background-color: #f8fafc; color: var(--text-light); 
            text-transform: uppercase; font-size: 0.75rem; font-weight: 700;
            border-bottom: 2px solid #e2e8f0 !important; padding: 1rem;
        }
        table.dataTable tbody td { padding: 1rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; }

        .student-avatar {
            width: 40px; height: 40px; border-radius: 50%; background: var(--primary);
            color: white; display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: 0.9rem; margin-right: 12px; border: 2px solid var(--secondary);
            cursor: pointer; transition: transform 0.2s; overflow: hidden; object-fit: cover;
        }
        .student-avatar:hover { transform: scale(1.1); box-shadow: 0 0 8px rgba(0,0,0,0.2); }
        .student-avatar img { width: 100%; height: 100%; object-fit: cover; }
        
        .uid-badge { background: #fff5f5; color: var(--primary); font-family: 'Courier New', monospace; font-weight: 700; padding: 5px 10px; border-radius: 6px; }

        /* Scanner */
        .scan-zone {
            background: #f8fafc; border: 2px dashed #cbd5e1; border-radius: 16px;
            padding: 40px 20px; text-align: center; cursor: pointer; transition: all 0.3s;
            position: relative; overflow: hidden;
        }
        .scan-zone.active { background: #fff5f5; border-color: var(--primary); box-shadow: 0 0 0 4px rgba(181, 26, 0, 0.1); }
        .scan-zone .icon { font-size: 3rem; color: #94a3b8; transition: all 0.3s; }
        .scan-zone.active .icon { color: var(--primary); transform: scale(1.1); }
        
        @keyframes pulse-red {
            0% { box-shadow: 0 0 0 0 rgba(181, 26, 0, 0.4); }
            70% { box-shadow: 0 0 0 10px rgba(181, 26, 0, 0); }
            100% { box-shadow: 0 0 0 0 rgba(181, 26, 0, 0); }
        }
        
        @keyframes pulse-blue {
            0% { box-shadow: 0 0 0 0 rgba(2, 132, 199, 0.4); }
            70% { box-shadow: 0 0 0 10px rgba(2, 132, 199, 0); }
            100% { box-shadow: 0 0 0 0 rgba(2, 132, 199, 0); }
        }
        
        .scan-zone.active { animation: pulse-red 2s infinite; }
        .scan-zone.active-blue { background: #f0f9ff; border-color: #0284c7; animation: pulse-blue 2s infinite; }
        .scan-zone.active-blue .icon { color: #0284c7; transform: scale(1.1); }
        
        #rfid_input { position: absolute; opacity: 0; top: 0; left: 0; height: 100%; width: 100%; cursor: pointer; }

        /* WIDER Search Bar Styles */
        .select2-container { width: 100% !important; display: block; }
        .select2-container .select2-selection--single {
            height: 52px !important; /* Taller */
            display: flex !important;
            align-items: center !important;
            border-radius: 12px !important;
            border: 1px solid #e2e8f0 !important;
            padding-left: 10px;
        }
        .select2-selection__rendered { font-size: 1rem !important; font-weight: 600; color: #334155 !important; }
        .select2-selection__arrow { height: 50px !important; right: 10px !important; }

        /* DataTables */
        .dataTables_filter input { border-radius: 8px; border: 1px solid #e2e8f0; padding: 6px 12px; }
        .page-item.active .page-link { background-color: var(--primary); border-color: var(--primary); }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'sidebar.php'; ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top shadow-sm">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                <div>
                    <h5 class="m-0 fw-bold text-dark">RFID Management</h5>
                    <small class="text-muted">Assignments & Cards</small>
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block">
                        <div class="fw-bold text-dark small"><?php echo htmlspecialchars($teacher_name); ?></div>
                        <div class="text-muted" style="font-size:0.7rem;"><?php echo ucfirst($role); ?></div>
                    </div>
                    <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 42px; height: 42px; background-color: var(--primary) !important;">
                        <?php echo strtoupper(substr($teacher_name, 0, 1)); ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <?php 
            $chk = $conn->query("SHOW COLUMNS FROM students LIKE 'rfid_uid'");
            if($chk->num_rows == 0): 
            ?>
                <div class="alert alert-danger shadow-sm border-0 rounded-4 mb-4">
                    <h6 class="fw-bold mb-1">Database Update Required</h6>
                    <p class="mb-0 small">Missing 'rfid_uid' column in 'students' table.</p>
                </div>
            <?php endif; ?>

            <div class="row g-3 mb-4">
                <div class="col-md-6 col-lg-3">
                    <div class="stat-card p-3 d-flex align-items-center gap-3 h-100">
                        <div class="icon-box bg-danger bg-opacity-10 text-danger">
                            <i class="fas fa-id-card"></i>
                        </div>
                        <div>
                            <h3 class="fw-bold mb-0 text-dark"><?php echo $total_assigned; ?></h3>
                            <div class="text-muted small fw-bold text-uppercase">Assigned</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-3">
                    <div class="stat-card p-3 d-flex align-items-center gap-3 h-100">
                        <div class="icon-box bg-warning bg-opacity-10 text-warning">
                            <i class="fas fa-user-clock"></i>
                        </div>
                        <div>
                            <h3 class="fw-bold mb-0 text-dark"><?php echo $pending_assignment; ?></h3>
                            <div class="text-muted small fw-bold text-uppercase">Pending</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-3">
                     <button class="btn btn-zppsu-add w-100 h-100 d-flex align-items-center justify-content-center gap-2" 
                             data-bs-toggle="modal" data-bs-target="#rfidModal" onclick="prepareModal('add')">
                        <i class="fas fa-plus-circle fa-lg text-warning"></i>
                        <span class="fs-6">Assign Card</span>
                    </button>
                </div>
                <div class="col-md-6 col-lg-3" id="nfcToolBtnContainer">
                     <button class="btn btn-nfc-tool w-100 h-100 d-flex align-items-center justify-content-center gap-2" 
                             data-bs-toggle="modal" data-bs-target="#nfcWriterModal">
                        <i class="fas fa-mobile-alt fa-lg text-white"></i>
                        <span class="fs-6">NFC Writer</span>
                    </button>
                </div>
            </div>

            <div class="main-card">
                <div class="table-responsive">
                    <table id="rfidTable" class="table table-hover w-100">
                        <thead>
                            <tr>
                                <th>Student Profile</th>
                                <th>Year & Section</th>
                                <th>Assigned RFID</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($assigned_students->num_rows > 0): ?>
                                <?php while($row = $assigned_students->fetch_assoc()): 
                                    $pic_url = !empty($row['profile_pic']) ? $row['profile_pic'] : null;
                                    $initials = strtoupper(substr($row['full_name'], 0, 2));
                                    
                                    // JSON Data for Modal
                                    $student_data = json_encode([
                                        'name' => $row['full_name'],
                                        'id' => $row['school_id'],
                                        'email' => $row['email'],
                                        'gender' => $row['gender'],
                                        'status' => $row['status'],
                                        'year' => $row['year_name'],
                                        'section' => $row['section_name'],
                                        'rfid' => $row['rfid_uid'],
                                        'pic' => $pic_url,
                                        'initials' => $initials
                                    ]);
                                ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="student-avatar shadow-sm" onclick='viewStudent(<?php echo htmlspecialchars($student_data, ENT_QUOTES, 'UTF-8'); ?>)'>
                                                    <?php if($pic_url): ?>
                                                        <img src="<?php echo htmlspecialchars($pic_url); ?>" alt="Img">
                                                    <?php else: ?>
                                                        <?php echo $initials; ?>
                                                    <?php endif; ?>
                                                </div>
                                                <div>
                                                    <div class="fw-bold text-dark"><?php echo htmlspecialchars($row['full_name']); ?></div>
                                                    <div class="small text-muted"><?php echo htmlspecialchars($row['school_id']); ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge bg-light text-dark border">
                                                <?php echo htmlspecialchars($row['year_name']); ?>
                                            </span>
                                            <span class="text-muted small mx-1">•</span>
                                            <span class="fw-bold text-secondary"><?php echo htmlspecialchars($row['section_name']); ?></span>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <i class="fas fa-rss text-danger small"></i>
                                                <span class="uid-badge"><?php echo htmlspecialchars($row['rfid_uid']); ?></span>
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <div class="btn-group shadow-sm rounded-3" role="group">
                                                <button class="btn btn-sm btn-light border" 
                                                        onclick='prepareModal("edit", <?php echo json_encode($row); ?>)'
                                                        data-bs-toggle="modal" data-bs-target="#rfidModal"
                                                        title="Edit">
                                                    <i class="fas fa-pen text-primary"></i>
                                                </button>
                                                <button class="btn btn-sm btn-light border" 
                                                        onclick="confirmDelete(<?php echo $row['id']; ?>, '<?php echo addslashes($row['full_name']); ?>')"
                                                        title="Delete">
                                                    <i class="fas fa-trash-alt text-danger"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>

<div class="modal fade" id="rfidModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" style="color: var(--primary);" id="modalTitle">Register Card</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <form method="POST" id="rfidForm">
                    <input type="hidden" name="action" value="save_rfid">
                    
                    <div id="filterSection" class="bg-light p-3 rounded-3 mb-3 border">
                        <div class="d-flex justify-content-between mb-2">
                            <span class="small fw-bold text-muted">FILTER LIST</span>
                        </div>
                        <div class="row g-2">
                            <div class="col-6">
                                <select id="year_select" class="form-select form-select-sm shadow-none">
                                    <option value="">All Years</option>
                                    <?php while($y = $years->fetch_assoc()): ?>
                                        <option value="<?php echo $y['id']; ?>"><?php echo htmlspecialchars($y['year_name']); ?></option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <select id="section_select" class="form-select form-select-sm shadow-none">
                                    <option value="">All Sections</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label text-muted small fw-bold">SELECT STUDENT</label>
                        <select name="student_id" id="student_select" class="form-select" required>
                            <option value="">Loading...</option>
                        </select>
                    </div>

                    <div id="currentUidSection" class="mb-3 p-3 bg-light rounded border text-center" style="display:none;">
                        <label class="small text-muted fw-bold d-block mb-1">CURRENTLY REGISTERED CARD</label>
                        <div class="fw-bold fs-4 text-dark" id="currentUidDisplay">--</div>
                        <small class="text-danger"><i class="fas fa-arrow-down me-1"></i> Tap new card below to replace</small>
                    </div>

                    <div class="scan-zone" id="scanBox">
                        <i class="fas fa-wifi scan-icon"></i>
                        <h5 class="fw-bold text-dark mb-1">Tap Card Here</h5>
                        <p class="text-muted small mb-0" id="scanStatus">Click area to activate USB scanner</p>
                        <input type="text" name="rfid_uid" id="rfid_input" autocomplete="off" required onkeydown="if(event.key === 'Enter') event.preventDefault();">
                    </div>
                    
                    <div id="nfcReadContainer" class="text-center mt-3">
                        <button type="button" class="btn btn-outline-danger fw-bold rounded-pill shadow-sm btn-sm px-4" onclick="readMobileNFC()">
                            <i class="fas fa-mobile-alt me-2"></i>Use Phone to Read Card UID
                        </button>
                    </div>

                    <div id="uidDisplayArea" class="mt-3 text-center" style="display:none;">
                        <div class="d-inline-flex align-items-center gap-2 bg-success bg-opacity-10 text-success px-3 py-2 rounded-pill fw-bold">
                            <i class="fas fa-check-circle"></i>
                            New Scan: <span id="displayUID"></span>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer border-0 pt-0 pb-4 px-4">
                <button type="button" class="btn btn-light fw-bold" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary fw-bold px-4 shadow-sm" style="background-color: var(--primary); border:none;" onclick="$('#rfidForm').submit()">Save Assignment</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="nfcWriterModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
            <div class="modal-header bg-light border-0 pb-3">
                <h5 class="modal-title fw-bold" style="color: #0369a1;"><i class="fas fa-pen-nib me-2"></i>NFC Tag Writer Tool</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-info border-0 rounded-3 mb-4 small">
                    <i class="fas fa-info-circle me-1"></i> Use this tool to write custom records (Text or URL) to your NTAG215 cards, similar to mobile NFC apps.
                </div>

                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">RECORD TYPE</label>
                    <select id="nfcRecordType" class="form-select border-2">
                        <option value="text">Plain Text</option>
                        <option value="url">URL / Website Link</option>
                    </select>
                </div>

                <div class="mb-4">
                    <label class="form-label text-muted small fw-bold">DATA TO WRITE</label>
                    <textarea id="nfcDataPayload" class="form-control border-2" rows="3" placeholder="Enter text or https://..."></textarea>
                </div>

                <div class="scan-zone" id="nfcWriteZone" onclick="writeToNFC()">
                    <i class="fas fa-mobile-alt scan-icon" style="font-size: 2.5rem;"></i>
                    <h6 class="fw-bold text-dark mt-2 mb-1">Click here to start writing</h6>
                    <p class="text-muted small mb-0" id="nfcWriteStatus">Awaiting command...</p>
                </div>
            </div>
            <div class="modal-footer border-0 bg-light p-3">
                <button type="button" class="btn btn-secondary w-100 rounded-pill fw-bold" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="viewStudentModal" tabindex="-1" aria-labelledby="viewStudentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header bg-primary text-white border-0 px-4 py-3">
                <h6 class="modal-title fw-bold" id="viewStudentModalLabel"><i class="fas fa-id-card me-2"></i>Student Profile</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            
            <div class="modal-body p-0">
                <div class="bg-light p-4 text-center border-bottom">
                    <div class="position-relative d-inline-block mb-3">
                        <div id="modalAvatarContainer" class="rounded-circle border border-4 border-white shadow-sm d-flex align-items-center justify-content-center bg-white" style="width: 100px; height: 100px; overflow: hidden; font-size: 2.5rem; color: var(--primary); font-weight: bold;">
                            </div>
                        <span id="modalStatusBadge" class="position-absolute bottom-0 end-0 p-2 border border-2 border-white rounded-circle bg-success"></span>
                    </div>
                    <h5 class="fw-bold text-dark mb-1" id="modalStudentName"></h5>
                    <p class="text-muted small mb-0 font-monospace" id="modalStudentId"></p>
                </div>

                <div class="p-4">
                    <div class="row g-3">
                        <div class="col-12">
                            <div class="p-3 rounded-3 border bg-white shadow-sm mb-2">
                                <div class="d-flex align-items-center">
                                    <i class="fas fa-envelope text-muted me-3" style="width:20px; text-align:center;"></i>
                                    <div>
                                        <small class="text-muted d-block text-xs">Email Address</small>
                                        <span class="fw-semibold text-dark text-break" id="modalStudentEmail"></span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-6">
                            <div class="p-3 rounded-3 border bg-white shadow-sm h-100">
                                <div class="d-flex align-items-center mb-2">
                                    <div class="bg-primary bg-opacity-10 text-primary p-2 rounded-2 me-3">
                                        <i class="fas fa-graduation-cap"></i>
                                    </div>
                                    <div>
                                        <small class="text-muted d-block text-xs">Year</small>
                                        <span class="fw-bold text-dark" id="modalStudentYear"></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="p-3 rounded-3 border bg-white shadow-sm h-100">
                                <div class="d-flex align-items-center mb-2">
                                    <div class="bg-primary bg-opacity-10 text-primary p-2 rounded-2 me-3">
                                        <i class="fas fa-chalkboard"></i>
                                    </div>
                                    <div>
                                        <small class="text-muted d-block text-xs">Section</small>
                                        <span class="fw-bold text-dark" id="modalStudentSection"></span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                             <div class="p-3 rounded-3 border bg-white shadow-sm mb-2">
                                <div class="d-flex align-items-center">
                                    <i class="fas fa-wifi text-danger me-3" style="width:20px; text-align:center;"></i>
                                    <div>
                                        <small class="text-muted d-block text-xs">Assigned RFID</small>
                                        <span class="fw-bold text-dark font-monospace" id="modalStudentRFID"></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="modal-footer border-0 bg-light p-3">
                <button type="button" class="btn btn-secondary w-100 rounded-pill" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<form id="deleteForm" method="POST" style="display:none;">
    <input type="hidden" name="action" value="delete_rfid">
    <input type="hidden" name="student_id" id="delete_student_id">
</form>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    document.getElementById("menu-toggle").onclick = function(e) {
        e.preventDefault();
        document.getElementById("wrapper").classList.toggle("toggled");
    };

    <?php if (!empty($_SESSION['flash_msg'])): ?>
        Swal.fire({
            icon: '<?php echo $_SESSION['flash_type']; ?>',
            title: '<?php echo ucfirst($_SESSION['flash_type']); ?>',
            html: '<?php echo addslashes($_SESSION['flash_msg']); ?>',
            confirmButtonColor: '#b51a00'
        });
        <?php unset($_SESSION['flash_msg'], $_SESSION['flash_type']); ?>
    <?php endif; ?>

    $(document).ready(function() {
        $('#rfidTable').DataTable({
            language: { searchPlaceholder: "Search student or ID...", search: "" },
            pageLength: 10,
            ordering: true,
            columnDefs: [{ orderable: false, targets: 3 }]
        });

        $('#student_select').select2({
            theme: 'bootstrap-5',
            dropdownParent: $('#rfidModal'),
            width: '100%',
            placeholder: "Search student name...",
            allowClear: true
        });

        $.getJSON('register_rfid.php?action=get_sections', function(data) {
            let opts = '<option value="">All Sections</option>';
            data.forEach(sec => { opts += `<option value="${sec.id}">${sec.section_name}</option>`; });
            $('#section_select').html(opts);
        });

        $('#year_select, #section_select').change(loadStudents);
        loadStudents(); 

        // --- USB SCANNER LOGIC FOR ASSIGNMENT ---
        const rfidInput = document.getElementById('rfid_input');
        const scanBox = document.getElementById('scanBox');
        const scanStatus = document.getElementById('scanStatus');
        const uidArea = document.getElementById('uidDisplayArea');
        const uidDisp = document.getElementById('displayUID');

        rfidInput.addEventListener('focus', () => {
            scanBox.classList.add('active');
            scanStatus.innerText = "Scanner Ready. Tap Card.";
        });

        rfidInput.addEventListener('blur', () => {
            if(rfidInput.value === '') {
                scanBox.classList.remove('active');
                scanStatus.innerText = "Click area to activate USB scanner";
            }
        });

        rfidInput.addEventListener('input', function() {
            let uid = this.value.trim();
            if(uid.length > 0) {
                uidDisp.textContent = uid;
                uidArea.style.display = 'block';

                $.ajax({
                    url: 'register_rfid.php',
                    type: 'POST',
                    data: { action: 'check_duplicate', rfid_uid: uid, current_student_id: window.editingStudentId },
                    success: function(response) {
                        if (response.status === 'duplicate') {
                            Swal.fire({
                                icon: 'error', title: 'Duplicate Card!', html: response.message,
                                confirmButtonColor: '#b51a00', confirmButtonText: 'Try Another Card',
                                allowOutsideClick: false, allowEscapeKey: false
                            }).then((result) => {
                                if (result.isConfirmed) {
                                    rfidInput.value = ''; 
                                    uidArea.style.display = 'none';
                                    rfidInput.focus();
                                }
                            });
                        }
                    }
                });
            } else {
                uidArea.style.display = 'none';
            }
        });

        $('#rfidModal').on('shown.bs.modal', function () { rfidInput.focus(); });
    });

    function loadStudents() {
        let y = $('#year_select').val();
        let s = $('#section_select').val();
        $('#student_select').empty().append('<option value="">Loading...</option>');

        $.ajax({
            url: 'register_rfid.php',
            data: { action: 'get_students', year_id: y, section_id: s },
            dataType: 'json',
            success: function(data) {
                let opts = '<option value="">-- Select Student --</option>';
                data.forEach(stu => {
                    let sel = (stu.id == window.editingStudentId) ? 'selected' : '';
                    opts += `<option value="${stu.id}" ${sel}>${stu.text}</option>`;
                });
                $('#student_select').html(opts).trigger('change');
            }
        });
    }

    window.editingStudentId = null;

    function prepareModal(mode, data = null) {
        const title = document.getElementById('modalTitle');
        const rfidInput = document.getElementById('rfid_input');
        const uidArea = document.getElementById('uidDisplayArea');
        const currentUidSection = document.getElementById('currentUidSection');
        const currentUidDisplay = document.getElementById('currentUidDisplay');
        const filterSec = document.getElementById('filterSection');
        
        $('#rfidForm')[0].reset();
        $('#student_select').val('').trigger('change');
        uidArea.style.display = 'none';
        currentUidSection.style.display = 'none';
        window.editingStudentId = null;

        if (mode === 'edit' && data) {
            title.innerHTML = '<i class="fas fa-edit me-2"></i>Edit RFID Assignment';
            window.editingStudentId = data.id;
            loadStudents(); 
            rfidInput.value = ''; 
            currentUidDisplay.textContent = data.rfid_uid;
            currentUidSection.style.display = 'block';
            filterSec.style.display = 'none'; 
        } else {
            title.innerHTML = '<i class="fas fa-plus-circle me-2"></i>Assign New Card';
            filterSec.style.display = 'block';
            loadStudents();
        }
    }

    function viewStudent(data) {
        document.getElementById('modalStudentName').textContent = data.name;
        document.getElementById('modalStudentId').textContent = data.id;
        document.getElementById('modalStudentEmail').textContent = data.email || 'N/A';
        document.getElementById('modalStudentYear').textContent = data.year || 'N/A';
        document.getElementById('modalStudentSection').textContent = data.section || 'N/A';
        document.getElementById('modalStudentRFID').textContent = data.rfid || 'Not Assigned';
        
        const avatarContainer = document.getElementById('modalAvatarContainer');
        avatarContainer.innerHTML = ''; 
        if (data.pic) {
            const img = document.createElement('img'); img.src = data.pic;
            img.style.width = '100%'; img.style.height = '100%'; img.style.objectFit = 'cover';
            img.onerror = function() { avatarContainer.innerHTML = data.initials; };
            avatarContainer.appendChild(img);
        } else {
            avatarContainer.innerText = data.initials;
        }

        document.getElementById('modalStatusBadge').className = data.status === 'active' 
            ? 'position-absolute bottom-0 end-0 p-2 border border-2 border-white rounded-circle bg-success' 
            : 'position-absolute bottom-0 end-0 p-2 border border-2 border-white rounded-circle bg-secondary';

        new bootstrap.Modal(document.getElementById('viewStudentModal')).show();
    }

    function confirmDelete(id, name) {
        Swal.fire({
            title: 'Unlink Card?', html: `Remove RFID access for <b>${name}</b>?`, icon: 'warning',
            showCancelButton: true, confirmButtonColor: '#b51a00', cancelButtonColor: '#94a3b8', confirmButtonText: 'Yes, Unlink'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('delete_student_id').value = id;
                document.getElementById('deleteForm').submit();
            }
        });
    }

    // ==========================================
    // WEB NFC API LOGIC
    // ==========================================

    // Helper to check if NFC is allowed
    function checkNfcSupport() {
        if (!('NDEFReader' in window)) {
            Swal.fire({
                icon: 'error', 
                title: 'NFC Not Supported', 
                html: 'Your browser or device does not support Web NFC.<br><br><b>Requirements:</b><br>1. Android Device<br>2. Google Chrome<br>3. Secure HTTPS connection', 
                confirmButtonColor: '#b51a00'
            });
            return false;
        }
        return true;
    }

    // 1. Mobile Read (For Assignment Modal)
    async function readMobileNFC() {
        if (!checkNfcSupport()) return; // Stop if not supported

        try {
            const ndef = new NDEFReader();
            await ndef.scan();
            const scanBox = document.getElementById('scanBox');
            const scanStatus = document.getElementById('scanStatus');
            
            scanBox.classList.add('active');
            scanStatus.innerHTML = "<span class='text-danger fw-bold'>Scanning via Phone... Tap card to back of phone.</span>";
            
            ndef.onreadingerror = () => { Swal.fire('Read Error', 'Cannot read NFC tag.', 'error'); };
            ndef.onreading = event => {
                const serialNumber = event.serialNumber.replace(/:/g, '').toUpperCase();
                const rfidInput = document.getElementById('rfid_input');
                rfidInput.value = serialNumber;
                
                scanBox.classList.remove('active');
                scanStatus.innerText = "Click area to activate USB scanner";
                rfidInput.dispatchEvent(new Event('input', { bubbles: true })); // Trigger dup check
                
                Swal.fire({icon: 'success', title: 'Card Detected', text: 'UID: ' + serialNumber, timer: 1500, showConfirmButton: false});
            };
        } catch (error) {
            Swal.fire('NFC Failed', 'Ensure you are using HTTPS and a compatible browser. Error: ' + error, 'error');
        }
    }

    // 2. Mobile Write (Standalone Writer Tool)
    async function writeToNFC() {
        if (!checkNfcSupport()) return; // Stop if not supported

        const payload = document.getElementById('nfcDataPayload').value.trim();
        const recType = document.getElementById('nfcRecordType').value;
        const writeZone = document.getElementById('nfcWriteZone');
        const statusText = document.getElementById('nfcWriteStatus');

        if (!payload) {
            Swal.fire({icon: 'warning', title: 'Empty Data', text: 'Please enter some data to write to the tag.', confirmButtonColor: '#0369a1'});
            return;
        }

        try {
            const ndef = new NDEFReader();
            writeZone.classList.add('active-blue');
            statusText.innerHTML = "<span class='text-primary fw-bold'>Ready to Write! Tap card to the back of your phone now.</span>";

            await ndef.write({
                records: [{ recordType: recType, data: payload }]
            });

            Swal.fire({icon: 'success', title: 'Success', text: 'Data written to tag successfully!', confirmButtonColor: '#0369a1'});
            writeZone.classList.remove('active-blue');
            statusText.innerText = "Click here to start writing";
            document.getElementById('nfcDataPayload').value = ''; // clear input

        } catch (error) {
            writeZone.classList.remove('active-blue');
            statusText.innerText = "Write failed or cancelled.";
            Swal.fire({icon: 'error', title: 'Write Failed', text: error.toString(), confirmButtonColor: '#0369a1'});
        }
    }
</script>

</body>
</html>