<?php
// manage_acknowledgments.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
ini_set('session.gc_probability', 0);

session_start();

// --- 1. TEACHER SECURITY CHECK ---
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit();
}

require_once 'connection_db.php';

$teacher_id = $_SESSION['user_id'];

// --- 2. FETCH SYSTEM COLORS ---
$primary_color = '#4f46e5'; 
$secondary_color = '#06b6d4';
$success_color = '#10b981';
$warning_color = '#f59e0b';
$danger_color = '#ef4444';

// Fetch customization if available
$stmt_color = $conn->prepare("SELECT setting_key, setting_value FROM login_customization WHERE setting_key IN ('primary_color', 'secondary_color', 'success_color', 'warning_color', 'danger_color')");
if ($stmt_color) {
    $stmt_color->execute();
    $res_color = $stmt_color->get_result();
    while($row = $res_color->fetch_assoc()) {
        ${str_replace('-', '_', $row['setting_key'])} = $row['setting_value'];
    }
    $stmt_color->close();
}

// --- 3. HANDLE ACTIONS (DELETE ONLY) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // DELETE ACKNOWLEDGMENT
    if (isset($_POST['delete_ack'])) {
        $ack_id = $_POST['ack_id'];
        
        $stmt = $conn->prepare("DELETE FROM student_acknowledgments WHERE id = ? AND teacher_id = ?");
        $stmt->bind_param("ii", $ack_id, $teacher_id);
        
        if ($stmt->execute()) {
            $_SESSION['alert'] = ['type' => 'success', 'msg' => 'Student acknowledgment removed.'];
        } else {
            $_SESSION['alert'] = ['type' => 'error', 'msg' => 'Error: ' . $conn->error];
        }
        header("Location: manage_acknowledgments.php"); exit();
    }
}

// --- 4. FETCH DATA ---
$sql = "
    SELECT 
        sa.id as ack_id, sa.acknowledgment_type, sa.acknowledged_at, sa.status,
        s.full_name, s.student_id as id_number, s.email, s.gender,
        u.profile_pic,
        y.year_name, sec.section_name
    FROM student_acknowledgments sa
    JOIN students s ON sa.student_id = s.id
    LEFT JOIN users u ON s.user_id = u.id
    LEFT JOIN years y ON s.year_id = y.id
    LEFT JOIN sections sec ON s.section_id = sec.id
    WHERE sa.teacher_id = ?
    ORDER BY sa.acknowledged_at DESC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$result_list = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// --- 5. EXTRACT FILTER OPTIONS ---
$years = array_unique(array_column($result_list, 'year_name'));
$sections = array_unique(array_column($result_list, 'section_name'));
$types = array_unique(array_column($result_list, 'acknowledgment_type'));
sort($years); sort($sections); sort($types);

$total = count($result_list);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Acknowledgments | Teacher</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root { 
            --primary-color: <?= $primary_color ?>; 
            --bg-body: #f8fafc;
            --text-main: #1e293b;
        }
        body { background: var(--bg-body); font-family: 'Plus Jakarta Sans', sans-serif; color: var(--text-main); }
        
        #wrapper { display: flex; width: 100%; }
        #page-content-wrapper { width: 100%; margin-left: 280px; transition: margin 0.3s; min-height: 100vh; }
        
        .clean-card { background: white; border-radius: 16px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); border: none; overflow: hidden; }
        .card-header-clean { background: white; padding: 1.5rem; border-bottom: 1px solid #f1f5f9; }
        
        .table-custom th { background: #f8fafc; color: #64748b; font-size: 0.75rem; text-transform: uppercase; font-weight: 700; padding: 1rem; }
        .table-custom td { vertical-align: middle; padding: 1rem; border-bottom: 1px solid #f1f5f9; }
        
        .student-avatar { width: 40px; height: 40px; border-radius: 50%; object-fit: cover; border: 2px solid #e2e8f0; cursor: pointer; transition: transform 0.2s; background-color: #eee; }
        .student-avatar:hover { transform: scale(1.1); border-color: var(--primary-color); }

        .search-box { position: relative; }
        .search-box input { padding-left: 2.5rem; border-radius: 10px; border: 2px solid #e2e8f0; height: 42px; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: #94a3b8; }
        
        .form-select-sm { border-radius: 8px; border: 2px solid #e2e8f0; height: 42px; }

        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; } }

        /* PRINT STYLES */
        @media print {
            /* 8.5 inches x 13 inches, Portrait */
            @page { size: 8.5in 13in portrait; margin: 0.5in; }
            
            body { background: white; -webkit-print-color-adjust: exact; }
            
            /* Hide UI Elements */
            #sidebar-wrapper, .top-navbar, .no-print, .btn, .search-box, .modal { display: none !important; }
            
            /* Reset Layout */
            #page-content-wrapper { margin: 0; width: 100%; padding: 0; }
            .clean-card { box-shadow: none; border: none; }
            .card-header-clean { border-bottom: 2px solid #000; padding-bottom: 10px; margin-bottom: 10px; }
            
            /* Table Adjustments for Size */
            .table-responsive { overflow: visible !important; }
            .table-custom { width: 100% !important; font-size: 11px; } /* Reduced font size */
            .table-custom th { background: #f0f0f0 !important; color: #000 !important; padding: 6px 4px; border-bottom: 1px solid #000; }
            .table-custom td { padding: 6px 4px; border-bottom: 1px solid #ddd; }
            
            /* Hide Subject/Type Column (3rd Column) */
            .table-custom th:nth-child(3),
            .table-custom td:nth-child(3) {
                display: none;
            }

            /* Adjust Avatar size for print */
            .student-avatar { width: 30px; height: 30px; border: 1px solid #999; }
            
            /* Ensure Status badge looks okay in black/white */
            .badge { border: 1px solid #000; color: #000 !important; background: transparent !important; padding: 2px 8px; }

            /* Hyperlink removal */
            a { text-decoration: none; color: black; }
        }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <div class="no-print"><?php include 'sidebar.php'; ?></div>
    
    <div id="page-content-wrapper">
        <div class="no-print">
            <?php 
                $page_title = "Acknowledgment List"; 
                $page_subtitle = "Students who confirmed policies with you";
                include 'top_navbar.php'; 
            ?>
        </div>

        <div class="container-fluid px-4 py-4">
            
            <div class="clean-card">
                <div class="card-header-clean">
                    <div class="row align-items-center gy-3">
                        <div class="col-lg-3">
                            <h5 class="fw-bold m-0"><i class="fas fa-check-double me-2 text-primary"></i>Student Confirmations</h5>
                            <small class="text-muted">Total Records: <span id="recordCount"><?= $total ?></span></small>
                        </div>
                        
                        <div class="col-lg-9 no-print">
                            <div class="row g-2">
                                <div class="col-md-2">
                                    <select id="filterYear" class="form-select form-select-sm">
                                        <option value="">All Years</option>
                                        <?php foreach($years as $y): ?>
                                            <option value="<?= htmlspecialchars($y) ?>"><?= htmlspecialchars($y) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <select id="filterSection" class="form-select form-select-sm">
                                        <option value="">All Sections</option>
                                        <?php foreach($sections as $s): ?>
                                            <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <select id="filterType" class="form-select form-select-sm">
                                        <option value="">All Subjects/Types</option>
                                        <?php foreach($types as $t): 
                                             $label = ($t == 'mission_vision') ? 'Mission & Vision' : ucfirst($t);
                                        ?>
                                            <option value="<?= htmlspecialchars($t) ?>"><?= htmlspecialchars($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <div class="search-box">
                                        <i class="fas fa-search"></i>
                                        <input type="text" id="liveSearch" class="form-control" placeholder="Search name...">
                                    </div>
                                </div>
                                <div class="col-md-2 text-end">
                                    <button onclick="window.print()" class="btn btn-outline-secondary w-100" style="height: 42px;">
                                        <i class="fas fa-print me-2"></i>Print
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-custom table-hover mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-4">Student Profile</th>
                                    <th>Year & Section</th>
                                    <th>Subject / Type</th>
                                    <th>Date Confirmed</th>
                                    <th>Status</th>
                                    <th class="text-end pe-4 no-print">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="tableBody">
                                <?php if(empty($result_list)): ?>
                                    <tr><td colspan="6" class="text-center py-5 text-muted">No student acknowledgments found linked to you.</td></tr>
                                <?php else: ?>
                                    <?php foreach($result_list as $row): 
                                        // Fallback logic for avatar
                                        $pic_url = !empty($row['profile_pic']) ? $row['profile_pic'] : "";
                                        $fallback_url = "https://ui-avatars.com/api/?name=".urlencode($row['full_name'])."&background=random";
                                        
                                        $display_type = ($row['acknowledgment_type'] == 'mission_vision') ? 'Mission & Vision' : ucfirst($row['acknowledgment_type']);
                                    ?>
                                    <tr class="align-middle" 
                                        data-year="<?= htmlspecialchars($row['year_name']) ?>"
                                        data-section="<?= htmlspecialchars($row['section_name']) ?>"
                                        data-type="<?= htmlspecialchars($row['acknowledgment_type']) ?>">
                                        
                                        <td class="ps-4">
                                            <div class="d-flex align-items-center">
                                                <img src="<?= htmlspecialchars($pic_url) ?>" 
                                                     class="student-avatar me-3 view-profile" 
                                                     onerror="this.onerror=null; this.src='<?= $fallback_url ?>';"
                                                     data-name="<?= htmlspecialchars($row['full_name']) ?>"
                                                     data-id="<?= htmlspecialchars($row['id_number']) ?>"
                                                     data-email="<?= htmlspecialchars($row['email']) ?>"
                                                     data-gender="<?= htmlspecialchars($row['gender']) ?>"
                                                     data-photo="<?= htmlspecialchars($pic_url) ?>"
                                                     data-fallback="<?= htmlspecialchars($fallback_url) ?>">
                                                
                                                <div>
                                                    <div class="fw-bold text-dark search-name"><?= htmlspecialchars($row['full_name']) ?></div>
                                                    <div class="small text-muted search-id"><?= htmlspecialchars($row['id_number']) ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge bg-light text-dark border">
                                                <?= htmlspecialchars($row['year_name']) ?> - <?= htmlspecialchars($row['section_name']) ?>
                                            </span>
                                        </td>
                                        <td><?= htmlspecialchars($display_type) ?></td>
                                        <td><?= date('M d, Y h:i A', strtotime($row['acknowledged_at'])) ?></td>
                                        <td>
                                            <span class="badge bg-success bg-opacity-10 text-success px-3 py-2 rounded-pill">
                                                <?= htmlspecialchars($row['status'] ?? 'Confirmed') ?>
                                            </span>
                                        </td>
                                        <td class="text-end pe-4 no-print">
                                            <button class="btn btn-sm btn-light border text-danger delete-btn" 
                                                    data-id="<?= $row['ack_id'] ?>" 
                                                    title="Remove">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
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

<div class="modal fade" id="profileModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 overflow-hidden" style="border-radius: 20px;">
            <div class="modal-header border-0 pb-0 justify-content-end">
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center pt-0 pb-5">
                <img id="modalPic" src="" class="rounded-circle shadow mb-3" 
                     onerror="this.onerror=null; this.src='https://ui-avatars.com/api/?name=User&background=random';"
                     style="width: 120px; height: 120px; object-fit: cover; border: 4px solid white;">
                <h4 id="modalName" class="fw-bold mb-1">Student Name</h4>
                <div id="modalId" class="badge bg-primary px-3 py-2 mb-3">ID: 12345</div>
                
                <div class="row g-3 text-start px-4 mt-2">
                    <div class="col-12 p-3 bg-light rounded-3 border">
                        <i class="fas fa-envelope text-muted me-2"></i> <span id="modalEmail" class="fw-bold text-dark">email@example.com</span>
                    </div>
                    <div class="col-12 p-3 bg-light rounded-3 border">
                        <i class="fas fa-venus-mars text-muted me-2"></i> <span id="modalGender" class="fw-bold text-dark">Male</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<form id="deleteForm" method="POST" style="display:none;">
    <input type="hidden" name="delete_ack" value="1">
    <input type="hidden" name="ack_id" id="deleteAckId">
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>

<script>
    // --- Unified Filtering Logic ---
    function filterTable() {
        const searchText = $('#liveSearch').val().toLowerCase();
        const year = $('#filterYear').val();
        const section = $('#filterSection').val();
        const type = $('#filterType').val(); // Subject/Type context
        
        let visibleCount = 0;

        $('#tableBody tr').each(function() {
            const row = $(this);
            const name = row.find('.search-name').text().toLowerCase();
            const id = row.find('.search-id').text().toLowerCase();
            const rowYear = row.data('year') || '';
            const rowSec = row.data('section') || '';
            const rowType = row.data('type') || '';

            // Check all conditions
            const matchesSearch = (name.indexOf(searchText) > -1 || id.indexOf(searchText) > -1);
            const matchesYear = (year === "" || rowYear == year);
            const matchesSection = (section === "" || rowSec == section);
            const matchesType = (type === "" || rowType == type);

            if (matchesSearch && matchesYear && matchesSection && matchesType) {
                row.show();
                visibleCount++;
            } else {
                row.hide();
            }
        });

        $('#recordCount').text(visibleCount);
    }

    // Attach Listeners
    $('#liveSearch, #filterYear, #filterSection, #filterType').on('keyup change', filterTable);

    // View Profile - Fix Modal Image
    $('.view-profile').click(function() {
        $('#modalName').text($(this).data('name'));
        $('#modalId').text('ID: ' + $(this).data('id'));
        $('#modalEmail').text($(this).data('email') || 'N/A');
        $('#modalGender').text($(this).data('gender') || 'N/A');
        
        // Handle image logic for modal
        let photoSrc = $(this).data('photo');
        let fallbackSrc = $(this).data('fallback');
        
        let img = document.getElementById('modalPic');
        img.src = photoSrc ? photoSrc : fallbackSrc;
        
        // Fallback if the specific src fails
        img.onerror = function() {
            this.src = fallbackSrc;
        };

        new bootstrap.Modal(document.getElementById('profileModal')).show();
    });

    // Delete Action
    $('.delete-btn').click(function() {
        let id = $(this).data('id');
        Swal.fire({
            title: 'Remove Record?',
            text: "This student will need to acknowledge again.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Yes, Delete'
        }).then((result) => {
            if (result.isConfirmed) {
                $('#deleteAckId').val(id);
                $('#deleteForm').submit();
            }
        });
    });

    // Alerts
    <?php if(isset($_SESSION['alert'])): ?>
        Swal.fire({
            icon: '<?= $_SESSION['alert']['type'] ?>',
            title: '<?= ucfirst($_SESSION['alert']['type']) ?>',
            text: '<?= $_SESSION['alert']['msg'] ?>',
            timer: 3000, showConfirmButton: false, toast: true, position: 'top-end'
        });
        <?php unset($_SESSION['alert']); ?>
    <?php endif; ?>
</script>
</body>
</html>