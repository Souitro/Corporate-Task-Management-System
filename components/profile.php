<?php
session_start();
include '../utils/db.php';

if (empty($_SESSION['user_id'])) {
    header('Location: ../index.html');
    exit;
}

$userId   = (int)$_SESSION['user_id'];
$success  = '';
$error    = '';

// Fetch latest user data from DB
$stmt = $conn->prepare("SELECT name, email, role, department, avatar, status FROM users WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
if (!$user) { header('Location: ../index.html'); exit; }

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $name  = trim($_POST['name']  ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));

        if (!$name)                                        $error = 'Name is required.';
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $error = 'Invalid email address.';
        else {
            // Check email not taken by another user
            $ck = $conn->prepare("SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
            $ck->bind_param("si", $email, $userId);
            $ck->execute();
            if ($ck->get_result()->fetch_row()) {
                $error = 'That email is already in use by another account.';
            } else {
                $upd = $conn->prepare("UPDATE users SET name = ?, email = ? WHERE id = ?");
                $upd->bind_param("ssi", $name, $email, $userId);
                if ($upd->execute()) {
                    $_SESSION['name']       = $name;
                    $_SESSION['user_email'] = $email;
                    $user['name']  = $name;
                    $user['email'] = $email;
                    $success = 'Profile updated successfully.';
                } else {
                    $error = 'Failed to update profile.';
                }
            }
        }
    }

    if ($action === 'change_password') {
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password']     ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if (!$current || !$new || !$confirm) {
            $error = 'All password fields are required.';
        } elseif ($new !== $confirm) {
            $error = 'New passwords do not match.';
        } elseif (strlen($new) < 8) {
            $error = 'New password must be at least 8 characters.';
        } else {
            $pw = $conn->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
            $pw->bind_param("i", $userId);
            $pw->execute();
            $row = $pw->get_result()->fetch_assoc();
            if (!$row || !password_verify($current, $row['password'])) {
                $error = 'Current password is incorrect.';
            } else {
                $hash = password_hash($new, PASSWORD_DEFAULT);
                $upd  = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                $upd->bind_param("si", $hash, $userId);
                $upd->execute() ? $success = 'Password changed successfully.' : $error = 'Failed to change password.';
            }
        }
    }
}

$title = 'My Profile';

function pfInitials(string $n): string {
    $w = array_filter(explode(' ', trim($n)));
    return strtoupper(implode('', array_map(fn($x) => mb_substr($x,0,1), array_slice($w,0,2))));
}
function pfAvatarBg(string $n): string {
    $c = ['#3b82f6','#8b5cf6','#10b981','#f59e0b','#ef4444','#06b6d4','#6366f1','#ec4899'];
    return $c[abs(crc32($n)) % count($c)];
}
$initials = pfInitials($user['name']);
$avatarBg = pfAvatarBg($user['name']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>My Profile — Enterprise TMS</title>
<link rel="icon" type="image/png" href="../components/img/icon.png">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,sans-serif;background:#f4f4f8;color:#1a1a2e;min-height:100vh;}
.page{display:flex;min-height:100vh;}
.main{flex:1;padding:32px 28px;transition:margin-left .24s;}
@media(min-width:1024px){.main{margin-left:256px;}}
@media(max-width:1023px){.main{padding-top:72px;}}
.card{background:#fff;border-radius:14px;border:1px solid #e2e2ee;padding:28px;margin-bottom:20px;}
h1{font-size:1.3rem;font-weight:700;margin-bottom:4px;}
.sub{font-size:.85rem;color:#9898b0;margin-bottom:24px;}
.avatar-hero{width:72px;height:72px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:1.4rem;font-weight:700;color:#fff;flex-shrink:0;}
.hero-row{display:flex;align-items:center;gap:20px;margin-bottom:28px;}
.hero-name{font-size:1.1rem;font-weight:700;}
.hero-meta{font-size:.82rem;color:#9898b0;margin-top:3px;}
.badge{display:inline-block;font-size:.62rem;font-weight:700;letter-spacing:.05em;padding:3px 8px;border-radius:999px;background:#f0f0fa;color:#6264A7;text-transform:uppercase;margin-top:5px;}
.field-group{margin-bottom:18px;}
label{display:block;font-size:.8rem;font-weight:600;color:#5a5a72;margin-bottom:5px;}
input[type=text],input[type=email],input[type=password]{width:100%;padding:9px 12px;border:1.5px solid #e2e2ee;border-radius:9px;font-size:.875rem;font-family:inherit;outline:none;transition:border-color .15s,box-shadow .15s;background:#fafbfc;}
input:focus{border-color:#3b82f6;box-shadow:0 0 0 3px rgba(59,130,246,.1);background:#fff;}
.two-col{display:grid;grid-template-columns:1fr 1fr;gap:16px;}
@media(max-width:600px){.two-col{grid-template-columns:1fr;}}
.btn{display:inline-flex;align-items:center;gap:7px;padding:9px 20px;border-radius:9px;font-size:.85rem;font-weight:600;border:none;cursor:pointer;transition:all .14s;}
.btn-primary{background:#0f172a;color:#fff;}
.btn-primary:hover{background:#1e293b;box-shadow:0 4px 12px rgba(15,23,42,.2);}
.alert{padding:11px 14px;border-radius:9px;font-size:.83rem;margin-bottom:18px;display:flex;align-items:center;gap:8px;}
.alert-success{background:#f0faf4;color:#15803d;border:1px solid #a7d7bb;}
.alert-error{background:#fff0f0;color:#c0392b;border:1px solid #f5c6c6;}
.section-title{font-size:.9rem;font-weight:700;margin-bottom:16px;padding-bottom:10px;border-bottom:1px solid #f0f0f5;}
.info-row{display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f9f9fc;font-size:.85rem;}
.info-row:last-child{border:none;}
.info-label{color:#9898b0;font-weight:500;}
.info-value{font-weight:600;color:#1a1a2e;}
</style>
</head>
<body>
<div class="page">
<?php include 'sidebar_component.php'; ?>
<div class="main">
<?php include 'Header.php'; ?>

<div style="max-width:720px;margin:24px auto 0;">

<?php if ($success): ?>
<div class="alert alert-success"><i class="fa-solid fa-circle-check"></i><?= htmlspecialchars($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-error"><i class="fa-solid fa-circle-exclamation"></i><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<!-- Profile hero card -->
<div class="card">
    <div class="hero-row">
        <div class="avatar-hero" style="background:<?= $avatarBg ?>">
            <?php if (!empty($user['avatar']) && file_exists(__DIR__.'/'.$user['avatar'])): ?>
                <img src="<?= htmlspecialchars($user['avatar']) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">
            <?php else: ?>
                <?= htmlspecialchars($initials) ?>
            <?php endif; ?>
        </div>
        <div>
            <div class="hero-name"><?= htmlspecialchars($user['name']) ?></div>
            <div class="hero-meta"><?= htmlspecialchars($user['email']) ?></div>
            <span class="badge"><?= htmlspecialchars($user['role']) ?></span>
        </div>
    </div>

    <div class="section-title">Account Information</div>
    <div class="info-row"><span class="info-label">Department</span><span class="info-value"><?= htmlspecialchars($user['department']) ?></span></div>
    <div class="info-row"><span class="info-label">Role</span><span class="info-value"><?= htmlspecialchars($user['role']) ?></span></div>
    <div class="info-row"><span class="info-label">Status</span><span class="info-value"><?= htmlspecialchars($user['status'] ?? 'Offline') ?></span></div>
</div>

<!-- Edit profile -->
<div class="card">
    <div class="section-title">Edit Profile</div>
    <form method="POST">
        <input type="hidden" name="action" value="update_profile">
        <div class="two-col">
            <div class="field-group">
                <label for="name">Full name</label>
                <input id="name" type="text" name="name" value="<?= htmlspecialchars($user['name']) ?>" required>
            </div>
            <div class="field-group">
                <label for="email">Email address</label>
                <input id="email" type="email" name="email" value="<?= htmlspecialchars($user['email']) ?>" required>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">
            <i class="fa-solid fa-floppy-disk"></i> Save Changes
        </button>
    </form>
</div>

<!-- Change password -->
<div class="card">
    <div class="section-title">Change Password</div>
    <form method="POST">
        <input type="hidden" name="action" value="change_password">
        <div class="field-group">
            <label for="current_password">Current password</label>
            <input id="current_password" type="password" name="current_password" placeholder="••••••••">
        </div>
        <div class="two-col">
            <div class="field-group">
                <label for="new_password">New password</label>
                <input id="new_password" type="password" name="new_password" placeholder="Min. 8 characters">
            </div>
            <div class="field-group">
                <label for="confirm_password">Confirm new password</label>
                <input id="confirm_password" type="password" name="confirm_password" placeholder="Repeat password">
            </div>
        </div>
        <button type="submit" class="btn btn-primary">
            <i class="fa-solid fa-lock"></i> Update Password
        </button>
    </form>
</div>

</div><!-- /max-width -->
</div><!-- /main -->
</div><!-- /page -->
</body>
</html>
