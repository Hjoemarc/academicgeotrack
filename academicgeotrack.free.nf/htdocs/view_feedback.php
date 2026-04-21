<?php
// view_feedback.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

require_once 'connection_db.php'; 

// 1. Security Check
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['teacher', 'admin'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];
$user_name = $_SESSION['full_name'] ?? 'User';
$default_avatar = "https://i.ibb.co/4pDNDk1/default-avatar.png";

// --- FETCH DYNAMIC COLORS FROM DB ---
$theme_colors = [
    'primary_color' => '#0056a6',
    'secondary_color' => '#f9a825',
];
try {
    $color_sql = "SELECT setting_key, setting_value FROM login_customization WHERE is_active = 1";
    $c_result = $conn->query($color_sql);
    if ($c_result) {
        while ($row = $c_result->fetch_assoc()) {
            if (array_key_exists($row['setting_key'], $theme_colors)) {
                $theme_colors[$row['setting_key']] = $row['setting_value'];
            }
        }
    }
} catch (Exception $e) { }

function hex2rgb($hex) {
    $hex = str_replace("#", "", $hex);
    if(strlen($hex) == 3) {
        $r = hexdec(substr($hex,0,1).substr($hex,0,1));
        $g = hexdec(substr($hex,1,1).substr($hex,1,1));
        $b = hexdec(substr($hex,2,1).substr($hex,2,1));
    } else {
        $r = hexdec(substr($hex,0,2));
        $g = hexdec(substr($hex,2,2));
        $b = hexdec(substr($hex,4,2));
    }
    return "$r, $g, $b";
}
$primary_rgb = hex2rgb($theme_colors['primary_color']);

// --- FETCH SUBJECTS FOR FILTER ---
$subjects = [];
if ($role === 'admin') {
    $sub_sql = "SELECT id, subject_code, subject_name FROM subjects WHERE status = 'active' ORDER BY subject_name ASC";
    $sub_stmt = $conn->prepare($sub_sql);
} else {
    $sub_sql = "SELECT id, subject_code, subject_name FROM subjects WHERE teacher_id = ? AND status = 'active' ORDER BY subject_name ASC";
    $sub_stmt = $conn->prepare($sub_sql);
    $sub_stmt->bind_param("i", $user_id);
}
$sub_stmt->execute();
$sub_res = $sub_stmt->get_result();
while ($row = $sub_res->fetch_assoc()) {
    $subjects[] = $row;
}
$sub_stmt->close();

// --- PROCESS FILTER ---
$selected_subject_id = isset($_GET['subject_id']) && $_GET['subject_id'] !== 'all' ? intval($_GET['subject_id']) : 'all';

// --- FETCH FEEDBACK DATA ---
$where_clause = "";
$params = [];
$types = "";

if ($role === 'teacher') {
    $where_clause .= " AND sub.teacher_id = ?";
    $params[] = $user_id;
    $types .= "i";
}

if ($selected_subject_id !== 'all') {
    $where_clause .= " AND f.subject_id = ?";
    $params[] = $selected_subject_id;
    $types .= "i";
}

$feedbacks = [];
$stats = [
    'total' => 0,
    'sum' => 0,
    'average' => 0,
    'distribution' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0]
];

$fb_sql = "
    SELECT 
        f.id, f.rating, f.comments, f.is_anonymous, f.created_at,
        sub.subject_code, sub.subject_name,
        s.full_name as student_name, u.profile_pic
    FROM subject_feedback f
    JOIN subjects sub ON f.subject_id = sub.id
    JOIN students s ON f.student_id = s.id
    LEFT JOIN users u ON s.user_id = u.id
    WHERE 1=1 $where_clause
    ORDER BY f.created_at DESC
";

$stmt = $conn->prepare($fb_sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$res = $stmt->get_result();

while ($row = $res->fetch_assoc()) {
    $feedbacks[] = $row;
    $stats['total']++;
    $stats['sum'] += $row['rating'];
    if(isset($stats['distribution'][$row['rating']])) {
        $stats['distribution'][$row['rating']]++;
    }
}
$stmt->close();

if ($stats['total'] > 0) {
    $stats['average'] = round($stats['sum'] / $stats['total'], 1);
}

// Function to render stars
function renderStars($rating) {
    $html = '<div class="stars-display">';
    for ($i = 1; $i <= 5; $i++) {
        if ($i <= $rating) {
            $html .= '<i class="fas fa-star text-warning"></i>';
        } else {
            $html .= '<i class="far fa-star text-muted opacity-25"></i>';
        }
    }
    $html .= '</div>';
    return $html;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Feedback | Academic Management</title>
    
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <style>
        :root {
            --primary-color: <?php echo $theme_colors['primary_color']; ?>;
            --primary-rgb: <?php echo $primary_rgb; ?>;
            --secondary-color: <?php echo $theme_colors['secondary_color']; ?>;
            --bg-body: #f8fafc;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --border-color: #e2e8f0;
            --radius-lg: 16px;
        }

        body { font-family: 'Inter', sans-serif; background-color: var(--bg-body); color: var(--text-main); overflow-x: hidden; }
        
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease; min-height: 100vh; }
        @media (max-width: 991.98px) { #page-content-wrapper { margin-left: 0; } }

        .navbar-modern { background: white; border-bottom: 1px solid var(--border-color); padding: 1rem 1.5rem; box-shadow: 0 1px 3px rgba(0,0,0,0.05); position: sticky; top: 0; z-index: 1000; }
        
        .card-modern { background: white; border: 1px solid var(--border-color); border-radius: var(--radius-lg); box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); margin-bottom: 1.5rem; }
        
        /* Analytics Header */
        .analytics-header { padding: 2rem; }
        .rating-huge { font-size: 4.5rem; font-weight: 800; font-family: 'Poppins', sans-serif; line-height: 1; color: var(--text-main); }
        .stars-display { font-size: 1.2rem; letter-spacing: 2px; }
        
        /* Progress Bars */
        .dist-row { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); }
        .progress-thin { height: 8px; flex-grow: 1; background-color: #f1f5f9; border-radius: 4px; overflow: hidden; }
        .progress-thin .progress-bar { background-color: #f59e0b; border-radius: 4px; }
        
        /* Feedback List */
        .feedback-item { padding: 1.5rem; border-bottom: 1px solid var(--border-color); transition: background-color 0.2s ease; }
        .feedback-item:last-child { border-bottom: none; }
        .feedback-item:hover { background-color: #f8fafc; }
        
        .avatar-sm { width: 45px; height: 45px; border-radius: 50%; object-fit: cover; border: 2px solid #e2e8f0; }
        .avatar-ghost { background: #f1f5f9; color: #94a3b8; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; }
        
        .comment-text { font-size: 0.95rem; line-height: 1.6; color: #334155; margin-top: 10px; }
        
        .subject-badge { font-size: 0.7rem; font-weight: 700; padding: 0.3rem 0.6rem; border-radius: 6px; background: rgba(var(--primary-rgb), 0.1); color: var(--primary-color); }
        
        .filter-select { border-radius: 8px; border-color: var(--border-color); font-size: 0.9rem; padding: 0.5rem 1rem; cursor: pointer; background-color: #f8fafc; }
        .filter-select:focus { box-shadow: 0 0 0 3px rgba(var(--primary-rgb), 0.2); border-color: var(--primary-color); }
    </style>
</head>
<body>

<div id="wrapper">
    <?php if ($role === 'admin') include 'admin_sidebar.php'; else include 'sidebar.php'; ?>

    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-modern">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm" id="menu-toggle">
                    <i class="fas fa-bars"></i>
                </button>
                <h5 class="m-0 fw-bold" style="color: var(--primary-color); font-family: 'Poppins', sans-serif;">
                    <i class="fas fa-comment-dots me-2"></i>Course Feedback
                </h5>
                
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block">
                        <div class="fw-bold text-dark" style="font-size: 0.85rem;"><?= htmlspecialchars($user_name) ?></div>
                        <div class="text-muted text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.5px;"><?= htmlspecialchars($role) ?></div>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid p-4">
            
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
                <div>
                    <h4 class="fw-bold mb-1 text-dark">Feedback Analytics</h4>
                    <p class="text-muted mb-0 small">Review student ratings and comments to improve course delivery.</p>
                </div>
                
                <form method="GET" action="view_feedback.php" class="d-flex gap-2">
                    <select name="subject_id" class="form-select filter-select fw-semibold text-dark" onchange="this.form.submit()">
                        <option value="all">All Subjects</option>
                        <?php foreach($subjects as $sub): ?>
                            <option value="<?= $sub['id'] ?>" <?= $selected_subject_id === $sub['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($sub['subject_code']) ?> - <?= htmlspecialchars($sub['subject_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <div class="row g-4">
                <div class="col-lg-4 col-xl-3">
                    <div class="card-modern analytics-header sticky-top" style="top: 90px;">
                        <div class="text-center mb-4">
                            <div class="text-muted text-uppercase fw-bold mb-2" style="font-size: 0.75rem; letter-spacing: 1px;">Overall Rating</div>
                            <div class="rating-huge"><?= number_format($stats['average'], 1) ?></div>
                            <div class="mt-2"><?= renderStars(round($stats['average'])) ?></div>
                            <div class="text-muted mt-2 small fw-medium">Based on <?= $stats['total'] ?> reviews</div>
                        </div>

                        <hr class="my-4 border-secondary opacity-10">

                        <div class="rating-distribution">
                            <?php for($i = 5; $i >= 1; $i--): 
                                $count = $stats['distribution'][$i];
                                $percent = $stats['total'] > 0 ? ($count / $stats['total']) * 100 : 0;
                            ?>
                            <div class="dist-row">
                                <span style="width: 40px;"><?= $i ?> <i class="fas fa-star text-warning small"></i></span>
                                <div class="progress-thin">
                                    <div class="progress-bar" style="width: <?= $percent ?>%"></div>
                                </div>
                                <span style="width: 30px; text-align: right;"><?= $count ?></span>
                            </div>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>

                <div class="col-lg-8 col-xl-9">
                    <div class="card-modern overflow-hidden">
                        <div class="bg-light px-4 py-3 border-bottom d-flex justify-content-between align-items-center">
                            <h6 class="fw-bold text-dark mb-0 font-outfit">Student Reviews</h6>
                            <span class="badge bg-secondary bg-opacity-10 text-secondary border border-secondary border-opacity-25 px-2 py-1 rounded-pill">
                                Showing <?= count($feedbacks) ?> results
                            </span>
                        </div>

                        <?php if (empty($feedbacks)): ?>
                            <div class="text-center py-5">
                                <i class="fas fa-comment-slash fa-3x text-muted opacity-25 mb-3"></i>
                                <h6 class="fw-bold text-dark">No Feedback Yet</h6>
                                <p class="text-muted small">When students submit reviews for your subjects, they will appear here.</p>
                            </div>
                        <?php else: ?>
                            <div class="feedback-list">
                                <?php foreach($feedbacks as $fb): 
                                    // Handle Anonymity Logic
                                    $is_anon = ($fb['is_anonymous'] == 1);
                                    $display_name = $is_anon ? 'Anonymous Student' : htmlspecialchars($fb['student_name']);
                                    $display_pic = $is_anon ? '' : htmlspecialchars($fb['profile_pic'] ?? $default_avatar);
                                    $date_formatted = date('M j, Y • g:i A', strtotime($fb['created_at']));
                                ?>
                                    <div class="feedback-item">
                                        <div class="d-flex align-items-start gap-3">
                                            <?php if($is_anon): ?>
                                                <div class="avatar-sm avatar-ghost shadow-sm"><i class="fas fa-ghost"></i></div>
                                            <?php else: ?>
                                                <img src="<?= $display_pic ?>" class="avatar-sm shadow-sm" alt="Student" onerror="this.src='<?= $default_avatar ?>'">
                                            <?php endif; ?>

                                            <div class="flex-grow-1">
                                                <div class="d-flex flex-column flex-sm-row justify-content-between align-items-start mb-1 gap-2">
                                                    <div>
                                                        <h6 class="fw-bold text-dark mb-0 d-flex align-items-center gap-2">
                                                            <?= $display_name ?>
                                                            <?php if($is_anon): ?>
                                                                <span class="badge bg-dark bg-opacity-10 text-dark border rounded-pill" style="font-size: 0.6rem; font-weight: 600;"><i class="fas fa-user-secret me-1"></i>Hidden</span>
                                                            <?php endif; ?>
                                                        </h6>
                                                        <span class="text-muted" style="font-size: 0.75rem;"><i class="far fa-calendar-alt me-1"></i> <?= $date_formatted ?></span>
                                                    </div>
                                                    <div>
                                                        <?= renderStars($fb['rating']) ?>
                                                    </div>
                                                </div>
                                                
                                                <div class="mb-2 mt-2">
                                                    <span class="subject-badge"><?= htmlspecialchars($fb['subject_code']) ?></span>
                                                    <span class="text-muted small ms-1 fw-medium d-none d-sm-inline">- <?= htmlspecialchars($fb['subject_name']) ?></span>
                                                </div>

                                                <?php if(!empty($fb['comments'])): ?>
                                                    <div class="comment-text bg-light p-3 rounded-3 border border-secondary border-opacity-10">
                                                        "<?= nl2br(htmlspecialchars($fb['comments'])) ?>"
                                                    </div>
                                                <?php else: ?>
                                                    <div class="text-muted small mt-2 fst-italic opacity-50">No additional comments provided.</div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Sidebar toggle logic
    document.getElementById('menu-toggle').addEventListener('click', function(e) {
        e.preventDefault();
        document.getElementById('wrapper').classList.toggle('toggled');
        const sidebar = document.getElementById("sidebar-wrapper");
        if(sidebar) sidebar.classList.toggle("active");
    });
</script>

</body>
</html>