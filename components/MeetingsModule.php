<?php
// meetings/index.php
session_start();
if (empty($_SESSION['user_id'])) { header('Location: ../index.html'); exit; }

include '../utils/db.php';

$userId         = (int)$_SESSION['user_id'];
$userName       = $_SESSION['name']       ?? 'User';
$userRole       = $_SESSION['role']       ?? '';
$userDepartment = $_SESSION['department'] ?? '';
$userAvatar     = $_SESSION['avatar']     ?? null;

function mtgInitials(string $n): string {
    $w = array_filter(explode(' ', trim($n)));
    return strtoupper(implode('', array_map(fn($x) => mb_substr($x,0,1), array_slice($w,0,2))));
}
function mtgAvatarBg(string $n): string {
    $c = ['#6264A7','#008272','#0078d4','#c239b3','#107c10','#d83b01','#004b50','#5c2d91'];
    return $c[abs(crc32($n)) % count($c)];
}

$myInitials  = mtgInitials($userName);
$myAvatarBg  = mtgAvatarBg($userName);

$title = "Meetings & Calls";
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Meetings & Calls</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
/* ══════════════════════════════════════════════════════════
   ROOT & RESET
══════════════════════════════════════════════════════════ */
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root {
    --purple:    #6264A7;
    --purple-d:  #4f51a0;
    --purple-l:  #8b8dc4;
    --purple-bg: #f0f0fa;
    --green:     #22c55e;
    --red:       #ef4444;
    --amber:     #f59e0b;
    --bg:        #f4f4f8;
    --bg2:       #ededf5;
    --white:     #ffffff;
    --card:      #ffffff;
    --border:    #e2e2ee;
    --text-1:    #1a1a2e;
    --text-2:    #5a5a72;
    --text-3:    #9898b0;
    --sidebar-w: 256px;
    --shadow-sm: 0 1px 4px rgba(0,0,0,.06);
    --shadow-md: 0 4px 20px rgba(0,0,0,.09);
    --shadow-lg: 0 12px 40px rgba(0,0,0,.14);
    --r:         12px;
    --r-sm:      8px;
}
html,body { height:100%; font-family:'Plus Jakarta Sans',system-ui,sans-serif; background:var(--bg); color:var(--text-1); font-size:14px; }

/* Push the whole page past the fixed global sidebar on large screens */
@media (min-width: 1024px) {
    body { padding-left: var(--sidebar-w); }
}

/* ══════════════════════════════════════════════════════════
   LAYOUT
══════════════════════════════════════════════════════════ */
.meetings-layout {
    display: grid;
    grid-template-columns: var(--sidebar-w) 1fr;
    grid-template-rows: 56px 1fr;
    height: 100vh;
    overflow: hidden;
}
@media (max-width: 1023px) {
    .meetings-layout {
        grid-template-columns: 1fr;
        padding-top: 56px; /* space for hamburger */
    }
    .mtg-sidebar { display: none; }
    .mtg-main    { grid-column: 1; }
    .mtg-topbar  { grid-column: 1; }
}

/* ── Top bar ─────────────────────────────────── */
.mtg-topbar {
    grid-column: 1 / -1;
    background: var(--white);
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; justify-content: space-between;
    padding: 0 20px 0 24px;
    box-shadow: var(--shadow-sm);
    z-index: 20;
}
.mtg-topbar-left { display:flex; align-items:center; gap:12px; }
.mtg-topbar-left h1 { font-size:.95rem; font-weight:800; color:var(--text-1); letter-spacing:-.02em; }
.mtg-topbar-left h1 span { color:var(--purple); }
.mtg-tabs { display:flex; gap:2px; }
.mtg-tab {
    padding: 5px 14px; border-radius: 7px; border:none; background:none;
    font-family:inherit; font-size:.75rem; font-weight:600; color:var(--text-3);
    cursor:pointer; transition:all .14s;
}
.mtg-tab:hover { background:var(--bg); color:var(--text-2); }
.mtg-tab.active { background:var(--purple-bg); color:var(--purple); }

.mtg-topbar-right { display:flex; align-items:center; gap:8px; }
.btn-primary {
    display:flex; align-items:center; gap:7px;
    background:var(--purple); color:#fff;
    border:none; border-radius:9px; padding:7px 16px;
    font-family:inherit; font-size:.75rem; font-weight:700;
    cursor:pointer; transition:all .14s; white-space:nowrap;
}
.btn-primary:hover { background:var(--purple-d); transform:translateY(-1px); box-shadow:0 4px 12px rgba(98,100,167,.3); }
.btn-ghost {
    display:flex; align-items:center; gap:6px;
    background:none; border:1.5px solid var(--border); border-radius:9px;
    padding:6px 14px; font-family:inherit; font-size:.75rem; font-weight:600;
    color:var(--text-2); cursor:pointer; transition:all .14s;
}
.btn-ghost:hover { border-color:var(--purple); color:var(--purple); background:var(--purple-bg); }

/* ── Sidebar ─────────────────────────────────── */
.mtg-sidebar {
    background:var(--white);
    border-right:1px solid var(--border);
    display:flex; flex-direction:column;
    overflow:hidden;
}
.sidebar-section { padding:16px 14px 8px; }
.sidebar-section-title {
    font-size:.6rem; font-weight:800; letter-spacing:.1em;
    text-transform:uppercase; color:var(--text-3);
    padding:0 4px; margin-bottom:8px;
}

/* Search bar */
.contact-search {
    display:flex; align-items:center; gap:8px;
    background:var(--bg); border:1.5px solid transparent;
    border-radius:9px; padding:7px 12px; margin:0 14px 8px;
    transition:all .14s;
}
.contact-search:focus-within { border-color:var(--purple); background:#fff; box-shadow:0 0 0 3px rgba(98,100,167,.08); }
.contact-search i { color:var(--text-3); font-size:.7rem; }
.contact-search input { background:none; border:none; outline:none; font-family:inherit; font-size:.78rem; color:var(--text-1); flex:1; }
.contact-search input::placeholder { color:var(--text-3); }

/* Contact list */
.contact-list { flex:1; overflow-y:auto; padding:0 8px 12px; }
.contact-list::-webkit-scrollbar { width:4px; }
.contact-list::-webkit-scrollbar-thumb { background:var(--border); border-radius:4px; }

.contact-item {
    display:flex; align-items:center; gap:10px;
    padding:8px 8px; border-radius:9px;
    cursor:pointer; transition:background .1s;
    position:relative;
}
.contact-item:hover { background:var(--bg); }
.contact-item.active { background:var(--purple-bg); }

.contact-av {
    width:36px; height:36px; border-radius:50%; flex-shrink:0;
    display:flex; align-items:center; justify-content:center;
    font-size:.62rem; font-weight:800; color:#fff;
    position:relative; overflow:hidden;
}
.contact-av img { width:100%; height:100%; object-fit:cover; border-radius:50%; }
.contact-av .status-ring {
    position:absolute; bottom:0; right:0;
    width:10px; height:10px; border-radius:50%;
    border:2px solid var(--white);
}
.status-ring.online  { background:var(--green); }
.status-ring.away    { background:var(--amber); }
.status-ring.busy    { background:var(--red); }
.status-ring.offline { background:#c4c4d4; }

.contact-info { flex:1; min-width:0; }
.contact-name { font-size:.8rem; font-weight:700; color:var(--text-1); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.contact-sub  { font-size:.67rem; color:var(--text-3); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

.contact-actions { display:flex; gap:4px; opacity:0; transition:opacity .12s; }
.contact-item:hover .contact-actions { opacity:1; }
.ca-btn {
    width:26px; height:26px; border-radius:7px; border:none; background:none;
    color:var(--text-3); cursor:pointer; font-size:.7rem;
    display:flex; align-items:center; justify-content:center; transition:all .12s;
}
.ca-btn:hover { background:var(--purple-bg); color:var(--purple); }
.ca-btn.call-btn:hover { background:#e8f5e9; color:var(--green); }
.ca-btn.video-btn:hover { background:#e3f2fd; color:#0078d4; }

.contact-status-tag {
    font-size:.58rem; font-weight:700; padding:2px 6px; border-radius:999px;
    letter-spacing:.04em; text-transform:uppercase;
}
.status-tag-online  { background:#dcfce7; color:#16a34a; }
.status-tag-away    { background:#fef3c7; color:#d97706; }
.status-tag-busy    { background:#fee2e2; color:#dc2626; }
.status-tag-offline { background:#f1f5f9; color:#94a3b8; }

/* Group filter pills */
.filter-pills { display:flex; gap:6px; padding:0 14px 10px; overflow-x:auto; }
.filter-pills::-webkit-scrollbar { display:none; }
.fpill {
    flex-shrink:0; padding:4px 11px; border-radius:999px;
    font-size:.67rem; font-weight:700; border:1.5px solid var(--border);
    background:none; color:var(--text-2); cursor:pointer; transition:all .12s;
    font-family:inherit;
}
.fpill.active, .fpill:hover { border-color:var(--purple); background:var(--purple-bg); color:var(--purple); }

/* ── Main area ───────────────────────────────── */
.mtg-main {
    overflow-y:auto; padding:20px;
    display:flex; flex-direction:column; gap:16px;
    background:var(--bg);
}
.mtg-main::-webkit-scrollbar { width:5px; }
.mtg-main::-webkit-scrollbar-thumb { background:var(--border); border-radius:4px; }

/* Panel tabs */
.panel-view { display:none; flex-direction:column; gap:16px; }
.panel-view.active { display:flex; }

/* Cards */
.card {
    background:var(--card); border-radius:var(--r);
    border:1px solid var(--border); box-shadow:var(--shadow-sm);
    overflow:hidden;
}
.card-head {
    display:flex; align-items:center; justify-content:space-between;
    padding:14px 18px 12px; border-bottom:1px solid var(--border);
}
.card-head h3 { font-size:.82rem; font-weight:800; color:var(--text-1); }
.card-head .sub { font-size:.68rem; color:var(--text-3); margin-top:1px; }
.card-body { padding:16px 18px; }

/* Meeting cards */
.meeting-card {
    display:flex; align-items:center; gap:14px;
    padding:13px 18px; border-bottom:1px solid var(--border);
    transition:background .1s; cursor:pointer;
}
.meeting-card:last-child { border-bottom:none; }
.meeting-card:hover { background:var(--bg); }
.meeting-time-block {
    min-width:52px; text-align:center;
    background:var(--purple-bg); border-radius:9px; padding:7px 6px;
}
.meeting-time-block .time-h { font-size:.88rem; font-weight:800; color:var(--purple); line-height:1; }
.meeting-time-block .time-m { font-size:.6rem; font-weight:600; color:var(--purple-l); margin-top:2px; }
.meeting-info { flex:1; min-width:0; }
.meeting-title { font-size:.82rem; font-weight:700; color:var(--text-1); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.meeting-meta  { font-size:.67rem; color:var(--text-3); margin-top:2px; display:flex; align-items:center; gap:8px; }
.meeting-meta i { font-size:.6rem; }
.meeting-badge {
    font-size:.58rem; font-weight:800; padding:2px 8px; border-radius:999px;
    text-transform:uppercase; letter-spacing:.06em;
}
.badge-soon    { background:#fef3c7; color:#d97706; }
.badge-pending { background:#f0f0fa; color:#6264A7; }
.badge-active  { background:#dcfce7; color:#16a34a; }
.meeting-actions { display:flex; gap:6px; opacity:0; transition:opacity .12s; }
.meeting-card:hover .meeting-actions { opacity:1; }

/* Empty state */
.empty-state {
    text-align:center; padding:40px 20px; color:var(--text-3);
}
.empty-state .icon { font-size:2.5rem; color:var(--border); margin-bottom:12px; }
.empty-state h4 { font-size:.85rem; font-weight:700; color:var(--text-2); margin-bottom:4px; }
.empty-state p  { font-size:.75rem; }

/* History */
.history-item {
    display:flex; align-items:center; gap:12px;
    padding:11px 18px; border-bottom:1px solid var(--border); transition:background .1s;
}
.history-item:last-child { border-bottom:none; }
.history-item:hover { background:var(--bg); }
.call-dir-icon {
    width:34px; height:34px; border-radius:9px;
    display:flex; align-items:center; justify-content:center;
    font-size:.75rem; flex-shrink:0;
}
.call-dir-icon.outgoing { background:#e0f2fe; color:#0284c7; }
.call-dir-icon.incoming { background:#dcfce7; color:#16a34a; }
.call-dir-icon.missed   { background:#fee2e2; color:#dc2626; }
.call-dir-icon.declined { background:#fef3c7; color:#d97706; }
.history-info { flex:1; min-width:0; }
.history-name { font-size:.8rem; font-weight:700; }
.history-sub  { font-size:.67rem; color:var(--text-3); margin-top:2px; }
.history-dur  { font-size:.68rem; font-weight:600; color:var(--text-2); }

/* Today's calendar strip */
.cal-strip { display:flex; gap:6px; padding:16px 18px 12px; overflow-x:auto; }
.cal-strip::-webkit-scrollbar { display:none; }
.cal-day {
    flex-shrink:0; min-width:48px; text-align:center;
    padding:8px 6px; border-radius:10px; cursor:pointer;
    border:1.5px solid var(--border); background:none; font-family:inherit; transition:all .12s;
}
.cal-day.today { border-color:var(--purple); background:var(--purple-bg); }
.cal-day.has-event::after { content:''; display:block; width:4px; height:4px; border-radius:50%; background:var(--purple); margin:3px auto 0; }
.cal-day .cd-name { font-size:.58rem; font-weight:700; text-transform:uppercase; color:var(--text-3); }
.cal-day .cd-num  { font-size:.95rem; font-weight:800; color:var(--text-1); line-height:1; margin-top:2px; }
.cal-day.today .cd-name,
.cal-day.today .cd-num { color:var(--purple); }

/* Stats row */
.stats-row { display:grid; grid-template-columns:repeat(3,1fr); gap:12px; }
.stat-card { background:var(--card); border-radius:var(--r); border:1px solid var(--border); padding:14px 16px; }
.stat-val { font-size:1.6rem; font-weight:800; color:var(--text-1); line-height:1; }
.stat-lbl { font-size:.67rem; color:var(--text-3); font-weight:600; margin-top:4px; text-transform:uppercase; letter-spacing:.06em; }
.stat-icon { font-size:1rem; margin-bottom:6px; }
.stat-icon.calls-icon   { color:var(--green); }
.stat-icon.mtg-icon     { color:var(--purple); }
.stat-icon.hrs-icon     { color:#0078d4; }

/* ══════════════════════════════════════════════════════════
   MODALS
══════════════════════════════════════════════════════════ */
.modal-overlay {
    position:fixed; inset:0; background:rgba(26,26,46,.45);
    backdrop-filter:blur(4px); z-index:100;
    display:none; align-items:center; justify-content:center;
    animation:fadeIn .15s ease;
}
.modal-overlay.open { display:flex; }
@keyframes fadeIn { from{opacity:0} to{opacity:1} }

.modal-box {
    background:var(--white); border-radius:18px;
    box-shadow:var(--shadow-lg); width:90%; max-width:480px;
    max-height:85vh; overflow-y:auto;
    animation:slideUp .18s ease;
}
@keyframes slideUp { from{opacity:0;transform:translateY(20px)} to{opacity:1;transform:translateY(0)} }

.modal-head {
    display:flex; align-items:center; justify-content:space-between;
    padding:20px 22px 16px;
    border-bottom:1px solid var(--border);
}
.modal-head h2 { font-size:.95rem; font-weight:800; }
.modal-close {
    width:30px; height:30px; border-radius:7px; border:none;
    background:var(--bg); color:var(--text-2); cursor:pointer;
    display:flex; align-items:center; justify-content:center; font-size:.75rem;
}
.modal-close:hover { background:var(--border); }
.modal-body { padding:20px 22px; display:flex; flex-direction:column; gap:14px; }

.form-group { display:flex; flex-direction:column; gap:6px; }
.form-label { font-size:.72rem; font-weight:700; color:var(--text-2); }
.form-input {
    padding:9px 12px; border-radius:9px;
    border:1.5px solid var(--border); background:var(--bg);
    font-family:inherit; font-size:.8rem; color:var(--text-1);
    outline:none; transition:all .14s;
}
.form-input:focus { border-color:var(--purple); background:#fff; box-shadow:0 0 0 3px rgba(98,100,167,.08); }
.form-input::placeholder { color:var(--text-3); }
textarea.form-input { resize:vertical; min-height:72px; }
.form-row { display:grid; grid-template-columns:1fr 1fr; gap:10px; }

/* Attendee chips */
.attendee-chips { display:flex; flex-wrap:wrap; gap:6px; }
.a-chip {
    display:flex; align-items:center; gap:6px;
    background:var(--purple-bg); border-radius:999px;
    padding:4px 10px 4px 6px; font-size:.72rem; font-weight:600; color:var(--purple);
}
.a-chip .a-av { width:18px; height:18px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:.52rem; font-weight:800; color:#fff; }
.a-chip-rm { background:none; border:none; color:var(--purple-l); cursor:pointer; font-size:.6rem; margin-left:2px; line-height:1; padding:0; }
.a-chip-rm:hover { color:var(--red); }

/* User picker dropdown */
.user-picker { position:relative; }
.user-dropdown {
    position:absolute; top:100%; left:0; right:0; z-index:50;
    background:var(--white); border:1px solid var(--border); border-radius:10px;
    box-shadow:var(--shadow-md); max-height:200px; overflow-y:auto; display:none; margin-top:4px;
}
.user-dropdown.open { display:block; }
.upick-item {
    display:flex; align-items:center; gap:9px; padding:8px 12px;
    cursor:pointer; transition:background .1s;
}
.upick-item:hover { background:var(--bg); }
.upick-av { width:26px; height:26px; border-radius:50%; flex-shrink:0; display:flex; align-items:center; justify-content:center; font-size:.55rem; font-weight:800; color:#fff; }
.upick-name { font-size:.77rem; font-weight:600; }
.upick-sub  { font-size:.63rem; color:var(--text-3); }

.modal-foot { padding:16px 22px; border-top:1px solid var(--border); display:flex; justify-content:flex-end; gap:8px; }

/* ══════════════════════════════════════════════════════════
   INCOMING CALL TOAST
══════════════════════════════════════════════════════════ */
.call-toast {
    position:fixed; bottom:24px; right:24px; z-index:200;
    background:var(--white); border-radius:18px;
    box-shadow:0 8px 40px rgba(0,0,0,.18);
    width:300px; padding:20px;
    display:none; flex-direction:column; gap:14px;
    border:2px solid var(--purple);
    animation:callPop .2s ease;
}
.call-toast.open { display:flex; }
@keyframes callPop { from{transform:translateY(20px) scale(.95);opacity:0} to{transform:none;opacity:1} }
.call-toast-pulse {
    width:64px; height:64px; border-radius:50%; margin:0 auto;
    display:flex; align-items:center; justify-content:center;
    font-size:1.3rem; font-weight:800; color:#fff;
    position:relative;
}
.call-toast-pulse::before,
.call-toast-pulse::after {
    content:''; position:absolute; inset:-4px; border-radius:50%;
    border:2.5px solid;
    animation:ringPulse 1.4s ease-out infinite;
}
.call-toast-pulse::after { animation-delay:.5s; }
@keyframes ringPulse { 0%{transform:scale(1);opacity:.7} 100%{transform:scale(1.5);opacity:0} }
.call-toast-name { text-align:center; font-size:.9rem; font-weight:800; }
.call-toast-sub  { text-align:center; font-size:.72rem; color:var(--text-3); margin-top:-10px; }
.call-toast-btns { display:grid; grid-template-columns:1fr 1fr; gap:8px; }
.call-toast-btns button {
    padding:10px; border-radius:11px; border:none; font-family:inherit; font-size:.75rem; font-weight:700;
    cursor:pointer; display:flex; align-items:center; justify-content:center; gap:6px; transition:all .12s;
}
.btn-answer { background:var(--green); color:#fff; }
.btn-answer:hover { background:#16a34a; transform:translateY(-1px); }
.btn-decline { background:#fee2e2; color:var(--red); }
.btn-decline:hover { background:var(--red); color:#fff; }

/* ══════════════════════════════════════════════════════════
   ACTIVE CALL OVERLAY
══════════════════════════════════════════════════════════ */
.call-overlay {
    position:fixed; inset:0; z-index:300;
    background:#0d0d1a;
    display:none; flex-direction:column; align-items:center; justify-content:center;
}
.call-overlay.open { display:flex; }

.call-stage {
    display:flex; gap:12px; align-items:center; justify-content:center;
    width:100%; max-width:960px; padding:20px;
    flex:1;
}

.call-video-box {
    background:#1a1a2e; border-radius:18px; overflow:hidden;
    position:relative; display:flex; align-items:center; justify-content:center;
    border:2px solid rgba(255,255,255,.08);
}
.call-video-box.remote { flex:1; min-height:400px; }
.call-video-box.local  { width:200px; height:150px; position:absolute; bottom:20px; right:20px; z-index:10; border-radius:12px; border:2px solid rgba(255,255,255,.2); }
.call-video-box video  { width:100%; height:100%; object-fit:cover; display:block; }
.call-video-placeholder {
    display:flex; flex-direction:column; align-items:center; gap:12px;
}
.call-av-large {
    width:88px; height:88px; border-radius:50%;
    display:flex; align-items:center; justify-content:center;
    font-size:1.5rem; font-weight:800; color:#fff;
}
.call-name-large { font-size:1.2rem; font-weight:800; color:#fff; }
.call-status-txt { font-size:.8rem; color:rgba(255,255,255,.5); }

.call-controls {
    display:flex; align-items:center; justify-content:center;
    gap:14px; padding:24px 0 32px; width:100%;
}
.ctrl-btn {
    width:52px; height:52px; border-radius:50%; border:none; cursor:pointer;
    display:flex; align-items:center; justify-content:center;
    font-size:.95rem; transition:all .15s;
}
.ctrl-btn.mute    { background:rgba(255,255,255,.12); color:#fff; }
.ctrl-btn.mute:hover { background:rgba(255,255,255,.22); }
.ctrl-btn.mute.on { background:var(--red); color:#fff; }
.ctrl-btn.cam     { background:rgba(255,255,255,.12); color:#fff; }
.ctrl-btn.cam:hover { background:rgba(255,255,255,.22); }
.ctrl-btn.cam.on  { background:var(--red); color:#fff; }
.ctrl-btn.hangup  { background:var(--red); color:#fff; width:60px; height:60px; font-size:1.1rem; }
.ctrl-btn.hangup:hover { background:#dc2626; transform:scale(1.08); }
.ctrl-btn.share   { background:rgba(255,255,255,.12); color:#fff; }
.ctrl-btn.share:hover { background:rgba(255,255,255,.22); }
.ctrl-btn.share.on { background:#0078d4; }
.call-timer       { color:rgba(255,255,255,.7); font-size:.8rem; font-weight:700; min-width:56px; text-align:center; }

/* ══════════════════════════════════════════════════════════
   LOADING + SPINNER
══════════════════════════════════════════════════════════ */
.spinner {
    display:inline-block; width:16px; height:16px;
    border:2px solid var(--border); border-top-color:var(--purple);
    border-radius:50%; animation:spin .7s linear infinite;
}
@keyframes spin { to{transform:rotate(360deg)} }

.toast-notify {
    position:fixed; top:70px; left:50%; transform:translateX(-50%) translateY(-8px);
    background:var(--text-1); color:#fff; border-radius:10px;
    padding:9px 18px; font-size:.77rem; font-weight:600;
    z-index:400; opacity:0; transition:all .2s; pointer-events:none; white-space:nowrap;
}
.toast-notify.show { opacity:1; transform:translateX(-50%) translateY(0); }
</style>
</head>
<body>

<?php 
include 'sidebar_component.php';
include 'Header.php'; 
?>
<div class="meetings-layout">

<!-- ══ TOP BAR ══════════════════════════════════════════════ -->
<div class="mtg-topbar">
    <div class="mtg-topbar-left">
        <h1>Meetings <span>&</span> Calls</h1>
        <div class="mtg-tabs">
            <button class="mtg-tab active" onclick="switchTab('calls',this)">
                <i class="fa-solid fa-phone" style="margin-right:5px;font-size:.7rem"></i>Calls
            </button>
            <button class="mtg-tab" onclick="switchTab('meetings',this)">
                <i class="fa-solid fa-calendar-days" style="margin-right:5px;font-size:.7rem"></i>Meetings
            </button>
            <button class="mtg-tab" onclick="switchTab('history',this)">
                <i class="fa-solid fa-clock-rotate-left" style="margin-right:5px;font-size:.7rem"></i>History
            </button>
        </div>
    </div>
    <div class="mtg-topbar-right">
        <button class="btn-ghost" onclick="openScheduleModal()">
            <i class="fa-regular fa-calendar-plus"></i> Schedule
        </button>
        <button class="btn-primary" onclick="openInstantMeeting()">
            <i class="fa-solid fa-video"></i> New Meeting
        </button>
    </div>
</div>

<!-- ══ SIDEBAR: Contacts ════════════════════════════════════ -->
<aside class="mtg-sidebar">
    <div class="sidebar-section">
        <div class="sidebar-section-title">People</div>
    </div>

    <div class="contact-search">
        <i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="contact-search-inp" placeholder="Search people…" oninput="filterContacts(this.value)">
    </div>

    <div class="filter-pills">
        <button class="fpill active" data-filter="all" onclick="setFilter('all',this)">All</button>
        <button class="fpill" data-filter="online" onclick="setFilter('online',this)">
            <i class="fa-solid fa-circle" style="font-size:.45rem;color:var(--green);margin-right:4px"></i>Online
        </button>
        <button class="fpill" data-filter="away" onclick="setFilter('away',this)">Away</button>
        <button class="fpill" data-filter="offline" onclick="setFilter('offline',this)">Offline</button>
    </div>

    <div class="contact-list" id="contact-list">
        <div style="text-align:center;padding:30px 0;color:var(--text-3)">
            <div class="spinner"></div>
            <div style="margin-top:10px;font-size:.72rem">Loading contacts…</div>
        </div>
    </div>
</aside>

<!-- ══ MAIN CONTENT ══════════════════════════════════════════ -->
<main class="mtg-main">

    <!-- CALLS TAB -->
    <div class="panel-view active" id="view-calls">
        <div class="stats-row">
            <div class="stat-card">
                <div class="stat-icon calls-icon"><i class="fa-solid fa-phone-volume"></i></div>
                <div class="stat-val" id="stat-calls">—</div>
                <div class="stat-lbl">Calls Today</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon mtg-icon"><i class="fa-solid fa-calendar-check"></i></div>
                <div class="stat-val" id="stat-mtgs">—</div>
                <div class="stat-lbl">Upcoming</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon hrs-icon"><i class="fa-solid fa-clock"></i></div>
                <div class="stat-val" id="stat-hrs">—</div>
                <div class="stat-lbl">Hours in Calls</div>
            </div>
        </div>

        <div class="card" id="upcoming-today-card">
            <div class="card-head">
                <div>
                    <h3>Today's Meetings</h3>
                    <div class="sub" id="today-label"></div>
                </div>
                <button class="btn-ghost" style="padding:5px 11px;font-size:.7rem" onclick="loadUpcoming()">
                    <i class="fa-solid fa-rotate"></i>
                </button>
            </div>
            <div id="today-meetings-list">
                <div class="empty-state">
                    <div class="icon"><i class="fa-regular fa-calendar"></i></div>
                    <h4>No meetings today</h4>
                    <p>Schedule a meeting or start an instant call</p>
                </div>
            </div>
        </div>
    </div>

    <!-- MEETINGS TAB -->
    <div class="panel-view" id="view-meetings">
        <div class="card">
            <div class="cal-strip" id="cal-strip"></div>
        </div>
        <div class="card">
            <div class="card-head">
                <div>
                    <h3>Upcoming Meetings</h3>
                    <div class="sub" id="upcoming-count-lbl">Loading…</div>
                </div>
                <button class="btn-primary" style="padding:6px 14px;font-size:.72rem" onclick="openScheduleModal()">
                    <i class="fa-solid fa-plus"></i> Schedule
                </button>
            </div>
            <div id="upcoming-list">
                <div class="empty-state">
                    <div class="icon"><i class="fa-solid fa-spinner fa-spin"></i></div>
                    <h4>Loading…</h4>
                </div>
            </div>
        </div>
    </div>

    <!-- HISTORY TAB -->
    <div class="panel-view" id="view-history">
        <div class="card">
            <div class="card-head">
                <h3>Call & Meeting History</h3>
            </div>
            <div id="history-list">
                <div class="empty-state">
                    <div class="icon"><i class="fa-solid fa-spinner fa-spin"></i></div>
                    <h4>Loading…</h4>
                </div>
            </div>
        </div>
    </div>

</main>
</div><!-- /meetings-layout -->

<!-- ══════════════════════════════════════════════════════════
     SCHEDULE MODAL
══════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="schedule-modal">
    <div class="modal-box">
        <div class="modal-head">
            <h2><i class="fa-regular fa-calendar-plus" style="color:var(--purple);margin-right:8px"></i>Schedule Meeting</h2>
            <button class="modal-close" onclick="closeModal('schedule-modal')"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label class="form-label">Meeting Title *</label>
                <input type="text" id="sch-title" class="form-input" placeholder="e.g. Weekly Sync, Project Review…">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Start Date & Time *</label>
                    <input type="datetime-local" id="sch-start" class="form-input">
                </div>
                <div class="form-group">
                    <label class="form-label">End Time</label>
                    <input type="datetime-local" id="sch-end" class="form-input">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">Type</label>
                <select id="sch-type" class="form-input">
                    <option value="scheduled">One-time Meeting</option>
                    <option value="recurring">Recurring Meeting</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label">Add Attendees</label>
                <div class="user-picker">
                    <input type="text" id="sch-attendee-search" class="form-input" placeholder="Search people to invite…"
                           oninput="searchAttendees(this.value)" autocomplete="off">
                    <div class="user-dropdown" id="attendee-dropdown"></div>
                </div>
                <div class="attendee-chips" id="attendee-chips" style="margin-top:8px"></div>
            </div>
            <div class="form-group">
                <label class="form-label">Notes / Agenda</label>
                <textarea id="sch-notes" class="form-input" placeholder="Agenda, topics, links…"></textarea>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn-ghost" onclick="closeModal('schedule-modal')">Cancel</button>
            <button class="btn-primary" onclick="submitSchedule()">
                <i class="fa-solid fa-calendar-check"></i> Schedule Meeting
            </button>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════
     INCOMING CALL TOAST
══════════════════════════════════════════════════════════ -->
<div class="call-toast" id="call-toast">
    <div class="call-toast-pulse" id="call-toast-av" style="background:var(--purple)">?</div>
    <div class="call-toast-name" id="call-toast-name">Incoming Call</div>
    <div class="call-toast-sub" id="call-toast-sub">is calling you…</div>
    <div class="call-toast-btns">
        <button class="btn-answer" onclick="answerCall()">
            <i class="fa-solid fa-phone"></i> Answer
        </button>
        <button class="btn-decline" onclick="declineCall()">
            <i class="fa-solid fa-phone-slash"></i> Decline
        </button>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════
     ACTIVE CALL OVERLAY
══════════════════════════════════════════════════════════ -->
<div class="call-overlay" id="call-overlay">
    <div class="call-stage">
        <div class="call-video-box remote" id="call-remote-box">
            <video id="remote-video" autoplay playsinline style="display:none"></video>
            <div class="call-video-placeholder" id="remote-placeholder">
                <div class="call-av-large" id="call-remote-av" style="background:var(--purple)">?</div>
                <div class="call-name-large" id="call-remote-name">Connecting…</div>
                <div class="call-status-txt" id="call-status-txt">Calling…</div>
            </div>
            <!-- Local video PiP -->
            <div class="call-video-box local" id="call-local-box">
                <video id="local-video" autoplay muted playsinline></video>
            </div>
        </div>
    </div>
    <div class="call-controls">
        <button class="ctrl-btn mute" id="btn-mute" title="Mute" onclick="toggleMute()">
            <i class="fa-solid fa-microphone"></i>
        </button>
        <button class="ctrl-btn cam" id="btn-cam" title="Camera" onclick="toggleCam()">
            <i class="fa-solid fa-video"></i>
        </button>
        <button class="ctrl-btn share" id="btn-share" title="Share Screen" onclick="toggleShare()">
            <i class="fa-solid fa-display"></i>
        </button>
        <span class="call-timer" id="call-timer">0:00</span>
        <button class="ctrl-btn hangup" title="End Call" onclick="hangup()">
            <i class="fa-solid fa-phone-slash"></i>
        </button>
    </div>
</div>

<!-- Toast notify -->
<div class="toast-notify" id="toast-notify"></div>

<audio id="ringtone" loop>
    <!-- HTML5 generated tone via AudioContext — no file needed -->
</audio>

<script>
// ══════════════════════════════════════════════════════════
//  CONFIG
// ══════════════════════════════════════════════════════════
const API        = 'api.php';
const ME_ID      = <?= $userId ?>;
const ME_NAME    = '<?= addslashes($userName) ?>';
const ME_INITIALS= '<?= $myInitials ?>';
const ME_BG      = '<?= $myAvatarBg ?>';
const ME_AVATAR  = '<?= addslashes($userAvatar ?? '') ?>';

// ICE servers (use public STUNs — works on LAN too)
const ICE_CONFIG = {
    iceServers: [
        { urls: 'stun:stun.l.google.com:19302' },
        { urls: 'stun:stun1.l.google.com:19302' }
    ]
};

// ══════════════════════════════════════════════════════════
//  STATE
// ══════════════════════════════════════════════════════════
let allContacts       = [];
let activeFilter      = 'all';
let scheduleAttendees = {}; // { userId: {name, bg} }

// Call state
let callState = {
    active:    false,
    roomCode:  null,
    peerId:    null,
    peerName:  null,
    logId:     null,
    isCaller:  false,
    pc:        null,       // RTCPeerConnection
    localStream:  null,
    startTime: null,
    timerInterval: null,
    muteAudio: false,
    muteVideo: false,
    sharing:   false,
    pollActive: false,
    lastSigId: 0,
};

// Incoming call buffer
let incomingCall = null;  // { roomCode, fromUser, fromName, signalId }

// Ring audio via WebAudio
let audioCtx = null;
let ringNodes = [];
function startRingtone() {
    stopRingtone();
    try {
        audioCtx = new (window.AudioContext||window.webkitAudioContext)();
        function beep(freq, start, dur) {
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.connect(gain); gain.connect(audioCtx.destination);
            osc.frequency.value = freq;
            osc.type = 'sine';
            gain.gain.setValueAtTime(0, audioCtx.currentTime + start);
            gain.gain.linearRampToValueAtTime(0.3, audioCtx.currentTime + start + 0.05);
            gain.gain.linearRampToValueAtTime(0, audioCtx.currentTime + start + dur - 0.05);
            osc.start(audioCtx.currentTime + start);
            osc.stop(audioCtx.currentTime + start + dur);
            ringNodes.push(osc);
        }
        function cycle() {
            beep(880,0,.15); beep(660,.2,.15);
        }
        cycle();
        ringNodes.interval = setInterval(cycle, 1800);
    } catch(e) {}
}
function stopRingtone() {
    if (ringNodes.interval) clearInterval(ringNodes.interval);
    ringNodes.forEach(n => { try{n.stop()} catch(e){} });
    ringNodes = [];
    if (audioCtx) { try{audioCtx.close()}catch(e){}; audioCtx=null; }
}

// ══════════════════════════════════════════════════════════
//  TAB SWITCHING
// ══════════════════════════════════════════════════════════
function switchTab(name, btn) {
    document.querySelectorAll('.panel-view').forEach(v => v.classList.remove('active'));
    document.querySelectorAll('.mtg-tab').forEach(b => b.classList.remove('active'));
    document.getElementById('view-'+name).classList.add('active');
    btn.classList.add('active');
    if (name==='history') loadHistory();
    if (name==='meetings') { buildCalStrip(); loadUpcoming(); }
}

// ══════════════════════════════════════════════════════════
//  CONTACTS
// ══════════════════════════════════════════════════════════
function avatarBg(n) {
    const c=['#6264A7','#008272','#0078d4','#c239b3','#107c10','#d83b01','#004b50','#5c2d91'];
    return c[Math.abs(n.split('').reduce((a,ch)=>a+(ch.charCodeAt(0)|0),0)) % c.length];
}
function initials(n) {
    const w = n.trim().split(/\s+/);
    return w.slice(0,2).map(x=>x[0]).join('').toUpperCase();
}
function avatarHtml(u, size=36) {
    const bg = avatarBg(u.name||'');
    const ini = initials(u.name||'U');
    if (u.avatar)
        return `<div class="contact-av" style="width:${size}px;height:${size}px"><img src="../${u.avatar}" onerror="this.style.display='none'"><div class="status-ring ${u.status||'offline'}"></div></div>`;
    return `<div class="contact-av" style="width:${size}px;height:${size}px;background:${bg};font-size:${Math.round(size*.28)}px">
        ${ini}<div class="status-ring ${u.status||'offline'}"></div></div>`;
}

async function loadContacts(q='') {
    const resp = await apiFetch(`api.php?action=contacts&q=${encodeURIComponent(q)}`);
    if (!resp||!resp.users) return;
    allContacts = resp.users;
    renderContacts();
}

function renderContacts() {
    const filter = activeFilter;
    let list = allContacts;
    if (filter !== 'all') list = list.filter(u => u.status === filter);
    const q = document.getElementById('contact-search-inp').value.toLowerCase();
    if (q) list = list.filter(u => (u.name+''+u.department+''+u.role).toLowerCase().includes(q));

    const el = document.getElementById('contact-list');
    if (!list.length) {
        el.innerHTML = `<div class="empty-state" style="padding:24px 16px">
            <div class="icon"><i class="fa-solid fa-user-slash"></i></div>
            <h4>No contacts found</h4></div>`;
        return;
    }
    el.innerHTML = list.map(u => `
    <div class="contact-item" id="ci-${u.id}" onclick="selectContact(${u.id})">
        ${avatarHtml(u)}
        <div class="contact-info">
            <div class="contact-name">${esc(u.name)}</div>
            <div class="contact-sub">${esc(u.role||u.department||'')}</div>
        </div>
        <div class="contact-actions">
            <button class="ca-btn call-btn" title="${u.status==='online'?'Audio call':'Offline'}"
                onclick="event.stopPropagation();startCall(${u.id},'${esc(u.name)}',false)"
                ${u.status!=='online'?'disabled style="opacity:.4"':''}>
                <i class="fa-solid fa-phone"></i>
            </button>
            <button class="ca-btn video-btn" title="${u.status==='online'?'Video call':'Offline'}"
                onclick="event.stopPropagation();startCall(${u.id},'${esc(u.name)}',true)"
                ${u.status!=='online'?'disabled style="opacity:.4"':''}>
                <i class="fa-solid fa-video"></i>
            </button>
        </div>
    </div>`).join('');
}

function filterContacts(q) { renderContacts(); }
function setFilter(f, btn) {
    activeFilter = f;
    document.querySelectorAll('.fpill').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    renderContacts();
}
function selectContact(id) {
    document.querySelectorAll('.contact-item').forEach(c => c.classList.remove('active'));
    const el = document.getElementById('ci-'+id);
    if (el) el.classList.add('active');
}

// ══════════════════════════════════════════════════════════
//  CALENDAR STRIP
// ══════════════════════════════════════════════════════════
function buildCalStrip() {
    const today = new Date();
    const days = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
    let html = '';
    for (let i=-2; i<=10; i++) {
        const d = new Date(today); d.setDate(today.getDate()+i);
        const isToday = i===0;
        html += `<button class="cal-day${isToday?' today':''}" onclick="filterByDate('${d.toISOString().slice(0,10)}')">
            <div class="cd-name">${days[d.getDay()]}</div>
            <div class="cd-num">${d.getDate()}</div>
        </button>`;
    }
    document.getElementById('cal-strip').innerHTML = html;
}

function filterByDate(dateStr) { /* TODO: filter upcoming list by date */ }

// ══════════════════════════════════════════════════════════
//  UPCOMING MEETINGS
// ══════════════════════════════════════════════════════════
async function loadUpcoming() {
    const data = await apiFetch('api.php?action=upcoming');
    if (!data) return;
    const mtgs = data.meetings || [];
    document.getElementById('stat-mtgs').textContent = mtgs.length;
    document.getElementById('upcoming-count-lbl').textContent =
        mtgs.length ? `${mtgs.length} meeting${mtgs.length>1?'s':''} coming up` : 'No upcoming meetings';

    const today = new Date().toDateString();
    const todayMtgs = mtgs.filter(m => new Date(m.start_time).toDateString()===today);

    // Today card
    const lbl = document.getElementById('today-label');
    lbl.textContent = new Date().toLocaleDateString('en-GB',{weekday:'long',day:'numeric',month:'long'});
    document.getElementById('today-meetings-list').innerHTML =
        todayMtgs.length ? todayMtgs.map(m => meetingCardHtml(m)).join('') :
        `<div class="empty-state"><div class="icon"><i class="fa-regular fa-calendar"></i></div>
         <h4>No meetings today</h4><p>Schedule a meeting or start an instant call</p></div>`;

    // Full list
    document.getElementById('upcoming-list').innerHTML =
        mtgs.length ? mtgs.map(m => meetingCardHtml(m)).join('') :
        `<div class="empty-state"><div class="icon"><i class="fa-regular fa-calendar"></i></div>
         <h4>No upcoming meetings</h4><p>Schedule one using the button above</p></div>`;
}

function meetingCardHtml(m) {
    const dt = new Date(m.start_time);
    const h  = dt.getHours()%12||12;
    const mn = String(dt.getMinutes()).padStart(2,'0');
    const ap = dt.getHours()>=12?'PM':'AM';
    const diff = (dt-Date.now())/60000;
    const badge = diff<=15&&diff>-60 ? '<span class="meeting-badge badge-soon">Soon</span>'
                : m.status==='active'  ? '<span class="meeting-badge badge-active">Live</span>'
                : '<span class="meeting-badge badge-pending">Pending</span>';
    const isHost = m.host_id == ME_ID;
    return `<div class="meeting-card" onclick="openMeetingDetail(${m.id})">
        <div class="meeting-time-block">
            <div class="time-h">${h}:${mn}</div>
            <div class="time-m">${ap}</div>
        </div>
        <div class="meeting-info">
            <div class="meeting-title">${esc(m.title)}</div>
            <div class="meeting-meta">
                <span><i class="fa-solid fa-user"></i> ${esc(m.host_name)}${isHost?' (You)':''}</span>
                <span><i class="fa-solid fa-users"></i> ${m.attendee_count} attendee${m.attendee_count!=1?'s':''}</span>
                ${badge}
            </div>
        </div>
        <div class="meeting-actions">
            ${m.status==='active'||diff<=5
                ? `<button class="btn-primary" style="padding:5px 11px;font-size:.7rem" onclick="event.stopPropagation();joinMeeting('${m.room_code}')"><i class="fa-solid fa-arrow-right-to-bracket"></i> Join</button>`
                : ''}
            ${isHost ? `<button class="btn-ghost" style="padding:5px 10px;font-size:.7rem;color:var(--red);border-color:var(--red)" onclick="event.stopPropagation();cancelMeeting(${m.id})"><i class="fa-solid fa-ban"></i></button>` : ''}
        </div>
    </div></div>`;
}

async function cancelMeeting(id) {
    if (!confirm('Cancel this meeting?')) return;
    await apiPost('api.php?action=cancel_meeting', {meeting_id:id});
    loadUpcoming();
    showToast('Meeting cancelled');
}

function joinMeeting(roomCode) { showToast('Joining meeting room…'); /* TODO: full meeting room */ }

// ══════════════════════════════════════════════════════════
//  CALL HISTORY
// ══════════════════════════════════════════════════════════
async function loadHistory() {
    const data = await apiFetch('api.php?action=history');
    if (!data) return;
    const hist = data.history || [];

    // Update stats
    const today = new Date().toDateString();
    const todayCalls = hist.filter(h => new Date(h.created_at||h.started_at).toDateString()===today);
    document.getElementById('stat-calls').textContent = todayCalls.length;
    const totalS = hist.reduce((s,h)=>s+(parseInt(h.duration_s)||0),0);
    document.getElementById('stat-hrs').textContent = Math.round(totalS/3600*10)/10;

    if (!hist.length) {
        document.getElementById('history-list').innerHTML =
            `<div class="empty-state"><div class="icon"><i class="fa-solid fa-phone-slash"></i></div>
             <h4>No call history</h4><p>Your calls will appear here</p></div>`;
        return;
    }

    document.getElementById('history-list').innerHTML = hist.map(h => {
        const bg   = avatarBg(h.other_name||'?');
        const ini  = initials(h.other_name||'?');
        const dir  = h.direction;
        const icon = h.status==='missed' ? 'missed' : h.status==='declined' ? 'declined' : dir;
        const iconI = h.status==='missed' ? 'fa-phone-missed' : h.status==='declined' ? 'fa-phone-slash'
                    : dir==='outgoing' ? 'fa-phone-arrow-up-right' : 'fa-phone-arrow-down-left';
        const dt = h.started_at ? new Date(h.started_at).toLocaleString('en-GB',{day:'numeric',month:'short',hour:'2-digit',minute:'2-digit'}) : '—';
        const dur = h.duration_s>0 ? fmtDur(h.duration_s) : '';
        return `<div class="history-item">
            <div class="call-dir-icon ${icon}"><i class="fa-solid ${iconI}"></i></div>
            <div class="call-av-large" style="width:36px;height:36px;border-radius:50%;background:${bg};display:flex;align-items:center;justify-content:center;font-size:.6rem;font-weight:800;color:#fff;flex-shrink:0">${ini}</div>
            <div class="history-info">
                <div class="history-name">${esc(h.other_name||'Unknown')}</div>
                <div class="history-sub">${dt} · ${dir} ${h.status!=='completed'?'· <span style="color:var(--red)">'+h.status+'</span>':''}</div>
            </div>
            ${dur?`<div class="history-dur"><i class="fa-regular fa-clock" style="margin-right:4px"></i>${dur}</div>`:''}
        </div>`;
    }).join('');
}

function fmtDur(s) {
    const m = Math.floor(s/60), sec=s%60;
    return m>0 ? `${m}m ${sec}s` : `${sec}s`;
}

// ══════════════════════════════════════════════════════════
//  SCHEDULE MODAL
// ══════════════════════════════════════════════════════════
function openScheduleModal() {
    // Set default start time to next hour
    const d = new Date(); d.setMinutes(0,0,0);
    d.setHours(d.getHours()+1);
    document.getElementById('sch-start').value = d.toISOString().slice(0,16);
    d.setHours(d.getHours()+1);
    document.getElementById('sch-end').value = d.toISOString().slice(0,16);
    scheduleAttendees = {};
    renderAttendeeChips();
    openModal('schedule-modal');
}

let attendeeSearchTimer = null;
function searchAttendees(q) {
    clearTimeout(attendeeSearchTimer);
    if (!q.trim()) { document.getElementById('attendee-dropdown').classList.remove('open'); return; }
    attendeeSearchTimer = setTimeout(async () => {
        const data = await apiFetch(`api.php?action=contacts&q=${encodeURIComponent(q)}`);
        if (!data) return;
        const users = (data.users||[]).filter(u=>!scheduleAttendees[u.id]);
        const dd = document.getElementById('attendee-dropdown');
        if (!users.length) { dd.classList.remove('open'); return; }
        dd.innerHTML = users.slice(0,8).map(u => `
            <div class="upick-item" onclick="addAttendee(${u.id},'${esc(u.name)}')">
                <div class="upick-av" style="background:${avatarBg(u.name)}">${initials(u.name)}</div>
                <div><div class="upick-name">${esc(u.name)}</div><div class="upick-sub">${esc(u.role||u.department||'')}</div></div>
            </div>`).join('');
        dd.classList.add('open');
    }, 250);
}
function addAttendee(id, name) {
    scheduleAttendees[id] = {name, bg:avatarBg(name)};
    document.getElementById('sch-attendee-search').value='';
    document.getElementById('attendee-dropdown').classList.remove('open');
    renderAttendeeChips();
}
function removeAttendee(id) { delete scheduleAttendees[id]; renderAttendeeChips(); }
function renderAttendeeChips() {
    document.getElementById('attendee-chips').innerHTML =
        Object.entries(scheduleAttendees).map(([id,u])=>`
            <div class="a-chip">
                <div class="a-av" style="background:${u.bg}">${initials(u.name)}</div>
                ${esc(u.name)}
                <button class="a-chip-rm" onclick="removeAttendee(${id})"><i class="fa-solid fa-xmark"></i></button>
            </div>`).join('');
}

async function submitSchedule() {
    const title = document.getElementById('sch-title').value.trim();
    const start = document.getElementById('sch-start').value;
    const end   = document.getElementById('sch-end').value;
    const type  = document.getElementById('sch-type').value;
    const notes = document.getElementById('sch-notes').value;
    if (!title||!start) { showToast('Please fill in title and start time','warn'); return; }

    const attendeeIds = JSON.stringify(Object.keys(scheduleAttendees).map(Number));
    const data = await apiPost('api.php?action=schedule',{title,start_time:start,end_time:end,type,notes,attendees:attendeeIds});
    if (data&&data.success) {
        closeModal('schedule-modal');
        showToast('Meeting scheduled!');
        loadUpcoming();
        document.getElementById('sch-title').value='';
    } else {
        showToast(data?.error||'Failed to schedule','warn');
    }
}

// ══════════════════════════════════════════════════════════
//  INSTANT MEETING
// ══════════════════════════════════════════════════════════
function openInstantMeeting() {
    showToast('Starting instant meeting…');
    // Create a scheduled meeting right now
    const now = new Date().toISOString().slice(0,16);
    document.getElementById('sch-title').value = `${ME_NAME}'s Meeting`;
    document.getElementById('sch-start').value = now;
    openModal('schedule-modal');
}

// ══════════════════════════════════════════════════════════
//  WebRTC CALLING ENGINE
// ══════════════════════════════════════════════════════════
async function startCall(peerId, peerName, withVideo=true) {
    if (callState.active) { showToast('Already in a call'); return; }
    showToast(`Calling ${peerName}…`);

    // Get media first
    let stream;
    try {
        stream = await navigator.mediaDevices.getUserMedia({audio:true, video:withVideo});
    } catch(e) {
        try { stream = await navigator.mediaDevices.getUserMedia({audio:true, video:false}); }
        catch(e2) { showToast('Could not access microphone','warn'); return; }
    }

    // Signal server to ring callee
    const resp = await apiPost('api.php?action=start_call', {callee_id:peerId});
    if (!resp||resp.offline) { showToast(`${peerName} is offline`,'warn'); stream.getTracks().forEach(t=>t.stop()); return; }
    if (resp.error) { showToast(resp.error,'warn'); stream.getTracks().forEach(t=>t.stop()); return; }

    const roomCode = resp.room_code;
    openCallOverlay(peerName, peerId, avatarBg(peerName), initials(peerName), roomCode, true, stream, resp.log_id);
}

function openCallOverlay(peerName, peerId, bg, ini, roomCode, isCaller, stream, logId=null) {
    callState = { active:true, roomCode, peerId, peerName, logId, isCaller,
                  pc:null, localStream:stream, startTime:null,
                  timerInterval:null, muteAudio:false, muteVideo:false,
                  sharing:false, pollActive:false, lastSigId:0 };

    document.getElementById('call-remote-av').style.background  = bg;
    document.getElementById('call-remote-av').textContent       = ini;
    document.getElementById('call-remote-name').textContent     = peerName;
    document.getElementById('call-status-txt').textContent      = isCaller ? 'Calling…' : 'Connecting…';

    // Show local video
    const lv = document.getElementById('local-video');
    lv.srcObject = stream;

    document.getElementById('call-overlay').classList.add('open');
    resetCallControls();

    // Create PeerConnection
    const pc = new RTCPeerConnection(ICE_CONFIG);
    callState.pc = pc;

    stream.getTracks().forEach(t => pc.addTrack(t, stream));

    pc.ontrack = e => {
        const rv = document.getElementById('remote-video');
        rv.srcObject = e.streams[0];
        rv.style.display = 'block';
        document.getElementById('remote-placeholder').style.display = 'none';
        if (!callState.startTime) startCallTimer();
        document.getElementById('call-status-txt').textContent = 'Connected';
    };

    pc.onicecandidate = e => {
        if (e.candidate) {
            apiPost('api.php?action=signal', {
                room_code: roomCode, to_user: peerId,
                signal_type:'candidate', signal_data: JSON.stringify(e.candidate)
            });
        }
    };

    pc.onconnectionstatechange = () => {
        if (['disconnected','failed','closed'].includes(pc.connectionState)) {
            if (callState.active) hangup(true);
        }
    };

    if (isCaller) {
        pc.createOffer().then(offer => {
            pc.setLocalDescription(offer);
            apiPost('api.php?action=signal',{
                room_code:roomCode, to_user:peerId,
                signal_type:'offer', signal_data:JSON.stringify(offer)
            });
        });
    }

    // Start polling for signals
    startSignalPoll();
}

function startCallTimer() {
    callState.startTime = Date.now();
    callState.timerInterval = setInterval(() => {
        const s = Math.floor((Date.now()-callState.startTime)/1000);
        const m = Math.floor(s/60), sec=String(s%60).padStart(2,'0');
        document.getElementById('call-timer').textContent = `${m}:${sec}`;
    }, 1000);
}

async function startSignalPoll() {
    callState.pollActive = true;
    while (callState.pollActive) {
        try {
            const data = await apiFetch(`api.php?action=poll_signals&room_code=${callState.roomCode}&after_id=${callState.lastSigId}`, 22000);
            if (!data || !callState.pollActive) break;
            for (const sig of (data.signals||[])) {
                callState.lastSigId = Math.max(callState.lastSigId, sig.id);
                await handleSignal(sig);
            }
        } catch(e) { await sleep(1000); }
    }
}

async function handleSignal(sig) {
    const pc = callState.pc;
    if (!pc) return;
    switch (sig.signal_type) {
        case 'answer':
            if (pc.signalingState === 'have-local-offer') {
                await pc.setRemoteDescription(new RTCSessionDescription(JSON.parse(sig.signal_data)));
                startCallTimer();
            }
            break;
        case 'candidate':
            try { await pc.addIceCandidate(new RTCIceCandidate(JSON.parse(sig.signal_data))); } catch(e){}
            break;
        case 'offer':
            await pc.setRemoteDescription(new RTCSessionDescription(JSON.parse(sig.signal_data)));
            const ans = await pc.createAnswer();
            await pc.setLocalDescription(ans);
            await apiPost('api.php?action=signal',{
                room_code:callState.roomCode, to_user:callState.peerId,
                signal_type:'answer', signal_data:JSON.stringify(ans)
            });
            break;
        case 'hangup':
            hangup(true);
            break;
    }
}

// Callee: answer incoming call
async function answerCall() {
    if (!incomingCall) return;
    stopRingtone();
    hideCallToast();

    let stream;
    try { stream = await navigator.mediaDevices.getUserMedia({audio:true,video:true}); }
    catch(e) { try { stream=await navigator.mediaDevices.getUserMedia({audio:true,video:false}); } catch(e2){ stream=new MediaStream(); } }

    openCallOverlay(
        incomingCall.fromName, incomingCall.fromUser,
        avatarBg(incomingCall.fromName), initials(incomingCall.fromName),
        incomingCall.roomCode, false, stream
    );
    incomingCall = null;
}

async function declineCall() {
    if (!incomingCall) return;
    stopRingtone();
    await apiPost('api.php?action=signal',{
        room_code: incomingCall.roomCode,
        to_user:   incomingCall.fromUser,
        signal_type:'reject'
    });
    hideCallToast();
    incomingCall = null;
    showToast('Call declined');
}

async function hangup(remote=false) {
    if (!callState.active) return;
    callState.pollActive = false;
    clearInterval(callState.timerInterval);

    if (!remote && callState.pc) {
        await apiPost('api.php?action=signal',{
            room_code:callState.roomCode, to_user:callState.peerId, signal_type:'hangup'
        });
    }

    callState.localStream?.getTracks().forEach(t=>t.stop());
    callState.pc?.close();

    const wasDur = callState.startTime ? Math.floor((Date.now()-callState.startTime)/1000) : 0;
    document.getElementById('call-overlay').classList.remove('open');
    callState = { active:false, roomCode:null, peerId:null, peerName:null, logId:null, isCaller:false,
                  pc:null, localStream:null, startTime:null, timerInterval:null, muteAudio:false, muteVideo:false,
                  sharing:false, pollActive:false, lastSigId:0 };

    document.getElementById('remote-video').style.display='none';
    document.getElementById('remote-placeholder').style.display='flex';
    document.getElementById('call-timer').textContent='0:00';

    if (wasDur>0) showToast(`Call ended · ${fmtDur(wasDur)}`);
    loadHistory();
}

function toggleMute() {
    const btn = document.getElementById('btn-mute');
    callState.muteAudio = !callState.muteAudio;
    callState.localStream?.getAudioTracks().forEach(t=>t.enabled=!callState.muteAudio);
    btn.classList.toggle('on', callState.muteAudio);
    btn.innerHTML = `<i class="fa-solid fa-microphone${callState.muteAudio?'-slash':''}"></i>`;
}
function toggleCam() {
    const btn = document.getElementById('btn-cam');
    callState.muteVideo = !callState.muteVideo;
    callState.localStream?.getVideoTracks().forEach(t=>t.enabled=!callState.muteVideo);
    btn.classList.toggle('on', callState.muteVideo);
    btn.innerHTML = `<i class="fa-solid fa-video${callState.muteVideo?'-slash':''}"></i>`;
}
async function toggleShare() {
    const btn = document.getElementById('btn-share');
    if (!callState.sharing) {
        try {
            const screen = await navigator.mediaDevices.getDisplayMedia({video:true});
            const track = screen.getVideoTracks()[0];
            const sender = callState.pc?.getSenders().find(s=>s.track?.kind==='video');
            if (sender) sender.replaceTrack(track);
            track.onended = () => { callState.sharing=false; btn.classList.remove('on'); stopShare(); };
            callState.sharing = true;
            btn.classList.add('on');
        } catch(e) { showToast('Screen share cancelled'); }
    } else {
        stopShare();
    }
}
function stopShare() {
    const vidTrack = callState.localStream?.getVideoTracks()[0];
    if (vidTrack) {
        const sender = callState.pc?.getSenders().find(s=>s.track?.kind==='video');
        if (sender) sender.replaceTrack(vidTrack);
    }
    callState.sharing = false;
    document.getElementById('btn-share').classList.remove('on');
}
function resetCallControls() {
    document.getElementById('btn-mute').className='ctrl-btn mute';
    document.getElementById('btn-mute').innerHTML='<i class="fa-solid fa-microphone"></i>';
    document.getElementById('btn-cam').className='ctrl-btn cam';
    document.getElementById('btn-cam').innerHTML='<i class="fa-solid fa-video"></i>';
    document.getElementById('btn-share').className='ctrl-btn share';
    document.getElementById('call-timer').textContent='0:00';
}

// ══════════════════════════════════════════════════════════
//  INCOMING CALL POLL (background, 30s)
// ══════════════════════════════════════════════════════════
async function pollIncoming() {
    while (true) {
        if (!callState.active && !incomingCall) {
            try {
                const data = await apiFetch(`api.php?action=poll_signals`, 22000);
                if (data?.signals) {
                    for (const sig of data.signals) {
                        if (sig.signal_type === 'ring') {
                            incomingCall = {
                                roomCode:  sig.room_code,
                                fromUser:  parseInt(sig.from_user),
                                fromName:  await resolveUserName(sig.from_user),
                                signalId:  sig.id
                            };
                            showCallToast(incomingCall.fromName, avatarBg(incomingCall.fromName), initials(incomingCall.fromName));
                            startRingtone();
                            break;
                        }
                    }
                }
            } catch(e) { await sleep(3000); }
        } else {
            await sleep(2000);
        }
    }
}

let _nameCache = {};
async function resolveUserName(id) {
    if (_nameCache[id]) return _nameCache[id];
    const u = allContacts.find(c=>c.id==id);
    if (u) { _nameCache[id]=u.name; return u.name; }
    return 'Someone';
}

function showCallToast(name, bg, ini) {
    const av  = document.getElementById('call-toast-av');
    av.style.background  = bg;
    av.style.borderColor = bg;
    av.textContent       = ini;
    av.style.setProperty('--ring-color', bg);
    document.getElementById('call-toast-name').textContent = name;
    document.getElementById('call-toast-sub').textContent  = 'is calling you…';
    document.getElementById('call-toast').classList.add('open');
}
function hideCallToast() {
    document.getElementById('call-toast').classList.remove('open');
    stopRingtone();
}
// Auto decline after 30s
let _toastTimer = null;
const origShowCallToast = showCallToast;

// ══════════════════════════════════════════════════════════
//  HEARTBEAT
// ══════════════════════════════════════════════════════════
async function heartbeat() {
    await apiFetch('api.php?action=heartbeat');
}

// ══════════════════════════════════════════════════════════
//  HELPERS
// ══════════════════════════════════════════════════════════
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }
// Close modal on outside click
document.querySelectorAll('.modal-overlay').forEach(m => {
    m.addEventListener('click', e => { if (e.target===m) m.classList.remove('open'); });
});

function showToast(msg, type='info') {
    const t = document.getElementById('toast-notify');
    t.textContent = msg;
    t.style.background = type==='warn' ? '#ef4444' : 'var(--text-1)';
    t.classList.add('show');
    setTimeout(()=>t.classList.remove('show'), 3000);
}

function esc(s) {
    if (!s) return '';
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

async function apiFetch(url, timeout=12000) {
    try {
        const ctrl = new AbortController();
        const tid  = setTimeout(()=>ctrl.abort(), timeout);
        const r    = await fetch(url, {headers:{'X-Requested-With':'XMLHttpRequest'}, signal:ctrl.signal});
        clearTimeout(tid);
        if (!r.ok) return null;
        return r.json();
    } catch(e) { return null; }
}
async function apiPost(url, body={}) {
    const fd = new FormData();
    for (const [k,v] of Object.entries(body)) fd.append(k,v);
    try {
        const r = await fetch(url, {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd});
        if (!r.ok) return null;
        return r.json();
    } catch(e) { return null; }
}
function sleep(ms) { return new Promise(r=>setTimeout(r,ms)); }

// ══════════════════════════════════════════════════════════
//  INIT
// ══════════════════════════════════════════════════════════
document.addEventListener('DOMContentLoaded', async () => {
    const now = new Date();
    document.getElementById('today-label').textContent =
        now.toLocaleDateString('en-GB',{weekday:'long',day:'numeric',month:'long',year:'numeric'});

    await loadContacts();
    await loadUpcoming();
    buildCalStrip();

    // Background tasks
    pollIncoming();
    setInterval(heartbeat, 28000);
    setInterval(loadContacts, 45000); // refresh online status
    setInterval(loadUpcoming, 60000);
});

// Handle page unload - signal offline
window.addEventListener('beforeunload', () => {
    navigator.sendBeacon('api.php?action=signal', new URLSearchParams({
        action:'set_offline', user_id: ME_ID
    }));
});
</script>
</body>
</html>