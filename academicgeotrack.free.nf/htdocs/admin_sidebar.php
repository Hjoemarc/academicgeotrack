<?php
// admin_sidebar.php

// Ensure session is started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Get the current page name
$current_page = basename($_SERVER['PHP_SELF']);
?>

<style>
    /* SIDEBAR VARIABLES (Clean/Light Theme) */
    :root {
        --sidebar-width: 280px;
        --primary-color: #3b82f6; /* Standard Blue */
        --primary-soft: #eff6ff;
        --text-main: #1e293b;     /* Dark Slate */
        --text-muted: #64748b;    /* Cool Gray */
        --hover-bg: #f8fafc;
        --sidebar-bg: #ffffff;
        --border-color: #e2e8f0;
        --font-family: 'Plus Jakarta Sans', 'Inter', sans-serif;
    }

    /* OVERLAY FOR MOBILE */
    #sidebar-overlay {
        position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
        background: rgba(15, 23, 42, 0.3); backdrop-filter: blur(2px);
        z-index: 1040; display: none; opacity: 0; transition: opacity 0.3s ease;
    }
    #sidebar-overlay.active { display: block; opacity: 1; }

    /* WRAPPER */
    #sidebar-wrapper {
        width: var(--sidebar-width);
        background: var(--sidebar-bg);
        border-right: 1px solid var(--border-color);
        height: 100vh;
        position: fixed; left: 0; top: 0;
        display: flex; flex-direction: column;
        transition: transform 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        z-index: 1050; 
        box-shadow: 4px 0 24px rgba(0,0,0,0.02);
        font-family: var(--font-family);
    }

    /* HEADER */
    .sidebar-heading {
        padding: 1.5rem 1.75rem;
        background: var(--sidebar-bg);
        border-bottom: 1px solid var(--border-color);
        display: flex; align-items: center; justify-content: space-between;
        flex-shrink: 0;
    }
    .brand-title { 
        font-size: 1.25rem; font-weight: 800; color: var(--text-main); 
        letter-spacing: -0.5px; display: flex; align-items: center; gap: 10px; 
    }
    .brand-icon { color: var(--primary-color); font-size: 1.25rem; }
    
    .sidebar-close-btn { color: var(--text-muted); background: none; border: none; font-size: 1.2rem; cursor: pointer; }

    /* SCROLL AREA */
    .sidebar-content { flex-grow: 1; overflow-y: auto; padding: 1.5rem 1rem; }
    
    /* CATEGORY HEADERS */
    .sidebar-category {
        font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.08em;
        color: var(--text-muted); font-weight: 700;
        padding: 0 1rem 0.75rem; margin-top: 1rem;
    }
    .sidebar-category:first-child { margin-top: 0; }

    /* NAV LINKS */
    .nav-link-custom {
        display: flex; align-items: center; gap: 12px;
        padding: 11px 16px;
        font-size: 0.9rem; font-weight: 500;
        color: var(--text-muted); text-decoration: none;
        transition: all 0.2s ease;
        border-radius: 8px;
        margin-bottom: 2px;
        border-left: 3px solid transparent;
    }
    .nav-link-custom:hover {
        background-color: var(--hover-bg);
        color: var(--primary-color);
    }
    .nav-link-custom.active {
        background-color: var(--primary-soft);
        color: var(--primary-color);
        font-weight: 700;
        border-left-color: var(--primary-color); /* Left accent border */
    }
    .nav-link-custom i { width: 20px; text-align: center; font-size: 1.05rem; opacity: 0.85; }
    .nav-link-custom.active i { opacity: 1; }

    /* FOOTER */
    .sidebar-footer { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); background: #fff; flex-shrink: 0; }
    .btn-logout-modern {
        display: flex; align-items: center; justify-content: center; gap: 10px;
        width: 100%; padding: 10px;
        border-radius: 8px;
        color: #ef4444; background-color: #fff;
        font-weight: 600; font-size: 0.9rem;
        text-decoration: none; transition: all 0.2s ease;
        border: 1px solid #fee2e2;
    }
    .btn-logout-modern:hover {
        background-color: #ef4444; color: white; border-color: #ef4444; 
        box-shadow: 0 4px 6px rgba(239, 68, 68, 0.15);
    }

    /* MOBILE TRANSITION */
    @media (max-width: 768px) {
        #sidebar-wrapper { transform: translateX(-100%); }
        #sidebar-wrapper.toggled { transform: translateX(0); }
    }
</style>

<div id="sidebar-overlay"></div>

<div id="sidebar-wrapper">
    <div class="sidebar-heading">
        <div class="brand-title">
            <i class="fas fa-shield-alt brand-icon"></i> GeoTrack <span class="badge bg-dark ms-2" style="font-size: 0.6em;">ADMIN</span>
        </div>
        <button class="sidebar-close-btn d-md-none" id="sidebar-close-btn">
            <i class="fas fa-times"></i>
        </button>
    </div>
    
    <div class="sidebar-content">
        
        <div class="sidebar-category">Overview</div>
        <a href="admin_dashboard.php" class="nav-link-custom <?php echo ($current_page == 'admin_dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-th-large"></i> Dashboard
        </a>

        <div class="sidebar-category">User Management</div>
        <a href="admin_user_management.php" class="nav-link-custom <?php echo ($current_page == 'admin_user_management.php') ? 'active' : ''; ?>">
            <i class="fas fa-users-cog"></i> Users & Roles
        </a>
        <a href="student_settings.php" class="nav-link-custom <?php echo ($current_page == 'student_settings.php') ? 'active' : ''; ?>">
            <i class="fas fa-user-graduate"></i> Students
        </a>
        <a href="admin_approve_teacher.php" class="nav-link-custom <?php echo ($current_page == 'admin_approve_teacher.php') ? 'active' : ''; ?>">
            <i class="fas fa-chalkboard-teacher"></i> Teachers
        </a>

        
        <div class="sidebar-category">System Data</div>
        <a href="admin_grade_components.php" class="nav-link-custom <?php echo ($current_page == 'admin_grade_components.php') ? 'active' : ''; ?>">
            <i class="fas fa-book"></i> Components
        </a>
       
        <a href="admin_enrollment_settings.php" class="nav-link-custom <?php echo ($current_page == 'admin_enrollment_settings.php') ? 'active' : ''; ?>">
            <i class="fas fa-user-plus"></i> Enrollment
        </a>

        <div class="sidebar-category">Monitoring</div>
<a href="geofence_audit.php" class="nav-link-custom <?php echo ($current_page == 'geofence_audit.php') ? 'active' : ''; ?>">
    <i class="fas fa-map-marked-alt"></i> Geofence Logs
</a>
<a href="admin_delete_device.php" class="nav-link-custom <?php echo ($current_page == 'admin_delete_device.php') ? 'active' : ''; ?>">
    <i class="fas fa-mobile-alt"></i> Device Revocation
</a>

        <div class="sidebar-category">Configuration</div>
<a href="admin_login_customization.php" class="nav-link-custom <?php echo ($current_page == 'admin_login_customization.php') ? 'active' : ''; ?>">
    <i class="fas fa-palette"></i> Customization
</a>
<a href="admin_settings.php" class="nav-link-custom <?php echo ($current_page == 'admin_settings.php') ? 'active' : ''; ?>">
    <i class="fas fa-cog"></i> System Settings
</a>


        <div class="sidebar-category">Communication</div>
        <a href="announcements.php" class="nav-link-custom <?php echo ($current_page == 'announcements.php') ? 'active' : ''; ?>">
            <i class="fas fa-bullhorn"></i> Announcements
        </a>
    </div>

    <div class="sidebar-footer">
        <a href="logout.php" class="btn-logout-modern">
            <i class="fas fa-sign-out-alt"></i> Sign Out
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

        overlay.addEventListener('click', closeSidebar);

        if(closeBtn) {
            closeBtn.addEventListener('click', function(e) {
                e.preventDefault();
                closeSidebar();
            });
        }

        if(toggleBtn) {
            toggleBtn.onclick = null; 
            toggleBtn.addEventListener('click', function(e) {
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