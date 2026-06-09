<?php
// StatusModal.php
include '../utils/db.php';

// Handle form submission
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["statusSubmit"])) {
    $newStatus = trim($_POST["newStatus"]);

    if (!empty($newStatus)) {
        // Step 1: Get current ENUM definition
        $result = $conn->query("SHOW COLUMNS FROM tasks LIKE 'status'");
        $row = $result->fetch_assoc();
        $type = $row['Type']; // e.g. enum('To do','Approved','In Progress',...)

        // Step 2: Extract existing statuses
        preg_match("/^enum\((.*)\)$/", $type, $matches);
        $statuses = str_getcsv($matches[1], ',', "'");
        
        // Step 3: Add new status if not already present
        if (!in_array($newStatus, $statuses)) {
            $statuses[] = $newStatus;
            $enumList = "'" . implode("','", $statuses) . "'";
            
            // Step 4: Alter table to update ENUM
            $conn->query("ALTER TABLE tasks MODIFY status ENUM($enumList) NOT NULL");
        }

        echo "<script>alert('Status created successfully!'); window.location.href='TasksModule.php';</script>";
        exit;
    }
}
?>

<div id="statusModal" class="hidden fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[60]">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-md mx-4 overflow-hidden animate-fade-in">
        <div class="flex justify-between items-center p-6 border-b border-gray-100">
            <h3 class="text-xl font-bold text-gray-900">Create New Status</h3>
            <button onclick="closeStatusModal()" class="text-gray-400 hover:text-gray-600">
                <div class="icon-x text-2xl"></div>
            </button>
        </div>
        
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="statusSubmit" value="1">

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Status Name</label>
                <input type="text" name="newStatus" required
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] focus:border-transparent outline-none"
                    placeholder="e.g. Blocked, Deferred, Testing">
            </div>

            <div class="pt-4 flex justify-end space-x-3">
                <button type="button" onclick="closeStatusModal()" 
                    class="px-4 py-2 text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200 transition-colors">
                    Cancel
                </button>
                <button type="submit"
                    class="px-4 py-2 bg-[var(--primary)] text-white rounded-lg hover:bg-opacity-90 transition-colors flex items-center">
                    Create Status
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openStatusModal() {
    document.getElementById('statusModal').classList.remove('hidden');
}
function closeStatusModal() {
    document.getElementById('statusModal').classList.add('hidden');
}
</script>