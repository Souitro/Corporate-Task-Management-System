<?php
session_start();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Not logged in']);
    exit;
}

include '../../utils/db.php';

$userId = (int)$_SESSION['user_id'];
$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');

// ── Helpers ───────────────────────────────────────────────────
function isMember(mysqli $conn, int $channelId, int $userId): bool {
    $s = $conn->prepare("SELECT id FROM channel_members WHERE channel_id=? AND user_id=? LIMIT 1");
    if (!$s) return false;
    $s->bind_param("ii", $channelId, $userId);
    $s->execute();
    return (bool)$s->get_result()->fetch_row();
}

function fmtTime(string $dt): string {
    $ts = strtotime($dt);
    if (date('d-m-Y', $ts) === date('d-m-Y')) {
        $h = (int)date('G', $ts);
        $m = date('i', $ts);
        $p = $h >= 12 ? 'PM' : 'AM';
        $h = $h % 12 ?: 12;
        return "$h:$m $p";
    }
    return date('d M Y, g:i A', $ts);
}

function markRead(mysqli $conn, int $channelId, int $userId): void {
    $s = $conn->prepare("UPDATE channel_members SET last_read_at=NOW() WHERE channel_id=? AND user_id=?");
    if ($s) { $s->bind_param("ii", $channelId, $userId); $s->execute(); }
}

function upsertStatus(mysqli $conn, int $userId, string $status): void {
    $conn->query("CREATE TABLE IF NOT EXISTS user_status (
        user_id INT PRIMARY KEY, status ENUM('online','away','busy','offline') DEFAULT 'offline',
        last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $s = $conn->prepare("INSERT INTO user_status (user_id,status,last_seen) VALUES(?,?,NOW())
                         ON DUPLICATE KEY UPDATE status=VALUES(status),last_seen=NOW()");
    if ($s) { $s->bind_param("is", $userId, $status); $s->execute(); }
}

// ── Route ─────────────────────────────────────────────────────
switch ($action) {

    // ══════════════════════════════════════════════════════════
    // GET: messages for a channel
    // ══════════════════════════════════════════════════════════
    case 'get_messages':
        $channelId = (int)($_GET['channel_id'] ?? 0);
        $before    = (int)($_GET['before']     ?? 0);
        $limit     = min((int)($_GET['limit']  ?? 50), 100);

        if (!$channelId) { http_response_code(400); echo json_encode(['error'=>'channel_id required']); exit; }
        if (!isMember($conn, $channelId, $userId)) { http_response_code(403); echo json_encode(['error'=>'Access denied']); exit; }

        $whereBefore = $before ? "AND m.id < $before" : '';
        $stmt = $conn->prepare("
            SELECT
                m.id,
                m.conversation_id AS channel_id,
                m.sender_id,
                m.message         AS content,
                'Text'            AS message_type,
                NULL              AS file_path,
                NULL              AS file_name,
                m.reply_to        AS reply_to_id,
                m.is_edited,
                m.is_deleted,
                m.created_at,
                u.name            AS sender_name,
                u.avatar          AS sender_avatar,
                rm.message        AS reply_preview,
                ru.name           AS reply_sender_name
            FROM chats_messages m
            JOIN users u              ON u.id  = m.sender_id
            LEFT JOIN chats_messages rm ON rm.id = m.reply_to
            LEFT JOIN users ru          ON ru.id = rm.sender_id
            WHERE m.conversation_id = ? $whereBefore AND m.is_deleted = 0
            ORDER BY m.id DESC
            LIMIT ?
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("ii", $channelId, $limit);
        $stmt->execute();
        $msgs = array_reverse($stmt->get_result()->fetch_all(MYSQLI_ASSOC));

        // Reactions
        $msgIds    = array_column($msgs, 'id');
        $reactions = [];
        if ($msgIds) {
            $in = implode(',', array_map('intval', $msgIds));
            $r  = $conn->query("
                SELECT mr.message_id, mr.emoji, COUNT(*) AS cnt,
                       MAX(CASE WHEN mr.user_id=$userId THEN 1 ELSE 0 END) AS reacted_by_me
                FROM message_reactions mr WHERE mr.message_id IN ($in)
                GROUP BY mr.message_id, mr.emoji ORDER BY cnt DESC
            ");
            if ($r) while ($row = $r->fetch_assoc())
                $reactions[$row['message_id']][] = ['emoji'=>$row['emoji'],'count'=>(int)$row['cnt'],'reacted_by_me'=>(bool)$row['reacted_by_me']];
        }
        foreach ($msgs as &$m) {
            $m['reactions']      = $reactions[$m['id']] ?? [];
            $m['mine']           = ($m['sender_id'] == $userId);
            $m['created_at_fmt'] = fmtTime($m['created_at']);
        }
        unset($m);

        markRead($conn, $channelId, $userId);
        echo json_encode(['messages' => $msgs, 'has_more' => count($msgs) === $limit]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: send a message
    // ══════════════════════════════════════════════════════════
    case 'send_message':
        $channelId = (int)($_POST['channel_id']  ?? 0);
        $content   = trim($_POST['content']      ?? '');
        $replyTo   = (int)($_POST['reply_to_id'] ?? 0) ?: null;

        if (!$channelId) { http_response_code(400); echo json_encode(['error'=>'channel_id required']); exit; }
        if (!$content)   { http_response_code(400); echo json_encode(['error'=>'Message cannot be empty']); exit; }
        if (!isMember($conn, $channelId, $userId)) { http_response_code(403); echo json_encode(['error'=>'Not a channel member']); exit; }

        $content = strip_tags($content, '<b><i><u><s><code><pre><br>');

        $stmt = $conn->prepare("
            INSERT INTO chats_messages (conversation_id, sender_id, message, reply_to, created_at, updated_at)
            VALUES (?, ?, ?, ?, NOW(), NOW())
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("iisi", $channelId, $userId, $content, $replyTo);
        if (!$stmt->execute()) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }

        $msgId = $conn->insert_id;
        markRead($conn, $channelId, $userId);

        // Return the new message for immediate render
        $row = $conn->query("
            SELECT m.id, m.conversation_id AS channel_id, m.sender_id,
                   m.message AS content, 'Text' AS message_type,
                   NULL AS file_path, NULL AS file_name,
                   m.reply_to AS reply_to_id, m.is_edited, m.is_deleted, m.created_at,
                   u.name AS sender_name, u.avatar AS sender_avatar,
                   NULL AS reply_preview, NULL AS reply_sender_name
            FROM chats_messages m
            JOIN users u ON u.id=m.sender_id
            WHERE m.id=$msgId LIMIT 1
        ")->fetch_assoc();

        if ($row) {
            $row['mine']           = true;
            $row['reactions']      = [];
            $row['created_at_fmt'] = fmtTime($row['created_at']);
        }
        echo json_encode(['message' => $row]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: poll for new messages
    // ══════════════════════════════════════════════════════════
    case 'poll':
        $channelId = (int)($_GET['channel_id'] ?? 0);
        $lastId    = (int)($_GET['last_id']    ?? 0);

        if (!$channelId || !isMember($conn, $channelId, $userId)) {
            echo json_encode(['messages' => [], 'typing' => []]);
            break;
        }

        upsertStatus($conn, $userId, 'online');

        $stmt = $conn->prepare("
            SELECT m.id, m.conversation_id AS channel_id, m.sender_id,
                   m.message AS content, 'Text' AS message_type,
                   NULL AS file_path, NULL AS file_name,
                   m.reply_to AS reply_to_id, m.is_edited, m.is_deleted, m.created_at,
                   u.name AS sender_name, u.avatar AS sender_avatar
            FROM chats_messages m
            JOIN users u ON u.id=m.sender_id
            WHERE m.conversation_id=? AND m.id>? AND m.is_deleted=0
            ORDER BY m.id ASC LIMIT 50
        ");
        if (!$stmt) { echo json_encode(['messages'=>[],'typing'=>[]]); break; }
        $stmt->bind_param("ii", $channelId, $lastId);
        $stmt->execute();
        $newMsgs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        foreach ($newMsgs as &$m) {
            $m['mine']           = ($m['sender_id'] == $userId);
            $m['created_at_fmt'] = fmtTime($m['created_at']);
            $m['reactions']      = [];
        }
        unset($m);

        // Typing indicators
        $typing = [];
        $tr = $conn->prepare("
            SELECT u.id, u.name FROM user_status us
            JOIN users u ON u.id=us.user_id
            JOIN channel_members cm ON cm.channel_id=? AND cm.user_id=us.user_id
            WHERE us.user_id != ? AND us.status='online'
              AND us.last_seen > DATE_SUB(NOW(), INTERVAL 8 SECOND)
              AND us.user_id NOT IN (
                  SELECT sender_id FROM chats_messages
                  WHERE conversation_id=? AND created_at > DATE_SUB(NOW(), INTERVAL 3 SECOND)
              )
        ");
        if ($tr) { $tr->bind_param("iii",$channelId,$userId,$channelId); $tr->execute(); $typing=$tr->get_result()->fetch_all(MYSQLI_ASSOC); }

        if (!empty($newMsgs)) markRead($conn, $channelId, $userId);
        echo json_encode(['messages' => $newMsgs, 'typing' => $typing]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: thread replies
    // ══════════════════════════════════════════════════════════
    case 'get_thread':
        $parentId = (int)($_GET['message_id'] ?? 0);
        if (!$parentId) { http_response_code(400); echo json_encode(['error'=>'message_id required']); exit; }

        $ch = $conn->prepare("SELECT conversation_id FROM chats_messages WHERE id=? LIMIT 1");
        if (!$ch) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $ch->bind_param("i", $parentId); $ch->execute();
        $row = $ch->get_result()->fetch_assoc();
        if (!$row || !isMember($conn, $row['conversation_id'], $userId)) { http_response_code(403); echo json_encode(['error'=>'Access denied']); exit; }

        $stmt = $conn->prepare("
            SELECT m.id, m.sender_id, m.message AS content, m.is_edited, m.is_deleted, m.created_at,
                   u.name AS sender_name, u.avatar AS sender_avatar
            FROM chats_messages m JOIN users u ON u.id=m.sender_id
            WHERE m.reply_to=? AND m.is_deleted=0 ORDER BY m.created_at ASC
        ");
        $stmt->bind_param("i", $parentId); $stmt->execute();
        $replies = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $ps = $conn->prepare("SELECT m.id, m.sender_id, m.message AS content, m.created_at, u.name AS sender_name
                               FROM chats_messages m JOIN users u ON u.id=m.sender_id WHERE m.id=? LIMIT 1");
        $ps->bind_param("i", $parentId); $ps->execute();
        $parent = $ps->get_result()->fetch_assoc();
        if ($parent) $parent['created_at_fmt'] = fmtTime($parent['created_at']);

        foreach ($replies as &$r) { $r['mine'] = ($r['sender_id']==$userId); $r['created_at_fmt'] = fmtTime($r['created_at']); }
        unset($r);

        echo json_encode(['parent' => $parent, 'replies' => $replies]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: send thread reply
    // ══════════════════════════════════════════════════════════
    case 'send_thread_reply':
        $parentId = (int)($_POST['message_id'] ?? 0);
        $content  = trim($_POST['content']     ?? '');
        if (!$parentId || !$content) { http_response_code(400); echo json_encode(['error'=>'Missing data']); exit; }

        $ch = $conn->prepare("SELECT conversation_id FROM chats_messages WHERE id=? LIMIT 1");
        if (!$ch) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $ch->bind_param("i", $parentId); $ch->execute();
        $row = $ch->get_result()->fetch_assoc();
        if (!$row || !isMember($conn, $row['conversation_id'], $userId)) { http_response_code(403); echo json_encode(['error'=>'Access denied']); exit; }

        $channelId = $row['conversation_id'];
        $content   = strip_tags($content, '<b><i><u><s><code><pre><br>');

        $stmt = $conn->prepare("INSERT INTO chats_messages (conversation_id,sender_id,message,reply_to,created_at,updated_at) VALUES(?,?,?,?,NOW(),NOW())");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("iisi", $channelId, $userId, $content, $parentId);
        $stmt->execute();

        $msgId = $conn->insert_id;
        $msg = $conn->query("SELECT m.id, m.sender_id, m.message AS content, m.created_at, u.name AS sender_name
                              FROM chats_messages m JOIN users u ON u.id=m.sender_id WHERE m.id=$msgId LIMIT 1")->fetch_assoc();
        if ($msg) { $msg['mine'] = true; $msg['created_at_fmt'] = fmtTime($msg['created_at']); }
        echo json_encode(['success' => true, 'message' => $msg]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: mark channel as read
    // ══════════════════════════════════════════════════════════
    case 'mark_read':
        $channelId = (int)($_POST['channel_id'] ?? 0);
        if ($channelId) markRead($conn, $channelId, $userId);
        echo json_encode(['success' => true]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: edit message
    // ══════════════════════════════════════════════════════════
    case 'edit_message':
        $msgId   = (int)($_POST['message_id'] ?? 0);
        $content = trim($_POST['content']     ?? '');
        if (!$msgId || !$content) { http_response_code(400); echo json_encode(['error'=>'Missing data']); exit; }

        $stmt = $conn->prepare("SELECT sender_id FROM chats_messages WHERE id=? AND is_deleted=0 LIMIT 1");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("i",$msgId); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) { http_response_code(404); echo json_encode(['error'=>'Message not found']); exit; }
        if ($row['sender_id'] != $userId) { http_response_code(403); echo json_encode(['error'=>'Permission denied']); exit; }

        $content = strip_tags($content, '<b><i><u><s><code><pre><br>');
        $upd = $conn->prepare("UPDATE chats_messages SET message=?,is_edited=1,updated_at=NOW() WHERE id=?");
        if ($upd) { $upd->bind_param("si",$content,$msgId); $upd->execute(); }
        echo json_encode(['success'=>true,'content'=>$content]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: delete message
    // ══════════════════════════════════════════════════════════
    case 'delete_message':
        $msgId = (int)($_POST['message_id'] ?? 0);
        if (!$msgId) { http_response_code(400); echo json_encode(['error'=>'Missing data']); exit; }

        $stmt = $conn->prepare("SELECT sender_id FROM chats_messages WHERE id=? AND is_deleted=0 LIMIT 1");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("i",$msgId); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) { http_response_code(404); echo json_encode(['error'=>'Message not found']); exit; }
        if ($row['sender_id'] != $userId) { http_response_code(403); echo json_encode(['error'=>'Permission denied']); exit; }

        $del = $conn->prepare("UPDATE chats_messages SET is_deleted=1,deleted_at=NOW(),updated_at=NOW() WHERE id=?");
        if ($del) { $del->bind_param("i",$msgId); $del->execute(); }
        echo json_encode(['success' => true]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: set status
    // ══════════════════════════════════════════════════════════
    case 'set_status':
        $status = $_POST['status'] ?? 'online';
        if (!in_array($status,['online','away','busy','offline'])) $status='online';
        upsertStatus($conn, $userId, $status);
        echo json_encode(['success'=>true]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action: ' . htmlspecialchars($action)]);
}