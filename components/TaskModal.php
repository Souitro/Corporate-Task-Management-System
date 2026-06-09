<?php
// TaskModal.php

// Handle form submission
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["taskSubmit"])) {
    include '../utils/db.php';

    $title         = $_POST["title"];
    $description   = $_POST["description"];
    $status        = $_POST["status"];
    $priority      = $_POST["priority"];
    $assigneeEmail = $_POST["assigneeEmail"];
    $dueDate       = $_POST["dueDate"];
    $department    = $_SESSION["department"] ?? "General";

    // Visibility logic
    if ($department === "Admin" || $department === "HR") {
        $visibleDepartments = isset($_POST['visibleDepartments']) 
            ? implode(",", $_POST['visibleDepartments']) 
            : "Admin,HR";
    } else {
        $visibleDepartments = $department . ",Admin,HR";
    }

    $stmt = $conn->prepare("INSERT INTO tasks 
        (title, description, status, priority, assigneeEmail, department, dueDate, visibleDepartments, created_at) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param("ssssssss", $title, $description, $status, $priority, $assigneeEmail, $department, $dueDate, $visibleDepartments);
    $stmt->execute();
    $stmt->close();

    echo "<script>alert('Task created successfully!'); window.location.href='TasksModule.php';</script>";
    exit;
}
?>

<div id="taskModal" class="hidden fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[60]">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-lg mx-4 overflow-hidden animate-fade-in">
        <div class="flex justify-between items-center p-6 border-b border-gray-100">
            <h3 class="text-xl font-bold text-gray-900">Create New Task</h3>
            <button onclick="closeTaskModal()" class="text-gray-400 hover:text-gray-600">
                <div class="icon-x text-2xl"></div>
            </button>
        </div>
        
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="taskSubmit" value="1">
            <input type="hidden" name="status" id="taskStatus" value="To do">

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Task Title</label>
                <input type="text" name="title" required
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] focus:border-transparent outline-none"
                    placeholder="e.g. Q3 Financial Review">
            </div>
            
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Priority</label>
                    <select name="priority"
                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none">
                        <option>Low</option>
                        <option selected>Medium</option>
                        <option>High</option>
                        <option>Critical</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Due Date</label>
                    <input type="date" name="dueDate" required
                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none"
                        value="<?php echo date('Y-m-d'); ?>">
                </div>
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Assignee (Email)</label>
                <input type="email" name="assigneeEmail" required
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none"
                    value="<?php echo $_SESSION['user_email'] ?? 'admin@corp.com'; ?>">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
                <textarea name="description" rows="4"
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none"
                    placeholder="Add details about this task..."></textarea>
            </div>

            <?php if ($_SESSION["department"] === "Admin" || $_SESSION["department"] === "HR"): ?>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Visible To Departments</label>
                <select name="visibleDepartments[]" multiple
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none">
                    <option>Admin</option>
                    <option>IT</option>
                    <option>HR</option>
                    <option>Sales</option>
                    <option>Finance</option>
                    <option>General</option>
                </select>
                <p class="text-xs text-gray-500 mt-1">Hold Ctrl (Windows) or Command (Mac) to select multiple.</p>
            </div>
            <?php endif; ?>

            <div class="pt-4 flex justify-end space-x-3">
                <button type="button" onclick="closeTaskModal()" 
                    class="px-4 py-2 text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200 transition-colors">
                    Cancel
                </button>
                <button type="submit"
                    class="px-4 py-2 bg-[var(--primary)] text-white rounded-lg hover:bg-opacity-90 transition-colors flex items-center">
                    Create Task
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openTaskModal(status) {
    const modal = document.getElementById('taskModal');
    modal.classList.remove('hidden');
    document.getElementById('taskStatus').value = status;
}
function closeTaskModal() {
    document.getElementById('taskModal').classList.add('hidden');
}
</script>