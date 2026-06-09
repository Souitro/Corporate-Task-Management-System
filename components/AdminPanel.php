<?php
/**
 * AdminPanel.php
 * ─────────────────────────────────────────────────────────────
 * Full system administration — Admin only.
 * Sections: Users, Roles & Permissions, Departments,
 *           Module Access, System Settings, Audit Log
 *
 * Uses exact users table columns:
 *   id | name | email | password | role | department | avatar
 *   status | auth_code | auth_expiry | must_change_password | is_active
 */
session_start();

// ── Strict Admin-only guard ───────────────────────────────────
if (
    empty($_SESSION['user_id'])    ||
    empty($_SESSION['is_active']) ||
    ($_SESSION['role'] ?? '') !== 'Admin'
) {
    header('Location: ../index.html');
    exit;
}

include '../utils/db.php';   // $conn (MySQLi)

$adminId   = (int)$_SESSION['user_id'];
$adminDept = $_SESSION['department'] ?? 'Admin';
$adminAvg  = $_SESSION['avatar'] ?? null;
$userName = $_SESSION['name'] ?? 'SITS user';
$userEmail = $_SESSION['user_email'] ?? null;
$userRole = $_SESSION['role'] ?? null;

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// ── Flash messages ────────────────────────────────────────────
$flashOk  = '';
$flashErr = '';
if (!empty($_SESSION['flash_success'])) { $flashOk  = $_SESSION['flash_success']; unset($_SESSION['flash_success']); }
if (!empty($_SESSION['flash_error']))   { $flashErr = $_SESSION['flash_error'];   unset($_SESSION['flash_error']); }

// ══════════════════════════════════════════════════════════════
// DATA FETCHING
// ══════════════════════════════════════════════════════════════

// ── All users ─────────────────────────────────────────────────
$allUsers = $conn->query(
    "SELECT id, name, email, role, department, status, is_active, must_change_password
     FROM users
     ORDER BY is_active DESC, department, name"
)->fetch_all(MYSQLI_ASSOC);

$activeUsers   = array_filter($allUsers, fn($u) => $u['is_active']);
$inactiveUsers = array_filter($allUsers, fn($u) => !$u['is_active']);
$pendingLogin  = array_filter($allUsers, fn($u) => $u['must_change_password'] && $u['is_active']);

// ── Department stats ──────────────────────────────────────────
$deptStats = [];
foreach ($activeUsers as $u) {
    $d = $u['department'];
    if (!isset($deptStats[$d])) {
        $deptStats[$d] = ['count' => 0, 'roles' => []];
    }
    $deptStats[$d]['count']++;
    $deptStats[$d]['roles'][$u['role']] = ($deptStats[$d]['roles'][$u['role']] ?? 0) + 1;
}
ksort($deptStats);

// ── Role distribution ─────────────────────────────────────────
$roleCounts = [];
foreach ($activeUsers as $u) {
    $roleCounts[$u['role']] = ($roleCounts[$u['role']] ?? 0) + 1;
}

// ── Module permissions ────────────────────────────────────────
$permResult = $conn->query(
    "SELECT up.*, u.name AS user_name, u.email, u.role, u.department
     FROM user_permissions up
     JOIN users u ON u.id = up.user_id
     ORDER BY up.module, u.name"
);
$allPerms = $permResult->fetch_all(MYSQLI_ASSOC);

// ── Audit log (last 200 entries) ──────────────────────────────
$auditResult = $conn->query(
    "SELECT al.*, u.name AS actor_name, u.role AS actor_role
     FROM audit_log al
     LEFT JOIN users u ON u.id = al.user_id
     ORDER BY al.created_at DESC
     LIMIT 200"
);
$auditLog = $auditResult ? $auditResult->fetch_all(MYSQLI_ASSOC) : [];

// ── System settings ───────────────────────────────────────────
// Stored in a simple key-value table
$settingsRaw = [];
$stRes = $conn->query("SELECT setting_key, setting_value FROM system_settings");
if ($stRes) {
    foreach ($stRes->fetch_all(MYSQLI_ASSOC) as $row) {
        $settingsRaw[$row['setting_key']] = $row['setting_value'];
    }
}

// ── Login activity (last 7 days) ──────────────────────────────
$loginStats = [];
for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $loginStats[$date] = 0;
}
$loginRes = $conn->query(
    "SELECT DATE(created_at) AS day, COUNT(*) AS cnt
     FROM audit_log
     WHERE action = 'login' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
     GROUP BY day"
);
if ($loginRes) {
    foreach ($loginRes->fetch_all(MYSQLI_ASSOC) as $r) {
        $loginStats[$r['day']] = (int)$r['cnt'];
    }
}

// ── Helper functions ──────────────────────────────────────────
function initials(string $n): string {
    $w = array_filter(explode(' ', trim($n)));
    return strtoupper(implode('', array_map(fn($x) => mb_substr($x,0,1), array_slice($w,0,2))));
}
function timeAgo(string $dt): string {
    $d = time() - strtotime($dt);
    if ($d < 60)    return 'Just now';
    if ($d < 3600)  return floor($d/60)  . 'm ago';
    if ($d < 86400) return floor($d/3600) . 'h ago';
    return floor($d/86400) . 'd ago';
}
function avatarBg(string $n): string {
    $c = ['bg-blue-500','bg-indigo-500','bg-violet-500','bg-rose-500','bg-emerald-500','bg-amber-500','bg-cyan-500','bg-pink-500','bg-teal-500'];
    return $c[abs(crc32($n)) % count($c)];
}
function roleBadge(string $r): string {
    $map = [
        'Admin'                => 'bg-red-100 text-red-700 border-red-200',
        'HR Manager'           => 'bg-purple-100 text-purple-700 border-purple-200',
        'HR Employee'          => 'bg-purple-50 text-purple-600 border-purple-100',
        'IT Manager'           => 'bg-blue-100 text-blue-700 border-blue-200',
        'IT Employee'          => 'bg-blue-50 text-blue-600 border-blue-100',
        'Sales Manager'        => 'bg-green-100 text-green-700 border-green-200',
        'Sales Employee'       => 'bg-green-50 text-green-600 border-green-100',
        'Finance Manager'      => 'bg-yellow-100 text-yellow-700 border-yellow-200',
        'Finance Employee'     => 'bg-yellow-50 text-yellow-600 border-yellow-100',
        'Operations Manager'   => 'bg-orange-100 text-orange-700 border-orange-200',
        'Operations Employee'  => 'bg-orange-50 text-orange-600 border-orange-100',
    ];
    $cls = $map[$r] ?? 'bg-gray-100 text-gray-600 border-gray-200';
    return "<span class=\"inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border {$cls}\">" . htmlspecialchars($r) . "</span>";
}
function auditIcon(string $action): string {
    $map = [
        'add_employee'         => ['fa-user-plus',       'text-green-500',  'bg-green-50'],
        'deactivate_employee'  => ['fa-user-slash',      'text-red-500',    'bg-red-50'],
        'reset_otp'            => ['fa-key',             'text-yellow-500', 'bg-yellow-50'],
        'update_leave'         => ['fa-calendar-check',  'text-blue-500',   'bg-blue-50'],
        'submit_leave'         => ['fa-calendar-plus',   'text-blue-400',   'bg-blue-50'],
        'add_announcement'     => ['fa-bullhorn',        'text-purple-500', 'bg-purple-50'],
        'delete_announcement'  => ['fa-trash',           'text-red-400',    'bg-red-50'],
        'add_review'           => ['fa-star',            'text-amber-500',  'bg-amber-50'],
        'add_onboarding'       => ['fa-user-check',      'text-teal-500',   'bg-teal-50'],
        'add_payroll'          => ['fa-money-check',     'text-emerald-500','bg-emerald-50'],
        'grant_permission'     => ['fa-shield-halved',   'text-indigo-500', 'bg-indigo-50'],
        'login'                => ['fa-right-to-bracket','text-gray-500',   'bg-gray-50'],
        'csrf_fail'            => ['fa-triangle-exclamation','text-red-600','bg-red-100'],
        'edit_user'            => ['fa-pen',             'text-blue-500',   'bg-blue-50'],
        'change_role'          => ['fa-user-gear',       'text-violet-500', 'bg-violet-50'],
        'system_setting'       => ['fa-gear',            'text-gray-600',   'bg-gray-100'],
    ];
    [$icon, $color, $bg] = $map[$action] ?? ['fa-circle-dot', 'text-gray-400', 'bg-gray-50'];
    return "<div class=\"w-8 h-8 rounded-full {$bg} flex items-center justify-center flex-shrink-0\">
                <i class=\"fa-solid {$icon} text-xs {$color}\"></i>
            </div>";
}

$allRoles = [
    'Admin',
    'HR Manager','HR Employee',
    'IT Manager','IT Employee',
    'Sales Manager','Sales Employee',
    'Finance Manager','Finance Employee',
    'Operations Manager','Operations Employee',
];
$allModules = ['hr','tasks','calendar','meetings','chat','documents','reports','admin'];

$currentPage = basename($_SERVER['PHP_SELF']);
$navItems =  [
    ['label'=>'Overview',           'icon'=>'fa-solid fa-house',         'href'=>'dashboard.php'],
    ['label'=>'Tasks',              'icon'=>'fa-solid fa-list-check',    'href'=>'TasksModule.php'],
    ['label'=>'Calendar',           'icon'=>'fa-solid fa-calendar-days', 'href'=>'CalendarModule.php'],
    ['label'=>'Meetings',           'icon'=>'fa-solid fa-video',         'href'=>'MeetingsModule.php'],
    ['label'=>'Messages',           'icon'=>'fa-solid fa-message',       'href'=>'ChatModule.php'],
    ['label'=>'Documents',          'icon'=>'fa-solid fa-folder-open',   'href'=>'DocumentsModule.php'],
    ['label'=>'Leave Management',   "icon" => "fa-solid fa-calendar",    'href' => 'LeaveModule.php'],
    ['label'=>'HR Portal',          'icon'=>'fa-solid fa-users',         'href'=>'HR-Module.php'],
    ['label'=>'Admin Panel',        'icon'=>'fa-solid fa-shield-halved', 'href'=>'AdminPanel.php'],
];
$adminInitials = initials($userName);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel — Enterprise One</title>
    <link rel="icon" href="img/background.png" type="image/png">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.9/dist/chart.umd.min.js"></script>
    <style>
        :root {
            --primary: #0f172a;
            --accent:  #3b82f6;
            --danger:  #ef4444;
            --sidebar-w: 256px;
        }

        /* Sidebar */
        #sidebar { transition: transform .28s cubic-bezier(.4,0,.2,1); }
        @media (min-width:1024px) { #main-content { margin-left: var(--sidebar-w); } }
        #sidebar-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:30; }
        #sidebar-overlay.open { display:block; }

        /* Scrollbar */
        ::-webkit-scrollbar { width:5px; height:5px; }
        ::-webkit-scrollbar-thumb { background:#cbd5e1; border-radius:3px; }

        /* Tabs */
        .tab-btn {
            border-bottom: 2px solid transparent;
            transition: all .15s ease;
            white-space: nowrap;
        }
        .tab-btn.active { color:#0f172a; border-bottom-color:#3b82f6; font-weight:700; }
        .tab-panel { display:none; }
        .tab-panel.active { display:block; animation: fadeUp .2s ease; }

        @keyframes fadeUp {
            from { opacity:0; transform:translateY(8px); }
            to   { opacity:1; transform:translateY(0); }
        }

        /* Cards */
        .card {
            background:#fff; border-radius:14px;
            border:1px solid #f1f5f9;
            box-shadow:0 1px 4px rgba(0,0,0,.05);
        }
        .stat-card {
            background:#fff; border-radius:14px;
            border:1px solid #f1f5f9; padding:1.25rem 1.5rem;
            border-left: 4px solid transparent;
            transition: transform .15s, box-shadow .15s;
        }
        .stat-card:hover { transform:translateY(-2px); box-shadow:0 6px 20px rgba(0,0,0,.08); }

        /* Admin accent — red/orange for power */
        .admin-badge {
            background: linear-gradient(135deg,#ef4444,#f97316);
            color:#fff; padding:.2rem .75rem; border-radius:999px;
            font-size:.7rem; font-weight:700; letter-spacing:.05em;
            text-transform:uppercase;
        }

        /* Avatar */
        .av {
            display:inline-flex; align-items:center; justify-content:center;
            font-weight:700; color:#fff; border-radius:50%; flex-shrink:0;
        }

        /* Table */
        .dt { width:100%; border-collapse:collapse; }
        .dt th {
            background:#f8fafc; padding:.7rem 1rem; font-size:.71rem;
            font-weight:700; color:#64748b; text-transform:uppercase;
            letter-spacing:.06em; text-align:left; border-bottom:1px solid #f1f5f9;
        }
        .dt td {
            padding:.8rem 1rem; font-size:.875rem; color:#374151;
            border-bottom:1px solid #f8fafc; vertical-align:middle;
        }
        .dt tbody tr:hover td { background:#fafafa; }
        .dt tbody tr:last-child td { border-bottom:none; }

        /* Modal */
        .modal-overlay {
            display:none; position:fixed; inset:0;
            background:rgba(0,0,0,.5); z-index:200;
            align-items:center; justify-content:center;
            backdrop-filter:blur(4px);
        }
        .modal-overlay.open { display:flex; }
        .modal {
            background:#fff; border-radius:18px; padding:1.75rem;
            width:100%; max-width:520px; max-height:92vh; overflow-y:auto;
            box-shadow:0 24px 60px rgba(0,0,0,.25);
            animation:fadeUp .2s ease; margin:1rem;
        }
        .modal.wide  { max-width:680px; }
        .modal.xlwide { max-width:820px; }

        /* Form controls */
        .fl { display:block; font-size:.71rem; font-weight:700; color:#64748b;
              text-transform:uppercase; letter-spacing:.05em; margin-bottom:.35rem; }
        .fi {
            width:100%; border:1.5px solid #e2e8f0; border-radius:9px;
            padding:.65rem .9rem; font-size:.875rem; color:#111827;
            outline:none; transition:border-color .15s, box-shadow .15s; background:#fff;
        }
        .fi:focus { border-color:#3b82f6; box-shadow:0 0 0 3px rgba(59,130,246,.12); }
        select.fi {
            appearance:none; -webkit-appearance:none;
            background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
            background-repeat:no-repeat; background-position:right .9rem center; padding-right:2.5rem;
        }
        textarea.fi { resize:vertical; min-height:80px; }

        /* OTP box */
        .otp-box { background:#0f172a; border-radius:14px; padding:1.5rem; text-align:center; }
        .otp-code { font-size:2.6rem; font-weight:800; letter-spacing:14px; color:#3b82f6;
                    font-family:ui-monospace,monospace; display:block; }

        /* Permission matrix */
        .perm-check { width:18px; height:18px; border-radius:4px; cursor:pointer; accent-color:#3b82f6; }

        /* Progress bar */
        .pbar { height:6px; border-radius:3px; background:#e2e8f0; overflow:hidden; }
        .pfill { height:100%; border-radius:3px; transition:width .4s ease; }

        /* Status dot */
        .sdot { width:8px; height:8px; border-radius:50%; display:inline-block; flex-shrink:0; }

        /* Toast */
        #toast {
            position:fixed; bottom:1.5rem; right:1.5rem;
            background:#0f172a; color:#fff; padding:.8rem 1.25rem;
            border-radius:12px; font-size:.875rem; z-index:500;
            display:none; align-items:center; gap:.65rem;
            box-shadow:0 6px 24px rgba(0,0,0,.22); min-width:260px;
        }
        #toast.show { display:flex; animation:fadeUp .2s ease; }
        #toast.success { border-left:3px solid #10b981; }
        #toast.error   { border-left:3px solid #ef4444; }
        #toast.info    { border-left:3px solid #3b82f6; }
        #toast.warn    { border-left:3px solid #f59e0b; }

        /* Danger zone */
        .danger-zone { border:1.5px solid #fee2e2; border-radius:14px; padding:1.25rem; }
        .danger-zone h4 { color:#dc2626; }

        /* Settings switch */
        .switch { position:relative; display:inline-block; width:44px; height:24px; }
        .switch input { opacity:0; width:0; height:0; }
        .slider {
            position:absolute; inset:0; cursor:pointer;
            background:#cbd5e1; border-radius:24px; transition:.3s;
        }
        .slider:before {
            content:''; position:absolute; width:18px; height:18px;
            left:3px; bottom:3px; background:#fff; border-radius:50%; transition:.3s;
        }
        input:checked + .slider { background:#3b82f6; }
        input:checked + .slider:before { transform:translateX(20px); }

        /* Audit log timeline */
        .audit-line::before {
            content:''; position:absolute; left:15px; top:32px; bottom:-8px;
            width:1px; background:#f1f5f9;
        }
        .audit-line:last-child::before { display:none; }

        /* Search highlight */
        .hl { background:#fef08a; border-radius:2px; padding:0 2px; }

        /* Inline status badge */
        .sbadge { display:inline-flex; align-items:center; padding:.2rem .6rem;
                  border-radius:999px; font-size:.72rem; font-weight:600; border-width:1px; border-style:solid; }
    </style>
</head>
<?php include 'sidebar_component.php'; ?>
<body class="bg-slate-50 antialiased">

<div id="toast">
    <i class="fa-solid fa-circle-check" id="toast-icon"></i>
    <span id="toast-msg"></span>
</div>



<!-- ════════════════════════════════════════
     SIDEBAR
════════════════════════════════════════ -->


<!-- Mobile topbar -->


<!-- ════════════════════════════════════════
     MAIN
════════════════════════════════════════ -->
<main id="main-content" class="min-h-screen pt-14 lg:pt-0">
<div class="p-4 sm:p-6 lg:p-8 max-w-screen-xl mx-auto">

    <!-- Flash -->
    <?php if ($flashOk): ?>
    <div class="flex items-center gap-3 bg-green-50 border border-green-200 text-green-800 rounded-xl p-4 mb-5 text-sm">
        <i class="fa-solid fa-circle-check text-green-500 flex-shrink-0"></i>
        <span><?= htmlspecialchars($flashOk) ?></span>
        <button onclick="this.parentElement.remove()" class="ml-auto text-green-400 hover:text-green-600"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <?php endif; ?>
    <?php if ($flashErr): ?>
    <div class="flex items-center gap-3 bg-red-50 border border-red-200 text-red-800 rounded-xl p-4 mb-5 text-sm">
        <i class="fa-solid fa-circle-exclamation text-red-500 flex-shrink-0"></i>
        <span><?= htmlspecialchars($flashErr) ?></span>
        <button onclick="this.parentElement.remove()" class="ml-auto text-red-400 hover:text-red-600"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <?php endif; ?>

    <!-- Page header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-7">
        <div class="flex items-center gap-3">
            <div class="w-11 h-11 rounded-xl bg-gradient-to-br from-red-500 to-orange-500
                        flex items-center justify-center flex-shrink-0 shadow-lg shadow-red-200">
                <i class="fa-solid fa-shield-halved text-white text-lg"></i>
            </div>
            <div>
                <h1 class="text-2xl sm:text-3xl font-bold text-gray-900 leading-tight">Admin Panel</h1>
                <p class="text-gray-400 text-sm"><?= date('l, F j, Y') ?> · <strong class="text-gray-600"><?= count($activeUsers) ?></strong> active users · <strong class="text-gray-600"><?= count($deptStats) ?></strong> departments</p>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            <button onclick="openModal('modal-add-user')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl
                       text-sm font-semibold hover:bg-slate-800 transition-colors shadow-sm">
                <i class="fa-solid fa-user-plus text-xs"></i> Add User
            </button>
            <button onclick="openModal('modal-broadcast')"
                class="flex items-center gap-2 bg-white border border-gray-200 text-gray-700
                       px-4 py-2.5 rounded-xl text-sm font-semibold hover:bg-gray-50 transition-colors shadow-sm">
                <i class="fa-solid fa-satellite-dish text-xs text-red-500"></i> Broadcast
            </button>
        </div>
    </div>

    <!-- Stats row -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-7">
        <div class="stat-card border-l-blue-500">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1">Total Users</p>
                    <p class="text-3xl font-bold text-gray-900"><?= count($allUsers) ?></p>
                    <p class="text-xs text-gray-400 mt-1"><?= count($activeUsers) ?> active</p>
                </div>
                <div class="bg-blue-50 p-2.5 rounded-xl"><i class="fa-solid fa-users text-blue-500 text-lg"></i></div>
            </div>
        </div>
        <div class="stat-card border-l-yellow-400">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1">Pending First Login</p>
                    <p class="text-3xl font-bold text-gray-900"><?= count($pendingLogin) ?></p>
                    <p class="text-xs text-gray-400 mt-1">OTP not changed</p>
                </div>
                <div class="bg-yellow-50 p-2.5 rounded-xl"><i class="fa-solid fa-user-clock text-yellow-500 text-lg"></i></div>
            </div>
        </div>
        <div class="stat-card border-l-red-400">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1">Deactivated</p>
                    <p class="text-3xl font-bold text-gray-900"><?= count($inactiveUsers) ?></p>
                    <p class="text-xs text-gray-400 mt-1">locked accounts</p>
                </div>
                <div class="bg-red-50 p-2.5 rounded-xl"><i class="fa-solid fa-user-slash text-red-400 text-lg"></i></div>
            </div>
        </div>
        <div class="stat-card border-l-emerald-400">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1">Audit Events</p>
                    <p class="text-3xl font-bold text-gray-900"><?= count($auditLog) ?></p>
                    <p class="text-xs text-gray-400 mt-1">last 200 shown</p>
                </div>
                <div class="bg-emerald-50 p-2.5 rounded-xl"><i class="fa-solid fa-list-check text-emerald-500 text-lg"></i></div>
            </div>
        </div>
    </div>

    <!-- Tabs -->
    <div class="border-b border-gray-200 mb-6 overflow-x-auto">
        <div class="flex gap-0 min-w-max">
            <?php
            $tabs = [
                ['id'=>'users',       'label'=>'User Management',    'icon'=>'fa-solid fa-users',          'badge'=> count($pendingLogin)],
                ['id'=>'roles',       'label'=>'Roles',              'icon'=>'fa-solid fa-user-tag',       'badge'=>0],
                ['id'=>'permissions', 'label'=>'Module Access',      'icon'=>'fa-solid fa-lock-open',      'badge'=>0],
                ['id'=>'departments', 'label'=>'Departments',        'icon'=>'fa-solid fa-building',       'badge'=>0],
                ['id'=>'audit',       'label'=>'Audit Log',          'icon'=>'fa-solid fa-scroll',         'badge'=>0],
                ['id'=>'settings',    'label'=>'System Settings',    'icon'=>'fa-solid fa-gear',           'badge'=>0],
                ['id'=>'analytics',   'label'=>'Analytics',          'icon'=>'fa-solid fa-chart-bar',      'badge'=>0],
            ];
            foreach ($tabs as $i => $tab): ?>
            <button class="tab-btn flex items-center gap-2 px-5 py-3.5 text-sm text-gray-500 hover:text-gray-800 <?= $i===0?'active':'' ?>"
                    onclick="switchTab('<?= $tab['id'] ?>', this)">
                <i class="<?= $tab['icon'] ?> text-xs"></i>
                <?= $tab['label'] ?>
                <?php if ($tab['badge'] > 0): ?>
                <span class="bg-yellow-400 text-yellow-900 text-[10px] font-bold px-1.5 py-0.5 rounded-full"><?= $tab['badge'] ?></span>
                <?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ════════════════════════════════════════
         TAB: USER MANAGEMENT
    ════════════════════════════════════════ -->
    <div id="tab-users" class="tab-panel active">

        <!-- Search + filters -->
        <div class="flex flex-col sm:flex-row gap-3 mb-5">
            <div class="relative flex-1">
                <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                <input id="user-search" type="text" placeholder="Search name, email, role…"
                    oninput="filterUsers()"
                    class="w-full pl-9 pr-4 py-2.5 border border-gray-200 rounded-lg text-sm
                           focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
            </div>
            <select id="user-dept" onchange="filterUsers()"
                class="border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-600 focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                <option value="">All Departments</option>
                <?php foreach (array_keys($deptStats) as $d): ?>
                <option><?= htmlspecialchars($d) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="user-status" onchange="filterUsers()"
                class="border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-600 focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                <option value="">All Statuses</option>
                <option value="1">Active</option>
                <option value="0">Deactivated</option>
            </select>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="dt" id="users-table">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Department</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>First Login</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allUsers as $u):
                            $isActive = (bool)$u['is_active'];
                            $pending  = (bool)$u['must_change_password'];
                            $isMe     = ($u['id'] === $adminId);
                        ?>
                        <tr class="user-row"
                            data-name="<?= strtolower(htmlspecialchars($u['name'])) ?>"
                            data-email="<?= strtolower(htmlspecialchars($u['email'])) ?>"
                            data-role="<?= strtolower(htmlspecialchars($u['role'])) ?>"
                            data-dept="<?= htmlspecialchars($u['department']) ?>"
                            data-active="<?= $isActive ? '1' : '0' ?>">

                            <td>
                                <div class="flex items-center gap-2.5">
                                    <div class="av w-9 h-9 text-xs <?= $isActive ? avatarBg($u['name']) : 'bg-gray-300' ?>">
                                        <?= initials($u['name']) ?>
                                    </div>
                                    <div>
                                        <p class="font-semibold text-gray-900 text-sm <?= !$isActive ? 'line-through text-gray-400' : '' ?>">
                                            <?= htmlspecialchars($u['name']) ?>
                                            <?php if ($isMe): ?><span class="text-xs text-blue-500 font-normal ml-1">(you)</span><?php endif; ?>
                                        </p>
                                        <p class="text-xs text-gray-400"><?= htmlspecialchars($u['email']) ?></p>
                                    </div>
                                </div>
                            </td>
                            <td class="text-sm"><?= htmlspecialchars($u['department']) ?></td>
                            <td><?= roleBadge($u['role']) ?></td>
                            <td>
                                <?php if ($isActive): ?>
                                <span class="sbadge bg-green-50 text-green-700 border-green-200">
                                    <span class="sdot bg-green-400 mr-1.5"></span> Active
                                </span>
                                <?php else: ?>
                                <span class="sbadge bg-red-50 text-red-600 border-red-200">
                                    <span class="sdot bg-red-400 mr-1.5"></span> Deactivated
                                </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($pending && $isActive): ?>
                                <span class="sbadge bg-yellow-50 text-yellow-700 border-yellow-200">
                                    <i class="fa-solid fa-clock text-xs mr-1"></i> Pending
                                </span>
                                <?php elseif ($isActive): ?>
                                <span class="sbadge bg-gray-50 text-gray-500 border-gray-200">
                                    <i class="fa-solid fa-check text-xs mr-1"></i> Done
                                </span>
                                <?php else: ?>
                                <span class="text-gray-300 text-xs">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
                                <div class="flex items-center justify-end gap-1">
                                    <button onclick="openEditUser(<?= $u['id'] ?>, '<?= htmlspecialchars(addslashes($u['name'])) ?>', '<?= htmlspecialchars(addslashes($u['email'])) ?>', '<?= htmlspecialchars(addslashes($u['role'])) ?>', '<?= htmlspecialchars(addslashes($u['department'])) ?>')"
                                        class="p-1.5 rounded-lg hover:bg-blue-50 text-gray-400 hover:text-blue-600 transition-colors"
                                        title="Edit user">
                                        <i class="fa-solid fa-pen text-xs"></i>
                                    </button>
                                    <button onclick="openResetPin(<?= $u['id'] ?>, '<?= htmlspecialchars(addslashes($u['name'])) ?>')"
                                        class="p-1.5 rounded-lg hover:bg-yellow-50 text-gray-400 hover:text-yellow-600 transition-colors"
                                        title="Reset PIN">
                                        <i class="fa-solid fa-key text-xs"></i>
                                    </button>
                                    <button onclick="openGrantPerm(<?= $u['id'] ?>, '<?= htmlspecialchars(addslashes($u['name'])) ?>')"
                                        class="p-1.5 rounded-lg hover:bg-purple-50 text-gray-400 hover:text-purple-600 transition-colors"
                                        title="Module permissions">
                                        <i class="fa-solid fa-shield-halved text-xs"></i>
                                    </button>
                                    <?php if (!$isMe): ?>
                                    <?php if ($isActive): ?>
                                    <button onclick="toggleUser(<?= $u['id'] ?>, '<?= htmlspecialchars(addslashes($u['name'])) ?>', 0)"
                                        class="p-1.5 rounded-lg hover:bg-red-50 text-gray-400 hover:text-red-600 transition-colors"
                                        title="Deactivate">
                                        <i class="fa-solid fa-user-slash text-xs"></i>
                                    </button>
                                    <?php else: ?>
                                    <button onclick="toggleUser(<?= $u['id'] ?>, '<?= htmlspecialchars(addslashes($u['name'])) ?>', 1)"
                                        class="p-1.5 rounded-lg hover:bg-green-50 text-gray-400 hover:text-green-600 transition-colors"
                                        title="Reactivate">
                                        <i class="fa-solid fa-user-check text-xs"></i>
                                    </button>
                                    <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div id="users-empty" class="hidden text-center py-10 text-gray-400">
                <i class="fa-solid fa-magnifying-glass text-3xl mb-2 block text-gray-200"></i>
                No users match your search.
            </div>
        </div>
    </div>

    <!-- ════════════════════════════════════════
         TAB: ROLES
    ════════════════════════════════════════ -->
    <div id="tab-roles" class="tab-panel">
        <h2 class="font-bold text-gray-900 text-lg mb-5">Role Distribution</h2>

        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4 mb-6">
            <?php foreach ($roleCounts as $role => $count):
                $pct = count($activeUsers) ? round(($count / count($activeUsers)) * 100) : 0;
            ?>
            <div class="card p-5">
                <div class="flex items-start justify-between mb-3">
                    <div>
                        <?= roleBadge($role) ?>
                        <p class="text-xs text-gray-400 mt-1.5"><?= $count ?> user<?= $count !== 1 ? 's' : '' ?></p>
                    </div>
                    <span class="text-2xl font-bold text-gray-900"><?= $pct ?><span class="text-sm font-normal text-gray-400">%</span></span>
                </div>
                <div class="pbar"><div class="pfill bg-blue-500" style="width:<?= $pct ?>%"></div></div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Users grouped by role -->
        <?php foreach ($allRoles as $role):
            $roleUsers = array_filter($allUsers, fn($u) => $u['role'] === $role && $u['is_active']);
            if (empty($roleUsers)) continue;
        ?>
        <div class="card mb-4 overflow-hidden">
            <div class="flex items-center justify-between px-5 py-3.5 border-b border-gray-50">
                <?= roleBadge($role) ?>
                <span class="text-xs text-gray-400"><?= count($roleUsers) ?> user<?= count($roleUsers) !== 1 ? 's' : '' ?></span>
            </div>
            <div class="divide-y divide-gray-50">
                <?php foreach ($roleUsers as $ru): ?>
                <div class="flex items-center justify-between px-5 py-3">
                    <div class="flex items-center gap-2.5">
                        <div class="av w-8 h-8 text-xs <?= avatarBg($ru['name']) ?>"><?= initials($ru['name']) ?></div>
                        <div>
                            <p class="text-sm font-medium text-gray-900"><?= htmlspecialchars($ru['name']) ?></p>
                            <p class="text-xs text-gray-400"><?= htmlspecialchars($ru['email']) ?></p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="text-xs text-gray-400"><?= htmlspecialchars($ru['department']) ?></span>
                        <button onclick="openChangeRole(<?= $ru['id'] ?>, '<?= htmlspecialchars(addslashes($ru['name'])) ?>', '<?= htmlspecialchars(addslashes($ru['role'])) ?>')"
                            class="text-xs px-2.5 py-1 bg-slate-100 text-slate-600 rounded-lg hover:bg-slate-200 transition-colors font-medium">
                            Change Role
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- ════════════════════════════════════════
         TAB: MODULE ACCESS / PERMISSIONS
    ════════════════════════════════════════ -->
    <div id="tab-permissions" class="tab-panel">
        <div class="flex items-center justify-between mb-5 flex-wrap gap-3">
            <div>
                <h2 class="font-bold text-gray-900 text-lg">Module Access Control</h2>
                <p class="text-sm text-gray-400 mt-0.5">Grant non-standard module access to specific users</p>
            </div>
            <button onclick="openModal('modal-grant-perm')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl
                       text-sm font-semibold hover:bg-slate-800 transition-colors">
                <i class="fa-solid fa-plus text-xs"></i> Grant Access
            </button>
        </div>

        <!-- Default access info -->
        <div class="card p-5 mb-5 bg-blue-50 border-blue-200">
            <div class="flex items-start gap-3">
                <i class="fa-solid fa-circle-info text-blue-500 mt-0.5 flex-shrink-0"></i>
                <div class="text-sm text-blue-800">
                    <strong>Default role access:</strong>
                    HR module → Admin, HR Manager, HR Employee ·
                    Admin panel → Admin only ·
                    All other modules → All active users.
                    Use this table to grant <em>additional</em> access beyond defaults.
                </div>
            </div>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="dt">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Module</th>
                            <th>View</th>
                            <th>Create</th>
                            <th>Edit</th>
                            <th>Delete</th>
                            <th>Approve</th>
                            <th>Granted</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($allPerms)): ?>
                        <tr><td colspan="9" class="text-center py-10 text-gray-400">No custom permissions granted yet.</td></tr>
                        <?php else: foreach ($allPerms as $p): ?>
                        <tr>
                            <td>
                                <div class="flex items-center gap-2">
                                    <div class="av w-7 h-7 text-xs <?= avatarBg($p['user_name'] ?? 'U') ?>"><?= initials($p['user_name'] ?? 'U') ?></div>
                                    <div>
                                        <p class="text-sm font-medium text-gray-900"><?= htmlspecialchars($p['user_name'] ?? '') ?></p>
                                        <p class="text-xs text-gray-400"><?= htmlspecialchars($p['role'] ?? '') ?></p>
                                    </div>
                                </div>
                            </td>
                            <td><span class="font-mono text-xs bg-slate-100 px-2 py-0.5 rounded text-slate-700"><?= htmlspecialchars($p['module']) ?></span></td>
                            <?php foreach (['can_view','can_create','can_edit','can_delete','can_approve'] as $perm): ?>
                            <td>
                                <?php if ($p[$perm]): ?>
                                <i class="fa-solid fa-check-circle text-green-500"></i>
                                <?php else: ?>
                                <i class="fa-solid fa-times-circle text-gray-300"></i>
                                <?php endif; ?>
                            </td>
                            <?php endforeach; ?>
                            <td class="text-xs text-gray-400"><?= timeAgo($p['granted_at'] ?? 'now') ?></td>
                            <td class="text-right">
                                <button onclick="revokePermission(<?= $p['user_id'] ?>, '<?= addslashes($p['module']) ?>', '<?= htmlspecialchars(addslashes($p['user_name'] ?? '')) ?>')"
                                    class="p-1.5 rounded-lg hover:bg-red-50 text-gray-400 hover:text-red-500 transition-colors"
                                    title="Revoke">
                                    <i class="fa-solid fa-ban text-xs"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ════════════════════════════════════════
         TAB: DEPARTMENTS
    ════════════════════════════════════════ -->
    <div id="tab-departments" class="tab-panel">
        <div class="flex items-center justify-between mb-5 flex-wrap gap-3">
            <h2 class="font-bold text-gray-900 text-lg">Department Overview</h2>
            <button onclick="openModal('modal-add-dept')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl
                       text-sm font-semibold hover:bg-slate-800 transition-colors">
                <i class="fa-solid fa-plus text-xs"></i> Add Department
            </button>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($deptStats as $dept => $stat):
                $bg = avatarBg($dept);
            ?>
            <div class="card p-5">
                <div class="flex items-start justify-between mb-4">
                    <div class="flex items-center gap-3">
                        <div class="av w-10 h-10 text-sm <?= $bg ?>"><?= strtoupper(mb_substr($dept, 0, 2)) ?></div>
                        <div>
                            <p class="font-bold text-gray-900"><?= htmlspecialchars($dept) ?></p>
                            <p class="text-xs text-gray-400"><?= $stat['count'] ?> member<?= $stat['count'] !== 1 ? 's' : '' ?></p>
                        </div>
                    </div>
                </div>
                <div class="space-y-1.5">
                    <?php foreach ($stat['roles'] as $role => $cnt): ?>
                    <div class="flex items-center justify-between text-xs">
                        <span class="text-gray-500"><?= htmlspecialchars($role) ?></span>
                        <span class="font-semibold text-gray-700"><?= $cnt ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ════════════════════════════════════════
         TAB: AUDIT LOG
    ════════════════════════════════════════ -->
    <div id="tab-audit" class="tab-panel">
        <div class="flex items-center justify-between mb-5 flex-wrap gap-3">
            <h2 class="font-bold text-gray-900 text-lg">Audit Log</h2>
            <div class="flex items-center gap-2">
                <div class="relative">
                    <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                    <input type="text" id="audit-search" placeholder="Search events…"
                        oninput="filterAudit()"
                        class="pl-8 pr-3 py-2 border border-gray-200 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white w-48">
                </div>
                <select id="audit-action-filter" onchange="filterAudit()"
                    class="border border-gray-200 rounded-lg px-3 py-2 text-sm text-gray-600 focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                    <option value="">All Actions</option>
                    <?php
                    $uniqueActions = array_unique(array_column($auditLog, 'action'));
                    sort($uniqueActions);
                    foreach ($uniqueActions as $ua): ?>
                    <option><?= htmlspecialchars($ua) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto max-h-[600px] overflow-y-auto">
                <div class="p-4 space-y-1" id="audit-list">
                    <?php if (empty($auditLog)): ?>
                    <div class="text-center py-10 text-gray-400">
                        <i class="fa-solid fa-scroll text-4xl mb-3 block text-gray-200"></i>
                        <p>No audit events yet.</p>
                    </div>
                    <?php else: foreach ($auditLog as $log): ?>
                    <div class="audit-item relative flex items-start gap-3 py-2.5 px-2 rounded-lg hover:bg-gray-50 transition-colors"
                         data-action="<?= htmlspecialchars($log['action']) ?>"
                         data-text="<?= strtolower(htmlspecialchars($log['actor_name'] . ' ' . $log['action'] . ' ' . $log['details'])) ?>">
                        <?= auditIcon($log['action']) ?>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-baseline gap-2 flex-wrap">
                                <span class="font-semibold text-sm text-gray-900"><?= htmlspecialchars($log['actor_name'] ?? 'System') ?></span>
                                <span class="text-xs font-mono bg-gray-100 text-gray-600 px-1.5 py-0.5 rounded"><?= htmlspecialchars($log['action']) ?></span>
                                <?php if ($log['module']): ?>
                                <span class="text-xs text-gray-400">in <strong><?= htmlspecialchars($log['module']) ?></strong></span>
                                <?php endif; ?>
                            </div>
                            <?php if ($log['details']): ?>
                            <p class="text-xs text-gray-500 mt-0.5 truncate"><?= htmlspecialchars($log['details']) ?></p>
                            <?php endif; ?>
                        </div>
                        <span class="text-xs text-gray-400 flex-shrink-0"><?= timeAgo($log['created_at']) ?></span>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>
        </div>
        <div id="audit-empty" class="hidden text-center py-10 text-gray-400">
            <p>No matching audit events.</p>
        </div>
    </div>

    <!-- ════════════════════════════════════════
         TAB: SYSTEM SETTINGS
    ════════════════════════════════════════ -->
    <div id="tab-settings" class="tab-panel">
        <h2 class="font-bold text-gray-900 text-lg mb-5">System Settings</h2>

        <form method="POST" action="admin_actions.php" class="space-y-5">
            <input type="hidden" name="action" value="save_settings">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">

            <!-- General -->
            <div class="card p-6">
                <h3 class="font-semibold text-gray-900 mb-4 flex items-center gap-2">
                    <i class="fa-solid fa-sliders text-blue-500"></i> General
                </h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                    <div>
                        <label class="fl">Company Name</label>
                        <input type="text" name="company_name" class="fi"
                            value="<?= htmlspecialchars($settingsRaw['company_name'] ?? 'Enterprise One') ?>">
                    </div>
                    <div>
                        <label class="fl">Support Email</label>
                        <input type="email" name="support_email" class="fi"
                            value="<?= htmlspecialchars($settingsRaw['support_email'] ?? '') ?>" placeholder="support@company.com">
                    </div>
                    <div>
                        <label class="fl">Default Timezone</label>
                        <select name="timezone" class="fi">
                            <?php
                            $tzList = ['Africa/Johannesburg','UTC','Europe/London','America/New_York','America/Los_Angeles','Asia/Dubai','Asia/Singapore'];
                            foreach ($tzList as $tz): ?>
                            <option <?= ($settingsRaw['timezone'] ?? 'Africa/Johannesburg') === $tz ? 'selected' : '' ?>><?= $tz ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="fl">Date Format</label>
                        <select name="date_format" class="fi">
                            <?php foreach (['d M Y','Y-m-d','m/d/Y','d/m/Y'] as $fmt): ?>
                            <option <?= ($settingsRaw['date_format'] ?? 'd M Y') === $fmt ? 'selected' : '' ?>><?= $fmt ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Security -->
            <div class="card p-6">
                <h3 class="font-semibold text-gray-900 mb-4 flex items-center gap-2">
                    <i class="fa-solid fa-shield-halved text-red-500"></i> Security
                </h3>
                <div class="space-y-4">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm font-medium text-gray-900">Two-Factor Authentication</p>
                            <p class="text-xs text-gray-400 mt-0.5">Require 2FA email code for all logins</p>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="tfa_enabled" value="1"
                                <?= !empty($settingsRaw['tfa_enabled']) ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm font-medium text-gray-900">Force Password Change on First Login</p>
                            <p class="text-xs text-gray-400 mt-0.5">New users must change OTP before accessing the system</p>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="force_pw_change" value="1"
                                <?= ($settingsRaw['force_pw_change'] ?? '1') === '1' ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm font-medium text-gray-900">Self-Registration</p>
                            <p class="text-xs text-gray-400 mt-0.5">Allow users to register without an admin invite</p>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="self_register" value="1"
                                <?= !empty($settingsRaw['self_register']) ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                    <div class="grid grid-cols-2 gap-4 pt-2">
                        <div>
                            <label class="fl">Max Login Attempts</label>
                            <input type="number" name="max_login_attempts" class="fi" min="1" max="20"
                                value="<?= htmlspecialchars($settingsRaw['max_login_attempts'] ?? '5') ?>">
                        </div>
                        <div>
                            <label class="fl">Lockout Duration (minutes)</label>
                            <input type="number" name="lockout_minutes" class="fi" min="1" max="1440"
                                value="<?= htmlspecialchars($settingsRaw['lockout_minutes'] ?? '15') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Notifications -->
            <div class="card p-6">
                <h3 class="font-semibold text-gray-900 mb-4 flex items-center gap-2">
                    <i class="fa-solid fa-bell text-yellow-500"></i> Notifications
                </h3>
                <div class="space-y-3">
                    <?php
                    $notifSettings = [
                        ['key' => 'notif_leave',    'label' => 'Leave Request Notifications',    'desc' => 'Notify HR managers when a leave is submitted'],
                        ['key' => 'notif_task',     'label' => 'Task Assignment Notifications',  'desc' => 'Notify users when a task is assigned to them'],
                        ['key' => 'notif_meeting',  'label' => 'Meeting Notifications',          'desc' => 'Notify participants before scheduled meetings'],
                        ['key' => 'notif_system',   'label' => 'System Notifications',           'desc' => 'Send alerts for critical system events'],
                    ];
                    foreach ($notifSettings as $ns): ?>
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm font-medium text-gray-900"><?= $ns['label'] ?></p>
                            <p class="text-xs text-gray-400 mt-0.5"><?= $ns['desc'] ?></p>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="<?= $ns['key'] ?>" value="1"
                                <?= ($settingsRaw[$ns['key']] ?? '1') === '1' ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <button type="submit"
                    class="flex items-center gap-2 px-6 py-2.5 bg-[#0f172a] text-white rounded-xl
                           text-sm font-semibold hover:bg-slate-800 transition-colors">
                    <i class="fa-solid fa-floppy-disk"></i> Save Settings
                </button>
            </div>

            <!-- Danger zone -->
            <div class="danger-zone mt-6">
                <h4 class="font-bold text-base mb-1 flex items-center gap-2">
                    <i class="fa-solid fa-triangle-exclamation"></i> Danger Zone
                </h4>
                <p class="text-sm text-gray-500 mb-4">These actions are irreversible. Proceed with extreme caution.</p>
                <div class="space-y-3">
                    <div class="flex items-center justify-between p-3 bg-red-50 rounded-xl">
                        <div>
                            <p class="text-sm font-semibold text-gray-900">Clear Audit Log</p>
                            <p class="text-xs text-gray-400">Permanently delete all audit records</p>
                        </div>
                        <button type="button" onclick="clearAuditLog()"
                            class="px-3 py-1.5 bg-red-100 text-red-700 border border-red-200 rounded-lg text-xs font-bold hover:bg-red-200 transition-colors">
                            Clear Log
                        </button>
                    </div>
                    <div class="flex items-center justify-between p-3 bg-red-50 rounded-xl">
                        <div>
                            <p class="text-sm font-semibold text-gray-900">Reset All Permissions</p>
                            <p class="text-xs text-gray-400">Remove all custom module permissions</p>
                        </div>
                        <button type="button" onclick="resetAllPerms()"
                            class="px-3 py-1.5 bg-red-100 text-red-700 border border-red-200 rounded-lg text-xs font-bold hover:bg-red-200 transition-colors">
                            Reset
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <!-- ════════════════════════════════════════
         TAB: ANALYTICS
    ════════════════════════════════════════ -->
    <div id="tab-analytics" class="tab-panel">
        <h2 class="font-bold text-gray-900 text-lg mb-5">System Analytics</h2>
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
            <div class="card p-5">
                <h3 class="text-sm font-semibold text-gray-900 mb-4">User Logins — Last 7 Days</h3>
                <div class="relative h-56"><canvas id="loginChart"></canvas></div>
            </div>
            <div class="card p-5">
                <h3 class="text-sm font-semibold text-gray-900 mb-4">Users by Department</h3>
                <div class="relative h-56"><canvas id="deptChart"></canvas></div>
            </div>
            <div class="card p-5">
                <h3 class="text-sm font-semibold text-gray-900 mb-4">Role Distribution</h3>
                <div class="relative h-56"><canvas id="roleChart"></canvas></div>
            </div>
            <div class="card p-5">
                <h3 class="text-sm font-semibold text-gray-900 mb-4">Account Status</h3>
                <div class="relative h-56"><canvas id="statusChart"></canvas></div>
            </div>
        </div>
    </div>

</div><!-- /.max-w -->
</main>

<!-- ══════════════════════════════════════════════════════════
     MODALS
══════════════════════════════════════════════════════════ -->

<!-- ADD USER -->
<div class="modal-overlay" id="modal-add-user" onclick="closeModalOutside(event,'modal-add-user')">
<div class="modal wide" onclick="event.stopPropagation()">
    <div class="flex items-start justify-between mb-5">
        <div>
            <h3 class="text-lg font-bold text-gray-900">Add New User</h3>
            <p class="text-xs text-gray-400 mt-0.5">A 6-digit OTP will be stored as their login password</p>
        </div>
        <button onclick="closeModal('modal-add-user')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form id="form-add-user" method="POST" action="admin_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="add_user">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <div class="grid grid-cols-2 gap-4">
            <div><label class="fl">First Name *</label><input type="text" name="first_name" required class="fi" placeholder="John"></div>
            <div><label class="fl">Last Name *</label><input type="text" name="last_name" required class="fi" placeholder="Smith"></div>
        </div>
        <div><label class="fl">Work Email *</label><input type="email" name="email" required class="fi" placeholder="john.smith@company.com"></div>
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label class="fl">Department *</label>
                <select name="department" required class="fi">
                    <option value="">Select…</option>
                    <option>Admin</option><option>HR</option><option>IT</option>
                    <option>Sales</option><option>Finance</option><option>Operations</option><option>Management</option>
                </select>
            </div>
            <div>
                <label class="fl">Role *</label>
                <select name="role" required class="fi">
                    <option value="">Select…</option>
                    <?php foreach ($allRoles as $r): ?><option><?= htmlspecialchars($r) ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>
        <!-- OTP result area -->
        <div id="add-user-otp" class="hidden">
            <div class="otp-box">
                <p class="text-gray-400 text-xs mb-2 uppercase tracking-widest">One-Time PIN</p>
                <span class="otp-code" id="add-user-otp-val">——————</span>
                <p class="text-gray-500 text-xs mt-2">Share this PIN with the user. Valid for first login only.</p>
            </div>
            <div class="grid grid-cols-2 gap-2 mt-3">
                <button type="button" onclick="copyVal('add-user-otp-val')"
                    class="flex items-center justify-center gap-2 bg-blue-50 text-blue-700 border border-blue-200 py-2.5 rounded-xl text-sm font-semibold hover:bg-blue-100">
                    <i class="fa-regular fa-copy"></i> Copy PIN
                </button>
                <button type="button" onclick="closeModal('modal-add-user'); location.reload();"
                    class="flex items-center justify-center gap-2 bg-[#0f172a] text-white py-2.5 rounded-xl text-sm font-semibold hover:bg-slate-800">
                    <i class="fa-solid fa-check"></i> Done
                </button>
            </div>
        </div>
        <div id="add-user-actions" class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-add-user')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit" id="btn-add-user"
                class="flex items-center gap-2 px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800">
                <span id="btn-add-user-text">Create User</span>
                <i id="btn-add-user-spin" class="fa-solid fa-circle-notch fa-spin hidden"></i>
            </button>
        </div>
    </form>
</div>
</div>

<!-- EDIT USER -->
<div class="modal-overlay" id="modal-edit-user" onclick="closeModalOutside(event,'modal-edit-user')">
<div class="modal wide" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Edit User</h3>
        <button onclick="closeModal('modal-edit-user')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="admin_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="edit_user">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="user_id" id="edit-user-id">
        <div><label class="fl">Full Name *</label><input type="text" name="name" id="edit-user-name" required class="fi"></div>
        <div><label class="fl">Email *</label><input type="email" name="email" id="edit-user-email" required class="fi"></div>
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label class="fl">Department *</label>
                <select name="department" id="edit-user-dept" required class="fi">
                    <option>Admin</option><option>HR</option><option>IT</option>
                    <option>Sales</option><option>Finance</option><option>Operations</option><option>Management</option>
                </select>
            </div>
            <div>
                <label class="fl">Role *</label>
                <select name="role" id="edit-user-role" required class="fi">
                    <?php foreach ($allRoles as $r): ?><option><?= htmlspecialchars($r) ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-edit-user')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit" class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800">Save Changes</button>
        </div>
    </form>
</div>
</div>

<!-- RESET PIN -->
<div class="modal-overlay" id="modal-reset-pin" onclick="closeModalOutside(event,'modal-reset-pin')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-start justify-between mb-5">
        <div>
            <h3 class="text-lg font-bold text-gray-900">Reset User PIN</h3>
            <p class="text-xs text-gray-400 mt-0.5" id="reset-pin-name"></p>
        </div>
        <button onclick="closeModal('modal-reset-pin')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <p class="text-sm text-gray-600 mb-4">A new 6-digit OTP will be generated and stored as this user's password. They will be required to change it on next login.</p>
    <div id="reset-pin-result" class="hidden mb-4">
        <div class="otp-box">
            <p class="text-gray-400 text-xs mb-2 uppercase tracking-widest">New One-Time PIN</p>
            <span class="otp-code" id="reset-pin-val">——————</span>
            <p class="text-gray-500 text-xs mt-2">Share this with the user immediately.</p>
        </div>
        <button type="button" onclick="copyVal('reset-pin-val')" class="mt-3 w-full flex items-center justify-center gap-2 bg-blue-50 text-blue-700 border border-blue-200 py-2.5 rounded-xl text-sm font-semibold hover:bg-blue-100">
            <i class="fa-regular fa-copy"></i> Copy PIN
        </button>
    </div>
    <div id="reset-pin-actions" class="flex justify-end gap-2">
        <button type="button" onclick="closeModal('modal-reset-pin')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
        <button id="btn-reset-pin" onclick="confirmResetPin()"
            class="flex items-center gap-2 px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800">
            <span id="btn-reset-pin-text">Generate New PIN</span>
            <i id="btn-reset-pin-spin" class="fa-solid fa-circle-notch fa-spin hidden"></i>
        </button>
    </div>
</div>
</div>

<!-- CHANGE ROLE -->
<div class="modal-overlay" id="modal-change-role" onclick="closeModalOutside(event,'modal-change-role')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Change Role</h3>
        <button onclick="closeModal('modal-change-role')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <p class="text-sm text-gray-600 mb-4" id="change-role-desc"></p>
    <form method="POST" action="admin_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="change_role">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="user_id" id="change-role-uid">
        <div>
            <label class="fl">New Role *</label>
            <select name="role" id="change-role-sel" required class="fi">
                <?php foreach ($allRoles as $r): ?><option><?= htmlspecialchars($r) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-change-role')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit" class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800">Apply Role Change</button>
        </div>
    </form>
</div>
</div>

<!-- GRANT PERMISSION -->
<div class="modal-overlay" id="modal-grant-perm" onclick="closeModalOutside(event,'modal-grant-perm')">
<div class="modal wide" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <div>
            <h3 class="text-lg font-bold text-gray-900">Grant Module Permission</h3>
            <p class="text-xs text-gray-400 mt-0.5" id="grant-perm-subtitle"></p>
        </div>
        <button onclick="closeModal('modal-grant-perm')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="admin_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="grant_permission">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="user_id" id="grant-perm-uid">
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label class="fl">User *</label>
                <select name="user_id_sel" id="grant-perm-user-sel" required class="fi"
                        onchange="document.getElementById('grant-perm-uid').value=this.value">
                    <option value="">Select user…</option>
                    <?php foreach ($allUsers as $u): if (!$u['is_active']) continue; ?>
                    <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['name']) ?> (<?= htmlspecialchars($u['role']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="fl">Module *</label>
                <select name="module" required class="fi">
                    <?php foreach ($allModules as $m): ?><option><?= htmlspecialchars($m) ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>
        <div>
            <label class="fl mb-2">Permissions</label>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                <?php foreach (['can_view'=>'View','can_create'=>'Create','can_edit'=>'Edit','can_delete'=>'Delete','can_approve'=>'Approve'] as $k=>$label): ?>
                <label class="flex items-center gap-2.5 p-3 bg-gray-50 rounded-xl cursor-pointer hover:bg-blue-50 transition-colors">
                    <input type="checkbox" name="<?= $k ?>" value="1" class="perm-check" checked>
                    <span class="text-sm font-medium text-gray-700"><?= $label ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-grant-perm')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit" class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800">Grant Access</button>
        </div>
    </form>
</div>
</div>

<!-- ADD DEPARTMENT -->
<div class="modal-overlay" id="modal-add-dept" onclick="closeModalOutside(event,'modal-add-dept')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Add Department</h3>
        <button onclick="closeModal('modal-add-dept')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="admin_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="add_department">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <div><label class="fl">Department Name *</label><input type="text" name="name" required class="fi" placeholder="e.g. Marketing"></div>
        <div><label class="fl">Description</label><textarea name="description" class="fi" rows="2" placeholder="Optional description…"></textarea></div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-add-dept')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit" class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800">Add Department</button>
        </div>
    </form>
</div>
</div>

<!-- BROADCAST -->
<div class="modal-overlay" id="modal-broadcast" onclick="closeModalOutside(event,'modal-broadcast')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <div>
            <h3 class="text-lg font-bold text-gray-900">System Broadcast</h3>
            <p class="text-xs text-gray-400 mt-0.5">Send a notification to all active users</p>
        </div>
        <button onclick="closeModal('modal-broadcast')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="admin_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="broadcast">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <div><label class="fl">Title *</label><input type="text" name="title" required class="fi" placeholder="Important system update"></div>
        <div><label class="fl">Message *</label><textarea name="message" required class="fi" rows="4" placeholder="Write your message to all users…"></textarea></div>
        <div>
            <label class="fl">Target</label>
            <select name="target" class="fi">
                <option value="all">All Active Users</option>
                <?php foreach (array_keys($deptStats) as $d): ?>
                <option value="dept_<?= htmlspecialchars($d) ?>"><?= htmlspecialchars($d) ?> Department</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-broadcast')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit" class="flex items-center gap-2 px-5 py-2.5 bg-gradient-to-r from-red-500 to-orange-500 text-white rounded-xl text-sm font-semibold hover:opacity-90">
                <i class="fa-solid fa-satellite-dish text-xs"></i> Send Broadcast
            </button>
        </div>
    </form>
</div>
</div>

<!-- ═══════════════════════════════ SCRIPTS ═══════════════════════════════ -->
<script>
// ── Sidebar ────────────────────────────────────────────────────────────────
function openSidebar()  { document.getElementById('sidebar').classList.remove('-translate-x-full'); document.getElementById('sidebar-overlay').classList.add('open'); document.body.style.overflow='hidden'; }
function closeSidebar() { document.getElementById('sidebar').classList.add('-translate-x-full'); document.getElementById('sidebar-overlay').classList.remove('open'); document.body.style.overflow=''; }
document.addEventListener('keydown', e => { if (e.key==='Escape') { closeSidebar(); closeAllModals(); } });

// ── Tabs ───────────────────────────────────────────────────────────────────
function switchTab(id, btn) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-'+id).classList.add('active');
    btn.classList.add('active');
    // Render charts lazily
    if (id === 'analytics') renderCharts();
}

// ── Modals ─────────────────────────────────────────────────────────────────
function openModal(id)  { document.getElementById(id).classList.add('open'); document.body.style.overflow='hidden'; }
function closeModal(id) { document.getElementById(id).classList.remove('open'); document.body.style.overflow=''; }
function closeAllModals() { document.querySelectorAll('.modal-overlay').forEach(m=>m.classList.remove('open')); document.body.style.overflow=''; }
function closeModalOutside(e,id) { if(e.target.id===id) closeModal(id); }

// ── Toast ──────────────────────────────────────────────────────────────────
function showToast(msg, type='success') {
    const t=document.getElementById('toast'), ic=document.getElementById('toast-icon');
    document.getElementById('toast-msg').textContent=msg;
    ic.className = type==='success'?'fa-solid fa-circle-check':type==='error'?'fa-solid fa-circle-exclamation':type==='warn'?'fa-solid fa-triangle-exclamation':'fa-solid fa-circle-info';
    t.className=`show ${type}`;
    clearTimeout(t._t);
    t._t=setTimeout(()=>t.classList.remove('show'),3500);
}

// ── Add user (AJAX – shows OTP inline) ───────────────────────────────────
document.getElementById('form-add-user').addEventListener('submit', async function(e) {
    e.preventDefault();
    const btn=document.getElementById('btn-add-user');
    const txt=document.getElementById('btn-add-user-text');
    const spin=document.getElementById('btn-add-user-spin');
    btn.disabled=true; txt.textContent='Creating…'; spin.classList.remove('hidden');
    try {
        const fd=new FormData(this);
        const res=await fetch('admin_actions.php',{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd});
        const data=await res.json();
        if(data.success){
            document.getElementById('add-user-otp-val').textContent=data.otp;
            document.getElementById('add-user-otp').classList.remove('hidden');
            document.getElementById('add-user-actions').classList.add('hidden');
            this.querySelectorAll('input,select,textarea').forEach(f=>f.disabled=true);
            showToast('User created! Share the PIN.','success');
        } else {
            showToast(data.error||'Failed.','error');
            btn.disabled=false; txt.textContent='Create User'; spin.classList.add('hidden');
        }
    } catch { showToast('Server error.','error'); btn.disabled=false; txt.textContent='Create User'; spin.classList.add('hidden'); }
});

// ── Copy helper ────────────────────────────────────────────────────────────
function copyVal(elId) {
    const v=document.getElementById(elId).textContent.trim();
    navigator.clipboard.writeText(v).then(()=>showToast('Copied!','info'));
}

// ── Edit user ──────────────────────────────────────────────────────────────
function openEditUser(id, name, email, role, dept) {
    document.getElementById('edit-user-id').value    = id;
    document.getElementById('edit-user-name').value  = name;
    document.getElementById('edit-user-email').value = email;
    document.getElementById('edit-user-role').value  = role;
    document.getElementById('edit-user-dept').value  = dept;
    openModal('modal-edit-user');
}

// ── Reset PIN ──────────────────────────────────────────────────────────────
let _resetPinId=null;
function openResetPin(id,name){
    _resetPinId=id;
    document.getElementById('reset-pin-name').textContent='Resetting PIN for: '+name;
    document.getElementById('reset-pin-result').classList.add('hidden');
    document.getElementById('reset-pin-actions').classList.remove('hidden');
    document.getElementById('btn-reset-pin').disabled=false;
    document.getElementById('btn-reset-pin-text').textContent='Generate New PIN';
    document.getElementById('btn-reset-pin-spin').classList.add('hidden');
    openModal('modal-reset-pin');
}
async function confirmResetPin() {
    if(!_resetPinId) return;
    const btn=document.getElementById('btn-reset-pin');
    document.getElementById('btn-reset-pin-text').textContent='Generating…';
    document.getElementById('btn-reset-pin-spin').classList.remove('hidden');
    btn.disabled=true;
    try {
        const res=await fetch('admin_actions.php',{
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'reset_pin',user_id:_resetPinId,csrf_token:'<?= htmlspecialchars($csrf) ?>'})
        });
        const data=await res.json();
        if(data.success){
            document.getElementById('reset-pin-val').textContent=data.otp;
            document.getElementById('reset-pin-result').classList.remove('hidden');
            document.getElementById('reset-pin-actions').classList.add('hidden');
            showToast('New PIN generated!','success');
        } else { showToast(data.error||'Failed.','error'); btn.disabled=false; document.getElementById('btn-reset-pin-text').textContent='Generate New PIN'; document.getElementById('btn-reset-pin-spin').classList.add('hidden'); }
    } catch { showToast('Server error.','error'); btn.disabled=false; }
}

// ── Change role ────────────────────────────────────────────────────────────
function openChangeRole(id, name, currentRole) {
    document.getElementById('change-role-uid').value=id;
    document.getElementById('change-role-sel').value=currentRole;
    document.getElementById('change-role-desc').textContent=`Changing role for: ${name} (currently ${currentRole})`;
    openModal('modal-change-role');
}

// ── Toggle user active/inactive ────────────────────────────────────────────
async function toggleUser(id, name, activate) {
    const verb=activate?'reactivate':'deactivate';
    if(!confirm(`${activate?'Reactivate':'Deactivate'} account for ${name}?`)) return;
    try {
        const res=await fetch('admin_actions.php',{
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'toggle_user',user_id:id,activate,csrf_token:'<?= htmlspecialchars($csrf) ?>'})
        });
        const data=await res.json();
        data.success?(showToast(`User ${verb}d.`,activate?'success':'warn'),setTimeout(()=>location.reload(),900)):showToast(data.error||'Failed.','error');
    } catch { showToast('Server error.','error'); }
}

// ── Grant permission (from user row) ──────────────────────────────────────
function openGrantPerm(id, name) {
    document.getElementById('grant-perm-uid').value=id;
    document.getElementById('grant-perm-user-sel').value=id;
    document.getElementById('grant-perm-subtitle').textContent='Granting access for: '+name;
    openModal('modal-grant-perm');
}

// ── Revoke permission ─────────────────────────────────────────────────────
async function revokePermission(userId, module, name) {
    if(!confirm(`Revoke ${module} access for ${name}?`)) return;
    try {
        const res=await fetch('admin_actions.php',{
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'revoke_permission',user_id:userId,module,csrf_token:'<?= htmlspecialchars($csrf) ?>'})
        });
        const data=await res.json();
        data.success?(showToast('Permission revoked.','success'),setTimeout(()=>location.reload(),800)):showToast(data.error||'Failed.','error');
    } catch { showToast('Server error.','error'); }
}

// ── Danger zone actions ────────────────────────────────────────────────────
async function clearAuditLog() {
    if(!confirm('⚠️ Permanently delete ALL audit log entries?\n\nThis cannot be undone.')) return;
    if(!confirm('Are you absolutely sure?')) return;
    try {
        const res=await fetch('admin_actions.php',{
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'clear_audit_log',csrf_token:'<?= htmlspecialchars($csrf) ?>'})
        });
        const data=await res.json();
        data.success?(showToast('Audit log cleared.','warn'),setTimeout(()=>location.reload(),800)):showToast(data.error||'Failed.','error');
    } catch { showToast('Server error.','error'); }
}

async function resetAllPerms() {
    if(!confirm('⚠️ Remove ALL custom module permissions?\n\nThis cannot be undone.')) return;
    try {
        const res=await fetch('admin_actions.php',{
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'reset_all_permissions',csrf_token:'<?= htmlspecialchars($csrf) ?>'})
        });
        const data=await res.json();
        data.success?(showToast('All permissions reset.','warn'),setTimeout(()=>location.reload(),800)):showToast(data.error||'Failed.','error');
    } catch { showToast('Server error.','error'); }
}

// ── User table filter ─────────────────────────────────────────────────────
function filterUsers() {
    const q      = document.getElementById('user-search').value.toLowerCase();
    const dept   = document.getElementById('user-dept').value;
    const status = document.getElementById('user-status').value;
    const rows   = document.querySelectorAll('.user-row');
    let visible  = 0;
    rows.forEach(r => {
        const show =
            (!q      || r.dataset.name.includes(q)  || r.dataset.email.includes(q) || r.dataset.role.includes(q)) &&
            (!dept   || r.dataset.dept   === dept) &&
            (!status || r.dataset.active === status);
        r.style.display = show ? '' : 'none';
        if(show) visible++;
    });
    document.getElementById('users-empty').classList.toggle('hidden', visible > 0);
}

// ── Audit log filter ──────────────────────────────────────────────────────
function filterAudit() {
    const q      = document.getElementById('audit-search').value.toLowerCase();
    const action = document.getElementById('audit-action-filter').value;
    const items  = document.querySelectorAll('.audit-item');
    let visible  = 0;
    items.forEach(i => {
        const show =
            (!q      || i.dataset.text.includes(q)) &&
            (!action || i.dataset.action === action);
        i.style.display = show ? '' : 'none';
        if(show) visible++;
    });
    document.getElementById('audit-empty').classList.toggle('hidden', visible > 0);
}

// ── Charts (lazy-rendered when analytics tab opens) ───────────────────────
let chartsRendered = false;
function renderCharts() {
    if (chartsRendered) return;
    chartsRendered = true;
    const palette = ['#3b82f6','#6366f1','#8b5cf6','#ec4899','#f59e0b','#10b981','#06b6d4','#f97316','#a3e635'];

    // Login chart
    const lc = document.getElementById('loginChart');
    if (lc) new Chart(lc.getContext('2d'), {
        type:'line',
        data:{
            labels: <?= json_encode(array_keys($loginStats)) ?>,
            datasets:[{label:'Logins', data: <?= json_encode(array_values($loginStats)) ?>,
                borderColor:'#3b82f6', backgroundColor:'rgba(59,130,246,.08)',
                borderWidth:2, pointRadius:4, pointBackgroundColor:'#3b82f6',
                fill:true, tension:.3}]
        },
        options:{responsive:true,maintainAspectRatio:false,
            plugins:{legend:{display:false}},
            scales:{x:{grid:{display:false},border:{display:false},ticks:{font:{size:11},color:'#94a3b8'}},
                    y:{grid:{color:'#f1f5f9'},border:{display:false},ticks:{font:{size:11},color:'#94a3b8',stepSize:1},beginAtZero:true}}}
    });

    // Department chart
    const dc = document.getElementById('deptChart');
    if (dc) new Chart(dc.getContext('2d'), {
        type:'doughnut',
        data:{labels:<?= json_encode(array_keys($deptStats)) ?>,
              datasets:[{data:<?= json_encode(array_map(fn($d)=>$d['count'], $deptStats)) ?>,
                backgroundColor:palette,borderWidth:3,borderColor:'#fff'}]},
        options:{responsive:true,maintainAspectRatio:false,
            plugins:{legend:{position:'right',labels:{font:{size:11},boxWidth:12,padding:14}}}}
    });

    // Role chart
    const rc = document.getElementById('roleChart');
    if (rc) new Chart(rc.getContext('2d'), {
        type:'bar',
        data:{labels:<?= json_encode(array_keys($roleCounts)) ?>,
              datasets:[{label:'Users',data:<?= json_encode(array_values($roleCounts)) ?>,
                backgroundColor:palette,borderRadius:6,borderSkipped:false}]},
        options:{responsive:true,maintainAspectRatio:false,
            plugins:{legend:{display:false}},
            scales:{x:{grid:{display:false},border:{display:false},ticks:{font:{size:10},color:'#94a3b8'}},
                    y:{grid:{color:'#f1f5f9'},border:{display:false},ticks:{font:{size:11},color:'#94a3b8',stepSize:1},beginAtZero:true}}}
    });

    // Status chart
    const sc = document.getElementById('statusChart');
    if (sc) new Chart(sc.getContext('2d'), {
        type:'doughnut',
        data:{labels:['Active','Deactivated','Pending Login'],
              datasets:[{data:[<?= count($activeUsers) - count($pendingLogin) ?>,<?= count($inactiveUsers) ?>,<?= count($pendingLogin) ?>],
                backgroundColor:['#10b981','#ef4444','#f59e0b'],borderWidth:3,borderColor:'#fff'}]},
        options:{responsive:true,maintainAspectRatio:false,
            plugins:{legend:{position:'right',labels:{font:{size:11},boxWidth:12,padding:14}}}}
    });
}
</script>

</body>
</html>