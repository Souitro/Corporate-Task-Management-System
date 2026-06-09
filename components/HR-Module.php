<?php
/**
 * HR-Module.php
 * ─────────────────────────────────────────────────────────────
 * Uses exact users table columns:
 *   id | name | email | password | role | department | avatar
 *   status | auth_code | auth_expiry | must_change_password | is_active
 *
 * Adding an employee:
 *  1. HR fills the form → hr_actions.php generates a 6-digit OTP
 *  2. OTP is stored hashed in users.password  (must_change_password = 1)
 *  3. Plain OTP is shown to HR to share with the employee
 *  4. Employee logs in with email + OTP → redirected to change_password.php
 */
session_start();

// ── Auth guard ────────────────────────────────────────────────
if (empty($_SESSION['user_id']) || empty($_SESSION['is_active'])) {
    header("Location: ../index.html");
    exit;
}

include '../utils/db.php';  // provides $conn (MySQLi)

$userId   = (int)$_SESSION['user_id'];
$userRole = $_SESSION['role']       ?? 'Employee';
$userDept = $_SESSION['department'] ?? '';
$userName = $_SESSION['name']       ?? ($_SESSION['user_email'] ?? 'User');
$userAvg  = $_SESSION['avatar']     ?? null;

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

// ── Permission check ──────────────────────────────────────────
$allowedRoles   = ['Admin', 'HR Manager', 'HR Employee'];
$canManage      = in_array($userRole, ['Admin', 'HR Manager']);
$hasRoleAccess  = in_array($userRole, $allowedRoles);

$hasCustomAccess = false;
if (!$hasRoleAccess) {
    $ps = $conn->prepare(
        "SELECT 1 FROM user_permissions
         WHERE user_id = ? AND module = 'hr' AND can_view = 1
         LIMIT 1"
    );
    $ps->bind_param("i", $userId);
    $ps->execute();
    $hasCustomAccess = (bool)$ps->get_result()->fetch_row();
}

if (!$hasRoleAccess && !$hasCustomAccess) {
    header("Location: dashboard.php?error=access_denied");
    exit;
}

// ── Flash messages (set by hr_actions.php via redirect) ───────
$flashSuccess = '';
$flashError   = '';
if (!empty($_SESSION['flash_success'])) {
    $flashSuccess = $_SESSION['flash_success'];
    unset($_SESSION['flash_success']);
}
if (!empty($_SESSION['flash_error'])) {
    $flashError = $_SESSION['flash_error'];
    unset($_SESSION['flash_error']);
}

// ── Fetch employees (uses column: name) ───────────────────────
$empResult = $conn->query(
    "SELECT id, name, email, role, department, avatar, status, is_active
     FROM users
     WHERE is_active = 1
     ORDER BY department, name"
);
$allEmployees = $empResult->fetch_all(MYSQLI_ASSOC);

$deptCounts = [];
foreach ($allEmployees as $e) {
    $dept = $e['department'];
    $deptCounts[$dept] = ($deptCounts[$dept] ?? 0) + 1;
}

// ── Leave requests ────────────────────────────────────────────
if ($canManage) {
    $leaveSql = "SELECT lr.*, u.name AS full_name, u.department, u.avatar
                 FROM leave_requests lr
                 JOIN users u ON u.id = lr.user_id
                 ORDER BY lr.created_at DESC
                 LIMIT 100";
    $leaveResult = $conn->query($leaveSql);
} else {
    $leaveStmt = $conn->prepare(
        "SELECT lr.*, u.name AS full_name, u.department, u.avatar
         FROM leave_requests lr
         JOIN users u ON u.id = lr.user_id
         WHERE lr.user_id = ?
         ORDER BY lr.created_at DESC
         LIMIT 30"
    );
    $leaveStmt->bind_param("i", $userId);
    $leaveStmt->execute();
    $leaveResult = $leaveStmt->get_result();
}
$leaveRequests  = $leaveResult->fetch_all(MYSQLI_ASSOC);
$pendingLeaves  = count(array_filter($leaveRequests, fn($l) => $l['status'] === 'Pending'));
$approvedLeaves = count(array_filter($leaveRequests, fn($l) => $l['status'] === 'Approved'));
$onLeaveToday   = count(array_filter($leaveRequests, fn($l) =>
    $l['status'] === 'Approved' &&
    date('Y-m-d') >= $l['start_date'] &&
    date('Y-m-d') <= $l['end_date']
));

// ── Announcements ─────────────────────────────────────────────
$annResult = $conn->query(
    "SELECT a.*, u.name AS author_name
     FROM announcements a
     JOIN users u ON u.id = a.created_by
     ORDER BY a.is_pinned DESC, a.created_at DESC
     LIMIT 30"
);
$announcements = $annResult->fetch_all(MYSQLI_ASSOC);

// ── Performance reviews ───────────────────────────────────────
if ($canManage) {
    $perfResult = $conn->query(
        "SELECT pr.*, u.name AS employee_name, u.department,
                r.name AS reviewer_name
         FROM performance_reviews pr
         JOIN users u ON u.id = pr.user_id
         JOIN users r ON r.id = pr.reviewer_id
         ORDER BY pr.created_at DESC
         LIMIT 50"
    );
} else {
    $perfStmt = $conn->prepare(
        "SELECT pr.*, u.name AS employee_name, u.department,
                r.name AS reviewer_name
         FROM performance_reviews pr
         JOIN users u ON u.id = pr.user_id
         JOIN users r ON r.id = pr.reviewer_id
         WHERE pr.user_id = ?
         ORDER BY pr.created_at DESC
         LIMIT 20"
    );
    $perfStmt->bind_param("i", $userId);
    $perfStmt->execute();
    $perfResult = $perfStmt->get_result();
}
$perfReviews = $perfResult->fetch_all(MYSQLI_ASSOC);

// ── Onboarding ────────────────────────────────────────────────
$obResult = $conn->query(
    "SELECT oc.*, u.name AS employee_name, u.department
     FROM onboarding_checklists oc
     JOIN users u ON u.id = oc.user_id
     ORDER BY oc.created_at DESC
     LIMIT 30"
);
$onboardingList = $obResult->fetch_all(MYSQLI_ASSOC);

// ── Payroll (managers only) ───────────────────────────────────
$payrollData = [];
if ($canManage) {
    $payResult = $conn->query(
        "SELECT p.*, u.name AS full_name, u.department
         FROM payroll p
         JOIN users u ON u.id = p.user_id
         ORDER BY p.pay_period DESC, u.name ASC
         LIMIT 100"
    );
    $payrollData = $payResult->fetch_all(MYSQLI_ASSOC);
}

// ── Users with must_change_password (pending first login) ─────
$pendingFirstLogin = [];
if ($canManage) {
    $pflResult = $conn->query(
        "SELECT id, name, email, role, department, is_active
         FROM users
         WHERE must_change_password = 1 AND is_active = 1
         ORDER BY name"
    );
    $pendingFirstLogin = $pflResult->fetch_all(MYSQLI_ASSOC);
}

// ── Helper functions ──────────────────────────────────────────
function initials(string $name): string {
    $words = array_filter(explode(' ', trim($name)));
    if (empty($words)) return 'U';
    return strtoupper(
        implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice($words, 0, 2)))
    );
}

function timeAgo(string $dt): string {
    $diff = time() - strtotime($dt);
    if ($diff < 60)    return 'Just now';
    if ($diff < 3600)  return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    return floor($diff / 86400) . 'd ago';
}

function statusBadge(string $status): string {
    $map = [
        'Pending'   => 'bg-yellow-100 text-yellow-700 border-yellow-200',
        'Approved'  => 'bg-green-100 text-green-700 border-green-200',
        'Rejected'  => 'bg-red-100 text-red-600 border-red-200',
        'Cancelled' => 'bg-gray-100 text-gray-500 border-gray-200',
        'Paid'      => 'bg-green-100 text-green-700 border-green-200',
        'Failed'    => 'bg-red-100 text-red-600 border-red-200',
        'Online'    => 'bg-green-100 text-green-700 border-green-200',
        'Offline'   => 'bg-gray-100 text-gray-500 border-gray-200',
        'Away'      => 'bg-yellow-100 text-yellow-700 border-yellow-200',
        'Busy'      => 'bg-red-100 text-red-600 border-red-200',
        'Completed' => 'bg-blue-100 text-blue-700 border-blue-200',
    ];
    $cls = $map[$status] ?? 'bg-gray-100 text-gray-500 border-gray-200';
    return "<span class=\"inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border {$cls}\">"
         . htmlspecialchars($status) . "</span>";
}

function avatarBg(string $name): string {
    $colors = [
        'bg-blue-500','bg-indigo-500','bg-violet-500','bg-rose-500',
        'bg-emerald-500','bg-amber-500','bg-cyan-500','bg-pink-500'
    ];
    return $colors[abs(crc32($name)) % count($colors)];
}

// ── Nav items ─────────────────────────────────────────────────
$currentPage = basename($_SERVER['PHP_SELF']);
$navItems = [
    ['label' => 'Overview',         'icon' => 'fa-solid fa-house',         'href' => 'dashboard.php',       'roles' => ['all']],
    ['label' => 'Tasks',            'icon' => 'fa-solid fa-list-check',    'href' => 'TasksModule.php',     'roles' => ['all']],
    ['label' => 'Calendar',         'icon' => 'fa-solid fa-calendar-days', 'href' => 'CalendarModule.php',  'roles' => ['all']],
    ['label' => 'Meetings',         'icon' => 'fa-solid fa-video',         'href' => 'MeetingsModule.php',  'roles' => ['all']],
    ['label' => 'Messages',         'icon' => 'fa-solid fa-message',       'href' => 'ChatModule.php',      'roles' => ['all']],
    ['label' => 'Documents',        'icon' => 'fa-solid fa-folder-open',   'href' => 'DocumentsModule.php', 'roles' => ['all']],
    ['label' => 'Leave Management', 'icon'=>'fa-solid fa-calendar-xmark',  'href'=>'LeaveModule.php',       'roles' => ['all']],
    ['label' => 'HR Portal',        'icon' => 'fa-solid fa-users',         'href' => 'HR-Module.php',       'roles' => ['Admin','HR Manager','HR Employee']],
    ['label' => 'Admin Panel',      'icon' => 'fa-solid fa-shield-halved', 'href' => 'AdminPanel.php',      'roles' => ['Admin']],
];
$filteredNav = array_filter($navItems, fn($item) =>
    in_array('all', $item['roles']) || in_array($userRole, $item['roles'])
);
$userInitials = initials($userName);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HR Portal — Enterprise One</title>
    <link rel="icon" href="img/icon.png" type="image/png">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.9/dist/chart.umd.min.js"></script>
    <style>
        :root { --primary: #0f172a; --accent: #3b82f6; --sidebar-w: 256px; }

        /* Sidebar */
        #sidebar { transition: transform .28s ease; }
        @media (min-width: 1024px) { #main-content { margin-left: var(--sidebar-w); } }
        #sidebar-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:30; }
        #sidebar-overlay.open { display:block; }

        /* Scrollbar */
        ::-webkit-scrollbar { width:5px; height:5px; }
        ::-webkit-scrollbar-thumb { background:#cbd5e1; border-radius:3px; }

        /* Tabs */
        .tab-btn { border-bottom: 2px solid transparent; transition: all .15s ease; white-space:nowrap; }
        .tab-btn.active { color: #0f172a; border-bottom-color: #3b82f6; font-weight: 700; }
        .tab-panel { display:none; }
        .tab-panel.active { display:block; animation: fadeUp .2s ease; }

        @keyframes fadeUp {
            from { opacity:0; transform:translateY(6px); }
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
            border:1px solid #f1f5f9;
            padding:1.25rem 1.5rem;
            border-top: 3px solid transparent;
            transition: transform .15s, box-shadow .15s;
        }
        .stat-card:hover { transform:translateY(-2px); box-shadow:0 6px 20px rgba(0,0,0,.08); }
        .stat-card.blue   { border-top-color: #3b82f6; }
        .stat-card.yellow { border-top-color: #f59e0b; }
        .stat-card.orange { border-top-color: #f97316; }
        .stat-card.purple { border-top-color: #8b5cf6; }

        /* Employee cards */
        .emp-card {
            background:#fff; border-radius:14px;
            border:1px solid #f1f5f9; padding:1.1rem;
            transition: all .15s ease;
        }
        .emp-card:hover {
            border-color:#bfdbfe;
            box-shadow:0 4px 20px rgba(59,130,246,.1);
            transform:translateY(-2px);
        }

        /* Avatar */
        .av {
            display:inline-flex; align-items:center; justify-content:center;
            font-weight:700; color:#fff; border-radius:50%; flex-shrink:0;
        }

        /* Status dot */
        .sdot { width:10px; height:10px; border-radius:50%; border:2px solid #fff; }

        /* Table */
        .dt { width:100%; border-collapse:collapse; }
        .dt th {
            background:#f8fafc; padding:.7rem 1rem;
            font-size:.72rem; font-weight:700; color:#64748b;
            text-transform:uppercase; letter-spacing:.06em;
            text-align:left; border-bottom:1px solid #f1f5f9;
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
            background:rgba(0,0,0,.45); z-index:200;
            align-items:center; justify-content:center;
            backdrop-filter:blur(4px);
        }
        .modal-overlay.open { display:flex; }
        .modal {
            background:#fff; border-radius:18px;
            padding:1.75rem; width:100%; max-width:520px;
            max-height:92vh; overflow-y:auto;
            box-shadow:0 24px 60px rgba(0,0,0,.22);
            animation:fadeUp .2s ease;
            margin:1rem;
        }
        .modal.wide { max-width:640px; }

        /* Form controls */
        .fl { display:block; font-size:.72rem; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:.05em; margin-bottom:.35rem; }
        .fi {
            width:100%; border:1.5px solid #e2e8f0; border-radius:9px;
            padding:.65rem .9rem; font-size:.875rem; color:#111827;
            outline:none; transition:border-color .15s, box-shadow .15s;
            background:#fff;
        }
        .fi:focus { border-color:#3b82f6; box-shadow:0 0 0 3px rgba(59,130,246,.12); }
        select.fi {
            appearance:none; -webkit-appearance:none;
            background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
            background-repeat:no-repeat; background-position:right .9rem center; padding-right:2.5rem;
        }
        textarea.fi { resize:vertical; min-height:88px; }

        /* OTP display */
        .otp-box {
            background:#0f172a; color:#fff; border-radius:14px;
            padding:1.5rem; text-align:center; margin:1rem 0;
        }
        .otp-code {
            font-size:2.6rem; font-weight:800;
            letter-spacing:14px; color:#3b82f6;
            font-family:ui-monospace,monospace; display:block;
        }

        /* Progress bar */
        .pbar { height:6px; border-radius:3px; background:#e2e8f0; overflow:hidden; }
        .pfill { height:100%; border-radius:3px; transition:width .4s ease; }

        /* Toast */
        #toast {
            position:fixed; bottom:1.5rem; right:1.5rem;
            background:#0f172a; color:#fff;
            padding:.8rem 1.25rem; border-radius:12px; font-size:.875rem;
            z-index:500; display:none; align-items:center; gap:.65rem;
            box-shadow:0 6px 24px rgba(0,0,0,.22); min-width:240px;
        }
        #toast.show { display:flex; animation:fadeUp .2s ease; }
        #toast.success { border-left:3px solid #10b981; }
        #toast.error   { border-left:3px solid #ef4444; }
        #toast.info    { border-left:3px solid #3b82f6; }

        /* Pending badge */
        .pending-badge {
            animation: pulse 2s ease-in-out infinite;
        }
        @keyframes pulse {
            0%,100% { opacity:1; } 50% { opacity:.6; }
        }
    </style>
</head>
<?php include 'sidebar_component.php'; ?>
<body class="bg-gray-50 antialiased">

<!-- Toast notification -->
<div id="toast">
    <i class="fa-solid fa-circle-check" id="toast-icon"></i>
    <span id="toast-msg"></span>
</div>

<!-- Mobile sidebar overlay -->


<!-- ════════════════════════════════
     SIDEBAR
════════════════════════════════ -->


<!-- Mobile top bar -->


<!-- ════════════════════════════════
     MAIN
════════════════════════════════ -->
<main id="main-content" class="min-h-screen pt-14 lg:pt-0">
<div class="p-4 sm:p-6 lg:p-8 max-w-screen-xl mx-auto">

    <!-- Flash messages -->
    <?php if ($flashSuccess): ?>
    <div class="flex items-center gap-3 bg-green-50 border border-green-200 text-green-800
                rounded-xl p-4 mb-5 text-sm" id="flash-ok">
        <i class="fa-solid fa-circle-check text-green-500 flex-shrink-0"></i>
        <span><?= htmlspecialchars($flashSuccess) ?></span>
        <button onclick="this.parentElement.remove()" class="ml-auto text-green-400 hover:text-green-600">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>
    <?php endif; ?>
    <?php if ($flashError): ?>
    <div class="flex items-center gap-3 bg-red-50 border border-red-200 text-red-800
                rounded-xl p-4 mb-5 text-sm">
        <i class="fa-solid fa-circle-exclamation text-red-500 flex-shrink-0"></i>
        <span><?= htmlspecialchars($flashError) ?></span>
        <button onclick="this.parentElement.remove()" class="ml-auto text-red-400 hover:text-red-600">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>
    <?php endif; ?>

    <!-- Page header -->
    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4 mb-7">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <div class="w-11 h-11 rounded-xl bg-blue-600 flex items-center justify-center flex-shrink-0">
                    <i class="fa-solid fa-users text-white text-lg"></i>
                </div>
                <div>
                    <h1 class="text-2xl sm:text-3xl font-bold text-gray-900 leading-tight">HR Portal</h1>
                    <p class="text-gray-400 text-sm"><?= date('l, F j, Y') ?> · <strong class="text-gray-600"><?= count($allEmployees) ?></strong> active employees</p>
                </div>
            </div>
        </div>
        <?php if ($canManage): ?>
        <div class="flex flex-wrap gap-2">
            <button onclick="openModal('modal-add-employee')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl
                       text-sm font-semibold hover:bg-slate-800 transition-colors shadow-sm">
                <i class="fa-solid fa-user-plus text-xs"></i> Add Employee
            </button>
            <button onclick="openModal('modal-add-announcement')"
                class="flex items-center gap-2 bg-white border border-gray-200 text-gray-700
                       px-4 py-2.5 rounded-xl text-sm font-semibold hover:bg-gray-50 transition-colors shadow-sm">
                <i class="fa-solid fa-bullhorn text-xs text-blue-500"></i> Announce
            </button>
        </div>
        <?php endif; ?>
    </div>

    <!-- Pending first-login banner (managers only) -->
    <?php if ($canManage && count($pendingFirstLogin) > 0): ?>
    <div class="flex items-start gap-3 bg-amber-50 border border-amber-200 rounded-xl p-4 mb-6">
        <i class="fa-solid fa-clock-rotate-left text-amber-500 mt-0.5 flex-shrink-0"></i>
        <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-amber-800">
                <?= count($pendingFirstLogin) ?> employee<?= count($pendingFirstLogin) > 1 ? 's have' : ' has' ?> not completed first login
            </p>
            <div class="flex flex-wrap gap-2 mt-2">
                <?php foreach ($pendingFirstLogin as $pfl): ?>
                <span class="inline-flex items-center gap-1.5 bg-white border border-amber-200 text-amber-700
                             px-2.5 py-1 rounded-full text-xs font-medium">
                    <i class="fa-solid fa-user-clock text-[10px]"></i>
                    <?= htmlspecialchars($pfl['name']) ?>
                </span>
                <?php endforeach; ?>
            </div>
        </div>
        <button onclick="this.parentElement.remove()" class="text-amber-400 hover:text-amber-600 flex-shrink-0">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>
    <?php endif; ?>

    <!-- Stats row -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-7">
        <div class="stat-card blue">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1">Total Employees</p>
                    <p class="text-3xl font-bold text-gray-900"><?= count($allEmployees) ?></p>
                    <p class="text-xs text-gray-400 mt-1"><?= count($deptCounts) ?> departments</p>
                </div>
                <div class="bg-blue-50 p-2.5 rounded-xl">
                    <i class="fa-solid fa-users text-blue-500 text-lg"></i>
                </div>
            </div>
        </div>
        <div class="stat-card yellow">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1">Pending Leaves</p>
                    <p class="text-3xl font-bold text-gray-900"><?= $pendingLeaves ?></p>
                    <p class="text-xs text-gray-400 mt-1"><?= $approvedLeaves ?> approved</p>
                </div>
                <div class="bg-yellow-50 p-2.5 rounded-xl">
                    <i class="fa-solid fa-calendar-xmark text-yellow-500 text-lg"></i>
                </div>
            </div>
        </div>
        <div class="stat-card orange">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1">On Leave Today</p>
                    <p class="text-3xl font-bold text-gray-900"><?= $onLeaveToday ?></p>
                    <p class="text-xs text-gray-400 mt-1">currently absent</p>
                </div>
                <div class="bg-orange-50 p-2.5 rounded-xl">
                    <i class="fa-solid fa-person-walking-arrow-right text-orange-400 text-lg"></i>
                </div>
            </div>
        </div>
        <div class="stat-card purple">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1">Pending Logins</p>
                    <p class="text-3xl font-bold text-gray-900"><?= count($pendingFirstLogin) ?></p>
                    <p class="text-xs text-gray-400 mt-1">awaiting first login</p>
                </div>
                <div class="bg-purple-50 p-2.5 rounded-xl">
                    <i class="fa-solid fa-user-clock text-purple-500 text-lg"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Tab navigation -->
    <div class="border-b border-gray-200 mb-6 overflow-x-auto scrollbar-none">
        <div class="flex gap-0 min-w-max">
            <?php
            $tabs = [
                ['id' => 'directory',     'label' => 'Directory',      'icon' => 'fa-solid fa-address-book'],
                ['id' => 'leave',         'label' => 'Leave',          'icon' => 'fa-solid fa-calendar-xmark'],
                ['id' => 'performance',   'label' => 'Performance',    'icon' => 'fa-solid fa-chart-line'],
                ['id' => 'onboarding',    'label' => 'Onboarding',     'icon' => 'fa-solid fa-user-check'],
                ['id' => 'announcements', 'label' => 'Announcements',  'icon' => 'fa-solid fa-bullhorn'],
            ];
            if ($canManage) {
                $tabs[] = ['id' => 'payroll', 'label' => 'Payroll',  'icon' => 'fa-solid fa-money-check-dollar'];
                $tabs[] = ['id' => 'reports', 'label' => 'Reports',  'icon' => 'fa-solid fa-chart-bar'];
            }
            foreach ($tabs as $i => $tab): ?>
            <button class="tab-btn flex items-center gap-2 px-5 py-3.5 text-sm text-gray-500
                           hover:text-gray-800 <?= $i === 0 ? 'active' : '' ?>"
                    onclick="switchTab('<?= $tab['id'] ?>', this)">
                <i class="<?= $tab['icon'] ?> text-xs"></i>
                <?= $tab['label'] ?>
                <?php if ($tab['id'] === 'leave' && $pendingLeaves > 0): ?>
                <span class="bg-yellow-400 text-yellow-900 text-[10px] font-bold px-1.5 py-0.5 rounded-full"><?= $pendingLeaves ?></span>
                <?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ══════════════════════════════════════
         TAB: EMPLOYEE DIRECTORY
    ══════════════════════════════════════ -->
    <div id="tab-directory" class="tab-panel active">

        <div class="flex flex-col sm:flex-row gap-3 mb-5">
            <div class="relative flex-1">
                <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                <input type="text" id="dir-search" placeholder="Search name, email, role…"
                    oninput="filterDirectory()"
                    class="w-full pl-9 pr-4 py-2.5 border border-gray-200 rounded-lg text-sm
                           focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
            </div>
            <select id="dir-dept" onchange="filterDirectory()"
                class="border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-600
                       focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                <option value="">All Departments</option>
                <?php foreach (array_keys($deptCounts) as $d): ?>
                <option><?= htmlspecialchars($d) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="dir-status" onchange="filterDirectory()"
                class="border border-gray-200 rounded-lg px-3 py-2.5 text-sm text-gray-600
                       focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                <option value="">All Statuses</option>
                <option>Online</option><option>Away</option><option>Busy</option><option>Offline</option>
            </select>
        </div>

        <div id="directory-grid" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($allEmployees as $emp):
                $ei  = initials($emp['name']);
                $bg  = avatarBg($emp['name']);
                $dots = ['Online'=>'bg-green-400','Away'=>'bg-yellow-400','Busy'=>'bg-red-400','Offline'=>'bg-gray-300','Do Not Disturb'=>'bg-purple-400'];
                $dot  = $dots[$emp['status'] ?? 'Offline'] ?? 'bg-gray-300';
            ?>
            <div class="emp-card"
                 data-name="<?= strtolower(htmlspecialchars($emp['name'])) ?>"
                 data-email="<?= strtolower(htmlspecialchars($emp['email'])) ?>"
                 data-dept="<?= htmlspecialchars($emp['department']) ?>"
                 data-role="<?= strtolower(htmlspecialchars($emp['role'])) ?>"
                 data-status="<?= htmlspecialchars($emp['status'] ?? 'Offline') ?>">

                <div class="flex items-start gap-3">
                    <div class="relative flex-shrink-0">
                        <?php if (!empty($emp['avatar']) && file_exists(__DIR__ . '/' . $emp['avatar'])): ?>
                            <img src="<?= htmlspecialchars($emp['avatar']) ?>"
                                 class="w-12 h-12 rounded-full object-cover border-2 border-white shadow-sm">
                        <?php else: ?>
                            <div class="av w-12 h-12 text-sm <?= $bg ?>"><?= htmlspecialchars($ei) ?></div>
                        <?php endif; ?>
                        <span class="sdot <?= $dot ?> absolute bottom-0 right-0"></span>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="font-semibold text-gray-900 text-sm truncate"><?= htmlspecialchars($emp['name']) ?></p>
                        <p class="text-xs text-gray-400 truncate"><?= htmlspecialchars($emp['role']) ?></p>
                        <div class="flex items-center gap-1.5 mt-1.5 flex-wrap">
                            <span class="text-xs font-medium bg-blue-50 text-blue-700 px-2 py-0.5 rounded-full">
                                <?= htmlspecialchars($emp['department']) ?>
                            </span>
                            <?= statusBadge($emp['status'] ?? 'Offline') ?>
                        </div>
                    </div>
                    <?php if ($canManage): ?>
                    <div class="relative flex-shrink-0">
                        <button onclick="toggleEmpMenu(<?= $emp['id'] ?>)"
                            class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600 transition-colors">
                            <i class="fa-solid fa-ellipsis-vertical text-sm"></i>
                        </button>
                        <div id="emp-menu-<?= $emp['id'] ?>"
                             class="hidden absolute right-0 top-9 bg-white border border-gray-100 rounded-xl
                                    shadow-xl py-1.5 z-10 min-w-[170px]">
                            <button onclick="openAddReview(<?= $emp['id'] ?>, '<?= htmlspecialchars(addslashes($emp['name'])) ?>')"
                                class="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                                <i class="fa-solid fa-star text-gray-400 w-4"></i> Add Review
                            </button>
                            <button onclick="openOnboarding(<?= $emp['id'] ?>)"
                                class="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                                <i class="fa-solid fa-user-check text-gray-400 w-4"></i> Onboarding
                            </button>
                            <button onclick="resetOtp(<?= $emp['id'] ?>, '<?= htmlspecialchars(addslashes($emp['name'])) ?>')"
                                class="flex items-center gap-2 w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                                <i class="fa-solid fa-key text-gray-400 w-4"></i> Reset PIN
                            </button>
                            <div class="h-px bg-gray-100 my-1"></div>
                            <button onclick="deactivateEmployee(<?= $emp['id'] ?>, '<?= htmlspecialchars(addslashes($emp['name'])) ?>')"
                                class="flex items-center gap-2 w-full px-4 py-2 text-sm text-red-600 hover:bg-red-50">
                                <i class="fa-solid fa-user-slash text-red-400 w-4"></i> Deactivate
                            </button>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="mt-3 pt-3 border-t border-gray-50 flex items-center">
                    <a href="mailto:<?= htmlspecialchars($emp['email']) ?>"
                       class="flex items-center gap-1.5 text-xs text-gray-400 hover:text-blue-600 transition-colors truncate">
                        <i class="fa-regular fa-envelope flex-shrink-0"></i>
                        <span class="truncate"><?= htmlspecialchars($emp['email']) ?></span>
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <div id="dir-empty" class="hidden text-center py-16 text-gray-400">
            <i class="fa-solid fa-magnifying-glass text-5xl mb-3 block text-gray-200"></i>
            <p class="font-medium">No employees match your search</p>
        </div>
        <?php if (empty($allEmployees)): ?>
        <div class="text-center py-16 text-gray-400">
            <i class="fa-solid fa-users text-5xl mb-3 block text-gray-200"></i>
            <p class="font-medium">No employees found</p>
        </div>
        <?php endif; ?>
    </div>

    <!-- ══════════════════════════════════════
         TAB: LEAVE
    ══════════════════════════════════════ -->
    <div id="tab-leave" class="tab-panel">
        <div class="flex items-center justify-between mb-5 flex-wrap gap-3">
            <h2 class="font-bold text-gray-900 text-lg">Leave Requests</h2>
            <button onclick="openModal('modal-leave-request')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl
                       text-sm font-semibold hover:bg-slate-800 transition-colors">
                <i class="fa-solid fa-plus text-xs"></i> Request Leave
            </button>
        </div>
        <div class="flex flex-wrap gap-2 mb-4">
            <?php foreach (['All','Pending','Approved','Rejected','Cancelled'] as $f): ?>
            <button onclick="filterLeave('<?= $f ?>', this)"
                class="leave-filter px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors
                       <?= $f === 'All' ? 'bg-[#0f172a] text-white border-[#0f172a]' : 'bg-white text-gray-500 border-gray-200 hover:border-gray-400' ?>">
                <?= $f ?>
                <?php if ($f === 'Pending' && $pendingLeaves > 0): ?>
                <span class="ml-1 bg-yellow-400 text-yellow-900 rounded-full px-1.5 text-[10px] font-bold"><?= $pendingLeaves ?></span>
                <?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="dt">
                    <thead>
                        <tr>
                            <th>Employee</th><th>Type</th><th>From</th><th>To</th>
                            <th>Days</th><th>Status</th><th>Submitted</th>
                            <?php if ($canManage): ?><th class="text-right">Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="leave-tbody">
                        <?php if (empty($leaveRequests)): ?>
                        <tr><td colspan="8" class="text-center py-10 text-gray-400">No leave requests found.</td></tr>
                        <?php else: foreach ($leaveRequests as $lr):
                            $days = (int)floor((strtotime($lr['end_date']) - strtotime($lr['start_date'])) / 86400) + 1;
                        ?>
                        <tr class="leave-row" data-status="<?= htmlspecialchars($lr['status']) ?>">
                            <td>
                                <div class="flex items-center gap-2.5">
                                    <div class="av w-8 h-8 text-xs <?= avatarBg($lr['full_name'] ?? 'U') ?>"><?= initials($lr['full_name'] ?? 'U') ?></div>
                                    <div>
                                        <p class="font-semibold text-gray-900 text-sm"><?= htmlspecialchars($lr['full_name'] ?? '—') ?></p>
                                        <p class="text-xs text-gray-400"><?= htmlspecialchars($lr['department'] ?? '') ?></p>
                                    </div>
                                </div>
                            </td>
                            <td class="font-medium text-sm"><?= htmlspecialchars($lr['leave_type']) ?></td>
                            <td class="text-sm"><?= date('d M Y', strtotime($lr['start_date'])) ?></td>
                            <td class="text-sm"><?= date('d M Y', strtotime($lr['end_date'])) ?></td>
                            <td><span class="font-bold text-gray-900"><?= $days ?></span></td>
                            <td><?= statusBadge($lr['status']) ?></td>
                            <td class="text-xs text-gray-400"><?= timeAgo($lr['created_at']) ?></td>
                            <?php if ($canManage): ?>
                            <td class="text-right">
                                <?php if ($lr['status'] === 'Pending'): ?>
                                <div class="flex gap-1.5 justify-end">
                                    <button onclick="updateLeave(<?= $lr['id'] ?>, 'Approved')"
                                        class="px-2.5 py-1 bg-green-50 text-green-700 border border-green-200 rounded-lg text-xs font-semibold hover:bg-green-100 transition-colors">
                                        <i class="fa-solid fa-check mr-1"></i>Approve
                                    </button>
                                    <button onclick="updateLeave(<?= $lr['id'] ?>, 'Rejected')"
                                        class="px-2.5 py-1 bg-red-50 text-red-600 border border-red-200 rounded-lg text-xs font-semibold hover:bg-red-100 transition-colors">
                                        <i class="fa-solid fa-xmark mr-1"></i>Reject
                                    </button>
                                </div>
                                <?php else: ?>
                                <span class="text-xs text-gray-300">—</span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ══════════════════════════════════════
         TAB: PERFORMANCE
    ══════════════════════════════════════ -->
    <div id="tab-performance" class="tab-panel">
        <div class="flex items-center justify-between mb-5 flex-wrap gap-3">
            <h2 class="font-bold text-gray-900 text-lg">Performance Reviews</h2>
            <?php if ($canManage): ?>
            <button onclick="openModal('modal-add-review')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                <i class="fa-solid fa-plus text-xs"></i> New Review
            </button>
            <?php endif; ?>
        </div>
        <?php if (empty($perfReviews)): ?>
        <div class="card p-14 text-center text-gray-400">
            <i class="fa-solid fa-star text-5xl mb-3 block text-gray-200"></i>
            <p class="font-medium">No performance reviews yet</p>
        </div>
        <?php else: ?>
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($perfReviews as $pr):
                $sc = (int)($pr['score'] ?? 0);
                $sc_color = $sc >= 8 ? 'text-green-600' : ($sc >= 5 ? 'text-yellow-600' : 'text-red-500');
                $bar_color = $sc >= 8 ? 'bg-green-500' : ($sc >= 5 ? 'bg-yellow-500' : 'bg-red-500');
            ?>
            <div class="card p-5">
                <div class="flex items-start justify-between mb-3">
                    <div class="flex items-center gap-2.5">
                        <div class="av w-10 h-10 text-sm <?= avatarBg($pr['employee_name'] ?? 'U') ?>"><?= initials($pr['employee_name'] ?? 'U') ?></div>
                        <div>
                            <p class="font-semibold text-gray-900 text-sm"><?= htmlspecialchars($pr['employee_name'] ?? '') ?></p>
                            <p class="text-xs text-gray-400"><?= htmlspecialchars($pr['department'] ?? '') ?></p>
                        </div>
                    </div>
                    <span class="text-2xl font-bold <?= $sc_color ?>"><?= $sc ?><span class="text-xs font-normal text-gray-300">/10</span></span>
                </div>
                <div class="pbar mb-3"><div class="pfill <?= $bar_color ?>" style="width:<?= $sc * 10 ?>%"></div></div>
                <p class="text-xs text-gray-500 leading-relaxed line-clamp-2"><?= htmlspecialchars($pr['comments'] ?? 'No comments.') ?></p>
                <div class="flex items-center justify-between text-xs text-gray-400 mt-3 pt-2 border-t border-gray-50">
                    <span>By <?= htmlspecialchars($pr['reviewer_name'] ?? 'HR') ?></span>
                    <span><?= isset($pr['review_date']) ? date('d M Y', strtotime($pr['review_date'])) : '' ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- ══════════════════════════════════════
         TAB: ONBOARDING
    ══════════════════════════════════════ -->
    <div id="tab-onboarding" class="tab-panel">
        <div class="flex items-center justify-between mb-5 flex-wrap gap-3">
            <h2 class="font-bold text-gray-900 text-lg">Onboarding Checklists</h2>
            <?php if ($canManage): ?>
            <button onclick="openModal('modal-onboarding')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                <i class="fa-solid fa-plus text-xs"></i> New Checklist
            </button>
            <?php endif; ?>
        </div>
        <?php if (empty($onboardingList)): ?>
        <div class="card p-14 text-center text-gray-400">
            <i class="fa-solid fa-user-check text-5xl mb-3 block text-gray-200"></i>
            <p class="font-medium">No onboarding checklists yet</p>
        </div>
        <?php else: ?>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <?php foreach ($onboardingList as $ob):
                $items = json_decode($ob['checklist_items'] ?? '[]', true) ?: [];
                $done  = count(array_filter($items, fn($i) => $i['done'] ?? false));
                $total = count($items);
                $pct   = $total ? round(($done / $total) * 100) : 0;
                $bc    = $pct >= 80 ? 'bg-green-500' : ($pct >= 40 ? 'bg-blue-500' : 'bg-yellow-500');
                $tc    = $pct >= 80 ? 'text-green-600' : ($pct >= 40 ? 'text-blue-600' : 'text-yellow-600');
            ?>
            <div class="card p-5">
                <div class="flex items-center gap-3 mb-4">
                    <div class="av w-10 h-10 text-sm <?= avatarBg($ob['employee_name'] ?? 'N') ?>"><?= initials($ob['employee_name'] ?? 'N') ?></div>
                    <div class="flex-1 min-w-0">
                        <p class="font-semibold text-gray-900 text-sm truncate"><?= htmlspecialchars($ob['employee_name'] ?? '') ?></p>
                        <p class="text-xs text-gray-400"><?= htmlspecialchars($ob['department'] ?? '') ?></p>
                    </div>
                    <span class="text-sm font-bold <?= $tc ?>"><?= $pct ?>%</span>
                </div>
                <div class="pbar mb-3"><div class="pfill <?= $bc ?>" style="width:<?= $pct ?>%"></div></div>
                <div class="space-y-1.5 max-h-36 overflow-y-auto pr-1">
                    <?php foreach ($items as $item): ?>
                    <div class="flex items-center gap-2 text-xs">
                        <i class="fa-solid <?= ($item['done'] ?? false) ? 'fa-circle-check text-green-500' : 'fa-circle text-gray-300' ?> flex-shrink-0"></i>
                        <span class="<?= ($item['done'] ?? false) ? 'line-through text-gray-400' : 'text-gray-700' ?>"><?= htmlspecialchars($item['label'] ?? '') ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
                <p class="text-xs text-gray-400 mt-3 pt-2 border-t border-gray-50">
                    <?= $done ?>/<?= $total ?> complete · <?= timeAgo($ob['created_at']) ?>
                </p>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- ══════════════════════════════════════
         TAB: ANNOUNCEMENTS
    ══════════════════════════════════════ -->
    <div id="tab-announcements" class="tab-panel">
        <div class="flex items-center justify-between mb-5 flex-wrap gap-3">
            <h2 class="font-bold text-gray-900 text-lg">Announcements</h2>
            <?php if ($canManage): ?>
            <button onclick="openModal('modal-add-announcement')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                <i class="fa-solid fa-plus text-xs"></i> New
            </button>
            <?php endif; ?>
        </div>
        <div class="space-y-4">
            <?php if (empty($announcements)): ?>
            <div class="card p-14 text-center text-gray-400">
                <i class="fa-solid fa-bullhorn text-5xl mb-3 block text-gray-200"></i>
                <p class="font-medium">No announcements yet</p>
            </div>
            <?php else: foreach ($announcements as $ann): ?>
            <div class="card p-5 <?= $ann['is_pinned'] ? 'border-l-4 border-l-blue-500' : '' ?>">
                <div class="flex items-start justify-between gap-3">
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2 mb-1.5 flex-wrap">
                            <?php if ($ann['is_pinned']): ?>
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-blue-50 text-blue-700">
                                <i class="fa-solid fa-thumbtack text-[10px]"></i> Pinned
                            </span>
                            <?php endif; ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-gray-100 text-gray-600">
                                <?= htmlspecialchars($ann['scope'] ?? 'Company') ?>
                            </span>
                        </div>
                        <h3 class="font-semibold text-gray-900 mb-1"><?= htmlspecialchars($ann['title']) ?></h3>
                        <p class="text-sm text-gray-600 leading-relaxed"><?= nl2br(htmlspecialchars($ann['content'])) ?></p>
                        <p class="text-xs text-gray-400 mt-2">
                            By <strong class="text-gray-600"><?= htmlspecialchars($ann['author_name'] ?? 'HR') ?></strong>
                            · <?= timeAgo($ann['created_at']) ?>
                            <?php if (!empty($ann['expires_at'])): ?> · Expires <?= date('d M Y', strtotime($ann['expires_at'])) ?><?php endif; ?>
                        </p>
                    </div>
                    <?php if ($canManage): ?>
                    <button onclick="deleteAnnouncement(<?= $ann['id'] ?>)"
                        class="flex-shrink-0 p-1.5 rounded-lg hover:bg-red-50 text-gray-300 hover:text-red-500 transition-colors">
                        <i class="fa-solid fa-trash text-sm"></i>
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>

    <!-- ══════════════════════════════════════
         TAB: PAYROLL
    ══════════════════════════════════════ -->
    <?php if ($canManage): ?>
    <div id="tab-payroll" class="tab-panel">
        <div class="flex items-center justify-between mb-5 flex-wrap gap-3">
            <h2 class="font-bold text-gray-900 text-lg">Payroll Summary</h2>
            <button onclick="openModal('modal-payroll')"
                class="flex items-center gap-2 bg-[#0f172a] text-white px-4 py-2.5 rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                <i class="fa-solid fa-plus text-xs"></i> Add Record
            </button>
        </div>
        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="dt">
                    <thead>
                        <tr>
                            <th>Employee</th><th>Department</th><th>Period</th>
                            <th>Gross</th><th>Deductions</th><th>Net Pay</th><th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($payrollData)): ?>
                        <tr><td colspan="7" class="text-center py-10 text-gray-400">No payroll records yet.</td></tr>
                        <?php else: foreach ($payrollData as $p):
                            $net = ($p['gross_pay'] ?? 0) - ($p['deductions'] ?? 0);
                        ?>
                        <tr>
                            <td class="font-semibold text-gray-900 text-sm"><?= htmlspecialchars($p['full_name']) ?></td>
                            <td class="text-sm"><?= htmlspecialchars($p['department']) ?></td>
                            <td class="text-sm font-medium"><?= htmlspecialchars($p['pay_period']) ?></td>
                            <td class="font-semibold text-gray-900">R <?= number_format($p['gross_pay'] ?? 0, 2) ?></td>
                            <td class="text-red-500 text-sm">- R <?= number_format($p['deductions'] ?? 0, 2) ?></td>
                            <td class="font-bold text-green-600">R <?= number_format($net, 2) ?></td>
                            <td><?= statusBadge($p['payment_status'] ?? 'Pending') ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ══════════════════════════════════════
         TAB: REPORTS
    ══════════════════════════════════════ -->
    <div id="tab-reports" class="tab-panel">
        <h2 class="font-bold text-gray-900 text-lg mb-5">HR Reports & Analytics</h2>
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
            <div class="card p-5">
                <h3 class="text-sm font-semibold text-gray-900 mb-4">Headcount by Department</h3>
                <div class="relative h-60"><canvas id="deptChart"></canvas></div>
            </div>
            <div class="card p-5">
                <h3 class="text-sm font-semibold text-gray-900 mb-4">Leave Type Breakdown</h3>
                <div class="relative h-60"><canvas id="leaveChart"></canvas></div>
            </div>
            <div class="card p-5 lg:col-span-2">
                <h3 class="text-sm font-semibold text-gray-900 mb-4">Department Summary</h3>
                <div class="overflow-x-auto">
                    <table class="dt">
                        <thead><tr><th>Department</th><th>Headcount</th><th>On Leave Today</th><th>Share of Total</th></tr></thead>
                        <tbody>
                            <?php $total = max(count($allEmployees), 1);
                            foreach ($deptCounts as $d => $cnt):
                                $onL = count(array_filter($leaveRequests, fn($l) =>
                                    ($l['department'] ?? '') === $d && $l['status'] === 'Approved' &&
                                    date('Y-m-d') >= $l['start_date'] && date('Y-m-d') <= $l['end_date']
                                ));
                                $pct = round(($cnt / $total) * 100);
                            ?>
                            <tr>
                                <td class="font-semibold text-gray-900"><?= htmlspecialchars($d) ?></td>
                                <td><?= $cnt ?></td>
                                <td><?= $onL ?: '—' ?></td>
                                <td>
                                    <div class="flex items-center gap-2">
                                        <div class="pbar flex-1" style="max-width:120px">
                                            <div class="pfill bg-blue-500" style="width:<?= $pct ?>%"></div>
                                        </div>
                                        <span class="text-xs text-gray-500"><?= $pct ?>%</span>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

</div><!-- /.max-w -->
</main>

<!-- ══════════════════════════════════════════════
     MODALS
══════════════════════════════════════════════ -->

<!-- ── ADD EMPLOYEE ── -->
<div class="modal-overlay" id="modal-add-employee" onclick="closeModalOutside(event,'modal-add-employee')">
<div class="modal wide" onclick="event.stopPropagation()">
    <div class="flex items-start justify-between mb-5">
        <div>
            <h3 class="text-lg font-bold text-gray-900">Add New Employee</h3>
            <p class="text-xs text-gray-400 mt-0.5">A 6-digit OTP will be stored as their first-login password</p>
        </div>
        <button onclick="closeModal('modal-add-employee')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>

    <!-- Form -->
    <form id="form-add-employee" method="POST" action="hr_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="add_employee">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="fl">First Name *</label>
                <input type="text" name="first_name" required class="fi" placeholder="John">
            </div>
            <div>
                <label class="fl">Last Name *</label>
                <input type="text" name="last_name" required class="fi" placeholder="Smith">
            </div>
        </div>
        <div>
            <label class="fl">Work Email *</label>
            <input type="email" name="email" required class="fi" placeholder="john.smith@company.com">
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="fl">Department *</label>
                <select name="department" required class="fi">
                    <option value="">Select department…</option>
                    <option>Admin</option><option>HR</option><option>IT</option>
                    <option>Sales</option><option>Finance</option><option>Operations</option><option>Management</option>
                </select>
            </div>
            <div>
                <label class="fl">Role *</label>
                <select name="role" required class="fi">
                    <option value="">Select role…</option>
                    <option>Admin</option>
                    <option>HR Manager</option><option>HR Employee</option>
                    <option>IT Manager</option><option>IT Employee</option>
                    <option>Sales Manager</option><option>Sales Employee</option>
                    <option>Finance Manager</option><option>Finance Employee</option>
                    <option>Operations Manager</option><option>Operations Employee</option>
                </select>
            </div>
        </div>

        <!-- OTP result shown here after AJAX success -->
        <div id="otp-result-box" class="hidden">
            <div class="otp-box">
                <p class="text-gray-400 text-xs mb-2 uppercase tracking-widest">One-Time PIN</p>
                <span class="otp-code" id="otp-value">——————</span>
                <p class="text-gray-500 text-xs mt-2">Share this PIN with the employee. It is valid for their first login only.</p>
            </div>
            <div class="grid grid-cols-2 gap-2">
                <button type="button" onclick="copyOTP()"
                    class="flex items-center justify-center gap-2 bg-blue-50 text-blue-700 border border-blue-200
                           py-2.5 rounded-xl text-sm font-semibold hover:bg-blue-100 transition-colors">
                    <i class="fa-regular fa-copy"></i> Copy PIN
                </button>
                <button type="button" onclick="closeModal('modal-add-employee'); location.reload();"
                    class="flex items-center justify-center gap-2 bg-[#0f172a] text-white
                           py-2.5 rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                    <i class="fa-solid fa-check"></i> Done
                </button>
            </div>
        </div>

        <div id="add-emp-actions" class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-add-employee')"
                class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium transition-colors">
                Cancel
            </button>
            <button type="submit" id="btn-add-emp"
                class="flex items-center gap-2 px-5 py-2.5 bg-[#0f172a] text-white
                       rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                <span id="btn-add-emp-text">Add Employee</span>
                <i id="btn-add-emp-spin" class="fa-solid fa-circle-notch fa-spin hidden"></i>
            </button>
        </div>
    </form>
</div>
</div>

<!-- ── LEAVE REQUEST ── -->
<div class="modal-overlay" id="modal-leave-request" onclick="closeModalOutside(event,'modal-leave-request')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">New Leave Request</h3>
        <button onclick="closeModal('modal-leave-request')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="hr_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="submit_leave">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <div>
            <label class="fl">Leave Type *</label>
            <select name="leave_type" required class="fi">
                <option value="">Select type…</option>
                <option>Annual</option><option>Sick</option><option>Maternity</option>
                <option>Paternity</option><option>Unpaid</option><option>Emergency</option><option>Study</option>
            </select>
        </div>
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label class="fl">Start Date *</label>
                <input type="date" name="start_date" required class="fi" min="<?= date('Y-m-d') ?>">
            </div>
            <div>
                <label class="fl">End Date *</label>
                <input type="date" name="end_date" required class="fi" min="<?= date('Y-m-d') ?>">
            </div>
        </div>
        <div>
            <label class="fl">Reason</label>
            <textarea name="reason" class="fi" placeholder="Brief reason for leave…"></textarea>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-leave-request')"
                class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit"
                class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                Submit Request
            </button>
        </div>
    </form>
</div>
</div>

<!-- ── ADD ANNOUNCEMENT ── -->
<div class="modal-overlay" id="modal-add-announcement" onclick="closeModalOutside(event,'modal-add-announcement')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">New Announcement</h3>
        <button onclick="closeModal('modal-add-announcement')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="hr_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="add_announcement">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <div>
            <label class="fl">Title *</label>
            <input type="text" name="title" required class="fi" placeholder="Announcement title">
        </div>
        <div>
            <label class="fl">Message *</label>
            <textarea name="content" required class="fi" rows="4" placeholder="Write your message…"></textarea>
        </div>
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label class="fl">Scope</label>
                <select name="scope" class="fi">
                    <option value="Company">Company-wide</option>
                    <option value="Department">Department only</option>
                </select>
            </div>
            <div>
                <label class="fl">Expires (optional)</label>
                <input type="date" name="expires_at" class="fi">
            </div>
        </div>
        <label class="flex items-center gap-2.5 text-sm text-gray-700 cursor-pointer select-none">
            <input type="checkbox" name="is_pinned" value="1" class="w-4 h-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
            Pin this announcement to the top
        </label>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-add-announcement')"
                class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit"
                class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                Post Announcement
            </button>
        </div>
    </form>
</div>
</div>

<!-- ── PERFORMANCE REVIEW ── -->
<div class="modal-overlay" id="modal-add-review" onclick="closeModalOutside(event,'modal-add-review')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Performance Review</h3>
        <button onclick="closeModal('modal-add-review')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="hr_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="add_review">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="employee_id" id="review-emp-id">
        <div>
            <label class="fl">Employee *</label>
            <select name="employee_id_sel" id="review-emp-sel" required class="fi"
                    onchange="document.getElementById('review-emp-id').value=this.value">
                <option value="">Select employee…</option>
                <?php foreach ($allEmployees as $e): ?>
                <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?> — <?= htmlspecialchars($e['department']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="fl">Score: <span id="score-val" class="text-blue-600 font-bold text-sm">7</span> / 10</label>
            <input type="range" name="score" min="1" max="10" value="7" class="w-full h-2 accent-blue-600 mt-1"
                   oninput="document.getElementById('score-val').textContent=this.value">
            <div class="flex justify-between text-[11px] text-gray-400 mt-1">
                <span>1 — Needs Improvement</span><span>10 — Exceptional</span>
            </div>
        </div>
        <div>
            <label class="fl">Review Period</label>
            <input type="month" name="review_period" class="fi" value="<?= date('Y-m') ?>">
        </div>
        <div>
            <label class="fl">Comments</label>
            <textarea name="comments" class="fi" rows="4" placeholder="Achievements, areas for improvement…"></textarea>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-add-review')"
                class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit"
                class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                Save Review
            </button>
        </div>
    </form>
</div>
</div>

<!-- ── ONBOARDING CHECKLIST ── -->
<div class="modal-overlay" id="modal-onboarding" onclick="closeModalOutside(event,'modal-onboarding')">
<div class="modal wide" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Onboarding Checklist</h3>
        <button onclick="closeModal('modal-onboarding')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="hr_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="add_onboarding">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="employee_id" id="ob-emp-id">
        <div>
            <label class="fl">Employee *</label>
            <select name="employee_id_sel" id="ob-emp-sel" required class="fi"
                    onchange="document.getElementById('ob-emp-id').value=this.value">
                <option value="">Select employee…</option>
                <?php foreach ($allEmployees as $e): ?>
                <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?> — <?= htmlspecialchars($e['department']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="fl">Checklist Items</label>
            <div id="ob-items" class="space-y-2">
                <div class="flex gap-2">
                    <input type="text" name="items[]" class="fi flex-1" placeholder="e.g. Sign employment contract">
                    <button type="button" onclick="addObItem()"
                        class="px-3 py-2 bg-blue-50 text-blue-600 rounded-lg hover:bg-blue-100 transition-colors text-sm">
                        <i class="fa-solid fa-plus"></i>
                    </button>
                </div>
            </div>
            <button type="button" onclick="addObItem()" class="mt-2 text-xs text-blue-600 hover:text-blue-800 font-medium">
                <i class="fa-solid fa-plus mr-1"></i>Add item
            </button>
        </div>
        <div>
            <label class="fl">Notes</label>
            <textarea name="notes" class="fi" rows="2" placeholder="Additional HR notes…"></textarea>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-onboarding')"
                class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit"
                class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                Create Checklist
            </button>
        </div>
    </form>
</div>
</div>

<!-- ── PAYROLL ── -->
<?php if ($canManage): ?>
<div class="modal-overlay" id="modal-payroll" onclick="closeModalOutside(event,'modal-payroll')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Add Payroll Record</h3>
        <button onclick="closeModal('modal-payroll')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <form method="POST" action="hr_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="add_payroll">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <div>
            <label class="fl">Employee *</label>
            <select name="employee_id" required class="fi">
                <option value="">Select employee…</option>
                <?php foreach ($allEmployees as $e): ?>
                <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?> — <?= htmlspecialchars($e['department']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="fl">Pay Period *</label>
            <input type="month" name="pay_period" required class="fi" value="<?= date('Y-m') ?>">
        </div>
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label class="fl">Gross Pay (R) *</label>
                <input type="number" name="gross_pay" required min="0" step="0.01" class="fi" placeholder="25000.00">
            </div>
            <div>
                <label class="fl">Deductions (R)</label>
                <input type="number" name="deductions" min="0" step="0.01" class="fi" placeholder="0.00" value="0">
            </div>
        </div>
        <div>
            <label class="fl">Notes</label>
            <textarea name="notes" class="fi" rows="2" placeholder="e.g. Bonus included…"></textarea>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-payroll')"
                class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
            <button type="submit"
                class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                Save Record
            </button>
        </div>
    </form>
</div>
</div>

<!-- ── RESET PIN (shown after resetOtp call) ── -->
<div class="modal-overlay" id="modal-reset-otp" onclick="closeModalOutside(event,'modal-reset-otp')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <div>
            <h3 class="text-lg font-bold text-gray-900">Reset Employee PIN</h3>
            <p class="text-xs text-gray-400 mt-0.5" id="reset-otp-name"></p>
        </div>
        <button onclick="closeModal('modal-reset-otp')" class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-600">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <p class="text-sm text-gray-600 mb-4">This will generate a new one-time PIN for the employee. Their old password will be replaced and they will be required to change it on next login.</p>
    <div id="reset-otp-result" class="hidden">
        <div class="otp-box">
            <p class="text-gray-400 text-xs mb-2 uppercase tracking-widest">New One-Time PIN</p>
            <span class="otp-code" id="reset-otp-value">——————</span>
            <p class="text-gray-500 text-xs mt-2">Share this PIN with the employee.</p>
        </div>
        <div class="grid grid-cols-2 gap-2">
            <button type="button" onclick="copyResetOTP()"
                class="flex items-center justify-center gap-2 bg-blue-50 text-blue-700 border border-blue-200
                       py-2.5 rounded-xl text-sm font-semibold hover:bg-blue-100 transition-colors">
                <i class="fa-regular fa-copy"></i> Copy PIN
            </button>
            <button type="button" onclick="closeModal('modal-reset-otp'); location.reload();"
                class="flex items-center justify-center gap-2 bg-[#0f172a] text-white
                       py-2.5 rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
                <i class="fa-solid fa-check"></i> Done
            </button>
        </div>
    </div>
    <div id="reset-otp-actions" class="flex justify-end gap-2 pt-1">
        <button type="button" onclick="closeModal('modal-reset-otp')"
            class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-medium">Cancel</button>
        <button type="button" id="btn-confirm-reset" onclick="confirmResetOtp()"
            class="flex items-center gap-2 px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
            <span id="btn-reset-text">Generate New PIN</span>
            <i id="btn-reset-spin" class="fa-solid fa-circle-notch fa-spin hidden"></i>
        </button>
    </div>
</div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════
     SCRIPTS
══════════════════════════════════════════════ -->
<script>
// ── Sidebar ───────────────────────────────────────
function openSidebar()  {
    document.getElementById('sidebar').classList.remove('-translate-x-full');
    document.getElementById('sidebar-overlay').classList.add('open');
    document.body.style.overflow = 'hidden';
}
function closeSidebar() {
    document.getElementById('sidebar').classList.add('-translate-x-full');
    document.getElementById('sidebar-overlay').classList.remove('open');
    document.body.style.overflow = '';
}
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') { closeSidebar(); closeAllModals(); }
});

// ── Tabs ──────────────────────────────────────────
function switchTab(id, btn) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-' + id).classList.add('active');
    btn.classList.add('active');
}

// ── Modals ────────────────────────────────────────
function openModal(id)  { document.getElementById(id).classList.add('open'); document.body.style.overflow = 'hidden'; }
function closeModal(id) { document.getElementById(id).classList.remove('open'); document.body.style.overflow = ''; }
function closeAllModals() { document.querySelectorAll('.modal-overlay').forEach(m => m.classList.remove('open')); document.body.style.overflow = ''; }
function closeModalOutside(e, id) { if (e.target.id === id) closeModal(id); }

// ── Toast ─────────────────────────────────────────
function showToast(msg, type = 'success') {
    const t  = document.getElementById('toast');
    const ic = document.getElementById('toast-icon');
    document.getElementById('toast-msg').textContent = msg;
    ic.className = type === 'success' ? 'fa-solid fa-circle-check'
                 : type === 'error'   ? 'fa-solid fa-circle-exclamation'
                 : 'fa-solid fa-circle-info';
    t.className = `show ${type}`;
    clearTimeout(t._timer);
    t._timer = setTimeout(() => t.classList.remove('show'), 3500);
}

// ── Add employee via AJAX (shows OTP inline) ──────
document.getElementById('form-add-employee').addEventListener('submit', async function(e) {
    e.preventDefault();
    const btn     = document.getElementById('btn-add-emp');
    const btnText = document.getElementById('btn-add-emp-text');
    const spin    = document.getElementById('btn-add-emp-spin');

    btn.disabled = true;
    btnText.textContent = 'Adding…';
    spin.classList.remove('hidden');

    try {
        const fd  = new FormData(this);
        const res = await fetch('hr_actions.php', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd
        });
        const data = await res.json();

        if (data.success) {
            document.getElementById('otp-value').textContent = data.otp;
            document.getElementById('otp-result-box').classList.remove('hidden');
            document.getElementById('add-emp-actions').classList.add('hidden');
            this.querySelectorAll('input,select,textarea').forEach(f => f.disabled = true);
            showToast('Employee added! Share the PIN below.', 'success');
        } else {
            showToast(data.error || 'Failed to add employee.', 'error');
            btn.disabled = false;
            btnText.textContent = 'Add Employee';
            spin.classList.add('hidden');
        }
    } catch (err) {
        showToast('Server error. Please try again.', 'error');
        btn.disabled = false;
        btnText.textContent = 'Add Employee';
        spin.classList.add('hidden');
    }
});

function copyOTP() {
    const otp = document.getElementById('otp-value').textContent.trim();
    navigator.clipboard.writeText(otp).then(() => showToast('OTP copied to clipboard!', 'info'));
}

// ── Reset OTP ─────────────────────────────────────
let resetTargetId = null;
function resetOtp(id, name) {
    resetTargetId = id;
    document.getElementById('reset-otp-name').textContent = 'Resetting PIN for: ' + name;
    document.getElementById('reset-otp-result').classList.add('hidden');
    document.getElementById('reset-otp-actions').classList.remove('hidden');
    document.getElementById('btn-reset-text').textContent = 'Generate New PIN';
    document.getElementById('btn-reset-spin').classList.add('hidden');
    document.getElementById('btn-confirm-reset').disabled = false;
    openModal('modal-reset-otp');
}
async function confirmResetOtp() {
    if (!resetTargetId) return;
    const btn  = document.getElementById('btn-confirm-reset');
    document.getElementById('btn-reset-text').textContent = 'Generating…';
    document.getElementById('btn-reset-spin').classList.remove('hidden');
    btn.disabled = true;

    try {
        const res  = await fetch('hr_actions.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({
                action: 'reset_otp',
                id: resetTargetId,
                csrf_token: '<?= htmlspecialchars($csrfToken) ?>'
            })
        });
        const data = await res.json();
        if (data.success) {
            document.getElementById('reset-otp-value').textContent = data.otp;
            document.getElementById('reset-otp-result').classList.remove('hidden');
            document.getElementById('reset-otp-actions').classList.add('hidden');
            showToast('New PIN generated!', 'success');
        } else {
            showToast(data.error || 'Failed.', 'error');
            btn.disabled = false;
            document.getElementById('btn-reset-text').textContent = 'Generate New PIN';
            document.getElementById('btn-reset-spin').classList.add('hidden');
        }
    } catch { showToast('Server error.', 'error'); btn.disabled = false; }
}
function copyResetOTP() {
    const otp = document.getElementById('reset-otp-value').textContent.trim();
    navigator.clipboard.writeText(otp).then(() => showToast('OTP copied!', 'info'));
}

// ── Directory filter ──────────────────────────────
function filterDirectory() {
    const q      = document.getElementById('dir-search').value.toLowerCase();
    const dept   = document.getElementById('dir-dept').value;
    const status = document.getElementById('dir-status').value;
    const cards  = document.querySelectorAll('.emp-card');
    let visible  = 0;

    cards.forEach(c => {
        const show =
            (!q      || c.dataset.name.includes(q)  || c.dataset.email.includes(q) || c.dataset.role.includes(q)) &&
            (!dept   || c.dataset.dept   === dept) &&
            (!status || c.dataset.status === status);
        c.style.display = show ? '' : 'none';
        if (show) visible++;
    });

    const grid  = document.getElementById('directory-grid');
    const empty = document.getElementById('dir-empty');
    if (grid)  grid.classList.toggle('hidden', visible === 0);
    if (empty) empty.classList.toggle('hidden', visible > 0);
}

// ── Leave filter ──────────────────────────────────
function filterLeave(status, btn) {
    document.querySelectorAll('.leave-filter').forEach(b => {
        b.classList.remove('bg-[#0f172a]', 'text-white', 'border-[#0f172a]');
        b.classList.add('bg-white', 'text-gray-500', 'border-gray-200');
    });
    btn.classList.add('bg-[#0f172a]', 'text-white', 'border-[#0f172a]');
    btn.classList.remove('bg-white', 'text-gray-500', 'border-gray-200');
    document.querySelectorAll('.leave-row').forEach(r => {
        r.style.display = (status === 'All' || r.dataset.status === status) ? '' : 'none';
    });
}

// ── Leave approve/reject (AJAX) ───────────────────
async function updateLeave(id, status) {
    if (!confirm(`${status === 'Approved' ? 'Approve' : 'Reject'} this request?`)) return;
    try {
        const res  = await fetch('hr_actions.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ action: 'update_leave', id, status, csrf_token: '<?= htmlspecialchars($csrfToken) ?>' })
        });
        const data = await res.json();
        data.success
            ? (showToast(`Leave ${status.toLowerCase()}.`, 'success'), setTimeout(() => location.reload(), 900))
            : showToast(data.error || 'Failed.', 'error');
    } catch { showToast('Server error.', 'error'); }
}

// ── Deactivate employee (AJAX) ────────────────────
async function deactivateEmployee(id, name) {
    if (!confirm(`Deactivate ${name}?\n\nThey will lose all system access immediately.`)) return;
    try {
        const res  = await fetch('hr_actions.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ action: 'deactivate_employee', id, csrf_token: '<?= htmlspecialchars($csrfToken) ?>' })
        });
        const data = await res.json();
        data.success
            ? (showToast('Employee deactivated.', 'success'), setTimeout(() => location.reload(), 900))
            : showToast(data.error || 'Failed.', 'error');
    } catch { showToast('Server error.', 'error'); }
}

// ── Delete announcement (AJAX) ────────────────────
async function deleteAnnouncement(id) {
    if (!confirm('Delete this announcement?')) return;
    try {
        const res  = await fetch('hr_actions.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ action: 'delete_announcement', id, csrf_token: '<?= htmlspecialchars($csrfToken) ?>' })
        });
        const data = await res.json();
        data.success
            ? (showToast('Deleted.', 'success'), setTimeout(() => location.reload(), 700))
            : showToast(data.error || 'Failed.', 'error');
    } catch { showToast('Server error.', 'error'); }
}

// ── Employee context menus ────────────────────────
function toggleEmpMenu(id) {
    document.querySelectorAll('[id^="emp-menu-"]').forEach(m => {
        if (m.id !== `emp-menu-${id}`) m.classList.add('hidden');
    });
    document.getElementById(`emp-menu-${id}`).classList.toggle('hidden');
}
document.addEventListener('click', e => {
    if (!e.target.closest('[id^="emp-menu-"]') && !e.target.closest('button[onclick^="toggleEmpMenu"]'))
        document.querySelectorAll('[id^="emp-menu-"]').forEach(m => m.classList.add('hidden'));
});

function openAddReview(id, name) {
    document.getElementById('review-emp-id').value = id;
    document.getElementById('review-emp-sel').value = id;
    openModal('modal-add-review');
}
function openOnboarding(id) {
    document.getElementById('ob-emp-id').value = id;
    document.getElementById('ob-emp-sel').value = id;
    openModal('modal-onboarding');
}

// ── Dynamic onboarding checklist items ────────────
function addObItem() {
    const c   = document.getElementById('ob-items');
    const div = document.createElement('div');
    div.className = 'flex gap-2';
    div.innerHTML = `
        <input type="text" name="items[]" class="fi flex-1" placeholder="Checklist item…">
        <button type="button" onclick="this.parentElement.remove()"
            class="px-3 py-2 bg-red-50 text-red-500 rounded-lg hover:bg-red-100 transition-colors text-sm">
            <i class="fa-solid fa-trash"></i></button>`;
    c.appendChild(div);
    div.querySelector('input').focus();
}

// ── Charts ────────────────────────────────────────
<?php if ($canManage): ?>
(function() {
    const dc = document.getElementById('deptChart');
    if (dc) {
        new Chart(dc.getContext('2d'), {
            type: 'doughnut',
            data: {
                labels: <?= json_encode(array_keys($deptCounts)) ?>,
                datasets: [{ data: <?= json_encode(array_values($deptCounts)) ?>,
                    backgroundColor: ['#3b82f6','#6366f1','#8b5cf6','#ec4899','#f59e0b','#10b981','#06b6d4','#f97316'],
                    borderWidth: 3, borderColor: '#fff' }]
            },
            options: { responsive:true, maintainAspectRatio:false,
                plugins: { legend: { position:'right', labels:{ font:{size:11}, boxWidth:12, padding:14 } } } }
        });
    }
    const lc = document.getElementById('leaveChart');
    if (lc) {
        const lt = {};
        <?php foreach ($leaveRequests as $lr): ?>
        lt['<?= addslashes($lr['leave_type']) ?>'] = (lt['<?= addslashes($lr['leave_type']) ?>'] || 0) + 1;
        <?php endforeach; ?>
        new Chart(lc.getContext('2d'), {
            type: 'bar',
            data: { labels: Object.keys(lt),
                datasets: [{ label:'Requests', data: Object.values(lt),
                    backgroundColor: 'rgba(59,130,246,.8)', borderRadius: 7, borderSkipped: false }] },
            options: { responsive:true, maintainAspectRatio:false,
                plugins: { legend:{ display:false } },
                scales: {
                    x: { grid:{display:false}, border:{display:false}, ticks:{font:{size:11},color:'#94a3b8'} },
                    y: { grid:{color:'#f1f5f9'}, border:{display:false}, ticks:{font:{size:11},color:'#94a3b8',stepSize:1}, beginAtZero:true }
                }}
        });
    }
})();
<?php endif; ?>
</script>

</body>
</html>