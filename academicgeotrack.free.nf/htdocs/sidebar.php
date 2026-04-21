<?php
// sidebar.php

// Ensure session is started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Get the current page name
$current_page = basename($_SERVER['PHP_SELF']);
$role = $_SESSION['role'] ?? 'teacher'; 

// FETCH USER DATA with Fallback
$default_avatar = 'https://i.ibb.co/4pDNDk1/default-avatar.png';
$profile_pic = !empty($_SESSION['profile_pic']) ? $_SESSION['profile_pic'] : $default_avatar;
$full_name = $_SESSION['full_name'] ?? 'User';

// Default Colors - Optimized for the new design
$primary_color = '#0096c7';
$primary_hover = '#0077a3'; 
$secondary_color = '#64748b'; // Slate gray for better text contrast

// Check if a database connection already exists
$colors_fetched = false;
if (isset($conn) && $conn instanceof mysqli) {
    try {
        if (@$conn->ping()) {
            $query = "SELECT setting_key, setting_value FROM login_customization WHERE setting_key IN ('primary_color', 'primary_hover', 'secondary_color')";
            $result = $conn->query($query);
            
            if ($result && $result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    $key = $row['setting_key'];
                    $value = $row['setting_value'];
                    if ($key === 'primary_color') $primary_color = $value;
                    elseif ($key === 'primary_hover') $primary_hover = $value;
                    elseif ($key === 'secondary_color') $secondary_color = $value;
                }
                $result->free();
                $colors_fetched = true;
            }
        }
    } catch (Exception $e) {
        error_log("Sidebar color fetch error: " . $e->getMessage());
    }
}

// Session fallback for colors
if (!$colors_fetched && isset($_SESSION['sidebar_colors'])) {
    $colors = $_SESSION['sidebar_colors'];
    $primary_color = $colors['primary_color'] ?? $primary_color;
    $primary_hover = $colors['primary_hover'] ?? $primary_hover;
    $secondary_color = $colors['secondary_color'] ?? $secondary_color;
}

// Store colors
$_SESSION['sidebar_colors'] = [
    'primary_color' => $primary_color,
    'primary_hover' => $primary_hover,
    'secondary_color' => $secondary_color
];
?>

<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">

<style>
    /* MODERN SIDEBAR VARIABLES */
    :root {
        --sidebar-width: 280px;
        --primary-color: <?php echo htmlspecialchars($primary_color); ?>;
        --primary-light: <?php echo htmlspecialchars($primary_color); ?>15; /* 15% opacity */
        --primary-hover: <?php echo htmlspecialchars($primary_hover); ?>;
        --text-main: #334155;
        --text-muted: #94a3b8;
        --bg-white: #ffffff;
        --bg-hover: #f8fafc;
        --border-color: #e2e8f0;
        --font-family: 'Poppins', sans-serif;
    }

    /* BASE STYLES */
    #sidebar-wrapper {
        font-family: var(--font-family);
        width: var(--sidebar-width);
        background: var(--bg-white);
        border-right: 1px solid var(--border-color);
        height: 100vh;
        position: fixed;
        left: 0;
        top: 0;
        display: flex;
        flex-direction: column;
        transition: transform 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
        z-index: 1050; 
        box-shadow: 0 0 20px rgba(0,0,0,0.03);
    }

    /* PROFILE SECTION */
    .sidebar-user-profile {
        padding: 30px 20px 25px;
        display: flex;
        flex-direction: column;
        align-items: center;
        background: linear-gradient(to bottom, #ffffff, #fafbfc);
        border-bottom: 1px solid var(--border-color);
    }
    
    .profile-img-wrap {
        position: relative;
        margin-bottom: 15px;
        padding: 4px;
        background: #fff;
        border-radius: 50%;
        border: 1px solid var(--border-color);
        box-shadow: 0 4px 10px rgba(0,0,0,0.06);
    }

    .sidebar-profile-img {
        width: 90px;
        height: 90px;
        object-fit: cover;
        border-radius: 50%;
        display: block;
    }

    .user-info { text-align: center; }
    
    .user-name-label {
        font-size: 1rem;
        font-weight: 600;
        color: var(--text-main);
        display: block;
        margin-bottom: 2px;
    }
    
    .user-role-badge {
        font-size: 0.75rem;
        background: var(--primary-light);
        color: var(--primary-color);
        padding: 4px 12px;
        border-radius: 20px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        display: inline-block;
    }

    /* NAVIGATION CONTENT */
    .sidebar-content { 
        flex-grow: 1; 
        overflow-y: auto; 
        padding: 20px 15px;
    }

    /* Custom Scrollbar for Webkit */
    .sidebar-content::-webkit-scrollbar { width: 5px; }
    .sidebar-content::-webkit-scrollbar-track { background: transparent; }
    .sidebar-content::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; }
    .sidebar-content::-webkit-scrollbar-thumb:hover { background: #94a3b8; }

    /* CATEGORIES */
    .sidebar-category {
        font-size: 0.7rem;
        text-transform: uppercase;
        letter-spacing: 1.2px;
        color: var(--text-muted);
        font-weight: 700;
        margin: 20px 0 8px 12px;
        display: block;
    }
    .sidebar-category:first-child { margin-top: 5px; }

    /* LINKS */
    .nav-link-custom {
        display: flex;
        align-items: center;
        padding: 11px 16px;
        color: #64748b;
        text-decoration: none;
        font-size: 0.9rem;
        font-weight: 500;
        border-radius: 10px;
        transition: all 0.2s ease;
        margin-bottom: 4px;
        border: 1px solid transparent;
    }

    .nav-link-custom i {
        width: 24px;
        font-size: 1.1rem;
        margin-right: 12px;
        text-align: center;
        transition: color 0.2s;
    }

    .nav-link-custom:hover {
        background-color: var(--bg-hover);
        color: var(--primary-color);
        transform: translateX(3px);
    }

    .nav-link-custom.active {
        background-color: var(--primary-light);
        color: var(--primary-color);
        font-weight: 600;
    }
    
    .nav-link-custom.active i {
        color: var(--primary-color);
    }

    /* FOOTER */
    .sidebar-footer {
        padding: 15px 20px;
        border-top: 1px solid var(--border-color);
        background: #fff;
    }

    .btn-logout-custom {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        padding: 10px;
        border-radius: 10px;
        color: #ef4444; /* Red 500 */
        background-color: transparent;
        border: 1px solid #fee2e2;
        font-weight: 500;
        font-size: 0.9rem;
        text-decoration: none;
        transition: all 0.2s;
    }

    .btn-logout-custom:hover {
        background-color: #ef4444;
        color: white;
        border-color: #ef4444;
        box-shadow: 0 4px 6px rgba(239, 68, 68, 0.2);
    }
    
    .btn-logout-custom i { margin-right: 8px; }

    /* MOBILE OVERLAY */
    #sidebar-overlay {
        position: fixed;
        top: 0; left: 0;
        width: 100vw; height: 100vh;
        background: rgba(15, 23, 42, 0.4); /* Slate 900 with opacity */
        backdrop-filter: blur(2px);
        z-index: 1040;
        display: none;
        opacity: 0;
        transition: opacity 0.3s ease;
    }
    #sidebar-overlay.active { display: block; opacity: 1; }

    @media (max-width: 768px) { 
        #sidebar-wrapper { transform: translateX(-100%); } 
        #sidebar-wrapper.toggled { transform: translateX(0); } 
    }
</style>

<div id="sidebar-overlay"></div>

<div id="sidebar-wrapper">
    <div class="sidebar-user-profile">
        <div class="profile-img-wrap">
            <img src="<?php echo htmlspecialchars($profile_pic); ?>" 
                 alt="Profile" 
                 class="sidebar-profile-img"
                 onerror="this.onerror=null; this.src='<?php echo $default_avatar; ?>';">
        </div>
        <div class="user-info">
            <span class="user-name-label"><?php echo htmlspecialchars($full_name); ?></span>
            <span class="user-role-badge"><?php echo ucfirst($role); ?></span>
        </div>
    </div>
    
    <div class="sidebar-content">
        
        <span class="sidebar-category">Main</span>
        <a href="<?php echo ($role == 'admin') ? 'admin_dashboard.php' : 'teacher_dashboard.php'; ?>" 
           class="nav-link-custom <?php echo ($current_page == 'admin_dashboard.php' || $current_page == 'teacher_dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-th-large"></i> <span>Dashboard</span>
        </a>

        <span class="sidebar-category">Academics</span>
        <a href="manage_enrollment.php" class="nav-link-custom <?php echo ($current_page == 'manage_enrollment.php') ? 'active' : ''; ?>">
            <i class="fas fa-user-plus"></i> <span>Enrollment</span>
        </a>
        <a href="manage_acknowledgments.php" class="nav-link-custom <?php echo ($current_page == 'manage_acknowledgments.php') ? 'active' : ''; ?>">
            <i class="fas fa-file-signature"></i> <span>Acknowledgments</span>
        </a>
        <a href="manage_subjects.php" class="nav-link-custom <?php echo ($current_page == 'manage_subjects.php') ? 'active' : ''; ?>">
            <i class="fas fa-book"></i> <span>Subjects</span>
        </a>
        <a href="manage_schedules.php" class="nav-link-custom <?php echo ($current_page == 'manage_schedules.php') ? 'active' : ''; ?>">
            <i class="fas fa-calendar-alt"></i> <span>Schedules</span>
        </a>
        
        <a href="top_students.php" class="nav-link-custom <?php echo ($current_page == 'top_students.php') ? 'active' : ''; ?>">
    <i class="fas fa-trophy"></i> <span>Academic Ranking</span>
</a>

        <span class="sidebar-category">Classroom</span>
        <a href="input_detail_scores.php" class="nav-link-custom <?php echo ($current_page == 'input_detail_scores.php') ? 'active' : ''; ?>">
            <i class="fas fa-pen-fancy"></i> <span>Input Scores</span>
        </a>
        <a href="gradeviewer.php" class="nav-link-custom <?php echo ($current_page == 'gradeviewer.php') ? 'active' : ''; ?>">
            <i class="fas fa-chart-bar"></i> <span>Grade Report</span>
        </a>
        <a href="view_attendance.php" class="nav-link-custom <?php echo ($current_page == 'view_attendance.php') ? 'active' : ''; ?>">
            <i class="fas fa-clipboard-check"></i> <span>Attendance Viewer</span>
        </a>
        <a href="teacher_attendance_summary.php" class="nav-link-custom <?php echo ($current_page == 'teacher_attendance_summary.php') ? 'active' : ''; ?>">
            <i class="fas fa-list-alt"></i> <span>Attendance Summary</span>
        </a>
        <a href="manage_absences.php" class="nav-link-custom <?php echo ($current_page == 'manage_absences.php') ? 'active' : ''; ?>">
            <i class="fas fa-user-clock"></i> <span>Absences Requests</span>
        </a>
        <a href="grade_periods.php" class="nav-link-custom <?php echo ($current_page == 'grade_periods.php') ? 'active' : ''; ?>">
            <i class="fas fa-hourglass-half"></i> <span>Grade Periods</span>
        </a>
        <a href="manage_component.php" class="nav-link-custom <?php echo ($current_page == 'manage_component.php') ? 'active' : ''; ?>">
            <i class="fas fa-percentage"></i> <span>Components</span>
        </a>

        <span class="sidebar-category">Security & Geo</span>
        <a href="set_geolocation.php" class="nav-link-custom <?php echo ($current_page == 'set_geolocation.php') ? 'active' : ''; ?>">
            <i class="fas fa-map-marked-alt"></i> <span>Geolocation</span>
        </a>
        <a href="detect_cheaters.php" class="nav-link-custom <?php echo ($current_page == 'detect_cheaters.php') ? 'active' : ''; ?>">
            <i class="fas fa-shield-alt"></i> <span>Geofence Audit</span>
        </a>
        <a href="manage_devices.php" class="nav-link-custom <?php echo ($current_page == 'manage_devices.php') ? 'active' : ''; ?>">
            <i class="fas fa-mobile-alt"></i> <span>Manage Devices</span>
        </a>
        <a href="teacher_attendance_config.php" class="nav-link-custom <?php echo ($current_page == 'teacher_attendance_config.php') ? 'active' : ''; ?>">
            <i class="fas fa-cog"></i> <span>Settings</span>
        </a>

        <span class="sidebar-category">Communication</span>
        <a href="manage_announcements.php" class="nav-link-custom <?php echo ($current_page == 'manage_announcements.php') ? 'active' : ''; ?>">
            <i class="fas fa-bullhorn"></i> <span>Announcements</span>
        </a>
        
        <a href="view_feedback.php" class="nav-link-custom <?php echo ($current_page == 'view_feedback.php') ? 'active' : ''; ?>">
            <i class="fas fa-comment-dots"></i> <span>Course Feedback</span>
        </a>
        
        <a href="register_rfid.php" class="nav-link-custom <?php echo ($current_page == 'register_rfid.php') ? 'active' : ''; ?>">
            <i class="fas fa-wifi"></i> <span>Assign RFID</span>
        </a>
        <a href="manage_awards.php" class="nav-link-custom <?php echo ($current_page == 'manage_awards.php') ? 'active' : ''; ?>">
    <i class="fas fa-award"></i> <span>Manage Awards</span>
</a>
        
        <a href="view_voting_tally.php" class="nav-link-custom <?php echo ($current_page == 'view_voting_tally.php') ? 'active' : ''; ?>">
    <i class="fas fa-chart-pie"></i> <span>Voting Tallies</span>
</a>
        
        <a href="view_audit_trail.php" class="nav-link-custom <?php echo ($current_page == 'view_audit_trail.php') ? 'active' : ''; ?>">
            <i class="fas fa-history"></i> <span>Audit Trails</span>
        </a>
        
        <?php if ($role === 'admin'): ?>
            <span class="sidebar-category" style="color: #ef4444;">Administration</span>
            <a href="user_management.php" class="nav-link-custom <?php echo ($current_page == 'user_management.php') ? 'active' : ''; ?>">
                <i class="fas fa-users-cog"></i> <span>User Management</span>
            </a>
        <?php endif; ?>
    </div>

    <div class="sidebar-footer">
        <a href="logout.php" class="btn-logout-custom">
            <i class="fas fa-sign-out-alt"></i> <span>Log Out</span>
        </a>
    </div>
</div>

<script>
    document.addEventListener("DOMContentLoaded", function() {
        const wrapper = document.getElementById('sidebar-wrapper');
        const overlay = document.getElementById('sidebar-overlay');
        const closeBtn = document.getElementById('sidebar-close-btn');
        const toggleBtn = document.getElementById('menu-toggle');

        function closeSidebar() { 
            wrapper.classList.remove('toggled'); 
            overlay.classList.remove('active'); 
        }
        
        function openSidebar() { 
            wrapper.classList.add('toggled'); 
            overlay.classList.add('active'); 
        }

        if(overlay) {
            overlay.addEventListener('click', closeSidebar);
        }
        
        // Handle external close buttons if they exist
        if(closeBtn) {
            closeBtn.addEventListener('click', function(e) { 
                e.preventDefault(); 
                closeSidebar(); 
            });
        }
        
        // Handle external toggle buttons
        if(toggleBtn) {
            // Clone to remove old listeners
            const newBtn = toggleBtn.cloneNode(true);
            toggleBtn.parentNode.replaceChild(newBtn, toggleBtn);
            
            newBtn.addEventListener('click', function(e) {
                e.preventDefault(); 
                e.stopPropagation();
                if (wrapper.classList.contains('toggled')) {
                    closeSidebar();
                } else {
                    openSidebar();
                }
            });
        }
    });
</script>