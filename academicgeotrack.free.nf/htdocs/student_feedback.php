<?php
// student_feedback.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

require_once 'connection_db.php'; 

// 1. Security Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$student_full_name = $_SESSION['full_name'];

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

// --- LOG PAGE VIEW ---
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    log_audit_action($conn, $user_id, 'view_course_feedback', "Viewed Course Feedback page");
}
// ---------------------

// --- GET STUDENT ID & AVATAR FIRST ---
$student_id = 0; 
$profile_pic = '';
$stmt = $conn->prepare("SELECT s.id, u.profile_pic FROM students s JOIN users u ON s.user_id = u.id WHERE u.id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result();
if ($row = $res->fetch_assoc()) {
    $student_id = $row['id'];
    $profile_pic = $row['profile_pic'] ?? '';
}
$stmt->close();

if ($student_id === 0) {
    die("Error: Student record not found.");
}

// --- PROCESS FORM SUBMISSION ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_feedback'])) {
    $subject_id = intval($_POST['subject_id']);
    $subject_code = trim($_POST['subject_code_hidden'] ?? 'Unknown Subject');
    $rating = intval($_POST['rating']);
    $comments = trim($_POST['comments']);
    $is_anonymous = isset($_POST['is_anonymous']) ? 1 : 0;

    if ($rating < 1 || $rating > 5) {
        $_SESSION['swal_warning'] = "Please select a valid star rating.";
    } else {
        // Upsert Query: Insert new or update existing feedback
        $sql = "INSERT INTO subject_feedback (subject_id, student_id, rating, comments, is_anonymous, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE 
                rating = VALUES(rating), 
                comments = VALUES(comments), 
                is_anonymous = VALUES(is_anonymous), 
                created_at = NOW()";
                
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param("iiisi", $subject_id, $student_id, $rating, $comments, $is_anonymous);
            if ($stmt->execute()) {
                $_SESSION['swal_success'] = "Thank you! Your feedback has been saved.";
                
                // Log Audit Trail for Feedback Submission
                $anon_text = $is_anonymous ? "(Anonymous)" : "(Public)";
                log_audit_action($conn, $user_id, 'submit_feedback', "Submitted feedback for $subject_code. Rating: $rating/5 $anon_text");
            } else {
                $_SESSION['swal_error'] = "Something went wrong. Please try again.";
                log_audit_action($conn, $user_id, 'submit_feedback_error', "Database error while submitting feedback for $subject_code.");
            }
            $stmt->close();
        } else {
            $_SESSION['swal_error'] = "Database error preparing statement.";
        }
    }
    
    // Redirect to clear POST data
    header("Location: student_feedback.php");
    exit;
}

// --- FETCH ENROLLED SUBJECTS AND EXISTING FEEDBACK ---
$subjects_query = "
    SELECT 
        sub.id as subject_id, 
        sub.subject_code, 
        sub.subject_name,
        u.full_name as teacher_name,
        sf.rating, 
        sf.comments, 
        sf.is_anonymous
    FROM enrollments e
    JOIN subjects sub ON e.subject_id = sub.id
    LEFT JOIN users u ON sub.teacher_id = u.id
    LEFT JOIN subject_feedback sf ON sub.id = sf.subject_id AND sf.student_id = ?
    WHERE e.student_id = ? AND e.status = 'Enrolled'
    ORDER BY sub.subject_name ASC
";
$stmt = $conn->prepare($subjects_query);
$stmt->bind_param("ii", $student_id, $student_id);
$stmt->execute();
$subjects_result = $stmt->get_result();
$enrolled_subjects = $subjects_result->fetch_all(MYSQLI_ASSOC);
$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Course Feedback | GeoTrack</title>
    
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@500;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            --primary-color: #4f46e5;
            --primary-light: #e0e7ff;
            --secondary-color: #f59e0b;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --bg-body: #f8fafc;
            --bg-card: #ffffff;
            --border-color: #e2e8f0;
            --shadow-sm: 0 4px 6px -1px rgba(0,0,0,0.05), 0 2px 4px -1px rgba(0,0,0,0.03);
            --shadow-hover: 0 15px 25px -5px rgba(0,0,0,0.1), 0 8px 10px -6px rgba(0,0,0,0.1);
            --radius-lg: 16px;
        }

        body {
            font-family: 'Inter', sans-serif;
            background-color: var(--bg-body);
            color: var(--text-main);
            overflow-x: hidden;
        }

        /* --- FIXED LAYOUT ALIGNMENT --- */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { 
            width: calc(100% - 280px); /* Strictly reserve space for sidebar */
            margin-left: 280px; 
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        @media (max-width: 991.98px) { 
            #page-content-wrapper { width: 100%; margin-left: 0; } 
        }

        /* --- NAVBAR --- */
        .navbar-glass {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid var(--border-color);
            position: sticky; top: 0; z-index: 1000;
            padding: 1rem 1.5rem;
        }
        
        .navbar-avatar-img {
            width: 40px; height: 40px; border-radius: 50%; object-fit: cover;
            border: 2px solid white; box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }
        .navbar-avatar-fallback {
            width: 40px; height: 40px; border-radius: 50%; background-color: var(--primary-color);
            color: white; font-weight: 700; display: flex; align-items: center; justify-content: center;
            border: 2px solid white; box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }

        /* Typography */
        h1, h2, h3, h4, h5, h6, .font-outfit { font-family: 'Outfit', sans-serif; }

        /* --- FEEDBACK CARDS --- */
        .feedback-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-lg);
            padding: 1.5rem;
            transition: all 0.3s ease;
            height: 100%;
            display: flex;
            flex-direction: column;
            box-shadow: var(--shadow-sm);
        }
        .feedback-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-hover);
            border-color: var(--primary-color);
        }

        .subject-badge {
            background: var(--primary-light);
            color: var(--primary-color);
            padding: 0.35rem 0.85rem;
            border-radius: 20px;
            font-weight: 700;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
            display: inline-flex;
            align-items: center;
        }

        .btn-custom {
            width: 100%; border: none; padding: 12px; font-weight: 700; font-size: 0.9rem;
            border-radius: 12px; transition: all 0.2s;
        }
        .btn-rate-new { background: var(--primary-light); color: var(--primary-color); }
        .btn-rate-new:hover { background: var(--primary-color); color: white; }
        
        .btn-update { background: #f8fafc; color: #64748b; border: 1px solid var(--border-color); }
        .btn-update:hover { background: #f1f5f9; color: var(--primary-color); border-color: var(--primary-color); }

        /* --- INTERACTIVE STAR RATING --- */
        .star-rating-container {
            display: flex;
            flex-direction: row-reverse; /* Magic trick for CSS sibling selector */
            justify-content: center;
            gap: 0.5rem;
        }
        .star-rating-container input[type="radio"] { display: none; }
        .star-rating-container label {
            cursor: pointer;
            color: #e2e8f0;
            font-size: 2.8rem;
            transition: color 0.2s ease, transform 0.2s ease;
        }
        .star-rating-container label:hover,
        .star-rating-container label:hover ~ label { color: #fcd34d; transform: scale(1.1); }
        .star-rating-container input[type="radio"]:checked ~ label { color: var(--secondary-color); }

        /* Static Stars */
        .static-stars { color: #e2e8f0; font-size: 1rem; }
        .static-stars .active { color: var(--secondary-color); }

        /* --- MODAL ELEGANCE --- */
        .modal-content {
            border: none;
            border-radius: 24px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
            overflow: hidden;
        }
        .modal-header-custom {
            background: linear-gradient(135deg, var(--bg-body) 0%, #ffffff 100%);
            border-bottom: 1px solid var(--border-color);
            padding: 1.5rem;
        }
        
        .custom-textarea {
            border-radius: 12px;
            border: 1px solid var(--border-color);
            padding: 1rem;
            font-size: 0.95rem;
            resize: none;
            background-color: #f8fafc;
            transition: all 0.2s ease;
        }
        .custom-textarea:focus {
            background-color: #fff;
            border-color: var(--primary-color);
            box-shadow: 0 0 0 4px var(--primary-light);
            outline: none;
        }

        /* Prevent zoom on mobile */
        @media (max-width: 767.98px) {
            .custom-textarea { font-size: 16px !important; }
            .star-rating-container label { font-size: 2.2rem; }
        }

        /* Custom Toggle Switch */
        .form-switch .form-check-input { width: 3em; height: 1.5em; cursor: pointer; }
        .form-switch .form-check-input:checked { background-color: var(--primary-color); border-color: var(--primary-color); }

        /* Banner */
        .header-banner {
            background: linear-gradient(135deg, var(--primary-color) 0%, #3730a3 100%);
            border-radius: var(--radius-lg);
            padding: 2.5rem;
            margin-bottom: 2rem;
            color: white;
            box-shadow: 0 10px 25px -5px rgba(79, 70, 229, 0.4);
            position: relative;
            overflow: hidden;
        }
        .header-banner::after {
            content: ''; position: absolute; top: -50%; right: -10%;
            width: 300px; height: 300px; background: rgba(255,255,255,0.1); border-radius: 50%;
        }
    </style>
</head>
<body>

<div id="wrapper">
    <?php include 'student_sidebar.php'; ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-glass d-flex justify-content-between align-items-center">
            <div class="d-flex align-items-center gap-3">
                <button class="btn btn-light d-lg-none shadow-sm rounded-circle border-0" id="menu-toggle" style="width: 40px; height: 40px;">
                    <i class="fas fa-bars"></i>
                </button>
                <h5 class="mb-0 fw-bold d-none d-sm-block text-dark font-outfit">Course Feedback</h5>
            </div>
            <div class="d-flex align-items-center gap-3">
                <div class="text-end d-none d-md-block lh-1">
                    <div class="fw-bold text-dark small"><?= htmlspecialchars($student_full_name) ?></div>
                    <div class="text-muted mt-1" style="font-size: 0.7rem;">Student</div>
                </div>
                
                <div>
                    <?php if (!empty($profile_pic) && $profile_pic != 'https://i.ibb.co/4pDNDk1/default-avatar.png'): ?>
                        <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="navbar-avatar-img">
                    <?php else: ?>
                        <div class="navbar-avatar-fallback">
                            <?php echo strtoupper(substr($student_full_name, 0, 1)); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </nav>

        <div class="container-fluid p-4">
            
            <div class="header-banner">
                <div class="row align-items-center position-relative" style="z-index: 2;">
                    <div class="col-md-8 text-center text-md-start">
                        <h3 class="fw-bold mb-2 font-outfit">Share Your Experience</h3>
                        <p class="mb-0 opacity-75" style="font-size: 0.95rem;">Your honest feedback helps instructors improve their teaching methods. You can choose to submit your review anonymously.</p>
                    </div>
                    <div class="col-md-4 text-center text-md-end mt-3 mt-md-0 d-none d-md-block">
                        <i class="fas fa-comment-medical opacity-50" style="font-size: 4rem;"></i>
                    </div>
                </div>
            </div>

            <?php if (empty($enrolled_subjects)): ?>
                <div class="text-center py-5">
                    <div class="bg-white rounded-circle d-inline-flex align-items-center justify-content-center mb-3 shadow-sm border" style="width: 80px; height: 80px;">
                        <i class="fas fa-folder-open fa-2x text-muted opacity-50"></i>
                    </div>
                    <h5 class="fw-bold text-dark">No Enrolled Subjects</h5>
                    <p class="text-muted">You currently do not have any active subjects to review.</p>
                </div>
            <?php else: ?>
                <div class="row g-4 align-items-stretch">
                    <?php foreach ($enrolled_subjects as $subject): ?>
                        <?php 
                            $has_feedback = !is_null($subject['rating']); 
                            $btn_class = $has_feedback ? 'btn-update' : 'btn-rate-new';
                            $btn_text = $has_feedback ? '<i class="fas fa-edit me-2"></i>Update Feedback' : '<i class="fas fa-star me-2"></i>Rate Subject';
                        ?>
                        <div class="col-md-6 col-lg-4 col-xl-3 d-flex">
                            <div class="feedback-card w-100">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <span class="subject-badge">
                                        <?= htmlspecialchars($subject['subject_code']) ?>
                                    </span>
                                    
                                    <?php if ($has_feedback): ?>
                                        <div class="static-stars">
                                            <?php for($i = 1; $i <= 5; $i++): ?>
                                                <i class="fas fa-star <?= $i <= $subject['rating'] ? 'active' : '' ?>"></i>
                                            <?php endfor; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="badge bg-light text-muted border px-2 py-1"><i class="far fa-clock me-1"></i> Pending</span>
                                    <?php endif; ?>
                                </div>
                                
                                <h5 class="fw-bold text-dark mb-1 font-outfit lh-sm text-truncate" title="<?= htmlspecialchars($subject['subject_name']) ?>">
                                    <?= htmlspecialchars($subject['subject_name']) ?>
                                </h5>
                                <p class="text-muted small mb-4 fw-medium">
                                    <i class="fas fa-chalkboard-teacher me-1 opacity-50"></i> <?= htmlspecialchars($subject['teacher_name'] ?? 'Instructor TBA') ?>
                                </p>

                                <div class="mt-auto">
                                    <button class="btn-custom <?= $btn_class ?>" 
                                            onclick='openFeedbackModal(<?= json_encode([
                                                "id" => $subject["subject_id"],
                                                "code" => $subject["subject_code"],
                                                "name" => $subject["subject_name"],
                                                "rating" => $subject["rating"] ?? 0,
                                                "comments" => $subject["comments"] ?? "",
                                                "is_anonymous" => $subject["is_anonymous"] ?? 0
                                            ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                        <?= $btn_text ?>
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

<div class="modal fade" id="feedbackModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header-custom d-flex justify-content-between align-items-center">
                <div>
                    <span class="badge bg-primary bg-opacity-10 text-primary mb-2 px-2 py-1 shadow-sm" id="modalSubjectCode">Code</span>
                    <h5 class="modal-title fw-bold mb-0 text-dark font-outfit lh-sm" id="modalSubjectName">Subject Name Here</h5>
                </div>
                <button type="button" class="btn-close align-self-start" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <form action="student_feedback.php" method="POST" id="feedbackForm">
                    <input type="hidden" name="subject_id" id="formSubjectId" value="">
                    <input type="hidden" name="subject_code_hidden" id="formSubjectCode" value="">
                    
                    <div class="text-center mb-4 pb-2 border-bottom">
                        <label class="form-label fw-bold text-dark mb-2 d-block text-uppercase" style="font-size: 0.8rem; letter-spacing: 1px;">Overall Rating <span class="text-danger">*</span></label>
                        <div class="star-rating-container d-inline-flex justify-content-center">
                            <input type="radio" id="star5" name="rating" value="5" required />
                            <label for="star5" title="Excellent"><i class="fas fa-star"></i></label>
                            
                            <input type="radio" id="star4" name="rating" value="4" />
                            <label for="star4" title="Good"><i class="fas fa-star"></i></label>
                            
                            <input type="radio" id="star3" name="rating" value="3" />
                            <label for="star3" title="Average"><i class="fas fa-star"></i></label>
                            
                            <input type="radio" id="star2" name="rating" value="2" />
                            <label for="star2" title="Poor"><i class="fas fa-star"></i></label>
                            
                            <input type="radio" id="star1" name="rating" value="1" />
                            <label for="star1" title="Very Poor"><i class="fas fa-star"></i></label>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-bold text-dark mb-2">Detailed Comments</label>
                        <textarea class="form-control custom-textarea w-100 shadow-sm" name="comments" id="formComments" rows="5" placeholder="What did you like about this course? How can the instructor improve?"></textarea>
                    </div>

                    <div class="bg-light border rounded-3 p-3 d-flex align-items-center justify-content-between mb-4">
                        <div>
                            <div class="fw-bold text-dark mb-1 d-flex align-items-center gap-2">
                                <i class="fas fa-user-secret text-secondary"></i> Submit Anonymously
                            </div>
                            <small class="text-muted d-block" style="font-size: 0.75rem; line-height: 1.3;">
                                Your name will be hidden from the instructor.
                            </small>
                        </div>
                        <div class="form-check form-switch ms-3 mb-0">
                            <input class="form-check-input shadow-sm" type="checkbox" role="switch" name="is_anonymous" id="formAnonymous">
                        </div>
                    </div>

                    <div>
                        <button type="submit" name="submit_feedback" class="btn btn-primary w-100 py-3 fw-bold rounded-pill shadow-sm fs-6">
                            Submit Feedback
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    // Sidebar toggle logic
    document.getElementById('menu-toggle').addEventListener('click', function(e) {
        e.preventDefault();
        document.getElementById('wrapper').classList.toggle('toggled');
        const sidebar = document.getElementById("sidebar-wrapper");
        if(sidebar) sidebar.classList.toggle("active");
    });

    // Handle SweetAlerts from PHP sessions
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({
            icon: 'success',
            title: 'Success!',
            text: '<?= htmlspecialchars($_SESSION['swal_success']) ?>',
            confirmButtonColor: '#4f46e5',
            customClass: { popup: 'rounded-4' }
        });
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({
            icon: 'error',
            title: 'Oops...',
            text: '<?= htmlspecialchars($_SESSION['swal_error']) ?>',
            confirmButtonColor: '#ef4444',
            customClass: { popup: 'rounded-4' }
        });
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>
    
    <?php if (isset($_SESSION['swal_warning'])): ?>
        Swal.fire({
            icon: 'warning',
            title: 'Wait!',
            text: '<?= htmlspecialchars($_SESSION['swal_warning']) ?>',
            confirmButtonColor: '#f59e0b',
            customClass: { popup: 'rounded-4' }
        });
        <?php unset($_SESSION['swal_warning']); ?>
    <?php endif; ?>

    // Modal Interaction Logic
    const feedbackModal = new bootstrap.Modal(document.getElementById('feedbackModal'));
    
    function openFeedbackModal(data) {
        // Reset form first
        document.getElementById('feedbackForm').reset();
        
        // Populate static data
        document.getElementById('modalSubjectName').textContent = data.name;
        document.getElementById('modalSubjectCode').textContent = data.code;
        document.getElementById('formSubjectId').value = data.id;
        document.getElementById('formSubjectCode').value = data.code;
        
        // Populate existing feedback if any
        if (data.rating > 0) {
            document.getElementById(`star${data.rating}`).checked = true;
        }
        
        if (data.comments) {
            document.getElementById('formComments').value = data.comments;
        }
        
        if (data.is_anonymous == 1) {
            document.getElementById('formAnonymous').checked = true;
        } else {
            document.getElementById('formAnonymous').checked = false;
        }

        feedbackModal.show();
    }
</script>

</body>
</html>