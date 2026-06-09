<?php
/**
 * admin_actions.php
 * ─────────────────────────────────────────────────────────────
 * Handles all AdminPanel form POSTs and AJAX requests.
 * Admin-only — any non-Admin call is rejected with 403.
 *
 * Actions:
 *   add_user, edit_user, toggle_user, reset_pin, change_role
 *   grant_permission, revoke_permission, reset_all_permissions
 *   add_department, broadcast, save_settings
 *   clear_audit_log
 */
session_start();

// ── Strict Admin-only guard ───────────────────────────────────
if (
    empty($_SESSION['user_id'])        ||
    empty($_SESSION['is_active'])  ||
    ($_SESSION['role'] ?? '') !== 'Admin'
) {
    respond(false, 'Admin access required.', [], 403);
}

include '../utils/db.php';   // $conn (MySQLi)

$adminId   = (int)$_SESSION['user_id'];
$adminName = $_SESSION['name'] ?? 'Admin';

// ── Detect AJAX vs plain form POST ────────────────────────────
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
    audit('csrf_fail', 'security', null, "Blocked action: $action");
    respond(false, 'Invalid security token. Please refresh the page.', [], 403);
}

// ── Valid roles list ──────────────────────────────────────────
$VALID_ROLES = [
    'Admin',
    'HR Manager','HR Employee',
    'IT Manager','IT Employee',
    'Sales Manager','Sales Employee',
    'Finance Manager','Finance Employee',
    'Operations Manager','Operations Employee',
];

// ══════════════════════════════════════════════════════════════
// ROUTE
// ══════════════════════════════════════════════════════════════
switch ($action) {

    // ══════════════════════════════════════════════════════════
    // ADD USER — generates OTP stored in users.password
    // ══════════════════════════════════════════════════════════
    case 'add_user':
        $firstName  = trim($input['first_name'] ?? '');
        $lastName   = trim($input['last_name']  ?? '');
        $email      = strtolower(trim($input['email']       ?? ''));
        $department = trim($input['department'] ?? '');
        $role       = trim($input['role']       ?? '');

        // Validate
        if (!$firstName || !$lastName)          respond(false, 'First and last name are required.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respond(false, 'Invalid email address.');
        if (!$department)                        respond(false, 'Department is required.');
        global $VALID_ROLES;
        if (!in_array($role, $VALID_ROLES, true)) respond(false, 'Invalid role selected.');

        // Duplicate check
        $ck = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $ck->bind_param("s", $email);
        $ck->execute();
        if ($ck->get_result()->fetch_row()) respond(false, 'An account with this email already exists.');

        // Generate OTP → stored as password
        $otp       = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHashed = password_hash($otp, PASSWORD_BCRYPT, ['cost' => 12]);
        $fullName  = "$firstName $lastName";

        $stmt = $conn->prepare(
            "INSERT INTO users (name, email, password, role, department, must_change_password, is_active, status)
             VALUES (?, ?, ?, ?, ?, 1, 1, 'Offline')"
        );
        $stmt->bind_param("sssss", $fullName, $email, $otpHashed, $role, $department);
        if (!$stmt->execute()) respond(false, 'Failed to create user account. ' . $conn->error);

        $newId = $conn->insert_id;

        // Auto-create default onboarding checklist (non-fatal if table not yet migrated)
        try {
            $defaultItems = json_encode([
                ['label' => 'Sign employment contract',  'done' => false],
                ['label' => 'Complete HR induction',     'done' => false],
                ['label' => 'Set up work email access',  'done' => false],
                ['label' => 'IT equipment issued',       'done' => false],
                ['label' => 'System access configured',  'done' => false],
                ['label' => 'Meet the team',             'done' => false],
            ]);
            $ob = $conn->prepare(
                "INSERT INTO onboarding_checklists (user_id, created_by, checklist_items) VALUES (?,?,?)"
            );
            if ($ob) {
                $ob->bind_param("iis", $newId, $adminId, $defaultItems);
                $ob->execute();
            }
        } catch (\Throwable $e) {
            error_log("Onboarding checklist insert failed: " . $e->getMessage());
        }

        audit('add_user', 'admin', $newId, "Created $fullName ($email) as $role in $department");

        // ── Send welcome email with OTP ─────────────────────────────
        $emailSent = false;
        $emailError = '';
        try {
            require_once __DIR__ . '/../components/EmailConfigure/src/PHPMailer.php';
            require_once __DIR__ . '/../components/EmailConfigure/src/SMTP.php';
            require_once __DIR__ . '/../components/EmailConfigure/src/Exception.php';

            $loginUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                      . '://' . $_SERVER['HTTP_HOST']
                      . rtrim(dirname(dirname($_SERVER['PHP_SELF'])), '/') . '/index.html';

            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = getenv('MAIL_HOST')     ?: 'smtp.gmail.com';
            $mail->SMTPAuth   = true;
            $mail->Username   = getenv('MAIL_USERNAME') ?: '';
            $mail->Password   = getenv('MAIL_PASSWORD') ?: '';
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = (int)(getenv('MAIL_PORT') ?: 587);

            $mail->setFrom(getenv('MAIL_USERNAME'), getenv('MAIL_FROM_NAME') ?: 'Corporate TMS');
            $mail->addAddress($email, $fullName);
            $mail->isHTML(true);
            $mail->Subject = 'Your Corporate TMS Account is Ready';
            $mail->Body    = "
            <div style='font-family:sans-serif;max-width:520px;margin:auto;padding:0;background:#f4f4f8;'>
              <div style='background:#0f172a;padding:28px 32px;border-radius:12px 12px 0 0;'>
                <h1 style='color:#fff;font-size:1.3rem;font-weight:700;margin:0;'>Welcome to Enterprise One</h1>
                <p style='color:rgba(255,255,255,.6);font-size:.85rem;margin:6px 0 0;'>Corporate Task Management System</p>
              </div>
              <div style='background:#ffffff;padding:32px;border-radius:0 0 12px 12px;'>
                <p style='color:#1a1a2e;font-size:.95rem;margin:0 0 16px;'>Hi <strong>" . htmlspecialchars($fullName) . "</strong>,</p>
                <p style='color:#5a5a72;font-size:.875rem;line-height:1.6;margin:0 0 24px;'>
                  Your account has been created by the system administrator.
                  Use the one-time password below to sign in for the first time.
                  You will be prompted to set a new password immediately after logging in.
                </p>

                <div style='background:#f0f0fa;border:1.5px dashed #6264A7;border-radius:10px;padding:20px 24px;text-align:center;margin-bottom:24px;'>
                  <p style='color:#6264A7;font-size:.75rem;font-weight:700;letter-spacing:.1em;text-transform:uppercase;margin:0 0 8px;'>One-Time Password</p>
                  <p style='color:#0f172a;font-size:2.4rem;font-weight:800;letter-spacing:10px;margin:0;font-family:monospace;'>" . htmlspecialchars($otp) . "</p>
                  <p style='color:#9898b0;font-size:.72rem;margin:8px 0 0;'>This password must be changed on first login</p>
                </div>

                <table style='width:100%;background:#f8f9fc;border-radius:8px;border-collapse:collapse;margin-bottom:24px;'>
                  <tr><td style='padding:10px 16px;font-size:.78rem;color:#9898b0;font-weight:600;text-transform:uppercase;letter-spacing:.06em;width:40%;'>Department</td><td style='padding:10px 16px;font-size:.85rem;color:#1a1a2e;font-weight:600;'>" . htmlspecialchars($department) . "</td></tr>
                  <tr style='border-top:1px solid #e2e2ee;'><td style='padding:10px 16px;font-size:.78rem;color:#9898b0;font-weight:600;text-transform:uppercase;letter-spacing:.06em;'>Role</td><td style='padding:10px 16px;font-size:.85rem;color:#1a1a2e;font-weight:600;'>" . htmlspecialchars($role) . "</td></tr>
                  <tr style='border-top:1px solid #e2e2ee;'><td style='padding:10px 16px;font-size:.78rem;color:#9898b0;font-weight:600;text-transform:uppercase;letter-spacing:.06em;'>Email</td><td style='padding:10px 16px;font-size:.85rem;color:#1a1a2e;font-weight:600;'>" . htmlspecialchars($email) . "</td></tr>
                </table>

                <div style='text-align:center;margin-bottom:24px;'>
                  <a href='" . htmlspecialchars($loginUrl) . "'
                     style='display:inline-block;background:#0f172a;color:#fff;text-decoration:none;
                            padding:12px 28px;border-radius:8px;font-size:.875rem;font-weight:600;
                            letter-spacing:.02em;'>
                    Sign In to Your Account &rarr;
                  </a>
                </div>

                <p style='color:#9898b0;font-size:.75rem;text-align:center;line-height:1.6;margin:0;'>
                  Having trouble? Contact your IT administrator.<br>
                  Please do not share your OTP with anyone.
                </p>
              </div>
            </div>";
            $mail->AltBody = "Welcome to Corporate TMS, $fullName!\n\nYour one-time password is: $otp\nDepartment: $department\nRole: $role\n\nLogin at: $loginUrl\n\nYou will be asked to change your password on first login.";

            $mail->send();
            $emailSent = true;
        } catch (\Throwable $e) {
            $emailError = $e->getMessage();
            error_log("Welcome email failed for $email: $emailError");
        }

        // Auto-add new user to all public channels
        try {
            $pubChannels = $conn->query("SELECT id FROM channels WHERE channel_type='Public' AND is_archived=0");
            if ($pubChannels) {
                while ($pc = $pubChannels->fetch_assoc()) {
                    $conn->query("INSERT IGNORE INTO channel_members (channel_id, user_id) VALUES ({$pc['id']}, $newId)");
                }
            }
        } catch (\Throwable $e) { error_log("Channel add failed: ".$e->getMessage()); }

        respond(true, 'User created.' . ($emailSent ? ' Welcome email sent.' : ' (Email delivery failed — check SMTP settings.)'), [
            'otp'        => $otp,
            'user_id'    => $newId,
            'name'       => $fullName,
            'email_sent' => $emailSent,
        ]);

    // ══════════════════════════════════════════════════════════
    // EDIT USER — update name, email, role, department
    // ══════════════════════════════════════════════════════════
    case 'edit_user':
        $targetId   = (int)($input['user_id']    ?? 0);
        $name       = trim($input['name']        ?? '');
        $email      = strtolower(trim($input['email']      ?? ''));
        $role       = trim($input['role']        ?? '');
        $department = trim($input['department']  ?? '');

        if (!$targetId)                           respond(false, 'Invalid user ID.');
        if (!$name)                               respond(false, 'Name is required.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respond(false, 'Invalid email.');
        global $VALID_ROLES;
        if (!in_array($role, $VALID_ROLES, true)) respond(false, 'Invalid role.');

        // Check email not taken by another user
        $ck = $conn->prepare("SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
        $ck->bind_param("si", $email, $targetId);
        $ck->execute();
        if ($ck->get_result()->fetch_row()) respond(false, 'Email already used by another account.');

        $stmt = $conn->prepare(
            "UPDATE users SET name=?, email=?, role=?, department=? WHERE id=?"
        );
        $stmt->bind_param("ssssi", $name, $email, $role, $department, $targetId);
        if (!$stmt->execute()) respond(false, 'Update failed.');

        audit('edit_user', 'admin', $targetId, "Updated to $name / $role / $department by $adminName");
        respond(true, 'User updated successfully.');

    // ══════════════════════════════════════════════════════════
    // TOGGLE USER — activate or deactivate
    // ══════════════════════════════════════════════════════════
    case 'toggle_user':
        $targetId = (int)($input['user_id'] ?? 0);
        $activate = !empty($input['activate']);

        if (!$targetId)            respond(false, 'Invalid user ID.');
        if ($targetId === $adminId) respond(false, 'You cannot deactivate your own account.');

        // Protect other Admins from being deactivated
        if (!$activate) {
            $rc = $conn->prepare("SELECT role FROM users WHERE id=? LIMIT 1");
            $rc->bind_param("i", $targetId);
            $rc->execute();
            $row = $rc->get_result()->fetch_assoc();
            if ($row && $row['role'] === 'Admin') {
                respond(false, 'Cannot deactivate another Admin account.');
            }
        }

        if ($activate) {
            // Reactivate — restore the account
            $stmt = $conn->prepare("UPDATE users SET is_active=1, status='Offline' WHERE id=?");
            $stmt->bind_param("i", $targetId);
            if (!$stmt->execute()) respond(false, 'Reactivation failed.');

            audit('reactivate_user', 'admin', $targetId, "Account reactivated by $adminName");
            respond(true, 'Account reactivated.');
        } else {
            // Deactivate = permanently DELETE the user and all their data
            // Remove from channel_members first (FK safety)
            $conn->query("DELETE FROM channel_members WHERE user_id=$targetId");
            $conn->query("DELETE FROM user_permissions WHERE user_id=$targetId");
            $conn->query("DELETE FROM user_status WHERE user_id=$targetId");
            $conn->query("DELETE FROM notifications WHERE user_id=$targetId");
            $conn->query("DELETE FROM onboarding_checklists WHERE user_id=$targetId");
            $conn->query("DELETE FROM message_reactions WHERE user_id=$targetId");
            // Soft-delete their messages so conversations stay intact
            $conn->query("UPDATE chats_messages SET is_deleted=1, message='[User account deleted]' WHERE sender_id=$targetId");

            // Delete the user record
            $stmt = $conn->prepare("DELETE FROM users WHERE id=? AND role != 'Admin'");
            $stmt->bind_param("i", $targetId);
            if (!$stmt->execute()) respond(false, 'Deletion failed. ' . $conn->error);

            audit('delete_user', 'admin', null, "User ID $targetId permanently deleted by $adminName");
            respond(true, 'User permanently deleted.');
        }

    // ══════════════════════════════════════════════════════════
    // RESET PIN — new OTP stored in users.password
    // ══════════════════════════════════════════════════════════
    case 'reset_pin':
        $targetId = (int)($input['user_id'] ?? 0);
        if (!$targetId) respond(false, 'Invalid user ID.');

        // Verify user exists
        $ck = $conn->prepare("SELECT name FROM users WHERE id=? AND is_active=1 LIMIT 1");
        $ck->bind_param("i", $targetId);
        $ck->execute();
        $row = $ck->get_result()->fetch_assoc();
        if (!$row) respond(false, 'User not found or inactive.');

        $otp       = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHashed = password_hash($otp, PASSWORD_BCRYPT, ['cost' => 12]);

        $stmt = $conn->prepare("UPDATE users SET password=?, must_change_password=1 WHERE id=?");
        $stmt->bind_param("si", $otpHashed, $targetId);
        if (!$stmt->execute()) respond(false, 'PIN reset failed.');

        audit('reset_pin', 'admin', $targetId, "PIN reset for {$row['name']} by $adminName");
        respond(true, 'PIN reset.', ['otp' => $otp]);

    // ══════════════════════════════════════════════════════════
    // CHANGE ROLE
    // ══════════════════════════════════════════════════════════
    case 'change_role':
        $targetId = (int)($input['user_id'] ?? 0);
        $role     = trim($input['role']     ?? '');

        if (!$targetId)                            respond(false, 'Invalid user ID.');
        if ($targetId === $adminId)                respond(false, 'You cannot change your own role here.');
        global $VALID_ROLES;
        if (!in_array($role, $VALID_ROLES, true))  respond(false, 'Invalid role.');

        $stmt = $conn->prepare("UPDATE users SET role=? WHERE id=?");
        $stmt->bind_param("si", $role, $targetId);
        if (!$stmt->execute()) respond(false, 'Role change failed.');

        audit('change_role', 'admin', $targetId, "Role changed to $role by $adminName");
        respond(true, 'Role updated.');

    // ══════════════════════════════════════════════════════════
    // GRANT PERMISSION
    // ══════════════════════════════════════════════════════════
    case 'grant_permission':
        $targetId   = (int)($input['user_id'] ?? $input['user_id_sel'] ?? 0);
        $module     = trim($input['module']   ?? '');
        $canView    = !empty($input['can_view'])    ? 1 : 0;
        $canCreate  = !empty($input['can_create'])  ? 1 : 0;
        $canEdit    = !empty($input['can_edit'])    ? 1 : 0;
        $canDelete  = !empty($input['can_delete'])  ? 1 : 0;
        $canApprove = !empty($input['can_approve']) ? 1 : 0;

        if (!$targetId || !$module) respond(false, 'User and module are required.');

        $stmt = $conn->prepare(
            "INSERT INTO user_permissions (user_id, module, can_view, can_create, can_edit, can_delete, can_approve, granted_by)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               can_view=VALUES(can_view), can_create=VALUES(can_create),
               can_edit=VALUES(can_edit), can_delete=VALUES(can_delete),
               can_approve=VALUES(can_approve), granted_by=VALUES(granted_by), granted_at=NOW()"
        );
        $stmt->bind_param("isiiiiii", $module, $canView, $canCreate, $canEdit, $canDelete, $canApprove, $adminId, $targetId);

        // fix bind – rewrite cleanly
        $stmt = $conn->prepare(
            "INSERT INTO user_permissions
               (user_id, module, can_view, can_create, can_edit, can_delete, can_approve, granted_by)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               can_view=VALUES(can_view), can_create=VALUES(can_create),
               can_edit=VALUES(can_edit),   can_delete=VALUES(can_delete),
               can_approve=VALUES(can_approve), granted_by=VALUES(granted_by), granted_at=NOW()"
        );
        $stmt->bind_param("isiiiiii", $targetId, $module, $canView, $canCreate, $canEdit, $canDelete, $canApprove, $adminId);
        if (!$stmt->execute()) respond(false, 'Failed to save permission. ' . $conn->error);

        audit('grant_permission', 'admin', $targetId, "Module '$module' granted by $adminName");
        respond(true, 'Permission granted.');

    // ══════════════════════════════════════════════════════════
    // REVOKE PERMISSION
    // ══════════════════════════════════════════════════════════
    case 'revoke_permission':
        $targetId = (int)($input['user_id'] ?? 0);
        $module   = trim($input['module']   ?? '');
        if (!$targetId || !$module) respond(false, 'Invalid request.');

        $stmt = $conn->prepare("DELETE FROM user_permissions WHERE user_id=? AND module=?");
        $stmt->bind_param("is", $targetId, $module);
        if (!$stmt->execute()) respond(false, 'Revoke failed.');

        audit('revoke_permission', 'admin', $targetId, "Module '$module' revoked by $adminName");
        respond(true, 'Permission revoked.');

    // ══════════════════════════════════════════════════════════
    // RESET ALL PERMISSIONS
    // ══════════════════════════════════════════════════════════
    case 'reset_all_permissions':
        if (!$conn->query("TRUNCATE TABLE user_permissions")) respond(false, 'Failed.');
        audit('reset_all_permissions', 'admin', null, "All permissions cleared by $adminName");
        respond(true, 'All custom permissions removed.');

    // ══════════════════════════════════════════════════════════
    // ADD DEPARTMENT
    // ══════════════════════════════════════════════════════════
    case 'add_department':
        $name = trim($input['name'] ?? '');
        $desc = trim($input['description'] ?? '');
        if (!$name) respond(false, 'Department name is required.');

        // Stored in a departments table if it exists, else just acknowledge
        $tableCheck = $conn->query("SHOW TABLES LIKE 'departments'");
        if ($tableCheck && $tableCheck->num_rows > 0) {
            $stmt = $conn->prepare("INSERT IGNORE INTO departments (name, description, created_by) VALUES (?,?,?)");
            $stmt->bind_param("ssi", $name, $desc, $adminId);
            if (!$stmt->execute()) respond(false, 'Failed to add department.');
        }
        // Whether or not the table exists, log and respond
        audit('add_department', 'admin', null, "Department '$name' added by $adminName");
        respond(true, "Department '$name' added.");

    // ══════════════════════════════════════════════════════════
    // BROADCAST — send notification to all (or target dept)
    // ══════════════════════════════════════════════════════════
    case 'broadcast':
        $title   = trim($input['title']   ?? '');
        $message = trim($input['message'] ?? '');
        $target  = trim($input['target']  ?? 'all');

        if (!$title || !$message) respond(false, 'Title and message are required.');

        // Build user query based on target
        if ($target === 'all') {
            $userIds = $conn->query("SELECT id FROM users WHERE is_active=1 AND id != $adminId")
                           ->fetch_all(MYSQLI_ASSOC);
        } elseif (str_starts_with($target, 'dept_')) {
            $dept    = $conn->real_escape_string(substr($target, 5));
            $userIds = $conn->query("SELECT id FROM users WHERE is_active=1 AND department='$dept' AND id != $adminId")
                           ->fetch_all(MYSQLI_ASSOC);
        } else {
            $userIds = [];
        }

        if (empty($userIds)) respond(false, 'No users found for the selected target.');

        $ins  = $conn->prepare(
            "INSERT INTO notifications (user_id, title, body, type) VALUES (?,?,?,'system')"
        );
        $count = 0;
        foreach ($userIds as $u) {
            $ins->bind_param("iss", $u['id'], $title, $message);
            if ($ins->execute()) $count++;
        }

        audit('broadcast', 'admin', null, "Sent to $count users: \"$title\" by $adminName");
        respond(true, "Broadcast sent to $count users.");

    // ══════════════════════════════════════════════════════════
    // SAVE SETTINGS
    // ══════════════════════════════════════════════════════════
    case 'save_settings':
        $keys = [
            'company_name', 'support_email', 'timezone', 'date_format',
            'tfa_enabled', 'force_pw_change', 'self_register',
            'max_login_attempts', 'lockout_minutes',
            'notif_leave', 'notif_task', 'notif_meeting', 'notif_system',
        ];

        // Ensure table exists
        $conn->query(
            "CREATE TABLE IF NOT EXISTS system_settings (
                setting_key   VARCHAR(80) PRIMARY KEY,
                setting_value TEXT,
                updated_by    INT DEFAULT NULL,
                updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )"
        );

        $stmt = $conn->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, updated_by)
             VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=NOW()"
        );

        foreach ($keys as $key) {
            // Checkboxes: absent = 0, present = 1
            $val = in_array($key, ['tfa_enabled','force_pw_change','self_register','notif_leave','notif_task','notif_meeting','notif_system'])
                ? (isset($input[$key]) ? '1' : '0')
                : ($input[$key] ?? '');
            $val = trim($val);
            $stmt->bind_param("ssi", $key, $val, $adminId);
            $stmt->execute();
        }

        audit('system_setting', 'admin', null, "Settings saved by $adminName");
        // For form POST redirect
        $_SESSION['flash_success'] = 'System settings saved.';
        if ($isAjax) {
            respond(true, 'Settings saved.');
        } else {
            header('Location: AdminPanel.php');
            exit;
        }

    // ══════════════════════════════════════════════════════════
    // CLEAR AUDIT LOG
    // ══════════════════════════════════════════════════════════
    case 'clear_audit_log':
        if (!$conn->query("TRUNCATE TABLE audit_log")) respond(false, 'Failed to clear log.');
        // Re-log the clear itself (ironic but useful)
        audit('clear_audit_log', 'admin', null, "Audit log cleared by $adminName");
        respond(true, 'Audit log cleared.');

    default:
        respond(false, 'Unknown action.', [], 400);
}

// ══════════════════════════════════════════════════════════════
// HELPERS
// ══════════════════════════════════════════════════════════════

/**
 * Unified response — JSON for AJAX, redirect for form POST
 */
function respond(bool $ok, string $msg, array $extra = [], int $code = 200): never {
    global $isAjax;
    if ($code !== 200) http_response_code($code);

    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(['success' => $ok, 'message' => $msg], $extra));
        exit;
    }

    // Plain form POST
    if ($ok)  $_SESSION['flash_success'] = $msg;
    else      $_SESSION['flash_error']   = $msg;
    header('Location: AdminPanel.php');
    exit;
}

/**
 * Write to audit_log — non-fatal
 */
function audit(string $action, string $module, ?int $refId, string $details): void {
    global $conn, $adminId;
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        $s = $conn->prepare(
            "INSERT INTO audit_log (user_id, action, module, ref_id, details, ip_address)
             VALUES (?,?,?,?,?,?)"
        );
        $s->bind_param("isisss", $adminId, $action, $module, $refId, $details, $ip);
        $s->execute();
    } catch (Throwable $e) {
        error_log("audit_log write failed: " . $e->getMessage());
    }
}