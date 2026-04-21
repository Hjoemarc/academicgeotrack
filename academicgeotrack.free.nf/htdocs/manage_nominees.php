<?php
// manage_nominees.php
session_start();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

require_once 'connection_db.php';

$poll_id = filter_input(INPUT_GET, 'poll_id', FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'poll_id', FILTER_VALIDATE_INT);

if (!$poll_id) {
    header("Location: manage_awards.php");
    exit;
}

// --- FETCH POLL DETAILS ---
$stmt = $conn->prepare("SELECT p.title, p.poll_type, s.subject_code FROM class_polls p JOIN subjects s ON p.subject_id = s.id WHERE p.id = ?");
$stmt->bind_param("i", $poll_id);
$stmt->execute();
$poll_info = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$poll_info || $poll_info['poll_type'] !== 'preselected') {
    $_SESSION['swal_error'] = "Invalid poll or poll is not set to pre-selected.";
    header("Location: manage_awards.php");
    exit;
}

// --- PROCESS ADD / REMOVE NOMINEE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'add') {
        $nominee_id = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
        if ($nominee_id) {
            $stmt = $conn->prepare("INSERT INTO poll_nominees (poll_id, nominee_id) VALUES (?, ?)");
            $stmt->bind_param("ii", $poll_id, $nominee_id);
            if ($stmt->execute()) {
                $_SESSION['swal_success'] = "Student added to the shortlist!";
            } else {
                if ($conn->errno == 1062) {
                    $_SESSION['swal_error'] = "Student is already a nominee.";
                } else {
                    $_SESSION['swal_error'] = "Failed to add nominee.";
                }
            }
            $stmt->close();
        } else {
            $_SESSION['swal_error'] = "Please select a valid student from the suggestions.";
        }
    } elseif ($action === 'remove') {
        $nominee_record_id = filter_input(INPUT_POST, 'record_id', FILTER_VALIDATE_INT);
        $stmt = $conn->prepare("DELETE FROM poll_nominees WHERE id = ? AND poll_id = ?");
        $stmt->bind_param("ii", $nominee_record_id, $poll_id);
        if ($stmt->execute()) {
            $_SESSION['swal_info'] = "Nominee removed from shortlist.";
        }
        $stmt->close();
    }
    
    header("Location: manage_nominees.php?poll_id=" . $poll_id);
    exit;
}

// --- FETCH CURRENT NOMINEES ---
$nominees = [];
$stmt = $conn->prepare("
    SELECT pn.id AS record_id, st.full_name, st.student_id AS student_number, pn.added_at 
    FROM poll_nominees pn 
    JOIN students st ON pn.nominee_id = st.id 
    WHERE pn.poll_id = ? 
    ORDER BY st.full_name ASC
");
$stmt->bind_param("i", $poll_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $nominees[] = $row;
}
$stmt->close();

// --- FETCH ALL STUDENTS FOR AUTOSUGGESTION ---
$students = [];
$res_stu = $conn->query("SELECT id, full_name, student_id FROM students ORDER BY full_name ASC");
while ($row = $res_stu->fetch_assoc()) {
    $students[] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Nominees - GeoTrack</title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root { --primary-color: #4f46e5; --text-main: #1e293b; --card-border: #e2e8f0; }
        body { background-color: #f1f5f9; font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); overflow-x: hidden; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s ease-in-out; min-height: 100vh; }
        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; } }
        .navbar { background: white; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .clean-card { background: white; border: 1px solid var(--card-border); border-radius: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.02); overflow: hidden; padding: 1.5rem; }
        
        .table-custom th { background: #f8fafc; color: #64748b; font-weight: 700; text-transform: uppercase; font-size: 0.75rem; padding: 1rem; border-bottom: 2px solid #f1f5f9;}
        .table-custom td { padding: 1rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; }
        .btn-action-delete { border: none; background: #fee2e2; color: #ef4444; width: 32px; height: 32px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; transition: 0.2s; }
        .btn-action-delete:hover { background: #ef4444; color: white; }

        /* Custom input group styling for the search box */
        .search-input-group .input-group-text { background-color: #f8fafc; border-color: #e2e8f0; }
        .search-input-group .form-control { border-color: #e2e8f0; font-size: 0.95rem; padding: 0.6rem 0.75rem; }
        .search-input-group .form-control:focus { box-shadow: none; border-color: var(--primary-color); }
        .search-input-group:focus-within .input-group-text { border-color: var(--primary-color); }
        
        /* Custom scrollbar for suggestion box */
        #suggestionBox::-webkit-scrollbar { width: 6px; }
        #suggestionBox::-webkit-scrollbar-track { background: #f1f5f9; border-radius: 8px; }
        #suggestionBox::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 8px; }
        #suggestionBox::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'sidebar.php'; ?>

    <div id="page-content-wrapper">
        <nav class="navbar navbar-light bg-white border-bottom px-4 py-3 sticky-top">
            <div class="d-flex align-items-center w-100 gap-3">
                <a href="manage_awards.php" class="btn btn-light rounded-circle shadow-sm" style="width: 40px; height: 40px; display: flex; align-items: center; justify-content: center;">
                    <i class="fas fa-arrow-left"></i>
                </a>
                <div>
                    <h5 class="fw-bold m-0 text-dark">Manage Nominees</h5>
                    <small class="text-muted"><?= htmlspecialchars($poll_info['title']); ?> (<?= htmlspecialchars($poll_info['subject_code']); ?>)</small>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            <div class="row g-4">
                <div class="col-md-4">
                    <div class="clean-card" style="overflow: visible;">
                        <h6 class="fw-bold mb-3"><i class="fas fa-user-plus text-primary me-2"></i> Add Nominee</h6>
                        <form method="POST" action="" id="addNomineeForm">
                            <input type="hidden" name="action" value="add">
                            <input type="hidden" name="poll_id" value="<?= $poll_id; ?>">
                            
                            <input type="hidden" name="student_id" id="realStudentId" required>
                            
                            <div class="mb-4 position-relative">
                                <label class="form-label text-muted small fw-bold">Search Student</label>
                                
                                <div class="input-group search-input-group shadow-sm" style="border-radius: 8px; overflow: hidden;">
                                    <span class="input-group-text border-end-0"><i class="fas fa-search text-muted"></i></span>
                                    <input type="text" id="studentSearchInput" class="form-control border-start-0 ps-0" placeholder="Type a name or ID number..." autocomplete="off">
                                </div>
                                
                                <div id="suggestionBox" class="list-group position-absolute w-100 shadow mt-1" style="display: none; z-index: 1050; max-height: 250px; overflow-y: auto; border-radius: 8px; background: white;">
                                    </div>
                            </div>

                            <button type="submit" class="btn btn-primary w-100 fw-bold rounded-pill shadow-sm py-2">
                                <i class="fas fa-plus me-1"></i> Add to Shortlist
                            </button>
                        </form>
                    </div>
                </div>

                <div class="col-md-8">
                    <div class="clean-card" style="padding: 0;">
                        <div class="p-3 border-bottom bg-light">
                            <h6 class="fw-bold m-0"><i class="fas fa-list text-primary me-2"></i> Current Shortlist</h6>
                        </div>
                        <div class="table-responsive">
                            <?php if (empty($nominees)): ?>
                                <div class="text-center py-5">
                                    <i class="fas fa-user-slash text-muted opacity-25" style="font-size: 3rem;"></i>
                                    <h6 class="fw-bold mt-3 text-muted">No nominees added yet</h6>
                                </div>
                            <?php else: ?>
                                <table class="table table-custom mb-0">
                                    <thead>
                                        <tr>
                                            <th>Student Name</th>
                                            <th>ID Number</th>
                                            <th>Added On</th>
                                            <th class="text-end">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($nominees as $nom): ?>
                                        <tr>
                                            <td class="fw-bold text-dark"><?= htmlspecialchars($nom['full_name']); ?></td>
                                            <td class="text-muted"><?= htmlspecialchars($nom['student_number']); ?></td>
                                            <td class="small text-muted"><?= date('M j, Y', strtotime($nom['added_at'])); ?></td>
                                            <td class="text-end">
                                                <button class="btn-action-delete" onclick="removeNominee(<?= $nom['record_id']; ?>)">
                                                    <i class="fas fa-times"></i>
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<form id="removeForm" method="POST" action="">
    <input type="hidden" name="action" value="remove">
    <input type="hidden" name="poll_id" value="<?= $poll_id; ?>">
    <input type="hidden" name="record_id" id="removeRecordId">
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    // --- AUTOSUGGESTION LOGIC ---
    // Pass the PHP array of students directly to JavaScript
    const students = <?= json_encode($students); ?>;
    
    const searchInput = document.getElementById('studentSearchInput');
    const suggestionBox = document.getElementById('suggestionBox');
    const hiddenIdInput = document.getElementById('realStudentId');

    // Listen for typing
    searchInput.addEventListener('input', function() {
        const query = this.value.toLowerCase().trim();
        suggestionBox.innerHTML = ''; // Clear previous suggestions
        hiddenIdInput.value = ''; // Clear the hidden ID if they start typing again
        
        if (query.length < 1) {
            suggestionBox.style.display = 'none';
            return;
        }

        // Filter students based on name or ID number
        const matches = students.filter(student => 
            student.full_name.toLowerCase().includes(query) || 
            (student.student_id && student.student_id.toLowerCase().includes(query))
        );

        if (matches.length > 0) {
            suggestionBox.style.display = 'block';
            
            // Limit to top 15 matches to keep UI clean
            matches.slice(0, 15).forEach(match => {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'list-group-item list-group-item-action border-0 border-bottom text-start py-2';
                item.innerHTML = `
                    <div class="fw-bold text-dark" style="font-size: 0.9rem;">${match.full_name}</div>
                    <div class="text-muted" style="font-size: 0.75rem;">ID: ${match.student_id || 'N/A'}</div>
                `;
                
                // When a suggestion is clicked
                item.addEventListener('click', function() {
                    searchInput.value = match.full_name; // Show name in input
                    hiddenIdInput.value = match.id; // Save real DB ID for submission
                    suggestionBox.style.display = 'none'; // Hide suggestions
                });
                
                suggestionBox.appendChild(item);
            });
        } else {
            suggestionBox.style.display = 'block';
            suggestionBox.innerHTML = '<div class="list-group-item text-muted small text-center py-3 border-0">No matching students found</div>';
        }
    });

    // Hide suggestions if clicking outside
    document.addEventListener('click', function(e) {
        if (!searchInput.contains(e.target) && !suggestionBox.contains(e.target)) {
            suggestionBox.style.display = 'none';
        }
    });

    // Prevent form submission if no student is properly selected from the list
    document.getElementById('addNomineeForm').addEventListener('submit', function(e) {
        if (!hiddenIdInput.value) {
            e.preventDefault();
            Swal.fire({
                icon: 'warning',
                title: 'Selection Required',
                text: 'Please click and select a student from the dropdown suggestions before adding.'
            });
        }
    });

    // --- REMOVE NOMINEE LOGIC ---
    function removeNominee(recordId) {
        Swal.fire({
            title: 'Remove Nominee?',
            text: "They will no longer be an option in the voting poll.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#94a3b8',
            confirmButtonText: 'Yes, remove them'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('removeRecordId').value = recordId;
                document.getElementById('removeForm').submit();
            }
        });
    }

    // --- ALERTS ---
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({icon: 'success', title: 'Success', text: '<?= $_SESSION['swal_success']; ?>', timer: 2000, showConfirmButton: false});
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({icon: 'error', title: 'Error', text: '<?= $_SESSION['swal_error']; ?>'});
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_info'])): ?>
        Swal.fire({icon: 'info', title: 'Removed', text: '<?= $_SESSION['swal_info']; ?>', timer: 2000, showConfirmButton: false});
        <?php unset($_SESSION['swal_info']); ?>
    <?php endif; ?>
</script>
</body>
</html>