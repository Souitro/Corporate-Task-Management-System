<?php
session_start();
include 'utils/db.php';

if (!isset($_SESSION['user_id']) || !isset($_SESSION['user_email'])) {
    header("Location: index.html");
    exit;
}

$error = "";
$success = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $newPassword     = $_POST['new_password'];
    $confirmPassword = $_POST['confirm_password'];

    if ($newPassword !== $confirmPassword) {
        $error = "Passwords do not match.";
    } elseif (strlen($newPassword) < 8) {
        $error = "Password must be at least 8 characters.";
    } else {
        $hashed = password_hash($newPassword, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("UPDATE users SET password=?, must_change_password=0 WHERE id=?");
        $stmt->bind_param("si", $hashed, $_SESSION['user_id']);
        if ($stmt->execute()) {
            // Clean session then redirect immediately to login
            session_unset();
            session_destroy();
            // Pass success message via URL so static index.html can show it
            header("Location: index.html?message=" . urlencode("Password changed successfully. Please log in with your new password."));
            exit;
        } else {
            $error = "Error updating password.";
        }
    }
}
?>



<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Souitro - Corporate TMS</title>
    <meta name="description" content="Secure login for the Enterprise Unified Platform">
    <meta name="keywords" content="enterprise, login, secure, platform">
    <link rel="stylesheet" href="styles.css">
    <link rel="icon" type="image/png" href="components/img/icon.png">



    <!-- TailwindCSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Lucide Icons -->
    <link href="https://resource.trickle.so/vendor_lib/unpkg/lucide-static@0.516.0/font/lucide.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">

    <style type="text/tailwindcss">
    @layer theme {
        :root {
            --primary: #0f172a;
            --accent: #3b82f6;
        }
    }
    @layer components {
        .input-field {
            @apply w-full px-4 py-3 rounded-lg border border-gray-300 focus:ring-2 focus:ring-[var(--accent)] focus:border-transparent outline-none transition-all;
        }
        .btn-primary {
            @apply w-full bg-[var(--primary)] text-white font-semibold py-3 rounded-lg hover:bg-opacity-90 transition-all transform active:scale-95;
        }
    }
    </style>
</head>
<body class="bg-gray-50">
    <div id="root">
        <div class="min-h-screen flex w-full">

            <!-- Left Side -->
            <div class="hidden lg:flex w-1/2 flex-col">
            
            <!-- Top Container - Background Image (larger height) -->
            <div class="flex-[2] bg-cover bg-center relative"
                style="background-image: url('components/img/icon.png?auto=format&fit=crop&q=80&w=1920');">
            </div>

            <!-- Bottom Container - Primary Color (smaller height) -->
            <div class="flex-[1] bg-[var(--primary)] flex items-center justify-center text-white">
                <div class="absolute inset-0 bg-opacity-40 flex flex-col justify-end p-12 text-white">
                <h1 class="text-4xl font-bold mb-4">Enterprise One</h1>
                <p class="text-lg opacity-90">
                    Unified workspace for modern teams. Manage tasks, <br>
                    meetings, and communications in one secure place.
                </p>
                </div>
            </div>
            </div>
            

            <!-- Right Side - Form -->
            <div class="w-full lg:w-1/2 flex items-center justify-center p-8 bg-white">
                <div class="w-full max-w-md space-y-8">
                <div class="text-center lg:text-left">
                    <div class="inline-flex items-center justify-center w-16 h-16 rounded-lg bg-[var(--primary)] mb-6 overflow-hidden">
                        <!-- Logo Image -->
                        <img src="components/img/icon.png?auto=format&fit=crop&q=80&w=1920" 
                            alt="Company Logo" 
                            class="w-full h-full object-cover" />
                    </div>
                    <h2 class="text-3xl font-bold text-gray-900">Welcome new user</h2>
                    <p class="mt-2 text-gray-600">Please enter new password to update your account.</p>
                </div>

                <?php if (!empty($error)): ?>
                    <div class="bg-red-100 text-red-700 p-3 rounded mb-4">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($success)): ?>
                    <div class="bg-green-100 text-green-700 p-3 rounded mb-4">
                        <?= htmlspecialchars($success) ?>
                    </div>
                <?php endif; ?>

                <form class="mt-8 space-y-6" method="POST">
                    <div class="space-y-4">
                    <div>
                        <label for="new_password" class="block text-sm font-medium text-gray-700 mb-1">New Password</label>
                        <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                            <div class="icon-lock text-gray-400 text-lg"></div>
                        </div>
                        <input id="new_password" type="password" name="new_password" required class="input-field pl-10"
                                placeholder="••••••••" value="" required>
                        </div>
                    </div>
                    <div>
                        <label for="confirm_password" class="block text-sm font-medium text-gray-700 mb-1">Confirm Password</label>
                        <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                            <div class="icon-lock text-gray-400 text-lg"></div>
                        </div>
                        <input id="confirm_password" type="password" name="confirm_password" required class="input-field pl-10"
                                placeholder="••••••••" value="" required>
                        </div>
                    </div>
                    </div>

                    <div>
                    <button type="submit" name="changePassword" class="btn btn-primary flex justify-center items-center">
                        Change Password
                    </button>
                    </div>
                </form>
                </div>
            </div>
        </div>
    </div>
</body>
</html>