<?php
// admin_login_customization.php
require_once 'connection_db.php';

// Check admin authentication
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

// Get current page for sidebar active state
$current_page = basename($_SERVER['PHP_SELF']);

// Function to convert rgba to hex
function rgbaToHex($rgba) {
    if (strpos($rgba, '#') === 0) return $rgba; // Already hex
    
    preg_match('/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/', $rgba, $matches);
    if (count($matches) >= 4) {
        $r = intval($matches[1]);
        $g = intval($matches[2]);
        $b = intval($matches[3]);
        return sprintf("#%02x%02x%02x", $r, $g, $b);
    }
    return '#FFFFFF'; // Default white
}

// Function to extract alpha from rgba
function getAlphaFromRgba($rgba) {
    preg_match('/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/', $rgba, $matches);
    if (isset($matches[4])) {
        return floatval($matches[4]) * 100;
    }
    return 25; // Default 25%
}

// Handle image upload
if (isset($_FILES['login_image']) && $_FILES['login_image']['error'] === 0) {
    $target_dir = $_SERVER['DOCUMENT_ROOT'] . "/images/login/";
    
    // Create directory if it doesn't exist
    if (!file_exists($target_dir)) {
        mkdir($target_dir, 0755, true);
    }
    
    $file_extension = strtolower(pathinfo($_FILES['login_image']['name'], PATHINFO_EXTENSION));
    $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    
    if (in_array($file_extension, $allowed_extensions)) {
        // Delete old image if exists
        $old_image = $conn->query("SELECT setting_value FROM login_customization WHERE setting_key = 'login_background'");
        if ($old_image->num_rows > 0) {
            $old_file = $old_image->fetch_assoc()['setting_value'];
            if ($old_file && file_exists($target_dir . $old_file) && $old_file !== 'default_login.jpg') {
                unlink($target_dir . $old_file);
            }
        }
        
        $file_name = "login_bg_" . time() . "." . $file_extension;
        $target_path = $target_dir . $file_name;
        
        // Move uploaded file
        if (move_uploaded_file($_FILES['login_image']['tmp_name'], $target_path)) {
            // Update database
            $stmt = $conn->prepare("INSERT INTO login_customization (setting_type, setting_key, setting_value) 
                                   VALUES ('image', 'login_background', ?) 
                                   ON DUPLICATE KEY UPDATE setting_value = ?");
            $stmt->bind_param("ss", $file_name, $file_name);
            $stmt->execute();
            
            echo json_encode([
                'success' => true,
                'title' => 'Success!',
                'text' => 'Login image updated successfully!',
                'icon' => 'success'
            ]);
            exit;
        } else {
            echo json_encode([
                'success' => false,
                'title' => 'Error!',
                'text' => 'Failed to upload image. Please check permissions.',
                'icon' => 'error'
            ]);
            exit;
        }
    } else {
        echo json_encode([
            'success' => false,
            'title' => 'Invalid File',
            'text' => 'Invalid file type. Allowed: JPG, PNG, GIF, WEBP',
            'icon' => 'warning'
        ]);
        exit;
    }
}

// Handle AJAX form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $response = ['success' => false, 'title' => 'Error', 'text' => 'Action not implemented', 'icon' => 'error'];
    
    switch($action) {
        case 'update_colors':
            // Update color settings
            $colors = [
                'primary_color' => $_POST['primary_color'],
                'primary_hover' => $_POST['primary_hover'],
                'secondary_color' => $_POST['secondary_color'],
                'bg_color' => $_POST['bg_color'],
                'card_bg' => $_POST['card_bg']
            ];
            
            $success = true;
            foreach ($colors as $key => $value) {
                $stmt = $conn->prepare("INSERT INTO login_customization (setting_type, setting_key, setting_value) 
                                       VALUES ('color', ?, ?) 
                                       ON DUPLICATE KEY UPDATE setting_value = ?");
                $stmt->bind_param("sss", $key, $value, $value);
                if (!$stmt->execute()) {
                    $success = false;
                    break;
                }
                $stmt->close();
            }
            
            if ($success) {
                $response = [
                    'success' => true,
                    'title' => 'Success!',
                    'text' => 'Color settings updated successfully!',
                    'icon' => 'success'
                ];
            } else {
                $response = [
                    'success' => false,
                    'title' => 'Error!',
                    'text' => 'Failed to save color settings.',
                    'icon' => 'error'
                ];
            }
            break;
            
        case 'update_glass':
            // Get opacity from slider
            $opacity = isset($_POST['glass_opacity']) ? intval($_POST['glass_opacity']) : 25;
            $alpha = $opacity / 100;
            
            // Convert hex to rgba with opacity
            $glass_start_hex = $_POST['glass_start_hex'];
            $glass_end_hex = $_POST['glass_end_hex'];
            $glass_border_hex = $_POST['glass_border_hex'];
            
            // Convert hex to rgba
            function hexToRgba($hex, $alpha = 1) {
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
            
            // Start is more opaque, end is more transparent
            $glass_start_rgba = hexToRgba($glass_start_hex, $alpha);
            $glass_end_rgba = hexToRgba($glass_end_hex, $alpha * 0.4);
            $glass_border_rgba = hexToRgba($glass_border_hex, $alpha * 0.5);
            
            // Update glass effect settings
            $glass_colors = [
                'glass_gradient_start' => $glass_start_rgba,
                'glass_gradient_end' => $glass_end_rgba,
                'glass_border_color' => $glass_border_rgba
            ];
            
            $success = true;
            foreach ($glass_colors as $key => $value) {
                $stmt = $conn->prepare("INSERT INTO login_customization (setting_type, setting_key, setting_value) 
                                       VALUES ('color', ?, ?) 
                                       ON DUPLICATE KEY UPDATE setting_value = ?");
                $stmt->bind_param("sss", $key, $value, $value);
                if (!$stmt->execute()) {
                    $success = false;
                    break;
                }
                $stmt->close();
            }
            
            if ($success) {
                $response = [
                    'success' => true,
                    'title' => 'Success!',
                    'text' => 'Glass effect settings updated successfully!',
                    'icon' => 'success'
                ];
            } else {
                $response = [
                    'success' => false,
                    'title' => 'Error!',
                    'text' => 'Failed to save glass settings.',
                    'icon' => 'error'
                ];
            }
            break;
            
        case 'update_text':
            // Update text settings
            $texts = [
                'institution_name' => $_POST['institution_name'],
                'login_title' => $_POST['login_title'],
                'login_subtitle' => $_POST['login_subtitle']
            ];
            
            $success = true;
            foreach ($texts as $key => $value) {
                $stmt = $conn->prepare("INSERT INTO login_customization (setting_type, setting_key, setting_value) 
                                       VALUES ('text', ?, ?) 
                                       ON DUPLICATE KEY UPDATE setting_value = ?");
                $stmt->bind_param("sss", $key, $value, $value);
                if (!$stmt->execute()) {
                    $success = false;
                    break;
                }
                $stmt->close();
            }
            
            if ($success) {
                $response = [
                    'success' => true,
                    'title' => 'Success!',
                    'text' => 'Text settings updated successfully!',
                    'icon' => 'success'
                ];
            } else {
                $response = [
                    'success' => false,
                    'title' => 'Error!',
                    'text' => 'Failed to save text settings.',
                    'icon' => 'error'
                ];
            }
            break;
    }
    
    header('Content-Type: application/json');
    echo json_encode($response);
    exit;
}

// Get current settings for display
$settings = [];
$result = $conn->query("SELECT setting_key, setting_value FROM login_customization WHERE is_active = 1");
while ($row = $result->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

// Set default values if not in database
$defaults = [
    'primary_color' => '#0056A6',
    'primary_hover' => '#003D75',
    'secondary_color' => '#F9A825',
    'bg_color' => '#F0F8FF',
    'card_bg' => '#FFFFFF',
    'glass_gradient_start' => 'rgba(255, 255, 255, 0.25)',
    'glass_gradient_end' => 'rgba(255, 255, 255, 0.1)',
    'glass_border_color' => 'rgba(255, 255, 255, 0.2)',
    'login_background' => 'default_login.jpg',
    'institution_name' => 'Zamboanga Peninsula Polytechnic State University',
    'login_title' => 'Academic Portal',
    'login_subtitle' => 'Excellence in Technical Education'
];

foreach ($defaults as $key => $value) {
    if (!isset($settings[$key])) {
        $settings[$key] = $value;
    }
}

// Convert rgba to hex for color pickers
$glass_start_hex = rgbaToHex($settings['glass_gradient_start']);
$glass_end_hex = rgbaToHex($settings['glass_gradient_end']);
$glass_border_hex = rgbaToHex($settings['glass_border_color']);
$glass_opacity = getAlphaFromRgba($settings['glass_gradient_start']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login Page Customization | Admin</title>
    
    <!-- Bootstrap 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <style>
        :root {
            --sidebar-width: 250px;
            --primary: #4a6cf7;
            --primary-dark: #3a56d4;
            --secondary: #6c757d;
            --success: #28a745;
            --warning: #ffc107;
            --danger: #dc3545;
            --light: #f8f9fa;
            --dark: #212529;
            --border-color: #e9ecef;
            --card-shadow: 0 2px 10px rgba(0,0,0,0.08);
            --transition: all 0.3s ease;
        }

        body {
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            background-color: #f5f7fb;
            color: #333;
            margin: 0;
            padding: 0;
            min-height: 100vh;
        }

        .wrapper {
            display: flex;
            min-height: 100vh;
        }

        .main-content {
            flex: 1;
            margin-left: var(--sidebar-width);
            padding: 20px;
            transition: var(--transition);
        }

        @media (max-width: 768px) {
            .main-content {
                margin-left: 0;
                padding: 15px;
            }
        }

        .page-header {
            background: white;
            border-radius: 12px;
            padding: 20px 25px;
            margin-bottom: 25px;
            box-shadow: var(--card-shadow);
            border-left: 4px solid var(--primary);
        }

        .page-title {
            font-size: 1.5rem;
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 5px;
        }

        .page-subtitle {
            color: var(--secondary);
            font-size: 0.9rem;
        }

        /* Two Column Layout */
        .two-column-layout {
            display: flex;
            gap: 20px;
            margin-bottom: 25px;
        }

        .preview-column {
            flex: 1;
            max-width: 500px;
        }

        .customization-column {
            flex: 1;
        }

        @media (max-width: 1200px) {
            .two-column-layout {
                flex-direction: column;
            }
            
            .preview-column {
                max-width: 100%;
            }
        }

        /* Preview Card */
        .preview-card {
            background: white;
            border-radius: 12px;
            border: none;
            box-shadow: var(--card-shadow);
            overflow: hidden;
            height: 100%;
        }

        .preview-card-header {
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            padding: 15px 20px;
            border-bottom: 1px solid var(--border-color);
            border-radius: 12px 12px 0 0 !important;
        }

        .preview-card-title {
            font-size: 1rem;
            font-weight: 600;
            color: var(--dark);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .preview-container {
            background: <?php echo $settings['bg_color']; ?>;
            padding: 20px;
            min-height: 450px;
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .preview-container::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-image: url('<?php echo "/images/login/" . $settings['login_background']; ?>');
            background-size: cover;
            background-position: center;
            opacity: 0.7;
            z-index: 0;
        }

        .preview-wrapper {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 400px;
        }

        .preview-login-card {
            display: flex;
            background: <?php echo $settings['card_bg']; ?>;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.08);
            min-height: 350px;
            width: 100%;
        }

        .preview-left {
            flex: 1;
            background: linear-gradient(135deg, 
                <?php echo $settings['glass_gradient_start']; ?>, 
                <?php echo $settings['glass_gradient_end']; ?>);
            position: relative;
            overflow: hidden;
            padding: 20px;
            display: flex;
            flex-direction: column;
            border-right: 1px solid <?php echo $settings['glass_border_color']; ?>;
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
        }

        .preview-left::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-image: url('<?php echo "/images/login/" . $settings['login_background']; ?>');
            background-size: cover;
            background-position: center;
            opacity: 0.3;
            z-index: -1;
        }

        .preview-left-content {
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
            color: white;
        }

        .preview-page-title {
            font-size: 1.2rem;
            font-weight: 700;
            margin-bottom: 6px;
            text-shadow: 0 2px 4px rgba(0,0,0,0.3);
            line-height: 1.2;
        }

        .preview-page-subtitle {
            font-size: 0.75rem;
            color: rgba(255, 255, 255, 0.9);
            margin-bottom: 15px;
            font-weight: 400;
        }

        .preview-institution-info {
            margin-top: auto;
            padding-top: 10px;
            border-top: 1px solid rgba(255, 255, 255, 0.2);
        }

        .preview-institution-name {
            font-weight: 600;
            font-size: 0.7rem;
            color: white;
            display: flex;
            align-items: center;
            gap: 6px;
            opacity: 0.9;
        }

        .preview-right {
            flex: 1;
            padding: 20px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            background: <?php echo $settings['card_bg']; ?>;
        }

        .preview-brand-container {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
        }

        .preview-logo-icon {
            background: <?php echo $settings['primary_color']; ?>;
            width: 35px;
            height: 35px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 0.9rem;
        }

        .preview-logo-text {
            font-size: 1rem;
            font-weight: 700;
            color: <?php echo $settings['primary_color']; ?>;
        }

        .preview-logo-text span {
            color: <?php echo $settings['secondary_color']; ?>;
        }

        .preview-welcome-title {
            font-size: 1rem;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 4px;
        }

        .preview-welcome-subtitle {
            color: #64748b;
            font-size: 0.75rem;
            margin-bottom: 15px;
        }

        .preview-form-control {
            width: 100%;
            height: 35px;
            padding: 0 10px;
            border: 1.5px solid <?php echo $settings['primary_color']; ?>;
            border-radius: 6px;
            font-size: 0.8rem;
            margin-bottom: 10px;
            background: #f8fafc;
        }

        .preview-login-button {
            width: 100%;
            height: 35px;
            background: linear-gradient(135deg, <?php echo $settings['primary_color']; ?>, <?php echo $settings['primary_hover']; ?>);
            border: none;
            border-radius: 6px;
            color: white;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            margin-top: 10px;
        }

        /* Customization Card */
        .customization-card {
            background: white;
            border-radius: 12px;
            border: none;
            box-shadow: var(--card-shadow);
            overflow: hidden;
            height: 100%;
        }

        .customization-card-header {
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            padding: 15px 20px;
            border-bottom: 1px solid var(--border-color);
            border-radius: 12px 12px 0 0 !important;
        }

        .customization-card-title {
            font-size: 1rem;
            font-weight: 600;
            color: var(--dark);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .tab-content-area {
            padding: 0;
        }

        .nav-tabs-custom {
            border-bottom: 2px solid var(--border-color);
            padding: 0 20px;
            background: white;
        }

        .nav-tabs-custom .nav-link {
            border: none;
            color: var(--secondary);
            font-weight: 500;
            padding: 12px 16px;
            border-radius: 8px 8px 0 0;
            margin-right: 5px;
            background: transparent;
            font-size: 0.85rem;
            transition: var(--transition);
        }

        .nav-tabs-custom .nav-link:hover {
            color: var(--primary);
            background: rgba(74, 108, 247, 0.05);
        }

        .nav-tabs-custom .nav-link.active {
            color: var(--primary);
            background: white;
            border-bottom: 3px solid var(--primary);
        }

        .tab-pane-custom {
            padding: 20px;
            max-height: 500px;
            overflow-y: auto;
        }

        /* Form Elements */
        .form-label-custom {
            font-weight: 600;
            color: var(--dark);
            font-size: 0.85rem;
            margin-bottom: 6px;
        }

        .form-control-custom {
            border: 2px solid var(--border-color);
            border-radius: 8px;
            padding: 8px 12px;
            font-size: 0.85rem;
            transition: var(--transition);
            height: 40px;
        }

        .form-control-custom:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(74, 108, 247, 0.1);
        }

        .form-text-custom {
            color: var(--secondary);
            font-size: 0.75rem;
            margin-top: 4px;
        }

        /* Color Picker Group */
        .color-picker-group {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 12px;
        }

        .color-preview {
            width: 40px;
            height: 40px;
            border-radius: 8px;
            border: 2px solid var(--border-color);
            cursor: pointer;
            transition: var(--transition);
            flex-shrink: 0;
        }

        .color-preview:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 10px rgba(0,0,0,0.1);
        }

        .color-inputs {
            flex: 1;
        }

        /* Glass Preview */
        .glass-preview {
            height: 50px;
            border-radius: 10px;
            margin: 15px 0;
            background: linear-gradient(135deg, 
                <?php echo $settings['glass_gradient_start']; ?>, 
                <?php echo $settings['glass_gradient_end']; ?>);
            border: 1px solid <?php echo $settings['glass_border_color']; ?>;
            backdrop-filter: blur(10px);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--dark);
            font-weight: 500;
            font-size: 0.85rem;
        }

        /* Buttons */
        .btn-custom {
            padding: 8px 20px;
            border-radius: 8px;
            font-weight: 500;
            font-size: 0.85rem;
            border: none;
            transition: var(--transition);
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
        }

        .btn-custom-primary {
            background: var(--primary);
            color: white;
        }

        .btn-custom-primary:hover {
            background: var(--primary-dark);
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 4px 10px rgba(74, 108, 247, 0.3);
        }

        .btn-custom-outline {
            background: white;
            color: var(--secondary);
            border: 2px solid var(--border-color);
        }

        .btn-custom-outline:hover {
            background: var(--light);
            border-color: var(--primary);
            color: var(--primary);
            transform: translateY(-2px);
        }

        /* Range Slider */
        .range-slider {
            -webkit-appearance: none;
            width: 100%;
            height: 6px;
            border-radius: 4px;
            background: linear-gradient(to right, #dee2e6, #adb5bd);
            outline: none;
        }

        .range-slider::-webkit-slider-thumb {
            -webkit-appearance: none;
            width: 18px;
            height: 18px;
            border-radius: 50%;
            background: var(--primary);
            cursor: pointer;
            border: 3px solid white;
            box-shadow: 0 2px 5px rgba(0,0,0,0.2);
        }

        /* Image Preview */
        .image-preview-container {
            border: 2px dashed var(--border-color);
            border-radius: 10px;
            padding: 15px;
            text-align: center;
            background: var(--light);
            transition: var(--transition);
            margin-bottom: 15px;
        }

        .current-image {
            max-width: 100%;
            border-radius: 8px;
            margin-bottom: 10px;
            box-shadow: 0 4px 10px rgba(0,0,0,0.1);
            max-height: 150px;
            object-fit: cover;
        }

        .action-buttons {
            display: flex;
            gap: 10px;
            margin-top: 15px;
        }

        /* Animation */
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .animate-fade-in {
            animation: fadeIn 0.5s ease-out;
        }
    </style>
</head>
<body>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include 'admin_sidebar.php'; ?>

        <!-- Main Content -->
        <div class="main-content">
            <!-- Page Header -->
            <div class="page-header animate-fade-in">
                <h1 class="page-title">
                    <i class="fas fa-palette text-primary me-2"></i>Login Page Customization
                </h1>
                <p class="page-subtitle">
                    Customize the appearance and branding of your login page
                </p>
            </div>

            <!-- Two Column Layout -->
            <div class="two-column-layout animate-fade-in">
                <!-- Preview Column -->
                <div class="preview-column">
                    <div class="preview-card">
                        <div class="preview-card-header">
                            <h2 class="preview-card-title">
                                <i class="fas fa-eye me-2"></i>Live Preview
                                <span class="badge bg-primary ms-2">Real-time</span>
                            </h2>
                        </div>
                        <div class="preview-container">
                            <div class="preview-wrapper">
                                <div class="preview-login-card">
                                    <!-- Left Side: Glass Effect -->
                                    <div class="preview-left">
                                        <div class="preview-left-content">
                                            <h3 class="preview-page-title"><?php echo htmlspecialchars($settings['login_title']); ?></h3>
                                            <p class="preview-page-subtitle"><?php echo htmlspecialchars($settings['login_subtitle']); ?></p>
                                        </div>

                                        <div class="preview-institution-info">
                                            <div class="preview-institution-name">
                                                <i class="fas fa-university fa-sm"></i>
                                                <?php echo htmlspecialchars($settings['institution_name']); ?>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Right Side: Login Form -->
                                    <div class="preview-right">
                                        <div class="preview-brand-container">
                                            <div class="preview-logo-icon">
                                                <i class="fas fa-shield-alt"></i>
                                            </div>
                                            <div class="preview-logo-text">Geo<span>Track</span></div>
                                        </div>
                                        
                                        <h4 class="preview-welcome-title">Welcome Back</h4>
                                        <p class="preview-welcome-subtitle">Sign in to your account</p>
                                        
                                        <input type="text" class="preview-form-control" placeholder="Username or Email">
                                        <input type="password" class="preview-form-control" placeholder="Password">
                                        <button class="preview-login-button">Sign In</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Customization Column -->
                <div class="customization-column">
                    <div class="customization-card">
                        <div class="customization-card-header">
                            <h2 class="customization-card-title">
                                <i class="fas fa-sliders-h me-2"></i>Customization Panel
                            </h2>
                        </div>
                        
                        <div class="tab-content-area">
                            <ul class="nav nav-tabs-custom" id="customizationTabs" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link active" id="image-tab" data-bs-toggle="tab" data-bs-target="#image">
                                        <i class="fas fa-image me-2"></i>Image
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="colors-tab" data-bs-toggle="tab" data-bs-target="#colors">
                                        <i class="fas fa-fill-drip me-2"></i>Colors
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="glass-tab" data-bs-toggle="tab" data-bs-target="#glass">
                                        <i class="fas fa-gem me-2"></i>Glass
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="text-tab" data-bs-toggle="tab" data-bs-target="#text">
                                        <i class="fas fa-font me-2"></i>Text
                                    </button>
                                </li>
                            </ul>
                            
                            <div class="tab-content" id="customizationTabsContent">
                                <!-- Image Tab -->
                                <div class="tab-pane fade show active tab-pane-custom" id="image" role="tabpanel">
                                    <form method="POST" enctype="multipart/form-data" id="imageForm">
                                        <div class="image-preview-container">
                                            <label class="form-label-custom d-block mb-3">
                                                <i class="fas fa-upload me-2"></i>Upload Background Image
                                            </label>
                                            
                                            <div class="mb-3">
                                                <input type="file" class="form-control-custom" name="login_image" 
                                                       accept="image/*" required id="imageInput">
                                            </div>
                                            
                                            <?php 
                                            $image_path = "/images/login/" . $settings['login_background'];
                                            $full_path = $_SERVER['DOCUMENT_ROOT'] . $image_path;
                                            ?>
                                            <?php if (file_exists($full_path)): ?>
                                                <div class="mt-3">
                                                    <label class="form-label-custom d-block mb-2">Current Image</label>
                                                    <img src="<?php echo $image_path; ?>" class="current-image w-100" id="currentImagePreview">
                                                    <small class="text-muted d-block mt-2">
                                                        <i class="fas fa-image me-1"></i>
                                                        <span id="currentImageName"><?php echo $settings['login_background']; ?></span>
                                                    </small>
                                                </div>
                                            <?php endif; ?>
                                            
                                            <div class="form-text-custom mt-2">
                                                Recommended: 1920x1080px, Max 5MB. Formats: JPG, PNG, GIF, WEBP
                                            </div>
                                        </div>
                                        
                                        <div class="action-buttons">
                                            <button type="button" class="btn-custom btn-custom-primary" id="uploadBtn">
                                                <i class="fas fa-cloud-upload-alt me-2"></i>Upload Image
                                            </button>
                                            
                                            <button type="button" class="btn-custom btn-custom-outline" onclick="resetBackground()">
                                                <i class="fas fa-undo me-2"></i>Reset to Default
                                            </button>
                                        </div>
                                    </form>
                                </div>
                                
                                <!-- Colors Tab -->
                                <div class="tab-pane fade tab-pane-custom" id="colors" role="tabpanel">
                                    <form method="POST" id="colorsForm">
                                        <input type="hidden" name="action" value="update_colors">
                                        <div class="row">
                                            <div class="col-md-6">
                                                <h6 class="fw-bold mb-3 text-primary small">
                                                    <i class="fas fa-palette me-2"></i>Primary Colors
                                                </h6>
                                                
                                                <div class="color-picker-group">
                                                    <div class="color-preview" 
                                                         style="background-color: <?php echo $settings['primary_color']; ?>;"
                                                         onclick="document.querySelector('input[name=\"primary_color\"]').click()">
                                                        <span class="text-white small">Primary</span>
                                                    </div>
                                                    <div class="color-inputs">
                                                        <label class="form-label-custom">Primary Color</label>
                                                        <input type="color" class="form-control form-control-color" 
                                                               name="primary_color" value="<?php echo $settings['primary_color']; ?>"
                                                               style="height: 40px;">
                                                        <div class="form-text-custom">Main brand color</div>
                                                    </div>
                                                </div>
                                                
                                                <div class="color-picker-group">
                                                    <div class="color-preview" 
                                                         style="background-color: <?php echo $settings['primary_hover']; ?>;"
                                                         onclick="document.querySelector('input[name=\"primary_hover\"]').click()">
                                                        <span class="text-white small">Hover</span>
                                                    </div>
                                                    <div class="color-inputs">
                                                        <label class="form-label-custom">Primary Hover</label>
                                                        <input type="color" class="form-control form-control-color" 
                                                               name="primary_hover" value="<?php echo $settings['primary_hover']; ?>"
                                                               style="height: 40px;">
                                                        <div class="form-text-custom">Hover color</div>
                                                    </div>
                                                </div>
                                                
                                                <div class="color-picker-group">
                                                    <div class="color-preview" 
                                                         style="background-color: <?php echo $settings['secondary_color']; ?>;"
                                                         onclick="document.querySelector('input[name=\"secondary_color\"]').click()">
                                                        <span class="text-white small">Accent</span>
                                                    </div>
                                                    <div class="color-inputs">
                                                        <label class="form-label-custom">Secondary Color</label>
                                                        <input type="color" class="form-control form-control-color" 
                                                               name="secondary_color" value="<?php echo $settings['secondary_color']; ?>"
                                                               style="height: 40px;">
                                                        <div class="form-text-custom">Accent color</div>
                                                    </div>
                                                </div>
                                            </div>
                                            
                                            <div class="col-md-6">
                                                <h6 class="fw-bold mb-3 text-primary small">
                                                    <i class="fas fa-layer-group me-2"></i>Background Colors
                                                </h6>
                                                
                                                <div class="color-picker-group">
                                                    <div class="color-preview" 
                                                         style="background-color: <?php echo $settings['bg_color']; ?>;"
                                                         onclick="document.querySelector('input[name=\"bg_color\"]').click()">
                                                        <span class="text-dark small">BG</span>
                                                    </div>
                                                    <div class="color-inputs">
                                                        <label class="form-label-custom">Background Color</label>
                                                        <input type="color" class="form-control form-control-color" 
                                                               name="bg_color" value="<?php echo $settings['bg_color']; ?>"
                                                               style="height: 40px;">
                                                        <div class="form-text-custom">Main page background</div>
                                                    </div>
                                                </div>
                                                
                                                <div class="color-picker-group">
                                                    <div class="color-preview" 
                                                         style="background-color: <?php echo $settings['card_bg']; ?>;"
                                                         onclick="document.querySelector('input[name=\"card_bg\"]').click()">
                                                        <span class="text-dark small">Card</span>
                                                    </div>
                                                    <div class="color-inputs">
                                                        <label class="form-label-custom">Card Background</label>
                                                        <input type="color" class="form-control form-control-color" 
                                                               name="card_bg" value="<?php echo $settings['card_bg']; ?>"
                                                               style="height: 40px;">
                                                        <div class="form-text-custom">Form card background</div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        
                                        <div class="action-buttons mt-3">
                                            <button type="submit" class="btn-custom btn-custom-primary" id="saveColorsBtn">
                                                <i class="fas fa-save me-2"></i>Save Colors
                                            </button>
                                            
                                            <button type="button" class="btn-custom btn-custom-outline" onclick="resetColors()">
                                                <i class="fas fa-undo me-2"></i>Reset to ZPSU
                                            </button>
                                        </div>
                                    </form>
                                </div>
                                
                                <!-- Glass Effect Tab -->
                                <div class="tab-pane fade tab-pane-custom" id="glass" role="tabpanel">
                                    <form method="POST" id="glassForm">
                                        <input type="hidden" name="action" value="update_glass">
                                        <div class="mb-3">
                                            <label class="form-label-custom">Glass Effect Preview</label>
                                            <div class="glass-preview" id="glassPreview">
                                                <i class="fas fa-gem me-2"></i> Glassmorphism Effect
                                            </div>
                                        </div>
                                        
                                        <div class="row">
                                            <div class="col-md-4">
                                                <div class="color-picker-group">
                                                    <div class="color-preview" 
                                                         style="background-color: <?php echo $glass_start_hex; ?>;"
                                                         onclick="document.getElementById('glass_start_hex').click()">
                                                        <span class="text-dark small">Start</span>
                                                    </div>
                                                    <div>
                                                        <label class="form-label-custom">Start Color</label>
                                                        <input type="color" class="form-control form-control-color" 
                                                               name="glass_start_hex" id="glass_start_hex" 
                                                               value="<?php echo $glass_start_hex; ?>"
                                                               style="height: 40px;">
                                                    </div>
                                                </div>
                                                <div class="form-text-custom">Start color (more opaque)</div>
                                            </div>
                                            
                                            <div class="col-md-4">
                                                <div class="color-picker-group">
                                                    <div class="color-preview" 
                                                         style="background-color: <?php echo $glass_end_hex; ?>;"
                                                         onclick="document.getElementById('glass_end_hex').click()">
                                                        <span class="text-dark small">End</span>
                                                    </div>
                                                    <div>
                                                        <label class="form-label-custom">End Color</label>
                                                        <input type="color" class="form-control form-control-color" 
                                                               name="glass_end_hex" id="glass_end_hex"
                                                               value="<?php echo $glass_end_hex; ?>"
                                                               style="height: 40px;">
                                                    </div>
                                                </div>
                                                <div class="form-text-custom">End color (more transparent)</div>
                                            </div>
                                            
                                            <div class="col-md-4">
                                                <div class="color-picker-group">
                                                    <div class="color-preview" 
                                                         style="background-color: <?php echo $glass_border_hex; ?>;"
                                                         onclick="document.getElementById('glass_border_hex').click()">
                                                        <span class="text-dark small">Border</span>
                                                    </div>
                                                    <div>
                                                        <label class="form-label-custom">Border Color</label>
                                                        <input type="color" class="form-control form-control-color" 
                                                               name="glass_border_hex" id="glass_border_hex"
                                                               value="<?php echo $glass_border_hex; ?>"
                                                               style="height: 40px;">
                                                    </div>
                                                </div>
                                                <div class="form-text-custom">Glass border color</div>
                                            </div>
                                        </div>
                                        
                                        <div class="mt-3">
                                            <label class="form-label-custom d-block mb-2">
                                                <i class="fas fa-adjust me-2"></i>Opacity Control
                                                <span class="badge bg-primary ms-2" id="opacityValue"><?php echo $glass_opacity; ?>%</span>
                                            </label>
                                            <input type="range" class="range-slider" id="glassOpacity" min="0" max="100" 
                                                   value="<?php echo $glass_opacity; ?>" name="glass_opacity"
                                                   oninput="updateGlassOpacity(this.value)">
                                            <div class="d-flex justify-content-between small text-muted mt-2">
                                                <span>Transparent</span>
                                                <span>Opaque</span>
                                            </div>
                                        </div>
                                        
                                        <div class="action-buttons mt-3">
                                            <button type="submit" class="btn-custom btn-custom-primary" id="saveGlassBtn">
                                                <i class="fas fa-save me-2"></i>Save Glass Settings
                                            </button>
                                        </div>
                                    </form>
                                </div>
                                
                                <!-- Text Tab -->
                                <div class="tab-pane fade tab-pane-custom" id="text" role="tabpanel">
                                    <form method="POST" id="textForm">
                                        <input type="hidden" name="action" value="update_text">
                                        <div class="mb-3">
                                            <label class="form-label-custom">
                                                <i class="fas fa-university me-2"></i>Institution Name
                                            </label>
                                            <input type="text" class="form-control-custom" name="institution_name" 
                                                   value="<?php echo htmlspecialchars($settings['institution_name']); ?>" required>
                                            <div class="form-text-custom">Displayed at the bottom of the login page</div>
                                        </div>
                                        
                                        <div class="mb-3">
                                            <label class="form-label-custom">
                                                <i class="fas fa-heading me-2"></i>Login Title
                                            </label>
                                            <input type="text" class="form-control-custom" name="login_title" 
                                                   value="<?php echo htmlspecialchars($settings['login_title']); ?>" required>
                                            <div class="form-text-custom">Main heading on the glass effect side</div>
                                        </div>
                                        
                                        <div class="mb-3">
                                            <label class="form-label-custom">
                                                <i class="fas fa-quote-left me-2"></i>Login Subtitle
                                            </label>
                                            <input type="text" class="form-control-custom" name="login_subtitle" 
                                                   value="<?php echo htmlspecialchars($settings['login_subtitle']); ?>" required>
                                            <div class="form-text-custom">Tagline or description below the title</div>
                                        </div>
                                        
                                        <div class="action-buttons">
                                            <button type="submit" class="btn-custom btn-custom-primary" id="saveTextBtn">
                                                <i class="fas fa-save me-2"></i>Save Text Settings
                                            </button>
                                            
                                            <button type="button" class="btn-custom btn-custom-outline" onclick="resetText()">
                                                <i class="fas fa-undo me-2"></i>Reset to Default
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <!-- Custom JavaScript -->
    <script>
        // Initialize tabs
        const triggerTabList = [].slice.call(document.querySelectorAll('#customizationTabs button'));
        triggerTabList.forEach(function (triggerEl) {
            const tabTrigger = new bootstrap.Tab(triggerEl);
            triggerEl.addEventListener('click', function (event) {
                event.preventDefault();
                tabTrigger.show();
            });
        });

        // Function to update live preview
        function updateLivePreview() {
            // Update background color
            const previewContainer = document.querySelector('.preview-container');
            if (previewContainer) {
                previewContainer.style.backgroundColor = document.querySelector('input[name="bg_color"]').value;
            }

            // Update card background
            const previewCard = document.querySelector('.preview-login-card');
            if (previewCard) {
                previewCard.style.backgroundColor = document.querySelector('input[name="card_bg"]').value;
            }

            const previewRight = document.querySelector('.preview-right');
            if (previewRight) {
                previewRight.style.backgroundColor = document.querySelector('input[name="card_bg"]').value;
            }

            // Update logo colors
            const logoText = document.querySelector('.preview-logo-text');
            if (logoText) {
                logoText.style.color = document.querySelector('input[name="primary_color"]').value;
                const accentSpan = logoText.querySelector('span');
                if (accentSpan) {
                    accentSpan.style.color = document.querySelector('input[name="secondary_color"]').value;
                }
            }

            // Update logo icon background
            const logoIcon = document.querySelector('.preview-logo-icon');
            if (logoIcon) {
                logoIcon.style.backgroundColor = document.querySelector('input[name="primary_color"]').value;
            }

            // Update button
            const loginButton = document.querySelector('.preview-login-button');
            if (loginButton) {
                loginButton.style.background = `linear-gradient(135deg, ${document.querySelector('input[name="primary_color"]').value}, ${document.querySelector('input[name="primary_hover"]').value})`;
            }

            // Update form border
            const formControls = document.querySelectorAll('.preview-form-control');
            formControls.forEach(control => {
                control.style.borderColor = document.querySelector('input[name="primary_color"]').value;
            });

            // Update glass effect
            updateGlassEffect();
        }

        // Function to update glass effect in preview
        function updateGlassEffect() {
            const startHex = document.getElementById('glass_start_hex').value;
            const endHex = document.getElementById('glass_end_hex').value;
            const borderHex = document.getElementById('glass_border_hex').value;
            const opacity = document.getElementById('glassOpacity').value;
            const alpha = opacity / 100;

            // Convert hex to rgba
            function hexToRgba(hex, alpha = 1) {
                hex = hex.replace('#', '');
                const r = parseInt(hex.substring(0, 2), 16);
                const g = parseInt(hex.substring(2, 4), 16);
                const b = parseInt(hex.substring(4, 6), 16);
                return `rgba(${r}, ${g}, ${b}, ${alpha})`;
            }

            const startRgba = hexToRgba(startHex, alpha);
            const endRgba = hexToRgba(endHex, alpha * 0.4);
            const borderRgba = hexToRgba(borderHex, alpha * 0.5);

            // Update glass preview
            const glassPreview = document.getElementById('glassPreview');
            if (glassPreview) {
                glassPreview.style.background = `linear-gradient(135deg, ${startRgba}, ${endRgba})`;
                glassPreview.style.borderColor = borderRgba;
            }

            // Update main preview glass effect
            const previewLeft = document.querySelector('.preview-left');
            if (previewLeft) {
                previewLeft.style.background = `linear-gradient(135deg, ${startRgba}, ${endRgba})`;
                previewLeft.style.borderRightColor = borderRgba;
            }
        }

        // Function to update glass opacity
        function updateGlassOpacity(value) {
            document.getElementById('opacityValue').textContent = value + '%';
            updateGlassEffect();
        }

        // Color picker event listeners
        document.querySelectorAll('input[type="color"]').forEach(colorInput => {
            colorInput.addEventListener('input', function() {
                updateLivePreview();
                
                // Update color preview box
                const colorText = this.closest('.color-picker-group')?.querySelector('.color-preview span')?.textContent.toLowerCase();
                if (colorText) {
                    const previewBox = this.closest('.color-picker-group').querySelector('.color-preview');
                    previewBox.style.backgroundColor = this.value;
                }
            });
        });

        // Image upload handler
        document.getElementById('uploadBtn').addEventListener('click', function() {
            const fileInput = document.getElementById('imageInput');
            if (!fileInput.files[0]) {
                Swal.fire({
                    title: 'No File Selected',
                    text: 'Please select an image file to upload.',
                    icon: 'warning',
                    confirmButtonText: 'OK'
                });
                return;
            }

            const submitBtn = this;
            const originalHtml = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Uploading...';
            submitBtn.disabled = true;

            const formData = new FormData();
            formData.append('login_image', fileInput.files[0]);

            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        title: data.title,
                        text: data.text,
                        icon: data.icon,
                        confirmButtonText: 'OK'
                    }).then(() => {
                        // Reload page to show new image
                        location.reload();
                    });
                } else {
                    Swal.fire({
                        title: data.title,
                        text: data.text,
                        icon: data.icon,
                        confirmButtonText: 'OK'
                    });
                }
            })
            .catch(error => {
                Swal.fire({
                    title: 'Error!',
                    text: 'Failed to upload image. Please try again.',
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            })
            .finally(() => {
                submitBtn.innerHTML = originalHtml;
                submitBtn.disabled = false;
            });
        });

        // Colors form submission
        document.getElementById('colorsForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const submitBtn = document.getElementById('saveColorsBtn');
            const originalHtml = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Saving...';
            submitBtn.disabled = true;
            
            const formData = new FormData(this);
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                Swal.fire({
                    title: data.title,
                    text: data.text,
                    icon: data.icon,
                    confirmButtonText: 'OK'
                });
            })
            .catch(error => {
                Swal.fire({
                    title: 'Error!',
                    text: 'Failed to save color settings.',
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            })
            .finally(() => {
                submitBtn.innerHTML = originalHtml;
                submitBtn.disabled = false;
            });
        });

        // Glass form submission
        document.getElementById('glassForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const submitBtn = document.getElementById('saveGlassBtn');
            const originalHtml = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Saving...';
            submitBtn.disabled = true;
            
            const formData = new FormData(this);
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                Swal.fire({
                    title: data.title,
                    text: data.text,
                    icon: data.icon,
                    confirmButtonText: 'OK'
                });
            })
            .catch(error => {
                Swal.fire({
                    title: 'Error!',
                    text: 'Failed to save glass settings.',
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            })
            .finally(() => {
                submitBtn.innerHTML = originalHtml;
                submitBtn.disabled = false;
            });
        });

        // Text form submission
        document.getElementById('textForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const submitBtn = document.getElementById('saveTextBtn');
            const originalHtml = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Saving...';
            submitBtn.disabled = true;
            
            const formData = new FormData(this);
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                Swal.fire({
                    title: data.title,
                    text: data.text,
                    icon: data.icon,
                    confirmButtonText: 'OK'
                }).then(() => {
                    // Update preview text
                    const institutionName = document.querySelector('input[name="institution_name"]').value;
                    const loginTitle = document.querySelector('input[name="login_title"]').value;
                    const loginSubtitle = document.querySelector('input[name="login_subtitle"]').value;
                    
                    document.querySelector('.preview-page-title').textContent = loginTitle;
                    document.querySelector('.preview-page-subtitle').textContent = loginSubtitle;
                    document.querySelector('.preview-institution-name').innerHTML = `<i class="fas fa-university fa-sm"></i> ${institutionName}`;
                });
            })
            .catch(error => {
                Swal.fire({
                    title: 'Error!',
                    text: 'Failed to save text settings.',
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            })
            .finally(() => {
                submitBtn.innerHTML = originalHtml;
                submitBtn.disabled = false;
            });
        });

        // Reset functions
        function resetColors() {
            Swal.fire({
                title: 'Reset Colors?',
                text: 'This will reset all colors to ZPSU defaults. Continue?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#4a6cf7',
                cancelButtonColor: '#6c757d',
                confirmButtonText: 'Yes, reset!',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    // Set ZPSU colors
                    document.querySelector('input[name="primary_color"]').value = '#0056A6';
                    document.querySelector('input[name="primary_hover"]').value = '#003D75';
                    document.querySelector('input[name="secondary_color"]').value = '#F9A825';
                    document.querySelector('input[name="bg_color"]').value = '#F0F8FF';
                    document.querySelector('input[name="card_bg"]').value = '#FFFFFF';
                    
                    // Update previews
                    updateLivePreview();
                    
                    Swal.fire({
                        title: 'Reset Complete!',
                        text: 'Colors have been reset to ZPSU defaults. Click "Save Colors" to apply.',
                        icon: 'success',
                        confirmButtonText: 'OK'
                    });
                }
            });
        }

        function resetText() {
            Swal.fire({
                title: 'Reset Text?',
                text: 'This will reset all text to default values. Continue?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#4a6cf7',
                cancelButtonColor: '#6c757d',
                confirmButtonText: 'Yes, reset!',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    document.querySelector('input[name="institution_name"]').value = 'Zamboanga Peninsula Polytechnic State University';
                    document.querySelector('input[name="login_title"]').value = 'Academic Portal';
                    document.querySelector('input[name="login_subtitle"]').value = 'Excellence in Technical Education';
                    
                    // Update preview
                    document.querySelector('.preview-page-title').textContent = 'Academic Portal';
                    document.querySelector('.preview-page-subtitle').textContent = 'Excellence in Technical Education';
                    document.querySelector('.preview-institution-name').innerHTML = '<i class="fas fa-university fa-sm"></i> Zamboanga Peninsula Polytechnic State University';
                    
                    Swal.fire({
                        title: 'Reset Complete!',
                        text: 'Text has been reset to defaults. Click "Save Text Settings" to apply.',
                        icon: 'success',
                        confirmButtonText: 'OK'
                    });
                }
            });
        }

        function resetBackground() {
            Swal.fire({
                title: 'Reset Background?',
                text: 'This will reset the background image to default. Continue?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#4a6cf7',
                cancelButtonColor: '#6c757d',
                confirmButtonText: 'Yes, reset!',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    // This would need server-side implementation
                    Swal.fire({
                        title: 'Feature Note',
                        text: 'Background reset functionality needs server-side implementation.',
                        icon: 'info',
                        confirmButtonText: 'OK'
                    });
                }
            });
        }

        // Initialize on page load
        document.addEventListener('DOMContentLoaded', function() {
            updateLivePreview();
            
            // Set initial glass opacity
            updateGlassOpacity(<?php echo $glass_opacity; ?>);
        });
    </script>
</body>
</html>