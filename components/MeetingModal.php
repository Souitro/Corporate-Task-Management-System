<?php
// MeetingModal.php

// Handle form submission
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["meetingSubmit"])) {
    $title = $_POST["title"];
    $date = $_POST["date"];
    $startTime = $_POST["startTime"];
    $endTime = $_POST["endTime"];
    $type = $_POST["type"];
    $participants = array_map("trim", explode(",", $_POST["participants"]));

    $startDateTime = $date . "T" . $startTime;
    $endDateTime = $date . "T" . $endTime;

    // Example: save meeting to DB (replace with real DB logic)
    // For now, just simulate success
    $meetingPayload = [
        "title" => $title,
        "startTime" => $startDateTime,
        "endTime" => $endDateTime,
        "hostEmail" => $_SESSION["currentUser"]["email"] ?? "admin@corp.com",
        "type" => $type,
        "participants" => $participants
    ];

    // TODO: insert into database
    echo "<script>alert('Meeting scheduled successfully!'); window.location.href='dashboard.php';</script>";
    exit;
}
?>

<div id="meetingModal" class="hidden fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[60]">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-lg mx-4 overflow-hidden animate-fade-in">
        <div class="flex justify-between items-center p-6 border-b border-gray-100">
            <h3 class="text-xl font-bold text-gray-900">Schedule Meeting</h3>
            <button onclick="closeMeetingModal()" class="text-gray-400 hover:text-gray-600">
                <div class="icon-x text-2xl"></div>
            </button>
        </div>
        
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="meetingSubmit" value="1">

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Meeting Title</label>
                <input type="text" name="title" required
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none"
                    placeholder="e.g. Weekly Sync">
            </div>
            
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Date</label>
                <input type="date" name="date" required
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none"
                    value="<?php echo date('Y-m-d'); ?>">
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Start Time</label>
                    <input type="time" name="startTime" required
                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none"
                        value="10:00">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">End Time</label>
                    <input type="time" name="endTime" required
                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none"
                        value="11:00">
                </div>
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Type</label>
                <div class="flex space-x-4">
                    <?php foreach (["Video", "Voice", "In-Person"] as $type): ?>
                        <label class="flex items-center cursor-pointer">
                            <input type="radio" name="type" value="<?php echo $type; ?>" <?php echo $type==="Video" ? "checked" : ""; ?>
                                class="mr-2 text-[var(--accent)] focus:ring-[var(--accent)]">
                            <span class="text-sm text-gray-700"><?php echo $type; ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Participants (comma separated emails)</label>
                <input type="text" name="participants"
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-[var(--accent)] outline-none"
                    placeholder="jane@corp.com, john@corp.com">
            </div>

            <div class="pt-4 flex justify-end space-x-3">
                <button type="button" onclick="closeMeetingModal()" 
                    class="px-4 py-2 text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200 transition-colors">
                    Cancel
                </button>
                <button type="submit" 
                    class="px-4 py-2 bg-[var(--primary)] text-white rounded-lg hover:bg-opacity-90 transition-colors flex items-center">
                    Schedule
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    function openMeetingModal() {
        document.getElementById('meetingModal').classList.remove('hidden');
    }
    function closeMeetingModal() {
        document.getElementById('meetingModal').classList.add('hidden');
    }
</script>