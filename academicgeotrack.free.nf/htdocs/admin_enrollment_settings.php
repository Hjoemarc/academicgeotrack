<?php
// admin_enrollment_settings.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'connection_db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}

// --- 1. ENSURE TABLES EXIST & INSERT DEFAULTS ---
$conn->query("
    CREATE TABLE IF NOT EXISTS enrollment_settings (
        id INT PRIMARY KEY AUTO_INCREMENT,
        setting_key VARCHAR(100) UNIQUE NOT NULL,
        setting_value TEXT,
        setting_type VARCHAR(50) DEFAULT 'string',
        description TEXT,
        is_active BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )
");

// Insert defaults if they don't exist
$defaults = [
    'require_schedule_for_enrollment' => ['0', 'boolean', 'Require schedule before allowing enrollment'],
    'allow_max_override' => ['0', 'boolean', 'Allow admin to override maximum limits'],
    'auto_unenroll_absent_students' => ['0', 'boolean', 'Automatically unenroll students with excessive absences'],
    'enrollment_deadline_override' => ['0', 'boolean', 'Allow admin to override enrollment deadlines'],
    'default_teacher_subject_limit' => ['10', 'number', 'Default maximum number of subjects a teacher can create'],
    'max_students_per_subject' => ['50', 'number', 'Maximum students allowed per subject'],
    'max_students_per_class' => ['50', 'number', 'Maximum students allowed per class/section'],
    'late_enrollment_policy' => ['no_late', 'string', 'Options: no_late, allow_with_warning, allow_with_penalty'],
    'late_enrollment_days' => ['7', 'number', 'Number of days after class start when late enrollment is allowed'],
    'late_enrollment_warning_message' => ['Late enrollment may affect your grades.', 'string', 'Warning message for late enrollment']
];

foreach ($defaults as $key => $val) {
    $stmt = $conn->prepare("INSERT IGNORE INTO enrollment_settings (setting_key, setting_value, setting_type, description) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("ssss", $key, $val[0], $val[1], $val[2]);
    $stmt->execute();
}

$conn->query("
    CREATE TABLE IF NOT EXISTS teacher_enrollment_permissions (
        id INT PRIMARY KEY AUTO_INCREMENT,
        teacher_id INT NOT NULL,
        year_id INT NOT NULL,
        section_id INT NOT NULL,
        can_enroll BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_teacher_permission (teacher_id, year_id, section_id),
        FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (year_id) REFERENCES years(id) ON DELETE CASCADE,
        FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$conn->query("
    CREATE TABLE IF NOT EXISTS teacher_settings (
        id int(11) NOT NULL AUTO_INCREMENT,
        teacher_id int(11) NOT NULL,
        subject_id int(11) DEFAULT NULL,
        setting_key varchar(100) NOT NULL,
        setting_value text DEFAULT NULL,
        setting_type varchar(50) DEFAULT 'string',
        description text DEFAULT NULL,
        is_active tinyint(1) DEFAULT 1,
        created_at timestamp NULL DEFAULT current_timestamp(),
        updated_at timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (id),
        UNIQUE KEY unique_teacher_setting (teacher_id, subject_id, setting_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$success_message = '';
$error_message = '';

// --- 2. HANDLE FORM SUBMISSIONS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // A. Save General Settings
    if (isset($_POST['save_general'])) {
        try {
            $conn->begin_transaction();
            $general_keys = ['require_schedule_for_enrollment', 'allow_max_override', 'auto_unenroll_absent_students', 'enrollment_deadline_override'];
            
            $stmt = $conn->prepare("UPDATE enrollment_settings SET setting_value = ? WHERE setting_key = ?");
            foreach ($general_keys as $key) {
                $value = isset($_POST['settings'][$key]) ? '1' : '0';
                $stmt->bind_param("ss", $value, $key);
                $stmt->execute();
            }
            $stmt->close();
            $conn->commit();
            $success_message = "General settings updated successfully.";
        } catch (Exception $e) {
            $conn->rollback();
            $error_message = "Error: " . $e->getMessage();
        }
    }

    // B. Save Capacity Limits & Status
    if (isset($_POST['save_limits'])) {
        try {
            $conn->begin_transaction();
            
            // 1. Update Global Settings
            $limit_keys = ['max_students_per_subject', 'max_students_per_class', 'default_teacher_subject_limit'];
            $stmt = $conn->prepare("UPDATE enrollment_settings SET setting_value = ? WHERE setting_key = ?");
            foreach ($limit_keys as $key) {
                if (isset($_POST['settings'][$key])) {
                    $value = trim($_POST['settings'][$key]);
                    $stmt->bind_param("ss", $value, $key);
                    $stmt->execute();
                }
            }
            $stmt->close();

            // 2. Update Subject Specific Limits
            if (isset($_POST['subject_limit'])) {
                $limit_stmt = $conn->prepare("INSERT INTO subject_max_limits (subject_id, max_limit) VALUES (?, ?) ON DUPLICATE KEY UPDATE max_limit = ?");
                foreach ($_POST['subject_limit'] as $subject_id => $limit) {
                    $s_id = intval($subject_id);
                    $l_val = intval($limit);
                    $limit_stmt->bind_param("iii", $s_id, $l_val, $l_val);
                    $limit_stmt->execute();
                }
                $limit_stmt->close();
            }

            // 3. Update Subject Status (Active/Inactive)
            if (isset($_POST['subject_status'])) {
                $status_stmt = $conn->prepare("UPDATE subjects SET status = ? WHERE id = ?");
                foreach ($_POST['subject_status'] as $subject_id => $status_val) {
                    $s_id = intval($subject_id);
                    // Ensure only valid values
                    $final_status = ($status_val === 'inactive') ? 'inactive' : 'active';
                    $status_stmt->bind_param("si", $final_status, $s_id);
                    $status_stmt->execute();
                }
                $status_stmt->close();
            }

            $conn->commit();
            $success_message = "Capacity limits and subject statuses updated successfully.";
        } catch (Exception $e) {
            $conn->rollback();
            $error_message = "Error: " . $e->getMessage();
        }
    }

    // C. Save Policies
    if (isset($_POST['save_policies'])) {
        try {
            $conn->begin_transaction();
            $policy_keys = ['late_enrollment_policy', 'late_enrollment_days', 'late_enrollment_warning_message'];
            
            $stmt = $conn->prepare("UPDATE enrollment_settings SET setting_value = ? WHERE setting_key = ?");
            foreach ($policy_keys as $key) {
                if (isset($_POST['settings'][$key])) {
                    $value = trim($_POST['settings'][$key]);
                    $stmt->bind_param("ss", $value, $key);
                    $stmt->execute();
                }
            }
            $stmt->close();
            $conn->commit();
            $success_message = "Policies updated successfully.";
        } catch (Exception $e) {
            $conn->rollback();
            $error_message = "Error: " . $e->getMessage();
        }
    }
    
    // D. Save Teacher Permissions & Limits
    if (isset($_POST['save_teacher_permissions'])) {
        try {
            $conn->begin_transaction();
            
            $teacher_id = intval($_POST['teacher_id']);
            
            // 1. Save Teacher Specific Subject Limit
            if (isset($_POST['teacher_subject_limit'])) {
                $limit_val = trim($_POST['teacher_subject_limit']);
                if ($limit_val !== "") {
                    $setting_key = 'max_subjects_created';
                    $desc = 'Max subjects this teacher can create';
                    $stmt_ts = $conn->prepare("
                        INSERT INTO teacher_settings (teacher_id, subject_id, setting_key, setting_value, setting_type, description) 
                        VALUES (?, NULL, ?, ?, 'number', ?) 
                        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
                    ");
                    $stmt_ts->bind_param("isss", $teacher_id, $setting_key, $limit_val, $desc);
                    $stmt_ts->execute();
                    $stmt_ts->close();
                }
            }

            // 2. Save Enrollment Permissions
            $conn->query("DELETE FROM teacher_enrollment_permissions WHERE teacher_id = $teacher_id");
            if (isset($_POST['permissions']) && is_array($_POST['permissions'])) {
                $stmt = $conn->prepare("INSERT INTO teacher_enrollment_permissions (teacher_id, year_id, section_id, can_enroll) VALUES (?, ?, ?, ?)");
                foreach ($_POST['permissions'] as $permission_key) {
                    list($year_id, $section_id) = explode('_', $permission_key);
                    $can_enroll = isset($_POST["enroll_{$year_id}_{$section_id}"]) ? 1 : 0;
                    $stmt->bind_param("iiii", $teacher_id, $year_id, $section_id, $can_enroll);
                    $stmt->execute();
                }
                $stmt->close();
            }
            
            $conn->commit();
            $success_message = "Teacher permissions and limits updated successfully.";
        } catch (Exception $e) {
            $conn->rollback();
            $error_message = "Error: " . $e->getMessage();
        }
    }
}

// --- 3. FETCH DATA ---
$settings = [];
$settings_result = $conn->query("SELECT * FROM enrollment_settings WHERE is_active = 1");
while ($row = $settings_result->fetch_assoc()) {
    $settings[$row['setting_key']] = $row;
}

// Ensure defaults
$required_keys = ['max_students_per_subject', 'max_students_per_class', 'default_teacher_subject_limit', 
                  'require_schedule_for_enrollment', 'allow_max_override', 'auto_unenroll_absent_students', 
                  'enrollment_deadline_override', 'late_enrollment_policy', 'late_enrollment_days', 
                  'late_enrollment_warning_message'];
foreach($required_keys as $key) {
    if(!isset($settings[$key])) $settings[$key] = ['setting_value' => ($defaults[$key][0] ?? '')];
}

// Subjects (Removed Override Logic, Added Status)
$subjects = [];
$subjects_query = "
    SELECT s.id, s.subject_code, s.subject_name, s.status, u.full_name as teacher_name,
        COUNT(e.id) as current_enrollment,
        COALESCE(sml.max_limit, " . intval($settings['max_students_per_subject']['setting_value']) . ") as max_limit
    FROM subjects s
    LEFT JOIN users u ON s.teacher_id = u.id
    LEFT JOIN enrollments e ON s.id = e.subject_id
    LEFT JOIN subject_max_limits sml ON s.id = sml.subject_id
    GROUP BY s.id
    ORDER BY s.subject_code
";
$result = $conn->query($subjects_query);
while ($row = $result->fetch_assoc()) { $subjects[] = $row; }

// Teachers
$teachers = $conn->query("SELECT id, full_name, email, profile_pic FROM users WHERE role = 'teacher' AND status = 'active' ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);

// Years & Sections
$years = $conn->query("SELECT * FROM years ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$sections = $conn->query("SELECT * FROM sections ORDER BY id")->fetch_all(MYSQLI_ASSOC);

// Selected Teacher Data
$selected_teacher_id = isset($_POST['teacher_id']) ? intval($_POST['teacher_id']) : (isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0);
$selected_teacher_data = null;
$selected_teacher_limit = null;

if ($selected_teacher_id) {
    foreach($teachers as $t) { if($t['id'] == $selected_teacher_id) { $selected_teacher_data = $t; break; } }
    
    $limit_res = $conn->query("SELECT setting_value FROM teacher_settings WHERE teacher_id = $selected_teacher_id AND setting_key = 'max_subjects_created' AND subject_id IS NULL");
    if($limit_res && $limit_res->num_rows > 0) {
        $selected_teacher_limit = $limit_res->fetch_assoc()['setting_value'];
    }
}

// Permissions
$permissions = [];
if ($selected_teacher_id) {
    $perm_res = $conn->query("SELECT year_id, section_id, can_enroll FROM teacher_enrollment_permissions WHERE teacher_id = $selected_teacher_id");
    while ($row = $perm_res->fetch_assoc()) {
        $permissions["{$row['year_id']}_{$row['section_id']}"] = $row['can_enroll'];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enrollment Settings | Admin Control</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <style>
        :root { 
            --primary-color: #4f46e5; 
            --sidebar-width: 280px;
            --bg-light: #f8fafc;
        }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: var(--bg-light); color: #1e293b; }
        #main-content-wrapper { margin-left: var(--sidebar-width); padding: 2.5rem; min-height: 100vh; }

        /* Card & Layout */
        .glass-card { 
            background: #fff; border-radius: 16px; border: 1px solid #e2e8f0;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05); 
            overflow: visible; 
        }
        .card-header-custom { padding: 1.25rem 1.5rem; border-bottom: 1px solid #f1f5f9; background: #fff; }
        .card-body-custom { padding: 1.5rem; }

        /* Tabs */
        .nav-tabs-custom { border-bottom: 2px solid #e2e8f0; margin-bottom: 2rem; gap: 1.5rem; }
        .nav-tabs-custom .nav-link { 
            border: none; color: #64748b; font-weight: 600; padding: 1rem 0; 
            background: transparent; position: relative; transition: color 0.2s;
        }
        .nav-tabs-custom .nav-link.active { color: var(--primary-color); }
        .nav-tabs-custom .nav-link.active::after { 
            content: ''; position: absolute; bottom: -2px; left: 0; width: 100%; 
            height: 2px; background: var(--primary-color); 
        }

        /* Forms & Inputs */
        .form-control, .form-select { 
            padding: 0.7rem 1rem; border-radius: 8px; border: 1px solid #cbd5e1; 
            font-size: 0.9rem; 
        }
        .form-control:focus { border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        .btn-primary-custom { 
            background: var(--primary-color); border: none; padding: 0.7rem 1.5rem; 
            border-radius: 8px; font-weight: 500; color: white; transition: 0.2s; 
        }
        .btn-primary-custom:hover { background: #4338ca; color: white; }

        /* Search Dropdown */
        .search-container { position: relative; }
        .search-input { padding-left: 2.5rem; }
        .search-icon { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: #94a3b8; }
        .search-results { 
            position: absolute; top: 100%; left: 0; right: 0; background: white; 
            border: 1px solid #e2e8f0; border-radius: 8px; margin-top: 0.5rem; 
            box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1); z-index: 1000; max-height: 300px; 
            overflow-y: auto; display: none; 
        }
        .search-item { 
            padding: 0.75rem 1rem; cursor: pointer; display: flex; align-items: center; gap: 0.75rem; 
            transition: 0.15s; border-bottom: 1px solid #f1f5f9;
        }
        .search-item:last-child { border-bottom: none; }
        .search-item:hover { background-color: #f8fafc; }
        .avatar-circle { 
            width: 32px; height: 32px; background: #eff6ff; color: var(--primary-color); 
            border-radius: 50%; display: flex; align-items: center; justify-content: center; 
            font-weight: 600; font-size: 0.8rem; 
        }

        /* Tables */
        .table-modern thead th { 
            background: #f8fafc; font-size: 0.75rem; text-transform: uppercase; 
            color: #64748b; font-weight: 600; padding: 1rem; border-bottom: 1px solid #e2e8f0; 
        }
        .table-modern tbody td { padding: 1rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; }

        /* Switches */
        .form-check-input { width: 2.5em; height: 1.3em; margin-top: 0.1em; cursor: pointer; }
        
        .stat-card {
            border: 1px solid #e2e8f0; background: white; padding: 1.5rem; border-radius: 12px;
            display: flex; align-items: center; gap: 1rem;
        }
        .stat-icon {
            width: 48px; height: 48px; border-radius: 10px; background: #eef2ff;
            color: var(--primary-color); display: flex; align-items: center; justify-content: center;
            font-size: 1.25rem;
        }

        /* Status Badges */
        .status-badge-active { background-color: #dcfce7; color: #166534; padding: 4px 8px; border-radius: 6px; font-size: 0.8rem; font-weight: 600; }
        .status-badge-inactive { background-color: #fee2e2; color: #991b1b; padding: 4px 8px; border-radius: 6px; font-size: 0.8rem; font-weight: 600; }
    </style>
</head>
<body>

<div class="d-flex">
    <?php include 'admin_sidebar.php'; ?>

    <main id="main-content-wrapper" class="w-100">
        <header class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h2 class="fw-bold text-dark mb-1">Enrollment Configuration</h2>
                <p class="text-muted mb-0">Manage academic policies, capacities, and permissions.</p>
            </div>
        </header>

        <ul class="nav nav-tabs nav-tabs-custom" id="settingsTab" role="tablist">
            <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#general" type="button"><i class="fas fa-sliders-h me-2"></i>General</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#limits" type="button"><i class="fas fa-chart-pie me-2"></i>Capacities</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#teacher-permissions" type="button"><i class="fas fa-chalkboard-teacher me-2"></i>Teacher Permissions</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#policies" type="button"><i class="fas fa-file-contract me-2"></i>Policies</button></li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="general">
                <form method="POST">
                    <div class="glass-card">
                        <div class="card-header-custom d-flex justify-content-between align-items-center">
                            <h5 class="mb-0 fw-bold">System Policies</h5>
                            <button type="submit" name="save_general" class="btn btn-primary-custom btn-sm">Save Changes</button>
                        </div>
                        <div class="card-body-custom">
                            <div class="row g-4">
                                <?php 
                                $switches = [
                                    'require_schedule_for_enrollment' => ['Require Schedule', 'Students must secure a schedule before finalizing enrollment.', 'calendar-check'],
                                    'allow_max_override' => ['Admin Override Limit', 'Allow administrators to bypass class size limits manually.', 'unlock'],
                                    'auto_unenroll_absent_students' => ['Auto-Drop Absences', 'Automatically unenroll students exceeding absence limits.', 'user-slash'],
                                    'enrollment_deadline_override' => ['Deadline Override', 'Allow enrollment actions after the official cutoff date.', 'clock']
                                ];
                                foreach($switches as $key => $info): 
                                ?>
                                <div class="col-md-6">
                                    <div class="p-3 border rounded-3 d-flex align-items-start h-100">
                                        <div class="stat-icon me-3"><i class="fas fa-<?= $info[2] ?>"></i></div>
                                        <div class="flex-grow-1">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <span class="fw-bold"><?= $info[0] ?></span>
                                                <div class="form-check form-switch mb-0">
                                                    <input class="form-check-input" type="checkbox" name="settings[<?= $key ?>]" value="1" 
                                                        <?= ($settings[$key]['setting_value'] == '1') ? 'checked' : ''; ?>>
                                                </div>
                                            </div>
                                            <p class="text-muted small mb-0"><?= $info[1] ?></p>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </form>
            </div>

            <div class="tab-pane fade" id="limits">
                <form method="POST">
                    <div class="row g-4 mb-4">
                        <div class="col-md-4">
                            <div class="stat-card">
                                <div class="stat-icon"><i class="fas fa-users"></i></div>
                                <div class="w-100">
                                    <label class="small text-muted fw-bold text-uppercase d-block mb-1">Max Students / Subject</label>
                                    <input type="number" class="form-control" name="settings[max_students_per_subject]" 
                                           value="<?= htmlspecialchars($settings['max_students_per_subject']['setting_value']) ?>">
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="stat-card">
                                <div class="stat-icon"><i class="fas fa-chalkboard"></i></div>
                                <div class="w-100">
                                    <label class="small text-muted fw-bold text-uppercase d-block mb-1">Max Students / Section</label>
                                    <input type="number" class="form-control" name="settings[max_students_per_class]" 
                                           value="<?= htmlspecialchars($settings['max_students_per_class']['setting_value']) ?>">
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="stat-card">
                                <div class="stat-icon"><i class="fas fa-book-open"></i></div>
                                <div class="w-100">
                                    <label class="small text-muted fw-bold text-uppercase d-block mb-1">Default Teacher Subj. Limit</label>
                                    <input type="number" class="form-control" name="settings[default_teacher_subject_limit]" 
                                           value="<?= htmlspecialchars($settings['default_teacher_subject_limit']['setting_value']) ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="glass-card">
                        <div class="card-header-custom">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="mb-0 fw-bold">Subject Specific Capacities</h5>
                                <button type="submit" name="save_limits" class="btn btn-primary-custom btn-sm">Update Capacities</button>
                            </div>
                            <div class="position-relative">
                                <i class="fas fa-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                                <input type="text" id="capacitySearchInput" class="form-control ps-5" placeholder="Search by subject code, name, or teacher...">
                            </div>
                        </div>
                        <div class="table-responsive" style="max-height: 500px; overflow-y:auto;">
                            <table class="table table-modern mb-0 w-100" id="capacityTable">
                                <thead>
                                    <tr>
                                        <th style="width: 35%;">Subject</th>
                                        <th style="width: 25%;">Instructor</th>
                                        <th style="width: 15%;" class="text-center">Enrolled</th>
                                        <th style="width: 15%;">Limit</th>
                                        <th style="width: 10%;">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($subjects as $subject): ?>
                                    <tr class="capacity-row">
                                        <td>
                                            <div class="fw-bold text-dark subject-code"><?= htmlspecialchars($subject['subject_code']) ?></div>
                                            <div class="text-muted small subject-name"><?= htmlspecialchars($subject['subject_name']) ?></div>
                                        </td>
                                        <td>
                                            <span class="small text-muted teacher-name"><?= htmlspecialchars($subject['teacher_name'] ?? 'Unassigned') ?></span>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge bg-light text-dark border px-3 py-2"><?= $subject['current_enrollment'] ?></span>
                                        </td>
                                        <td>
                                            <input type="number" class="form-control form-control-sm text-center" 
                                                   name="subject_limit[<?= $subject['id'] ?>]" 
                                                   value="<?= $subject['max_limit'] ?>">
                                        </td>
                                        <td>
                                            <select class="form-select form-select-sm" name="subject_status[<?= $subject['id'] ?>]">
                                                <option value="active" <?= ($subject['status'] == 'active') ? 'selected' : '' ?>>Active</option>
                                                <option value="inactive" <?= ($subject['status'] == 'inactive') ? 'selected' : '' ?>>Inactive</option>
                                            </select>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <div id="noResultsMsg" class="text-center py-4 text-muted" style="display:none;">
                                <i class="fas fa-search me-2"></i>No matching subjects found.
                            </div>
                        </div>
                    </div>
                </form>
            </div>

            <div class="tab-pane fade" id="teacher-permissions">
                <div class="glass-card mb-4">
                    <div class="card-body-custom">
                        <div class="row g-4">
                            <div class="col-md-6">
                                <label class="form-label text-muted fw-bold small text-uppercase mb-2">Select Teacher</label>
                                <div class="search-container">
                                    <i class="fas fa-search search-icon"></i>
                                    <input type="text" id="teacherSearch" class="form-control search-input" 
                                           placeholder="Type name to search..." autocomplete="off"
                                           value="<?= $selected_teacher_data ? htmlspecialchars($selected_teacher_data['full_name']) : '' ?>">
                                    <div id="teacherList" class="search-results">
                                        <?php foreach ($teachers as $t): ?>
                                            <div class="search-item" onclick="selectTeacher(<?= $t['id'] ?>, '<?= addslashes($t['full_name']) ?>')">
                                                <div class="avatar-circle"><?= strtoupper(substr($t['full_name'], 0, 1)) ?></div>
                                                <div>
                                                    <div class="fw-bold text-dark small"><?= htmlspecialchars($t['full_name']) ?></div>
                                                    <div class="text-muted" style="font-size: 0.75rem;"><?= htmlspecialchars($t['email']) ?></div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="col-md-6">
                                <form method="POST" id="mainPermissionForm">
                                    <input type="hidden" name="teacher_id" id="hiddenTeacherId" value="<?= $selected_teacher_id ?>">
                                    <label class="form-label text-muted fw-bold small text-uppercase mb-2">Subject Creation Limit</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-white text-muted"><i class="fas fa-layer-group"></i></span>
                                        <input type="number" class="form-control" name="teacher_subject_limit" 
                                               placeholder="Global Default: <?= $settings['default_teacher_subject_limit']['setting_value'] ?>"
                                               value="<?= $selected_teacher_limit !== null ? htmlspecialchars($selected_teacher_limit) : '' ?>"
                                               <?= !$selected_teacher_id ? 'disabled' : '' ?>>
                                        <?php if($selected_teacher_id): ?>
                                            <button type="submit" name="save_teacher_permissions" class="btn btn-primary-custom">
                                                Save Config
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="form-text small mt-1">Leave empty to use global default.</div>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($selected_teacher_id): ?>
                    <h6 class="fw-bold text-dark mb-3">
                        <i class="fas fa-lock-open me-2 text-primary"></i>Section Enrollment Access
                    </h6>
                    <div class="row g-3">
                        <?php foreach ($years as $year): ?>
                        <div class="col-lg-3 col-md-4 col-sm-6">
                            <div class="card h-100 border-0 shadow-sm" style="background: #fff;">
                                <div class="card-header bg-white border-bottom py-2">
                                    <span class="fw-bold text-primary small text-uppercase"><?= $year['year_name'] ?></span>
                                </div>
                                <div class="card-body p-2">
                                    <div class="d-flex flex-column gap-2">
                                        <?php foreach ($sections as $section): 
                                            $pkey = "{$year['id']}_{$section['id']}";
                                            $enabled = isset($permissions[$pkey]) && $permissions[$pkey] == 1;
                                        ?>
                                        <div class="form-check form-switch d-flex justify-content-between align-items-center ps-0 mb-0">
                                            <label class="form-check-label small ms-1 text-muted" for="chk_<?= $pkey ?>">
                                                <?= $section['section_name'] ?>
                                            </label>
                                            <input type="hidden" name="permissions[]" value="<?= $pkey ?>">
                                            <input class="form-check-input ms-2" type="checkbox" id="chk_<?= $pkey ?>"
                                                   name="enroll_<?= $pkey ?>" value="1" <?= $enabled ? 'checked' : '' ?>>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    </form> <?php else: ?>
                    <div class="text-center py-5 text-muted border rounded-3 bg-white border-dashed">
                        <i class="fas fa-user-tag fa-3x mb-3 text-light-gray" style="opacity: 0.3;"></i>
                        <p class="mb-0">Please select a teacher above to configure their permissions.</p>
                    </div>
                <?php endif; ?>
            </div>

            <div class="tab-pane fade" id="policies">
                <form method="POST">
                    <div class="glass-card">
                        <div class="card-header-custom d-flex justify-content-between align-items-center">
                            <h5 class="mb-0 fw-bold">Enrollment Policies</h5>
                            <button type="submit" name="save_policies" class="btn btn-primary-custom btn-sm">Save Policies</button>
                        </div>
                        <div class="card-body-custom">
                            <div class="row g-4">
                                <div class="col-md-6">
                                    <div class="mb-4">
                                        <label class="form-label">Late Enrollment Strategy</label>
                                        <select class="form-select" name="settings[late_enrollment_policy]">
                                            <option value="no_late" <?= ($settings['late_enrollment_policy']['setting_value'] == 'no_late') ? 'selected' : ''; ?>>Strict: Block after start date</option>
                                            <option value="allow_with_warning" <?= ($settings['late_enrollment_policy']['setting_value'] == 'allow_with_warning') ? 'selected' : ''; ?>>Flexible: Allow with Warning</option>
                                            <option value="allow_with_penalty" <?= ($settings['late_enrollment_policy']['setting_value'] == 'allow_with_penalty') ? 'selected' : ''; ?>>Penalized: Allow with Academic Penalty</option>
                                        </select>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label">Grace Period (Days)</label>
                                        <input type="number" class="form-control" name="settings[late_enrollment_days]" 
                                               value="<?= htmlspecialchars($settings['late_enrollment_days']['setting_value']) ?>">
                                        <div class="form-text">Days after start date before policy applies.</div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Warning Message</label>
                                    <textarea class="form-control" name="settings[late_enrollment_warning_message]" rows="5" 
                                              placeholder="Message shown to students..."><?= htmlspecialchars($settings['late_enrollment_warning_message']['setting_value']) ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </main>
</div>

<form id="teacherSelectSubmit" method="POST" style="display:none;">
    <input type="hidden" name="teacher_id" id="postTeacherId">
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // 1. Tab Persistence
    const tabEls = document.querySelectorAll('button[data-bs-toggle="tab"]');
    tabEls.forEach(tab => {
        tab.addEventListener('shown.bs.tab', function (event) {
            localStorage.setItem('active_enroll_tab', event.target.getAttribute('data-bs-target'));
        });
    });
    const activeTab = localStorage.getItem('active_enroll_tab');
    if (activeTab) {
        const triggerEl = document.querySelector(`button[data-bs-target="${activeTab}"]`);
        if(triggerEl) bootstrap.Tab.getOrCreateInstance(triggerEl).show();
    }

    // 2. Teacher Search Logic (Existing)
    const teacherSearch = document.getElementById('teacherSearch');
    const searchList = document.getElementById('teacherList');
    const teacherItems = document.querySelectorAll('.search-item');

    if(teacherSearch) {
        teacherSearch.addEventListener('focus', () => {
             if(teacherSearch.value.trim() === "") {
                 teacherItems.forEach(item => item.style.display = 'flex');
                 searchList.style.display = 'block';
             } else {
                 searchList.style.display = 'block';
             }
        });
        
        document.addEventListener('click', (e) => {
            if (!teacherSearch.contains(e.target) && !searchList.contains(e.target)) {
                searchList.style.display = 'none';
            }
        });

        teacherSearch.addEventListener('keyup', function() {
            const filter = this.value.toLowerCase();
            let hasVisible = false;
            teacherItems.forEach(item => {
                const text = item.innerText.toLowerCase();
                if (text.includes(filter)) {
                    item.style.display = 'flex';
                    hasVisible = true;
                } else {
                    item.style.display = 'none';
                }
            });
            searchList.style.display = hasVisible ? 'block' : 'none';
        });
    }

    function selectTeacher(id, name) {
        document.getElementById('postTeacherId').value = id;
        localStorage.setItem('active_enroll_tab', '#teacher-permissions');
        document.getElementById('teacherSelectSubmit').submit();
    }

    // 3. Capacity Table Live Search (NEW)
    const capInput = document.getElementById('capacitySearchInput');
    const capRows = document.querySelectorAll('.capacity-row');
    const noResultsMsg = document.getElementById('noResultsMsg');

    if(capInput) {
        capInput.addEventListener('keyup', function() {
            const filter = this.value.toLowerCase();
            let visibleCount = 0;

            capRows.forEach(row => {
                const code = row.querySelector('.subject-code').innerText.toLowerCase();
                const name = row.querySelector('.subject-name').innerText.toLowerCase();
                const teacher = row.querySelector('.teacher-name').innerText.toLowerCase();
                
                if (code.includes(filter) || name.includes(filter) || teacher.includes(filter)) {
                    row.style.display = '';
                    visibleCount++;
                } else {
                    row.style.display = 'none';
                }
            });

            if(visibleCount === 0) {
                noResultsMsg.style.display = 'block';
            } else {
                noResultsMsg.style.display = 'none';
            }
        });
    }

    // 4. Alerts
    <?php if ($success_message): ?>
        Swal.fire({ icon: 'success', title: 'Success', text: '<?= $success_message ?>', timer: 1500, showConfirmButton: false });
    <?php endif; ?>
    <?php if ($error_message): ?>
        Swal.fire({ icon: 'error', title: 'Error', text: '<?= $error_message ?>' });
    <?php endif; ?>
</script>

</body>
</html>