<?php
session_start();
include '../utils/db.php';
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success'=>false,'message'=>'Not logged in']); exit;
}

$id = (int)($_POST['id'] ?? 0);
if (!$id) { echo json_encode(['success'=>false,'message'=>'Missing task ID']); exit; }

// ── DELETE ──────────────────────────────────────────────────
if (!empty($_POST['delete'])) {
    $stmt = $conn->prepare("DELETE FROM tasks WHERE id=?");
    $stmt->bind_param("i", $id);
    echo json_encode(['success' => $stmt->execute()]);
    exit;
}

// ── STATUS-ONLY update (drag & drop) ───────────────────────
if (isset($_POST['status']) && count($_POST) <= 3) {
    $newStatus = $_POST['status'];
    // Validate against actual ENUM
    $r = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
    preg_match("/^enum\((.*)\)$/", $r->fetch_assoc()['Type'], $m);
    $allowed = str_getcsv($m[1], ',', "'");
    if (!in_array($newStatus, $allowed)) {
        echo json_encode(['success'=>false,'message'=>'Invalid status: '.$newStatus]); exit;
    }
    $stmt = $conn->prepare("UPDATE tasks SET status=? WHERE id=?");
    $stmt->bind_param("si", $newStatus, $id);
    echo json_encode(['success' => $stmt->execute(), 'status' => $newStatus]);
    exit;
}

// ── FULL UPDATE (edit modal save) ───────────────────────────
$title         = trim($_POST['title']         ?? '');
$description   = trim($_POST['description']   ?? '');
$priority      = trim($_POST['priority']      ?? 'Medium');
$dueDate       = trim($_POST['dueDate']       ?? '');
$status        = trim($_POST['status']        ?? '');
$assigneeEmail = trim($_POST['assigneeEmail'] ?? '');

if (!$title) { echo json_encode(['success'=>false,'message'=>'Title required']); exit; }

// Validate status against ENUM
$r = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
preg_match("/^enum\((.*)\)$/", $r->fetch_assoc()['Type'], $m);
$allowed = str_getcsv($m[1], ',', "'");
if ($status && !in_array($status, $allowed)) {
    $status = $allowed[0]; // fall back to first valid status
}

$stmt = $conn->prepare(
    "UPDATE tasks SET title=?, description=?, priority=?, dueDate=?, status=?, assigneeEmail=? WHERE id=?"
);
$stmt->bind_param("ssssssi", $title, $description, $priority, $dueDate, $status, $assigneeEmail, $id);
echo json_encode(['success' => $stmt->execute(), 'message' => $stmt->error ?: null]);
