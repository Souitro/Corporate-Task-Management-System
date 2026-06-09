<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Souitro - Enterprise TMS</title>
    <link rel="icon" type="image/png" href="img/icon.png">

    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.9/dist/chart.umd.min.js"></script>
    <!-- TailwindCSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Lucide Icons -->
    <link href="https://resource.trickle.so/vendor_lib/unpkg/lucide-static@0.516.0/font/lucide.css" rel="stylesheet">

    <style type="text/tailwindcss">
    @layer theme {
        :root {
            --primary: #0f172a;
            --accent: #3b82f6;
            --subsecondary: #970505;
            --subsecondary1: #dc2626;
            --sidebar-w: 280px;
        }
    }
    @layer components {
        .glass-panel {
            @apply bg-white rounded-xl border border-gray-100 shadow-sm;
        }
        .btn-primary {
            @apply bg-[var(--primary)] text-white px-4 py-2 rounded-lg hover:bg-opacity-90 transition-all font-medium;
        }
        .btn-secondary {
            @apply bg-white border border-gray-200 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-50 transition-all font-medium;
        }
    }
    @keyframes fade-in {
        from { opacity: 0; transform: scale(0.95); }
        to { opacity: 1; transform: scale(1); }
    }
    .animate-fade-in {
        animation: fade-in 0.2s ease-out forwards;
    }
    </style>
</head>

<body>

<?php
// Always start session first
if (session_status() === PHP_SESSION_NONE) {
    ob_start();
    session_start();
}

// Redirect if not logged in
if (!isset($_SESSION["user_id"]) || !isset($_SESSION["user_email"]) || !isset($_SESSION["is_active"]) || !isset($_SESSION["department"])) {
    header("Location: ../index.html");
    exit;
}

// Pull user info from session
$userId    = $_SESSION["user_id"];
$userEmail = $_SESSION["user_email"];
$userIsActive = $_SESSION["is_active"];
$userDepartment = $_SESSION["department"];
$userRole  = $_SESSION["role"] ?? null;
$userAvg  = $_SESSION['avatar'] ?? null;
$userName = $_SESSION['name']   ?? null;

// Optional: richer info
$currentUser = [
    "name"   => $userName,
    "user_email"   => $userEmail,
    "role"   => $userRole,
    "is_active"=> $userIsActive,
    "avatar" => $_SESSION["avatar"] ?? null,
];

// Current page name
$currentPage = basename($_SERVER['PHP_SELF']);

// Navigation items
$navItems = [
    ["label" => "Overview",         "icon" => "fa-solid fa-house",            "href" => "dashboard.php",      "roles" => ["all"]],
    ["label" => "Tasks",            "icon" => "fa-solid fa-list-check",       "href" => "TasksModule.php",    "roles" => ["all"]],
    ["label" => "Calendar",         "icon" => "fa-solid fa-calendar-days",    "href" => "CalendarModule.php", "roles" => ["all"]],
    ["label" => "Meetings",         "icon" => "fa-solid fa-video",            "href" => "MeetingsModule.php", "roles" => ["all"]],
    ["label" => "Messages",         "icon" => "fa-solid fa-message",          "href" => "ChatModule.php",     "roles" => ["all"]],
    ["label" => "Documents",        "icon" => "fa-solid fa-folder",           "href" => "DocumentsModule.php","roles" => ["all"]],
    ["label" => "Leave Management", "icon" => "fa-solid fa-calendar",         "href" => "LeaveModule.php",    "roles" => ["all"]],
    ["label" => "HR Portal",        "icon" => "fa-solid fa-users",            "href" => "HR-Module.php",      "roles" => ["Admin","HR","Management"]],
    ["label" => "Admin Panel",      "icon" => "fa-solid fa-shield-halved",    "href" => "AdminPanel.php",     "roles" => ["Admin"]],
];

// Filter navigation based on role
$filteredNav = array_filter($navItems, function ($item) use ($currentUser) {
    return in_array("all", $item["roles"]) || in_array($currentUser["role"], $item["roles"]);
});

ob_end_flush();
?>

<!-- Mobile hamburger button -->
<button id="sidebarToggle"
    aria-label="Toggle menu"
    onclick="toggleSidebar()"
    style="position:fixed;top:14px;left:14px;z-index:60;
           display:flex;align-items:center;justify-content:center;
           width:38px;height:38px;border-radius:9px;
           background:#0f172a;border:none;cursor:pointer;
           box-shadow:0 2px 8px rgba(0,0,0,.25);"
    class="lg:hidden">
    <i class="fa-solid fa-bars" style="color:#fff;font-size:.9rem;"></i>
</button>

<!-- Mobile overlay -->
<div id="sidebarOverlay"
     onclick="closeSidebar()"
     style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);
            z-index:35;backdrop-filter:blur(2px);"></div>

<!-- ════════════════════════════════════════
     SIDEBAR
════════════════════════════════════════ -->
<aside id="sidebar"
    class="fixed left-0 top-0 h-full w-64 bg-[#0f172a] text-gray-300
           flex flex-col z-40 -translate-x-full lg:translate-x-0"
    style="transition:transform .25s ease;">

    <div class="h-16 flex items-center px-5 border-b border-white/10 flex-shrink-0 gap-3">
        <div class="w-9 h-9 rounded-lg overflow-hidden border border-white/20 flex-shrink-0">
            <img src="img/icon.png" alt="Logo" class="w-full h-full object-cover">
        </div>
        <span class="text-white font-bold text-base tracking-wide">Enterprise One</span>
    </div>

    <nav class="flex-1 py-4 px-3 space-y-0.5 overflow-y-auto">
        <?php foreach ($navItems as $item):
            $active = ($currentPage === basename($item['href'])); ?>
        <a href="<?= htmlspecialchars($item['href']) ?>"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium
                  transition-colors group <?= $active ? 'bg-[#3b82f6] text-white' : 'text-gray-400 hover:bg-white/10 hover:text-white' ?>"
           <?= $active ? 'aria-current="page"' : '' ?>>
            <i class="<?= $item['icon'] ?> w-5 text-center text-base
                      <?= $active ? 'text-white' : 'text-gray-500 group-hover:text-white' ?> transition-colors"></i>
            <span class="truncate"><?= $item['label'] ?></span>
            <?php if ($item['label'] === 'Admin Panel' && $active): ?>
            <span class="ml-auto admin-badge">GOD</span>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>
    </nav>

    <div class="p-4 border-t border-white/10 flex-shrink-0">
        <div class="flex items-center gap-3 mb-3">
            <?php if ($userAvg && file_exists(__DIR__ . '/' . $userAvg)): ?>
                <img src="<?= htmlspecialchars($userAvg ) ?>" class="w-10 h-10 rounded-full border border-gray-600 object-cover flex-shrink-0">
            <?php else: ?>
                <div class="av w-10 h-10 bg-gradient-to-br from-red-500 to-orange-500 text-sm"><?= htmlspecialchars($adminInitials) ?></div>
            <?php endif; ?>
            <div class="overflow-hidden flex-1">
                <p class="text-sm font-semibold text-white truncate"><?= htmlspecialchars($userName) ?></p>
                <p class="text-xs text-red-400 font-semibold"><?= htmlspecialchars($userEmail) ?></p>
                <p class="text-xs text-grey-400 font-semibold"><?= htmlspecialchars($userRole) ?></p>
            </div>
        </div>
        <a href="../logout.php" onclick="return confirm('Sign out?')"
           class="flex items-center gap-2 w-full px-3 py-2 rounded-lg text-sm text-gray-400
                  hover:bg-red-500/10 hover:text-red-400 transition-colors group">
            <i class="fa-solid fa-right-from-bracket text-gray-500 group-hover:text-red-400 transition-colors"></i>
            Sign out
        </a>
    </div>
</aside>

<style>
/* Sidebar responsive helpers */
@media (min-width: 1024px) {
    #sidebarToggle { display: none !important; }
}
/* Push main content on large screens */
@media (min-width: 1024px) {
    body > .page-wrapper,
    .dashboard-main,
    .main-content-area {
        margin-left: 256px;
    }
}
</style>

<script>
function toggleSidebar() {
    var s = document.getElementById('sidebar');
    var o = document.getElementById('sidebarOverlay');
    var open = s.style.transform === 'translateX(0px)' || s.classList.contains('sidebar-open');
    if (open) {
        closeSidebar();
    } else {
        s.style.transform = 'translateX(0px)';
        s.classList.add('sidebar-open');
        o.style.display = 'block';
        document.body.style.overflow = 'hidden';
    }
}
function closeSidebar() {
    var s = document.getElementById('sidebar');
    var o = document.getElementById('sidebarOverlay');
    s.style.transform = '';
    s.classList.remove('sidebar-open');
    o.style.display = 'none';
    document.body.style.overflow = '';
}
// Auto-close sidebar on nav link click (mobile)
document.addEventListener('DOMContentLoaded', function() {
    var links = document.querySelectorAll('#sidebar a[href]');
    links.forEach(function(link) {
        link.addEventListener('click', function() {
            if (window.innerWidth < 1024) closeSidebar();
        });
    });
});
</script>
