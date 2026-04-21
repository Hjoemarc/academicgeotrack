<?php
// student_absences.php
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

// --- DATABASE CONNECTION ---
if (!file_exists('connection_db.php')) {
    die("FATAL ERROR: connection_db.php not found.");
}
require_once 'connection_db.php';

// --- AUDIT TRAIL HELPER FUNCTION ---
if (!function_exists('log_audit_action')) {
    function log_audit_action($conn, $user_id, $action, $details) {
        $ip_address = $_SERVER['REMOTE_ADDR'] ?? null;
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $stmt = $conn->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        if ($stmt) {
            $stmt->bind_param("issss", $user_id, $action, $details, $ip_address, $user_agent);
            $stmt->execute();
            $stmt->close();
        }
    }
}
// -----------------------------------

// --- INITIALIZE VARIABLES ---
$student_user_id = $_SESSION['user_id'];
$student_name = $_SESSION['full_name'] ?? 'Student';
$alert_type = "";
$alert_message = "";

// --- LOG PAGE VIEW ---
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $status_filter = $_GET['status_filter'] ?? 'All';
    if ($status_filter !== 'All') {
        log_audit_action($conn, $student_user_id, 'view_absences', "Viewed absence requests filtered by Status: '$status_filter'");
    } else {
        log_audit_action($conn, $student_user_id, 'view_absences', "Viewed their main Absence Requests page");
    }
}
// ---------------------

// --- FETCH STUDENT DETAILS ---
$stmt_student = $conn->prepare("SELECT s.id, s.year_id, s.section_id, u.profile_pic FROM students s JOIN users u ON s.user_id = u.id WHERE s.user_id = ?");
$stmt_student->bind_param("i", $student_user_id);
$stmt_student->execute();
$res_student = $stmt_student->get_result();
$student_info = $res_student->fetch_assoc();

if (!$student_info) {
    die("Student record not found. Please contact support.");
}

$current_student_id = $student_info['id'];
$student_year_id = $student_info['year_id'];
$student_section_id = $student_info['section_id'];
$profile_pic = $student_info['profile_pic'] ?: 'https://via.placeholder.com/150';
$stmt_student->close();

// --- STRICT SCHEDULE CHECK FUNCTION ---
function isClassScheduledOrOverridden($conn, $subject_id, $year_id, $section_id, $absence_date) {
    $day_of_week = date('l', strtotime($absence_date));
    
    // 1. CHECK OVERRIDES
    $stmt_override = $conn->prepare("SELECT COUNT(id) FROM schedule_overrides WHERE subject_id = ? AND override_date = ? AND section_id = ?");
    $stmt_override->bind_param("isi", $subject_id, $absence_date, $section_id);
    $stmt_override->execute();
    $stmt_override->bind_result($override_count);
    $stmt_override->fetch();
    $stmt_override->close();

    if ($override_count > 0) return true; 
    
    // 2. CHECK REGULAR SCHEDULE
    $stmt_schedule = $conn->prepare("SELECT COUNT(id) FROM schedules WHERE subject_id = ? AND year_id = ? AND section_id = ? AND day_of_week = ?");
    $stmt_schedule->bind_param("iiis", $subject_id, $year_id, $section_id, $day_of_week);
    $stmt_schedule->execute();
    $stmt_schedule->bind_result($schedule_count);
    $stmt_schedule->fetch();
    $stmt_schedule->close();

    if ($schedule_count == 0) return false;

    // 3. CHECK CANCELLATIONS
    $stmt_cancel = $conn->prepare("SELECT COUNT(id) FROM non_meeting_dates WHERE subject_id = ? AND non_meeting_date = ? AND non_meeting_start IS NULL");
    $stmt_cancel->bind_param("is", $subject_id, $absence_date);
    $stmt_cancel->execute();
    $stmt_cancel->bind_result($cancel_count);
    $stmt_cancel->fetch();
    $stmt_cancel->close();

    return ($cancel_count == 0);
}

// --- HELPER FUNCTION FOR ABSENCE SUBMISSION ---
function proceedWithAbsenceSubmission($conn, $student_id, $subject_id, $date, $type, $reason, &$alert_type, &$alert_message, $user_id, $subj_details) {
    $status = 'Pending';
    $stmt_insert = $conn->prepare("
        INSERT INTO absence_requests 
        (student_id, subject_id, absence_date, absence_type, reason, status) 
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt_insert->bind_param("iissss", $student_id, $subject_id, $date, $type, $reason, $status);
    
    if ($stmt_insert->execute()) {
        $req_id = $stmt_insert->insert_id;
        $alert_type = "success";
        $alert_message = "Absence request submitted successfully.";
        log_audit_action($conn, $user_id, 'file_absence_request', "Successfully filed '$type' absence request (ID: $req_id) for '$subj_details' on $date.");
    } else {
        $alert_type = "error";
        $alert_message = "Database error: " . $conn->error;
        log_audit_action($conn, $user_id, 'file_absence_error', "Database error while filing absence for '$subj_details': " . $conn->error);
    }
    $stmt_insert->close();
}

// --- FORM HANDLING ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // 1. FILE NEW REQUEST
    if (isset($_POST['file_request'])) {
        $subject_id = filter_input(INPUT_POST, 'subject_id', FILTER_VALIDATE_INT);
        $absence_date = $_POST['absence_date'];
        $absence_type = $_POST['absence_type'];
        $reason = trim($_POST['reason']);

        if (!$subject_id || !$absence_date || empty($reason) || empty($absence_type)) {
            $alert_type = "error";
            $alert_message = "All fields are required.";
            log_audit_action($conn, $student_user_id, 'file_absence_failed', "Failed to file absence: Missing required fields.");
        } else {
            // Fetch subject details for specific audit logging
            $subj_details = "Subject ID " . $subject_id;
            $s_stmt = $conn->prepare("SELECT subject_code, subject_name FROM subjects WHERE id = ?");
            if ($s_stmt) {
                $s_stmt->bind_param("i", $subject_id);
                $s_stmt->execute();
                $s_stmt->bind_result($s_code, $s_name);
                if ($s_stmt->fetch()) {
                    $subj_details = "$s_code - $s_name";
                }
                $s_stmt->close();
            }

            $formatted_date = date('Y-m-d', strtotime($absence_date));
            $day_name = date('l', strtotime($formatted_date));
            $today = date('Y-m-d');
            
            // NOTE: Future date check removed to allow planned absences.
            // We now rely on isClassScheduledOrOverridden to ensure the date is valid.

            // 1. Check if date is too far in the past (e.g., more than 30 days)
            if (strtotime($formatted_date) < strtotime('-30 days')) {
                $alert_type = "error";
                $alert_message = "You cannot file absences for dates more than 30 days in the past.";
                log_audit_action($conn, $student_user_id, 'file_absence_failed', "Failed to file absence for '$subj_details': Date $formatted_date is more than 30 days in the past.");
            }
            // 2. Check if class is scheduled (Checks Schedule Table or Overrides)
            elseif (!isClassScheduledOrOverridden($conn, $subject_id, $student_year_id, $student_section_id, $formatted_date)) {
                $alert_type = "error";
                $alert_message = "<strong>Cannot file absence:</strong> No regular class or make-up class was found for this subject on " . htmlspecialchars($formatted_date) . " ($day_name).";
                log_audit_action($conn, $student_user_id, 'file_absence_failed', "Failed to file absence for '$subj_details': No class scheduled on $formatted_date.");
            } 
            // 3. Check if student already has attendance record for this date/subject
            else {
                // Check for existing attendance record
                // UPDATED LOGIC: We exclude records where status is 'Absent'.
                // If the status is 'Absent', we allow them to file a request (falling through to the else block).
                $stmt_check_attendance = $conn->prepare("
                    SELECT id, status 
                    FROM attendance_records 
                    WHERE student_id = ? 
                    AND subject_id = ? 
                    AND attendance_date = ?
                    AND status != 'Absent'
                ");
                $stmt_check_attendance->bind_param("iis", $current_student_id, $subject_id, $formatted_date);
                $stmt_check_attendance->execute();
                $stmt_check_attendance->store_result();
                
                if ($stmt_check_attendance->num_rows > 0) {
                    $stmt_check_attendance->bind_result($attendance_id, $attendance_status);
                    $stmt_check_attendance->fetch();
                    $stmt_check_attendance->close();
                    
                    $alert_type = "error";
                    $alert_message = "Cannot file absence: You already have an attendance record for this subject on " . htmlspecialchars($formatted_date) . " (Status: " . htmlspecialchars($attendance_status) . ").";
                    log_audit_action($conn, $student_user_id, 'file_absence_failed', "Failed to file absence for '$subj_details': Already has attendance record (Status: $attendance_status) on $formatted_date.");
                } 
                // 4. Check for existing absence request
                else {
                    $stmt_check_request = $conn->prepare("
                        SELECT id, status 
                        FROM absence_requests 
                        WHERE student_id = ? 
                        AND subject_id = ? 
                        AND absence_date = ?
                    ");
                    $stmt_check_request->bind_param("iis", $current_student_id, $subject_id, $formatted_date);
                    $stmt_check_request->execute();
                    $stmt_check_request->store_result();
                    
                    if ($stmt_check_request->num_rows > 0) {
                        $stmt_check_request->bind_result($request_id, $request_status);
                        $stmt_check_request->fetch();
                        $stmt_check_request->close();
                        
                        $alert_type = "error";
                        if ($request_status === 'Approved') {
                            $alert_message = "Your absence request for this date has already been approved.";
                        } elseif ($request_status === 'Rejected') {
                            $alert_message = "Your absence request for this date was rejected. You cannot submit another request for the same date.";
                        } else {
                            $alert_message = "You have a pending absence request for this subject on this date.";
                        }
                        log_audit_action($conn, $student_user_id, 'file_absence_failed', "Failed to file absence for '$subj_details': Existing request found (Status: $request_status) for $formatted_date.");
                    } 
                    // 5. Check if reason is too short
                    elseif (strlen($reason) < 10) {
                        $alert_type = "error";
                        $alert_message = "Please provide a more detailed reason (minimum 10 characters).";
                        log_audit_action($conn, $student_user_id, 'file_absence_failed', "Failed to file absence for '$subj_details': Reason provided was too short.");
                    }
                    // 6. Check if subject is still active and student is enrolled
                    else {
                        $stmt_check_enrollment = $conn->prepare("
                            SELECT e.id 
                            FROM enrollments e
                            JOIN subjects s ON e.subject_id = s.id
                            WHERE e.student_id = ? 
                            AND e.subject_id = ? 
                            AND e.status = 'Enrolled'
                            AND s.status = 'active'
                        ");
                        $stmt_check_enrollment->bind_param("ii", $current_student_id, $subject_id);
                        $stmt_check_enrollment->execute();
                        $stmt_check_enrollment->store_result();
                        
                        if ($stmt_check_enrollment->num_rows == 0) {
                            $stmt_check_enrollment->close();
                            $alert_type = "error";
                            $alert_message = "You are not currently enrolled in this subject or the subject is inactive.";
                            log_audit_action($conn, $student_user_id, 'file_absence_failed', "Failed to file absence for '$subj_details': Not enrolled or subject inactive.");
                        } 
                        // 7. Check if it's a weekend (optional, but good for validation)
                        elseif (in_array(date('N', strtotime($formatted_date)), [6, 7])) {
                            // Check if there's actually a schedule override for weekend classes
                            $stmt_check_weekend = $conn->prepare("
                                SELECT COUNT(id) 
                                FROM schedule_overrides 
                                WHERE subject_id = ? 
                                AND section_id = ? 
                                AND override_date = ?
                            ");
                            $stmt_check_weekend->bind_param("iis", $subject_id, $student_section_id, $formatted_date);
                            $stmt_check_weekend->execute();
                            $stmt_check_weekend->bind_result($weekend_override_count);
                            $stmt_check_weekend->fetch();
                            $stmt_check_weekend->close();
                            
                            if ($weekend_override_count == 0) {
                                $alert_type = "error";
                                $alert_message = "Absence requests for weekends require special schedule overrides. Please check with your instructor.";
                                log_audit_action($conn, $student_user_id, 'file_absence_failed', "Failed to file absence for '$subj_details': Weekend date $formatted_date requires a schedule override.");
                            } else {
                                // Weekend override exists, proceed with submission
                                proceedWithAbsenceSubmission($conn, $current_student_id, $subject_id, $formatted_date, $absence_type, $reason, $alert_type, $alert_message, $student_user_id, $subj_details);
                            }
                        } 
                        // All validations passed - proceed with submission
                        else {
                            proceedWithAbsenceSubmission($conn, $current_student_id, $subject_id, $formatted_date, $absence_type, $reason, $alert_type, $alert_message, $student_user_id, $subj_details);
                        }
                        if (isset($stmt_check_enrollment)) $stmt_check_enrollment->close();
                    }
                }
            }
        }
    }

    // 2. CANCEL REQUEST
    if (isset($_POST['cancel_request'])) {
        $req_id = $_POST['request_id'];
        
        // Fetch specific info about the request before deleting it for the audit log
        $req_info = "Request ID $req_id";
        $info_stmt = $conn->prepare("SELECT a.absence_date, s.subject_code, s.subject_name FROM absence_requests a JOIN subjects s ON a.subject_id = s.id WHERE a.id = ?");
        if ($info_stmt) {
            $info_stmt->bind_param("i", $req_id);
            $info_stmt->execute();
            $info_stmt->bind_result($a_date, $s_code, $s_name);
            if ($info_stmt->fetch()) {
                $req_info = "absence on $a_date for '$s_code - $s_name' (Request ID: $req_id)";
            }
            $info_stmt->close();
        }

        $stmt_cancel = $conn->prepare("DELETE FROM absence_requests WHERE id = ? AND student_id = ? AND status = 'Pending'");
        $stmt_cancel->bind_param("ii", $req_id, $current_student_id);
        
        if ($stmt_cancel->execute()) {
            if ($stmt_cancel->affected_rows > 0) {
                $alert_type = "success";
                $alert_message = "Request cancelled successfully.";
                log_audit_action($conn, $student_user_id, 'cancel_absence_request', "Successfully cancelled $req_info.");
            } else {
                $alert_type = "error";
                $alert_message = "Could not cancel. The request may have already been processed.";
                log_audit_action($conn, $student_user_id, 'cancel_absence_failed', "Failed to cancel $req_info: Request may have already been processed or not found.");
            }
        } else {
            $alert_type = "error";
            $alert_message = "Database error during cancellation.";
            log_audit_action($conn, $student_user_id, 'cancel_absence_error', "Database error while trying to cancel $req_info: " . $conn->error);
        }
        $stmt_cancel->close();
    }
}

// --- FETCH DATA ---
$stmt_subs = $conn->prepare("
    SELECT s.id, s.subject_name, s.subject_code 
    FROM subjects s 
    JOIN enrollments e ON s.id = e.subject_id 
    WHERE e.student_id = ? 
    AND e.status = 'Enrolled' 
    AND s.status = 'active'
");
$stmt_subs->bind_param("i", $current_student_id);
$stmt_subs->execute();
$res_subs = $stmt_subs->get_result();
$subjects = [];
while ($row = $res_subs->fetch_assoc()) {
    $subjects[] = $row;
}
$stmt_subs->close();

$status_filter = $_GET['status_filter'] ?? 'All';

$sql = "
    SELECT ar.*, s.subject_name, s.subject_code 
    FROM absence_requests ar 
    JOIN subjects s ON ar.subject_id = s.id 
    WHERE ar.student_id = ?
";
$params_types = "i";
$params_values = [$current_student_id];

if ($status_filter !== 'All') {
    $sql .= " AND ar.status = ?";
    $params_types .= "s";
    $params_values[] = $status_filter;
}

$sql .= " ORDER BY ar.absence_date DESC";

$stmt_hist = $conn->prepare($sql);
$stmt_hist->bind_param($params_types, ...$params_values);
$stmt_hist->execute();
$res_hist = $stmt_hist->get_result();
$requests = [];
while ($row = $res_hist->fetch_assoc()) {
    $requests[] = $row;
}
$stmt_hist->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Absences - Student Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root {
            --primary-color: #4f46e5;
            --primary-hover: #4338ca;
            --secondary-bg: #f8fafc;
            --text-main: #1e293b;
            --text-light: #64748b;
            --card-border: #e2e8f0;
        }

        body { background-color: #f1f5f9; font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); overflow-x: hidden; }

        /* --- LAYOUT WRAPPER (MATCHING STUDENT_SCHEDULE) --- */
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        
        /* Sidebar styling override for mobile matching schedule page */
        @media (max-width: 991.98px) { 
            #page-content-wrapper { margin-left: 0; }
             /* The sidebar is handled by student_sidebar.php, but we ensure the 'active' class works */
        }

        /* --- NAVBAR STYLING --- */
        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .search-wrapper { position: relative; width: 100%; max-width: 320px; }
        .search-input {
            width: 100%; padding: 10px 15px 10px 42px; border-radius: 50px; border: 1px solid #e2e8f0;
            background: #f8fafc; font-size: 0.95rem; transition: all 0.2s;
        }
        .search-input:focus { background: white; border-color: var(--primary-color); outline: none; box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 0.9rem; pointer-events: none; }
        
        .filter-select {
            border-radius: 8px; border: 1px solid #e2e8f0; padding: 8px 30px 8px 12px;
            font-size: 0.9rem; font-weight: 600; color: var(--text-main); cursor: pointer;
            background-color: white; box-shadow: 0 1px 2px rgba(0,0,0,0.02);
        }
        .filter-select:focus { border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        
        /* Mobile specific adjustments for search/filter in body */
        .mobile-tools { display: none; }
        @media (max-width: 991.98px) {
            .mobile-tools { display: block; margin-top: 1rem; }
            .desktop-tools { display: none !important; }
        }

        /* --- CARD DESIGN --- */
        .clean-card {
            background: white; border: 1px solid var(--card-border); border-radius: 16px;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            height: 100%; display: flex; flex-direction: column; overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
            position: relative;
        }
        .clean-card:hover { transform: translateY(-4px); box-shadow: 0 10px 20px -5px rgba(0,0,0,0.08); border-color: #cbd5e1; }
        
        .card-body { padding: 1.5rem; flex-grow: 1; }
        
        .card-top-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
        .request-date { 
            font-size: 0.85rem; font-weight: 700; color: var(--text-main);
            display: flex; align-items: center; gap: 6px;
        }
        
        .subject-title { font-size: 1.1rem; font-weight: 800; color: var(--text-main); margin-bottom: 2px; line-height: 1.3; }
        .subject-code { font-size: 0.85rem; font-weight: 600; color: var(--text-light); display: block; margin-bottom: 8px; }

        .request-type { font-size: 0.75rem; color: var(--primary-color); font-weight: 700; text-transform: uppercase; margin-bottom: 12px; display: block; letter-spacing: 0.5px; }
        
        .reason-text { 
            font-size: 0.875rem; color: #64748b; line-height: 1.5; 
            background: #f8fafc; padding: 10px; border-radius: 8px; border: 1px dashed #e2e8f0;
            margin-bottom: 10px;
            display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden;
        }
        
        .admin-notes {
            font-size: 0.75rem; color: #ef4444; background: #fef2f2; padding: 8px; border-radius: 6px;
            margin-top: auto; border: 1px solid #fee2e2;
        }

        .card-actions {
            margin-top: auto; padding: 1rem 1.5rem; border-top: 1px solid #f1f5f9;
            display: flex; justify-content: flex-end; gap: 8px; background: #ffffff;
        }
        
        .btn-card-action {
            font-size: 0.8rem; font-weight: 700; padding: 6px 14px; border-radius: 6px;
            border: none; transition: all 0.2s;
        }
        .btn-view { background: #eef2ff; color: var(--primary-color); }
        .btn-view:hover { background: #e0e7ff; }
        .btn-cancel { background: #fef2f2; color: #ef4444; }
        .btn-cancel:hover { background: #fee2e2; }

        /* --- MODAL STYLING --- */
        .modal-content { border: none; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); overflow: hidden; }
        
        .modal-header-modern {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            padding: 2.5rem 2rem 2rem; border: none; position: relative; color: white;
        }
        .modal-header-modern h5 { font-weight: 800; font-size: 1.75rem; position: relative; z-index: 2; margin: 0; }
        .modal-header-modern p { opacity: 0.85; font-size: 0.95rem; margin: 5px 0 0; position: relative; z-index: 2; }
        .modal-header-modern::after {
            content: '\f274'; font-family: "Font Awesome 6 Free"; font-weight: 900;
            position: absolute; right: -20px; bottom: -40px; font-size: 140px;
            opacity: 0.12; transform: rotate(-15deg); pointer-events: none; z-index: 1;
        }
        .btn-close-white { opacity: 0.8; z-index: 3; }

        .modal-body { padding: 2rem; background: #fff; }

        .input-group { border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; transition: all 0.2s; }
        .input-group:focus-within { border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }
        .input-group-text { background: #f8fafc; border: none; border-right: 1px solid #e2e8f0; color: #64748b; font-size: 1rem; width: 45px; justify-content: center; }
        .form-control, .form-select { border: none; padding: 0.75rem 1rem; font-size: 0.95rem; background: white; }
        .form-control:focus, .form-select:focus { box-shadow: none; }
        .form-label { font-size: 0.75rem; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px; margin-bottom: 6px; display: block; }
        
        textarea.form-control { border: 1px solid #e2e8f0 !important; border-radius: 10px !important; }
        textarea.form-control:focus { border-color: var(--primary-color) !important; }

        .btn-modal-action { width: 100%; padding: 12px; border-radius: 50px; font-weight: 700; font-size: 1rem; box-shadow: 0 4px 10px rgba(79, 70, 229, 0.2); transition: transform 0.2s; background: var(--primary-color); border:none; color: white; }
        .btn-modal-action:hover { transform: translateY(-2px); background: var(--primary-hover); }

        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
        .empty-icon { font-size: 4rem; margin-bottom: 1rem; opacity: 0.5; color: #cbd5e1; }
        
        /* Updated Avatar Circle Style */
        .avatar-circle { 
            width: 48px; 
            height: 48px; 
            background: var(--primary-color); 
            color: white; 
            border-radius: 50%; 
            display: flex; 
            align-items: center; 
            justify-content: center; 
            font-weight: 700; 
            font-size: 1rem;
            overflow: hidden;
            border: 2px solid #fff;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            flex-shrink: 0;
        }
        .avatar-circle img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        /* --- COMPACT MOBILE MODAL --- */
        @media (max-width: 576px) {
            .modal-dialog { margin: 0.5rem; }
            .modal-content { border-radius: 16px; }
            .modal-header-modern { padding: 1.5rem 1.5rem 1rem; }
            .modal-header-modern h5 { font-size: 1.4rem; }
            .modal-header-modern p { font-size: 0.85rem; }
            .modal-body { padding: 1.25rem; }
            .row.g-3 { --bs-gutter-y: 0.75rem; --bs-gutter-x: 0.75rem; }
            .form-label { margin-bottom: 3px; }
            .input-group-text { width: 38px; font-size: 0.9rem; }
            .form-control, .form-select { padding: 0.6rem 0.8rem; font-size: 0.9rem; }
            .btn-modal-action { padding: 10px; font-size: 0.95rem; }
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm" id="open-sidebar-mobile">
                    <i class="fas fa-bars"></i>
                </button>
                
                <div class="d-lg-none">
                    <h5 class="m-0 fw-bold text-dark">Absence Summary</h5>
                    <small class="text-muted">Student grade summary</small> 
                </div>

                <div class="desktop-tools d-flex align-items-center gap-3 ms-3">
                    <form method="GET" class="d-flex">
                        <select name="status_filter" class="form-select filter-select shadow-sm" onchange="this.form.submit()" style="min-width: 140px;">
                            <option value="All" <?php echo $status_filter == 'All' ? 'selected' : ''; ?>>All Requests</option>
                            <option value="Pending" <?php echo $status_filter == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                            <option value="Approved" <?php echo $status_filter == 'Approved' ? 'selected' : ''; ?>>Approved</option>
                            <option value="Rejected" <?php echo $status_filter == 'Rejected' ? 'selected' : ''; ?>>Rejected</option>
                        </select>
                    </form>

                    <div class="search-wrapper">
                        <i class="fas fa-search search-icon"></i>
                        <input type="text" id="searchInput" class="search-input" placeholder="Search requests...">
                    </div>
                </div>

                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($student_name); ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Student</div>
                    </div>
                    <div class="avatar-circle shadow-sm">
                        <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile Picture">
                    </div>
                </div>
            </div>
            
            <div class="w-100 mobile-tools">
                <div class="row g-2">
                    <div class="col-8">
                        <div class="search-wrapper w-100">
                            <i class="fas fa-search search-icon"></i>
                            <input type="text" id="mobileSearchInput" class="search-input" placeholder="Search requests...">
                        </div>
                    </div>
                    <div class="col-4">
                        <form method="GET" class="h-100">
                            <select name="status_filter" class="form-select filter-select h-100 shadow-sm ps-2 pe-1" onchange="this.form.submit()" style="font-size: 0.85rem;">
                                <option value="All" <?php echo $status_filter == 'All' ? 'selected' : ''; ?>>All</option>
                                <option value="Pending" <?php echo $status_filter == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                                <option value="Approved" <?php echo $status_filter == 'Approved' ? 'selected' : ''; ?>>Approved</option>
                                <option value="Rejected" <?php echo $status_filter == 'Rejected' ? 'selected' : ''; ?>>Rejected</option>
                            </select>
                        </form>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            <div class="d-flex justify-content-between align-items-end mb-4">
                <div class="d-none d-lg-block">
                    <h2 class="fw-bold text-dark m-0">Absence Requests</h2>
                    <p class="text-muted small m-0">Track and manage your filed absences</p>
                </div>
                <div class="d-lg-none"></div>

                <button class="btn btn-primary px-4 py-2 rounded-pill fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#fileRequestModal">
                    <i class="fas fa-plus me-2"></i> File Request
                </button>
            </div>

            <?php if (count($requests) == 0): ?>
            <div class="empty-state">
                <i class="fas fa-calendar-check empty-icon"></i>
                <h5 class="fw-bold">No records found</h5>
                <p class="small">You haven't filed any absence requests for this category.</p>
            </div>
            <?php endif; ?>

            <div id="requestsGrid" class="row g-4">
                <?php foreach ($requests as $req): 
                    $badgeColor = match($req['status']) {
                        'Approved' => 'success',
                        'Rejected' => 'danger',
                        default => 'warning'
                    };
                    $displayType = strpos($req['absence_type'], 'Excused') !== false ? 'Excused Absence' : 'Missed Filing';
                ?>
                <div class="col-md-6 col-lg-4 col-xl-3 request-item">
                    <div class="clean-card">
                        <div class="card-body">
                            <div class="card-top-row">
                                <span class="request-date">
                                    <i class="far fa-calendar"></i> <?php echo date('M j, Y', strtotime($req['absence_date'])); ?>
                                </span>
                                <span class="badge bg-<?php echo $badgeColor; ?> bg-opacity-10 text-<?php echo $badgeColor; ?> rounded-pill px-2 py-1 border border-<?php echo $badgeColor; ?> border-opacity-10" style="font-size:0.65rem; font-weight:700;">
                                    <?php echo htmlspecialchars($req['status']); ?>
                                </span>
                            </div>

                            <h4 class="subject-title text-truncate" title="<?php echo htmlspecialchars($req['subject_name']); ?>">
                                <?php echo htmlspecialchars($req['subject_name']); ?>
                            </h4>
                            <span class="subject-code"><?php echo htmlspecialchars($req['subject_code']); ?></span>
                            
                            <span class="request-type"><?php echo htmlspecialchars($displayType); ?></span>
                            
                            <div class="reason-text">
                                "<?php echo htmlspecialchars($req['reason']); ?>"
                            </div>

                            <?php if(!empty($req['admin_notes'])): ?>
                                <div class="admin-notes">
                                    <i class="fas fa-exclamation-circle me-1"></i> <strong>Admin:</strong> <?php echo htmlspecialchars($req['admin_notes']); ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="card-actions">
                            <button class="btn-card-action btn-view" onclick='viewDetails(<?php echo json_encode($req); ?>)'>
                                Details
                            </button>
                            <?php if ($req['status'] === 'Pending'): ?>
                                <button class="btn-card-action btn-cancel" onclick="confirmCancel(<?php echo $req['id']; ?>)">
                                    Cancel
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<form id="cancelForm" method="POST" style="display:none;">
    <input type="hidden" name="cancel_request" value="1">
    <input type="hidden" name="request_id" id="cancel_request_id">
</form>

<div class="modal fade" id="fileRequestModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <h5 class="modal-title">File Absence</h5>
                <p>Submit a reason for missing class or filing late.</p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <form action="" method="POST" id="absenceForm">
                <div class="modal-body">
                    <?php if (empty($subjects)): ?>
                        <div class="alert alert-warning">
                            You are not currently enrolled in any subjects.
                        </div>
                    <?php else: ?>
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label">Subject</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-book"></i></span>
                                    <select name="subject_id" class="form-select" required>
                                        <option value="">-- Select Subject --</option>
                                        <?php foreach ($subjects as $s): ?>
                                            <option value="<?php echo $s['id']; ?>">
                                                <?php echo htmlspecialchars($s['subject_code'] . ' - ' . $s['subject_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-6">
                                <label class="form-label">Date</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="far fa-calendar-alt"></i></span>
                                    <input type="date" name="absence_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                                </div>
                            </div>
                            <div class="col-6">
                                <label class="form-label">Type</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-tag"></i></span>
                                    <select name="absence_type" class="form-select" required>
                                        <option value="Excused Absence (Planned/Illness)">Excused</option>
                                        <option value="Missed Filing (Late/Forgotten)">Missed Filing</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Reason <span class="text-muted small">(minimum 10 characters)</span></label>
                                <textarea name="reason" class="form-control" rows="4" placeholder="Please provide a detailed explanation..." required minlength="10"></textarea>
                                <div class="form-text text-end">
                                    <span id="charCount">0</span> / minimum 10 characters
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <?php if (!empty($subjects)): ?>
                        <button type="submit" name="file_request" class="btn btn-primary btn-modal-action">Submit Request</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="viewDetailsModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern" style="background: linear-gradient(135deg, #0ea5e9 0%, #2563eb 100%);">
                <h5 class="modal-title">Request Details</h5>
                <p class="m-0" id="view_date"></p>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Subject</label>
                    <p id="view_subject" class="fw-bold text-dark fs-5 mb-0"></p>
                    <span id="view_subject_code" class="text-muted small"></span>
                </div>
                <div class="row mb-3">
                    <div class="col-6">
                         <label class="form-label">Type</label>
                         <div id="view_type" class="badge bg-light text-dark border p-2 d-block fw-normal"></div>
                    </div>
                    <div class="col-6">
                         <label class="form-label">Status</label>
                         <div id="view_status" class="badge bg-warning text-dark p-2 d-block"></div>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Your Reason</label>
                    <div class="p-3 bg-light rounded border" id="view_reason" style="font-size: 0.9rem; color: #334155;"></div>
                </div>
                <div class="mb-3" id="admin_notes_container" style="display:none;">
                    <label class="form-label text-danger">Instructor/Admin Notes</label>
                    <div class="p-3 bg-danger bg-opacity-10 border border-danger rounded text-danger" id="view_admin_notes" style="font-size: 0.9rem;"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
    // MOBILE SIDEBAR TOGGLE LOGIC (Matches student_schedule.php)
    const toggle = document.getElementById("open-sidebar-mobile");
    if(toggle) {
        toggle.onclick = (e) => {
            e.stopPropagation();
            const sidebar = document.getElementById("sidebar-wrapper");
            if(sidebar) sidebar.classList.add("active");
        };
    }

    // Search Filtering
    const searchInput = document.getElementById('searchInput');
    const mobileSearchInput = document.getElementById('mobileSearchInput');
    
    function filterItems(e) {
        let filter = e.target.value.toLowerCase();
        document.querySelectorAll('.request-item').forEach(item => {
            let text = item.textContent.toLowerCase();
            item.style.display = text.includes(filter) ? '' : 'none';
        });
    }
    if(searchInput) searchInput.addEventListener('keyup', filterItems);
    if(mobileSearchInput) mobileSearchInput.addEventListener('keyup', filterItems);

    // SweetAlert Handling
    <?php if ($alert_type == 'success'): ?>
        Swal.fire({ icon: 'success', title: 'Success', text: '<?php echo $alert_message; ?>', toast: true, position: 'top-end', showConfirmButton: false, timer: 3000 });
    <?php elseif ($alert_type == 'error'): ?>
        Swal.fire({ icon: 'error', title: 'Error', html: '<?php echo $alert_message; ?>' });
    <?php endif; ?>

    // Cancel Confirmation
    function confirmCancel(id) {
        Swal.fire({
            title: 'Cancel Request?', text: "This action cannot be undone.", icon: 'warning',
            showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Yes, Cancel'
        }).then((result) => {
            if (result.isConfirmed) { document.getElementById('cancel_request_id').value = id; document.getElementById('cancelForm').submit(); }
        });
    }

    // View Details Modal
    function viewDetails(data) {
        document.getElementById('view_date').textContent = new Date(data.absence_date).toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });
        document.getElementById('view_subject').textContent = data.subject_name;
        document.getElementById('view_subject_code').textContent = data.subject_code;
        document.getElementById('view_type').textContent = data.absence_type;
        document.getElementById('view_reason').textContent = data.reason;
        
        // Status Badge Logic
        const statusEl = document.getElementById('view_status');
        statusEl.textContent = data.status;
        statusEl.className = 'badge p-2 d-block ' + 
            (data.status === 'Approved' ? 'bg-success' : (data.status === 'Rejected' ? 'bg-danger' : 'bg-warning text-dark'));

        // Admin Notes
        const notesContainer = document.getElementById('admin_notes_container');
        if (data.admin_notes) {
            document.getElementById('view_admin_notes').textContent = data.admin_notes;
            notesContainer.style.display = 'block';
        } else {
            notesContainer.style.display = 'none';
        }

        new bootstrap.Modal(document.getElementById('viewDetailsModal')).show();
    }

    // Character count for reason textarea
    const reasonTextarea = document.querySelector('textarea[name="reason"]');
    const charCount = document.getElementById('charCount');
    
    if (reasonTextarea && charCount) {
        reasonTextarea.addEventListener('input', function() {
            charCount.textContent = this.value.length;
            if (this.value.length < 10) {
                charCount.classList.remove('text-success');
                charCount.classList.add('text-danger');
            } else {
                charCount.classList.remove('text-danger');
                charCount.classList.add('text-success');
            }
        });
        
        // Initialize count
        charCount.textContent = reasonTextarea.value.length;
        if (reasonTextarea.value.length < 10) {
            charCount.classList.add('text-danger');
        } else {
            charCount.classList.add('text-success');
        }
    }

    // Client-side form validation
    const absenceForm = document.getElementById('absenceForm');
    if (absenceForm) {
        absenceForm.addEventListener('submit', function(e) {
            const reasonField = document.querySelector('textarea[name="reason"]');
            const dateField = document.querySelector('input[name="absence_date"]');
            
            // Check reason length
            if (reasonField && reasonField.value.trim().length < 10) {
                e.preventDefault();
                Swal.fire({
                    icon: 'error',
                    title: 'Invalid Reason',
                    text: 'Please provide a more detailed reason (minimum 10 characters).'
                });
                return;
            }
            
            // Check date is not in future - REMOVED
            if (dateField) {
                const selectedDate = new Date(dateField.value);
                const today = new Date();
                today.setHours(0, 0, 0, 0);
                
                /* REMOVED FUTURE DATE CHECK HERE 
                   Logic is now handled by server side schedule check
                */
                
                // Check if date is more than 30 days in the past
                const thirtyDaysAgo = new Date();
                thirtyDaysAgo.setDate(today.getDate() - 30);
                
                if (selectedDate < thirtyDaysAgo) {
                    e.preventDefault();
                    Swal.fire({
                        icon: 'error',
                        title: 'Invalid Date',
                        text: 'You cannot file absences for dates more than 30 days in the past.'
                    });
                    return;
                }
            }
            
            // Check subject is selected
            const subjectField = document.querySelector('select[name="subject_id"]');
            if (subjectField && !subjectField.value) {
                e.preventDefault();
                Swal.fire({
                    icon: 'error',
                    title: 'Subject Required',
                    text: 'Please select a subject.'
                });
                return;
            }
        });
    }
</script>
</body>
</html>