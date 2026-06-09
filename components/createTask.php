<?php
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: ../index.html'); exit; }
include '../utils/db.php';

$title         = trim($_POST['title']         ?? '');
$description   = trim($_POST['description']   ?? '');
$status        = trim($_POST['status']        ?? 'To do');
$priority      = trim($_POST['priority']      ?? 'Medium');
$dueDate       = trim($_POST['dueDate']       ?? '') ?: null;
$assigneeEmail = trim($_POST['assigneeEmail'] ?? $_SESSION['user_email']);
$department    = $_SESSION['department']      ?? 'General';

if (!$title) { header('Location: TasksModule.php?error=no_title'); exit; }

// Visibility
$isAdmin = in_array($_SESSION['role']??'', ['Admin','HR Manager']) || in_array($department, ['Admin','HR']);
if ($isAdmin && !empty($_POST['visibleDepartments'])) {
    $visibleDepartments = implode(',', array_map('trim', $_POST['visibleDepartments']));
} else {
    $visibleDepartments = $department . ',Admin,HR';
}

// Validate status
$r = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
preg_match("/^enum\((.*)\)$/", $r->fetch_assoc()['Type'], $m);
$allowed = str_getcsv($m[1], ',', "'");
if (!in_array($status, $allowed)) $status = $allowed[0];

$stmt = $conn->prepare(
    "INSERT INTO tasks (title, description, status, priority, assigneeEmail, department, dueDate, visibleDepartments, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())"
);
$stmt->bind_param('ssssssss', $title, $description, $status, $priority, $assigneeEmail, $department, $dueDate, $visibleDepartments);
$stmt->execute();

header('Location: TasksModule.php');
exit;
