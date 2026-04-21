<?php
// file_attendance.php
session_start();
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once 'connection_db.php'; 

date_default_timezone_set('Asia/Manila'); 

if ($conn && $conn->ping()) {
    $conn->query("SET time_zone = '+08:00'");
}

$user_id = $_SESSION['user_id'] ?? 0;
$student_id = 0;
$student_section_id = 0; 
$student_full_name = $_SESSION['full_name'] ?? 'Student';
$message = "";
$message_type = ""; 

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

// --- LOG PAGE VIEW ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $user_id) {
    log_audit_action($conn, $user_id, 'view_file_attendance', "Viewed their File Attendance page");
}
// ---------------------

// --- FETCH FACIAL RECOGNITION SETTING ---
$facial_recognition_enabled = 1; // Default ON
$setting_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'facial_recognition_enabled'");
if ($setting_stmt) {
    $setting_stmt->execute();
    $setting_res = $setting_stmt->get_result();
    if ($setting_row = $setting_res->fetch_assoc()) {
        $facial_recognition_enabled = (int)$setting_row['setting_value'];
    }
    $setting_stmt->close();
}
// ----------------------------------------

// --- DEFAULT WINDOW CONSTANTS ---
const DEFAULT_EARLY_MIN = 10; 
const DEFAULT_LATE_START_MIN = 15;
const DEFAULT_ABSENT_MIN = 60; 

// --- HELPER: HAVERSINE DISTANCE FORMULA (Meters) ---
function getDistance($lat1, $lon1, $lat2, $lon2) {
    $lat1 = floatval($lat1);
    $lon1 = floatval($lon1);
    $lat2 = floatval($lat2);
    $lon2 = floatval($lon2);

    $earth_radius = 6371000; // Meters
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat/2) * sin($dLat/2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon/2) * sin($dLon/2);
    $c = 2 * atan2(sqrt($a), sqrt(1-$a));
    return $earth_radius * $c;
}

// --- HELPER: FORMAT MINUTES TO HR/MIN ---
function formatWaitTime($minutes) {
    $hours = floor($minutes / 60);
    $mins = $minutes % 60;
    
    if ($hours > 0) {
        return $hours . " hr " . ($mins > 0 ? $mins . " mins" : "");
    }
    return $mins . " mins";
}

// --- AUTO-MARK ABSENT FUNCTION ---
function autoMarkAbsentForMissedClasses($conn, $student_id, $student_section_id) {
    $query = "
        SELECT e.subject_id, e.enrollment_date, sub.subject_name
        FROM enrollments e
        JOIN subjects sub ON e.subject_id = sub.id
        WHERE e.student_id = ? 
        AND e.status = 'Enrolled'
        AND e.section_id = ?
    ";
    $stmt = $conn->prepare($query);
    $stmt->bind_param("ii", $student_id, $student_section_id);
    $stmt->execute();
    $enrollments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    
    $today = new DateTime('now', new DateTimeZone('Asia/Manila'));
    $today_str = $today->format('Y-m-d');

    foreach ($enrollments as $enrollment) {
        $subject_id = $enrollment['subject_id'];
        $start_date = new DateTime($enrollment['enrollment_date'], new DateTimeZone('Asia/Manila'));
        
        $period = new DatePeriod(
            $start_date,
            new DateInterval('P1D'),
            $today 
        );

        foreach ($period as $date) {
            $check_date_str = $date->format('Y-m-d');
            $check_day_name = $date->format('l');

            if ($check_date_str >= $today_str) continue;

            $true_start_time = null;
            $should_mark = false;

            $ov_stmt = $conn->prepare("SELECT start_time, end_time FROM schedule_overrides WHERE subject_id = ? AND section_id = ? AND override_date = ?");
            $ov_stmt->bind_param("iis", $subject_id, $student_section_id, $check_date_str);
            $ov_stmt->execute();
            $ov_res = $ov_stmt->get_result();

            if ($ov_row = $ov_res->fetch_assoc()) {
                if (!($ov_row['start_time'] == '00:00:00' && $ov_row['end_time'] == '00:00:00')) {
                    $true_start_time = $ov_row['start_time'];
                    $should_mark = true;
                }
            } else {
                // ADDED START AND END DATE CHECKS HERE
                $sch_stmt = $conn->prepare("
                    SELECT start_time FROM schedules 
                    WHERE subject_id = ? 
                    AND section_id = ? 
                    AND day_of_week = ?
                    AND (start_date IS NULL OR start_date <= ?)
                    AND (end_date IS NULL OR end_date >= ?)
                ");
                $sch_stmt->bind_param("iisss", $subject_id, $student_section_id, $check_day_name, $check_date_str, $check_date_str);
                $sch_stmt->execute();
                $sch_res = $sch_stmt->get_result();

                if ($sch_row = $sch_res->fetch_assoc()) {
                    $true_start_time = $sch_row['start_time'];
                    $should_mark = true;
                }
            }

            if ($should_mark) {
                $chk_stmt = $conn->prepare("SELECT id FROM attendance_records WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
                $chk_stmt->bind_param("iis", $student_id, $subject_id, $check_date_str);
                $chk_stmt->execute();
                
                if ($chk_stmt->get_result()->num_rows == 0) {
                    $insert_stmt = $conn->prepare("
                        INSERT INTO attendance_records 
                        (student_id, subject_id, attendance_date, status, recorded_at, section_id) 
                        VALUES (?, ?, ?, 'Absent', NOW(), ?)
                    ");
                    $insert_stmt->bind_param("iisi", $student_id, $subject_id, $check_date_str, $student_section_id);
                    $insert_stmt->execute();
                }
            }
        }
    }
}

// 1. GET STUDENT ID & SESSION SECURITY CHECK
if ($user_id) {
    $stmt = $conn->prepare("SELECT s.id, s.section_id, s.active_session_id, u.profile_pic FROM students s JOIN users u ON s.user_id = u.id WHERE s.user_id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $res = $stmt->get_result();
    
    if ($row = $res->fetch_assoc()) {
        $student_id = $row['id'];
        $student_section_id = $row['section_id']; 
        $db_session = $row['active_session_id'];
        $profile_pic = $row['profile_pic'] ?: 'https://via.placeholder.com/150'; 
        $current_session = session_id();

        if ($db_session === NULL || $db_session !== $current_session) {
            session_unset();
            session_destroy();
            header("Location: login.php?error=session_expired");
            exit;
        }
        
        autoMarkAbsentForMissedClasses($conn, $student_id, $student_section_id);
        
    } else {
        session_destroy();
        header("Location: login.php");
        exit;
    }
} else {
    header("Location: login.php");
    exit;
}

$enrollment_check = $conn->prepare("SELECT COUNT(*) as active_count FROM enrollments WHERE student_id = ? AND status = 'Enrolled'");
$enrollment_check->bind_param("i", $student_id);
$enrollment_check->execute();
$enrollment_result = $enrollment_check->get_result();
$enrollment_row = $enrollment_result->fetch_assoc();

if ($enrollment_row['active_count'] == 0) {
    $message = "You cannot file attendance because your enrollment status is not active (either dropped or completed).";
    $message_type = "danger";
    $disable_attendance = true;
} else {
    $disable_attendance = false;
}

function getAttendanceRules($conn, $subject_id) {
    $rules = [
        'early_min_before' => DEFAULT_EARLY_MIN,
        'late_start_min_after' => DEFAULT_LATE_START_MIN,
        'absent_min_after' => DEFAULT_ABSENT_MIN,
    ];

    if ($subject_id > 0) {
        $sql = "SELECT early_min_before, late_start_min_after, absent_min_after 
                FROM attendance_windows 
                WHERE subject_id = ? AND is_active = 1";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param("i", $subject_id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $rules['early_min_before'] = (int)$row['early_min_before'];
                $rules['late_start_min_after'] = (int)$row['late_start_min_after'];
                $rules['absent_min_after'] = (int)$row['absent_min_after'];
            }
            $stmt->close();
        }
    }
    return $rules;
}

// 2. HANDLE FORM SUBMISSION (Clock In)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['subject_id']) && !$disable_attendance) {
    if ($student_id == 0) {
        $message = "Student account not found.";
        $message_type = "danger";
        log_audit_action($conn, $user_id, 'file_attendance_failed', "Failed to file attendance: Student account not found.");
    } else {
        $subject_id = $_POST['subject_id'];
        
        // --- HANDLE TEACHER OVERRIDE REQUEST FROM FACE AI FAILURE ---
        if (isset($_POST['request_override']) && $_POST['request_override'] == '1') {
            $today_str = date('Y-m-d');
            $reason = "Face recognition failed 3 times. Requesting manual override.";
            $absence_type = 'Missed Filing (Late/Forgotten)';

            $checkAtt = $conn->prepare("SELECT id FROM attendance_records WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
            $checkAtt->bind_param("iis", $student_id, $subject_id, $today_str);
            $checkAtt->execute();
            
            if ($checkAtt->get_result()->num_rows > 0) {
                $message = "Error: You have already filed attendance for this subject today.";
                $message_type = "warning";
            } else {
                $checkReq = $conn->prepare("SELECT id FROM absence_requests WHERE student_id = ? AND subject_id = ? AND absence_date = ?");
                $checkReq->bind_param("iis", $student_id, $subject_id, $today_str);
                $checkReq->execute();
                
                if ($checkReq->get_result()->num_rows > 0) {
                    $message = "You have already submitted an override/absence request for this subject today.";
                    $message_type = "warning";
                } else {
                    $ins = $conn->prepare("INSERT INTO absence_requests (student_id, subject_id, absence_date, absence_type, reason, status) VALUES (?, ?, ?, ?, ?, 'Pending')");
                    $ins->bind_param("iisss", $student_id, $subject_id, $today_str, $absence_type, $reason);
                    if ($ins->execute()) {
                        $message = "Teacher override requested successfully. Please wait for your teacher's approval.";
                        $message_type = "success";
                        log_audit_action($conn, $user_id, 'override_requested', "Student requested manual override due to face recognition failure for subject ID {$subject_id}.");
                    } else {
                        $message = "Failed to submit override request.";
                        $message_type = "danger";
                    }
                }
            }
        } 
        // --- EXISTING CLOCK IN LOGIC ---
        else {
            $latitude = floatval($_POST['latitude'] ?? 0);
            $longitude = floatval($_POST['longitude'] ?? 0);
            
            $subject_check = $conn->prepare("SELECT e.status, s.subject_code, s.subject_name FROM enrollments e JOIN subjects s ON e.subject_id = s.id WHERE e.student_id = ? AND e.subject_id = ?");
            $subject_check->bind_param("ii", $student_id, $subject_id);
            $subject_check->execute();
            $subject_result = $subject_check->get_result();
            
            if ($subject_row = $subject_result->fetch_assoc()) {
                $subj_details = $subject_row['subject_code'] . ' - ' . $subject_row['subject_name'];

                if ($subject_row['status'] !== 'Enrolled') {
                    $message = "You cannot file attendance for this subject because your enrollment status is '" . $subject_row['status'] . "'.";
                    $message_type = "danger";
                    log_audit_action($conn, $user_id, 'file_attendance_failed', "Failed to file attendance for '{$subj_details}': Enrollment status is '{$subject_row['status']}'");
                } else {
                    $rules = getAttendanceRules($conn, $subject_id);

                    // --- 2A. GEOFENCE VALIDATION LOGIC ---
                    $is_allowed_location = true; 
                    
                    $geo_sql = "
                        SELECT * FROM geolocation_fences 
                        WHERE is_active = 1 
                        AND (
                            target_type = 'all_school' 
                            OR (target_type = 'subject' AND target_subject_id = ?)
                            OR (target_type = 'section' AND target_section_id = ?)
                        )
                    ";
                    $geo_stmt = $conn->prepare($geo_sql);
                    $geo_stmt->bind_param("ii", $subject_id, $student_section_id);
                    $geo_stmt->execute();
                    $fences = $geo_stmt->get_result();

                    if ($fences->num_rows > 0) {
                        $is_allowed_location = false; 
                        $nearest_dist = 999999; 

                        while ($fence = $fences->fetch_assoc()) {
                            $dist = getDistance($latitude, $longitude, $fence['latitude'], $fence['longitude']);
                            if ($dist <= $fence['radius_meters']) {
                                $is_allowed_location = true;
                                break; 
                            }
                            if ($dist < $nearest_dist) $nearest_dist = $dist;
                        }

                        if (!$is_allowed_location) {
                            $message = "Location Error: You are <b>" . round($nearest_dist) . "m</b> away from the allowed area.";
                            $message_type = "danger";
                            log_audit_action($conn, $user_id, 'file_attendance_failed', "Geofence rejection for '{$subj_details}': Student was " . round($nearest_dist) . "m away from the allowed area.");
                        }
                    }

                    if ($is_allowed_location) {
                        // --- 2B. TIME VALIDATION LOGIC ---
                        $today_str = date('Y-m-d');
                        $current_day_name = date('l');
                        $true_start_time = null;
                        $is_suspended = false;

                        $ov_stmt = $conn->prepare("
                            SELECT start_time, end_time 
                            FROM schedule_overrides 
                            WHERE subject_id = ? 
                            AND section_id = ? 
                            AND override_date = ?
                        ");
                        $ov_stmt->bind_param("iis", $subject_id, $student_section_id, $today_str);
                        $ov_stmt->execute();
                        $ov_res = $ov_stmt->get_result();

                        if ($ov_row = $ov_res->fetch_assoc()) {
                            if ($ov_row['start_time'] == '00:00:00' && $ov_row['end_time'] == '00:00:00') {
                                $is_suspended = true;
                                $message = "Filing rejected: This class has been suspended/cancelled for today.";
                                $message_type = "danger";
                                log_audit_action($conn, $user_id, 'file_attendance_failed', "Filing rejected for '{$subj_details}': Class is suspended/cancelled for today.");
                            } else {
                                $true_start_time = $ov_row['start_time'];
                            }
                        } else {
                            if (!$is_suspended) {
                                // ADDED START AND END DATE CHECKS HERE
                                $sch_stmt = $conn->prepare("
                                    SELECT start_time FROM schedules 
                                    WHERE subject_id = ? 
                                    AND section_id = ? 
                                    AND day_of_week = ?
                                    AND (start_date IS NULL OR start_date <= ?)
                                    AND (end_date IS NULL OR end_date >= ?)
                                ");
                                $sch_stmt->bind_param("iisss", $subject_id, $student_section_id, $current_day_name, $today_str, $today_str);
                                $sch_stmt->execute();
                                $sch_res = $sch_stmt->get_result();
                                
                                if ($sch_row = $sch_res->fetch_assoc()) {
                                    $true_start_time = $sch_row['start_time'];
                                }
                            }
                        }

                        if (!$is_suspended && $true_start_time) {
                            $current_time = time();
                            $start_ts = strtotime($today_str . ' ' . $true_start_time);
                            $diff_minutes = ($current_time - $start_ts) / 60;

                            $early_min = $rules['early_min_before'];
                            $late_start_min = $rules['late_start_min_after'];
                            $absent_min = $rules['absent_min_after'];

                            $status = 'Absent';
                            
                            if ($diff_minutes >= -$early_min && $diff_minutes <= $late_start_min) {
                                $status = 'Present';
                            } elseif ($diff_minutes > $late_start_min && $diff_minutes <= $absent_min) {
                                $status = 'Late'; 
                            } else {
                                $message = "Filing rejected: You are outside the allowed time window (Class opened {$early_min} mins before and closed {$absent_min} mins after start).";
                                $message_type = "danger";
                                log_audit_action($conn, $user_id, 'file_attendance_failed', "Filing rejected for '{$subj_details}': Outside the allowed time window.");
                            }

                            if (empty($message)) {
                                $checkStmt = $conn->prepare("SELECT id FROM attendance_records WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
                                $checkStmt->bind_param("iis", $student_id, $subject_id, $today_str);
                                $checkStmt->execute();
                                
                                if($checkStmt->get_result()->num_rows > 0) {
                                    $message = "Error: You have already filed for this subject today.";
                                    $message_type = "warning";
                                    log_audit_action($conn, $user_id, 'file_attendance_failed', "Filing rejected for '{$subj_details}': Already filed attendance for today.");
                                } else {
                                    $stmt = $conn->prepare("
                                        INSERT INTO attendance_records 
                                        (student_id, subject_id, attendance_date, status, file_latitude, file_longitude, recorded_at, section_id) 
                                        VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)
                                    ");
                                    $stmt->bind_param("iissddi", $student_id, $subject_id, $today_str, $status, $latitude, $longitude, $student_section_id);
                                    
                                    if ($stmt->execute()) {
                                        $last_id = $stmt->insert_id;
                                        $time_result = $conn->query("SELECT recorded_at FROM attendance_records WHERE id = {$last_id}");
                                        $time_row = $time_result->fetch_assoc();
                                        $time_filed = date('h:i A', strtotime($time_row['recorded_at']));

                                        $message = "Successfully clocked in as <b>$status</b> at $time_filed.";
                                        $message_type = "success";
                                        
                                        log_audit_action($conn, $user_id, 'file_attendance_success', "Successfully clocked in as '$status' for '{$subj_details}'.");
                                    } else {
                                        $message = "Database error: " . $stmt->error;
                                        $message_type = "danger";
                                        log_audit_action($conn, $user_id, 'file_attendance_error', "Database error while filing attendance for '{$subj_details}'.");
                                    }
                                }
                            }
                        } elseif ($is_suspended) {
                            // Message already set above for suspended class
                        } else {
                            $message = "Error: No valid class schedule found for this subject today.";
                            $message_type = "danger";
                            log_audit_action($conn, $user_id, 'file_attendance_failed', "Filing rejected for '{$subj_details}': No valid class schedule found for today.");
                        }
                    } 
                }
            } else {
                $message = "You are not enrolled in this subject.";
                $message_type = "danger";
                log_audit_action($conn, $user_id, 'file_attendance_failed', "Failed to file attendance: Not actively enrolled in subject ID {$subject_id}.");
            }
        }
    }
}

// 3. FETCH SCHEDULES (UI DISPLAY)
$schedule_data = [];
if ($student_id && !$disable_attendance) {
    $current_day_name = date('l'); 
    $current_date_str = date('Y-m-d');
    
    // ADDED START AND END DATE CHECKS HERE
    $query = "
        SELECT 
            sub.id as subject_id,
            sub.subject_name,
            sub.subject_code,
            COALESCE(so.start_time, sch.start_time) as start_time,
            COALESCE(so.end_time, sch.end_time) as end_time,
            ar.status as current_status,
            ar.recorded_at
        FROM enrollments e
        JOIN subjects sub ON e.subject_id = sub.id
        LEFT JOIN schedules sch ON sub.id = sch.subject_id 
            AND sch.section_id = e.section_id 
            AND sch.day_of_week = ?
            AND (sch.start_date IS NULL OR sch.start_date <= ?)
            AND (sch.end_date IS NULL OR sch.end_date >= ?)
        LEFT JOIN schedule_overrides so ON sub.id = so.subject_id 
            AND so.section_id = e.section_id 
            AND so.override_date = ?
        LEFT JOIN attendance_records ar 
            ON ar.student_id = e.student_id 
            AND ar.subject_id = sub.id 
            AND ar.attendance_date = ?
        WHERE e.student_id = ? 
        AND e.status = 'Enrolled' 
        AND (
            (sch.day_of_week IS NOT NULL)  
            OR (so.override_date IS NOT NULL)  
        )
        ORDER BY COALESCE(so.start_time, sch.start_time) ASC
    ";

    $stmt = $conn->prepare($query);
    $stmt->bind_param("sssssi", $current_day_name, $current_date_str, $current_date_str, $current_date_str, $current_date_str, $student_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $row['rules'] = getAttendanceRules($conn, $row['subject_id']); 
        $schedule_data[] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>File Attendance | GeoTrack</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <script src="https://cdn.jsdelivr.net/npm/@vladmandic/face-api/dist/face-api.js"></script>

    <style>
        :root {
            --primary-color: #4f46e5;
            --primary-hover: #4338ca;
            --text-main: #1e293b;
            --text-light: #64748b;
            --bg-body: #f8fafc;
            --glass-bg: rgba(255, 255, 255, 0.95);
            --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
        }

        body { background-color: var(--bg-body); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); overflow-x: hidden; }

        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; transition: margin 0.3s ease-in-out; min-height: 100vh; margin-left: 280px; }
        @media (max-width: 991.98px) { #page-content-wrapper { margin-left: 0; } }

        /* Navbar */
        .navbar-glass { background: var(--glass-bg); backdrop-filter: blur(10px); border-bottom: 1px solid rgba(0,0,0,0.05); position: sticky; top: 0; z-index: 1000; }

        /* Card Design */
        .class-card {
            border: 1px solid #e2e8f0; border-radius: 16px; background: white;
            transition: transform 0.2s, box-shadow 0.2s; overflow: hidden; margin-bottom: 1.5rem;
            box-shadow: var(--card-shadow);
            padding: 1.5rem !important; 
        }
        .class-card:hover { transform: translateY(-3px); box-shadow: 0 10px 15px -3px rgba(0,0,0,0.08); }
        
        .subject-code { font-size: 0.75rem; font-weight: 700; color: var(--primary-color); background: #eef2ff; padding: 4px 10px; border-radius: 6px; display: inline-block; margin-bottom: 8px; }
        
        /* Buttons */
        .btn-action { width: 100%; padding: 10px; border-radius: 10px; font-weight: 700; font-size: 0.9rem; transition: all 0.2s; border: none; }
        .btn-clock-in { background-color: var(--primary-color); color: white; }
        .btn-clock-in:hover { background-color: var(--primary-hover); }
        .btn-late { background-color: #f59e0b; color: #fff; }
        .btn-late:hover { background-color: #d97706; }
        .btn-disabled { background-color: #f1f5f9; color: #94a3b8; cursor: not-allowed; }

        /* Status Badges */
        .status-badge { display: inline-flex; align-items: center; padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; }
        .status-present { background: #dcfce7; color: #16a34a; }
        .status-late { background: #fef9c3; color: #ca8a04; }
        .status-absent { background: #fee2e2; color: #ef4444; }

        .empty-state { text-align: center; padding: 4rem 1rem; color: #94a3b8; }
        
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
        
        .policy-link {
            font-size: 0.75rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: color 0.2s;
            margin-top: 10px;
            display: inline-block;
        }
        
        .disabled-overlay {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(255, 255, 255, 0.9);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 10;
            border-radius: 16px;
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'student_sidebar.php'; ?>
    
    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-glass px-3 py-3">
            <div class="d-flex align-items-center w-100">
                <button class="btn btn-light d-lg-none rounded-circle me-3 shadow-sm border-0" id="open-sidebar-mobile" style="width: 40px; height: 40px;">
                    <i class="fas fa-bars"></i>
                </button>
                <div class="lh-1">
                    <h5 class="m-0 fw-bold text-dark">File Attendance</h5>
                    <small class="text-muted" style="font-size: 0.75rem;">Clock In</small> 
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block lh-1">
                        <div class="fw-bold small text-dark"><?php echo htmlspecialchars($student_full_name); ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">Student</div>
                    </div>
                    <div class="avatar-circle shadow-sm">
                        <?php if (isset($profile_pic) && filter_var($profile_pic, FILTER_VALIDATE_URL)): ?>
                            <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile Picture" id="user-profile-img" crossorigin="anonymous">
                        <?php else: ?>
                            <span id="user-profile-img" data-no-image="true"><?php echo strtoupper(substr($student_full_name, 0, 1)); ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            <div class="row g-4">
                
                <div class="col-12"> 
                    <h6 class="fw-bold text-dark mb-3">Today's Classes (<?php echo date('F d, Y'); ?>)</h6>
                    
                    <?php if ($disable_attendance): ?>
                        <div class="empty-state">
                            <div class="bg-light rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width: 80px; height: 80px;">
                                <i class="fas fa-ban fa-2x text-danger opacity-50"></i>
                            </div>
                            <h5 class="fw-bold text-dark">Attendance Filing Disabled</h5>
                            <p class="small text-danger"><?php echo $message; ?></p>
                            <p class="small text-muted">Please contact your administrator if this is an error.</p>
                        </div>
                    <?php elseif (empty($schedule_data)): ?>
                        <div class="empty-state">
                            <i class="fas fa-calendar-times fa-3x mb-3 opacity-25"></i>
                            <h5 class="fw-bold text-dark">No Classes Today</h5>
                            <p class="small">You have no scheduled classes or overrides for today.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($schedule_data as $class): ?>
                            <?php 
                                $is_suspended = ($class['start_time'] == '00:00:00' && $class['end_time'] == '00:00:00');
                                
                                if (!$is_suspended) {
                                    $start_ts = strtotime(date('Y-m-d') . ' ' . $class['start_time']);
                                    $now = time();
                                    $diff_minutes = ($now - $start_ts) / 60;
                                }
                                
                                $is_filed = !empty($class['current_status']);
                                $state = 'closed'; 
                                $btn_text = "Not Open";
                                $wait_display = "";

                                $rules = $class['rules'];
                                $early_min = $rules['early_min_before'];
                                $late_start_min = $rules['late_start_min_after'];
                                $absent_min = $rules['absent_min_after'];
                                
                                if ($is_suspended) {
                                    $state = 'suspended';
                                } elseif ($is_filed) {
                                    $state = 'filed';
                                } elseif ($diff_minutes < -$early_min) {
                                    $state = 'early';
                                    $wait_mins = abs(ceil($diff_minutes + $early_min)); 
                                    $wait_display = formatWaitTime($wait_mins);
                                } elseif ($diff_minutes >= -$early_min && $diff_minutes <= $late_start_min) {
                                    $state = 'open_present'; 
                                } elseif ($diff_minutes > $late_start_min && $diff_minutes <= $absent_min) {
                                    $state = 'open_late'; 
                                } else {
                                    $state = 'missed'; 
                                }
                            ?>

                            <div class="class-card position-relative">
                                <?php if ($disable_attendance): ?>
                                    <div class="disabled-overlay">
                                        <div class="text-center p-4">
                                            <i class="fas fa-ban fa-2x text-danger mb-3"></i>
                                            <h6 class="fw-bold text-dark">Attendance Disabled</h6>
                                            <p class="small text-muted">You cannot file attendance in your current status</p>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                
                                <div class="d-flex flex-column flex-md-row justify-content-between align-items-center gap-4">
                                    
                                    <div class="flex-grow-1 text-center text-md-start">
                                        <span class="subject-code"><?php echo htmlspecialchars($class['subject_code']); ?></span>
                                        <h5 class="fw-bold mb-1"><?php echo htmlspecialchars($class['subject_name']); ?></h5>
                                        <div class="text-muted small mb-0">
                                            <i class="far fa-clock me-1"></i> 
                                            <?php if ($is_suspended): ?>
                                                <span class="text-danger">Class Suspended/Cancelled</span>
                                            <?php else: ?>
                                                <?php echo date('g:i A', strtotime($class['start_time'])) . ' - ' . date('g:i A', strtotime($class['end_time'])); ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    
                                    <div class="d-flex flex-column gap-2 align-items-center" style="min-width: 250px;">
                                        
                                        <div class="text-center w-100">
                                        
                                            <?php if ($state === 'suspended'): ?>
                                                <div class="alert alert-warning mb-0 text-center py-2">
                                                    <i class="fas fa-ban me-2"></i> Class Suspended/Cancelled
                                                </div>
                                                <small class="text-muted d-block mt-1" style="font-size: 0.7rem;">
                                                    No attendance filing required
                                                </small>

                                            <?php elseif ($state === 'filed'): ?>
                                                <div class="status-badge status-<?php echo strtolower($class['current_status']); ?>">
                                                    <i class="fas fa-check-circle me-2"></i> <?php echo htmlspecialchars($class['current_status']); ?>
                                                </div>
                                                <small class="text-muted d-block mt-1" style="font-size: 0.7rem;">
                                                    Recorded: <?php echo date('h:i A', strtotime($class['recorded_at'])); ?>
                                                </small>

                                            <?php elseif ($state === 'early'): ?>
                                                <button class="btn-action btn-disabled" disabled>
                                                    <i class="fas fa-hourglass-half me-2"></i> Too Early
                                                </button>
                                                <small class="text-primary mt-1 d-block fw-bold" style="font-size: 0.75rem;">
                                                    Opens in <?php echo $wait_display; ?>
                                                </small>

                                            <?php elseif ($state === 'missed'): ?>
                                                <div class="status-badge status-absent w-100 justify-content-center">
                                                    <i class="fas fa-times-circle me-2"></i> Absent
                                                </div>
                                                <small class="text-danger mt-1 d-block" style="font-size: 0.7rem;">Window closed</small>

                                            <?php elseif ($state === 'open_present'): ?>
                                                <form method="POST" id="form-att-<?php echo $class['subject_id']; ?>">
                                                    <input type="hidden" name="subject_id" value="<?php echo $class['subject_id']; ?>">
                                                    <input type="hidden" name="latitude" class="lat-field">
                                                    <input type="hidden" name="longitude" class="long-field">
                                                    <button type="button" class="btn-action btn-clock-in shadow-sm" onclick="triggerVerification(this)" <?php echo $disable_attendance ? 'disabled' : ''; ?>>
                                                        <i class="fas fa-map-marker-alt me-2"></i> Clock In Now
                                                    </button>
                                                </form>
                                                <?php if ($facial_recognition_enabled): ?>
                                                <small class="text-muted mt-2 d-block" style="font-size: 0.7rem;">
                                                    <i class="fas fa-camera me-1"></i> Face ID Required
                                                </small>
                                                <?php else: ?>
                                                <small class="text-muted mt-2 d-block" style="font-size: 0.7rem;">
                                                    <i class="fas fa-map-marker-alt me-1"></i> GPS Required
                                                </small>
                                                <?php endif; ?>

                                            <?php elseif ($state === 'open_late'): ?>
                                                <form method="POST" id="form-att-<?php echo $class['subject_id']; ?>">
                                                    <input type="hidden" name="subject_id" value="<?php echo $class['subject_id']; ?>">
                                                    <input type="hidden" name="latitude" class="lat-field">
                                                    <input type="hidden" name="longitude" class="long-field">
                                                    <button type="button" class="btn-action btn-late shadow-sm" onclick="triggerVerification(this)" <?php echo $disable_attendance ? 'disabled' : ''; ?>>
                                                        <i class="fas fa-exclamation-circle me-2"></i> Clock In (Late)
                                                    </button>
                                                </form>
                                                <?php if ($facial_recognition_enabled): ?>
                                                <small class="text-muted mt-2 d-block" style="font-size: 0.7rem;">
                                                    <i class="fas fa-camera me-1"></i> Face ID Required
                                                </small>
                                                <?php else: ?>
                                                <small class="text-muted mt-2 d-block" style="font-size: 0.7rem;">
                                                    <i class="fas fa-map-marker-alt me-1"></i> GPS Required
                                                </small>
                                                <?php endif; ?>
                                            <?php endif; ?>

                                        </div>

                                        <?php if (!$is_suspended && !$disable_attendance): ?>
                                            <a href="#" class="policy-link text-primary"
                                                data-bs-toggle="modal" 
                                                data-bs-target="#rulesModal"
                                                data-subject-name="<?php echo htmlspecialchars($class['subject_name']); ?>"
                                                data-subject-code="<?php echo htmlspecialchars($class['subject_code']); ?>"
                                                data-start-time="<?php echo date('g:i A', strtotime($class['start_time'])); ?>"
                                                data-end-time="<?php echo date('g:i A', strtotime($class['end_time'])); ?>"
                                                data-early="<?php echo $early_min; ?>"
                                                data-late-start="<?php echo $late_start_min; ?>"
                                                data-absent="<?php echo $absent_min; ?>"
                                            >
                                                <i class="fas fa-book-open me-1"></i> View Policy
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="rulesModal" tabindex="-1" aria-labelledby="rulesModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title fw-bold" id="rulesModalLabel"><i class="fas fa-balance-scale me-2 text-primary"></i> Subject Attendance Policy</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <h4 class="fw-bold mb-1" id="modalSubjectName">Subject Name</h4>
        <p class="text-muted mb-3" id="modalSubjectCode">Code - Time</p>
        
        <hr>

        <h6 class="fw-bold text-dark mb-3"><i class="fas fa-gavel me-1 text-warning"></i> Configured Rules</h6>
        
        <div class="row g-3">
            <div class="col-12">
                <div class="p-3 border rounded-3 bg-light">
                    <div class="d-flex align-items-center mb-1">
                        <i class="fas fa-calendar-check me-2 text-success"></i>
                        <strong class="text-success">ON-TIME FILING WINDOW</strong>
                    </div>
                    <p class="mb-0 small">
                        The filing window opens <b id="modalEarlyMin">--</b> minutes before the class start time and lasts until <b id="modalLateStartMin">--</b> minutes after the class start time.
                    </p>
                </div>
            </div>
            <div class="col-12">
                <div class="p-3 border rounded-3" style="background-color: #fff8e1; border-color: #ffecb3;">
                    <div class="d-flex align-items-center mb-1">
                        <i class="fas fa-exclamation-triangle me-2 text-warning"></i>
                        <strong class="text-warning">LATE FILING WINDOW</strong>
                    </div>
                    <p class="mb-0 small">
                        The window for being marked Late starts at <b id="modalLateStartMin2">--</b> minutes after the class start time and ends at <b id="modalAbsentMin">--</b> minutes after the class start time.
                    </p>
                </div>
            </div>
            <div class="col-12">
                <div class="p-3 border rounded-3" style="background-color: #fce4e4; border-color: #fcc2c2;">
                    <div class="d-flex align-items-center mb-1">
                        <i class="fas fa-ban me-2 text-danger"></i>
                        <strong class="text-danger">AUTO-ABSENT CUTOFF</strong>
                    </div>
                    <p class="mb-0 small">
                        Students who have not clocked in by <b id="modalAbsentMin2">--</b> minutes after the class start time will be marked Absent.
                    </p>
                </div>
            </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    <?php if ($message): ?>
        Swal.fire({
            icon: '<?php echo ($message_type == "danger") ? "error" : $message_type; ?>',
            title: '<?php echo ($message_type == "success") ? "Success" : "Notice"; ?>',
            html: '<?php echo $message; ?>',
            confirmButtonColor: '#4f46e5'
        });
    <?php endif; ?>

    const MODEL_URL = 'https://cdn.jsdelivr.net/npm/@vladmandic/face-api/model/';
    window.faceModelsLoaded = false;

    // Triggered strictly by button click, not by form submit event
    async function triggerVerification(btn) {
        const form = btn.closest('form');
        const originalText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Initializing...';
        btn.disabled = true;
        
        window.failedAttempts = 0;
        const facialRecognitionEnabled = <?php echo $facial_recognition_enabled; ?>;

        // GPS Fetch Function to prevent duplicate code
        function proceedToGPS() {
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Getting GPS...';
            Swal.fire({ title: (facialRecognitionEnabled ? 'Identity Verified!' : 'Clocking In'), text: 'Acquiring GPS location...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
            
            if (navigator.geolocation) {
                navigator.geolocation.getCurrentPosition(
                    function(position) {
                        form.querySelector('.lat-field').value = position.coords.latitude;
                        form.querySelector('.long-field').value = position.coords.longitude;
                        btn.disabled = false;
                        form.submit(); // <-- ONLY submit here on true success
                    },
                    function(error) {
                        let msg = "GPS Error";
                        if(error.code == error.PERMISSION_DENIED) msg = "Please enable Location Services.";
                        Swal.fire({ icon: 'error', title: 'GPS Required', text: msg, confirmButtonColor: '#ef4444' });
                        btn.innerHTML = originalText;
                        btn.disabled = false;
                    },
                    { enableHighAccuracy: true, timeout: 10000 }
                );
            } else {
                Swal.fire({ icon: 'error', title: 'Error', text: "Geolocation not supported.", confirmButtonColor: '#ef4444' });
                btn.innerHTML = originalText;
                btn.disabled = false;
            }
        }

        try {
            if (facialRecognitionEnabled === 1) {
                const profileImgElem = document.getElementById('user-profile-img');
                if (!profileImgElem || profileImgElem.hasAttribute('data-no-image')) {
                    throw new Error("You must upload a valid profile picture in your settings to use Face Recognition.");
                }

                const imgSrc = profileImgElem.src;
                
                if (imgSrc.includes('placeholder.com') || imgSrc.includes('default-avatar')) {
                    throw new Error("You are using a default avatar. Please update your profile with a real, clear picture of your face to clock in.");
                }

                if (!window.faceModelsLoaded) {
                    Swal.fire({ title: 'Loading AI Security Models...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
                    await Promise.all([
                        faceapi.nets.ssdMobilenetv1.loadFromUri(MODEL_URL),
                        faceapi.nets.faceLandmark68Net.loadFromUri(MODEL_URL),
                        faceapi.nets.faceRecognitionNet.loadFromUri(MODEL_URL)
                    ]);
                    window.faceModelsLoaded = true;
                    Swal.close();
                }

                Swal.fire({ title: 'Analyzing Profile Image...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
                
                let refImg = new Image();
                refImg.crossOrigin = "Anonymous"; 
                
                // Strip resizing parameters for AI checking to ensure the AI gets a clear face
                let cleanImgSrc = imgSrc;
                if (imgSrc.includes('imagekit.io')) {
                    cleanImgSrc = imgSrc.split('?')[0] + '?tr=w-500,h-500,fo-auto'; // Request a clear 500x500 for AI
                }
                
                refImg.src = cleanImgSrc + (cleanImgSrc.includes('?') ? '&' : '?') + 'notaint=' + new Date().getTime();

                try {
                    await new Promise((resolve, reject) => {
                        refImg.onload = resolve;
                        refImg.onerror = () => reject(new Error("Network/CORS error: Could not securely load your profile picture from the storage server."));
                    });
                } catch (err) {
                    throw err;
                }

                // Lower confidence requirement for reference image (mobile optimization)
                const detectionOptions = new faceapi.SsdMobilenetv1Options({ minConfidence: 0.15 });
                const refDetection = await faceapi.detectSingleFace(refImg, detectionOptions).withFaceLandmarks().withFaceDescriptor();
                
                if (!refDetection) {
                    throw new Error("The AI could not map the face in your profile photo. Please ensure it is a front-facing photo without heavy filters.");
                }

                Swal.close();

                // Muted attribute added to video to prevent freezing on cheap mobile phones
                const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "user" } });
                
                await Swal.fire({
                    title: 'Live Face Verification',
                    html: `<div style="position:relative; width:100%; border-radius:10px; overflow:hidden; background:#000;">
                             <video id="live-video" width="100%" autoplay playsinline muted style="transform: scaleX(-1);"></video>
                           </div>
                           <p class="mt-2 text-muted small">Please look directly at the camera in a well-lit area.</p>`,
                    showCancelButton: true,
                    confirmButtonText: '<i class="fas fa-camera"></i> Verify Identity',
                    confirmButtonColor: '#4f46e5',
                    allowOutsideClick: false,
                    didOpen: () => {
                        const videoEl = document.getElementById('live-video');
                        videoEl.srcObject = stream;
                        window.localStream = stream;
                    },
                    willClose: () => {
                         if (window.localStream) {
                             window.localStream.getTracks().forEach(track => track.stop());
                         }
                    },
                    preConfirm: async () => {
                        Swal.showLoading();
                        const videoEl = document.getElementById('live-video');
                        
                        let liveDetection = null;
                        let distance = 1.0;
                        let lastError = "No face detected.";

                        // Auto-retry loop (Scans 3 times quickly to bypass camera auto-focus blur)
                        for (let i = 0; i < 3; i++) {
                            try {
                                liveDetection = await faceapi.detectSingleFace(videoEl, detectionOptions)
                                                             .withFaceLandmarks()
                                                             .withFaceDescriptor();
                                
                                if (liveDetection) {
                                    distance = faceapi.euclideanDistance(refDetection.descriptor, liveDetection.descriptor);
                                    // Changed threshold from 0.55 to 0.60 to support cheap/grainy cameras
                                    if (distance <= 0.60) {
                                        return 'SUCCESS';
                                    } else {
                                        lastError = `Identity mismatch. (Score: ${distance.toFixed(2)})`;
                                    }
                                } else {
                                    lastError = "No face detected. Please look directly at the camera.";
                                }
                            } catch (e) {
                                lastError = e.message;
                            }
                            
                            // Wait 500ms before retrying
                            await new Promise(r => setTimeout(r, 500));
                        }

                        // If it fails 3 internal scans, register as 1 attempt failure
                        window.failedAttempts++;
                        if (window.failedAttempts >= 3) {
                            return 'OVERRIDE'; 
                        } else {
                            Swal.showValidationMessage(`Attempt ${window.failedAttempts}/3 Failed: ${lastError}`);
                            return false; 
                        }
                    }
                }).then((result) => {
                    // VERY IMPORTANT: Check result.value to control flow cleanly
                    if (result.value === 'SUCCESS') {
                        proceedToGPS();
                    } else if (result.value === 'OVERRIDE') {
                        Swal.fire({
                            title: 'Verification Failed',
                            text: 'You have failed the face verification 3 times. Would you like to request a manual teacher override?',
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonText: 'Request Override',
                            cancelButtonText: 'Cancel',
                            confirmButtonColor: '#f59e0b'
                        }).then((overrideResult) => {
                            if (overrideResult.isConfirmed) {
                                let input = document.createElement('input');
                                input.type = 'hidden';
                                input.name = 'request_override';
                                input.value = '1';
                                form.appendChild(input);
                                
                                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Requesting...';
                                form.submit(); // <-- ONLY submit here if they confirmed override
                            } else {
                                btn.innerHTML = originalText;
                                btn.disabled = false;
                            }
                        });
                    } else {
                         // The user closed the modal or clicked Cancel. 
                         // DO NOT SUBMIT FORM. Reset button state.
                         btn.innerHTML = originalText;
                         btn.disabled = false;
                    }
                });

            } else {
                // FACIAL RECOGNITION IS DISABLED - Skip straight to GPS
                proceedToGPS();
            }

        } catch (error) {
            if (window.localStream) {
                window.localStream.getTracks().forEach(track => track.stop());
            }
            Swal.fire({ icon: 'error', title: 'Security Check Failed', text: error.message, confirmButtonColor: '#ef4444' });
            btn.innerHTML = originalText;
            btn.disabled = false;
        }
    }
    
    const openBtn = document.getElementById('open-sidebar-mobile');
    const sidebar = document.getElementById('sidebar-wrapper');
    if(openBtn){
        openBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            sidebar.classList.add('active');
        });
    }

    const rulesModal = document.getElementById('rulesModal');
    if (rulesModal) {
        rulesModal.addEventListener('show.bs.modal', function (event) {
            const triggerElement = event.relatedTarget; 
            
            const subjectName = triggerElement.getAttribute('data-subject-name');
            const subjectCode = triggerElement.getAttribute('data-subject-code');
            const startTime = triggerElement.getAttribute('data-start-time');
            const endTime = triggerElement.getAttribute('data-end-time');
            const earlyMin = triggerElement.getAttribute('data-early');
            const lateStartMin = triggerElement.getAttribute('data-late-start');
            const absentMin = triggerElement.getAttribute('data-absent');
            
            document.getElementById('modalSubjectName').textContent = subjectName;
            document.getElementById('modalSubjectCode').textContent = subjectCode + ' | ' + startTime + ' - ' + endTime;
            
            document.getElementById('modalEarlyMin').textContent = earlyMin;
            document.getElementById('modalLateStartMin').textContent = lateStartMin;
            document.getElementById('modalLateStartMin2').textContent = lateStartMin;
            document.getElementById('modalAbsentMin').textContent = absentMin;
            document.getElementById('modalAbsentMin2').textContent = absentMin;
        });
    }
</script>
</body>
</html>