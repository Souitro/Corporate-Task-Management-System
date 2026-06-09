<?php
// login.php — Handles form submission from index.html
// Pure logic: no HTML output. Redirects back to index.html on error.

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require 'components/EmailConfigure/src/PHPMailer.php';
require 'components/EmailConfigure/src/SMTP.php';
require 'components/EmailConfigure/src/Exception.php';

session_start();
include 'utils/db.php'; // loads .env + MySQLi connection

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.html');
    exit;
}

$email      = trim($_POST['email']      ?? '');
$department = trim($_POST['department'] ?? '');
$password   =      $_POST['password']   ?? '';

// Basic validation
if (!$email || !$department || !$password) {
    header('Location: index.html?error=' . urlencode('All fields are required.'));
    exit;
}

$email      = mysqli_real_escape_string($conn, $email);
$department = mysqli_real_escape_string($conn, $department);

// Fetch user
$stmt = $conn->prepare("SELECT * FROM users WHERE email = ? AND department = ? LIMIT 1");
$stmt->bind_param("ss", $email, $department);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    header('Location: index.html?error=' . urlencode('User not found in that department.'));
    exit;
}

$user = $result->fetch_assoc();

if (!password_verify($password, $user['password'])) {
    header('Location: index.html?error=' . urlencode('Invalid password.'));
    exit;
}

// Set session data (shared by all flows below)
$_SESSION['user_id']    = $user['id'];
$_SESSION['user_email'] = $user['email'];
$_SESSION['department'] = $user['department'];
$_SESSION['role']       = $user['role'];
$_SESSION['is_active']  = $user['is_active'];
$_SESSION['avatar']     = $user['avatar'];
$_SESSION['name']       = $user['name'];

// Force password change flow
if ($user['must_change_password'] == 1) {
    header('Location: change_password.php');
    exit;
}

// Generate 2FA code
$code   = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
$hashed = password_hash($code, PASSWORD_DEFAULT);
$expiry = date("Y-m-d H:i:s", strtotime("+30 minutes"));

$update = $conn->prepare("UPDATE users SET auth_code = ?, auth_expiry = ? WHERE id = ?");
$update->bind_param("ssi", $hashed, $expiry, $user['id']);
$update->execute();

// If SMTP is not configured, skip email and show the code in the session message (dev mode)
$smtpConfigured = !empty(getenv('MAIL_USERNAME')) && !empty(getenv('MAIL_PASSWORD'));

if (!$smtpConfigured) {
    // Development fallback: no SMTP set up — store code in session so admin can retrieve it
    $_SESSION['auth_message'] = "⚠️ SMTP not configured. Your 2FA code is: <strong>$code</strong> (remove this in production)";
    header('Location: Auth.php');
    exit;
}

// Send 2FA code via email
$mail = new PHPMailer(true);
try {
    $mail->isSMTP();
    $mail->Host       = getenv('MAIL_HOST');
    $mail->SMTPAuth   = true;
    $mail->Username   = getenv('MAIL_USERNAME');
    $mail->Password   = getenv('MAIL_PASSWORD');
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = (int) getenv('MAIL_PORT');
    $mail->Timeout    = 10; // don't hang forever

    $mail->setFrom(getenv('MAIL_USERNAME'), getenv('MAIL_FROM_NAME') ?: 'Corporate TMS');
    $mail->addAddress($user['email']);
    $mail->isHTML(true);
    $mail->Subject = 'Your Authentication Code';
    $mail->Body    = "
        <div style='font-family:sans-serif;max-width:480px;margin:auto;padding:2rem;'>
            <h2 style='color:#0f172a;'>Authentication Code</h2>
            <p>Here is your 6-digit verification code:</p>
            <div style='font-size:2.5rem;font-weight:700;letter-spacing:8px;color:#0f172a;
                        background:#f1f5f9;padding:1rem 1.5rem;border-radius:8px;
                        display:inline-block;margin:1rem 0;'>$code</div>
            <p style='color:#64748b;'>This code expires in <strong>30 minutes</strong>.<br>
               Do not share it with anyone.</p>
        </div>
    ";

    $mail->send();
    $_SESSION['auth_message'] = "✅ Authentication code sent to <strong>" . htmlspecialchars($user['email']) . "</strong>.";
    header('Location: Auth.php');
    exit;

} catch (Exception $e) {
    // Email failed — still go to Auth.php and tell the user to check spam or contact IT
    // DO NOT bounce back to index — the code is already saved in DB, user can still enter it
    error_log("2FA email failed for user {$user['id']}: " . $e->getMessage());
    $_SESSION['auth_message'] = "⚠️ Could not send email to <strong>" . htmlspecialchars($user['email']) . "</strong>. "
                              . "Please contact IT support to retrieve your code.";
    header('Location: Auth.php');
    exit;
}
