<?php
// dashboard.php
require '../utils/db.php';
?>

<body class="bg-gray-50 text-gray-900 font-sans">
<div id="root" class="flex">
    <!-- Sidebar (includes hamburger button for mobile) -->
    <?php include 'sidebar_component.php'; ?>

    <!-- Main Content — offset from fixed sidebar on large screens, add top padding on mobile for hamburger -->
    <div class="flex-1 flex flex-col lg:ml-64 transition-all duration-300 min-w-0">
        <?php include 'Header.php'; ?>

        <main class="p-6 space-y-6 pt-16 lg:pt-6">
            <?php include 'Overview.php'; ?>
        </main>
    </div>
</div>

<!-- Modals -->
<?php include 'TaskModal.php'; ?>
<?php include 'MeetingModal.php'; ?>

</div>

<script>

    // Init ChartJS globally
    window.ChartJS = window.Chart;
</script>
</body>
</html>