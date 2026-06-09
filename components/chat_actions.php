<?php
/**
 * chat_actions.php — fixed to match actual DB schema
 *
 * Real tables:
 *   chats_messages  : id, conversation_id, sender_id, message,
 *                     created_at, updated_at, deleted_at, reply_to,
 *                     is_edited, is_deleted
 *   channels        : id, name, channel_type, department, created_by, is_archived
 *   channel_members : channel_id, user_id, role, last_read_at
 *   users           : id, name, email, role, department, avatar, is_active
 *
 * Auto-created:
 *   message_reactions, user_status
 */

session_start();

if (empty($_SESSION['user_id']) || empty($_SESSION['is_active']) || empty($_SESSION['user_email'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorised']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

include '../utils/db.php';

$userId   = (int)$_SESSION['user_id'];
$userRole = $_SESSION['role']       ?? 'Employee';
$userName = $_SESSION['name']       ?? ($_SESSION['user_email'] ?? 'User');
$userDept = $_SESSION['department'] ?? '';

$isAdmin   = ($userRole === 'Admin');
$isManager = in_array($userRole, [
    'Admin','HR Manager','IT Manager',
    'Sales Manager','Finance Manager','Operations Manager',
]);

$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');

// ── Ensure extra tables exist ─────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS message_reactions (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    message_id INT NOT NULL,
    user_id    INT NOT NULL,
    emoji      VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_reaction (message_id, user_id, emoji),
    INDEX (message_id),
    FOREIGN KEY (message_id) REFERENCES chats_messages(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)    REFERENCES users(id)           ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$conn->query("CREATE TABLE IF NOT EXISTS user_status (
    user_id   INT PRIMARY KEY,
    status    ENUM('online','away','busy','offline') DEFAULT 'offline',
    last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
)");

// ── CSRF check for POST ───────────────────────────────────────
if ($isPost) {
    $csrfIn = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrfIn)) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid CSRF token']);
        exit;
    }
}

// ── Route ─────────────────────────────────────────────────────
switch ($action) {

    // ══════════════════════════════════════════════════════════
    // GET: list channels + DMs
    // ══════════════════════════════════════════════════════════
    case 'get_channels':
        upsertStatus($conn, $userId, 'online');

        $stmt = $conn->prepare("
            SELECT
                c.id, c.name, c.channel_type, c.department,
                cm.last_read_at,
                (SELECT COUNT(*) FROM chats_messages m
                 WHERE m.conversation_id = c.id
                   AND m.is_deleted = 0
                   AND m.created_at > COALESCE(cm.last_read_at, '2000-01-01')
                ) AS unread,
                (SELECT m2.message FROM chats_messages m2
                 WHERE m2.conversation_id = c.id AND m2.is_deleted = 0
                 ORDER BY m2.created_at DESC LIMIT 1
                ) AS last_message,
                (SELECT m2.created_at FROM chats_messages m2
                 WHERE m2.conversation_id = c.id AND m2.is_deleted = 0
                 ORDER BY m2.created_at DESC LIMIT 1
                ) AS last_message_at
            FROM channels c
            JOIN channel_members cm ON cm.channel_id = c.id AND cm.user_id = ?
            WHERE c.is_archived = 0
            ORDER BY last_message_at DESC, c.name ASC
        ");
        if (!$stmt) respond_err('Query error: ' . $conn->error);
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $channels = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        foreach ($channels as &$ch) {
            if ($ch['channel_type'] === 'Direct') {
                $other = $conn->prepare("
                    SELECT u.id, u.name, u.role, u.department,
                           COALESCE(us.status,'offline') AS status
                    FROM channel_members cm
                    JOIN users u ON u.id = cm.user_id
                    LEFT JOIN user_status us ON us.user_id = u.id
                    WHERE cm.channel_id = ? AND cm.user_id != ?
                    LIMIT 1
                ");
                $other->bind_param("ii", $ch['id'], $userId);
                $other->execute();
                $row = $other->get_result()->fetch_assoc();
                if ($row) {
                    $ch['display_name']  = $row['name'];
                    $ch['other_user_id'] = $row['id'];
                    $ch['other_role']    = $row['role'];
                    $ch['other_dept']    = $row['department'];
                    $ch['other_status']  = $row['status'];
                }
            } else {
                $ch['display_name'] = $ch['name'];
            }
            $ch['unread'] = (int)$ch['unread'];
        }
        unset($ch);

        echo json_encode(['channels' => $channels]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: messages for a channel (paginated)
    // ══════════════════════════════════════════════════════════
    case 'get_messages':
        $channelId = (int)($_GET['channel_id'] ?? 0);
        $before    = (int)($_GET['before']     ?? 0);
        $limit     = min((int)($_GET['limit']  ?? 50), 100);

        if (!$channelId) respond_err('channel_id required');
        if (!isMember($conn, $channelId, $userId)) respond_err('Access denied', 403);

        $whereBefore = $before ? "AND m.id < $before" : '';
        $stmt = $conn->prepare("
            SELECT
                m.id,
                m.conversation_id AS channel_id,
                m.sender_id,
                m.message AS content,
                'Text'    AS message_type,
                NULL      AS file_path,
                NULL      AS file_name,
                m.reply_to AS reply_to_id,
                m.is_edited,
                m.is_deleted,
                m.created_at,
                u.name AS sender_name,
                u.role AS sender_role,
                u.avatar AS sender_avatar,
                rm.message AS reply_preview,
                ru.name    AS reply_sender_name
            FROM chats_messages m
            JOIN users u ON u.id = m.sender_id
            LEFT JOIN chats_messages rm ON rm.id = m.reply_to
            LEFT JOIN users ru          ON ru.id = rm.sender_id
            WHERE m.conversation_id = ? $whereBefore
              AND m.is_deleted = 0
            ORDER BY m.id DESC
            LIMIT ?
        ");
        if (!$stmt) respond_err('Query error: ' . $conn->error);
        $stmt->bind_param("ii", $channelId, $limit);
        $stmt->execute();
        $msgs = array_reverse($stmt->get_result()->fetch_all(MYSQLI_ASSOC));

        $msgIds    = array_column($msgs, 'id');
        $reactions = [];
        if ($msgIds) {
            $in = implode(',', array_map('intval', $msgIds));
            $r  = $conn->query("
                SELECT mr.message_id, mr.emoji,
                       COUNT(*) AS cnt,
                       MAX(CASE WHEN mr.user_id=$userId THEN 1 ELSE 0 END) AS reacted_by_me
                FROM message_reactions mr
                WHERE mr.message_id IN ($in)
                GROUP BY mr.message_id, mr.emoji
                ORDER BY mr.message_id, cnt DESC
            ");
            if ($r) {
                while ($row = $r->fetch_assoc()) {
                    $reactions[$row['message_id']][] = [
                        'emoji'         => $row['emoji'],
                        'count'         => (int)$row['cnt'],
                        'reacted_by_me' => (bool)$row['reacted_by_me'],
                    ];
                }
            }
        }
        foreach ($msgs as &$m) {
            $m['reactions']      = $reactions[$m['id']] ?? [];
            $m['mine']           = ($m['sender_id'] == $userId);
            $m['created_at_fmt'] = fmtTime($m['created_at']);
        }
        unset($m);

        markRead($conn, $channelId, $userId);

        echo json_encode([
            'messages' => $msgs,
            'has_more' => count($msgs) === $limit,
        ]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: thread replies for a parent message
    // ══════════════════════════════════════════════════════════
    case 'get_thread':
        $parentId = (int)($_GET['message_id'] ?? 0);
        if (!$parentId) respond_err('message_id required');

        $ch = $conn->prepare("SELECT conversation_id FROM chats_messages WHERE id=? LIMIT 1");
        if (!$ch) respond_err('Query error');
        $ch->bind_param("i", $parentId); $ch->execute();
        $row = $ch->get_result()->fetch_assoc();
        if (!$row || !isMember($conn, $row['conversation_id'], $userId)) respond_err('Access denied', 403);

        $stmt = $conn->prepare("
            SELECT m.id, m.sender_id, m.message AS content,
                   m.is_edited, m.is_deleted, m.created_at,
                   u.name AS sender_name, u.avatar AS sender_avatar, u.role AS sender_role
            FROM chats_messages m
            JOIN users u ON u.id = m.sender_id
            WHERE m.reply_to = ? AND m.is_deleted = 0
            ORDER BY m.created_at ASC
        ");
        $stmt->bind_param("i", $parentId); $stmt->execute();
        $replies = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $ps = $conn->prepare("
            SELECT m.id, m.sender_id, m.message AS content, m.created_at,
                   u.name AS sender_name
            FROM chats_messages m
            JOIN users u ON u.id = m.sender_id
            WHERE m.id = ? LIMIT 1
        ");
        $ps->bind_param("i", $parentId); $ps->execute();
        $parent = $ps->get_result()->fetch_assoc();
        if ($parent) $parent['created_at_fmt'] = fmtTime($parent['created_at']);

        foreach ($replies as &$r) {
            $r['mine']           = ($r['sender_id'] == $userId);
            $r['created_at_fmt'] = fmtTime($r['created_at']);
        }
        unset($r);

        echo json_encode(['parent' => $parent, 'replies' => $replies]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: search users
    // ══════════════════════════════════════════════════════════
    case 'get_users':
        $q = '%' . trim($_GET['q'] ?? '') . '%';
        $stmt = $conn->prepare("
            SELECT u.id, u.name, u.role, u.department,
                   COALESCE(us.status,'offline') AS status
            FROM users u
            LEFT JOIN user_status us ON us.user_id = u.id
            WHERE u.id != ? AND u.is_active = 1
              AND (u.name LIKE ? OR u.email LIKE ? OR u.department LIKE ?)
            ORDER BY u.name
            LIMIT 20
        ");
        if (!$stmt) respond_err('Query error');
        $stmt->bind_param("isss", $userId, $q, $q, $q);
        $stmt->execute();
        echo json_encode(['users' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: unread counts per channel
    // ══════════════════════════════════════════════════════════
    case 'get_unread_counts':
        $stmt = $conn->prepare("
            SELECT c.id AS channel_id,
                   COUNT(m.id) AS unread
            FROM channels c
            JOIN channel_members cm ON cm.channel_id = c.id AND cm.user_id = ?
            LEFT JOIN chats_messages m ON m.conversation_id = c.id
                AND m.is_deleted = 0
                AND m.created_at > COALESCE(cm.last_read_at, '2000-01-01')
            WHERE c.is_archived = 0
            GROUP BY c.id
        ");
        if (!$stmt) respond_err('Query error');
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $rows   = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $counts = [];
        foreach ($rows as $r) $counts[(int)$r['channel_id']] = (int)$r['unread'];
        echo json_encode(['counts' => $counts]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: poll — new messages since last_id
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
            SELECT m.id,
                   m.conversation_id AS channel_id,
                   m.sender_id,
                   m.message AS content,
                   'Text'    AS message_type,
                   NULL      AS file_path,
                   NULL      AS file_name,
                   m.reply_to AS reply_to_id,
                   m.is_edited, m.is_deleted, m.created_at,
                   u.name AS sender_name, u.role AS sender_role,
                   u.avatar AS sender_avatar
            FROM chats_messages m
            JOIN users u ON u.id = m.sender_id
            WHERE m.conversation_id = ? AND m.id > ? AND m.is_deleted = 0
            ORDER BY m.id ASC
            LIMIT 50
        ");
        if (!$stmt) respond_err('Query error');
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
        $tr = $conn->prepare("
            SELECT u.id, u.name
            FROM user_status us
            JOIN users u ON u.id = us.user_id
            JOIN channel_members cm ON cm.channel_id = ? AND cm.user_id = us.user_id
            WHERE us.user_id != ?
              AND us.status = 'online'
              AND us.last_seen > DATE_SUB(NOW(), INTERVAL 8 SECOND)
              AND us.user_id NOT IN (
                  SELECT sender_id FROM chats_messages
                  WHERE conversation_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 3 SECOND)
              )
        ");
        $typing = [];
        if ($tr) {
            $tr->bind_param("iii", $channelId, $userId, $channelId);
            $tr->execute();
            $typing = $tr->get_result()->fetch_all(MYSQLI_ASSOC);
        }

        if (!empty($newMsgs)) markRead($conn, $channelId, $userId);

        echo json_encode(['messages' => $newMsgs, 'typing' => $typing]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: send a message
    // ══════════════════════════════════════════════════════════
    case 'send_message':
        $channelId = (int)($_POST['channel_id']  ?? 0);
        $content   = trim($_POST['content']      ?? '');
        $replyTo   = (int)($_POST['reply_to_id'] ?? 0) ?: null;

        if (!$channelId) respond_err('channel_id required');
        if (!isMember($conn, $channelId, $userId)) respond_err('Not a channel member', 403);
        if (!$content)   respond_err('Message cannot be empty');

        $content = strip_tags($content, '<b><i><u><s><code><pre><br>');

        $stmt = $conn->prepare("
            INSERT INTO chats_messages
                (conversation_id, sender_id, message, reply_to, created_at, updated_at)
            VALUES (?, ?, ?, ?, NOW(), NOW())
        ");
        if (!$stmt) respond_err('DB error: ' . $conn->error);
        $stmt->bind_param("iisi", $channelId, $userId, $content, $replyTo);
        if (!$stmt->execute()) respond_err('DB error: ' . $conn->error);

        $msgId = $conn->insert_id;
        markRead($conn, $channelId, $userId);

        $msg = fetchMessage($conn, $msgId, $userId);
        echo json_encode(['success' => true, 'message' => $msg]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: send thread reply
    // ══════════════════════════════════════════════════════════
    case 'send_thread_reply':
        $parentId = (int)($_POST['message_id'] ?? 0);
        $content  = trim($_POST['content']     ?? '');
        if (!$parentId || !$content) respond_err('message_id and content required');

        $ch = $conn->prepare("SELECT conversation_id FROM chats_messages WHERE id=? LIMIT 1");
        if (!$ch) respond_err('Query error');
        $ch->bind_param("i", $parentId); $ch->execute();
        $row = $ch->get_result()->fetch_assoc();
        if (!$row) respond_err('Parent message not found');
        if (!isMember($conn, $row['conversation_id'], $userId)) respond_err('Access denied', 403);

        $channelId = $row['conversation_id'];
        $content   = strip_tags($content, '<b><i><u><s><code><pre><br>');

        $stmt = $conn->prepare("
            INSERT INTO chats_messages
                (conversation_id, sender_id, message, reply_to, created_at, updated_at)
            VALUES (?, ?, ?, ?, NOW(), NOW())
        ");
        if (!$stmt) respond_err('DB error: ' . $conn->error);
        $stmt->bind_param("iisi", $channelId, $userId, $content, $parentId);
        if (!$stmt->execute()) respond_err('DB error: ' . $conn->error);

        $msgId = $conn->insert_id;
        $msg   = fetchMessage($conn, $msgId, $userId);
        echo json_encode(['success' => true, 'message' => $msg]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: toggle emoji reaction
    // ══════════════════════════════════════════════════════════
    case 'react':
        $msgId = (int)($_POST['message_id'] ?? 0);
        $emoji = mb_substr(trim($_POST['emoji'] ?? ''), 0, 8);
        if (!$msgId || !$emoji) respond_err('message_id and emoji required');

        $ch = $conn->prepare("SELECT conversation_id FROM chats_messages WHERE id=? AND is_deleted=0 LIMIT 1");
        if (!$ch) respond_err('Query error');
        $ch->bind_param("i", $msgId); $ch->execute();
        $row = $ch->get_result()->fetch_assoc();
        if (!$row || !isMember($conn, $row['conversation_id'], $userId)) respond_err('Access denied', 403);

        $chk = $conn->prepare("SELECT id FROM message_reactions WHERE message_id=? AND user_id=? AND emoji=? LIMIT 1");
        $chk->bind_param("iis", $msgId, $userId, $emoji); $chk->execute();
        $exists = $chk->get_result()->fetch_assoc();

        if ($exists) {
            $d = $conn->prepare("DELETE FROM message_reactions WHERE message_id=? AND user_id=? AND emoji=?");
            if ($d) { $d->bind_param("iis", $msgId, $userId, $emoji); $d->execute(); }
            $reacted = false;
        } else {
            $ins = $conn->prepare("INSERT INTO message_reactions (message_id, user_id, emoji) VALUES (?,?,?)");
            if ($ins) { $ins->bind_param("iis", $msgId, $userId, $emoji); $ins->execute(); }
            $reacted = true;
        }

        $r = $conn->query("
            SELECT emoji, COUNT(*) AS cnt,
                   MAX(CASE WHEN user_id=$userId THEN 1 ELSE 0 END) AS reacted_by_me
            FROM message_reactions WHERE message_id=$msgId
            GROUP BY emoji ORDER BY cnt DESC
        ");
        $reactions = [];
        if ($r) {
            while ($row = $r->fetch_assoc()) {
                $reactions[] = [
                    'emoji'         => $row['emoji'],
                    'count'         => (int)$row['cnt'],
                    'reacted_by_me' => (bool)$row['reacted_by_me'],
                ];
            }
        }
        echo json_encode(['success' => true, 'reacted' => $reacted, 'reactions' => $reactions]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: mark channel as read
    // ══════════════════════════════════════════════════════════
    case 'mark_read':
        $channelId = (int)($_POST['channel_id'] ?? 0);
        if (!$channelId) respond_err('channel_id required');
        markRead($conn, $channelId, $userId);
        echo json_encode(['success' => true]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: create channel (managers/admin)
    // ══════════════════════════════════════════════════════════
    case 'create_channel':
        if (!$isManager) respond_err('Only managers can create channels', 403);

        $name    = trim($_POST['name']       ?? '');
        $type    = $_POST['type']            ?? 'Group';
        $dept    = trim($_POST['department'] ?? '') ?: null;
        $members = array_map('intval', json_decode($_POST['member_ids'] ?? '[]', true));

        if (!$name) respond_err('Channel name required');
        if (!in_array($type, ['Group','Department','Announcement'])) $type = 'Group';

        $stmt = $conn->prepare("
            INSERT INTO channels (name, channel_type, department, created_by, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        if (!$stmt) respond_err('DB error: ' . $conn->error);
        $stmt->bind_param("sssi", $name, $type, $dept, $userId);
        if (!$stmt->execute()) respond_err('Failed to create channel: ' . $conn->error);
        $channelId = $conn->insert_id;

        $roleOwner  = 'Owner';
        $roleMember = 'Member';
        $mi = $conn->prepare("INSERT INTO channel_members (channel_id, user_id, role) VALUES (?,?,?)");
        if ($mi) { $mi->bind_param("iis", $channelId, $userId, $roleOwner); $mi->execute(); }

        $ma = $conn->prepare("INSERT IGNORE INTO channel_members (channel_id, user_id, role) VALUES (?,?,?)");
        foreach ($members as $mid) {
            if ($mid === $userId) continue;
            if ($ma) { $ma->bind_param("iis", $channelId, $mid, $roleMember); $ma->execute(); }
        }

        echo json_encode(['success' => true, 'channel_id' => $channelId, 'name' => $name]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: open / get a DM conversation
    // ══════════════════════════════════════════════════════════
    case 'create_dm':
        $targetId = (int)($_POST['user_id'] ?? 0);
        if (!$targetId || $targetId === $userId) respond_err('Invalid user');

        $uc = $conn->prepare("SELECT id, name FROM users WHERE id=? AND is_active=1 LIMIT 1");
        if (!$uc) respond_err('Query error');
        $uc->bind_param("i", $targetId); $uc->execute();
        $target = $uc->get_result()->fetch_assoc();
        if (!$target) respond_err('User not found');

        $ex = $conn->query("
            SELECT c.id FROM channels c
            JOIN channel_members cm1 ON cm1.channel_id=c.id AND cm1.user_id=$userId
            JOIN channel_members cm2 ON cm2.channel_id=c.id AND cm2.user_id=$targetId
            WHERE c.channel_type='Direct'
              AND (SELECT COUNT(*) FROM channel_members WHERE channel_id=c.id) = 2
            LIMIT 1
        ");
        if ($ex && $row = $ex->fetch_assoc()) {
            echo json_encode(['success' => true, 'channel_id' => $row['id'], 'existing' => true]);
            break;
        }

        $dmName = 'dm_' . min($userId,$targetId) . '_' . max($userId,$targetId);
        $stmt = $conn->prepare("INSERT INTO channels (name, channel_type, created_by) VALUES (?,'Direct',?)");
        if (!$stmt) respond_err('DB error');
        $stmt->bind_param("si", $dmName, $userId); $stmt->execute();
        $channelId = $conn->insert_id;

        $roleMem = 'Member';
        $ins = $conn->prepare("INSERT INTO channel_members (channel_id, user_id, role) VALUES (?,?,?)");
        foreach ([$userId, $targetId] as $uid) {
            if ($ins) { $ins->bind_param("iis", $channelId, $uid, $roleMem); $ins->execute(); }
        }

        echo json_encode([
            'success'    => true,
            'channel_id' => $channelId,
            'existing'   => false,
            'with_name'  => $target['name'],
        ]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: update own online status
    // ══════════════════════════════════════════════════════════
    case 'set_status':
        $status = $_POST['status'] ?? 'online';
        if (!in_array($status, ['online','away','busy','offline'])) $status = 'online';
        upsertStatus($conn, $userId, $status);
        echo json_encode(['success' => true]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: edit own message
    // ══════════════════════════════════════════════════════════
    case 'edit_message':
        $msgId   = (int)($_POST['message_id'] ?? 0);
        $content = trim($_POST['content']     ?? '');
        if (!$msgId || !$content) respond_err('message_id and content required');
        $content = strip_tags($content, '<b><i><u><s><code><pre><br>');

        $stmt = $conn->prepare("SELECT sender_id FROM chats_messages WHERE id=? AND is_deleted=0 LIMIT 1");
        if (!$stmt) respond_err('Query error');
        $stmt->bind_param("i", $msgId); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) respond_err('Message not found');
        if ($row['sender_id'] != $userId && !$isAdmin) respond_err('Permission denied', 403);

        $upd = $conn->prepare("UPDATE chats_messages SET message=?, is_edited=1, updated_at=NOW() WHERE id=?");
        if ($upd) { $upd->bind_param("si", $content, $msgId); $upd->execute(); }

        echo json_encode(['success' => true, 'content' => $content]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: soft-delete a message
    // ══════════════════════════════════════════════════════════
    case 'delete_message':
        $msgId = (int)($_POST['message_id'] ?? 0);
        if (!$msgId) respond_err('message_id required');

        $stmt = $conn->prepare("SELECT sender_id, conversation_id FROM chats_messages WHERE id=? AND is_deleted=0 LIMIT 1");
        if (!$stmt) respond_err('Query error');
        $stmt->bind_param("i", $msgId); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) respond_err('Message not found');

        $canDelete = ($row['sender_id'] == $userId)
                  || $isAdmin
                  || isChannelAdmin($conn, $row['conversation_id'], $userId);
        if (!$canDelete) respond_err('Permission denied', 403);

        $del = $conn->prepare("UPDATE chats_messages SET is_deleted=1, deleted_at=NOW(), updated_at=NOW() WHERE id=?");
        if ($del) { $del->bind_param("i", $msgId); $del->execute(); }

        echo json_encode(['success' => true]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action: ' . htmlspecialchars($action)]);
}

// ══════════════════════════════════════════════════════════════
// HELPERS
// ══════════════════════════════════════════════════════════════

function respond_err(string $msg, int $code = 400): never {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function isMember(mysqli $conn, int $channelId, int $userId): bool {
    $s = $conn->prepare("SELECT id FROM channel_members WHERE channel_id=? AND user_id=? LIMIT 1");
    if (!$s) return false;
    $s->bind_param("ii", $channelId, $userId); $s->execute();
    return (bool)$s->get_result()->fetch_row();
}

function isChannelAdmin(mysqli $conn, int $channelId, int $userId): bool {
    $s = $conn->prepare("SELECT id FROM channel_members WHERE channel_id=? AND user_id=? AND role IN ('Owner','Admin') LIMIT 1");
    if (!$s) return false;
    $s->bind_param("ii", $channelId, $userId); $s->execute();
    return (bool)$s->get_result()->fetch_row();
}

function markRead(mysqli $conn, int $channelId, int $userId): void {
    $s = $conn->prepare("UPDATE channel_members SET last_read_at=NOW() WHERE channel_id=? AND user_id=?");
    if ($s) { $s->bind_param("ii", $channelId, $userId); $s->execute(); }
}

function upsertStatus(mysqli $conn, int $userId, string $status): void {
    $s = $conn->prepare("INSERT INTO user_status (user_id, status, last_seen) VALUES (?,?,NOW())
                         ON DUPLICATE KEY UPDATE status=VALUES(status), last_seen=NOW()");
    if ($s) { $s->bind_param("is", $userId, $status); $s->execute(); }
}

function fmtTime(string $dt): string {
    $ts   = strtotime($dt);
    $diff = time() - $ts;
    if ($diff < 86400 && date('d') === date('d', $ts)) {
        $h = (int)date('G', $ts);
        $m = date('i', $ts);
        $p = $h >= 12 ? 'PM' : 'AM';
        $h = $h % 12 ?: 12;
        return "$h:$m $p";
    }
    if ($diff < 604800) return date('l, g:i A', $ts);
    return date('d M Y, g:i A', $ts);
}

function fetchMessage(mysqli $conn, int $msgId, int $userId): ?array {
    $stmt = $conn->prepare("
        SELECT m.id,
               m.conversation_id AS channel_id,
               m.sender_id,
               m.message AS content,
               'Text'    AS message_type,
               NULL      AS file_path,
               NULL      AS file_name,
               m.reply_to AS reply_to_id,
               m.is_edited, m.is_deleted, m.created_at,
               u.name AS sender_name, u.role AS sender_role,
               u.avatar AS sender_avatar,
               rm.message AS reply_preview,
               ru.name    AS reply_sender_name
        FROM chats_messages m
        JOIN users u ON u.id = m.sender_id
        LEFT JOIN chats_messages rm ON rm.id = m.reply_to
        LEFT JOIN users ru          ON ru.id = rm.sender_id
        WHERE m.id = ? LIMIT 1
    ");
    if (!$stmt) return null;
    $stmt->bind_param("i", $msgId); $stmt->execute();
    $msg = $stmt->get_result()->fetch_assoc();
    if ($msg) {
        $msg['mine']           = ($msg['sender_id'] == $userId);
        $msg['reactions']      = [];
        $msg['created_at_fmt'] = fmtTime($msg['created_at']);
    }
    return $msg;
}