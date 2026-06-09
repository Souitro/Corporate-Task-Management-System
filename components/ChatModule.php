<?php
session_start();
include 'sidebar_component.php';

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

if (
    empty($_SESSION['user_id'])      ||
    empty($_SESSION['user_email'])   ||
    empty($_SESSION['is_active'])
) {
    header("Location: ../index.html");
    exit;
}

include '../utils/db.php';

$userId     = (int)$_SESSION['user_id'];
$userEmail  = $_SESSION['user_email'];
$userRole   = $_SESSION['role']       ?? 'Employee';
$userName   = $_SESSION['name']       ?? ($_SESSION['full_name'] ?? $userEmail);
$userDept   = $_SESSION['department'] ?? '';
$userAvatar = $_SESSION['avatar']     ?? null;

$isAdmin   = ($userRole === 'Admin');
$isManager = in_array($userRole, ['Admin','HR Manager','IT Manager','Sales Manager','Finance Manager','Operations Manager']);

$currentPage = basename($_SERVER['PHP_SELF']);

$navItems = [
    ['label'=>'Overview',        'icon'=>'fa-solid fa-house',         'href'=>'dashboard.php',       'roles'=>['all']],
    ['label'=>'Tasks',           'icon'=>'fa-solid fa-list-check',    'href'=>'TasksModule.php',     'roles'=>['all']],
    ['label'=>'Calendar',        'icon'=>'fa-solid fa-calendar-days', 'href'=>'CalendarModule.php',  'roles'=>['all']],
    ['label'=>'Meetings',        'icon'=>'fa-solid fa-video',         'href'=>'MeetingsModule.php',  'roles'=>['all']],
    ['label'=>'Messages',        'icon'=>'fa-solid fa-message',       'href'=>'ChatModule.php',      'roles'=>['all']],
    ['label'=>'Documents',       'icon'=>'fa-solid fa-folder-open',   'href'=>'DocumentsModule.php', 'roles'=>['all']],
    ['label'=>'Leave Management','icon'=>'fa-solid fa-calendar',      'href'=>'LeaveModule.php',     'roles'=>['all']],
    ['label'=>'HR Portal',       'icon'=>'fa-solid fa-users',         'href'=>'HR-Module.php',       'roles'=>['Admin','HR Manager','HR Employee']],
    ['label'=>'Admin Panel',     'icon'=>'fa-solid fa-shield-halved', 'href'=>'AdminPanel.php',      'roles'=>['Admin']],
];
$filteredNav = array_filter($navItems, fn($i) => in_array('all',$i['roles']) || in_array($userRole,$i['roles']));

function initials(string $n): string {
    $w = array_filter(explode(' ', trim($n)));
    return strtoupper(implode('', array_map(fn($x)=>mb_substr($x,0,1), array_slice($w,0,2))));
}
function avatarBg(string $n): string {
    $c=['#6264A7','#008272','#0078d4','#c239b3','#107c10','#d83b01','#004b50','#5c2d91'];
    return $c[abs(crc32($n))%count($c)];
}

$userInitials   = initials($userName);
$userAvatarBg   = avatarBg($userName);
$userAvatarFile = !empty($userAvatar) && file_exists(__DIR__.'/'.$userAvatar);

$conn->query("CREATE TABLE IF NOT EXISTS message_reactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    message_id INT NOT NULL, user_id INT NOT NULL,
    emoji VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_reaction (message_id, user_id, emoji),
    INDEX (message_id),
    FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$conn->query("CREATE TABLE IF NOT EXISTS user_status (
    user_id INT PRIMARY KEY, status ENUM('online','away','busy','offline') DEFAULT 'offline',
    last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
)");

$_s = 'online';
$_st = $conn->prepare("INSERT INTO user_status (user_id,status,last_seen) VALUES (?,?,NOW())
                ON DUPLICATE KEY UPDATE status=VALUES(status),last_seen=NOW()");
if ($_st) { $_st->bind_param("is", $userId, $_s); $_st->execute(); }

$stmt = $conn->prepare("
    SELECT c.id, c.name AS display_name, c.channel_type, c.department,
        (SELECT COUNT(*) FROM chats_messages m
         WHERE m.conversation_id = c.id AND m.is_deleted = 0
           AND m.created_at > COALESCE(cm.last_read_at, '2000-01-01')) AS unread
    FROM channels c
    JOIN channel_members cm ON cm.channel_id = c.id AND cm.user_id = ?
    WHERE c.is_archived = 0 AND c.channel_type <> 'Direct'
    ORDER BY c.name ASC
");
if ($stmt === false) die("Prepare failed: " . $conn->error);
$stmt->bind_param("i", $userId);
$stmt->execute();
$channels = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$stmt = $conn->prepare("
    SELECT c.id, u.name AS display_name, u.role AS other_role,
           COALESCE(us.status,'offline') AS other_status,
           (SELECT COUNT(*) FROM chats_messages m
            WHERE m.conversation_id=c.id AND m.is_deleted=0
              AND m.created_at > COALESCE(cm.last_read_at,'2000-01-01')) AS unread
    FROM channels c
    JOIN channel_members cm  ON cm.channel_id=c.id AND cm.user_id=?
    JOIN channel_members cm2 ON cm2.channel_id=c.id AND cm2.user_id != ?
    JOIN users u             ON u.id=cm2.user_id
    LEFT JOIN user_status us ON us.user_id=u.id
    WHERE c.channel_type='Direct' AND c.is_archived=0
    ORDER BY u.name ASC
");
if ($stmt === false) die("Prepare failed (DMs): " . $conn->error);
$stmt->bind_param("ii", $userId, $userId); $stmt->execute();
$dms = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$activeChannel = null;
// Helper to normalise any channel array — ensures all expected keys exist
function normaliseChannel(?array $ch): ?array {
    if (!$ch) return null;
    return array_merge([
        'id'           => 0,
        'name'         => '',
        'display_name' => $ch['name'] ?? '',
        'channel_type' => 'Public',
        'department'   => null,
        'unread'       => 0,
        'other_status' => 'offline',
    ], $ch);
}

if (!empty($_GET['channel'])) {
    $cid = (int)$_GET['channel'];
    $ck = $conn->prepare("SELECT c.id,c.name,c.channel_type FROM channels c
                          JOIN channel_members cm ON cm.channel_id=c.id AND cm.user_id=?
                          WHERE c.id=? LIMIT 1");
    if ($ck) { $ck->bind_param("ii", $userId, $cid); $ck->execute(); $activeChannel = normaliseChannel($ck->get_result()->fetch_assoc()); }
}
if (!$activeChannel && !empty($channels)) $activeChannel = normaliseChannel($channels[0]);
if (!$activeChannel && !empty($dms))     $activeChannel = normaliseChannel($dms[0]);

$initialMessages = [];
if ($activeChannel) {
    $stmt = $conn->prepare("
        SELECT m.id, m.sender_id, m.message AS content,
               'Text' AS message_type,
               NULL AS file_path, NULL AS file_name,
               m.reply_to AS reply_to_id,
               m.is_edited, m.is_deleted, m.created_at,
               u.name AS sender_name, u.avatar AS sender_avatar
        FROM chats_messages m
        JOIN users u ON u.id=m.sender_id
        WHERE m.conversation_id=? AND m.is_deleted=0
        ORDER BY m.id DESC LIMIT 50
    ");
    if ($stmt === false) die("Prepare failed (messages): " . $conn->error);
    $stmt->bind_param("i", $activeChannel['id']); $stmt->execute();
    $initialMessages = array_reverse($stmt->get_result()->fetch_all(MYSQLI_ASSOC));

    $msgIds = array_column($initialMessages, 'id');
    if ($msgIds) {
        $in   = implode(',', array_map('intval', $msgIds));
        $rxnsResult = $conn->query("
            SELECT mr.message_id, mr.emoji, COUNT(*) AS cnt,
                   MAX(CASE WHEN mr.user_id=$userId THEN 1 ELSE 0 END) AS mine
            FROM message_reactions mr WHERE mr.message_id IN ($in)
            GROUP BY mr.message_id, mr.emoji ORDER BY cnt DESC
        ");
        $rxnMap = [];
        if ($rxnsResult) {
            while ($r = $rxnsResult->fetch_assoc()) {
                $rxnMap[$r['message_id']][] = ['emoji'=>$r['emoji'],'count'=>(int)$r['cnt'],'mine'=>(bool)$r['mine']];
            }
        }
        foreach ($initialMessages as &$m) {
            $m['reactions'] = $rxnMap[$m['id']] ?? [];
            $m['mine']      = ($m['sender_id'] == $userId);
        }
        unset($m);
    }

    $_mr = $conn->prepare("UPDATE channel_members SET last_read_at=NOW() WHERE channel_id=? AND user_id=?");
    if ($_mr) { $_mr->bind_param("ii", $activeChannel['id'], $userId); $_mr->execute(); }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Messages — Enterprise One</title>
<link rel="icon" href="img/background.png" type="image/png">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
:root {
    --purple:      #6264A7;
    --purple-d:    #4f51a0;
    --purple-l:    #8b8dc7;
    --purple-bg:   #f0f0fa;
    --teal:        #008272;
    --sidebar-bg:  #1a1a2e;
    --sidebar-w:   220px;
    --ch-w:        252px;
    --hdr-h:       48px;
    --radius:      10px;
    --shadow-sm:   0 1px 3px rgba(0,0,0,.08);
    --shadow-md:   0 4px 16px rgba(0,0,0,.10);
    --shadow-lg:   0 8px 32px rgba(0,0,0,.14);
    --border:      #e8e8ef;
    --text-1:      #1a1a2e;
    --text-2:      #5a5a72;
    --text-3:      #9898b0;
    --surface:     #ffffff;
    --bg:          #f4f4f8;
}

* { box-sizing: border-box; margin: 0; padding: 0; }
html, body { height: 100%; overflow: hidden; }
body { font-family: 'Inter', system-ui, sans-serif; font-size: 13px; background: var(--bg); color: var(--text-1); }
/* Chat _sb_main: flex row taking full height */
._sb_main { flex: 1; display: flex; overflow: hidden; }
#channels-panel { height: 100%; }
#chat-main { height: 100%; }

::-webkit-scrollbar { width: 5px; height: 5px; }
::-webkit-scrollbar-track { background: transparent; }
::-webkit-scrollbar-thumb { background: rgba(0,0,0,.13); border-radius: 10px; }
::-webkit-scrollbar-thumb:hover { background: rgba(0,0,0,.22); }

/* ═══════════════════════════════════
   APP SIDEBAR
═══════════════════════════════════ */


/* subtle gradient overlay */


.sb-logo {
    height: 56px;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 0 16px;
    border-bottom: 1px solid rgba(255,255,255,.06);
    flex-shrink: 0;
    position: relative;
}
.sb-logo-img {
    width: 30px; height: 30px;
    border-radius: 8px;
    overflow: hidden;
    flex-shrink: 0;
    border: 1px solid rgba(255,255,255,.15);
}
.sb-logo-img img { width: 100%; height: 100%; object-fit: cover; }
.sb-brand { color: #fff; font-weight: 700; font-size: .82rem; line-height: 1.25; }
.sb-brand small { display: block; font-size: .6rem; color: rgba(255,255,255,.35); font-weight: 400; letter-spacing: .03em; }

.sb-nav { flex: 1; overflow-y: auto; padding: 10px 8px; position: relative; }
.sb-nav::-webkit-scrollbar { width: 2px; }

.sb-section-label {
    font-size: .58rem;
    font-weight: 700;
    letter-spacing: .1em;
    text-transform: uppercase;
    color: rgba(255,255,255,.25);
    padding: 12px 10px 4px;
}

.sb-item {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 8px 10px;
    border-radius: 8px;
    font-size: .78rem;
    font-weight: 500;
    color: rgba(255,255,255,.5);
    text-decoration: none;
    transition: all .15s;
    margin-bottom: 1px;
    position: relative;
    white-space: nowrap;
}
.sb-item:hover { background: rgba(255,255,255,.07); color: rgba(255,255,255,.85); }
.sb-item.active {
    background: rgba(98,100,167,.35);
    color: #fff;
}
.sb-item.active::before {
    content: '';
    position: absolute;
    left: 0; top: 20%; bottom: 20%;
    width: 3px;
    background: var(--purple-l);
    border-radius: 0 3px 3px 0;
}
.sb-item i { width: 16px; text-align: center; font-size: .8rem; flex-shrink: 0; }
.sb-item span.label { flex: 1; overflow: hidden; text-overflow: ellipsis; }
.sb-badge {
    background: #ef4444;
    color: #fff;
    font-size: .58rem;
    font-weight: 800;
    min-width: 16px;
    height: 16px;
    border-radius: 999px;
    padding: 0 4px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.sb-sep { height: 1px; background: rgba(255,255,255,.06); margin: 6px 10px; }

.sb-footer {
    padding: 10px 8px 12px;
    border-top: 1px solid rgba(255,255,255,.06);
    flex-shrink: 0;
    position: relative;
}
.sb-user {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 8px;
    border-radius: 8px;
    cursor: pointer;
    transition: background .15s;
}
.sb-user:hover { background: rgba(255,255,255,.07); }
.sb-avatar-wrap {
    width: 30px; height: 30px;
    border-radius: 50%;
    flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    font-size: .65rem; font-weight: 700; color: #fff;
    position: relative;
}
.sb-avatar-wrap::after {
    content: '';
    position: absolute;
    bottom: 0; right: 0;
    width: 8px; height: 8px;
    background: #22c55e;
    border-radius: 50%;
    border: 1.5px solid var(--sidebar-bg);
}
.sb-user-info { min-width: 0; flex: 1; }
.sb-user-name { color: #fff; font-size: .75rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sb-user-role { color: rgba(255,255,255,.35); font-size: .62rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sb-logout {
    display: flex; align-items: center; gap: 8px;
    width: 100%; padding: 7px 10px;
    border-radius: 8px; font-size: .75rem; font-weight: 500;
    color: rgba(255,255,255,.35); transition: all .15s;
    cursor: pointer; background: none; border: none;
    text-decoration: none; margin-top: 2px; font-family: inherit;
}
.sb-logout:hover { background: rgba(239,68,68,.12); color: #f87171; }

/* Mobile */
#sb-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.5); z-index: 35; }
#mobile-hdr { display: none; position: fixed; top: 0; left: 0; right: 0; height: var(--hdr-h); background: var(--sidebar-bg); z-index: 30; align-items: center; padding: 0 14px; gap: 10px; }
@media(max-width:1023px) {
    
    
    #sb-overlay.open { display: block; }
    #mobile-hdr { display: flex; }
    #chat-main { padding-top: var(--hdr-h); }
}

/* ═══════════════════════════════════
   CHANNELS PANEL
═══════════════════════════════════ */
#channels-panel {
    width: var(--ch-w);
    flex-shrink: 0;
    background: var(--surface);
    border-right: 1px solid var(--border);
    display: flex;
    flex-direction: column;
    height: 100vh;
    overflow: hidden;
}
@media(max-width:767px) { #channels-panel { display: none; } }

.ch-header {
    padding: 14px 14px 10px;
    border-bottom: 1px solid var(--border);
    flex-shrink: 0;
    background: var(--surface);
}
.ch-header-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 10px;
}
.ch-header h2 { font-size: .82rem; font-weight: 700; color: var(--text-1); }
.ch-new-btn {
    width: 26px; height: 26px;
    border-radius: 7px;
    background: var(--purple-bg);
    border: none;
    color: var(--purple);
    cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-size: .72rem;
    transition: all .15s;
}
.ch-new-btn:hover { background: var(--purple); color: #fff; }

.ch-search {
    display: flex;
    align-items: center;
    gap: 7px;
    background: var(--bg);
    border: 1.5px solid transparent;
    border-radius: 8px;
    padding: 6px 10px;
    transition: all .15s;
}
.ch-search:focus-within { border-color: var(--purple); background: #fff; }
.ch-search input {
    background: none; border: none; outline: none;
    font-size: .75rem; color: var(--text-1); width: 100%; font-family: inherit;
}
.ch-search input::placeholder { color: var(--text-3); }
.ch-search i { color: var(--text-3); font-size: .68rem; flex-shrink: 0; }

.ch-list { overflow-y: auto; flex: 1; padding: 6px 6px; }

.ch-section-label {
    font-size: .58rem;
    font-weight: 700;
    letter-spacing: .1em;
    text-transform: uppercase;
    color: var(--text-3);
    padding: 10px 8px 4px;
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.ch-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 8px;
    border-radius: 8px;
    cursor: pointer;
    transition: all .12s;
    margin-bottom: 1px;
}
.ch-item:hover { background: var(--bg); }
.ch-item.active { background: var(--purple-bg); }

.ch-hash {
    width: 24px; height: 24px;
    border-radius: 6px;
    background: var(--bg);
    display: flex; align-items: center; justify-content: center;
    font-size: .62rem; font-weight: 800;
    color: var(--text-2);
    flex-shrink: 0;
}
.ch-item.active .ch-hash { background: var(--purple); color: #fff; }
.ch-name { font-size: .77rem; font-weight: 500; color: var(--text-2); flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ch-item.active .ch-name { color: var(--purple); font-weight: 600; }
.ch-unread {
    background: #ef4444; color: #fff;
    font-size: .56rem; font-weight: 800;
    min-width: 15px; height: 15px;
    border-radius: 999px; padding: 0 4px;
    display: flex; align-items: center; justify-content: center;
}

.dm-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 8px;
    border-radius: 8px;
    cursor: pointer;
    transition: all .12s;
    margin-bottom: 1px;
}
.dm-item:hover { background: var(--bg); }
.dm-item.active { background: var(--purple-bg); }

.dm-avatar {
    width: 26px; height: 26px;
    border-radius: 50%;
    flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    font-size: .6rem; font-weight: 700; color: #fff;
    position: relative;
}
.dm-dot {
    position: absolute; bottom: -1px; right: -1px;
    width: 8px; height: 8px;
    border-radius: 50%;
    border: 1.5px solid #fff;
}
.dm-dot.online  { background: #22c55e; }
.dm-dot.busy    { background: #ef4444; }
.dm-dot.away    { background: #f59e0b; }
.dm-dot.offline { background: #c4c4d4; }
.dm-name { font-size: .76rem; font-weight: 500; color: var(--text-2); flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.dm-item.active .dm-name { color: var(--purple); font-weight: 600; }
.dm-unread { background: var(--purple); color: #fff; font-size: .56rem; font-weight: 800; min-width: 15px; height: 15px; border-radius: 999px; padding: 0 4px; display: flex; align-items: center; justify-content: center; }

.ch-action-row {
    padding: 8px 6px 4px;
    display: flex;
    flex-direction: column;
    gap: 3px;
}
.ch-action-btn {
    display: flex;
    align-items: center;
    gap: 7px;
    width: 100%;
    padding: 7px 8px;
    border-radius: 8px;
    border: 1.5px dashed var(--border);
    background: none;
    color: var(--text-3);
    font-size: .73rem;
    font-family: inherit;
    cursor: pointer;
    transition: all .15s;
    text-align: left;
}
.ch-action-btn:hover { border-color: var(--purple); color: var(--purple); background: var(--purple-bg); }

/* ═══════════════════════════════════
   CHAT MAIN
═══════════════════════════════════ */
#chat-main {
    flex: 1;
    display: flex;
    flex-direction: column;
    min-width: 0;
    height: 100vh;
    background: var(--bg);
}

/* Top bar */
.chat-topbar {
    height: 56px;
    flex-shrink: 0;
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    padding: 0 20px;
    gap: 12px;
    box-shadow: var(--shadow-sm);
}
.topbar-icon {
    width: 34px; height: 34px;
    border-radius: 9px;
    background: var(--purple-bg);
    display: flex; align-items: center; justify-content: center;
    color: var(--purple);
    font-size: .85rem;
    flex-shrink: 0;
}
.topbar-title { flex: 1; min-width: 0; }
.topbar-title h3 { font-size: .9rem; font-weight: 700; color: var(--text-1); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.topbar-title p  { font-size: .67rem; color: var(--text-3); margin-top: 1px; }

.members-stack { display: flex; align-items: center; }
.sm-av {
    width: 22px; height: 22px;
    border-radius: 50%;
    border: 2px solid var(--surface);
    display: flex; align-items: center; justify-content: center;
    font-size: .54rem; font-weight: 700; color: #fff;
    margin-left: -5px;
}
.sm-av:first-child { margin-left: 0; }
.sm-av-more { background: var(--bg); color: var(--text-3); font-size: .52rem; font-weight: 800; }

.topbar-actions { display: flex; align-items: center; gap: 3px; }
.topbar-btn {
    width: 32px; height: 32px;
    border-radius: 8px; border: none; background: none;
    color: var(--text-3); cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-size: .8rem; transition: all .12s;
}
.topbar-btn:hover { background: var(--bg); color: var(--text-1); }
.topbar-btn.active { background: var(--purple-bg); color: var(--purple); }
.topbar-pill {
    display: flex; align-items: center; gap: 5px;
    padding: 5px 10px;
    border-radius: 8px;
    border: 1px solid var(--border);
    background: var(--surface);
    color: var(--text-2);
    font-size: .72rem; font-weight: 600;
    cursor: pointer; transition: all .12s;
    white-space: nowrap;
}
.topbar-pill:hover { border-color: var(--purple); color: var(--purple); background: var(--purple-bg); }

/* ═══════════════════════════════════
   MESSAGES AREA
═══════════════════════════════════ */
#messages-area {
    flex: 1;
    overflow-y: auto;
    padding: 16px 20px 8px;
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.date-divider {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 0;
    margin: 6px 0;
}
.date-divider::before,.date-divider::after { content:''; flex:1; height:1px; background:var(--border); }
.date-divider span { font-size:.63rem; font-weight:700; color:var(--text-3); white-space:nowrap; }

/* Message groups */
.msg-group {
    display: flex;
    gap: 10px;
    padding: 4px 6px;
    border-radius: var(--radius);
    transition: background .1s;
    position: relative;
}
.msg-group:hover { background: rgba(0,0,0,.02); }
.msg-group:hover .msg-actions { opacity: 1; pointer-events: all; }
.msg-group.mine { flex-direction: row-reverse; }

.msg-av {
    width: 34px; height: 34px;
    border-radius: 50%; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    font-size: .7rem; font-weight: 700; color: #fff;
    align-self: flex-end;
    margin-bottom: 2px;
}
.msg-body { flex: 1; min-width: 0; max-width: 68%; display: flex; flex-direction: column; }
.msg-group.mine .msg-body { align-items: flex-end; }

.msg-meta { display: flex; align-items: center; gap: 6px; margin-bottom: 3px; }
.msg-group.mine .msg-meta { flex-direction: row-reverse; }
.msg-sender { font-size: .72rem; font-weight: 700; color: var(--text-1); }
.msg-time   { font-size: .64rem; color: var(--text-3); }
.msg-edited { font-size: .62rem; color: var(--text-3); font-style: italic; }

.msg-bubble {
    display: inline-block;
    padding: 8px 12px;
    border-radius: 12px;
    font-size: .8rem;
    line-height: 1.6;
    color: var(--text-1);
    background: var(--surface);
    max-width: 100%;
    box-shadow: var(--shadow-sm);
    border: 1px solid var(--border);
    word-break: break-word;
    white-space: pre-wrap;
}
.msg-group.mine .msg-bubble {
    background: var(--purple);
    color: #fff;
    border: none;
    box-shadow: 0 2px 12px rgba(98,100,167,.3);
    border-radius: 12px 12px 4px 12px;
}
.msg-group:not(.mine) .msg-bubble { border-radius: 12px 12px 12px 4px; }

.msg-reactions { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 5px; }
.msg-reaction {
    display: inline-flex; align-items: center; gap: 4px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 999px;
    padding: 2px 7px;
    font-size: .72rem;
    cursor: pointer;
    transition: all .12s;
    user-select: none;
}
.msg-reaction:hover { background: var(--purple-bg); border-color: var(--purple); }
.msg-reaction.reacted { background: var(--purple-bg); border-color: var(--purple); }
.msg-reaction span { font-size: .65rem; color: var(--text-2); font-weight: 700; }

/* Hover actions bar */
.msg-actions {
    position: absolute;
    top: -16px;
    right: 14px;
    opacity: 0;
    pointer-events: none;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 3px 4px;
    display: flex;
    align-items: center;
    gap: 1px;
    box-shadow: var(--shadow-md);
    z-index: 10;
    transition: opacity .1s;
}
.msg-group.mine .msg-actions { right: auto; left: 14px; }
.msg-act-btn {
    width: 26px; height: 26px;
    border-radius: 6px; border: none;
    background: none; color: var(--text-3);
    cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-size: .7rem; transition: all .12s;
}
.msg-act-btn:hover { background: var(--bg); color: var(--purple); }
.msg-act-btn.danger:hover { background: #fef2f2; color: #ef4444; }
.msg-act-sep { width: 1px; height: 14px; background: var(--border); margin: 0 2px; }

/* Typing */
.typing-indicator { display: flex; align-items: center; gap: 10px; padding: 4px 6px; }
.typing-dots { display: flex; gap: 3px; align-items: center; }
.typing-dot {
    width: 5px; height: 5px;
    border-radius: 50%; background: var(--text-3);
    animation: tbounce .9s infinite ease-in-out;
}
.typing-dot:nth-child(2) { animation-delay: .15s; }
.typing-dot:nth-child(3) { animation-delay: .30s; }
@keyframes tbounce { 0%,60%,100%{transform:translateY(0)} 30%{transform:translateY(-4px)} }

/* ═══════════════════════════════════
   COMPOSE AREA  (Teams-style)
═══════════════════════════════════ */
#compose-area {
    flex-shrink: 0;
    padding: 0 16px 14px;
    background: var(--bg);
}

.compose-box {
    background: var(--surface);
    border: 1.5px solid var(--border);
    border-radius: 12px;
    overflow: hidden;
    transition: border-color .18s, box-shadow .18s;
    box-shadow: var(--shadow-sm);
}
.compose-box:focus-within {
    border-color: var(--purple);
    box-shadow: 0 0 0 3px rgba(98,100,167,.1), var(--shadow-sm);
}

/* Toolbar strip */
.compose-toolbar {
    display: flex;
    align-items: center;
    gap: 1px;
    padding: 6px 10px;
    border-bottom: 1px solid var(--border);
    background: #fafafa;
}
.ct-btn {
    width: 26px; height: 26px;
    border-radius: 5px; border: none; background: none;
    color: var(--text-3); cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-size: .72rem; transition: all .12s;
    flex-shrink: 0;
    font-family: inherit;
}
.ct-btn:hover { background: var(--bg); color: var(--text-1); }
.ct-btn.active { background: var(--purple-bg); color: var(--purple); }
.ct-sep { width: 1px; height: 14px; background: var(--border); margin: 0 4px; flex-shrink: 0; }
.ct-spacer { flex: 1; }

/* Editable content area */
.compose-input-wrap { position: relative; }
#msg-input {
    display: block;
    width: 100%;
    min-height: 40px;
    max-height: 160px;
    overflow-y: auto;
    padding: 10px 14px;
    font-size: .82rem;
    font-family: inherit;
    line-height: 1.55;
    color: var(--text-1);
    outline: none;
    border: none;
    background: transparent;
    white-space: pre-wrap;
    word-break: break-word;
}
#msg-input:empty::before {
    content: attr(data-placeholder);
    color: var(--text-3);
    pointer-events: none;
}
#msg-input::-webkit-scrollbar { width: 3px; }
#msg-input b { font-weight: 700; }
#msg-input i { font-style: italic; }
#msg-input u { text-decoration: underline; }
#msg-input s { text-decoration: line-through; }
#msg-input code {
    font-family: 'JetBrains Mono', monospace;
    font-size: .76rem;
    background: var(--bg);
    padding: 1px 5px;
    border-radius: 4px;
    color: #d63384;
}

/* Bottom action strip */
.compose-footer {
    display: flex;
    align-items: center;
    padding: 6px 10px 8px;
    gap: 6px;
    border-top: 1px solid var(--border);
}
.cf-left { display: flex; align-items: center; gap: 3px; flex: 1; }
.cf-btn {
    width: 28px; height: 28px;
    border-radius: 6px; border: none; background: none;
    color: var(--text-3); cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-size: .75rem; transition: all .12s;
}
.cf-btn:hover { background: var(--bg); color: var(--text-1); }

.send-btn {
    display: flex; align-items: center; gap: 6px;
    padding: 6px 14px;
    border-radius: 8px; border: none;
    background: var(--purple); color: #fff;
    font-size: .75rem; font-weight: 600; font-family: inherit;
    cursor: pointer; transition: all .15s;
    box-shadow: 0 2px 8px rgba(98,100,167,.3);
    white-space: nowrap;
}
.send-btn:hover { background: var(--purple-d); transform: translateY(-1px); box-shadow: 0 4px 14px rgba(98,100,167,.4); }
.send-btn:active { transform: translateY(0); }
.send-btn:disabled { opacity: .5; cursor: not-allowed; transform: none; }
.send-btn i { font-size: .72rem; }

/* Reply / thread context strip */
#reply-context {
    display: none;
    align-items: center;
    gap: 8px;
    padding: 6px 12px;
    background: var(--purple-bg);
    border-bottom: 1px solid rgba(98,100,167,.15);
    font-size: .73rem;
    color: var(--purple);
}
#reply-context i { font-size: .68rem; }
#reply-context .rc-preview { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#reply-context button { background: none; border: none; cursor: pointer; color: var(--purple); padding: 2px 4px; border-radius: 4px; }

/* File attach preview */
#attach-preview {
    display: none;
    flex-wrap: wrap;
    gap: 5px;
    padding: 8px 12px;
    border-bottom: 1px solid var(--border);
    background: #fafafa;
}
.attach-chip {
    display: inline-flex; align-items: center; gap: 5px;
    background: var(--purple-bg); color: var(--purple);
    border-radius: 7px; padding: 4px 8px;
    font-size: .7rem; font-weight: 600;
    max-width: 180px;
}
.attach-chip span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.attach-chip button { background: none; border: none; cursor: pointer; color: var(--purple); padding: 0; flex-shrink: 0; font-size: .68rem; }

/* ═══════════════════════════════════
   THREAD PANEL
═══════════════════════════════════ */
#thread-panel {
    width: 320px; flex-shrink: 0;
    background: var(--surface);
    border-left: 1px solid var(--border);
    display: flex; flex-direction: column;
    height: 100vh; overflow: hidden;
    transform: translateX(100%);
    transition: transform .22s ease;
}
#thread-panel.open { transform: translateX(0); }
.thread-hdr {
    padding: 14px 16px;
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; gap: 10px; flex-shrink: 0;
}
.thread-hdr h4 { font-size: .82rem; font-weight: 700; color: var(--text-1); flex: 1; }
.thread-close {
    width: 28px; height: 28px; border-radius: 7px;
    background: none; border: none; cursor: pointer;
    color: var(--text-3); font-size: .82rem;
    display: flex; align-items: center; justify-content: center;
    transition: all .12s;
}
.thread-close:hover { background: var(--bg); color: var(--text-1); }
.thread-body { flex: 1; overflow-y: auto; padding: 14px; }

/* ═══════════════════════════════════
   EMOJI PICKER
═══════════════════════════════════ */
#emoji-picker {
    display: none;
    position: fixed;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 12px;
    box-shadow: var(--shadow-lg);
    z-index: 300;
    width: 230px;
}
#emoji-picker p { font-size: .6rem; font-weight: 800; color: var(--text-3); text-transform: uppercase; letter-spacing: .08em; margin-bottom: 8px; }
#emoji-picker .ep-grid { display: flex; flex-wrap: wrap; gap: 3px; }
#emoji-picker button {
    width: 33px; height: 33px;
    border: none; background: none; cursor: pointer;
    border-radius: 7px; font-size: 1.1rem;
    transition: background .1s;
    display: flex; align-items: center; justify-content: center;
}
#emoji-picker button:hover { background: var(--bg); }

/* ═══════════════════════════════════
   MODALS
═══════════════════════════════════ */
.modal-backdrop {
    display: none;
    position: fixed; inset: 0; z-index: 400;
    background: rgba(15,15,30,.55);
    backdrop-filter: blur(3px);
    align-items: center; justify-content: center;
    animation: fadeIn .15s ease;
}
.modal-backdrop.open { display: flex; }
.modal-card {
    background: var(--surface);
    border-radius: 16px;
    padding: 22px;
    width: 440px;
    max-width: 95vw;
    box-shadow: var(--shadow-lg);
    animation: slideUp .18s ease;
}
.modal-hdr {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 18px;
}
.modal-hdr h3 { font-size: .88rem; font-weight: 700; color: var(--text-1); }
.modal-close {
    width: 28px; height: 28px; border-radius: 7px;
    background: none; border: none; cursor: pointer;
    color: var(--text-3); font-size: .85rem;
    display: flex; align-items: center; justify-content: center; transition: all .12s;
}
.modal-close:hover { background: var(--bg); color: var(--text-1); }

.modal-field { margin-bottom: 14px; }
.modal-label { font-size: .7rem; font-weight: 700; color: var(--text-2); display: block; margin-bottom: 5px; }
.modal-input {
    width: 100%; padding: 8px 11px;
    border: 1.5px solid var(--border);
    border-radius: 9px; font-size: .8rem;
    font-family: inherit; outline: none; color: var(--text-1);
    transition: border-color .15s;
    box-sizing: border-box;
}
.modal-input:focus { border-color: var(--purple); }
.modal-select {
    width: 100%; padding: 8px 11px;
    border: 1.5px solid var(--border);
    border-radius: 9px; font-size: .8rem;
    font-family: inherit; outline: none; color: var(--text-1);
    background: var(--surface); box-sizing: border-box;
}
.modal-submit {
    width: 100%; padding: 9px;
    background: var(--purple); color: #fff; border: none;
    border-radius: 9px; font-size: .82rem; font-weight: 700;
    font-family: inherit; cursor: pointer; transition: background .15s;
    margin-top: 4px;
}
.modal-submit:hover { background: var(--purple-d); }

/* User search list */
.user-list-wrap {
    max-height: 260px;
    overflow-y: auto;
    border: 1px solid var(--border);
    border-radius: 10px;
    margin-top: 10px;
}
.user-list-item {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 12px; cursor: pointer;
    border-bottom: 1px solid #f5f5f8;
    transition: background .1s;
}
.user-list-item:last-child { border-bottom: none; }
.user-list-item:hover { background: var(--bg); }
.user-list-av {
    width: 32px; height: 32px;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-size: .65rem; font-weight: 700; color: #fff;
    flex-shrink: 0;
}
.user-list-name { font-size: .8rem; font-weight: 600; color: var(--text-1); }
.user-list-role { font-size: .67rem; color: var(--text-3); }
.user-list-dot { width: 8px; height: 8px; border-radius: 50%; margin-left: auto; flex-shrink: 0; }

/* Member chips */
.member-chips { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 7px; }
.member-chip {
    display: inline-flex; align-items: center; gap: 4px;
    background: var(--purple-bg); color: var(--purple);
    border-radius: 999px; padding: 3px 8px 3px 6px;
    font-size: .7rem; font-weight: 600;
}
.member-chip button { background: none; border: none; cursor: pointer; color: var(--purple); padding: 0; font-size: .68rem; }

/* Image preview modal */
#modal-image {
    display: none;
    position: fixed; inset: 0; z-index: 500;
    background: rgba(0,0,0,.88);
    align-items: center; justify-content: center;
    cursor: zoom-out;
}
#modal-image.open { display: flex; }
#modal-image img { max-width: 90vw; max-height: 90vh; border-radius: 10px; box-shadow: 0 16px 64px rgba(0,0,0,.5); }
#modal-image .close-img {
    position: fixed; top: 16px; right: 16px;
    width: 36px; height: 36px; border-radius: 50%;
    background: rgba(255,255,255,.15); border: none; color: #fff;
    cursor: pointer; font-size: 1rem;
    display: flex; align-items: center; justify-content: center;
    transition: background .15s;
}
#modal-image .close-img:hover { background: rgba(255,255,255,.25); }

/* Empty / loading states */
.empty-state {
    display: flex; flex-direction: column;
    align-items: center; justify-content: center;
    flex: 1; color: var(--text-3); text-align: center; gap: 8px;
}
.empty-state i { font-size: 2.2rem; color: var(--border); }
.empty-state p { font-size: .82rem; font-weight: 600; color: var(--text-2); }
.empty-state small { font-size: .73rem; }

/* Toast */
.toast {
    position: fixed; bottom: 22px; left: 50%;
    transform: translateX(-50%) translateY(10px);
    padding: 8px 18px;
    border-radius: 999px; font-size: .76rem; font-weight: 600;
    z-index: 9999; box-shadow: var(--shadow-lg);
    color: #fff; opacity: 0;
    transition: opacity .2s, transform .2s;
    pointer-events: none;
    white-space: nowrap;
}
.toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }

/* Animations */
@keyframes fadeIn  { from{opacity:0} to{opacity:1} }
@keyframes slideUp { from{opacity:0;transform:translateY(12px)} to{opacity:1;transform:translateY(0)} }

.msg-group { animation: slideUp .16s ease both; }
<?php foreach(range(1, max(1, count($initialMessages))) as $i): ?>
.msg-group:nth-child(<?= $i ?>) { animation-delay: <?= min(($i-1)*.03, .4) ?>s; }
<?php endforeach; ?>

/* Load more */
.load-more-wrap { text-align: center; padding: 6px 0 4px; }
.load-more-btn {
    font-size: .7rem; color: var(--purple);
    background: var(--purple-bg); border: none;
    padding: 5px 14px; border-radius: 999px;
    cursor: pointer; font-family: inherit; font-weight: 700;
    transition: all .15s;
}
.load-more-btn:hover { background: var(--purple); color: #fff; }

/* Deleted message */
.msg-deleted {
    display: inline-flex; align-items: center; gap: 6px;
    font-style: italic; color: var(--text-3); font-size: .78rem;
    background: var(--bg); border: 1px solid var(--border);
    border-radius: 8px; padding: 6px 10px;
}

/* System message */
.msg-system {
    text-align: center; font-size: .67rem; color: var(--text-3);
    font-style: italic; padding: 4px 0;
}
</style>
</head>
<body>



<!-- Global sidebar injected by _sidebar.php above -->

<!-- Chat layout wrapper: offset from global sidebar on large screens -->
<div class="_sb_main" style="display:flex;height:100vh;overflow:hidden;padding-top:0;">

<!-- ═══════════════════════════════════
     CHANNELS PANEL
═══════════════════════════════════ -->
<div id="channels-panel">
    <div class="ch-header">
        <div class="ch-header-top">
            <h2><?= htmlspecialchars($userDept ?: 'My Workspace') ?></h2>
        </div>
        <div class="ch-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" placeholder="Search…" oninput="filterChannels(this.value)">
        </div>
    </div>

    <div class="ch-list" id="channels-list">
        <?php if (!empty($channels)): ?>
        <div class="ch-section-label">Channels</div>
        <?php foreach ($channels as $ch):
            $isActive = $activeChannel && $activeChannel['id'] == $ch['id'];
        ?>
        <div class="ch-item <?= $isActive ? 'active' : '' ?>"
             id="ch-item-<?= $ch['id'] ?>"
             onclick="switchChannel(<?= $ch['id'] ?>, '<?= htmlspecialchars(addslashes($ch['display_name'])) ?>', 'channel', this)">
            <div class="ch-hash">#</div>
            <span class="ch-name"><?= htmlspecialchars($ch['display_name']) ?></span>
            <span class="ch-unread" id="badge-<?= $ch['id'] ?>" style="<?= (int)$ch['unread'] > 0 ? '' : 'display:none' ?>"><?= (int)$ch['unread'] ?: '' ?></span>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>

        <?php if (!empty($dms)): ?>
        <div class="ch-section-label" style="margin-top:4px">Direct Messages</div>
        <?php foreach ($dms as $dm):
            $isActive = $activeChannel && $activeChannel['id'] == $dm['id'];
        ?>
        <div class="dm-item <?= $isActive ? 'active' : '' ?>"
             id="ch-item-<?= $dm['id'] ?>"
             onclick="switchChannel(<?= $dm['id'] ?>, '<?= htmlspecialchars(addslashes($dm['display_name'])) ?>', 'dm', this)">
            <div class="dm-avatar" style="background:<?= avatarBg($dm['display_name']) ?>">
                <?= initials($dm['display_name']) ?>
                <span class="dm-dot <?= htmlspecialchars($dm['other_status'] ?? 'offline') ?>"></span>
            </div>
            <span class="dm-name"><?= htmlspecialchars($dm['display_name']) ?></span>
            <span class="dm-unread" id="badge-<?= $dm['id'] ?>" style="<?= (int)$dm['unread'] > 0 ? '' : 'display:none' ?>"><?= (int)$dm['unread'] ?: '' ?></span>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>

        <?php if (empty($channels) && empty($dms)): ?>
        <div style="padding:28px 12px;text-align:center;color:var(--text-3)">
            <i class="fa-solid fa-comments" style="font-size:1.6rem;color:var(--border);display:block;margin-bottom:8px"></i>
            <span style="font-size:.75rem">No channels yet.</span>
        </div>
        <?php endif; ?>

        <div class="ch-action-row">
            <button onclick="openNewDM()" class="ch-action-btn">
                <i class="fa-solid fa-user-plus"></i> New Direct Message
            </button>
            <?php if ($isManager): ?>
            <button onclick="openCreateChannel()" class="ch-action-btn">
                <i class="fa-solid fa-plus"></i> New Channel
            </button>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════
     CHAT MAIN
═══════════════════════════════════ -->
<div id="chat-main">

    <!-- Topbar -->
    <div class="chat-topbar">
        <div class="topbar-icon" id="topbar-icon">
            <?php if ($activeChannel && ($activeChannel['channel_type'] ?? '') === 'Direct'): ?>
            <i class="fa-solid fa-user"></i>
            <?php else: ?>
            <i class="fa-solid fa-hashtag"></i>
            <?php endif; ?>
        </div>
        <div class="topbar-title">
            <h3 id="chat-title">
                <?php if ($activeChannel): echo htmlspecialchars($activeChannel['display_name'] ?? $activeChannel['name'] ?? 'Messages');
                else: echo 'Select a channel'; endif; ?>
            </h3>
            <p id="chat-subtitle">
                <?php if ($activeChannel):
                    $chType = $activeChannel['channel_type'] ?? '';
                    echo $chType === 'Direct' ? 'Direct Message' : (htmlspecialchars($chType) ?: 'Public') . ' Channel';
                endif; ?>
            </p>
        </div>

        <div class="members-stack" style="margin-right:8px">
            <?php
            $mc = ['#6264A7','#008272','#0078d4','#c239b3'];
            $mn = ['V','A','S','T'];
            foreach (array_slice($mc,0,3) as $i=>$c):
            ?><div class="sm-av" style="background:<?= $c ?>"><?= $mn[$i] ?></div><?php endforeach; ?>
            <div class="sm-av sm-av-more">+9</div>
        </div>

        <div class="topbar-actions">
            <button class="topbar-pill" title="Search">
                <i class="fa-solid fa-magnifying-glass"></i>
                <span>Search</span>
            </button>
            <button class="topbar-btn <?= 'false' ? 'active' : '' ?>" id="btn-thread" onclick="toggleThread()" title="Thread">
                <i class="fa-regular fa-comment-dots"></i>
            </button>
            <button class="topbar-btn" title="Video call"><i class="fa-solid fa-video"></i></button>
            <button class="topbar-btn" title="Call"><i class="fa-solid fa-phone"></i></button>
            <button class="topbar-btn" title="More"><i class="fa-solid fa-ellipsis"></i></button>
        </div>
    </div>

    <!-- Messages area -->
    <div id="messages-area">
        <?php if (!$activeChannel): ?>
        <div class="empty-state">
            <i class="fa-solid fa-comments"></i>
            <p>Select a channel or DM to start messaging</p>
        </div>
        <?php else: ?>

        <div class="date-divider"><span>Today · <?= date('d F Y') ?></span></div>

        <?php if (count($initialMessages) >= 50): ?>
        <div class="load-more-wrap">
            <button class="load-more-btn" id="btn-load-more" onclick="loadMoreMessages()">
                <i class="fa-solid fa-arrow-up" style="margin-right:4px"></i>Load older messages
            </button>
        </div>
        <?php endif; ?>

        <?php if (empty($initialMessages)): ?>
        <div class="empty-state" style="padding:40px 0">
            <i class="fa-solid fa-message"></i>
            <p>No messages yet</p>
            <small>Be the first to say something!</small>
        </div>
        <?php else: ?>

        <?php
        $prevDate = null;
        foreach ($initialMessages as $idx => $msg):
            $msgDate   = date('Y-m-d', strtotime($msg['created_at']));
            $msgTime   = date('g:i A', strtotime($msg['created_at']));
            $senderBg  = avatarBg($msg['sender_name']);
            $senderIn  = initials($msg['sender_name']);
            $isDeleted = (bool)$msg['is_deleted'];
        ?>
        <?php if ($msgDate !== $prevDate && $msgDate !== date('Y-m-d')): ?>
        <div class="date-divider"><span><?= date('l, d F Y', strtotime($msgDate)) ?></span></div>
        <?php $prevDate = $msgDate; endif; ?>

        <div class="msg-group <?= $msg['mine'] ? 'mine' : '' ?>"
             id="msg-<?= $msg['id'] ?>"
             data-msg-id="<?= $msg['id'] ?>"
             data-channel-id="<?= $activeChannel['id'] ?? 0 ?>">

            <div class="msg-av" style="background:<?= $senderBg ?>"><?= $senderIn ?></div>

            <div class="msg-body">
                <div class="msg-meta">
                    <span class="msg-sender"><?= htmlspecialchars($msg['mine'] ? 'You' : $msg['sender_name']) ?></span>
                    <span class="msg-time"><?= $msgTime ?></span>
                    <?php if ($msg['is_edited']): ?><span class="msg-edited">(edited)</span><?php endif; ?>
                </div>

                <?php if ($msg['reply_to_id'] && !empty($msg['reply_preview'])): ?>
                <div style="border-left:3px solid var(--purple);padding:3px 8px;margin-bottom:5px;background:var(--purple-bg);border-radius:0 6px 6px 0;font-size:.7rem;color:var(--text-2);max-width:100%">
                    <strong style="color:var(--purple)"><?= htmlspecialchars($msg['reply_sender_name'] ?? '') ?></strong>:
                    <?= htmlspecialchars(mb_substr($msg['reply_preview'],0,120)) ?>…
                </div>
                <?php endif; ?>

                <?php if ($isDeleted): ?>
                <div class="msg-deleted"><i class="fa-solid fa-ban"></i> This message was deleted.</div>
                <?php elseif ($msg['message_type'] === 'Image' && $msg['file_path']): ?>
                <div class="msg-bubble" style="padding:5px">
                    <img src="<?= htmlspecialchars('../'.$msg['file_path']) ?>"
                         alt="<?= htmlspecialchars($msg['file_name'] ?? 'image') ?>"
                         style="max-width:260px;max-height:180px;border-radius:7px;display:block;cursor:pointer"
                         onclick="previewImage(this.src)" loading="lazy">
                </div>
                <?php elseif ($msg['message_type'] === 'File' && $msg['file_path']): ?>
                <div class="msg-bubble" style="display:flex;align-items:center;gap:8px;padding:8px 12px">
                    <i class="fa-solid fa-paperclip" style="color:<?= $msg['mine']?'rgba(255,255,255,.7)':'var(--purple)' ?>"></i>
                    <div>
                        <a href="../<?= htmlspecialchars($msg['file_path']) ?>" download
                           style="font-size:.78rem;font-weight:600;color:<?= $msg['mine']?'#fff':'#1d4ed8' ?>;text-decoration:none">
                            <?= htmlspecialchars($msg['file_name'] ?? $msg['content']) ?>
                        </a>
                        <p style="font-size:.63rem;margin:1px 0 0;opacity:.65">Click to download</p>
                    </div>
                </div>
                <?php elseif ($msg['message_type'] === 'System'): ?>
                <div class="msg-system"><i class="fa-solid fa-circle-info" style="margin-right:4px"></i><?= htmlspecialchars($msg['content']) ?></div>
                <?php else: ?>
                <div class="msg-bubble"><?= nl2br(htmlspecialchars($msg['content'] ?? '')) ?></div>
                <?php endif; ?>

                <div class="msg-reactions" id="rxn-<?= $msg['id'] ?>">
                    <?php foreach ($msg['reactions'] as $rxn): ?>
                    <div class="msg-reaction <?= $rxn['mine'] ? 'reacted' : '' ?>"
                         onclick="toggleReaction(<?= $msg['id'] ?>, '<?= htmlspecialchars($rxn['emoji']) ?>', this)">
                        <?= $rxn['emoji'] ?><span><?= $rxn['count'] ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if (!$isDeleted): ?>
            <div class="msg-actions">
                <button class="msg-act-btn" onclick="showEmojiPicker(this,<?= $msg['id'] ?>)" title="React">
                    <i class="fa-regular fa-face-smile"></i>
                </button>
                <div class="msg-act-sep"></div>
                <button class="msg-act-btn" onclick="replyToMsg(<?= $msg['id'] ?>,'<?= htmlspecialchars(addslashes($msg['sender_name'])) ?>','<?= htmlspecialchars(addslashes(mb_substr($msg['content']??'',0,80))) ?>')" title="Reply">
                    <i class="fa-solid fa-reply"></i>
                </button>
                <?php if ($msg['mine']): ?>
                <button class="msg-act-btn" onclick="editMessage(<?= $msg['id'] ?>,'<?= htmlspecialchars(addslashes($msg['content']??'')) ?>')" title="Edit">
                    <i class="fa-solid fa-pen"></i>
                </button>
                <?php endif; ?>
                <?php if ($msg['mine'] || $isAdmin || $isManager): ?>
                <button class="msg-act-btn danger" onclick="deleteMessage(<?= $msg['id'] ?>)" title="Delete">
                    <i class="fa-solid fa-trash"></i>
                </button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
        <?php endif; ?>

        <!-- Typing indicator -->
        <div class="typing-indicator" id="typing-indicator" style="display:none">
            <div class="msg-av" id="typing-av" style="background:var(--text-3);width:28px;height:28px;font-size:.6rem">?</div>
            <div>
                <div class="typing-dots">
                    <div class="typing-dot"></div><div class="typing-dot"></div><div class="typing-dot"></div>
                </div>
                <span style="font-size:.64rem;color:var(--text-3)" id="typing-name">Someone is typing…</span>
            </div>
        </div>
    </div>

    <!-- ═══ COMPOSE AREA (Teams-style) ═══ -->
    <div id="compose-area">
        <div class="compose-box" id="compose-box">

            <!-- Reply context strip -->
            <div id="reply-context">
                <i class="fa-solid fa-reply"></i>
                <span class="rc-preview" id="rc-text">Replying to thread</span>
                <button onclick="clearReply()"><i class="fa-solid fa-xmark"></i></button>
            </div>

            <!-- File attach preview -->
            <div id="attach-preview"></div>

            <!-- Formatting toolbar (Teams-style) -->
            <div class="compose-toolbar" id="compose-toolbar">
                <button class="ct-btn" onclick="fmt('bold')" title="Bold"><b>B</b></button>
                <button class="ct-btn" onclick="fmt('italic')" title="Italic"><i>I</i></button>
                <button class="ct-btn" onclick="fmt('underline')" title="Underline" style="text-decoration:underline">U</button>
                <button class="ct-btn" onclick="fmt('strikeThrough')" title="Strikethrough" style="text-decoration:line-through">S</button>
                <div class="ct-sep"></div>
                <button class="ct-btn" onclick="fmt('insertUnorderedList')" title="Bullet list"><i class="fa-solid fa-list-ul"></i></button>
                <button class="ct-btn" onclick="fmt('insertOrderedList')" title="Numbered list"><i class="fa-solid fa-list-ol"></i></button>
                <button class="ct-btn" onclick="insertCode()" title="Code" style="font-family:'JetBrains Mono',monospace;font-size:.65rem">&lt;/&gt;</button>
                <div class="ct-sep"></div>
                <button class="ct-btn" onclick="insertMention()" title="Mention"><i class="fa-solid fa-at"></i></button>
                <button class="ct-btn" id="emoji-toolbar-btn" onclick="showEmojiPickerToolbar(this)" title="Emoji"><i class="fa-regular fa-face-smile"></i></button>
                <div class="ct-spacer"></div>
                <button class="ct-btn" onclick="toggleToolbar()" title="Hide formatting" style="font-size:.65rem;color:var(--text-3)"><i class="fa-solid fa-chevron-up"></i></button>
            </div>

            <!-- Content-editable input -->
            <div class="compose-input-wrap">
                <div id="msg-input"
                     contenteditable="true"
                     data-placeholder="Message <?= $activeChannel ? ((($activeChannel['channel_type']??'')  === 'Direct') ? htmlspecialchars($activeChannel['display_name']??'') : '#'.htmlspecialchars($activeChannel['display_name']??'')) : 'a channel' ?>…"
                     onkeydown="handleKey(event)"
                     oninput="onInputChange()"
                     onpaste="handlePaste(event)"></div>
            </div>

            <!-- Footer strip -->
            <div class="compose-footer">
                <div class="cf-left">
                    <button class="cf-btn" onclick="triggerAttach()" title="Attach file"><i class="fa-solid fa-paperclip"></i></button>
                    <button class="cf-btn" title="GIF"><i class="fa-solid fa-gif"></i></button>
                    <button class="cf-btn" onclick="toggleToolbar()" title="Formatting" id="fmt-toggle-btn"><i class="fa-solid fa-font"></i></button>
                </div>
                <span id="char-count" style="font-size:.63rem;color:var(--text-3);margin-right:8px"></span>
                <button class="send-btn" id="send-btn" onclick="sendMessage()">
                    <i class="fa-solid fa-paper-plane"></i> Send
                </button>
            </div>
        </div>
        <p style="font-size:.62rem;color:var(--text-3);text-align:center;margin-top:6px">
            <kbd style="background:var(--border);padding:1px 5px;border-radius:3px;font-family:'JetBrains Mono',monospace">Enter</kbd> to send &nbsp;·&nbsp;
            <kbd style="background:var(--border);padding:1px 5px;border-radius:3px;font-family:'JetBrains Mono',monospace">Shift+Enter</kbd> for new line
        </p>
    </div>

</div><!-- /chat-main -->

<!-- ═══════════════════════════════════
     THREAD PANEL
═══════════════════════════════════ -->
<div id="thread-panel">
    <div class="thread-hdr">
        <h4>Thread</h4>
        <button class="thread-close" onclick="toggleThread()"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="thread-body" id="thread-body">
        <div style="text-align:center;padding:40px 0;color:var(--text-3)">
            <i class="fa-regular fa-comment-dots" style="font-size:2rem;color:var(--border);display:block;margin-bottom:10px"></i>
            <p style="font-size:.78rem;font-weight:600;color:var(--text-2)">No thread open</p>
            <small style="font-size:.7rem">Click Reply on any message</small>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════
     EMOJI PICKER
═══════════════════════════════════ -->
<div id="emoji-picker">
    <p>Quick Reactions</p>
    <div class="ep-grid">
        <?php foreach (['👍','❤️','😂','😮','😢','🙏','🎉','👏','✅','🔥','💯','👀','😬','🚀','💡','⚡','🤔','😅'] as $e): ?>
        <button onclick="addReaction('<?= $e ?>')"><?= $e ?></button>
        <?php endforeach; ?>
    </div>
</div>

<!-- ═══════════════════════════════════
     NEW DM MODAL
═══════════════════════════════════ -->
<div id="modal-new-dm" class="modal-backdrop">
  <div class="modal-card" style="width:420px">
    <div class="modal-hdr">
      <h3>New Direct Message</h3>
      <button class="modal-close" onclick="closeModal('modal-new-dm')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div style="position:relative">
      <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:11px;top:50%;transform:translateY(-50%);color:var(--text-3);font-size:.75rem"></i>
      <input id="dm-search" type="text" placeholder="Search by name or department…"
             oninput="searchUsers(this.value)"
             class="modal-input" style="padding-left:32px">
    </div>
    <div class="user-list-wrap" id="dm-user-list" style="margin-top:10px">
      <div style="padding:28px;text-align:center;color:var(--text-3);font-size:.78rem">
        <i class="fa-solid fa-magnifying-glass" style="font-size:1.4rem;color:var(--border);display:block;margin-bottom:8px"></i>
        Start typing to search colleagues
      </div>
    </div>
  </div>
</div>

<!-- ═══════════════════════════════════
     CREATE CHANNEL MODAL
═══════════════════════════════════ -->
<div id="modal-create-channel" class="modal-backdrop">
  <div class="modal-card" style="width:460px">
    <div class="modal-hdr">
      <h3>Create Channel</h3>
      <button class="modal-close" onclick="closeModal('modal-create-channel')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="modal-field">
      <label class="modal-label">Channel Name *</label>
      <input id="ch-name" type="text" placeholder="e.g. announcements, dev-ops" maxlength="100" class="modal-input">
    </div>
    <div class="modal-field">
      <label class="modal-label">Type</label>
      <select id="ch-type" class="modal-select">
        <option value="Group">Group — invite specific people</option>
        <option value="Department">Department — open to your department</option>
        <option value="Announcement">Announcement — read-only for members</option>
      </select>
    </div>
    <div class="modal-field">
      <label class="modal-label">Add Members</label>
      <input id="ch-member-search" type="text" placeholder="Search people to add…"
             oninput="searchChannelMembers(this.value)" class="modal-input">
      <div id="ch-member-results" class="user-list-wrap" style="display:none;margin-top:6px;max-height:120px"></div>
      <div id="ch-selected-members" class="member-chips"></div>
    </div>
    <button onclick="submitCreateChannel()" class="modal-submit">
      <i class="fa-solid fa-plus" style="margin-right:5px"></i> Create Channel
    </button>
  </div>
</div>

<!-- Image preview -->
<div id="modal-image" onclick="this.classList.remove('open')">
  <img id="modal-image-src" src="" alt="Preview">
  <button class="close-img" onclick="document.getElementById('modal-image').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
</div>

<!-- Hidden file input -->
<input type="file" id="file-attach" multiple style="display:none" onchange="handleFileAttach(this.files)">

<script>
// ══════════════════════════════════════════════════════════
//  CONFIG & STATE
// ══════════════════════════════════════════════════════════
const API_CHAT     = 'api/chat.php';
const API_CHANNELS = 'api/channels.php';
const API_REACTIONS= 'api/reactions.php';
const API          = 'api/chat.php'; // default
const CSRF     = '<?= htmlspecialchars($_SESSION['csrf_token']) ?>';
const ME_ID    = <?= $userId ?>;
const ME_NAME  = '<?= htmlspecialchars(addslashes($userName)) ?>';
const ME_BG    = '<?= $userAvatarBg ?>';
const ME_INI   = '<?= $userInitials ?>';
const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
const IS_MGR   = <?= $isManager ? 'true' : 'false' ?>;

let currentChannelId   = <?= $activeChannel ? $activeChannel['id'] : 'null' ?>;
let currentChannelType = '<?= $activeChannel ? ($activeChannel['channel_type'] ?? 'Group') : '' ?>';
let lastMsgId          = <?= !empty($initialMessages) ? end($initialMessages)['id'] : 0 ?>;
let oldestMsgId        = <?= !empty($initialMessages) ? $initialMessages[0]['id'] : 0 ?>;
let pollTimer          = null;
let typingTimer        = null;
let isTyping           = false;
let pendingFiles       = [];
let _emojiMsgId        = null;
let _emojiIsToolbar    = false;
let threadMsgId        = null;
let threadOpen         = false;
let _chSelectedMembers = {};
let _dmTimer           = null;
let _chMemberTimer     = null;
let toolbarVisible     = true;

// ══════════════════════════════════════════════════════════
//  SIDEBAR
// ══════════════════════════════════════════════════════════



// ══════════════════════════════════════════════════════════
//  API
// ══════════════════════════════════════════════════════════
function apiRoute(action) {
    if (['list','create','add_member','remove_member','get_channels','create_dm','get_users','get_unread_counts'].includes(action))
        return API_CHANNELS;
    if (['react','add','remove'].includes(action))
        return API_REACTIONS;
    return API_CHAT; // send_message, get_messages, poll, mark_read, edit_message, delete_message, get_thread, send_thread_reply, set_status
}
async function apiGet(action, params={}) {
    const url = apiRoute(action);
    const q = new URLSearchParams({action,...params}).toString();
    const r = await fetch(`${url}?${q}`,{headers:{'X-Requested-With':'XMLHttpRequest'}});
    if(!r.ok) throw new Error(`HTTP ${r.status}`);
    return r.json();
}
async function apiPost(action, body={}) {
    const url = apiRoute(action);
    const fd = new FormData();
    fd.append('action', action);
    fd.append('csrf_token', CSRF);           // ← required by chat_actions.php CSRF check
    for(const [k,v] of Object.entries(body)) fd.append(k, v);
    const r = await fetch(`${url}?action=${encodeURIComponent(action)}`,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd});
    if(!r.ok) throw new Error(`HTTP ${r.status}`);
    return r.json();
}
async function apiPostFile(action, fd) {
    const url = apiRoute(action);
    fd.append('csrf_token', CSRF);           // ← required by CSRF check
    const r = await fetch(`${url}?action=${encodeURIComponent(action)}`,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd});
    return r.json();
}

// ══════════════════════════════════════════════════════════
//  TOOLBAR TOGGLE
// ══════════════════════════════════════════════════════════
function toggleToolbar() {
    toolbarVisible = !toolbarVisible;
    const tb = document.getElementById('compose-toolbar');
    tb.style.display = toolbarVisible ? 'flex' : 'none';
    document.getElementById('fmt-toggle-btn').style.color = toolbarVisible ? 'var(--purple)' : '';
}

// ══════════════════════════════════════════════════════════
//  CONTENTEDITABLE INPUT
// ══════════════════════════════════════════════════════════
function getInputText() {
    return document.getElementById('msg-input').innerText.trim();
}
function getInputHTML() {
    return document.getElementById('msg-input').innerHTML.trim();
}
function clearInput() {
    const el = document.getElementById('msg-input');
    el.innerHTML = '';
    updateCharCount();
}

function handleKey(e) {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendMessage();
        return;
    }
    startTypingHeartbeat();
}

function onInputChange() {
    updateCharCount();
}

function handlePaste(e) {
    // Paste as plain text only (strip external formatting)
    e.preventDefault();
    const text = (e.clipboardData || window.clipboardData).getData('text/plain');
    document.execCommand('insertText', false, text);
}

function updateCharCount() {
    const len = getInputText().length;
    const el = document.getElementById('char-count');
    el.textContent = len > 200 ? `${len} chars` : '';
}

// Formatting commands (execCommand for contenteditable)
function fmt(cmd) {
    document.getElementById('msg-input').focus();
    document.execCommand(cmd, false, null);
}

function insertCode() {
    const sel = window.getSelection();
    if (sel.rangeCount) {
        const range = sel.getRangeAt(0);
        const code = document.createElement('code');
        code.textContent = sel.toString() || 'code';
        range.deleteContents();
        range.insertNode(code);
        range.setStartAfter(code); range.collapse(true);
        sel.removeAllRanges(); sel.addRange(range);
    }
    document.getElementById('msg-input').focus();
}

function insertMention() {
    document.getElementById('msg-input').focus();
    document.execCommand('insertText', false, '@');
}

// ══════════════════════════════════════════════════════════
//  SEND MESSAGE
// ══════════════════════════════════════════════════════════
async function sendMessage() {
    if (!currentChannelId) { showToast('Select a channel first','warning'); return; }
    const content = getInputText();
    if (!content && pendingFiles.length === 0) return;

    const btn = document.getElementById('send-btn');
    btn.disabled = true;

    try {
        if (pendingFiles.length > 0) {
            for (const file of pendingFiles) {
                const fd = new FormData();
                fd.append('channel_id', currentChannelId);
                fd.append('content', content || file.name);
                if (threadMsgId) fd.append('reply_to_id', threadMsgId);
                fd.append('file', file);
                const data = await apiPostFile('send_message', fd);
                if (data.message) { appendMessage(data.message); lastMsgId = data.message.id; }
            }
            pendingFiles = []; renderAttachPreview();
        } else {
            const body = { channel_id: currentChannelId, content };
            if (threadMsgId) body.reply_to_id = threadMsgId;
            const data = await apiPost('send_message', body);
            if (data.error) { showToast(data.error,'error'); return; }
            if (data.message) { appendMessage(data.message); lastMsgId = data.message.id; }
        }
        clearInput();
        scrollToBottom();
        stopTypingHeartbeat();
        clearReply();
    } catch(e) {
        showToast('Failed to send message','error');
    } finally {
        btn.disabled = false;
    }
}

// ══════════════════════════════════════════════════════════
//  REPLY CONTEXT
// ══════════════════════════════════════════════════════════
function setReplyContext(msgId, senderName, previewText) {
    threadMsgId = msgId;
    const ctx = document.getElementById('reply-context');
    document.getElementById('rc-text').textContent = `Replying to ${senderName}: ${previewText}`;
    ctx.style.display = 'flex';
    document.getElementById('msg-input').focus();
}
function clearReply() {
    threadMsgId = null;
    document.getElementById('reply-context').style.display = 'none';
}

// ══════════════════════════════════════════════════════════
//  TYPING HEARTBEAT
// ══════════════════════════════════════════════════════════
function startTypingHeartbeat() {
    if (!currentChannelId) return;
    if (!isTyping) { isTyping = true; apiPost('set_status',{status:'online'}).catch(()=>{}); }
    clearTimeout(typingTimer);
    typingTimer = setTimeout(stopTypingHeartbeat, 5000);
}
function stopTypingHeartbeat() { isTyping = false; clearTimeout(typingTimer); }

// ══════════════════════════════════════════════════════════
//  POLLING
// ══════════════════════════════════════════════════════════
function startPolling() { stopPolling(); pollTimer = setInterval(poll,3000); }
function stopPolling()  { clearInterval(pollTimer); }

async function poll() {
    if (!currentChannelId) return;
    try {
        const data = await apiGet('poll',{channel_id:currentChannelId,last_id:lastMsgId});
        if (data.messages && data.messages.length > 0) {
            const area = document.getElementById('messages-area');
            const atBottom = area.scrollHeight - area.scrollTop - area.clientHeight < 100;
            data.messages.forEach(m => {
                if (!document.getElementById(`msg-${m.id}`)) {
                    appendMessage(m); lastMsgId = Math.max(lastMsgId, m.id);
                }
            });
            if (atBottom) scrollToBottom();
            refreshUnreadCounts();
        }
        const typer = document.getElementById('typing-indicator');
        if (data.typing && data.typing.length > 0) {
            const names = data.typing.map(t=>t.name.split(' ')[0]);
            document.getElementById('typing-name').textContent = names.join(', ')+(names.length===1?' is':' are')+' typing…';
            document.getElementById('typing-av').textContent = data.typing[0].name[0].toUpperCase();
            document.getElementById('typing-av').style.background = strToColor(data.typing[0].name);
            typer.style.display = 'flex'; scrollToBottom();
        } else { typer.style.display = 'none'; }
    } catch(e) {}
}

async function refreshUnreadCounts() {
    try {
        const data = await apiGet('get_unread_counts');
        if (!data.counts) return;
        for (const [chId, count] of Object.entries(data.counts)) {
            const el = document.getElementById(`badge-${chId}`);
            if (!el) continue;
            if (parseInt(chId) === currentChannelId) { el.style.display='none'; el.textContent=''; }
            else if (count > 0) { el.textContent = count>99?'99+':count; el.style.display='flex'; }
            else { el.style.display='none'; el.textContent=''; }
        }
    } catch(e) {}
}

// ══════════════════════════════════════════════════════════
//  CHANNEL SWITCH
// ══════════════════════════════════════════════════════════
async function switchChannel(channelId, displayName, type, el) {
    if (currentChannelId === channelId) return;
    document.querySelectorAll('.ch-item,.dm-item').forEach(i=>i.classList.remove('active'));
    el.classList.add('active');

    const isDM = type === 'dm';
    document.getElementById('chat-title').textContent = displayName;
    document.getElementById('chat-subtitle').textContent = isDM ? 'Direct Message' : `${type} Channel`;
    document.getElementById('topbar-icon').innerHTML = isDM ? '<i class="fa-solid fa-user"></i>' : '<i class="fa-solid fa-hashtag"></i>';
    document.getElementById('msg-input').dataset.placeholder = isDM ? `Message ${displayName}…` : `Message #${displayName}…`;

    const badge = document.getElementById(`badge-${channelId}`);
    if (badge) { badge.textContent=''; badge.style.display='none'; }

    currentChannelId = channelId; currentChannelType = type;
    lastMsgId = 0; oldestMsgId = 0;
    threadOpen = false;
    document.getElementById('thread-panel').classList.remove('open');
    document.getElementById('btn-thread').classList.remove('active');
    clearReply();
    clearMessages(); showMsgLoading(true); stopPolling();

    try {
        const data = await apiGet('get_messages',{channel_id:channelId,limit:50});
        showMsgLoading(false);
        if (data.messages && data.messages.length > 0) {
            data.messages.forEach(m=>appendMessage(m,false));
            lastMsgId = data.messages.at(-1).id;
            oldestMsgId = data.messages[0].id;
            if (data.has_more) showLoadMoreBtn(true);
        } else { showEmptyState(); }
        scrollToBottom();
    } catch(e) { showMsgLoading(false); showToast('Failed to load messages','error'); }

    apiPost('mark_read',{channel_id:channelId}).catch(()=>{});
    startPolling();
}

function clearMessages() {
    document.getElementById('messages-area').innerHTML = `
        <div class="typing-indicator" id="typing-indicator" style="display:none">
            <div class="msg-av" id="typing-av" style="background:var(--text-3);width:28px;height:28px;font-size:.6rem">?</div>
            <div><div class="typing-dots"><div class="typing-dot"></div><div class="typing-dot"></div><div class="typing-dot"></div></div>
            <span style="font-size:.64rem;color:var(--text-3)" id="typing-name">Someone is typing…</span></div>
        </div>`;
}
function showMsgLoading(show) {
    let el = document.getElementById('msg-loading');
    if (show && !el) {
        el = document.createElement('div');
        el.id='msg-loading';
        el.className='empty-state';
        el.style.padding='40px 0';
        el.innerHTML='<i class="fa-solid fa-spinner fa-spin" style="font-size:1.8rem;color:var(--border)"></i><small style="font-size:.73rem">Loading messages…</small>';
        document.getElementById('messages-area').prepend(el);
    } else if (!show && el) el.remove();
}
function showEmptyState() {
    const div = document.createElement('div');
    div.className='empty-state'; div.style.padding='40px 0';
    div.innerHTML='<i class="fa-solid fa-message"></i><p>No messages yet</p><small>Be the first to say something!</small>';
    document.getElementById('messages-area').prepend(div);
}
function showLoadMoreBtn(show) {
    let el = document.getElementById('btn-load-more');
    if (show && !el) {
        el = document.createElement('div');
        el.className='load-more-wrap';
        el.innerHTML='<button class="load-more-btn" id="btn-load-more" onclick="loadMoreMessages()"><i class="fa-solid fa-arrow-up" style="margin-right:4px"></i>Load older messages</button>';
        document.getElementById('messages-area').prepend(el);
    } else if (!show && el) el.closest('.load-more-wrap')?.remove();
}

async function loadMoreMessages() {
    if (!currentChannelId || !oldestMsgId) return;
    const btn = document.getElementById('btn-load-more');
    if (btn) btn.textContent = 'Loading…';
    try {
        const data = await apiGet('get_messages',{channel_id:currentChannelId,before:oldestMsgId,limit:50});
        if (data.messages && data.messages.length > 0) {
            const area = document.getElementById('messages-area');
            const prevH = area.scrollHeight;
            data.messages.forEach(m=>prependMessage(m));
            oldestMsgId = data.messages[0].id;
            area.scrollTop = area.scrollHeight - prevH;
            if (!data.has_more) showLoadMoreBtn(false);
            else if (btn) btn.textContent = '↑ Load older messages';
        } else showLoadMoreBtn(false);
    } catch(e) { showToast('Failed to load older messages','error'); if(btn) btn.textContent='↑ Load older messages'; }
}

// ══════════════════════════════════════════════════════════
//  MESSAGE RENDERING
// ══════════════════════════════════════════════════════════
function buildMsgHTML(m) {
    const mine = (m.sender_id == ME_ID || m.mine);
    const bg   = strToColor(m.sender_name||'');
    const ini  = makeInitials(m.sender_name||'?');
    const del  = m.is_deleted == 1;
    const time = m.created_at_fmt || fmtTime(m.created_at||'');

    let rxnHTML = (m.reactions||[]).map(r=>`
        <div class="msg-reaction${r.reacted_by_me?' reacted':''}" onclick="toggleReaction(${m.id},'${r.emoji.replace(/'/g,"\\'")}',this)">
            ${r.emoji}<span>${r.count}</span>
        </div>`).join('');

    let replyHTML = '';
    if (m.reply_to_id && m.reply_preview) {
        replyHTML = `<div style="border-left:3px solid var(--purple);padding:3px 8px;margin-bottom:5px;background:var(--purple-bg);border-radius:0 6px 6px 0;font-size:.7rem;color:var(--text-2)">
            <strong style="color:var(--purple)">${escHtml(m.reply_sender_name||'')}</strong>: ${escHtml((m.reply_preview||'').substring(0,120))}…</div>`;
    }

    let bubble = '';
    if (del) {
        bubble = `<div class="msg-deleted"><i class="fa-solid fa-ban"></i> This message was deleted.</div>`;
    } else if (m.message_type==='Image' && m.file_path) {
        bubble = `<div class="msg-bubble" style="padding:5px"><img src="../${escHtml(m.file_path)}" alt="${escHtml(m.file_name||'image')}" style="max-width:260px;max-height:180px;border-radius:7px;display:block;cursor:pointer" onclick="previewImage(this.src)" loading="lazy"></div>`;
    } else if (m.message_type==='File' && m.file_path) {
        bubble = `<div class="msg-bubble" style="display:flex;align-items:center;gap:8px">
            <i class="fa-solid fa-paperclip" style="color:${mine?'rgba(255,255,255,.7)':'var(--purple)'}"></i>
            <div><a href="../${escHtml(m.file_path)}" download style="font-size:.78rem;font-weight:600;color:${mine?'#fff':'#1d4ed8'};text-decoration:none">${escHtml(m.file_name||m.content||'File')}</a>
            <p style="font-size:.63rem;margin:1px 0 0;opacity:.65">Click to download</p></div></div>`;
    } else if (m.message_type==='System') {
        return `<div class="msg-system"><i class="fa-solid fa-circle-info" style="margin-right:4px"></i>${escHtml(m.content||'')}</div>`;
    } else {
        bubble = `<div class="msg-bubble">${nlBr(escHtml(m.content||''))}</div>`;
    }

    const actions = del ? '' : `
        <div class="msg-actions">
            <button class="msg-act-btn" onclick="showEmojiPicker(this,${m.id})" title="React"><i class="fa-regular fa-face-smile"></i></button>
            <div class="msg-act-sep"></div>
            <button class="msg-act-btn" onclick="replyToMsg(${m.id},'${escAttr(m.sender_name||'')}','${escAttr((m.content||'').substring(0,80))}')" title="Reply"><i class="fa-solid fa-reply"></i></button>
            ${mine?`<button class="msg-act-btn" onclick="editMessage(${m.id},'${escAttr(m.content||'')}')" title="Edit"><i class="fa-solid fa-pen"></i></button>`:''}
            ${(mine||IS_ADMIN||IS_MGR)?`<button class="msg-act-btn danger" onclick="deleteMessage(${m.id})" title="Delete"><i class="fa-solid fa-trash"></i></button>`:''}
        </div>`;

    const editedBadge = m.is_edited ? `<span class="msg-edited">(edited)</span>` : '';

    return `
        <div class="msg-av" style="background:${bg}">${mine?ME_INI:ini}</div>
        <div class="msg-body">
            <div class="msg-meta">
                <span class="msg-sender">${escHtml(mine?'You':(m.sender_name||''))}</span>
                <span class="msg-time">${time}</span>
                ${editedBadge}
            </div>
            ${replyHTML}${bubble}
            <div class="msg-reactions" id="rxn-${m.id}">${rxnHTML}</div>
        </div>
        ${actions}`;
}

function appendMessage(m, animate=true) {
    const area  = document.getElementById('messages-area');
    const typer = document.getElementById('typing-indicator');
    const mine  = (m.sender_id==ME_ID||m.mine);
    const div   = document.createElement('div');
    div.className = `msg-group${mine?' mine':''}`;
    div.id = `msg-${m.id}`; div.dataset.msgId = m.id;
    if (!animate) div.style.animation = 'none';
    div.innerHTML = buildMsgHTML(m);
    area.insertBefore(div, typer);
}
function prependMessage(m) {
    const area = document.getElementById('messages-area');
    const mine = (m.sender_id==ME_ID||m.mine);
    const div  = document.createElement('div');
    div.className = `msg-group${mine?' mine':''}`;
    div.id = `msg-${m.id}`; div.dataset.msgId = m.id;
    div.style.animation = 'none';
    div.innerHTML = buildMsgHTML(m);
    const lm = document.querySelector('.load-more-wrap');
    area.insertBefore(div, lm ? lm.nextSibling : area.firstChild);
}
function scrollToBottom() { const a=document.getElementById('messages-area'); a.scrollTop=a.scrollHeight; }

// ══════════════════════════════════════════════════════════
//  EDIT / DELETE
// ══════════════════════════════════════════════════════════
function editMessage(msgId, current) {
    const n = prompt('Edit message:', current);
    if (!n || n.trim()===current.trim()) return;
    apiPost('edit_message',{message_id:msgId,content:n.trim()}).then(data=>{
        if (data.error) { showToast(data.error,'error'); return; }
        const b = document.querySelector(`#msg-${msgId} .msg-bubble`);
        if (b) b.textContent = data.content||n.trim();
        const meta = document.querySelector(`#msg-${msgId} .msg-meta`);
        if (meta && !meta.querySelector('.msg-edited')) {
            const s=document.createElement('span'); s.className='msg-edited'; s.textContent='(edited)'; meta.appendChild(s);
        }
    }).catch(()=>showToast('Could not edit message','error'));
}

function deleteMessage(msgId) {
    if (!confirm('Delete this message?')) return;
    apiPost('delete_message',{message_id:msgId}).then(data=>{
        if (data.error) { showToast(data.error,'error'); return; }
        const wrap = document.querySelector(`#msg-${msgId} .msg-body`);
        if (wrap) {
            const b = wrap.querySelector('.msg-bubble,.msg-deleted');
            if (b) { b.className='msg-deleted'; b.innerHTML='<i class="fa-solid fa-ban"></i> This message was deleted.'; }
        }
        const acts = document.querySelector(`#msg-${msgId} .msg-actions`);
        if (acts) acts.remove();
    }).catch(()=>showToast('Could not delete','error'));
}

// ══════════════════════════════════════════════════════════
//  REACTIONS
// ══════════════════════════════════════════════════════════
function showEmojiPicker(btn, msgId) {
    _emojiMsgId = msgId; _emojiIsToolbar = false;
    const picker = document.getElementById('emoji-picker');
    const rect   = btn.getBoundingClientRect();
    picker.style.display = 'block';
    picker.style.left = Math.min(rect.left, window.innerWidth-240)+'px';
    picker.style.top  = (rect.top - picker.offsetHeight - 8)+'px';
    setTimeout(()=>{ picker.style.top=(rect.top-picker.offsetHeight-8)+'px'; },10);
}
function showEmojiPickerToolbar(btn) {
    _emojiIsToolbar = true; _emojiMsgId = null;
    const picker = document.getElementById('emoji-picker');
    const rect   = btn.getBoundingClientRect();
    picker.style.display = 'block';
    picker.style.left = Math.min(rect.left, window.innerWidth-240)+'px';
    picker.style.top  = (rect.bottom+6)+'px';
}
function closeEmojiPicker() { document.getElementById('emoji-picker').style.display='none'; _emojiMsgId=null; }

async function addReaction(emoji) {
    if (_emojiIsToolbar) {
        closeEmojiPicker();
        document.getElementById('msg-input').focus();
        document.execCommand('insertText',false,emoji);
        return;
    }
    closeEmojiPicker();
    if (!_emojiMsgId) return;
    await toggleReaction(_emojiMsgId, emoji, null);
}

async function toggleReaction(msgId, emoji, el) {
    try {
        const data = await apiPost('react',{message_id:msgId,emoji});
        if (data.reactions !== undefined) {
            const bar = document.getElementById(`rxn-${msgId}`);
            if (!bar) return;
            bar.innerHTML = data.reactions.map(r=>`
                <div class="msg-reaction${r.reacted_by_me?' reacted':''}" onclick="toggleReaction(${msgId},'${r.emoji.replace(/'/g,"\\'")}',this)">
                    ${r.emoji}<span>${r.count}</span>
                </div>`).join('');
        }
    } catch(e) { showToast('Could not add reaction','error'); }
}

// ══════════════════════════════════════════════════════════
//  THREAD PANEL
// ══════════════════════════════════════════════════════════
function toggleThread() {
    threadOpen = !threadOpen;
    document.getElementById('thread-panel').classList.toggle('open',threadOpen);
    document.getElementById('btn-thread').classList.toggle('active',threadOpen);
    if (!threadOpen) clearReply();
}

async function replyToMsg(msgId, senderName, previewText) {
    setReplyContext(msgId, senderName, previewText);
    if (!threadOpen) toggleThread();
    const body = document.getElementById('thread-body');
    body.innerHTML='<div style="padding:24px;text-align:center;color:var(--text-3);font-size:.78rem"><i class="fa-solid fa-spinner fa-spin"></i> Loading…</div>';
    try {
        const data = await apiGet('get_thread',{message_id:msgId});
        let html='';
        if (data.parent) {
            html+=`<div style="background:var(--bg);border-radius:10px;padding:10px;font-size:.75rem;color:var(--text-2);margin-bottom:14px;border-left:3px solid var(--purple)">
                <strong style="color:var(--purple)">${escHtml(senderName)}</strong>
                <span style="color:var(--text-3);font-size:.63rem;margin-left:6px">${data.parent.created_at_fmt||''}</span>
                <p style="margin:5px 0 0;line-height:1.55">${escHtml(previewText)}${previewText.length>=80?'…':''}</p>
            </div>`;
        }
        if (data.replies && data.replies.length>0) {
            html+=`<p style="font-size:.6rem;font-weight:800;color:var(--text-3);text-transform:uppercase;letter-spacing:.08em;margin-bottom:8px">${data.replies.length} repl${data.replies.length===1?'y':'ies'}</p>`;
            data.replies.forEach(r=>{
                const mine=(r.sender_id==ME_ID);
                html+=`<div style="display:flex;gap:8px;padding:8px 0;border-bottom:1px solid var(--border)">
                    <div style="width:26px;height:26px;border-radius:50%;background:${strToColor(r.sender_name||'')};display:flex;align-items:center;justify-content:center;font-size:.58rem;font-weight:700;color:#fff;flex-shrink:0">${makeInitials(r.sender_name||'?')}</div>
                    <div><span style="font-size:.73rem;font-weight:700;color:var(--text-1)">${escHtml(mine?'You':r.sender_name||'')}</span>
                    <span style="font-size:.62rem;color:var(--text-3);margin-left:5px">${r.created_at_fmt||''}</span>
                    <p style="font-size:.78rem;color:var(--text-2);margin:3px 0 0;line-height:1.5">${escHtml(r.content||'')}</p></div>
                </div>`;
            });
        } else {
            html+=`<p style="text-align:center;color:var(--text-3);font-size:.75rem;padding:14px 0">No replies yet.</p>`;
        }
        html+=`<div style="margin-top:12px">
            <textarea id="thread-input" placeholder="Reply in thread…" rows="3"
                style="width:100%;border:1.5px solid var(--border);border-radius:9px;padding:8px 10px;font-size:.78rem;font-family:inherit;resize:none;outline:none;color:var(--text-1);box-sizing:border-box;transition:border-color .15s"
                onfocus="this.style.borderColor='var(--purple)'" onblur="this.style.borderColor='var(--border)'"
                onkeydown="if(event.key==='Enter'&&!event.shiftKey){event.preventDefault();sendThreadReply();}"></textarea>
            <button onclick="sendThreadReply()" style="margin-top:6px;width:100%;background:var(--purple);color:#fff;border:none;border-radius:9px;padding:7px;font-size:.78rem;font-weight:700;font-family:inherit;cursor:pointer">
                <i class="fa-solid fa-paper-plane" style="margin-right:5px"></i>Send Reply
            </button>
        </div>`;
        body.innerHTML=html;
    } catch(e) { body.innerHTML='<div style="padding:14px;text-align:center;color:#ef4444;font-size:.78rem">Failed to load thread.</div>'; }
}

async function sendThreadReply() {
    const ta = document.getElementById('thread-input');
    if (!ta || !ta.value.trim() || !threadMsgId) return;
    const content = ta.value.trim(); ta.value='';
    try {
        const data = await apiPost('send_thread_reply',{message_id:threadMsgId,content});
        if (data.error) { showToast(data.error,'error'); return; }
        const body = document.getElementById('thread-body');
        const div  = document.createElement('div');
        div.style.cssText='display:flex;gap:8px;padding:8px 0;border-bottom:1px solid var(--border)';
        div.innerHTML=`
            <div style="width:26px;height:26px;border-radius:50%;background:${ME_BG};display:flex;align-items:center;justify-content:center;font-size:.58rem;font-weight:700;color:#fff;flex-shrink:0">${ME_INI}</div>
            <div><span style="font-size:.73rem;font-weight:700;color:var(--purple)">You</span>
            <span style="font-size:.62rem;color:var(--text-3);margin-left:5px">Just now</span>
            <p style="font-size:.78rem;color:var(--text-2);margin:3px 0 0">${escHtml(content)}</p></div>`;
        const inputBlock = body.querySelector('div:last-child');
        body.insertBefore(div, inputBlock);
    } catch(e) { showToast('Failed to send reply','error'); }
}

// ══════════════════════════════════════════════════════════
//  FILE ATTACH
// ══════════════════════════════════════════════════════════
function triggerAttach() { document.getElementById('file-attach').click(); }
function handleFileAttach(files) { pendingFiles=[...files]; renderAttachPreview(); document.getElementById('file-attach').value=''; }

function renderAttachPreview() {
    const wrap = document.getElementById('attach-preview');
    if (pendingFiles.length===0) { wrap.style.display='none'; wrap.innerHTML=''; return; }
    wrap.style.display='flex';
    wrap.innerHTML = pendingFiles.map((f,i)=>`
        <div class="attach-chip">
            <i class="fa-solid fa-paperclip" style="font-size:.65rem"></i>
            <span>${escHtml(f.name)}</span>
            <button onclick="removePendingFile(${i})"><i class="fa-solid fa-xmark"></i></button>
        </div>`).join('');
}
function removePendingFile(idx) { pendingFiles.splice(idx,1); renderAttachPreview(); }

// ══════════════════════════════════════════════════════════
//  IMAGE PREVIEW
// ══════════════════════════════════════════════════════════
function previewImage(src) { document.getElementById('modal-image-src').src=src; document.getElementById('modal-image').classList.add('open'); }

// ══════════════════════════════════════════════════════════
//  CHANNEL SEARCH
// ══════════════════════════════════════════════════════════
function filterChannels(q) {
    q=q.toLowerCase();
    document.querySelectorAll('.ch-item,.dm-item').forEach(el=>{
        const n=el.querySelector('.ch-name,.dm-name')?.textContent.toLowerCase()||'';
        el.style.display=n.includes(q)?'':'none';
    });
}

// ══════════════════════════════════════════════════════════
//  NEW DM
// ══════════════════════════════════════════════════════════
function openNewDM() { openModal('modal-new-dm'); setTimeout(()=>document.getElementById('dm-search').focus(),80); }

function searchUsers(q) {
    clearTimeout(_dmTimer);
    _dmTimer = setTimeout(async()=>{
        if (q.length<1) return;
        const list=document.getElementById('dm-user-list');
        list.innerHTML='<div style="padding:14px;text-align:center;color:var(--text-3)"><i class="fa-solid fa-spinner fa-spin"></i></div>';
        try {
            const data=await apiGet('get_users',{q});
            if (!data.users||!data.users.length) { list.innerHTML='<div style="padding:20px;text-align:center;color:var(--text-3);font-size:.78rem">No users found.</div>'; return; }
            list.innerHTML=data.users.map(u=>`
                <div class="user-list-item" onclick="startDM(${u.id},'${escAttr(u.name)}')">
                    <div class="user-list-av" style="background:${strToColor(u.name)}">${makeInitials(u.name)}</div>
                    <div><div class="user-list-name">${escHtml(u.name)}</div><div class="user-list-role">${escHtml(u.role||'')}${u.department?` · ${escHtml(u.department)}`:''}</div></div>
                    <div class="user-list-dot" style="background:${statusColor(u.status)}"></div>
                </div>`).join('');
        } catch(e) { list.innerHTML='<div style="padding:14px;text-align:center;color:#ef4444;font-size:.78rem">Search failed.</div>'; }
    },350);
}

async function startDM(userId, name) {
    closeModal('modal-new-dm');
    try {
        const data=await apiPost('create_dm',{user_id:userId});
        if (data.error) { showToast(data.error,'error'); return; }
        window.location.href=`ChatModule.php?channel=${data.channel_id}`;
    } catch(e) { showToast('Could not start conversation','error'); }
}

// ══════════════════════════════════════════════════════════
//  CREATE CHANNEL
// ══════════════════════════════════════════════════════════
function openCreateChannel() { openModal('modal-create-channel'); }

function searchChannelMembers(q) {
    clearTimeout(_chMemberTimer);
    _chMemberTimer=setTimeout(async()=>{
        const res=document.getElementById('ch-member-results');
        if (q.length<1) { res.style.display='none'; return; }
        res.style.display='block';
        res.innerHTML='<div style="padding:8px;text-align:center;color:var(--text-3)"><i class="fa-solid fa-spinner fa-spin"></i></div>';
        try {
            const data=await apiGet('get_users',{q});
            if (!data.users||!data.users.length) { res.innerHTML='<div style="padding:10px;text-align:center;color:var(--text-3);font-size:.75rem">No users found.</div>'; return; }
            res.innerHTML=data.users.map(u=>`
                <div class="user-list-item" onclick="addChannelMember(${u.id},'${escAttr(u.name)}')">
                    <div class="user-list-av" style="background:${strToColor(u.name)};width:26px;height:26px;font-size:.58rem">${makeInitials(u.name)}</div>
                    <div><div class="user-list-name" style="font-size:.76rem">${escHtml(u.name)}</div><div class="user-list-role">${escHtml(u.role||'')}</div></div>
                </div>`).join('');
        } catch(e) { res.innerHTML=''; }
    },300);
}

function addChannelMember(id,name) { _chSelectedMembers[id]=name; renderSelectedMembers(); document.getElementById('ch-member-search').value=''; document.getElementById('ch-member-results').style.display='none'; }
function removeChannelMember(id) { delete _chSelectedMembers[id]; renderSelectedMembers(); }
function renderSelectedMembers() {
    document.getElementById('ch-selected-members').innerHTML=Object.entries(_chSelectedMembers).map(([id,name])=>`
        <div class="member-chip">${escHtml(name)}<button onclick="removeChannelMember(${id})"><i class="fa-solid fa-xmark"></i></button></div>`).join('');
}

async function submitCreateChannel() {
    const name=document.getElementById('ch-name').value.trim();
    const type=document.getElementById('ch-type').value;
    if (!name) { showToast('Please enter a channel name','warning'); return; }
    const memberIds=JSON.stringify(Object.keys(_chSelectedMembers).map(Number));
    try {
        const data=await apiPost('create_channel',{name,type,member_ids:memberIds});
        if (data.error) { showToast(data.error,'error'); return; }
        showToast(`Channel #${name} created!`,'success');
        closeModal('modal-create-channel');
        setTimeout(()=>window.location.href=`ChatModule.php?channel=${data.channel_id}`,500);
    } catch(e) { showToast('Failed to create channel','error'); }
}

// ══════════════════════════════════════════════════════════
//  MODALS
// ══════════════════════════════════════════════════════════
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }
document.addEventListener('keydown',e=>{
    if (e.key==='Escape') {
        ['modal-new-dm','modal-create-channel'].forEach(closeModal);
        document.getElementById('modal-image').classList.remove('open');
        sbClose(); closeEmojiPicker();
    }
});
document.querySelectorAll('.modal-backdrop').forEach(el=>{
    el.addEventListener('click',e=>{ if(e.target===el) el.classList.remove('open'); });
});

// ══════════════════════════════════════════════════════════
//  TOAST
// ══════════════════════════════════════════════════════════
function showToast(msg, type='info') {
    const colors={success:'#10b981',error:'#ef4444',warning:'#f59e0b',info:'#3b82f6'};
    const t=document.createElement('div');
    t.className='toast';
    t.style.background=colors[type]||colors.info;
    t.textContent=msg;
    document.body.appendChild(t);
    requestAnimationFrame(()=>{ t.classList.add('show'); });
    setTimeout(()=>{ t.classList.remove('show'); setTimeout(()=>t.remove(),250); },2800);
}

// ══════════════════════════════════════════════════════════
//  UTILITIES
// ══════════════════════════════════════════════════════════
const COLORS=['#6264A7','#008272','#0078d4','#c239b3','#107c10','#d83b01','#004b50','#5c2d91'];
function strToColor(s) { return COLORS[Math.abs(s.split('').reduce((a,c)=>a+c.charCodeAt(0),0))%COLORS.length]; }
function makeInitials(n) { return n.split(' ').filter(Boolean).slice(0,2).map(w=>w[0].toUpperCase()).join(''); }
function escHtml(s) { const d=document.createElement('div'); d.textContent=String(s||''); return d.innerHTML; }
function escAttr(s) { return String(s||'').replace(/'/g,"\\'").replace(/"/g,'&quot;'); }
function nlBr(s) { return s.replace(/\n/g,'<br>'); }
function fmtTime(dt) {
    if (!dt) return '';
    const d=new Date(dt.replace(' ','T')); if(isNaN(d)) return dt;
    const now=new Date(), same=d.toDateString()===now.toDateString();
    let h=d.getHours(), m=String(d.getMinutes()).padStart(2,'0');
    const p=h>=12?'PM':'AM'; h=h%12||12;
    return same ? `${h}:${m} ${p}` : d.toLocaleDateString('en-ZA',{day:'numeric',month:'short'})+` ${h}:${m} ${p}`;
}
function statusColor(s) { return {online:'#22c55e',busy:'#ef4444',away:'#f59e0b',offline:'#c4c4d4'}[s]||'#c4c4d4'; }

// ══════════════════════════════════════════════════════════
//  INIT
// ══════════════════════════════════════════════════════════
document.addEventListener('DOMContentLoaded',()=>{
    scrollToBottom();
    if (currentChannelId) startPolling();
    setInterval(()=>{ if(currentChannelId) apiPost('set_status',{status:'online'}).catch(()=>{}); },30000);
    document.addEventListener('click',e=>{
        if (!e.target.closest('#emoji-picker')&&!e.target.closest('.msg-act-btn')&&!e.target.closest('#emoji-toolbar-btn'))
            closeEmojiPicker();
    });
});
</script>
</div><!-- /_sb_main -->
</body>
</html>