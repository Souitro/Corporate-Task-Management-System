<?php
session_start();
header('Content-Type: application/json');
include '../../utils/db.php';

$userId = (int)($_SESSION['user_id'] ?? 0);
$action = $_GET['action'] ?? ($_POST['action'] ?? '');

if (!$userId) {
    http_response_code(401);
    echo json_encode(['error' => 'Not logged in']);
    exit;
}

// Support both FormData ($_POST) and JSON body
$input = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = !empty($_POST) ? $_POST : (json_decode(file_get_contents("php://input"), true) ?? []);
}

// Ensure reactions table exists and points to chats_messages
$conn->query("CREATE TABLE IF NOT EXISTS message_reactions (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    message_id INT NOT NULL,
    user_id    INT NOT NULL,
    emoji      VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_reaction (message_id, user_id, emoji),
    INDEX (message_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

switch ($action) {

    // ══════════════════════════════════════════════════════════
    // POST: toggle reaction (add if not exists, remove if exists)
    // ══════════════════════════════════════════════════════════
    case 'react':
        $msgId = (int)($input['message_id'] ?? 0);
        $emoji = mb_substr(trim($input['emoji'] ?? ''), 0, 8);
        if (!$msgId || !$emoji) { http_response_code(400); echo json_encode(['error'=>'Missing data']); exit; }

        // Verify message exists and user has access
        $ch = $conn->prepare("SELECT conversation_id FROM chats_messages WHERE id=? AND is_deleted=0 LIMIT 1");
        if (!$ch) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $ch->bind_param("i",$msgId); $ch->execute();
        $row = $ch->get_result()->fetch_assoc();
        if (!$row) { http_response_code(404); echo json_encode(['error'=>'Message not found']); exit; }

        // Check if already reacted
        $chk = $conn->prepare("SELECT id FROM message_reactions WHERE message_id=? AND user_id=? AND emoji=? LIMIT 1");
        $chk->bind_param("iis",$msgId,$userId,$emoji); $chk->execute();
        $exists = $chk->get_result()->fetch_assoc();

        if ($exists) {
            $d = $conn->prepare("DELETE FROM message_reactions WHERE message_id=? AND user_id=? AND emoji=?");
            if ($d) { $d->bind_param("iis",$msgId,$userId,$emoji); $d->execute(); }
            $reacted = false;
        } else {
            $ins = $conn->prepare("INSERT INTO message_reactions (message_id,user_id,emoji) VALUES(?,?,?)");
            if ($ins) { $ins->bind_param("iis",$msgId,$userId,$emoji); $ins->execute(); }
            $reacted = true;
        }

        // Return updated counts
        $r = $conn->query("
            SELECT emoji, COUNT(*) AS cnt,
                   MAX(CASE WHEN user_id=$userId THEN 1 ELSE 0 END) AS reacted_by_me
            FROM message_reactions WHERE message_id=$msgId
            GROUP BY emoji ORDER BY cnt DESC
        ");
        $reactions = [];
        if ($r) while ($row=$r->fetch_assoc())
            $reactions[] = ['emoji'=>$row['emoji'],'count'=>(int)$row['cnt'],'reacted_by_me'=>(bool)$row['reacted_by_me']];

        echo json_encode(['success'=>true,'reacted'=>$reacted,'reactions'=>$reactions]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: add reaction (explicit add, no toggle)
    // ══════════════════════════════════════════════════════════
    case 'add':
        $msgId = (int)($input['message_id'] ?? 0);
        $emoji = mb_substr(trim($input['emoji'] ?? ''), 0, 8);
        if (!$msgId || !$emoji) { http_response_code(400); echo json_encode(['error'=>'Missing data']); exit; }

        $stmt = $conn->prepare("INSERT INTO message_reactions (message_id,user_id,emoji,created_at)
                                VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE created_at=NOW()");
        if ($stmt) { $stmt->bind_param("iis",$msgId,$userId,$emoji); $stmt->execute(); }
        echo json_encode(['success'=>true]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: remove reaction
    // ══════════════════════════════════════════════════════════
    case 'remove':
        $msgId = (int)($input['message_id'] ?? 0);
        $emoji = mb_substr(trim($input['emoji'] ?? ''), 0, 8);
        if (!$msgId || !$emoji) { http_response_code(400); echo json_encode(['error'=>'Missing data']); exit; }

        $stmt = $conn->prepare("DELETE FROM message_reactions WHERE message_id=? AND user_id=? AND emoji=?");
        if ($stmt) { $stmt->bind_param("iis",$msgId,$userId,$emoji); $stmt->execute(); }
        echo json_encode(['success'=>true]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action: ' . htmlspecialchars($action)]);
}