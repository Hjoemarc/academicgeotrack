<?php
// manage_announcements.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

// Set Timezone
date_default_timezone_set('Asia/Manila');

// --- 0. AJAX Handlers ---

// 0.1 Fetch Students for Select2 Dropdown
if (isset($_GET['fetch_students']) && isset($_GET['subject_id'])) {
    require_once 'connection_db.php';
    
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
        echo json_encode(['error' => 'Unauthorized']); exit;
    }

    $sub_id = (int)$_GET['subject_id'];
    
    // Handle multiple sections from the multi-select
    $section_ids = [];
    if (isset($_GET['section_id'])) {
        if (is_array($_GET['section_id'])) {
            $section_ids = array_map('intval', $_GET['section_id']);
        } elseif ($_GET['section_id'] !== '') {
            $section_ids = [(int)$_GET['section_id']];
        }
    }

    $sql = "SELECT s.id, s.full_name, s.student_id as school_id 
            FROM students s
            JOIN enrollments e ON s.id = e.student_id
            WHERE e.subject_id = ? AND e.status = 'Enrolled'";
    
    $params = [$sub_id];
    $types = "i";

    if (!empty($section_ids)) {
        $placeholders = implode(',', array_fill(0, count($section_ids), '?'));
        $sql .= " AND e.section_id IN ($placeholders)";
        $types .= str_repeat('i', count($section_ids));
        $params = array_merge($params, $section_ids);
    }

    $sql .= " ORDER BY s.full_name ASC";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    echo json_encode($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    exit;
}

// 0.2 Fetch Announcement Details
if (isset($_GET['fetch_details']) && isset($_GET['announcement_id'])) {
    require_once 'connection_db.php'; 
    
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
        echo json_encode(['error' => 'Unauthorized']); exit;
    }

    $ann_id = (int)$_GET['announcement_id'];
    
    // 1. Get Announcement Scope info
    $info_sql = "SELECT subject_id, link_section_id, link_year_id FROM announcements WHERE id = ?";
    $stmt = $conn->prepare($info_sql);
    $stmt->bind_param("i", $ann_id);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    
    // 2. Determine which students to fetch
    $recip_check = $conn->query("SELECT COUNT(*) as c FROM announcement_specific_recipients WHERE announcement_id = $ann_id");
    $has_specific = $recip_check->fetch_assoc()['c'] > 0;

    // 3. Build the query
    $sql_students = "SELECT s.id as real_student_id, s.full_name, s.student_id as school_id, s.user_id,
                            sub.id as submission_id, sub.file_path, sub.remarks, sub.submitted_at,
                            (SELECT COUNT(*) FROM announcement_comments ac 
                             WHERE ac.announcement_id = ? 
                             AND (ac.user_id = s.user_id OR ac.recipient_id = s.id)
                            ) as comment_count
                     FROM students s
                     LEFT JOIN announcement_submissions sub ON s.id = sub.student_id AND sub.announcement_id = ?
                     WHERE ";

    $params = [$ann_id, $ann_id];
    $types = "ii";

    if ($has_specific) {
        $sql_students .= " s.id IN (SELECT student_id FROM announcement_specific_recipients WHERE announcement_id = ?) ";
        $params[] = $ann_id;
        $types .= "i";
    } else {
        $sql_students .= " s.id IN (
            SELECT e.student_id FROM enrollments e 
            WHERE e.subject_id = ? AND e.status = 'Enrolled' ";
        $params[] = $info['subject_id'];
        $types .= "i";

        if (!empty($info['link_section_id'])) {
            $sql_students .= " AND e.section_id = ? ";
            $params[] = $info['link_section_id'];
            $types .= "i";
        }
        if (!empty($info['link_year_id'])) {
             $sql_students .= " AND e.year_id = ? ";
             $params[] = $info['link_year_id'];
             $types .= "i";
        }
        $sql_students .= " ) ";
    }
    
    // FILTER: Only show if they submitted OR have interaction (comments count > 0)
    $sql_students .= " HAVING submission_id IS NOT NULL OR comment_count > 0 ";
    $sql_students .= " ORDER BY (sub.id IS NOT NULL) DESC, comment_count DESC, s.full_name ASC";

    $stmt = $conn->prepare($sql_students);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $students_list = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    
    // Fetch Attachments
    $sql_att = "SELECT * FROM announcement_attachments WHERE announcement_id = ?";
    $stmt = $conn->prepare($sql_att);
    $stmt->bind_param("i", $ann_id);
    $stmt->execute();
    $attachments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    
    echo json_encode(['students' => $students_list, 'attachments' => $attachments]);
    exit; 
}

// 0.3 Fetch Comments for an Announcement
if (isset($_GET['fetch_comments']) && isset($_GET['announcement_id'])) {
    require_once 'connection_db.php';
    
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
        echo json_encode(['error' => 'Unauthorized']); exit;
    }

    $ann_id = (int)$_GET['announcement_id'];
    $student_id = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
    
    $sql = "SELECT c.*, u.full_name, u.role, u.id as author_user_id 
            FROM announcement_comments c
            JOIN users u ON c.user_id = u.id
            WHERE c.announcement_id = ?";
    
    $params = [$ann_id];
    $types = "i";

    if ($student_id > 0) {
        $u_stmt = $conn->prepare("SELECT user_id FROM students WHERE id = ?");
        $u_stmt->bind_param("i", $student_id);
        $u_stmt->execute();
        $u_res = $u_stmt->get_result()->fetch_assoc();
        $target_user_id = $u_res ? $u_res['user_id'] : 0;
        
        $sql .= " AND (c.user_id = ? OR c.recipient_id = ?)"; 
        $params[] = $target_user_id;
        $params[] = $student_id; 
        $types .= "ii";
    }
    
    $sql .= " ORDER BY c.created_at ASC"; 
    
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $comments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    
    echo json_encode(['comments' => $comments, 'current_user_id' => $_SESSION['user_id']]);
    exit;
}

// 0.4 Add Comment
if (isset($_POST['add_comment'])) {
    require_once 'connection_db.php';
    
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
        echo json_encode(['error' => 'Unauthorized']); exit;
    }

    $announcement_id = (int)$_POST['announcement_id'];
    $student_id = (int)$_POST['student_id']; 
    $comment = trim($_POST['comment']);
    $is_private = isset($_POST['is_private']) ? 1 : 0;
    $user_id = $_SESSION['user_id'];
    
    if (!empty($comment)) {
        $sql = "INSERT INTO announcement_comments (announcement_id, user_id, recipient_id, comment, is_private, created_at, updated_at) 
                VALUES (?, ?, ?, ?, ?, NOW(), NOW())";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("iiisi", $announcement_id, $user_id, $student_id, $comment, $is_private);
        $stmt->execute();
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Comment cannot be empty']);
    }
    exit;
}

// 0.5 Edit Comment
if (isset($_POST['edit_comment'])) {
    require_once 'connection_db.php';
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
        echo json_encode(['error' => 'Unauthorized']); exit;
    }
    $comment_id = (int)$_POST['comment_id'];
    $text = trim($_POST['text']);
    if(!empty($text)){
        $stmt = $conn->prepare("UPDATE announcement_comments SET comment = ?, updated_at = NOW() WHERE id = ? AND user_id = ?");
        $stmt->bind_param("sii", $text, $comment_id, $_SESSION['user_id']);
        if($stmt->execute()) echo json_encode(['success'=>true]);
        else echo json_encode(['success'=>false, 'error'=>'Update failed']);
    } else {
        echo json_encode(['success'=>false, 'error'=>'Empty text']);
    }
    exit;
}

// 0.6 Delete Comment
if (isset($_POST['delete_comment'])) {
    require_once 'connection_db.php';
    
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
        echo json_encode(['error' => 'Unauthorized']); exit;
    }

    $comment_id = (int)$_POST['comment_id'];
    $sql = "DELETE FROM announcement_comments WHERE id = ? AND user_id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $comment_id, $_SESSION['user_id']);
    $stmt->execute();
    echo json_encode(['success' => true]);
    exit;
}

// 0.7 Handle Delete Attachment
if(isset($_POST['delete_attachment'])) {
    require_once 'connection_db.php';
    $att_id = (int)$_POST['att_id'];
    $res = $conn->query("SELECT file_path FROM announcement_attachments WHERE id=$att_id");
    if($row = $res->fetch_assoc()) {
        if(file_exists($row['file_path'])) unlink($row['file_path']);
        $conn->query("DELETE FROM announcement_attachments WHERE id=$att_id");
    }
    echo "ok"; exit;
}

// --- 1. Main Page Setup ---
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

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php"); exit();
}

require_once 'connection_db.php';

$teacher_id = $_SESSION['user_id'];
$teacher_name = $_SESSION['full_name'] ?? 'Teacher';

// Alert Session
$alert_type = ""; 
$alert_message = "";
if (isset($_SESSION['alert_type']) && isset($_SESSION['alert_message'])) {
    $alert_type = $_SESSION['alert_type'];
    $alert_message = $_SESSION['alert_message'];
    unset($_SESSION['alert_type']);
    unset($_SESSION['alert_message']);
}

$announcement_types = ['Assessment / Exam', 'Schedule Update', 'Requirement / Instruction', 'Important Notice', 'General Announcement'];

// Fetch Dropdowns
$my_subjects = [];
$res_sub = $conn->query("SELECT id, subject_code, subject_name FROM subjects WHERE teacher_id = $teacher_id AND status = 'active' ORDER BY subject_code ASC");
while ($row = $res_sub->fetch_assoc()) { $my_subjects[] = $row; }

$all_years = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);
$all_sections = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name ASC")->fetch_all(MYSQLI_ASSOC);

function uploadAttachments($conn, $ann_id, $files) {
    $targetDir = "uploads/materials/";
    if (!is_dir($targetDir)) mkdir($targetDir, 0777, true);

    foreach($files['name'] as $key => $name) {
        if($files['error'][$key] === 0) {
            $tmp = $files['tmp_name'][$key];
            $fileName = time() . "_" . basename($name);
            $path = $targetDir . $fileName;
            if(move_uploaded_file($tmp, $path)) {
                $conn->query("INSERT INTO announcement_attachments (announcement_id, file_name, file_path) VALUES ($ann_id, '$name', '$path')");
            }
        }
    }
}

// --- FORM HANDLING ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirect_url = "manage_announcements.php"; 
    
    // 1. Create Announcement
    if (isset($_POST['create_announcement'])) {
        $title = trim($_POST['title']);
        $content = $_POST['content']; 
        $type = $_POST['announcement_type']; 
        $publish_date = $_POST['publish_date'];
        
        $due_date = null;
        $allow_subs = 0;
        if($type === 'Assessment / Exam') {
            $allow_subs = 1;
            if(!empty($_POST['due_date']) && !empty($_POST['due_time'])) {
                $due_date = $_POST['due_date'] . ' ' . $_POST['due_time'];
            }
        }

        $subject_id = $_POST['subject_id'];
        $link_year_id = !empty($_POST['link_year_id']) ? $_POST['link_year_id'] : null;
        
        // Multi-select sections handling
        $selected_sections = isset($_POST['link_section_id']) ? $_POST['link_section_id'] : [];
        if (!is_array($selected_sections)) {
            $selected_sections = !empty($selected_sections) ? [$selected_sections] : [];
        }

        $primary_section_id = (count($selected_sections) == 1) ? $selected_sections[0] : null;

        $target_mode = $_POST['target_mode'] ?? 'all'; 
        $specific_students = $_POST['specific_students'] ?? [];

        if(count($selected_sections) > 1 && $target_mode === 'all') {
            $target_mode = 'specific'; 
            $sec_str = implode(',', array_map('intval', $selected_sections));
            $sq = "SELECT student_id FROM enrollments WHERE subject_id = $subject_id AND section_id IN ($sec_str) AND status = 'Enrolled'";
            $res = $conn->query($sq);
            while($r = $res->fetch_assoc()) $specific_students[] = $r['student_id'];
        }

        $sql = "INSERT INTO announcements (title, content, announcement_type, publish_date, due_date, allow_submissions, subject_id, link_year_id, link_section_id, created_by, created_at, status) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'Active')";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("sssssiiiii", $title, $content, $type, $publish_date, $due_date, $allow_subs, $subject_id, $link_year_id, $primary_section_id, $teacher_id);
        
        if ($stmt->execute()) {
            $new_id = $stmt->insert_id;
            
            if ($target_mode === 'specific' && !empty($specific_students)) {
                $specific_students = array_unique($specific_students);
                $stmt_recip = $conn->prepare("INSERT INTO announcement_specific_recipients (announcement_id, student_id) VALUES (?, ?)");
                foreach ($specific_students as $sid) {
                    $stmt_recip->bind_param("ii", $new_id, $sid);
                    $stmt_recip->execute();
                }
            }

            if(!empty($_FILES['attachments']['name'][0])) {
                uploadAttachments($conn, $new_id, $_FILES['attachments']);
            }

            // --- PROFESSIONAL EMAIL NOTIFICATION SYSTEM ---
            if ($mailLoaded) {
                try {
                    // A. CONTEXT DATA
                    // 1. Get Subject Name
                    $sub_stmt = $conn->prepare("SELECT subject_code, subject_name FROM subjects WHERE id = ?");
                    $sub_stmt->bind_param("i", $subject_id);
                    $sub_stmt->execute();
                    $sub_data = $sub_stmt->get_result()->fetch_assoc();
                    $subject_display = $sub_data['subject_code'] . ' - ' . $sub_data['subject_name'];

                    // 2. Format Dates
                    $formatted_date = date('F j, Y');
                    $due_display = "";
                    if (!empty($due_date)) {
                        $d_time = strtotime($due_date);
                        $due_display = "<div style='margin-top: 15px; padding: 10px; background-color: #fee2e2; border-left: 4px solid #dc2626; color: #991b1b; font-weight: bold;'>
                            ⚠️ Deadline: " . date('l, F j, Y \a\t g:i A', $d_time) . "
                        </div>";
                    }

                    // B. FETCH RECIPIENTS
                    $recipient_emails = [];
                    if ($target_mode === 'specific' && !empty($specific_students)) {
                        $ids_str = implode(',', array_map('intval', $specific_students));
                        $email_sql = "SELECT email FROM students WHERE id IN ($ids_str) AND email IS NOT NULL AND email != ''";
                        $res_email = $conn->query($email_sql);
                        while ($row = $res_email->fetch_assoc()) $recipient_emails[] = $row['email'];
                    } else {
                        $email_sql = "SELECT s.email FROM students s
                                      JOIN enrollments e ON s.id = e.student_id
                                      WHERE e.subject_id = $subject_id AND e.status = 'Enrolled' 
                                      AND s.email IS NOT NULL AND s.email != ''";
                        if (!empty($selected_sections)) {
                            $sec_ids_str = implode(',', array_map('intval', $selected_sections));
                            $email_sql .= " AND e.section_id IN ($sec_ids_str)";
                        }
                        if (!empty($link_year_id)) {
                            $email_sql .= " AND e.year_id = " . (int)$link_year_id;
                        }
                        $res_email = $conn->query($email_sql);
                        while ($row = $res_email->fetch_assoc()) $recipient_emails[] = $row['email'];
                    }
                    $recipient_emails = array_unique($recipient_emails);

                    // C. COMPOSE & SEND
                    if (!empty($recipient_emails)) {
                        $mail = new PHPMailer(true);
                        
                        // --- SMTP CONFIGURATION (UPDATE THIS SECTION) ---
                        $mail->isSMTP();
                        $mail->Host       = 'smtp.gmail.com';             
                        $mail->SMTPAuth   = true;                                 
                        $mail->Username   = 'joeanmarkhiolin@gmail.com'; // REPLACE WITH YOUR EMAIL
                        $mail->Password   = 'lcjaaaqkemfrijiz';    // REPLACE WITH APP PASSWORD
                        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;       
                        $mail->Port       = 587;                                  

                        $mail->setFrom('no-reply@geotrack.com', 'GeoTrack System'); // REPLACE SENDER
                        $mail->addReplyTo($_SESSION['email'] ?? 'no-reply@geotrack.com', $teacher_name);

                        // BCC for Privacy
                        foreach ($recipient_emails as $email) {
                            $mail->addBCC($email);
                        }

                        // --- EMAIL TEMPLATE ---
                        $mail->isHTML(true);
                        $mail->Subject = "[GeoTrack] New Post: $subject_display";
                        
                        $primaryColor = "#b51a00"; // Maroon
                        $secondaryColor = "#ebb800"; // Gold
                        $bgColor = "#f4f4f4";

                        $mail->Body = "
                        <!DOCTYPE html>
                        <html>
                        <head>
                            <meta charset='utf-8'>
                            <style>
                                body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; background-color: $bgColor; margin: 0; padding: 0; }
                                .container { max-width: 600px; margin: 20px auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
                                .header { background-color: $primaryColor; padding: 30px 20px; text-align: center; color: #ffffff; }
                                .header h1 { margin: 0; font-size: 24px; letter-spacing: 2px; font-weight: 800; text-transform: uppercase; }
                                .sub-header { background-color: $secondaryColor; color: #000; padding: 8px; text-align: center; font-weight: bold; font-size: 13px; letter-spacing: 1px; text-transform: uppercase; }
                                .content { padding: 30px; color: #333333; line-height: 1.6; }
                                .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 25px; font-size: 14px; border: 1px solid #eee; }
                                .meta-table td { padding: 12px; border-bottom: 1px solid #eee; }
                                .meta-label { font-weight: bold; color: #666; width: 30%; background-color: #f9f9f9; }
                                .announcement-box { background-color: #ffffff; border-left: 4px solid $primaryColor; padding: 20px; margin: 20px 0; box-shadow: 0 2px 5px rgba(0,0,0,0.05); }
                                .cta-button { display: inline-block; padding: 14px 28px; background-color: $primaryColor; color: #ffffff !important; text-decoration: none; border-radius: 50px; font-weight: bold; font-size: 14px; margin-top: 25px; transition: background 0.3s; }
                                .footer { background-color: #f1f1f1; padding: 20px; text-align: center; font-size: 11px; color: #888; border-top: 1px solid #e5e5e5; }
                            </style>
                        </head>
                        <body>
                            <div class='container'>
                                <div class='header'>
                                    <h1>GEOTRACK</h1>
                                </div>
                                <div class='sub-header'>New Announcement</div>

                                <div class='content'>
                                    <p style='font-size: 16px; margin-bottom: 20px;'>Hello Student,</p>
                                    <p>Your teacher, <strong>$teacher_name</strong>, has posted a new announcement.</p>
                                    
                                    <table class='meta-table'>
                                        <tr><td class='meta-label'>Subject</td><td><strong>$subject_display</strong></td></tr>
                                        <tr><td class='meta-label'>Type</td><td>$type</td></tr>
                                        <tr><td class='meta-label'>Posted</td><td>$formatted_date</td></tr>
                                    </table>

                                    $due_display

                                    <h2 style='color: #333; font-size: 20px; margin-top: 0;'>$title</h2>
                                    <div class='announcement-box'>
                                        $content
                                    </div>

                                    <div style='text-align: center;'>
                                        <a href='https://academicgeotrack.free.nf' class='cta-button'>View Full Announcement</a>
                                    </div>
                                </div>

                                <div class='footer'>
                                    <p>You received this email because you are enrolled in $subject_display.</p>
                                    <p>&copy; " . date('Y') . " GeoTrack System. All rights reserved.</p>
                                </div>
                            </div>
                        </body>
                        </html>
                        ";
                        
                        $mail->AltBody = "New Announcement in $subject_display\n\nTitle: $title\nTeacher: $teacher_name\n\n$content\n\nLog in to check details.";
                        
                        $mail->send();
                    }
                } catch (Exception $e) {
                    error_log("Email Error: " . $mail->ErrorInfo);
                    // Append small error note to session but don't stop flow
                    $_SESSION['alert_message'] .= " (Note: Email notification failed)";
                }
            }

            $_SESSION['alert_type'] = "success"; $_SESSION['alert_message'] = "Announcement posted & emailed successfully!";
        } else { 
            $_SESSION['alert_type'] = "error"; $_SESSION['alert_message'] = "DB Error: " . $stmt->error;
        }
        header("Location: $redirect_url"); exit();
    }

    // 2. Update 
    if (isset($_POST['update_announcement'])) {
        $id = $_POST['announcement_id'];
        $title = trim($_POST['edit_title']);
        $content = $_POST['edit_content']; 
        $type = $_POST['edit_announcement_type'];
        $publish_date = $_POST['edit_publish_date'];
        
        $due_date = null;
        $allow_subs = 0;
        if($type === 'Assessment / Exam') {
            $allow_subs = 1;
            if(!empty($_POST['edit_due_date']) && !empty($_POST['edit_due_time'])) {
                $due_date = $_POST['edit_due_date'] . ' ' . $_POST['edit_due_time'];
            }
        }
        $subject_id = $_POST['edit_subject_id']; 
        $sql = "UPDATE announcements SET title=?, content=?, announcement_type=?, publish_date=?, due_date=?, allow_submissions=?, subject_id=? WHERE id=?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("sssssiii", $title, $content, $type, $publish_date, $due_date, $allow_subs, $subject_id, $id);
        
        if ($stmt->execute()) { 
            if(!empty($_FILES['edit_attachments']['name'][0])) uploadAttachments($conn, $id, $_FILES['edit_attachments']);
            $_SESSION['alert_type'] = "success"; $_SESSION['alert_message'] = "Updated successfully!"; 
        } 
        header("Location: $redirect_url"); exit();
    }

    // 3. Archive/Delete
    if (isset($_POST['archive_announcement']) || isset($_POST['unarchive_announcement'])) {
        $id = $_POST['announcement_id'];
        $st = isset($_POST['archive_announcement']) ? 'Archived' : 'Active';
        $conn->query("UPDATE announcements SET status='$st' WHERE id=$id");
        header("Location: $redirect_url"); exit();
    }
    if (isset($_POST['delete_announcement'])) {
        $id = (int)$_POST['announcement_id'];
        $res = $conn->query("SELECT file_path FROM announcement_attachments WHERE announcement_id = $id");
        while($row = $res->fetch_assoc()) { if(file_exists($row['file_path'])) unlink($row['file_path']); }
        $conn->query("DELETE FROM announcements WHERE id = $id");
        $_SESSION['alert_type'] = "success"; $_SESSION['alert_message'] = "Deleted successfully.";
        header("Location: $redirect_url"); exit();
    }
}

// --- FETCH LIST ---
$status_filter = $_GET['status_filter'] ?? 'Active';
$year_filter = $_GET['year_filter'] ?? '';
$section_filter = $_GET['section_filter'] ?? '';

$sql = "SELECT a.*, s.subject_code, s.subject_name, y.year_name, sec.section_name,
        (SELECT COUNT(*) FROM announcement_submissions sub WHERE sub.announcement_id = a.id) as submission_count,
        (SELECT COUNT(*) FROM announcement_attachments att WHERE att.announcement_id = a.id) as attachment_count,
        (SELECT COUNT(*) FROM announcement_specific_recipients asr WHERE asr.announcement_id = a.id) as specific_count
    FROM announcements a
    LEFT JOIN subjects s ON a.subject_id = s.id
    LEFT JOIN years y ON a.link_year_id = y.id
    LEFT JOIN sections sec ON a.link_section_id = sec.id
    WHERE a.created_by = ? ";

if ($status_filter !== 'All') $sql .= " AND a.status = '$status_filter'";
if (!empty($year_filter)) $sql .= " AND a.link_year_id = " . (int)$year_filter;
if (!empty($section_filter)) $sql .= " AND a.link_section_id = " . (int)$section_filter;

$sql .= " ORDER BY a.publish_date DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$announcements = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

function getBadgeStyle($type) {
    switch ($type) {
        case 'Assessment / Exam': return 'background-color: #fee2e2; color: #991b1b;'; 
        case 'Schedule Update': return 'background-color: #e0f2fe; color: #075985;'; 
        case 'Important Notice': return 'background-color: #fae8ff; color: #86198f;'; 
        case 'Requirement / Instruction': return 'background-color: #fef3c7; color: #92400e;'; 
        default: return 'background-color: #f1f5f9; color: #475569;';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Announcements - GeoTrack</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link href="https://cdn.quilljs.com/1.3.6/quill.snow.css" rel="stylesheet">
    
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    
    <style>
        :root {
            --primary-color: #b51a00;
            --primary-hover: #901500;
            --secondary-color: #ebb800;
            --secondary-hover: #d1a300;
            --bg-color: #f8fafc;
            --text-dark: #1e293b;
            --text-muted: #64748b;
            --border-color: #e2e8f0;
            --radius-md: 12px;
            --radius-lg: 16px;
        }

        body { background-color: var(--bg-color); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-dark); overflow-x: hidden; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; } }

        /* Navbar Refinements */
        .navbar { background: white; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.02); border-bottom: 1px solid var(--border-color); }
        .search-wrapper { position: relative; width: 100%; max-width: 320px; }
        .search-input { width: 100%; padding: 10px 15px 10px 42px; border-radius: 50px; border: 1px solid var(--border-color); background: #f1f5f9; font-size: 0.95rem; transition: all 0.2s; }
        .search-input:focus { background: white; border-color: var(--primary-color); outline: none; box-shadow: 0 0 0 3px rgba(181, 26, 0, 0.1); }
        .search-icon { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: var(--text-muted); }
        .filter-select { border-radius: 8px; border-color: var(--border-color); color: var(--text-dark); cursor: pointer; }

        /* Buttons */
        .btn-maroon { background-color: var(--primary-color); color: white; border: none; font-weight: 600; transition: all 0.2s; }
        .btn-maroon:hover { background-color: var(--primary-hover); color: white; transform: translateY(-1px); box-shadow: 0 4px 12px rgba(181, 26, 0, 0.2); }
        .btn-gold { background-color: var(--secondary-color); color: #000; border: none; font-weight: 600; transition: all 0.2s; }
        .btn-gold:hover { background-color: var(--secondary-hover); transform: translateY(-1px); box-shadow: 0 4px 12px rgba(235, 184, 0, 0.2); }

        /* Table Card UI */
        .table-card { background: white; border-radius: var(--radius-lg); border: 1px solid var(--border-color); box-shadow: 0 10px 15px -3px rgba(0,0,0,0.05); overflow: hidden; padding: 0.5rem; }
        .table { margin-bottom: 0; border-collapse: separate; border-spacing: 0 8px; }
        .table thead th { background-color: transparent; color: var(--text-muted); font-weight: 700; text-transform: uppercase; font-size: 0.75rem; letter-spacing: 0.5px; border-bottom: none; padding: 1rem 1.5rem; }
        .table tbody tr { background-color: #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.02); transition: all 0.2s; }
        .table tbody tr:hover { transform: translateY(-2px); box-shadow: 0 4px 10px rgba(0,0,0,0.06); z-index: 1; position: relative; }
        .table tbody td { padding: 1.25rem 1.5rem; vertical-align: middle; border-top: 1px solid var(--border-color); border-bottom: 1px solid var(--border-color); font-size: 0.95rem; }
        .table tbody td:first-child { border-left: 1px solid var(--border-color); border-top-left-radius: var(--radius-md); border-bottom-left-radius: var(--radius-md); }
        .table tbody td:last-child { border-right: 1px solid var(--border-color); border-top-right-radius: var(--radius-md); border-bottom-right-radius: var(--radius-md); }

        /* Badges */
        .badge-type { display: inline-block; padding: 6px 12px; border-radius: 6px; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.3px; margin-top: 6px; }
        .badge-target { background-color: #f1f5f9; color: var(--text-dark); padding: 6px 10px; border-radius: 6px; font-size: 0.85rem; font-weight: 600; display: inline-flex; align-items: center; border: 1px solid var(--border-color); }
        .status-badge { display: inline-flex; align-items: center; font-weight: 700; font-size: 0.8rem; padding: 6px 12px; border-radius: 50px; }
        .status-active { background-color: #ecfdf5; color: #059669; border: 1px solid #d1fae5; }
        .status-archived { background-color: #f1f5f9; color: var(--text-muted); border: 1px solid var(--border-color); }
        .status-dot { height: 8px; width: 8px; border-radius: 50%; display: inline-block; margin-right: 6px; }

        /* Action Buttons in Table */
        .table td .btn-group-sm { display: flex; gap: 6px; justify-content: flex-end; }
        .table td .btn-icon { width: 36px; height: 36px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; transition: all 0.2s; background: #fff; }
        .table td .btn-icon:hover { background: #f8fafc; transform: translateY(-2px); }

        /* Modals */
        .modal-content { border-radius: var(--radius-lg); border: none; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04); }
        .modal-header-maroon { background: linear-gradient(135deg, var(--primary-color), #8a1200); color: white; padding: 1.5rem; border-top-left-radius: var(--radius-lg); border-top-right-radius: var(--radius-lg); border-bottom: none; }
        .modal-title { font-weight: 700; font-size: 1.25rem; letter-spacing: -0.5px; }
        
        .form-label { color: var(--text-dark); font-weight: 600; font-size: 0.9rem; margin-bottom: 0.5rem; }
        .form-control, .form-select { border: 1px solid var(--border-color); padding: 0.65rem 1rem; border-radius: 8px; font-size: 0.95rem; background-color: #f8fafc; transition: all 0.2s; }
        .form-control:focus, .form-select:focus { background-color: #fff; border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(181, 26, 0, 0.1); }
        
        /* Quill Editors */
        .ql-container { border-bottom-left-radius: 8px; border-bottom-right-radius: 8px; background: white; font-family: 'Plus Jakarta Sans', sans-serif; font-size: 1rem; height: 180px; border-color: var(--border-color) !important; }
        .ql-toolbar { border-top-left-radius: 8px; border-top-right-radius: 8px; background: #f8fafc; border-color: var(--border-color) !important; padding: 10px !important; }
        
        .due-date-container { background-color: #fffbeb; border: 1px dashed var(--secondary-color); padding: 15px; border-radius: 8px; display: none; margin-bottom: 1rem; }

        /* File Chips */
        .file-chip { display: inline-flex; align-items: center; background: #fff; padding: 8px 14px; border-radius: 8px; font-size: 0.85rem; margin-right: 8px; margin-bottom: 8px; border: 1px solid var(--border-color); box-shadow: 0 1px 2px rgba(0,0,0,0.05); transition: all 0.2s; }
        .file-chip:hover { background: #f1f5f9; border-color: #cbd5e1; transform: translateY(-1px); }
        .file-chip a { text-decoration: none; color: var(--text-dark); font-weight: 600; }
        .file-chip i.fa-file-alt { color: var(--primary-color); margin-right: 8px; }
        
        /* View Modal Tabs */
        .nav-tabs { border-bottom: 2px solid var(--border-color); padding: 0 1.5rem; background: #f8fafc; }
        .nav-tabs .nav-link { color: var(--text-muted); border: none; font-weight: 600; padding: 1rem 1.5rem; transition: all 0.2s; margin-bottom: -2px; border-bottom: 2px solid transparent; }
        .nav-tabs .nav-link:hover { color: var(--primary-color); background: transparent; }
        .nav-tabs .nav-link.active { color: var(--primary-color); border-bottom: 2px solid var(--primary-color); background: transparent; }

        /* Submission Items */
        .submission-item { border: 1px solid var(--border-color); border-radius: var(--radius-md); margin-bottom: 1rem; background: white; box-shadow: 0 2px 4px rgba(0,0,0,0.02); overflow: hidden; }
        .submission-header { background: #f8fafc; padding: 1rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; }
        .submission-body { padding: 1.25rem; }
        .submission-footer { background: #fff; padding: 0.75rem 1rem; border-top: 1px solid #f1f5f9; }
        
        /* Conversational UI Comments */
        .comment-section-collapsed { display: none; padding: 1.25rem; background: #f8fafc; border-top: 1px solid var(--border-color); }
        .comment-thread { margin-bottom: 1rem; max-height: 350px; overflow-y: auto; padding-right: 5px; display: flex; flex-direction: column; gap: 12px; }
        
        .comment-box { padding: 12px 16px; border-radius: 16px; max-width: 85%; position: relative; font-size: 0.95rem; line-height: 1.4; }
        /* Student Comment */
        .comment-student { background: #fff; border: 1px solid var(--border-color); align-self: flex-start; border-bottom-left-radius: 4px; box-shadow: 0 1px 2px rgba(0,0,0,0.05); }
        /* Teacher Comment */
        .comment-teacher { background: var(--primary-color); color: #fff; align-self: flex-end; border-bottom-right-radius: 4px; box-shadow: 0 2px 6px rgba(181, 26, 0, 0.2); }
        /* Private Comment */
        .comment-private { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; align-self: flex-end; border-bottom-right-radius: 4px; }
        
        .comment-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; font-size: 0.75rem; opacity: 0.9; }
        .comment-student .comment-author { font-weight: 700; color: var(--text-dark); }
        .comment-teacher .comment-author { font-weight: 700; color: #fff; }
        .comment-private .comment-author { font-weight: 700; color: #92400e; }
        
        .badge-private { font-size: 0.65rem; background: #f59e0b; color: #fff; padding: 2px 6px; border-radius: 4px; margin-left: 6px; text-transform: uppercase; letter-spacing: 0.5px; }
        
        .comment-actions { position: absolute; top: -10px; right: 10px; display: none; gap: 4px; background: #fff; padding: 4px; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); border: 1px solid var(--border-color); }
        .comment-box:hover .comment-actions { display: flex; }
        .btn-comment-action { width: 24px; height: 24px; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; color: var(--text-muted); cursor: pointer; border-radius: 4px; transition: all 0.2s; }
        .btn-comment-action:hover { background: #f1f5f9; color: var(--primary-color); }
        
        .add-comment-area { background: #fff; padding: 1rem; border-radius: var(--radius-md); border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.02); }
        .add-comment-area textarea { width: 100%; border: none; padding: 0.5rem; font-size: 0.95rem; resize: none; background: transparent; }
        .add-comment-area textarea:focus { outline: none; }
        .add-comment-footer { display: flex; justify-content: space-between; align-items: center; border-top: 1px solid #f1f5f9; padding-top: 0.5rem; margin-top: 0.5rem; }

        /* Select2 Fixes */
        .select2-container { width: 100% !important; z-index: 9999; }
        .select2-selection { border-radius: 8px !important; border: 1px solid var(--border-color) !important; padding: 6px !important; background-color: #f8fafc !important; }
        .select2-container--focus .select2-selection { border-color: var(--primary-color) !important; box-shadow: 0 0 0 3px rgba(181, 26, 0, 0.1) !important; }
        .select2-container--bootstrap-5 .select2-dropdown { z-index: 1056; border-radius: 8px; border-color: var(--border-color); box-shadow: 0 10px 15px rgba(0,0,0,0.1); }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'sidebar.php'; ?>
    <div id="page-content-wrapper">
        
        <nav class="navbar navbar-light px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100 gap-3">
                <button class="btn btn-light d-md-none rounded-circle shadow-sm" id="menu-toggle"><i class="fas fa-bars"></i></button>
                <form method="GET" class="d-flex gap-2">
                    <select name="status_filter" class="form-select filter-select shadow-sm" onchange="this.form.submit()" style="min-width: 140px;">
                        <option value="Active" <?= $status_filter == 'Active' ? 'selected' : '' ?>>Active</option>
                        <option value="Archived" <?= $status_filter == 'Archived' ? 'selected' : '' ?>>Archived</option>
                        <option value="All" <?= $status_filter == 'All' ? 'selected' : '' ?>>All Posts</option>
                    </select>
                    
                    <select name="year_filter" class="form-select filter-select shadow-sm d-none d-sm-block" onchange="this.form.submit()" style="min-width: 140px;">
                        <option value="">All Years</option>
                        <?php foreach($all_years as $y): ?>
                            <option value="<?= $y['id'] ?>" <?= $year_filter == $y['id'] ? 'selected' : '' ?>><?= htmlspecialchars($y['year_name']) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <select name="section_filter" class="form-select filter-select shadow-sm d-none d-sm-block" onchange="this.form.submit()" style="min-width: 140px;">
                        <option value="">All Sections</option>
                        <?php foreach($all_sections as $s): ?>
                            <option value="<?= $s['id'] ?>" <?= $section_filter == $s['id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['section_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <div class="search-wrapper d-none d-md-block ms-3">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search announcements...">
                </div>
                <div class="ms-auto d-flex align-items-center gap-3">
                    <span class="fw-bold text-dark d-none d-md-block"><?= htmlspecialchars($teacher_name) ?></span>
                    <div class="rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 42px; height: 42px; background-color: var(--primary-color); color: white; border: 2px solid #fff; box-shadow: 0 2px 5px rgba(0,0,0,0.1);">
                        <?= strtoupper(substr($teacher_name, 0, 1)) ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-3">
                <div>
                    <h2 class="fw-bold text-dark m-0" style="letter-spacing: -0.5px;">Announcements</h2>
                    <p class="text-muted small m-0 mt-1">Manage posts, updates, and view student submissions.</p>
                </div>
                <button class="btn btn-maroon px-4 py-2.5 rounded-pill shadow-sm" data-bs-toggle="modal" data-bs-target="#createAnnouncementModal">
                    <i class="fas fa-plus me-2"></i> Create New
                </button>
            </div>

            <div class="table-card p-3">
                <div class="table-responsive">
                    <table class="table table-hover" id="announcementTable">
                        <thead>
                            <tr>
                                <th style="width: 30%;">Title & Type</th>
                                <th style="width: 25%;">Target Scope</th>
                                <th>Schedule</th>
                                <th>Attachments</th>
                                <th>Status</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($announcements) > 0): ?>
                                <?php foreach ($announcements as $ann): 
                                    $target = $ann['subject_code'];
                                    
                                    if ($ann['specific_count'] > 0) {
                                        $target .= " • <span class='text-primary fw-bold'>" . $ann['specific_count'] . " Recipient(s)</span>";
                                    } else {
                                        if ($ann['year_name']) $target .= " • " . $ann['year_name'];
                                        if ($ann['section_name']) $target .= " • " . $ann['section_name'];
                                        if (!$ann['year_name'] && !$ann['section_name']) $target .= " • All Sections";
                                    }
                                    
                                    $isActive = $ann['status'] === 'Active';
                                    
                                    $dueDateHtml = '';
                                    if($ann['due_date']) {
                                        $dueTimestamp = strtotime($ann['due_date']);
                                        $currentTimestamp = time();
                                        $formattedDue = date('M d, h:i A', $dueTimestamp);
                                        
                                        if ($dueTimestamp < $currentTimestamp) {
                                            $dueDateHtml = '<div class="small text-danger fw-bold mt-1"><i class="fas fa-exclamation-circle me-1"></i> Due: ' . $formattedDue . '</div>';
                                        } else {
                                            $dueDateHtml = '<div class="small text-warning fw-bold mt-1" style="color: #d97706 !important;"><i class="far fa-clock me-1"></i> Due: ' . $formattedDue . '</div>';
                                        }
                                    }
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold text-dark mb-1" style="font-size: 1.05rem;"><?= htmlspecialchars($ann['title']) ?></div>
                                        <span class="badge-type" style="<?= getBadgeStyle($ann['announcement_type']) ?>"><?= htmlspecialchars($ann['announcement_type']) ?></span>
                                    </td>
                                    <td>
                                        <span class="badge-target"><i class="fas fa-users text-muted me-2"></i> <?= $target ?></span>
                                    </td>
                                    <td>
                                        <div class="small text-muted fw-medium"><i class="far fa-calendar-alt me-1"></i> Posted: <?= date('M d, Y', strtotime($ann['publish_date'])) ?></div>
                                        <?= $dueDateHtml ?>
                                    </td>
                                    <td>
                                        <div class="d-flex gap-2 align-items-center">
                                            <?php if($ann['attachment_count'] > 0): ?>
                                                <span class="badge bg-light text-dark border p-2"><i class="fas fa-paperclip text-muted me-1"></i> <?= $ann['attachment_count'] ?></span>
                                            <?php endif; ?>
                                            <?php if($ann['submission_count'] > 0): ?>
                                                <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 p-2"><i class="fas fa-file-upload me-1"></i> <?= $ann['submission_count'] ?> Subs</span>
                                            <?php endif; ?>
                                            <?php if($ann['attachment_count'] == 0 && $ann['submission_count'] == 0) echo '<span class="text-muted small fst-italic">-</span>'; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if($isActive): ?>
                                            <span class="status-badge status-active"><span class="status-dot bg-success"></span> Active</span>
                                        <?php else: ?>
                                            <span class="status-badge status-archived"><span class="status-dot bg-secondary"></span> Archived</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="btn-group-sm">
                                            <button class="btn btn-icon border" onclick="viewAnnouncement(<?= htmlspecialchars(json_encode($ann), ENT_QUOTES, 'UTF-8') ?>)" title="View"><i class="fas fa-eye text-primary"></i></button>
                                            <?php if($isActive): ?>
                                                <button class="btn btn-icon border" onclick="openEditModal(<?= htmlspecialchars(json_encode($ann), ENT_QUOTES, 'UTF-8') ?>)" title="Edit"><i class="fas fa-pen text-success"></i></button>
                                                <form method="POST" style="display:inline;">
                                                    <input type="hidden" name="archive_announcement" value="1">
                                                    <input type="hidden" name="announcement_id" value="<?= $ann['id'] ?>">
                                                    <button class="btn btn-icon border" title="Archive"><i class="fas fa-archive text-secondary"></i></button>
                                                </form>
                                            <?php else: ?>
                                                <form method="POST" style="display:inline;">
                                                    <input type="hidden" name="unarchive_announcement" value="1">
                                                    <input type="hidden" name="announcement_id" value="<?= $ann['id'] ?>">
                                                    <button class="btn btn-icon border" title="Unarchive"><i class="fas fa-box-open text-warning"></i></button>
                                                </form>
                                            <?php endif; ?>
                                            
                                            <button class="btn btn-icon border" onclick="confirmDelete(<?= $ann['id'] ?>)" title="Delete"><i class="fas fa-trash text-danger"></i></button>
                                            <form id="deleteForm_<?= $ann['id'] ?>" method="POST" style="display:none;">
                                                <input type="hidden" name="delete_announcement" value="1">
                                                <input type="hidden" name="announcement_id" value="<?= $ann['id'] ?>">
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" class="text-center py-5">
                                        <div class="text-muted">
                                            <i class="fas fa-folder-open fa-3x mb-3 opacity-50"></i>
                                            <h5 class="fw-bold">No Announcements Found</h5>
                                            <p class="small">There are currently no announcements matching your filters.</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="createAnnouncementModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header-maroon">
                <h5 class="modal-title"><i class="fas fa-bullhorn me-2 opacity-75"></i> New Announcement</h5>
                <button type="button" class="btn-close btn-close-white opacity-75" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <form action="" method="POST" enctype="multipart/form-data" id="createForm" class="h-100 d-flex flex-column">
                    <input type="hidden" name="create_announcement" value="1">
                    <div class="p-4">
                        <div class="row g-4">
                            <div class="col-md-4">
                                <label class="form-label">Subject</label>
                                <select name="subject_id" id="create_subject_id" class="form-select" onchange="loadStudents()" required>
                                    <option value="">Select Subject</option>
                                    <?php foreach($my_subjects as $s) echo "<option value='{$s['id']}'>{$s['subject_code']}</option>"; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Type</label>
                                <select name="announcement_type" id="create_type" class="form-select" onchange="toggleDueFields('create')">
                                    <?php foreach($announcement_types as $t) echo "<option value='$t'>$t</option>"; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Section(s) <small class="text-muted fw-normal">(Optional)</small></label>
                                <select name="link_section_id[]" id="create_section_id" class="form-select" multiple="multiple" style="width: 100%;" onchange="loadStudents()">
                                    <?php foreach($all_sections as $s) echo "<option value='{$s['id']}'>{$s['section_name']}</option>"; ?>
                                </select>
                            </div>

                            <div class="col-12 mt-2">
                                <label class="form-label d-block text-secondary">Target Audience</label>
                                <div class="bg-light p-3 rounded-3 border">
                                    <div class="form-check form-check-inline me-4">
                                        <input class="form-check-input" type="radio" name="target_mode" id="target_all" value="all" checked onchange="toggleStudentList()">
                                        <label class="form-check-label fw-medium" for="target_all">Whole Class / Selected Sections</label>
                                    </div>
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="radio" name="target_mode" id="target_specific" value="specific" onchange="toggleStudentList()">
                                        <label class="form-check-label fw-medium" for="target_specific">Specific Student(s)</label>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 mt-3" id="student_list_container" style="display:none;">
                                <label class="form-label">Search and Select Students</label>
                                <select class="form-select" id="student_select2" name="specific_students[]" multiple="multiple" style="width: 100%;">
                                    </select>
                                <div class="form-text text-muted"><i class="fas fa-info-circle me-1"></i> Start typing a name to search. You can select multiple students.</div>
                            </div>

                            <div class="col-12 mt-2">
                                <div class="due-date-container" id="create_due_container">
                                    <div class="row align-items-center g-3">
                                        <div class="col-md-4"><label class="fw-bold text-dark mb-0"><i class="fas fa-clock text-warning me-2"></i> Assessment Deadline:</label></div>
                                        <div class="col-md-4"><input type="date" name="due_date" class="form-control"></div>
                                        <div class="col-md-4"><input type="time" name="due_time" class="form-control" value="23:59"></div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12">
                                <label class="form-label">Title</label>
                                <input type="text" name="title" class="form-control" placeholder="e.g., Midterm Exam Schedule" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Content</label>
                                <input type="hidden" name="content" id="create_content_hidden">
                                <div id="create_editor"></div>
                            </div>

                            <div class="col-12"><hr class="text-muted my-2"></div>
                            
                            <div class="col-md-6">
                                <label class="form-label">Publish Date</label>
                                <input type="date" name="publish_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Attach Materials</label>
                                <input type="file" name="attachments[]" class="form-control bg-white" multiple>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer bg-light border-0 px-4 py-3">
                <button type="button" class="btn btn-light border px-4 rounded-pill fw-medium" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" form="createForm" class="btn btn-maroon px-5 rounded-pill fw-bold"><i class="fas fa-paper-plane me-2"></i> Post & Email</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="editAnnouncementModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header-maroon">
                <h5 class="modal-title"><i class="fas fa-edit me-2 opacity-75"></i> Edit Announcement</h5>
                <button type="button" class="btn-close btn-close-white opacity-75" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <form action="" method="POST" enctype="multipart/form-data" id="editForm" class="h-100 d-flex flex-column">
                    <input type="hidden" name="update_announcement" value="1">
                    <input type="hidden" name="announcement_id" id="edit_id">
                    <div class="p-4">
                        <div class="row g-4">
                            <div class="col-md-6">
                                <label class="form-label">Subject</label>
                                <select name="edit_subject_id" id="edit_subject_id" class="form-select" required>
                                    <?php foreach($my_subjects as $s) echo "<option value='{$s['id']}'>{$s['subject_code']}</option>"; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Type</label>
                                <select name="edit_announcement_type" id="edit_type" class="form-select" onchange="toggleDueFields('edit')">
                                    <?php foreach($announcement_types as $t) echo "<option value='$t'>$t</option>"; ?>
                                </select>
                            </div>
                            
                            <div class="col-12 mt-2">
                                <div class="due-date-container" id="edit_due_container">
                                    <div class="row align-items-center g-3">
                                        <div class="col-md-4"><label class="fw-bold text-dark mb-0"><i class="fas fa-clock text-warning me-2"></i> Update Deadline:</label></div>
                                        <div class="col-md-4"><input type="date" name="edit_due_date" id="edit_due_date" class="form-control"></div>
                                        <div class="col-md-4"><input type="time" name="edit_due_time" id="edit_due_time" class="form-control"></div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12">
                                <label class="form-label">Title</label>
                                <input type="text" name="edit_title" id="edit_title" class="form-control" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Content</label>
                                <input type="hidden" name="edit_content" id="edit_content_hidden">
                                <div id="edit_editor"></div>
                            </div>

                            <div class="col-12"><hr class="text-muted my-2"></div>

                            <div class="col-md-6">
                                <label class="form-label">Publish Date</label>
                                <input type="date" name="edit_publish_date" id="edit_publish_date" class="form-control" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Add Attachments</label>
                                <input type="file" name="edit_attachments[]" class="form-control bg-white" multiple>
                                <div id="current_attachments_list" class="mt-3 d-flex flex-wrap"></div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer bg-light border-0 px-4 py-3">
                <button type="button" class="btn btn-light border px-4 rounded-pill fw-medium" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" form="editForm" class="btn btn-gold px-5 rounded-pill"><i class="fas fa-save me-2"></i> Update Post</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="viewAnnouncementModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header-maroon pb-4">
                <div class="w-100 pe-4">
                    <h4 class="modal-title mb-2 text-white" id="view_title" style="line-height: 1.3;"></h4>
                    <div class="d-flex align-items-center gap-3 text-white opacity-75 small">
                        <span id="view_meta"><i class="far fa-calendar-alt me-1"></i></span>
                        <span id="view_due" class="bg-white bg-opacity-25 px-2 py-1 rounded"></span>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-4" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0 bg-light">
                <ul class="nav nav-tabs pt-3" id="viewTabs" role="tablist">
                    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#details-tab"><i class="fas fa-align-left me-2"></i> Overview</button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#submissions-tab"><i class="fas fa-user-graduate me-2"></i> Student Submissions</button></li>
                </ul>
                <div class="tab-content">
                    <div class="tab-pane fade show active p-4 bg-white" id="details-tab">
                        <div id="view_content" class="mb-5 ql-editor text-dark" style="border:none; padding:0; min-height: 100px; font-size: 1.05rem; line-height: 1.7;"></div>
                        
                        <div class="bg-light p-4 rounded-3 border">
                            <h6 class="fw-bold text-secondary small text-uppercase mb-3"><i class="fas fa-paperclip me-2"></i> Attached Materials</h6>
                            <div id="view_attachments" class="d-flex flex-wrap"></div>
                        </div>
                    </div>
                    <div class="tab-pane fade p-4" id="submissions-tab">
                        <div id="submissions_list"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-white border-top px-4 py-3">
                <button type="button" class="btn btn-light border px-4 rounded-pill fw-medium" data-bs-dismiss="modal">Close Window</button>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.quilljs.com/1.3.6/quill.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
    $(document).ready(function() {
        // Initialize Multi-select Sections
        $('#create_section_id').select2({
            theme: "bootstrap-5",
            placeholder: "Select Sections (Leave empty for all)",
            closeOnSelect: false,
            allowClear: true,
            dropdownParent: $('#createAnnouncementModal'),
            templateResult: function(data) {
                if (!data.id) return data.text;
                return $('<span><i class="far fa-square me-2 text-muted"></i>' + data.text + '</span>');
            }
        });

        // Initialize Student Select
        $('#student_select2').select2({
            theme: "bootstrap-5",
            placeholder: "Search for a student...",
            closeOnSelect: false,
            allowClear: true,
            dropdownParent: $('#createAnnouncementModal')
        });
    });

    // Quill Editors
    var tb = [
        ['bold', 'italic', 'underline', 'strike'], 
        [{'list':'ordered'}, {'list':'bullet'}],
        [{'color': []}, {'background': []}],
        ['link', 'clean']
    ];
    var quillCreate = new Quill('#create_editor', { theme: 'snow', modules: { toolbar: tb }, placeholder: 'Write your announcement details here...' });
    var quillEdit = new Quill('#edit_editor', { theme: 'snow', modules: { toolbar: tb } });

    document.getElementById('createForm').onsubmit = () => { document.getElementById('create_content_hidden').value = quillCreate.root.innerHTML; };
    document.getElementById('editForm').onsubmit = () => { document.getElementById('edit_content_hidden').value = quillEdit.root.innerHTML; };

    function toggleDueFields(mode) {
        let val = document.getElementById(mode + '_type').value;
        let container = document.getElementById(mode + '_due_container');
        if(val === 'Assessment / Exam') {
            $(container).slideDown();
        } else {
            $(container).slideUp();
        }
        let req = (val === 'Assessment / Exam');
        if(mode === 'create') container.querySelectorAll('input').forEach(i => i.required = req);
    }

    function toggleStudentList() {
        let isSpecific = document.getElementById('target_specific').checked;
        if(isSpecific) {
            $('#student_list_container').slideDown();
            loadStudents();
        } else {
            $('#student_list_container').slideUp();
        }
    }

    function loadStudents() {
        let isSpecific = document.getElementById('target_specific').checked;
        let subId = document.getElementById('create_subject_id').value;
        let secIds = $('#create_section_id').val();
        let $select = $('#student_select2');

        if (!subId) {
            $select.empty().trigger('change');
            return;
        }

        let url = `manage_announcements.php?fetch_students=1&subject_id=${subId}`;
        if(secIds && secIds.length > 0) {
            secIds.forEach(id => url += `&section_id[]=${id}`);
        }

        fetch(url)
            .then(r => r.json())
            .then(data => {
                $select.empty();
                if (data.length > 0) {
                    data.forEach(s => {
                        let option = new Option(`${s.full_name} (${s.school_id})`, s.id, false, false);
                        $select.append(option);
                    });
                }
                $select.trigger('change');
            })
            .catch(err => console.error('Error loading students:', err));
    }

    // --- View Logic with UI Improvements ---
    function viewAnnouncement(data) {
        document.getElementById('view_title').innerText = data.title;
        document.getElementById('view_meta').innerHTML = `<i class="far fa-calendar-alt me-1"></i> Posted on ${new Date(data.publish_date).toLocaleDateString()}`;
        
        let dueElem = document.getElementById('view_due');
        if(data.due_date) {
            dueElem.innerHTML = `<i class="fas fa-exclamation-circle text-warning me-1"></i> Due: ${new Date(data.due_date).toLocaleString([], {month:'short', day:'numeric', hour:'2-digit', minute:'2-digit'})}`;
            dueElem.style.display = 'inline-block';
        } else {
            dueElem.style.display = 'none';
        }

        document.getElementById('view_content').innerHTML = data.content;
        
        // Reset Tabs to Overview
        let triggerEl = document.querySelector('#viewTabs button[data-bs-target="#details-tab"]');
        bootstrap.Tab.getInstance(triggerEl)?.show() || new bootstrap.Tab(triggerEl).show();

        fetch(`manage_announcements.php?fetch_details=1&announcement_id=${data.id}`)
            .then(r => r.json())
            .then(res => {
                let attHtml = '';
                if(res.attachments.length === 0) attHtml = '<span class="text-muted small fst-italic">No files attached to this post.</span>';
                else res.attachments.forEach(f => {
                    attHtml += `<div class="file-chip"><a href="${f.file_path}" target="_blank"><i class="fas fa-file-alt"></i> ${f.file_name}</a></div>`;
                });
                document.getElementById('view_attachments').innerHTML = attHtml;

                let subHtml = '';
                if(res.students.length === 0) {
                    subHtml = `
                        <div class="text-center py-5 bg-white rounded border">
                            <i class="fas fa-user-slash fa-3x text-muted opacity-25 mb-3"></i>
                            <h6 class="fw-bold text-dark">No Students Found</h6>
                            <p class="text-muted small mb-0">There are no students assigned to this announcement.</p>
                        </div>`;
                } else {
                    res.students.forEach(s => {
                        let hasSubmission = s.submission_id ? true : false;
                        let submissionTime = hasSubmission ? new Date(s.submitted_at).toLocaleString() : 'No submission yet';
                        let badgeClass = hasSubmission ? 'bg-success bg-opacity-10 text-success border border-success border-opacity-25' : 'bg-light text-muted border';
                        let containerId = `comments_container_${s.real_student_id}`;
                        
                        let fileLink = '';
                        if (hasSubmission) {
                            fileLink = `
                            <div class="mt-3 bg-light p-3 rounded border">
                                <p class="small text-muted mb-2 fw-bold text-uppercase"><i class="fas fa-paperclip me-1"></i> Student File</p>
                                <a href="${s.file_path}" class="btn btn-sm btn-outline-primary fw-medium rounded-pill px-3" download>
                                    <i class="fas fa-download me-1"></i> Download File
                                </a>
                            </div>`;
                        }
                        
                        let commentIcon = s.comment_count > 0 ? '<i class="fas fa-comment-dots text-primary"></i>' : '<i class="far fa-comment"></i>';
                        let commentText = s.comment_count > 0 ? `<span class="fw-bold text-primary">Comments (${s.comment_count})</span>` : `Add Comment`;

                        subHtml += `
                            <div class="submission-item">
                                <div class="submission-header">
                                    <div class="d-flex align-items-center gap-3">
                                        <div class="bg-secondary bg-opacity-10 text-secondary rounded-circle d-flex justify-content-center align-items-center fw-bold" style="width: 40px; height: 40px;">
                                            ${s.full_name.charAt(0)}
                                        </div>
                                        <div>
                                            <strong class="d-block text-dark">${s.full_name}</strong>
                                            <small class="text-muted">${s.school_id}</small>
                                        </div>
                                    </div>
                                    <span class="badge ${badgeClass} p-2 rounded-pill"><i class="${hasSubmission ? 'fas fa-check-circle' : 'fas fa-clock'} me-1"></i> ${submissionTime}</span>
                                </div>
                                <div class="submission-body">
                                    <div class="mb-1">
                                        <strong class="text-dark small text-uppercase">Remarks / Notes:</strong> <br>
                                        <span class="${s.remarks ? 'text-dark' : 'text-muted fst-italic'}">${s.remarks ? s.remarks : 'None provided'}</span>
                                    </div>
                                    ${fileLink}
                                </div>
                                <div class="submission-footer">
                                     <button class="btn btn-sm btn-light border w-100 py-2 text-dark rounded-pill fw-medium transition" 
                                            onclick="toggleComments(${data.id}, ${s.real_student_id})">
                                        ${commentIcon} ${commentText}
                                    </button>
                                </div>
                                <div id="${containerId}" class="comment-section-collapsed">
                                    <div id="list_${containerId}" class="comment-thread">
                                        <div class="text-center text-muted small py-3"><i class="fas fa-spinner fa-spin me-2"></i> Loading comments...</div>
                                    </div>
                                    <div class="add-comment-area">
                                        <textarea id="input_${containerId}" rows="2" placeholder="Write a message to ${s.full_name.split(' ')[0]}..."></textarea>
                                        <div class="add-comment-footer">
                                            <div class="form-check form-switch small mb-0">
                                                <input class="form-check-input cursor-pointer" type="checkbox" id="private_${containerId}">
                                                <label class="form-check-label text-muted ms-1 cursor-pointer" for="private_${containerId}">Private Note (You only)</label>
                                            </div>
                                            <button class="btn btn-sm btn-maroon px-4 rounded-pill fw-bold" onclick="postInlineComment(${data.id}, ${s.real_student_id})"><i class="fas fa-paper-plane me-1"></i> Send</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        `;
                    });
                }
                document.getElementById('submissions_list').innerHTML = subHtml;
            });

        new bootstrap.Modal(document.getElementById('viewAnnouncementModal')).show();
    }

    function toggleComments(annId, studId) {
        let containerId = `comments_container_${studId}`;
        let container = $(`#${containerId}`);
        
        if(container.is(':visible')) {
            container.slideUp(200);
        } else {
            fetchComments(annId, studId);
            container.slideDown(200);
        }
    }

    function fetchComments(annId, studId) {
        let containerId = `comments_container_${studId}`;
        let list = document.getElementById(`list_${containerId}`);
        
        fetch(`manage_announcements.php?fetch_comments=1&announcement_id=${annId}&student_id=${studId}`)
            .then(r => r.json())
            .then(res => {
                let html = '';
                if(res.comments.length === 0) {
                    html = '<div class="text-center text-muted small py-2 fst-italic">No comments yet. Start the conversation!</div>'; 
                } else {
                    res.comments.forEach(c => {
                        let isTeacher = c.role === 'teacher';
                        let isPrivate = c.is_private == 1;
                        
                        let bubbleClass = 'comment-student';
                        if(isPrivate) bubbleClass = 'comment-private';
                        else if(isTeacher) bubbleClass = 'comment-teacher';

                        let badgeHtml = isPrivate ? '<span class="badge-private"><i class="fas fa-lock me-1"></i>Private</span>' : '';
                        
                        let actions = '';
                        if(c.author_user_id == res.current_user_id) {
                            actions = `
                            <div class="comment-actions">
                                <span class="btn-comment-action" onclick="editInlineComment(${c.id}, this, ${annId}, ${studId})" title="Edit"><i class="fas fa-pencil-alt"></i></span>
                                <span class="btn-comment-action text-danger" onclick="deleteInlineComment(${c.id}, ${annId}, ${studId})" title="Delete"><i class="fas fa-trash"></i></span>
                            </div>`;
                        }

                        html += `
                            <div class="comment-box ${bubbleClass}" id="box_comment_${c.id}">
                                ${actions}
                                <div class="comment-header">
                                    <span class="comment-author">${isTeacher ? 'You' : c.full_name} ${badgeHtml}</span>
                                    <span class="ms-3">${new Date(c.created_at).toLocaleString([], {month:'short', day:'numeric', hour:'2-digit', minute:'2-digit'})}</span>
                                </div>
                                <div id="text_comment_${c.id}" style="white-space: pre-wrap; word-break: break-word;">${c.comment}</div>
                            </div>
                        `;
                    });
                }
                list.innerHTML = html;
                // Scroll to bottom
                list.scrollTop = list.scrollHeight;
            });
    }

    function postInlineComment(annId, studId) {
        let containerId = `comments_container_${studId}`;
        let input = document.getElementById(`input_${containerId}`);
        let isPrivate = document.getElementById(`private_${containerId}`).checked ? 1 : 0;
        let comment = input.value.trim();
        
        if(!comment) return;

        let fd = new FormData();
        fd.append('add_comment', 1);
        fd.append('announcement_id', annId);
        fd.append('student_id', studId);
        fd.append('comment', comment);
        fd.append('is_private', isPrivate);

        fetch('manage_announcements.php', { method:'POST', body:fd })
            .then(r => r.json())
            .then(res => {
                if(res.success) {
                    input.value = '';
                    fetchComments(annId, studId);
                } else {
                    Swal.fire('Error', res.error, 'error');
                }
            });
    }

    function deleteInlineComment(id, annId, studId) {
        Swal.fire({
            title: 'Delete comment?', text: "This action cannot be undone.", icon: 'warning',
            showCancelButton: true, confirmButtonColor: '#b51a00', cancelButtonColor: '#6c757d', confirmButtonText: 'Delete'
        }).then((result) => {
            if (result.isConfirmed) {
                let fd = new FormData();
                fd.append('delete_comment', 1);
                fd.append('comment_id', id);
                fetch('manage_announcements.php', { method:'POST', body:fd })
                    .then(r=>r.json())
                    .then(res=>{
                        if(res.success) fetchComments(annId, studId);
                    });
            }
        });
    }

    function editInlineComment(id, btn, annId, studId) {
        let textDiv = document.getElementById(`text_comment_${id}`);
        let currentText = textDiv.innerText;
        let box = document.getElementById(`box_comment_${id}`);
        
        box.innerHTML = `
            <div class="bg-white p-2 rounded text-dark mt-1">
                <textarea class="form-control border-0 p-1 mb-2" id="edit_input_${id}" rows="2" style="font-size:0.9rem; resize:none;">${currentText}</textarea>
                <div class="d-flex justify-content-end gap-2">
                    <button class="btn btn-sm btn-light border px-3 rounded-pill" onclick="fetchComments(${annId}, ${studId})">Cancel</button>
                    <button class="btn btn-sm btn-maroon px-3 rounded-pill" onclick="saveEditedComment(${id}, ${annId}, ${studId})">Save</button>
                </div>
            </div>
        `;
    }

    function saveEditedComment(id, annId, studId) {
        let txt = document.getElementById(`edit_input_${id}`).value.trim();
        if(!txt) return;
        
        let fd = new FormData();
        fd.append('edit_comment', 1);
        fd.append('comment_id', id);
        fd.append('text', txt);
        
        fetch('manage_announcements.php', { method:'POST', body:fd })
            .then(r=>r.json())
            .then(res=>{
                if(res.success) fetchComments(annId, studId);
                else Swal.fire('Error', 'Update failed', 'error');
            });
    }

    function openEditModal(data) {
        document.getElementById('edit_id').value = data.id;
        document.getElementById('edit_title').value = data.title;
        document.getElementById('edit_type').value = data.announcement_type;
        document.getElementById('edit_subject_id').value = data.subject_id;
        quillEdit.root.innerHTML = data.content;
        document.getElementById('edit_publish_date').value = data.publish_date.split(' ')[0];

        if(data.due_date) {
            let parts = data.due_date.split(' ');
            document.getElementById('edit_due_date').value = parts[0];
            document.getElementById('edit_due_time').value = parts[1].substring(0,5);
        } else {
            document.getElementById('edit_due_date').value = '';
            document.getElementById('edit_due_time').value = '';
        }
        toggleDueFields('edit');

        fetch(`manage_announcements.php?fetch_details=1&announcement_id=${data.id}`)
            .then(r => r.json())
            .then(res => {
                let html = '';
                if(res.attachments.length === 0) html = '<span class="text-muted small">No attachments currently.</span>';
                res.attachments.forEach(f => {
                    html += `<div class="file-chip bg-light"><a href="${f.file_path}" target="_blank" class="me-2">${f.file_name}</a> <i class="fas fa-times-circle text-danger fs-6" style="cursor:pointer; opacity:0.8;" onclick="deleteFile(${f.id}, this)" title="Remove file" onmouseover="this.style.opacity=1" onmouseout="this.style.opacity=0.8"></i></div>`;
                });
                document.getElementById('current_attachments_list').innerHTML = html;
            });

        new bootstrap.Modal(document.getElementById('editAnnouncementModal')).show();
    }

    function deleteFile(id, el) {
        Swal.fire({
            title: 'Remove Attachment?', text: "This file will be permanently deleted.", icon: 'warning',
            showCancelButton: true, confirmButtonColor: '#b51a00', cancelButtonColor: '#6c757d', confirmButtonText: 'Yes, remove it'
        }).then((result) => {
            if (result.isConfirmed) {
                let fd = new FormData(); fd.append('delete_attachment', 1); fd.append('att_id', id);
                fetch('manage_announcements.php', { method:'POST', body:fd })
                    .then(r => r.text())
                    .then(t => { 
                        if(t==='ok') {
                            el.parentElement.remove();
                            // If empty, show message
                            if(document.getElementById('current_attachments_list').children.length === 0) {
                                document.getElementById('current_attachments_list').innerHTML = '<span class="text-muted small">No attachments currently.</span>';
                            }
                        } else {
                            Swal.fire('Error', 'Could not delete file.', 'error');
                        }
                    });
            }
        });
    }

    function confirmDelete(annId) {
        Swal.fire({
            title: 'Delete Post?', text: "This will permanently delete the announcement, files, and student submissions.", icon: 'warning',
            showCancelButton: true, confirmButtonColor: '#b51a00', cancelButtonColor: '#6c757d', confirmButtonText: 'Yes, delete it',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) document.getElementById('deleteForm_' + annId).submit();
        });
    }

    // Dynamic Search
    document.getElementById('searchInput').addEventListener('keyup', function() {
        let val = this.value.toLowerCase();
        let rows = document.querySelectorAll('#announcementTable tbody tr');
        let hasVisible = false;
        
        rows.forEach(r => {
            if(r.children.length > 1) { // Ignore the "No Announcements Found" row
                let text = r.innerText.toLowerCase();
                if(text.includes(val)) {
                    r.style.display = '';
                    hasVisible = true;
                } else {
                    r.style.display = 'none';
                }
            }
        });
    });

    // Alert Handling
    <?php if($alert_type): ?>
    const Toast = Swal.mixin({
        toast: true, position: 'top-end', showConfirmButton: false, timer: 3000, timerProgressBar: true
    });
    Toast.fire({ icon: '<?= $alert_type ?>', title: '<?= $alert_message ?>' });
    <?php endif; ?>
</script>
</body>
</html>
<?php $conn->close(); ?>