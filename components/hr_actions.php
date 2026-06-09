<?php
/**
 * hr_actions.php
 * ─────────────────────────────────────────────────────────────
 * Handles all HR module form POSTs and AJAX requests.
 *
 * ADD EMPLOYEE FLOW:
 *  1. Generates cryptographically secure 6-digit OTP
 *  2. Hashes OTP with password_hash() → stored in users.password
 *  3. Sets must_change_password = 1 so employee must reset on first login
 *  4. Returns plain OTP to HR manager (AJAX) to share with employee
 *
 * All actions validate CSRF token.
 * AJAX requests return JSON. Form POSTs redirect back with flash message.
 *
 * Exact users columns used:
 *   id | name | email | password | role | department | avatar
 *   status | auth_code | auth_expiry | must_change_password | is_active
 */
session_start();

// ── Auth guard ────────────────────────────────────────────────
if (empty($_SESSION['user_id']) || empty($_SESSION['is_active'])) {
    jsonError('Unauthorised.', 401);
}

include '../utils/db.php';  // provides $conn (MySQLi)

$actorId   = (int)$_SESSION['user_id'];
$actorRole = $_SESSION['role'] ?? '';
$actorName = $_SESSION['name'] ?? 'Unknown';

// ── Detect AJAX vs plain form POST ────────────────────────────
$isAjax = (
    !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
);

// ── Parse input (JSON body for AJAX, $_POST for forms) ────────
if ($isAjax && strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
    $raw   = file_get_contents('php://input');
    $input = json_decode($raw, true) ?? [];
} else {
    $input = $_POST;
}

$action = trim($input['action'] ?? '');

// ── CSRF validation ───────────────────────────────────────────
$sessionToken = $_SESSION['csrf_token'] ?? '';
$inputToken   = $input['csrf_token']   ?? '';

if (empty($sessionToken) || !hash_equals($sessionToken, $inputToken)) {
    logAction('csrf_fail', 'security', null, "Action: $action");
    respond(false, 'Invalid security token. Please refresh and try again.', [], 403);
}

// ── Permission helpers ────────────────────────────────────────
function canManage(): bool {
    global $actorRole;
    return in_array($actorRole, ['Admin', 'HR Manager']);
}

function requireManage(): void {
    if (!canManage()) respond(false, 'You do not have permission to perform this action.', [], 403);
}

function requireAuth(): void {
    global $actorId;
    if (!$actorId) respond(false, 'Unauthorised.', [], 401);
}

// ── Route ─────────────────────────────────────────────────────
switch ($action) {

    // ══════════════════════════════════════════════════════════
    // ADD EMPLOYEE
    // Generates OTP → stores hashed in users.password
    // ══════════════════════════════════════════════════════════
    case 'add_employee':
        requireManage();

        $firstName  = trim($input['first_name'] ?? '');
        $lastName   = trim($input['last_name']  ?? '');
        $email      = strtolower(trim($input['email']       ?? ''));
        $department = trim($input['department'] ?? '');
        $role       = trim($input['role']       ?? '');

        // ── Validate required fields ──────────────────────────
        if (!$firstName || !$lastName || !$email || !$department || !$role) {
            respond(false, 'All fields are required (name, email, department, role).');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            respond(false, 'Please enter a valid email address.');
        }

        // ── Validate role is a known system role ──────────────
        $validRoles = [
            'Admin',
            'HR Manager', 'HR Employee',
            'IT Manager', 'IT Employee',
            'Sales Manager', 'Sales Employee',
            'Finance Manager', 'Finance Employee',
            'Operations Manager', 'Operations Employee',
        ];
        if (!in_array($role, $validRoles, true)) {
            respond(false, 'Invalid role selected.');
        }

        // ── Check for duplicate email ─────────────────────────
        $checkStmt = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $checkStmt->bind_param("s", $email);
        $checkStmt->execute();
        if ($checkStmt->get_result()->fetch_row()) {
            respond(false, 'An account with this email address already exists.');
        }

        // ── Generate cryptographically secure 6-digit OTP ────
        //    Stored in users.password (hashed)
        //    must_change_password = 1 → change_password.php enforced on login
        $otp       = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHashed = password_hash($otp, PASSWORD_BCRYPT, ['cost' => 12]);
        $fullName  = $firstName . ' ' . $lastName;

        // ── Insert new user ───────────────────────────────────
        $insertStmt = $conn->prepare(
            "INSERT INTO users
               (name, email, password, role, department,
                must_change_password, is_active, status)
             VALUES
               (?, ?, ?, ?, ?,
                1, 1, 'Offline')"
        );
        $insertStmt->bind_param(
            "sssss",
            $fullName,
            $email,
            $otpHashed,
            $role,
            $department
        );

        if (!$insertStmt->execute()) {
            error_log("HR add_employee DB error: " . $conn->error);
            respond(false, 'Failed to create employee account. Please try again.');
        }

        $newUserId = $conn->insert_id;

        // ── Create default onboarding checklist ───────────────
        $defaultItems = json_encode([
            ['label' => 'Sign employment contract',  'done' => false],
            ['label' => 'Complete HR induction',     'done' => false],
            ['label' => 'Set up work email',         'done' => false],
            ['label' => 'IT equipment issued',       'done' => false],
            ['label' => 'Access systems configured', 'done' => false],
            ['label' => 'Meet the team',             'done' => false],
        ]);
        $obStmt = $conn->prepare(
            "INSERT INTO onboarding_checklists (user_id, created_by, checklist_items)
             VALUES (?, ?, ?)"
        );
        $obStmt->bind_param("iis", $newUserId, $actorId, $defaultItems);
        $obStmt->execute(); // non-critical — don't fail if this fails

        // ── Audit log ─────────────────────────────────────────
        logAction('add_employee', 'hr', $newUserId, "Added $fullName ($email) as $role in $department");

        // ── Notify all HR Managers / Admins ───────────────────
        $notifMsg  = "$fullName was added to $department by $actorName.";
        $notifStmt = $conn->prepare(
            "INSERT INTO notifications (user_id, title, body, type, ref_id, ref_type)
             SELECT id, 'New Employee Added', ?, 'hr', ?, 'user'
             FROM users
             WHERE role IN ('Admin','HR Manager') AND is_active = 1 AND id != ?"
        );
        $notifStmt->bind_param("sii", $notifMsg, $newUserId, $actorId);
        $notifStmt->execute();

        // ── Return OTP to HR manager (never logged or stored plain) ──
        respond(true, 'Employee account created successfully.', [
            'otp'     => $otp,
            'user_id' => $newUserId,
            'name'    => $fullName,
        ]);

    // ══════════════════════════════════════════════════════════
    // RESET OTP
    // Generates a fresh OTP, updates users.password, forces re-login
    // ══════════════════════════════════════════════════════════
    case 'reset_otp':
        requireManage();

        $targetId = (int)($input['id'] ?? 0);
        if (!$targetId) respond(false, 'Invalid employee ID.');

        // ── Verify employee exists and is active ──────────────
        $chkStmt = $conn->prepare(
            "SELECT id, name FROM users WHERE id = ? AND is_active = 1 LIMIT 1"
        );
        $chkStmt->bind_param("i", $targetId);
        $chkStmt->execute();
        $target = $chkStmt->get_result()->fetch_assoc();
        if (!$target) respond(false, 'Employee not found or is inactive.');

        // ── Generate new OTP ──────────────────────────────────
        $newOtp       = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $newOtpHashed = password_hash($newOtp, PASSWORD_BCRYPT, ['cost' => 12]);

        $updStmt = $conn->prepare(
            "UPDATE users
             SET password = ?, must_change_password = 1
             WHERE id = ?"
        );
        $updStmt->bind_param("si", $newOtpHashed, $targetId);

        if (!$updStmt->execute()) {
            respond(false, 'Failed to reset PIN. Please try again.');
        }

        logAction('reset_otp', 'hr', $targetId, "PIN reset for {$target['name']} by $actorName");

        respond(true, 'PIN reset successfully.', ['otp' => $newOtp]);

    // ══════════════════════════════════════════════════════════
    // DEACTIVATE EMPLOYEE
    // Sets is_active = 0 — blocks all future logins
    // ══════════════════════════════════════════════════════════
    case 'deactivate_employee':
        requireManage();

        $targetId = (int)($input['id'] ?? 0);
        if (!$targetId)             respond(false, 'Invalid employee ID.');
        if ($targetId === $actorId) respond(false, 'You cannot deactivate your own account.');

        // ── Prevent deactivating another Admin (unless actor is Admin) ──
        if (!in_array($actorRole, ['Admin'])) {
            $roleChk = $conn->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
            $roleChk->bind_param("i", $targetId);
            $roleChk->execute();
            $row = $roleChk->get_result()->fetch_assoc();
            if ($row && $row['role'] === 'Admin') {
                respond(false, 'Only an Admin can deactivate another Admin account.');
            }
        }

        $stmt = $conn->prepare("UPDATE users SET is_active = 0 WHERE id = ?");
        $stmt->bind_param("i", $targetId);

        if (!$stmt->execute()) respond(false, 'Failed to deactivate employee.');

        logAction('deactivate_employee', 'hr', $targetId, "Deactivated by $actorName");
        respond(true, 'Employee account deactivated.');

    // ══════════════════════════════════════════════════════════
    // SUBMIT LEAVE REQUEST
    // ══════════════════════════════════════════════════════════
    case 'submit_leave':
        requireAuth();

        $leaveType = trim($input['leave_type'] ?? '');
        $startDate = trim($input['start_date'] ?? '');
        $endDate   = trim($input['end_date']   ?? '');
        $reason    = trim($input['reason']      ?? '');

        $validTypes = ['Annual','Sick','Maternity','Paternity','Unpaid','Emergency','Study'];
        if (!in_array($leaveType, $validTypes)) respond(false, 'Invalid leave type.');
        if (!$startDate || !$endDate)           respond(false, 'Start and end dates are required.');
        if ($endDate < $startDate)              respond(false, 'End date cannot be before start date.');
        if ($startDate < date('Y-m-d'))         respond(false, 'Start date cannot be in the past.');

        $totalDays = (int)floor((strtotime($endDate) - strtotime($startDate)) / 86400) + 1;

        $stmt = $conn->prepare(
            "INSERT INTO leave_requests
               (user_id, leave_type, start_date, end_date, total_days, reason, status)
             VALUES (?, ?, ?, ?, ?, ?, 'Pending')"
        );
        $stmt->bind_param("isssii", $actorId, $leaveType, $startDate, $endDate, $totalDays, $reason);

        if (!$stmt->execute()) respond(false, 'Failed to submit leave request. Please try again.');

        $leaveId = $conn->insert_id;

        // Notify HR managers
        $nm = "{$_SESSION['name']} submitted a $leaveType leave request for $totalDays day(s).";
        $ns = $conn->prepare(
            "INSERT INTO notifications (user_id, title, body, type, ref_id, ref_type)
             SELECT id, 'New Leave Request', ?, 'hr', ?, 'leave'
             FROM users WHERE role IN ('Admin','HR Manager') AND is_active = 1"
        );
        $ns->bind_param("si", $nm, $leaveId);
        $ns->execute();

        logAction('submit_leave', 'hr', $leaveId, "$leaveType leave, $startDate to $endDate");
        respond(true, 'Leave request submitted successfully.');

    // ══════════════════════════════════════════════════════════
    // UPDATE LEAVE (approve / reject)
    // ══════════════════════════════════════════════════════════
    case 'update_leave':
        requireManage();

        $leaveId = (int)($input['id']     ?? 0);
        $status  = trim($input['status'] ?? '');

        if (!$leaveId) respond(false, 'Invalid leave request ID.');
        if (!in_array($status, ['Approved', 'Rejected'])) respond(false, 'Invalid status.');

        // Fetch leave to notify owner
        $fetchStmt = $conn->prepare(
            "SELECT lr.user_id, lr.leave_type, u.name AS emp_name
             FROM leave_requests lr
             JOIN users u ON u.id = lr.user_id
             WHERE lr.id = ? LIMIT 1"
        );
        $fetchStmt->bind_param("i", $leaveId);
        $fetchStmt->execute();
        $leaveRow = $fetchStmt->get_result()->fetch_assoc();

        if (!$leaveRow) respond(false, 'Leave request not found.');

        $stmt = $conn->prepare(
            "UPDATE leave_requests
             SET status = ?, reviewed_by = ?, reviewed_at = NOW()
             WHERE id = ?"
        );
        $stmt->bind_param("sii", $status, $actorId, $leaveId);

        if (!$stmt->execute()) respond(false, 'Failed to update leave request.');

        // Notify employee
        $nb  = "Your {$leaveRow['leave_type']} leave request has been {$status}.";
        $nns = $conn->prepare(
            "INSERT INTO notifications (user_id, title, body, type, ref_id, ref_type)
             VALUES (?, 'Leave Request Updated', ?, 'hr', ?, 'leave')"
        );
        $nns->bind_param("isi", $leaveRow['user_id'], $nb, $leaveId);
        $nns->execute();

        logAction('update_leave', 'hr', $leaveId, "$status by $actorName");
        respond(true, "Leave request {$status}.");

    // ══════════════════════════════════════════════════════════
    // ADD ANNOUNCEMENT
    // ══════════════════════════════════════════════════════════
    case 'add_announcement':
        requireManage();

        $title     = trim($input['title']      ?? '');
        $content   = trim($input['content']    ?? '');
        $scope     = trim($input['scope']      ?? 'Company');
        $isPinned  = !empty($input['is_pinned']) ? 1 : 0;
        $expiresAt = !empty($input['expires_at']) ? $input['expires_at'] : null;

        if (!$title)   respond(false, 'Title is required.');
        if (!$content) respond(false, 'Message content is required.');
        if (!in_array($scope, ['Company', 'Department'])) $scope = 'Company';

        $stmt = $conn->prepare(
            "INSERT INTO announcements
               (title, content, created_by, scope, is_pinned, expires_at)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param("ssisss", $title, $content, $actorId, $scope, $isPinned, $expiresAt);

        if (!$stmt->execute()) respond(false, 'Failed to post announcement.');

        logAction('add_announcement', 'hr', $conn->insert_id, "\"$title\" by $actorName");
        respond(true, 'Announcement posted successfully.');

    // ══════════════════════════════════════════════════════════
    // DELETE ANNOUNCEMENT
    // ══════════════════════════════════════════════════════════
    case 'delete_announcement':
        requireManage();

        $annId = (int)($input['id'] ?? 0);
        if (!$annId) respond(false, 'Invalid announcement ID.');

        $stmt = $conn->prepare("DELETE FROM announcements WHERE id = ?");
        $stmt->bind_param("i", $annId);

        if (!$stmt->execute()) respond(false, 'Failed to delete announcement.');

        logAction('delete_announcement', 'hr', $annId, "Deleted by $actorName");
        respond(true, 'Announcement deleted.');

    // ══════════════════════════════════════════════════════════
    // ADD PERFORMANCE REVIEW
    // ══════════════════════════════════════════════════════════
    case 'add_review':
        requireManage();

        // Accept employee_id from hidden field or select
        $empId  = (int)($input['employee_id'] ?? $input['employee_id_sel'] ?? 0);
        $score  = max(1, min(10, (int)($input['score'] ?? 5)));
        $comments     = trim($input['comments']      ?? '');
        $reviewPeriod = trim($input['review_period'] ?? date('Y-m'));

        if (!$empId) respond(false, 'Please select an employee.');

        // Verify employee exists
        $ec = $conn->prepare("SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1");
        $ec->bind_param("i", $empId);
        $ec->execute();
        if (!$ec->get_result()->fetch_row()) respond(false, 'Employee not found.');

        $stmt = $conn->prepare(
            "INSERT INTO performance_reviews
               (user_id, reviewer_id, score, comments, review_date, review_period, status)
             VALUES (?, ?, ?, ?, CURDATE(), ?, 'Completed')"
        );
        $stmt->bind_param("iiiss", $empId, $actorId, $score, $comments, $reviewPeriod);

        if (!$stmt->execute()) respond(false, 'Failed to save review.');

        // Notify employee
        $nb  = "You received a performance review for $reviewPeriod. Score: $score/10.";
        $nns = $conn->prepare(
            "INSERT INTO notifications (user_id, title, body, type, ref_id, ref_type)
             VALUES (?, 'Performance Review', ?, 'hr', ?, 'review')"
        );
        $rid = $conn->insert_id;
        $nns->bind_param("isi", $empId, $nb, $rid);
        $nns->execute();

        logAction('add_review', 'hr', $empId, "Score $score/10 by $actorName");
        respond(true, 'Performance review saved.');

    // ══════════════════════════════════════════════════════════
    // ADD ONBOARDING CHECKLIST
    // ══════════════════════════════════════════════════════════
    case 'add_onboarding':
        requireManage();

        $empId = (int)($input['employee_id'] ?? $input['employee_id_sel'] ?? 0);
        $notes = trim($input['notes'] ?? '');
        $rawItems = $input['items'] ?? [];

        if (!$empId) respond(false, 'Please select an employee.');

        // Sanitise and structure items
        $items = [];
        if (is_array($rawItems)) {
            foreach ($rawItems as $label) {
                $label = trim($label);
                if ($label !== '') {
                    $items[] = ['label' => $label, 'done' => false];
                }
            }
        }
        if (empty($items)) {
            respond(false, 'Please add at least one checklist item.');
        }

        $itemsJson = json_encode($items, JSON_UNESCAPED_UNICODE);

        $stmt = $conn->prepare(
            "INSERT INTO onboarding_checklists (user_id, created_by, checklist_items, notes)
             VALUES (?, ?, ?, ?)"
        );
        $stmt->bind_param("iiss", $empId, $actorId, $itemsJson, $notes);

        if (!$stmt->execute()) respond(false, 'Failed to create checklist.');

        logAction('add_onboarding', 'hr', $empId, count($items) . " items by $actorName");
        respond(true, 'Onboarding checklist created.');

    // ══════════════════════════════════════════════════════════
    // ADD PAYROLL RECORD
    // ══════════════════════════════════════════════════════════
    case 'add_payroll':
        requireManage();

        $empId     = (int)($input['employee_id'] ?? 0);
        $payPeriod = trim($input['pay_period']   ?? '');
        $grossPay  = (float)($input['gross_pay']  ?? 0);
        $deductions = (float)($input['deductions'] ?? 0);
        $notes     = trim($input['notes'] ?? '');

        if (!$empId)      respond(false, 'Please select an employee.');
        if (!$payPeriod)  respond(false, 'Pay period is required.');
        if ($grossPay < 0) respond(false, 'Gross pay cannot be negative.');
        if ($deductions < 0) respond(false, 'Deductions cannot be negative.');
        if ($deductions > $grossPay) respond(false, 'Deductions cannot exceed gross pay.');

        // Check for duplicate
        $dupChk = $conn->prepare(
            "SELECT id FROM payroll WHERE user_id = ? AND pay_period = ? LIMIT 1"
        );
        $dupChk->bind_param("is", $empId, $payPeriod);
        $dupChk->execute();
        if ($dupChk->get_result()->fetch_row()) {
            respond(false, 'A payroll record already exists for this employee and pay period.');
        }

        $stmt = $conn->prepare(
            "INSERT INTO payroll
               (user_id, pay_period, gross_pay, deductions, payment_status, created_by, notes)
             VALUES (?, ?, ?, ?, 'Pending', ?, ?)"
        );
        $stmt->bind_param("isddis", $empId, $payPeriod, $grossPay, $deductions, $actorId, $notes);

        if (!$stmt->execute()) respond(false, 'Failed to save payroll record.');

        logAction('add_payroll', 'hr', $conn->insert_id, "Period $payPeriod by $actorName");
        respond(true, 'Payroll record saved.');

    // ══════════════════════════════════════════════════════════
    // GRANT MODULE PERMISSION (Admin only)
    // ══════════════════════════════════════════════════════════
    case 'grant_permission':
        if ($actorRole !== 'Admin') respond(false, 'Only Admins can grant permissions.', [], 403);

        $targetId  = (int)($input['user_id'] ?? 0);
        $module    = trim($input['module']   ?? '');
        $canView   = !empty($input['can_view'])   ? 1 : 0;
        $canCreate = !empty($input['can_create']) ? 1 : 0;
        $canEdit   = !empty($input['can_edit'])   ? 1 : 0;
        $canDelete = !empty($input['can_delete']) ? 1 : 0;
        $canApprove = !empty($input['can_approve']) ? 1 : 0;

        if (!$targetId || !$module) respond(false, 'User and module are required.');

        $stmt = $conn->prepare(
            "INSERT INTO user_permissions
               (user_id, module, can_view, can_create, can_edit, can_delete, can_approve, granted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               can_view=VALUES(can_view), can_create=VALUES(can_create),
               can_edit=VALUES(can_edit), can_delete=VALUES(can_delete),
               can_approve=VALUES(can_approve), granted_by=VALUES(granted_by),
               granted_at=NOW()"
        );
        $stmt->bind_param(
            "isiiiiii",
            $targetId, $module,
            $canView, $canCreate, $canEdit, $canDelete, $canApprove,
            $actorId
        );

        if (!$stmt->execute()) respond(false, 'Failed to update permission.');

        logAction('grant_permission', 'admin', $targetId, "Module '$module' by $actorName");
        respond(true, 'Permission updated.');

    default:
        respond(false, 'Unknown action.', [], 400);
}

// ══════════════════════════════════════════════════════════════
// HELPER FUNCTIONS
// ══════════════════════════════════════════════════════════════

/**
 * Unified response — JSON for AJAX, redirect for form POST
 */
function respond(bool $success, string $message, array $extra = [], int $httpCode = 200): void {
    global $isAjax;

    if ($isAjax) {
        if ($httpCode !== 200) http_response_code($httpCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(
            ['success' => $success, 'message' => $message],
            $extra
        ));
        exit;
    }

    // Plain form POST → redirect with flash
    if ($success) {
        $_SESSION['flash_success'] = $message;
    } else {
        $_SESSION['flash_error'] = $message;
    }
    header('Location: HR-Module.php');
    exit;
}

function jsonError(string $msg, int $code = 400): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
}

/**
 * Write to audit_log table (non-fatal — log to error_log if table missing)
 */
function logAction(string $action, string $module, ?int $refId, string $details): void {
    global $conn, $actorId;
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        $stmt = $conn->prepare(
            "INSERT INTO audit_log (user_id, action, module, ref_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param("isisss", $actorId, $action, $module, $refId, $details, $ip);
        $stmt->execute();
    } catch (Throwable $e) {
        error_log("audit_log write failed: " . $e->getMessage());
    }
}