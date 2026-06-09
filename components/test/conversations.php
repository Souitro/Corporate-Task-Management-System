<?php
session_start();

// Include db.php that defines $mysqli
include '../../utils/db.php'; 

// Check if user is logged in
if (!isset($_SESSION['currentUser'])) {
    echo json_encode(['error' => 'User not logged in']);
    exit;
}

// Get current user ID from session
$user = $_SESSION['currentUser'];

// SQL query
$sql = "
    SELECT c.id, c.name, c.is_group 
    FROM _conversations c
    JOIN member_conversation mc ON c.id = mc.conversation_id
    WHERE mc.user_id = ?
    ORDER BY c.created_at DESC
";

// Prepare statement
if ($stmt = $conn->prepare($sql)) {
    $stmt->bind_param("i", $user); // Bind user ID
    $stmt->execute();

    $result = $stmt->get_result();
    $conversations = [];
    while ($row = $result->fetch_assoc()) {
        $conversations[] = $row;
    }

    echo json_encode($conversations);
    $stmt->close();
} else {
    echo json_encode(['error' => $conn->error]);
}
?>