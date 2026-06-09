<?php
// mark_notification.php
// Marks one or all notifications as read for the current user.
session_start();
include '../utils/db.php';

header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

$userId = (int)$_SESSION['user_id'];

// Mark ALL as read
if (!empty($_POST['all'])) {
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
    $stmt->bind_param("i", $userId);
    $ok = $stmt->execute();
    echo json_encode(['success' => $ok, 'affected' => $stmt->affected_rows]);
    exit;
}

// Mark single notification as read
$id = (int)($_POST['id'] ?? 0);
if (!$id) {
    echo json_encode(['success' => false, 'message' => 'No notification ID']);
    exit;
}

$stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
$stmt->bind_param("ii", $id, $userId);
$ok = $stmt->execute();
echo json_encode(['success' => $ok]);
