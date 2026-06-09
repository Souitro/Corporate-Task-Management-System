<?php
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: ../index.html'); exit; }

include '../utils/db.php';

$userId         = (int)$_SESSION['user_id'];
$userEmail      = $_SESSION['user_email']      ?? '';
$userDepartment = $_SESSION['department']      ?? '';
$userRole       = $_SESSION['role']            ?? '';
$isAdmin        = in_array($userRole, ['Admin','HR Manager','HR Employee']) || $userDepartment === 'Admin' || $userDepartment === 'HR';
$filter         = $_GET['filter'] ?? 'all';
$title          = 'Tasks';

// Handle POST (status add/delete) early so page reloads cleanly
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['statusSubmit'])) {
        $ns = trim($_POST['newStatus'] ?? '');
        if ($ns) {
            $r = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
            preg_match("/^enum\((.*)\)$/", $r->fetch_assoc()['Type'], $mx);
            $sl = str_getcsv($mx[1], ',', "'");
            if (!in_array($ns, $sl)) {
                $sl[] = $ns;
                $ed = "'" . implode("','", array_map(fn($s)=>$conn->real_escape_string($s),$sl)) . "'";
                $conn->query("ALTER TABLE tasks MODIFY COLUMN status ENUM($ed) DEFAULT 'To do'");
            }
        }
        header('Location: TasksModule.php'); exit;
    }
    if (isset($_POST['deleteStatusSubmit'])) {
        $del = $_POST['statusesToDelete'] ?? [];
        if (!empty($del)) {
            $r = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
            preg_match("/^enum\((.*)\)$/", $r->fetch_assoc()['Type'], $mx);
            $sl   = str_getcsv($mx[1], ',', "'");
            $keep = array_values(array_diff($sl, $del));
            if (!empty($keep)) {
                $delQ = implode(',', array_map(fn($s)=>"'".$conn->real_escape_string($s)."'", $del));
                $conn->query("UPDATE tasks SET status='".$conn->real_escape_string($keep[0])."' WHERE status IN ($delQ)");
                $ed = "'" . implode("','", array_map(fn($s)=>$conn->real_escape_string($s),$keep)) . "'";
                $conn->query("ALTER TABLE tasks MODIFY COLUMN status ENUM($ed) DEFAULT '".$conn->real_escape_string($keep[0])."'");
            }
        }
        header('Location: TasksModule.php'); exit;
    }
}

// Fetch tasks
$stmt = $conn->prepare(
    "SELECT * FROM tasks
     WHERE visibleDepartments IS NULL OR visibleDepartments = ''
        OR FIND_IN_SET(?, visibleDepartments) > 0
     ORDER BY created_at DESC"
);
$stmt->bind_param('s', $userDepartment);
$stmt->execute();
$tasks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
if ($filter === 'my') {
    $tasks = array_values(array_filter($tasks, fn($t) => $t['assigneeEmail'] === $userEmail));
}

// Statuses from ENUM
$r = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
preg_match("/^enum\((.*)\)$/", $r->fetch_assoc()['Type'], $m);
$statuses = str_getcsv($m[1], ',', "'");

// All users for assignee picker
$allUsers = $conn->query("SELECT name, email FROM users WHERE is_active=1 ORDER BY name")->fetch_all(MYSQLI_ASSOC);

$colColours = ['#6366f1','#f59e0b','#3b82f6','#10b981','#8b5cf6','#ef4444','#06b6d4','#ec4899'];

function tPri($p) {
    return match($p) {
        'Critical' => 'pri-crit', 'High' => 'pri-high',
        'Medium'   => 'pri-med',  default => 'pri-low',
    };
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Tasks — Enterprise TMS</title>
<link rel="icon" type="image/png" href="../components/img/icon.png">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<script src="https://cdn.tailwindcss.com"></script>
<style>
:root{--sb-w:256px;}
body{margin:0;font-family:system-ui,sans-serif;background:#f1f5f9;}
/* board */
.board{display:flex;gap:14px;padding:0 0 28px;min-width:max-content;}
.col{width:268px;flex-shrink:0;display:flex;flex-direction:column;background:#f8fafc;border-radius:11px;border:1px solid #e2e8f0;max-height:calc(100vh - 170px);}
.col-hd{display:flex;align-items:center;justify-content:space-between;padding:11px 13px 9px;border-bottom:1px solid #e2e8f0;flex-shrink:0;}
.col-title{display:flex;align-items:center;gap:7px;font-size:.75rem;font-weight:800;color:#1e293b;text-transform:uppercase;letter-spacing:.06em;}
.col-dot{width:9px;height:9px;border-radius:50%;flex-shrink:0;}
.col-cnt{font-size:.65rem;font-weight:700;background:#e2e8f0;color:#64748b;border-radius:99px;padding:1px 6px;}
.col-plus{width:24px;height:24px;border-radius:6px;border:none;background:none;color:#94a3b8;cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:.75rem;}
.col-plus:hover{background:#e2e8f0;color:#475569;}
.cards{flex:1;padding:8px;overflow-y:auto;display:flex;flex-direction:column;gap:7px;min-height:60px;}
.cards::-webkit-scrollbar{width:3px;}
.cards::-webkit-scrollbar-thumb{background:#cbd5e1;border-radius:3px;}
.cards.dov{background:rgba(99,102,241,.06);border-radius:8px;outline:2px dashed rgba(99,102,241,.4);}
/* card */
.card{background:#fff;border-radius:9px;border:1px solid #e8edf2;padding:11px 12px;cursor:pointer;transition:box-shadow .15s,transform .12s;position:relative;}
.card:hover{box-shadow:0 4px 18px rgba(0,0,0,.08);transform:translateY(-1px);}
.card.drag{opacity:.4;transform:scale(.97);}
.card-id{font-size:.6rem;font-weight:700;color:#94a3b8;letter-spacing:.04em;margin-bottom:5px;}
.card-title{font-size:.82rem;font-weight:600;color:#0f172a;line-height:1.35;margin-bottom:5px;}
.card-desc{font-size:.7rem;color:#64748b;line-height:1.45;margin-bottom:8px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;}
.card-foot{display:flex;align-items:center;justify-content:space-between;padding-top:7px;border-top:1px solid #f1f5f9;}
/* priority */
.pri-crit{background:#fef2f2;color:#dc2626;border:1px solid #fecaca;}
.pri-high{background:#fff7ed;color:#ea580c;border:1px solid #fed7aa;}
.pri-med {background:#eff6ff;color:#2563eb;border:1px solid #bfdbfe;}
.pri-low {background:#f8fafc;color:#64748b;border:1px solid #e2e8f0;}
.pbadge{font-size:.57rem;font-weight:800;text-transform:uppercase;letter-spacing:.07em;padding:2px 6px;border-radius:99px;}
/* avatar */
.av{width:20px;height:20px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.52rem;font-weight:800;color:#fff;flex-shrink:0;}
/* due */
.due{font-size:.65rem;color:#94a3b8;display:flex;align-items:center;gap:3px;}
.due.ov{color:#dc2626;}
/* col empty */
.col-empty{text-align:center;padding:18px 10px;color:#cbd5e1;font-size:.72rem;}
.col-empty i{display:block;font-size:1.4rem;margin-bottom:5px;}
/* toolbar */
.toolbar{display:flex;align-items:center;gap:9px;flex-wrap:wrap;margin-bottom:16px;}
.flt{padding:5px 13px;border-radius:7px;border:1.5px solid #e2e8f0;font-size:.76rem;font-weight:600;cursor:pointer;background:#fff;color:#64748b;font-family:inherit;transition:all .12s;}
.flt.on{background:#0f172a;color:#fff;border-color:#0f172a;}
.flt:hover:not(.on){border-color:#94a3b8;color:#0f172a;}
.abtn{display:inline-flex;align-items:center;gap:5px;padding:7px 13px;border-radius:8px;border:none;font-size:.76rem;font-weight:600;cursor:pointer;font-family:inherit;transition:all .12s;}
.abtn.primary{background:#0f172a;color:#fff;}
.abtn.primary:hover{background:#1e293b;}
.abtn.ghost{background:#fff;color:#475569;border:1.5px solid #e2e8f0;}
.abtn.ghost:hover{border-color:#94a3b8;color:#0f172a;}
.abtn.danger{background:#fef2f2;color:#dc2626;border:1.5px solid #fecaca;}
.abtn.danger:hover{background:#dc2626;color:#fff;border-color:#dc2626;}
/* modals */
.mbg{position:fixed;inset:0;background:rgba(0,0,0,.48);z-index:300;display:flex;align-items:center;justify-content:center;padding:16px;backdrop-filter:blur(3px);}
.mbox{background:#fff;border-radius:14px;width:100%;box-shadow:0 24px 64px rgba(0,0,0,.22);max-height:90vh;overflow-y:auto;}
.mhd{display:flex;align-items:center;justify-content:space-between;padding:16px 18px 12px;border-bottom:1px solid #f1f5f9;}
.mhd h3{font-size:.95rem;font-weight:700;color:#0f172a;margin:0;}
.mclose{width:28px;height:28px;border-radius:7px;border:none;background:none;cursor:pointer;color:#94a3b8;font-size:.85rem;display:flex;align-items:center;justify-content:center;}
.mclose:hover{background:#f1f5f9;color:#475569;}
.mbody{padding:18px;}
.mfoot{padding:12px 18px;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;gap:8px;align-items:center;}
.fl{display:block;font-size:.74rem;font-weight:600;color:#475569;margin-bottom:4px;}
.fi{width:100%;padding:7px 10px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:.83rem;font-family:inherit;outline:none;background:#fafbfd;box-sizing:border-box;}
.fi:focus{border-color:#6366f1;box-shadow:0 0 0 3px rgba(99,102,241,.1);background:#fff;}
.fg{margin-bottom:13px;}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:13px;}
.btn-c{padding:7px 15px;border-radius:8px;border:1.5px solid #e2e8f0;background:#fff;color:#475569;font-size:.8rem;font-weight:600;cursor:pointer;font-family:inherit;}
.btn-s{padding:7px 17px;border-radius:8px;border:none;background:#0f172a;color:#fff;font-size:.8rem;font-weight:600;cursor:pointer;font-family:inherit;}
.btn-s:hover{background:#1e293b;}
.btn-d{padding:7px 15px;border-radius:8px;border:none;background:#dc2626;color:#fff;font-size:.8rem;font-weight:600;cursor:pointer;font-family:inherit;}
.btn-d:hover{background:#b91c1c;}
/* detail */
.dtag{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:99px;font-size:.68rem;font-weight:600;background:#f1f5f9;color:#475569;margin:0 4px 4px 0;}
.dfield{font-size:.7rem;font-weight:700;color:#94a3b8;text-transform:uppercase;letter-spacing:.06em;margin-bottom:3px;}
.dval{font-size:.82rem;font-weight:600;color:#0f172a;}
/* toast */
#toast{position:fixed;bottom:22px;left:50%;transform:translateX(-50%);background:#0f172a;color:#fff;padding:8px 20px;border-radius:10px;font-size:.8rem;font-weight:600;z-index:999;opacity:0;transition:opacity .2s;pointer-events:none;white-space:nowrap;}
#toast.on{opacity:1;}
</style>
</head>
<body>
<?php include 'sidebar_component.php'; ?>
<div class="_sb_main" style="display:flex;flex-direction:column;min-height:100vh;">
<?php include 'Header.php'; ?>
<div style="padding:18px 22px;flex:1;overflow:hidden;display:flex;flex-direction:column;">

<!-- Toolbar -->
<div class="toolbar">
  <div style="display:flex;gap:3px;background:#fff;padding:3px;border-radius:9px;border:1.5px solid #e2e8f0;">
    <button class="flt <?= $filter==='all'?'on':'' ?>" onclick="setFilter('all')">
      <i class="fa-solid fa-table-columns" style="font-size:.65rem;margin-right:3px;"></i>All Tasks
    </button>
    <button class="flt <?= $filter==='my'?'on':'' ?>" onclick="setFilter('my')">
      <i class="fa-solid fa-user" style="font-size:.65rem;margin-right:3px;"></i>My Tasks
    </button>
  </div>
  <div style="flex:1;"></div>
  <?php if ($isAdmin): ?>
  <button class="abtn danger" onclick="showModal('dsModal')">
    <i class="fa-solid fa-trash-can"></i> Delete Status
  </button>
  <button class="abtn ghost" onclick="showModal('asModal')">
    <i class="fa-solid fa-plus"></i> Add Status
  </button>
  <?php endif; ?>
  <button class="abtn primary" onclick="openCreate(null)">
    <i class="fa-solid fa-plus"></i> Create Task
  </button>
</div>

<!-- Board -->
<div style="flex:1;overflow-x:auto;overflow-y:hidden;">
<div class="board">
<?php foreach ($statuses as $i => $st):
  $colT  = array_values(array_filter($tasks, fn($t)=>strtolower($t['status'])===strtolower($st)));
  $acc   = $colColours[$i % count($colColours)];
  $stE   = htmlspecialchars($st, ENT_QUOTES);
?>
<div class="col">
  <div class="col-hd">
    <div class="col-title">
      <span class="col-dot" style="background:<?= $acc ?>"></span>
      <?= htmlspecialchars($st) ?>
      <span class="col-cnt"><?= count($colT) ?></span>
    </div>
    <button class="col-plus" onclick="openCreate('<?= $stE ?>')" title="Add task to <?= $stE ?>">
      <i class="fa-solid fa-plus"></i>
    </button>
  </div>
  <div class="cards" id="col-<?= $stE ?>"
       ondragover="event.preventDefault();this.classList.add('dov')"
       ondragleave="this.classList.remove('dov')"
       ondrop="dropTask(event,'<?= $stE ?>')">
    <?php if (empty($colT)): ?>
    <div class="col-empty"><i class="fa-regular fa-clipboard"></i>No tasks</div>
    <?php endif; ?>
    <?php foreach ($colT as $t):
      $ini = strtoupper(substr($t['assigneeEmail']??'?',0,1));
      $abg = $colColours[abs(crc32($t['assigneeEmail']??''))%count($colColours)];
      $dTs = $t['dueDate'] ? strtotime($t['dueDate']) : null;
      $ov  = $dTs && $dTs < time() && strtolower($t['status']) !== 'done';
      $dfm = $dTs ? date('M j',$dTs) : '';
    ?>
    <div class="card" id="card-<?= $t['id'] ?>"
         draggable="true"
         ondragstart="dragStart(event,<?= $t['id'] ?>)"
         ondragend="this.classList.remove('drag')"
         onclick="openDetail(<?= $t['id'] ?>)">
      <div class="card-id"><?= htmlspecialchars($t['department']??'TMS') ?>-<?= $t['id'] ?></div>
      <div class="card-title"><?= htmlspecialchars($t['title']) ?></div>
      <?php if (!empty($t['description'])): ?>
      <div class="card-desc"><?= htmlspecialchars($t['description']) ?></div>
      <?php endif; ?>
      <div class="card-foot">
        <span class="pbadge <?= tPri($t['priority']) ?>"><?= htmlspecialchars($t['priority']) ?></span>
        <div style="display:flex;align-items:center;gap:7px;">
          <?php if ($dfm): ?>
          <span class="due <?= $ov?'ov':'' ?>">
            <i class="fa-regular fa-calendar" style="font-size:.6rem;"></i><?= $dfm ?>
          </span>
          <?php endif; ?>
          <div class="av" style="background:<?= $abg ?>" title="<?= htmlspecialchars($t['assigneeEmail']??'') ?>"><?= $ini ?></div>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endforeach; ?>
</div><!-- /board -->
</div><!-- /scroll -->
</div><!-- /padding -->
</div><!-- /_sb_main -->

<!-- ══ CREATE MODAL ═══════════════════════════════════════ -->
<div id="createModal" class="mbg" style="display:none" onclick="if(event.target===this)closeCreate()">
<div class="mbox" style="max-width:500px;">
  <div class="mhd">
    <h3><i class="fa-solid fa-plus" style="color:#6366f1;margin-right:7px;"></i>Create Task</h3>
    <button class="mclose" onclick="closeCreate()"><i class="fa-solid fa-xmark"></i></button>
  </div>
  <form method="POST" action="createTask.php">
    <div class="mbody">
      <div class="fg"><label class="fl">Task Title *</label>
        <input class="fi" type="text" name="title" required placeholder="e.g. Review Q3 financials">
      </div>
      <div class="g2">
        <div class="fg"><label class="fl">Priority</label>
          <select class="fi" name="priority">
            <option>Low</option><option selected>Medium</option><option>High</option><option>Critical</option>
          </select>
        </div>
        <div class="fg"><label class="fl">Due Date *</label>
          <input class="fi" type="date" name="dueDate" required value="<?= date('Y-m-d') ?>">
        </div>
      </div>
      <div class="fg"><label class="fl">Assignee</label>
        <select class="fi" name="assigneeEmail" id="createAssignee">
          <?php foreach ($allUsers as $u): ?>
          <option value="<?= htmlspecialchars($u['email']) ?>" <?= $u['email']===$userEmail?'selected':'' ?>>
            <?= htmlspecialchars($u['name']) ?> (<?= htmlspecialchars($u['email']) ?>)
          </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fg"><label class="fl">Status</label>
        <select class="fi" name="status" id="createStatus">
          <?php foreach ($statuses as $s): ?>
          <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fg"><label class="fl">Description</label>
        <textarea class="fi" name="description" rows="3" placeholder="Describe the task..."></textarea>
      </div>
      <?php if ($isAdmin): ?>
      <div class="fg"><label class="fl">Visible To Departments</label>
        <select class="fi" name="visibleDepartments[]" multiple style="height:90px;">
          <?php foreach (['Admin','HR','IT','Sales','Finance','Operations','General'] as $d): ?>
          <option value="<?= $d ?>" <?= $d===$userDepartment?'selected':'' ?>><?= $d ?></option>
          <?php endforeach; ?>
        </select>
        <p style="font-size:.65rem;color:#94a3b8;margin-top:3px;">Ctrl/Cmd + click to select multiple</p>
      </div>
      <?php endif; ?>
    </div>
    <div class="mfoot">
      <button type="button" class="btn-c" onclick="closeCreate()">Cancel</button>
      <button type="submit" class="btn-s"><i class="fa-solid fa-check" style="margin-right:4px;"></i>Create Task</button>
    </div>
  </form>
</div>
</div>

<!-- ══ DETAIL MODAL ═══════════════════════════════════════ -->
<div id="detailModal" class="mbg" style="display:none" onclick="if(event.target===this)closeDetail()">
<div class="mbox" style="max-width:620px;">
  <div class="mhd">
    <h3 id="detailHeading">Task Details</h3>
    <button class="mclose" onclick="closeDetail()"><i class="fa-solid fa-xmark"></i></button>
  </div>
  <div class="mbody">
    <!-- View -->
    <div id="dView">
      <div id="dTags" style="margin-bottom:12px;"></div>
      <div id="dTitle" style="font-size:.98rem;font-weight:700;color:#0f172a;margin-bottom:8px;"></div>
      <div id="dDesc"  style="font-size:.82rem;color:#475569;line-height:1.6;white-space:pre-wrap;margin-bottom:14px;"></div>
      <div style="display:flex;flex-wrap:wrap;gap:20px;">
        <div><div class="dfield">Assignee</div><div class="dval" id="dAssignee"></div></div>
        <div><div class="dfield">Due Date</div><div class="dval" id="dDue"></div></div>
        <div><div class="dfield">Department</div><div class="dval" id="dDept"></div></div>
        <div><div class="dfield">Created</div><div class="dval" id="dCreated"></div></div>
      </div>
    </div>
    <!-- Edit -->
    <div id="dEdit" style="display:none;">
      <div class="fg"><label class="fl">Title</label><input class="fi" type="text" id="eTitle"></div>
      <div class="g2">
        <div class="fg"><label class="fl">Priority</label>
          <select class="fi" id="ePriority"><option>Low</option><option>Medium</option><option>High</option><option>Critical</option></select>
        </div>
        <div class="fg"><label class="fl">Due Date</label><input class="fi" type="date" id="eDue"></div>
      </div>
      <div class="g2">
        <div class="fg"><label class="fl">Status</label>
          <select class="fi" id="eStatus">
            <?php foreach ($statuses as $s): ?>
            <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="fg"><label class="fl">Assignee</label>
          <select class="fi" id="eAssignee">
            <?php foreach ($allUsers as $u): ?>
            <option value="<?= htmlspecialchars($u['email']) ?>"><?= htmlspecialchars($u['name']) ?> (<?= htmlspecialchars($u['email']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="fg"><label class="fl">Description</label><textarea class="fi" id="eDesc" rows="4"></textarea></div>
    </div>
  </div>
  <div class="mfoot" id="dFoot">
    <button type="button" class="btn-d" id="dDelBtn" onclick="deleteTask()" style="margin-right:auto;">
      <i class="fa-solid fa-trash-can" style="margin-right:3px;"></i>Delete
    </button>
    <button type="button" class="btn-c" onclick="closeDetail()">Close</button>
    <button type="button" class="btn-s" id="dEditBtn" onclick="toggleEdit()">
      <i class="fa-solid fa-pen" style="margin-right:3px;"></i>Edit
    </button>
    <button type="button" class="btn-s" id="dSaveBtn" onclick="saveTask()" style="display:none;background:#6366f1;">
      <i class="fa-solid fa-floppy-disk" style="margin-right:3px;"></i>Save
    </button>
  </div>
</div>
</div>

<!-- ══ ADD STATUS MODAL ═══════════════════════════════════ -->
<div id="asModal" class="mbg" style="display:none" onclick="if(event.target===this)hideModal('asModal')">
<div class="mbox" style="max-width:380px;">
  <div class="mhd">
    <h3><i class="fa-solid fa-tag" style="color:#6366f1;margin-right:7px;"></i>Add Status Column</h3>
    <button class="mclose" onclick="hideModal('asModal')"><i class="fa-solid fa-xmark"></i></button>
  </div>
  <form method="POST" action="TasksModule.php">
    <input type="hidden" name="statusSubmit" value="1">
    <div class="mbody">
      <div class="fg"><label class="fl">Status Name</label>
        <input class="fi" type="text" name="newStatus" required placeholder="e.g. Blocked, QA, Testing">
      </div>
    </div>
    <div class="mfoot">
      <button type="button" class="btn-c" onclick="hideModal('asModal')">Cancel</button>
      <button type="submit" class="btn-s">Add Status</button>
    </div>
  </form>
</div>
</div>

<!-- ══ DELETE STATUS MODAL ════════════════════════════════ -->
<div id="dsModal" class="mbg" style="display:none" onclick="if(event.target===this)hideModal('dsModal')">
<div class="mbox" style="max-width:380px;">
  <div class="mhd">
    <h3><i class="fa-solid fa-trash-can" style="color:#dc2626;margin-right:7px;"></i>Delete Status</h3>
    <button class="mclose" onclick="hideModal('dsModal')"><i class="fa-solid fa-xmark"></i></button>
  </div>
  <form method="POST" action="TasksModule.php">
    <input type="hidden" name="deleteStatusSubmit" value="1">
    <div class="mbody">
      <div class="fg"><label class="fl">Select Statuses to Remove</label>
        <select class="fi" name="statusesToDelete[]" multiple style="height:120px;">
          <?php foreach ($statuses as $s): ?>
          <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s) ?></option>
          <?php endforeach; ?>
        </select>
        <p style="font-size:.65rem;color:#94a3b8;margin-top:4px;">Tasks in deleted columns will be moved to "<?= htmlspecialchars($statuses[0]??'') ?>".</p>
      </div>
    </div>
    <div class="mfoot">
      <button type="button" class="btn-c" onclick="hideModal('dsModal')">Cancel</button>
      <button type="submit" class="btn-d">Delete Selected</button>
    </div>
  </form>
</div>
</div>

<div id="toast"></div>

<script>
const ME      = <?= json_encode($userEmail) ?>;
const IS_ADMIN= <?= json_encode($isAdmin) ?>;
let   CUR     = null;
let   DRAG_ID = null;

function setFilter(f){ location.href='?filter='+f; }

/* toast */
function toast(msg,ms=2500){
  const t=document.getElementById('toast');
  t.textContent=msg; t.classList.add('on');
  setTimeout(()=>t.classList.remove('on'),ms);
}

/* modals */
function showModal(id){ document.getElementById(id).style.display='flex'; }
function hideModal(id){ document.getElementById(id).style.display='none'; }

/* drag */
function dragStart(e,id){
  DRAG_ID=id;
  setTimeout(()=>e.target.classList.add('drag'),0);
  e.dataTransfer.effectAllowed='move';
}
function dropTask(e,ns){
  e.preventDefault();
  document.querySelectorAll('.cards').forEach(c=>c.classList.remove('dov'));
  if(!DRAG_ID)return;
  const id=DRAG_ID; DRAG_ID=null;
  doMove(id,ns);
}
document.addEventListener('dragend',()=>document.querySelectorAll('.card.drag').forEach(c=>c.classList.remove('drag')));

function doMove(id,ns){
  fetch('updateTask.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:'id='+id+'&status='+encodeURIComponent(ns)})
  .then(r=>r.json()).then(d=>{
    if(d.success){ toast('Moved to "'+ns+'"'); setTimeout(()=>location.reload(),500); }
    else toast('Error: '+(d.message||'unknown'));
  }).catch(()=>toast('Network error'));
}

/* create */
function openCreate(st){
  if(st) document.getElementById('createStatus').value=st;
  showModal('createModal');
}
function closeCreate(){ hideModal('createModal'); }

/* detail */
function openDetail(id){
  fetch('getTask.php?id='+id)
  .then(r=>r.json()).then(t=>{
    if(!t||!t.id){ toast('Task not found'); return; }
    CUR=t;
    document.getElementById('detailHeading').textContent=(t.department||'TMS')+'-'+t.id+' · '+t.title;
    document.getElementById('dTitle').textContent=t.title;
    document.getElementById('dDesc').textContent=t.description||'(no description)';
    document.getElementById('dAssignee').textContent=t.assigneeEmail||'—';
    document.getElementById('dDue').textContent=t.dueDate?fmtDate(t.dueDate):'—';
    document.getElementById('dDept').textContent=t.department||'—';
    document.getElementById('dCreated').textContent=t.created_at?fmtDate(t.created_at):'—';

    const pc={'Critical':'#fef2f2','High':'#fff7ed','Medium':'#eff6ff','Low':'#f8fafc'}[t.priority]||'#f8fafc';
    const tc={'Critical':'#dc2626','High':'#ea580c','Medium':'#2563eb','Low':'#64748b'}[t.priority]||'#64748b';
    document.getElementById('dTags').innerHTML=
      `<span class="dtag" style="background:${pc};color:${tc};"><i class="fa-solid fa-flag" style="font-size:.55rem;"></i>${t.priority}</span>`+
      `<span class="dtag"><i class="fa-solid fa-circle-half-stroke" style="font-size:.55rem;"></i>${t.status}</span>`;

    // edit fields
    document.getElementById('eTitle').value    =t.title;
    document.getElementById('eDesc').value     =t.description||'';
    document.getElementById('ePriority').value =t.priority;
    document.getElementById('eDue').value      =t.dueDate||'';
    document.getElementById('eStatus').value   =t.status;
    document.getElementById('eAssignee').value =t.assigneeEmail||'';

    const can=IS_ADMIN||t.assigneeEmail===ME;
    document.getElementById('dEditBtn').style.display=can?'':'none';
    document.getElementById('dDelBtn').style.display =can?'':'none';
    // reset to view mode
    document.getElementById('dView').style.display='';
    document.getElementById('dEdit').style.display='none';
    document.getElementById('dSaveBtn').style.display='none';
    document.getElementById('dEditBtn').innerHTML='<i class="fa-solid fa-pen" style="margin-right:3px;"></i>Edit';

    showModal('detailModal');
  }).catch(()=>toast('Failed to load task'));
}
function closeDetail(){ hideModal('detailModal'); CUR=null; }

function toggleEdit(){
  const editing=document.getElementById('dEdit').style.display!=='none';
  if(editing){
    document.getElementById('dView').style.display='';
    document.getElementById('dEdit').style.display='none';
    document.getElementById('dSaveBtn').style.display='none';
    document.getElementById('dEditBtn').innerHTML='<i class="fa-solid fa-pen" style="margin-right:3px;"></i>Edit';
  } else {
    document.getElementById('dView').style.display='none';
    document.getElementById('dEdit').style.display='';
    document.getElementById('dSaveBtn').style.display='';
    document.getElementById('dEditBtn').innerHTML='Cancel';
  }
}

function saveTask(){
  if(!CUR)return;
  const b=new URLSearchParams({
    id:CUR.id,
    title:document.getElementById('eTitle').value,
    description:document.getElementById('eDesc').value,
    priority:document.getElementById('ePriority').value,
    dueDate:document.getElementById('eDue').value,
    status:document.getElementById('eStatus').value,
    assigneeEmail:document.getElementById('eAssignee').value,
  });
  fetch('updateTask.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:b})
  .then(r=>r.json()).then(d=>{
    if(d.success){toast('Saved!');setTimeout(()=>location.reload(),600);}
    else toast('Save failed: '+(d.message||''));
  });
}

function deleteTask(){
  if(!CUR||!confirm('Delete this task permanently?'))return;
  fetch('updateTask.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:'id='+CUR.id+'&delete=1'})
  .then(r=>r.json()).then(d=>{
    if(d.success){toast('Deleted');setTimeout(()=>location.reload(),600);}
    else toast('Delete failed: '+(d.message||''));
  });
}

function fmtDate(d){
  if(!d)return'';
  return new Date(d).toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'});
}
</script>
</body>
</html>
