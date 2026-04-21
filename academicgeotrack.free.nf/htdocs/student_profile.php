<?php
// student_profile.php
session_start();

// --- CONFIGURATION & ERROR HANDLING ---
ini_set('display_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

// --- AUTHENTICATION CHECK ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit();
}

require_once 'connection_db.php';

$user_id = $_SESSION['user_id'];
$success_msg = "";
$error_msg = "";
$update_success = false;

// --- CHECK IF PHOTO UPDATE IS ALLOWED (SECURITY CHECK) ---
$allow_photo_update = true; // Default to true if setting doesn't exist yet
if (isset($conn)) {
    $settings_sql = "SELECT setting_value FROM student_settings WHERE setting_key = 'allow_profile_pic_update' LIMIT 1";
    $settings_result = $conn->query($settings_sql);
    if ($settings_result && $settings_row = $settings_result->fetch_assoc()) {
        $allow_photo_update = ($settings_row['setting_value'] == '1');
    }
}

// --- FETCH LOGIN CUSTOMIZATION COLORS ---
$color_settings = [];
$color_stmt = $conn->prepare("SELECT setting_key, setting_value FROM login_customization WHERE setting_type = 'color' AND is_active = 1");
$color_stmt->execute();
$color_result = $color_stmt->get_result();
while ($row = $color_result->fetch_assoc()) {
    $color_settings[$row['setting_key']] = $row['setting_value'];
}

// Set colors
$primary_color = $color_settings['primary_color'] ?? '#b51a00'; 
$primary_hover = $color_settings['primary_hover'] ?? '#8e1400';
$secondary_color = $color_settings['secondary_color'] ?? '#ebb800';

// --- HELPER FUNCTION: RESIZE AND FIX EXIF ROTATION ---
function resizeImage($file_tmp, $max_width = 500, $max_height = 500) {
    $info = getimagesize($file_tmp);
    if (!$info) return file_get_contents($file_tmp);
    
    list($width, $height, $type) = $info;
    $src = imagecreatefromstring(file_get_contents($file_tmp));
    
    if (!$src) return file_get_contents($file_tmp);

    // Fix EXIF Orientation for JPEGs (Mobile Photo Rotation Fix)
    if ($type == IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($file_tmp);
        if ($exif && isset($exif['Orientation'])) {
            switch ($exif['Orientation']) {
                case 3:
                    $src = imagerotate($src, 180, 0);
                    break;
                case 6:
                    $src = imagerotate($src, -90, 0);
                    $tmp = $width; $width = $height; $height = $tmp;
                    break;
                case 8:
                    $src = imagerotate($src, 90, 0);
                    $tmp = $width; $width = $height; $height = $tmp;
                    break;
            }
        }
    }
    
    // Calculate new dimensions
    $ratio = $width / $height;
    if ($width > $max_width || $height > $max_height) {
        if ($max_width / $max_height > $ratio) {
            $max_width = $max_height * $ratio;
        } else {
            $max_height = $max_width / $ratio;
        }
    } else {
        $max_width = $width;
        $max_height = $height;
    }

    $dst = imagecreatetruecolor(round($max_width), round($max_height));
    
    // Preserve transparency for PNGs
    if ($type == IMAGETYPE_PNG) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
        imagefilledrectangle($dst, 0, 0, round($max_width), round($max_height), $transparent);
    }

    imagecopyresampled($dst, $src, 0, 0, 0, 0, round($max_width), round($max_height), $width, $height);
    
    ob_start();
    if ($type == IMAGETYPE_PNG) {
        imagepng($dst);
    } else {
        imagejpeg($dst, null, 85); // Compress JPEG to 85%
    }
    $data = ob_get_clean();
    
    imagedestroy($src);
    imagedestroy($dst);
    
    return $data;
}

// --- HANDLE UPDATES ---
// 1. Profile Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $full_name = trim($_POST['full_name']);
    $email = trim($_POST['email']);
    $gender = $_POST['gender'];
    $year_id = $_POST['year_id'];
    $section_id = $_POST['section_id'];
    
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_msg = "Please enter a valid email address.";
    } else {
        $stmt_check = $conn->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $stmt_check->bind_param("si", $email, $user_id);
        $stmt_check->execute();
        
        if ($stmt_check->get_result()->num_rows > 0) {
            $error_msg = "Email address is already in use.";
        } else {
            $stmt_upd = $conn->prepare("UPDATE users SET full_name = ?, email = ? WHERE id = ?");
            $stmt_upd->bind_param("ssi", $full_name, $email, $user_id);
            
            $stmt_student = $conn->prepare("UPDATE students SET full_name = ?, email = ?, gender = ?, year_id = ?, section_id = ? WHERE user_id = ?");
            $stmt_student->bind_param("sssiii", $full_name, $email, $gender, $year_id, $section_id, $user_id);
            
            if ($stmt_upd->execute() && $stmt_student->execute()) {
                $_SESSION['full_name'] = $full_name; // Update session name immediately
                $success_msg = "Profile updated successfully!";
                $update_success = true;
            } else {
                $error_msg = "Failed to update profile.";
            }
        }
    }
}

// 2. Photo Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_photo'])) {
    
    // BACKEND SECURITY CHECK: Reject post if disabled by admin
    if (!$allow_photo_update) {
        $error_msg = "Profile photo updates are currently disabled by the administrator for security purposes.";
    } else {
        // Get info for Naming & Deletion
        $col_check = $conn->query("SHOW COLUMNS FROM users LIKE 'imagekit_file_id'");
        $has_file_id_col = $col_check->num_rows > 0;

        $sql = "SELECT u.full_name, " . ($has_file_id_col ? "u.imagekit_file_id" : "NULL as imagekit_file_id") . ", s.section_name 
                FROM users u 
                JOIN students st ON u.id = st.user_id 
                LEFT JOIN sections s ON st.section_id = s.id 
                WHERE u.id = ?";
        
        $info_q = $conn->prepare($sql);
        $info_q->bind_param("i", $user_id);
        $info_q->execute();
        $curr_info = $info_q->get_result()->fetch_assoc();
        
        $sanitized_name = preg_replace('/[^A-Za-z0-9]/', '_', $curr_info['full_name']);
        $section_suffix = $curr_info['section_name'] ? preg_replace('/[^A-Za-z0-9]/', '', $curr_info['section_name']) : 'NoSec';
        $filename = $sanitized_name . '_' . $section_suffix . '_' . time() . '.jpg';

        $imageData = null;
        if (!empty($_POST['camera_data'])) {
            $imageData = $_POST['camera_data'];
        } elseif (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] == 0) {
            $imageData = base64_encode(resizeImage($_FILES['profile_image']['tmp_name']));
        } else {
            $error_msg = "Please select an image.";
        }

        if ($imageData && empty($error_msg)) {
            $private_key = "private_J9Zh/3Sh1mbH3zGRKhxkeLidlYk=" . ":"; 
            
            // Delete Old File from ImageKit
            if ($has_file_id_col && !empty($curr_info['imagekit_file_id'])) {
                $del_ch = curl_init();
                curl_setopt($del_ch, CURLOPT_URL, "https://api.imagekit.io/v1/files/" . $curr_info['imagekit_file_id']);
                curl_setopt($del_ch, CURLOPT_CUSTOMREQUEST, "DELETE");
                curl_setopt($del_ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($del_ch, CURLOPT_USERPWD, $private_key);
                curl_exec($del_ch);
                curl_close($del_ch);
            }

            // Upload New File
            $upload_url = "https://upload.imagekit.io/api/v1/files/upload";
            if (strpos($imageData, 'base64,') !== false) {
                $imageData = substr($imageData, strpos($imageData, ',') + 1);
            }

            $post_fields = [
                'file' => $imageData,
                'fileName' => $filename,
                'useUniqueFileName' => 'true',
                'folder' => '/profile_pics/'
            ];

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $upload_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
            curl_setopt($ch, CURLOPT_USERPWD, $private_key);

            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($http_code === 200) {
                $ik_result = json_decode($response, true);
                if (isset($ik_result['url'])) { 
                    $new_url = $ik_result['url'] . "?t=" . time(); 
                    $new_file_id = $ik_result['fileId'];

                    if ($has_file_id_col) {
                        $stmt_upd = $conn->prepare("UPDATE users SET profile_pic = ?, imagekit_file_id = ? WHERE id = ?");
                        $stmt_upd->bind_param("ssi", $new_url, $new_file_id, $user_id);
                    } else {
                        $stmt_upd = $conn->prepare("UPDATE users SET profile_pic = ? WHERE id = ?");
                        $stmt_upd->bind_param("si", $new_url, $user_id);
                    }

                    if ($stmt_upd->execute()) {
                        $success_msg = "Profile photo updated successfully!";
                        $update_success = true;
                    }
                }
            } else {
                $error_msg = "Image upload failed. Please try again.";
            }
        }
    }
}

// 3. Password Change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current = $_POST['current_password'];
    $new = $_POST['new_password'];
    $confirm = $_POST['confirm_password'];
    
    $stmt_pass = $conn->prepare("SELECT password FROM users WHERE id = ?");
    $stmt_pass->bind_param("i", $user_id);
    $stmt_pass->execute();
    $stmt_pass->bind_result($hash);
    $stmt_pass->fetch();
    $stmt_pass->close();
    
    if (!password_verify($current, $hash)) {
        $error_msg = "Incorrect current password.";
    } elseif ($new !== $confirm) {
        $error_msg = "New passwords do not match.";
    } elseif (strlen($new) < 8) {
        $error_msg = "New password must be at least 8 characters.";
    } else {
        $new_hash = password_hash($new, PASSWORD_DEFAULT);
        $stmt_up = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
        $stmt_up->bind_param("si", $new_hash, $user_id);
        if ($stmt_up->execute()) {
            $success_msg = "Password changed successfully!";
            $update_success = true;
        }
    }
}

// --- FETCH DISPLAY DATA ---
$stmt = $conn->prepare("
    SELECT u.full_name, u.email, u.username, u.profile_pic, 
           s.student_id, y.year_name, sec.section_name, s.gender,
           s.year_id, s.section_id
    FROM users u
    JOIN students s ON u.id = s.user_id
    LEFT JOIN years y ON s.year_id = y.id
    LEFT JOIN sections sec ON s.section_id = sec.id
    WHERE u.id = ?
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$user_data = $stmt->get_result()->fetch_assoc();

$years_result = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC");
$sections_result = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name ASC");

// Set up SweetAlert Variables
$swal_type = '';
$swal_title = '';
$swal_text = '';
if ($success_msg) {
    $swal_type = 'success';
    $swal_title = 'Success!';
    $swal_text = $success_msg;
} elseif ($error_msg) {
    $swal_type = 'error';
    $swal_title = 'Oops!';
    $swal_text = $error_msg;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>My Profile</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <style>
        :root {
            --primary: <?php echo $primary_color; ?>;
            --primary-dark: <?php echo $primary_hover; ?>;
            --secondary: <?php echo $secondary_color; ?>;
            --bg-body: #f8fafc;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --card-bg: #ffffff;
            --input-border: #cbd5e1;
            --sidebar-width: 280px; 
        }

        body {
            background-color: var(--bg-body);
            font-family: 'Plus Jakarta Sans', sans-serif;
            color: var(--text-main);
            overflow-x: hidden;
        }

        #page-content-wrapper {
            width: 100%;
            margin-left: var(--sidebar-width);
            transition: margin-left 0.3s ease;
            min-height: 100vh;
        }

        @media (max-width: 991.98px) {
            #page-content-wrapper { margin-left: 0; }
        }

        .navbar-glass {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(0,0,0,0.05);
            padding: 1rem 1.5rem;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        }

        .profile-container {
            max-width: 1100px;
            margin: 2rem auto;
            padding: 0 1.5rem;
        }

        /* --- MODERN BANNER --- */
        .profile-banner {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            border-radius: 24px;
            padding: 2.5rem;
            color: white;
            position: relative;
            margin-bottom: 5rem;
            box-shadow: 0 20px 40px -10px rgba(181, 26, 0, 0.3);
            min-height: 200px;
            overflow: visible;
        }

        .profile-banner::after {
            content: '';
            position: absolute;
            top: 0; right: 0; bottom: 0; left: 0;
            background-image: url("data:image/svg+xml,%3Csvg width='20' height='20' viewBox='0 0 20 20' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='%23ffffff' fill-opacity='0.08'%3E%3Cpath d='M1 1h2v2H1V1zm4 0h2v2H5V1zm4 0h2v2H9V1zm4 0h2v2h-2V1zm4 0h2v2h-2V1z'/%3E%3C/g%3E%3C/svg%3E");
            border-radius: 24px;
            pointer-events: none;
        }

        .banner-content {
            position: relative;
            z-index: 2;
            height: 100%;
        }

        .profile-avatar-wrapper {
            position: absolute;
            bottom: -60px;
            left: 3rem;
            display: flex;
            align-items: flex-end;
            gap: 1.5rem;
            z-index: 3;
        }

        .avatar-box {
            position: relative;
            width: 160px;
            height: 160px;
        }

        .profile-img {
            width: 100%;
            height: 100%;
            border-radius: 50%;
            border: 6px solid #fff;
            object-fit: cover;
            background: #fff;
            box-shadow: 0 10px 25px -5px rgba(0,0,0,0.2);
            transition: transform 0.3s ease;
        }
        
        .avatar-box:hover .profile-img {
            transform: scale(1.02);
        }

        .camera-btn {
            position: absolute;
            bottom: 5px;
            right: 5px;
            background: var(--primary);
            color: white;
            width: 44px;
            height: 44px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 4px solid #fff;
            cursor: pointer;
            transition: all 0.2s ease;
            box-shadow: 0 4px 10px rgba(0,0,0,0.15);
        }
        .camera-btn:hover { 
            transform: scale(1.15) rotate(5deg); 
            background: var(--secondary);
            color: var(--primary-dark);
        }
        
        /* Disabled Camera Button Style */
        .camera-btn.disabled-btn {
            background: #64748b;
            color: #f1f5f9;
            cursor: not-allowed;
            border-color: #f1f5f9;
        }
        .camera-btn.disabled-btn:hover {
            transform: none;
        }

        .student-details {
            margin-bottom: 2rem;
            margin-left: 185px; 
        }

        .student-details h2 { 
            font-weight: 800; 
            margin: 0; 
            font-size: 2.2rem; 
            letter-spacing: -0.5px;
            text-shadow: 0 2px 4px rgba(0,0,0,0.2);
        }
        
        .student-badge { 
            background: rgba(255,255,255,0.2); 
            padding: 6px 16px; 
            border-radius: 30px; 
            font-size: 0.95rem;
            font-weight: 600;
            backdrop-filter: blur(8px);
            border: 1px solid rgba(255,255,255,0.3);
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 8px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
        }

        @media (max-width: 768px) {
            .profile-banner {
                margin-bottom: 3rem;
                padding-bottom: 4rem;
                text-align: center;
            }

            .profile-avatar-wrapper {
                position: relative;
                bottom: auto;
                left: auto;
                flex-direction: column;
                align-items: center;
                margin-top: 1rem;
                gap: 1rem;
            }

            .student-details {
                margin-left: 0;
                margin-bottom: -50px;
                color: white;
            }

            .student-details h2 { font-size: 1.7rem; }
            .avatar-box { width: 140px; height: 140px; }
        }

        /* --- CARDS & FORMS --- */
        .custom-card {
            background: white;
            border-radius: 20px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.03);
            border: 1px solid rgba(0,0,0,0.04);
            padding: 2rem;
            height: 100%;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }
        
        .custom-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 12px 30px rgba(0,0,0,0.06);
        }

        .card-header-title {
            display: flex;
            align-items: center;
            gap: 15px;
            margin-bottom: 2rem;
            border-bottom: 2px solid #f1f5f9;
            padding-bottom: 1.5rem;
        }

        .icon-square {
            width: 48px; height: 48px;
            background: linear-gradient(135deg, rgba(181, 26, 0, 0.1) 0%, rgba(181, 26, 0, 0.05) 100%);
            color: var(--primary);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
        }

        .form-floating > .form-control,
        .form-floating > .form-select {
            border-radius: 12px;
            border: 1px solid var(--input-border);
            height: calc(3.5rem + 2px);
            line-height: 1.25;
        }

        .form-floating > .form-control:focus,
        .form-floating > .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 4px rgba(181, 26, 0, 0.1);
        }

        .form-floating > label {
            color: var(--text-muted);
            font-weight: 500;
        }

        .btn-theme {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
            border: none;
            padding: 0.9rem 2rem;
            border-radius: 12px;
            font-weight: 600;
            letter-spacing: 0.5px;
            transition: all 0.3s ease;
            box-shadow: 0 6px 15px rgba(181, 26, 0, 0.2);
        }
        
        .btn-theme:hover { 
            background: linear-gradient(135deg, var(--primary-dark) 0%, #680e00 100%);
            color: white; 
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(181, 26, 0, 0.3);
        }

        /* --- MODAL --- */
        .modal-content {
            border-radius: 24px;
        }
        
        .upload-area {
            border: 2px dashed #cbd5e1;
            background: #f8fafc;
            padding: 2.5rem;
            text-align: center;
            border-radius: 16px;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .upload-area:hover { 
            background: #f1f5f9; 
            border-color: var(--primary); 
        }
        
        .nav-pills .nav-link {
            color: var(--text-muted);
            font-weight: 600;
        }
        .nav-pills .nav-link.active {
            background-color: var(--primary);
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'student_sidebar.php'; ?>

    <div id="page-content-wrapper">
        <nav class="navbar navbar-glass">
            <div class="d-flex align-items-center">
                <button class="btn btn-light d-lg-none me-3 border rounded-circle shadow-sm" id="menu-toggle">
                    <i class="fas fa-bars"></i>
                </button>
                <h5 class="fw-bold m-0 text-dark">Profile Settings</h5>
            </div>
        </nav>

        <div class="profile-container">

            <div class="profile-banner">
                <div class="banner-content">
                    <div class="profile-avatar-wrapper">
                        <div class="avatar-box">
                            <?php 
                                $display_pic = $user_data['profile_pic'] ?: 'https://via.placeholder.com/150';
                                if(strpos($display_pic, 'imagekit') !== false) {
                                    $display_pic .= "?tr=w-300,h-300,fo-auto";
                                }
                            ?>
                            <img src="<?php echo htmlspecialchars($display_pic); ?>" alt="Profile" class="profile-img" id="displayAvatar">
                            
                            <?php if ($allow_photo_update): ?>
                                <div class="camera-btn" data-bs-toggle="modal" data-bs-target="#photoModal" title="Update Profile Picture">
                                    <i class="fas fa-camera"></i>
                                </div>
                            <?php else: ?>
                                <div class="camera-btn disabled-btn" onclick="showDisabledPhotoToast()" title="Photo updates are locked">
                                    <i class="fas fa-lock"></i>
                                </div>
                            <?php endif; ?>

                        </div>

                        <div class="student-details">
                            <h2><?php echo htmlspecialchars($user_data['full_name']); ?></h2>
                            <div class="student-badge">
                                <i class="fas fa-id-card-clip"></i> <?php echo htmlspecialchars($user_data['student_id']); ?>
                                &nbsp;|&nbsp; <i class="fas fa-graduation-cap"></i> Student
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-4 pb-5">
                <div class="col-lg-8">
                    <div class="custom-card">
                        <div class="card-header-title">
                            <div class="icon-square"><i class="fas fa-user-edit"></i></div>
                            <div>
                                <h5 class="fw-bold m-0">Personal Information</h5>
                                <small class="text-muted">Update your basic details</small>
                            </div>
                        </div>
                        <form method="POST" id="profileForm">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <div class="form-floating">
                                        <input type="text" name="full_name" class="form-control" id="floatingName" value="<?php echo htmlspecialchars($user_data['full_name']); ?>" placeholder="Full Name" required>
                                        <label for="floatingName">Full Name</label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-floating">
                                        <input type="email" name="email" class="form-control" id="floatingEmail" value="<?php echo htmlspecialchars($user_data['email']); ?>" placeholder="Email Address" required>
                                        <label for="floatingEmail">Email Address</label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-floating">
                                        <select class="form-select" name="gender" id="floatingGender">
                                            <option value="Male" <?php echo ($user_data['gender'] == 'Male') ? 'selected' : ''; ?>>Male</option>
                                            <option value="Female" <?php echo ($user_data['gender'] == 'Female') ? 'selected' : ''; ?>>Female</option>
                                        </select>
                                        <label for="floatingGender">Gender</label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-floating">
                                        <input type="text" class="form-control bg-light" id="floatingUser" value="<?php echo htmlspecialchars($user_data['username']); ?>" placeholder="Username" readonly>
                                        <label for="floatingUser">Username (Read Only)</label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-floating">
                                        <select class="form-select" name="year_id" id="floatingYear" required>
                                            <option value="">Select Year</option>
                                            <?php 
                                            $years_result->data_seek(0);
                                            while($y = $years_result->fetch_assoc()): ?>
                                                <option value="<?php echo $y['id']; ?>" <?php echo ($user_data['year_id'] == $y['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($y['year_name']); ?>
                                                </option>
                                            <?php endwhile; ?>
                                        </select>
                                        <label for="floatingYear">Year Level</label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-floating">
                                        <select class="form-select" name="section_id" id="floatingSection" required>
                                            <option value="">Select Section</option>
                                            <?php 
                                            $sections_result->data_seek(0);
                                            while($s = $sections_result->fetch_assoc()): ?>
                                                <option value="<?php echo $s['id']; ?>" <?php echo ($user_data['section_id'] == $s['id']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($s['section_name']); ?>
                                                </option>
                                            <?php endwhile; ?>
                                        </select>
                                        <label for="floatingSection">Section</label>
                                    </div>
                                </div>
                            </div>
                            <div class="mt-4 text-end">
                                <button type="submit" name="update_profile" class="btn btn-theme">
                                    <i class="fas fa-save me-2"></i> Save Changes
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="custom-card">
                        <div class="card-header-title">
                            <div class="icon-square"><i class="fas fa-shield-alt"></i></div>
                            <div>
                                <h5 class="fw-bold m-0">Security</h5>
                                <small class="text-muted">Update your password</small>
                            </div>
                        </div>
                        <form method="POST" id="passwordForm">
                            <div class="form-floating mb-3">
                                <input type="password" name="current_password" class="form-control" id="floatCurrent" placeholder="Current" required>
                                <label for="floatCurrent">Current Password</label>
                            </div>
                            <div class="form-floating mb-3">
                                <input type="password" name="new_password" class="form-control" id="floatNew" placeholder="New" required>
                                <label for="floatNew">New Password</label>
                            </div>
                            <div class="form-floating mb-4">
                                <input type="password" name="confirm_password" class="form-control" id="floatConfirm" placeholder="Confirm" required>
                                <label for="floatConfirm">Confirm Password</label>
                            </div>
                            <button type="submit" name="change_password" class="btn btn-theme w-100">
                                <i class="fas fa-key me-2"></i> Update Password
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($allow_photo_update): ?>
<div class="modal fade" id="photoModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 p-2 shadow-lg">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">Update Profile Photo</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form method="POST" enctype="multipart/form-data" id="photoForm">
                    <ul class="nav nav-pills mb-4 nav-fill gap-2" id="pills-tab" role="tablist">
                        <li class="nav-item">
                            <button class="nav-link active rounded-pill shadow-sm" id="pills-upload-tab" data-bs-toggle="pill" data-bs-target="#pills-upload" type="button"><i class="fas fa-folder-open me-2"></i> Upload</button>
                        </li>
                        <li class="nav-item">
                            <button class="nav-link rounded-pill shadow-sm" id="pills-camera-tab" data-bs-toggle="pill" data-bs-target="#pills-camera" type="button"><i class="fas fa-camera me-2"></i> Camera</button>
                        </li>
                    </ul>

                    <div class="tab-content" id="pills-tabContent">
                        <div class="tab-pane fade show active" id="pills-upload">
                            <div class="upload-area" onclick="document.getElementById('fileInput').click()">
                                <div class="icon-square mx-auto mb-3" style="width: 60px; height: 60px;">
                                    <i class="fas fa-cloud-upload-alt fa-2x"></i>
                                </div>
                                <h6 class="mb-1 fw-bold text-dark">Click to browse files</h6>
                                <small class="text-muted">Supports JPG, PNG</small>
                            </div>
                            <input type="file" name="profile_image" id="fileInput" class="d-none" accept="image/*" onchange="previewFile(this)">
                        </div>

                        <div class="tab-pane fade" id="pills-camera">
                            <div class="bg-black rounded-4 overflow-hidden position-relative shadow-sm" style="height: 250px;">
                                <video id="video" autoplay playsinline style="width: 100%; height: 100%; object-fit: cover; transform: scaleX(-1);"></video>
                            </div>
                            <button type="button" class="btn btn-dark w-100 mt-3 rounded-pill py-2 fw-bold" onclick="capturePhoto()">
                                <i class="fas fa-camera me-2"></i> Capture
                            </button>
                        </div>
                    </div>

                    <div id="previewSection" class="text-center mt-4 d-none p-3 bg-light rounded-4 border">
                        <h6 class="text-muted small mb-3 fw-bold tracking-wider">PREVIEW</h6>
                        <img id="previewImg" class="rounded-circle shadow" style="width: 120px; height: 120px; object-fit: cover; border: 4px solid var(--primary);">
                        <button type="button" class="btn btn-sm btn-outline-danger d-block mx-auto mt-3 rounded-pill px-4" onclick="resetPreview()">Remove</button>
                    </div>

                    <input type="hidden" name="camera_data" id="cameraData">
                    <input type="hidden" name="update_photo" value="1">

                    <div class="mt-4">
                        <button type="submit" class="btn btn-theme py-2 w-100" id="savePhotoBtn" disabled>
                            <i class="fas fa-check-circle me-2"></i> Save Photo
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // --- Sweet Alert Flash Messages ---
    <?php if($swal_type): ?>
        Swal.fire({
            icon: '<?php echo $swal_type; ?>',
            title: '<?php echo $swal_title; ?>',
            text: '<?php echo $swal_text; ?>',
            confirmButtonColor: 'var(--primary)'
        });
    <?php endif; ?>

    // --- Action for Disabled Photo Upload ---
    function showDisabledPhotoToast() {
        Swal.fire({
            icon: 'info',
            title: 'Updates Locked',
            html: 'Profile photo updates are currently <b>locked</b> by your instructor or administrator to ensure Face ID consistency for attendance tracking.',
            confirmButtonColor: 'var(--primary)'
        });
    }

    // --- Loading Prompts for Forms ---
    function showLoadingPrompt(titleText) {
        Swal.fire({
            title: titleText,
            text: 'Please wait...',
            allowOutsideClick: false,
            didOpen: () => { Swal.showLoading() }
        });
    }

    document.getElementById('profileForm').addEventListener('submit', () => showLoadingPrompt('Updating Profile...'));
    document.getElementById('passwordForm').addEventListener('submit', () => showLoadingPrompt('Updating Password...'));
    
    // Only initialize camera logic if modal exists
    const photoForm = document.getElementById('photoForm');
    if (photoForm) {
        photoForm.addEventListener('submit', function() {
            const btn = document.getElementById('savePhotoBtn');
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Uploading...';
            btn.disabled = true;
            showLoadingPrompt('Uploading Photo...');
        });

        // --- Camera & Upload Logic ---
        let stream;
        const video = document.getElementById('video');
        const cameraDataInput = document.getElementById('cameraData');
        const saveBtn = document.getElementById('savePhotoBtn');
        const previewSec = document.getElementById('previewSection');
        const previewImg = document.getElementById('previewImg');

        document.getElementById('pills-camera-tab').addEventListener('shown.bs.tab', async () => {
            try {
                stream = await navigator.mediaDevices.getUserMedia({ 
                    video: { facingMode: 'user', width: { ideal: 500 }, height: { ideal: 500 } } 
                });
                video.srcObject = stream;
            } catch (err) {
                Swal.fire({
                    icon: 'error',
                    title: 'Camera Unavailable',
                    text: 'Please check your permissions or try uploading a file instead.',
                    confirmButtonColor: 'var(--primary)'
                });
            }
        });

        document.getElementById('pills-upload-tab').addEventListener('shown.bs.tab', () => {
            if(stream) stream.getTracks().forEach(track => track.stop());
        });

        window.previewFile = function(input) {
            if (input.files && input.files[0]) {
                const reader = new FileReader();
                reader.onload = function(e) { showPreview(e.target.result); }
                reader.readAsDataURL(input.files[0]);
            }
        }

        window.capturePhoto = function() {
            if(!stream) return;
            const canvas = document.createElement('canvas');
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            const ctx = canvas.getContext('2d');
            ctx.translate(canvas.width, 0); // Mirror effect
            ctx.scale(-1, 1);
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
            
            // Output compressed base64 JPEG from Canvas
            const data = canvas.toDataURL('image/jpeg', 0.85); 
            cameraDataInput.value = data;
            showPreview(data);
        }

        function showPreview(src) {
            previewImg.src = src;
            previewSec.classList.remove('d-none');
            saveBtn.disabled = false;
        }

        window.resetPreview = function() {
            previewSec.classList.add('d-none');
            document.getElementById('fileInput').value = '';
            cameraDataInput.value = '';
            saveBtn.disabled = true;
        }

        document.getElementById('photoModal').addEventListener('hidden.bs.modal', () => {
            if(stream) stream.getTracks().forEach(track => track.stop());
            resetPreview();
        });
    }

    // Remove state after success
    <?php if($update_success): ?>
    if (window.history.replaceState) {
        window.history.replaceState(null, null, window.location.href);
    }
    <?php endif; ?>
</script>
</body>
</html>