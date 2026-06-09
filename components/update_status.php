<?php
session_start();
include '../utils/db.php'; // your MySQLi connection

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit;
}

$userId    = $_SESSION['user_id'];
$newStatus = $_POST['status'] ?? 'Offline';

// Validate allowed statuses
$allowedStatuses = ['Online','Busy','Do Not Disturb','Away','Offline'];
if (!in_array($newStatus, $allowedStatuses)) {
    echo json_encode(['success' => false, 'message' => 'Invalid status']);
    exit;
}

// Update DB
$stmt = $conn->prepare("UPDATE users SET status=? WHERE id=?");
if ($stmt === false) {
    echo json_encode(['success' => false, 'message' => $conn->error]);
    exit;
}
$stmt->bind_param("si", $newStatus, $userId);
$ok = $stmt->execute();
$stmt->close();

if ($ok) {
    // Update session so header/sidebar reflect immediately
    $_SESSION['user_status'] = $newStatus;
    echo json_encode(['success' => true, 'status' => $newStatus]);
} else {
    echo json_encode(['success' => false, 'message' => 'DB update failed']);
}