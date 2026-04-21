<?php
// admin_approve_teacher.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

// 1. Security Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

require_once 'connection_db.php';

// --- PHPMailer Setup ---
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

require_once 'phpmailer/PHPMailer/Exception.php'; 
require_once 'phpmailer/PHPMailer/PHPMailer.php'; 
require_once 'phpmailer/PHPMailer/SMTP.php';     

// =================================================================
// Function: Send Approval/Rejection Notification
// =================================================================
function sendTeacherNotification($conn, $userId, $decision) {
    // Fetch User Details
    $stmt = $conn->prepare("SELECT full_name, email FROM users WHERE id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    $stmt->close();

    if (!$user) return "User not found.";

    $userName = htmlspecialchars($user['full_name']);
    $userEmail = $user['email'];
    $loginUrl = 'http://academicgeotrack.free.nf/login.php'; 

    $isApproved = ($decision === 'approved');
    
    if ($isApproved) {
        $emailSubject = "✅ Teacher Account Activated - GeoTrack";
        $mainHeading = "Welcome to the Faculty!";
        $mainMessage = "Your teacher account has been approved by the administrator. You may now log in to manage your classes, attendance, and grading sheets.";
        $callToAction = "Access Teacher Portal";
        $ctaColor = "#9333ea"; 
    } else {
        $emailSubject = "❌ Registration Update - GeoTrack";
        $mainHeading = "Registration Status";
        $mainMessage = "We regret to inform you that your request for a teacher account has been declined. If you believe this is an error, please contact the administration.";
        $callToAction = "Contact Admin";
        $ctaColor = "#ef4444";
    }

    $emailBody = "
        <!DOCTYPE html>
        <html lang='en'>
        <body style='font-family: Arial, sans-serif; background-color: #f4f7f6; margin: 0; padding: 0;'>
            <table width='100%' border='0' cellspacing='0' cellpadding='0'>
                <tr>
                    <td align='center' style='padding: 40px 0;'>
                        <table border='0' cellspacing='0' cellpadding='0' style='width: 100%; max-width: 600px; background-color: #ffffff; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.05);'>
                            <tr>
                                <td style='padding: 30px; border-bottom: 5px solid {$ctaColor}; text-align: center;'>
                                    <h1 style='color: #1e293b; font-size: 24px; margin: 0;'>GeoTrack Admin</h1>
                                </td>
                            </tr>
                            <tr>
                                <td style='padding: 40px 30px;'>
                                    <h2 style='color: {$ctaColor}; margin-top: 0;'>{$mainHeading}</h2>
                                    <p style='color: #555; line-height: 1.6;'>Dear {$userName},</p>
                                    <p style='color: #555; line-height: 1.6;'>{$mainMessage}</p>
                                </td>
                            </tr>
                            <tr>
                                <td align='center' style='padding: 0 30px 40px;'>
                                    <a href='{$loginUrl}' style='background-color: {$ctaColor}; color: white; padding: 12px 25px; text-decoration: none; border-radius: 6px; font-weight: bold;'>
                                        {$callToAction}
                                    </a>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </body>
        </html>
    ";

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com'; 
        $mail->SMTPAuth   = true;
        $mail->Username   = 'joeanmarkhiolin@gmail.com'; 
        $mail->Password   = 'lcjaaaqkemfrijiz'; 
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587; 
        $mail->CharSet    = 'UTF-8';
        $mail->setFrom('joeanmarkhiolin@gmail.com', 'GeoTrack Admin');
        $mail->addAddress($userEmail, $userName); 
        $mail->isHTML(true);
        $mail->Subject = $emailSubject;
        $mail->Body    = $emailBody;
        $mail->send();
        return true;
    } catch (Exception $e) {
        return false;
    }
}

// --- HANDLE POST ACTIONS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'approve') {
        $id = intval($_POST['user_id']);
        $name = $_POST['full_name'];
        $stmt = $conn->prepare("UPDATE users SET status = 'active' WHERE id = ?");
        $stmt->bind_param("i", $id);
        if ($stmt->execute()) {
            sendTeacherNotification($conn, $id, 'approved');
            $_SESSION['teacher_approved'] = true;
            $_SESSION['approved_teacher_id'] = $id;
            $_SESSION['approved_teacher_name'] = $name;
        } else {
            $_SESSION['swal_error'] = "Database error.";
        }
        $stmt->close();
        header("Location: admin_approve_teacher.php");
        exit();
    }
    if (isset($_POST['action']) && $_POST['action'] === 'reject') {
        $id = intval($_POST['user_id']);
        sendTeacherNotification($conn, $id, 'rejected');
        $stmt = $conn->prepare("DELETE FROM users WHERE id = ? AND status = 'pending'");
        $stmt->bind_param("i", $id);
        if ($stmt->execute()) {
            $_SESSION['swal_success'] = "Teacher registration rejected.";
        }
        $stmt->close();
        header("Location: admin_approve_teacher.php");
        exit();
    }
}

// --- FETCH DATA ---

// 1. Pending Teachers
$pending_teachers = [];
$stmt = $conn->query("SELECT id, full_name, email FROM users WHERE status = 'pending' AND role = 'teacher' ORDER BY id DESC");
if ($stmt) {
    while ($row = $stmt->fetch_assoc()) {
        $pending_teachers[] = $row;
    }
}

// 2. Approved Teachers (With Permission Count)
// We join with the permissions table to see if they have any rows
$approved_teachers = [];
$sql_approved = "
    SELECT 
        u.id, 
        u.full_name, 
        u.email,
        (SELECT COUNT(*) FROM teacher_enrollment_permissions WHERE teacher_id = u.id AND can_enroll = 1) as perm_count
    FROM users u 
    WHERE u.status = 'active' AND u.role = 'teacher' 
    ORDER BY u.full_name ASC
";
$stmt_approved = $conn->query($sql_approved);
if ($stmt_approved) {
    while ($row = $stmt_approved->fetch_assoc()) {
        $approved_teachers[] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Teachers | GeoTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root { --primary-color: #3b82f6; --bg-body: #f8fafc; }
        body { background-color: var(--bg-body); font-family: 'Plus Jakarta Sans', sans-serif; }
        
        #wrapper { display: flex; width: 100%; min-height: 100vh; }
        #page-content-wrapper { width: 100%; margin-left: 280px; padding: 2.5rem; transition: margin 0.3s; }
        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; padding: 1.5rem; } }

        /* Header Subtitle Styling */
        .page-header { margin-bottom: 2rem; }
        .page-title { font-weight: 700; color: #0f172a; letter-spacing: -0.02em; margin-bottom: 0.25rem; }
        .page-subtitle { color: #64748b; font-size: 0.95rem; font-weight: 400; }

        /* Card & Tabs */
        .card-custom {
            background: white; border: none; border-radius: 16px;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); padding: 1.5rem;
        }
        
        .nav-pills .nav-link {
            color: #64748b; font-weight: 600; border-radius: 8px; padding: 0.75rem 1.25rem;
        }
        .nav-pills .nav-link.active {
            background-color: var(--primary-color); color: white;
        }
        
        .avatar-circle {
            width: 40px; height: 40px; background-color: #9333ea; color: white;
            border-radius: 50%; display: flex; align-items: center; justify-content: center;
            font-weight: bold; font-size: 1.2rem;
        }

        .btn-action { width: 35px; height: 35px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; }

        /* Permission Badge */
        .badge-perm-success { background: #dcfce7; color: #166534; font-weight: 600; padding: 0.5em 0.8em; border-radius: 6px; }
        .badge-perm-warning { background: #fef9c3; color: #854d0e; font-weight: 600; padding: 0.5em 0.8em; border-radius: 6px; }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'admin_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        <div class="container-fluid">
            
            <header class="page-header">
                <h3 class="page-title">Teacher Management</h3>
                <p class="page-subtitle">Review new account requests or manage permissions for existing faculty members.</p>
            </header>
            
            <ul class="nav nav-pills mb-4" id="teacherTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="pending-tab" data-bs-toggle="pill" data-bs-target="#pending" type="button">
                        <i class="fas fa-user-clock me-2"></i>Pending Requests 
                        <?php if(count($pending_teachers) > 0): ?>
                            <span class="badge bg-white text-primary ms-1"><?php echo count($pending_teachers); ?></span>
                        <?php endif; ?>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="approved-tab" data-bs-toggle="pill" data-bs-target="#approved" type="button">
                        <i class="fas fa-chalkboard-teacher me-2"></i>Approved Faculty
                    </button>
                </li>
            </ul>
            
            <div class="tab-content" id="teacherTabContent">
                
                <div class="tab-pane fade show active" id="pending" role="tabpanel">
                    <div class="card-custom">
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead class="bg-light">
                                    <tr>
                                        <th style="width: 50px;"></th>
                                        <th>Full Name</th>
                                        <th>Email Address</th>
                                        <th class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($pending_teachers)): ?>
                                        <tr>
                                            <td colspan="4" class="text-center py-5 text-muted">
                                                <i class="fas fa-check-circle fa-2x mb-3 text-success opacity-50"></i>
                                                <p class="mb-0">All caught up! No pending teacher registrations.</p>
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($pending_teachers as $teacher): ?>
                                        <tr>
                                            <td><div class="avatar-circle"><?php echo strtoupper(substr($teacher['full_name'], 0, 1)); ?></div></td>
                                            <td class="fw-bold text-dark"><?php echo htmlspecialchars($teacher['full_name']); ?></td>
                                            <td class="text-muted"><?php echo htmlspecialchars($teacher['email']); ?></td>
                                            <td class="text-end">
                                                <form method="POST" class="d-inline" id="approveForm_<?php echo $teacher['id']; ?>">
                                                    <input type="hidden" name="action" value="approve">
                                                    <input type="hidden" name="user_id" value="<?php echo $teacher['id']; ?>">
                                                    <input type="hidden" name="full_name" value="<?php echo htmlspecialchars($teacher['full_name']); ?>">
                                                    <button type="button" onclick="confirmApprove(<?php echo $teacher['id']; ?>)" class="btn btn-success btn-action" title="Approve">
                                                        <i class="fas fa-check"></i>
                                                    </button>
                                                </form>
                                                <form method="POST" class="d-inline ms-1" id="rejectForm_<?php echo $teacher['id']; ?>">
                                                    <input type="hidden" name="action" value="reject">
                                                    <input type="hidden" name="user_id" value="<?php echo $teacher['id']; ?>">
                                                    <button type="button" onclick="confirmReject(<?php echo $teacher['id']; ?>)" class="btn btn-outline-danger btn-action" title="Reject">
                                                        <i class="fas fa-times"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="tab-pane fade" id="approved" role="tabpanel">
                    <div class="card-custom">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h5 class="mb-0 fw-bold">Active Faculty List</h5>
                            <div class="input-group w-auto" style="max-width: 300px;">
                                <span class="input-group-text bg-white border-end-0"><i class="fas fa-search text-muted"></i></span>
                                <input type="text" id="approvedSearch" class="form-control border-start-0" placeholder="Search teacher...">
                            </div>
                        </div>

                        <div class="table-responsive" style="max-height: 600px; overflow-y: auto;">
                            <table class="table align-middle" id="approvedTable">
                                <thead class="bg-light sticky-top" style="z-index: 1;">
                                    <tr>
                                        <th style="width: 50px;"></th>
                                        <th>Teacher Name</th>
                                        <th>Email</th>
                                        <th>Permission Status</th>
                                        <th class="text-end">Configuration</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($approved_teachers)): ?>
                                        <tr><td colspan="5" class="text-center py-4">No active teachers found.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($approved_teachers as $teacher): 
                                            $hasPerms = $teacher['perm_count'] > 0;
                                        ?>
                                        <tr>
                                            <td><div class="avatar-circle" style="background:#4f46e5;"><?php echo strtoupper(substr($teacher['full_name'], 0, 1)); ?></div></td>
                                            <td class="fw-bold text-dark"><?php echo htmlspecialchars($teacher['full_name']); ?></td>
                                            <td class="text-muted small"><?php echo htmlspecialchars($teacher['email']); ?></td>
                                            <td>
                                                <?php if($hasPerms): ?>
                                                    <span class="badge-perm-success"><i class="fas fa-check-circle me-1"></i>Permissions Set</span>
                                                <?php else: ?>
                                                    <span class="badge-perm-warning"><i class="fas fa-exclamation-triangle me-1"></i>Not Configured</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <?php if(!$hasPerms): ?>
                                                    <a href="admin_enrollment_settings.php?teacher_id=<?php echo $teacher['id']; ?>" class="btn btn-sm btn-primary rounded-pill px-3">
                                                        <i class="fas fa-cog me-1"></i> Configure
                                                    </a>
                                                <?php else: ?>
                                                    <a href="admin_enrollment_settings.php?teacher_id=<?php echo $teacher['id']; ?>" class="btn btn-sm btn-outline-secondary rounded-pill px-3">
                                                        Edit
                                                    </a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    // Search Filter for Approved Teachers
    document.getElementById('approvedSearch').addEventListener('keyup', function() {
        let filter = this.value.toUpperCase();
        let rows = document.querySelectorAll('#approvedTable tbody tr');
        rows.forEach(row => {
            let text = row.innerText.toUpperCase();
            row.style.display = text.includes(filter) ? '' : 'none';
        });
    });

    // Rejection Logic
    function confirmReject(id) {
        Swal.fire({
            title: 'Reject Registration?',
            text: "User will be deleted and notified via email.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#cbd5e1',
            confirmButtonText: 'Yes, Reject'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('rejectForm_' + id).submit();
            }
        });
    }

    // Approval Logic
    function confirmApprove(id) {
        Swal.fire({
            title: 'Approve Teacher?',
            text: "Account will be activated. Notification email will be sent.",
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#10b981',
            cancelButtonColor: '#cbd5e1',
            confirmButtonText: 'Yes, Approve'
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({
                    title: 'Processing...',
                    text: 'Sending email...',
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading() }
                });
                document.getElementById('approveForm_' + id).submit();
            }
        });
    }

    // Success Popup logic (Redirect to permissions)
    <?php if (isset($_SESSION['teacher_approved'])): ?>
        Swal.fire({
            title: 'Teacher Approved!',
            html: "<b><?php echo $_SESSION['approved_teacher_name']; ?></b> is now active.<br><br>Do you want to set their enrollment permissions now?",
            icon: 'success',
            showCancelButton: true,
            confirmButtonColor: '#3b82f6',
            cancelButtonColor: '#64748b',
            confirmButtonText: '<i class="fas fa-cogs"></i> Yes, Set Permissions',
            cancelButtonText: 'No, stay here'
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = 'admin_enrollment_settings.php?teacher_id=<?php echo $_SESSION['approved_teacher_id']; ?>';
            }
        });
        <?php 
            unset($_SESSION['teacher_approved']);
            unset($_SESSION['approved_teacher_id']);
            unset($_SESSION['approved_teacher_name']);
        ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({ icon: 'success', title: 'Success', text: '<?php echo $_SESSION['swal_success']; ?>', timer: 2000, showConfirmButton: false });
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({ icon: 'error', title: 'Error', text: '<?php echo $_SESSION['swal_error']; ?>' });
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>
</script>

</body>
</html>