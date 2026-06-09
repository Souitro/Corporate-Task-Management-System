<?php
// dashboard-app.php

session_start();
if (!isset($_SESSION["user_id"]) || !isset($_SESSION["user_email"])) {
    header("Location: ../index.html");
    exit;
}
$user_id = $_SESSION["user_id"];
?>

<div class="min-h-screen bg-gray-50 flex">

    <!-- Sidebar -->
    <?php include 'Sidebar.php'; ?>

    <!-- Main Content Area -->
    <main class="flex-1 ml-[var(--sidebar-w)] flex flex-col min-h-screen">
        <?php include 'Header.php'; ?>

        <div id="content" class="flex-1 overflow-y-auto bg-gray-50">
            <?php include 'Overview.php'; ?>
        </div>
    </main>

    <!-- Modals -->
    <?php include 'TaskModal.php'; ?>
    <?php include 'MeetingModal.php'; ?>
</div>

<script>
    // ErrorBoundary equivalent in JS
    window.onerror = function(message, source, lineno, colno, error) {
        document.body.innerHTML = `
            <div class="min-h-screen flex items-center justify-center bg-gray-50">
              <div class="text-center">
                <h1 class="text-2xl font-bold text-gray-900 mb-4">Something went wrong</h1>
                <p class="text-gray-600 mb-4">We're sorry, but something unexpected happened.</p>
                <button onclick="window.location.reload()" class="bg-gray-900 text-white px-4 py-2 rounded-lg">
                  Reload Page
                </button>
              </div>
            </div>
        `;
        return true;
    };

    // Current view management
    let currentView = 'overview';
    let refreshTrigger = 0;

    function renderContent(view) {
        currentView = view;
        let content = document.getElementById('content');
        switch(view) {
            case 'overview':
                content.innerHTML = `<?php include 'Overview.php'; ?>`;
                break;
            case 'tasks':
                content.innerHTML = `<?php include 'TasksModule.php'; ?>`;
                break;
            case 'calendar':
                content.innerHTML = `<?php include 'CalendarModule.php'; ?>`;
                break;
            case 'meetings':
                content.innerHTML = `<?php include 'MeetingsModule.php'; ?>`;
                break;
            case 'messages':
                content.innerHTML = `<div class="p-8 text-center text-gray-500">Messages Module Loading... (Coming Soon)</div>`;
                break;
            case 'hr':
                content.innerHTML = `<div class="p-8 text-center text-gray-500">HR Module Loading... (Coming Soon)</div>`;
                break;
            default:
                content.innerHTML = `<?php include 'Overview.php'; ?>`;
        }
    }

    function handleDataRefresh() {
        refreshTrigger++;
        renderContent(currentView);
    }
</script>