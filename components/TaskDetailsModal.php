<?php
// TaskDetailsModal.php
include '../utils/db.php';

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["updateTask"])) {
    $taskId       = $_POST["taskId"];
    $title        = $_POST["title"];
    $description  = $_POST["description"];
    $status       = $_POST["status"];
    $priority     = $_POST["priority"];
    $dueDate      = $_POST["dueDate"];

    // Update task
    $stmt = $conn->prepare("UPDATE tasks SET title=?, description=?, status=?, priority=?, dueDate=? WHERE id=?");
    $stmt->bind_param("sssssi", $title, $description, $status, $priority, $dueDate, $taskId);
    $stmt->execute();
    $stmt->close();

    echo "<script>alert('Task updated successfully!'); window.location.href='TasksModule.php';</script>";
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["deleteTask"])) {
    $taskId = $_POST["taskId"];
    $stmt = $conn->prepare("DELETE FROM tasks WHERE id=?");
    $stmt->bind_param("i", $taskId);
    $stmt->execute();
    $stmt->close();

    echo "<script>alert('Task deleted successfully!'); window.location.href='TasksModule.php';</script>";
    exit;
}
?>

<div id="taskDetailsModal" class="hidden fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[70]">
  <div class="bg-white rounded-xl shadow-xl w-full max-w-lg mx-4 overflow-hidden animate-fade-in">
    <div class="flex justify-between items-center p-6 border-b border-gray-100">
      <h3 class="text-xl font-bold text-gray-900">Task Details</h3>
      <button onclick="closeTaskDetailsModal()" class="text-gray-400 hover:text-gray-600">
        <div class="icon-x text-2xl"></div>
      </button>
    </div>

    <form method="POST" class="p-6 space-y-4" id="taskDetailsForm">
      <input type="hidden" name="taskId" id="detailTaskId">
      <input type="hidden" name="updateTask" value="1">

      <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Title</label>
        <input type="text" name="title" id="detailTitle"
          class="w-full px-4 py-2 border border-gray-300 rounded-lg">
      </div>

      <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
        <textarea name="description" id="detailDescription" rows="4"
          class="w-full px-4 py-2 border border-gray-300 rounded-lg"></textarea>
      </div>

      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Priority</label>
          <select name="priority" id="detailPriority"
            class="w-full px-4 py-2 border border-gray-300 rounded-lg">
            <option>Low</option>
            <option>Medium</option>
            <option>High</option>
            <option>Critical</option>
          </select>
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Due Date</label>
          <input type="date" name="dueDate" id="detailDueDate"
            class="w-full px-4 py-2 border border-gray-300 rounded-lg">
        </div>
      </div>

      <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Status</label>
        <input type="text" name="status" id="detailStatus"
          class="w-full px-4 py-2 border border-gray-300 rounded-lg">
      </div>

      <div class="pt-4 flex justify-end space-x-3" id="detailButtons">
        <button type="button" onclick="closeTaskDetailsModal()" 
          class="px-4 py-2 text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200 transition-colors">
          Close
        </button>
        <button type="submit"
          class="px-4 py-2 bg-[var(--primary)] text-white rounded-lg hover:bg-opacity-90 transition-colors">
          Save Changes
        </button>
        
        <form method="POST" id="deleteTaskForm" class="hidden p-6">
        <input type="hidden" name="taskId" id="deleteTaskId">
        <input type="hidden" name="deleteTask" value="1">
        <button type="submit" class="px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-opacity-90 transition-colors">
            Delete Task
        </button>
        </form>
      </div>
    </form>

  </div>
</div>