<?php
session_start();
include 'utils/db.php'; // MySQLi connection

// Make sure user is logged in
// Only require the critical fields — avatar/name can be null for new users
if (
    empty($_SESSION["user_id"]) ||
    empty($_SESSION["user_email"]) ||
    empty($_SESSION["department"]) ||
    empty($_SESSION["role"])
) {
    header("Location: index.html");
    exit;
}

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $enteredCode = trim($_POST["auth_code"]); // match your form input name
    $userId      = $_SESSION["user_id"];

    // Fetch code + expiry from DB
    $stmt = $conn->prepare("SELECT auth_code, auth_expiry FROM users WHERE id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row    = $result->fetch_assoc();

    if ($row) {
        $dbCode   = $row["auth_code"];
        $dbExpiry = strtotime($row["auth_expiry"]);

        // ✅ Verify entered code against hash
        if (password_verify($enteredCode, $dbCode) && time() <= $dbExpiry) {
            // Clear code so it can't be reused
            $clear = $conn->prepare("UPDATE users SET auth_code = NULL, auth_expiry = NULL WHERE id = ?");
            $clear->bind_param("i", $userId);
            $clear->execute();

            // Redirect to dashboard
            header("Location: components/dashboard.php");
            exit;
        } else {
            $error = "Invalid or expired authentication code.";
        }
    } else {
        $error = "No authentication code found for this user.";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Souitro - Corporate TMS</title>
    <link rel="stylesheet" href="styles.css">
    <link rel="icon" type="image/png" href="components/img/icon.png">

    <!-- TailwindCSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Lucide Icons -->
    <link href="https://resource.trickle.so/vendor_lib/unpkg/lucide-static@0.516.0/font/lucide.css" rel="stylesheet">

    <style type="text/tailwindcss">
    @layer theme {
        :root {
            --primary: #0f172a;
            --accent: #3b82f6;
        }
    }
    @layer components {
        .input-field { @apply w-full px-4 py-3 rounded-lg border border-gray-300 focus:ring-2 focus:ring-[var(--accent)] focus:border-transparent outline-none transition-all; }
        .btn-primary { @apply w-full bg-[var(--primary)] text-white font-semibold py-3 rounded-lg hover:bg-opacity-90 transition-all transform active:scale-95; }
    }
    </style>
</head>
<body class="bg-gray-50">
    <div class="min-h-screen flex w-full">
        <!-- Left Side -->
        <div class="hidden lg:flex w-1/2 flex-col">
            <div class="flex-[2] bg-cover bg-center relative"
                 style="background-image: url('components/img/icon.png');"></div>
            <div class="flex-[1] bg-[var(--primary)] flex items-center justify-center text-white">
                <div class="absolute inset-0 bg-opacity-40 flex flex-col justify-end p-12 text-white">
                    <h1 class="text-4xl font-bold mb-4">Enterprise One</h1>
                    <p class="text-lg opacity-90">Unified workspace for modern teams.</p>
                </div>
            </div>
        </div>

        <!-- Right Side - Form -->
        <div class="w-full lg:w-1/2 flex items-center justify-center p-8 bg-white">
            <div class="w-full max-w-md space-y-8">
                <div class="text-center lg:text-left">
                    <div class="inline-flex items-center justify-center w-16 h-16 rounded-lg bg-[var(--primary)] mb-6 overflow-hidden">
                        <img src="components/img/background.png" alt="Company Logo" class="w-full h-full object-cover" />
                    </div>
                    <h2 class="text-3xl font-bold text-gray-900">Welcome back</h2>
                    <p class="mt-2 text-gray-600">Please authenticate your sign in.</p>
                </div>

                <?php if (!empty($_SESSION['auth_message'])): ?>
                <div class="bg-blue-50 border border-blue-200 text-blue-800 p-4 rounded-lg text-sm">
                    <?= $_SESSION['auth_message'] ?>
                </div>
                <?php unset($_SESSION['auth_message']); ?>
                <?php endif; ?>

                <?php if ($error): ?>
                <div class="bg-red-50 border border-red-200 text-red-700 p-4 rounded-lg text-sm">
                    <strong>Error:</strong> <?= htmlspecialchars($error) ?>
                </div>
                <?php endif; ?>

                <form class="mt-4 space-y-6" method="POST">
                    <div class="space-y-4">
                        <div>
                            <label for="Auth_code" class="block text-sm font-medium text-gray-700 mb-1">
                                6-digit Authentication Code
                            </label>
                            <input id="Auth_code"
                                   type="text"
                                   name="auth_code"
                                   required
                                   maxlength="6"
                                   pattern="[0-9]{6}"
                                   inputmode="numeric"
                                   autocomplete="one-time-code"
                                   class="input-field text-center text-2xl tracking-[.5em] font-mono"
                                   placeholder="000000"
                                   autofocus>
                        </div>
                    </div>

                    <div>
                        <button type="submit" class="btn-primary flex justify-center items-center">
                            Verify &amp; Sign In
                        </button>
                    </div>

                    <p class="text-center text-xs text-gray-400">
                        Didn't receive the code?
                        <a href="index.html" class="text-[#0f172a] font-medium hover:underline">Go back and try again</a>
                    </p>
                </form>
            </div>
        </div>
    </div>
</body>
</html>