<?php
// CalendarModal.php
// Handles POST for create/update — included before HTML output in calendar.php

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["action"])) {

    if ($_POST["action"] === "create") {
        $stmt = $conn->prepare("
            INSERT INTO events (assigneeId, title, description, event_date, event_time, department, type)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        if ($stmt) {
            $stmt->bind_param("issssss",
                $userId,
                $_POST["title"],
                $_POST["description"],
                $_POST["event_date"],
                $_POST["event_time"],
                $_POST["department"],
                $_POST["type"]
            );
            $stmt->execute();
            $eventId = $conn->insert_id;

            if (!empty($_POST["assignees"])) {
                $emails = array_map('trim', explode(',', $_POST["assignees"]));
                foreach ($emails as $email) {
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
                    $s2 = $conn->prepare("INSERT INTO event_assignees (assigneeId, assignee_email) VALUES (?, ?)");
                    if ($s2) { $s2->bind_param("is", $eventId, $email); $s2->execute(); }
                }
            }
        }
    }

    if ($_POST["action"] === "update") {
        $stmt = $conn->prepare("
            UPDATE events
            SET assigneeId=?, title=?, description=?, event_date=?, event_time=?, department=?, type=?
            WHERE id=?
        ");
        if ($stmt) {
            $stmt->bind_param("issssssi",
                $userId,
                $_POST["title"],
                $_POST["description"],
                $_POST["event_date"],
                $_POST["event_time"],
                $_POST["department"],
                $_POST["type"],
                $_POST["id"]
            );
            $stmt->execute();

            $conn->query("DELETE FROM event_assignees WHERE assigneeId=".(int)$_POST["id"]);
            if (!empty($_POST["assignees"])) {
                $emails = array_map('trim', explode(',', $_POST["assignees"]));
                foreach ($emails as $email) {
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
                    $s2 = $conn->prepare("INSERT INTO event_assignees (assigneeId, assignee_email) VALUES (?, ?)");
                    if ($s2) { $s2->bind_param("is", $_POST["id"], $email); $s2->execute(); }
                }
            }
        }
    }

    if ($_POST["action"] === "delete" && ($isAdmin || $isHR)) {
        $stmt = $conn->prepare("DELETE FROM events WHERE id=?");
        if ($stmt) { $stmt->bind_param("i", $_POST["id"]); $stmt->execute(); }
        $conn->query("DELETE FROM event_assignees WHERE assigneeId=".(int)$_POST["id"]);
    }

    header("Location: ".$_SERVER['PHP_SELF']."?date=".$currentDate."&type=".$typeFilter);
    exit;
}
?>

<!-- ═══════════════════════════════════════════════════════
     EVENT MODAL
═══════════════════════════════════════════════════════ -->
<style>
.cal-modal-overlay {
    position: fixed; inset: 0;
    background: rgba(26,26,46,.48);
    backdrop-filter: blur(6px);
    z-index: 200;
    display: flex; align-items: center; justify-content: center;
    opacity: 0; pointer-events: none;
    transition: opacity .2s ease;
}
.cal-modal-overlay.open {
    opacity: 1; pointer-events: all;
}

.cal-modal-box {
    background: #fff;
    border-radius: 20px;
    box-shadow: 0 24px 80px rgba(0,0,0,.18);
    width: 96%; max-width: 500px;
    max-height: 90vh; overflow: hidden;
    display: flex; flex-direction: column;
    transform: translateY(18px) scale(.97);
    transition: transform .22s cubic-bezier(.34,1.3,.64,1);
    font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
}
.cal-modal-overlay.open .cal-modal-box {
    transform: translateY(0) scale(1);
}

/* Header */
.cal-modal-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 20px 24px 16px;
    border-bottom: 1px solid #e8e8ef;
    flex-shrink: 0;
}
.cal-modal-head-left { display: flex; align-items: center; gap: 12px; }
.cal-modal-icon {
    width: 38px; height: 38px; border-radius: 11px;
    background: #f0f0fa; color: #6264A7;
    display: flex; align-items: center; justify-content: center;
    font-size: .85rem;
}
.cal-modal-title { font-size: .95rem; font-weight: 800; color: #1a1a2e; }
.cal-modal-close {
    width: 32px; height: 32px; border-radius: 8px; border: none;
    background: #f4f4f8; color: #5a5a72; cursor: pointer; font-size: .75rem;
    display: flex; align-items: center; justify-content: center; transition: all .12s;
}
.cal-modal-close:hover { background: #e2e2ee; color: #1a1a2e; }

/* Step progress */
.cal-step-bar {
    display: flex; align-items: center; gap: 0;
    padding: 14px 24px 12px;
    border-bottom: 1px solid #f0f0f6;
    flex-shrink: 0;
}
.cal-step-item {
    display: flex; align-items: center; gap: 8px; flex: 1;
}
.cal-step-item:last-child { flex: 0; }
.cal-step-dot {
    width: 26px; height: 26px; border-radius: 50%; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    font-size: .65rem; font-weight: 800;
    border: 2px solid #e2e2ee; background: #fff; color: #9898b0;
    transition: all .2s;
}
.cal-step-dot.active { background: #6264A7; border-color: #6264A7; color: #fff; }
.cal-step-dot.done   { background: #22c55e; border-color: #22c55e; color: #fff; }
.cal-step-label { font-size: .67rem; font-weight: 700; color: #9898b0; transition: color .2s; white-space: nowrap; }
.cal-step-label.active { color: #6264A7; }
.cal-step-label.done   { color: #16a34a; }
.cal-step-line {
    flex: 1; height: 2px; background: #e8e8ef; margin: 0 8px;
    transition: background .2s;
}
.cal-step-line.done { background: #22c55e; }

/* Body */
.cal-modal-body {
    padding: 20px 24px;
    overflow-y: auto; flex: 1;
}
.cal-modal-body::-webkit-scrollbar { width: 4px; }
.cal-modal-body::-webkit-scrollbar-thumb { background: #e2e2ee; border-radius: 4px; }

/* Step panels */
.cal-step-panel { display: none; flex-direction: column; gap: 14px; animation: stepIn .18s ease; }
.cal-step-panel.active { display: flex; }
@keyframes stepIn { from{opacity:0;transform:translateX(10px)} to{opacity:1;transform:translateX(0)} }

/* Form elements */
.cal-field { display: flex; flex-direction: column; gap: 6px; }
.cal-label { font-size: .72rem; font-weight: 700; color: #5a5a72; }
.cal-input {
    padding: 9px 12px; border-radius: 10px;
    border: 1.5px solid #e2e2ee; background: #f7f7fb;
    font-family: inherit; font-size: .82rem; color: #1a1a2e;
    outline: none; transition: all .14s; width: 100%;
}
.cal-input:focus { border-color: #6264A7; background: #fff; box-shadow: 0 0 0 3px rgba(98,100,167,.08); }
.cal-input::placeholder { color: #b0b0c8; }
textarea.cal-input { resize: vertical; min-height: 80px; }
.cal-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }

/* Type selector */
.type-selector { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 8px; }
.type-opt { position: relative; }
.type-opt input[type=radio] { position: absolute; opacity: 0; pointer-events: none; }
.type-opt label {
    display: flex; flex-direction: column; align-items: center; gap: 6px;
    padding: 10px 6px; border-radius: 11px; border: 2px solid #e2e2ee;
    cursor: pointer; transition: all .14s; font-size: .7rem; font-weight: 700; color: #9898b0;
    background: #f7f7fb;
}
.type-opt label .type-icon { font-size: 1.1rem; }
.type-opt input:checked + label { border-color: #6264A7; background: #f0f0fa; color: #6264A7; }
.type-opt.deadline input:checked + label { border-color: #f59e0b; background: #fffbeb; color: #d97706; }
.type-opt.holiday input:checked + label { border-color: #22c55e; background: #f0fdf4; color: #16a34a; }

/* Participant chips */
.participant-chips { display: flex; flex-wrap: wrap; gap: 6px; min-height: 32px; }
.p-chip {
    display: flex; align-items: center; gap: 5px;
    background: #f0f0fa; color: #6264A7; border-radius: 999px;
    padding: 3px 10px 3px 8px; font-size: .7rem; font-weight: 700;
    animation: chipIn .14s ease;
}
@keyframes chipIn { from{transform:scale(.8);opacity:0} to{transform:scale(1);opacity:1} }
.p-chip-av {
    width: 16px; height: 16px; border-radius: 50%;
    background: #6264A7; color: #fff; font-size: .52rem; font-weight: 800;
    display: flex; align-items: center; justify-content: center;
}
.p-chip-rm { background: none; border: none; color: #8b8dc4; cursor: pointer; font-size: .55rem; padding: 0; line-height: 1; }
.p-chip-rm:hover { color: #ef4444; }
.p-chip.invalid { background: #fff0f0; color: #ef4444; }
.p-chip.invalid .p-chip-av { background: #ef4444; }

/* Participant input row */
.participant-input-row { display: flex; gap: 6px; }
.participant-input-row .cal-input { flex: 1; }
.add-p-btn {
    width: 38px; height: 38px; border-radius: 10px; border: none;
    background: #f0f0fa; color: #6264A7; cursor: pointer; font-size: .75rem;
    display: flex; align-items: center; justify-content: center; transition: all .12s; flex-shrink: 0;
}
.add-p-btn:hover { background: #6264A7; color: #fff; }

/* Summary card (step 3) */
.event-summary {
    background: #f7f7fb; border-radius: 12px; border: 1.5px solid #e8e8ef;
    padding: 14px 16px; display: flex; flex-direction: column; gap: 8px;
}
.summary-row { display: flex; gap: 10px; font-size: .78rem; }
.summary-key { color: #9898b0; font-weight: 700; min-width: 80px; }
.summary-val { color: #1a1a2e; font-weight: 600; }
.event-type-badge {
    display: inline-flex; align-items: center; gap: 5px;
    font-size: .65rem; font-weight: 800; padding: 2px 9px; border-radius: 999px;
    text-transform: uppercase; letter-spacing: .06em;
}
.badge-meeting  { background: #f0f0fa; color: #6264A7; }
.badge-deadline { background: #fffbeb; color: #d97706; }
.badge-holiday  { background: #f0fdf4; color: #16a34a; }

/* Footer */
.cal-modal-foot {
    display: flex; align-items: center; justify-content: space-between;
    padding: 16px 24px; border-top: 1px solid #e8e8ef;
    flex-shrink: 0;
}
.cal-foot-left { display: flex; gap: 8px; }
.cal-foot-right { display: flex; gap: 8px; }

.btn-cal-ghost {
    padding: 8px 16px; border-radius: 9px; border: 1.5px solid #e2e2ee;
    background: none; font-family: inherit; font-size: .75rem; font-weight: 700;
    color: #5a5a72; cursor: pointer; transition: all .12s;
    display: flex; align-items: center; gap: 6px;
}
.btn-cal-ghost:hover { border-color: #6264A7; color: #6264A7; background: #f0f0fa; }
.btn-cal-ghost.danger { border-color: #fee2e2; color: #ef4444; }
.btn-cal-ghost.danger:hover { background: #fee2e2; }

.btn-cal-primary {
    padding: 8px 18px; border-radius: 9px; border: none;
    background: #6264A7; color: #fff;
    font-family: inherit; font-size: .75rem; font-weight: 700;
    cursor: pointer; transition: all .14s;
    display: flex; align-items: center; gap: 6px;
}
.btn-cal-primary:hover { background: #4f51a0; transform: translateY(-1px); box-shadow: 0 4px 12px rgba(98,100,167,.3); }
.btn-cal-primary.green { background: #22c55e; }
.btn-cal-primary.green:hover { background: #16a34a; box-shadow: 0 4px 12px rgba(34,197,94,.3); }

/* hidden util */
.cal-hidden { display: none !important; }
</style>

<div class="cal-modal-overlay" id="calModal">
  <div class="cal-modal-box">

    <!-- Head -->
    <div class="cal-modal-head">
      <div class="cal-modal-head-left">
        <div class="cal-modal-icon"><i class="fa-regular fa-calendar-plus"></i></div>
        <div class="cal-modal-title" id="calModalTitle">Add Event</div>
      </div>
      <button class="cal-modal-close" onclick="closeCalModal()"><i class="fa-solid fa-xmark"></i></button>
    </div>

    <!-- Step progress bar -->
    <div class="cal-step-bar">
      <div class="cal-step-item">
        <div class="cal-step-dot active" id="sdot1">1</div>
        <div class="cal-step-label active" id="slbl1">Details</div>
      </div>
      <div class="cal-step-line" id="sline1"></div>
      <div class="cal-step-item">
        <div class="cal-step-dot" id="sdot2">2</div>
        <div class="cal-step-label" id="slbl2">Schedule</div>
      </div>
      <div class="cal-step-line" id="sline2"></div>
      <div class="cal-step-item">
        <div class="cal-step-dot" id="sdot3">3</div>
        <div class="cal-step-label" id="slbl3">Participants</div>
      </div>
    </div>

    <!-- Body -->
    <div class="cal-modal-body">
      <form method="POST" id="calEventForm" onsubmit="return validateFinalStep()">
        <input type="hidden" name="id"     id="cal_event_id">
        <input type="hidden" name="action" id="cal_form_action" value="create">
        <!-- Hidden: participant emails serialized -->
        <input type="hidden" name="assignees" id="cal_assignees_val">

        <!-- ── STEP 1: Details ─────────────────────────── -->
        <div class="cal-step-panel active" id="calpanel1">
          <div class="cal-field">
            <label class="cal-label">Event Title *</label>
            <input type="text" id="cal_title" class="cal-input" placeholder="e.g. Q3 Review, Sprint Planning…">
          </div>
          <div class="cal-field">
            <label class="cal-label">Description</label>
            <textarea id="cal_description" class="cal-input" placeholder="What is this event about?"></textarea>
          </div>
          <div class="cal-field">
            <label class="cal-label">Event Type *</label>
            <div class="type-selector">
              <div class="type-opt">
                <input type="radio" name="type" id="cal_type_meeting" value="meeting" checked>
                <label for="cal_type_meeting">
                  <span class="type-icon">📅</span>Meeting
                </label>
              </div>
              <div class="type-opt deadline">
                <input type="radio" name="type" id="cal_type_deadline" value="deadline">
                <label for="cal_type_deadline">
                  <span class="type-icon">⏰</span>Deadline
                </label>
              </div>
              <div class="type-opt holiday">
                <input type="radio" name="type" id="cal_type_holiday" value="holiday">
                <label for="cal_type_holiday">
                  <span class="type-icon">🎉</span>Holiday
                </label>
              </div>
            </div>
          </div>
        </div>

        <!-- ── STEP 2: Schedule ────────────────────────── -->
        <div class="cal-step-panel" id="calpanel2">
          <div class="cal-row">
            <div class="cal-field">
              <label class="cal-label">Date *</label>
              <input type="date" id="cal_event_date" class="cal-input">
            </div>
            <div class="cal-field">
              <label class="cal-label">Time</label>
              <input type="time" id="cal_event_time" class="cal-input">
            </div>
          </div>
          <div class="cal-field">
            <label class="cal-label">Department</label>
            <select id="cal_department" class="cal-input">
              <option value="">All Departments</option>
              <option value="IT">IT</option>
              <option value="HR">HR</option>
              <option value="Finance">Finance</option>
              <option value="Sales">Sales</option>
              <option value="Operations">Operations</option>
              <option value="Admin">Admin</option>
              <option value="Management">Management</option>
            </select>
          </div>
          <div class="cal-field" id="cal-reminder-field">
            <label class="cal-label">Reminder</label>
            <select id="cal_reminder" class="cal-input">
              <option value="">No reminder</option>
              <option value="15">15 minutes before</option>
              <option value="30">30 minutes before</option>
              <option value="60">1 hour before</option>
              <option value="1440">1 day before</option>
            </select>
          </div>
        </div>

        <!-- ── STEP 3: Participants & Review ─────────────── -->
        <div class="cal-step-panel" id="calpanel3">
          <div class="cal-field">
            <label class="cal-label">Add Participants</label>
            <div class="participant-input-row">
              <input type="text" id="cal_p_input" class="cal-input"
                placeholder="name@company.com"
                onkeydown="if(event.key==='Enter'){event.preventDefault();addParticipant()}"
                oninput="liveValidateEmail(this)">
              <button type="button" class="add-p-btn" onclick="addParticipant()" title="Add">
                <i class="fa-solid fa-plus"></i>
              </button>
            </div>
            <div class="participant-chips" id="cal_p_chips"></div>
          </div>

          <!-- Summary -->
          <div class="cal-field">
            <label class="cal-label">Event Summary</label>
            <div class="event-summary" id="cal-summary">
              <div class="summary-row"><span class="summary-key">Title</span><span class="summary-val" id="sum-title">—</span></div>
              <div class="summary-row"><span class="summary-key">Date</span><span class="summary-val" id="sum-date">—</span></div>
              <div class="summary-row"><span class="summary-key">Time</span><span class="summary-val" id="sum-time">—</span></div>
              <div class="summary-row"><span class="summary-key">Department</span><span class="summary-val" id="sum-dept">All</span></div>
              <div class="summary-row"><span class="summary-key">Type</span><span class="summary-val" id="sum-type">—</span></div>
            </div>
          </div>
        </div>

        <!-- Real hidden inputs submitted with form -->
        <input type="hidden" name="title"       id="fld_title">
        <input type="hidden" name="description" id="fld_description">
        <input type="hidden" name="event_date"  id="fld_event_date">
        <input type="hidden" name="event_time"  id="fld_event_time">
        <input type="hidden" name="department"  id="fld_department">
        <input type="hidden" name="type"        id="fld_type">
      </form>
    </div>

    <!-- Footer -->
    <div class="cal-modal-foot">
      <div class="cal-foot-left">
        <?php if ($isAdmin || $isHR): ?>
        <button type="button" class="btn-cal-ghost danger cal-hidden" id="calDeleteBtn" onclick="deleteEvent()">
          <i class="fa-solid fa-trash"></i> Delete
        </button>
        <?php endif; ?>
      </div>
      <div class="cal-foot-right">
        <button type="button" class="btn-cal-ghost" id="calPrevBtn" onclick="calPrevStep()" style="display:none">
          <i class="fa-solid fa-arrow-left"></i> Back
        </button>
        <button type="button" class="btn-cal-primary" id="calNextBtn" onclick="calNextStep()">
          Next <i class="fa-solid fa-arrow-right"></i>
        </button>
        <button type="button" class="btn-cal-primary green cal-hidden" id="calSaveBtn" onclick="calSubmitForm()">
          <i class="fa-solid fa-check"></i> Save Event
        </button>
      </div>
    </div>

  </div>
</div>

<script>
// ── State ───────────────────────────────────────────────
let _calStep      = 1;
const CAL_STEPS   = 3;
let _calParticipants = []; // [{email, label}]
let _calEditId    = null;
let _calIsEdit    = false;

// ── Open / Close ─────────────────────────────────────────
function openCalModal(prefillDate = null, isEdit = false) {
    _calIsEdit = isEdit;
    _calStep   = 1;

    document.getElementById('calModalTitle').textContent = isEdit ? 'Edit Event' : 'Add Event';
    document.getElementById('calDeleteBtn')?.classList.toggle('cal-hidden', !isEdit);

    if (prefillDate) document.getElementById('cal_event_date').value = prefillDate;
    if (!isEdit) _calParticipants = [];

    _renderChips();
    _calGoStep(1);
    document.getElementById('calModal').classList.add('open');
}

function closeCalModal() {
    document.getElementById('calModal').classList.remove('open');
}

// Close on backdrop click
document.getElementById('calModal').addEventListener('click', e => {
    if (e.target === document.getElementById('calModal')) closeCalModal();
});

// ── Step navigation ──────────────────────────────────────
function calNextStep() {
    if (!_validateStep(_calStep)) return;
    if (_calStep < CAL_STEPS) {
        _calStep++;
        _calGoStep(_calStep);
    }
}
function calPrevStep() {
    if (_calStep > 1) { _calStep--; _calGoStep(_calStep); }
}

function _calGoStep(step) {
    // Panels
    for (let i = 1; i <= CAL_STEPS; i++) {
        document.getElementById(`calpanel${i}`).classList.toggle('active', i === step);
    }
    // Step dots
    for (let i = 1; i <= CAL_STEPS; i++) {
        const dot = document.getElementById(`sdot${i}`);
        const lbl = document.getElementById(`slbl${i}`);
        dot.classList.remove('active','done');
        lbl.classList.remove('active','done');
        if (i < step)      { dot.classList.add('done');   lbl.classList.add('done');   dot.innerHTML='<i class="fa-solid fa-check" style="font-size:.55rem"></i>'; }
        else if (i===step) { dot.classList.add('active'); lbl.classList.add('active'); dot.textContent=i; }
        else               {                                                              dot.textContent=i; }
    }
    // Lines
    for (let i = 1; i < CAL_STEPS; i++) {
        document.getElementById(`sline${i}`).classList.toggle('done', i < step);
    }
    // Buttons
    document.getElementById('calPrevBtn').style.display = step > 1 ? '' : 'none';
    const nextBtn = document.getElementById('calNextBtn');
    const saveBtn = document.getElementById('calSaveBtn');
    if (step === CAL_STEPS) {
        nextBtn.classList.add('cal-hidden');
        saveBtn.classList.remove('cal-hidden');
        _buildSummary();
    } else {
        nextBtn.classList.remove('cal-hidden');
        saveBtn.classList.add('cal-hidden');
    }
}

// ── Validation ───────────────────────────────────────────
function _validateStep(step) {
    if (step === 1) {
        const title = document.getElementById('cal_title').value.trim();
        if (!title) { _shake('cal_title'); _showFieldError('cal_title','Title is required'); return false; }
    }
    if (step === 2) {
        const date = document.getElementById('cal_event_date').value;
        if (!date) { _shake('cal_event_date'); return false; }
    }
    return true;
}
function _shake(id) {
    const el = document.getElementById(id);
    el.style.borderColor = '#ef4444';
    el.style.animation = 'none';
    setTimeout(()=>{ el.style.animation='shake .3s ease'; }, 10);
    setTimeout(()=>{ el.style.borderColor=''; el.style.animation=''; }, 600);
}
function _showFieldError(id, msg) {
    const el = document.getElementById(id);
    let hint = el.parentNode.querySelector('.field-error');
    if (!hint) { hint=document.createElement('div'); hint.className='field-error'; hint.style.cssText='font-size:.67rem;color:#ef4444;margin-top:3px'; el.parentNode.appendChild(hint); }
    hint.textContent=msg;
    setTimeout(()=>hint.remove(), 3000);
}

function validateFinalStep() { return true; }

// ── Summary ──────────────────────────────────────────────
function _buildSummary() {
    const title = document.getElementById('cal_title').value.trim();
    const date  = document.getElementById('cal_event_date').value;
    const time  = document.getElementById('cal_event_time').value;
    const dept  = document.getElementById('cal_department').value;
    const type  = document.querySelector('input[name="type"]:checked')?.value || 'meeting';

    document.getElementById('sum-title').textContent = title||'—';
    document.getElementById('sum-date').textContent  = date ? new Date(date+'T12:00:00').toLocaleDateString('en-GB',{weekday:'short',day:'numeric',month:'long',year:'numeric'}) : '—';
    document.getElementById('sum-time').textContent  = time || '—';
    document.getElementById('sum-dept').textContent  = dept || 'All Departments';

    const badges = {meeting:'badge-meeting',deadline:'badge-deadline',holiday:'badge-holiday'};
    const icons  = {meeting:'📅',deadline:'⏰',holiday:'🎉'};
    document.getElementById('sum-type').innerHTML = `<span class="event-type-badge ${badges[type]||'badge-meeting'}">${icons[type]||''}${type}</span>`;
}

// ── Participants ─────────────────────────────────────────
function liveValidateEmail(inp) {
    inp.style.borderColor = inp.value && !inp.value.includes('@') ? '#f59e0b' : '';
}

function addParticipant() {
    const inp = document.getElementById('cal_p_input');
    const val = inp.value.trim();
    if (!val) return;

    const emails = val.split(/[,;\s]+/).filter(Boolean);
    emails.forEach(email => {
        const valid = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
        if (!_calParticipants.find(p=>p.email===email)) {
            _calParticipants.push({email, valid});
        }
    });
    inp.value = '';
    inp.style.borderColor = '';
    _renderChips();
}

function removeParticipant(email) {
    _calParticipants = _calParticipants.filter(p => p.email !== email);
    _renderChips();
}

function _renderChips() {
    const wrap = document.getElementById('cal_p_chips');
    if (!_calParticipants.length) { wrap.innerHTML='<span style="font-size:.7rem;color:#b0b0c8">No participants added yet</span>'; return; }
    wrap.innerHTML = _calParticipants.map(p => `
        <div class="p-chip${p.valid===false?' invalid':''}">
            <div class="p-chip-av">${p.email[0].toUpperCase()}</div>
            ${p.email}
            <button type="button" class="p-chip-rm" onclick="removeParticipant('${p.email}')">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>`).join('');
}

// ── Submit ───────────────────────────────────────────────
function calSubmitForm() {
    // Sync hidden fields
    document.getElementById('fld_title').value       = document.getElementById('cal_title').value.trim();
    document.getElementById('fld_description').value = document.getElementById('cal_description').value.trim();
    document.getElementById('fld_event_date').value  = document.getElementById('cal_event_date').value;
    document.getElementById('fld_event_time').value  = document.getElementById('cal_event_time').value;
    document.getElementById('fld_department').value  = document.getElementById('cal_department').value;
    document.getElementById('fld_type').value        = document.querySelector('input[name="type"]:checked')?.value || 'meeting';
    document.getElementById('cal_assignees_val').value = _calParticipants.filter(p=>p.valid!==false).map(p=>p.email).join(',');

    document.getElementById('calEventForm').submit();
}

// ── Delete ───────────────────────────────────────────────
function deleteEvent() {
    if (!confirm('Permanently delete this event?')) return;
    const form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = `<input name="action" value="delete"><input name="id" value="${_calEditId}">`;
    document.body.appendChild(form);
    form.submit();
}

// ── Public: openModal / editEvent (called from calendar.php) ──
function openModal(date=null) {
    _calEditId = null;
    _calIsEdit = false;

    // Reset fields
    document.getElementById('cal_title').value       = '';
    document.getElementById('cal_description').value = '';
    document.getElementById('cal_event_time').value  = '';
    document.getElementById('cal_department').value  = '';
    document.getElementById('cal_event_date').value  = date || '';
    document.querySelector('input[name="type"][value="meeting"]').checked = true;
    document.getElementById('cal_form_action').value  = 'create';
    document.getElementById('cal_event_id').value     = '';

    openCalModal(date, false);
}

function editEvent(event) {
    _calEditId = event.id;
    _calIsEdit = true;

    document.getElementById('cal_title').value       = event.title       || '';
    document.getElementById('cal_description').value = event.description || '';
    document.getElementById('cal_event_date').value  = event.event_date  || '';
    document.getElementById('cal_event_time').value  = event.event_time  || '';
    document.getElementById('cal_department').value  = event.department  || '';
    document.getElementById('cal_form_action').value  = 'update';
    document.getElementById('cal_event_id').value     = event.id;

    const typeEl = document.querySelector(`input[name="type"][value="${event.type}"]`);
    if (typeEl) typeEl.checked = true;

    openCalModal(null, true);
}

// shake keyframe
const _shakeKf = document.createElement('style');
_shakeKf.textContent = `@keyframes shake { 0%{transform:translateX(0)} 20%{transform:translateX(-5px)} 40%{transform:translateX(5px)} 60%{transform:translateX(-4px)} 80%{transform:translateX(4px)} 100%{transform:translateX(0)} }`;
document.head.appendChild(_shakeKf);
</script>