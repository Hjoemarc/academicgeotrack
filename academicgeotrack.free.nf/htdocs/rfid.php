<?php
// rfid.php - ZPPSU Secure Kiosk & Mobile Attendance
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 0); // Suppress errors in UI, handle via JSON

// --- CONFIGURATION ---
define('ENFORCE_GEOLOCATION', false); // Set to true to force GPS check
define('DEFAULT_EARLY_MIN', 30);      // Minutes before class
define('DEFAULT_LATE_MIN', 15);       // Minutes late allowed
define('TIMEZONE', 'Asia/Manila');

date_default_timezone_set(TIMEZONE);

// --- DATABASE CONNECTION ---
$db_status = "Connected";
try {
    require_once 'connection_db.php';
    if ($conn->connect_error) throw new Exception($conn->connect_error);
} catch (Exception $e) {
    $db_status = "DB Error: " . $e->getMessage();
}

// --- EMAILER (Placeholder) ---
// use PHPMailer\PHPMailer\PHPMailer;
// use PHPMailer\PHPMailer\Exception;

// --- HELPER: Haversine Distance ---
function getDistance($lat1, $lon1, $lat2, $lon2) {
    if (($lat1 == $lat2) && ($lon1 == $lon2)) return 0;
    $theta = $lon1 - $lon2;
    $dist = sin(deg2rad($lat1)) * sin(deg2rad($lat2)) +  cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos(deg2rad($theta));
    $dist = acos($dist);
    $dist = rad2deg($dist);
    return ($dist * 60 * 1.1515 * 1.609344) * 1000; // Meters
}

// =========================================================================
//  METHOD 2: MOBILE DIRECT SCAN HANDLER (NTAG215 SMART LINK)
// =========================================================================
if ($_SERVER["REQUEST_METHOD"] == "GET" && isset($_GET['mobile_scan'])) {
    $uid = htmlspecialchars($_GET['mobile_scan']);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
        <title>ZPPSU Mobile Attendance</title>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;600;700;800&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
        <style>
            :root {
                --bg: #0f172a; --surface: #1e293b; --primary: #8a1400; --accent: #facc15;
                --success: #10b981; --danger: #ef4444; --warning: #f59e0b; --text: #f8fafc; --text-muted: #94a3b8;
            }
            body { font-family: 'Plus Jakarta Sans', sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 0; display: flex; align-items: center; justify-content: center; min-height: 100vh; overflow: hidden; }
            .bg-glow { position: absolute; width: 300px; height: 300px; background: var(--primary); filter: blur(150px); opacity: 0.3; border-radius: 50%; z-index: -1; top: -50px; left: -50px; }
            .mobile-card { background: rgba(30, 41, 59, 0.7); backdrop-filter: blur(20px); border: 1px solid rgba(255,255,255,0.05); border-radius: 24px; padding: 40px 20px; width: 90%; max-width: 400px; text-align: center; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.5); transition: all 0.4s ease; }
            
            /* Loader State */
            .radar { width: 80px; height: 80px; border-radius: 50%; border: 2px solid rgba(250, 204, 21, 0.3); margin: 0 auto 20px; position: relative; display: flex; align-items: center; justify-content: center; box-shadow: 0 0 20px rgba(250, 204, 21, 0.2); }
            .radar::after { content: ''; position: absolute; width: 100%; height: 100%; border-radius: 50%; border-top: 2px solid var(--accent); animation: spin 1s linear infinite; }
            .radar i { color: var(--accent); font-size: 1.5rem; animation: pulse 1.5s infinite; }
            
            /* Result State */
            .profile-pic { width: 90px; height: 90px; border-radius: 50%; object-fit: cover; border: 3px solid var(--surface); box-shadow: 0 0 0 3px var(--accent); margin: 0 auto 15px; display: none; }
            .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 6px 16px; border-radius: 20px; font-weight: 700; font-size: 0.85rem; text-transform: uppercase; margin-bottom: 15px; display: none; }
            .status-badge.success { background: rgba(16, 185, 129, 0.15); color: var(--success); border: 1px solid rgba(16, 185, 129, 0.3); }
            .status-badge.warning { background: rgba(245, 158, 11, 0.15); color: var(--warning); border: 1px solid rgba(245, 158, 11, 0.3); }
            .status-badge.danger { background: rgba(239, 68, 68, 0.15); color: var(--danger); border: 1px solid rgba(239, 68, 68, 0.3); }
            
            h2 { margin: 0 0 5px 0; font-size: 1.4rem; font-weight: 800; }
            .subtitle { color: var(--text-muted); font-size: 0.95rem; margin-bottom: 20px; line-height: 1.4;}
            .meta-info { background: rgba(0,0,0,0.2); border-radius: 12px; padding: 15px; text-align: left; font-size: 0.85rem; color: var(--text-muted); display: none; margin-top: 20px;}
            .meta-info span { display: block; color: var(--text); font-weight: 600; font-size: 0.95rem; margin-top: 2px; }
            
            @keyframes spin { 100% { transform: rotate(360deg); } }
            @keyframes pulse { 50% { opacity: 0.5; transform: scale(0.9); } }
        </style>
    </head>
    <body>
        <div class="bg-glow"></div>
        <div class="mobile-card" id="uiBox">
            <div class="radar" id="loader"><i class="fas fa-location-crosshairs"></i></div>
            
            <img src="" id="resPic" class="profile-pic">
            <div id="resBadge" class="status-badge"><i class="fas fa-check"></i> <span id="resStatus"></span></div>
            
            <h2 id="mainTitle">Authenticating...</h2>
            <div class="subtitle" id="subMsg">Acquiring GPS location securely. Please allow location access if prompted.</div>
            
            <div class="meta-info" id="metaBox">
                <div>Subject: <span id="metaSubj">-</span></div>
                <div style="margin-top: 10px;">Time Logged: <span id="metaTime">-</span></div>
            </div>
        </div>

        <script>
            function processMobileScan(lat, lng) {
                const fd = new FormData();
                fd.append('rfid_code', '<?php echo $uid; ?>');
                fd.append('lat', lat);
                fd.append('lng', lng);

                fetch('rfid.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(data => {
                    document.getElementById('loader').style.display = 'none';
                    
                    const titleEl = document.getElementById('mainTitle');
                    const msgEl = document.getElementById('subMsg');
                    const badgeEl = document.getElementById('resBadge');
                    
                    badgeEl.style.display = 'inline-flex';
                    badgeEl.className = 'status-badge ' + (data.theme === 'success' ? 'success' : (data.theme === 'warning' ? 'warning' : 'danger'));
                    document.getElementById('resStatus').innerText = data.title;
                    
                    if (data.student) {
                        const picEl = document.getElementById('resPic');
                        picEl.src = data.student.profile_pic || `https://ui-avatars.com/api/?name=${data.student.full_name}&background=1e293b&color=f8fafc`;
                        picEl.style.display = 'block';
                        titleEl.innerText = data.student.full_name;
                        
                        document.getElementById('metaBox').style.display = 'block';
                        document.getElementById('metaSubj').innerText = data.msg;
                        document.getElementById('metaTime').innerText = data.meta || new Date().toLocaleTimeString();
                        msgEl.innerText = data.student.student_id;
                    } else {
                        titleEl.innerText = "Authentication Failed";
                        msgEl.innerText = data.msg;
                    }
                })
                .catch(e => {
                    document.getElementById('loader').style.display = 'none';
                    document.getElementById('mainTitle').innerText = "Network Error";
                    document.getElementById('subMsg').innerText = "Could not reach the server. Check your connection.";
                });
            }

            // Get GPS then process
            if (navigator.geolocation) {
                navigator.geolocation.getCurrentPosition(
                    (pos) => processMobileScan(pos.coords.latitude, pos.coords.longitude),
                    (err) => processMobileScan(0, 0),
                    { enableHighAccuracy: true, timeout: 5000 }
                );
            } else {
                processMobileScan(0, 0);
            }
        </script>
    </body>
    </html>
    <?php
    exit(); 
}

// =========================================================================
//  AJAX PROCESSOR (Method 1 & Web NFC)
// =========================================================================
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['rfid_code'])) {
    header('Content-Type: application/json');
    
    $response = ['status' => 'error', 'title' => '', 'msg' => '', 'theme' => 'danger', 'sound' => 'error'];
    $uid = trim($_POST['rfid_code']);
    $lat = floatval($_POST['lat'] ?? 0);
    $lng = floatval($_POST['lng'] ?? 0);
    
    $today_str = date('Y-m-d');
    $day_name = date('l');      
    $now_time = time();

    // 1. CARD ASSIGNMENT CHECK
    $stmt = $conn->prepare("
        SELECT s.id, s.full_name, s.student_id, s.email, u.profile_pic, y.year_name 
        FROM students s
        LEFT JOIN users u ON s.user_id = u.id
        LEFT JOIN years y ON s.year_id = y.id
        WHERE s.rfid_uid = ? AND s.status = 'active' LIMIT 1
    ");
    $stmt->bind_param("s", $uid);
    $stmt->execute();
    $student = $stmt->get_result()->fetch_assoc();

    if (!$student) {
        $response['title'] = "UNREGISTERED CARD";
        $response['msg'] = "Card UID: $uid is not assigned to any active student.";
        echo json_encode($response); exit;
    }

    // 2. SCHEDULE CHECK
    $sched_query = "
        SELECT 
            sub.id as subject_id, sub.subject_code, sub.subject_name,
            e.section_id, sec.section_name,
            COALESCE(so.start_time, sch.start_time) as start_time,
            COALESCE(so.end_time, sch.end_time) as end_time,
            aw.early_min_before, aw.late_start_min_after
        FROM enrollments e
        JOIN subjects sub ON e.subject_id = sub.id
        LEFT JOIN sections sec ON e.section_id = sec.id
        LEFT JOIN schedules sch ON (sub.id = sch.subject_id AND sch.section_id = e.section_id)
        LEFT JOIN schedule_overrides so ON (sub.id = so.subject_id AND so.section_id = e.section_id AND so.override_date = ?)
        LEFT JOIN attendance_windows aw ON sub.id = aw.subject_id
        WHERE e.student_id = ? AND e.status = 'Enrolled'
        AND ( (sch.day_of_week = ?) OR (so.override_date IS NOT NULL) )
        ORDER BY start_time ASC
    ";
    
    $stmt = $conn->prepare($sched_query);
    $stmt->bind_param("sis", $today_str, $student['id'], $day_name);
    $stmt->execute();
    $schedules = $stmt->get_result();

    $valid_class = null;
    $nearest_miss = null;

    while ($class = $schedules->fetch_assoc()) {
        if ($class['start_time'] == '00:00:00') continue;

        $class_start = strtotime($today_str . ' ' . $class['start_time']);
        $diff_mins = ($now_time - $class_start) / 60;
        
        $early_limit = $class['early_min_before'] ?? DEFAULT_EARLY_MIN;
        $late_limit = $class['late_start_min_after'] ?? DEFAULT_LATE_MIN;

        if ($diff_mins >= -$early_limit && $diff_mins <= 60) {
            $class['status'] = ($diff_mins <= $late_limit) ? 'Present' : 'Late';
            $valid_class = $class;
            break; 
        }
        $nearest_miss = $class; 
        $nearest_miss['diff'] = $diff_mins;
    }

    if (!$valid_class) {
        $response['student'] = $student;
        if ($nearest_miss) {
            $time_fmt = date('h:i A', strtotime($nearest_miss['start_time']));
            if ($nearest_miss['diff'] < 0) {
                $response['title'] = "TOO EARLY";
                $response['msg'] = "Class {$nearest_miss['subject_code']} starts at $time_fmt.";
                $response['theme'] = 'warning'; $response['sound'] = 'warning';
            } else {
                $response['title'] = "CLASS ENDED";
                $response['msg'] = "Window closed for {$nearest_miss['subject_code']} ($time_fmt).";
                $response['theme'] = 'danger'; $response['sound'] = 'error';
            }
        } else {
            $response['title'] = "NO SCHEDULE";
            $response['msg'] = "No active classes found for today.";
            $response['theme'] = 'warning'; $response['sound'] = 'warning';
        }
        echo json_encode($response); exit;
    }

    // 3. GEOFENCE CHECK
    $fence_check = $conn->query("SELECT latitude, longitude, radius_meters FROM geolocation_fences WHERE is_active = 1 AND target_type = 'all_school' LIMIT 1");
    if ($fence = $fence_check->fetch_assoc()) {
        if ($lat != 0 && $lng != 0) {
            $dist = getDistance($lat, $lng, $fence['latitude'], $fence['longitude']);
            if ($dist > $fence['radius_meters']) {
                $response['title'] = "OUT OF RANGE";
                $response['msg'] = "You are " . round($dist) . "m away from campus.";
                $response['theme'] = 'danger';
                $response['student'] = $student;
                $response['sound'] = 'error';
                echo json_encode($response); exit;
            }
        } elseif (ENFORCE_GEOLOCATION) {
            $response['title'] = "LOCATION REQUIRED";
            $response['msg'] = "Please enable GPS to scan.";
            $response['theme'] = 'danger';
            echo json_encode($response); exit;
        }
    }

    // 4. RECORD ATTENDANCE
    $chk = $conn->prepare("SELECT id, status, recorded_at FROM attendance_records WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
    $chk->bind_param("iis", $student['id'], $valid_class['subject_id'], $today_str);
    $chk->execute();
    
    if ($chk->get_result()->num_rows > 0) {
        $response['title'] = "ALREADY LOGGED";
        $response['msg'] = "Attendance for {$valid_class['subject_code']} exists.";
        $response['theme'] = 'info';
        $response['sound'] = 'warning';
    } else {
        $ins = $conn->prepare("INSERT INTO attendance_records (student_id, subject_id, attendance_date, status, recorded_at, section_id, notes, file_latitude, file_longitude) VALUES (?, ?, ?, ?, NOW(), ?, 'Kiosk/Mobile Scan', ?, ?)");
        $ins->bind_param("iissidd", $student['id'], $valid_class['subject_id'], $today_str, $valid_class['status'], $valid_class['section_id'], $lat, $lng);
        
        if ($ins->execute()) {
            $response['status'] = 'success';
            $response['title'] = strtoupper($valid_class['status']);
            $response['msg'] = "{$valid_class['subject_code']} - {$valid_class['subject_name']}";
            $response['theme'] = ($valid_class['status'] == 'Late') ? 'warning' : 'success';
            $response['sound'] = 'success';
        } else {
            $response['title'] = "DATABASE ERROR";
            $response['msg'] = "Could not save record.";
        }
    }
    
    $response['student'] = $student;
    $response['meta'] = date('h:i A');
    echo json_encode($response); 
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>ZPPSU Secure Kiosk</title>
    
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;700&family=Plus+Jakarta+Sans:wght@300;400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <style>
        :root {
            --bg-body: #020617; --surface: #0f172a; --surface-light: rgba(30, 41, 59, 0.7);
            --primary: #8a1400; --accent: #facc15;
            --success: #10b981; --danger: #ef4444; --warning: #f59e0b; --info: #3b82f6;
            --text-main: #f8fafc; --text-muted: #94a3b8;
        }

        body { margin: 0; font-family: 'Plus Jakarta Sans', sans-serif; background-color: var(--bg-body); color: var(--text-main); height: 100vh; overflow: hidden; display: flex; flex-direction: column; }
        .bg-mesh { position: absolute; inset: 0; background: radial-gradient(circle at 20% 30%, rgba(138, 20, 0, 0.15) 0%, transparent 50%), radial-gradient(circle at 80% 80%, rgba(250, 204, 21, 0.08) 0%, transparent 40%); z-index: -1; }

        /* --- HEADER --- */
        .top-bar { padding: 20px 40px; display: flex; justify-content: space-between; align-items: center; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(20px); border-bottom: 1px solid rgba(255,255,255,0.05); z-index: 10; }
        .brand { display: flex; align-items: center; gap: 15px; }
        .brand-icon { width: 45px; height: 45px; background: linear-gradient(135deg, var(--primary), #b91c1c); border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; color: white; box-shadow: 0 4px 15px rgba(138, 20, 0, 0.4); }
        .brand-text h1 { margin: 0; font-size: 1.3rem; font-weight: 800; letter-spacing: -0.02em; }
        .brand-text p { margin: 0; font-size: 0.8rem; color: var(--text-muted); font-weight: 600; letter-spacing: 0.1em; text-transform: uppercase; }
        .clock-container { text-align: right; }
        #time { font-family: 'JetBrains Mono', monospace; font-size: 2rem; font-weight: 800; color: var(--text-main); line-height: 1; }
        #time span { color: var(--accent); }
        #date { font-size: 0.9rem; color: var(--text-muted); font-weight: 500; margin-top: 4px; text-transform: uppercase; }

        /* --- MAIN LAYOUT --- */
        .layout { display: flex; flex: 1; overflow: hidden; }
        
        /* Left: Scanner */
        .stage-left { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; position: relative; }
        .scanner-visual { position: relative; width: 350px; height: 350px; display: flex; align-items: center; justify-content: center; }
        .scan-ring-outer { position: absolute; inset: 0; border-radius: 50%; border: 1px solid rgba(255,255,255,0.05); box-shadow: inset 0 0 60px rgba(0,0,0,0.5); }
        .scan-ring-inner { position: absolute; inset: 20px; border-radius: 50%; border: 2px dashed rgba(250, 204, 21, 0.3); animation: spin 15s linear infinite; }
        .scan-ring-active { position: absolute; inset: 40px; border-radius: 50%; border: 3px solid transparent; border-top-color: var(--primary); border-right-color: var(--primary); animation: spin 2s cubic-bezier(0.68, -0.55, 0.265, 1.55) infinite; filter: drop-shadow(0 0 15px var(--primary)); }
        .scan-icon-container { width: 120px; height: 120px; background: rgba(15, 23, 42, 0.8); backdrop-filter: blur(10px); border-radius: 50%; display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,0.1); z-index: 2; box-shadow: 0 10px 30px rgba(0,0,0,0.5); }
        .scan-icon-container i { font-size: 3.5rem; color: var(--text-main); animation: pulse 2s infinite; }
        .stage-left h2 { margin: 40px 0 10px 0; font-size: 2.2rem; font-weight: 800; background: linear-gradient(to right, #fff, #94a3b8); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }
        .stage-left p { color: var(--text-muted); font-size: 1.1rem; }

        /* Right: Recent Feed */
        .stage-right { width: 400px; background: rgba(15, 23, 42, 0.4); border-left: 1px solid rgba(255,255,255,0.05); display: flex; flex-direction: column; }
        .feed-header { padding: 25px 30px 15px 30px; font-weight: 700; font-size: 0.9rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.1em; display: flex; align-items: center; gap: 10px; }
        .feed-header i { color: var(--accent); }
        .feed-list { flex: 1; padding: 0 30px 30px 30px; overflow-y: hidden; display: flex; flex-direction: column; gap: 15px; }
        
        /* Feed Item styling */
        .feed-item { background: var(--surface-light); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.05); border-radius: 16px; padding: 15px; display: flex; align-items: center; gap: 15px; transform: translateX(50px); opacity: 0; animation: slideIn 0.4s forwards cubic-bezier(0.16, 1, 0.3, 1); }
        .feed-item img { width: 45px; height: 45px; border-radius: 50%; object-fit: cover; background: #000; }
        .feed-item-info { flex: 1; overflow: hidden; }
        .feed-item-name { font-weight: 700; font-size: 0.95rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: var(--text-main); }
        .feed-item-meta { font-size: 0.8rem; color: var(--text-muted); display: flex; justify-content: space-between; margin-top: 4px; }
        .feed-item-status { width: 8px; height: 8px; border-radius: 50%; }

        /* --- BOTTOM STATUS BAR --- */
        .status-bar { padding: 12px 40px; background: var(--surface); display: flex; justify-content: space-between; align-items: center; font-family: 'JetBrains Mono', monospace; font-size: 0.8rem; color: var(--text-muted); border-top: 1px solid rgba(255,255,255,0.05); }
        .status-indicators { display: flex; gap: 20px; }
        .indicator { display: flex; align-items: center; gap: 8px; }
        .dot { width: 8px; height: 8px; border-radius: 50%; background-color: var(--success); box-shadow: 0 0 10px var(--success); }
        .dot.error { background-color: var(--danger); box-shadow: 0 0 10px var(--danger); }

        /* --- MODAL OVERLAY --- */
        .modal-overlay { position: fixed; inset: 0; background: rgba(2, 6, 23, 0.85); backdrop-filter: blur(25px); z-index: 100; display: none; align-items: center; justify-content: center; opacity: 0; transition: opacity 0.3s ease; }
        .modal-card { width: 500px; background: var(--surface); border: 1px solid rgba(255,255,255,0.1); border-radius: 24px; padding: 40px; text-align: center; box-shadow: 0 30px 60px rgba(0,0,0,0.6); transform: scale(0.9); transition: transform 0.4s cubic-bezier(0.16, 1, 0.3, 1); position: relative; overflow: hidden; }
        .modal-card::before { content: ''; position: absolute; top: 0; left: 0; width: 100%; height: 6px; }
        .res-success .modal-card::before { background: var(--success); box-shadow: 0 0 20px var(--success); }
        .res-warning .modal-card::before { background: var(--warning); box-shadow: 0 0 20px var(--warning); }
        .res-danger .modal-card::before { background: var(--danger); box-shadow: 0 0 20px var(--danger); }
        .res-info .modal-card::before { background: var(--info); box-shadow: 0 0 20px var(--info); }
        
        .modal-icon { font-size: 4.5rem; margin-bottom: 20px; display: inline-block; }
        .res-success .modal-icon { color: var(--success); filter: drop-shadow(0 0 15px rgba(16, 185, 129, 0.3)); }
        .res-warning .modal-icon { color: var(--warning); filter: drop-shadow(0 0 15px rgba(245, 158, 11, 0.3)); }
        .res-danger .modal-icon { color: var(--danger); filter: drop-shadow(0 0 15px rgba(239, 68, 68, 0.3)); }
        .res-info .modal-icon { color: var(--info); filter: drop-shadow(0 0 15px rgba(59, 130, 246, 0.3)); }

        .modal-title { font-size: 2rem; font-weight: 800; margin: 0; text-transform: uppercase; letter-spacing: -0.02em; color: var(--text-main); }
        .modal-msg { font-size: 1.1rem; color: var(--text-muted); margin: 10px 0 30px 0; }
        
        .modal-profile { display: flex; align-items: center; background: rgba(255,255,255,0.03); padding: 20px; border-radius: 16px; border: 1px solid rgba(255,255,255,0.05); text-align: left; }
        .modal-profile img { width: 70px; height: 70px; border-radius: 50%; border: 2px solid var(--accent); margin-right: 20px; object-fit: cover; }
        .modal-name { font-size: 1.2rem; font-weight: 700; color: white; display: block; margin-bottom: 5px; }
        .modal-meta { font-size: 0.9rem; color: var(--text-muted); font-family: 'JetBrains Mono', monospace; }

        /* --- MOBILE NFC FAB --- */
        .nfc-fab { position: fixed; bottom: 60px; right: 40px; background: var(--primary); color: white; width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center; box-shadow: 0 10px 25px rgba(138, 20, 0, 0.4); border: 2px solid rgba(255,255,255,0.1); cursor: pointer; z-index: 50; display: none; transition: all 0.2s; }
        .nfc-fab:hover { transform: scale(1.05); background: #991b1b; }
        .nfc-fab:active { transform: scale(0.95); }

        /* --- ANIMATIONS & UTILS --- */
        @keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
        @keyframes pulse { 0% { opacity: 0.8; transform: scale(0.95); } 50% { opacity: 1; transform: scale(1.05); } 100% { opacity: 0.8; transform: scale(0.95); } }
        @keyframes slideIn { to { transform: translateX(0); opacity: 1; } }
        #rfid_input { position: absolute; top: -1000px; opacity: 0; }

        @media (max-width: 900px) {
            .stage-right { display: none; }
            .top-bar { padding: 15px 20px; }
            .status-bar { padding: 10px 20px; }
            .brand-text p { display: none; }
            #time { font-size: 1.5rem; }
            .scanner-visual { width: 280px; height: 280px; }
            .nfc-fab { bottom: 60px; right: 20px; }
        }
    </style>
</head>
<body>

<div class="bg-mesh"></div>

<div class="top-bar">
    <div class="brand">
        <div class="brand-icon"><i class="fas fa-shield-halved"></i></div>
        <div class="brand-text">
            <h1>ZPPSU KIOSK</h1>
            <p>Secure Attendance System</p>
        </div>
    </div>
    <div class="clock-container">
        <div id="time">00:00<span>:00</span></div>
        <div id="date">Loading Date...</div>
    </div>
</div>

<div class="layout">
    <div class="stage-left">
        <div class="scanner-visual">
            <div class="scan-ring-outer"></div>
            <div class="scan-ring-inner"></div>
            <div class="scan-ring-active"></div>
            <div class="scan-icon-container">
                <i class="fas fa-id-card"></i>
            </div>
        </div>
        <h2>Awaiting Scan</h2>
        <p>Tap your ID card on the terminal reader</p>
    </div>

    <div class="stage-right">
        <div class="feed-header"><i class="fas fa-bolt"></i> Live Feed</div>
        <div class="feed-list" id="feedList">
            <div style="text-align: center; color: var(--text-muted); font-size: 0.85rem; margin-top: 20px; font-style: italic;">No scans yet for this session...</div>
        </div>
    </div>
</div>

<div class="status-bar">
    <div class="status-indicators">
        <div class="indicator"><div class="dot" id="dbDot"></div> Database: <?php echo ($db_status == "Connected") ? "Online" : "Error"; ?></div>
        <div class="indicator"><div class="dot" id="gpsDot"></div> GPS Locked</div>
    </div>
    <div>System Ready</div>
</div>

<div id="modalOverlay" class="modal-overlay">
    <div id="modalContainer" class="modal-container res-info"> <div class="modal-card">
            <i class="fas fa-circle-notch fa-spin modal-icon" id="modIcon"></i>
            <h1 class="modal-title" id="modTitle">Processing...</h1>
            <p class="modal-msg" id="modMsg">Verifying credentials</p>
            <div id="modProfileBox" style="display:none;">
                <div class="modal-profile">
                    <img id="modPic" src="">
                    <div>
                        <span class="modal-name" id="modName">Name</span>
                        <span class="modal-meta" id="modMeta">ID</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<button class="nfc-fab" id="nfcBtn" onclick="startNFC()" title="Use Phone NFC">
    <i class="fas fa-nfc-symbol fa-xl"></i>
</button>

<input type="text" id="rfid_input" inputmode="none" autofocus autocomplete="off">

<script>
    const input = document.getElementById('rfid_input');
    const modalOverlay = document.getElementById('modalOverlay');
    const modalContainer = document.getElementById('modalContainer');
    const feedList = document.getElementById('feedList');
    
    // --- LIVE CLOCK ---
    setInterval(() => {
        const now = new Date();
        const hrs = String(now.getHours()).padStart(2, '0');
        const mins = String(now.getMinutes()).padStart(2, '0');
        const secs = String(now.getSeconds()).padStart(2, '0');
        document.getElementById('time').innerHTML = `${hrs}:${mins}<span>:${secs}</span>`;
        document.getElementById('date').innerText = now.toLocaleDateString('en-US', {weekday: 'long', month:'long', day:'numeric', year:'numeric'});
    }, 1000);

    // --- GPS TRACKING ---
    let lat = 0, lng = 0;
    if(navigator.geolocation) {
        navigator.geolocation.watchPosition(
            pos => { lat = pos.coords.latitude; lng = pos.coords.longitude; document.getElementById('gpsDot').className = 'dot'; },
            err => { document.getElementById('gpsDot').className = 'dot error'; },
            { enableHighAccuracy: true }
        );
    }

    // --- AUDIO ENGINE ---
    const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
    function playTone(type) {
        if(audioCtx.state === 'suspended') audioCtx.resume();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.connect(gain); gain.connect(audioCtx.destination);
        const now = audioCtx.currentTime;
        
        if(type === 'success') {
            osc.frequency.setValueAtTime(523.25, now); osc.frequency.setValueAtTime(659.25, now + 0.1); gain.gain.exponentialRampToValueAtTime(0.001, now + 0.4); osc.start(now); osc.stop(now + 0.4);
        } else if(type === 'error') {
            osc.type = 'sawtooth'; osc.frequency.setValueAtTime(150, now); gain.gain.exponentialRampToValueAtTime(0.001, now + 0.4); osc.start(now); osc.stop(now + 0.4);
        } else {
            osc.type = 'square'; osc.frequency.setValueAtTime(440, now); gain.gain.exponentialRampToValueAtTime(0.001, now + 0.3); osc.start(now); osc.stop(now + 0.3);
        }
    }

    // --- KIOSK INPUT LOGIC ---
    document.addEventListener('click', () => input.focus());
    setInterval(() => input.focus(), 1000);
    
    input.addEventListener('change', function() {
        if(this.value.length > 3) processScan(this.value.trim());
        this.value = '';
    });

    function processScan(uid) {
        // Show loading state immediately
        showModal({ status: 'loading', title: 'Authenticating', msg: 'Verifying ID: ' + uid, theme: 'info' });
        
        const fd = new FormData();
        fd.append('rfid_code', uid);
        fd.append('lat', lat);
        fd.append('lng', lng);

        fetch(window.location.href, { method: 'POST', body: fd })
        .then(res => res.json())
        .then(data => {
            showModal(data);
            playTone(data.sound);
            if(data.student && data.status === 'success') addToFeed(data);
        })
        .catch(err => {
            showModal({ status: 'error', title: 'Network Error', msg: 'Cannot reach server', theme: 'danger', sound: 'error' });
            playTone('error');
        });
    }

    // --- MODAL UI ---
    let modalTimeout;
    function showModal(data) {
        clearTimeout(modalTimeout);
        
        const icons = { 'success': 'fa-check-circle', 'danger': 'fa-times-circle', 'warning': 'fa-triangle-exclamation', 'info': 'fa-fingerprint fa-beat-fade' };
        
        modalContainer.className = `modal-container res-${data.theme}`;
        document.getElementById('modIcon').className = `fas ${icons[data.theme]} modal-icon`;
        document.getElementById('modTitle').innerText = data.title;
        document.getElementById('modMsg').innerText = data.msg;

        if (data.student && data.status !== 'loading') {
            document.getElementById('modProfileBox').style.display = 'block';
            document.getElementById('modName').innerText = data.student.full_name;
            document.getElementById('modMeta').innerText = data.student.student_id;
            document.getElementById('modPic').src = data.student.profile_pic || `https://ui-avatars.com/api/?name=${data.student.full_name}&background=1e293b&color=f8fafc`;
        } else {
            document.getElementById('modProfileBox').style.display = 'none';
        }

        modalOverlay.style.display = 'flex';
        void modalOverlay.offsetWidth; // force reflow
        modalOverlay.style.opacity = '1';
        modalContainer.querySelector('.modal-card').style.transform = 'scale(1)';

        if(data.status !== 'loading') {
            modalTimeout = setTimeout(hideModal, 3500);
        }
    }

    function hideModal() {
        modalOverlay.style.opacity = '0';
        modalContainer.querySelector('.modal-card').style.transform = 'scale(0.9)';
        setTimeout(() => modalOverlay.style.display = 'none', 300);
    }

    // --- LIVE FEED UI ---
    function addToFeed(data) {
        // Clear initial message if exists
        if(feedList.innerHTML.includes('No scans yet')) feedList.innerHTML = '';
        
        const color = data.theme === 'success' ? 'var(--success)' : 'var(--warning)';
        const pic = data.student.profile_pic || `https://ui-avatars.com/api/?name=${data.student.full_name}&background=1e293b&color=f8fafc`;
        
        const item = document.createElement('div');
        item.className = 'feed-item';
        item.innerHTML = `
            <img src="${pic}">
            <div class="feed-item-info">
                <div class="feed-item-name">${data.student.full_name}</div>
                <div class="feed-item-meta">
                    <span>${data.student.student_id}</span>
                    <span>${data.meta}</span>
                </div>
            </div>
            <div class="feed-item-status" style="background-color: ${color}; box-shadow: 0 0 8px ${color}"></div>
        `;
        
        feedList.prepend(item);
        if(feedList.children.length > 6) feedList.removeChild(feedList.lastChild); // Keep max 6
    }

    // --- WEB NFC API (For Android Chrome Fallback) ---
    if ('NDEFReader' in window) {
        document.getElementById('nfcBtn').style.display = 'flex';
    }

    // Correctly process 7-byte NTAG215 to match 4-byte USB Reader output
    function convertNfcToDecimal(serial) {
        let hexParts = serial.split(':');
        // Truncate 7-byte down to 4-byte so phone matches USB kiosk format!
        if (hexParts.length > 4) hexParts = hexParts.slice(0, 4); 
        
        let hex = hexParts.join('');
        let reversedHex = "";
        for (let i = hex.length - 2; i >= 0; i -= 2) reversedHex += hex.substr(i, 2);
        
        try {
            return BigInt("0x" + reversedHex).toString().padStart(10, '0');
        } catch (e) { return serial; }
    }
    
    async function startNFC() {
        try {
            const ndef = new NDEFReader();
            await ndef.scan();
            const btn = document.getElementById('nfcBtn');
            btn.style.backgroundColor = 'var(--success)'; 
            btn.innerHTML = '<i class="fas fa-wifi fa-beat"></i>';
            
            ndef.onreading = event => {
                const decimalId = convertNfcToDecimal(event.serialNumber);
                processScan(decimalId);
            };
        } catch (error) { alert("NFC Error: " + error); }
    }
</script>
</body>
</html>