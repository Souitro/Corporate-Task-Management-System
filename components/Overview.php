<?php
// Dashboard.php
include '../utils/db.php';
// session and user vars already set by dashboard.php which includes Overview.php
$userId         = (int)($_SESSION['user_id']    ?? 0);
$userEmail      = $_SESSION['user_email']        ?? '';
$userDepartment = $_SESSION['department']        ?? '';
$userRole       = $_SESSION['role']              ?? '';
$userName       = $_SESSION['name']              ?? $userEmail;

if (!$userId || !$userEmail) {
    header("Location: ../index.html");
    exit;
}

$isAdmin = ($userRole === "Admin");
$isHR    = ($userRole === "HR");
$today   = date("Y-m-d");

// ── Task counts by status (dynamic ENUM) ─────────────────
$taskCounts = [];
$enumResult = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
if ($enumResult && $enumRow = $enumResult->fetch_assoc()) {
    preg_match("/^enum\((.*)\)$/", $enumRow['Type'], $matches);
    $statuses = isset($matches[1]) ? str_getcsv($matches[1], ',', "'") : [];
} else {
    $statuses = ['To do', 'In Progress', 'Done']; // safe fallback
}

foreach ($statuses as $status) {
    if ($isAdmin || $isHR) {
        $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM tasks WHERE status = ?");
        if ($stmt) { $stmt->bind_param("s", $status); }
    } else {
        $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM tasks WHERE status = ? AND department = ?");
        if ($stmt) { $stmt->bind_param("ss", $status, $userDepartment); }
    }
    if ($stmt) {
        $stmt->execute();
        $taskCounts[$status] = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0);
    } else {
        $taskCounts[$status] = 0;
    }
}

// ── Meetings today ────────────────────────────────────────
if ($isAdmin || $isHR) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM meetings WHERE DATE(startTime) = ?");
    if ($stmt) { $stmt->bind_param("s", $today); }
} else {
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM meetings WHERE DATE(startTime) = ? AND department = ?");
    if ($stmt) { $stmt->bind_param("ss", $today, $userDepartment); }
}
$meetingsToday = 0;
if ($stmt) {
    $stmt->execute();
    $meetingsToday = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0);
}

// ── Unread messages (from chat, not events) ───────────────
// Counts unread channel messages for this user
$unreadMessages = 0;
$unreadStmt = $conn->prepare("
    SELECT COALESCE(SUM(
        (SELECT COUNT(*) FROM chats_messages m
         WHERE m.conversation_id = c.id
           AND m.is_deleted = 0
           AND m.created_at > COALESCE(cm.last_read_at, '2000-01-01'))
    ), 0) AS total
    FROM channels c
    JOIN channel_members cm ON cm.channel_id = c.id AND cm.user_id = ?
    WHERE c.is_archived = 0
");
if ($unreadStmt) {
    $unreadStmt->bind_param("i", $userId);
    $unreadStmt->execute();
    $unreadMessages = (int)($unreadStmt->get_result()->fetch_assoc()['total'] ?? 0);
}

// ── Hours tracked today (from meetings) ──────────────────
if ($isAdmin || $isHR) {
    $stmt = $conn->prepare("
        SELECT SUM(TIMESTAMPDIFF(MINUTE, startTime, endTime)) AS minutes
        FROM meetings WHERE DATE(startTime) = ?
          AND endTime IS NOT NULL AND endTime > startTime
    ");
    if ($stmt) { $stmt->bind_param("s", $today); }
} else {
    $stmt = $conn->prepare("
        SELECT SUM(TIMESTAMPDIFF(MINUTE, startTime, endTime)) AS minutes
        FROM meetings WHERE DATE(startTime) = ?
          AND endTime IS NOT NULL AND endTime > startTime
          AND department = ?
    ");
    if ($stmt) { $stmt->bind_param("ss", $today, $userDepartment); }
}
$hoursTracked = 0;
if ($stmt) {
    $stmt->execute();
    $minutes = (int)($stmt->get_result()->fetch_assoc()['minutes'] ?? 0);
    $hoursTracked = round($minutes / 60, 1);
}

// ── Department activity — from recent tasks (events table optional) ─────
$activityRows = [];
$eventsTableExists = $conn->query("SHOW TABLES LIKE 'events'")->num_rows > 0;
if ($eventsTableExists) {
    if ($isAdmin || $isHR) {
        $stmt = $conn->prepare("
            SELECT title, description, department, event_date, event_time
            FROM events ORDER BY event_date DESC, event_time DESC LIMIT 5
        ");
    } else {
        $stmt = $conn->prepare("
            SELECT title, description, department, event_date, event_time
            FROM events WHERE department=? ORDER BY event_date DESC, event_time DESC LIMIT 5
        ");
        if ($stmt) $stmt->bind_param("s", $userDepartment);
    }
    if ($stmt) { $stmt->execute(); $activityRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); }
} else {
    // Fallback: show recent tasks as activity
    if ($isAdmin || $isHR) {
        $stmt = $conn->prepare("
            SELECT t.title,
                   CONCAT(t.priority, ' priority · ', t.status) AS description,
                   t.department,
                   DATE(t.created_at) AS event_date,
                   TIME(t.created_at) AS event_time
            FROM tasks t ORDER BY t.created_at DESC LIMIT 5
        ");
    } else {
        $stmt = $conn->prepare("
            SELECT t.title,
                   CONCAT(t.priority, ' priority · ', t.status) AS description,
                   t.department,
                   DATE(t.created_at) AS event_date,
                   TIME(t.created_at) AS event_time
            FROM tasks t
            WHERE FIND_IN_SET(?, COALESCE(t.visibleDepartments,''))>0
               OR t.department=?
            ORDER BY t.created_at DESC LIMIT 5
        ");
        if ($stmt) $stmt->bind_param("ss", $userDepartment, $userDepartment);
    }
    if ($stmt) { $stmt->execute(); $activityRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); }
}

// ── Today's schedule ──────────────────────────────────────
if ($isAdmin || $isHR) {
    $stmt = $conn->prepare("
        SELECT title, startTime, endTime, type, participants
        FROM meetings WHERE DATE(startTime) = ?
        ORDER BY startTime ASC
        LIMIT 8
    ");
    if ($stmt) { $stmt->bind_param("s", $today); }
} else {
    $stmt = $conn->prepare("
        SELECT title, startTime, endTime, type, participants
        FROM meetings WHERE DATE(startTime) = ?
          AND department = ?
        ORDER BY startTime ASC
        LIMIT 8
    ");
    if ($stmt) { $stmt->bind_param("ss", $today, $userDepartment); }
}
$scheduleRows = [];
if ($stmt) {
    $stmt->execute();
    $scheduleRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ── Task pipeline counts ──────────────────────────────────
$todoCount  = (int)($taskCounts['To do']      ?? $taskCounts['todo']      ?? 0);
$inProg     = (int)($taskCounts['In Progress'] ?? $taskCounts['in_progress'] ?? 0);
$doneCount  = (int)($taskCounts['Done']        ?? $taskCounts['done']       ?? 0);
$totalTasks = array_sum($taskCounts) ?: 1; // avoid div-by-zero

// Display name fallback
$displayName = $userName ?? $userEmail;
?>

<div class="p-6 space-y-6">

    <!-- ── Welcome ───────────────────────────────────────── -->
    <div class="flex items-center justify-between flex-wrap gap-4">
        <div>
            <h2 class="text-2xl font-bold text-gray-900">
                Good <?= date('H') < 12 ? 'morning' : (date('H') < 17 ? 'afternoon' : 'evening') ?>,
                <span class="text-[var(--accent)]"><?= htmlspecialchars($displayName) ?></span> 👋
            </h2>
            <p class="text-gray-500 text-sm mt-1">
                <?= date('l, F j, Y') ?> ·
                <?= $userDepartment ? htmlspecialchars($userDepartment).' · ' : '' ?>
                <?= htmlspecialchars($userRole) ?>
            </p>
        </div>
        <div class="flex space-x-3">
            <button onclick="openTaskModal()"
                class="px-4 py-2 bg-[var(--primary)] text-white rounded-lg text-sm font-medium hover:opacity-90 flex items-center gap-2 transition-all shadow-sm">
                <i class="fa-solid fa-plus text-xs"></i> New Task
            </button>
            <button onclick="openMeetingModal()"
                class="px-4 py-2 bg-white border border-gray-300 text-gray-700 rounded-lg text-sm font-medium hover:bg-gray-50 flex items-center gap-2 transition-all">
                <i class="fa-regular fa-calendar-plus text-xs"></i> Schedule Meeting
            </button>
        </div>
    </div>

    <!-- ── Stat cards ────────────────────────────────────── -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">

        <div class="glass-panel p-5 flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-blue-50 flex items-center justify-center flex-shrink-0">
                <i class="fa-regular fa-circle-check text-blue-600 text-xl"></i>
            </div>
            <div>
                <p class="text-sm text-gray-500">Tasks To Do</p>
                <p class="text-2xl font-bold text-gray-900"><?= $todoCount ?></p>
                <?php if ($totalTasks > 0): ?>
                <div class="w-24 h-1.5 bg-gray-100 rounded-full mt-1 overflow-hidden">
                    <div class="h-full bg-blue-400 rounded-full" style="width:<?= min(100,round($todoCount/$totalTasks*100)) ?>%"></div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="glass-panel p-5 flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-purple-50 flex items-center justify-center flex-shrink-0">
                <i class="fa-solid fa-video text-purple-600 text-xl"></i>
            </div>
            <div>
                <p class="text-sm text-gray-500">Meetings Today</p>
                <p class="text-2xl font-bold text-gray-900"><?= $meetingsToday ?></p>
                <p class="text-xs text-gray-400 mt-0.5"><?= $meetingsToday === 0 ? 'None scheduled' : ($meetingsToday === 1 ? '1 meeting' : $meetingsToday.' meetings') ?></p>
            </div>
        </div>

        <div class="glass-panel p-5 flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-orange-50 flex items-center justify-center flex-shrink-0">
                <i class="fa-regular fa-comment text-orange-600 text-xl"></i>
            </div>
            <div>
                <p class="text-sm text-gray-500">Unread Messages</p>
                <p class="text-2xl font-bold text-gray-900"><?= $unreadMessages ?></p>
                <?php if ($unreadMessages > 0): ?>
                <p class="text-xs text-orange-500 font-semibold mt-0.5">Needs attention</p>
                <?php else: ?>
                <p class="text-xs text-green-500 font-semibold mt-0.5">All caught up!</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="glass-panel p-5 flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-green-50 flex items-center justify-center flex-shrink-0">
                <i class="fa-regular fa-clock text-green-600 text-xl"></i>
            </div>
            <div>
                <p class="text-sm text-gray-500">Hours in Meetings</p>
                <p class="text-2xl font-bold text-gray-900"><?= $hoursTracked ?><span class="text-sm font-normal text-gray-400">h</span></p>
                <p class="text-xs text-gray-400 mt-0.5">Today</p>
            </div>
        </div>

    </div>

    <!-- ── Task pipeline bar ──────────────────────────────── -->
    <?php if (array_sum($taskCounts) > 0): ?>
    <div class="glass-panel p-5">
        <div class="flex items-center justify-between mb-3">
            <h3 class="font-bold text-gray-900 text-sm">Task Pipeline</h3>
            <span class="text-xs text-gray-400"><?= array_sum($taskCounts) ?> total tasks</span>
        </div>
        <div class="flex h-2.5 rounded-full overflow-hidden gap-0.5">
            <?php foreach ($taskCounts as $status => $count):
                if (!$count) continue;
                $pct = round($count / array_sum($taskCounts) * 100);
                $colors = ['To do'=>'bg-gray-300','In Progress'=>'bg-blue-500','Done'=>'bg-green-500',
                           'todo'=>'bg-gray-300','in_progress'=>'bg-blue-500','done'=>'bg-green-500',
                           'Blocked'=>'bg-red-400','Review'=>'bg-amber-400'];
                $bg = $colors[$status] ?? 'bg-purple-400';
            ?>
            <div class="<?= $bg ?> rounded-full transition-all" style="width:<?= $pct ?>%" title="<?= htmlspecialchars($status) ?>: <?= $count ?>"></div>
            <?php endforeach; ?>
        </div>
        <div class="flex flex-wrap gap-4 mt-3">
            <?php foreach ($taskCounts as $status => $count):
                $colors = ['To do'=>'bg-gray-300','In Progress'=>'bg-blue-500','Done'=>'bg-green-500',
                           'todo'=>'bg-gray-300','in_progress'=>'bg-blue-500','done'=>'bg-green-500',
                           'Blocked'=>'bg-red-400','Review'=>'bg-amber-400'];
                $bg = $colors[$status] ?? 'bg-purple-400';
            ?>
            <div class="flex items-center gap-1.5 text-xs text-gray-600">
                <div class="w-2.5 h-2.5 rounded-full <?= $bg ?>"></div>
                <?= htmlspecialchars($status) ?> <span class="font-bold text-gray-900">(<?= $count ?>)</span>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── Activity + Schedule ───────────────────────────── -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

        <!-- Department Activity -->
        <div class="lg:col-span-2 glass-panel p-6">
            <h3 class="font-bold text-gray-900 mb-4 flex items-center gap-2">
                <i class="fa-solid fa-bolt text-[var(--accent)] text-sm"></i>
                Department Activity
            </h3>
            <div class="space-y-4">
                <?php if (empty($activityRows)): ?>
                <div class="text-center py-8 text-gray-400">
                    <i class="fa-regular fa-calendar-xmark text-3xl mb-2 block"></i>
                    <p class="text-sm">No recent activity</p>
                </div>
                <?php else: ?>
                <?php foreach ($activityRows as $row):
                    // Safe time display — event_time can be null
                    $timeDisplay = !empty($row['event_time']) && $row['event_time'] !== '00:00:00'
                        ? date('g:i A', strtotime($row['event_time']))
                        : date('M j', strtotime($row['event_date']));
                    $deptColor = match($row['department'] ?? '') {
                        'IT'         => 'bg-blue-100 text-blue-700',
                        'HR'         => 'bg-purple-100 text-purple-700',
                        'Finance'    => 'bg-green-100 text-green-700',
                        'Sales'      => 'bg-orange-100 text-orange-700',
                        'Operations' => 'bg-indigo-100 text-indigo-700',
                        default      => 'bg-gray-100 text-gray-600',
                    };
                    $initial = strtoupper(mb_substr($row['department'] ?? 'A', 0, 1));
                ?>
                <div class="flex items-start gap-3 pb-4 border-b border-gray-100 last:border-0 last:pb-0">
                    <div class="w-8 h-8 rounded-full <?= $deptColor ?> flex items-center justify-center flex-shrink-0 font-bold text-xs">
                        <?= $initial ?>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm text-gray-800">
                            <span class="font-semibold"><?= htmlspecialchars($row['department'] ?? 'General') ?></span>
                            — <?= htmlspecialchars($row['title']) ?>
                        </p>
                        <?php if (!empty($row['description'])): ?>
                        <p class="text-xs text-gray-500 mt-0.5 truncate">
                            <?= htmlspecialchars($row['description']) ?>
                        </p>
                        <?php endif; ?>
                        <p class="text-xs text-gray-400 mt-0.5"><?= $timeDisplay ?></p>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Today's Schedule -->
        <div class="glass-panel p-6">
            <h3 class="font-bold text-gray-900 mb-4 flex items-center gap-2">
                <i class="fa-regular fa-clock text-[var(--accent)] text-sm"></i>
                Today's Schedule
            </h3>
            <div class="space-y-3">
                <?php if (empty($scheduleRows)): ?>
                <div class="text-center py-8 text-gray-400">
                    <i class="fa-solid fa-mug-hot text-3xl mb-2 block"></i>
                    <p class="text-sm">No meetings today</p>
                    <p class="text-xs mt-1">Enjoy the free time!</p>
                </div>
                <?php else: ?>
                <?php foreach ($scheduleRows as $row):
                    $startFmt = date('g:i A', strtotime($row['startTime']));
                    $endFmt   = !empty($row['endTime']) ? date('g:i A', strtotime($row['endTime'])) : null;
                    $isPast   = strtotime($row['startTime']) < time();
                    $isSoon   = !$isPast && (strtotime($row['startTime']) - time()) < 1800;
                    $typeIcon = match(strtolower($row['type'] ?? '')) {
                        'video'      => 'fa-video',
                        'voice'      => 'fa-phone',
                        'in-person'  => 'fa-users',
                        default      => 'fa-calendar-check',
                    };
                    $accentColor = $isPast ? 'border-gray-300' : ($isSoon ? 'border-orange-400' : 'border-[var(--accent)]');
                ?>
                <div class="flex items-start gap-3 p-3 rounded-lg <?= $isPast ? 'bg-gray-50 opacity-60' : 'bg-white border border-gray-100 shadow-sm' ?>">
                    <div class="flex-shrink-0 text-right min-w-[52px]">
                        <div class="text-xs font-bold text-gray-600"><?= $startFmt ?></div>
                        <?php if ($endFmt): ?>
                        <div class="text-xs text-gray-400"><?= $endFmt ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="border-l-2 <?= $accentColor ?> pl-3 flex-1 min-w-0">
                        <p class="text-sm font-semibold text-gray-900 truncate"><?= htmlspecialchars($row['title']) ?></p>
                        <div class="flex items-center gap-1 text-xs text-gray-500 mt-0.5">
                            <i class="fa-solid <?= $typeIcon ?> text-[.6rem]"></i>
                            <?= htmlspecialchars(ucfirst($row['type'] ?? 'Meeting')) ?>
                            <?php if ($isSoon): ?>
                            <span class="ml-1 text-orange-500 font-semibold">· Soon</span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($row['participants'])): ?>
                        <p class="text-xs text-gray-400 mt-1 truncate">
                            <i class="fa-solid fa-users text-[.55rem] mr-1"></i><?= htmlspecialchars($row['participants']) ?>
                        </p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

    </div>

</div>

<script>
function openTaskModal() {
    const m = document.getElementById('taskModal');
    if (m) m.classList.remove('hidden');
}
function openMeetingModal() {
    const m = document.getElementById('meetingModal');
    if (m) m.classList.remove('hidden');
}
</script>