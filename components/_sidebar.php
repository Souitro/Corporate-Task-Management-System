<?php
/**
 * _sidebar.php — Single shared sidebar component
 * Include this once at the top of every page body.
 * Requires: session already started, $_SESSION populated.
 */

if (session_status() === PHP_SESSION_NONE) session_start();

if (
    empty($_SESSION['user_id']) ||
    empty($_SESSION['user_email']) ||
    !isset($_SESSION['is_active']) ||
    empty($_SESSION['department'])
) {
    header('Location: ../index.html');
    exit;
}

$_sb_userId   = (int)($_SESSION['user_id']   ?? 0);
$_sb_userName = $_SESSION['name']            ?? 'User';
$_sb_userEmail= $_SESSION['user_email']      ?? '';
$_sb_userRole = $_SESSION['role']            ?? '';
$_sb_userDept = $_SESSION['department']      ?? '';
$_sb_avatar   = $_SESSION['avatar']          ?? null;

// Initials + colour for avatar fallback
function _sb_initials(string $n): string {
    $w = array_filter(explode(' ', trim($n)));
    return strtoupper(implode('', array_map(fn($x) => mb_substr($x, 0, 1), array_slice($w, 0, 2))));
}
function _sb_avatarBg(string $n): string {
    $c = ['#3b82f6','#8b5cf6','#10b981','#f59e0b','#ef4444','#06b6d4','#6366f1','#ec4899'];
    return $c[abs(crc32($n)) % count($c)];
}

$_sb_initials = _sb_initials($_sb_userName);
$_sb_avatarBg = _sb_avatarBg($_sb_userName);
$_sb_page     = basename($_SERVER['PHP_SELF']);

$_sb_allNav = [
    ['label' => 'Overview',         'icon' => 'fa-solid fa-house',          'href' => 'dashboard.php',       'roles' => ['all']],
    ['label' => 'Tasks',            'icon' => 'fa-solid fa-list-check',     'href' => 'TasksModule.php',     'roles' => ['all']],
    ['label' => 'Calendar',         'icon' => 'fa-solid fa-calendar-days',  'href' => 'CalendarModule.php',  'roles' => ['all']],
    ['label' => 'Meetings',         'icon' => 'fa-solid fa-video',          'href' => 'MeetingsModule.php',  'roles' => ['all']],
    ['label' => 'Messages',         'icon' => 'fa-solid fa-message',        'href' => 'ChatModule.php',      'roles' => ['all']],
    ['label' => 'Documents',        'icon' => 'fa-solid fa-folder-open',    'href' => 'DocumentsModule.php', 'roles' => ['all']],
    ['label' => 'Leave Management', 'icon' => 'fa-solid fa-calendar-xmark', 'href' => 'LeaveModule.php',     'roles' => ['all']],
    ['label' => 'HR Portal',        'icon' => 'fa-solid fa-users',          'href' => 'HR-Module.php',       'roles' => ['Admin','HR','HR Manager','HR Employee','Management']],
    ['label' => 'Admin Panel',      'icon' => 'fa-solid fa-shield-halved',  'href' => 'AdminPanel.php',      'roles' => ['Admin']],
];

$_sb_nav = array_filter($_sb_allNav, function($item) use ($_sb_userRole) {
    return in_array('all', $item['roles']) || in_array($_sb_userRole, $item['roles']);
});

// Avatar HTML helper
function _sb_avatarHtml(string $src = null, string $initials = '', string $bg = '#3b82f6'): string {
    $base = __DIR__ . '/';
    if ($src && file_exists($base . $src)) {
        return '<img src="' . htmlspecialchars($src) . '" alt="Avatar"
                     style="width:36px;height:36px;border-radius:50%;object-fit:cover;flex-shrink:0;">';
    }
    return '<div style="width:36px;height:36px;border-radius:50%;background:' . $bg . ';
                         color:#fff;display:flex;align-items:center;justify-content:center;
                         font-size:13px;font-weight:700;flex-shrink:0;">'
           . htmlspecialchars($initials) . '</div>';
}
?>

<?php /* ── Font Awesome (loaded once here for all pages) ─── */ ?>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
/* ── Sidebar shell ───────────────────────────────────────── */
:root {
    --sb-w:      256px;
    --sb-bg:     #0f172a;
    --sb-active: #2563eb;
    --sb-hover:  rgba(255,255,255,.08);
    --sb-border: rgba(255,255,255,.08);
    --sb-text:   rgba(255,255,255,.65);
    --sb-muted:  rgba(255,255,255,.35);
}

#_sb_sidebar {
    position: fixed;
    left: 0; top: 0;
    width: var(--sb-w);
    height: 100vh;
    background: var(--sb-bg);
    display: flex;
    flex-direction: column;
    z-index: 50;
    transform: translateX(-100%);
    transition: transform .24s cubic-bezier(.4,0,.2,1);
    overflow: hidden;
}

@media (min-width: 1024px) {
    #_sb_sidebar { transform: translateX(0); }
    #_sb_toggle  { display: none !important; }
    #_sb_overlay { display: none !important; }
}

#_sb_sidebar.open { transform: translateX(0); }

/* ── Hamburger button ───────────────────────────────────── */
#_sb_toggle {
    position: fixed;
    top: 12px; left: 12px;
    z-index: 60;
    width: 40px; height: 40px;
    border-radius: 10px;
    background: var(--sb-bg);
    border: none;
    cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    box-shadow: 0 2px 10px rgba(0,0,0,.3);
    transition: background .15s;
}
#_sb_toggle:hover { background: #1e293b; }
#_sb_toggle i { color: rgba(255,255,255,.85); font-size: 15px; }

/* ── Overlay ────────────────────────────────────────────── */
#_sb_overlay {
    display: none;
    position: fixed; inset: 0;
    background: rgba(0,0,0,.5);
    z-index: 45;
    backdrop-filter: blur(2px);
}
#_sb_overlay.open { display: block; }

/* ── Logo bar ───────────────────────────────────────────── */
._sb_logo {
    height: 60px;
    display: flex; align-items: center;
    padding: 0 16px;
    border-bottom: 1px solid var(--sb-border);
    gap: 11px;
    flex-shrink: 0;
}
._sb_logo img {
    width: 34px; height: 34px;
    border-radius: 8px;
    object-fit: cover;
    border: 1px solid rgba(255,255,255,.15);
    flex-shrink: 0;
}
._sb_logo-name {
    font-size: 14px;
    font-weight: 700;
    color: #fff;
    letter-spacing: .01em;
    line-height: 1.2;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
._sb_logo-sub {
    font-size: 10px;
    color: var(--sb-muted);
    font-weight: 400;
    display: block;
    letter-spacing: .03em;
    text-transform: uppercase;
}

/* ── Nav section label ──────────────────────────────────── */
._sb_section-label {
    padding: 16px 16px 6px;
    font-size: 10px;
    font-weight: 600;
    color: var(--sb-muted);
    letter-spacing: .08em;
    text-transform: uppercase;
}

/* ── Nav list ───────────────────────────────────────────── */
._sb_nav {
    flex: 1;
    padding: 8px 10px;
    overflow-y: auto;
    overflow-x: hidden;
    scrollbar-width: thin;
    scrollbar-color: rgba(255,255,255,.1) transparent;
}
._sb_nav::-webkit-scrollbar { width: 4px; }
._sb_nav::-webkit-scrollbar-thumb { background: rgba(255,255,255,.1); border-radius: 4px; }

/* ── Nav item ───────────────────────────────────────────── */
._sb_item {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 9px 12px;
    border-radius: 9px;
    margin-bottom: 2px;
    text-decoration: none;
    color: var(--sb-text);
    font-size: 13.5px;
    font-weight: 500;
    white-space: nowrap;
    overflow: hidden;
    transition: background .14s, color .14s;
    position: relative;
}
._sb_item:hover {
    background: var(--sb-hover);
    color: #fff;
}
._sb_item:hover ._sb_icon { color: #fff; }
._sb_item.active {
    background: var(--sb-active);
    color: #fff;
}
._sb_item.active ._sb_icon { color: #fff; }

/* ── Nav icon ───────────────────────────────────────────── */
._sb_icon {
    width: 18px;
    text-align: center;
    font-size: 14px;
    color: var(--sb-muted);
    flex-shrink: 0;
    transition: color .14s;
}

/* ── Label ──────────────────────────────────────────────── */
._sb_label {
    flex: 1;
    overflow: hidden;
    text-overflow: ellipsis;
}

/* ── Badge (notification count) ────────────────────────── */
._sb_badge {
    margin-left: auto;
    background: #ef4444;
    color: #fff;
    font-size: 10px;
    font-weight: 700;
    min-width: 18px;
    height: 18px;
    border-radius: 99px;
    display: flex; align-items: center; justify-content: center;
    padding: 0 5px;
    flex-shrink: 0;
}

/* ── Divider between nav groups ─────────────────────────── */
._sb_divider {
    height: 1px;
    background: var(--sb-border);
    margin: 8px 10px;
}

/* ── User footer ────────────────────────────────────────── */
._sb_footer {
    padding: 12px 14px 14px;
    border-top: 1px solid var(--sb-border);
    flex-shrink: 0;
}
._sb_user {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 10px;
    padding: 8px 10px;
    border-radius: 9px;
    background: rgba(255,255,255,.04);
}
._sb_user-info { overflow: hidden; flex: 1; }
._sb_user-name {
    font-size: 13px;
    font-weight: 600;
    color: #fff;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
._sb_user-meta {
    font-size: 11px;
    color: var(--sb-muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    margin-top: 1px;
}
._sb_logout {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 8px 12px;
    border-radius: 9px;
    text-decoration: none;
    color: var(--sb-text);
    font-size: 13px;
    font-weight: 500;
    transition: background .14s, color .14s;
}
._sb_logout:hover {
    background: rgba(239,68,68,.12);
    color: #f87171;
}
._sb_logout i { font-size: 13px; color: var(--sb-muted); transition: color .14s; }
._sb_logout:hover i { color: #f87171; }

/* ── Main content offset on large screens ───────────────── */
@media (min-width: 1024px) {
    ._sb_main { margin-left: var(--sb-w); }
}

/* ── Mobile: add top padding so content clears hamburger ── */
@media (max-width: 1023px) {
    ._sb_main { padding-top: 60px; }
}
</style>

<!-- Hamburger toggle -->
<button id="_sb_toggle" onclick="_sbToggle()" aria-label="Toggle navigation">
    <i class="fa-solid fa-bars"></i>
</button>

<!-- Overlay -->
<div id="_sb_overlay" onclick="_sbClose()"></div>

<!-- Sidebar -->
<aside id="_sb_sidebar">

    <!-- Logo -->
    <div class="_sb_logo">
        <img src="img/icon.png" alt="Logo" onerror="this.style.display='none'">
        <div>
            <span class="_sb_logo-name">Enterprise One</span>
            <small class="_sb_logo-sub">Corporate TMS</small>
        </div>
    </div>

    <!-- Nav -->
    <nav class="_sb_nav" role="navigation">
        <div class="_sb_section-label">Navigation</div>

        <?php
        $managementStarted = false;
        foreach ($_sb_nav as $item):
            $isActive = ($_sb_page === basename($item['href']));
            $isMgmt   = in_array(basename($item['href']), ['HR-Module.php', 'AdminPanel.php']);
            if ($isMgmt && !$managementStarted):
                $managementStarted = true;
        ?>
        <div class="_sb_divider"></div>
        <div class="_sb_section-label">Management</div>
        <?php endif; ?>

        <a href="<?= htmlspecialchars($item['href']) ?>"
           class="_sb_item <?= $isActive ? 'active' : '' ?>"
           <?= $isActive ? 'aria-current="page"' : '' ?>>
            <i class="<?= htmlspecialchars($item['icon']) ?> _sb_icon"></i>
            <span class="_sb_label"><?= htmlspecialchars($item['label']) ?></span>
            <?php if ($item['label'] === 'Admin Panel' && $isActive): ?>
                <span class="_sb_badge" style="background:#f59e0b;color:#1a1a2e;">GOD</span>
            <?php endif; ?>
        </a>

        <?php endforeach; ?>
    </nav>

    <!-- User + logout -->
    <div class="_sb_footer">
        <div class="_sb_user">
            <?= _sb_avatarHtml($_sb_avatar, $_sb_initials, $_sb_avatarBg) ?>
            <div class="_sb_user-info">
                <div class="_sb_user-name"><?= htmlspecialchars($_sb_userName) ?></div>
                <div class="_sb_user-meta"><?= htmlspecialchars($_sb_userRole) ?> · <?= htmlspecialchars($_sb_userDept) ?></div>
            </div>
        </div>
        <a href="../logout.php"
           onclick="return confirm('Sign out of Enterprise One?')"
           class="_sb_logout">
            <i class="fa-solid fa-right-from-bracket"></i>
            Sign out
        </a>
    </div>
</aside>

<script>
function _sbToggle() {
    var s = document.getElementById('_sb_sidebar');
    var o = document.getElementById('_sb_overlay');
    if (s.classList.contains('open')) {
        _sbClose();
    } else {
        s.classList.add('open');
        o.classList.add('open');
        document.body.style.overflow = 'hidden';
    }
}
function _sbClose() {
    var s = document.getElementById('_sb_sidebar');
    var o = document.getElementById('_sb_overlay');
    s.classList.remove('open');
    o.classList.remove('open');
    document.body.style.overflow = '';
}
// Close on nav click on mobile
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('#_sb_sidebar a._sb_item').forEach(function (a) {
        a.addEventListener('click', function () {
            if (window.innerWidth < 1024) _sbClose();
        });
    });
});
</script>
