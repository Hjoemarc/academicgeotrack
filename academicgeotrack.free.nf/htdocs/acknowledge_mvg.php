<?php
// acknowledge_mvg.php
session_start();
require_once 'connection_db.php';

// --- 1. AUTHENTICATION & STUDENT CHECK ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// --- GET STUDENT DETAILS & PROFILE PIC ---
$stmt = $conn->prepare("
    SELECT s.id, s.full_name, u.profile_pic 
    FROM students s 
    JOIN users u ON s.user_id = u.id 
    WHERE s.user_id = ?
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();

if (!$student) {
    die("Student record not found.");
}

$student_pk = $student['id'];
$student_name = $student['full_name'];
$profile_pic = $student['profile_pic'];

// --- FETCH ENROLLED TEACHERS FOR DROPDOWN ---
// We only want teachers linked to subjects this student is enrolled in
$teachers_list = [];
$teach_stmt = $conn->prepare("
    SELECT DISTINCT u.id, u.full_name 
    FROM enrollments e 
    JOIN subjects sub ON e.subject_id = sub.id 
    JOIN users u ON sub.teacher_id = u.id 
    WHERE e.student_id = ?
    ORDER BY u.full_name ASC
");
$teach_stmt->bind_param("i", $student_pk);
$teach_stmt->execute();
$teach_res = $teach_stmt->get_result();
while ($row = $teach_res->fetch_assoc()) {
    $teachers_list[] = $row;
}

// --- 2. HANDLE ACKNOWLEDGMENT (POST) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_submission'])) {
    $type = 'mission_vision';
    $teacher_id = !empty($_POST['teacher_id']) ? $_POST['teacher_id'] : null;
    
    // Check duplication (Global check: Student can only ack once per type)
    $check = $conn->prepare("SELECT id FROM student_acknowledgments WHERE student_id = ? AND acknowledgment_type = ?");
    $check->bind_param("is", $student_pk, $type);
    $check->execute();
    
    if ($check->get_result()->num_rows == 0) {
        // Insert with teacher_id
        $ins = $conn->prepare("INSERT INTO student_acknowledgments (student_id, acknowledgment_type, teacher_id, acknowledged_at, status) VALUES (?, ?, ?, NOW(), 'Confirmed')");
        $ins->bind_param("isi", $student_pk, $type, $teacher_id);
        
        if ($ins->execute()) {
            $_SESSION['swal_type'] = 'success';
            $_SESSION['swal_msg'] = "Thank you! Your acknowledgment has been recorded.";
        } else {
            $_SESSION['swal_type'] = 'error';
            $_SESSION['swal_msg'] = "System Error: " . $conn->error;
        }
    } else {
        // Already exists
        $_SESSION['swal_type'] = 'info';
        $_SESSION['swal_msg'] = "You have already acknowledged this.";
    }
    
    header("Location: acknowledge_mvg.php");
    exit;
}

// --- 3. CHECK STATUS ---
$is_acknowledged = false;
$date_acknowledged = '';
$ack_teacher_name = '';

$check_status = $conn->prepare("
    SELECT sa.acknowledged_at, u.full_name as teacher_name
    FROM student_acknowledgments sa
    LEFT JOIN users u ON sa.teacher_id = u.id
    WHERE sa.student_id = ? AND sa.acknowledgment_type = 'mission_vision'
");
$check_status->bind_param("i", $student_pk);
$check_status->execute();
$res_status = $check_status->get_result();

if ($row_status = $res_status->fetch_assoc()) {
    $is_acknowledged = true;
    $date_acknowledged = date('F d, Y h:i A', strtotime($row_status['acknowledged_at']));
    $ack_teacher_name = $row_status['teacher_name'];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mission, Vision, Goals & Objectives | ZPPSU</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <style>
        :root { --primary-color: #b51a00; --secondary-color: #ebb800; --bg-page: #f1f5f9; --text-main: #1e293b; }
        body { background-color: var(--bg-page); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); }
        
        #wrapper { display: flex; width: 100%; overflow-x: hidden; }
        
        /* --- SIDEBAR & OVERLAY STYLES --- */
        #sidebar-wrapper { z-index: 1050 !important; }
        
        #sidebar-overlay { 
            display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100vh; 
            background: rgba(0,0,0,0.4); z-index: 1030; backdrop-filter: blur(2px);
        }
        #sidebar-overlay.active { display: block; }

        /* --- FIXED NAVBAR STYLES --- */
        .navbar-fixed {
            position: fixed; top: 0; right: 0;
            left: 280px; z-index: 1020; transition: left 0.3s;
        }

        /* --- CONTENT WRAPPER --- */
        #page-content-wrapper { 
            width: 100%; min-height: 100vh; 
            margin-left: 280px; 
            padding-top: 90px; transition: margin 0.3s; 
        }

        @media (max-width: 992px) { 
            #page-content-wrapper { margin-left: 0; } 
            .navbar-fixed { left: 0; }
        }
        
        /* Content Styling */
        .content-card { border: none; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); background: white; overflow: hidden; }
        .header-gradient { background: linear-gradient(135deg, var(--primary-color) 0%, #8a1300 100%); padding: 3rem 2rem; color: white; text-align: center; position: relative; }
        .header-gradient::after { content: ''; position: absolute; bottom: 0; left: 0; right: 0; height: 40px; background: white; border-radius: 50% 50% 0 0 / 100% 100% 0 0; transform: translateY(50%); }
        
        .mvg-title { color: var(--primary-color); font-weight: 800; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 0.5rem; border-bottom: 3px solid var(--secondary-color); display: inline-block; }
        .mvg-text { font-size: 1.1rem; line-height: 1.8; color: #475569; max-width: 800px; margin: 0 auto; text-align: center; }
        .ack-badge { background: #dcfce7; color: #166534; padding: 0.75rem 1.5rem; border-radius: 50px; font-weight: 700; display: inline-flex; align-items: center; gap: 0.5rem; }
        
        .objectives-list { text-align: left; max-width: 800px; margin: 0 auto; padding-left: 1.5rem; color: #475569; }
        .objectives-list li { margin-bottom: 0.5rem; }

        .nav-profile-img { width: 40px; height: 40px; object-fit: cover; border-radius: 50%; border: 2px solid #e2e8f0; }
        .nav-profile-placeholder { width: 40px; height: 40px; border-radius: 50%; background-color: #f8fafc; border: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: center; color: var(--primary-color); font-weight: 700; }
        
        .form-select-lg { border-radius: 12px; border: 2px solid #e2e8f0; font-size: 1rem; }
        .form-select-lg:focus { border-color: var(--primary-color); box-shadow: 0 0 0 4px rgba(181, 26, 0, 0.1); }
    </style>
</head>
<body>

<div id="sidebar-overlay"></div>

<div class="d-flex" id="wrapper">
    
    <?php include 'student_sidebar.php'; ?>

    <div id="page-content-wrapper">
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 navbar-fixed shadow-sm">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 text-primary" id="menu-toggle">
                    <i class="fas fa-bars fa-lg"></i>
                </button>
                <div>
                    <h5 class="m-0 fw-bold text-dark">Institution Overview</h5>
                    <small class="text-muted">Mission, Vision, Goals & Objectives</small>
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold text-dark"><?php echo htmlspecialchars($student_name); ?></div>
                        <small class="text-secondary">Student</small>
                    </div>
                    
                    <div>
                        <?php if (!empty($profile_pic)): ?>
                            <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="nav-profile-img">
                        <?php else: ?>
                            <div class="nav-profile-placeholder">
                                <?php echo substr($student_name, 0, 1); ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4">
            <div class="row justify-content-center">
                <div class="col-lg-10">
                    <div class="content-card mb-4">
                        <div class="header-gradient">
                            <img src="https://upload.wikimedia.org/wikipedia/commons/thumb/e/e0/Zamboanga_Peninsula_Polytechnic_State_University_logo.png/600px-Zamboanga_Peninsula_Polytechnic_State_University_logo.png" 
                                 alt="ZPPSU Logo" 
                                 style="width: 100px; height: auto; margin-bottom: 1rem; filter: drop-shadow(0 4px 6px rgba(0,0,0,0.2));"
                                 onerror="this.onerror=null; this.src='https://via.placeholder.com/100x100?text=ZPPSU';">
                            
                            <h2 class="fw-bold mb-1">ZPPSU Mandate</h2>
                            <p class="opacity-75 mb-0">Zamboanga Peninsula Polytechnic State University</p>
                        </div>
                        
                        <div class="card-body pt-5 pb-5">
                            <div class="p-3 text-center">
                                <h4 class="mvg-title">Mission</h4>
                                <p class="mvg-text">"Produce globally competent human capital and research innovations for quality lives."</p>
                            </div>
                            <hr class="w-50 mx-auto opacity-25 my-4">
                            
                            <div class="p-3 text-center">
                                <h4 class="mvg-title">Vision</h4>
                                <p class="mvg-text">"A world-class Polytechnic University in 2030."</p>
                            </div>
                            <hr class="w-50 mx-auto opacity-25 my-4">
                            
                            <div class="p-3 text-center">
                                <h4 class="mvg-title">Institutional Goal</h4>
                                <p class="mvg-text">"Develop and sustain the cultures of innovation, collaboration, responsiveness, and excellence."</p>
                            </div>
                            <hr class="w-50 mx-auto opacity-25 my-4">

                            <div class="p-3">
                                <div class="text-center">
                                    <h4 class="mvg-title">Objectives</h4>
                                </div>
                                <ul class="objectives-list mt-3">
                                    <li>Pursue active engagements in research and developments for new products and technologies.</li>
                                    <li>Create new technologies for utilization by industries, for economic productivity and transformation of lives and communities.</li>
                                    <li>Establish a strong network of private-public – industry – academe partnerships.</li>
                                    <li>Develop and strengthen digital and micro-credential education.</li>
                                    <li>Develop highly engaged employees and students with Gender-lens perspective responsive to the changing needs of time.</li>
                                    <li>Embrace future-proof education for globally-competent professionals.</li>
                                    <li>Deliver industry-prescribed and job-market attuned academic programs.</li>
                                    <li>Integrate resiliency and sustainability into the curricular programs and organizational operations.</li>
                                </ul>
                            </div>
                            <hr class="w-50 mx-auto opacity-25 my-4">
                            
                            <div class="p-3 text-center">
                                <h4 class="mvg-title">Core Values</h4>
                                <div class="d-flex flex-wrap justify-content-center gap-3 mt-3">
                                    <span class="badge bg-light text-dark border p-3 rounded-pill fs-6"><i class="fas fa-star text-warning me-2"></i>Excellence</span>
                                    <span class="badge bg-light text-dark border p-3 rounded-pill fs-6"><i class="fas fa-hand-holding-heart text-danger me-2"></i>Service</span>
                                    <span class="badge bg-light text-dark border p-3 rounded-pill fs-6"><i class="fas fa-balance-scale text-primary me-2"></i>Accountability</span>
                                    <span class="badge bg-light text-dark border p-3 rounded-pill fs-6"><i class="fas fa-users text-success me-2"></i>Unity</span>
                                </div>
                            </div>
                        </div>
                        
                        <div class="card-footer bg-light border-0 p-4 text-center">
                            <?php if ($is_acknowledged): ?>
                                <div class="py-2">
                                    <div class="ack-badge mb-2"><i class="fas fa-check-circle fa-lg"></i> Acknowledged</div>
                                    <div class="small text-muted">You confirmed reading this on <b><?php echo $date_acknowledged; ?></b></div>
                                    <?php if ($ack_teacher_name): ?>
                                        <div class="small text-muted mt-1">Noted for: <b><?php echo htmlspecialchars($ack_teacher_name); ?></b></div>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <form method="POST" id="ackForm">
                                    <input type="hidden" name="confirm_submission" value="1">
                                    
                                    <div class="mb-4" style="max-width: 400px; margin: 0 auto;">
                                        <label class="form-label fw-bold text-secondary small">SELECT INSTRUCTOR TO NOTIFY:</label>
                                        <select name="teacher_id" class="form-select form-select-lg" required>
                                            <option value="" disabled selected>-- Choose Instructor --</option>
                                            <?php foreach ($teachers_list as $teacher): ?>
                                                <option value="<?php echo $teacher['id']; ?>">
                                                    <?php echo htmlspecialchars($teacher['full_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="form-text small">Select the instructor requiring this acknowledgment.</div>
                                    </div>

                                    <div class="form-check d-inline-block text-start mb-3 bg-white p-3 rounded border">
                                        <input class="form-check-input" type="checkbox" id="confirmRead" style="cursor: pointer;">
                                        <label class="form-check-label user-select-none" for="confirmRead" style="cursor: pointer;">
                                            I have read and understood the Mission, Vision, Goals, and Objectives of ZPPSU.
                                        </label>
                                    </div>
                                    <br>
                                    <button type="submit" id="btnAcknowledge" class="btn btn-primary fw-bold px-5 py-3 rounded-pill" disabled>
                                        <i class="fas fa-thumbs-up me-2"></i> I Acknowledge
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // --- SIDEBAR TOGGLE ---
    const menuToggle = document.getElementById("menu-toggle");
    const sidebarDiv = document.getElementById("sidebar-wrapper");
    const overlayDiv = document.getElementById("sidebar-overlay");

    if (menuToggle && sidebarDiv && overlayDiv) {
        menuToggle.addEventListener('click', function(e) {
            e.preventDefault(); e.stopPropagation();
            sidebarDiv.classList.add("active");
            overlayDiv.classList.add("active");
        });
        overlayDiv.addEventListener('click', function() {
            sidebarDiv.classList.remove("active");
            overlayDiv.classList.remove("active");
        });
    }

    // --- ACKNOWLEDGMENT FORM ---
    const checkbox = document.getElementById('confirmRead');
    const btn = document.getElementById('btnAcknowledge');
    const form = document.getElementById('ackForm');
    
    if(checkbox && btn && form) {
        checkbox.addEventListener('change', function() {
            btn.disabled = !this.checked;
            if(this.checked) btn.classList.add('shadow-lg');
            else btn.classList.remove('shadow-lg');
        });

        form.addEventListener('submit', function(e) {
            e.preventDefault();
            Swal.fire({
                title: 'Confirm Acknowledgment',
                text: "By clicking confirm, you agree that you have read and understood the institution's mandates.",
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#b51a00',
                confirmButtonText: 'Yes, Confirm',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) form.submit();
            });
        });
    }

    // --- SWEETALERT ---
    <?php if (isset($_SESSION['swal_msg'])): ?>
        Swal.fire({
            icon: '<?php echo $_SESSION['swal_type']; ?>',
            title: '<?php echo ucfirst($_SESSION['swal_type']); ?>',
            text: '<?php echo $_SESSION['swal_msg']; ?>',
            timer: 3000,
            showConfirmButton: false
        });
        <?php unset($_SESSION['swal_msg'], $_SESSION['swal_type']); ?>
    <?php endif; ?>
</script>
</body>
</html>