<?php
session_start();
include '../../utils/db.php'; // Make sure this defines $mysqli

// Get conversation ID from query parameters
if (!isset($_GET['conversation_id'])) {
    echo json_encode(['error' => 'No conversation ID provided']);
    exit;
}

$conversation_id = $_GET['conversation_id'];

// Prepare SQL statement
$sql = "
    SELECT m.id, m.message, m.sender_id, m.created_at, m.reply_to, m.is_edited
    FROM chats_messages m
    WHERE m.conversation_id = ?
      AND m.is_deleted = 0
    ORDER BY m.created_at ASC
";

$stmt = $conn->prepare($sql);
if (!$stmt) {
    echo json_encode(['error' => $conn->error]);
    exit;
}

// Bind parameters and execute
$stmt->bind_param("i", $conversation_id);
$stmt->execute();

// Fetch results
$result = $stmt->get_result();
$messages = [];
while ($row = $result->fetch_assoc()) {
    $messages[] = $row;
}

// Output JSON
echo json_encode($messages);

// Close statement
$stmt->close();
?>