<?php
// manage_enrollment.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

// Fix for specific hosting permission errors
ini_set('session.gc_probability', 0); 

session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit();
}

require_once 'connection_db.php';

// --- PHPMailer Setup ---
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

$possible_paths = [
    'phpmailer/PHPMailer/',
    'phpmailer/src/',
    'phpmailer/',
    '../phpmailer/src/',
    '../phpmailer/PHPMailer/'
];

$mailLoaded = false;
foreach ($possible_paths as $path) {
    if (file_exists($path . 'PHPMailer.php')) {
        require_once $path . 'Exception.php';
        require_once $path . 'PHPMailer.php';
        require_once $path . 'SMTP.php';
        $mailLoaded = true;
        break;
    }
}
// -----------------------

$teacher_id = $_SESSION['user_id'];
$teacher_name = $_SESSION['full_name'] ?? 'Teacher';

// --- FETCH DYNAMIC SYSTEM COLORS ---
$primary_color = '#0096c7'; // Default matching the sidebar
$secondary_color = '#64748b';
$success_color = '#10b981';
$warning_color = '#f59e0b';
$danger_color = '#ef4444';

$stmt_color = $conn->prepare("SELECT setting_key, setting_value FROM login_customization WHERE setting_key IN ('primary_color', 'secondary_color', 'success_color', 'warning_color', 'danger_color')");
if ($stmt_color) {
    $stmt_color->execute();
    $res_color = $stmt_color->get_result();
    while($row_color = $res_color->fetch_assoc()) {
        ${str_replace('-', '_', $row_color['setting_key'])} = $row_color['setting_value'];
    }
    $stmt_color->close();
}

// --- HANDLE ALERTS & MODAL STATE ---
$alert_type = ""; 
$alert_message = "";
$reopen_modal = false; 
$trigger_late_modal = false;

if (isset($_SESSION['alert_type']) && isset($_SESSION['alert_message'])) {
    $alert_type = $_SESSION['alert_type'];
    $alert_message = $_SESSION['alert_message'];
    unset($_SESSION['alert_type']);
    unset($_SESSION['alert_message']);
}

if (isset($_SESSION['reopen_modal'])) {
    $reopen_modal = true;
    unset($_SESSION['reopen_modal']);
}

// Handle Late Enrollment Confirmation
if (isset($_SESSION['late_confirm_payload'])) {
    $trigger_late_modal = true;
    $late_payload = $_SESSION['late_confirm_payload'];
    $late_message = $_SESSION['late_policy_msg'];
    unset($_SESSION['late_confirm_payload']);
    unset($_SESSION['late_policy_msg']);
}

// --- CONFIGURATION ---
$current_acad_year = "2024-2025"; 
$current_semester = "1st Semester";
$default_avatar_path = "https://i.ibb.co/4pDNDk1/default-avatar.png";

// --- HELPER FUNCTIONS ---
function getSubjectLimit($conn, $subject_id) {
    $stmt = $conn->prepare("SELECT max_limit FROM subject_max_limits WHERE subject_id = ?");
    $stmt->bind_param("i", $subject_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) { return (int)$row['max_limit']; }
    
    $global_q = $conn->query("SELECT setting_value FROM enrollment_settings WHERE setting_key = 'max_students_per_subject'");
    if ($global_row = $global_q->fetch_assoc()) { return (int)$global_row['setting_value']; }
    
    return 50; 
}

function getCurrentEnrollmentCount($conn, $subject_id, $acad_year) {
    $stmt = $conn->prepare("SELECT COUNT(*) as total FROM enrollments WHERE subject_id = ? AND academic_year = ? AND status = 'Enrolled'");
    $stmt->bind_param("is", $subject_id, $acad_year);
    $stmt->execute();
    return (int)$stmt->get_result()->fetch_assoc()['total'];
}

function validateEnrollmentRules($conn, $subject_id, $year_id = null, $section_id = null) {
    $q = $conn->query("SELECT setting_value FROM enrollment_settings WHERE setting_key = 'require_schedule_for_enrollment'");
    $require_schedule = ($q && $q->num_rows > 0) ? $q->fetch_row()[0] : '0';

    if ($require_schedule == '1') {
        if ($year_id !== null && $section_id !== null) {
            $sched_check = $conn->prepare("SELECT id FROM schedules WHERE subject_id = ? AND year_id = ? AND section_id = ?");
            $sched_check->bind_param("iii", $subject_id, $year_id, $section_id);
            $sched_check->execute();
            
            if ($sched_check->get_result()->num_rows == 0) {
                $y_name = $conn->query("SELECT year_name FROM years WHERE id = $year_id")->fetch_object()->year_name ?? 'Year';
                $s_name = $conn->query("SELECT section_name FROM sections WHERE id = $section_id")->fetch_object()->section_name ?? 'Section';
                return "Restriction: No class schedule found for <b>$y_name - $s_name</b>. Please add a schedule first.";
            }
            $sched_check->close();
        } else {
            $sched_check = $conn->prepare("SELECT id FROM schedules WHERE subject_id = ?");
            $sched_check->bind_param("i", $subject_id);
            $sched_check->execute();
            if ($sched_check->get_result()->num_rows == 0) {
                return "Restriction: You must add a CLASS SCHEDULE before enrolling students.";
            }
            $sched_check->close();
        }
    }
    return true;
}

function validateTeacherPermission($conn, $teacher_id, $year_id, $section_id) {
    $sql = "SELECT id FROM teacher_enrollment_permissions 
            WHERE teacher_id = ? AND year_id = ? AND section_id = ? AND can_enroll = 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iii", $teacher_id, $year_id, $section_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $has_permission = $result->num_rows > 0;
    $stmt->close();
    
    if (!$has_permission) {
        return "Permission Denied: You are not authorized to enroll students to this Year and Section.";
    }
    return true;
}

function checkLateEnrollment($conn, $subject_id, $year_id, $section_id) {
    $settings = [];
    $res = $conn->query("SELECT setting_key, setting_value FROM enrollment_settings WHERE setting_key IN ('late_enrollment_policy', 'late_enrollment_days', 'late_enrollment_warning_message')");
    while($row = $res->fetch_assoc()) { $settings[$row['setting_key']] = $row['setting_value']; }
    
    $policy = $settings['late_enrollment_policy'] ?? 'no_late';
    $grace_days = (int)($settings['late_enrollment_days'] ?? 0);
    $warning_msg = $settings['late_enrollment_warning_message'] ?? 'Late enrollment warning.';

    $start_q = $conn->prepare("SELECT MIN(start_date) as start_date FROM schedules WHERE subject_id = ? AND year_id = ? AND section_id = ? AND start_date IS NOT NULL");
    $start_q->bind_param("iii", $subject_id, $year_id, $section_id);
    $start_q->execute();
    $start_date_str = $start_q->get_result()->fetch_object()->start_date ?? null;
    $start_q->close();

    if (!$start_date_str) return ['is_late' => false];

    $start_date = new DateTime($start_date_str);
    $current_date = new DateTime();
    $diff = $start_date->diff($current_date);
    
    if ($diff->invert == 0 && $diff->days > $grace_days) {
        return [
            'is_late' => true,
            'policy' => $policy,
            'days_late' => $diff->days,
            'grace_period' => $grace_days,
            'msg' => $warning_msg
        ];
    }
    return ['is_late' => false];
}

// --- FORM HANDLING ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirect_url = "manage_enrollment.php";

    // 1. BULK ENROLLMENT
    if (isset($_POST['bulk_enroll'])) {
        $target_subject_id = $_POST['subject_id'];
        $target_year_id    = $_POST['year_id'];
        $target_section_id = $_POST['section_id'];
        $is_confirmed_late = isset($_POST['confirm_late']); 
        
        $perm_check = validateTeacherPermission($conn, $teacher_id, $target_year_id, $target_section_id);
        if ($perm_check !== true) {
            $_SESSION['alert_type'] = "error";
            $_SESSION['alert_message'] = $perm_check;
            header("Location: $redirect_url"); exit();
        }

        $rule_check = validateEnrollmentRules($conn, $target_subject_id, $target_year_id, $target_section_id);
        if ($rule_check !== true) {
            $_SESSION['alert_type'] = "error";
            $_SESSION['alert_message'] = $rule_check;
            header("Location: $redirect_url"); exit();
        }

        if (!$is_confirmed_late) {
            $late_check = checkLateEnrollment($conn, $target_subject_id, $target_year_id, $target_section_id);
            if ($late_check['is_late']) {
                if ($late_check['policy'] === 'no_late') {
                    $_SESSION['alert_type'] = "error";
                    $_SESSION['alert_message'] = "<b>Enrollment Blocked:</b> The enrollment period for this class has ended.";
                    header("Location: $redirect_url"); exit();
                } elseif ($late_check['policy'] === 'allow_with_warning' || $late_check['policy'] === 'allow_with_penalty') {
                    $_SESSION['late_confirm_payload'] = $_POST;
                    $type_text = ($late_check['policy'] === 'allow_with_penalty') ? "Academic Penalty" : "Warning";
                    $_SESSION['late_policy_msg'] = "This enrollment is <b>late</b>.<br>Policy: <b>$type_text</b>.<br><i>{$late_check['msg']}</i>";
                    header("Location: $redirect_url"); exit();
                }
            }
        }

        $max_limit = getSubjectLimit($conn, $target_subject_id);
        $current_count = getCurrentEnrollmentCount($conn, $target_subject_id, $current_acad_year);
        
        $count_sql = "SELECT COUNT(*) as pending_count FROM students s
                      WHERE s.year_id = ? AND s.section_id = ? AND s.status = 'Active'
                      AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id = s.id AND e.subject_id = ? AND e.academic_year = ?)";
        $c_stmt = $conn->prepare($count_sql);
        $c_stmt->bind_param("iiis", $target_year_id, $target_section_id, $target_subject_id, $current_acad_year);
        $c_stmt->execute();
        $pending_count = (int)$c_stmt->get_result()->fetch_assoc()['pending_count'];
        
        if ($pending_count === 0) {
            $_SESSION['alert_type'] = "warning";
            $_SESSION['alert_message'] = "No eligible students found in this section.";
            header("Location: $redirect_url"); exit();
        }

        if (($current_count + $pending_count) > $max_limit) {
            $_SESSION['alert_type'] = "error";
            $_SESSION['alert_message'] = "Limit exceeded. <br>Max: $max_limit | Current: $current_count | Adding: $pending_count";
            $_SESSION['reopen_modal'] = true; 
            header("Location: $redirect_url"); exit();
        }

        $sql = "INSERT INTO enrollments (student_id, subject_id, year_id, section_id, academic_year, semester, enrollment_date, status)
                SELECT s.id, ?, s.year_id, s.section_id, ?, ?, NOW(), 'Enrolled'
                FROM students s
                WHERE s.year_id = ? AND s.section_id = ? AND s.status = 'Active'
                AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id = s.id AND e.subject_id = ? AND e.academic_year = ?)";
        
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("issiiis", $target_subject_id, $current_acad_year, $current_semester, $target_year_id, $target_section_id, $target_subject_id, $current_acad_year);
        
        if ($stmt->execute()) {
            $_SESSION['alert_type'] = "success";
            $_SESSION['alert_message'] = "Successfully enrolled " . $stmt->affected_rows . " students.";
        } else {
            $_SESSION['alert_type'] = "error";
            $_SESSION['alert_message'] = "Database Error: " . $conn->error;
        }
        $stmt->close();
        header("Location: $redirect_url"); exit();
    }

    // 2. SINGLE ENROLLMENT
    if (isset($_POST['single_enroll'])) {
        $student_id = $_POST['student_id'];
        $subject_id = $_POST['subject_id'];
        $target_section_id = $_POST['target_section_id']; 
        
        $is_confirmed_late = isset($_POST['confirm_late']); 

        $stu_q = $conn->query("SELECT s.year_id, s.section_id, sec.section_name as home_section_name 
                               FROM students s 
                               JOIN sections sec ON s.section_id = sec.id 
                               WHERE s.id = $student_id LIMIT 1");
        $stu_row = $stu_q->fetch_assoc();
        $year_id = $stu_row['year_id'];
        
        $perm_check = validateTeacherPermission($conn, $teacher_id, $year_id, $target_section_id);
        if ($perm_check !== true) {
            $_SESSION['alert_type'] = "error";
            $_SESSION['alert_message'] = $perm_check;
            $_SESSION['reopen_modal'] = true;
            header("Location: $redirect_url"); exit();
        }

        $rule_check = validateEnrollmentRules($conn, $subject_id, $year_id, $target_section_id);
        if ($rule_check !== true) {
            $_SESSION['alert_type'] = "error";
            $_SESSION['alert_message'] = $rule_check;
            header("Location: $redirect_url"); exit();
        }

        if (!$is_confirmed_late) {
            $late_check = checkLateEnrollment($conn, $subject_id, $year_id, $target_section_id);
            if ($late_check['is_late']) {
                if ($late_check['policy'] === 'no_late') {
                    $_SESSION['alert_type'] = "error";
                    $_SESSION['alert_message'] = "<b>Enrollment Blocked:</b> The enrollment period for this class has ended.";
                    header("Location: $redirect_url"); exit();
                } elseif ($late_check['policy'] === 'allow_with_warning' || $late_check['policy'] === 'allow_with_penalty') {
                    $_SESSION['late_confirm_payload'] = $_POST;
                    $type_text = ($late_check['policy'] === 'allow_with_penalty') ? "Academic Penalty" : "Warning";
                    $_SESSION['late_policy_msg'] = "This enrollment is <b>late</b>.<br>Policy: <b>$type_text</b>.<br><i>{$late_check['msg']}</i>";
                    header("Location: $redirect_url"); exit();
                }
            }
        }

        $max_limit = getSubjectLimit($conn, $subject_id);
        $current_count = getCurrentEnrollmentCount($conn, $subject_id, $current_acad_year);

        if ($current_count >= $max_limit) {
            $_SESSION['alert_type'] = "error";
            $_SESSION['alert_message'] = "Enrollment Failed: Subject is full (Max: $max_limit).";
            $_SESSION['reopen_modal'] = true;
            header("Location: $redirect_url"); exit();
        }

        $check = $conn->query("SELECT id FROM enrollments WHERE student_id = $student_id AND subject_id = $subject_id AND academic_year = '$current_acad_year'");
        if ($check->num_rows > 0) {
            $_SESSION['alert_type'] = "warning"; 
            $_SESSION['alert_message'] = "Student is already enrolled.";
        } else {
            $stmt = $conn->prepare("INSERT INTO enrollments (student_id, subject_id, year_id, section_id, academic_year, semester, enrollment_date, status) VALUES (?, ?, ?, ?, ?, ?, NOW(), 'Enrolled')");
            $stmt->bind_param("iiiiss", $student_id, $subject_id, $year_id, $target_section_id, $current_acad_year, $current_semester);
            if ($stmt->execute()) {
                $_SESSION['alert_type'] = "success"; 
                $_SESSION['alert_message'] = "Student enrolled successfully.";
            } else {
                $_SESSION['alert_type'] = "error"; 
                $_SESSION['alert_message'] = "Error: " . $conn->error;
            }
        }
        header("Location: $redirect_url"); exit();
    }

    // 3. TRANSFER SECTION
    if (isset($_POST['transfer_section'])) {
        $enrollment_id = $_POST['enrollment_id'];
        $new_section_id = $_POST['new_section_id'];
        
        $curr_q = $conn->query("SELECT subject_id, year_id, student_id FROM enrollments WHERE id = $enrollment_id");
        $curr_data = $curr_q->fetch_assoc();
        $subject_id = $curr_data['subject_id'];
        $year_id = $curr_data['year_id'];

        $perm_check = validateTeacherPermission($conn, $teacher_id, $year_id, $new_section_id);
        if ($perm_check !== true) {
            $_SESSION['alert_type'] = "error"; $_SESSION['alert_message'] = $perm_check; header("Location: $redirect_url"); exit();
        }

        $rule_check = validateEnrollmentRules($conn, $subject_id, $year_id, $new_section_id);
        if ($rule_check !== true) {
            $_SESSION['alert_type'] = "error"; $_SESSION['alert_message'] = $rule_check; header("Location: $redirect_url"); exit();
        }

        $stmt = $conn->prepare("UPDATE enrollments SET section_id = ? WHERE id = ?");
        $stmt->bind_param("ii", $new_section_id, $enrollment_id);
        if ($stmt->execute()) {
            $_SESSION['alert_type'] = "success"; $_SESSION['alert_message'] = "Section updated successfully.";
        } else {
            $_SESSION['alert_type'] = "error"; $_SESSION['alert_message'] = "Update failed: " . $conn->error;
        }
        header("Location: $redirect_url"); exit();
    }

    // 4. REMOVE ENROLLMENT (Safe Delete Logic)
    if (isset($_POST['remove_enrollment'])) {
        $enroll_id = $_POST['enrollment_id'];
        $check_sql = "SELECT e.id, 
            (SELECT COUNT(*) FROM attendance_records ar WHERE ar.student_id = e.student_id AND ar.subject_id = e.subject_id) as att_count,
            (SELECT COUNT(*) FROM student_grades sg JOIN grade_components gc ON sg.component_id = gc.id JOIN grade_periods gp ON gc.period_id = gp.id WHERE sg.student_id = e.student_id AND gp.subject_id = e.subject_id) as grade_count
            FROM enrollments e JOIN subjects s ON e.subject_id = s.id WHERE e.id = ? AND s.teacher_id = ?";
        
        $stmt = $conn->prepare($check_sql);
        $stmt->bind_param("ii", $enroll_id, $teacher_id);
        $stmt->execute();
        $data = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($data) {
            if ($data['att_count'] > 0 || $data['grade_count'] > 0) {
                $_SESSION['alert_type'] = "error"; 
                $_SESSION['alert_message'] = "Cannot delete: Student has records. Use 'Drop' or 'Mark as Duplicate' instead.";
            } else {
                $conn->query("DELETE FROM enrollments WHERE id = $enroll_id");
                $_SESSION['alert_type'] = "success"; 
                $_SESSION['alert_message'] = "Student removed.";
            }
        } else {
            $_SESSION['alert_type'] = "error"; $_SESSION['alert_message'] = "Action failed.";
        }
        header("Location: $redirect_url"); exit();
    }
    
    // 5. UPDATE STATUS (Enrolled, Dropped, Completed, Duplicate)
    if (isset($_POST['update_status'])) {
        $enroll_id = $_POST['enrollment_id'];
        $new_status = $_POST['status'];
        
        $check_sql = "SELECT e.id, e.student_id, e.subject_id,
            (SELECT COUNT(*) FROM attendance_records ar WHERE ar.student_id = e.student_id AND ar.subject_id = e.subject_id) as att_count,
            (SELECT COUNT(*) FROM student_grades sg JOIN grade_components gc ON sg.component_id = gc.id JOIN grade_periods gp ON gc.period_id = gp.id WHERE sg.student_id = e.student_id AND gp.subject_id = e.subject_id) as grade_count
            FROM enrollments e JOIN subjects s ON e.subject_id = s.id WHERE e.id = ? AND s.teacher_id = ?";
        
        $stmt = $conn->prepare($check_sql);
        $stmt->bind_param("ii", $enroll_id, $teacher_id);
        $stmt->execute();
        $data = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($data) {
            $allowed = false;
            $error_msg = "";
            
            if ($new_status === 'Dropped') {
                if ($data['att_count'] > 0 || $data['grade_count'] > 0) $allowed = true;
                else $error_msg = "Cannot Drop: Student has no activity. Delete instead.";
            } elseif ($new_status === 'Completed') {
                if ($data['grade_count'] > 0) $allowed = true;
                else $error_msg = "Cannot Complete: Student has no grades.";
            } else {
                // Enrolled or Duplicate are always allowed
                $allowed = true; 
            }

            if ($allowed) {
                $stmt = $conn->prepare("UPDATE enrollments SET status = ? WHERE id = ?");
                $stmt->bind_param("si", $new_status, $enroll_id);
                if ($stmt->execute()) {
                    $_SESSION['alert_type'] = "success"; 
                    $_SESSION['alert_message'] = "Status updated to $new_status.";

                    // --- AUTOMATED EMAIL NOTIFICATION SYSTEM ---
                    if ($mailLoaded && in_array($new_status, ['Dropped', 'Enrolled', 'Completed'])) {
                        // Fetch student and subject details
                        $details_sql = "SELECT stu.email, stu.full_name, sub.subject_code, sub.subject_name 
                                        FROM enrollments e
                                        JOIN students stu ON e.student_id = stu.id
                                        JOIN subjects sub ON e.subject_id = sub.id
                                        WHERE e.id = ?";
                        $d_stmt = $conn->prepare($details_sql);
                        $d_stmt->bind_param("i", $enroll_id);
                        $d_stmt->execute();
                        $info = $d_stmt->get_result()->fetch_assoc();
                        $d_stmt->close();

                        if ($info && !empty($info['email'])) {
                            try {
                                $mail = new PHPMailer(true);
                                
                                // SMTP Config
                                $mail->isSMTP();
                                $mail->Host       = 'smtp.gmail.com';             
                                $mail->SMTPAuth   = true;                                 
                                $mail->Username   = 'joeanmarkhiolin@gmail.com'; 
                                $mail->Password   = 'lcjaaaqkemfrijiz';    
                                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;       
                                $mail->Port       = 587;                                  

                                $mail->setFrom('no-reply@geotrack.com', 'GeoTrack System');
                                $mail->addReplyTo($_SESSION['email'] ?? 'no-reply@geotrack.com', $teacher_name);
                                $mail->addAddress($info['email']);

                                $mail->isHTML(true);
                                $subject_display = htmlspecialchars($info['subject_code'] . ' - ' . $info['subject_name']);
                                $student_display = htmlspecialchars($info['full_name']);
                                $mail->Subject = "[GeoTrack] Enrollment Status Update: {$info['subject_code']}";
                                
                                $primaryColor = "#0096c7"; // Default Enrolled Color
                                if($new_status === 'Dropped') $primaryColor = "#ef4444";
                                if($new_status === 'Completed') $primaryColor = "#10b981";
                                
                                $bgColor = "#f1f5f9";
                                
                                $message_body = "";
                                if ($new_status === 'Dropped') {
                                    $message_body = "
                                        <h2 style='color: #ef4444; font-size: 20px; margin-top: 0;'>Official Drop Notification</h2>
                                        <p style='font-size: 15px; color: #333;'>Dear $student_display,</p>
                                        <p style='font-size: 15px; color: #333; line-height: 1.6;'>
                                            This is to formally notify you that your enrollment status for <strong>$subject_display</strong> has been updated to <strong style='color: #ef4444;'>DROPPED</strong>.
                                        </p>
                                        <div style='background-color: #fee2e2; border-left: 4px solid #ef4444; padding: 15px; margin: 20px 0; border-radius: 4px;'>
                                            <p style='margin: 0; color: #991b1b; font-size: 14px;'>
                                                <strong>Reason for Action:</strong> Despite several prior notifications regarding your academic standing and/or absences, there has been no feedback or significant improvement observed. As a result, you have been officially dropped from this class.
                                            </p>
                                        </div>
                                        <p style='font-size: 14px; color: #555;'>If you believe this is an error, please reach out to your instructor immediately.</p>
                                    ";
                                } elseif ($new_status === 'Enrolled') {
                                    $message_body = "
                                        <h2 style='color: #0096c7; font-size: 20px; margin-top: 0;'>Enrollment Restored</h2>
                                        <p style='font-size: 15px; color: #333;'>Dear $student_display,</p>
                                        <p style='font-size: 15px; color: #333; line-height: 1.6;'>
                                            Your enrollment status for <strong>$subject_display</strong> has been updated to <strong style='color: #0096c7;'>ACTIVE / ENROLLED</strong>.
                                        </p>
                                    ";
                                } elseif ($new_status === 'Completed') {
                                    $message_body = "
                                        <h2 style='color: #10b981; font-size: 20px; margin-top: 0;'>Course Completed!</h2>
                                        <p style='font-size: 15px; color: #333;'>Dear $student_display,</p>
                                        <p style='font-size: 15px; color: #333; line-height: 1.6;'>
                                            Congratulations! Your enrollment status for <strong>$subject_display</strong> has been updated to <strong style='color: #10b981;'>COMPLETED</strong>.
                                        </p>
                                        <p style='font-size: 14px; color: #555;'>Thank you for your hard work this semester.</p>
                                    ";
                                }

                                $mail->Body = "
                                <!DOCTYPE html>
                                <html>
                                <head>
                                    <meta charset='utf-8'>
                                    <style>
                                        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; background-color: $bgColor; margin: 0; padding: 0; }
                                        .container { max-width: 600px; margin: 20px auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
                                        .header { background-color: $primaryColor; padding: 25px 20px; text-align: center; color: #ffffff; }
                                        .header h1 { margin: 0; font-size: 20px; letter-spacing: 1px; font-weight: 800; text-transform: uppercase; }
                                        .content { padding: 30px; color: #333333; line-height: 1.6; }
                                        .footer { background-color: #f1f1f1; padding: 20px; text-align: center; font-size: 12px; color: #888; border-top: 1px solid #e5e5e5; }
                                    </style>
                                </head>
                                <body>
                                    <div class='container'>
                                        <div class='header'>
                                            <h1>GEOTRACK STATUS UPDATE</h1>
                                        </div>
                                        <div class='content'>
                                            $message_body
                                            <p style='margin-top:30px; font-size:14px; color:#666;'>Regards,<br><strong>" . htmlspecialchars($teacher_name) . "</strong></p>
                                        </div>
                                        <div class='footer'>
                                            <p>This is an automated message from the GeoTrack System.</p>
                                        </div>
                                    </div>
                                </body>
                                </html>
                                ";
                                
                                $mail->AltBody = strip_tags(str_replace(['<br>', '</h2>', '</p>'], ["\n", "\n\n", "\n\n"], $message_body));
                                
                                $mail->send();
                            } catch (Exception $e) {
                                error_log("Email Error: " . $mail->ErrorInfo);
                                $_SESSION['alert_message'] .= " (Note: Email notification failed to send.)";
                            }
                        }
                    }
                } else {
                    $_SESSION['alert_type'] = "error"; 
                    $_SESSION['alert_message'] = "Database error: " . $conn->error;
                }
            } else {
                $_SESSION['alert_type'] = "warning"; $_SESSION['alert_message'] = $error_msg;
            }
        } else {
            $_SESSION['alert_type'] = "error"; $_SESSION['alert_message'] = "Action failed.";
        }
        header("Location: $redirect_url"); exit();
    }
}

// --- FETCH DATA FOR UI ---
$my_subjects = [];
$sub_res = $conn->query("SELECT id, subject_code, subject_name FROM subjects WHERE teacher_id = $teacher_id AND status = 'active'");
while($row = $sub_res->fetch_assoc()) { $my_subjects[] = $row; }

$years = []; $sections = [];
$y_res = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC");
while($row = $y_res->fetch_assoc()) { $years[] = $row; }
$s_res = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name ASC");
while($row = $s_res->fetch_assoc()) { $sections[] = $row; }

$students_list = [];
$st_res = $conn->query("SELECT s.id, s.student_id as id_number, s.full_name, s.section_id, sec.section_name 
                        FROM students s 
                        LEFT JOIN sections sec ON s.section_id = sec.id 
                        WHERE s.status = 'Active' 
                        ORDER BY s.full_name ASC");
while($row = $st_res->fetch_assoc()) { $students_list[] = $row; }

// --- FETCH TABLE DATA & SEARCH ---
$filter_subject = $_GET['subject_filter'] ?? '';
$filter_year = $_GET['year_filter'] ?? '';
$filter_section = $_GET['section_filter'] ?? '';
$search_query = $_GET['search'] ?? '';

$show_all_dates = isset($_GET['view_all']) ? true : false;
$filter_start_date = $_GET['start_date'] ?? date('Y-m-d');
$filter_end_date   = $_GET['end_date']   ?? date('Y-m-d');

$enrollment_list = [];

$sql = "
    SELECT 
        e.id as enroll_id, e.enrollment_date, e.status, e.subject_id, e.student_id, e.section_id,
        stu.full_name, stu.student_id as id_number, stu.email, stu.gender,
        u.profile_pic,
        sub.subject_code, sub.subject_name,
        y.year_name, sec.section_name,
        (SELECT COUNT(*) FROM attendance_records ar WHERE ar.student_id = e.student_id AND ar.subject_id = e.subject_id) as att_count,
        (SELECT COUNT(*) FROM student_grades sg 
         JOIN grade_components gc ON sg.component_id = gc.id 
         JOIN grade_periods gp ON gc.period_id = gp.id
         WHERE sg.student_id = e.student_id AND gp.subject_id = e.subject_id) as grade_count
    FROM enrollments e
    JOIN students stu ON e.student_id = stu.id
    LEFT JOIN users u ON stu.user_id = u.id
    JOIN subjects sub ON e.subject_id = sub.id
    LEFT JOIN years y ON e.year_id = y.id
    LEFT JOIN sections sec ON e.section_id = sec.id
    WHERE sub.teacher_id = ? AND e.academic_year = ?
";
$params = [$teacher_id, $current_acad_year];
$types = "is";

if (!empty($search_query)) {
    $sql .= " AND (stu.full_name LIKE ? OR stu.student_id LIKE ?)";
    $search_like = "%" . $search_query . "%";
    $params[] = $search_like;
    $params[] = $search_like;
    $types .= "ss";
}

if (!empty($filter_subject)) {
    $sql .= " AND e.subject_id = ?";
    $params[] = $filter_subject;
    $types .= "i";
}
if (!empty($filter_year)) {
    $sql .= " AND e.year_id = ?";
    $params[] = $filter_year;
    $types .= "i";
}
if (!empty($filter_section)) {
    $sql .= " AND e.section_id = ?";
    $params[] = $filter_section;
    $types .= "i";
}

if (!$show_all_dates) {
    $sql .= " AND DATE(e.enrollment_date) BETWEEN ? AND ?";
    $params[] = $filter_start_date;
    $params[] = $filter_end_date;
    $types .= "ss";
}

$sql .= " ORDER BY e.id DESC"; 

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();
while($row = $res->fetch_assoc()) { $enrollment_list[] = $row; }

$total_enrollments = count($enrollment_list);
$active_count = count(array_filter($enrollment_list, fn($en) => $en['status'] === 'Enrolled'));
$dropped_count = count(array_filter($enrollment_list, fn($en) => $en['status'] === 'Dropped'));
$completed_count = count(array_filter($enrollment_list, fn($en) => $en['status'] === 'Completed'));
$duplicate_count = count(array_filter($enrollment_list, fn($en) => $en['status'] === 'Duplicate'));
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enrollment | GeoTrack</title>
    
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />

    <style>
        :root { 
            --primary: <?= $primary_color ?>; 
            --primary-dark: color-mix(in srgb, var(--primary), black 10%);
            --primary-light: color-mix(in srgb, var(--primary), white 90%);
            --secondary: <?= $secondary_color ?>;
            --success: <?= $success_color ?>;
            --warning: <?= $warning_color ?>;
            --danger: <?= $danger_color ?>;
            --bg-body: #f1f5f9;
            --surface: #ffffff;
            --text-heading: #1e293b;
            --text-body: #64748b;
            --border-color: #e2e8f0;
            --font-heading: 'Poppins', sans-serif;
            --font-body: 'Inter', sans-serif;
        }

        body { 
            background: var(--bg-body);
            font-family: var(--font-body); 
            color: var(--text-body);
            overflow-x: hidden;
        }

        h1, h2, h3, h4, h5, h6 { font-family: var(--font-heading); color: var(--text-heading); }

        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { 
            width: 100%; 
            margin-left: 280px; 
            transition: margin 0.3s ease-in-out; 
            min-height: 100vh;
        }

        /* --- MODERN CARDS --- */
        .card-modern {
            background: var(--surface);
            border: none;
            border-radius: 16px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
            transition: transform 0.2s, box-shadow 0.2s;
        }
        
        .stat-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 1.5rem;
            position: relative;
            overflow: hidden;
        }
        .stat-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; width: 4px; height: 100%;
            background: var(--primary);
        }
        .stat-card.success::before { background: var(--success); }
        .stat-card.warning::before { background: var(--warning); }
        .stat-card.secondary::before { background: var(--secondary); }
        .stat-card.danger::before { background: var(--danger); }
        
        .stat-icon {
            width: 48px; height: 48px;
            border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.25rem;
            background: var(--bg-body);
            color: var(--text-heading);
        }

        /* --- BUTTONS --- */
        .btn-primary {
            background-color: var(--primary);
            border-color: var(--primary);
            padding: 0.6rem 1.2rem;
            border-radius: 10px;
            font-weight: 500;
            box-shadow: 0 4px 6px rgba(0,0,0,0.08);
        }
        .btn-primary:hover {
            background-color: var(--primary-dark);
            border-color: var(--primary-dark);
            transform: translateY(-1px);
        }
        .btn-soft {
            background: var(--primary-light);
            color: var(--primary);
            font-weight: 600;
            border: none;
        }
        .btn-soft:hover { background: color-mix(in srgb, var(--primary), white 80%); color: var(--primary); }

        /* --- TABLE STYLES --- */
        .table-responsive {
            border-radius: 16px;
            background: var(--surface);
        }
        .table-modern {
            width: 100%;
            border-collapse: separate; 
            border-spacing: 0;
        }
        .table-modern thead th {
            background: #f8fafc;
            color: #64748b;
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 1rem 1.5rem;
            border-bottom: 1px solid var(--border-color);
            position: sticky; top: 0; z-index: 10;
        }
        .table-modern tbody tr {
            transition: all 0.2s;
        }
        .table-modern tbody tr:hover {
            background-color: #f8fafc;
            transform: translateY(-2px);
            box-shadow: 0 4px 6px -2px rgba(0,0,0,0.05);
            position: relative; z-index: 5;
        }
        .table-modern td {
            padding: 1rem 1.5rem;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            font-size: 0.9rem;
            background: var(--surface);
        }
        .table-modern tbody tr:last-child td { border-bottom: none; }

        /* --- BADGES --- */
        .badge-soft {
            padding: 0.35em 0.8em;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.75rem;
        }
        .bg-soft-success { background-color: #dcfce7; color: #166534; }
        .bg-soft-warning { background-color: #fef9c3; color: #854d0e; }
        .bg-soft-danger  { background-color: #fee2e2; color: #991b1b; }
        .bg-soft-primary { background-color: #e0f2fe; color: #0369a1; }
        .bg-soft-secondary { background-color: #f1f5f9; color: #475569; }
        .bg-soft-dark { background-color: #e2e8f0; color: #1e293b; }

        /* --- FORMS & INPUTS --- */
        .form-control, .form-select {
            border-radius: 10px;
            border: 1px solid var(--border-color);
            padding: 0.65rem 1rem;
            font-size: 0.9rem;
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 4px var(--primary-light);
        }
        .filter-container {
            background: #f8fafc;
            border-radius: 12px;
            padding: 1rem;
            margin-bottom: 1.5rem;
            border: 1px solid var(--border-color);
        }

        /* --- MODAL --- */
        .modal-content { border-radius: 20px; border: none; overflow: hidden; }
        .modal-header { border-bottom: 1px solid #f1f5f9; background: #fff; padding: 1.5rem; }
        .modal-title { font-weight: 700; font-size: 1.25rem; }
        
        /* Modal Tabs */
        .modal-tabs {
            background: #f1f5f9;
            padding: 0.4rem;
            border-radius: 12px;
            display: flex;
            margin-bottom: 1.5rem;
        }
        .modal-tabs .nav-link {
            flex: 1;
            text-align: center;
            border-radius: 10px;
            color: #64748b;
            font-weight: 600;
            padding: 0.6rem;
            transition: all 0.2s;
        }
        .modal-tabs .nav-link.active {
            background: #fff;
            color: var(--primary);
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }

        /* Profile Modal */
        .profile-header-gradient {
            background: linear-gradient(135deg, var(--primary), var(--secondary));
            color: white;
            text-align: center;
            padding: 2.5rem 1.5rem 1.5rem;
        }
        .profile-pic-large {
            width: 100px; height: 100px;
            border-radius: 50%;
            border: 4px solid rgba(255,255,255,0.8);
            margin-bottom: 1rem;
            background: #fff;
            object-fit: cover;
        }

        /* Action Buttons */
        .btn-action {
            width: 32px; height: 32px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center; justify-content: center;
            border: none; background: transparent;
            color: #94a3b8;
            transition: all 0.2s;
        }
        .btn-action:hover { background: #f1f5f9; color: var(--primary); }
        .btn-action.delete:hover { background: #fef2f2; color: var(--danger); }

        /* Mobile specific fixes */
        @media (max-width: 768px) {
            #page-content-wrapper { margin-left: 0; }
            .container-fluid { padding: 1rem; }
        }
        @media (max-width: 576px) {
            /* Compact side-by-side metric cards for mobile */
            .stat-card { padding: 1rem; display: block; }
            .stat-icon { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); opacity: 0.15; width: 50px; height: 50px; font-size: 2.5rem; background: transparent; }
            .stat-card .h3 { font-size: 1.5rem; margin-top: 5px; position: relative; z-index: 2; }
            .stat-card .text-uppercase { font-size: 0.65rem; position: relative; z-index: 2; }
        }
    </style>
</head>
<body>

<div id="wrapper">
    <?php include 'sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        <?php 
            $page_title = "Enrollment";
            $page_subtitle = "Manage student entry for " . $current_acad_year;
            include 'top_navbar.php'; 
        ?>

        <div class="container-fluid px-4 py-4">
            
            <div class="row g-3 mb-4" id="statsRow">
                <div class="col-6 col-md-6 col-xl-3">
                    <div class="card-modern stat-card">
                        <div>
                            <div class="text-uppercase small fw-bold text-muted mb-1">Total Enrolled</div>
                            <div class="h3 mb-0 fw-bold"><?= $total_enrollments ?></div>
                        </div>
                        <div class="stat-icon"><i class="fas fa-users text-primary"></i></div>
                    </div>
                </div>
                <div class="col-6 col-md-6 col-xl-3">
                    <div class="card-modern stat-card success">
                        <div>
                            <div class="text-uppercase small fw-bold text-muted mb-1">Active</div>
                            <div class="h3 mb-0 fw-bold text-success"><?= $active_count ?></div>
                        </div>
                        <div class="stat-icon"><i class="fas fa-user-check text-success"></i></div>
                    </div>
                </div>
                <div class="col-6 col-md-6 col-xl-3">
                    <div class="card-modern stat-card warning">
                        <div>
                            <div class="text-uppercase small fw-bold text-muted mb-1">Dropped</div>
                            <div class="h3 mb-0 fw-bold text-warning"><?= $dropped_count ?></div>
                        </div>
                        <div class="stat-icon"><i class="fas fa-user-minus text-warning"></i></div>
                    </div>
                </div>
                <div class="col-6 col-md-6 col-xl-3">
                    <div class="card-modern stat-card danger">
                        <div>
                            <div class="text-uppercase small fw-bold text-muted mb-1">Duplicates</div>
                            <div class="h3 mb-0 fw-bold text-danger"><?= $duplicate_count ?></div>
                        </div>
                        <div class="stat-icon"><i class="fas fa-clone text-danger"></i></div>
                    </div>
                </div>
            </div>

            <div class="card-modern">
                <div class="card-body p-0">
                    
                    <div class="p-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
                        <h5 class="fw-bold mb-0">Student List</h5>
                        <div class="d-flex gap-2">
                            <button class="btn btn-outline-secondary" id="toggleStatsBtn">
                                <i class="fas fa-chart-bar me-2"></i>Stats
                            </button>
                            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#enrollmentModal">
                                <i class="fas fa-plus me-2"></i>Enroll Student
                            </button>
                        </div>
                    </div>

                    <div class="p-4 bg-light border-bottom">
                        <form method="GET" id="filterForm" class="row g-3 align-items-center">
                            <div class="col-12 col-lg-4">
                                <div class="input-group">
                                    <span class="input-group-text bg-white border-end-0 text-muted"><i class="fas fa-search"></i></span>
                                    <input type="text" name="search" id="liveSearchInput" class="form-control border-start-0 ps-0" placeholder="Search name or ID (Enter)..." value="<?= htmlspecialchars($search_query) ?>">
                                </div>
                            </div>
                            
                            <div class="col-12 col-lg-8">
                                <div class="d-flex flex-wrap gap-2 justify-content-lg-end">
                                    <select name="subject_filter" class="form-select" style="max-width: 200px;" onchange="this.form.submit()">
                                        <option value="">All Subjects</option>
                                        <?php foreach($my_subjects as $sub): ?>
                                            <option value="<?= $sub['id'] ?>" <?= ($filter_subject == $sub['id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($sub['subject_name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    
                                    <select name="year_filter" class="form-select" style="max-width: 120px;" onchange="this.form.submit()">
                                        <option value="">Year</option>
                                        <?php foreach($years as $y): ?>
                                            <option value="<?= $y['id'] ?>" <?= ($filter_year == $y['id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($y['year_name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                    <select name="section_filter" class="form-select" style="max-width: 120px;" onchange="this.form.submit()">
                                        <option value="">Section</option>
                                        <?php foreach($sections as $s): ?>
                                            <option value="<?= $s['id'] ?>" <?= ($filter_section == $s['id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($s['section_name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    
                                    <?php if (!$show_all_dates): ?>
                                        <div class="input-group" style="width: auto;">
                                            <input type="date" name="start_date" class="form-control" value="<?= $filter_start_date ?>" onchange="this.form.submit()">
                                            <span class="input-group-text bg-white border-start-0 border-end-0">-</span>
                                            <input type="date" name="end_date" class="form-control" value="<?= $filter_end_date ?>" onchange="this.form.submit()">
                                        </div>
                                        <button type="submit" name="view_all" value="1" class="btn btn-outline-primary" title="Show History">
                                            <i class="fas fa-history"></i>
                                        </button>
                                    <?php else: ?>
                                        <a href="manage_enrollment.php" class="btn btn-soft">Show Today</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </form>
                    </div>

                    <?php if(empty($enrollment_list)): ?>
                        <div class="text-center py-5">
                            <i class="fas fa-users-slash fa-3x text-muted mb-3 opacity-25"></i>
                            <h5 class="text-muted">No students found</h5>
                            <p class="small text-muted mb-0">Try adjusting filters, search globally, or enroll a new student.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive" style="max-height: 600px; overflow-y: auto;">
                            <table class="table-modern">
                                <thead>
                                    <tr>
                                        <th class="ps-4">Student</th>
                                        <th>Subject</th>
                                        <th>Section</th>
                                        <th>Enrolled Date</th>
                                        <th>Status</th>
                                        <th class="text-end pe-4">Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="enrollmentTableBody">
                                    <?php foreach($enrollment_list as $en): 
                                        if (empty($en['profile_pic']) || $en['profile_pic'] === $default_avatar_path || $en['profile_pic'] === 'https://i.ibb.co/4pDNDk1/default-avatar.png') {
                                            $profile_pic = "https://ui-avatars.com/api/?name=" . urlencode($en['full_name']) . "&background=random&color=fff&size=128";
                                        } else {
                                            $profile_pic = $en['profile_pic'];
                                        }
                                        
                                        $badge_class = match($en['status']) {
                                            'Dropped' => 'bg-soft-danger',
                                            'Duplicate' => 'bg-soft-dark',
                                            'Completed' => 'bg-soft-primary',
                                            default => 'bg-soft-success'
                                        };
                                        
                                        $has_activity = ($en['att_count'] > 0 || $en['grade_count'] > 0);
                                        $can_delete = !$has_activity;
                                    ?>
                                    <tr>
                                        <td class="ps-4">
                                            <div class="d-flex align-items-center">
                                                <img src="<?= htmlspecialchars($profile_pic) ?>" 
                                                     class="rounded-circle me-3 border pointer view-profile-btn" 
                                                     width="40" height="40"
                                                     style="cursor: pointer;"
                                                     data-name="<?= htmlspecialchars($en['full_name']) ?>"
                                                     data-id="<?= htmlspecialchars($en['id_number']) ?>"
                                                     data-photo="<?= htmlspecialchars($profile_pic) ?>"
                                                     data-email="<?= htmlspecialchars($en['email'] ?? 'N/A') ?>"
                                                     data-gender="<?= htmlspecialchars($en['gender'] ?? 'N/A') ?>"
                                                     data-year="<?= htmlspecialchars($en['year_name']) ?>"
                                                     data-section="<?= htmlspecialchars($en['section_name']) ?>"
                                                     data-status="<?= htmlspecialchars($en['status']) ?>">
                                                <div>
                                                    <div class="fw-bold text-dark"><?= htmlspecialchars($en['full_name']) ?></div>
                                                    <div class="small text-muted"><?= htmlspecialchars($en['id_number']) ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="fw-medium"><?= htmlspecialchars($en['subject_code']) ?></div>
                                            <div class="small text-muted"><?= htmlspecialchars($en['subject_name']) ?></div>
                                        </td>
                                        <td>
                                            <span class="badge bg-soft-secondary text-dark">
                                                <?= htmlspecialchars($en['year_name'] . ' - ' . $en['section_name']) ?>
                                            </span>
                                        </td>
                                        <td class="text-muted small">
                                            <?= date('M d, Y', strtotime($en['enrollment_date'])) ?>
                                        </td>
                                        <td>
                                            <span class="badge-soft <?= $badge_class ?>"><?= $en['status'] ?></span>
                                        </td>
                                        <td class="text-end pe-4">
                                            <div class="dropdown d-inline-block">
                                                <button class="btn-action" data-bs-toggle="dropdown"><i class="fas fa-ellipsis-v"></i></button>
                                                <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                                                    <?php if ($en['status'] != 'Duplicate'): ?>
                                                        <li><a class="dropdown-item" href="#" onclick="openTransferModal(<?= $en['enroll_id'] ?>, '<?= htmlspecialchars($en['full_name'], ENT_QUOTES) ?>', <?= $en['section_id'] ?>)"><i class="fas fa-exchange-alt me-2 text-primary"></i>Transfer</a></li>
                                                        <li><hr class="dropdown-divider"></li>
                                                    <?php endif; ?>
                                                    
                                                    <?php if ($en['status'] == 'Enrolled'): ?>
                                                        <li><a class="dropdown-item" href="#" onclick="updateStatus(<?= $en['enroll_id'] ?>, 'Dropped')"><i class="fas fa-ban me-2 text-danger"></i>Drop Student</a></li>
                                                        <li><a class="dropdown-item" href="#" onclick="updateStatus(<?= $en['enroll_id'] ?>, 'Completed')"><i class="fas fa-check me-2 text-success"></i>Mark Completed</a></li>
                                                        <li><a class="dropdown-item" href="#" onclick="updateStatus(<?= $en['enroll_id'] ?>, 'Duplicate')"><i class="fas fa-clone me-2 text-secondary"></i>Mark as Duplicate</a></li>
                                                    <?php elseif ($en['status'] == 'Duplicate'): ?>
                                                        <li><a class="dropdown-item" href="#" onclick="updateStatus(<?= $en['enroll_id'] ?>, 'Enrolled')"><i class="fas fa-undo me-2 text-primary"></i>Restore as Active</a></li>
                                                    <?php endif; ?>
                                                </ul>
                                            </div>
                                            
                                            <button class="btn-action delete ms-1" 
                                                    title="<?= $can_delete ? 'Remove' : 'Has Records (Cannot Delete)' ?>"
                                                    <?= !$can_delete ? 'disabled style="opacity:0.3"' : '' ?>
                                                    onclick="confirmUnenrollment(<?= $en['enroll_id'] ?>)">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    </div>
</div>

<div class="modal fade" id="enrollmentModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Enroll Student</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <ul class="nav nav-pills modal-tabs" id="enrollmentTab">
                    <li class="nav-item w-50">
                        <button class="nav-link active w-100" data-bs-toggle="tab" data-bs-target="#bulk-content">By Section</button>
                    </li>
                    <li class="nav-item w-50">
                        <button class="nav-link w-100" data-bs-toggle="tab" data-bs-target="#single-content">Single Student</button>
                    </li>
                </ul>
                
                <div class="tab-content">
                    <div class="tab-pane fade show active" id="bulk-content">
                        <form method="POST">
                            <div class="row g-3">
                                <div class="col-6">
                                    <label class="form-label small fw-bold text-muted">Year Level</label>
                                    <select name="year_id" class="form-select" required>
                                        <option value="">Select...</option>
                                        <?php foreach($years as $y): ?><option value="<?= $y['id'] ?>"><?= $y['year_name'] ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label small fw-bold text-muted">Section</label>
                                    <select name="section_id" class="form-select" required>
                                        <option value="">Select...</option>
                                        <?php foreach($sections as $s): ?><option value="<?= $s['id'] ?>"><?= $s['section_name'] ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small fw-bold text-muted">Subject</label>
                                    <select name="subject_id" class="form-select" required>
                                        <option value="">Select Subject...</option>
                                        <?php foreach($my_subjects as $sub): ?><option value="<?= $sub['id'] ?>"><?= $sub['subject_name'] ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 mt-4">
                                    <button type="submit" name="bulk_enroll" class="btn btn-primary w-100 py-2">Enroll Entire Section</button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <div class="tab-pane fade" id="single-content">
                        <form method="POST">
                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="form-label small fw-bold text-muted">Student Name</label>
                                    <select name="student_id" id="single_student_select" class="form-select" required>
                                        <option value="">Search Student...</option>
                                        <?php foreach($students_list as $stu): ?>
                                            <option value="<?= $stu['id'] ?>" data-section-id="<?= $stu['section_id'] ?>"><?= $stu['full_name'] ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small fw-bold text-muted">Target Section</label>
                                    <select name="target_section_id" id="target_section_select" class="form-select" required>
                                        <option value="">Select Section...</option>
                                        <?php foreach($sections as $s): ?><option value="<?= $s['id'] ?>"><?= $s['section_name'] ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small fw-bold text-muted">Subject</label>
                                    <select name="subject_id" class="form-select" required>
                                        <option value="">Select Subject...</option>
                                        <?php foreach($my_subjects as $sub): ?><option value="<?= $sub['id'] ?>"><?= $sub['subject_name'] ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 mt-4">
                                    <button type="submit" name="single_enroll" class="btn btn-primary w-100 py-2">Enroll Student</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="studentProfileModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="profile-header-gradient">
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
                <img id="modalProfilePic" src="" class="profile-pic-large shadow-sm">
                <h4 class="fw-bold mb-1" id="modalStudentName">Student Name</h4>
                <div class="badge bg-white text-dark opacity-75" id="modalStudentId">ID-12345</div>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-6">
                        <div class="p-3 bg-light rounded text-center">
                            <small class="text-uppercase fw-bold text-muted d-block mb-1">Email</small>
                            <span class="fw-medium text-break" id="modalStudentEmail">-</span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-3 bg-light rounded text-center">
                            <small class="text-uppercase fw-bold text-muted d-block mb-1">Class</small>
                            <span class="fw-medium" id="modalStudentSection">-</span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-3 bg-light rounded text-center">
                            <small class="text-uppercase fw-bold text-muted d-block mb-1">Gender</small>
                            <span class="fw-medium" id="modalStudentGender">-</span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-3 bg-light rounded text-center">
                            <small class="text-uppercase fw-bold text-muted d-block mb-1">Status</small>
                            <span class="fw-medium" id="modalStudentStatus">-</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="transferModal" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h6 class="modal-title fw-bold">Transfer Section</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">Move <b id="transferName"></b> to:</p>
                <form method="POST">
                    <input type="hidden" name="enrollment_id" id="transferEnrollId">
                    <select name="new_section_id" id="transferSectionSelect" class="form-select mb-3">
                        <?php foreach($sections as $s): ?>
                            <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['section_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" name="transfer_section" class="btn btn-primary w-100 btn-sm">Update Section</button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="lateConfirmModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-body text-center p-4">
                <div class="text-danger mb-3"><i class="fas fa-exclamation-triangle fa-3x"></i></div>
                <h5 class="fw-bold text-danger">Late Enrollment</h5>
                <div class="alert alert-light border text-start my-3 small" id="lateConfirmMessage"></div>
                <form method="POST" id="lateConfirmForm">
                    <input type="hidden" name="confirm_late" value="1">
                    <div class="row g-2">
                        <div class="col-6"><button type="button" class="btn btn-light w-100" data-bs-dismiss="modal">Cancel</button></div>
                        <div class="col-6"><button type="submit" class="btn btn-danger w-100">Confirm & Enroll</button></div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<form id="unenrollmentForm" method="POST" style="display:none;">
    <input type="hidden" name="enrollment_id" id="hiddenEnrollmentId">
    <input type="hidden" name="remove_enrollment" value="1">
</form>

<form id="statusUpdateForm" method="POST" style="display:none;">
    <input type="hidden" name="enrollment_id" id="statusEnrollmentId">
    <input type="hidden" name="status" id="newStatus">
    <input type="hidden" name="update_status" value="1">
</form>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
    $(document).ready(function() {
        $('#single_student_select').select2({
            dropdownParent: $('#enrollmentModal'),
            placeholder: "Search student...",
            width: '100%'
        });

        $('#single_student_select').on('select2:select', function (e) {
            var sectionId = $(e.params.data.element).data('section-id');
            if(sectionId) { $('#target_section_select').val(sectionId); }
        });

        // Client-side live search (runs as user types)
        $('#liveSearchInput').on('keyup', function(e) {
            // Let the user hit enter to submit the server-side search
            if (e.key === 'Enter') return; 
            
            var val = $(this).val().toLowerCase();
            $('#enrollmentTableBody tr').filter(function() {
                $(this).toggle($(this).text().toLowerCase().indexOf(val) > -1)
            });
        });

        $('.view-profile-btn').click(function() {
            const data = $(this).data();
            $('#modalProfilePic').attr('src', data.photo || '<?php echo $default_avatar_path; ?>');
            $('#modalStudentName').text(data.name);
            $('#modalStudentId').text(data.id);
            $('#modalStudentEmail').text(data.email);
            $('#modalStudentGender').text(data.gender);
            $('#modalStudentSection').text(data.year + ' - ' + data.section);
            $('#modalStudentStatus').text(data.status);
            new bootstrap.Modal('#studentProfileModal').show();
        });

        $('#toggleStatsBtn').click(function() {
            $('#statsRow').slideToggle();
        });

        <?php if ($alert_type): ?>
            Swal.fire({ 
                icon: '<?= $alert_type ?>', 
                title: '<?= ucfirst($alert_type == 'danger' ? 'error' : $alert_type) ?>', 
                html: '<?= $alert_message ?>', 
                timer: 3000, 
                showConfirmButton: false, 
                toast: true, 
                position: 'top-end' 
            });
        <?php endif; ?>

        <?php if ($reopen_modal): ?>
            new bootstrap.Modal('#enrollmentModal').show();
        <?php endif; ?>

        <?php if ($trigger_late_modal && isset($late_payload)): ?>
            var payload = <?php echo json_encode($late_payload); ?>;
            $('#lateConfirmMessage').html(`<?php echo $late_message; ?>`);
            var form = $('#lateConfirmForm');
            $.each(payload, function(k, v) {
                if(k !== 'confirm_late') form.append($('<input>').attr({type:'hidden', name:k, value:v}));
            });
            if(payload.bulk_enroll) form.append($('<input>').attr({type:'hidden', name:'bulk_enroll', value:'1'}));
            if(payload.single_enroll) form.append($('<input>').attr({type:'hidden', name:'single_enroll', value:'1'}));
            new bootstrap.Modal('#lateConfirmModal').show();
        <?php endif; ?>
    });

    function openTransferModal(id, name, currentSection) {
        $('#transferEnrollId').val(id);
        $('#transferName').text(name);
        $('#transferSectionSelect').val(currentSection);
        new bootstrap.Modal('#transferModal').show();
    }

    function confirmUnenrollment(id) {
        Swal.fire({
            title: 'Delete Enrollment?',
            text: "This action is only allowed if the student has no attendance or grade records.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Yes, remove'
        }).then((result) => {
            if (result.isConfirmed) {
                $('#hiddenEnrollmentId').val(id);
                $('#unenrollmentForm').submit();
            }
        });
    }

    function updateStatus(id, status) {
        Swal.fire({
            title: 'Mark as ' + status + '?',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, update'
        }).then((result) => {
            if (result.isConfirmed) {
                $('#statusEnrollmentId').val(id);
                $('#newStatus').val(status);
                $('#statusUpdateForm').submit();
            }
        });
    }
</script>
</body>
</html>
<?php $conn->close(); ?>