<?php
// DeleteStatusModal.php
include '../utils/db.php';

// Handle deletion
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["deleteStatusSubmit"])) {
    $statusesToDelete = $_POST["statusesToDelete"] ?? [];

    if (!empty($statusesToDelete)) {
        // Get current ENUM definition
        $result = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
        $row = $result->fetch_assoc();
        preg_match("/^enum\((.*)\)$/", $row['Type'], $matches);
        $statuses = str_getcsv($matches[1], ',', "'");

        // Remove selected statuses
        $updatedStatuses = array_diff($statuses, $statusesToDelete);
        $enumList = "'" . implode("','", $updatedStatuses) . "'";

        // Alter table to update ENUM
        $conn->query("ALTER TABLE tasks MODIFY status ENUM($enumList) NOT NULL");

        echo "<script>alert('Selected statuses deleted successfully!'); window.location.href='TasksModule.php';</script>";
        exit;
    }
}
?>

<div id="deleteStatusModal" class="hidden fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[60]">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-md mx-4 overflow-hidden animate-fade-in">
        <div class="flex justify-between items-center p-6 border-b border-gray-100">
            <h3 class="text-xl font-bold text-gray-900">Delete Status</h3>
            <button onclick="closeDeleteStatusModal()" class="text-gray-400 hover:text-gray-600">
                <div class="icon-x text-2xl"></div>
            </button>
        </div>
        
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="deleteStatusSubmit" value="1">

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Select Status(es) to Delete</label>
                <select name="statusesToDelete[]" multiple required
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none">
                    <?php
                    // Load current statuses dynamically
                    $result = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
                    $row = $result->fetch_assoc();
                    preg_match("/^enum\((.*)\)$/", $row['Type'], $matches);
                    $statuses = str_getcsv($matches[1], ',', "'");
                    foreach ($statuses as $status) {
                        echo "<option value=\"$status\">$status</option>";
                    }
                    ?>
                </select>
                <p class="text-xs text-gray-500 mt-1">Hold Ctrl (Windows) or Command (Mac) to select multiple.</p>
            </div>

            <div class="pt-4 flex justify-end space-x-3">
                <button type="button" onclick="closeDeleteStatusModal()" 
                    class="px-4 py-2 text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200 transition-colors">
                    Cancel
                </button>
                <button type="submit"
                    class="px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-opacity-90 transition-colors flex items-center">
                    Delete Selected
                </button>
            </div>
        </form>
    </div>
</div>