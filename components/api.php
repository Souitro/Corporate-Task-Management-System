<?php
// meetings/api.php
session_start();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Not logged in']);
    exit;
}

include '../utils/db.php';

$userId = (int)$_SESSION['user_id'];
$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$input  = !empty($_POST) ? $_POST : (json_decode(file_get_contents("php://input"), true) ?? []);

// ── DB Setup (run once, idempotent) ────────────────────────
function ensureTables(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS meetings (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        title       VARCHAR(255) NOT NULL,
        host_id     INT NOT NULL,
        start_time  DATETIME NOT NULL,
        end_time    DATETIME,
        type        ENUM('instant','scheduled','recurring') DEFAULT 'scheduled',
        status      ENUM('pending','active','ended','cancelled') DEFAULT 'pending',
        room_code   VARCHAR(64) UNIQUE NOT NULL,
        notes       TEXT,
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (host_id), INDEX (start_time), INDEX (room_code)
    )");
    $conn->query("CREATE TABLE IF NOT EXISTS meeting_attendees (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        meeting_id  INT NOT NULL,
        user_id     INT NOT NULL,
        response    ENUM('pending','accepted','declined','maybe') DEFAULT 'pending',
        joined_at   DATETIME NULL,
        left_at     DATETIME NULL,
        UNIQUE KEY uq_attend (meeting_id, user_id),
        INDEX (user_id)
    )");
    $conn->query("CREATE TABLE IF NOT EXISTS call_signals (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        room_code   VARCHAR(64) NOT NULL,
        from_user   INT NOT NULL,
        to_user     INT NOT NULL,
        signal_type ENUM('offer','answer','candidate','hangup','ring','reject','busy') NOT NULL,
        signal_data MEDIUMTEXT,
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        consumed    TINYINT DEFAULT 0,
        INDEX (room_code, to_user, consumed),
        INDEX (created_at)
    )");
    $conn->query("CREATE TABLE IF NOT EXISTS call_log (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        caller_id   INT NOT NULL,
        callee_id   INT NOT NULL,
        room_code   VARCHAR(64),
        started_at  DATETIME,
        ended_at    DATETIME,
        duration_s  INT DEFAULT 0,
        status      ENUM('missed','completed','declined','cancelled') DEFAULT 'completed',
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (caller_id), INDEX (callee_id)
    )");
    // Ensure user_status table (may already exist from chat)
    $conn->query("CREATE TABLE IF NOT EXISTS user_status (
        user_id     INT PRIMARY KEY,
        status      ENUM('online','away','busy','offline') DEFAULT 'offline',
        last_seen   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    // Cleanup stale signals older than 2 minutes
    $conn->query("DELETE FROM call_signals WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 MINUTE)");
}
ensureTables($conn);

// Helper: upsert user online status
function heartbeat(mysqli $conn, int $uid): void {
    $conn->query("INSERT INTO user_status (user_id,status,last_seen) VALUES($uid,'online',NOW())
                  ON DUPLICATE KEY UPDATE last_seen=NOW(), status=IF(status='offline','online',status)");
}
heartbeat($conn, $userId);

// ── Router ─────────────────────────────────────────────────
switch ($action) {

    // ══════════════════════════════════════════════════════
    // GET  contacts — all users + online status
    // ══════════════════════════════════════════════════════
    case 'contacts':
        $q = '%' . trim($_GET['q'] ?? '') . '%';
        $stmt = $conn->prepare("
            SELECT u.id, u.name, u.email, u.role, u.department, u.avatar,
                   COALESCE(us.status,'offline') AS status,
                   us.last_seen
            FROM users u
            LEFT JOIN user_status us ON us.user_id = u.id
            WHERE u.id != ? AND u.is_active = 1
              AND (u.name LIKE ? OR u.department LIKE ? OR u.role LIKE ?)
            ORDER BY
                FIELD(COALESCE(us.status,'offline'),'online','away','busy','offline'),
                u.name ASC
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("isss", $userId, $q, $q, $q);
        $stmt->execute();
        $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        // Mark actually-online (seen in last 90s), away (5min), else offline
        foreach ($users as &$u) {
            if ($u['last_seen']) {
                $diff = time() - strtotime($u['last_seen']);
                if ($diff <= 90)  $u['status'] = 'online';
                elseif ($diff <= 300) $u['status'] = $u['status'] === 'busy' ? 'busy' : 'away';
                else $u['status'] = 'offline';
            }
            unset($u['last_seen']);
        }
        unset($u);
        echo json_encode(['users' => $users]);
        break;

    // ══════════════════════════════════════════════════════
    // POST  initiate instant call
    // ══════════════════════════════════════════════════════
    case 'start_call':
        $calleeId = (int)($input['callee_id'] ?? 0);
        if (!$calleeId) { http_response_code(400); echo json_encode(['error'=>'callee_id required']); exit; }

        // Check callee is online
        $cs = $conn->prepare("SELECT status, last_seen FROM user_status WHERE user_id=? LIMIT 1");
        if ($cs) { $cs->bind_param("i",$calleeId); $cs->execute(); $cRow=$cs->get_result()->fetch_assoc(); }
        $diff = isset($cRow['last_seen']) ? time()-strtotime($cRow['last_seen']) : 9999;
        if ($diff > 90) { http_response_code(409); echo json_encode(['error'=>'User is offline','offline'=>true]); exit; }

        $roomCode = 'call_'.bin2hex(random_bytes(8));

        // Insert ring signal to callee
        $sig = $conn->prepare("INSERT INTO call_signals (room_code,from_user,to_user,signal_type) VALUES(?,?,?,'ring')");
        if ($sig) { $sig->bind_param("sii",$roomCode,$userId,$calleeId); $sig->execute(); }

        // Log the call attempt
        $log = $conn->prepare("INSERT INTO call_log (caller_id,callee_id,room_code,started_at,status) VALUES(?,?,?,NOW(),'missed')");
        if ($log) { $log->bind_param("iis",$userId,$calleeId,$roomCode); $log->execute(); }
        $logId = $conn->insert_id;

        // Get caller info for callee display
        $caller = $conn->query("SELECT name, role, department, avatar FROM users WHERE id=$userId LIMIT 1")->fetch_assoc();

        echo json_encode([
            'room_code'   => $roomCode,
            'log_id'      => $logId,
            'caller_name' => $caller['name'],
        ]);
        break;

    // ══════════════════════════════════════════════════════
    // POST  WebRTC signaling relay
    // ══════════════════════════════════════════════════════
    case 'signal':
        $roomCode   = trim($input['room_code']   ?? '');
        $toUser     = (int)($input['to_user']    ?? 0);
        $sigType    = $input['signal_type']      ?? '';
        $sigData    = $input['signal_data']      ?? null;
        $validTypes = ['offer','answer','candidate','hangup','ring','reject','busy'];

        if (!$roomCode || !$toUser || !in_array($sigType,$validTypes)) {
            http_response_code(400); echo json_encode(['error'=>'Invalid signal']); exit;
        }

        $stmt = $conn->prepare("INSERT INTO call_signals (room_code,from_user,to_user,signal_type,signal_data) VALUES(?,?,?,?,?)");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("siiss",$roomCode,$userId,$toUser,$sigType,$sigData);
        $stmt->execute();

        // If hangup/reject, update call log
        if (in_array($sigType,['hangup','reject'])) {
            $endStatus = $sigType === 'reject' ? 'declined' : 'completed';
            $conn->query("UPDATE call_log SET ended_at=NOW(), status='$endStatus',
                          duration_s=TIMESTAMPDIFF(SECOND,started_at,NOW())
                          WHERE room_code='".addslashes($roomCode)."' ORDER BY id DESC LIMIT 1");
        }
        echo json_encode(['success' => true]);
        break;

    // ══════════════════════════════════════════════════════
    // GET  poll for incoming signals (long-ish poll, max 20s)
    // ══════════════════════════════════════════════════════
    case 'poll_signals':
        $roomCode  = trim($_GET['room_code']  ?? '');
        $afterId   = (int)($_GET['after_id']  ?? 0);
        $deadline  = microtime(true) + 18;

        set_time_limit(25);
        $signals = [];

        while (microtime(true) < $deadline) {
            $where = $roomCode
                ? "room_code='".addslashes($roomCode)."' AND to_user=$userId AND consumed=0"
                : "to_user=$userId AND consumed=0";
            if ($afterId) $where .= " AND id>$afterId";

            $r = $conn->query("SELECT id,from_user,room_code,signal_type,signal_data FROM call_signals WHERE $where ORDER BY id ASC LIMIT 10");
            if ($r && $r->num_rows > 0) {
                $signals = $r->fetch_all(MYSQLI_ASSOC);
                $ids = implode(',', array_column($signals,'id'));
                $conn->query("UPDATE call_signals SET consumed=1 WHERE id IN ($ids)");
                break;
            }
            usleep(600000); // 0.6s
        }
        echo json_encode(['signals' => $signals]);
        break;

    // ══════════════════════════════════════════════════════
    // POST  schedule a meeting
    // ══════════════════════════════════════════════════════
    case 'schedule':
        $title      = trim($input['title']      ?? '');
        $startTime  = trim($input['start_time'] ?? '');
        $endTime    = trim($input['end_time']   ?? '');
        $notes      = trim($input['notes']      ?? '');
        $type       = $input['type']            ?? 'scheduled';
        $attendees  = array_map('intval', json_decode($input['attendees'] ?? '[]', true));

        if (!$title || !$startTime) { http_response_code(400); echo json_encode(['error'=>'Title and start time required']); exit; }
        if (!in_array($type,['scheduled','recurring'])) $type='scheduled';

        $roomCode = 'mtg_'.bin2hex(random_bytes(10));

        $stmt = $conn->prepare("INSERT INTO meetings (title,host_id,start_time,end_time,type,status,room_code,notes) VALUES(?,?,?,?,?,'pending',?,?)");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $et = $endTime ?: null;
        $stmt->bind_param("sississ",$title,$userId,$startTime,$et,$type,$roomCode,$notes);
        if (!$stmt->execute()) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $meetingId = $conn->insert_id;

        // Add host as attendee
        $ia = $conn->prepare("INSERT INTO meeting_attendees (meeting_id,user_id,response) VALUES(?,?,'accepted')");
        if ($ia) { $ia->bind_param("ii",$meetingId,$userId); $ia->execute(); }

        // Add other attendees
        $aa = $conn->prepare("INSERT IGNORE INTO meeting_attendees (meeting_id,user_id) VALUES(?,?)");
        foreach ($attendees as $aid) {
            if ($aid===$userId) continue;
            if ($aa) { $aa->bind_param("ii",$meetingId,$aid); $aa->execute(); }
        }

        echo json_encode(['success'=>true,'meeting_id'=>$meetingId,'room_code'=>$roomCode]);
        break;

    // ══════════════════════════════════════════════════════
    // GET  upcoming meetings for current user
    // ══════════════════════════════════════════════════════
    case 'upcoming':
        $stmt = $conn->prepare("
            SELECT m.id, m.title, m.start_time, m.end_time, m.type, m.status,
                   m.room_code, m.notes, m.host_id,
                   u.name AS host_name,
                   ma.response AS my_response,
                   (SELECT COUNT(*) FROM meeting_attendees WHERE meeting_id=m.id) AS attendee_count
            FROM meetings m
            JOIN users u ON u.id=m.host_id
            JOIN meeting_attendees ma ON ma.meeting_id=m.id AND ma.user_id=?
            WHERE m.status IN ('pending','active')
              AND m.start_time >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            ORDER BY m.start_time ASC
            LIMIT 20
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("i",$userId);
        $stmt->execute();
        $meetings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        echo json_encode(['meetings' => $meetings]);
        break;

    // ══════════════════════════════════════════════════════
    // GET  meeting history
    // ══════════════════════════════════════════════════════
    case 'history':
        $stmt = $conn->prepare("
            SELECT cl.id, cl.room_code, cl.started_at, cl.ended_at, cl.duration_s, cl.status,
                   CASE WHEN cl.caller_id=? THEN 'outgoing' ELSE 'incoming' END AS direction,
                   CASE WHEN cl.caller_id=? THEN u2.name ELSE u1.name END AS other_name,
                   CASE WHEN cl.caller_id=? THEN u2.avatar ELSE u1.avatar END AS other_avatar
            FROM call_log cl
            JOIN users u1 ON u1.id=cl.caller_id
            JOIN users u2 ON u2.id=cl.callee_id
            WHERE cl.caller_id=? OR cl.callee_id=?
            ORDER BY cl.created_at DESC
            LIMIT 30
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("iiiii",$userId,$userId,$userId,$userId,$userId);
        $stmt->execute();
        echo json_encode(['history' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
        break;

    // ══════════════════════════════════════════════════════
    // GET  attendees for a meeting
    // ══════════════════════════════════════════════════════
    case 'attendees':
        $meetingId = (int)($_GET['meeting_id'] ?? 0);
        if (!$meetingId) { http_response_code(400); echo json_encode(['error'=>'meeting_id required']); exit; }
        $stmt = $conn->prepare("
            SELECT u.id, u.name, u.role, u.department, u.avatar, ma.response,
                   COALESCE(us.status,'offline') AS status
            FROM meeting_attendees ma
            JOIN users u ON u.id=ma.user_id
            LEFT JOIN user_status us ON us.user_id=u.id
            WHERE ma.meeting_id=?
        ");
        if (!$stmt) { http_response_code(500); echo json_encode(['error'=>$conn->error]); exit; }
        $stmt->bind_param("i",$meetingId);
        $stmt->execute();
        echo json_encode(['attendees' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
        break;

    // ══════════════════════════════════════════════════════
    // POST  respond to meeting invite
    // ══════════════════════════════════════════════════════
    case 'respond':
        $meetingId = (int)($input['meeting_id'] ?? 0);
        $response  = $input['response'] ?? '';
        if (!$meetingId || !in_array($response,['accepted','declined','maybe'])) {
            http_response_code(400); echo json_encode(['error'=>'Invalid']); exit;
        }
        $stmt = $conn->prepare("UPDATE meeting_attendees SET response=? WHERE meeting_id=? AND user_id=?");
        if ($stmt) { $stmt->bind_param("sii",$response,$meetingId,$userId); $stmt->execute(); }
        echo json_encode(['success'=>true]);
        break;

    // ══════════════════════════════════════════════════════
    // POST  cancel / delete meeting
    // ══════════════════════════════════════════════════════
    case 'cancel_meeting':
        $meetingId = (int)($input['meeting_id'] ?? 0);
        $stmt = $conn->prepare("UPDATE meetings SET status='cancelled' WHERE id=? AND host_id=?");
        if ($stmt) { $stmt->bind_param("ii",$meetingId,$userId); $stmt->execute(); }
        echo json_encode(['success'=>true]);
        break;

    // ══════════════════════════════════════════════════════
    // POST  heartbeat keep-alive (called every 30s)
    // ══════════════════════════════════════════════════════
    case 'heartbeat':
        echo json_encode(['success'=>true, 'ts'=>time()]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action: ' . htmlspecialchars($action)]);
}