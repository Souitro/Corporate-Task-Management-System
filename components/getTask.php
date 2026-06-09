<?php
session_start();
include '../utils/db.php';

$id = $_GET['id'] ?? 0;
$stmt = $conn->prepare("SELECT * FROM tasks WHERE id=?");
$stmt->bind_param("i", $id);
$stmt->execute();
$result = $stmt->get_result();
$task = $result->fetch_assoc();
echo json_encode($task);