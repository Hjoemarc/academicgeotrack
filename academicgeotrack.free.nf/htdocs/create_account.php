<?php
// create_account.php

// --- 1. ERROR REPORTING & DEBUGGING ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// --- START SESSION ---
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// --- 2. FILE DEPENDENCY CHECKS ---
$files = [
    'connection_db.php',
    'phpmailer/PHPMailer/Exception.php',
    'phpmailer/PHPMailer/PHPMailer.php',
    'phpmailer/PHPMailer/SMTP.php'
];

foreach ($files as $file) {
    if (!file_exists($file)) {
        die("Critical Error: The file <b>{$file}</b> was not found. Please check your folder structure.");
    }
}

require_once 'connection_db.php';

// Get login customization settings for consistent styling
$login_settings = [];
if (isset($conn)) {
    $settings_result = $conn->query("SELECT setting_key, setting_value FROM login_customization WHERE is_active = 1");
    if ($settings_result) {
        while ($row = $settings_result->fetch_assoc()) {
            $login_settings[$row['setting_key']] = $row['setting_value'];
        }
    }
}

// Set defaults with ZPSU theme
$primary_color = $login_settings['primary_color'] ?? '#0056A6';
$primary_hover = $login_settings['primary_hover'] ?? '#003D75';
$secondary_color = $login_settings['secondary_color'] ?? '#F9A825';
$bg_color = $login_settings['bg_color'] ?? '#F0F8FF';
$card_bg = $login_settings['card_bg'] ?? '#FFFFFF';
$glass_gradient_start = isset($login_settings['glass_gradient_start']) ? $login_settings['glass_gradient_start'] : 'rgba(255, 255, 255, 0.25)';
$glass_gradient_end = isset($login_settings['glass_gradient_end']) ? $login_settings['glass_gradient_end'] : 'rgba(255, 255, 255, 0.1)';
$glass_border_color = isset($login_settings['glass_border_color']) ? $login_settings['glass_border_color'] : 'rgba(255, 255, 255, 0.2)';

$login_image = $login_settings['login_background'] ?? 'default_login.jpg';
$institution_name = $login_settings['institution_name'] ?? 'Zamboanga Peninsula Polytechnic State University';
$login_title = $login_settings['login_title'] ?? 'Academic Portal';
$login_subtitle = $login_settings['login_subtitle'] ?? 'Excellence in Technical Education';

// Check if image exists
$image_path = "/images/login/" . $login_image;
$full_image_path = $_SERVER['DOCUMENT_ROOT'] . $image_path;

if (!file_exists($full_image_path)) {
    $image_path = "https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?q=80&w=1470&auto=format&fit=crop";
}

// --- 3. PHPMailer Setup ---
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

require_once 'phpmailer/PHPMailer/Exception.php';
require_once 'phpmailer/PHPMailer/PHPMailer.php';
require_once 'phpmailer/PHPMailer/SMTP.php';

// Admin notification function
function sendAdminNotification($teacherName, $teacherEmail, $teacherUsername, $conn) {
    // Fetch SMTP settings from the database
    try {
        $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'smtp_%' OR setting_key = 'admin_email'");
        $settings = [];
        while($row = $res->fetch_assoc()) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }

        // Fallback to defaults if settings are missing in DB
        $smtp_host = $settings['smtp_host'] ?? 'smtp.gmail.com';
        $smtp_user = $settings['smtp_user'] ?? 'joeanmarkhiolin@gmail.com';
        $smtp_pass = $settings['smtp_pass'] ?? 'lcjaaaqkemfrijiz';
        $smtp_port = $settings['smtp_port'] ?? 587;
        $admin_email = $settings['admin_email'] ?? 'joeanmarkhiolin@gmail.com';

        $emailSubject = "Action Required: New Teacher Account Pending Approval";
        $dashboardUrl = 'https://academicgeotrack.free.nf/admin_dashboard.php'; 

        $emailBody = "
        <!DOCTYPE html>
        <html>
        <head><meta charset='utf-8'></head>
        <body style='margin: 0; padding: 0; background-color: #f4f7fa; font-family: sans-serif;'>
            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='padding: 40px 20px;'>
                <tr>
                    <td align='center'>
                        <table border='0' cellpadding='0' cellspacing='0' width='100%' style='max-width: 600px; background-color: #ffffff; border-radius: 16px; border: 1px solid #e1e8f0;'>
                            <tr>
                                <td align='center' style='background-color: #0096c7; padding: 40px; border-radius: 16px 16px 0 0;'>
                                    <h1 style='margin: 0; color: #ffffff; font-size: 24px;'>New Teacher Registration</h1>
                                </td>
                            </tr>
                            <tr>
                                <td style='padding: 40px;'>
                                    <p>Hello Admin, a new teacher has registered and is <strong>awaiting approval</strong>.</p>
                                    <p><strong>Name:</strong> {$teacherName}<br>
                                    <strong>Username:</strong> {$teacherUsername}<br>
                                    <strong>Email:</strong> {$teacherEmail}</p>
                                    <p>Please log in to the admin dashboard to approve or reject this application.</p>
                                    <a href='{$dashboardUrl}' style='background-color: #0096c7; color: #ffffff; padding: 12px 25px; text-decoration: none; border-radius: 8px; display: inline-block; font-weight: 600;'>Review Account</a>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </body>
        </html>";

        try {
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $smtp_host; 
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtp_user; 
            $mail->Password   = $smtp_pass; 
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $smtp_port; 

            $mail->setFrom($smtp_user, 'AcademicTrack Alert');
            $mail->addAddress($admin_email); 

            $mail->isHTML(true);
            $mail->Subject = $emailSubject;
            $mail->Body    = $emailBody;

            $mail->send();
        } catch (Exception $e) {
            // Log the error silently
            error_log("Mailer Error: " . $mail->ErrorInfo);
        }
    } catch (Exception $e) {
        error_log("Admin notification error: " . $e->getMessage());
    }
}

// Initialization
$val_role = 'student';
$val_full_name = $val_school_id = $val_year_id = $val_section_id = $val_gender = $val_username = $val_email = '';
$err_username = $err_email = $err_password = $err_school_id = $global_error = $success_msg = '';
$focus_field = ''; // Used to trigger JS focus

$years_list = [];
$sections_list = [];

// Database Connection Check
if (isset($conn) && $conn) {
    $y_result = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC");
    if ($y_result) { while($row = $y_result->fetch_assoc()) { $years_list[] = $row; } }
    
    $s_result = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name ASC");
    if ($s_result) { while($row = $s_result->fetch_assoc()) { $sections_list[] = $row; } }
} else {
    die("Database connection failed. Please check your connection settings.");
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $val_role = $_POST['role'] ?? 'student';
    $val_full_name = strtoupper(trim($_POST['full_name'] ?? '')); 
    $val_username = trim($_POST['username'] ?? '');
    $val_email = trim($_POST['email'] ?? '');
    $val_school_id = trim($_POST['school_id'] ?? '');
    $val_year_id = $_POST['year_id'] ?? null;
    $val_section_id = $_POST['section_id'] ?? null;
    $val_gender = $_POST['gender'] ?? ''; 

    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    $has_error = false;
    
    // 1. Password Validation
    if ($password !== $confirm_password) {
        $err_password = "Passwords must match.";
        $has_error = true;
        $focus_field = 'confirm_password';
    }
    if (empty($password)) {
        $err_password = "Password cannot be empty.";
        $has_error = true;
        $focus_field = 'password';
    }

    // 2. School ID Validation (Uniqueness check in `students` table)
    if ($val_role === 'student' && !empty($val_school_id)) {
        $check_sid = $conn->prepare("SELECT id FROM students WHERE student_id = ?");
        $check_sid->bind_param("s", $val_school_id);
        $check_sid->execute();
        $check_sid->store_result();
        
        if ($check_sid->num_rows > 0) {
            $err_school_id = "This School ID is already registered.";
            $has_error = true;
            // Set priority focus to School ID if found duplicate
            $focus_field = 'school_id';
        }
        $check_sid->close();
    }

    // 3. User Credentials Validation (Username/Email in `users` table)
    $check_stmt = $conn->prepare("SELECT username, email FROM users WHERE username = ? OR email = ?");
    $check_stmt->bind_param("ss", $val_username, $val_email);
    $check_stmt->execute();
    $result_exists = $check_stmt->get_result();

    if ($result_exists->num_rows > 0) {
        while($row = $result_exists->fetch_assoc()) {
            if ($row['username'] === $val_username) {
                $err_username = "Username is already taken.";
                if(empty($focus_field)) $focus_field = 'username';
            }
            if ($row['email'] === $val_email) {
                $err_email = "Email is already registered.";
                if(empty($focus_field)) $focus_field = 'email';
            }
        }
        $has_error = true;
    }

    // ImageKit Profile Pic Logic
  // --- REVISED ImageKit Profile Pic Logic ---
$profile_pic_url = 'https://via.placeholder.com/100/94a3b8/ffffff?text=AVATAR'; 
$imageData = null;
$is_base64 = false;

if (!$has_error) {
    // 1. Determine which data to use (Priority to the JS-processed base64)
    if (!empty($_POST['camera_data'])) {
        $base64_string = $_POST['camera_data'];
        if (preg_match('/^data:image\/(\w+);base64,/', $base64_string, $type)) {
            $base64_string = substr($base64_string, strpos($base64_string, ',') + 1);
        }
        $imageData = $base64_string;
        $is_base64 = true;
    } 
    elseif (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] == 0) {
        $imageData = $_FILES['profile_image']['tmp_name'];
        $is_base64 = false;
    }

    if ($imageData) {
        // --- 2. GENERATE CUSTOM FILENAME ---
        // Format: FULLNAME_YEAR_SECTION_TIMESTAMP.jpg
        $clean_name = preg_replace("/[^A-Za-z0-9]/", "_", $val_full_name);
        
        // Fetch Year and Section names for the filename if they exist
        $y_name = 'NoYear';
        $s_name = 'NoSection';
        foreach($years_list as $y) if($y['id'] == $val_year_id) $y_name = preg_replace("/[^A-Za-z0-9]/", "_", $y['year_name']);
        foreach($sections_list as $s) if($s['id'] == $val_section_id) $s_name = preg_replace("/[^A-Za-z0-9]/", "_", $s['section_name']);

        $custom_file_name = "{$clean_name}_{$y_name}_{$s_name}_" . time() . ".jpg";

        $private_key = "private_J9Zh/3Sh1mbH3zGRKhxkeLidlYk=" . ":"; 
        $upload_url = "https://upload.imagekit.io/api/v1/files/upload";
        
        $post_fields = [
            'fileName' => $custom_file_name, // Applied dynamic name
            'useUniqueFileName' => 'true',
            'folder' => '/profile_pics/'
        ];

        if ($is_base64) {
            $post_fields['file'] = $imageData;
        } else {
            $post_fields['file'] = new \CURLFile($imageData);
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $upload_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
        curl_setopt($ch, CURLOPT_USERPWD, $private_key);
        $response = curl_exec($ch);
        $ik_result = json_decode($response, true);
        curl_close($ch);

        if (isset($ik_result['url'])) {
            $profile_pic_url = $ik_result['url'];
        }
    }
}

    if (!$has_error) {
        $conn->begin_transaction();
        try {
            $status = ($val_role === 'teacher') ? 'pending' : 'active';
            
            // Insert User
            $stmt_u = $conn->prepare("INSERT INTO users (full_name, username, email, password, role, status, profile_pic) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt_u->bind_param("sssssss", $val_full_name, $val_username, $val_email, $password, $val_role, $status, $profile_pic_url);
            
            if ($stmt_u->execute()) {
                $new_user_id = $conn->insert_id;

                // Insert Student record ONLY if role is student
                if ($val_role === 'student') {
                    $stmt_s = $conn->prepare("INSERT INTO students (student_id, user_id, full_name, email, status, year_id, section_id, gender) VALUES (?, ?, ?, ?, 'active', ?, ?, ?)");
                    $stmt_s->bind_param("sisssis", $val_school_id, $new_user_id, $val_full_name, $val_email, $val_year_id, $val_section_id, $val_gender);
                    $stmt_s->execute();
                }

                $conn->commit();

                if ($val_role === 'teacher') {
                    sendAdminNotification($val_full_name, $val_email, $val_username, $conn);
                    $success_msg = "Registration successful! Your teacher account is <b>pending admin approval</b>. You will receive an email once approved.";
                } else {
                    $success_msg = "Account successfully created! <a href='index.php' class='text-decoration-none fw-bold'>Login here</a> to access your dashboard.";
                }
            }
        } catch (Exception $e) {
            $conn->rollback();
            $global_error = "Registration failed. Please try again later. Error: " . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Create Account | <?php echo htmlspecialchars($institution_name); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <style>
        :root {
            --primary-color: <?php echo $primary_color; ?>;
            --primary-hover: <?php echo $primary_hover; ?>;
            --secondary-color: <?php echo $secondary_color; ?>;
            --bg-color: <?php echo $bg_color; ?>;
            --card-bg: <?php echo $card_bg; ?>;
            --glass-start: <?php echo $glass_gradient_start; ?>;
            --glass-end: <?php echo $glass_gradient_end; ?>;
            --glass-border: <?php echo $glass_border_color; ?>;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            /* Prevent iOS tap highlight */
            -webkit-tap-highlight-color: transparent;
        }

        body {
            font-family: 'Poppins', sans-serif;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 15px;
            background-color: var(--bg-color);
            position: relative;
        }

        /* FIX: Ensure Inputs are at least 16px to prevent iOS Zoom */
        @media screen and (max-width: 768px) {
            input, select, textarea {
                font-size: 16px !important;
            }
        }

        .background-image {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-image: url('<?php echo $image_path; ?>');
            background-size: cover;
            background-position: center;
            opacity: 0.1;
            z-index: 1;
        }

        .register-container {
            position: relative;
            z-index: 2;
            width: 100%;
            max-width: 1000px;
        }

        .register-card {
            display: flex;
            background: var(--card-bg);
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.08);
            width: 100%;
        }

        /* Left Side - Glass Effect */
        .register-left {
            flex: 1;
            background: linear-gradient(135deg, var(--glass-start), var(--glass-end));
            position: relative;
            overflow: hidden;
            padding: 30px;
            display: flex;
            flex-direction: column;
            border-right: 1px solid var(--glass-border);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            min-width: 350px;
        }

        .register-left::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-image: url('<?php echo $image_path; ?>');
            background-size: cover;
            background-position: center;
            opacity: 0.3;
            z-index: -1;
        }

        .left-content {
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
            color: white;
        }

        .page-title {
            font-size: 1.8rem;
            font-weight: 700;
            margin-bottom: 8px;
            text-shadow: 0 2px 4px rgba(0,0,0,0.3);
            line-height: 1.2;
        }

        .page-subtitle {
            font-size: 0.9rem;
            color: rgba(255, 255, 255, 0.9);
            margin-bottom: 25px;
            font-weight: 400;
        }

        .institution-info {
            margin-top: auto;
            padding-top: 15px;
            border-top: 1px solid rgba(255, 255, 255, 0.2);
        }

        .institution-name {
            font-weight: 600;
            font-size: 0.85rem;
            color: white;
            display: flex;
            align-items: center;
            gap: 8px;
            opacity: 0.9;
        }

        /* Right Side - Registration Form */
        .register-right {
            flex: 2;
            padding: 25px;
            display: flex;
            flex-direction: column;
            background: var(--card-bg);
            max-height: 85vh;
            overflow-y: auto;
        }

        .top-logo {
            margin-bottom: 20px;
        }

        .brand-container {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 15px;
        }

        .logo-icon {
            background: var(--primary-color);
            width: 42px;
            height: 42px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.1rem;
            box-shadow: 0 3px 10px rgba(0, 86, 166, 0.2);
        }

        .logo-text {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--primary-color);
        }

        .logo-text span {
            color: var(--secondary-color);
        }

        .welcome-header {
            margin-bottom: 20px;
        }

        .welcome-title {
            font-size: 1.5rem;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 6px;
        }

        .welcome-subtitle {
            color: #64748b;
            font-size: 0.9rem;
            font-weight: 400;
        }

        /* Alerts */
        .alert-danger, .alert-success {
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 0.8rem;
            margin-bottom: 15px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .alert-danger {
            background: rgba(220, 53, 69, 0.1);
            border: 1px solid rgba(220, 53, 69, 0.2);
            color: #dc3545;
        }
        .alert-success {
            background: rgba(25, 135, 84, 0.1);
            border: 1px solid rgba(25, 135, 84, 0.2);
            color: #198754;
        }

        /* Form Styles */
        .compact-form {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 15px;
        }

        .form-group.full-width {
            grid-column: 1 / -1;
        }

        .form-label {
            display: block;
            font-weight: 500;
            color: #475569;
            font-size: 0.85rem;
            margin-bottom: 5px;
        }

        .form-label small {
            color: #94a3b8;
            font-weight: 400;
        }

        .input-wrapper {
            position: relative;
        }

        .form-control, .form-select {
            width: 100%;
            height: 42px;
            padding: 0 12px;
            border: 1.5px solid #e2e8f0;
            border-radius: 8px;
            font-size: 0.9rem;
            font-family: 'Poppins', sans-serif;
            transition: all 0.3s;
            background: #f8fafc;
        }

        .form-control:focus, .form-select:focus {
            outline: none;
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px rgba(0, 86, 166, 0.1);
            background: white;
        }

        .password-toggle {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #94a3b8;
            cursor: pointer;
            font-size: 0.9rem;
            padding: 3px;
        }

        .error-message {
            color: #dc3545;
            font-size: 0.75rem;
            margin-top: 3px;
            display: block;
        }

        .role-selector {
            display: flex;
            gap: 10px;
            margin-bottom: 15px;
            background: #f8fafc;
            border-radius: 8px;
            padding: 5px;
        }

        .role-option {
            flex: 1;
            padding: 10px;
            text-align: center;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.3s;
            font-weight: 500;
            font-size: 0.9rem;
            border: 1.5px solid transparent;
        }

        .role-option:hover { background: rgba(0, 86, 166, 0.05); }
        .role-option.selected {
            background: white;
            border-color: var(--primary-color);
            color: var(--primary-color);
            box-shadow: 0 2px 5px rgba(0, 86, 166, 0.1);
        }

        .student-fields {
            background: #f8fafc;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 15px;
            border: 1px solid #e2e8f0;
        }

        .field-group {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
            margin-bottom: 15px;
        }

        .gender-options {
            display: flex;
            gap: 20px;
            padding: 5px 0;
        }

        .gender-option {
            display: flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
        }

        .gender-radio {
            width: 16px;
            height: 16px;
            border: 2px solid #cbd5e1;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .gender-radio::after {
            content: '';
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--primary-color);
            opacity: 0;
            transition: opacity 0.2s;
        }

        input[type="radio"]:checked + .gender-radio { border-color: var(--primary-color); }
        input[type="radio"]:checked + .gender-radio::after { opacity: 1; }
        input[type="radio"] { display: none; }
        .gender-label { font-size: 0.9rem; color: #475569; }

        /* Camera & Upload Styles */
        .photo-upload {
            text-align: center;
            margin-bottom: 15px;
        }

        .photo-preview {
            width: 100px;
            height: 100px;
            border-radius: 50%;
            object-fit: cover;
            border: 3px solid var(--secondary-color);
            margin-bottom: 10px;
            cursor: pointer;
            background: #f8fafc;
        }

        .upload-actions {
            display: flex;
            justify-content: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .action-btn {
            border: none;
            padding: 8px 16px;
            border-radius: 6px;
            font-size: 0.85rem;
            cursor: pointer;
            transition: all 0.3s;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: white;
        }

        .btn-upload { background: var(--primary-color); }
        .btn-upload:hover { background: var(--primary-hover); transform: translateY(-1px); }

        .btn-camera { background: #10b981; }
        .btn-camera:hover { background: #059669; transform: translateY(-1px); }

        /* Camera Video Container */
        #cameraContainer {
            display: none;
            margin-top: 10px;
            background: #000;
            border-radius: 8px;
            overflow: hidden;
            position: relative;
        }

        #cameraStream {
            width: 100%;
            height: auto;
            max-height: 300px;
            display: block;
        }

        .camera-controls {
            padding: 10px;
            background: #222;
            display: flex;
            justify-content: center;
            gap: 10px;
        }

        .register-button {
            width: 100%;
            height: 42px;
            background: linear-gradient(135deg, var(--primary-color), var(--primary-hover));
            border: none;
            border-radius: 8px;
            color: white;
            font-size: 0.95rem;
            font-weight: 600;
            font-family: 'Poppins', sans-serif;
            cursor: pointer;
            transition: all 0.3s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-bottom: 15px;
            box-shadow: 0 3px 10px rgba(0, 86, 166, 0.15);
        }

        .register-button:hover { transform: translateY(-1px); box-shadow: 0 5px 15px rgba(0, 86, 166, 0.2); }
        .register-button:disabled { background: #94a3b8; cursor: not-allowed; transform: none; box-shadow: none; }
        
        .login-link { text-align: center; margin-bottom: 10px; color: #64748b; font-size: 0.85rem; }
        .login-link a { color: var(--primary-color); font-weight: 600; text-decoration: none; margin-left: 4px; }
        .copyright { text-align: center; margin-top: 15px; color: #94a3b8; font-size: 0.75rem; }
        .hidden { display: none !important; }

        @media (max-width: 900px) {
            .register-card { flex-direction: column; max-width: 600px; margin: 0 auto; }
            .register-left { min-height: 180px; padding: 20px; border-right: none; border-bottom: 1px solid var(--glass-border); min-width: auto; }
            .register-right { padding: 20px; max-height: none; overflow-y: visible; }
            .compact-form, .field-group { grid-template-columns: 1fr; gap: 10px; }
        }
        
        @media (max-width: 480px) {
            .register-left, .register-right { padding: 15px; }
            .role-selector { flex-direction: column; }
        }
    </style>
</head>
<body>
    <div class="background-image"></div>

    <div class="register-container">
        <div class="register-card">
            <div class="register-left">
                <div class="left-content">
                    <h1 class="page-title">Create Account</h1>
                    <p class="page-subtitle">Join our academic community</p>
                </div>
                <div class="institution-info">
                    <div class="institution-name">
                        <i class="fas fa-university"></i>
                        <?php echo htmlspecialchars($institution_name); ?>
                    </div>
                </div>
            </div>

            <div class="register-right">
                <div class="top-logo">
                    <div class="brand-container">
                        <div class="logo-icon"><i class="fas fa-user-plus"></i></div>
                        <div class="logo-text">Academic<span>Track</span></div>
                    </div>
                    <div class="welcome-header">
                        <h2 class="welcome-title">Join AcademicTrack</h2>
                        <p class="welcome-subtitle">Complete the form below to register as a Student or Teacher</p>
                    </div>
                </div>

                <?php if($global_error): ?>
                    <div class="alert-danger"><i class="fas fa-exclamation-triangle"></i><span><?php echo $global_error; ?></span></div>
                <?php endif; ?>

                <?php if($success_msg): ?>
                    <div class="alert-success"><i class="fas fa-check-circle"></i><span><?php echo $success_msg; ?></span></div>
                <?php endif; ?>

                <form method="POST" action="" enctype="multipart/form-data" id="registrationForm">
                    <div class="form-group full-width">
                        <label class="form-label">Register As <small>(select your role)</small></label>
                        <div class="role-selector">
                            <div class="role-option <?php echo $val_role == 'student' ? 'selected' : ''; ?>" onclick="selectRole('student')">
                                <i class="fas fa-graduation-cap"></i> Student
                            </div>
                            <div class="role-option <?php echo $val_role == 'teacher' ? 'selected' : ''; ?>" onclick="selectRole('teacher')">
                                <i class="fas fa-chalkboard-teacher"></i> Teacher
                            </div>
                        </div>
                        <input type="hidden" name="role" id="roleInput" value="<?php echo $val_role; ?>">
                    </div>

                    <div class="compact-form">
                        <div class="form-group full-width">
                            <label for="full_name" class="form-label">Full Name <small>(LAST NAME, FIRST NAME)</small></label>
                            <input type="text" id="full_name" name="full_name" class="form-control" placeholder="Enter your full name" value="<?php echo htmlspecialchars($val_full_name); ?>" oninput="this.value = this.value.toUpperCase()" required>
                        </div>

                        <div class="form-group">
                            <label for="username" class="form-label">Username</label>
                            <input type="text" id="username" name="username" class="form-control" placeholder="Choose a username" value="<?php echo htmlspecialchars($val_username); ?>" required>
                            <?php if($err_username): ?><span class="error-message"><?php echo $err_username; ?></span><?php endif; ?>
                        </div>

                        <div class="form-group">
                            <label for="email" class="form-label">Email Address</label>
                            <input type="email" id="email" name="email" class="form-control" placeholder="email@example.com" value="<?php echo htmlspecialchars($val_email); ?>" required>
                            <?php if($err_email): ?><span class="error-message"><?php echo $err_email; ?></span><?php endif; ?>
                        </div>

                        <div class="form-group">
                            <label for="password" class="form-label">Password</label>
                            <div class="input-wrapper">
                                <input type="password" id="password" name="password" class="form-control" placeholder="Min 6 characters" required>
                                <button type="button" class="password-toggle" onclick="togglePassword('password')"><i class="fas fa-eye-slash"></i></button>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="confirm_password" class="form-label">Confirm Password</label>
                            <div class="input-wrapper">
                                <input type="password" id="confirm_password" name="confirm_password" class="form-control" placeholder="Confirm password" required>
                                <button type="button" class="password-toggle" onclick="togglePassword('confirm_password')"><i class="fas fa-eye-slash"></i></button>
                            </div>
                            <?php if($err_password): ?><span class="error-message"><?php echo $err_password; ?></span><?php endif; ?>
                        </div>
                    </div>

                    <div id="studentFields" class="student-fields <?php echo $val_role == 'teacher' ? 'hidden' : ''; ?>">
                        <div class="field-group">
                            <div class="form-group">
                                <label class="form-label">Gender</label>
                                <div class="gender-options">
                                    <label class="gender-option">
                                        <input type="radio" name="gender" value="Male" id="m" <?php echo ($val_gender == 'Male' || empty($val_gender)) ? 'checked' : ''; ?>>
                                        <span class="gender-radio"></span><span class="gender-label">Male</span>
                                    </label>
                                    <label class="gender-option">
                                        <input type="radio" name="gender" value="Female" id="f" <?php echo ($val_gender == 'Female') ? 'checked' : ''; ?>>
                                        <span class="gender-radio"></span><span class="gender-label">Female</span>
                                    </label>
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="school_id" class="form-label">School ID</label>
                                <input type="text" id="school_id" name="school_id" class="form-control" placeholder="e.g. 21-00123" value="<?php echo htmlspecialchars($val_school_id); ?>">
                                <?php if($err_school_id): ?><span class="error-message"><?php echo $err_school_id; ?></span><?php endif; ?>
                            </div>
                            <div class="form-group">
                                <label for="year_id" class="form-label">Year Level</label>
                                <select id="year_id" name="year_id" class="form-select">
                                    <option value="" selected disabled>Select Year</option>
                                    <?php foreach($years_list as $y): ?>
                                        <option value="<?php echo $y['id']; ?>" <?php echo ($val_year_id == $y['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($y['year_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="section_id" class="form-label">Section</label>
                                <select id="section_id" name="section_id" class="form-select">
                                    <option value="" selected disabled>Select Section</option>
                                    <?php foreach($sections_list as $s): ?>
                                        <option value="<?php echo $s['id']; ?>" <?php echo ($val_section_id == $s['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($s['section_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="form-group full-width">
                        <label class="form-label">Profile Photo <small>(optional)</small></label>
                        <div class="photo-upload">
                            <img id="photoPreview" class="photo-preview" src="<?php echo $profile_pic_url; ?>" alt="Profile Preview">
                            
                            <div id="cameraContainer">
                                <video id="cameraStream" autoplay playsinline></video>
                                <div class="camera-controls">
                                    <button type="button" class="action-btn btn-danger" onclick="stopCamera()">Cancel</button>
                                    <button type="button" class="action-btn btn-camera" onclick="capturePhoto()">Capture</button>
                                </div>
                            </div>

                            <div class="upload-actions mt-2" id="uploadButtons">
                                <button type="button" class="action-btn btn-upload" onclick="document.getElementById('profile_image').click()">
                                    <i class="fas fa-folder-open"></i> Upload File
                                </button>
                                <button type="button" class="action-btn btn-camera" onclick="startCamera()">
                                    <i class="fas fa-camera"></i> Use Camera
                                </button>
                            </div>
                            
                            <input type="file" id="profile_image" name="profile_image" class="hidden" accept="image/*" onchange="handleFileSelect(event)">
                            <input type="hidden" name="camera_data" id="cameraDataInput">
                        </div>
                    </div>

                    <button type="submit" class="register-button"><i class="fas fa-user-plus"></i><span>Create Account</span></button>
                    <div class="login-link">Already have an account? <a href="index.php">Log In</a></div>
                </form>

                <div class="copyright">© <?php echo date('Y'); ?> <?php echo htmlspecialchars($institution_name); ?> | All Rights Reserved</div>
            </div>
        </div>
    </div>

    <script>
        // Role selection
        function selectRole(role) {
            document.getElementById('roleInput').value = role;
            document.querySelectorAll('.role-option').forEach(el => el.classList.remove('selected'));
            event.target.closest('.role-option').classList.add('selected');
            const sf = document.getElementById('studentFields');
            role === 'student' ? sf.classList.remove('hidden') : sf.classList.add('hidden');
        }

        function togglePassword(fieldId) {
            const input = document.getElementById(fieldId);
            const icon = input.parentNode.querySelector('.password-toggle i');
            const type = input.getAttribute('type') === 'password' ? 'text' : 'password';
            input.setAttribute('type', type);
            icon.className = type === 'password' ? 'fas fa-eye-slash' : 'fas fa-eye';
        }

        // --- IMAGE HANDLING & COMPRESSION LOGIC ---
        function handleFileSelect(event) {
            const file = event.target.files[0];
            if (file) {
                processImage(file);
            }
        }

        function processImage(source) {
            const reader = new FileReader();
            reader.onload = function(e) {
                const img = new Image();
                img.src = e.target.result;
                img.onload = function() {
                    const canvas = document.createElement('canvas');
                    const ctx = canvas.getContext('2d');
                    
                    const MAX_SIZE = 800;
                    let width = img.width;
                    let height = img.height;
                    
                    if (width > height) {
                        if (width > MAX_SIZE) { height *= MAX_SIZE / width; width = MAX_SIZE; }
                    } else {
                        if (height > MAX_SIZE) { width *= MAX_SIZE / height; height = MAX_SIZE; }
                    }
                    
                    canvas.width = width;
                    canvas.height = height;
                    ctx.drawImage(img, 0, 0, width, height);
                    
                    const dataUrl = canvas.toDataURL('image/jpeg', 0.75);
                    document.getElementById('photoPreview').src = dataUrl;
                    document.getElementById('cameraDataInput').value = dataUrl;
                }
            }
            if (source instanceof Blob) reader.readAsDataURL(source);
        }

        // --- CAMERA LOGIC ---
        let stream = null;
        async function startCamera() {
            try {
                const constraints = { video: { facingMode: "user", width: { ideal: 1280 }, height: { ideal: 720 } } };
                stream = await navigator.mediaDevices.getUserMedia(constraints);
                const video = document.getElementById('cameraStream');
                video.srcObject = stream;
                document.getElementById('cameraContainer').style.display = 'block';
                document.getElementById('uploadButtons').style.display = 'none';
            } catch (err) {
                alert("Could not access camera. Please allow permissions or use file upload.");
            }
        }

        function stopCamera() {
            if (stream) {
                stream.getTracks().forEach(track => track.stop());
                stream = null;
            }
            document.getElementById('cameraContainer').style.display = 'none';
            document.getElementById('uploadButtons').style.display = 'flex';
        }

        function capturePhoto() {
            const video = document.getElementById('cameraStream');
            const canvas = document.createElement('canvas');
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
            canvas.toBlob(function(blob) {
                processImage(blob);
                stopCamera();
            }, 'image/jpeg', 0.9);
        }

        // --- ROBUST LOADING STATE ---
        document.getElementById('registrationForm').addEventListener('submit', function(e) {
            // 1. Check basic HTML5 validation first
            if (!this.checkValidity()) {
                // If invalid, the browser will show tooltips. We stop here.
                return;
            }

            // 2. Manual Password Check
            const pw = document.getElementById('password').value;
            const cpw = document.getElementById('confirm_password').value;
            if (pw !== cpw) {
                e.preventDefault();
                // Find password field and show error styling manually if needed
                alert('Passwords do not match');
                document.getElementById('confirm_password').focus();
                return;
            }

            // 3. Trigger Loading UI
            const btn = this.querySelector('.register-button');
            
            // Prevent double clicking by checking if already processing
            if (btn.classList.contains('is-loading')) {
                e.preventDefault();
                return;
            }

            // Change UI immediately
            const originalContent = btn.innerHTML;
            btn.style.width = btn.offsetWidth + 'px'; // Maintain width
            btn.innerHTML = '<i class="fas fa-spinner fa-spin fa-lg"></i> <span style="margin-left:8px">Creating Account...</span>';
            btn.classList.add('is-loading');
            
            // Style changes to look disabled without actually disabling (which kills submit)
            btn.style.opacity = '0.75';
            btn.style.cursor = 'wait';
            btn.style.pointerEvents = 'none'; // Prevents clicks

            // Failsafe: Reset button after 15 seconds in case backend hangs
            setTimeout(() => {
                btn.innerHTML = originalContent;
                btn.style.opacity = '1';
                btn.style.cursor = 'pointer';
                btn.style.pointerEvents = 'auto';
                btn.classList.remove('is-loading');
            }, 15000);
        });

        document.addEventListener('DOMContentLoaded', function() {
            // Check if PHP passed a field to focus on due to error
            const errorFocus = "<?php echo $focus_field; ?>";
            if (errorFocus && document.getElementById(errorFocus)) {
                document.getElementById(errorFocus).focus();
            } else {
                // Default focus
                const f = document.getElementById('full_name');
                if(f) f.focus();
            }
        });
    </script>
</body>
</html>