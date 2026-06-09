<?php
/**
 * DocumentsModule.php
 * ─────────────────────────────────────────────────────────────
 * OneDrive-style document management for all users.
 *
 * Features:
 *  - Folder tree navigation (My Drive, Shared, Company, Recent, Starred)
 *  - Upload with category, scope, description, tags
 *  - Inline preview for PDF, images, text files
 *  - Search across filenames, tags, descriptions
 *  - Star / favourite files
 *  - Share with user, department, or company-wide
 *  - Version history per file
 *  - Approval workflow for Company-scope docs
 *  - Grid and list view toggle
 *  - Drag-and-drop upload
 *  - Managers see pending approval queue
 */
session_start();

if (empty($_SESSION['user_id']) || empty($_SESSION['is_active']) || empty($_SESSION['user_email']) || empty($_SESSION['department']) || empty($_SESSION['role'])) {
    header('Location: ../index.html');
    exit;
}

include '../utils/db.php';

$userId   = (int)$_SESSION['user_id'];
$userRole = $_SESSION['role']       ?? 'Employee';
$userDept = $_SESSION['department'] ?? '';
$userName = $_SESSION['name']       ?? ($_SESSION['user_email'] ?? 'User');
$userAvg  = $_SESSION['avatar']     ?? null;

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$canManage  = in_array($userRole, ['Admin', 'HR Manager']);
$isAdmin    = $userRole === 'Admin';

// Flash
$flashOk  = ''; $flashErr = '';
if (!empty($_SESSION['flash_success'])) { $flashOk  = $_SESSION['flash_success']; unset($_SESSION['flash_success']); }
if (!empty($_SESSION['flash_error']))   { $flashErr = $_SESSION['flash_error'];   unset($_SESSION['flash_error']); }

// ── Current folder / view ─────────────────────────────────────
$currentFolderId = isset($_GET['folder']) ? (int)$_GET['folder'] : null;
$currentView     = $_GET['view'] ?? 'my';   // my | shared | company | recent | starred | search | pending

// ── Ensure personal root folder exists ───────────────────────
$myRootStmt = $conn->prepare(
    "SELECT id FROM doc_folders 
     WHERE owner_id=? AND parent_id IS NULL AND `scope`='Personal' 
     LIMIT 1"
);

if ($myRootStmt === false) {
    die("Prepare failed: " . $conn->error);
}

$myRootStmt->bind_param("i", $userId);
$myRootStmt->execute();

$result = $myRootStmt->get_result();
$myRoot = $result->fetch_assoc();

if (!$myRoot) {

    $createRoot = $conn->prepare(
        "INSERT INTO doc_folders 
        (name, owner_id, `scope`, color, is_system) 
        VALUES ('My Drive', ?, 'Personal', '#3b82f6', 1)"
    );

    if ($createRoot === false) {
        die("Prepare failed: " . $conn->error);
    }

    $createRoot->bind_param("i", $userId);
    $createRoot->execute();

    $myRootId = $conn->insert_id;

} else {

    $myRootId = $myRoot['id'];

}

// ── Fetch folders (sidebar tree) ─────────────────────────────
// My folders
$myFoldersStmt = $conn->prepare(
    "SELECT * FROM doc_folders WHERE owner_id=? AND scope='Personal' ORDER BY name"
);
$myFoldersStmt->bind_param("i", $userId);
$myFoldersStmt->execute();
$myFolders = $myFoldersStmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Company/dept folders
$companyFolders = $conn->query(
    "SELECT * FROM doc_folders WHERE scope IN ('Company','Department') ORDER BY scope DESC, name"
)->fetch_all(MYSQLI_ASSOC);

// ── Build breadcrumb ──────────────────────────────────────────
function buildBreadcrumb($conn, $folderId): array {
    $crumbs = [];
    $id     = $folderId;
    while ($id) {
        $s = $conn->prepare("SELECT id, name, parent_id FROM doc_folders WHERE id=? LIMIT 1");
        $s->bind_param("i", $id);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();
        if (!$row) break;
        array_unshift($crumbs, $row);
        $id = $row['parent_id'];
    }
    return $crumbs;
}
$breadcrumbs = $currentFolderId ? buildBreadcrumb($conn, $currentFolderId) : [];

// ── Fetch files based on current view ────────────────────────
$files = [];
$folders = [];
$pageTitle = 'My Drive';

switch ($currentView) {
    case 'my':
        $pageTitle = $currentFolderId ? '' : 'My Drive';
        // Sub-folders
        if ($currentFolderId) {
            $fs = $conn->prepare("SELECT * FROM doc_folders WHERE parent_id=? ORDER BY name");
            $fs->bind_param("i", $currentFolderId);
        } else {
            $fs = $conn->prepare("SELECT * FROM doc_folders WHERE owner_id=? AND parent_id IS NULL AND scope='Personal' ORDER BY name");
            $fs->bind_param("i", $userId);
        }
        $fs->execute();
        $folders = $fs->get_result()->fetch_all(MYSQLI_ASSOC);

        // Files
        if ($currentFolderId) {
            $fq = $conn->prepare(
                "SELECT f.*, u.name AS uploader_name
                 FROM doc_files f JOIN users u ON u.id=f.uploaded_by
                 WHERE f.folder_id=? AND f.uploaded_by=? AND f.parent_file_id IS NULL
                 ORDER BY f.created_at DESC"
            );
            $fq->bind_param("ii", $currentFolderId, $userId);
        } else {
            $fq = $conn->prepare(
                "SELECT f.*, u.name AS uploader_name
                 FROM doc_files f JOIN users u ON u.id=f.uploaded_by
                 WHERE f.uploaded_by=? AND f.parent_file_id IS NULL
                   AND (f.folder_id IS NULL OR f.folder_id=?)
                 ORDER BY f.created_at DESC"
            );
            $fq->bind_param("ii", $userId, $myRootId);
        }
        $fq->execute();
        $files = $fq->get_result()->fetch_all(MYSQLI_ASSOC);
        break;

    case 'shared':
        $pageTitle = 'Shared with Me';
        $fq = $conn->prepare(
            "SELECT DISTINCT f.*, u.name AS uploader_name
             FROM doc_files f
             JOIN users u ON u.id = f.uploaded_by
             JOIN doc_shares s ON s.file_id = f.id
             WHERE (s.shared_with = ?
                OR (s.scope='Department' AND f.department=?)
                OR  s.scope='Company')
               AND f.uploaded_by != ?
               AND f.parent_file_id IS NULL
             ORDER BY f.created_at DESC LIMIT 100"
        );
        $fq->bind_param("isi", $userId, $userDept, $userId);
        $fq->execute();
        $files = $fq->get_result()->fetch_all(MYSQLI_ASSOC);
        break;

    case 'company':
        $pageTitle = 'Company Documents';
        // Company folders
        $fs = $conn->query("SELECT * FROM doc_folders WHERE scope='Company' ORDER BY name");
        $folders = $fs ? $fs->fetch_all(MYSQLI_ASSOC) : [];
        // Approved company files
        $fq = $conn->prepare(
            "SELECT f.*, u.name AS uploader_name
             FROM doc_files f JOIN users u ON u.id=f.uploaded_by
             WHERE f.scope='Company' AND f.status='Approved' AND f.parent_file_id IS NULL
             ORDER BY f.created_at DESC LIMIT 100"
        );
        $fq->execute();
        $files = $fq->get_result()->fetch_all(MYSQLI_ASSOC);
        break;

    case 'recent':
        $pageTitle = 'Recent Files';
        $fq = $conn->prepare(
            "SELECT f.*, u.name AS uploader_name
             FROM doc_files f JOIN users u ON u.id=f.uploaded_by
             WHERE (f.uploaded_by=?
                OR f.scope='Company'
                OR (f.scope='Department' AND f.department=?))
               AND f.parent_file_id IS NULL
             ORDER BY f.updated_at DESC LIMIT 50"
        );
        $fq->bind_param("is", $userId, $userDept);
        $fq->execute();
        $files = $fq->get_result()->fetch_all(MYSQLI_ASSOC);
        break;

    case 'starred':
        $pageTitle = 'Starred';
        $fq = $conn->prepare(
            "SELECT f.*, u.name AS uploader_name
             FROM doc_files f
             JOIN doc_stars st ON st.file_id=f.id AND st.user_id=?
             JOIN users u ON u.id=f.uploaded_by
             WHERE f.parent_file_id IS NULL
             ORDER BY f.name ASC"
        );
        $fq->bind_param("i", $userId);
        $fq->execute();
        $files = $fq->get_result()->fetch_all(MYSQLI_ASSOC);
        break;

    case 'search':
        $pageTitle = 'Search Results';
        $q = '%' . $conn->real_escape_string($_GET['q'] ?? '') . '%';
        $fq = $conn->prepare(
            "SELECT f.*, u.name AS uploader_name
             FROM doc_files f JOIN users u ON u.id=f.uploaded_by
             WHERE (f.uploaded_by=? OR f.scope='Company'
                    OR (f.scope='Department' AND f.department=?))
               AND (f.name LIKE ? OR f.description LIKE ? OR f.tags LIKE ? OR f.original_name LIKE ?)
               AND f.parent_file_id IS NULL
             ORDER BY f.created_at DESC LIMIT 100"
        );
        $fq->bind_param("isssss", $userId, $userDept, $q, $q, $q, $q);
        $fq->execute();
        $files = $fq->get_result()->fetch_all(MYSQLI_ASSOC);
        break;

    case 'pending':
        $pageTitle = 'Pending Approval';
        if ($canManage) {
            $fq = $conn->prepare(
                "SELECT f.*, u.name AS uploader_name
                 FROM doc_files f JOIN users u ON u.id=f.uploaded_by
                 WHERE f.status='Pending' AND f.parent_file_id IS NULL
                 ORDER BY f.created_at ASC"
            );
            $fq->execute();
            $files = $fq->get_result()->fetch_all(MYSQLI_ASSOC);
        }
        break;
}

// ── Starred file IDs for current user ─────────────────────────
$starredRes = $conn->prepare("SELECT file_id FROM doc_stars WHERE user_id=?");
$starredRes->bind_param("i", $userId);
$starredRes->execute();
$starredIds = array_column($starredRes->get_result()->fetch_all(MYSQLI_ASSOC), 'file_id');

// ── Pending approval count ─────────────────────────────────────
$pendingCount = 0;
if ($canManage) {
    $pc = $conn->query("SELECT COUNT(*) FROM doc_files WHERE status='Pending'");
    $pendingCount = $pc ? (int)$pc->fetch_row()[0] : 0;
}

// ── Stats ─────────────────────────────────────────────────────
$statsRes = $conn->prepare(
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(file_size),0) AS total_size
     FROM doc_files WHERE uploaded_by=? AND parent_file_id IS NULL"
);
$statsRes->bind_param("i", $userId);
$statsRes->execute();
$myStats = $statsRes->get_result()->fetch_assoc();

// ── All users list (for sharing) ─────────────────────────────
$allUsersRes = $conn->query(
    "SELECT id, name, department, role FROM users WHERE is_active=1 AND id != $userId ORDER BY name"
);
$allUsers = $allUsersRes ? $allUsersRes->fetch_all(MYSQLI_ASSOC) : [];

// ── Helpers ───────────────────────────────────────────────────
function formatBytes(int $bytes): string {
    if ($bytes < 1024)        return $bytes . ' B';
    if ($bytes < 1048576)     return round($bytes / 1024, 1)    . ' KB';
    if ($bytes < 1073741824)  return round($bytes / 1048576, 1) . ' MB';
    return round($bytes / 1073741824, 2) . ' GB';
}
function fileIcon(string $ext, string $mime = ''): array {
    $ext = strtolower($ext);
    $map = [
        'pdf'  => ['fa-file-pdf',        '#ef4444', '#fef2f2'],
        'doc'  => ['fa-file-word',        '#2563eb', '#eff6ff'],
        'docx' => ['fa-file-word',        '#2563eb', '#eff6ff'],
        'xls'  => ['fa-file-excel',       '#16a34a', '#f0fdf4'],
        'xlsx' => ['fa-file-excel',       '#16a34a', '#f0fdf4'],
        'ppt'  => ['fa-file-powerpoint',  '#ea580c', '#fff7ed'],
        'pptx' => ['fa-file-powerpoint',  '#ea580c', '#fff7ed'],
        'zip'  => ['fa-file-zipper',      '#7c3aed', '#f5f3ff'],
        'rar'  => ['fa-file-zipper',      '#7c3aed', '#f5f3ff'],
        'jpg'  => ['fa-file-image',       '#0891b2', '#ecfeff'],
        'jpeg' => ['fa-file-image',       '#0891b2', '#ecfeff'],
        'png'  => ['fa-file-image',       '#0891b2', '#ecfeff'],
        'gif'  => ['fa-file-image',       '#0891b2', '#ecfeff'],
        'webp' => ['fa-file-image',       '#0891b2', '#ecfeff'],
        'svg'  => ['fa-file-image',       '#0891b2', '#ecfeff'],
        'mp4'  => ['fa-file-video',       '#9333ea', '#faf5ff'],
        'mov'  => ['fa-file-video',       '#9333ea', '#faf5ff'],
        'mp3'  => ['fa-file-audio',       '#db2777', '#fdf2f8'],
        'txt'  => ['fa-file-lines',       '#64748b', '#f8fafc'],
        'md'   => ['fa-file-code',        '#0f766e', '#f0fdfa'],
        'js'   => ['fa-file-code',        '#ca8a04', '#fefce8'],
        'ts'   => ['fa-file-code',        '#1d4ed8', '#eff6ff'],
        'php'  => ['fa-file-code',        '#7e22ce', '#faf5ff'],
        'py'   => ['fa-file-code',        '#0369a1', '#f0f9ff'],
        'css'  => ['fa-file-code',        '#0e7490', '#ecfeff'],
        'html' => ['fa-file-code',        '#b45309', '#fffbeb'],
        'json' => ['fa-file-code',        '#1e40af', '#eff6ff'],
        'sql'  => ['fa-database',         '#374151', '#f9fafb'],
    ];
    return $map[$ext] ?? ['fa-file', '#64748b', '#f8fafc'];
}
function timeAgo(string $dt): string {
    $d = time() - strtotime($dt);
    if ($d < 60)     return 'Just now';
    if ($d < 3600)   return floor($d/60)   . 'm ago';
    if ($d < 86400)  return floor($d/3600) . 'h ago';
    if ($d < 604800) return floor($d/86400). 'd ago';
    return date('d M Y', strtotime($dt));
}
function initials(string $n): string {
    $w = array_filter(explode(' ', trim($n)));
    return strtoupper(implode('', array_map(fn($x)=>mb_substr($x,0,1), array_slice($w,0,2))));
}
function avatarBg(string $n): string {
    $c=['#3b82f6','#6366f1','#8b5cf6','#ec4899','#10b981','#f59e0b','#06b6d4','#f97316'];
    return $c[abs(crc32($n))%count($c)];
}
function catBadge(string $cat): string {
    $map = [
        'Personal / HR'    => 'bg-purple-50 text-purple-700 border-purple-200',
        'Task & Project'   => 'bg-blue-50 text-blue-700 border-blue-200',
        'IT & Development' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
        'Company Policy'   => 'bg-red-50 text-red-700 border-red-200',
        'Meeting Notes'    => 'bg-amber-50 text-amber-700 border-amber-200',
        'Other'            => 'bg-gray-50 text-gray-600 border-gray-200',
    ];
    $cls = $map[$cat] ?? $map['Other'];
    return "<span class=\"inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold border {$cls}\">" . htmlspecialchars($cat) . "</span>";
}

$categories = ['Personal / HR','Task & Project','IT & Development','Company Policy','Meeting Notes','Other'];
$navItems = [
    ['label'=>'Overview',           'icon'=>'fa-solid fa-house',            'href'=>'dashboard.php'],
    ['label'=>'Tasks',              'icon'=>'fa-solid fa-list-check',       'href'=>'TasksModule.php'],
    ['label'=>'Calendar',           'icon'=>'fa-solid fa-calendar-days',    'href'=>'CalendarModule.php'],
    ['label'=>'Meetings',           'icon'=>'fa-solid fa-video','href'=>    'MeetingsModule.php'],
    ['label'=>'Messages',           'icon'=>'fa-solid fa-message','href'=>  'ChatModule.php'],
    ['label'=>'Documents',          'icon'=>'fa-solid fa-folder-open',      'href'=>'DocumentsModule.php'],
    ['label'=>'Leave Management',   'icon'=>'fa-solid fa-calendar-xmark',   'href'=>'LeaveModule.php'],
    ['label'=>'HR Portal',          'icon'=>'fa-solid fa-users',            'href'=>'HR-Module.php','roles'=>['Admin','HR Manager','HR Employee']],
    ['label'=>'Admin Panel',        'icon'=>'fa-solid fa-shield-halved',    'href'=>'AdminPanel.php','roles'=>['Admin']],
];
$filteredNav = array_filter($navItems, fn($i) => !isset($i['roles']) || in_array($userRole, $i['roles']));
$currentPage = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Documents — Enterprise One</title>
<link rel="icon" href="img/icon.png" type="image/png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@300;400;500;600;700&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">
<script src="https://cdn.tailwindcss.com"></script>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
:root {
    --primary: #0f172a;
    --accent:  #2563eb;
    --sidebar-w: 256px;
    --doc-sidebar-w: 220px;
    --font: 'IBM Plex Sans', sans-serif;
    --mono: 'IBM Plex Mono', monospace;
}
*, body { font-family: var(--font); }

/* Layout */
#sidebar { transition: transform .28s cubic-bezier(.4,0,.2,1); }
@media (min-width:1024px) { #main-wrap { margin-left: var(--sidebar-w); } }
#sb-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:30; }
#sb-overlay.open { display:block; }

::-webkit-scrollbar { width:5px; height:5px; }
::-webkit-scrollbar-thumb { background:#e2e8f0; border-radius:3px; }

/* Doc layout: left nav + main */
.doc-layout { display:flex; height:calc(100vh - 0px); overflow:hidden; }
@media (max-width:767px) { .doc-layout { flex-direction:column; height:auto; } }
.doc-sidenav {
    width: var(--doc-sidebar-w); flex-shrink:0;
    border-right:1px solid #f1f5f9; overflow-y:auto;
    background:#fff; padding:1rem 0;
}
.doc-main { flex:1; overflow-y:auto; }

/* Doc sidenav items */
.dnav-item {
    display:flex; align-items:center; gap:.6rem;
    padding:.5rem 1rem; border-radius:8px; margin:0 .5rem .1rem;
    font-size:.83rem; font-weight:500; color:#64748b; cursor:pointer;
    transition:all .12s ease; text-decoration:none;
    white-space:nowrap;
}
.dnav-item:hover { background:#f8fafc; color:#0f172a; }
.dnav-item.active { background:#eff6ff; color:#2563eb; font-weight:600; }
.dnav-item .fa { width:16px; text-align:center; flex-shrink:0; }

.dnav-section { font-size:.68rem; font-weight:700; color:#94a3b8; text-transform:uppercase;
                letter-spacing:.08em; padding:.75rem 1.5rem .35rem; }

/* Folder items in sidenav */
.folder-nav-item {
    display:flex; align-items:center; gap:.5rem;
    padding:.4rem .75rem .4rem 1.5rem; border-radius:6px; margin:0 .5rem .1rem;
    font-size:.8rem; color:#64748b; cursor:pointer; transition:all .12s;
    text-decoration:none;
}
.folder-nav-item:hover { background:#f8fafc; color:#374151; }
.folder-nav-item.active { background:#eff6ff; color:#2563eb; }

/* File cards - grid */
.file-card {
    background:#fff; border-radius:12px; border:1.5px solid #f1f5f9;
    transition:all .15s ease; cursor:pointer; overflow:hidden;
    position:relative;
}
.file-card:hover { border-color:#bfdbfe; box-shadow:0 4px 20px rgba(37,99,235,.1); transform:translateY(-1px); }
.file-card.selected { border-color:#2563eb; box-shadow:0 0 0 3px rgba(37,99,235,.15); }

/* File rows - list */
.file-row {
    display:flex; align-items:center; gap:.875rem; padding:.75rem 1rem;
    border-bottom:1px solid #f8fafc; transition:background .1s; cursor:pointer;
}
.file-row:hover { background:#fafbff; }
.file-row:last-child { border-bottom:none; }
.file-row.selected { background:#eff6ff; }

/* File icon */
.file-icon {
    width:44px; height:44px; border-radius:10px;
    display:flex; align-items:center; justify-content:center; flex-shrink:0;
    font-size:1.2rem;
}
.file-icon-sm {
    width:34px; height:34px; border-radius:8px;
    display:flex; align-items:center; justify-content:center; flex-shrink:0;
    font-size:.95rem;
}

/* Folder card */
.folder-card {
    background:#fff; border-radius:12px; border:1.5px solid #f1f5f9;
    padding:1rem 1.1rem; transition:all .15s ease; cursor:pointer;
    display:flex; align-items:center; gap:.75rem;
}
.folder-card:hover { border-color:#fde68a; box-shadow:0 4px 16px rgba(245,158,11,.12); transform:translateY(-1px); }

/* Upload drop zone */
.drop-zone {
    border:2px dashed #e2e8f0; border-radius:14px; padding:2.5rem;
    text-align:center; transition:all .2s ease; cursor:pointer;
    background:#fafbff;
}
.drop-zone.dragging { border-color:#2563eb; background:#eff6ff; transform:scale(1.01); }
.drop-zone:hover { border-color:#93c5fd; }

/* Modal */
.modal-overlay {
    display:none; position:fixed; inset:0;
    background:rgba(15,23,42,.6); z-index:200;
    align-items:center; justify-content:center;
    backdrop-filter:blur(6px);
}
.modal-overlay.open { display:flex; }
.modal {
    background:#fff; border-radius:18px; padding:1.75rem;
    width:100%; max-width:560px; max-height:92vh; overflow-y:auto;
    box-shadow:0 32px 80px rgba(0,0,0,.25);
    animation:rise .2s ease; margin:1rem;
}
.modal.wide  { max-width:680px; }
.modal.xlwide { max-width:860px; }

@keyframes rise {
    from { opacity:0; transform:translateY(10px) scale(.98); }
    to   { opacity:1; transform:translateY(0)  scale(1); }
}

/* Preview modal */
.preview-modal {
    background:#0f172a; border-radius:16px; padding:0;
    width:95vw; max-width:1000px; max-height:92vh;
    overflow:hidden; display:flex; flex-direction:column;
    box-shadow:0 32px 80px rgba(0,0,0,.5);
    animation:rise .2s ease; margin:1rem;
}
.preview-bar {
    background:#1e293b; padding:.875rem 1.25rem;
    display:flex; align-items:center; gap:1rem; flex-shrink:0;
}
.preview-body { flex:1; overflow:auto; display:flex; align-items:center; justify-content:center; min-height:400px; }

/* Form controls */
.fl { display:block; font-size:.7rem; font-weight:700; color:#64748b;
      text-transform:uppercase; letter-spacing:.06em; margin-bottom:.35rem; }
.fi {
    width:100%; border:1.5px solid #e2e8f0; border-radius:9px;
    padding:.65rem .9rem; font-size:.875rem; color:#111827;
    font-family:var(--font); outline:none;
    transition:border-color .15s, box-shadow .15s; background:#fff;
}
.fi:focus { border-color:#2563eb; box-shadow:0 0 0 3px rgba(37,99,235,.12); }
select.fi {
    appearance:none; -webkit-appearance:none;
    background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
    background-repeat:no-repeat; background-position:right .9rem center; padding-right:2.5rem;
}
textarea.fi { resize:vertical; min-height:80px; }

/* Toast */
#toast {
    position:fixed; bottom:1.5rem; right:1.5rem;
    background:#0f172a; color:#fff; padding:.85rem 1.3rem;
    border-radius:12px; font-size:.875rem; z-index:600;
    display:none; align-items:center; gap:.65rem;
    box-shadow:0 8px 30px rgba(0,0,0,.25); min-width:260px;
}
#toast.show { display:flex; animation:rise .2s ease; }
#toast.success { border-left:3px solid #10b981; }
#toast.error   { border-left:3px solid #ef4444; }
#toast.info    { border-left:3px solid #2563eb; }

/* Star button */
.star-btn { color:#d1d5db; transition:color .15s, transform .15s; }
.star-btn.starred { color:#f59e0b; }
.star-btn:hover   { color:#f59e0b; transform:scale(1.2); }

/* Upload progress */
.upload-bar { height:4px; border-radius:2px; background:#e2e8f0; overflow:hidden; margin-top:.5rem; }
.upload-fill { height:100%; background:#2563eb; border-radius:2px; transition:width .3s ease; }

/* Context menu */
.ctx-menu {
    position:absolute; background:#fff; border:1px solid #f1f5f9;
    border-radius:12px; box-shadow:0 8px 30px rgba(0,0,0,.12);
    padding:.5rem; min-width:180px; z-index:300;
    animation:rise .15s ease;
}
.ctx-item {
    display:flex; align-items:center; gap:.65rem; padding:.55rem .85rem;
    border-radius:7px; font-size:.83rem; cursor:pointer; transition:background .1s;
    color:#374151;
}
.ctx-item:hover { background:#f8fafc; }
.ctx-item.danger { color:#ef4444; }
.ctx-item.danger:hover { background:#fef2f2; }

/* Storage bar */
.storage-bar { height:6px; border-radius:3px; background:#f1f5f9; overflow:hidden; }
.storage-fill { height:100%; border-radius:3px; background:linear-gradient(90deg,#2563eb,#7c3aed); }

/* Selection toolbar */
#sel-toolbar {
    position:fixed; bottom:2rem; left:50%; transform:translateX(-50%);
    background:#0f172a; color:#fff; border-radius:14px; padding:.75rem 1.25rem;
    display:none; align-items:center; gap:1rem; z-index:100;
    box-shadow:0 8px 30px rgba(0,0,0,.3); white-space:nowrap;
}
#sel-toolbar.show { display:flex; animation:rise .2s ease; }

/* Tag input */
.tag-pill { display:inline-flex; align-items:center; gap:.35rem;
            background:#eff6ff; color:#1d4ed8; font-size:.75rem; font-weight:600;
            padding:.2rem .6rem; border-radius:999px; }
</style>
</head>
<?php include 'sidebar_component.php'; ?>
<body class="bg-slate-50 antialiased">

<div id="toast"><i class="fa-solid fa-circle-check" id="toast-icon"></i><span id="toast-msg"></span></div>

<div id="ctx-menu" class="ctx-menu hidden"></div>
<div id="sel-toolbar">
    <span id="sel-count" class="text-sm font-semibold">0 selected</span>
    <div class="h-4 w-px bg-white/20"></div>
    <button onclick="downloadSelected()" class="flex items-center gap-1.5 text-sm hover:text-blue-300 transition-colors"><i class="fa-solid fa-download text-xs"></i> Download</button>
    <button onclick="moveSelected()" class="flex items-center gap-1.5 text-sm hover:text-blue-300 transition-colors"><i class="fa-solid fa-folder-open text-xs"></i> Move</button>
    <button onclick="deleteSelected()" class="flex items-center gap-1.5 text-sm hover:text-red-400 transition-colors"><i class="fa-solid fa-trash text-xs"></i> Delete</button>
    <button onclick="clearSelection()" class="text-gray-400 hover:text-white transition-colors"><i class="fa-solid fa-xmark"></i></button>
</div>

<!-- ════════════════════════ SIDEBAR ════════════════════════ -->


<!-- Mobile topbar -->


<!-- ════════════════════════ MAIN WRAP ════════════════════════ -->
<div id="main-wrap" class="min-h-screen pt-14 lg:pt-0">
<div class="doc-layout">

    <!-- ── DOCUMENT SIDENAV ── -->
    <div class="doc-sidenav hidden md:flex flex-col">

        <!-- Upload button -->
        <div class="px-3 pb-3">
            <button onclick="openModal('modal-upload')"
                class="flex items-center justify-center gap-2 w-full py-2.5 bg-[#2563eb] text-white
                       rounded-xl text-sm font-semibold hover:bg-blue-700 transition-colors shadow-sm shadow-blue-200">
                <i class="fa-solid fa-cloud-arrow-up text-sm"></i> Upload
            </button>
        </div>

        <!-- Views -->
        <div class="dnav-section">Drive</div>
        <?php
        $views = [
            ['id'=>'my',      'label'=>'My Drive',        'icon'=>'fa-solid fa-hard-drive',    'href'=>'?view=my'],
            ['id'=>'recent',  'label'=>'Recent',          'icon'=>'fa-solid fa-clock-rotate-left','href'=>'?view=recent'],
            ['id'=>'starred', 'label'=>'Starred',         'icon'=>'fa-solid fa-star',           'href'=>'?view=starred'],
            ['id'=>'shared',  'label'=>'Shared with Me',  'icon'=>'fa-solid fa-share-nodes',    'href'=>'?view=shared'],
            ['id'=>'company', 'label'=>'Company Docs',    'icon'=>'fa-solid fa-building',       'href'=>'?view=company'],
        ];
        foreach ($views as $v):
            $active = ($currentView === $v['id']);
        ?>
        <a href="<?= $v['href'] ?>" class="dnav-item <?= $active ? 'active' : '' ?>">
            <i class="<?= $v['icon'] ?> fa"></i>
            <span class="flex-1"><?= $v['label'] ?></span>
        </a>
        <?php endforeach; ?>

        <?php if ($canManage && $pendingCount > 0): ?>
        <a href="?view=pending" class="dnav-item <?= $currentView==='pending' ? 'active' : '' ?>">
            <i class="fa-solid fa-hourglass-half fa text-amber-500"></i>
            <span class="flex-1">Pending Approval</span>
            <span class="bg-amber-400 text-amber-900 text-[10px] font-bold px-1.5 py-0.5 rounded-full"><?= $pendingCount ?></span>
        </a>
        <?php endif; ?>

        <!-- My folders tree -->
        <?php if (!empty($myFolders)): ?>
        <div class="dnav-section mt-2">My Folders</div>
        <?php foreach ($myFolders as $f): ?>
        <a href="?view=my&folder=<?= $f['id'] ?>"
           class="folder-nav-item <?= $currentFolderId==$f['id'] ? 'active' : '' ?>">
            <i class="fa-solid fa-folder text-amber-400 text-sm"></i>
            <span class="truncate"><?= htmlspecialchars($f['name']) ?></span>
        </a>
        <?php endforeach; ?>
        <?php endif; ?>

        <!-- Company folders -->
        <?php if (!empty($companyFolders)): ?>
        <div class="dnav-section mt-2">Company</div>
        <?php foreach ($companyFolders as $f): ?>
        <a href="?view=company&folder=<?= $f['id'] ?>"
           class="folder-nav-item <?= $currentFolderId==$f['id'] ? 'active' : '' ?>">
            <i class="fa-solid fa-folder text-blue-400 text-sm"></i>
            <span class="truncate"><?= htmlspecialchars($f['name']) ?></span>
        </a>
        <?php endforeach; ?>
        <?php endif; ?>

        <!-- Storage indicator -->
        <div class="mt-auto px-4 pb-4 pt-3 border-t border-gray-100">
            <?php
            $usedBytes = (int)($myStats['total_size'] ?? 0);
            $limitBytes = 1073741824; // 1 GB per user (configurable)
            $usedPct = min(100, round(($usedBytes / $limitBytes) * 100));
            ?>
            <p class="text-xs text-gray-400 font-semibold uppercase tracking-wide mb-1.5">Storage</p>
            <div class="storage-bar mb-1.5"><div class="storage-fill" style="width:<?= $usedPct ?>%"></div></div>
            <p class="text-xs text-gray-500"><?= formatBytes($usedBytes) ?> / 1 GB used</p>
        </div>
    </div>

    <!-- ── DOCUMENT MAIN ── -->
    <div class="doc-main bg-slate-50">
    <div class="p-5 sm:p-6 max-w-screen-2xl">

        <!-- Flash messages -->
        <?php if ($flashOk): ?>
        <div class="flex items-center gap-3 bg-green-50 border border-green-200 text-green-800 rounded-xl p-3.5 mb-4 text-sm">
            <i class="fa-solid fa-circle-check text-green-500 flex-shrink-0"></i>
            <span><?= htmlspecialchars($flashOk) ?></span>
            <button onclick="this.parentElement.remove()" class="ml-auto text-green-400 hover:text-green-600"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <?php endif; ?>

        <!-- Topbar: breadcrumb + search + view toggle -->
        <div class="flex items-center gap-3 mb-5 flex-wrap">

            <!-- Breadcrumb -->
            <div class="flex items-center gap-1.5 flex-1 min-w-0 text-sm">
                <a href="?view=<?= htmlspecialchars($currentView) ?>"
                   class="text-gray-400 hover:text-gray-700 transition-colors flex-shrink-0">
                    <?= htmlspecialchars($pageTitle) ?>
                </a>
                <?php foreach ($breadcrumbs as $crumb): ?>
                <i class="fa-solid fa-chevron-right text-gray-300 text-xs flex-shrink-0"></i>
                <a href="?view=<?= $currentView ?>&folder=<?= $crumb['id'] ?>"
                   class="text-gray-600 hover:text-gray-900 truncate max-w-[150px] transition-colors">
                    <?= htmlspecialchars($crumb['name']) ?>
                </a>
                <?php endforeach; ?>
            </div>

            <!-- Search -->
            <form method="GET" action="" class="relative hidden sm:block">
                <input type="hidden" name="view" value="search">
                <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                <input type="text" name="q" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
                    placeholder="Search files…"
                    class="pl-8 pr-4 py-2 border border-gray-200 rounded-lg text-sm
                           focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white w-52">
            </form>

            <!-- New folder -->
            <?php if ($currentView === 'my'): ?>
            <button onclick="openModal('modal-new-folder')"
                class="flex items-center gap-1.5 px-3.5 py-2 border border-gray-200 bg-white
                       rounded-xl text-sm font-semibold text-gray-600 hover:bg-gray-50 transition-colors">
                <i class="fa-solid fa-folder-plus text-amber-400 text-xs"></i> New Folder
            </button>
            <?php endif; ?>

            <!-- View toggle -->
            <div class="flex items-center bg-white border border-gray-200 rounded-xl overflow-hidden p-0.5">
                <button id="btn-grid" onclick="setView('grid')"
                    class="p-2 rounded-lg hover:bg-gray-100 transition-colors text-gray-500 bg-gray-100">
                    <i class="fa-solid fa-grid-2 text-sm"></i>
                </button>
                <button id="btn-list" onclick="setView('list')"
                    class="p-2 rounded-lg hover:bg-gray-100 transition-colors text-gray-400">
                    <i class="fa-solid fa-list text-sm"></i>
                </button>
            </div>
        </div>

        <!-- ── PENDING APPROVAL BANNER ── -->
        <?php if ($currentView === 'pending' && $canManage): ?>
        <div class="flex items-center gap-3 bg-amber-50 border border-amber-200 text-amber-800 rounded-xl p-3.5 mb-4 text-sm">
            <i class="fa-solid fa-hourglass-half text-amber-500 flex-shrink-0"></i>
            <span><strong><?= count($files) ?></strong> document<?= count($files)!==1?'s':'' ?> waiting for your approval before being visible company-wide.</span>
        </div>
        <?php endif; ?>

        <!-- ── FOLDERS ROW ── -->
        <?php if (!empty($folders)): ?>
        <div class="mb-4">
            <p class="text-xs font-bold text-gray-400 uppercase tracking-wide mb-2.5">Folders</p>
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-3">
                <?php foreach ($folders as $f): ?>
                <a href="?view=<?= $currentView ?>&folder=<?= $f['id'] ?>" class="folder-card group">
                    <div class="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0"
                         style="background:<?= htmlspecialchars($f['color'] ?? '#3b82f6') ?>20">
                        <i class="fa-solid fa-folder text-lg" style="color:<?= htmlspecialchars($f['color'] ?? '#3b82f6') ?>"></i>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-semibold text-gray-900 truncate"><?= htmlspecialchars($f['name']) ?></p>
                        <p class="text-xs text-gray-400"><?= htmlspecialchars($f['scope'] ?? '') ?></p>
                    </div>
                    <?php if (!$f['is_system'] && ($f['owner_id'] == $userId || $isAdmin)): ?>
                    <button onclick="event.preventDefault(); deleteFolder(<?= $f['id'] ?>, '<?= htmlspecialchars(addslashes($f['name'])) ?>')"
                        class="opacity-0 group-hover:opacity-100 p-1 rounded-lg hover:bg-red-50 text-gray-300 hover:text-red-400 transition-all flex-shrink-0">
                        <i class="fa-solid fa-trash text-xs"></i>
                    </button>
                    <?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- ── FILES ── -->
        <?php if (empty($files) && empty($folders)): ?>
        <div class="text-center py-20 text-gray-400">
            <i class="fa-solid fa-folder-open text-6xl mb-4 block" style="opacity:.15"></i>
            <p class="font-semibold text-gray-500 text-base mb-1">
                <?= $currentView === 'starred' ? 'No starred files yet' :
                   ($currentView === 'search'  ? 'No files match your search' :
                                                 'No files here yet') ?>
            </p>
            <p class="text-sm">
                <?= $currentView === 'my' ? 'Upload files or create folders to get started.' :
                   ($currentView === 'starred' ? 'Star files to find them quickly.' : '') ?>
            </p>
            <?php if ($currentView === 'my'): ?>
            <button onclick="openModal('modal-upload')" class="mt-4 inline-flex items-center gap-2 bg-[#2563eb] text-white px-5 py-2.5 rounded-xl text-sm font-semibold hover:bg-blue-700 transition-colors">
                <i class="fa-solid fa-cloud-arrow-up text-xs"></i> Upload Your First File
            </button>
            <?php endif; ?>
        </div>
        <?php elseif (!empty($files)): ?>

        <!-- Files header -->
        <div class="flex items-center justify-between mb-3">
            <p class="text-xs font-bold text-gray-400 uppercase tracking-wide">
                Files <span class="font-normal text-gray-400 normal-case">(<?= count($files) ?>)</span>
            </p>
            <!-- Category filter -->
            <select id="cat-filter" onchange="filterFiles()" class="text-xs border border-gray-200 rounded-lg px-2.5 py-1.5 text-gray-500 focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                <option value="">All categories</option>
                <?php foreach ($categories as $cat): ?>
                <option><?= htmlspecialchars($cat) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <!-- GRID VIEW -->
        <div id="view-grid" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-3.5">
            <?php foreach ($files as $f):
                [$icon, $iconColor, $iconBg] = fileIcon($f['extension'] ?? pathinfo($f['name'], PATHINFO_EXTENSION));
                $isStarred = in_array($f['id'], $starredIds);
                $fName     = htmlspecialchars($f['name']);
                $fId       = $f['id'];
                $isOwner   = ($f['uploaded_by'] == $userId);
                $isImage   = in_array(strtolower($f['extension'] ?? ''), ['jpg','jpeg','png','gif','webp','svg']);
                $isPdf     = strtolower($f['extension'] ?? '') === 'pdf';
            ?>
            <div class="file-card file-item"
                 data-id="<?= $fId ?>"
                 data-name="<?= strtolower(htmlspecialchars($f['name'])) ?>"
                 data-cat="<?= htmlspecialchars($f['category']) ?>"
                 data-path="<?= htmlspecialchars($f['file_path']) ?>"
                 data-ext="<?= htmlspecialchars($f['extension'] ?? '') ?>"
                 data-mime="<?= htmlspecialchars($f['mime_type'] ?? '') ?>"
                 ondblclick="previewFile(<?= $fId ?>)"
                 oncontextmenu="showCtxMenu(event, <?= $fId ?>, <?= $isOwner?1:0 ?>, '<?= htmlspecialchars(addslashes($f['name'])) ?>', '<?= htmlspecialchars(addslashes($f['file_path'])) ?>')">

                <!-- Status ribbon -->
                <?php if ($f['status'] === 'Pending'): ?>
                <div class="absolute top-2 left-2 bg-amber-400 text-amber-900 text-[10px] font-bold px-1.5 py-0.5 rounded-full z-10">Pending</div>
                <?php elseif ($f['status'] === 'Rejected'): ?>
                <div class="absolute top-2 left-2 bg-red-400 text-white text-[10px] font-bold px-1.5 py-0.5 rounded-full z-10">Rejected</div>
                <?php endif; ?>

                <!-- Star -->
                <button onclick="event.stopPropagation(); toggleStar(<?= $fId ?>, this)"
                    class="star-btn <?= $isStarred ? 'starred' : '' ?> absolute top-2 right-2 z-10 p-1">
                    <i class="fa-<?= $isStarred ? 'solid' : 'regular' ?> fa-star text-sm"></i>
                </button>

                <!-- Thumbnail or icon -->
                <div class="h-28 flex items-center justify-center border-b border-gray-50"
                     style="background:<?= $iconBg ?>">
                    <?php if ($isImage): ?>
                    <img src="<?= htmlspecialchars($f['file_path']) ?>" alt="<?= $fName ?>"
                         class="max-h-full max-w-full object-cover" onerror="this.parentElement.innerHTML='<i class=\'fa-solid <?= $icon ?>\' style=\'font-size:2.5rem;color:<?= $iconColor ?>\'></i>'">
                    <?php else: ?>
                    <i class="fa-solid <?= $icon ?> text-5xl" style="color:<?= $iconColor ?>"></i>
                    <?php endif; ?>
                </div>

                <div class="p-3">
                    <p class="text-sm font-semibold text-gray-900 truncate mb-0.5"><?= $fName ?></p>
                    <p class="text-xs text-gray-400"><?= formatBytes((int)$f['file_size']) ?> · <?= timeAgo($f['created_at']) ?></p>
                    <div class="mt-1.5"><?= catBadge($f['category']) ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- LIST VIEW -->
        <div id="view-list" class="hidden bg-white rounded-xl border border-gray-100 overflow-hidden shadow-sm">
            <!-- List header -->
            <div class="flex items-center gap-4 px-4 py-2.5 border-b border-gray-50 bg-gray-50">
                <div class="w-6 flex-shrink-0">
                    <input type="checkbox" id="select-all" onchange="toggleSelectAll(this)" class="rounded border-gray-300">
                </div>
                <p class="text-xs font-bold text-gray-400 uppercase tracking-wide flex-1">Name</p>
                <p class="text-xs font-bold text-gray-400 uppercase tracking-wide w-28 hidden sm:block">Category</p>
                <p class="text-xs font-bold text-gray-400 uppercase tracking-wide w-20 hidden md:block">Size</p>
                <p class="text-xs font-bold text-gray-400 uppercase tracking-wide w-24 hidden lg:block">Modified</p>
                <p class="text-xs font-bold text-gray-400 uppercase tracking-wide w-24 hidden xl:block">Uploaded by</p>
                <div class="w-20 flex-shrink-0"></div>
            </div>
            <?php foreach ($files as $f):
                [$icon, $iconColor, $iconBg] = fileIcon($f['extension'] ?? pathinfo($f['name'], PATHINFO_EXTENSION));
                $isStarred = in_array($f['id'], $starredIds);
                $isOwner   = ($f['uploaded_by'] == $userId);
            ?>
            <div class="file-row file-item"
                 data-id="<?= $f['id'] ?>"
                 data-name="<?= strtolower(htmlspecialchars($f['name'])) ?>"
                 data-cat="<?= htmlspecialchars($f['category']) ?>"
                 data-path="<?= htmlspecialchars($f['file_path']) ?>"
                 data-ext="<?= htmlspecialchars($f['extension'] ?? '') ?>"
                 ondblclick="previewFile(<?= $f['id'] ?>)"
                 oncontextmenu="showCtxMenu(event, <?= $f['id'] ?>, <?= $isOwner?1:0 ?>, '<?= htmlspecialchars(addslashes($f['name'])) ?>', '<?= htmlspecialchars(addslashes($f['file_path'])) ?>')">

                <div class="w-6 flex-shrink-0" onclick="event.stopPropagation()">
                    <input type="checkbox" class="file-checkbox rounded border-gray-300" data-id="<?= $f['id'] ?>" onchange="updateSelection()">
                </div>

                <div class="file-icon-sm flex-shrink-0" style="background:<?= $iconBg ?>">
                    <i class="fa-solid <?= $icon ?>" style="color:<?= $iconColor ?>"></i>
                </div>

                <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold text-gray-900 truncate"><?= htmlspecialchars($f['name']) ?></p>
                    <?php if ($f['status'] === 'Pending'): ?>
                    <span class="text-[10px] font-bold text-amber-600 bg-amber-50 px-1.5 py-0.5 rounded-full">Pending</span>
                    <?php endif; ?>
                </div>

                <div class="w-28 hidden sm:block"><?= catBadge($f['category']) ?></div>
                <p class="w-20 text-xs text-gray-400 hidden md:block"><?= formatBytes((int)$f['file_size']) ?></p>
                <p class="w-24 text-xs text-gray-400 hidden lg:block"><?= timeAgo($f['updated_at']) ?></p>
                <p class="w-24 text-xs text-gray-500 hidden xl:block truncate"><?= htmlspecialchars($f['uploader_name'] ?? '') ?></p>

                <div class="w-20 flex items-center justify-end gap-1 flex-shrink-0" onclick="event.stopPropagation()">
                    <button onclick="toggleStar(<?= $f['id'] ?>, this)" class="star-btn <?= $isStarred?'starred':'' ?> p-1.5 rounded-lg hover:bg-gray-100 transition-colors">
                        <i class="fa-<?= $isStarred?'solid':'regular' ?> fa-star text-xs"></i>
                    </button>
                    <button onclick="previewFile(<?= $f['id'] ?>)" class="p-1.5 rounded-lg hover:bg-blue-50 text-gray-400 hover:text-blue-600 transition-colors" title="Preview">
                        <i class="fa-solid fa-eye text-xs"></i>
                    </button>
                    <a href="doc_actions.php?action=download&id=<?= $f['id'] ?>&csrf=<?= $csrf ?>"
                       class="p-1.5 rounded-lg hover:bg-gray-100 text-gray-400 hover:text-gray-700 transition-colors" title="Download">
                        <i class="fa-solid fa-download text-xs"></i>
                    </a>
                    <?php if ($canManage && $f['status'] === 'Pending'): ?>
                    <button onclick="approveFile(<?= $f['id'] ?>)" class="p-1.5 rounded-lg hover:bg-green-50 text-gray-400 hover:text-green-600 transition-colors" title="Approve">
                        <i class="fa-solid fa-check text-xs"></i>
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

    </div><!-- /.p-5 -->
    </div><!-- /.doc-main -->

</div><!-- /.doc-layout -->
</div><!-- /#main-wrap -->

<!-- ══════════════════════════════════════════════════════════
     MODALS
══════════════════════════════════════════════════════════ -->

<!-- UPLOAD MODAL -->
<div class="modal-overlay" id="modal-upload" onclick="closeModalOutside(event,'modal-upload')">
<div class="modal wide" onclick="event.stopPropagation()">
    <div class="flex items-start justify-between mb-5">
        <div>
            <h3 class="text-lg font-bold text-gray-900">Upload Documents</h3>
            <p class="text-xs text-gray-400 mt-0.5">Supports PDF, Word, Excel, images, zip, code files — up to 50MB each</p>
        </div>
        <button onclick="closeModal('modal-upload')" class="p-2 rounded-xl hover:bg-gray-100 text-gray-400 hover:text-gray-600 transition-colors">
            <i class="fa-solid fa-xmark text-lg"></i>
        </button>
    </div>

    <form id="form-upload" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <?php if ($currentFolderId): ?>
        <input type="hidden" name="folder_id" value="<?= $currentFolderId ?>">
        <?php endif; ?>

        <!-- Drop zone -->
        <div class="drop-zone mb-5" id="drop-zone"
             onclick="document.getElementById('file-input').click()"
             ondragover="event.preventDefault(); this.classList.add('dragging')"
             ondragleave="this.classList.remove('dragging')"
             ondrop="handleDrop(event)">
            <i class="fa-solid fa-cloud-arrow-up text-4xl text-gray-300 mb-3 block"></i>
            <p class="font-semibold text-gray-600 mb-1">Drag & drop files here</p>
            <p class="text-sm text-gray-400">or click to browse</p>
            <input type="file" id="file-input" name="files[]" multiple class="hidden"
                   accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.md,.jpg,.jpeg,.png,.gif,.webp,.zip,.rar,.mp4,.mp3,.js,.ts,.php,.py,.css,.html,.json,.sql,.csv"
                   onchange="handleFileSelect(this.files)">
        </div>

        <!-- File list preview -->
        <div id="upload-file-list" class="space-y-2 mb-4 hidden"></div>

        <!-- Metadata -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
            <div>
                <label class="fl">Category *</label>
                <select name="category" required class="fi">
                    <?php foreach ($categories as $cat): ?>
                    <option><?= htmlspecialchars($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="fl">Visibility</label>
                <select name="scope" id="upload-scope" class="fi" onchange="toggleApprovalNote()">
                    <option value="Private">Private (only me)</option>
                    <option value="Department">Department (<?= htmlspecialchars($userDept) ?>)</option>
                    <option value="Company">Company-wide</option>
                </select>
            </div>
        </div>
        <div class="mb-4">
            <label class="fl">Description <span class="text-gray-400 font-normal normal-case">(optional)</span></label>
            <textarea name="description" class="fi" rows="2" placeholder="Brief description of this document…"></textarea>
        </div>
        <div class="mb-4">
            <label class="fl">Tags <span class="text-gray-400 font-normal normal-case">(comma separated)</span></label>
            <input type="text" name="tags" class="fi" placeholder="e.g. contract, 2025, HR, onboarding">
        </div>

        <!-- Company-wide approval note -->
        <div id="approval-note" class="hidden flex items-start gap-2 bg-amber-50 border border-amber-200 rounded-xl p-3.5 mb-4 text-sm text-amber-800">
            <i class="fa-solid fa-circle-info text-amber-500 flex-shrink-0 mt-0.5"></i>
            <span>Company-wide documents require manager approval before they are visible to all users.</span>
        </div>

        <!-- Upload progress -->
        <div id="upload-progress-area" class="hidden mb-4">
            <div class="flex justify-between text-xs text-gray-500 mb-1">
                <span id="progress-label">Uploading…</span>
                <span id="progress-pct">0%</span>
            </div>
            <div class="upload-bar"><div class="upload-fill" id="progress-bar" style="width:0%"></div></div>
        </div>

        <div class="flex justify-end gap-2">
            <button type="button" onclick="closeModal('modal-upload'); resetUploadForm()"
                class="px-5 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-semibold transition-colors">
                Cancel
            </button>
            <button type="submit" id="btn-upload"
                class="flex items-center gap-2 px-6 py-2.5 bg-[#2563eb] text-white rounded-xl text-sm font-semibold hover:bg-blue-700 transition-colors shadow-sm shadow-blue-100">
                <span id="btn-upload-text">Upload</span>
                <i id="btn-upload-spin" class="fa-solid fa-circle-notch fa-spin hidden text-xs"></i>
            </button>
        </div>
    </form>
</div>
</div>

<!-- NEW FOLDER MODAL -->
<div class="modal-overlay" id="modal-new-folder" onclick="closeModalOutside(event,'modal-new-folder')">
<div class="modal" onclick="event.stopPropagation()" style="max-width:400px">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">New Folder</h3>
        <button onclick="closeModal('modal-new-folder')" class="p-2 rounded-xl hover:bg-gray-100 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-xmark text-lg"></i></button>
    </div>
    <form method="POST" action="doc_actions.php" class="space-y-4">
        <input type="hidden" name="action" value="create_folder">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <?php if ($currentFolderId): ?>
        <input type="hidden" name="parent_id" value="<?= $currentFolderId ?>">
        <?php endif; ?>
        <div>
            <label class="fl">Folder Name *</label>
            <input type="text" name="name" required autofocus class="fi" placeholder="e.g. Q1 Reports">
        </div>
        <div>
            <label class="fl">Colour</label>
            <div class="flex gap-2 mt-1">
                <?php foreach (['#3b82f6','#8b5cf6','#10b981','#f59e0b','#ec4899','#ef4444','#06b6d4','#64748b'] as $color): ?>
                <label class="cursor-pointer">
                    <input type="radio" name="color" value="<?= $color ?>" class="hidden" <?= $color==='#3b82f6'?'checked':'' ?>>
                    <div class="w-7 h-7 rounded-full border-2 border-transparent hover:border-gray-400 transition-all folder-color-opt"
                         style="background:<?= $color ?>" data-color="<?= $color ?>"></div>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeModal('modal-new-folder')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-semibold">Cancel</button>
            <button type="submit" class="px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">Create Folder</button>
        </div>
    </form>
</div>
</div>

<!-- SHARE MODAL -->
<div class="modal-overlay" id="modal-share" onclick="closeModalOutside(event,'modal-share')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Share Document</h3>
        <button onclick="closeModal('modal-share')" class="p-2 rounded-xl hover:bg-gray-100 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-xmark text-lg"></i></button>
    </div>
    <div id="share-filename" class="flex items-center gap-3 p-3.5 bg-gray-50 rounded-xl mb-5">
        <i class="fa-solid fa-file text-blue-500 text-lg"></i>
        <p class="text-sm font-semibold text-gray-700" id="share-file-name-label">File name</p>
    </div>
    <input type="hidden" id="share-file-id">
    <div class="space-y-4">
        <div>
            <label class="fl">Share with</label>
            <select id="share-type" class="fi" onchange="toggleShareTarget()">
                <option value="user">Specific User</option>
                <option value="department">Entire Department</option>
                <option value="company">Company-wide</option>
            </select>
        </div>
        <div id="share-user-row">
            <label class="fl">User</label>
            <select id="share-user-sel" class="fi">
                <option value="">Select user…</option>
                <?php foreach ($allUsers as $u): ?>
                <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['name']) ?> (<?= htmlspecialchars($u['role']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div id="share-dept-row" class="hidden">
            <label class="fl">Department</label>
            <select id="share-dept-sel" class="fi">
                <?php foreach (array_unique(array_column($allUsers, 'department')) as $d): ?>
                <option><?= htmlspecialchars($d) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <label class="flex items-center gap-2.5 text-sm text-gray-700 cursor-pointer select-none">
            <input type="checkbox" id="share-can-edit" class="w-4 h-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
            Allow editing (re-upload new version)
        </label>
    </div>
    <div class="flex justify-end gap-2 pt-4">
        <button type="button" onclick="closeModal('modal-share')" class="px-4 py-2.5 border border-gray-200 rounded-xl text-sm text-gray-600 hover:bg-gray-50 font-semibold">Cancel</button>
        <button onclick="confirmShare()"
            class="flex items-center gap-2 px-5 py-2.5 bg-[#0f172a] text-white rounded-xl text-sm font-semibold hover:bg-slate-800 transition-colors">
            <i class="fa-solid fa-share-nodes text-xs"></i> Share
        </button>
    </div>
</div>
</div>

<!-- FILE DETAILS / PREVIEW MODAL -->
<div class="modal-overlay" id="modal-preview" onclick="closeModalOutside(event,'modal-preview')">
<div class="preview-modal" onclick="event.stopPropagation()">
    <div class="preview-bar">
        <div id="preview-icon" class="w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0 text-white">
            <i class="fa-solid fa-file text-sm"></i>
        </div>
        <div class="flex-1 min-w-0">
            <p id="preview-filename" class="text-white font-semibold text-sm truncate"></p>
            <p id="preview-meta" class="text-gray-400 text-xs"></p>
        </div>
        <div class="flex items-center gap-2 flex-shrink-0">
            <a id="preview-download-btn" href="#" class="flex items-center gap-1.5 px-3 py-1.5 bg-white/10 hover:bg-white/20 text-white rounded-lg text-xs font-semibold transition-colors">
                <i class="fa-solid fa-download text-xs"></i> Download
            </a>
            <button id="preview-share-btn" onclick="openShareFromPreview()" class="flex items-center gap-1.5 px-3 py-1.5 bg-white/10 hover:bg-white/20 text-white rounded-lg text-xs font-semibold transition-colors">
                <i class="fa-solid fa-share-nodes text-xs"></i> Share
            </button>
            <button onclick="closeModal('modal-preview')" class="p-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-white transition-colors">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
    </div>
    <div class="preview-body p-4" id="preview-body">
        <p class="text-gray-400 text-sm">Loading…</p>
    </div>
    <!-- File details panel -->
    <div class="bg-[#1e293b] px-5 py-3.5 flex flex-wrap gap-5 text-xs text-gray-400 flex-shrink-0 border-t border-white/5">
        <div><span class="text-gray-500 font-medium block mb-0.5">Category</span><span id="prev-cat" class="text-gray-300"></span></div>
        <div><span class="text-gray-500 font-medium block mb-0.5">Size</span><span id="prev-size" class="text-gray-300"></span></div>
        <div><span class="text-gray-500 font-medium block mb-0.5">Uploaded</span><span id="prev-date" class="text-gray-300"></span></div>
        <div><span class="text-gray-500 font-medium block mb-0.5">By</span><span id="prev-by" class="text-gray-300"></span></div>
        <div><span class="text-gray-500 font-medium block mb-0.5">Visibility</span><span id="prev-scope" class="text-gray-300"></span></div>
        <div><span class="text-gray-500 font-medium block mb-0.5">Tags</span><span id="prev-tags" class="text-gray-300"></span></div>
    </div>
</div>
</div>

<!-- VERSION HISTORY MODAL -->
<div class="modal-overlay" id="modal-versions" onclick="closeModalOutside(event,'modal-versions')">
<div class="modal" onclick="event.stopPropagation()">
    <div class="flex items-center justify-between mb-5">
        <h3 class="text-lg font-bold text-gray-900">Version History</h3>
        <button onclick="closeModal('modal-versions')" class="p-2 rounded-xl hover:bg-gray-100 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-xmark text-lg"></i></button>
    </div>
    <div id="versions-list" class="space-y-2">
        <p class="text-sm text-gray-400">Loading…</p>
    </div>
</div>
</div>

<!-- ══════════════════════════════════════════════════════════
     SCRIPTS
══════════════════════════════════════════════════════════ -->
<script>
// ── Sidebar ───────────────────────────────────────────────────────────────
function sbOpen()  { document.getElementById('sidebar').classList.remove('-translate-x-full'); document.getElementById('sb-overlay').classList.add('open'); document.body.style.overflow='hidden'; }
function sbClose() { document.getElementById('sidebar').classList.add('-translate-x-full'); document.getElementById('sb-overlay').classList.remove('open'); document.body.style.overflow=''; }
document.addEventListener('keydown', e => { if(e.key==='Escape'){ sbClose(); closeAllModals(); hideCtxMenu(); } });

// ── Modals ────────────────────────────────────────────────────────────────
function openModal(id)  { document.getElementById(id).classList.add('open'); document.body.style.overflow='hidden'; }
function closeModal(id) { document.getElementById(id).classList.remove('open'); document.body.style.overflow=''; }
function closeAllModals() { document.querySelectorAll('.modal-overlay').forEach(m=>m.classList.remove('open')); document.body.style.overflow=''; }
function closeModalOutside(e,id) { if(e.target.id===id) closeModal(id); }

// ── Toast ─────────────────────────────────────────────────────────────────
function showToast(msg, type='success') {
    const t=document.getElementById('toast'), ic=document.getElementById('toast-icon');
    document.getElementById('toast-msg').textContent=msg;
    ic.className=type==='success'?'fa-solid fa-circle-check':type==='error'?'fa-solid fa-circle-exclamation':'fa-solid fa-circle-info';
    t.className=`show ${type}`;
    clearTimeout(t._t); t._t=setTimeout(()=>t.classList.remove('show'),3500);
}

// ── View toggle (grid / list) ─────────────────────────────────────────────
let _currentView = localStorage.getItem('doc_view') || 'grid';
function setView(v) {
    _currentView = v;
    localStorage.setItem('doc_view', v);
    document.getElementById('view-grid').classList.toggle('hidden', v!=='grid');
    document.getElementById('view-list').classList.toggle('hidden', v!=='list');
    document.getElementById('btn-grid').className = v==='grid'
        ? 'p-2 rounded-lg hover:bg-gray-100 transition-colors text-gray-500 bg-gray-100'
        : 'p-2 rounded-lg hover:bg-gray-100 transition-colors text-gray-400';
    document.getElementById('btn-list').className = v==='list'
        ? 'p-2 rounded-lg hover:bg-gray-100 transition-colors text-gray-500 bg-gray-100'
        : 'p-2 rounded-lg hover:bg-gray-100 transition-colors text-gray-400';
}
setView(_currentView);

// ── Category filter ────────────────────────────────────────────────────────
function filterFiles() {
    const cat = document.getElementById('cat-filter').value.toLowerCase();
    document.querySelectorAll('.file-item').forEach(el => {
        el.style.display = (!cat || el.dataset.cat.toLowerCase()===cat.toLowerCase()) ? '' : 'none';
    });
}

// ── Folder color picker ───────────────────────────────────────────────────
document.querySelectorAll('.folder-color-opt').forEach(el => {
    el.addEventListener('click', function() {
        document.querySelectorAll('.folder-color-opt').forEach(o=>o.style.borderColor='transparent');
        this.style.borderColor = '#374151';
    });
});

// ── Drag & drop + file select ─────────────────────────────────────────────
let uploadFiles = [];

function handleDrop(e) {
    e.preventDefault();
    document.getElementById('drop-zone').classList.remove('dragging');
    handleFileSelect(e.dataTransfer.files);
}

function handleFileSelect(fileList) {
    uploadFiles = Array.from(fileList);
    renderFileList();
}

function renderFileList() {
    const list = document.getElementById('upload-file-list');
    if (!uploadFiles.length) { list.classList.add('hidden'); return; }
    list.classList.remove('hidden');
    list.innerHTML = uploadFiles.map((f,i) => `
        <div class="flex items-center gap-3 p-3 bg-gray-50 rounded-xl border border-gray-100">
            <i class="fa-solid fa-file text-blue-400 flex-shrink-0"></i>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-900 truncate">${escHtml(f.name)}</p>
                <p class="text-xs text-gray-400">${fmtBytes(f.size)}</p>
            </div>
            <button type="button" onclick="removeUploadFile(${i})" class="text-gray-300 hover:text-red-400 transition-colors p-1">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>
    `).join('');
}

function removeUploadFile(idx) {
    uploadFiles.splice(idx, 1);
    renderFileList();
}

function toggleApprovalNote() {
    const scope = document.getElementById('upload-scope').value;
    document.getElementById('approval-note').classList.toggle('hidden', scope !== 'Company');
}

// ── Upload form submit ────────────────────────────────────────────────────
document.getElementById('form-upload').addEventListener('submit', async function(e) {
    e.preventDefault();
    if (!uploadFiles.length) { showToast('Please select at least one file.','error'); return; }

    const btn=document.getElementById('btn-upload');
    document.getElementById('btn-upload-text').textContent='Uploading…';
    document.getElementById('btn-upload-spin').classList.remove('hidden');
    btn.disabled=true;

    const fd = new FormData(this);
    fd.delete('files[]');
    uploadFiles.forEach(f => fd.append('files[]', f));
    fd.append('action', 'upload');

    const xhr = new XMLHttpRequest();
    xhr.open('POST', 'doc_actions.php');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

    const prog   = document.getElementById('upload-progress-area');
    const bar    = document.getElementById('progress-bar');
    const pct    = document.getElementById('progress-pct');
    const plabel = document.getElementById('progress-label');
    prog.classList.remove('hidden');

    xhr.upload.onprogress = ev => {
        if (ev.lengthComputable) {
            const p = Math.round(ev.loaded / ev.total * 100);
            bar.style.width = p + '%';
            pct.textContent = p + '%';
        }
    };

    xhr.onload = function() {
        try {
            const data = JSON.parse(xhr.responseText);
            if (data.success) {
                plabel.textContent = 'Upload complete!';
                bar.style.width = '100%';
                bar.style.background = '#10b981';
                showToast(data.message || 'Files uploaded!', 'success');
                setTimeout(() => { closeModal('modal-upload'); resetUploadForm(); location.reload(); }, 1200);
            } else {
                showToast(data.error || 'Upload failed.', 'error');
                resetUploadBtn();
            }
        } catch { showToast('Server error.','error'); resetUploadBtn(); }
    };
    xhr.onerror = () => { showToast('Network error.','error'); resetUploadBtn(); };
    xhr.send(fd);
});

function resetUploadBtn() {
    document.getElementById('btn-upload-text').textContent='Upload';
    document.getElementById('btn-upload-spin').classList.add('hidden');
    document.getElementById('btn-upload').disabled=false;
    document.getElementById('upload-progress-area').classList.add('hidden');
    document.getElementById('progress-bar').style.width='0%';
}
function resetUploadForm() {
    uploadFiles=[];
    renderFileList();
    document.getElementById('form-upload').reset();
    document.getElementById('approval-note').classList.add('hidden');
    resetUploadBtn();
}

// ── Star / unstar ─────────────────────────────────────────────────────────
async function toggleStar(fileId, btn) {
    try {
        const res = await fetch('doc_actions.php', {
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'toggle_star', file_id:fileId, csrf_token:'<?= htmlspecialchars($csrf) ?>'})
        });
        const data = await res.json();
        if (data.success) {
            const starred = data.starred;
            btn.classList.toggle('starred', starred);
            btn.querySelector('i').className = `fa-${starred?'solid':'regular'} fa-star text-sm`;
            showToast(starred?'Added to starred':'Removed from starred','info');
        }
    } catch { showToast('Error.','error'); }
}

// ── Preview ───────────────────────────────────────────────────────────────
let _previewFileId = null;
async function previewFile(fileId) {
    _previewFileId = fileId;
    openModal('modal-preview');
    document.getElementById('preview-body').innerHTML = '<div class="text-gray-400 text-sm flex items-center gap-2"><i class="fa-solid fa-circle-notch fa-spin"></i> Loading…</div>';

    try {
        const res  = await fetch(`doc_actions.php?action=get_file&id=${fileId}&csrf=<?= $csrf ?>`);
        const data = await res.json();
        if (!data.success) { document.getElementById('preview-body').innerHTML='<p class="text-red-400 text-sm">Could not load file.</p>'; return; }

        const f = data.file;
        document.getElementById('preview-filename').textContent = f.name;
        document.getElementById('preview-meta').textContent     = `${fmtBytes(f.file_size)} · ${f.category}`;
        document.getElementById('preview-download-btn').href    = `doc_actions.php?action=download&id=${fileId}&csrf=<?= $csrf ?>`;
        document.getElementById('prev-cat').textContent   = f.category;
        document.getElementById('prev-size').textContent  = fmtBytes(f.file_size);
        document.getElementById('prev-date').textContent  = f.created_at;
        document.getElementById('prev-by').textContent    = f.uploader_name;
        document.getElementById('prev-scope').textContent = f.scope;
        document.getElementById('prev-tags').textContent  = f.tags || '—';

        const ext  = (f.extension || '').toLowerCase();
        const body = document.getElementById('preview-body');

        if (['jpg','jpeg','png','gif','webp','svg'].includes(ext)) {
            body.innerHTML = `<img src="${escHtml(f.file_path)}" class="max-w-full max-h-[60vh] object-contain rounded-lg shadow-lg">`;
        } else if (ext === 'pdf') {
            body.innerHTML = `<iframe src="${escHtml(f.file_path)}" class="w-full h-[65vh] rounded-lg border-0 bg-white"></iframe>`;
        } else if (['txt','md','json','js','ts','php','py','css','html','sql','csv'].includes(ext)) {
            const codeRes = await fetch(f.file_path);
            const text    = await codeRes.text();
            body.innerHTML = `<pre class="text-xs text-green-300 overflow-auto max-h-[65vh] max-w-full p-4 bg-[#0d1117] rounded-xl border border-white/10 font-mono leading-relaxed">${escHtml(text.slice(0,30000))}</pre>`;
        } else if (['mp4','webm','mov'].includes(ext)) {
            body.innerHTML = `<video controls class="max-w-full max-h-[65vh] rounded-lg"><source src="${escHtml(f.file_path)}"><p class="text-gray-400">Video format not supported.</p></video>`;
        } else if (ext === 'mp3') {
            body.innerHTML = `<div class="text-center"><i class="fa-solid fa-music text-6xl text-purple-400 mb-4 block"></i><audio controls class="mt-2"><source src="${escHtml(f.file_path)}"></audio></div>`;
        } else {
            body.innerHTML = `
                <div class="text-center py-10">
                    <i class="fa-solid fa-file text-7xl text-gray-500 mb-4 block" style="opacity:.3"></i>
                    <p class="text-gray-400 mb-4">No preview available for .${ext} files</p>
                    <a href="doc_actions.php?action=download&id=${fileId}&csrf=<?= $csrf ?>"
                       class="inline-flex items-center gap-2 bg-[#2563eb] text-white px-5 py-2.5 rounded-xl text-sm font-semibold hover:bg-blue-700 transition-colors">
                        <i class="fa-solid fa-download text-xs"></i> Download File
                    </a>
                </div>`;
        }
    } catch { document.getElementById('preview-body').innerHTML='<p class="text-red-400 text-sm">Failed to load preview.</p>'; }
}

function openShareFromPreview() {
    if (!_previewFileId) return;
    closeModal('modal-preview');
    const nameEl = document.getElementById('preview-filename');
    openShareModal(_previewFileId, nameEl?.textContent || 'File');
}

// ── Share ─────────────────────────────────────────────────────────────────
function openShareModal(fileId, fileName) {
    document.getElementById('share-file-id').value = fileId;
    document.getElementById('share-file-name-label').textContent = fileName;
    openModal('modal-share');
}
function toggleShareTarget() {
    const t = document.getElementById('share-type').value;
    document.getElementById('share-user-row').classList.toggle('hidden', t!=='user');
    document.getElementById('share-dept-row').classList.toggle('hidden', t!=='department');
}
async function confirmShare() {
    const fileId = document.getElementById('share-file-id').value;
    const type   = document.getElementById('share-type').value;
    const userId = document.getElementById('share-user-sel').value;
    const dept   = document.getElementById('share-dept-sel').value;
    const canEdit= document.getElementById('share-can-edit').checked;

    try {
        const res  = await fetch('doc_actions.php', {
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'share_file', file_id:fileId, share_type:type, user_id:userId, department:dept, can_edit:canEdit, csrf_token:'<?= $csrf ?>'})
        });
        const data = await res.json();
        data.success?(closeModal('modal-share'),showToast('File shared.','success')):showToast(data.error||'Failed.','error');
    } catch { showToast('Error.','error'); }
}

// ── Approve file ──────────────────────────────────────────────────────────
async function approveFile(fileId) {
    if (!confirm('Approve this document for company-wide visibility?')) return;
    try {
        const res  = await fetch('doc_actions.php', {
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'approve_file', file_id:fileId, csrf_token:'<?= $csrf ?>'})
        });
        const data = await res.json();
        data.success?(showToast('Document approved.','success'),setTimeout(()=>location.reload(),800)):showToast(data.error||'Failed.','error');
    } catch { showToast('Error.','error'); }
}

// ── Delete folder ─────────────────────────────────────────────────────────
async function deleteFolder(folderId, name) {
    if (!confirm(`Delete folder "${name}" and all its contents?`)) return;
    try {
        const res  = await fetch('doc_actions.php', {
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'delete_folder', folder_id:folderId, csrf_token:'<?= $csrf ?>'})
        });
        const data = await res.json();
        data.success?(showToast('Folder deleted.','info'),setTimeout(()=>location.reload(),700)):showToast(data.error||'Failed.','error');
    } catch { showToast('Error.','error'); }
}

// ── Context menu ──────────────────────────────────────────────────────────
let _ctxFileId=null, _ctxPath=null, _ctxName=null;
function showCtxMenu(e, fileId, isOwner, fileName, filePath) {
    e.preventDefault(); e.stopPropagation();
    _ctxFileId=fileId; _ctxPath=filePath; _ctxName=fileName;
    const menu = document.getElementById('ctx-menu');
    menu.innerHTML = `
        <div class="ctx-item" onclick="previewFile(${fileId}); hideCtxMenu()"><i class="fa-solid fa-eye fa-fw text-blue-500"></i> Preview</div>
        <a href="doc_actions.php?action=download&id=${fileId}&csrf=<?= $csrf ?>" class="ctx-item" onclick="hideCtxMenu()"><i class="fa-solid fa-download fa-fw text-gray-400"></i> Download</a>
        <div class="ctx-item" onclick="openShareModal(${fileId},'${escHtml(fileName)}'); hideCtxMenu()"><i class="fa-solid fa-share-nodes fa-fw text-green-500"></i> Share</div>
        <div class="ctx-item" onclick="loadVersions(${fileId}); hideCtxMenu()"><i class="fa-solid fa-clock-rotate-left fa-fw text-purple-400"></i> Version History</div>
        ${isOwner||<?= $isAdmin?'true':'false' ?> ? `<div class="h-px bg-gray-100 my-1"></div><div class="ctx-item danger" onclick="deleteFile(${fileId},'${escHtml(fileName)}'); hideCtxMenu()"><i class="fa-solid fa-trash fa-fw"></i> Delete</div>` : ''}
    `;
    menu.style.left = Math.min(e.clientX, window.innerWidth-200) + 'px';
    menu.style.top  = Math.min(e.clientY, window.innerHeight-200) + 'px';
    menu.classList.remove('hidden');
}
function hideCtxMenu() { document.getElementById('ctx-menu').classList.add('hidden'); }
document.addEventListener('click', hideCtxMenu);

// ── Delete file ───────────────────────────────────────────────────────────
async function deleteFile(fileId, name) {
    if (!confirm(`Delete "${name}"?\n\nThis cannot be undone.`)) return;
    try {
        const res  = await fetch('doc_actions.php', {
            method:'POST',
            headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body:JSON.stringify({action:'delete_file', file_id:fileId, csrf_token:'<?= $csrf ?>'})
        });
        const data = await res.json();
        data.success?(showToast('File deleted.','info'),setTimeout(()=>location.reload(),700)):showToast(data.error||'Failed.','error');
    } catch { showToast('Error.','error'); }
}

// ── Version history ───────────────────────────────────────────────────────
async function loadVersions(fileId) {
    openModal('modal-versions');
    try {
        const res  = await fetch(`doc_actions.php?action=get_versions&id=${fileId}&csrf=<?= $csrf ?>`);
        const data = await res.json();
        const list = document.getElementById('versions-list');
        if (!data.success || !data.versions.length) {
            list.innerHTML='<p class="text-sm text-gray-400">No version history available.</p>'; return;
        }
        list.innerHTML = data.versions.map(v=>`
            <div class="flex items-center gap-3 p-3 bg-gray-50 rounded-xl border border-gray-100">
                <div class="w-8 h-8 rounded-full bg-blue-100 flex items-center justify-center text-blue-600 font-bold text-xs flex-shrink-0">v${v.version}</div>
                <div class="flex-1">
                    <p class="text-sm font-semibold text-gray-900">${escHtml(v.note||'Update')}</p>
                    <p class="text-xs text-gray-400">${escHtml(v.uploader_name)} · ${escHtml(v.created_at)} · ${fmtBytes(v.file_size)}</p>
                </div>
                <a href="doc_actions.php?action=download_version&vid=${v.id}&csrf=<?= $csrf ?>" class="text-xs text-blue-600 hover:text-blue-800 font-semibold">Download</a>
            </div>
        `).join('');
    } catch { document.getElementById('versions-list').innerHTML='<p class="text-red-400 text-sm">Failed to load.</p>'; }
}

// ── Selection (list view) ─────────────────────────────────────────────────
function updateSelection() {
    const checked = document.querySelectorAll('.file-checkbox:checked');
    const toolbar = document.getElementById('sel-toolbar');
    document.getElementById('sel-count').textContent = checked.length + ' selected';
    toolbar.classList.toggle('show', checked.length > 0);
    document.querySelectorAll('.file-row').forEach(r=>{
        const cb = r.querySelector('.file-checkbox');
        r.classList.toggle('selected', cb?.checked||false);
    });
}
function toggleSelectAll(cb) {
    document.querySelectorAll('.file-checkbox').forEach(c=>c.checked=cb.checked);
    updateSelection();
}
function clearSelection() {
    document.querySelectorAll('.file-checkbox').forEach(c=>c.checked=false);
    if (document.getElementById('select-all')) document.getElementById('select-all').checked=false;
    updateSelection();
}
function getSelectedIds() {
    return [...document.querySelectorAll('.file-checkbox:checked')].map(c=>c.dataset.id);
}
async function downloadSelected() { getSelectedIds().forEach(id=>window.open(`doc_actions.php?action=download&id=${id}&csrf=<?= $csrf ?>`,'_blank')); }
async function deleteSelected() {
    const ids = getSelectedIds();
    if (!ids.length) return;
    if (!confirm(`Delete ${ids.length} file(s)?`)) return;
    for (const id of ids) {
        await fetch('doc_actions.php',{method:'POST',headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},body:JSON.stringify({action:'delete_file',file_id:parseInt(id),csrf_token:'<?= $csrf ?>'})});
    }
    showToast(`${ids.length} file(s) deleted.`,'info');
    setTimeout(()=>location.reload(),800);
}
async function moveSelected() { showToast('Select a destination folder from the sidebar.','info'); }

// ── Helpers ───────────────────────────────────────────────────────────────
function escHtml(s) { return (s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;'); }
function fmtBytes(b) {
    b=parseInt(b)||0;
    if(b<1024) return b+' B';
    if(b<1048576) return (b/1024).toFixed(1)+' KB';
    if(b<1073741824) return (b/1048576).toFixed(1)+' MB';
    return (b/1073741824).toFixed(2)+' GB';
}
</script>

</body>
</html>