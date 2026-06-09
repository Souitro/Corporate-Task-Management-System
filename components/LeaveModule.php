<?php
/**
 * LeaveModule.php
 * ─────────────────────────────────────────────────────────────
 * Dedicated leave management page accessible by all users.
 *
 * Employee view:   Submit requests, view own history, cancel pending
 * Manager view:    All of the above + approve/reject any request,
 *                  view team calendar, see department summary
 *
 * Uses exact users table columns:
 *   id | name | email | password | role | department | avatar
 *   status | auth_code | auth_expiry | must_change_password | is_active
 */
session_start();

if (empty($_SESSION['user_id']) || empty($_SESSION['is_active']) || empty($_SESSION['user_email']) || empty($_SESSION['department']) || empty($_SESSION['role'])) {
    header('Location: ../index.html');
    exit;
}

include '../utils/db.php';   // $conn (MySQLi)

$userId   = (int)$_SESSION['user_id'];
$userRole = $_SESSION['role']       ?? 'Employee';
$userDept = $_SESSION['department'] ?? '';
$userName = $_SESSION['name']       ?? 'User';
$userAvg  = $_SESSION['avatar']     ?? null;

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$canManage = in_array($userRole, ['Admin', 'HR Manager']);

// ── Flash messages ────────────────────────────────────────────
$flashOk  = '';
$flashErr = '';
if (!empty($_SESSION['flash_success'])) { $flashOk  = $_SESSION['flash_success']; unset($_SESSION['flash_success']); }
if (!empty($_SESSION['flash_error']))   { $flashErr = $_SESSION['flash_error'];   unset($_SESSION['flash_error']); }

// ══════════════════════════════════════════════════════════════
// DATA
// ══════════════════════════════════════════════════════════════

// ── My leave requests ─────────────────────────────────────────
$myStmt = $conn->prepare(
    "SELECT lr.*, u2.name AS reviewer_name
     FROM leave_requests lr
     LEFT JOIN users u2 ON u2.id = lr.reviewed_by
     WHERE lr.user_id = ?
     ORDER BY lr.created_at DESC"
);
$myStmt->bind_param("i", $userId);
$myStmt->execute();
$myLeaves = $myStmt->get_result()->fetch_all(MYSQLI_ASSOC);

// ── Leave balance (simple remaining days calc) ────────────────
$currentYear = date('Y');
$takenDays   = array_sum(array_map(fn($l) =>
    $l['status'] === 'Approved' ? (int)$l['total_days'] : 0,
    array_filter($myLeaves, fn($l) => str_starts_with($l['start_date'], $currentYear))
));
$annualAllowance = 21;  // configurable
$remaining       = max(0, $annualAllowance - $takenDays);
$pendingDays     = array_sum(array_map(fn($l) =>
    $l['status'] === 'Pending' ? (int)$l['total_days'] : 0,
    array_filter($myLeaves, fn($l) => str_starts_with($l['start_date'], $currentYear))
));

// ── Team / all leave (managers) ───────────────────────────────
$teamLeaves = [];
if ($canManage) {
    $teamStmt = $conn->prepare(
        "SELECT lr.*, u.name AS full_name, u.department, u.role, u.avatar
         FROM leave_requests lr
         JOIN users u ON u.id = lr.user_id
         ORDER BY lr.created_at DESC
         LIMIT 200"
    );
    $teamStmt->execute();
    $teamLeaves = $teamStmt->get_result()->fetch_all(MYSQLI_ASSOC);
} else {
    // All dept leave for the calendar view (approved only)
    $teamStmt = $conn->prepare(
        "SELECT lr.start_date, lr.end_date, lr.leave_type, u.name AS full_name
         FROM leave_requests lr
         JOIN users u ON u.id = lr.user_id
         WHERE lr.status = 'Approved' AND u.department = ?
         ORDER BY lr.start_date"
    );
    $teamStmt->bind_param("s", $userDept);
    $teamStmt->execute();
    $teamLeaves = $teamStmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ── Dept summary (managers) ───────────────────────────────────
$deptSummary = [];
if ($canManage) {
    $dsStmt = $conn->query(
        "SELECT u.department,
                COUNT(*) AS total,
                SUM(CASE WHEN lr.status='Pending'  THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN lr.status='Approved' AND CURDATE() BETWEEN lr.start_date AND lr.end_date THEN 1 ELSE 0 END) AS on_leave_now
         FROM leave_requests lr
         JOIN users u ON u.id = lr.user_id
         GROUP BY u.department
         ORDER BY u.department"
    );
    $deptSummary = $dsStmt ? $dsStmt->fetch_all(MYSQLI_ASSOC) : [];
}

// ── Pending count ─────────────────────────────────────────────
$pendingCount = 0;
if ($canManage) {
    $pc = $conn->query("SELECT COUNT(*) FROM leave_requests WHERE status='Pending'");
    $pendingCount = $pc ? (int)$pc->fetch_row()[0] : 0;
}

// ── Leave types with icons & colors ──────────────────────────
$leaveTypes = [
    'Annual'    => ['icon' => 'fa-umbrella-beach', 'color' => 'text-blue-500',   'bg' => 'bg-blue-50',   'border' => 'border-blue-200'],
    'Sick'      => ['icon' => 'fa-kit-medical',    'color' => 'text-red-500',    'bg' => 'bg-red-50',    'border' => 'border-red-200'],
    'Maternity' => ['icon' => 'fa-baby',           'color' => 'text-pink-500',   'bg' => 'bg-pink-50',   'border' => 'border-pink-200'],
    'Paternity' => ['icon' => 'fa-baby-carriage',  'color' => 'text-indigo-500', 'bg' => 'bg-indigo-50', 'border' => 'border-indigo-200'],
    'Unpaid'    => ['icon' => 'fa-coins',          'color' => 'text-gray-500',   'bg' => 'bg-gray-50',   'border' => 'border-gray-200'],
    'Emergency' => ['icon' => 'fa-circle-exclamation','color'=>'text-orange-500','bg' => 'bg-orange-50', 'border' => 'border-orange-200'],
    'Study'     => ['icon' => 'fa-graduation-cap', 'color' => 'text-emerald-500','bg' => 'bg-emerald-50','border' => 'border-emerald-200'],
];

// ── Helpers ───────────────────────────────────────────────────
function initials(string $n): string {
    $w = array_filter(explode(' ', trim($n)));
    return strtoupper(implode('', array_map(fn($x) => mb_substr($x,0,1), array_slice($w,0,2))));
}
function timeAgo(string $dt): string {
    $d = time() - strtotime($dt);
    if ($d < 60)    return 'Just now';
    if ($d < 3600)  return floor($d/60)  . 'm ago';
    if ($d < 86400) return floor($d/3600) . 'h ago';
    if ($d < 604800) return floor($d/86400) . 'd ago';
    return date('d M Y', strtotime($dt));
}
function avatarBg(string $n): string {
    $c = ['#3b82f6','#6366f1','#8b5cf6','#ec4899','#10b981','#f59e0b','#06b6d4','#f97316'];
    return $c[abs(crc32($n)) % count($c)];
}
function workdays(string $start, string $end): int {
    $days = 0; $cur = strtotime($start); $endTs = strtotime($end);
    while ($cur <= $endTs) { if (!in_array(date('N',$cur),[6,7])) $days++; $cur += 86400; }
    return $days;
}

$navItems = [
    ['label'=>'Overview',           'icon'=>'fa-solid fa-house',         'href'=>'dashboard.php'],
    ['label'=>'Tasks',              'icon'=>'fa-solid fa-list-check',    'href'=>'TasksModule.php'],
    ['label'=>'Calendar',           'icon'=>'fa-solid fa-calendar-days', 'href'=>'CalendarModule.php'],
    ['label'=>'Meetings',           'icon'=>'fa-solid fa-video',         'href'=>'MeetingsModule.php'],
    ['label'=>'Messages',           'icon'=>'fa-solid fa-message',       'href'=>'ChatModule.php'],
    ['label'=>'Documents',          'icon'=>'fa-solid fa-folder-open',   'href'=>'DocumentsModule.php'],
    ['label'=>'Leave Management',   'icon'=>'fa-solid fa-calendar-xmark','href'=>'LeaveModule.php'],
    ['label'=>'HR Portal',          'icon'=>'fa-solid fa-users',         'href'=>'HR-Module.php',
     'roles'=>['Admin','HR Manager','HR Employee']],
    ['label'=>'Admin Panel',        'icon'=>'fa-solid fa-shield-halved', 'href'=>'AdminPanel.php',
     'roles'=>['Admin']],
];
$filteredNav = array_filter($navItems, function($item) use ($userRole) {
    if (!isset($item['roles'])) return true;
    return in_array($userRole, $item['roles']);
});
$currentPage  = basename($_SERVER['PHP_SELF']);
$userInitials = initials($userName);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Leave Requests — Enterprise One</title>
    <link rel="icon" href="img/icon.png" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,300;0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700;1,9..40,400&family=DM+Serif+Display:ital@0;1&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #0f172a;
            --accent:  #2563eb;
            --sidebar-w: 256px;
            --font-body: 'DM Sans', sans-serif;
            --font-display: 'DM Serif Display', serif;
        }

        *, body { font-family: var(--font-body); }

        /* Sidebar */
        #sidebar { transition: transform .28s cubic-bezier(.4,0,.2,1); }
        @media (min-width:1024px) { #main-content { margin-left: var(--sidebar-w); } }
        #sidebar-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,.5); z-index:30; }
        #sidebar-overlay.open { display:block; }

        ::-webkit-scrollbar { width:5px; height:5px; }
        ::-webkit-scrollbar-thumb { background:#cbd5e1; border-radius:3px; }

        /* Tabs */
        .tab-btn { border-bottom: 2px solid transparent; transition:all .15s; white-space:nowrap; }
        .tab-btn.active { color:#0f172a; border-color:#2563eb; font-weight:700; }
        .tab-panel { display:none; }
        .tab-panel.active { display:block; animation: rise .25s ease; }

        @keyframes rise {
            from { opacity:0; transform:translateY(10px); }
            to   { opacity:1; transform:translateY(0); }
        }

        /* Leave balance ring */
        .balance-ring {
            width: 120px; height: 120px;
            border-radius: 50%;
            background: conic-gradient(
                #2563eb calc(var(--pct) * 1%),
                #e2e8f0 0
            );
            display: flex; align-items: center; justify-content: center;
            position: relative;
        }
        .balance-ring::before {
            content:''; position:absolute;
            width:88px; height:88px; border-radius:50%;
            background:#fff;
        }
        .balance-ring-inner {
            position:relative; z-index:1; text-align:center;
        }

        /* Leave type card */
        .lt-card {
            border-radius:14px; border:1.5px solid #f1f5f9;
            padding:1.1rem 1.25rem; cursor:pointer;
            transition:all .15s ease; background:#fff;
        }
        .lt-card:hover { transform:translateY(-2px); box-shadow:0 6px 20px rgba(0,0,0,.08); }
        .lt-card.selected { border-color:#2563eb; box-shadow:0 0 0 3px rgba(37,99,235,.12); }

        /* History card */
        .history-card {
            background:#fff; border-radius:14px; border:1px solid #f1f5f9;
            padding:1.1rem 1.25rem; transition:all .15s ease;
        }
        .history-card:hover { border-color:#e0e7ff; box-shadow:0 4px 16px rgba(0,0,0,.06); }

        /* Status badges */
        .sbadge {
            display:inline-flex; align-items:center; gap:.35rem;
            padding:.25rem .75rem; border-radius:999px;
            font-size:.72rem; font-weight:700; border-width:1px; border-style:solid;
        }
        .sbadge.pending  { background:#fefce8; color:#a16207; border-color:#fde047; }
        .sbadge.approved { background:#f0fdf4; color:#166534; border-color:#86efac; }
        .sbadge.rejected { background:#fef2f2; color:#b91c1c; border-color:#fca5a5; }
        .sbadge.cancelled{ background:#f8fafc; color:#64748b; border-color:#e2e8f0; }

        /* Manager table */
        .dt { width:100%; border-collapse:collapse; }
        .dt th { background:#f8fafc; padding:.65rem 1rem; font-size:.7rem; font-weight:700;
                 color:#64748b; text-transform:uppercase; letter-spacing:.06em;
                 text-align:left; border-bottom:1px solid #f1f5f9; }
        .dt td { padding:.8rem 1rem; font-size:.875rem; color:#374151;
                 border-bottom:1px solid #f8fafc; vertical-align:middle; }
        .dt tbody tr:hover td { background:#fafbff; }
        .dt tbody tr:last-child td { border-bottom:none; }

        /* Modal */
        .modal-overlay {
            display:none; position:fixed; inset:0;
            background:rgba(15,23,42,.55); z-index:200;
            align-items:center; justify-content:center;
            backdrop-filter:blur(6px);
        }
        .modal-overlay.open { display:flex; }
        .modal {
            background:#fff; border-radius:20px; padding:2rem;
            width:100%; max-width:540px; max-height:92vh; overflow-y:auto;
            box-shadow:0 32px 80px rgba(0,0,0,.25);
            animation:rise .2s ease; margin:1rem;
        }

        /* Form controls */
        .fl { display:block; font-size:.71rem; font-weight:700; color:#64748b;
              text-transform:uppercase; letter-spacing:.06em; margin-bottom:.35rem; }
        .fi {
            width:100%; border:1.5px solid #e2e8f0; border-radius:10px;
            padding:.7rem 1rem; font-size:.9rem; color:#111827;
            font-family:var(--font-body);
            outline:none; transition:border-color .15s, box-shadow .15s; background:#fff;
        }
        .fi:focus { border-color:#2563eb; box-shadow:0 0 0 3px rgba(37,99,235,.12); }
        select.fi {
            appearance:none; -webkit-appearance:none;
            background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
            background-repeat:no-repeat; background-position:right .9rem center; padding-right:2.5rem;
        }
        textarea.fi { resize:vertical; min-height:90px; }

        /* Day count badge */
        .day-count {
            display:inline-flex; align-items:center; justify-content:center;
            width:48px; height:48px; border-radius:50%;
            background:linear-gradient(135deg,#2563eb,#4f46e5);
            color:#fff; font-weight:800; font-size:1.1rem;
            box-shadow: 0 4px 12px rgba(37,99,235,.35);
        }

        /* Calendar grid */
        .cal-grid { display:grid; grid-template-columns:repeat(7,1fr); gap:2px; }
        .cal-cell {
            aspect-ratio:1; border-radius:6px; display:flex; align-items:center;
            justify-content:center; font-size:.78rem; font-weight:500; cursor:default;
            position:relative;
        }
        .cal-cell.today { background:#2563eb; color:#fff; font-weight:700; border-radius:50%; }
        .cal-cell.has-leave { background:#dbeafe; color:#1d4ed8; }
        .cal-cell.on-leave  { background:#dcfce7; color:#166534; }
        .cal-cell.weekend   { color:#cbd5e1; }
        .cal-cell.other-month { color:#e2e8f0; }

        /* Toast */
        #toast {
            position:fixed; bottom:1.5rem; right:1.5rem;
            background:#0f172a; color:#fff; padding:.85rem 1.3rem;
            border-radius:12px; font-size:.875rem; z-index:500;
            display:none; align-items:center; gap:.65rem;
            box-shadow:0 8px 30px rgba(0,0,0,.25); min-width:260px;
            font-family:var(--font-body);
        }
        #toast.show { display:flex; animation:rise .2s ease; }
        #toast.success { border-left:3px solid #10b981; }
        #toast.error   { border-left:3px solid #ef4444; }
        #toast.info    { border-left:3px solid #2563eb; }

        /* Stat cards */
        .stat-card {
            background:#fff; border-radius:14px; border:1px solid #f1f5f9;
            padding:1.25rem; transition:transform .15s, box-shadow .15s;
        }
        .stat-card:hover { transform:translateY(-2px); box-shadow:0 6px 20px rgba(0,0,0,.07); }

        /* Progress bar */
        .pbar { height:8px; border-radius:4px; background:#f1f5f9; overflow:hidden; }
        .pfill { height:100%; border-radius:4px; transition:width .6s ease; }

        /* Avatar */
        .av { display:inline-flex; align-items:center; justify-content:center;
              font-weight:700; color:#fff; border-radius:50%; flex-shrink:0; }

        /* Smooth reveal stagger */
        .stagger > * { animation: rise .35s ease both; }
        .stagger > *:nth-child(1) { animation-delay:.05s; }
        .stagger > *:nth-child(2) { animation-delay:.1s; }
        .stagger > *:nth-child(3) { animation-delay:.15s; }
        .stagger > *:nth-child(4) { animation-delay:.2s; }
        .stagger > *:nth-child(5) { animation-delay:.25s; }

        /* Empty state */
        .empty-state { text-align:center; padding:4rem 2rem; color:#94a3b8; }
        .empty-state i { font-size:3rem; margin-bottom:1rem; display:block; opacity:.3; }
        .empty-state p { font-size:.9rem; }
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
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-8">
        <div>
            <h1 class="text-3xl font-bold text-gray-900" style="font-family:var(--font-display)">Leave Requests</h1>
            <p class="text-gray-400 text-sm mt-1"><?= date('l, F j, Y') ?> · <?= htmlspecialchars($userDept) ?></p>
        </div>
        <button onclick="openModal('modal-new-leave')"
            class="flex items-center gap-2 bg-[#2563eb] text-white px-5 py-3 rounded-xl
                   text-sm font-semibold hover:bg-blue-700 transition-colors shadow-sm
                   shadow-blue-200 self-start sm:self-auto">
            <i class="fa-solid fa-plus text-xs"></i> New Leave Request
        </button>
    </div>

    <!-- ── MY BALANCE ROW ──────────────────────────────────── -->
    <?php
    $balancePct = min(100, round(($remaining / $annualAllowance) * 100));
    $takenPct   = min(100, round(($takenDays / $annualAllowance) * 100));
    $pendPct    = min(100 - $takenPct, round(($pendingDays / $annualAllowance) * 100));
    ?>
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 mb-8 stagger">

        <!-- Balance ring card -->
        <div class="stat-card flex items-center gap-6 lg:col-span-1">
            <div class="balance-ring flex-shrink-0" style="--pct:<?= $balancePct ?>">
                <div class="balance-ring-inner">
                    <span class="block text-2xl font-bold text-gray-900 leading-none"><?= $remaining ?></span>
                    <span class="text-xs text-gray-400">left</span>
                </div>
            </div>
            <div class="flex-1">
                <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-2">Annual Leave Balance</p>
                <div class="space-y-1.5">
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-500">Allowance</span>
                        <span class="font-bold text-gray-900"><?= $annualAllowance ?> days</span>
                    </div>
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-500">Taken <?= $currentYear ?></span>
                        <span class="font-semibold text-red-500"><?= $takenDays ?> days</span>
                    </div>
                    <?php if ($pendingDays > 0): ?>
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-500">Pending</span>
                        <span class="font-semibold text-amber-500"><?= $pendingDays ?> days</span>
                    </div>
                    <?php endif; ?>
                    <div class="flex justify-between text-sm border-t border-gray-100 pt-1.5 mt-1.5">
                        <span class="font-semibold text-gray-700">Remaining</span>
                        <span class="font-bold text-blue-600"><?= $remaining ?> days</span>
                    </div>
                </div>
                <!-- Progress bar -->
                <div class="mt-3 pbar">
                    <div class="pfill bg-red-400" style="width:<?= $takenPct ?>%"></div>
                </div>
                <p class="text-xs text-gray-400 mt-1"><?= $takenDays ?>/<?= $annualAllowance ?> days used</p>
            </div>
        </div>

        <!-- Quick stats -->
        <div class="grid grid-cols-3 lg:col-span-2 gap-4">
            <?php
            $myPending  = count(array_filter($myLeaves, fn($l) => $l['status'] === 'Pending'));
            $myApproved = count(array_filter($myLeaves, fn($l) => $l['status'] === 'Approved'));
            $myRejected = count(array_filter($myLeaves, fn($l) => $l['status'] === 'Rejected'));
            $onLeaveNow = !empty(array_filter($myLeaves, fn($l) =>
                $l['status'] === 'Approved' &&
                date('Y-m-d') >= $l['start_date'] &&
                date('Y-m-d') <= $l['end_date']
            ));
            $stats = [
                ['label'=>'Pending',      'val'=>$myPending,  'icon'=>'fa-clock',        'color'=>'text-amber-500',  'bg'=>'bg-amber-50'],
                ['label'=>'Approved',     'val'=>$myApproved, 'icon'=>'fa-circle-check', 'color'=>'text-green-500',  'bg'=>'bg-green-50'],
                ['label'=>'Rejected',     'val'=>$myRejected, 'icon'=>'fa-circle-xmark', 'color'=>'text-red-500',    'bg'=>'bg-red-50'],
            ];
            foreach ($stats as $s): ?>
            <div class="stat-card text-center">
                <div class="<?= $s['bg'] ?> w-10 h-10 rounded-xl flex items-center justify-center mx-auto mb-2">
                    <i class="fa-solid <?= $s['icon'] ?> <?= $s['color'] ?>"></i>
                </div>
                <p class="text-2xl font-bold text-gray-900"><?= $s['val'] ?></p>
                <p class="text-xs text-gray-400 font-medium mt-0.5"><?= $s['label'] ?></p>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($onLeaveNow): ?>
    <div class="flex items-center gap-3 bg-blue-50 border border-blue-200 text-blue-800 rounded-xl p-4 mb-5 text-sm">
        <i class="fa-solid fa-person-walking-arrow-right text-blue-500 flex-shrink-0"></i>
        <span>You are currently <strong>on approved leave</strong> today.</span>
    </div>
    <?php endif; ?>

    <!-- ── TABS ───────────────────────────────────────────── -->
    <div class="border-b border-gray-200 mb-6 overflow-x-auto">
        <div class="flex gap-0 min-w-max">
            <button class="tab-btn flex items-center gap-2 px-5 py-3.5 text-sm text-gray-500 hover:text-gray-800 active"
                    onclick="switchTab('my', this)">
                <i class="fa-solid fa-user text-xs"></i> My Requests
                <?php if ($myPending > 0): ?>
                <span class="bg-amber-400 text-amber-900 text-[10px] font-bold px-1.5 py-0.5 rounded-full"><?= $myPending ?></span>
                <?php endif; ?>
            </button>
            <button class="tab-btn flex items-center gap-2 px-5 py-3.5 text-sm text-gray-500 hover:text-gray-800"
                    onclick="switchTab('calendar', this)">
                <i class="fa-solid fa-calendar text-xs"></i> Team Calendar
            </button>
            <?php if ($canManage): ?>
            <button class="tab-btn flex items-center gap-2 px-5 py-3.5 text-sm text-gray-500 hover:text-gray-800"
                    onclick="switchTab('manage', this)">
                <i class="fa-solid fa-list-check text-xs"></i> Manage
                <?php if ($pendingCount > 0): ?>
                <span class="bg-amber-400 text-amber-900 text-[10px] font-bold px-1.5 py-0.5 rounded-full"><?= $pendingCount ?></span>
                <?php endif; ?>
            </button>
            <button class="tab-btn flex items-center gap-2 px-5 py-3.5 text-sm text-gray-500 hover:text-gray-800"
                    onclick="switchTab('summary', this)">
                <i class="fa-solid fa-chart-pie text-xs"></i> Summary
            </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- ════════════════════════════════════════
         TAB: MY REQUESTS
    ════════════════════════════════════════ -->
    <div id="tab-my" class="tab-panel active">

        <!-- Filter pills -->
        <div class="flex flex-wrap gap-2 mb-5">
            <?php foreach (['All','Pending','Approved','Rejected','Cancelled'] as $f): ?>
            <button onclick="filterMy('<?= $f ?>', this)"
                class="my-filter text-xs font-semibold px-3.5 py-1.5 rounded-full border transition-colors
                       <?= $f==='All' ? 'bg-[#0f172a] text-white border-[#0f172a]' : 'bg-white text-gray-500 border-gray-200 hover:border-gray-400' ?>">
                <?= $f ?>
            </button>
            <?php endforeach; ?>
        </div>

        <?php if (empty($myLeaves)): ?>
        <div class="empty-state">
            <i class="fa-solid fa-calendar-xmark"></i>
            <p class="font-semibold text-gray-500 text-base mb-1">No leave requests yet</p>
            <p>Click <strong>New Leave Request</strong> to submit your first one.</p>
        </div>
        <?php else: ?>
        <div class="space-y-3" id="my-leave-list">
            <?php foreach ($myLeaves as $l):
                $lt     = $leaveTypes[$l['leave_type']] ?? $leaveTypes['Annual'];
                $days   = (int)($l['total_days'] ?? 1);
                $status = strtolower($l['status']);
            ?>
            <div class="history-card my-leave-item" data-status="<?= htmlspecialchars($l['status']) ?>">
                <div class="flex items-start gap-4">
                    <!-- Type icon -->
                    <div class="<?= $lt['bg'] ?> <?= $lt['border'] ?> border w-11 h-11 rounded-xl
                                flex items-center justify-center flex-shrink-0">
                        <i class="fa-solid <?= $lt['icon'] ?> <?= $lt['color'] ?>"></i>
                    </div>

                    <!-- Info -->
                    <div class="flex-1 min-w-0">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <p class="font-semibold text-gray-900"><?= htmlspecialchars($l['leave_type']) ?> Leave</p>
                                <p class="text-sm text-gray-500 mt-0.5">
                                    <?= date('d M Y', strtotime($l['start_date'])) ?>
                                    <?php if ($l['start_date'] !== $l['end_date']): ?>
                                    → <?= date('d M Y', strtotime($l['end_date'])) ?>
                                    <?php endif; ?>
                                </p>
                            </div>
                            <div class="flex items-center gap-2.5 flex-shrink-0">
                                <div class="day-count"><?= $days ?></div>
                                <span class="sbadge <?= $status ?>"><?= htmlspecialchars($l['status']) ?></span>
                            </div>
                        </div>

                        <?php if (!empty($l['reason'])): ?>
                        <p class="text-xs text-gray-400 mt-2 italic">"<?= htmlspecialchars($l['reason']) ?>"</p>
                        <?php endif; ?>

                        <div class="flex items-center gap-4 mt-2.5 flex-wrap">
                            <span class="text-xs text-gray-400">
                                <i class="fa-solid fa-clock mr-1"></i><?= timeAgo($l['created_at']) ?>
                            </span>
                            <?php if ($l['status'] !== 'Pending' && $l['reviewer_name']): ?>
                            <span class="text-xs text-gray-400">
                                <i class="fa-solid fa-user-check mr-1"></i>
                                <?= $l['status'] === 'Approved' ? 'Approved' : 'Reviewed' ?> by
                                <strong><?= htmlspecialchars($l['reviewer_name']) ?></strong>
                            </span>
                            <?php endif; ?>
                            <?php if (!empty($l['review_comment'])): ?>
                            <span class="text-xs text-gray-500 italic">
                                <i class="fa-solid fa-comment mr-1"></i>"<?= htmlspecialchars($l['review_comment']) ?>"
                            </span>
                            <?php endif; ?>
                            <?php if ($l['status'] === 'Pending'): ?>
                            <button onclick="cancelLeave(<?= $l['id'] ?>)"
                                class="text-xs text-red-500 hover:text-red-700 font-semibold ml-auto transition-colors">
                                <i class="fa-solid fa-xmark mr-1"></i>Cancel
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div id="my-empty" class="hidden empty-state">
            <i class="fa-solid fa-filter"></i>
            <p>No requests with this status.</p>
        </div>
    </div>

    <!-- ════════════════════════════════════════
         TAB: TEAM CALENDAR
    ════════════════════════════════════════ -->
    <div id="tab-calendar" class="tab-panel">
        <div class="flex items-center justify-between mb-5">
            <div class="flex items-center gap-3">
                <button onclick="prevMonth()" class="w-9 h-9 rounded-lg border border-gray-200 flex items-center justify-center hover:bg-gray-50 transition-colors">
                    <i class="fa-solid fa-chevron-left text-sm text-gray-600"></i>
                </button>
                <h3 id="cal-month-label" class="text-base font-bold text-gray-900 min-w-[140px] text-center"></h3>
                <button onclick="nextMonth()" class="w-9 h-9 rounded-lg border border-gray-200 flex items-center justify-center hover:bg-gray-50 transition-colors">
                    <i class="fa-solid fa-chevron-right text-sm text-gray-600"></i>
                </button>
            </div>
            <div class="flex items-center gap-3 text-xs text-gray-500">
                <div class="flex items-center gap-1.5"><div class="w-3 h-3 rounded-full bg-blue-500"></div>Today</div>
                <div class="flex items-center gap-1.5"><div class="w-3 h-3 rounded-sm bg-green-100"></div>On Leave</div>
                <div class="flex items-center gap-1.5"><div class="w-3 h-3 rounded-sm bg-blue-100"></div>My Leave</div>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-gray-100 p-5 shadow-sm">
            <!-- Day headers -->
            <div class="cal-grid mb-2">
                <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $d): ?>
                <div class="text-center text-xs font-bold text-gray-400 py-1"><?= $d ?></div>
                <?php endforeach; ?>
            </div>
            <!-- Calendar cells (built by JS) -->
            <div id="cal-cells" class="cal-grid"></div>
        </div>

        <!-- Who's on leave this month -->
        <div class="mt-5">
            <h3 class="text-sm font-bold text-gray-900 mb-3">
                <i class="fa-solid fa-person-walking-arrow-right text-blue-500 mr-1.5"></i>
                Team on leave this month
            </h3>
            <div id="cal-list" class="space-y-2"></div>
        </div>

        <!-- Pass PHP leave data to JS -->
        <?php
        $calLeaves = $canManage
            ? array_filter($teamLeaves, fn($l) => $l['status'] === 'Approved')
            : array_merge(
                array_filter($myLeaves,   fn($l) => $l['status'] === 'Approved'),
                $teamLeaves
            );
        $calLeaveJs = json_encode(array_values(array_map(fn($l) => [
            'start' => $l['start_date']     ?? '',
            'end'   => $l['end_date']       ?? '',
            'name'  => $l['full_name']      ?? $userName,
            'type'  => $l['leave_type']     ?? 'Leave',
            'mine'  => isset($l['user_id']) && (int)$l['user_id'] === $userId,
        ], $calLeaves)));
        ?>
        <script>
        const leaveData = <?= $calLeaveJs ?>;
        </script>
    </div>

    <!-- ════════════════════════════════════════
         TAB: MANAGE (managers only)
    ════════════════════════════════════════ -->
    <?php if ($canManage): ?>
    <div id="tab-manage" class="tab-panel">

        <!-- Quick filter pills -->
        <div class="flex flex-wrap gap-2 mb-5">
            <?php foreach (['All','Pending','Approved','Rejected'] as $f): ?>
            <button onclick="filterManage('<?= $f ?>', this)"
                class="manage-filter text-xs font-semibold px-3.5 py-1.5 rounded-full border transition-colors
                       <?= $f==='All' ? 'bg-[#0f172a] text-white border-[#0f172a]' : 'bg-white text-gray-500 border-gray-200 hover:border-gray-400' ?>">
                <?= $f ?>
                <?php if ($f === 'Pending' && $pendingCount > 0): ?>
                <span class="ml-1 bg-amber-400 text-amber-900 rounded-full px-1.5 py-0.5 text-[10px] font-bold"><?= $pendingCount ?></span>
                <?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>

        <!-- Search -->
        <div class="relative mb-4 max-w-sm">
            <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
            <input type="text" id="manage-search" placeholder="Search employee name…"
                oninput="filterManage('', null)"
                class="w-full pl-9 pr-4 py-2.5 border border-gray-200 rounded-lg text-sm
                       focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
        </div>

        <div class="bg-white rounded-xl border border-gray-100 overflow-hidden shadow-sm">
            <div class="overflow-x-auto">
                <table class="dt">
                    <thead>
                        <tr>
                            <th>Employee</th><th>Type</th><th>From</th><th>To</th>
                            <th>Days</th><th>Reason</th><th>Status</th><th>Submitted</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="manage-tbody">
                    <?php if (empty($teamLeaves)): ?>
                    <tr><td colspan="9" class="text-center py-10 text-gray-400">No requests found.</td></tr>
                    <?php else: foreach ($teamLeaves as $l):
                        $days = (int)($l['total_days'] ?? 1);
                    ?>
                    <tr class="manage-row"
                        data-status="<?= htmlspecialchars($l['status']) ?>"
                        data-name="<?= strtolower(htmlspecialchars($l['full_name'] ?? '')) ?>">
                        <td>
                            <div class="flex items-center gap-2.5">
                                <div class="av w-8 h-8 text-xs" style="background:<?= avatarBg($l['full_name'] ?? 'U') ?>"><?= initials($l['full_name'] ?? 'U') ?></div>
                                <div>
                                    <p class="font-semibold text-gray-900 text-sm"><?= htmlspecialchars($l['full_name'] ?? '') ?></p>
                                    <p class="text-xs text-gray-400"><?= htmlspecialchars($l['department'] ?? '') ?></p>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?php $lt = $leaveTypes[$l['leave_type']] ?? $leaveTypes['Annual']; ?>
                            <span class="<?= $lt['bg'] ?> <?= $lt['color'] ?> text-xs font-semibold px-2 py-0.5 rounded-full">
                                <?= htmlspecialchars($l['leave_type']) ?>
                            </span>
                        </td>
                        <td class="text-sm font-medium"><?= date('d M Y', strtotime($l['start_date'])) ?></td>
                        <td class="text-sm font-medium"><?= date('d M Y', strtotime($l['end_date'])) ?></td>
                        <td><span class="font-bold text-gray-900"><?= $days ?></span></td>
                        <td class="max-w-[160px]">
                            <p class="text-xs text-gray-500 truncate"><?= htmlspecialchars($l['reason'] ?? '—') ?></p>
                        </td>
                        <td>
                            <span class="sbadge <?= strtolower($l['status']) ?>"><?= htmlspecialchars($l['status']) ?></span>
                        </td>
                        <td class="text-xs text-gray-400"><?= timeAgo($l['created_at']) ?></td>
                        <td class="text-right">
                            <?php if ($l['status'] === 'Pending'): ?>
                            <div class="flex gap-1.5 justify-end">
                                <button onclick="reviewLeave(<?= $l['id'] ?>, 'Approved')"
                                    class="flex items-center gap-1.5 px-2.5 py-1.5 bg-green-50 text-green-700
                                           border border-green-200 rounded-lg text-xs font-bold hover:bg-green-100 transition-colors">
                                    <i class="fa-solid fa-check"></i> Approve
                                </button>
                                <button onclick="openReject(<?= $l['id'] ?>)"
                                    class="flex items-center gap-1.5 px-2.5 py-1.5 bg-red-50 text-red-600
                                           border border-red-200 rounded-lg text-xs font-bold hover:bg-red-100 transition-colors">
                                    <i class="fa-solid fa-xmark"></i> Reject
                                </button>
                            </div>
                            <?php else: ?>
                            <span class="text-xs text-gray-300">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div id="manage-empty" class="hidden empty-state">
            <i class="fa-solid fa-filter"></i>
            <p>No requests match your filters.</p>
        </div>
    </div>

    <!-- ════════════════════════════════════════
         TAB: SUMMARY (managers only)
    ════════════════════════════════════════ -->
    <div id="tab-summary" class="tab-panel">
        <h2 class="font-bold text-gray-900 text-lg mb-5">Department Summary</h2>
        <?php if (empty($deptSummary)): ?>
        <div class="empty-state">
            <i class="fa-solid fa-chart-pie"></i>
            <p>No leave data yet.</p>
        </div>
        <?php else: ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($deptSummary as $ds): ?>
            <div class="stat-card">
                <div class="flex items-center justify-between mb-3">
                    <div class="flex items-center gap-2.5">
                        <div class="av w-10 h-10 text-sm font-bold" style="background:<?= avatarBg($ds['department']) ?>"><?= strtoupper(mb_substr($ds['department'],0,2)) ?></div>
                        <div>
                            <p class="font-bold text-gray-900"><?= htmlspecialchars($ds['department']) ?></p>
                            <p class="text-xs text-gray-400"><?= $ds['total'] ?> requests total</p>
                        </div>
                    </div>
                    <?php if ($ds['on_leave_now'] > 0): ?>
                    <span class="text-xs font-bold bg-orange-50 text-orange-700 border border-orange-200 px-2.5 py-1 rounded-full">
                        <?= $ds['on_leave_now'] ?> out now
                    </span>
                    <?php endif; ?>
                </div>
                <?php if ($ds['pending'] > 0): ?>
                <div class="flex items-center gap-2 text-xs text-amber-700 bg-amber-50 border border-amber-100 rounded-lg px-3 py-2">
                    <i class="fa-solid fa-clock flex-shrink-0"></i>
                    <span><strong><?= $ds['pending'] ?></strong> pending approval</span>
                </div>
                <?php else: ?>
                <div class="flex items-center gap-2 text-xs text-green-700 bg-green-50 border border-green-100 rounded-lg px-3 py-2">
                    <i class="fa-solid fa-circle-check flex-shrink-0"></i>
                    <span>No pending requests</span>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; // canManage ?>

</div><!-- /.max-w -->
</main>

<!-- ══════════════════════════════════════════════
     MODALS
══════════════════════════════════════════════ -->

<!-- NEW LEAVE REQUEST -->
<div class="modal-overlay" id="modal-new-leave" onclick="closeModalOutside(event,'modal-new-leave')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-start justify-between mb-6">
        <div>
            <h3 class="text-xl font-bold text-gray-900" style="font-family:var(--font-display)">New Leave Request</h3>
            <p class="text-sm text-gray-400 mt-0.5">Fill in your details below</p>
        </div>
        <button onclick="closeModal('modal-new-leave')" class="p-2 rounded-xl hover:bg-gray-100 text-gray-400 hover:text-gray-600 transition-colors">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>

    <form id="form-leave" method="POST" action="leave_actions.php" class="space-y-5">
        <input type="hidden" name="action" value="submit_leave">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">

        <!-- Leave type selector -->
        <div>
            <label class="fl mb-2">Leave Type *</label>
            <div class="grid grid-cols-2 gap-2.5" id="type-grid">
                <?php foreach ($leaveTypes as $type => $meta): ?>
                <label class="lt-card flex items-center gap-3 cursor-pointer" id="lt-<?= strtolower($type) ?>">
                    <input type="radio" name="leave_type" value="<?= $type ?>" class="hidden"
                           onchange="selectLeaveType('<?= $type ?>')">
                    <div class="<?= $meta['bg'] ?> <?= $meta['border'] ?> border w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0">
                        <i class="fa-solid <?= $meta['icon'] ?> <?= $meta['color'] ?> text-sm"></i>
                    </div>
                    <span class="text-sm font-semibold text-gray-700"><?= $type ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Date range -->
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label class="fl">Start Date *</label>
                <input type="date" name="start_date" id="leave-start" required class="fi"
                    min="<?= date('Y-m-d') ?>" onchange="calcDays()">
            </div>
            <div>
                <label class="fl">End Date *</label>
                <input type="date" name="end_date" id="leave-end" required class="fi"
                    min="<?= date('Y-m-d') ?>" onchange="calcDays()">
            </div>
        </div>

        <!-- Day count preview -->
        <div id="days-preview" class="hidden">
            <div class="flex items-center gap-3 bg-blue-50 border border-blue-100 rounded-xl px-4 py-3">
                <i class="fa-solid fa-calendar-days text-blue-500 flex-shrink-0"></i>
                <div class="flex-1">
                    <span class="text-sm text-blue-800 font-medium">
                        <strong id="days-count">0</strong> working day<span id="days-plural">s</span>
                    </span>
                    <p class="text-xs text-blue-600 mt-0.5" id="days-balance-note"></p>
                </div>
            </div>
        </div>

        <!-- Reason -->
        <div>
            <label class="fl">Reason <span class="text-gray-400 font-normal normal-case">(optional)</span></label>
            <textarea name="reason" class="fi" rows="3"
                placeholder="Briefly describe the reason for your leave…"></textarea>
        </div>

        <!-- Supporting document -->
        <div>
            <label class="fl">Supporting Document <span class="text-gray-400 font-normal normal-case">(optional)</span></label>
            <label class="flex items-center gap-3 border-2 border-dashed border-gray-200 rounded-xl p-4 cursor-pointer hover:border-blue-300 hover:bg-blue-50/30 transition-colors">
                <i class="fa-solid fa-paperclip text-gray-400"></i>
                <span id="file-label" class="text-sm text-gray-400">Click to attach a file (PDF, JPG, PNG — max 5MB)</span>
                <input type="file" name="document" id="leave-doc" class="hidden" accept=".pdf,.jpg,.jpeg,.png"
                       onchange="document.getElementById('file-label').textContent = this.files[0]?.name || 'No file chosen'">
            </label>
        </div>

        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-new-leave')"
                class="px-5 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-semibold transition-colors">
                Cancel
            </button>
            <button type="submit" id="btn-submit-leave"
                class="flex items-center gap-2 px-6 py-2.5 bg-[#2563eb] text-white rounded-xl
                       text-sm font-semibold hover:bg-blue-700 transition-colors shadow-sm shadow-blue-200">
                <span id="btn-submit-text">Submit Request</span>
                <i id="btn-submit-spin" class="fa-solid fa-circle-notch fa-spin hidden text-xs"></i>
            </button>
        </div>
    </form>
</div>
</div>

<!-- REJECT WITH COMMENT (managers) -->
<?php if ($canManage): ?>
<div class="modal-overlay" id="modal-reject" onclick="closeModalOutside(event,'modal-reject')">
<div class="modal" onclick="event.stopPropagation()" style="max-width:420px">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Reject Leave Request</h3>
        <button onclick="closeModal('modal-reject')" class="p-2 rounded-xl hover:bg-gray-100 text-gray-400 hover:text-gray-600 transition-colors">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>
    <p class="text-sm text-gray-500 mb-4">Provide a reason for rejection (optional but recommended).</p>
    <div class="space-y-4">
        <div>
            <label class="fl">Rejection Reason</label>
            <textarea id="reject-comment" class="fi" rows="3" placeholder="e.g. Critical project deadline during this period…"></textarea>
        </div>
        <div class="flex justify-end gap-2">
            <button onclick="closeModal('modal-reject')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-semibold">Cancel</button>
            <button onclick="confirmReject()"
                class="flex items-center gap-2 px-5 py-2.5 bg-red-600 text-white rounded-xl text-sm font-semibold hover:bg-red-700 transition-colors">
                <i class="fa-solid fa-xmark text-xs"></i> Confirm Rejection
            </button>
        </div>
    </div>
</div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════
     SCRIPTS
══════════════════════════════════════════════ -->
<script>
// ── Sidebar ────────────────────────────────────────────────────────────
function openSidebar()  { document.getElementById('sidebar').classList.remove('-translate-x-full'); document.getElementById('sidebar-overlay').classList.add('open'); document.body.style.overflow='hidden'; }
function closeSidebar() { document.getElementById('sidebar').classList.add('-translate-x-full'); document.getElementById('sidebar-overlay').classList.remove('open'); document.body.style.overflow=''; }
document.addEventListener('keydown', e => { if(e.key==='Escape'){ closeSidebar(); closeAllModals(); } });

// ── Tabs ───────────────────────────────────────────────────────────────
function switchTab(id, btn) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-'+id).classList.add('active');
    btn.classList.add('active');
    if (id === 'calendar') buildCalendar();
}

// ── Modals ─────────────────────────────────────────────────────────────
function openModal(id)  { document.getElementById(id).classList.add('open'); document.body.style.overflow='hidden'; }
function closeModal(id) { document.getElementById(id).classList.remove('open'); document.body.style.overflow=''; }
function closeAllModals() { document.querySelectorAll('.modal-overlay').forEach(m=>m.classList.remove('open')); document.body.style.overflow=''; }
function closeModalOutside(e,id) { if(e.target.id===id) closeModal(id); }

// ── Toast ──────────────────────────────────────────────────────────────
function showToast(msg, type='success') {
    const t=document.getElementById('toast'), ic=document.getElementById('toast-icon');
    document.getElementById('toast-msg').textContent=msg;
    ic.className = type==='success'?'fa-solid fa-circle-check':type==='error'?'fa-solid fa-circle-exclamation':'fa-solid fa-circle-info';
    t.className=`show ${type}`;
    clearTimeout(t._t); t._t=setTimeout(()=>t.classList.remove('show'),3500);
}

// ── Leave type selector ────────────────────────────────────────────────
function selectLeaveType(type) {
    document.querySelectorAll('.lt-card').forEach(c=>c.classList.remove('selected'));
    document.getElementById('lt-'+type.toLowerCase()).classList.add('selected');
}

// ── Day counter ────────────────────────────────────────────────────────
const annualAllowance = <?= $annualAllowance ?>;
const takenDays       = <?= $takenDays ?>;

function calcDays() {
    const s = document.getElementById('leave-start').value;
    const e = document.getElementById('leave-end').value;
    if (!s || !e || e < s) { document.getElementById('days-preview').classList.add('hidden'); return; }
    // Count workdays
    let days=0, cur=new Date(s), end=new Date(e);
    while(cur<=end){ const d=cur.getDay(); if(d!==0&&d!==6) days++; cur.setDate(cur.getDate()+1); }
    const remaining = annualAllowance - takenDays - days;
    document.getElementById('days-count').textContent=days;
    document.getElementById('days-plural').textContent=days===1?'':'s';
    const note = document.getElementById('days-balance-note');
    if (remaining < 0) {
        note.textContent = `⚠ ${Math.abs(remaining)} day(s) over your annual balance`;
        note.className='text-xs text-red-600 mt-0.5';
    } else {
        note.textContent = `${remaining} day(s) remaining after this request`;
        note.className='text-xs text-blue-600 mt-0.5';
    }
    // Keep end date min in sync
    document.getElementById('leave-end').min = s;
    document.getElementById('days-preview').classList.remove('hidden');
}

// ── Submit leave (AJAX) ────────────────────────────────────────────────
document.getElementById('form-leave').addEventListener('submit', async function(e) {
    e.preventDefault();
    // Validate leave type selected
    const selectedType = document.querySelector('input[name="leave_type"]:checked');
    if (!selectedType) { showToast('Please select a leave type.','error'); return; }

    const btn  = document.getElementById('btn-submit-leave');
    const txt  = document.getElementById('btn-submit-text');
    const spin = document.getElementById('btn-submit-spin');
    btn.disabled=true; txt.textContent='Submitting…'; spin.classList.remove('hidden');

    try {
        const fd=new FormData(this);
        const res=await fetch('leave_actions.php',{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd});
        const data=await res.json();
        if(data.success){
            showToast('Leave request submitted!','success');
            closeModal('modal-new-leave');
            setTimeout(()=>location.reload(),1200);
        } else {
            showToast(data.error||'Failed.','error');
            btn.disabled=false; txt.textContent='Submit Request'; spin.classList.add('hidden');
        }
    } catch { showToast('Server error.','error'); btn.disabled=false; txt.textContent='Submit Request'; spin.classList.add('hidden'); }
});

// ── Cancel leave (employee) ────────────────────────────────────────────
async function cancelLeave(id) {
    if(!confirm('Cancel this leave request?')) return;
    try {
        const res=await fetch('leave_actions.php',{
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'cancel_leave',id,csrf_token:'<?= htmlspecialchars($csrf) ?>'})
        });
        const data=await res.json();
        data.success?(showToast('Request cancelled.','info'),setTimeout(()=>location.reload(),900)):showToast(data.error||'Failed.','error');
    } catch { showToast('Server error.','error'); }
}

// ── Approve / reject (managers) ────────────────────────────────────────
async function reviewLeave(id, status, comment='') {
    try {
        const res=await fetch('leave_actions.php',{
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'review_leave',id,status,comment,csrf_token:'<?= htmlspecialchars($csrf) ?>'})
        });
        const data=await res.json();
        data.success?(showToast(`Leave ${status.toLowerCase()}.`,status==='Approved'?'success':'info'),setTimeout(()=>location.reload(),900)):showToast(data.error||'Failed.','error');
    } catch { showToast('Server error.','error'); }
}

let _rejectId=null;
function openReject(id) { _rejectId=id; document.getElementById('reject-comment').value=''; openModal('modal-reject'); }
function confirmReject() {
    const comment=document.getElementById('reject-comment').value.trim();
    closeModal('modal-reject');
    reviewLeave(_rejectId,'Rejected',comment);
}

// ── Filters ────────────────────────────────────────────────────────────
let _myFilter='All', _manageFilter='All';
function filterMy(status, btn) {
    _myFilter=status;
    document.querySelectorAll('.my-filter').forEach(b=>{
        b.classList.remove('bg-[#0f172a]','text-white','border-[#0f172a]');
        b.classList.add('bg-white','text-gray-500','border-gray-200');
    });
    if(btn){ btn.classList.add('bg-[#0f172a]','text-white','border-[#0f172a]'); btn.classList.remove('bg-white','text-gray-500','border-gray-200'); }
    const rows=document.querySelectorAll('.my-leave-item');
    let v=0;
    rows.forEach(r=>{ const show=status==='All'||r.dataset.status===status; r.style.display=show?'':'none'; if(show)v++; });
    document.getElementById('my-empty').classList.toggle('hidden',v>0);
}

function filterManage(status, btn) {
    if(btn) {
        _manageFilter=status;
        document.querySelectorAll('.manage-filter').forEach(b=>{
            b.classList.remove('bg-[#0f172a]','text-white','border-[#0f172a]');
            b.classList.add('bg-white','text-gray-500','border-gray-200');
        });
        btn.classList.add('bg-[#0f172a]','text-white','border-[#0f172a]'); btn.classList.remove('bg-white','text-gray-500','border-gray-200');
    }
    const q=document.getElementById('manage-search')?.value.toLowerCase()||'';
    const rows=document.querySelectorAll('.manage-row');
    let v=0;
    rows.forEach(r=>{
        const show=(_manageFilter==='All'||r.dataset.status===_manageFilter)&&(!q||r.dataset.name.includes(q));
        r.style.display=show?'':'none'; if(show)v++;
    });
    const empty=document.getElementById('manage-empty');
    if(empty) empty.classList.toggle('hidden',v>0);
}

// ── Mini calendar ──────────────────────────────────────────────────────
let calYear = new Date().getFullYear();
let calMonth = new Date().getMonth(); // 0-indexed

const MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];

function buildCalendar() {
    const label = document.getElementById('cal-month-label');
    const cells = document.getElementById('cal-cells');
    const list  = document.getElementById('cal-list');
    if(!label||!cells) return;

    label.textContent = `${MONTHS[calMonth]} ${calYear}`;

    const today = new Date(); today.setHours(0,0,0,0);
    const firstDay = new Date(calYear, calMonth, 1);
    const lastDay  = new Date(calYear, calMonth+1, 0);

    // Monday-based: getDay() 0=Sun → shift
    let startDow = firstDay.getDay(); // 0=Sun
    if (startDow === 0) startDow = 7; // Make Sunday = 7
    const blanks = startDow - 1;

    // Build set of leave dates for this month
    const leaveDates = {}; // date-str → [{name,type,mine}]
    leaveData.forEach(l => {
        let cur = new Date(l.start); const end = new Date(l.end);
        while (cur <= end) {
            const key = cur.toISOString().slice(0,10);
            if (!leaveDates[key]) leaveDates[key] = [];
            leaveDates[key].push(l);
            cur.setDate(cur.getDate()+1);
        }
    });

    // Render blanks + days
    cells.innerHTML = '';
    for (let i=0; i<blanks; i++) {
        const d=document.createElement('div'); d.className='cal-cell other-month'; cells.appendChild(d);
    }
    for (let day=1; day<=lastDay.getDate(); day++) {
        const d = document.createElement('div');
        const dateStr = `${calYear}-${String(calMonth+1).padStart(2,'0')}-${String(day).padStart(2,'0')}`;
        const thisDate = new Date(calYear, calMonth, day);
        const dow = thisDate.getDay();
        const isWeekend = dow===0||dow===6;
        const isToday = thisDate.getTime()===today.getTime();
        const leaves = leaveDates[dateStr]||[];
        const myLeave = leaves.find(l=>l.mine);
        const otherLeave = leaves.filter(l=>!l.mine);

        d.textContent = day;
        d.className='cal-cell';
        if (isToday) d.classList.add('today');
        else if (myLeave) d.classList.add('has-leave');
        else if (otherLeave.length > 0) d.classList.add('on-leave');
        else if (isWeekend) d.classList.add('weekend');

        if (leaves.length > 0) {
            d.title = leaves.map(l=>`${l.name} (${l.type})`).join('\n');
            d.style.cursor='pointer';
        }
        cells.appendChild(d);
    }

    // Who's on leave this month
    const monthLeaves = [];
    leaveData.forEach(l => {
        const s=new Date(l.start), e=new Date(l.end);
        const ms=new Date(calYear,calMonth,1), me=new Date(calYear,calMonth+1,0);
        if(s<=me && e>=ms) monthLeaves.push(l);
    });

    if (!list) return;
    if (monthLeaves.length === 0) {
        list.innerHTML = '<p class="text-sm text-gray-400 italic">Nobody on approved leave this month.</p>';
        return;
    }
    list.innerHTML = monthLeaves.map(l => `
        <div class="flex items-center gap-3 p-3 bg-white rounded-xl border border-gray-100">
            <div style="width:36px;height:36px;border-radius:50%;background:${avatarBgJs(l.name)};display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.8rem;color:#fff;flex-shrink:0">${initialsJs(l.name)}</div>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-gray-900">${escHtml(l.name)}</p>
                <p class="text-xs text-gray-400">${l.type} · ${fmtDate(l.start)}${l.start!==l.end?' → '+fmtDate(l.end):''}</p>
            </div>
            ${l.mine ? '<span class="text-xs font-semibold text-blue-600 bg-blue-50 px-2 py-0.5 rounded-full border border-blue-100">You</span>' : ''}
        </div>
    `).join('');
}

function prevMonth() { calMonth--; if(calMonth<0){calMonth=11;calYear--;} buildCalendar(); }
function nextMonth() { calMonth++; if(calMonth>11){calMonth=0;calYear++;} buildCalendar(); }

// JS helpers matching PHP helpers
function initialsJs(n) { const w=(n||'').trim().split(/\s+/); return w.slice(0,2).map(x=>x[0]||'').join('').toUpperCase()||'U'; }
const _bgColors=['#3b82f6','#6366f1','#8b5cf6','#ec4899','#10b981','#f59e0b','#06b6d4','#f97316'];
function avatarBgJs(n) { let h=0; for(let i=0;i<(n||'').length;i++) h=((h<<5)-h)+n.charCodeAt(i); return _bgColors[Math.abs(h)%_bgColors.length]; }
function fmtDate(s) { const d=new Date(s); return d.toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'}); }
function escHtml(s) { return (s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
</script>

</body>
</html>