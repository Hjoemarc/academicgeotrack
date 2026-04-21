<?php
// login.php

// --- ERROR REPORTING ---
ini_set('display_errors', 1);
error_reporting(E_ALL);

// --- START SESSION ---
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'connection_db.php';

$error_msg = '';
$enable_student_registration = true; // Default to true

// 1. Check if user is already logged in
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] == 'admin') {
        header("Location: admin_dashboard.php");
    } elseif ($_SESSION['role'] == 'teacher') {
        header("Location: teacher_dashboard.php");
    } else {
        header("Location: student_dashboard.php");
    }
    exit;
}

// Get login customization settings
$login_settings = [];
$settings_result = $conn->query("SELECT setting_key, setting_value FROM login_customization WHERE is_active = 1");
if ($settings_result) {
    while ($row = $settings_result->fetch_assoc()) {
        $login_settings[$row['setting_key']] = $row['setting_value'];
    }
}

// Get student registration setting
$registration_setting_result = $conn->query("SELECT setting_value FROM student_settings WHERE setting_key = 'enable_student_registration'");
if ($registration_setting_result && $registration_setting_result->num_rows > 0) {
    $row = $registration_setting_result->fetch_assoc();
    $enable_student_registration = (int)$row['setting_value'] === 1;
}

// Set defaults with ZPSU theme
$primary_color = $login_settings['primary_color'] ?? '#0056A6';
$primary_hover = $login_settings['primary_hover'] ?? '#003D75';
$secondary_color = $login_settings['secondary_color'] ?? '#F9A825';
$bg_color = $login_settings['bg_color'] ?? '#F0F8FF';
$card_bg = $login_settings['card_bg'] ?? '#FFFFFF';

// Glass effect settings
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

// Device detection function (SIMPLIFIED - NO DEPENDENCIES)
function detectDeviceInfo($user_agent) {
    $device = [
        'brand' => 'Unknown',
        'model' => 'Unknown',
        'type' => 'desktop',
        'os' => 'Unknown',
        'friendly_name' => 'Unregistered Device'
    ];
    
    // Check if Mobile_Detect class exists
    if (class_exists('Mobile_Detect')) {
        $detect = new Mobile_Detect($user_agent);
        
        // Determine device type
        if ($detect->isMobile() && !$detect->isTablet()) {
            $device['type'] = 'mobile';
        } elseif ($detect->isTablet()) {
            $device['type'] = 'tablet';
        } else {
            $device['type'] = 'desktop';
        }
        
        // iOS detection
        if ($detect->isiOS()) {
            $device['os'] = 'iOS';
            $device['brand'] = 'Apple';
            
            if ($detect->version('iOS')) {
                $device['os'] = 'iOS ' . $detect->version('iOS');
            }
            
            if ($detect->isiPhone()) {
                $device['model'] = 'iPhone';
                $device['type'] = 'mobile';
                
                // Try to detect iPhone model
                if (preg_match('/iPhone(\d+),/', $user_agent, $match)) {
                    $device['model'] = 'iPhone ' . $match[1];
                }
            } elseif ($detect->isiPad()) {
                $device['model'] = 'iPad';
                $device['type'] = 'tablet';
                
                if (preg_match('/iPad(\d+),/', $user_agent, $match)) {
                    $device['model'] = 'iPad ' . $match[1];
                }
            }
        }
        // Android detection
        elseif ($detect->isAndroidOS()) {
            $device['os'] = 'Android';
            
            if ($detect->version('Android')) {
                $device['os'] = 'Android ' . $detect->version('Android');
            }
            
            // Brand detection
            if ($detect->isSamsung()) {
                $device['brand'] = 'Samsung';
            } elseif ($detect->isGoogle()) {
                $device['brand'] = 'Google';
            } elseif ($detect->isXiaomi()) {
                $device['brand'] = 'Xiaomi';
            } elseif ($detect->isHuawei()) {
                $device['brand'] = 'Huawei';
            } elseif ($detect->isOnePlus()) {
                $device['brand'] = 'OnePlus';
            } elseif ($detect->isOppo()) {
                $device['brand'] = 'Oppo';
            } elseif ($detect->isVivo()) {
                $device['brand'] = 'Vivo';
            } elseif ($detect->isRealme()) {
                $device['brand'] = 'Realme';
            } elseif ($detect->isMotorola()) {
                $device['brand'] = 'Motorola';
            } elseif ($detect->isSony()) {
                $device['brand'] = 'Sony';
            } elseif ($detect->isLG()) {
                $device['brand'] = 'LG';
            } elseif ($detect->isAsus()) {
                $device['brand'] = 'ASUS';
            } elseif ($detect->isHTC()) {
                $device['brand'] = 'HTC';
            } elseif ($detect->isNokia()) {
                $device['brand'] = 'Nokia';
            } else {
                $device['brand'] = 'Android Device';
            }
            
            // Try to extract model
            if (preg_match('/; ([^;)]+)\) AppleWebKit/', $user_agent, $model_match)) {
                $model = $model_match[1];
                $model = preg_replace('/Build\/.*/', '', $model);
                $model = trim($model);
                if (!empty($model) && strlen($model) < 50) {
                    $device['model'] = $model;
                }
            }
        }
        // Windows
        elseif (preg_match('/Windows NT/i', $user_agent)) {
            $device['os'] = 'Windows';
            $device['brand'] = 'PC';
            $device['type'] = 'desktop';
            
            // Windows version
            if (preg_match('/Windows NT 10\.0/', $user_agent)) {
                $device['os'] = 'Windows 10/11';
            } elseif (preg_match('/Windows NT 6\.3/', $user_agent)) {
                $device['os'] = 'Windows 8.1';
            } elseif (preg_match('/Windows NT 6\.2/', $user_agent)) {
                $device['os'] = 'Windows 8';
            } elseif (preg_match('/Windows NT 6\.1/', $user_agent)) {
                $device['os'] = 'Windows 7';
            }
        }
        // macOS
        elseif (preg_match('/Macintosh|Mac OS X/i', $user_agent)) {
            $device['os'] = 'macOS';
            $device['brand'] = 'Apple';
            $device['model'] = 'Mac';
            $device['type'] = 'desktop';
            
            // macOS version
            if (preg_match('/Mac OS X (\d+)[._](\d+)/', $user_agent, $matches)) {
                $device['os'] = 'macOS ' . $matches[1] . '.' . $matches[2];
            }
        }
        // Linux
        elseif (preg_match('/Linux/i', $user_agent)) {
            $device['os'] = 'Linux';
            $device['brand'] = 'PC';
            $device['type'] = 'desktop';
        }
        // Chrome OS
        elseif (preg_match('/CrOS/', $user_agent)) {
            $device['os'] = 'Chrome OS';
            $device['brand'] = 'Chromebook';
            $device['type'] = 'desktop';
        }
        
        // Browser detection
        if ($detect->isChrome()) {
            $browser = 'Chrome';
            if ($detect->version('Chrome')) {
                $browser .= ' ' . $detect->version('Chrome');
            }
        } elseif ($detect->isFirefox()) {
            $browser = 'Firefox';
            if ($detect->version('Firefox')) {
                $browser .= ' ' . $detect->version('Firefox');
            }
        } elseif ($detect->isSafari()) {
            $browser = 'Safari';
            if ($detect->version('Safari')) {
                $browser .= ' ' . $detect->version('Safari');
            }
        } elseif ($detect->isEdge()) {
            $browser = 'Edge';
            if ($detect->version('Edge')) {
                $browser .= ' ' . $detect->version('Edge');
            }
        } elseif ($detect->isOpera()) {
            $browser = 'Opera';
        } else {
            $browser = 'Browser';
        }
        
    } else {
        // Fallback basic detection if Mobile_Detect not available
        $ua_lower = strtolower($user_agent);
        
        if (strpos($ua_lower, 'iphone') !== false || strpos($ua_lower, 'android') !== false) {
            $device['type'] = 'mobile';
        } elseif (strpos($ua_lower, 'ipad') !== false || strpos($ua_lower, 'tablet') !== false) {
            $device['type'] = 'tablet';
        }
        
        if (strpos($ua_lower, 'iphone') !== false) {
            $device['os'] = 'iOS';
            $device['brand'] = 'Apple';
            $device['model'] = 'iPhone';
        } elseif (strpos($ua_lower, 'ipad') !== false) {
            $device['os'] = 'iOS';
            $device['brand'] = 'Apple';
            $device['model'] = 'iPad';
            $device['type'] = 'tablet';
        } elseif (strpos($ua_lower, 'android') !== false) {
            $device['os'] = 'Android';
            $device['brand'] = 'Android Device';
        } elseif (strpos($ua_lower, 'windows') !== false) {
            $device['os'] = 'Windows';
            $device['brand'] = 'PC';
        } elseif (strpos($ua_lower, 'mac') !== false) {
            $device['os'] = 'macOS';
            $device['brand'] = 'Apple';
        }
        
        $browser = 'Browser';
    }
    
    // Create friendly name
    $friendly_parts = [];
    
    if ($device['brand'] !== 'Unknown' && $device['brand'] !== 'PC') {
        $friendly_parts[] = $device['brand'];
    }
    
    if ($device['model'] !== 'Unknown' && $device['model'] !== 'Phone' && $device['model'] !== 'Tablet') {
        $friendly_parts[] = $device['model'];
    }
    
    if (empty($friendly_parts)) {
        if ($device['type'] === 'mobile') {
            $friendly_parts[] = 'Smartphone';
        } elseif ($device['type'] === 'tablet') {
            $friendly_parts[] = 'Tablet';
        } else {
            $friendly_parts[] = 'Computer';
        }
    }
    
    if ($device['os'] !== 'Unknown') {
        $friendly_parts[] = '(' . $device['os'] . ')';
    }
    
    if (isset($browser) && $browser !== 'Browser') {
        $friendly_parts[] = $browser;
    }
    
    if (!empty($friendly_parts)) {
        $device['friendly_name'] = implode(' ', $friendly_parts);
        
        if (strlen($device['friendly_name']) > 100) {
            $device['friendly_name'] = substr($device['friendly_name'], 0, 97) . '...';
        }
    } else {
        $device['friendly_name'] = substr($user_agent, 0, 50) . '...';
    }
    
    return $device;
}

// Audit Trail function
function logAudit($conn, $user_id, $action, $details) {
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'UNKNOWN';
    
    $sql = "INSERT INTO audit_logs (user_id, action, details, ip_address, user_agent) VALUES (?, ?, ?, ?, ?)";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("issss", $user_id, $action, $details, $ip_address, $user_agent);
        $stmt->execute();
        $stmt->close();
    }
}

// 2. Handle Login Form Submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    if (!isset($conn)) {
        die("Fatal Error: Database connection variable \$conn is missing.");
    }

    $email_or_user = $conn->real_escape_string($_POST['username']);
    $password = $_POST['password'];

    // Fetch user details
    $sql = "SELECT id, username, password, role, full_name, status, profile_pic FROM users WHERE username = ? OR email = ?";
    
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("ss", $email_or_user, $email_or_user);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 1) {
            $user = $result->fetch_assoc();
            
            // --- DIRECT PASSWORD CHECK ---
            if ($password === $user['password']) {
                
                // --- STATUS CHECK ---
                if ($user['status'] === 'pending') {
                    $error_msg = "Your account is pending approval. Please contact the administrator.";
                    logAudit($conn, $user['id'], 'login_failed', 'Account pending approval.');
                } 
                elseif ($user['status'] === 'deactivated') {
                    $error_msg = "Your account has been deactivated. Please check with your administrator for further assistance.";
                    logAudit($conn, $user['id'], 'login_failed', 'Account deactivated.');
                }
                else {
                    // --- DEVICE LOCK LOGIC (STUDENTS ONLY) ---
                    $allow_login = true;
                    $student_pk = 0;

                    if ($user['role'] === 'student') {
                        $stu_stmt = $conn->prepare("SELECT id FROM students WHERE user_id = ?");
                        $stu_stmt->bind_param("i", $user['id']);
                        $stu_stmt->execute();
                        $stu_res = $stu_stmt->get_result();
                        
                        if ($stu_row = $stu_res->fetch_assoc()) {
                            $student_pk = $stu_row['id'];
                            
                            $dev_stmt = $conn->prepare("SELECT * FROM student_devices WHERE student_id = ? ORDER BY id DESC LIMIT 1");
                            $dev_stmt->bind_param("i", $student_pk);
                            $dev_stmt->execute();
                            $dev_res = $dev_stmt->get_result();
                            
                            $browser_cookie = $_COOKIE['geo_device_token'] ?? '';

                            if ($dev_res->num_rows > 0) {
                                $device_row = $dev_res->fetch_assoc();
                                $registered_token = $device_row['device_identifier'];

                                if ($browser_cookie !== $registered_token) {
                                    // --- SMART FINGERPRINT FALLBACK ---
                                    // If cookie is cleared but it's the exact same device brand/OS/Type, allow them in and reset cookie.
                                    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown Browser';
                                    $current_device = detectDeviceInfo($user_agent);
                                    
                                    // Extract core OS string without specific numbers (e.g. "Android 10" -> "Android")
                                    $db_os_raw = $device_row['operating_system'] ?? '';
                                    $curr_os_raw = $current_device['os'] ?? '';
                                    $db_os_base = preg_replace('/[^a-zA-Z]+/', '', $db_os_raw);
                                    $curr_os_base = preg_replace('/[^a-zA-Z]+/', '', $curr_os_raw);
                                    
                                    if ($device_row['device_type'] === $current_device['type'] && 
                                        $device_row['device_brand'] === $current_device['brand'] &&
                                        $db_os_base === $curr_os_base) {
                                        
                                        $new_token = bin2hex(random_bytes(32));
                                        $conn->query("UPDATE student_devices SET device_identifier = '{$new_token}', last_used = NOW() WHERE id = {$device_row['id']}");
                                        setcookie('geo_device_token', $new_token, time() + (86400 * 365), "/", "", false, true); 
                                        
                                        logAudit($conn, $user['id'], 'cookie_restored', 'Cookie missing but device fingerprint matched. Token regenerated.');
                                    } else {
                                        $allow_login = false;
                                        $error_msg = "Access Denied: You are attempting to login from an unauthorized device. This account is locked to your original device.";
                                        logAudit($conn, $user['id'], 'login_failed', 'Unauthorized device attempt. Original device token mismatch.');
                                    }
                                } else {
                                    $conn->query("UPDATE student_devices SET last_used = NOW() WHERE id = {$device_row['id']}");
                                }
                            } else {
                                // NEW DEVICE DETECTION AND REGISTRATION
                                $new_token = bin2hex(random_bytes(32)); 
                                $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown Browser';
                                
                                // Detect device information
                                $device_info = detectDeviceInfo($user_agent);
                                
                                $reg_stmt = $conn->prepare("INSERT INTO student_devices (student_id, device_identifier, device_name, device_brand, device_model, device_type, operating_system) VALUES (?, ?, ?, ?, ?, ?, ?)");
                                $reg_stmt->bind_param("issssss", 
                                    $student_pk, 
                                    $new_token, 
                                    $device_info['friendly_name'],
                                    $device_info['brand'],
                                    $device_info['model'],
                                    $device_info['type'],
                                    $device_info['os']
                                );
                                
                                if ($reg_stmt->execute()) {
                                    setcookie('geo_device_token', $new_token, time() + (86400 * 365), "/", "", false, true); 
                                    logAudit($conn, $user['id'], 'device_registered', 'New device registered: ' . $device_info['friendly_name']);
                                } else {
                                    $allow_login = false;
                                    $error_msg = "Device registration failed. Database error: " . $conn->error;
                                    logAudit($conn, $user['id'], 'login_failed', 'Device registration failed during login.');
                                }
                            }
                        } else {
                            $allow_login = false;
                            $error_msg = "Student record not found. Contact admin.";
                            logAudit($conn, $user['id'], 'login_failed', 'Student record not found for student role.');
                        }
                    }

                    // --- FINAL LOGIN EXECUTION ---
                    if ($allow_login) {
                        session_regenerate_id(true);
                        $new_session_id = session_id();

                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['full_name'] = $user['full_name'];
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['profile_pic'] = $user['profile_pic'];

                        if (isset($_POST['remember_me']) && $_POST['remember_me'] == 'on') {
                            setcookie('geo_login_user', $user['username'], time() + (86400 * 30), "/", "", false, true);
                        } else {
                            setcookie('geo_login_user', '', time() - 3600, "/");
                        }

                        if ($user['role'] === 'student' && $student_pk > 0) {
                            $lock_stmt = $conn->prepare("UPDATE students SET active_session_id = ? WHERE id = ?");
                            $lock_stmt->bind_param("si", $new_session_id, $student_pk);
                            $lock_stmt->execute();
                        }
                        
                        logAudit($conn, $user['id'], 'login_success', 'User logged in successfully.');

                        if ($user['role'] == 'admin') {
                            header("Location: admin_dashboard.php");
                        } elseif ($user['role'] == 'teacher') {
                            header("Location: teacher_dashboard.php");
                        } else {
                            header("Location: student_dashboard.php");
                        }
                        exit;
                    }
                }
            } else {
                $error_msg = "Incorrect password.";
                logAudit($conn, $user['id'], 'login_failed', 'Incorrect password attempt.');
            }
        } else {
            $error_msg = "User not found.";
            logAudit($conn, null, 'login_failed', 'User not found. Attempted username/email: ' . $email_or_user);
        }
        $stmt->close();
    } else {
        $error_msg = "Database Error: " . $conn->error;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Login | <?php echo htmlspecialchars($institution_name); ?></title>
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
            .form-control, input {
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

        .login-container {
            position: relative;
            z-index: 2;
            width: 100%;
            max-width: 850px;
        }

        .login-card {
            display: flex;
            background: var(--card-bg);
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.08);
            min-height: 480px;
            width: 100%;
        }

        /* Left Side - Glass Effect */
        .login-left {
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
        }

        .login-left::before {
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

        /* Left Content */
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

        /* Right Side - Login Form */
        .login-right {
            flex: 1;
            padding: 30px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            background: var(--card-bg);
        }

        /* Top Logo Section on Right Side */
        .top-logo {
            margin-bottom: 25px;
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

        /* Welcome Header on Right Side */
        .welcome-header {
            margin-bottom: 25px;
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

        .alert-danger {
            background: rgba(220, 53, 69, 0.1);
            border: 1px solid rgba(220, 53, 69, 0.2);
            border-radius: 8px;
            padding: 10px 12px;
            color: #dc3545;
            font-size: 0.8rem;
            margin-bottom: 15px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .alert-danger i {
            flex-shrink: 0;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-label {
            display: block;
            font-weight: 500;
            color: #475569;
            font-size: 0.85rem;
            margin-bottom: 5px;
        }

        .input-wrapper {
            position: relative;
        }

        .form-control {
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

        .form-control:focus {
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
            transition: color 0.2s;
        }

        .password-toggle:hover {
            color: var(--primary-color);
        }

        .form-options {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            font-size: 0.85rem;
        }

        .remember-me {
            display: flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
        }

        .remember-checkbox {
            width: 14px;
            height: 14px;
            border: 2px solid #cbd5e1;
            border-radius: 3px;
            cursor: pointer;
            transition: all 0.2s;
        }

        .remember-checkbox:checked {
            background-color: var(--primary-color);
            border-color: var(--primary-color);
        }

        .remember-text {
            color: #64748b;
            font-weight: 500;
        }

        .forgot-link {
            color: var(--primary-color);
            text-decoration: none;
            font-weight: 600;
            transition: color 0.2s;
        }

        .forgot-link:hover {
            color: var(--primary-hover);
            text-decoration: underline;
        }

        .login-button {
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
            margin-bottom: 20px;
            box-shadow: 0 3px 10px rgba(0, 86, 166, 0.15);
        }

        .login-button:hover {
            transform: translateY(-1px);
            box-shadow: 0 5px 15px rgba(0, 86, 166, 0.2);
        }

        .login-button:active {
            transform: translateY(0);
        }

        .register-link {
            text-align: center;
            margin-bottom: 15px;
            color: #64748b;
            font-size: 0.85rem;
        }

        .register-link a {
            color: var(--primary-color);
            font-weight: 600;
            text-decoration: none;
            margin-left: 4px;
            transition: color 0.2s;
        }

        .register-link a:hover {
            color: var(--primary-hover);
            text-decoration: underline;
        }

        .registration-disabled {
            text-align: center;
            margin-bottom: 15px;
            color: #dc3545;
            font-size: 0.8rem;
            background: rgba(220, 53, 69, 0.05);
            border: 1px solid rgba(220, 53, 69, 0.1);
            border-radius: 6px;
            padding: 8px;
        }

        .copyright {
            text-align: center;
            margin-top: 15px;
            color: #94a3b8;
            font-size: 0.75rem;
        }

        @media (max-width: 900px) {
            .login-card {
                flex-direction: column;
                max-width: 450px;
                margin: 0 auto;
                min-height: auto;
            }

            .login-left {
                min-height: 220px;
                padding: 25px;
                border-right: none;
                border-bottom: 1px solid var(--glass-border);
            }

            .login-right {
                padding: 25px;
            }

            .page-title {
                font-size: 1.5rem;
            }

            .welcome-title {
                font-size: 1.3rem;
            }

            .logo-text {
                font-size: 1.3rem;
            }
        }

        @media (max-width: 480px) {
            .login-left, .login-right {
                padding: 20px;
            }

            .page-title {
                font-size: 1.3rem;
            }

            .welcome-title {
                font-size: 1.1rem;
            }

            .logo-text {
                font-size: 1.2rem;
            }
        }

        /* Animation */
        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(15px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .login-right {
            animation: fadeIn 0.5s ease-out 0.1s both;
        }

        .left-content {
            animation: fadeIn 0.5s ease-out both;
        }
    </style>
</head>
<body>
    <div class="background-image"></div>

    <div class="login-container">
        <div class="login-card">
            <div class="login-left">
                <div class="left-content">
                    <h1 class="page-title"><?php echo htmlspecialchars($login_title); ?></h1>
                    <p class="page-subtitle"><?php echo htmlspecialchars($login_subtitle); ?></p>
                </div>

                <div class="institution-info">
                    <div class="institution-name">
                        <i class="fas fa-university"></i>
                        <?php echo htmlspecialchars($institution_name); ?>
                    </div>
                </div>
            </div>

            <div class="login-right">
                <div class="top-logo">
                    <div class="brand-container">
                        <div class="logo-icon">
                            <i class="fas fa-shield-alt"></i>
                        </div>
                        <div class="logo-text">Geo<span>Track</span></div>
                    </div>
                    
                    <div class="welcome-header">
                        <h2 class="welcome-title">Welcome Back</h2>
                        <p class="welcome-subtitle">Sign in to your account</p>
                    </div>
                </div>

                <?php if($error_msg): ?>
                    <div class="alert-danger">
                        <i class="fas fa-exclamation-triangle"></i>
                        <span><?php echo $error_msg; ?></span>
                    </div>
                <?php endif; ?>

                <form method="POST" action="" autocomplete="off">
                    <div class="form-group">
                        <label for="username" class="form-label">Username or Email</label>
                        <input type="text" 
                               id="username" 
                               name="username" 
                               class="form-control" 
                               placeholder="Enter username or email"
                               value="<?php echo htmlspecialchars($_COOKIE['geo_login_user'] ?? ''); ?>" 
                               required
                               autocomplete="username">
                    </div>

                    <div class="form-group">
                        <label for="password" class="form-label">Password</label>
                        <div class="input-wrapper">
                            <input type="password" 
                                   id="password" 
                                   name="password" 
                                   class="form-control" 
                                   placeholder="Enter password"
                                   required
                                   autocomplete="current-password">
                            <button type="button" class="password-toggle" id="togglePassword">
                                <i class="fas fa-eye-slash"></i>
                            </button>
                        </div>
                    </div>

                    <div class="form-options">
                        <label class="remember-me">
                            <input type="checkbox" 
                                   id="rememberMe" 
                                   name="remember_me" 
                                   class="remember-checkbox"
                                   <?php echo isset($_COOKIE['geo_login_user']) ? 'checked' : ''; ?>>
                            <span class="remember-text">Remember me</span>
                        </label>
                        <a href="forgot_password.php" class="forgot-link">Forgot password?</a>
                    </div>

                    <button type="submit" class="login-button">
                        <i class="fas fa-sign-in-alt"></i>
                        <span>Sign In</span>
                    </button>

                    <?php if($enable_student_registration): ?>
                        <div class="register-link">
                            Don't have an account?
                            <a href="create_account.php">Create Account</a>
                        </div>
                    <?php else: ?>
                        <div class="registration-disabled">
                            <i class="fas fa-info-circle"></i>
                            <span>New student registration is currently disabled. Please contact the administrator.</span>
                        </div>
                    <?php endif; ?>
                </form>

                <div class="copyright">
                    © <?php echo date('Y'); ?> All Rights Reserved
                </div>
            </div>
        </div>
    </div>

    <script>
        // Password visibility toggle
        const togglePassword = document.getElementById('togglePassword');
        const passwordInput = document.getElementById('password');
        const eyeIcon = togglePassword.querySelector('i');

        togglePassword.addEventListener('click', function() {
            const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordInput.setAttribute('type', type);
            
            if (type === 'password') {
                eyeIcon.classList.remove('fa-eye');
                eyeIcon.classList.add('fa-eye-slash');
            } else {
                eyeIcon.classList.remove('fa-eye-slash');
                eyeIcon.classList.add('fa-eye');
            }
        });

        // Form validation
        document.querySelector('form').addEventListener('submit', function(e) {
            const username = document.getElementById('username').value.trim();
            const password = document.getElementById('password').value.trim();
            
            if (!username || !password) {
                e.preventDefault();
                alert('Please fill in all required fields.');
                return false;
            }
            
            const submitBtn = this.querySelector('.login-button');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>Signing in...</span>';
            submitBtn.disabled = true;
            
            setTimeout(() => {
                submitBtn.innerHTML = originalText;
                submitBtn.disabled = false;
            }, 3000);
        });

        // Auto-focus on username field
        document.addEventListener('DOMContentLoaded', function() {
            const usernameField = document.getElementById('username');
            if (usernameField && !usernameField.value) {
                usernameField.focus();
            }
        });
    </script>
</body>
</html>