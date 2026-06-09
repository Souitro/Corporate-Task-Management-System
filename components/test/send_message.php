<?php
session_start();
include '../../utils/db.php'; // Make sure this defines $mysqli

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['error' => 'User not logged in']);
    exit;
}

$user_id = $_SESSION['user_id'];

// Get POST data
$conversation_id = $_POST['conversation_id'] ?? null;
$message = $_POST['message'] ?? null;
$reply_to = $_POST['reply_to'] ?? null;

// Basic validation
if (!$conversation_id || !$message) {
    echo json_encode(['error' => 'Conversation ID and message are required']);
    exit;
}

// Prepare SQL statement
$sql = "
    INSERT INTO chats_messages (conversation_id, sender_id, message, reply_to)
    VALUES (?, ?, ?, ?)
";

$stmt = $mysqli->prepare($sql);
if (!$stmt) {
    echo json_encode(['error' => $mysqli->error]);
    exit;
}

// Bind parameters (i = integer, s = string, can be null)
$stmt->bind_param("iisi", $conversation_id, $user_id, $message, $reply_to);

// Execute
if ($stmt->execute()) {
    echo json_encode(['status' => 'success']);
} else {
    echo json_encode(['error' => $stmt->error]);
}

// Close statement
$stmt->close();
?>