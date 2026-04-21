<?php
// top_navbar.php

// Ensure session is started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. Get User Details
$nav_user_name = $_SESSION['full_name'] ?? 'User';
$nav_role = ucfirst($_SESSION['role'] ?? 'Guest');
$nav_initial = strtoupper(substr($nav_user_name, 0, 1));

// 2. Set Defaults for Titles (if not set by the parent page)
$nav_title = isset($page_title) ? $page_title : 'GeoTrack';
$nav_subtitle = isset($page_subtitle) ? $page_subtitle : '';
?>

<style>
    /* Navbar Specific Styles */
    .top-navbar {
        background: white;
        border-bottom: 1px solid #f1f5f9;
        padding: 1rem 1.5rem;
        position: sticky;
        top: 0;
        z-index: 1000;
        transition: all 0.3s ease;
    }

    .nav-profile-text {
        line-height: 1.2;
        text-align: right;
    }

    .nav-avatar {
        width: 40px;
        height: 40px;
        background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
        color: white;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 700;
        font-size: 1.1rem;
        box-shadow: 0 2px 5px rgba(79, 70, 229, 0.2);
    }

    /* Mobile Toggle Button */
    .nav-toggle-btn {
        width: 40px;
        height: 40px;
        display: flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #e2e8f0;
        background: white;
        color: #64748b;
        border-radius: 50%;
        transition: all 0.2s;
    }
    
    .nav-toggle-btn:hover {
        background: #f8fafc;
        color: #4f46e5;
    }
</style>

<nav class="navbar navbar-light top-navbar">
    <div class="d-flex align-items-center w-100 gap-3">
        
        <button class="btn nav-toggle-btn d-md-none shadow-sm" id="menu-toggle">
            <i class="fas fa-bars"></i>
        </button>

        <div class="d-flex flex-column me-auto overflow-hidden">
            <h5 class="fw-bold text-dark m-0 text-truncate"><?php echo htmlspecialchars($nav_title); ?></h5>
            <?php if (!empty($nav_subtitle)): ?>
                <p class="text-muted small m-0 text-truncate"><?php echo htmlspecialchars($nav_subtitle); ?></p>
            <?php endif; ?>
        </div>
        
        <div class="ms-auto d-flex align-items-center gap-3">
            <div class="nav-profile-text d-none d-md-block">
                <div class="fw-bold small text-dark"><?php echo htmlspecialchars($nav_user_name); ?></div>
                <div class="text-muted" style="font-size: 0.75rem;"><?php echo htmlspecialchars($nav_role); ?></div>
            </div>
            <div class="nav-avatar">
                <?php echo $nav_initial; ?>
            </div>
        </div>
    </div>
</nav>