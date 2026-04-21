<?php
// assign_schedule.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'connection_db.php';

// Check if user is admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    die("Unauthorized access. Admin privileges required.");
}

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_schedule'])) {
    $teacher_id  = filter_input(INPUT_POST, 'teacher_id', FILTER_VALIDATE_INT);
    $subject_id  = filter_input(INPUT_POST, 'subject_id', FILTER_VALIDATE_INT);
    $year_id     = filter_input(INPUT_POST, 'year_id', FILTER_VALIDATE_INT);
    $section_id  = filter_input(INPUT_POST, 'section_id', FILTER_VALIDATE_INT);
    $day_of_week = trim(filter_input(INPUT_POST, 'day_of_week', FILTER_SANITIZE_STRING));
    $start_time  = $_POST['start_time'];
    $end_time    = $_POST['end_time'];
    $start_date  = !empty($_POST['start_date']) ? $_POST['start_date'] : NULL;

    $conn->begin_transaction();

    try {
        // 1. Assign the Teacher to the Subject
        $update_subject = $conn->prepare("UPDATE subjects SET teacher_id = ? WHERE id = ?");
        $update_subject->bind_param("ii", $teacher_id, $subject_id);
        $update_subject->execute();

        // 2. Insert the Schedule
        $insert_schedule = $conn->prepare("INSERT INTO schedules (subject_id, year_id, section_id, day_of_week, start_time, end_time, start_date) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $insert_schedule->bind_param("iiissss", $subject_id, $year_id, $section_id, $day_of_week, $start_time, $end_time, $start_date);
        $insert_schedule->execute();

        $conn->commit();
        $_SESSION['success_message'] = "Successfully assigned teacher and added schedule!";
    } catch (Exception $e) {
        $conn->rollback();
        $_SESSION['error_message'] = "Error: " . $e->getMessage();
    }
    
    header("Location: assign_schedule.php");
    exit();
}

// Fetch Data for Dropdowns
$teachers = $conn->query("SELECT id, full_name FROM users WHERE role = 'teacher' AND status = 'active' ORDER BY full_name ASC");
$subjects = $conn->query("SELECT id, subject_code, subject_name FROM subjects WHERE status = 'active' ORDER BY subject_name ASC");
$years    = $conn->query("SELECT id, year_name FROM years ORDER BY id ASC");
$sections = $conn->query("SELECT id, section_name FROM sections ORDER BY section_name ASC");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assign Schedule | Admin</title>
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
        
        body { 
            font-family: 'Plus Jakarta Sans', sans-serif; 
            background-color: var(--bg-light); 
            color: #1e293b; 
            overflow-x: hidden;
        }

        #main-content-wrapper { 
            margin-left: var(--sidebar-width); 
            padding: 2.5rem; 
            min-height: 100vh;
            transition: margin-left 0.3s ease;
        }

        .page-header { margin-bottom: 2rem; }
        .page-title { font-weight: 700; color: #0f172a; letter-spacing: -0.02em; }
        .page-subtitle { color: #64748b; font-size: 0.95rem; }

        .glass-card { 
            background: #fff; 
            border-radius: 16px; 
            border: 1px solid #e2e8f0;
            box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
            margin-bottom: 2rem;
        }

        /* Form Specific Styles matching the modern theme */
        .form-label { 
            font-size: 0.85rem; 
            font-weight: 600; 
            color: #64748b; 
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 0.5rem;
        }

        .form-control, .form-select {
            border-radius: 10px; 
            border: 1px solid #e2e8f0;
            padding: 0.6rem 1rem; 
            font-size: 0.95rem;
            color: #1e293b;
            background-color: #f8fafc;
            transition: all 0.2s ease;
        }

        .form-control:focus, .form-select:focus {
            background-color: #fff;
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1); 
            border-color: var(--primary-color);
        }

        .section-header {
            display: flex;
            align-items: center;
            font-size: 1.1rem;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 1.5rem;
            padding-bottom: 0.75rem;
            border-bottom: 2px solid #f1f5f9;
        }

        .section-header i {
            color: var(--primary-color);
            margin-right: 10px;
            background: rgba(79, 70, 229, 0.1);
            padding: 8px;
            border-radius: 8px;
            font-size: 1rem;
        }

        .btn-toggle-menu {
            background: var(--primary-color);
            color: #fff;
            border: none;
            padding: 8px 12px;
            border-radius: 8px;
            display: none; 
            margin-right: 15px;
        }

        /* Mobile Responsiveness */
        @media (max-width: 768px) {
            #main-content-wrapper { 
                margin-left: 0; 
                padding: 1.5rem; 
            }
            .btn-toggle-menu {
                display: inline-flex;
                align-items: center;
                justify-content: center;
            }
            .page-header {
                align-items: flex-start !important;
            }
        }
    </style>
</head>
<body>

<div class="d-flex">
    <?php include 'admin_sidebar.php'; ?>

    <main id="main-content-wrapper" class="w-100">
        
        <header class="page-header d-flex align-items-center">
            <button id="menu-toggle" class="btn-toggle-menu shadow-sm">
                <i class="fas fa-bars"></i>
            </button>
            <div>
                <h2 class="page-title">Assign Schedule</h2>
                <p class="page-subtitle mb-0">Assign subjects to teachers and map out class schedules</p>
            </div>
        </header>

        <div class="glass-card p-4 p-md-5">
            <form action="" method="POST">
                
                <div class="section-header mt-2">
                    <i class="fas fa-chalkboard-teacher"></i> Assignment Details
                </div>
                
                <div class="row g-4 mb-5">
                    <div class="col-md-6">
                        <label class="form-label">Select Teacher</label>
                        <select name="teacher_id" class="form-select" required>
                            <option value="" disabled selected>-- Choose a Teacher --</option>
                            <?php while($row = $teachers->fetch_assoc()): ?>
                                <option value="<?= $row['id'] ?>"><?= htmlspecialchars($row['full_name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Select Subject</label>
                        <select name="subject_id" class="form-select" required>
                            <option value="" disabled selected>-- Choose a Subject --</option>
                            <?php while($row = $subjects->fetch_assoc()): ?>
                                <option value="<?= $row['id'] ?>"><?= htmlspecialchars($row['subject_code'] . ' - ' . $row['subject_name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                </div>

                <div class="section-header">
                    <i class="fas fa-calendar-alt"></i> Scheduling Information
                </div>

                <div class="row g-4 mb-4">
                    <div class="col-md-6">
                        <label class="form-label">Year Level</label>
                        <select name="year_id" class="form-select" required>
                            <option value="" disabled selected>-- Choose Year --</option>
                            <?php while($row = $years->fetch_assoc()): ?>
                                <option value="<?= $row['id'] ?>"><?= htmlspecialchars($row['year_name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Section</label>
                        <select name="section_id" class="form-select" required>
                            <option value="" disabled selected>-- Choose Section --</option>
                            <?php while($row = $sections->fetch_assoc()): ?>
                                <option value="<?= $row['id'] ?>"><?= htmlspecialchars($row['section_name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                </div>

                <div class="row g-4 mb-4">
                    <div class="col-md-4">
                        <label class="form-label">Day of Week</label>
                        <select name="day_of_week" class="form-select" required>
                            <option value="" disabled selected>-- Choose Day --</option>
                            <option value="Monday">Monday</option>
                            <option value="Tuesday">Tuesday</option>
                            <option value="Wednesday">Wednesday</option>
                            <option value="Thursday">Thursday</option>
                            <option value="Friday">Friday</option>
                            <option value="Saturday">Saturday</option>
                            <option value="Sunday">Sunday</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Start Time</label>
                        <input type="time" name="start_time" class="form-control" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">End Time</label>
                        <input type="time" name="end_time" class="form-control" required>
                    </div>
                </div>

                <div class="row g-4 mb-5">
                    <div class="col-md-4">
                        <label class="form-label">Start Date (Optional)</label>
                        <input type="date" name="start_date" class="form-control">
                    </div>
                </div>

                <div class="d-flex justify-content-end pt-3 border-top">
                    <button type="submit" name="assign_schedule" class="btn btn-primary fw-medium px-4 py-2" style="border-radius: 10px; background: var(--primary-color); border: none;">
                        <i class="fas fa-check-circle me-2"></i> Save Schedule
                    </button>
                </div>
            </form>
        </div>

    </main>
</div>

<script>
    // SweetAlert2 Toasts for Notifications
    <?php if(isset($_SESSION['success_message'])): ?>
        Swal.fire({ 
            icon: 'success', 
            title: 'Success', 
            text: '<?= addslashes($_SESSION['success_message']) ?>', 
            timer: 3000, 
            showConfirmButton: false, 
            toast: true, 
            position: 'top-end' 
        });
        <?php unset($_SESSION['success_message']); ?>
    <?php endif; ?>
    
    <?php if(isset($_SESSION['error_message'])): ?>
        Swal.fire({ 
            icon: 'error', 
            title: 'Error', 
            text: '<?= addslashes($_SESSION['error_message']) ?>', 
            timer: 4000, 
            showConfirmButton: false, 
            toast: true, 
            position: 'top-end' 
        });
        <?php unset($_SESSION['error_message']); ?>
    <?php endif; ?>
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>