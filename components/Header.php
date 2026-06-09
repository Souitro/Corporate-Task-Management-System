<?php
// Header.php

$userId         = $_SESSION["user_id"]     ?? null;
$userEmail      = $_SESSION["user_email"]  ?? "Guest";
$userIsActive   = $_SESSION["is_active"]   ?? 0;
$userDepartment = $_SESSION["department"]  ?? "N/A";
$userRole       = $_SESSION["role"]        ?? null;
$userAvg        = $_SESSION['avatar']      ?? null;
$userName       = $_SESSION['name']        ?? null;
$title          = $title                   ?? "Dashboard";

// Derive initials + avatar bg color (matches ChatModule logic)
function hdrInitials(string $n): string {
    $w = array_filter(explode(' ', trim($n)));
    return strtoupper(implode('', array_map(fn($x) => mb_substr($x, 0, 1), array_slice($w, 0, 2))));
}
function hdrAvatarBg(string $n): string {
    $c = ['#6264A7','#008272','#0078d4','#c239b3','#107c10','#d83b01','#004b50','#5c2d91'];
    return $c[abs(crc32($n)) % count($c)];
}

$displayName    = $userName   ?: $userEmail;
$initials       = hdrInitials($displayName);
$avatarBg       = hdrAvatarBg($displayName);
$avatarFile     = !empty($userAvg) && file_exists(__DIR__ . '/' . $userAvg);

// Fetch real notifications from DB if available, fallback to empty
$notifications  = [];
$unreadCount    = 0;
if (!empty($userId) && isset($conn)) {
    $nStmt = $conn->prepare("
        SELECT id,
               COALESCE(title, message, 'Notification') AS text,
               COALESCE(body, message, '')               AS detail,
               is_read, created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY created_at DESC
        LIMIT 10
    ");
    if ($nStmt) {
        $nStmt->bind_param("i", $userId);
        $nStmt->execute();
        $notifications = $nStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $unreadCount   = count(array_filter($notifications, fn($n) => !$n['is_read']));
    }
}
?>
<style>
/* ── Header Variables (inherits from main app) ─────────── */
:root {
    --hdr-h:      56px;
    --hdr-bg:     #ffffff;
    --hdr-border: #e8e8ef;
    --purple:     #6264A7;
    --purple-d:   #4f51a0;
    --purple-bg:  #f0f0fa;
    --text-1:     #1a1a2e;
    --text-2:     #5a5a72;
    --text-3:     #9898b0;
    --bg:         #f4f4f8;
    --shadow-sm:  0 1px 3px rgba(0,0,0,.07);
    --shadow-md:  0 4px 16px rgba(0,0,0,.10);
}

/* ── Header Shell ──────────────────────────────────────── */
.app-header {
    height: var(--hdr-h);
    background: var(--hdr-bg);
    border-bottom: 1px solid var(--hdr-border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 20px 0 24px;
    position: sticky;
    top: 0;
    z-index: 30;
    box-shadow: var(--shadow-sm);
    font-family: 'Inter', system-ui, sans-serif;
}

/* ── Page Title ────────────────────────────────────────── */
.hdr-title {
    font-size: .9rem;
    font-weight: 700;
    color: var(--text-1);
    letter-spacing: -.01em;
    white-space: nowrap;
}
.hdr-title span {
    font-weight: 400;
    color: var(--text-3);
    font-size: .75rem;
    margin-left: 8px;
}

/* ── Right cluster ─────────────────────────────────────── */
.hdr-right {
    display: flex;
    align-items: center;
    gap: 4px;
}

/* ── Search ────────────────────────────────────────────── */
.hdr-search {
    display: flex;
    align-items: center;
    gap: 7px;
    background: var(--bg);
    border: 1.5px solid transparent;
    border-radius: 9px;
    padding: 5px 12px;
    transition: all .15s;
    margin-right: 6px;
}
.hdr-search:focus-within {
    border-color: var(--purple);
    background: #fff;
    box-shadow: 0 0 0 3px rgba(98,100,167,.08);
}
.hdr-search i { color: var(--text-3); font-size: .72rem; flex-shrink: 0; }
.hdr-search input {
    background: none; border: none; outline: none;
    font-size: .78rem; font-family: inherit;
    color: var(--text-1); width: 180px;
}
.hdr-search input::placeholder { color: var(--text-3); }
@media(max-width:768px) { .hdr-search { display: none; } }

/* ── Icon buttons ──────────────────────────────────────── */
.hdr-btn {
    width: 34px; height: 34px;
    border-radius: 9px;
    background: none; border: none;
    color: var(--text-2);
    cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-size: .85rem;
    transition: all .12s;
    position: relative;
}
.hdr-btn:hover { background: var(--bg); color: var(--text-1); }
.hdr-btn.active { background: var(--purple-bg); color: var(--purple); }

.hdr-badge {
    position: absolute;
    top: 4px; right: 4px;
    min-width: 14px; height: 14px;
    background: #ef4444; color: #fff;
    font-size: .52rem; font-weight: 800;
    border-radius: 999px; padding: 0 3px;
    border: 2px solid #fff;
    display: flex; align-items: center; justify-content: center;
    line-height: 1;
}

/* ── Dropdown base ─────────────────────────────────────── */
.hdr-dropdown {
    position: absolute;
    top: calc(100% + 8px);
    right: 0;
    background: #fff;
    border: 1px solid var(--hdr-border);
    border-radius: 14px;
    box-shadow: var(--shadow-md);
    z-index: 200;
    min-width: 280px;
    display: none;
    animation: hdrSlideDown .15s ease;
    overflow: hidden;
}
.hdr-dropdown.open { display: block; }
@keyframes hdrSlideDown { from{opacity:0;transform:translateY(-6px)} to{opacity:1;transform:translateY(0)} }

/* ── Notifications dropdown ────────────────────────────── */
.notif-hdr {
    display: flex; align-items: center; justify-content: space-between;
    padding: 12px 14px 8px;
    border-bottom: 1px solid var(--hdr-border);
}
.notif-hdr h4 { font-size: .78rem; font-weight: 700; color: var(--text-1); }
.notif-hdr button {
    font-size: .67rem; color: var(--purple); background: none; border: none;
    cursor: pointer; font-weight: 600; font-family: inherit;
}
.notif-hdr button:hover { text-decoration: underline; }

.notif-list { max-height: 300px; overflow-y: auto; }
.notif-item {
    display: flex; align-items: flex-start; gap: 10px;
    padding: 9px 14px;
    border-bottom: 1px solid #f5f5f8;
    cursor: pointer; transition: background .1s;
}
.notif-item:last-child { border-bottom: none; }
.notif-item:hover { background: var(--bg); }
.notif-dot {
    width: 7px; height: 7px; border-radius: 50%;
    background: var(--purple); flex-shrink: 0; margin-top: 5px;
}
.notif-dot.read { background: transparent; border: 1.5px solid var(--text-3); }
.notif-text { font-size: .76rem; color: var(--text-1); line-height: 1.4; flex: 1; }
.notif-text.read { color: var(--text-3); font-weight: 400; }
.notif-time { font-size: .62rem; color: var(--text-3); white-space: nowrap; margin-top: 2px; }

.notif-empty {
    padding: 28px 14px; text-align: center;
    color: var(--text-3); font-size: .76rem;
}
.notif-empty i { display: block; font-size: 1.6rem; color: var(--hdr-border); margin-bottom: 8px; }

/* ── Status picker ─────────────────────────────────────── */
.status-wrap {
    display: flex; align-items: center; gap: 7px;
    padding: 4px 10px 4px 8px;
    border-radius: 9px;
    background: var(--bg);
    border: 1.5px solid transparent;
    cursor: pointer; transition: all .12s;
    margin-right: 2px;
}
.status-wrap:hover { border-color: var(--hdr-border); background: #fff; }
.status-dot {
    width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0;
    transition: background .2s;
}
.status-dot.online  { background: #22c55e; box-shadow: 0 0 0 2px rgba(34,197,94,.2); }
.status-dot.busy    { background: #ef4444; box-shadow: 0 0 0 2px rgba(239,68,68,.2); }
.status-dot.dnd     { background: #ef4444; box-shadow: 0 0 0 2px rgba(239,68,68,.2); }
.status-dot.away    { background: #f59e0b; box-shadow: 0 0 0 2px rgba(245,158,11,.2); }
.status-dot.offline { background: #c4c4d4; }

.status-select {
    font-size: .72rem; font-family: inherit; font-weight: 600;
    color: var(--text-2); background: none; border: none;
    outline: none; cursor: pointer;
    -webkit-appearance: none; appearance: none;
    padding-right: 14px;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='6' viewBox='0 0 10 6'%3E%3Cpath d='M1 1l4 4 4-4' stroke='%239898b0' stroke-width='1.5' fill='none' stroke-linecap='round'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 0 center;
}

/* ── Profile dropdown ──────────────────────────────────── */
.profile-card {
    padding: 14px;
    border-bottom: 1px solid var(--hdr-border);
    display: flex; align-items: center; gap: 11px;
}
.profile-av {
    width: 38px; height: 38px; border-radius: 50%; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    font-size: .72rem; font-weight: 700; color: #fff;
    overflow: hidden;
}
.profile-av img { width: 100%; height: 100%; object-fit: cover; border-radius: 50%; }
.profile-name { font-size: .82rem; font-weight: 700; color: var(--text-1); }
.profile-sub  { font-size: .67rem; color: var(--text-3); margin-top: 1px; }
.profile-role {
    display: inline-block;
    font-size: .6rem; font-weight: 700; letter-spacing: .05em;
    padding: 2px 6px; border-radius: 999px;
    background: var(--purple-bg); color: var(--purple);
    margin-top: 3px; text-transform: uppercase;
}

.profile-menu-item {
    display: flex; align-items: center; gap: 9px;
    padding: 9px 14px;
    font-size: .78rem; font-weight: 500;
    color: var(--text-2);
    cursor: pointer; transition: all .1s;
    text-decoration: none;
    border: none; background: none; width: 100%; text-align: left;
    font-family: inherit;
}
.profile-menu-item:hover { background: var(--bg); color: var(--text-1); }
.profile-menu-item i { width: 16px; text-align: center; font-size: .8rem; color: var(--text-3); flex-shrink: 0; }
.profile-menu-item.danger { color: #ef4444; }
.profile-menu-item.danger:hover { background: #fef2f2; }
.profile-menu-item.danger i { color: #ef4444; }
.profile-menu-sep { height: 1px; background: var(--hdr-border); margin: 4px 0; }
</style>

<header class="app-header">

    <!-- Left: Page title -->
    <div class="hdr-title">
        <?= htmlspecialchars($title) ?>
        <?php if (!empty($userDepartment) && $userDepartment !== 'N/A'): ?>
        <span><?= htmlspecialchars($userDepartment) ?></span>
        <?php endif; ?>
    </div>

    <!-- Right cluster -->
    <div class="hdr-right">

        <!-- Search -->
        <form method="GET" action="search.php" class="hdr-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" name="q" placeholder="Search anything…" autocomplete="off">
        </form>

        <!-- Notifications -->
        <div style="position:relative">
            <button class="hdr-btn" id="hdr-notif-btn" onclick="hdrToggle('notifDrop', 'hdr-notif-btn')" title="Notifications">
                <i class="fa-regular fa-bell"></i>
                <?php if ($unreadCount > 0): ?>
                <span class="hdr-badge"><?= $unreadCount > 9 ? '9+' : $unreadCount ?></span>
                <?php endif; ?>
            </button>
            <div class="hdr-dropdown" id="notifDrop" style="min-width:300px">
                <div class="notif-hdr">
                    <h4>Notifications <?php if($unreadCount>0): ?><span style="color:var(--text-3);font-weight:400">(<?=$unreadCount?> new)</span><?php endif; ?></h4>
                    <?php if ($unreadCount > 0): ?>
                    <button onclick="markAllRead()">Mark all read</button>
                    <?php endif; ?>
                </div>
                <div class="notif-list" id="notif-list">
                    <?php if (empty($notifications)): ?>
                    <div class="notif-empty">
                        <i class="fa-regular fa-bell-slash"></i>
                        You're all caught up!
                    </div>
                    <?php else: ?>
                    <?php foreach ($notifications as $n):
                        $isRead = (bool)$n['is_read'];
                        $timeAgo = '';
                        if (!empty($n['created_at'])) {
                            $diff = time() - strtotime($n['created_at']);
                            if ($diff < 60) $timeAgo = 'Just now';
                            elseif ($diff < 3600) $timeAgo = floor($diff/60).'m ago';
                            elseif ($diff < 86400) $timeAgo = floor($diff/3600).'h ago';
                            else $timeAgo = date('d M', strtotime($n['created_at']));
                        }
                    ?>
                    <div class="notif-item" onclick="readNotif(<?= (int)$n['id'] ?>, this)">
                        <div class="notif-dot <?= $isRead ? 'read' : '' ?>"></div>
                        <div style="flex:1;min-width:0">
                            <div class="notif-text <?= $isRead ? 'read' : '' ?>"><?= htmlspecialchars($n['text']) ?></div>
                            <?php if ($timeAgo): ?><div class="notif-time"><?= $timeAgo ?></div><?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Status picker -->
        <?php
        $rawStatus  = $_SESSION['user_status'] ?? 'online';
        $statusSlug = match(strtolower($rawStatus)) {
            'busy'            => 'busy',
            'do not disturb'  => 'dnd',
            'away'            => 'away',
            'offline'         => 'offline',
            default           => 'online',
        };
        ?>
        <div class="status-wrap" title="Set your status">
            <div class="status-dot <?= $statusSlug ?>" id="hdr-status-dot"></div>
            <select class="status-select" id="hdr-status-select" onchange="hdrUpdateStatus(this.value)">
                <option value="online"          <?= $statusSlug==='online'  ?'selected':'' ?>>Online</option>
                <option value="busy"            <?= $statusSlug==='busy'    ?'selected':'' ?>>Busy</option>
                <option value="dnd"             <?= $statusSlug==='dnd'     ?'selected':'' ?>>Do Not Disturb</option>
                <option value="away"            <?= $statusSlug==='away'    ?'selected':'' ?>>Away</option>
                <option value="offline"         <?= $statusSlug==='offline' ?'selected':'' ?>>Offline</option>
            </select>
        </div>

        <!-- Profile -->
        <div style="position:relative">
            <button class="hdr-btn" id="hdr-profile-btn" onclick="hdrToggle('profileDrop', 'hdr-profile-btn')" title="Account">
                <div style="width:28px;height:28px;border-radius:50%;background:<?= $avatarBg ?>;display:flex;align-items:center;justify-content:center;font-size:.6rem;font-weight:700;color:#fff;overflow:hidden;flex-shrink:0">
                    <?php if ($avatarFile): ?>
                    <img src="<?= htmlspecialchars($userAvg) ?>" style="width:100%;height:100%;object-fit:cover">
                    <?php else: ?>
                    <?= htmlspecialchars($initials) ?>
                    <?php endif; ?>
                </div>
            </button>
            <div class="hdr-dropdown" id="profileDrop" style="min-width:220px">
                <div class="profile-card">
                    <div class="profile-av" style="background:<?= $avatarBg ?>">
                        <?php if ($avatarFile): ?>
                        <img src="<?= htmlspecialchars($userAvg) ?>" alt="Avatar">
                        <?php else: ?>
                        <?= htmlspecialchars($initials) ?>
                        <?php endif; ?>
                    </div>
                    <div style="min-width:0">
                        <div class="profile-name"><?= htmlspecialchars($displayName) ?></div>
                        <div class="profile-sub"><?= htmlspecialchars($userEmail) ?></div>
                        <?php if ($userRole): ?>
                        <div class="profile-role"><?= htmlspecialchars($userRole) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div style="padding:4px 0">
                    <a href="profile.php" class="profile-menu-item">
                        <i class="fa-regular fa-user"></i> My Profile
                    </a>
                    <a href="profile.php" class="profile-menu-item">
                        <i class="fa-solid fa-gear"></i> Settings
                    </a>
                    <?php if (!empty($userDepartment) && $userDepartment !== 'N/A'): ?>
                    <div class="profile-menu-item" style="cursor:default;opacity:.6;pointer-events:none">
                        <i class="fa-solid fa-building"></i> <?= htmlspecialchars($userDepartment) ?>
                    </div>
                    <?php endif; ?>
                    <div class="profile-menu-sep"></div>
                    <a href="logout.php" onclick="return confirm('Sign out of your account?')" class="profile-menu-item danger">
                        <i class="fa-solid fa-right-from-bracket"></i> Sign out
                    </a>
                </div>
            </div>
        </div>

    </div><!-- /hdr-right -->
</header>

<script>
// ── Dropdown toggle ─────────────────────────────────────────
function hdrToggle(dropId, btnId) {
    const drop = document.getElementById(dropId);
    const btn  = btnId ? document.getElementById(btnId) : null;
    const isOpen = drop.classList.contains('open');

    // Close all first
    document.querySelectorAll('.hdr-dropdown').forEach(d => d.classList.remove('open'));
    document.querySelectorAll('.hdr-btn').forEach(b => b.classList.remove('active'));

    if (!isOpen) {
        drop.classList.add('open');
        if (btn) btn.classList.add('active');
    }
}

// Close on outside click
document.addEventListener('click', e => {
    if (!e.target.closest('.hdr-dropdown') && !e.target.closest('.hdr-btn') && !e.target.closest('.status-wrap')) {
        document.querySelectorAll('.hdr-dropdown').forEach(d => d.classList.remove('open'));
        document.querySelectorAll('.hdr-btn').forEach(b => b.classList.remove('active'));
    }
});

// ── Status update ───────────────────────────────────────────
function hdrUpdateStatus(newStatus) {
    const dot = document.getElementById('hdr-status-dot');
    dot.className = 'status-dot ' + newStatus;

    fetch('update_status.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'status=' + encodeURIComponent(newStatus)
    }).catch(() => {});
}

// Auto-away after 3 minutes of inactivity
let _awayTimer;
function _resetAwayTimer() {
    clearTimeout(_awayTimer);
    const sel = document.getElementById('hdr-status-select');
    if (sel && sel.value === 'online') {
        _awayTimer = setTimeout(() => {
            sel.value = 'away';
            hdrUpdateStatus('away');
        }, 3 * 60 * 1000);
    }
}
['mousemove', 'keydown', 'click', 'scroll'].forEach(e =>
    document.addEventListener(e, _resetAwayTimer, { passive: true })
);
_resetAwayTimer();

// ── Notifications ───────────────────────────────────────────
function readNotif(id, el) {
    const dot = el.querySelector('.notif-dot');
    const txt = el.querySelector('.notif-text');
    if (dot && !dot.classList.contains('read')) {
        dot.classList.add('read');
        if (txt) txt.classList.add('read');
        fetch('mark_notification.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'id=' + id
        }).catch(() => {});
        // Update badge count
        const badge = document.querySelector('.hdr-badge');
        if (badge) {
            const cur = parseInt(badge.textContent) || 1;
            if (cur <= 1) badge.remove();
            else badge.textContent = cur - 1 > 9 ? '9+' : cur - 1;
        }
    }
}

function markAllRead() {
    document.querySelectorAll('.notif-dot:not(.read)').forEach(d => d.classList.add('read'));
    document.querySelectorAll('.notif-text:not(.read)').forEach(t => t.classList.add('read'));
    const badge = document.querySelector('.hdr-badge');
    if (badge) badge.remove();
    fetch('mark_notification.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'all=1'
    }).catch(() => {});
}
</script>