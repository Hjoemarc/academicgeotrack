<?php
// student_voting.php
session_start();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Ensure only students can access this page
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

require_once 'connection_db.php';

$student_id = $_SESSION['user_id'];
$student_name = $_SESSION['full_name'] ?? 'Student';

// --- FETCH LOGGED-IN USER'S PROFILE PICTURE ---
$user_profile_pic = null;
$stmt_user = $conn->prepare("SELECT profile_pic FROM users WHERE id = ?");
$stmt_user->bind_param("i", $student_id);
$stmt_user->execute();
$res_user = $stmt_user->get_result();
if ($user_data = $res_user->fetch_assoc()) {
    $user_profile_pic = $user_data['profile_pic'];
}
$stmt_user->close();

// --- PROCESS VOTE SUBMISSION ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'vote') {
    $poll_id = filter_input(INPUT_POST, 'poll_id', FILTER_VALIDATE_INT);
    $nominee_id = filter_input(INPUT_POST, 'nominee_id', FILTER_VALIDATE_INT);

    if ($poll_id && $nominee_id) {
        $stmt = $conn->prepare("INSERT INTO poll_votes (poll_id, voter_id, nominee_id) VALUES (?, ?, ?)");
        $stmt->bind_param("iii", $poll_id, $student_id, $nominee_id);
        
        if ($stmt->execute()) {
            $_SESSION['swal_success'] = "Your vote has been cast!";
        } else {
            if ($conn->errno == 1062) {
                $_SESSION['swal_error'] = "You have already voted in this poll.";
            } else {
                $_SESSION['swal_error'] = "Failed to cast vote.";
            }
        }
        $stmt->close();
    } else {
        $_SESSION['swal_error'] = "Invalid selection. Please try again.";
    }
    header("Location: student_voting.php");
    exit;
}

// --- FETCH ALL ACTIVE POLLS ---
$polls = [];
$sql_polls = "
    SELECT p.*, s.subject_code, s.subject_name 
    FROM class_polls p
    JOIN subjects s ON p.subject_id = s.id
    WHERE p.is_active = 1
    ORDER BY p.created_at DESC
";
$res_polls = $conn->query($sql_polls);
while ($row = $res_polls->fetch_assoc()) {
    $polls[] = $row;
}

// --- FETCH POLLS THIS STUDENT HAS ALREADY VOTED IN ---
$voted_polls = [];
$stmt_voted = $conn->prepare("SELECT poll_id, nominee_id FROM poll_votes WHERE voter_id = ?");
$stmt_voted->bind_param("i", $student_id);
$stmt_voted->execute();
$res_voted = $stmt_voted->get_result();
while ($row = $res_voted->fetch_assoc()) {
    $voted_polls[$row['poll_id']] = $row['nominee_id'];
}
$stmt_voted->close();

// --- FETCH DATA FOR JAVASCRIPT ---

// 1. All Students (For Open Polls)
$all_students = [];
$res_stu = $conn->query("SELECT id, full_name, student_id FROM students WHERE id != $student_id ORDER BY full_name ASC");
while ($row = $res_stu->fetch_assoc()) {
    $all_students[] = $row;
}

// 2. Preselected Nominees (Grouped by Poll ID)
$preselected_nominees = [];
$res_nom = $conn->query("
    SELECT pn.poll_id, st.id, st.full_name, st.student_id 
    FROM poll_nominees pn
    JOIN students st ON pn.nominee_id = st.id
");
while ($row = $res_nom->fetch_assoc()) {
    $preselected_nominees[$row['poll_id']][] = $row;
}

// 3. Leaderboards (Only for polls the student has already voted in, grouped by poll_id)
$leaderboards = [];
if (!empty($voted_polls)) {
    $voted_poll_ids = implode(',', array_keys($voted_polls));
    // Updated query to fetch profile_pic for the results modal
    $sql_tally = "
        SELECT v.poll_id, st.full_name, u.profile_pic, COUNT(v.id) as total_votes
        FROM poll_votes v
        JOIN students st ON v.nominee_id = st.id
        LEFT JOIN users u ON st.full_name = u.full_name
        WHERE v.poll_id IN ($voted_poll_ids)
        GROUP BY v.poll_id, st.id, st.full_name, u.profile_pic
        ORDER BY total_votes DESC, st.full_name ASC
    ";
    $res_tally = $conn->query($sql_tally);
    while ($row = $res_tally->fetch_assoc()) {
        $leaderboards[$row['poll_id']][] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Class Awards & Voting - GeoTrack</title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <style>
        :root { 
            --primary-color: #6366f1; 
            --primary-hover: #4f46e5;
            --bg-color: #f8fafc;
            --text-main: #0f172a; 
            --text-muted: #64748b;
            --card-border: rgba(226, 232, 240, 0.8);
            --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -2px rgba(0, 0, 0, 0.05);
            --card-hover-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.08), 0 4px 6px -4px rgba(0, 0, 0, 0.05);
        }
        
        body { 
            background-color: var(--bg-color); 
            font-family: 'Inter', sans-serif; 
            color: var(--text-main); 
            overflow-x: hidden; 
        }
        
        #page-content-wrapper { 
            width: 100%; 
            margin-left: 280px; 
            transition: margin 0.3s ease-in-out; 
            min-height: 100vh; 
        }
        
        @media (max-width: 768px) { #page-content-wrapper { margin-left: 0; } }
        
        .navbar { 
            background: rgba(255, 255, 255, 0.9); 
            backdrop-filter: blur(10px);
            border-bottom: 1px solid var(--card-border);
            z-index: 1020;
        }
        
        /* Compact Award Cards */
        .award-card { 
            background: #ffffff; 
            border: 1px solid var(--card-border); 
            border-radius: 16px; 
            box-shadow: var(--card-shadow); 
            transition: all 0.2s ease-in-out; 
            height: 100%; 
            display: flex; 
            flex-direction: column; 
            position: relative;
            overflow: hidden;
            padding: 1.25rem; 
        }
        
        .award-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 3px;
            background: linear-gradient(90deg, var(--primary-color), #8b5cf6);
            opacity: 0;
            transition: opacity 0.2s ease;
        }

        .award-card:hover { 
            transform: translateY(-3px); 
            box-shadow: var(--card-hover-shadow); 
            border-color: #cbd5e1;
        }
        
        .award-card:hover::before { opacity: 1; }

        .award-icon-wrapper { 
            width: 44px; 
            height: 44px; 
            border-radius: 12px; 
            display: flex; 
            align-items: center; 
            justify-content: center; 
            font-size: 1.25rem; 
            box-shadow: inset 0 2px 4px rgba(255,255,255,0.5);
        }
        .icon-pending { background: linear-gradient(135deg, #eef2ff 0%, #e0e7ff 100%); color: var(--primary-color); }
        .icon-voted { background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%); color: #16a34a; }
        
        .poll-title {
            font-weight: 700;
            font-size: 1.1rem;
            letter-spacing: -0.01em;
            line-height: 1.2;
            margin-bottom: 0.25rem;
        }
        
        .poll-desc {
            font-size: 0.8rem;
            color: var(--text-muted);
            line-height: 1.4;
            display: -webkit-box;
            -webkit-line-clamp: 2; /* Truncate after 2 lines */
            -webkit-box-orient: vertical;
            overflow: hidden;
            margin-bottom: 1rem;
        }

        .btn-action {
            font-weight: 600;
            border-radius: 10px;
            padding: 0.6rem;
            font-size: 0.85rem;
            transition: all 0.2s ease;
            width: 100%;
            border: 1px solid transparent;
        }

        .btn-vote-now {
            background: linear-gradient(135deg, var(--primary-color) 0%, #818cf8 100%);
            color: white;
            box-shadow: 0 4px 6px -1px rgba(99, 102, 241, 0.2);
        }

        .btn-vote-now:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 8px -1px rgba(99, 102, 241, 0.3);
            color: white;
        }

        .btn-view-results {
            background: white;
            color: #16a34a;
            border: 1px solid #dcfce7;
        }

        .btn-view-results:hover {
            background: #16a34a;
            color: white;
            border-color: #16a34a;
        }

        /* Modal Styles */
        .modal-content { 
            border: none; 
            border-radius: 20px; 
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); 
            overflow: hidden; 
        }
        
        .modal-header-modern { 
            background: linear-gradient(135deg, var(--primary-color) 0%, #7c3aed 100%); 
            padding: 1.75rem 1.5rem; 
            border: none; 
            position: relative; 
            color: white; 
        }
        
        .modal-header-modern.results-header {
            background: linear-gradient(135deg, #16a34a 0%, #15803d 100%);
        }
        
        .modal-header-modern h5 { 
            font-weight: 800; 
            font-size: 1.4rem; 
            letter-spacing: -0.025em;
            position: relative; 
            z-index: 2; 
            margin: 0; 
        }
        
        .modal-header-modern::after { 
            content: '\f091'; 
            font-family: "Font Awesome 6 Free"; 
            font-weight: 900; 
            position: absolute; 
            right: -10px; 
            bottom: -30px; 
            font-size: 130px; 
            opacity: 0.1; 
            transform: rotate(-15deg); 
            pointer-events: none; 
            z-index: 1; 
        }
        
        .btn-close-white { opacity: 0.8; z-index: 3; }
        
        /* Custom Input Group for Search */
        .search-input-group .input-group-text { background-color: #f8fafc; border-color: #e2e8f0; }
        .search-input-group .form-control { border-color: #e2e8f0; padding: 0.75rem 1rem; font-size: 0.95rem; }
        .search-input-group .form-control:focus { box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.1); border-color: var(--primary-color); }
        
        /* Radio Button Styling for Preselected */
        .nominee-radio-card { border: 1px solid #e2e8f0; border-radius: 12px; padding: 1rem; margin-bottom: 0.75rem; cursor: pointer; transition: all 0.2s; }
        .nominee-radio-card:hover { background: #f8fafc; border-color: #cbd5e1; }
        .form-check-input:checked + .form-check-label { font-weight: 700; color: var(--primary-color); }
        .nominee-radio-card:has(.form-check-input:checked) { border-color: var(--primary-color); background: #eef2ff; box-shadow: 0 0 0 1px var(--primary-color); }

        /* Progress Bars */
        .progress { 
            height: 6px; 
            border-radius: 50px; 
            background-color: #f1f5f9; 
            margin-top: 6px; 
            overflow: hidden;
        }
        .progress-bar { 
            border-radius: 50px; 
            background: linear-gradient(90deg, #16a34a 0%, #4ade80 100%); 
        }
        
        /* Rank Badges */
        .rank-badge { 
            width: 32px; 
            height: 32px; 
            border-radius: 50%; 
            display: flex; 
            align-items: center; 
            justify-content: center; 
            font-weight: 800; 
            font-size: 0.9rem; 
            flex-shrink: 0; 
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        .rank-1 { background: linear-gradient(135deg, #fef08a, #facc15); color: #854d0e; }
        .rank-2 { background: linear-gradient(135deg, #f1f5f9, #cbd5e1); color: #334155; }
        .rank-3 { background: linear-gradient(135deg, #ffedd5, #fdba74); color: #9a3412; }
        .rank-other { background: #f8fafc; color: #64748b; border: 1px solid #e2e8f0; box-shadow: none; }

        .leaderboard-item { transition: background-color 0.2s; }
        .leaderboard-item:hover { background-color: #f8fafc !important; }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include 'student_sidebar.php'; ?>

    <div id="page-content-wrapper">
        <nav class="navbar px-4 py-3 sticky-top">
            <div class="d-flex align-items-center justify-content-between w-100 gap-3">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn btn-light d-md-none rounded-circle shadow-sm" id="menu-toggle" style="width:40px; height:40px;">
                        <i class="fas fa-bars"></i>
                    </button>
                    <div>
                        <h5 class="fw-bold m-0 text-dark d-none d-sm-block" style="letter-spacing: -0.02em;">Class Awards</h5>
                    </div>
                </div>
                
                <div class="d-flex align-items-center gap-3 border-start ps-3">
                    <div class="text-end d-none d-sm-block lh-1">
                        <div class="fw-bold text-dark" style="font-size: 0.85rem;"><?= htmlspecialchars($student_name); ?></div>
                        <div class="text-muted" style="font-size: 0.7rem; font-weight: 500;">Student</div>
                    </div>
                    
                    <?php if (!empty($user_profile_pic)): ?>
                        <img src="<?= htmlspecialchars($user_profile_pic); ?>" alt="Profile" class="rounded-circle object-fit-cover shadow-sm border border-2 border-white" style="width: 38px; height: 38px;">
                    <?php else: ?>
                        <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm border border-2 border-white" style="width: 38px; height: 38px; font-size: 1rem; background: linear-gradient(135deg, var(--primary-color), #818cf8);">
                            <?= strtoupper(substr($student_name, 0, 1)); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="mb-4">
                <p class="text-muted mb-0" style="font-size: 0.95rem;">Cast your vote for your classmates in the active categories below.</p>
            </div>

            <?php if (empty($polls)): ?>
                <div class="text-center py-5 bg-white rounded-4 border" style="border-color: var(--card-border); box-shadow: var(--card-shadow);">
                    <div class="mb-3 d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 80px; height: 80px; background: #f8fafc;">
                        <i class="fas fa-trophy text-muted opacity-50" style="font-size: 2.5rem;"></i>
                    </div>
                    <h5 class="fw-bold text-dark">No Active Awards</h5>
                    <p class="text-muted small">Your teachers haven't opened any voting polls yet.</p>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($polls as $poll): 
                        $has_voted = isset($voted_polls[$poll['id']]);
                    ?>
                        <div class="col-sm-6 col-lg-4 col-xl-3">
                            <div class="award-card">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div class="award-icon-wrapper mb-0 <?= $has_voted ? 'icon-voted' : 'icon-pending' ?>">
                                        <i class="fas <?= $has_voted ? 'fa-check-circle' : 'fa-medal' ?>"></i>
                                    </div>
                                    <span class="badge <?= $has_voted ? 'bg-success bg-opacity-10 text-success border border-success border-opacity-25' : 'bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25' ?> rounded-pill px-2 py-1 fw-semibold" style="font-size: 0.65rem;">
                                        <?= $has_voted ? 'Voted' : 'Pending' ?>
                                    </span>
                                </div>
                                
                                <h5 class="poll-title text-dark"><?= htmlspecialchars($poll['title']); ?></h5>
                                
                                <p class="poll-desc flex-grow-1" title="<?= htmlspecialchars($poll['description']); ?>">
                                    <?= htmlspecialchars($poll['description']) ?: 'No description provided for this award.'; ?>
                                </p>

                                <div class="mt-auto pt-2">
                                    <?php if ($has_voted): ?>
                                        <button class="btn btn-action btn-view-results" onclick='openResultsModal(<?= $poll['id']; ?>, <?= htmlspecialchars(json_encode($poll['title']), ENT_QUOTES, 'UTF-8'); ?>)'>
                                            <i class="fas fa-chart-bar me-1"></i> View Results
                                        </button>
                                    <?php else: ?>
                                        <button class="btn btn-action btn-vote-now" onclick='openVoteModal(<?= htmlspecialchars(json_encode($poll), ENT_QUOTES, 'UTF-8'); ?>)'>
                                            <i class="fas fa-vote-yea me-1"></i> Cast Vote
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="voteModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header-modern">
                <p class="text-white text-opacity-75 mb-1 fw-semibold text-uppercase tracking-wider" style="font-size: 0.75rem; letter-spacing: 0.05em;" id="vm_subject">Subject Code</p>
                <h5 class="modal-title" id="vm_title">Award Title</h5>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4 bg-white">
                <div class="bg-light p-3 rounded-3 mb-4 text-muted small border" style="font-size: 0.85rem;" id="vm_desc"></div>
                
                <form id="voteForm" method="POST" action="student_voting.php">
                    <input type="hidden" name="action" value="vote">
                    <input type="hidden" name="poll_id" id="vm_poll_id">
                    <input type="hidden" name="nominee_id" id="vm_nominee_id" required>

                    <div id="openPollContainer" style="display: none;">
                        <label class="form-label text-muted fw-semibold" style="font-size: 0.85rem;">Search for a classmate</label>
                        <div class="position-relative">
                            <div class="input-group search-input-group shadow-sm" style="border-radius: 12px; overflow: hidden;">
                                <span class="input-group-text border-end-0"><i class="fas fa-search text-muted"></i></span>
                                <input type="text" id="studentSearchInput" class="form-control border-start-0 ps-0" placeholder="Type a name..." autocomplete="off">
                            </div>
                            <div id="suggestionBox" class="list-group position-absolute w-100 shadow mt-1" style="display: none; z-index: 1050; max-height: 200px; overflow-y: auto; border-radius: 12px; background: white;">
                            </div>
                        </div>
                    </div>

                    <div id="preselectedPollContainer" style="display: none;">
                        <label class="form-label text-muted fw-semibold mb-3" style="font-size: 0.85rem;">Select your nominee</label>
                        <div id="radioNomineesList">
                        </div>
                    </div>

                    <button type="submit" class="btn btn-action btn-vote-now py-2 mt-4" style="border-radius: 12px; font-size: 0.95rem;" id="btnSubmitVote">
                        Submit Vote
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="resultsModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header-modern results-header">
                <p class="text-white text-opacity-75 mb-1 fw-semibold text-uppercase tracking-wider" style="font-size: 0.75rem; letter-spacing: 0.05em;">Live Results</p>
                <h5 class="modal-title" id="rm_title">Award Title</h5>
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0 bg-white">
                <div class="list-group list-group-flush" id="leaderboardList">
                </div>
            </div>
            <div class="modal-footer bg-light border-top p-3">
                <button type="button" class="btn btn-secondary px-4 py-2 rounded-pill fw-bold w-100" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    // Sidebar Toggle
    const toggleButton = document.getElementById("menu-toggle");
    if(toggleButton){
        toggleButton.onclick = function () { 
            document.getElementById("wrapper").classList.toggle("toggled"); 
        };
    }

    // --- DATA FROM PHP ---
    const allStudents = <?= json_encode($all_students); ?>;
    const preselectedNominees = <?= json_encode($preselected_nominees); ?>;
    const leaderboards = <?= json_encode($leaderboards); ?>;

    // --- VOTE MODAL LOGIC ---
    const voteModal = new bootstrap.Modal(document.getElementById('voteModal'));
    const searchInput = document.getElementById('studentSearchInput');
    const suggestionBox = document.getElementById('suggestionBox');
    const hiddenNomineeId = document.getElementById('vm_nominee_id');

    function openVoteModal(poll) {
        // Reset form
        document.getElementById('voteForm').reset();
        hiddenNomineeId.value = '';
        suggestionBox.style.display = 'none';
        
        // Set Headers
        document.getElementById('vm_title').textContent = poll.title;
        document.getElementById('vm_subject').textContent = poll.subject_code;
        document.getElementById('vm_desc').textContent = poll.description || 'No description provided for this award.';
        document.getElementById('vm_poll_id').value = poll.id;

        const openContainer = document.getElementById('openPollContainer');
        const preContainer = document.getElementById('preselectedPollContainer');
        const radioList = document.getElementById('radioNomineesList');

        if (poll.poll_type === 'preselected') {
            openContainer.style.display = 'none';
            preContainer.style.display = 'block';
            radioList.innerHTML = ''; // Clear old

            const nominees = preselectedNominees[poll.id] || [];
            
            if (nominees.length === 0) {
                radioList.innerHTML = '<div class="alert alert-warning text-center small border-warning">No nominees have been added to this poll yet.</div>';
                document.getElementById('btnSubmitVote').disabled = true;
            } else {
                document.getElementById('btnSubmitVote').disabled = false;
                nominees.forEach(nom => {
                    const html = `
                        <label class="nominee-radio-card d-block w-100">
                            <div class="form-check d-flex align-items-center mb-0">
                                <input class="form-check-input me-3 shadow-sm" type="radio" name="temp_radio" value="${nom.id}" required onchange="document.getElementById('vm_nominee_id').value = this.value">
                                <div>
                                    <div class="form-check-label text-dark">${nom.full_name}</div>
                                </div>
                            </div>
                        </label>
                    `;
                    radioList.insertAdjacentHTML('beforeend', html);
                });
            }
        } else {
            // Open Poll
            preContainer.style.display = 'none';
            openContainer.style.display = 'block';
            document.getElementById('btnSubmitVote').disabled = false;
        }

        voteModal.show();
    }

    // --- AUTOSUGGESTION FOR OPEN POLLS ---
    searchInput.addEventListener('input', function() {
        const query = this.value.toLowerCase().trim();
        suggestionBox.innerHTML = ''; 
        hiddenNomineeId.value = ''; // Reset ID if typing changes
        
        if (query.length < 1) {
            suggestionBox.style.display = 'none';
            return;
        }

        const matches = allStudents.filter(s => s.full_name.toLowerCase().includes(query));

        if (matches.length > 0) {
            suggestionBox.style.display = 'block';
            matches.slice(0, 10).forEach(match => {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'list-group-item list-group-item-action border-0 border-bottom py-2 px-3';
                item.innerHTML = `<div class="fw-bold text-dark" style="font-size: 0.9rem;">${match.full_name}</div>`;
                
                item.addEventListener('click', function() {
                    searchInput.value = match.full_name; 
                    hiddenNomineeId.value = match.id; 
                    suggestionBox.style.display = 'none'; 
                });
                suggestionBox.appendChild(item);
            });
        } else {
            suggestionBox.style.display = 'block';
            suggestionBox.innerHTML = '<div class="list-group-item text-muted small text-center py-3 border-0">No matching classmate found</div>';
        }
    });

    // Hide suggestions on outside click
    document.addEventListener('click', function(e) {
        if (!searchInput.contains(e.target) && !suggestionBox.contains(e.target)) {
            suggestionBox.style.display = 'none';
        }
    });

    // Prevent submission if ID is empty
    document.getElementById('voteForm').addEventListener('submit', function(e) {
        if (!hiddenNomineeId.value) {
            e.preventDefault();
            Swal.fire({ icon: 'warning', title: 'Wait!', text: 'Please select a valid nominee before submitting.' });
        }
    });

    // --- LEADERBOARD MODAL LOGIC (Matches view_voting_tally.php) ---
    const resultsModal = new bootstrap.Modal(document.getElementById('resultsModal'));
    
    function openResultsModal(pollId, pollTitle) {
        document.getElementById('rm_title').textContent = pollTitle;
        const listDiv = document.getElementById('leaderboardList');
        listDiv.innerHTML = '';

        const tally = leaderboards[pollId] || [];

        if (tally.length === 0) {
            listDiv.innerHTML = `
                <div class="p-4 text-center my-3">
                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-3" style="width: 60px; height: 60px; background: #f8fafc;">
                        <i class="fas fa-box-open text-muted opacity-50" style="font-size: 1.5rem;"></i>
                    </div>
                    <h6 class="text-dark fw-bold">No votes recorded yet</h6>
                    <p class="text-muted small mb-0">The leaderboard will update once voting begins.</p>
                </div>
            `;
        } else {
            // Calculate total votes for percentage bars
            const totalVotes = tally.reduce((sum, row) => sum + parseInt(row.total_votes), 0);

            tally.forEach((row, index) => {
                let rankBadge = '';
                if (index === 0) rankBadge = '<div class="rank-badge rank-1"><i class="fas fa-trophy"></i></div>';
                else if (index === 1) rankBadge = '<div class="rank-badge rank-2">2</div>';
                else if (index === 2) rankBadge = '<div class="rank-badge rank-3">3</div>';
                else rankBadge = `<div class="rank-badge rank-other">${index+1}</div>`;

                const percentage = Math.round((row.total_votes / totalVotes) * 100);
                
                // Uses the profile_pic URL directly from the database, or generates initials if empty
                const avatarImg = row.profile_pic ? row.profile_pic : 'https://ui-avatars.com/api/?name=' + encodeURIComponent(row.full_name) + '&background=e0e7ff&color=4f46e5&bold=true';

                const html = `
                    <div class="list-group-item leaderboard-item border-bottom py-3 px-3">
                        <div class="d-flex align-items-center mb-2">
                            ${rankBadge}
                            
                            <img src="${avatarImg}" 
                                 class="rounded-circle object-fit-cover shadow-sm mx-3" 
                                 style="width: 48px; height: 48px; border: 2px solid white;" 
                                 alt="${row.full_name}">

                            <div class="flex-grow-1">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="fw-bold text-dark" style="font-size: 0.95rem;">${row.full_name}</span>
                                    <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 rounded-pill px-2 py-1 fw-bold" style="font-size: 0.8rem;">
                                        ${row.total_votes} <span class="fw-normal opacity-75 ms-1">Votes</span>
                                    </span>
                                </div>
                            </div>
                        </div>
                        
                        <div style="padding-left: 95px;"> 
                            <div class="d-flex justify-content-between text-muted mb-1" style="font-size: 0.7rem; font-weight: 700; letter-spacing: 0.05em;">
                                <span>VOTE SHARE</span>
                                <span>${percentage}%</span>
                            </div>
                            <div class="progress shadow-sm">
                                <div class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: ${percentage}%"></div>
                            </div>
                        </div>
                    </div>
                `;
                listDiv.insertAdjacentHTML('beforeend', html);
            });
        }
        resultsModal.show();
    }

    // --- ALERTS ---
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({icon: 'success', title: 'Awesome!', text: '<?= $_SESSION['swal_success']; ?>', timer: 2500, showConfirmButton: false});
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({icon: 'error', title: 'Oops...', text: '<?= $_SESSION['swal_error']; ?>'});
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>
</script>
</body>
</html>