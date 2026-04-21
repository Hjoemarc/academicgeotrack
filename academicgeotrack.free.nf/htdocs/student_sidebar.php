<?php
// student_sidebar.php

// Ensure DB connection is available
require_once 'connection_db.php';
if (!isset($conn) && isset($GLOBALS['conn'])) $conn = $GLOBALS['conn'];

$current_page = basename($_SERVER['PHP_SELF']);
$student_name = $_SESSION['full_name'] ?? 'Guest';
$student_no   = $_SESSION['student_no'] ?? ''; 
$profile_initial = strtoupper(substr($student_name, 0, 1));
$year_section_display = "Student"; 
$profile_pic = ""; 
$overall_status = "No Records"; // Default enrollment status
$status_color = "secondary";

// --- CHECK IF GRADE PROJECTION IS ENABLED ---
$grade_projection_enabled = false;
if (isset($conn)) {
    $settings_sql = "SELECT setting_value FROM student_settings WHERE setting_key = 'enable_grade_projection' LIMIT 1";
    $settings_result = $conn->query($settings_sql);
    if ($settings_result && $settings_row = $settings_result->fetch_assoc()) {
        $grade_projection_enabled = $settings_row['setting_value'] == '1';
    }
}

// --- FETCH DATA ---
if (isset($_SESSION['user_id']) && isset($conn)) {
    $sb_uid = $_SESSION['user_id'];
    
    $stmt_sb = $conn->prepare("
        SELECT s.id as db_student_id, s.student_id, y.year_name, sec.section_name, u.profile_pic 
        FROM users u
        LEFT JOIN students s ON u.id = s.user_id
        LEFT JOIN years y ON s.year_id = y.id
        LEFT JOIN sections sec ON s.section_id = sec.id
        WHERE u.id = ?
    ");
    
    if ($stmt_sb) {
        $stmt_sb->bind_param("i", $sb_uid);
        $stmt_sb->execute();
        $res_sb = $stmt_sb->get_result()->fetch_assoc();
        
        if ($res_sb) {
            $year = $res_sb['year_name'] ?? '';
            $sect = $res_sb['section_name'] ?? '';
            $profile_pic = $res_sb['profile_pic'] ?? '';
            $db_stud_id = $res_sb['db_student_id'];
            
            if (!empty($res_sb['student_id'])) {
                $student_no = $res_sb['student_id'];
            }

            if(!empty($year) || !empty($sect)) {
                $year_section_display = "$year • $sect";
            }

            // ImageKit Transformation (Large Square optimization)
            if (!empty($profile_pic) && strpos($profile_pic, 'imagekit.io') !== false) {
                $profile_pic .= "?tr=w-300,h-300,fo-auto";
            }

            // --- FETCH OVERALL ENROLLMENT STATUS (SYNCED WITH DASHBOARD LOGIC) ---
            if ($db_stud_id) {
                $stat_check = $conn->prepare("
                    SELECT 
                        SUM(CASE WHEN status = 'Enrolled' THEN 1 ELSE 0 END) as enrolled_count,
                        SUM(CASE WHEN status = 'Dropped' THEN 1 ELSE 0 END) as dropped_count,
                        SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) as completed_count
                    FROM enrollments WHERE student_id = ?
                ");
                $stat_check->bind_param("i", $db_stud_id);
                $stat_check->execute();
                $stat_res = $stat_check->get_result()->fetch_assoc();

                if ($stat_res) {
                    if ($stat_res['enrolled_count'] > 0) {
                        $overall_status = "Active"; 
                        $status_color = "success";
                    } elseif ($stat_res['completed_count'] > 0 && $stat_res['dropped_count'] == 0) {
                        $overall_status = "Completed";
                        $status_color = "primary";
                    } elseif ($stat_res['dropped_count'] > 0 && $stat_res['enrolled_count'] == 0) {
                        $overall_status = "Dropped"; 
                        $status_color = "danger";
                    }
                }
                $stat_check->close();
            }
        }
        $stmt_sb->close();
    }
}

// --- COLORS ---
$zpsu_primary = '#4f46e5'; 
$zpsu_primary_hover = '#4338ca'; 
$zpsu_secondary = '#f59e0b'; 
$zpsu_bg_color = '#f8fafc'; 

if (isset($conn)) {
    $color_query = "SELECT setting_key, setting_value FROM login_customization WHERE setting_type = 'color' AND is_active = 1";
    $color_result = $conn->query($color_query);
    if ($color_result && $color_result->num_rows > 0) {
        while ($row = $color_result->fetch_assoc()) {
            if ($row['setting_key'] == 'primary_color') $zpsu_primary = $row['setting_value'];
            if ($row['setting_key'] == 'primary_hover') $zpsu_primary_hover = $row['setting_value'];
            if ($row['setting_key'] == 'secondary_color') $zpsu_secondary = $row['setting_value'];
            if ($row['setting_key'] == 'bg_color') $zpsu_bg_color = $row['setting_value'];
        }
    }
}

// Function to convert hex to rgba for the light background highlights
function hexToRgba($hex, $alpha = 0.1) {
    $hex = str_replace('#', '', $hex);
    if(strlen($hex) == 3) {
        $r = hexdec(substr($hex,0,1).substr($hex,0,1));
        $g = hexdec(substr($hex,1,1).substr($hex,1,1));
        $b = hexdec(substr($hex,2,1).substr($hex,2,1));
    } else {
        $r = hexdec(substr($hex,0,2));
        $g = hexdec(substr($hex,2,2));
        $b = hexdec(substr($hex,4,2));
    }
    return "rgba($r, $g, $b, $alpha)";
}
$primary_light = hexToRgba($zpsu_primary, 0.12);
$primary_ultralight = hexToRgba($zpsu_primary, 0.05);
?>

<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">

<style>
    :root {
        --sidebar-width: 280px;
        --primary-color: <?php echo htmlspecialchars($zpsu_primary); ?>;
        --primary-light: <?php echo $primary_light; ?>;
        --primary-ultralight: <?php echo $primary_ultralight; ?>;
        --text-main: #1e293b;
        --text-muted: #64748b;
        --bg-white: #ffffff;
        --bg-hover: #f1f5f9;
        --border-color: #e2e8f0;
    }

    /* WRAPPER */
    #sidebar-wrapper {
        font-family: 'Inter', sans-serif;
        width: var(--sidebar-width);
        background: var(--bg-white);
        border-right: 1px dashed var(--border-color); 
        height: 100vh;
        position: fixed;
        left: 0; top: 0;
        display: flex;
        flex-direction: column;
        transition: transform 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
        z-index: 1050; 
    }

    /* PREMIUM SQUIRCLE PROFILE SECTION */
    .sidebar-user-profile {
        padding: 35px 20px 20px;
        display: flex;
        flex-direction: column;
        align-items: center;
        border-bottom: 1px dashed var(--border-color);
        text-decoration: none;
    }
    
    .profile-img-wrap {
        position: relative;
        margin-bottom: 18px;
        padding: 5px;
        background: #fff;
        border-radius: 28px; 
        border: 2px solid var(--border-color);
        box-shadow: 0 10px 20px rgba(0,0,0,0.06);
        width: 110px; 
        height: 110px;
        display: flex; align-items: center; justify-content: center;
        transition: all 0.3s ease;
    }
    
    .sidebar-user-profile:hover .profile-img-wrap {
        border-color: var(--primary-color);
        transform: translateY(-4px);
        box-shadow: 0 15px 25px rgba(79, 70, 229, 0.15);
    }

    .sidebar-profile-img {
        width: 100%; height: 100%;
        object-fit: cover;
        border-radius: 22px; 
    }
    
    .avatar-placeholder {
        width: 100%; height: 100%;
        background: var(--primary-color);
        color: white;
        border-radius: 22px;
        display: flex; align-items: center; justify-content: center;
        font-size: 2.5rem; font-weight: 700; font-family: 'Outfit', sans-serif;
    }

    .user-info-text {
        display: flex;
        flex-direction: column;
        align-items: center;
        width: 100%;
    }
    
    .user-name-label {
        font-family: 'Outfit', sans-serif;
        font-size: 1.15rem; 
        font-weight: 800;
        color: var(--text-main);
        margin-bottom: 4px;
        text-align: center;
        white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        width: 100%;
    }
    
    .user-role-badge {
        font-size: 0.8rem; 
        color: var(--text-muted);
        font-weight: 500;
        text-align: center;
        margin-bottom: 10px;
    }
    
    .student-id-badge {
        font-size: 0.75rem; 
        color: var(--primary-color);
        background: var(--primary-light);
        padding: 5px 10px;
        border-radius: 10px;
        font-weight: 700;
        letter-spacing: 0.5px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .enrollment-status-badge {
        font-size: 0.7rem; 
        padding: 5px 10px;
        border-radius: 10px;
        font-weight: 800;
        letter-spacing: 0.5px;
        display: inline-flex;
        align-items: center;
        text-transform: uppercase;
    }

    /* NAVIGATION */
    .sidebar-content { 
        flex-grow: 1; 
        overflow-y: auto; 
        padding: 10px 12px 20px; 
    }
    
    /* Scrollbar Styling */
    .sidebar-content::-webkit-scrollbar { width: 4px; }
    .sidebar-content::-webkit-scrollbar-track { background: transparent; }
    .sidebar-content::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; }
    .sidebar-content::-webkit-scrollbar-thumb:hover { background: #94a3b8; }

    .sidebar-category {
        font-size: 0.65rem;
        text-transform: uppercase;
        letter-spacing: 1.5px;
        color: #94a3b8;
        font-weight: 700;
        margin: 20px 0 8px 15px;
        display: block;
    }
    .sidebar-category:first-child { margin-top: 5px; }

    .nav-link-custom {
        display: flex; align-items: center;
        padding: 10px 16px;
        color: #475569;
        text-decoration: none;
        font-size: 0.9rem; font-weight: 500;
        border-radius: 12px;
        transition: all 0.2s ease;
        margin-bottom: 4px;
    }

    .nav-link-custom i {
        width: 24px; font-size: 1.1rem;
        margin-right: 12px; text-align: center;
        color: #94a3b8;
        transition: all 0.2s ease;
    }

    /* Hover State */
    .nav-link-custom:hover:not(.disabled) {
        background-color: var(--bg-hover);
        color: var(--primary-color);
        transform: translateX(4px);
    }
    .nav-link-custom:hover i { color: var(--primary-color); transform: scale(1.1); }

    /* Active State (Pill Design) */
    .nav-link-custom.active {
        background-color: var(--primary-light);
        color: var(--primary-color);
        font-weight: 600;
    }
    .nav-link-custom.active i { color: var(--primary-color); opacity: 1; }
    
    /* Disabled State */
    .nav-link-custom.disabled {
        opacity: 0.5; cursor: not-allowed; background: transparent;
    }

    /* FOOTER */
    .sidebar-footer {
        padding: 15px 20px 25px;
        background: transparent;
        border-top: 1px dashed var(--border-color);
    }

    .btn-logout-custom {
        display: flex; align-items: center; justify-content: center;
        width: 100%; padding: 10px;
        border-radius: 12px;
        color: #64748b;
        background-color: #f8fafc;
        border: 1px solid #e2e8f0;
        font-weight: 600; font-size: 0.85rem;
        text-decoration: none; transition: all 0.2s ease;
    }

    .btn-logout-custom:hover {
        background-color: #ef4444; color: white;
        border-color: #ef4444;
        box-shadow: 0 4px 12px rgba(239, 68, 68, 0.25);
        transform: translateY(-2px);
    }
    .btn-logout-custom:hover i { color: white; }
    .btn-logout-custom i { margin-right: 8px; transition: color 0.2s; }

    /* OVERLAY & MOBILE */
    #sidebar-overlay {
        position: fixed; top: 0; left: 0;
        width: 100vw; height: 100vh;
        background: rgba(15, 23, 42, 0.4);
        backdrop-filter: blur(3px);
        z-index: 1040;
        display: none; opacity: 0;
        transition: opacity 0.3s ease;
    }
    #sidebar-overlay.active { display: block; opacity: 1; }

    @media (max-width: 991.98px) { 
        #sidebar-wrapper { transform: translateX(-100%); } 
        #sidebar-wrapper.toggled { transform: translateX(0); } 
    }
    
    /* Custom Toast */
    .custom-toast {
        position: fixed; bottom: 30px; left: 50%;
        transform: translateX(-50%) translateY(20px);
        background: #1e293b; color: white;
        padding: 12px 25px; border-radius: 50px;
        font-size: 0.9rem; font-weight: 500;
        box-shadow: 0 10px 25px rgba(0,0,0,0.2);
        z-index: 9999; opacity: 0;
        transition: all 0.4s cubic-bezier(0.68, -0.55, 0.27, 1.55);
        pointer-events: none;
        display: flex; align-items: center; gap: 8px;
    }
    .custom-toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
</style>

<div id="sidebar-overlay"></div>

<div id="sidebar-wrapper">
    <a href="student_profile.php" class="sidebar-user-profile text-decoration-none">
        <div class="profile-img-wrap">
            <?php if (!empty($profile_pic)): ?>
                <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="sidebar-profile-img">
            <?php else: ?>
                <div class="avatar-placeholder"><?php echo $profile_initial; ?></div>
            <?php endif; ?>
        </div>
        <div class="user-info-text">
            <span class="user-name-label"><?php echo htmlspecialchars($student_name); ?></span>
            <span class="user-role-badge"><?php echo htmlspecialchars($year_section_display); ?></span>
            
            <div class="d-flex align-items-center justify-content-center gap-2 flex-wrap">
                <?php if(!empty($student_no) && $student_no !== 'Not Linked'): ?>
                    <div class="student-id-badge">
                        <i class="fas fa-id-card"></i> 
                        <?php echo htmlspecialchars($student_no); ?>
                    </div>
                <?php endif; ?>
                
                <div class="enrollment-status-badge bg-<?php echo $status_color; ?> bg-opacity-10 text-<?php echo $status_color; ?> border border-<?php echo $status_color; ?> border-opacity-25 shadow-sm">
                    <?php echo $overall_status; ?>
                </div>
            </div>
        </div>
    </a>

    <div class="sidebar-content">
        <span class="sidebar-category">Main Menu</span>
        <a href="student_dashboard.php" class="nav-link-custom <?php echo ($current_page == 'student_dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-th-large"></i> <span>Dashboard</span>
        </a>
        <a href="student_schedule.php" class="nav-link-custom <?php echo ($current_page == 'student_schedule.php') ? 'active' : ''; ?>">
            <i class="fas fa-calendar-day"></i> <span>Today's Schedule</span>
        </a>
        <a href="student_todo.php" class="nav-link-custom <?php echo ($current_page == 'student_todo.php') ? 'active' : ''; ?>">
            <i class="fas fa-list-check"></i> <span>To-Do List</span>
        </a>
        <a href="student_announcements.php" class="nav-link-custom <?php echo ($current_page == 'student_announcements.php') ? 'active' : ''; ?>">
            <i class="fas fa-bullhorn"></i> <span>Announcements</span>
        </a>
		<a href="student_peer_reviewers.php" class="nav-link-custom <?php echo ($current_page == 'student_peer_reviewers.php') ? 'active' : ''; ?>">
    <i class="fas fa-book-reader"></i> <span>Peer Reviewers</span>
	</a>
        <span class="sidebar-category">Institution & Feedback</span>
        <a href="acknowledge_mvg.php" class="nav-link-custom <?php echo ($current_page == 'acknowledge_mvg.php') ? 'active' : ''; ?>">
            <i class="fas fa-university"></i> <span>Mission & Vision</span>
        </a>
        <a href="student_feedback.php" class="nav-link-custom <?php echo ($current_page == 'student_feedback.php') ? 'active' : ''; ?>">
            <i class="fas fa-comment-dots"></i> <span>Course Feedback</span>
        </a>
        <a href="student_voting.php" class="nav-link-custom <?php echo ($current_page == 'student_voting.php') ? 'active' : ''; ?>">
    <i class="fas fa-vote-yea"></i> <span>Class Awards</span>
</a>
        
        <a href="view_voting_tally.php" class="nav-link-custom <?php echo ($current_page == 'view_voting_tally.php') ? 'active' : ''; ?>">
    <i class="fas fa-chart-pie"></i> <span>Voting Results</span>
</a>

        <span class="sidebar-category">Academics</span>
        <a href="student_grade_summary.php" class="nav-link-custom <?php echo ($current_page == 'student_grade_summary.php') ? 'active' : ''; ?>">
            <i class="fas fa-graduation-cap"></i> <span>Grade Summary</span>
        </a>
        <a href="student_score_summary.php" class="nav-link-custom <?php echo ($current_page == 'student_score_summary.php') ? 'active' : ''; ?>">
            <i class="fas fa-clipboard-list"></i> <span>Score Summary</span>
        </a>
        
        <a href="top_students.php" class="nav-link-custom <?php echo ($current_page == 'top_students.php') ? 'active' : ''; ?>">
    <i class="fas fa-trophy"></i> <span>Academic Ranking</span>
</a>
        
        <?php if ($grade_projection_enabled): ?>
            <a href="grade_calculator.php" class="nav-link-custom <?php echo ($current_page == 'grade_calculator.php') ? 'active' : ''; ?>">
                <i class="fas fa-calculator"></i> <span>Grade Calculator</span>
            </a>
        <?php else: ?>
            <div class="nav-link-custom disabled" id="disabled-calc-link">
                <i class="fas fa-lock"></i> 
                <span>Grade Calculator</span>
                <i class="fas fa-ban ms-auto" style="font-size: 0.8rem; opacity: 0.5; margin-right: 0;"></i>
            </div>
        <?php endif; ?>

        <span class="sidebar-category">Attendance</span>
        <a href="file_attendance.php" class="nav-link-custom <?php echo ($current_page == 'file_attendance.php') ? 'active' : ''; ?>">
            <i class="fas fa-map-marked-alt"></i> <span>Clock In</span>
        </a>
        <a href="student_attendance_history.php" class="nav-link-custom <?php echo ($current_page == 'student_attendance_history.php') ? 'active' : ''; ?>">
            <i class="fas fa-history"></i> <span>History</span>
        </a>
        <a href="student_absences.php" class="nav-link-custom <?php echo ($current_page == 'student_absences.php') ? 'active' : ''; ?>">
            <i class="fas fa-envelope-open-text"></i> <span>Absence Requests</span>
        </a>

        <span class="sidebar-category">Account Settings</span>
        <a href="student_profile.php" class="nav-link-custom <?php echo ($current_page == 'student_profile.php') ? 'active' : ''; ?>">
            <i class="fas fa-user-cog"></i> <span>My Profile</span>
        </a>
    </div>

    <div class="sidebar-footer">
        <a href="logout.php" class="btn-logout-custom">
            <i class="fas fa-sign-out-alt"></i> <span>Sign Out</span>
        </a>
    </div>
</div>

<script>
    document.addEventListener("DOMContentLoaded", function() {
        const wrapper = document.getElementById('sidebar-wrapper');
        const overlay = document.getElementById('sidebar-overlay');
        const toggleBtn = document.getElementById('menu-toggle'); 
        const openBtnMobile = document.getElementById('open-sidebar-mobile');

        function closeSidebar() { 
            wrapper.classList.remove('toggled'); 
            overlay.classList.remove('active'); 
        }
        
        function openSidebar() { 
            wrapper.classList.add('toggled'); 
            overlay.classList.add('active'); 
        }

        if(overlay) overlay.addEventListener('click', closeSidebar);
        
        if(openBtnMobile) {
            openBtnMobile.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                openSidebar();
            });
        }
        
        if(toggleBtn) {
            const newBtn = toggleBtn.cloneNode(true);
            toggleBtn.parentNode.replaceChild(newBtn, toggleBtn);
            newBtn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                if (wrapper.classList.contains('toggled')) closeSidebar();
                else openSidebar();
            });
        }

        const disabledLink = document.getElementById('disabled-calc-link');
        if(disabledLink) {
            disabledLink.addEventListener('click', function(e) {
                e.preventDefault();
                showToast('Grade projection is currently disabled by admin.');
            });
        }

        function showToast(message) {
            const existing = document.querySelector('.custom-toast');
            if(existing) existing.remove();

            const toast = document.createElement('div');
            toast.className = 'custom-toast';
            toast.innerHTML = `<i class="fas fa-info-circle"></i> <span>${message}</span>`;
            document.body.appendChild(toast);

            requestAnimationFrame(() => { toast.classList.add('show'); });

            setTimeout(() => {
                toast.classList.remove('show');
                setTimeout(() => { toast.remove(); }, 400);
            }, 3000);
        }
    });
</script>