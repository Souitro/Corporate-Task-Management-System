<?php
// calendar/index.php  (or calendar.php)
session_start();

include ("header.php");
include 'sidebar_component.php';
require ('../utils/db.php');

if (empty($_SESSION['user_id'])) {
    header("Location: ../index.html");
    exit;
}

$userId         = (int)$_SESSION['user_id'];
$userName       = $_SESSION['name']       ?? 'User';
$userRole       = $_SESSION['role']       ?? 'User';
$userDepartment = $_SESSION['department'] ?? '';
$userEmail      = $_SESSION['user_email'] ?? '';
$title          = 'Calendar';

$isAdmin = ($userRole === 'Admin');
$isHR    = ($userRole === 'HR');

$currentDate = $_GET['date']  ?? date('Y-m-01');
$typeFilter  = $_GET['type']  ?? '';
$viewMode    = $_GET['view']  ?? 'month'; // month | week | agenda

// Include modal (handles POST and redirects)
include 'CalendarModal.php';

// ── Parse date ───────────────────────────────────────────
$dateObj = new DateTime($currentDate);
$month   = $dateObj->format('m');
$year    = $dateObj->format('Y');

// ── Fetch events ─────────────────────────────────────────
$sql    = "SELECT e.*, ea.assignee_email FROM events e
           LEFT JOIN event_assignees ea ON ea.assigneeId = e.id
           WHERE MONTH(e.event_date)=? AND YEAR(e.event_date)=?";
$params = [$month, $year];
$types  = 'ss';

if ($typeFilter) {
    $sql .= ' AND e.type=?';
    $params[] = $typeFilter;
    $types   .= 's';
}
if (!$isAdmin && !$isHR) {
    $sql .= ' AND (e.department=? OR e.department="" OR e.department IS NULL)';
    $params[] = $userDepartment;
    $types   .= 's';
}

$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
} else {
    $rows = [];
}

// Group by day (merge assignees)
$events = [];
foreach ($rows as $row) {
    $day = (int)date('j', strtotime($row['event_date']));
    $eid = $row['id'];
    if (!isset($events[$day][$eid])) {
        $events[$day][$eid] = $row;
        $events[$day][$eid]['assignee_list'] = [];
    }
    if ($row['assignee_email']) {
        $events[$day][$eid]['assignee_list'][] = $row['assignee_email'];
    }
}
// Flatten
foreach ($events as $d => $evts) $events[$d] = array_values($evts);

$daysInMonth = (int)$dateObj->format('t');
$firstDay    = (int)(new DateTime($dateObj->format('Y-m-01')))->format('w');
$today       = new DateTime();

// Prev / next month
$prevDate = (clone $dateObj)->modify('-1 month')->format('Y-m-01');
$nextDate = (clone $dateObj)->modify('+1 month')->format('Y-m-01');

// Total events this month
$totalEvents = array_sum(array_map('count', $events));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Calendar — Corporate TMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
/* ── Reset & Root ─────────────────────────────────────── */
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root {
    --purple:    #6264A7;
    --purple-d:  #4f51a0;
    --purple-bg: #f0f0fa;
    --green:     #22c55e;
    --green-bg:  #f0fdf4;
    --amber:     #f59e0b;
    --amber-bg:  #fffbeb;
    --red:       #ef4444;
    --red-bg:    #fff0f0;
    --bg:        #f4f4f8;
    --card:      #ffffff;
    --border:    #e2e2ee;
    --text-1:    #1a1a2e;
    --text-2:    #5a5a72;
    --text-3:    #9898b0;
    --r:         14px;
    --shadow:    0 2px 12px rgba(0,0,0,.07);
}
html,body { font-family:'Plus Jakarta Sans',system-ui,sans-serif; background:var(--bg); color:var(--text-1); min-height:100vh; font-size:14px; }

/* ── Layout ───────────────────────────────────────────── */
.cal-wrap { margin-left:250px; padding:24px 28px; min-height:100vh; }
@media(max-width:1024px){ .cal-wrap{margin-left:0;padding:16px} }

/* ── Topbar ───────────────────────────────────────────── */
.cal-topbar {
    display:flex; align-items:center; justify-content:space-between;
    margin-bottom:20px; gap:12px; flex-wrap:wrap;
}
.cal-topbar-left { display:flex; align-items:center; gap:14px; }
.cal-month-label { font-size:1.4rem; font-weight:800; color:var(--text-1); letter-spacing:-.03em; }
.cal-month-label span { color:var(--purple); }

.cal-nav {
    display:flex; align-items:center;
    background:var(--card); border:1.5px solid var(--border); border-radius:10px;
    overflow:hidden; box-shadow:var(--shadow);
}
.cal-nav button {
    padding:7px 14px; border:none; background:none; cursor:pointer;
    font-family:inherit; font-size:.75rem; font-weight:700; color:var(--text-2);
    transition:all .12s;
}
.cal-nav button:hover { background:var(--bg); color:var(--text-1); }
.cal-nav .nav-sep { width:1px; background:var(--border); height:28px; }
.cal-nav .today-btn { color:var(--purple); }

.cal-topbar-right { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }

.filter-select {
    padding:7px 32px 7px 12px; border-radius:9px;
    border:1.5px solid var(--border); background:var(--card);
    font-family:inherit; font-size:.75rem; font-weight:600; color:var(--text-2);
    outline:none; appearance:none; cursor:pointer;
    background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='6'%3E%3Cpath d='M1 1l4 4 4-4' stroke='%239898b0' stroke-width='1.5' fill='none' stroke-linecap='round'/%3E%3C/svg%3E");
    background-repeat:no-repeat; background-position:right 10px center;
    transition:border-color .12s;
}
.filter-select:focus { border-color:var(--purple); }

.btn-add-event {
    display:flex; align-items:center; gap:7px;
    background:var(--purple); color:#fff;
    border:none; border-radius:10px; padding:8px 18px;
    font-family:inherit; font-size:.78rem; font-weight:800;
    cursor:pointer; transition:all .14s; white-space:nowrap;
    box-shadow:0 4px 14px rgba(98,100,167,.3);
}
.btn-add-event:hover { background:var(--purple-d); transform:translateY(-1px); box-shadow:0 6px 18px rgba(98,100,167,.35); }

/* ── Stats strip ──────────────────────────────────────── */
.cal-stats {
    display:flex; gap:10px; margin-bottom:18px; flex-wrap:wrap;
}
.cal-stat {
    background:var(--card); border:1.5px solid var(--border); border-radius:12px;
    padding:10px 16px; display:flex; align-items:center; gap:10px;
    box-shadow:var(--shadow);
}
.cal-stat-icon { font-size:.9rem; width:32px; height:32px; border-radius:9px; display:flex; align-items:center; justify-content:center; }
.csi-purple { background:var(--purple-bg); color:var(--purple); }
.csi-green  { background:var(--green-bg);  color:var(--green); }
.csi-amber  { background:var(--amber-bg);  color:var(--amber); }
.cal-stat-info { line-height:1.3; }
.cal-stat-val { font-size:.95rem; font-weight:800; color:var(--text-1); }
.cal-stat-lbl { font-size:.62rem; font-weight:700; color:var(--text-3); text-transform:uppercase; letter-spacing:.06em; }

/* ── Calendar grid ────────────────────────────────────── */
.cal-grid-wrap {
    background:var(--card); border-radius:var(--r);
    border:1.5px solid var(--border); box-shadow:var(--shadow); overflow:hidden;
}

.cal-day-headers {
    display:grid; grid-template-columns:repeat(7,1fr);
    border-bottom:1.5px solid var(--border);
    background:var(--bg);
}
.cal-day-hdr {
    padding:10px 0; text-align:center;
    font-size:.65rem; font-weight:800; color:var(--text-3); letter-spacing:.08em; text-transform:uppercase;
}
.cal-day-hdr.weekend { color:var(--purple); }

.cal-grid {
    display:grid; grid-template-columns:repeat(7,1fr);
}
.cal-cell {
    min-height:110px; border-right:1px solid var(--border); border-bottom:1px solid var(--border);
    padding:8px 6px; cursor:pointer; transition:background .1s; position:relative;
    display:flex; flex-direction:column; gap:3px;
}
.cal-cell:nth-child(7n) { border-right:none; }
.cal-cell:hover { background:#fafafe; }
.cal-cell:hover .cell-add-hint { opacity:1; }
.cal-cell.empty { background:var(--bg); cursor:default; }
.cal-cell.today-cell { background:#fafafe; }
.cal-cell.today-cell:hover { background:#f5f5fc; }

.cell-day-num {
    font-size:.78rem; font-weight:800; color:var(--text-2);
    width:26px; height:26px; border-radius:50%; display:flex; align-items:center; justify-content:center;
    flex-shrink:0; transition:all .12s; align-self:flex-start;
}
.today-cell .cell-day-num { background:var(--purple); color:#fff; }
.cell-day-num.weekend-num { color:var(--purple); }

.cell-add-hint {
    position:absolute; top:6px; right:7px; opacity:0; transition:opacity .12s;
    width:18px; height:18px; border-radius:5px; background:var(--purple-bg); color:var(--purple);
    display:flex; align-items:center; justify-content:center; font-size:.55rem;
}

/* Event chips */
.cal-event-chip {
    padding:3px 7px; border-radius:5px;
    font-size:.64rem; font-weight:700; cursor:pointer;
    white-space:nowrap; overflow:hidden; text-overflow:ellipsis;
    transition:all .1s; line-height:1.4;
    display:flex; align-items:center; gap:4px;
}
.cal-event-chip:hover { filter:brightness(.92); transform:translateY(-1px); }
.chip-meeting  { background:#ede9fe; color:#6d28d9; }
.chip-deadline { background:#fef3c7; color:#b45309; }
.chip-holiday  { background:#dcfce7; color:#15803d; }
.chip-dot { width:5px; height:5px; border-radius:50%; flex-shrink:0; }
.chip-meeting  .chip-dot { background:#6d28d9; }
.chip-deadline .chip-dot { background:#b45309; }
.chip-holiday  .chip-dot { background:#15803d; }
.more-chip {
    font-size:.6rem; font-weight:700; color:var(--text-3);
    padding:2px 4px; cursor:pointer;
}
.more-chip:hover { color:var(--purple); }

/* ── Agenda view (upcoming events list) ────────────────── */
.agenda-card {
    background:var(--card); border:1.5px solid var(--border); border-radius:var(--r);
    box-shadow:var(--shadow); overflow:hidden;
}
.agenda-head { padding:14px 20px; border-bottom:1px solid var(--border); font-size:.82rem; font-weight:800; }
.agenda-item {
    display:flex; align-items:flex-start; gap:14px;
    padding:13px 20px; border-bottom:1px solid var(--border);
    cursor:pointer; transition:background .1s;
}
.agenda-item:last-child { border-bottom:none; }
.agenda-item:hover { background:var(--bg); }
.agenda-date-col { min-width:50px; text-align:center; background:var(--bg); border-radius:10px; padding:7px 6px; }
.agenda-date-col .ad-d { font-size:1.1rem; font-weight:800; color:var(--text-1); }
.agenda-date-col .ad-m { font-size:.6rem; font-weight:700; color:var(--text-3); text-transform:uppercase; }
.agenda-body { flex:1; min-width:0; }
.agenda-title { font-size:.82rem; font-weight:700; }
.agenda-meta  { font-size:.67rem; color:var(--text-3); margin-top:3px; display:flex; align-items:center; gap:8px; }
.agenda-type-badge {
    font-size:.58rem; font-weight:800; padding:2px 8px; border-radius:999px;
    text-transform:uppercase; letter-spacing:.05em;
}
</style>
</head>
<body>

<div class="cal-wrap _sb_main">

<!-- ── Top bar ──────────────────────────────────────────── -->
<div class="cal-topbar">
  <div class="cal-topbar-left">
    <h2 class="cal-month-label">
      <?= $dateObj->format('F') ?> <span><?= $dateObj->format('Y') ?></span>
    </h2>
    <nav class="cal-nav">
      <button onclick="nav('<?= $prevDate ?>')" title="Previous month"><i class="fa-solid fa-chevron-left"></i></button>
      <div class="nav-sep"></div>
      <button class="today-btn" onclick="nav('<?= date('Y-m-01') ?>')">Today</button>
      <div class="nav-sep"></div>
      <button onclick="nav('<?= $nextDate ?>')" title="Next month"><i class="fa-solid fa-chevron-right"></i></button>
    </nav>
  </div>

  <div class="cal-topbar-right">
    <!-- View toggle -->
    <div class="cal-nav" style="gap:0">
      <button onclick="setView('month')" class="<?= $viewMode==='month'?'today-btn':'' ?>" title="Month view"><i class="fa-solid fa-calendar-days"></i></button>
      <div class="nav-sep"></div>
      <button onclick="setView('agenda')" class="<?= $viewMode==='agenda'?'today-btn':'' ?>" title="Agenda view"><i class="fa-solid fa-list"></i></button>
    </div>
    <select class="filter-select" onchange="applyFilter(this.value)">
      <option value="">All Types</option>
      <option value="meeting"  <?= $typeFilter==='meeting' ?'selected':'' ?>>Meetings</option>
      <option value="deadline" <?= $typeFilter==='deadline'?'selected':'' ?>>Deadlines</option>
      <option value="holiday"  <?= $typeFilter==='holiday' ?'selected':'' ?>>Holidays</option>
    </select>
    <button class="btn-add-event" onclick="openModal()">
      <i class="fa-solid fa-plus"></i> Add Event
    </button>
  </div>
</div>

<!-- ── Stats ─────────────────────────────────────────────── -->
<div class="cal-stats">
  <?php
  $meetingCount  = 0; $deadlineCount = 0; $holidayCount = 0;
  foreach ($events as $dayEvts) foreach ($dayEvts as $e) {
      if ($e['type']==='meeting')  $meetingCount++;
      if ($e['type']==='deadline') $deadlineCount++;
      if ($e['type']==='holiday')  $holidayCount++;
  }
  ?>
  <div class="cal-stat">
    <div class="cal-stat-icon csi-purple"><i class="fa-solid fa-calendar-days"></i></div>
    <div class="cal-stat-info"><div class="cal-stat-val"><?= $totalEvents ?></div><div class="cal-stat-lbl">Total Events</div></div>
  </div>
  <div class="cal-stat">
    <div class="cal-stat-icon csi-purple"><i class="fa-solid fa-users"></i></div>
    <div class="cal-stat-info"><div class="cal-stat-val"><?= $meetingCount ?></div><div class="cal-stat-lbl">Meetings</div></div>
  </div>
  <div class="cal-stat">
    <div class="cal-stat-icon csi-amber"><i class="fa-solid fa-clock"></i></div>
    <div class="cal-stat-info"><div class="cal-stat-val"><?= $deadlineCount ?></div><div class="cal-stat-lbl">Deadlines</div></div>
  </div>
  <div class="cal-stat">
    <div class="cal-stat-icon csi-green"><i class="fa-solid fa-star"></i></div>
    <div class="cal-stat-info"><div class="cal-stat-val"><?= $holidayCount ?></div><div class="cal-stat-lbl">Holidays</div></div>
  </div>
</div>

<!-- ── MONTH VIEW ─────────────────────────────────────────── -->
<div id="month-view" style="<?= $viewMode==='agenda'?'display:none':'' ?>">
<div class="cal-grid-wrap">

  <!-- Day headers -->
  <div class="cal-day-headers">
    <?php foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $i=>$d): ?>
    <div class="cal-day-hdr <?= $i===0||$i===6?'weekend':'' ?>"><?= $d ?></div>
    <?php endforeach; ?>
  </div>

  <!-- Grid cells -->
  <div class="cal-grid">
    <?php
    // Empty leading cells
    for ($i=0; $i<$firstDay; $i++) echo '<div class="cal-cell empty"></div>';

    for ($d=1; $d<=$daysInMonth; $d++):
        $dateStr = $dateObj->format('Y-m-').str_pad($d,2,'0',STR_PAD_LEFT);
        $isToday = ($d==(int)$today->format('j') && $month==$today->format('m') && $year==$today->format('Y'));
        $dow     = ((int)(new DateTime($dateStr))->format('w'));
        $isWknd  = ($dow===0||$dow===6);
        $cellEvts = $events[$d] ?? [];
        $show     = array_slice($cellEvts, 0, 3);
        $extra    = count($cellEvts) - count($show);
    ?>
    <div class="cal-cell<?= $isToday?' today-cell':'' ?>"
         onclick="openModal('<?= $dateStr ?>')">
      <div class="cell-day-num<?= $isWknd?' weekend-num':'' ?>"><?= $d ?></div>
      <div class="cell-add-hint"><i class="fa-solid fa-plus"></i></div>
      <?php foreach($show as $ev): ?>
      <div class="cal-event-chip chip-<?= htmlspecialchars($ev['type']??'meeting') ?>"
           onclick="event.stopPropagation();editEvent(<?= htmlspecialchars(json_encode($ev)) ?>)"
           title="<?= htmlspecialchars($ev['title']) ?>">
        <div class="chip-dot"></div>
        <?= htmlspecialchars($ev['title']) ?>
      </div>
      <?php endforeach; ?>
      <?php if($extra>0): ?><div class="more-chip">+<?= $extra ?> more</div><?php endif; ?>
    </div>
    <?php endfor; ?>

    <!-- Trailing empty cells to complete last row -->
    <?php
    $totalCells = $firstDay + $daysInMonth;
    $trailing   = (7 - ($totalCells % 7)) % 7;
    for ($i=0; $i<$trailing; $i++) echo '<div class="cal-cell empty"></div>';
    ?>
  </div>
</div>
</div>

<!-- ── AGENDA VIEW ────────────────────────────────────────── -->
<div id="agenda-view" style="<?= $viewMode==='month'?'display:none':'' ?>">
<div class="agenda-card">
  <div class="agenda-head">
    <i class="fa-solid fa-list" style="color:var(--purple);margin-right:8px"></i>
    <?= $dateObj->format('F Y') ?> — All Events
  </div>
  <?php
  $flatEvents = [];
  foreach ($events as $day => $evts) foreach ($evts as $e) $flatEvents[] = $e;
  usort($flatEvents, fn($a,$b) => strtotime($a['event_date'].$a['event_time']) - strtotime($b['event_date'].$b['event_time']));
  if (empty($flatEvents)):
  ?>
  <div style="padding:40px;text-align:center;color:var(--text-3)">
    <div style="font-size:2rem;color:var(--border);margin-bottom:10px"><i class="fa-regular fa-calendar-xmark"></i></div>
    <div style="font-size:.82rem;font-weight:700;color:var(--text-2)">No events this month</div>
  </div>
  <?php else: foreach($flatEvents as $ev):
    $dt = new DateTime($ev['event_date']);
    $typeBadge = ['meeting'=>'badge-meeting','deadline'=>'badge-deadline','holiday'=>'badge-holiday'];
    $typeColors = ['meeting'=>'chip-meeting','deadline'=>'chip-deadline','holiday'=>'chip-holiday'];
  ?>
  <div class="agenda-item" onclick="editEvent(<?= htmlspecialchars(json_encode($ev)) ?>)">
    <div class="agenda-date-col">
      <div class="ad-d"><?= $dt->format('d') ?></div>
      <div class="ad-m"><?= $dt->format('M') ?></div>
    </div>
    <div class="agenda-body">
      <div class="agenda-title"><?= htmlspecialchars($ev['title']) ?></div>
      <div class="agenda-meta">
        <?php if($ev['event_time']): ?><span><i class="fa-regular fa-clock"></i> <?= date('g:i A',strtotime($ev['event_time'])) ?></span><?php endif; ?>
        <?php if($ev['department']): ?><span><i class="fa-solid fa-building"></i> <?= htmlspecialchars($ev['department']) ?></span><?php endif; ?>
        <span class="cal-event-chip <?= $typeColors[$ev['type']]??'chip-meeting' ?>" style="padding:2px 8px;font-size:.6rem">
          <div class="chip-dot"></div><?= ucfirst($ev['type']) ?>
        </span>
      </div>
      <?php if(!empty($ev['description'])): ?>
      <div style="font-size:.7rem;color:var(--text-3);margin-top:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:380px">
        <?= htmlspecialchars($ev['description']) ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; endif; ?>
</div>
</div>

</div><!-- /cal-wrap -->

<?php include 'CalendarModal.php'; ?>

<script>
function nav(date) {
    window.location = '?date='+date+'&type=<?= urlencode($typeFilter) ?>&view=<?= urlencode($viewMode) ?>';
}
function applyFilter(type) {
    window.location = '?date=<?= $dateObj->format('Y-m-d') ?>&type='+type+'&view=<?= urlencode($viewMode) ?>';
}
function setView(v) {
    window.location = '?date=<?= $dateObj->format('Y-m-d') ?>&type=<?= urlencode($typeFilter) ?>&view='+v;
}
</script>
</body>
</html>