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

// POST body can come as FormData ($_POST) or JSON — support both
$input = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!empty($_POST)) {
        $input = $_POST;
    } else {
        $input = json_decode(file_get_contents("php://input"), true) ?? [];
    }
}

// ── Helpers ───────────────────────────────────────────────────
function avatarBg(string $n): string {
    $c = ['#6264A7','#008272','#0078d4','#c239b3','#107c10','#d83b01','#004b50','#5c2d91'];
    return $c[abs(crc32($n)) % count($c)];
}

switch ($action) {

    // ══════════════════════════════════════════════════════════
    // GET: list channels (non-DM)
    // ══════════════════════════════════════════════════════════
    case 'list':
        $stmt = $conn->prepare("
            SELECT c.id, c.name, c.channel_type, c.department, c.is_archived, cm.last_read_at,
                (SELECT COUNT(*) FROM chats_messages m
                 WHERE m.conversation_id=c.id AND m.is_deleted=0
                   AND m.created_at > COALESCE(cm.last_read_at,'2000-01-01')) AS unread
            FROM channels c
            JOIN channel_members cm ON cm.channel_id=c.id AND cm.user_id=?
            WHERE c.is_archived=0 AND c.channel_type <> 'Direct'
            ORDER BY c.name ASC
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $channels = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach ($channels as &$ch) {
            $ch['display_name'] = $ch['name'];
            $ch['unread'] = (int)$ch['unread'];
        }
        unset($ch);
        echo json_encode(['channels' => $channels]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: get_channels — channels + DMs combined (used by sidebar refresh)
    // ══════════════════════════════════════════════════════════
    case 'get_channels':
        $stmt = $conn->prepare("
            SELECT c.id, c.name, c.channel_type, c.department, cm.last_read_at,
                (SELECT COUNT(*) FROM chats_messages m
                 WHERE m.conversation_id=c.id AND m.is_deleted=0
                   AND m.created_at > COALESCE(cm.last_read_at,'2000-01-01')) AS unread
            FROM channels c
            JOIN channel_members cm ON cm.channel_id=c.id AND cm.user_id=?
            WHERE c.is_archived=0
            ORDER BY c.name ASC
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $channels = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        foreach ($channels as &$ch) {
            if ($ch['channel_type'] === 'Direct') {
                $other = $conn->prepare("
                    SELECT u.id, u.name, u.role,
                           COALESCE(us.status,'offline') AS status
                    FROM channel_members cm
                    JOIN users u ON u.id=cm.user_id
                    LEFT JOIN user_status us ON us.user_id=u.id
                    WHERE cm.channel_id=? AND cm.user_id != ? LIMIT 1
                ");
                if ($other) {
                    $other->bind_param("ii", $ch['id'], $userId);
                    $other->execute();
                    $row = $other->get_result()->fetch_assoc();
                    if ($row) { $ch['display_name']=$row['name']; $ch['other_status']=$row['status']; }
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
    // GET: unread counts per channel
    // ══════════════════════════════════════════════════════════
    case 'get_unread_counts':
        $stmt = $conn->prepare("
            SELECT c.id AS channel_id, COUNT(m.id) AS unread
            FROM channels c
            JOIN channel_members cm ON cm.channel_id=c.id AND cm.user_id=?
            LEFT JOIN chats_messages m ON m.conversation_id=c.id
                AND m.is_deleted=0
                AND m.created_at > COALESCE(cm.last_read_at,'2000-01-01')
            WHERE c.is_archived=0
            GROUP BY c.id
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("i",$userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $counts = [];
        foreach ($rows as $r) $counts[(int)$r['channel_id']] = (int)$r['unread'];
        echo json_encode(['counts' => $counts]);
        break;

    // ══════════════════════════════════════════════════════════
    // GET: search users for DM / @mention
    // ══════════════════════════════════════════════════════════
    case 'get_users':
        $q = '%' . trim($_GET['q'] ?? '') . '%';
        $stmt = $conn->prepare("
            SELECT u.id, u.name, u.role, u.department,
                   COALESCE(us.status,'offline') AS status
            FROM users u
            LEFT JOIN user_status us ON us.user_id=u.id
            WHERE u.id != ? AND u.is_active=1
              AND (u.name LIKE ? OR u.email LIKE ? OR u.department LIKE ?)
            ORDER BY u.name LIMIT 20
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("isss",$userId,$q,$q,$q);
        $stmt->execute();
        echo json_encode(['users' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: create channel
    // ══════════════════════════════════════════════════════════
    case 'create':
    case 'create_channel':
        $name    = trim($input['name']         ?? '');
        $type    = $input['channel_type']      ?? ($input['type'] ?? 'Group');
        $dept    = trim($input['department']   ?? '') ?: null;
        $members = array_map('intval', json_decode($input['member_ids'] ?? '[]', true));

        if (!$name) { http_response_code(400); echo json_encode(['error'=>'Channel name required']); exit; }
        if (!in_array($type,['Group','Department','Announcement'])) $type='Group';

        $stmt = $conn->prepare("INSERT INTO channels (name,channel_type,department,created_by,created_at) VALUES(?,?,?,?,NOW())");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("sssi",$name,$type,$dept,$userId);
        if (!$stmt->execute()) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $channelId = $conn->insert_id;

        // Add creator as owner
        $mi = $conn->prepare("INSERT INTO channel_members (channel_id,user_id,role,joined_at) VALUES(?,?,'Owner',NOW())");
        if ($mi) { $mi->bind_param("ii",$channelId,$userId); $mi->execute(); }

        // Add selected members
        $ma = $conn->prepare("INSERT IGNORE INTO channel_members (channel_id,user_id,role,joined_at) VALUES(?,?,'Member',NOW())");
        foreach ($members as $mid) {
            if ($mid===$userId) continue;
            if ($ma) { $ma->bind_param("ii",$channelId,$mid); $ma->execute(); }
        }

        echo json_encode(['success'=>true,'channel_id'=>$channelId,'name'=>$name]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: create or get DM
    // ══════════════════════════════════════════════════════════
    case 'create_dm':
        $targetId = (int)($input['user_id'] ?? 0);
        if (!$targetId || $targetId===$userId) { http_response_code(400); echo json_encode(['error'=>'Invalid user']); exit; }

        $uc = $conn->prepare("SELECT id,name FROM users WHERE id=? AND is_active=1 LIMIT 1");
        if (!$uc) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $uc->bind_param("i",$targetId); $uc->execute();
        $target = $uc->get_result()->fetch_assoc();
        if (!$target) { http_response_code(404); echo json_encode(['error'=>'User not found']); exit; }

        // Check if DM already exists
        $ex = $conn->query("
            SELECT c.id FROM channels c
            JOIN channel_members cm1 ON cm1.channel_id=c.id AND cm1.user_id=$userId
            JOIN channel_members cm2 ON cm2.channel_id=c.id AND cm2.user_id=$targetId
            WHERE c.channel_type='Direct'
              AND (SELECT COUNT(*) FROM channel_members WHERE channel_id=c.id)=2
            LIMIT 1
        ");
        if ($ex && $row=$ex->fetch_assoc()) {
            echo json_encode(['success'=>true,'channel_id'=>$row['id'],'existing'=>true]);
            break;
        }

        $dmName = 'dm_'.min($userId,$targetId).'_'.max($userId,$targetId);
        $stmt = $conn->prepare("INSERT INTO channels (name,channel_type,created_by) VALUES(?,'Direct',?)");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("si",$dmName,$userId); $stmt->execute();
        $channelId = $conn->insert_id;

        $ins = $conn->prepare("INSERT INTO channel_members (channel_id,user_id,role,joined_at) VALUES(?,?,'Member',NOW())");
        foreach ([$userId,$targetId] as $uid) {
            if ($ins) { $ins->bind_param("ii",$channelId,$uid); $ins->execute(); }
        }

        echo json_encode(['success'=>true,'channel_id'=>$channelId,'existing'=>false,'with_name'=>$target['name']]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: add member
    // ══════════════════════════════════════════════════════════
    case 'add_member':
        $channelId = (int)($input['channel_id'] ?? 0);
        $memberId  = (int)($input['user_id']    ?? 0);
        $role      = $input['role']             ?? 'Member';
        if (!$channelId||!$memberId) { http_response_code(400); echo json_encode(['error'=>'Missing channel_id or user_id']); exit; }

        $stmt = $conn->prepare("INSERT INTO channel_members (channel_id,user_id,role,joined_at) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE role=VALUES(role)");
        if ($stmt) { $stmt->bind_param("iis",$channelId,$memberId,$role); $stmt->execute(); }
        echo json_encode(['success'=>true]);
        break;

    // ══════════════════════════════════════════════════════════
    // POST: remove member
    // ══════════════════════════════════════════════════════════
    case 'remove_member':
        $channelId = (int)($input['channel_id'] ?? 0);
        $memberId  = (int)($input['user_id']    ?? 0);
        if (!$channelId||!$memberId) { http_response_code(400); echo json_encode(['error'=>'Missing channel_id or user_id']); exit; }

        $stmt = $conn->prepare("DELETE FROM channel_members WHERE channel_id=? AND user_id=?");
        if ($stmt) { $stmt->bind_param("ii",$channelId,$memberId); $stmt->execute(); }
        echo json_encode(['success'=>true]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action: ' . htmlspecialchars($action)]);
}