<?php
// forgot_password.php

// --- ERROR REPORTING ---
ini_set('display_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

// --- START SESSION ---
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'connection_db.php';

// --- PHPMailer Setup ---
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

require_once 'phpmailer/PHPMailer/Exception.php'; 
require_once 'phpmailer/PHPMailer/PHPMailer.php'; 
require_once 'phpmailer/PHPMailer/SMTP.php';     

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

// --- INITIALIZE VARIABLES ---
$error_msg = '';
$success_msg = '';
$email_or_user = '';
$token = $_GET['token'] ?? '';
$user_id_from_token = 0;
$valid_token_status = false; 

// Function: Send Password Reset Email
function sendResetLink($userEmail, $userName, $token) {
    // IMPORTANT: Set the base URL correctly
    $resetLink = 'http://academicgeotrack.free.nf/forgot_password.php?token=' . $token; 
    $emailSubject = "🔐 Password Reset Request";
    $ctaColor = "#0056A6";

    $emailBody = "
        <!DOCTYPE html>
        <html lang='en'>
        <head><meta charset='UTF-8'></head>
        <body style='font-family: Poppins, Arial, sans-serif; background-color: #f4f7f6; padding: 20px;'>
            <table style='max-width: 600px; margin: auto; background-color: #ffffff; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.05);'>
                <tr><td style='padding: 30px; border-bottom: 5px solid {$ctaColor};'><h1 style='color: #2b2d42; margin:0; font-size:24px;'>Password Reset</h1></td></tr>
                <tr><td style='padding: 40px 30px;'>
                    <p style='color: #555; line-height: 1.6;'>Dear {$userName},</p>
                    <p style='color: #555; line-height: 1.6;'>
                        We received a request to reset the password for your account. 
                        Click the button below to set a new password. This link is valid for 1 hour.
                    </p>
                    <div style='text-align: center; margin: 30px 0;'>
                        <a href='{$resetLink}' style='background-color: {$ctaColor}; color: white; padding: 12px 25px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;'>
                            Reset My Password
                        </a>
                    </div>
                    <p style='color: #555; line-height: 1.6; font-size: 14px;'>
                        If you did not request this, please ignore this email.
                    </p>
                </td></tr>
            </table>
        </body>
        </html>
    ";

    // Configure and Send PHPMailer (Using DB settings if available, else defaults)
    global $conn;
    try {
        // Fetch SMTP settings
        $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'smtp_%'");
        $smtp = [];
        while($row = $res->fetch_assoc()) { $smtp[$row['setting_key']] = $row['setting_value']; }
        
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtp['smtp_host'] ?? 'smtp.gmail.com'; 
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp['smtp_user'] ?? 'joeanmarkhiolin@gmail.com'; 
        $mail->Password   = $smtp['smtp_pass'] ?? 'lcjaaaqkemfrijiz'; 
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = $smtp['smtp_port'] ?? 587; 
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom($smtp['smtp_user'] ?? 'joeanmarkhiolin@gmail.com', 'AcademicTrack Support');
        $mail->addAddress($userEmail, $userName); 
        $mail->isHTML(true);
        $mail->Subject = $emailSubject;
        $mail->Body    = $emailBody;
        
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Password Reset Mailer Error: " . $e->getMessage());
        return false;
    }
}

// 1. TOKEN VALIDATION
if (!empty($token)) {
    $sql = "SELECT id FROM users WHERE reset_token = ? AND token_expiry > NOW()";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows === 1) {
        $user_id_from_token = $result->fetch_assoc()['id'];
        $valid_token_status = true;
    } else {
        $error_msg = "Invalid or expired token. Please request a new password reset link.";
    }
    $stmt->close();
}

// 2. HANDLE FORMS SUBMISSION
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // A. Password Reset Submission
    if ($valid_token_status) {
        $new_password = $_POST['new_password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';

        if (strlen($new_password) < 6) {
            $error_msg = "Password must be at least 6 characters.";
        } elseif ($new_password !== $confirm_password) {
            $error_msg = "New passwords do not match.";
        } else {
            $update_sql = "UPDATE users SET password = ?, reset_token = NULL, token_expiry = NULL WHERE id = ?";
            $update_stmt = $conn->prepare($update_sql);
            $update_stmt->bind_param("si", $new_password, $user_id_from_token);

            if ($update_stmt->execute()) {
                $success_msg = "Password reset successful! You can now log in.";
                $valid_token_status = false; 
            } else {
                $error_msg = "Failed to update password. Database error.";
            }
            $update_stmt->close();
        }
    } 
    // B. Forgot Password Submission
    elseif (isset($_POST['email_or_user'])) {
        $email_or_user = $conn->real_escape_string(trim($_POST['email_or_user']));

        if (empty($email_or_user)) {
            $error_msg = "Please enter your username or email.";
        } else {
            $sql = "SELECT id, username, email, full_name FROM users WHERE username = ? OR email = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("ss", $email_or_user, $email_or_user);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 1) {
                $user = $result->fetch_assoc();
                $token_gen = bin2hex(random_bytes(32));
                $expires = date("Y-m-d H:i:s", time() + 3600); 

                $update_sql = "UPDATE users SET reset_token = ?, token_expiry = ? WHERE id = ?";
                $update_stmt = $conn->prepare($update_sql);
                $update_stmt->bind_param("ssi", $token_gen, $expires, $user['id']);

                if ($update_stmt->execute()) {
                    if (sendResetLink($user['email'], $user['full_name'], $token_gen)) {
                        $success_msg = "A reset link has been sent to your email (" . substr($user['email'], 0, 3) . "***" . substr($user['email'], strpos($user['email'], "@")) . ").";
                    } else {
                        $error_msg = "Account found, but email sending failed. Contact support.";
                    }
                } else {
                    $error_msg = "System error. Please try again.";
                }
            } else {
                $error_msg = "No account found with that email or username.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Forgot Password | <?php echo htmlspecialchars($institution_name); ?></title>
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

        * { margin: 0; padding: 0; box-sizing: border-box; -webkit-tap-highlight-color: transparent; }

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

        /* Prevent iOS Zoom */
        @media screen and (max-width: 768px) {
            .form-control, input { font-size: 16px !important; }
        }

        .background-image {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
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

        /* Left Side */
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
            top: 0; left: 0; right: 0; bottom: 0;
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

        /* Right Side */
        .login-right {
            flex: 1;
            padding: 30px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            background: var(--card-bg);
            animation: fadeIn 0.5s ease-out 0.1s both;
        }

        .top-logo { margin-bottom: 25px; }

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

        .logo-text { font-size: 1.5rem; font-weight: 700; color: var(--primary-color); }
        .logo-text span { color: var(--secondary-color); }

        .welcome-header { margin-bottom: 25px; }
        .welcome-title { font-size: 1.5rem; font-weight: 700; color: #1e293b; margin-bottom: 6px; }
        .welcome-subtitle { color: #64748b; font-size: 0.9rem; font-weight: 400; }

        .form-group { margin-bottom: 20px; }
        .form-label { display: block; font-weight: 500; color: #475569; font-size: 0.85rem; margin-bottom: 5px; }
        
        .form-control {
            width: 100%; height: 45px; padding: 0 12px;
            border: 1.5px solid #e2e8f0; border-radius: 8px;
            font-size: 0.9rem; font-family: 'Poppins', sans-serif;
            transition: all 0.3s; background: #f8fafc;
        }
        
        .form-control:focus {
            outline: none; border-color: var(--primary-color);
            box-shadow: 0 0 0 3px rgba(0, 86, 166, 0.1); background: white;
        }

        .login-button {
            width: 100%; height: 42px;
            background: linear-gradient(135deg, var(--primary-color), var(--primary-hover));
            border: none; border-radius: 8px; color: white;
            font-size: 0.95rem; font-weight: 600; font-family: 'Poppins', sans-serif;
            cursor: pointer; transition: all 0.3s;
            display: flex; align-items: center; justify-content: center; gap: 8px;
            margin-bottom: 20px; box-shadow: 0 3px 10px rgba(0, 86, 166, 0.15);
        }

        .login-button:hover { transform: translateY(-1px); box-shadow: 0 5px 15px rgba(0, 86, 166, 0.2); }
        
        .back-link { text-align: center; margin-bottom: 15px; color: #64748b; font-size: 0.85rem; }
        .back-link a { color: var(--primary-color); font-weight: 600; text-decoration: none; margin-left: 4px; transition: color 0.2s; }
        .back-link a:hover { color: var(--primary-hover); text-decoration: underline; }

        .alert-danger, .alert-success {
            border-radius: 8px; padding: 12px 15px; font-size: 0.85rem;
            margin-bottom: 20px; display: flex; align-items: center; gap: 10px;
        }
        .alert-danger { background: rgba(220, 53, 69, 0.1); border: 1px solid rgba(220, 53, 69, 0.2); color: #dc3545; }
        .alert-success { background: rgba(25, 135, 84, 0.1); border: 1px solid rgba(25, 135, 84, 0.2); color: #198754; }

        .copyright { text-align: center; margin-top: auto; color: #94a3b8; font-size: 0.75rem; }

        @media (max-width: 900px) {
            .login-card { flex-direction: column; max-width: 450px; margin: 0 auto; min-height: auto; }
            .login-left { min-height: 200px; padding: 25px; border-right: none; border-bottom: 1px solid var(--glass-border); }
            .login-right { padding: 25px; }
            .page-title { font-size: 1.5rem; }
        }
        
        @keyframes fadeIn { from { opacity: 0; transform: translateY(15px); } to { opacity: 1; transform: translateY(0); } }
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
                        <div class="logo-icon"><i class="fas fa-key"></i></div>
                        <div class="logo-text">Reset<span>Password</span></div>
                    </div>
                </div>

                <?php if($valid_token_status && empty($success_msg)): ?>
                    <div class="welcome-header">
                        <h2 class="welcome-title">Set New Password</h2>
                        <p class="welcome-subtitle">Please enter a new password for your account.</p>
                    </div>

                    <?php if($error_msg): ?>
                        <div class="alert-danger"><i class="fas fa-exclamation-triangle"></i><span><?php echo $error_msg; ?></span></div>
                    <?php endif; ?>

                    <form method="POST" action="forgot_password.php?token=<?php echo htmlspecialchars($token); ?>">
                        <div class="form-group">
                            <label class="form-label">New Password</label>
                            <input type="password" name="new_password" class="form-control" placeholder="Min. 6 characters" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Confirm Password</label>
                            <input type="password" name="confirm_password" class="form-control" placeholder="Retype new password" required>
                        </div>
                        <button type="submit" class="login-button">
                            <i class="fas fa-check-circle"></i> Update Password
                        </button>
                    </form>

                <?php elseif(empty($token) || !empty($error_msg)): ?>
                    <div class="welcome-header">
                        <h2 class="welcome-title">Trouble Logging In?</h2>
                        <p class="welcome-subtitle">Enter your email or username and we'll send you a link to get back into your account.</p>
                    </div>

                    <?php if($error_msg): ?>
                        <div class="alert-danger"><i class="fas fa-exclamation-triangle"></i><span><?php echo $error_msg; ?></span></div>
                    <?php endif; ?>

                    <?php if($success_msg): ?>
                        <div class="alert-success"><i class="fas fa-paper-plane"></i><span><?php echo $success_msg; ?></span></div>
                    <?php endif; ?>

                    <?php if(empty($success_msg)): ?>
                    <form method="POST" action="">
                        <div class="form-group">
                            <label class="form-label">Username or Email</label>
                            <input type="text" name="email_or_user" class="form-control" placeholder="Enter username or email" required>
                        </div>
                        <button type="submit" class="login-button" id="resetBtn">
                            <i class="fas fa-paper-plane"></i> Send Reset Link
                        </button>
                    </form>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if($success_msg && $valid_token_status === false): ?>
                     <div class="alert-success"><i class="fas fa-check-circle"></i><span><?php echo $success_msg; ?></span></div>
                     <div class="back-link" style="margin-top: 20px;">
                        <a href="login.php" class="login-button" style="display:inline-flex; width:auto; padding: 0 20px; color:white; text-decoration:none;">
                            Proceed to Login
                        </a>
                     </div>
                <?php else: ?>
                    <div class="back-link">
                        Remember your password? <a href="login.php">Back to Login</a>
                    </div>
                <?php endif; ?>

                <div class="copyright">© <?php echo date('Y'); ?> All Rights Reserved</div>
            </div>
        </div>
    </div>

    <script>
        // Loading State for Buttons
        const form = document.querySelector('form');
        if(form) {
            form.addEventListener('submit', function(e) {
                const btn = this.querySelector('button[type="submit"]');
                const originalText = btn.innerHTML;
                
                if (btn.innerText.includes('Send Reset Link')) {
                    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';
                } else {
                    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Updating...';
                }
                
                btn.style.opacity = '0.75';
                btn.style.pointerEvents = 'none';
            });
        }
    </script>
</body>
</html>