<?php
session_start();
require_once 'connection_db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

// Fetch Years and Sections for the Student Modal
$years_list = [];
$sections_list = [];
$y_result = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC");
if ($y_result) { while($row = $y_result->fetch_assoc()) { $years_list[] = $row; } }

$s_result = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name ASC");
if ($s_result) { while($row = $s_result->fetch_assoc()) { $sections_list[] = $row; } }

$success = false;
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // --- HANDLE SETTINGS UPDATE ---
    if (!isset($_POST['action']) || $_POST['action'] !== 'create_user') {
        try {
            $conn->begin_transaction();
            
            $settings_to_update = [
                'enable_grade_projection' => isset($_POST['enable_grade_projection']) ? '1' : '0',
                'enable_student_registration' => isset($_POST['enable_student_registration']) ? '1' : '0',
                'device_change_cooldown_hours' => $_POST['cooldown_hours'] ?? '24',
                'allow_device_change' => isset($_POST['allow_device_change']) ? '1' : '0',
                'max_device_changes_per_month' => $_POST['max_device_changes'] ?? '3',
                'require_admin_approval_device_change' => isset($_POST['require_admin_approval']) ? '1' : '0',
                'grade_projection_deadline_days' => $_POST['grade_deadline_days'] ?? '30',
                'auto_lock_grades_after_deadline' => isset($_POST['auto_lock_grades']) ? '1' : '0'
            ];
            
            foreach ($settings_to_update as $key => $value) {
                $stmt = $conn->prepare("UPDATE student_settings SET setting_value = ?, updated_at = NOW() WHERE setting_key = ?");
                $stmt->bind_param("ss", $value, $key);
                $stmt->execute();
                $stmt->close();
            }
            
            $conn->commit();
            $success = true;
            $message = "Student settings updated successfully!";
        } catch (Exception $e) {
            $conn->rollback();
            $message = "Error updating settings: " . $e->getMessage();
        }
    } 
    // --- HANDLE MANUAL ACCOUNT CREATION (When registration is disabled) ---
    elseif (isset($_POST['action']) && $_POST['action'] === 'create_user') {
        $val_role = $_POST['role'];
        $val_full_name = strtoupper(trim($_POST['full_name'])); 
        $val_username = trim($_POST['username']);
        $val_email = trim($_POST['email']);
        $password = $_POST['password']; // Note: Ideally verify this matches DB hashing method
        
        // Student specific
        $val_school_id = $_POST['school_id'] ?? '';
        $val_year_id = $_POST['year_id'] ?? null;
        $val_section_id = $_POST['section_id'] ?? null;
        $val_gender = $_POST['gender'] ?? '';

        // Check duplicates
        $check_stmt = $conn->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
        $check_stmt->bind_param("ss", $val_username, $val_email);
        $check_stmt->execute();
        $result_exists = $check_stmt->get_result();
        
        if ($result_exists->num_rows > 0) {
            $success = false;
            $message = "Username or Email already exists!";
        } else {
            // ImageKit Upload Logic (Copied from create_account.php)
            $profile_pic_url = 'https://via.placeholder.com/100/94a3b8/ffffff?text=AVATAR'; 
            $imageData = null;

            if (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] == 0) {
                $imageData = $_FILES['profile_image']['tmp_name'];
                
                $private_key = "private_J9Zh/3Sh1mbH3zGRKhxkeLidlYk=" . ":"; 
                $upload_url = "https://upload.imagekit.io/api/v1/files/upload";
                $post_fields = [
                    'fileName' => 'profile_' . time() . '.png',
                    'useUniqueFileName' => 'true',
                    'folder' => '/profile_pics/',
                    'file' => new \CURLFile($imageData)
                ];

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

            $conn->begin_transaction();
            try {
                $status = 'active'; // Admin created accounts are immediately active
                
                // Insert User
                $stmt_u = $conn->prepare("INSERT INTO users (full_name, username, email, password, role, status, profile_pic) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt_u->bind_param("sssssss", $val_full_name, $val_username, $val_email, $password, $val_role, $status, $profile_pic_url);
                
                if ($stmt_u->execute()) {
                    $new_user_id = $conn->insert_id;

                    // Insert Student record
                    if ($val_role === 'student') {
                        $stmt_s = $conn->prepare("INSERT INTO students (student_id, user_id, full_name, email, status, year_id, section_id, gender) VALUES (?, ?, ?, ?, 'active', ?, ?, ?)");
                        $stmt_s->bind_param("sisssis", $val_school_id, $new_user_id, $val_full_name, $val_email, $val_year_id, $val_section_id, $val_gender);
                        $stmt_s->execute();
                    }

                    $conn->commit();
                    $success = true;
                    $message = ucfirst($val_role) . " account created successfully!";
                }
            } catch (Exception $e) {
                $conn->rollback();
                $success = false;
                $message = "Error creating account: " . $e->getMessage();
            }
        }
    }
}

$settings = [];
$result = $conn->query("SELECT setting_key, setting_value FROM student_settings");
while ($row = $result->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Settings - GeoTrack Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/animate.css/4.1.1/animate.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <style>
        :root {
            --primary-color: #4f46e5;
            --sidebar-width: 280px;
            --bg-light: #f8fafc;
            --dark-text: #1e293b;
            --gray-text: #64748b;
            --border-color: #e2e8f0;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
        }
        
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: var(--bg-light);
            color: var(--dark-text);
            min-height: 100vh;
        }
        
        .main-content {
            margin-left: var(--sidebar-width);
            padding: 2.5rem;
            min-height: 100vh;
        }
        
        @media (max-width: 992px) {
            .main-content {
                margin-left: 0;
                padding: 1.5rem;
            }
        }
        
        .page-header {
            margin-bottom: 2rem;
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
        }
        
        .page-title {
            font-weight: 700;
            color: #0f172a;
            letter-spacing: -0.02em;
            margin-bottom: 0.25rem;
        }
        
        .page-subtitle {
            color: #64748b;
            font-size: 0.95rem;
            margin-bottom: 0;
        }
        
        .glass-card {
            background: #fff;
            border-radius: 16px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
            overflow: hidden;
            margin-bottom: 2rem;
            padding: 1.5rem;
            transition: all 0.3s ease;
        }
        
        .glass-card:hover {
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        }
        
        .section-title {
            color: var(--dark-text);
            font-weight: 600;
            font-size: 1rem;
            margin-bottom: 1.25rem;
            padding-bottom: 0.75rem;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }
        
        .section-title i {
            color: var(--primary-color);
            font-size: 1rem;
        }
        
        .form-label {
            font-weight: 600;
            color: var(--dark-text);
            font-size: 0.9rem;
            margin-bottom: 0.5rem;
        }
        
        .form-control {
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 0.625rem 0.875rem;
            font-size: 0.9rem;
            transition: all 0.2s;
        }
        
        .form-control:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1);
        }
        
        .form-check-input {
            width: 2.75em;
            height: 1.5em;
            margin-right: 0.75rem;
            border: 1px solid var(--border-color);
            cursor: pointer;
        }
        
        .form-check-input:checked {
            background-color: var(--primary-color);
            border-color: var(--primary-color);
        }
        
        .form-check-input:focus {
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1);
        }
        
        .form-check-label {
            font-weight: 500;
            color: var(--dark-text);
            font-size: 0.9rem;
            cursor: pointer;
        }
        
        .setting-description {
            color: var(--gray-text);
            font-size: 0.85rem;
            margin-top: 0.375rem;
            margin-bottom: 1rem;
            line-height: 1.4;
        }
        
        .btn-save {
            background: var(--primary-color);
            color: white;
            border: none;
            padding: 0.75rem 1.5rem;
            border-radius: 12px;
            font-weight: 600;
            font-size: 0.9rem;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .btn-save:hover {
            background: #4338ca;
            transform: translateY(-1px);
        }
        
        .btn-save:active {
            transform: translateY(0);
        }
        
        .btn-save:disabled {
            opacity: 0.7;
            transform: none !important;
        }

        /* Styles for manual creation buttons */
        .btn-create {
            background: white;
            color: var(--primary-color);
            border: 1px solid var(--primary-color);
            padding: 0.5rem 1rem;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.85rem;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            flex: 1;
            justify-content: center;
        }

        .btn-create:hover {
            background: #f5f3ff;
            transform: translateY(-1px);
        }
        
        .toggle-item {
            margin-bottom: 1rem;
            padding: 0.75rem;
            background: #f8fafc;
            border-radius: 12px;
            transition: all 0.2s;
        }
        
        .toggle-item:hover {
            background: #f1f5f9;
        }
        
        .status-badge {
            font-size: 0.75rem;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-weight: 600;
            margin-left: auto;
        }
        
        .status-active {
            background: rgba(16, 185, 129, 0.1);
            color: var(--success);
        }
        
        .status-inactive {
            background: rgba(239, 68, 68, 0.1);
            color: var(--danger);
        }
        
        .input-group {
            border-radius: 12px;
            overflow: hidden;
        }
        
        .input-group-text {
            background: #f8fafc;
            border: 1px solid var(--border-color);
            border-right: none;
            color: var(--gray-text);
            font-weight: 500;
        }
        
        .setting-value-display {
            font-weight: 600;
            color: var(--primary-color);
            font-size: 0.9rem;
            margin-left: 0.25rem;
        }
        
        .settings-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));
            gap: 1.5rem;
        }
        
        .setting-hint {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 18px;
            height: 18px;
            background: var(--gray-text);
            color: white;
            border-radius: 50%;
            font-size: 0.7rem;
            margin-left: 0.5rem;
            cursor: help;
        }
        
        .animate-pulse {
            animation: pulse 2s infinite;
        }
        
        @keyframes pulse {
            0% { opacity: 1; }
            50% { opacity: 0.7; }
            100% { opacity: 1; }
        }

        /* Modal Styles to match theme */
        .modal-content {
            border-radius: 16px;
            border: none;
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
        }
        .modal-header {
            border-bottom: 1px solid var(--border-color);
            padding: 1.5rem;
        }
        .modal-body {
            padding: 1.5rem;
        }
        .modal-footer {
            border-top: 1px solid var(--border-color);
            padding: 1.25rem 1.5rem;
        }
    </style>
</head>
<body>
    <?php include 'admin_sidebar.php'; ?>
    
    <main class="main-content">
        <form method="POST" action="" id="settingsForm">
            <header class="page-header">
                <div>
                    <h2 class="page-title">Student Settings</h2>
                    <p class="page-subtitle">Configure student policies and limits</p>
                </div>
                <div>
                    <button type="button" class="btn-save" id="saveButtonTop" onclick="submitForm()">
                        <i class="fas fa-save"></i> Save Settings
                    </button>
                </div>
            </header>
            
            <div class="settings-grid">
                
                <div class="glass-card animate__animated animate__fadeInUp" style="animation-delay: 0.1s">
                    <h6 class="section-title">
                        <i class="fas fa-chart-line"></i>
                        Grade Features
                        <span class="status-badge <?php echo ($settings['enable_grade_projection'] ?? '1') == '1' ? 'status-active' : 'status-inactive'; ?>">
                            <?php echo ($settings['enable_grade_projection'] ?? '1') == '1' ? 'ACTIVE' : 'INACTIVE'; ?>
                        </span>
                    </h6>
                    
                    <div class="toggle-item">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enable_grade_projection" 
                                   id="enableGrade" value="1" 
                                   <?php echo ($settings['enable_grade_projection'] ?? '1') == '1' ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="enableGrade">
                                Enable Grade Projection
                            </label>
                        </div>
                        <div class="setting-description">Show grade projections to students based on current performance</div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Grade Projection Deadline</label>
                        <div class="input-group">
                            <input type="number" 
                                   class="form-control" 
                                   name="grade_deadline_days" 
                                   value="<?php echo htmlspecialchars($settings['grade_projection_deadline_days'] ?? '30'); ?>"
                                   min="1" max="90">
                            <span class="input-group-text">days</span>
                        </div>
                        <div class="setting-description">
                            Days before term end when grade projection becomes available
                        </div>
                    </div>
                    
                    <div class="toggle-item">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="auto_lock_grades" 
                                   id="autoLockGrades" value="1"
                                   <?php echo ($settings['auto_lock_grades_after_deadline'] ?? '1') == '1' ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="autoLockGrades">
                                Auto-lock Grades After Deadline
                            </label>
                        </div>
                        <div class="setting-description">Lock grades automatically after the projection deadline passes</div>
                    </div>
                </div>
                
                <div class="glass-card animate__animated animate__fadeInUp" style="animation-delay: 0.2s">
                    <h6 class="section-title">
                        <i class="fas fa-user-plus"></i>
                        Registration
                        <span class="status-badge <?php echo ($settings['enable_student_registration'] ?? '1') == '1' ? 'status-active' : 'status-inactive'; ?>">
                            <?php echo ($settings['enable_student_registration'] ?? '1') == '1' ? 'ACTIVE' : 'INACTIVE'; ?>
                        </span>
                    </h6>
                    
                    <div class="toggle-item">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enable_student_registration" 
                                   id="enableRegistration" value="1"
                                   <?php echo ($settings['enable_student_registration'] ?? '1') == '1' ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="enableRegistration">
                                Enable Student Registration
                            </label>
                        </div>
                        <div class="setting-description">Allow new student sign-ups to create accounts</div>
                    </div>

                    <div id="manualCreationControls" class="mt-3 pt-3 border-top" style="display: <?php echo ($settings['enable_student_registration'] ?? '1') == '0' ? 'block' : 'none'; ?>">
                        <div class="d-flex gap-2">
                            <button type="button" class="btn-create" data-bs-toggle="modal" data-bs-target="#createStudentModal">
                                <i class="fas fa-user-graduate"></i> Create Student
                            </button>
                            <button type="button" class="btn-create" data-bs-toggle="modal" data-bs-target="#createTeacherModal">
                                <i class="fas fa-chalkboard-teacher"></i> Create Teacher
                            </button>
                        </div>
                        <div class="setting-description mt-2 text-center">
                            Public registration is closed. Admins can manually create accounts.
                        </div>
                    </div>
                    
                    <div class="mt-3 pt-3 border-top" id="registrationInfo" style="display: <?php echo ($settings['enable_student_registration'] ?? '1') == '1' ? 'block' : 'none'; ?>">
                        <small class="text-muted">
                            <i class="fas fa-info-circle me-1"></i>
                            When disabled, only admins can create student accounts
                        </small>
                    </div>
                </div>
                
                <div class="glass-card animate__animated animate__fadeInUp" style="animation-delay: 0.3s">
                    <h6 class="section-title">
                        <i class="fas fa-mobile-alt"></i>
                        Device Management
                        <span class="status-badge <?php echo ($settings['allow_device_change'] ?? '1') == '1' ? 'status-active' : 'status-inactive'; ?>">
                            <?php echo ($settings['allow_device_change'] ?? '1') == '1' ? 'ACTIVE' : 'INACTIVE'; ?>
                        </span>
                    </h6>
                    
                    <div class="toggle-item">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="allow_device_change" 
                                   id="allowDevice" value="1"
                                   <?php echo ($settings['allow_device_change'] ?? '1') == '1' ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="allowDevice">
                                Allow Device Changes
                            </label>
                        </div>
                        <div class="setting-description">Allow students to change or register new devices</div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Device Change Cooldown</label>
                        <div class="input-group">
                            <input type="number" 
                                   class="form-control" 
                                   name="cooldown_hours" 
                                   value="<?php echo htmlspecialchars($settings['device_change_cooldown_hours'] ?? '24'); ?>"
                                   min="1" max="720">
                            <span class="input-group-text">hours</span>
                        </div>
                        <div class="setting-description">
                            Hours required between device changes
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Max Device Changes per Month</label>
                        <div class="input-group">
                            <input type="number" 
                                   class="form-control" 
                                   name="max_device_changes" 
                                   value="<?php echo htmlspecialchars($settings['max_device_changes_per_month'] ?? '3'); ?>"
                                   min="1" max="10">
                            <span class="input-group-text">changes</span>
                        </div>
                        <div class="setting-description">
                            Maximum device changes allowed per month
                        </div>
                    </div>
                    
                    <div class="toggle-item">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="require_admin_approval" 
                                   id="requireApproval" value="1"
                                   <?php echo ($settings['require_admin_approval_device_change'] ?? '0') == '1' ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="requireApproval">
                                Require Admin Approval
                            </label>
                        </div>
                        <div class="setting-description">Require administrator approval for device change requests</div>
                    </div>
                </div>
            </div>
            
            <button type="submit" id="submitButton" style="display: none;"></button>
        </form>
    </main>

    <div class="modal fade" id="createStudentModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="create_user">
                    <input type="hidden" name="role" value="student">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold"><i class="fas fa-user-graduate me-2 text-primary"></i>Create Student</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Full Name</label>
                            <input type="text" name="full_name" class="form-control" placeholder="LASTNAME, FIRSTNAME" oninput="this.value = this.value.toUpperCase()" required>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">School ID</label>
                                <input type="text" name="school_id" class="form-control" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Gender</label>
                                <select name="gender" class="form-control" required>
                                    <option value="Male">Male</option>
                                    <option value="Female">Female</option>
                                </select>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Year Level</label>
                                <select name="year_id" class="form-control" required>
                                    <?php foreach($years_list as $y): ?>
                                        <option value="<?php echo $y['id']; ?>"><?php echo htmlspecialchars($y['year_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Section</label>
                                <select name="section_id" class="form-control" required>
                                    <?php foreach($sections_list as $s): ?>
                                        <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['section_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" name="email" class="form-control" required>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Username</label>
                                <input type="text" name="username" class="form-control" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Password</label>
                                <input type="text" name="password" class="form-control" required>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Profile Picture</label>
                            <input type="file" name="profile_image" class="form-control" accept="image/*">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-save">Create Account</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="createTeacherModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="create_user">
                    <input type="hidden" name="role" value="teacher">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold"><i class="fas fa-chalkboard-teacher me-2 text-primary"></i>Create Teacher</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Full Name</label>
                            <input type="text" name="full_name" class="form-control" placeholder="LASTNAME, FIRSTNAME" oninput="this.value = this.value.toUpperCase()" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" name="email" class="form-control" required>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Username</label>
                                <input type="text" name="username" class="form-control" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Password</label>
                                <input type="text" name="password" class="form-control" required>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Profile Picture</label>
                            <input type="file" name="profile_image" class="form-control" accept="image/*">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-save">Create Account</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Show SweetAlert message on page load if there's a message
        <?php if ($message): ?>
            window.onload = function() {
                Swal.fire({
                    icon: '<?php echo $success ? "success" : "error"; ?>',
                    title: '<?php echo $success ? "Success!" : "Operation Failed"; ?>',
                    text: '<?php echo addslashes($message); ?>',
                    confirmButtonColor: '#4f46e5',
                    background: 'white',
                    timer: <?php echo $success ? '3000' : '5000'; ?>,
                    showConfirmButton: !<?php echo $success ? 'true' : 'false'; ?>,
                    timerProgressBar: true,
                    toast: true,
                    position: 'top-end'
                })
            };
        <?php endif; ?>
        
        function submitForm() {
            // Simple validation
            const numberInputs = document.querySelectorAll('#settingsForm input[type="number"]');
            let isValid = true;
            let invalidField = null;
            
            numberInputs.forEach(input => {
                const value = parseInt(input.value);
                const min = parseInt(input.min);
                const max = parseInt(input.max);
                
                if (isNaN(value) || value < min || value > max) {
                    isValid = false;
                    invalidField = input;
                }
            });
            
            if (!isValid) {
                const label = invalidField.previousElementSibling?.textContent || 'Field';
                Swal.fire({
                    icon: 'error',
                    title: 'Invalid Input',
                    text: `${label} must be between ${invalidField.min} and ${invalidField.max}`,
                    confirmButtonColor: '#4f46e5',
                    background: 'white'
                });
                invalidField.focus();
                invalidField.classList.add('animate__animated', 'animate__headShake');
                setTimeout(() => {
                    invalidField.classList.remove('animate__animated', 'animate__headShake');
                }, 1000);
                return;
            }
            
            // Show confirmation dialog
            Swal.fire({
                title: 'Save Changes?',
                html: `
                    <div class="text-start">
                        <p>Are you sure you want to update the student settings?</p>
                        <div class="alert alert-info mt-3" style="font-size: 0.9rem;">
                            <i class="fas fa-info-circle me-2"></i>
                            These changes will affect all students immediately
                        </div>
                    </div>
                `,
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#4f46e5',
                cancelButtonColor: '#94a3b8',
                confirmButtonText: '<i class="fas fa-save me-2"></i>Save Changes',
                cancelButtonText: '<i class="fas fa-times me-2"></i>Cancel',
                background: 'white',
                reverseButtons: true
            }).then((result) => {
                if (result.isConfirmed) {
                    // Disable button and show loading
                    const saveButton = document.getElementById('saveButtonTop');
                    saveButton.disabled = true;
                    saveButton.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Saving...';
                    
                    // Add pulse animation to cards
                    document.querySelectorAll('.glass-card').forEach(card => {
                        card.classList.add('animate-pulse');
                    });
                    
                    // Submit the form
                    document.getElementById('submitButton').click();
                }
            });
        }
        
        // Input validation on blur
        document.querySelectorAll('input[type="number"]').forEach(input => {
            input.addEventListener('blur', function() {
                const value = parseInt(this.value);
                const min = parseInt(this.min);
                const max = parseInt(this.max);
                
                if (isNaN(value)) {
                    this.value = this.min;
                } else if (value < min) {
                    this.value = min;
                } else if (value > max) {
                    this.value = max;
                }
            });
        });
        
        // Real-time status updates for checkboxes and Manual Creation Toggle
        document.querySelectorAll('.form-check-input').forEach(checkbox => {
            checkbox.addEventListener('change', function() {
                const section = this.closest('.glass-card');
                const statusBadge = section.querySelector('.status-badge');
                if (statusBadge && (this.id === 'enableGrade' || this.id === 'enableRegistration' || this.id === 'allowDevice')) {
                    if (this.checked) {
                        statusBadge.className = 'status-badge status-active';
                        statusBadge.textContent = 'ACTIVE';
                    } else {
                        statusBadge.className = 'status-badge status-inactive';
                        statusBadge.textContent = 'INACTIVE';
                    }
                }

                // Logic for showing/hiding Create Buttons
                if (this.id === 'enableRegistration') {
                    const manualControls = document.getElementById('manualCreationControls');
                    const infoText = document.getElementById('registrationInfo');
                    
                    if (this.checked) {
                        manualControls.style.display = 'none';
                        infoText.style.display = 'block';
                    } else {
                        manualControls.style.display = 'block';
                        infoText.style.display = 'none';
                    }
                }
            });
        });
    </script>
</body>
</html>