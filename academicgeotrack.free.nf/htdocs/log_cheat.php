<?php
// Set header to accept JSON
header("Content-Type: application/json");

// Get the raw POST data sent by the JavaScript fetch() command
$rawData = file_get_contents("php://input");

// Decode the JSON data
$data = json_decode($rawData, true);

if ($data) {
    $studentId = $data['student_id'];
    $reason = $data['reason'];
    $time = $data['time'];

    // Format the log message
    $logMessage = "[{$time}] Alert for {$studentId}: {$reason}" . PHP_EOL;

    // Save the message to a text file (easy to test on InfinityFree)
    // In a final version, you would insert this into a MySQL database.
    file_put_contents("cheat_logs.txt", $logMessage, FILE_APPEND);

    echo json_encode(["status" => "success", "message" => "Violation logged."]);
} else {
    echo json_encode(["status" => "error", "message" => "No data received."]);
}
?>