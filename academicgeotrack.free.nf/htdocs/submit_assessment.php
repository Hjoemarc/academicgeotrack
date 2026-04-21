<?php
// submit_assessment.php
session_start();
require_once 'connection_db.php';

// 1. Security Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    die("Unauthorized access.");
}

// 2. Fetch Student ID
$user_id = $_SESSION['user_id'];
$stmt = $conn->prepare("SELECT id FROM students WHERE user_id = ? LIMIT 1");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result()->fetch_assoc();
$student_id = $res ? $res['id'] : 0;

if ($student_id === 0) {
    die("Student profile not found.");
}

// 3. Helper: Delete existing file
function deleteExistingFile($conn, $announcement_id, $student_id) {
    $stmt = $conn->prepare("SELECT file_path FROM announcement_submissions WHERE announcement_id = ? AND student_id = ?");
    $stmt->bind_param("ii", $announcement_id, $student_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($res && file_exists($res['file_path'])) {
        unlink($res['file_path']); // Delete physical file
    }
}

// 4. Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'upload';
    $announcement_id = filter_input(INPUT_POST, 'announcement_id', FILTER_VALIDATE_INT);
    $remarks = filter_input(INPUT_POST, 'remarks', FILTER_SANITIZE_STRING);

    if (!$announcement_id) {
        header("Location: student_announcements.php?status=error&msg=InvalidID");
        exit;
    }

    // --- HANDLE DELETE ---
    if ($action === 'delete') {
        deleteExistingFile($conn, $announcement_id, $student_id);
        
        $stmt = $conn->prepare("DELETE FROM announcement_submissions WHERE announcement_id = ? AND student_id = ?");
        $stmt->bind_param("ii", $announcement_id, $student_id);
        
        if ($stmt->execute()) {
            header("Location: student_announcements.php?status=deleted");
        } else {
            header("Location: student_announcements.php?status=error");
        }
        exit;
    }

    // --- HANDLE UPLOAD / REPLACE ---
    if ($action === 'upload') {
        if (isset($_FILES['pdf_file']) && $_FILES['pdf_file']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath = $_FILES['pdf_file']['tmp_name'];
            $fileName = $_FILES['pdf_file']['name'];
            $fileSize = $_FILES['pdf_file']['size'];
            $fileType = $_FILES['pdf_file']['type'];
            
            // Validate PDF
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            if ($fileExtension !== 'pdf' || mime_content_type($fileTmpPath) !== 'application/pdf') {
                header("Location: student_announcements.php?status=error&msg=InvalidFormat");
                exit;
            }
            if ($fileSize > 5 * 1024 * 1024) { // 5MB Limit
                header("Location: student_announcements.php?status=error&msg=FileTooBig");
                exit;
            }

            // Remove old file if replacing
            deleteExistingFile($conn, $announcement_id, $student_id);

            // Upload new file
            $newFileName = 'sub_' . $announcement_id . '_' . $student_id . '_' . time() . '.pdf';
            $uploadFileDir = 'uploads/submissions/';
            if (!is_dir($uploadFileDir)) { mkdir($uploadFileDir, 0777, true); }
            $dest_path = $uploadFileDir . $newFileName;

            if(move_uploaded_file($fileTmpPath, $dest_path)) {
                // Check if row exists to decide INSERT vs UPDATE
                $check = $conn->prepare("SELECT id FROM announcement_submissions WHERE announcement_id = ? AND student_id = ?");
                $check->bind_param("ii", $announcement_id, $student_id);
                $check->execute();
                $check->store_result();
                
                if ($check->num_rows > 0) {
                    // Update
                    $stmt = $conn->prepare("UPDATE announcement_submissions SET file_path = ?, remarks = ?, submitted_at = NOW() WHERE announcement_id = ? AND student_id = ?");
                    $stmt->bind_param("ssii", $dest_path, $remarks, $announcement_id, $student_id);
                } else {
                    // Insert
                    $stmt = $conn->prepare("INSERT INTO announcement_submissions (file_path, remarks, announcement_id, student_id, submitted_at) VALUES (?, ?, ?, ?, NOW())");
                    $stmt->bind_param("ssii", $dest_path, $remarks, $announcement_id, $student_id);
                }
                $check->close();

                if($stmt->execute()) {
                    header("Location: student_announcements.php?status=success");
                } else {
                    header("Location: student_announcements.php?status=error");
                }
                exit;
            }
        } else {
            header("Location: student_announcements.php?status=error&msg=NoFile");
            exit;
        }
    }
}
?>