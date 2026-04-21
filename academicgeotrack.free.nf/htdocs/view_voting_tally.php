<?php
// view_voting_tally.php
session_start();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Allow admin, teacher, and student
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher', 'student'])) {
    header("Location: login.php");
    exit;
}

require_once 'connection_db.php';

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$user_name = $_SESSION['full_name'] ?? ucfirst($user_role);

// --- FETCH LOGGED-IN USER'S PROFILE PICTURE ---
$user_profile_pic = null;
$stmt_user = $conn->prepare("SELECT profile_pic FROM users WHERE id = ?");
$stmt_user->bind_param("i", $user_id);
$stmt_user->execute();
$res_user = $stmt_user->get_result();
if ($user_data = $res_user->fetch_assoc()) {
    $user_profile_pic = $user_data['profile_pic'];
}
$stmt_user->close();

// --- DYNAMIC SIDEBAR ---
$sidebar_file = ($user_role === 'student') ? 'student_sidebar.php' : 'sidebar.php';

// --- FETCH POLLS ---
$polls = [];
if ($user_role === 'teacher') {
    $sql_polls = "
        SELECT p.*, s.subject_code, s.subject_name 
        FROM class_polls p
        JOIN subjects s ON p.subject_id = s.id
        WHERE p.teacher_id = ?
        ORDER BY p.created_at DESC
    ";
    $stmt = $conn->prepare($sql_polls);
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $res_polls = $stmt->get_result();
    while ($row = $res_polls->fetch_assoc()) {
        $polls[] = $row;
    }
    $stmt->close();
} else {
    $sql_polls = "
        SELECT p.*, s.subject_code, s.subject_name 
        FROM class_polls p
        JOIN subjects s ON p.subject_id = s.id
        ORDER BY p.created_at DESC
    ";
    $res_polls = $conn->query($sql_polls);
    while ($row = $res_polls->fetch_assoc()) {
        $polls[] = $row;
    }
}

// --- FETCH TALLIES FOR ALL POLLS ---
$leaderboards = [];
$sql_tally = "
    SELECT v.poll_id, st.full_name, COUNT(v.id) as total_votes
    FROM poll_votes v
    JOIN students st ON v.nominee_id = st.id
    GROUP BY v.poll_id, st.id, st.full_name
    ORDER BY total_votes DESC, st.full_name ASC
";
$res_tally = $conn->query($sql_tally);
while ($row = $res_tally->fetch_assoc()) {
    $leaderboards[$row['poll_id']][] = $row;
}

function getTotalVotes($poll_id, $leaderboards) {
    $total = 0;
    if (isset($leaderboards[$poll_id])) {
        foreach ($leaderboards[$poll_id] as $row) {
            $total += $row['total_votes'];
        }
    }
    return $total;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Voting Results & Tally - GeoTrack</title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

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
            padding: 1.25rem; /* Reduced padding for compactness */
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
            background: linear-gradient(135deg, #eef2ff 0%, #e0e7ff 100%); 
            color: var(--primary-color); 
            box-shadow: inset 0 2px 4px rgba(255,255,255,0.5);
        }
        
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

        .stat-box {
            background: #f8fafc;
            border-radius: 10px;
            padding: 0.6rem 0.85rem;
            border: 1px solid #f1f5f9;
            margin-bottom: 0.85rem;
        }
        
        .btn-view-results, .btn-closed {
            font-weight: 600;
            border-radius: 10px;
            padding: 0.5rem;
            font-size: 0.85rem;
            transition: all 0.2s ease;
        }

        .btn-view-results {
            background: white;
            color: var(--primary-color);
            border: 1px solid #e0e7ff;
        }

        .btn-view-results:hover {
            background: var(--primary-color);
            color: white;
            border-color: var(--primary-color);
        }
        
        .btn-closed {
            background: #f1f5f9;
            color: var(--text-muted);
            border: 1px solid transparent;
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
        
        .modal-header-modern h5 { 
            font-weight: 800; 
            font-size: 1.4rem; 
            letter-spacing: -0.025em;
            position: relative; 
            z-index: 2; 
            margin: 0; 
        }
        
        .modal-header-modern::after { 
            content: '\f080'; 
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
            background: linear-gradient(90deg, var(--primary-color) 0%, #818cf8 100%); 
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

        .search-input { 
            border-radius: 50px; 
            padding: 8px 16px 8px 40px; 
            border: 1px solid #e2e8f0; 
            background: #f8fafc; 
            width: 100%; 
            max-width: 280px; 
            font-size: 0.9rem;
            transition: all 0.2s;
        }
        .search-input:focus { 
            outline: none; 
            border-color: var(--primary-color); 
            background: #fff;
            box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.1); 
        }
        .search-wrapper { position: relative; }
        .search-icon { 
            position: absolute; 
            left: 14px; 
            top: 50%; 
            transform: translateY(-50%); 
            color: #94a3b8;
            font-size: 0.9rem;
        }

        .leaderboard-item { transition: background-color 0.2s; }
        .leaderboard-item:hover { background-color: #f8fafc !important; }
    </style>
</head>
<body>

<div class="d-flex" id="wrapper">
    <?php include $sidebar_file; ?>

    <div id="page-content-wrapper">
        <nav class="navbar px-4 py-3 sticky-top">
            <div class="d-flex align-items-center justify-content-between w-100 gap-3">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn btn-light d-md-none rounded-circle shadow-sm" id="menu-toggle" style="width:40px; height:40px;">
                        <i class="fas fa-bars"></i>
                    </button>
                    <div>
                        <h5 class="fw-bold m-0 text-dark d-none d-sm-block" style="letter-spacing: -0.02em;">Voting Results</h5>
                    </div>
                </div>
                
                <div class="d-flex align-items-center gap-3">
                    <div class="search-wrapper d-none d-md-block">
                        <i class="fas fa-search search-icon"></i>
                        <input type="text" id="pollSearch" class="search-input" placeholder="Search awards...">
                    </div>
                    
                    <div class="d-flex align-items-center gap-2 border-start ps-3">
                        <div class="text-end d-none d-sm-block lh-1">
                            <div class="fw-bold text-dark" style="font-size: 0.85rem;"><?= htmlspecialchars($user_name); ?></div>
                            <div class="text-muted" style="font-size: 0.7rem; font-weight: 500;"><?= ucfirst($user_role); ?></div>
                        </div>
                        
                        <?php if (!empty($user_profile_pic)): ?>
                            <img src="<?= htmlspecialchars($user_profile_pic); ?>" alt="Profile" class="rounded-circle object-fit-cover shadow-sm border border-2 border-white" style="width: 38px; height: 38px;">
                        <?php else: ?>
                            <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold shadow-sm border border-2 border-white" style="width: 38px; height: 38px; font-size: 1rem; background: linear-gradient(135deg, var(--primary-color), #818cf8);">
                                <?= strtoupper(substr($user_name, 0, 1)); ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </nav>

        <div class="container-fluid px-4 py-4">
            
            <div class="mb-4">
                <p class="text-muted mb-0" style="font-size: 0.95rem;">Explore the real-time leaderboards for all class awards.</p>
            </div>

            <?php if (empty($polls)): ?>
                <div class="text-center py-5 bg-white rounded-4 border" style="border-color: var(--card-border); box-shadow: var(--card-shadow);">
                    <div class="mb-3 d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 80px; height: 80px; background: #f8fafc;">
                        <i class="fas fa-trophy text-muted opacity-50" style="font-size: 2.5rem;"></i>
                    </div>
                    <h5 class="fw-bold text-dark">No Awards Available</h5>
                    <p class="text-muted small">There are currently no active or closed polls to display results for.</p>
                </div>
            <?php else: ?>
                <div class="row g-3" id="pollsGrid">
                    <?php foreach ($polls as $poll): 
                        $total_votes = getTotalVotes($poll['id'], $leaderboards);
                        $is_active = $poll['is_active'];
                    ?>
                        <div class="col-sm-6 col-lg-4 col-xl-3 poll-item">
                            <div class="award-card">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div class="award-icon-wrapper mb-0">
                                        <i class="fas fa-medal"></i>
                                    </div>
                                    <span class="badge <?= $is_active ? 'bg-success bg-opacity-10 text-success border border-success border-opacity-25' : 'bg-secondary bg-opacity-10 text-secondary border border-secondary border-opacity-25' ?> rounded-pill px-2 py-1 fw-semibold" style="font-size: 0.65rem;">
                                        <i class="fas <?= $is_active ? 'fa-circle fa-fade' : 'fa-lock' ?> me-1" style="font-size: 0.45rem; vertical-align: middle;"></i> 
                                        <?= $is_active ? 'Live' : 'Closed' ?>
                                    </span>
                                </div>
                                
                                <h5 class="poll-title text-dark"><?= htmlspecialchars($poll['title']); ?></h5>
                                
                                <p class="poll-desc flex-grow-1" title="<?= htmlspecialchars($poll['description']); ?>">
                                    <?= htmlspecialchars($poll['description']) ?: 'No description provided for this award.'; ?>
                                </p>
                                
                                <div class="stat-box mt-auto">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="text-muted fw-semibold" style="font-size: 0.75rem; letter-spacing: 0.02em;">Total Votes</span>
                                        <span class="fw-bold text-dark" style="font-size: 1rem;"><?= number_format($total_votes); ?></span>
                                    </div>
                                </div>

                                <button class="btn <?= $is_active ? 'btn-view-results' : 'btn-closed' ?> w-100" onclick='openTallyModal(<?= $poll['id']; ?>, <?= htmlspecialchars(json_encode($poll['title']), ENT_QUOTES, 'UTF-8'); ?>)'>
                                    <i class="fas fa-chart-bar me-1"></i> View Results
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="tallyModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header-modern">
                <p class="text-white text-opacity-75 mb-1 fw-semibold text-uppercase tracking-wider" style="font-size: 0.75rem; letter-spacing: 0.05em;">Live Results</p>
                <h5 class="modal-title" id="tm_title">Award Title</h5>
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

<script>
    // Sidebar Toggle
    const toggleButton = document.getElementById("menu-toggle");
    if(toggleButton){
        toggleButton.onclick = function () { 
            document.getElementById("wrapper").classList.toggle("toggled"); 
        };
    }

    // Search Filter
    const searchInput = document.getElementById('pollSearch');
    if (searchInput) {
        searchInput.addEventListener('keyup', function() {
            const filter = this.value.toLowerCase();
            const items = document.querySelectorAll('.poll-item');
            
            items.forEach(item => {
                const title = item.querySelector('.poll-title').textContent.toLowerCase();
                const desc = item.querySelector('.poll-desc').textContent.toLowerCase();
                
                if (title.includes(filter) || desc.includes(filter)) {
                    item.style.display = '';
                } else {
                    item.style.display = 'none';
                }
            });
        });
    }

    // --- DATA FROM PHP ---
    const leaderboards = <?= json_encode($leaderboards); ?>;

    // --- LEADERBOARD MODAL LOGIC ---
    const tallyModal = new bootstrap.Modal(document.getElementById('tallyModal'));
    
    function openTallyModal(pollId, pollTitle) {
        document.getElementById('tm_title').textContent = pollTitle;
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

                const html = `
                    <div class="list-group-item leaderboard-item border-bottom py-3 px-3">
                        <div class="d-flex align-items-center mb-2">
                            ${rankBadge}
                            
                            <div class="flex-grow-1 ms-3">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="fw-bold text-dark" style="font-size: 0.95rem;">${row.full_name}</span>
                                    <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 rounded-pill px-2 py-1 fw-bold" style="font-size: 0.8rem;">
                                        ${row.total_votes} <span class="fw-normal opacity-75 ms-1">Votes</span>
                                    </span>
                                </div>
                            </div>
                        </div>
                        
                        <div style="padding-left: 48px;"> 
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
        tallyModal.show();
    }
</script>
</body>
</html>