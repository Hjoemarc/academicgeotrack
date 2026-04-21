<?php
// api_get_students.php
header('Content-Type: application/json'); // Tell VB.NET to expect JSON
header('Access-Control-Allow-Origin: *');

require_once 'connection_db.php';

// Simple Security: Require an API key in the URL
$api_key = isset($_GET['api_key']) ? $_GET['api_key'] : '';
if ($api_key !== 'geotrack_secret_123') {
    echo json_encode(["status" => "error", "message" => "Unauthorized API Key"]);
    exit();
}

// Fetch all students
$sql = "SELECT id, student_id, full_name FROM students ORDER BY full_name ASC";
$result = $conn->query($sql);

$students = [];
if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $students[] = $row;
    }
}

// Output the data as a JSON array
echo json_encode([
    "status" => "success",
    "total_records" => count($students),
    "data" => $students
]);
?>