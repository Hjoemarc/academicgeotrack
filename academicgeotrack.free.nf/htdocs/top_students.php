<?php
// top_students.php
session_start();

// --- CONFIGURATION & ERROR HANDLING ---
ini_set('display_errors', 1);
error_reporting(E_ALL);

// --- AUTHENTICATION CHECK ---
// Ensure only logged-in users with appropriate roles can view this page
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['student', 'teacher', 'admin'])) {
    header("Location: login.php");
    exit();
}

// --- DATABASE CONNECTION ---
require_once 'connection_db.php';

// --- AUDIT TRAIL HELPER FUNCTION ---
if (!function_exists('log_audit_action')) {
    function log_audit_action($conn, $user_id, $action, $details) {
        $ip_address = $_SERVER['REMOTE_ADDR'] ?? null;
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $stmt = $conn->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        if ($stmt) {
            $stmt->bind_param("issss", $user_id, $action, $details, $ip_address, $user_agent);
            $stmt->execute();
            $stmt->close();
        }
    }
}
// -----------------------------------

// --- FETCH CURRENT USER DETAILS FOR NAVBAR ---
$current_user_id = $_SESSION['user_id'];
$current_user_name = $_SESSION['full_name'] ?? 'User';
$current_user_role = $_SESSION['role'] ?? 'student';

// Query the users table directly so it works for admins, teachers, and students
$stmt_user = $conn->prepare("SELECT profile_pic FROM users WHERE id = ?");
$stmt_user->bind_param("i", $current_user_id);
$stmt_user->execute();
$res_user = $stmt_user->get_result();
$user_info = $res_user->fetch_assoc();
$profile_pic = !empty($user_info['profile_pic']) ? $user_info['profile_pic'] : 'https://ui-avatars.com/api/?name='.urlencode($current_user_name).'&background=4f46e5&color=fff';
$stmt_user->close();

/**
 * Format name for Data Privacy (CHED Guidelines)
 * Converts "LASTNAME, FIRSTNAME" into "Firstname L."
 */
function privacyFormatName($fullName) {
    if (empty($fullName)) return 'Unknown Student';
    
    if (strpos($fullName, ',') !== false) {
        $parts = explode(',', $fullName);
        $lastName = trim($parts[0]);
        $firstName = trim($parts[1]);
        return ucwords(strtolower($firstName)) . ' ' . strtoupper(substr($lastName, 0, 1)) . '.';
    } else {
        $parts = explode(' ', trim($fullName));
        if (count($parts) > 1) {
            $lastName = array_pop($parts);
            $firstName = implode(' ', $parts);
            return ucwords(strtolower($firstName)) . ' ' . strtoupper(substr($lastName, 0, 1)) . '.';
        }
        return ucwords(strtolower($fullName));
    }
}

// Initialize Filter Variables
$teacher_id = $_GET['teacher_id'] ?? '';
$subject_id = $_GET['subject_id'] ?? 'all';
$year_id    = $_GET['year_id'] ?? 'all';
$section_id = $_GET['section_id'] ?? 'all';

// Fetch Active Teachers for Filter
$teachers_sql = "SELECT id, full_name FROM users WHERE role = 'teacher' AND status = 'active' ORDER BY full_name ASC";
$teachers_result = $conn->query($teachers_sql);
$teachers_list = [];
while($row = $teachers_result->fetch_assoc()) {
    $teachers_list[] = $row;
}

// Fetch Dependent Data if Teacher is Selected
$subjects = []; $years = []; $sections = [];

if (!empty($teacher_id)) {
    // Get Subjects specific to this teacher (Only subjects with enrollments)
    $stmt_subj = $conn->prepare("
        SELECT s.id, s.subject_code, s.subject_name 
        FROM subjects s 
        WHERE s.teacher_id = ? AND s.status = 'active' 
        AND EXISTS (SELECT 1 FROM enrollments e WHERE e.subject_id = s.id AND e.status = 'Enrolled')
        ORDER BY s.subject_name ASC
    ");
    $stmt_subj->bind_param("i", $teacher_id);
    $stmt_subj->execute();
    $subjects = $stmt_subj->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt_subj->close();

    // Get Years and Sections based on enrollments for this teacher
    $y_sql = "SELECT DISTINCT y.id, y.year_name FROM enrollments e JOIN years y ON e.year_id = y.id JOIN subjects s ON e.subject_id = s.id WHERE s.teacher_id = ?";
    $s_sql = "SELECT DISTINCT sec.id, sec.section_name FROM enrollments e JOIN sections sec ON e.section_id = sec.id JOIN subjects s ON e.subject_id = s.id WHERE s.teacher_id = ?";
    
    if ($subject_id !== 'all') {
        $y_sql .= " AND s.id = ? ORDER BY y.year_name ASC";
        $s_sql .= " AND s.id = ? ORDER BY sec.section_name ASC";
        $stmt_y = $conn->prepare($y_sql); $stmt_y->bind_param("ii", $teacher_id, $subject_id); $stmt_y->execute(); $years = $stmt_y->get_result()->fetch_all(MYSQLI_ASSOC); $stmt_y->close();
        $stmt_s = $conn->prepare($s_sql); $stmt_s->bind_param("ii", $teacher_id, $subject_id); $stmt_s->execute(); $sections = $stmt_s->get_result()->fetch_all(MYSQLI_ASSOC); $stmt_s->close();
    } else {
        $y_sql .= " ORDER BY y.year_name ASC";
        $s_sql .= " ORDER BY sec.section_name ASC";
        $stmt_y = $conn->prepare($y_sql); $stmt_y->bind_param("i", $teacher_id); $stmt_y->execute(); $years = $stmt_y->get_result()->fetch_all(MYSQLI_ASSOC); $stmt_y->close();
        $stmt_s = $conn->prepare($s_sql); $stmt_s->bind_param("i", $teacher_id); $stmt_s->execute(); $sections = $stmt_s->get_result()->fetch_all(MYSQLI_ASSOC); $stmt_s->close();
    }
}

// --- LOG PAGE VIEW (With Names instead of IDs) ---
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $has_filters = !empty($_GET['teacher_id']) || 
                   (isset($_GET['subject_id']) && $_GET['subject_id'] !== 'all') || 
                   (isset($_GET['year_id']) && $_GET['year_id'] !== 'all') || 
                   (isset($_GET['section_id']) && $_GET['section_id'] !== 'all');
    
    if ($has_filters) {
        // Map IDs to Names for Audit Trail
        $log_teacher_name = 'None';
        foreach ($teachers_list as $t) { if ($t['id'] == $teacher_id) { $log_teacher_name = $t['full_name']; break; } }
        
        $log_subject_name = 'All';
        foreach ($subjects as $s) { if ($s['id'] == $subject_id) { $log_subject_name = $s['subject_code'] . ' - ' . $s['subject_name']; break; } }
        
        $log_year_name = 'All';
        foreach ($years as $y) { if ($y['id'] == $year_id) { $log_year_name = $y['year_name']; break; } }
        
        $log_section_name = 'All';
        foreach ($sections as $sec) { if ($sec['id'] == $section_id) { $log_section_name = $sec['section_name']; break; } }

        $details = "Viewed Academic Rankings with filters - Instructor: $log_teacher_name, Subject: $log_subject_name, Year: $log_year_name, Section: $log_section_name";
        log_audit_action($conn, $current_user_id, 'view_academic_rankings', $details);
    } else {
        // Only log "main page" view if no GET parameters are set to avoid duplicate logs on resets
        if (empty($_GET)) {
            log_audit_action($conn, $current_user_id, 'view_academic_rankings', "Viewed the main Academic Rankings page");
        }
    }
}
// ---------------------
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Academic Rankings - Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary-color: #4f46e5;
            --primary-hover: #4338ca;
            --secondary-bg: #f8fafc;
            --text-main: #1e293b;
            --text-light: #64748b;
            --card-border: #e2e8f0;
        }

        body { 
            background-color: #f1f5f9; 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: var(--text-main); 
            overflow-x: hidden; 
        }

        /* --- LAYOUT WRAPPER --- */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        
        /* Sidebar styling override for mobile */
        @media (max-width: 991.98px) { 
            #page-content-wrapper { margin-left: 0; }
        }
        @media (min-width: 992px) { 
            #page-content-wrapper { margin-left: 280px; }
        }
        
        /* --- NAVBAR STYLING --- */
        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .avatar-circle { 
            width: 48px; height: 48px; background: var(--primary-color); color: white; 
            border-radius: 50%; display: flex; align-items: center; justify-content: center; 
            font-weight: 700; font-size: 1rem; overflow: hidden; border: 2px solid #fff; box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        .avatar-circle img { width: 100%; height: 100%; object-fit: cover; }

        /* --- CARD DESIGN --- */
        .clean-card {
            background: white; border: 1px solid var(--card-border); border-radius: 16px;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            position: relative;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }
        
        .student-card {
            height: 100%; display: flex; flex-direction: column; overflow: hidden;
            padding-top: 1rem;
        }
        .student-card:hover { 
            transform: translateY(-4px); 
            box-shadow: 0 10px 20px -5px rgba(0,0,0,0.08); 
            border-color: #cbd5e1; 
        }

        /* Form styling inside clean-card */
        .form-label { font-size: 0.75rem; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px; margin-bottom: 6px; display: block; }
        .form-select { border: 1px solid #e2e8f0; padding: 0.75rem 1rem; font-size: 0.95rem; border-radius: 10px; transition: all 0.2s; }
        .form-select:focus { border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        
        .subject-title { font-size: 1.25rem; font-weight: 800; color: var(--text-main); border-bottom: 2px solid #e2e8f0; padding-bottom: 10px; margin-bottom: 20px; }

        /* Highly Visible Rank Ribbon */
        .rank-ribbon {
            position: absolute;
            top: 0;
            left: 0;
            padding: 0.5rem 1.25rem;
            font-weight: 800;
            font-size: 1.15rem;
            border-bottom-right-radius: 16px;
            z-index: 10;
            box-shadow: 2px 2px 8px rgba(0,0,0,0.15);
        }
        .rank-bg-1 { background: linear-gradient(135deg, #fbbf24, #f59e0b); color: #fff; } /* Gold */
        .rank-bg-2 { background: linear-gradient(135deg, #94a3b8, #64748b); color: #fff; } /* Silver */
        .rank-bg-3 { background: linear-gradient(135deg, #fca5a5, #ef4444); color: #fff; } /* Bronze */
        .rank-bg-other { background: #f8fafc; color: #64748b; border-bottom: 1px solid #e2e8f0; border-right: 1px solid #e2e8f0; }

        .card-rank-1 { background: linear-gradient(to bottom, #fffbeb, #ffffff); border: 1px solid #fcd34d; }
        .card-rank-2 { background: linear-gradient(to bottom, #f8fafc, #ffffff); border: 1px solid #cbd5e1; }
        .card-rank-3 { background: linear-gradient(to bottom, #fef2f2, #ffffff); border: 1px solid #fca5a5; }

        /* Super Emphasized Avatars */
        .avatar-wrapper { position: relative; display: inline-block; margin-bottom: 1.25rem; margin-top: 1.5rem; }
        .avatar-xxl { 
            width: 140px; 
            height: 140px; 
            border-radius: 50%; 
            object-fit: cover; 
            border: 5px solid #fff; 
            box-shadow: 0 8px 16px rgba(0,0,0,0.12); 
        }
        .avatar-circle-xxl { 
            width: 140px; 
            height: 140px; 
            border-radius: 50%; 
            display: inline-flex; 
            align-items: center; 
            justify-content: center; 
            background: linear-gradient(135deg, #4f46e5, #7c3aed); 
            color: white; 
            font-weight: 800; 
            font-size: 3.5rem; 
            border: 5px solid #fff; 
            box-shadow: 0 8px 16px rgba(0,0,0,0.12); 
        }
        
        .student-name { font-weight: 800; font-size: 1.15rem; color: var(--text-main); margin-bottom: 0.5rem; }
        .section-badge { background-color: #f1f5f9; color: #64748b; font-weight: 700; font-size: 0.8rem; padding: 0.4rem 1rem; border-radius: 20px; border: 1px solid #e2e8f0; display: inline-block; letter-spacing: 0.5px; }
        
        /* Empty States */
        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
        .empty-icon { font-size: 4rem; margin-bottom: 1rem; opacity: 0.5; color: #cbd5e1; }

        .privacy-notice { font-size: 0.85rem; color: #64748b; text-align: center; margin-top: 40px; margin-bottom: 30px; background: white; padding: 15px; border-radius: 12px; border: 1px solid #e2e8f0; }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php 
        if ($current_user_role === 'student') {
            include 'student_sidebar.php';
        } elseif ($current_user_role === 'teacher') {
            include 'sidebar.php';
        } elseif ($current_user_role === 'admin') {
            include 'admin_sidebar.php';
        }
    ?>
    
    <div id="page-content-wrapper">
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm" id="open-sidebar-mobile">
                    <i class="fas fa-bars"></i>
                </button>
                
                <div class="d-lg-none">
                    <h5 class="m-0 fw-bold text-dark">Rankings</h5>
                    <small class="text-muted">Academic Excellence</small> 
                </div>

                <div class="d-none d-lg-block">
                    <h4 class="m-0 fw-bold text-dark">Academic Excellence</h4>
                    <small class="text-muted"><i class="fas fa-shield-alt me-1 text-success"></i> Data Privacy Act & CHED Compliant</small> 
                </div>

                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($current_user_name); ?></div>
                        <div class="text-muted text-capitalize" style="font-size: 0.75rem;"><?php echo htmlspecialchars($current_user_role); ?></div>
                    </div>
                    <div class="avatar-circle shadow-sm">
                        <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile Picture">
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="d-lg-none d-flex justify-content-between align-items-end mb-3">
                <div>
                    <h2 class="fw-bold text-dark m-0">Academic Excellence</h2>
                    <p class="text-muted small m-0"><i class="fas fa-shield-alt me-1 text-success"></i> Data Privacy Act & CHED Compliant</p>
                </div>
            </div>

            <div class="alert alert-info bg-white border-info border-start border-4 shadow-sm mb-4 d-flex align-items-center p-3 rounded-3">
                <i class="fas fa-info-circle text-info fs-3 me-3"></i>
                <div>
                    <h6 class="fw-bold mb-1 text-dark">Running Rankings Notice</h6>
                    <p class="mb-0 small text-muted">These rankings are currently in progress. Final positions may shift as more grading components and assessments are completed throughout the semester.</p>
                </div>
            </div>

            <div class="clean-card mb-4 p-4">
                <form method="GET" action="">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-6 col-lg-3">
                            <label class="form-label">Instructor</label>
                            <select name="teacher_id" class="form-select fw-semibold text-dark" onchange="this.form.submit()">
                                <option value="">Select Instructor...</option>
                                <?php foreach($teachers_list as $t): ?>
                                    <option value="<?php echo $t['id']; ?>" <?php echo ($teacher_id == $t['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($t['full_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="col-md-6 col-lg-3">
                            <label class="form-label">Subject</label>
                            <select name="subject_id" class="form-select fw-semibold text-dark" onchange="this.form.submit()" <?php echo empty($teacher_id) ? 'disabled' : ''; ?>>
                                <option value="all">All Subjects</option>
                                <?php foreach($subjects as $s): ?>
                                    <option value="<?php echo $s['id']; ?>" <?php echo ($subject_id == $s['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($s['subject_code'] . ' - ' . $s['subject_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4 col-lg-2">
                            <label class="form-label">Year Level</label>
                            <select name="year_id" class="form-select fw-semibold text-dark" onchange="this.form.submit()" <?php echo empty($teacher_id) ? 'disabled' : ''; ?>>
                                <option value="all">All Years</option>
                                <?php foreach($years as $y): ?>
                                    <option value="<?php echo $y['id']; ?>" <?php echo ($year_id == $y['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($y['year_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4 col-lg-2">
                            <label class="form-label">Section</label>
                            <select name="section_id" class="form-select fw-semibold text-dark" onchange="this.form.submit()" <?php echo empty($teacher_id) ? 'disabled' : ''; ?>>
                                <option value="all">All Sections</option>
                                <?php foreach($sections as $sec): ?>
                                    <option value="<?php echo $sec['id']; ?>" <?php echo ($section_id == $sec['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($sec['section_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4 col-lg-2 mt-3 mt-lg-0">
                            <a href="top_students.php" class="btn btn-light border w-100 py-2 fw-bold text-secondary" style="border-radius: 10px;">Reset</a>
                        </div>
                    </div>
                </form>
            </div>

            <?php
            if (empty($teacher_id)) {
                echo '<div class="clean-card empty-state"><i class="fas fa-chalkboard-teacher empty-icon text-primary opacity-50"></i><h5 class="fw-bold">Select an Instructor</h5><p class="small mb-0">Please choose an instructor from the filter above to generate rankings.</p></div>';
            } else {
                // Base Subject Query
                $subject_sql = "
                    SELECT s.id, s.subject_code, s.subject_name 
                    FROM subjects s 
                    WHERE s.teacher_id = ? AND s.status = 'active'
                    AND EXISTS (SELECT 1 FROM enrollments e WHERE e.subject_id = s.id AND e.status = 'Enrolled')
                ";
                
                $params_sub = [$teacher_id];
                $types_sub = "i";

                if ($subject_id !== 'all') {
                    $subject_sql .= " AND s.id = ?";
                    $params_sub[] = $subject_id;
                    $types_sub .= "i";
                }
                $subject_sql .= " ORDER BY s.subject_name ASC";

                $stmt_list = $conn->prepare($subject_sql);
                $stmt_list->bind_param($types_sub, ...$params_sub);
                $stmt_list->execute();
                $subject_result = $stmt_list->get_result();

                if ($subject_result && $subject_result->num_rows > 0) {
                    while ($subject = $subject_result->fetch_assoc()) {
                        $current_sub_id = $subject['id'];
                        ?>
                        <div class="mb-5">
                            <div class="subject-title">
                                <i class="fas fa-layer-group text-primary me-2"></i> 
                                <?php echo htmlspecialchars($subject['subject_code'] . ' - ' . $subject['subject_name']); ?>
                            </div>

                            <div class="row g-4 row-cols-1 row-cols-sm-2 row-cols-md-3 row-cols-lg-4 row-cols-xl-5">
                                <?php
                                $rank_sql = "
                                    WITH StudentPeriodGrades AS (
                                        SELECT 
                                            e.student_id, gp.subject_id, e.section_id, e.year_id,
                                            (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN (sg.score / sg.total) * gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_contrib,
                                            (SUM(CASE WHEN sg.score IS NOT NULL AND sg.total > 0 THEN gc.weight ELSE 0 END) * gp.weight) / NULLIF(SUM(gc.weight), 0) as period_div
                                        FROM enrollments e
                                        JOIN grade_periods gp ON e.subject_id = gp.subject_id
                                        JOIN grade_components gc ON gp.id = gc.period_id
                                        LEFT JOIN student_grades sg ON (gc.id = sg.component_id AND e.student_id = sg.student_id)
                                        WHERE e.subject_id = ? AND e.status = 'Enrolled'
                                        GROUP BY e.student_id, gp.subject_id, gp.id, gp.weight, e.section_id, e.year_id
                                    ),
                                    CalculatedGrades AS (
                                        SELECT 
                                            student_id, subject_id, section_id, year_id,
                                            ROUND((SUM(period_contrib) / NULLIF(SUM(period_div), 0)) * 100, 2) AS final_grade
                                        FROM StudentPeriodGrades
                                        GROUP BY student_id, subject_id, section_id, year_id
                                    )
                                    SELECT 
                                        st.full_name, 
                                        u.profile_pic,
                                        sec.section_name,
                                        cg.final_grade
                                    FROM CalculatedGrades cg
                                    JOIN students st ON cg.student_id = st.id
                                    LEFT JOIN users u ON st.user_id = u.id
                                    LEFT JOIN sections sec ON cg.section_id = sec.id
                                    WHERE st.status = 'active'
                                      AND st.full_name NOT LIKE '%TESTING%' 
                                      AND st.full_name NOT LIKE '%Testing%'
                                      AND cg.final_grade IS NOT NULL
                                ";
                                
                                $rank_params = [$current_sub_id];
                                $rank_types = "i";

                                if ($year_id !== 'all') {
                                    $rank_sql .= " AND cg.year_id = ?";
                                    $rank_params[] = $year_id;
                                    $rank_types .= "i";
                                }
                                if ($section_id !== 'all') {
                                    $rank_sql .= " AND cg.section_id = ?";
                                    $rank_params[] = $section_id;
                                    $rank_types .= "i";
                                }

                                $rank_sql .= "
                                    ORDER BY cg.final_grade DESC
                                    LIMIT 10
                                ";

                                $stmt_rank = $conn->prepare($rank_sql);
                                $stmt_rank->bind_param($rank_types, ...$rank_params);
                                $stmt_rank->execute();
                                $rank_result = $stmt_rank->get_result();

                                if ($rank_result && $rank_result->num_rows > 0) {
                                    $rank = 1;
                                    while ($row = $rank_result->fetch_assoc()) {
                                        // Assign Rank Styling
                                        $card_class = ''; $rank_bg = 'rank-bg-other'; $icon = '';
                                        if ($rank == 1) { $card_class = 'card-rank-1'; $rank_bg = 'rank-bg-1'; $icon = '<i class="fas fa-trophy me-1"></i>'; }
                                        elseif ($rank == 2) { $card_class = 'card-rank-2'; $rank_bg = 'rank-bg-2'; $icon = '<i class="fas fa-medal me-1"></i>'; }
                                        elseif ($rank == 3) { $card_class = 'card-rank-3'; $rank_bg = 'rank-bg-3'; $icon = '<i class="fas fa-award me-1"></i>'; }

                                        $safeName = privacyFormatName($row['full_name']);
                                        $initial = strtoupper(substr($safeName, 0, 1));
                                        ?>
                                        
                                        <div class="col">
                                            <div class="clean-card student-card <?php echo $card_class; ?>">
                                                <div class="rank-ribbon <?php echo $rank_bg; ?>">
                                                    <?php echo $icon . '#' . $rank; ?>
                                                </div>
                                                
                                                <div class="card-body text-center d-flex flex-column align-items-center justify-content-center pb-5">
                                                    <div class="avatar-wrapper">
                                                        <?php if (!empty($row['profile_pic'])): ?>
                                                            <img src="<?php echo htmlspecialchars($row['profile_pic']); ?>" alt="Profile" class="avatar-xxl">
                                                        <?php else: ?>
                                                            <div class="avatar-circle-xxl"><?php echo $initial; ?></div>
                                                        <?php endif; ?>
                                                    </div>
                                                    
                                                    <h6 class="student-name text-truncate w-100 px-2" title="<?php echo htmlspecialchars($safeName); ?>">
                                                        <?php echo htmlspecialchars($safeName); ?>
                                                    </h6>
                                                    <div class="section-badge mt-1">
                                                        <?php echo htmlspecialchars($row['section_name'] ?? 'Unassigned'); ?>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <?php
                                        $rank++;
                                    }
                                } else {
                                    echo '<div class="col-12"><div class="clean-card empty-state w-100"><i class="fas fa-user-slash empty-icon"></i><h6 class="fw-bold">No Students Found</h6><p class="mb-0 small">No ranked students matched your selected filters for this subject.</p></div></div>';
                                }
                                $stmt_rank->close();
                                ?>
                            </div>
                        </div>
                        <?php
                    }
                } else {
                    echo '<div class="clean-card empty-state"><i class="fas fa-exclamation-circle empty-icon text-warning"></i><h5 class="fw-bold">No Subjects Available</h5><p class="small mb-0">There are no subjects with enrolled students matching your criteria.</p></div>';
                }
                $stmt_list->close();
            }
            ?>
            
            <div class="privacy-notice">
                <i class="fas fa-shield-check me-1 text-success"></i> 
                <strong>Data Privacy Notice:</strong> In compliance with the Data Privacy Act of 2012 and CHED guidelines, Student ID numbers and numerical grades are intentionally omitted, and surnames are truncated. Rankings are securely generated based on validated academic records.
            </div>
            
        </div> </div> </div> <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Mobile Sidebar Toggle Logic
    const toggle = document.getElementById("open-sidebar-mobile");
    const sidebar = document.getElementById("sidebar-wrapper");
    
    if(toggle) {
        toggle.onclick = (e) => {
            e.stopPropagation();
            if(sidebar) sidebar.classList.add("active");
        };
    }

    // Close sidebar when clicking outside on mobile
    document.addEventListener('click', function(event) {
        if (window.innerWidth <= 991.98 && sidebar && sidebar.classList.contains('active')) {
            if (!sidebar.contains(event.target) && event.target !== toggle) {
                sidebar.classList.remove('active');
            }
        }
    });
</script>
</body>
</html>