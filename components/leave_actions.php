<?php
/**
 * leave_actions.php
 * ─────────────────────────────────────────────────────────────
 * Handles all leave request operations.
 * Accessible by all authenticated users.
 *
 * Actions:
 *   submit_leave   — any user submits a request
 *   cancel_leave   — employee cancels their own pending request
 *   review_leave   — HR Manager / Admin approves or rejects
 *
 * Supports both AJAX (JSON) and form POST (redirect).
 */
session_start();

// ── Auth guard ────────────────────────────────────────────────
if (empty($_SESSION['user_id']) || empty($_SESSION['is_active']) || empty($_SESSION['user_email']) || empty($_SESSION['department']) || empty($_SESSION['role'])) {
    respond(false, 'Unauthorised.', [], 401);
}

include '../utils/db.php';   // $conn (MySQLi)

$userId   = (int)$_SESSION['user_id'];
$userRole = $_SESSION['role']       ?? '';
$userName = $_SESSION['name']       ?? 'User';
$userDept = $_SESSION['department'] ?? '';

$canManage = in_array($userRole, ['Admin', 'HR Manager']);

// ── Detect AJAX ───────────────────────────────────────────────
$isAjax = (
    !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
);

// ── Parse input ───────────────────────────────────────────────
if ($isAjax && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
} else {
    $input = $_POST;
}

$action = trim($input['action'] ?? '');

// ── CSRF ──────────────────────────────────────────────────────
$sessionToken = $_SESSION['csrf_token'] ?? '';
$inputToken   = $input['csrf_token']   ?? '';

if (empty($sessionToken) || !hash_equals($sessionToken, $inputToken)) {
    respond(false, 'Invalid security token. Please refresh and try again.', [], 403);
}

// ══════════════════════════════════════════════════════════════
// ROUTE
// ══════════════════════════════════════════════════════════════
switch ($action) {

    // ══════════════════════════════════════════════════════════
    // SUBMIT LEAVE REQUEST
    // ══════════════════════════════════════════════════════════
    case 'submit_leave':
        $leaveType = trim($input['leave_type'] ?? '');
        $startDate = trim($input['start_date'] ?? '');
        $endDate   = trim($input['end_date']   ?? '');
        $reason    = trim($input['reason']     ?? '');

        // ── Validate ──────────────────────────────────────────
        $validTypes = ['Annual','Sick','Maternity','Paternity','Unpaid','Emergency','Study'];
        if (!in_array($leaveType, $validTypes))   respond(false, 'Please select a valid leave type.');
        if (!$startDate || !$endDate)              respond(false, 'Start and end dates are required.');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) ||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate))   respond(false, 'Invalid date format.');
        if ($endDate < $startDate)                 respond(false, 'End date cannot be before start date.');
        if ($startDate < date('Y-m-d'))            respond(false, 'Start date cannot be in the past.');

        // ── Check for overlapping approved/pending requests ───
        $ovlStmt = $conn->prepare(
            "SELECT id FROM leave_requests
             WHERE user_id = ?
               AND status IN ('Pending','Approved')
               AND start_date <= ?
               AND end_date   >= ?
             LIMIT 1"
        );
        $ovlStmt->bind_param("iss", $userId, $endDate, $startDate);
        $ovlStmt->execute();
        if ($ovlStmt->get_result()->fetch_row()) {
            respond(false, 'You already have an overlapping pending or approved leave request for these dates.');
        }

        // ── Calculate working days ────────────────────────────
        $totalDays = 0;
        $cur       = strtotime($startDate);
        $endTs     = strtotime($endDate);
        while ($cur <= $endTs) {
            $dow = (int)date('N', $cur);   // 1=Mon … 7=Sun
            if ($dow < 6) $totalDays++;    // skip Saturday(6) and Sunday(7)
            $cur += 86400;
        }
        if ($totalDays === 0) respond(false, 'Your selected dates fall entirely on weekends. Please choose working days.');

        // ── Handle optional document upload ───────────────────
        $docPath = null;
        if (!empty($_FILES['document']['name'])) {
            $file     = $_FILES['document'];
            $maxSize  = 5 * 1024 * 1024; // 5 MB
            $allowed  = ['application/pdf', 'image/jpeg', 'image/png'];
            $allowExt = ['pdf','jpg','jpeg','png'];
            $ext      = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            if ($file['size'] > $maxSize)                   respond(false, 'File too large. Maximum 5MB.');
            if (!in_array($ext, $allowExt))                 respond(false, 'Invalid file type. Allowed: PDF, JPG, PNG.');
            if (!in_array($file['type'], $allowed))         respond(false, 'Invalid file type detected.');
            if ($file['error'] !== UPLOAD_ERR_OK)           respond(false, 'File upload error. Please try again.');

            $uploadDir = '../uploads/leave_docs/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

            $safeFile = $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $destPath = $uploadDir . $safeFile;

            if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                respond(false, 'Failed to save uploaded file.');
            }
            $docPath = 'uploads/leave_docs/' . $safeFile;
        }

        // ── Insert leave request ──────────────────────────────
        $stmt = $conn->prepare(
            "INSERT INTO leave_requests
               (user_id, leave_type, start_date, end_date, total_days, reason, status)
             VALUES (?, ?, ?, ?, ?, ?, 'Pending')"
        );
        $stmt->bind_param("isssii", $userId, $leaveType, $startDate, $endDate, $totalDays, $reason);

        if (!$stmt->execute()) respond(false, 'Failed to submit leave request. Please try again.');

        $leaveId = $conn->insert_id;

        // ── Store document path if uploaded ───────────────────
        if ($docPath) {
            // Add to task_documents or a dedicated leave_documents table if it exists
            $docStmt = $conn->prepare(
                "INSERT INTO task_documents (task_id, uploaded_by, file_name, file_path, description)
                 VALUES (?, ?, ?, ?, 'Leave supporting document')
                 ON DUPLICATE KEY UPDATE file_path=VALUES(file_path)"
            );
            // Using task_id=0 as a placeholder; adjust if you have a leave_documents table
            $zero = 0;
            $fname = basename($docPath);
            $docStmt->bind_param("iiss", $zero, $userId, $fname, $docPath);
            $docStmt->execute();
        }

        // ── Notify HR Managers ────────────────────────────────
        $notifMsg = "$userName submitted a $leaveType leave request for $totalDays working day(s).";
        $notifStmt = $conn->prepare(
            "INSERT INTO notifications (user_id, title, body, type, ref_id, ref_type)
             SELECT id, 'New Leave Request', ?, 'hr', ?, 'leave'
             FROM users
             WHERE role IN ('Admin','HR Manager') AND is_active = 1"
        );
        $notifStmt->bind_param("si", $notifMsg, $leaveId);
        $notifStmt->execute();

        // ── Audit log ─────────────────────────────────────────
        auditLog($conn, $userId, 'submit_leave', 'leave', $leaveId,
            "$leaveType leave: $startDate to $endDate ($totalDays days)");

        respond(true, 'Leave request submitted successfully.', [
            'leave_id'   => $leaveId,
            'total_days' => $totalDays,
        ]);

    // ══════════════════════════════════════════════════════════
    // CANCEL LEAVE (employee cancels their own pending request)
    // ══════════════════════════════════════════════════════════
    case 'cancel_leave':
        $leaveId = (int)($input['id'] ?? 0);
        if (!$leaveId) respond(false, 'Invalid leave request ID.');

        // Verify ownership and that it's still pending
        $chkStmt = $conn->prepare(
            "SELECT id, leave_type, start_date, status
             FROM leave_requests
             WHERE id = ? AND user_id = ? LIMIT 1"
        );
        $chkStmt->bind_param("ii", $leaveId, $userId);
        $chkStmt->execute();
        $leave = $chkStmt->get_result()->fetch_assoc();

        if (!$leave)                         respond(false, 'Leave request not found.');
        if ($leave['status'] !== 'Pending')  respond(false, 'Only pending requests can be cancelled.');
        if ($leave['start_date'] < date('Y-m-d')) respond(false, 'Cannot cancel a leave that has already started.');

        $updStmt = $conn->prepare(
            "UPDATE leave_requests SET status='Cancelled' WHERE id=?"
        );
        $updStmt->bind_param("i", $leaveId);
        if (!$updStmt->execute()) respond(false, 'Failed to cancel request.');

        auditLog($conn, $userId, 'cancel_leave', 'leave', $leaveId,
            "{$leave['leave_type']} leave cancelled by $userName");

        respond(true, 'Leave request cancelled.');

    // ══════════════════════════════════════════════════════════
    // REVIEW LEAVE — approve or reject (HR Manager / Admin only)
    // ══════════════════════════════════════════════════════════
    case 'review_leave':
        if (!$canManage) respond(false, 'You do not have permission to review leave requests.', [], 403);

        $leaveId = (int)($input['id']     ?? 0);
        $status  = trim($input['status'] ?? '');
        $comment = trim($input['comment'] ?? '');

        if (!$leaveId)                              respond(false, 'Invalid leave request ID.');
        if (!in_array($status, ['Approved','Rejected'])) respond(false, 'Invalid status. Must be Approved or Rejected.');

        // Fetch leave details for notification
        $fetchStmt = $conn->prepare(
            "SELECT lr.user_id, lr.leave_type, lr.total_days, lr.start_date,
                    u.name AS emp_name
             FROM leave_requests lr
             JOIN users u ON u.id = lr.user_id
             WHERE lr.id = ? LIMIT 1"
        );
        $fetchStmt->bind_param("i", $leaveId);
        $fetchStmt->execute();
        $leaveRow = $fetchStmt->get_result()->fetch_assoc();

        if (!$leaveRow)                       respond(false, 'Leave request not found.');
        if ($leaveRow['user_id'] == $userId)  respond(false, 'You cannot review your own leave request.');

        $updStmt = $conn->prepare(
            "UPDATE leave_requests
             SET status=?, reviewed_by=?, reviewed_at=NOW(), review_comment=?
             WHERE id=? AND status='Pending'"
        );
        $updStmt->bind_param("siis", $status, $userId, $comment, $leaveId);
        $updStmt->execute();

        if ($updStmt->affected_rows === 0) {
            respond(false, 'Leave request was already reviewed or not found.');
        }

        // ── Add calendar event for approved leave ─────────────
        if ($status === 'Approved') {
            $calTableCheck = $conn->query("SHOW TABLES LIKE 'calendar_events'");
            if ($calTableCheck && $calTableCheck->num_rows > 0) {
                $calTitle  = "{$leaveRow['emp_name']} — {$leaveRow['leave_type']} Leave";
                $startDt   = $leaveRow['start_date'] . ' 00:00:00';
                $endDt     = date('Y-m-d', strtotime($leaveRow['start_date'] . " + {$leaveRow['total_days']} days - 1 day")) . ' 23:59:59';
                $calStmt   = $conn->prepare(
                    "INSERT INTO calendar_events
                       (title, event_type, scope, department, created_by,
                        start_datetime, end_datetime, all_day, color, ref_id, ref_type)
                     SELECT ?, 'Leave', 'Department', u.department, ?, ?, ?, 1, '#10b981', ?, 'leave'
                     FROM users u WHERE u.id = ?"
                );
                $calStmt->bind_param("sissii", $calTitle, $userId, $startDt, $endDt, $leaveId, $leaveRow['user_id']);
                $calStmt->execute();
            }
        }

        // ── Notify employee ───────────────────────────────────
        $notifTitle = "Leave Request " . ($status === 'Approved' ? 'Approved ✓' : 'Rejected');
        $notifBody  = "Your {$leaveRow['leave_type']} leave request has been {$status} by $userName.";
        if ($comment) $notifBody .= " Reason: $comment";

        $notifStmt = $conn->prepare(
            "INSERT INTO notifications (user_id, title, body, type, ref_id, ref_type)
             VALUES (?, ?, ?, 'hr', ?, 'leave')"
        );
        $notifType = $status === 'Approved' ? 'success' : 'warning';
        $notifStmt->bind_param("issi", $leaveRow['user_id'], $notifTitle, $notifBody, $leaveId);
        $notifStmt->execute();

        auditLog($conn, $userId, 'review_leave', 'leave', $leaveId,
            "$status by $userName for {$leaveRow['emp_name']}" . ($comment ? " — \"$comment\"" : ''));

        respond(true, "Leave request {$status}.");

    default:
        respond(false, 'Unknown action.', [], 400);
}

// ══════════════════════════════════════════════════════════════
// HELPERS
// ══════════════════════════════════════════════════════════════

function respond(bool $ok, string $msg, array $extra=[], int $code=200): never {
    global $isAjax;
    if ($code !== 200) http_response_code($code);

    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(
            ['success'=>$ok, 'message'=>$msg, 'error'=>$ok?'':$msg],
            $extra
        ));
        exit;
    }

    if ($ok)  $_SESSION['flash_success'] = $msg;
    else      $_SESSION['flash_error']   = $msg;
    header('Location: LeaveModule.php');
    exit;
}

function auditLog($conn, int $actorId, string $action, string $module, ?int $refId, string $details): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        $s = $conn->prepare(
            "INSERT INTO audit_log (user_id, action, module, ref_id, details, ip_address)
             VALUES (?,?,?,?,?,?)"
        );
        $s->bind_param("isisss", $actorId, $action, $module, $refId, $details, $ip);
        $s->execute();
    } catch (Throwable $e) {
        error_log("audit_log: " . $e->getMessage());
    }
}