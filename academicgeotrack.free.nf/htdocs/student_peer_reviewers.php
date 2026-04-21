<?php
// student_peer_reviewers.php
ini_set('display_errors', 0); // Hide minor notices on production
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
@session_start(); // @ suppresses the InfinityFree session cleanup permission notice

// --- CONFIGURATION & TIMEZONE ---
date_default_timezone_set('Asia/Manila');
require_once 'connection_db.php';

if (isset($conn) && $conn instanceof mysqli) {
    $conn->query("SET time_zone = '+08:00'");
}

// --- ACCESS CONTROL ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$student_name = $_SESSION['full_name'] ?? 'Student';
$first_name = explode(' ', trim($student_name))[0]; 

// --- AUDIT TRAIL HELPER ---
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

// --- IMAGE COMPRESSION HELPER ---
function compressImage($source, $destination, $quality) {
    $info = getimagesize($source);
    if ($info['mime'] == 'image/jpeg') {
        $image = imagecreatefromjpeg($source);
    } elseif ($info['mime'] == 'image/png') {
        $image = imagecreatefrompng($source);
    } else {
        return false;
    }

    $maxWidth = 1200;
    $maxHeight = 1200;
    $width = $info[0];
    $height = $info[1];

    if ($width > $maxWidth || $height > $maxHeight) {
        $ratio = min($maxWidth/$width, $maxHeight/$height);
        $newWidth = $width * $ratio;
        $newHeight = $height * $ratio;
        $newImage = imagecreatetruecolor($newWidth, $newHeight);

        if ($info['mime'] == 'image/png') {
            imagealphablending($newImage, false);
            imagesavealpha($newImage, true);
            $transparent = imagecolorallocatealpha($newImage, 255, 255, 255, 127);
            imagefilledrectangle($newImage, 0, 0, $newWidth, $newHeight, $transparent);
        }

        imagecopyresampled($newImage, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        $image = $newImage;
    }

    if ($info['mime'] == 'image/jpeg') {
        imagejpeg($image, $destination, $quality);
    } elseif ($info['mime'] == 'image/png') {
        $pngQuality = round(9 - ($quality * 9 / 100)); 
        imagepng($image, $destination, $pngQuality);
    }
    
    return true;
}

// --- GET STUDENT DB ID & SECTION ---
$db_student_id = 0;
$section_id = 0;
$student_no = '';
$profile_pic = '';

$stmt = $conn->prepare("SELECT s.id, s.section_id, s.student_id, u.profile_pic FROM students s JOIN users u ON s.user_id = u.id WHERE s.user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result();
if ($row = $res->fetch_assoc()) {
    $db_student_id = $row['id'];
    $section_id = $row['section_id'];
    $student_no = $row['student_id'];
    $profile_pic = $row['profile_pic'];
}
$stmt->close();

if ($db_student_id === 0) {
    die("Error: Student record not found.");
}

// Log Page View
if ($_SERVER['REQUEST_METHOD'] === 'GET' && empty($_GET['download']) && empty($_GET['upvote']) && empty($_GET['report'])) {
    log_audit_action($conn, $user_id, 'view_peer_reviewers', "Browsed the Peer Reviewer Hub");
}

// --- DIRECTORY SETUP ---
$upload_dir = 'uploads/reviewers/';
if (!file_exists($upload_dir)) {
    @mkdir($upload_dir, 0777, true);
}

// --- HANDLE POST ACTIONS (UPLOAD & DELETE) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    if ($_POST['action'] === 'upload') {
        $subject_id = (int)$_POST['subject_id'];
        $title = trim($_POST['title']);
        $description = trim($_POST['description']);
        
        if (isset($_FILES['reviewer_file']) && $_FILES['reviewer_file']['error'] === UPLOAD_ERR_OK) {
            $file_tmp = $_FILES['reviewer_file']['tmp_name'];
            $file_name = $_FILES['reviewer_file']['name'];
            $file_size = $_FILES['reviewer_file']['size'];
            $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
            
            $allowed_exts = ['pdf', 'jpg', 'jpeg', 'png'];
            if (in_array($file_ext, $allowed_exts) && $file_size <= 10485760) { // 10MB limit
                $new_file_name = uniqid('rev_') . '.' . $file_ext;
                $dest_path = $upload_dir . $new_file_name;
                
                $upload_success = false;

                if (in_array($file_ext, ['jpg', 'jpeg', 'png'])) {
                    if (compressImage($file_tmp, $dest_path, 75)) { 
                        $file_size = filesize($dest_path); 
                        $upload_success = true;
                    }
                } else {
                    if (move_uploaded_file($file_tmp, $dest_path)) {
                        $upload_success = true;
                    }
                }

                if ($upload_success) {
                    $sql = "INSERT INTO peer_reviewers (student_id, subject_id, section_id, title, description, file_path, file_type, file_size, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())";
                    $stmt = $conn->prepare($sql);
                    $stmt->bind_param("iiissssi", $db_student_id, $subject_id, $section_id, $title, $description, $dest_path, $file_ext, $file_size);
                    
                    if($stmt->execute()) {
                        $_SESSION['swal_success'] = "Reviewer shared successfully!";
                        log_audit_action($conn, $user_id, 'upload_reviewer', "Shared a reviewer: $title");
                    }
                    $stmt->close();
                } else {
                    $_SESSION['swal_error'] = "Failed to process the file.";
                }
            } else {
                $_SESSION['swal_error'] = "Invalid file type or size exceeds 10MB.";
            }
        }
        header("Location: student_peer_reviewers.php");
        exit();
    }
    
    if ($_POST['action'] === 'delete_reviewer') {
        $rev_id = (int)$_POST['reviewer_id'];
        $chk = $conn->prepare("SELECT file_path, title FROM peer_reviewers WHERE id = ? AND student_id = ?");
        $chk->bind_param("ii", $rev_id, $db_student_id);
        $chk->execute();
        $res = $chk->get_result();
        
        if ($row = $res->fetch_assoc()) {
            $path = $row['file_path'];
            $title = $row['title'];
            $conn->query("DELETE FROM peer_reviewers WHERE id = $rev_id");
            if (file_exists($path)) {
                @unlink($path);
            }
            log_audit_action($conn, $user_id, 'delete_reviewer', "Deleted their own reviewer: $title");
            $_SESSION['swal_success'] = "File permanently deleted.";
        } else {
            $_SESSION['swal_error'] = "Permission denied.";
        }
        $chk->close();
        header("Location: student_peer_reviewers.php");
        exit();
    }
}

// --- HANDLE GET ACTIONS ---
if (isset($_GET['download'])) {
    $rev_id = (int)$_GET['download'];
    $conn->query("UPDATE peer_reviewers SET downloads = downloads + 1 WHERE id = $rev_id");
    
    $res = $conn->query("SELECT file_path, title FROM peer_reviewers WHERE id = $rev_id LIMIT 1");
    if ($row = $res->fetch_assoc()) {
        log_audit_action($conn, $user_id, 'download_reviewer', "Downloaded reviewer: " . $row['title']);
        header("Location: " . $row['file_path']);
        exit();
    }
}

if (isset($_GET['upvote'])) {
    $rev_id = (int)$_GET['upvote'];
    $check = $conn->query("SELECT id FROM peer_reviewer_upvotes WHERE reviewer_id = $rev_id AND student_id = $db_student_id");
    $t_res = $conn->query("SELECT title FROM peer_reviewers WHERE id = $rev_id");
    $t_title = $t_res->fetch_assoc()['title'] ?? "Reviewer";

    if ($check->num_rows > 0) {
        $conn->query("DELETE FROM peer_reviewer_upvotes WHERE reviewer_id = $rev_id AND student_id = $db_student_id");
        $conn->query("UPDATE peer_reviewers SET upvotes = upvotes - 1 WHERE id = $rev_id");
        log_audit_action($conn, $user_id, 'remove_upvote_reviewer', "Removed upvote for: $t_title");
        $_SESSION['swal_info'] = "Upvote removed.";
    } else {
        $conn->query("INSERT INTO peer_reviewer_upvotes (reviewer_id, student_id) VALUES ($rev_id, $db_student_id)");
        $conn->query("UPDATE peer_reviewers SET upvotes = upvotes + 1 WHERE id = $rev_id");
        log_audit_action($conn, $user_id, 'upvote_reviewer', "Upvoted reviewer: $t_title");
        $_SESSION['swal_success'] = "Thanks for voting!";
    }
    header("Location: student_peer_reviewers.php");
    exit();
}

if (isset($_GET['report'])) {
    $rev_id = (int)$_GET['report'];
    $conn->query("UPDATE peer_reviewers SET reports = reports + 1, status = IF(reports >= 2, 'hidden', 'active') WHERE id = $rev_id");
    $_SESSION['swal_success'] = "File reported. Admin will review it.";
    log_audit_action($conn, $user_id, 'report_reviewer', "Reported reviewer ID: $rev_id");
    header("Location: student_peer_reviewers.php");
    exit();
}

// --- FETCH ENROLLED SUBJECTS ---
$enrolled_subjects = [];
$sub_sql = "SELECT sub.id, sub.subject_code, sub.subject_name 
            FROM enrollments e 
            JOIN subjects sub ON e.subject_id = sub.id 
            WHERE e.student_id = ? AND e.status != 'Dropped'";
$stmt = $conn->prepare($sub_sql);
$stmt->bind_param("i", $db_student_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $enrolled_subjects[] = $row;
}
$stmt->close();

// --- FETCH REVIEWERS FOR SECTION ---
$active_filter = $_GET['subject_filter'] ?? 'all';
$filter_query = "";
if ($active_filter !== 'all') {
    $filter_id = (int)$active_filter;
    $filter_query = " AND pr.subject_id = $filter_id ";
}

$reviewers = [];
$rev_sql = "
    SELECT pr.*, sub.subject_code, s.full_name as uploader_name, u.profile_pic,
           (SELECT COUNT(*) FROM peer_reviewer_upvotes WHERE reviewer_id = pr.id AND student_id = $db_student_id) as has_upvoted
    FROM peer_reviewers pr
    JOIN subjects sub ON pr.subject_id = sub.id
    JOIN students s ON pr.student_id = s.id
    LEFT JOIN users u ON s.user_id = u.id
    WHERE pr.section_id = $section_id AND pr.status = 'active' $filter_query
    ORDER BY pr.created_at DESC
";
$rev_res = $conn->query($rev_sql);
if ($rev_res) {
    while ($row = $rev_res->fetch_assoc()) {
        $reviewers[] = $row;
    }
}

// Fetch Trending: Only show if upvotes > 0
$trending = [];
$trend_sql = "
    SELECT pr.*, sub.subject_code, s.full_name as uploader_name
    FROM peer_reviewers pr
    JOIN subjects sub ON pr.subject_id = sub.id
    JOIN students s ON pr.student_id = s.id
    WHERE pr.section_id = $section_id AND pr.status = 'active' AND pr.upvotes > 0
    ORDER BY (pr.upvotes * 2 + pr.downloads) DESC, pr.created_at DESC LIMIT 3
";
$trend_res = $conn->query($trend_sql);
if ($trend_res) {
    while ($row = $trend_res->fetch_assoc()) {
        $trending[] = $row;
    }
}

function timeAgoRev($datetime) {
    $time = strtotime($datetime);
    $diff = time() - $time;
    if ($diff < 60) return "Just now";
    $mins = floor($diff / 60);
    if ($mins < 60) return $mins . "m ago";
    $hours = floor($diff / 3600);
    if ($hours < 24) return $hours . "h ago";
    $days = floor($diff / 86400);
    if ($days < 7) return $days . "d ago";
    return date("M j", $time);
}

function formatBytes($bytes) {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    elseif ($bytes >= 1024) return number_format($bytes / 1024, 2) . ' KB';
    return $bytes . ' B';
}

$date_display = date('l, F j, Y');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Section Reviewer Hub | GeoTrack</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        /* Exact UI Principles & Variables from student_todo.php */
        :root {
            --primary-color: #4f46e5; 
            --primary-dark: #4338ca; 
            --bg-body: #f8fafc; 
            --card-bg: #ffffff;
            --text-main: #1f2937; 
            --text-muted: #64748b; 
            --border-radius: 16px;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.05); 
            --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.1); 
        }

        body { font-family: 'Inter', sans-serif; background-color: var(--bg-body); color: var(--text-main); overflow-x: hidden; }
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s; min-height: 100vh; display: flex; flex-direction: column; }
        @media (max-width: 991px) { #page-content-wrapper { margin-left: 0; } }

        /* Navbar */
        .navbar-glass { background: rgba(255, 255, 255, 0.9); backdrop-filter: blur(12px); border-bottom: 1px solid rgba(0,0,0,0.05); position: sticky; top: 0; z-index: 100; padding: 1rem 1.5rem; }
        h1, h2, h3, h4, h5, h6, .font-outfit { font-family: 'Outfit', sans-serif; }

        /* Banner */
        .welcome-banner { background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); border-radius: var(--border-radius); padding: 2rem; color: white; position: relative; overflow: hidden; margin-bottom: 1.5rem; box-shadow: 0 10px 25px -5px rgba(79, 70, 229, 0.4); }
        .welcome-content { position: relative; z-index: 2; }
        .welcome-decor { position: absolute; top: -50%; right: -5%; width: 300px; height: 300px; background: rgba(255,255,255,0.1); border-radius: 50%; z-index: 1; }

        /* Section Titles */
        .section-title { font-size: 0.8rem; font-weight: 700; text-transform: uppercase; color: #64748b; letter-spacing: 1px; margin-bottom: 15px; display: flex; align-items: center; gap: 10px; }
        .section-title::after { content: ''; flex-grow: 1; height: 1px; background: #e2e8f0; }

        /* Cards */
        .card-modern { background: var(--card-bg); border: 1px solid #e2e8f0; border-radius: var(--border-radius); box-shadow: var(--shadow-sm); overflow: hidden; }

        /* Filters (Modeled after Tabs in ToDo) */
        .filter-scroll { display: flex; gap: 10px; overflow-x: auto; padding-bottom: 5px; margin-bottom: 1rem; scrollbar-width: none; background: #e2e8f0; padding: 5px; border-radius: 12px; width: fit-content; max-width: 100%;}
        .filter-scroll::-webkit-scrollbar { display: none; }
        .filter-pill { color: #64748b; font-weight: 600; border-radius: 8px; padding: 10px 25px; transition: all 0.3s ease; text-decoration: none; white-space: nowrap; }
        .filter-pill:hover:not(.active) { color: var(--text-main); }
        .filter-pill.active { background: #fff; color: var(--primary-color); box-shadow: var(--shadow-sm); }

        /* Trending Cards */
        .trending-scroll { display: flex; gap: 15px; overflow-x: auto; padding-bottom: 15px; margin-left: -5px; padding-left: 5px; }
        .trending-card { min-width: 280px; transition: transform 0.2s; position: relative; }
        .trending-card:hover { transform: translateY(-3px); border-color: var(--primary-color); }
        .trend-badge { position: absolute; top: 0; right: 0; background: linear-gradient(135deg, #f59e0b, #ea580c); color: white; padding: 4px 12px; font-size: 0.75rem; font-weight: 700; border-bottom-left-radius: 12px; letter-spacing: 0.5px;}

        /* Premium Table Styles */
        .premium-table { margin-bottom: 0; }
        .premium-table thead { background-color: #f1f5f9; border-bottom: 1px solid #e2e8f0; }
        .premium-table th { font-weight: 700; color: #64748b; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; padding: 15px 20px; border: none; }
        .premium-table td { padding: 16px 20px; vertical-align: middle; border-bottom: 1px solid #f1f5f9; background: transparent; transition: background 0.2s; font-size: 0.95rem; color: var(--text-main); }
        .premium-table tbody tr:hover td { background-color: #f8fafc; }
        .premium-table tbody tr:last-child td { border-bottom: none; }

        /* Table Components */
        .uploader-avatar { width: 36px; height: 36px; border-radius: 50%; object-fit: cover; background: #e2e8f0; display: flex; align-items: center; justify-content: center; font-weight: bold; color: var(--primary-color); border: 2px solid #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }
        .file-icon-box { width: 45px; height: 45px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; flex-shrink: 0; }
        .icon-pdf { background: #fee2e2; color: #dc2626; }
        .icon-img { background: #e0f2fe; color: #0284c7; }
        
        /* Badges */
        .badge-custom { padding: 5px 10px; border-radius: 50px; font-weight: 600; letter-spacing: 0.5px; display: inline-flex; align-items: center; font-size: 0.75rem; }
        
        /* Action Buttons */
        .btn-action { background: #fff; border: 1px solid #e2e8f0; color: var(--text-main); padding: 8px 16px; border-radius: 50px; font-size: 0.85rem; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; transition: all 0.2s; text-decoration: none; }
        .btn-action:hover { background: #f1f5f9; color: var(--primary-color); border-color: #cbd5e1; }
        .btn-upvote { color: #64748b; }
        .btn-upvote:hover { color: #10b981; border-color: #10b981; background: #ecfdf5; }
        .btn-upvote.voted { background: #10b981; color: white; border-color: #10b981; }
        .btn-download { background: var(--primary-color); color: white; border-color: var(--primary-color); }
        .btn-download:hover { background: var(--primary-dark); border-color: var(--primary-dark); color: white; transform: translateY(-1px); box-shadow: 0 4px 10px rgba(79, 70, 229, 0.3); }

        /* Floating Action Button (FAB) */
        .fab-upload { position: fixed; bottom: 30px; right: 30px; width: 65px; height: 65px; border-radius: 50%; background: var(--primary-color); color: white; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; box-shadow: 0 10px 25px rgba(79, 70, 229, 0.4); border: none; cursor: pointer; transition: all 0.3s ease; z-index: 999; }
        .fab-upload:hover { transform: scale(1.1) rotate(90deg); background: var(--primary-dark); }

        /* Empty State */
        .empty-state { text-align: center; padding: 60px 20px; color: #94a3b8; }
        .empty-icon { font-size: 4rem; opacity: 0.3; margin-bottom: 15px; }

        @media (max-width: 768px) {
            .welcome-banner { padding: 1.5rem; }
            .fab-upload { bottom: 20px; right: 20px; width: 55px; height: 55px; font-size: 1.2rem;}
            
            .premium-table td, .premium-table th { padding: 12px 15px; }
            .btn-action { padding: 8px 12px; font-size: 0.8rem; }
            .btn-action span { display: none; } /* Hide text on mobile */
            .btn-download span { display: inline; } /* Keep text for download */
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        <nav class="navbar navbar-glass">
            <div class="d-flex align-items-center justify-content-between w-100">
                <div class="d-flex align-items-center gap-2">
                    <button class="btn btn-light d-lg-none shadow-sm rounded-circle" id="menu-toggle"><i class="fas fa-bars"></i></button>
                    <div>
                        <h5 class="mb-0 fw-bold text-dark d-none d-sm-block font-outfit">Peer Reviewers</h5>
                        <small class="text-muted">Section Hub</small>
                    </div>
                </div>
                
                <div class="d-flex align-items-center gap-3">
                    <div class="d-none d-md-block text-end lh-sm">
                        <div class="fw-bold text-dark small"><?php echo htmlspecialchars($student_name); ?></div>
                        <div class="text-muted small" style="font-size: 0.7rem;">ID: <?php echo htmlspecialchars($student_no); ?></div>
                    </div>
                    <?php if (!empty($profile_pic) && $profile_pic != 'https://i.ibb.co/4pDNDk1/default-avatar.png'): ?>
                        <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="rounded-circle border border-2 border-white shadow-sm" width="40" height="40" style="object-fit: cover;">
                    <?php else: ?>
                        <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 40px; height: 40px; border: 2px solid white;">
                            <?php echo strtoupper(substr($student_name, 0, 1)); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </nav>

        <div class="container-fluid p-sm-4 p-3 flex-grow-1">

            <?php if ($section_id == 0 || empty($section_id)): ?>
                <div class="empty-state mt-4 card-modern p-5">
                    <i class="fas fa-users-slash empty-icon text-primary"></i>
                    <h4 class="font-outfit fw-bold text-dark">No Section Assigned</h4>
                    <p class="text-muted">You need to be officially enrolled in a section to share and view peer notes.</p>
                </div>
            <?php else: ?>

                <div class="welcome-banner mb-4">
                    <div class="welcome-decor"></div>
                    <div class="welcome-content d-flex justify-content-between align-items-center">
                        <div>
                            <h3 class="fw-bold mb-1 opacity-100 font-outfit">Study Smarter, Together.</h3>
                            <p class="mb-0 opacity-75" style="font-size: 0.95rem;">Share your notes, download reviewers from your classmates, and ace your exams as a section.</p>
                        </div>
                        <div class="d-none d-md-block">
                            <i class="fas fa-book-reader opacity-50" style="font-size: 4rem;"></i>
                        </div>
                    </div>
                </div>

                <?php if(!empty($trending)): ?>
                <div class="section-title"><i class="fas fa-fire text-warning me-1"></i> Trending in Your Section</div>
                <div class="trending-scroll mb-5">
                    <?php foreach($trending as $index => $t): ?>
                    <div class="card-modern trending-card p-3">
                        <div class="trend-badge">#<?php echo $index + 1; ?> Trending</div>
                        <div class="d-flex gap-3 align-items-center mb-3 mt-2">
                            <div class="file-icon-box <?php echo in_array($t['file_type'], ['pdf']) ? 'icon-pdf' : 'icon-img'; ?>">
                                <i class="fas <?php echo in_array($t['file_type'], ['pdf']) ? 'fa-file-pdf' : 'fa-file-image'; ?>"></i>
                            </div>
                            <div class="overflow-hidden">
                                <div class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 mb-1"><?php echo htmlspecialchars($t['subject_code']); ?></div>
                                <h6 class="fw-bold text-dark mb-0 text-truncate" title="<?php echo htmlspecialchars($t['title']); ?>"><?php echo htmlspecialchars($t['title']); ?></h6>
                            </div>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top">
                            <div class="text-muted fw-bold small"><i class="fas fa-arrow-alt-circle-up text-success me-1"></i><?php echo $t['upvotes']; ?> votes</div>
                            <a href="student_peer_reviewers.php?download=<?php echo $t['id']; ?>" class="btn btn-sm btn-dark rounded-pill px-4 fw-bold shadow-sm">Get</a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="filter-scroll">
                    <a href="student_peer_reviewers.php?subject_filter=all" class="filter-pill <?php echo $active_filter == 'all' ? 'active' : ''; ?>">All Subjects</a>
                    <?php foreach($enrolled_subjects as $sub): ?>
                        <a href="student_peer_reviewers.php?subject_filter=<?php echo $sub['id']; ?>" class="filter-pill <?php echo $active_filter == $sub['id'] ? 'active' : ''; ?>">
                            <?php echo htmlspecialchars($sub['subject_code']); ?>
                        </a>
                    <?php endforeach; ?>
                </div>

                <div class="section-title">Latest Shared Notes</div>
                <div class="card-modern mb-5 w-100">
                    <div class="table-responsive">
                        <table class="table align-middle premium-table">
                            <thead>
                                <tr>
                                    <th style="min-width: 250px;">File Details</th>
                                    <th style="min-width: 180px;">Uploader</th>
                                    <th class="text-center d-none d-md-table-cell" style="min-width: 120px;">Stats</th>
                                    <th class="text-end" style="min-width: 180px;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if(empty($reviewers)): ?>
                                    <tr>
                                        <td colspan="4" class="text-center py-5">
                                            <div class="empty-state p-0">
                                                <i class="fas fa-folder-open empty-icon text-primary"></i>
                                                <h5 class="fw-bold text-dark font-outfit">No Notes Found</h5>
                                                <p class="text-muted mb-0">Be the first to share a reviewer for this subject!</p>
                                            </div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach($reviewers as $rev): ?>
                                        <tr>
                                            <td>
                                                <div class="d-flex align-items-center gap-3">
                                                    <div class="file-icon-box <?php echo in_array($rev['file_type'], ['pdf']) ? 'icon-pdf' : 'icon-img'; ?>">
                                                        <i class="fas <?php echo in_array($rev['file_type'], ['pdf']) ? 'fa-file-pdf' : 'fa-file-image'; ?>"></i>
                                                    </div>
                                                    <div class="min-w-0">
                                                        <span class="badge badge-custom bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 mb-1"><?php echo htmlspecialchars($rev['subject_code']); ?></span>
                                                        <div class="fw-bold text-dark text-truncate" style="max-width: 250px;" title="<?php echo htmlspecialchars($rev['title']); ?>"><?php echo htmlspecialchars($rev['title']); ?></div>
                                                        <div class="text-muted small fw-medium mt-1">
                                                            <?php echo strtoupper($rev['file_type']); ?> • <?php echo formatBytes($rev['file_size']); ?>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>

                                            <td>
                                                <div class="d-flex align-items-center gap-3">
                                                    <?php if(!empty($rev['profile_pic'])): ?>
                                                        <img src="<?php echo htmlspecialchars($rev['profile_pic']); ?>" class="uploader-avatar">
                                                    <?php else: ?>
                                                        <div class="uploader-avatar"><?php echo strtoupper(substr($rev['uploader_name'], 0, 1)); ?></div>
                                                    <?php endif; ?>
                                                    <div>
                                                        <div class="fw-bold text-dark">
                                                            <?php echo htmlspecialchars($rev['uploader_name']); ?>
                                                        </div>
                                                        <div class="text-muted small"><?php echo timeAgoRev($rev['created_at']); ?></div>
                                                    </div>
                                                </div>
                                            </td>

                                            <td class="text-center text-nowrap d-none d-md-table-cell">
                                                <span class="badge badge-custom bg-success bg-opacity-10 text-success border border-success border-opacity-25 me-2" title="Upvotes">
                                                    <i class="fas fa-arrow-alt-circle-up me-1"></i><?php echo $rev['upvotes']; ?>
                                                </span>
                                                <span class="badge badge-custom bg-secondary bg-opacity-10 text-secondary border border-secondary border-opacity-25" title="Downloads">
                                                    <i class="fas fa-download me-1"></i><?php echo $rev['downloads']; ?>
                                                </span>
                                            </td>

                                            <td class="text-end text-nowrap">
                                                <div class="d-flex justify-content-end gap-2 align-items-center">
                                                    
                                                    <a href="student_peer_reviewers.php?upvote=<?php echo $rev['id']; ?>" class="btn-action btn-upvote <?php echo $rev['has_upvoted'] ? 'voted' : ''; ?>" title="<?php echo $rev['has_upvoted'] ? 'Remove Upvote' : 'Upvote'; ?>">
                                                        <i class="fas fa-arrow-alt-circle-up"></i> <span><?php echo $rev['has_upvoted'] ? 'Voted' : 'Vote'; ?></span>
                                                    </a>
                                                    
                                                    <a href="student_peer_reviewers.php?download=<?php echo $rev['id']; ?>" class="btn-action btn-download">
                                                        <i class="fas fa-cloud-download-alt"></i> <span>Get</span>
                                                    </a>
                                                    
                                                    <div class="dropdown d-inline-block ms-1">
                                                        <button class="btn btn-light rounded-circle border-0 p-2 shadow-sm text-muted" data-bs-toggle="dropdown"><i class="fas fa-ellipsis-v"></i></button>
                                                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3">
                                                            <?php if ($rev['student_id'] == $db_student_id): ?>
                                                                <li><a class="dropdown-item text-danger py-2 fw-bold" href="javascript:void(0)" onclick="confirmDelete(<?php echo $rev['id']; ?>)"><i class="fas fa-trash-alt me-2"></i> Delete File</a></li>
                                                            <?php else: ?>
                                                                <li><a class="dropdown-item text-warning py-2 fw-bold" href="javascript:void(0)" onclick="confirmReport(<?php echo $rev['id']; ?>)"><i class="fas fa-flag me-2"></i> Report File</a></li>
                                                            <?php endif; ?>
                                                        </ul>
                                                    </div>
                                                    
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <button class="fab-upload" data-bs-toggle="modal" data-bs-target="#uploadModal" title="Share Notes">
                    <i class="fas fa-plus"></i>
                </button>

            <?php endif; ?>

        </div>
    </div>
</div>

<div class="modal fade" id="uploadModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow-lg border-0" style="border-radius: 20px;">
            <div class="modal-header border-0 pt-4 px-4 pb-2">
                <h5 class="modal-title font-outfit fw-bold text-dark"><i class="fas fa-cloud-upload-alt text-primary me-2"></i>Share Reviewer</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="uploadForm" method="POST" action="student_peer_reviewers.php" enctype="multipart/form-data">
                <input type="hidden" name="action" value="upload">
                <div class="modal-body px-4 pt-2">
                    <p class="text-muted mb-4 small">Help your section by sharing organized notes. Images are automatically compressed to save space. (Max 10MB)</p>
                    
                    <div class="mb-3">
                        <label class="form-label fw-bold text-muted small text-uppercase">Select Subject</label>
                        <select name="subject_id" class="form-select bg-light border-0 py-2 px-3" style="border-radius: 10px;" required>
                            <option value="">Choose a subject...</option>
                            <?php foreach($enrolled_subjects as $sub): ?>
                                <option value="<?php echo $sub['id']; ?>"><?php echo htmlspecialchars($sub['subject_code'] . ' - ' . $sub['subject_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold text-muted small text-uppercase">Title</label>
                        <input type="text" name="title" class="form-control bg-light border-0 py-2 px-3" style="border-radius: 10px;" placeholder="e.g. Midterm Coverage Summary" required maxlength="100">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold text-muted small text-uppercase">Brief Description <span class="fw-normal text-lowercase">(Optional)</span></label>
                        <textarea name="description" class="form-control bg-light border-0 py-2 px-3" style="border-radius: 10px;" rows="2" placeholder="What chapters does this cover?"></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold text-muted small text-uppercase">Upload File <span class="fw-normal text-lowercase">(PDF, JPG, PNG)</span></label>
                        <input type="file" name="reviewer_file" class="form-control border shadow-sm p-2" style="border-radius: 10px;" accept=".pdf, .jpg, .jpeg, .png" required>
                    </div>
                </div>
                <div class="modal-footer border-0 px-4 py-3 d-flex justify-content-between" style="background: #f8fafc; border-bottom-left-radius: 20px; border-bottom-right-radius: 20px;">
                    <button type="button" class="btn btn-link text-muted fw-bold text-decoration-none" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" id="uploadBtn" class="btn btn-primary fw-bold px-4 py-2 rounded-pill shadow-sm">Upload & Share</button>
                </div>
            </form>
        </div>
    </div>
</div>

<form id="deleteFileForm" method="POST" action="student_peer_reviewers.php" style="display: none;">
    <input type="hidden" name="action" value="delete_reviewer">
    <input type="hidden" name="reviewer_id" id="deleteReviewerId" value="">
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Sidebar Toggle
    document.getElementById('menu-toggle').addEventListener('click', () => {
        document.getElementById('wrapper').classList.toggle('toggled');
        const sidebar = document.getElementById("sidebar-wrapper");
        if(sidebar) sidebar.classList.toggle("active");
    });

    // Upload Loading State
    document.getElementById('uploadForm').addEventListener('submit', function() {
        const btn = document.getElementById('uploadBtn');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i> Uploading...';
    });

    // SweetAlert Reporting Logic
    function confirmReport(id) {
        Swal.fire({
            title: 'Report File?',
            text: "Is this file inappropriate, offensive, or spam?",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#f59e0b', 
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Yes, report it',
            customClass: { popup: 'rounded-4 shadow-lg border-0' }
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = 'student_peer_reviewers.php?report=' + id;
            }
        });
    }

    // SweetAlert Deletion Logic
    function confirmDelete(id) {
        Swal.fire({
            title: 'Delete this file?',
            text: "This will permanently remove your reviewer from the hub. You cannot undo this.",
            icon: 'error',
            showCancelButton: true,
            confirmButtonColor: '#ef4444', 
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Yes, delete it',
            customClass: { popup: 'rounded-4 shadow-lg border-0' }
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('deleteReviewerId').value = id;
                document.getElementById('deleteFileForm').submit();
            }
        });
    }

    // Success/Info/Error SweetAlerts
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({
            icon: 'success',
            title: '<?php echo $_SESSION['swal_success']; ?>',
            toast: true, position: 'top-end', showConfirmButton: false, timer: 3000,
            background: '#ffffff', color: '#1f2937', iconColor: '#10b981',
            customClass: { popup: 'rounded-4 shadow-sm border border-light' }
        });
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_info'])): ?>
        Swal.fire({
            icon: 'info',
            title: '<?php echo $_SESSION['swal_info']; ?>',
            toast: true, position: 'top-end', showConfirmButton: false, timer: 2000,
            background: '#ffffff', color: '#1f2937', iconColor: '#3b82f6',
            customClass: { popup: 'rounded-4 shadow-sm border border-light' }
        });
        <?php unset($_SESSION['swal_info']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({
            icon: 'error',
            title: 'Action Failed',
            text: '<?php echo $_SESSION['swal_error']; ?>',
            confirmButtonColor: '#ef4444',
            customClass: { popup: 'rounded-4 shadow-lg border-0' }
        });
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>
</script>
</body>
</html>