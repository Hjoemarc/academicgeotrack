<?php
// admin_settings.php
session_start();
require_once 'connection_db.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

$update_msg = "";
$action = $_GET['action'] ?? '';
$id = $_GET['id'] ?? 0;

// Handle SMTP update
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_smtp'])) {
    $fields = ['smtp_host', 'smtp_user', 'smtp_pass', 'smtp_port', 'admin_email'];
    foreach ($fields as $field) {
        $stmt = $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?");
        $stmt->bind_param("ss", $_POST[$field], $field);
        $stmt->execute();
    }
    $update_msg = "SMTP configuration saved successfully.";
}

// Handle Year/Section operations
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (isset($_POST['add_year'])) {
        $year_name = trim($_POST['year_name']);
        $stmt = $conn->prepare("INSERT INTO years (year_name) VALUES (?)");
        $stmt->bind_param("s", $year_name);
        if ($stmt->execute()) {
            $update_msg = "Year added successfully.";
        }
    }
    elseif (isset($_POST['edit_year'])) {
        $year_name = trim($_POST['year_name']);
        $year_id = intval($_POST['year_id']);
        $stmt = $conn->prepare("UPDATE years SET year_name = ? WHERE id = ?");
        $stmt->bind_param("si", $year_name, $year_id);
        if ($stmt->execute()) {
            $update_msg = "Year updated successfully.";
        }
    }
    elseif (isset($_POST['delete_year'])) {
        $year_id = intval($_POST['year_id']);
        // Check if year is in use
        $check = $conn->query("SELECT COUNT(*) as count FROM students WHERE year_id = $year_id");
        $row = $check->fetch_assoc();
        if ($row['count'] == 0) {
            $stmt = $conn->prepare("DELETE FROM years WHERE id = ?");
            $stmt->bind_param("i", $year_id);
            if ($stmt->execute()) {
                $update_msg = "Year deleted successfully.";
            }
        } else {
            $update_msg = "Cannot delete year. It is assigned to students.";
        }
    }
    elseif (isset($_POST['add_section'])) {
        $section_name = trim($_POST['section_name']);
        $stmt = $conn->prepare("INSERT INTO sections (section_name) VALUES (?)");
        $stmt->bind_param("s", $section_name);
        if ($stmt->execute()) {
            $update_msg = "Section added successfully.";
        }
    }
    elseif (isset($_POST['edit_section'])) {
        $section_name = trim($_POST['section_name']);
        $section_id = intval($_POST['section_id']);
        $stmt = $conn->prepare("UPDATE sections SET section_name = ? WHERE id = ?");
        $stmt->bind_param("si", $section_name, $section_id);
        if ($stmt->execute()) {
            $update_msg = "Section updated successfully.";
        }
    }
    elseif (isset($_POST['delete_section'])) {
        $section_id = intval($_POST['section_id']);
        // Check if section is in use
        $check = $conn->query("SELECT COUNT(*) as count FROM students WHERE section_id = $section_id");
        $row = $check->fetch_assoc();
        if ($row['count'] == 0) {
            $stmt = $conn->prepare("DELETE FROM sections WHERE id = ?");
            $stmt->bind_param("i", $section_id);
            if ($stmt->execute()) {
                $update_msg = "Section deleted successfully.";
            }
        } else {
            $update_msg = "Cannot delete section. It is assigned to students.";
        }
    }
}

// Fetch settings
$st = [];
$res = $conn->query("SELECT setting_key, setting_value FROM system_settings");
while($row = $res->fetch_assoc()) { 
    $st[$row['setting_key']] = $row['setting_value']; 
}

// Fetch years and sections
$years = $conn->query("SELECT * FROM years ORDER BY id");
$sections = $conn->query("SELECT * FROM sections ORDER BY id");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Settings | GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --glass-bg: rgba(255, 255, 255, 0.95);
            --primary-gradient: linear-gradient(135deg, #4f46e5 0%, #4338ca 100%);
            --sidebar-width: 280px;
            --card-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
            --card-hover-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
        }

        body { 
            background: #f8fafc;
            font-family: 'Plus Jakarta Sans', sans-serif; 
            color: #1e293b;
        }

        #content-area { 
            margin-left: var(--sidebar-width); 
            padding: 2.5rem; 
            min-height: 100vh;
            transition: all 0.3s ease;
        }

        /* Modern Card Design */
        .card-modern {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            box-shadow: var(--card-shadow);
            transition: all 0.2s ease-in-out;
            cursor: pointer;
            height: 100%;
        }

        .card-modern:hover {
            transform: translateY(-2px);
            box-shadow: var(--card-hover-shadow);
            border-color: #cbd5e1;
        }

        .card-icon {
            width: 48px;
            height: 48px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #eef2ff;
            border-radius: 10px;
            color: #4f46e5;
            margin-bottom: 1rem;
        }

        .card-icon.smtp { background: #dcfce7; color: #16a34a; }
        .card-icon.year { background: #ffedd5; color: #ea580c; }
        .card-icon.section { background: #dbeafe; color: #2563eb; }

        .card-title {
            font-size: 1.1rem;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 0.5rem;
        }

        .card-desc {
            color: #64748b;
            font-size: 0.875rem;
            line-height: 1.5;
            margin-bottom: 1.25rem;
        }

        .card-stats {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #f8fafc;
            padding: 0.75rem 1rem;
            border-radius: 8px;
            margin-top: auto;
            border: 1px solid #f1f5f9;
        }

        .stat-number {
            font-size: 1.25rem;
            font-weight: 700;
            color: #0f172a;
        }

        .stat-label {
            font-size: 0.75rem;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        /* MODAL RESIZING & STYLING */
        /* Custom Widths */
        .modal-lg-custom { max-width: 800px; } /* For SMTP */
        .modal-md-custom { max-width: 600px; } /* For Years/Sections */
        
        .modal-modern {
            border-radius: 16px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
            overflow: hidden;
        }

        .modal-header-modern {
            background: #ffffff;
            border-bottom: 1px solid #f1f5f9;
            padding: 1.25rem 1.5rem;
        }

        .modal-title-modern {
            color: #0f172a;
            font-weight: 700;
            font-size: 1.15rem;
        }

        .modal-body-modern {
            padding: 1.5rem;
            background-color: #f8fafc;
        }

        .modal-footer-modern {
            background: #ffffff;
            border-top: 1px solid #f1f5f9;
            padding: 1rem 1.5rem;
        }

        /* Inner Cards (Cleaner Look) */
        .inner-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 1.25rem;
            height: 100%;
        }

        /* Form Styling */
        .form-label-modern {
            font-weight: 600;
            color: #334155;
            margin-bottom: 0.4rem;
            font-size: 0.85rem;
        }

        .form-control-modern {
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 0.6rem 0.9rem;
            font-size: 0.9rem;
        }

        .form-control-modern:focus {
            border-color: #4f46e5;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }

        /* Table Styling */
        .table-modern thead th {
            background: #f8fafc;
            font-weight: 600;
            color: #64748b;
            font-size: 0.75rem;
            text-transform: uppercase;
            border-bottom: 1px solid #e2e8f0;
            padding: 0.75rem 1rem;
        }

        .table-modern td {
            padding: 0.75rem 1rem;
            vertical-align: middle;
            font-size: 0.9rem;
            border-bottom: 1px solid #f1f5f9;
            background: white;
        }

        /* Buttons */
        .btn-action {
            width: 32px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            background: white;
            color: #64748b;
            transition: all 0.2s;
            font-size: 0.85rem;
        }

        .btn-action:hover {
            background: #f1f5f9;
            color: #4f46e5;
            border-color: #cbd5e1;
        }

        .btn-primary-modern {
            background: var(--primary-gradient);
            border: none;
            border-radius: 8px;
            padding: 0.6rem 1.5rem;
            font-weight: 500;
            color: white;
            font-size: 0.9rem;
        }
        
        .btn-primary-modern:hover {
            background: #4338ca; 
            color: white;
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 2rem 1rem;
            color: #94a3b8;
        }

        @media (max-width: 992px) { 
            #content-area { margin-left: 0; padding: 1.5rem; } 
        }
    </style>
</head>
<body>

<?php include 'admin_sidebar.php'; ?>

<div id="content-area">
    <div class="container-fluid p-0">
        
        <div class="mb-5">
            <h2 class="fw-bold text-dark mb-1">System Configuration</h2>
            <p class="text-muted mb-0">Manage system-wide settings, academic structure, and communications.</p>
        </div>

        <?php if($update_msg): ?>
            <div class="alert alert-success border-0 shadow-sm d-flex align-items-center p-3 mb-4 rounded-3" role="alert">
                <i class="fas fa-check-circle text-success me-2 fs-5"></i>
                <span class="fw-medium"><?= $update_msg ?></span>
                <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <div class="row g-4 mb-5">
            <div class="col-xl-4 col-md-6">
                <div class="card-modern p-4" data-bs-toggle="modal" data-bs-target="#smtpModal">
                    <div class="d-flex justify-content-between">
                        <div class="card-icon smtp">
                            <i class="fas fa-envelope-open-text fs-4"></i>
                        </div>
                        <div class="text-end">
                             <?php if(!empty($st['smtp_host'])): ?>
                                <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">Active</span>
                             <?php else: ?>
                                <span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-3">Not Configured</span>
                             <?php endif; ?>
                        </div>
                    </div>
                    <h3 class="card-title">Email Configuration</h3>
                    <p class="card-desc">Configure SMTP settings for system notifications and alerts.</p>
                    
                    <div class="card-stats">
                        <span class="stat-label">Provider</span>
                        <span class="fw-bold text-dark small"><?= !empty($st['smtp_host']) ? htmlspecialchars($st['smtp_host']) : 'None' ?></span>
                    </div>
                </div>
            </div>

            <div class="col-xl-4 col-md-6">
                <div class="card-modern p-4" data-bs-toggle="modal" data-bs-target="#yearsModal">
                    <div class="card-icon year">
                        <i class="fas fa-calendar-alt fs-4"></i>
                    </div>
                    <h3 class="card-title">Academic Years</h3>
                    <p class="card-desc">Define academic years and batches for student classification.</p>
                    
                    <div class="card-stats">
                        <span class="stat-label">Total Years</span>
                        <span class="stat-number"><?= $years->num_rows ?></span>
                    </div>
                </div>
            </div>

            <div class="col-xl-4 col-md-6">
                <div class="card-modern p-4" data-bs-toggle="modal" data-bs-target="#sectionsModal">
                    <div class="card-icon section">
                        <i class="fas fa-users fs-4"></i>
                    </div>
                    <h3 class="card-title">Class Sections</h3>
                    <p class="card-desc">Create and manage sections to organize student groups.</p>
                    
                    <div class="card-stats">
                        <span class="stat-label">Total Sections</span>
                        <span class="stat-number"><?= $sections->num_rows ?></span>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm p-4 rounded-4" style="background: #fff;">
            <h6 class="fw-bold text-uppercase text-muted small mb-3">System Environment</h6>
            <div class="row g-4">
                <div class="col-md-4 border-end">
                    <div class="d-flex align-items-center">
                        <i class="fas fa-database text-primary me-3 fs-4"></i>
                        <div>
                            <div class="small text-muted">Database</div>
                            <div class="fw-bold">MariaDB 11.4.7</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4 border-end">
                    <div class="d-flex align-items-center">
                        <i class="fab fa-php text-primary me-3 fs-4"></i>
                        <div>
                            <div class="small text-muted">PHP Version</div>
                            <div class="fw-bold">7.2.22</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="d-flex align-items-center">
                        <i class="fas fa-shield-alt text-success me-3 fs-4"></i>
                        <div>
                            <div class="small text-muted">Security</div>
                            <div class="fw-bold">SSL Enabled</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="smtpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg-custom modal-dialog-centered">
        <div class="modal-content modal-modern">
            <div class="modal-header modal-header-modern">
                <div class="d-flex align-items-center">
                    <div class="bg-success bg-opacity-10 text-success rounded p-2 me-3">
                        <i class="fas fa-envelope-open-text"></i>
                    </div>
                    <div>
                        <h5 class="modal-title-modern mb-0">Email Configuration</h5>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            
            <form method="POST">
                <div class="modal-body modal-body-modern">
                    <div class="row g-3">
                        <div class="col-lg-6">
                            <div class="inner-card">
                                <h6 class="fw-bold text-dark mb-3 small text-uppercase">SMTP Server</h6>
                                
                                <div class="mb-3">
                                    <label class="form-label-modern">SMTP Host</label>
                                    <input type="text" name="smtp_host" class="form-control form-control-modern" 
                                           value="<?= htmlspecialchars($st['smtp_host'] ?? '') ?>" 
                                           placeholder="smtp.gmail.com" required>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label-modern">SMTP Port</label>
                                    <input type="text" name="smtp_port" class="form-control form-control-modern" 
                                           value="<?= htmlspecialchars($st['smtp_port'] ?? '587') ?>" 
                                           placeholder="587" required>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label-modern">Username</label>
                                    <input type="email" name="smtp_user" class="form-control form-control-modern" 
                                           value="<?= htmlspecialchars($st['smtp_user'] ?? '') ?>" 
                                           placeholder="email@example.com" required>
                                </div>
                                
                                <div>
                                    <label class="form-label-modern">App Password</label>
                                    <div class="input-group">
                                        <input type="password" name="smtp_pass" id="smtpPass" 
                                               class="form-control form-control-modern" 
                                               value="<?= htmlspecialchars($st['smtp_pass'] ?? '') ?>" 
                                               placeholder="••••••••••••" required>
                                        <button class="btn btn-outline-secondary border-start-0" type="button" onclick="togglePassword('smtpPass', 'toggleIcon')" style="border-color: #cbd5e1;">
                                            <i class="fas fa-eye-slash small" id="toggleIcon"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="col-lg-6">
                            <div class="inner-card">
                                <h6 class="fw-bold text-dark mb-3 small text-uppercase">Notifications</h6>
                                
                                <div class="mb-3">
                                    <label class="form-label-modern">Admin Email</label>
                                    <input type="email" name="admin_email" class="form-control form-control-modern" 
                                           value="<?= htmlspecialchars($st['admin_email'] ?? '') ?>" 
                                           placeholder="admin@example.com" required>
                                    <div class="form-text small">Receives system alerts.</div>
                                </div>
                                
                                <div class="alert alert-warning border-0 bg-warning bg-opacity-10 p-3 rounded-3 mb-0">
                                    <div class="d-flex">
                                        <i class="fas fa-lightbulb text-warning mt-1 me-2"></i>
                                        <p class="small text-dark mb-0 lh-sm">Using Gmail? Ensure 2FA is on and use an <strong>App Password</strong>, not your login password.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="modal-footer modal-footer-modern">
                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-3 px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="update_smtp" class="btn btn-sm btn-primary-modern px-4">Save Config</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="yearsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md-custom modal-dialog-centered">
        <div class="modal-content modal-modern">
            <div class="modal-header modal-header-modern">
                <div class="d-flex align-items-center">
                    <div class="bg-warning bg-opacity-10 text-warning rounded p-2 me-3">
                        <i class="fas fa-calendar-alt"></i>
                    </div>
                    <h5 class="modal-title-modern mb-0">Academic Years</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            
            <div class="modal-body modal-body-modern">
                <div class="inner-card mb-3 p-3">
                    <form method="POST" class="row g-2 align-items-end">
                        <div class="col-8">
                            <label class="form-label-modern">New Year Name</label>
                            <input type="text" name="year_name" class="form-control form-control-modern" 
                                   placeholder="e.g., 1st Year" required>
                        </div>
                        <div class="col-4">
                            <button type="submit" name="add_year" class="btn btn-primary-modern w-100">Add</button>
                        </div>
                    </form>
                </div>
                
                <div class="inner-card p-0 overflow-hidden">
                    <div class="table-responsive" style="max-height: 300px;">
                        <table class="table table-modern mb-0">
                            <thead class="sticky-top bg-white">
                                <tr>
                                    <th>Year Level</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $years->data_seek(0);
                                if($years->num_rows > 0):
                                while($year = $years->fetch_assoc()): 
                                    $check = $conn->query("SELECT COUNT(*) as count FROM students WHERE year_id = " . $year['id']);
                                    $hasStudents = $check->fetch_assoc()['count'] > 0;
                                ?>
                                <tr>
                                    <td class="fw-semibold text-dark"><?= htmlspecialchars($year['year_name']) ?></td>
                                    <td class="text-end">
                                        <button class="btn-action btn-sm me-1" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#editYearModal"
                                                data-year-id="<?= $year['id'] ?>"
                                                data-year-name="<?= htmlspecialchars($year['year_name']) ?>">
                                            <i class="fas fa-pencil-alt small"></i>
                                        </button>
                                        <?php if(!$hasStudents): ?>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="year_id" value="<?= $year['id'] ?>">
                                            <button type="submit" name="delete_year" 
                                                    class="btn-action btn-sm text-danger"
                                                    onclick="return confirm('Delete this year?')">
                                                <i class="fas fa-trash small"></i>
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endwhile; 
                                else: ?>
                                <tr><td colspan="2" class="text-center text-muted py-3 small">No years found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="sectionsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md-custom modal-dialog-centered">
        <div class="modal-content modal-modern">
            <div class="modal-header modal-header-modern">
                <div class="d-flex align-items-center">
                    <div class="bg-primary bg-opacity-10 text-primary rounded p-2 me-3">
                        <i class="fas fa-users"></i>
                    </div>
                    <h5 class="modal-title-modern mb-0">Class Sections</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            
            <div class="modal-body modal-body-modern">
                <div class="inner-card mb-3 p-3">
                    <form method="POST" class="row g-2 align-items-end">
                        <div class="col-8">
                            <label class="form-label-modern">New Section Name</label>
                            <input type="text" name="section_name" class="form-control form-control-modern" 
                                   placeholder="e.g., Section A" required>
                        </div>
                        <div class="col-4">
                            <button type="submit" name="add_section" class="btn btn-primary-modern w-100">Add</button>
                        </div>
                    </form>
                </div>
                
                <div class="inner-card p-0 overflow-hidden">
                    <div class="table-responsive" style="max-height: 300px;">
                        <table class="table table-modern mb-0">
                            <thead class="sticky-top bg-white">
                                <tr>
                                    <th>Section Name</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $sections->data_seek(0);
                                if($sections->num_rows > 0):
                                while($section = $sections->fetch_assoc()): 
                                    $check = $conn->query("SELECT COUNT(*) as count FROM students WHERE section_id = " . $section['id']);
                                    $hasStudents = $check->fetch_assoc()['count'] > 0;
                                ?>
                                <tr>
                                    <td class="fw-semibold text-dark"><?= htmlspecialchars($section['section_name']) ?></td>
                                    <td class="text-end">
                                        <button class="btn-action btn-sm me-1" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#editSectionModal"
                                                data-section-id="<?= $section['id'] ?>"
                                                data-section-name="<?= htmlspecialchars($section['section_name']) ?>">
                                            <i class="fas fa-pencil-alt small"></i>
                                        </button>
                                        <?php if(!$hasStudents): ?>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="section_id" value="<?= $section['id'] ?>">
                                            <button type="submit" name="delete_section" 
                                                    class="btn-action btn-sm text-danger"
                                                    onclick="return confirm('Delete this section?')">
                                                <i class="fas fa-trash small"></i>
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endwhile;
                                else: ?>
                                <tr><td colspan="2" class="text-center text-muted py-3 small">No sections found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="editYearModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content modal-modern border-0">
            <div class="modal-body modal-body-modern p-4">
                <h6 class="fw-bold mb-3">Edit Year</h6>
                <form method="POST">
                    <input type="hidden" name="year_id" id="editYearId">
                    <div class="mb-3">
                        <input type="text" name="year_name" id="editYearName" 
                               class="form-control form-control-modern" required>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="edit_year" class="btn btn-sm btn-primary-modern">Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="editSectionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content modal-modern border-0">
            <div class="modal-body modal-body-modern p-4">
                <h6 class="fw-bold mb-3">Edit Section</h6>
                <form method="POST">
                    <input type="hidden" name="section_id" id="editSectionId">
                    <div class="mb-3">
                        <input type="text" name="section_name" id="editSectionName" 
                               class="form-control form-control-modern" required>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="edit_section" class="btn btn-sm btn-primary-modern">Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function togglePassword(inputId, iconId) {
    const input = document.getElementById(inputId);
    const icon = document.getElementById(iconId);
    if (input.type === 'password') {
        input.type = 'text';
        icon.classList.replace('fa-eye-slash', 'fa-eye');
    } else {
        input.type = 'password';
        icon.classList.replace('fa-eye', 'fa-eye-slash');
    }
}

document.addEventListener('DOMContentLoaded', function() {
    // Edit Year Handler
    const editYearModal = document.getElementById('editYearModal');
    if (editYearModal) {
        editYearModal.addEventListener('show.bs.modal', function(event) {
            const button = event.relatedTarget;
            document.getElementById('editYearId').value = button.getAttribute('data-year-id');
            document.getElementById('editYearName').value = button.getAttribute('data-year-name');
        });
    }

    // Edit Section Handler
    const editSectionModal = document.getElementById('editSectionModal');
    if (editSectionModal) {
        editSectionModal.addEventListener('show.bs.modal', function(event) {
            const button = event.relatedTarget;
            document.getElementById('editSectionId').value = button.getAttribute('data-section-id');
            document.getElementById('editSectionName').value = button.getAttribute('data-section-name');
        });
    }
});

// Auto-hide alert
setTimeout(function() {
    const alert = document.querySelector('.alert-success');
    if (alert) {
        const bsAlert = new bootstrap.Alert(alert);
        bsAlert.close();
    }
}, 4000);
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>