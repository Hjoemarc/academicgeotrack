<?php
// logout.php
session_start();

// --- AUDIT TRAIL: LOG LOGOUT ACTION ---
if (isset($_SESSION['user_id'])) {
    require_once 'connection_db.php';
    
    $user_id = $_SESSION['user_id'];
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? null;
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
    
    // Log the action before destroying the session
    $stmt = $conn->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address, user_agent, created_at) VALUES (?, 'logout_success', 'User logged out successfully.', ?, ?, NOW())");
    if ($stmt) {
        $stmt->bind_param("iss", $user_id, $ip_address, $user_agent);
        $stmt->execute();
        $stmt->close();
    }
}
// --------------------------------------

// Destroy all session data
$_SESSION = array();

if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

session_destroy();

// Redirect to login page
header("Location: login.php");
exit();
?>