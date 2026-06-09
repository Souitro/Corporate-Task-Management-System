<?php
/**
 * doc_actions.php
 * ─────────────────────────────────────────────────────────────
 * Unified backend handler for DocumentsModule.php
 *
 * Supported actions (POST JSON or FormData / GET):
 *
 *   POST (AJAX JSON):
 *     toggle_star         – star / unstar a file
 *     share_file          – share with user / dept / company
 *     approve_file        – manager approves pending doc
 *     delete_file         – owner or admin deletes a file
 *     delete_folder       – owner or admin deletes a folder + contents
 *     create_folder       – create new personal folder (also form POST)
 *     rename_file         – rename display name
 *     move_file           – move file to another folder
 *
 *   POST (multipart FormData):
 *     upload              – upload one or more files
 *
 *   GET:
 *     download            – stream file to browser
 *     download_version    – stream a specific version
 *     get_file            – return file metadata as JSON (for preview)
 *     get_versions        – return version history as JSON
 *
 * Auth: all routes require a valid session + CSRF token.
 * Upload directory: ../uploads/documents/
 */

session_start();

// ── Auth guard ────────────────────────────────────────────────
if (empty($_SESSION['user_id']) || empty($_SESSION['is_active']) || empty($_SESSION['user_email']) || empty($_SESSION['department']) || empty($_SESSION['role'])) {
    jsonResponse(false, 'Unauthorised.', [], 401);
}

include '../utils/db.php';   // $conn (MySQLi)

$userId    = (int)$_SESSION['user_id'];
$userRole  = $_SESSION['role']       ?? 'Employee';
$userName  = $_SESSION['name']       ?? ($_SESSION['user_email'] ?? 'User');
$userDept  = $_SESSION['department'] ?? '';
$canManage = in_array($userRole, ['Admin', 'HR Manager']);
$isAdmin   = $userRole === 'Admin';

// ── Detect request type ───────────────────────────────────────
$method  = $_SERVER['REQUEST_METHOD'];
$isAjax  = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
           strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
$isJson  = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json');
$isGet   = $method === 'GET';

// ── Parse input ───────────────────────────────────────────────
if ($isGet) {
    $input  = $_GET;
    $action = trim($_GET['action'] ?? '');
} elseif ($isJson) {
    $input  = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = trim($input['action'] ?? '');
} else {
    $input  = $_POST;
    $action = trim($_POST['action'] ?? '');
}

// ── CSRF validation ───────────────────────────────────────────
$sessionCsrf = $_SESSION['csrf_token'] ?? '';
$inputCsrf   = $input['csrf_token'] ?? $input['csrf'] ?? '';

// GET downloads pass csrf as query param — still validate
if (empty($sessionCsrf) || !hash_equals($sessionCsrf, $inputCsrf)) {
    if (!$isGet) {
        jsonResponse(false, 'Invalid security token. Please refresh the page.', [], 403);
    }
    // For GET: redirect rather than expose JSON
    if ($isGet && !hash_equals($sessionCsrf, $inputCsrf)) {
        header('Location: DocumentsModule.php');
        exit;
    }
}

// ── Upload directory ──────────────────────────────────────────
$uploadBase = __DIR__ . '/../uploads/documents/';
if (!is_dir($uploadBase)) {
    mkdir($uploadBase, 0755, true);
}

// ── Max upload size ───────────────────────────────────────────
$maxFileSize = 50 * 1024 * 1024; // 50 MB

// ── Allowed extensions + MIME types ──────────────────────────
$allowedExtensions = [
    // Documents
    'pdf','doc','docx','xls','xlsx','ppt','pptx','odt','ods','odp','rtf','txt','csv',
    // Images
    'jpg','jpeg','png','gif','webp','svg','bmp','tiff',
    // Code / IT
    'js','ts','jsx','tsx','php','py','rb','java','cs','cpp','c','h',
    'html','htm','css','scss','sass','less',
    'json','xml','yaml','yml','toml','env','md','mdx','sh','bash',
    'sql','db','sqlite',
    // Archives
    'zip','rar','7z','tar','gz','bz2',
    // Media
    'mp4','webm','mov','avi','mkv','mp3','wav','ogg','flac','aac',
    // Other
    'key','numbers','pages',
];

$allowedMimes = [
    'application/pdf',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.ms-powerpoint',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'application/zip','application/x-zip-compressed','application/x-rar-compressed',
    'application/x-7z-compressed','application/gzip',
    'application/json','application/xml','application/octet-stream',
    'text/plain','text/html','text/css','text/javascript','text/csv',
    'text/x-php','text/x-python','text/x-java-source','text/markdown',
    'text/x-sh','text/x-sql','text/xml','text/yaml',
    'image/jpeg','image/png','image/gif','image/webp','image/svg+xml',
    'image/bmp','image/tiff',
    'video/mp4','video/webm','video/quicktime','video/x-msvideo',
    'audio/mpeg','audio/wav','audio/ogg','audio/flac','audio/aac',
];

$validCategories = [
    'Personal / HR', 'Task & Project', 'IT & Development',
    'Company Policy', 'Meeting Notes', 'Other',
];

// ══════════════════════════════════════════════════════════════
//  ROUTE
// ══════════════════════════════════════════════════════════════
switch ($action) {

    // ══════════════════════════════════════════════════════════
    // UPLOAD — multipart/form-data, multiple files
    // ══════════════════════════════════════════════════════════
    case 'upload':
        if ($method !== 'POST') jsonResponse(false, 'POST required.');

        $category    = trim($input['category']    ?? 'Other');
        $scope       = trim($input['scope']       ?? 'Private');
        $description = trim($input['description'] ?? '');
        $tags        = trim($input['tags']        ?? '');
        $folderId    = !empty($input['folder_id']) ? (int)$input['folder_id'] : null;
        $versionNote = trim($input['version_note'] ?? '');

        if (!in_array($category, $validCategories)) $category = 'Other';
        if (!in_array($scope, ['Private','Department','Company'])) $scope = 'Private';

        // Determine approval status
        $status = ($scope === 'Company' && !$canManage) ? 'Pending' : 'Approved';
        $approvedBy = ($status === 'Approved') ? $userId : null;
        $approvedAt = ($status === 'Approved') ? date('Y-m-d H:i:s') : null;

        if (empty($_FILES['files']['name'][0])) {
            jsonResponse(false, 'No files received.');
        }

        $uploaded = []; $errors = [];
        $fileCount = count($_FILES['files']['name']);

        for ($i = 0; $i < $fileCount; $i++) {
            if ($_FILES['files']['error'][$i] !== UPLOAD_ERR_OK) {
                $errors[] = $_FILES['files']['name'][$i] . ': upload error ' . $_FILES['files']['error'][$i];
                continue;
            }

            $origName = $_FILES['files']['name'][$i];
            $tmpPath  = $_FILES['files']['tmp_name'][$i];
            $fileSize = $_FILES['files']['size'][$i];
            $mimeType = mime_content_type($tmpPath);
            $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            $baseName = pathinfo($origName, PATHINFO_FILENAME);
            // Sanitise display name
            $displayName = preg_replace('/[^\w\s\-\.]/u', '', $baseName) . '.' . $ext;
            if (strlen($displayName) > 200) $displayName = substr($displayName, 0, 196) . '.' . $ext;

            // Validate
            if ($fileSize > $maxFileSize) {
                $errors[] = "$origName: exceeds 50 MB limit.";
                continue;
            }
            if (!in_array($ext, $allowedExtensions)) {
                $errors[] = "$origName: file type .$ext is not allowed.";
                continue;
            }

            // Build unique storage path: uploads/documents/userId/year/month/uuid.ext
            $relDir  = $userId . '/' . date('Y') . '/' . date('m') . '/';
            $absDir  = $uploadBase . $relDir;
            if (!is_dir($absDir)) mkdir($absDir, 0755, true);

            $storedName = bin2hex(random_bytes(12)) . '.' . $ext;
            $absPath    = $absDir . $storedName;
            $relPath    = 'uploads/documents/' . $relDir . $storedName;

            if (!move_uploaded_file($tmpPath, $absPath)) {
                $errors[] = "$origName: could not save file.";
                continue;
            }

            // Insert into doc_files
            $stmt = $conn->prepare(
                "INSERT INTO doc_files
                   (folder_id, name, original_name, file_path, file_size, mime_type,
                    extension, category, description, scope, department,
                    uploaded_by, status, approved_by, approved_at, tags)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
            $dept = $scope === 'Department' ? $userDept : null;
            $stmt->bind_param(
                "isssisissssissss",
                $folderId, $displayName, $origName, $relPath, $fileSize, $mimeType,
                $ext, $category, $description, $scope, $dept,
                $userId, $status, $approvedBy, $approvedAt, $tags
            );

            if (!$stmt->execute()) {
                $errors[] = "$origName: database error.";
                @unlink($absPath);
                continue;
            }
            $fileId = $conn->insert_id;

            // Insert initial version record
            $vStmt = $conn->prepare(
                "INSERT INTO doc_versions (file_id, version, file_path, file_size, uploaded_by, note)
                 VALUES (?,1,?,?,?,?)"
            );
            $note = $versionNote ?: 'Initial upload';
            $vStmt->bind_param("issis", $fileId, $relPath, $fileSize, $userId, $note);
            $vStmt->execute();

            // Audit
            auditDoc($conn, $userId, 'upload', $fileId, null,
                "Uploaded '$displayName' ($scope) in category '$category'");

            // Notify managers if pending
            if ($status === 'Pending') {
                $notifMsg  = "$userName uploaded '$displayName' (company-wide) — awaiting your approval.";
                $notifStmt = $conn->prepare(
                    "INSERT INTO notifications (user_id, title, body, type, ref_id, ref_type)
                     SELECT id,'Document Pending Approval',?,'document',?,'doc_file'
                     FROM users WHERE role IN ('Admin','HR Manager') AND is_active=1"
                );
                $notifStmt->bind_param("si", $notifMsg, $fileId);
                $notifStmt->execute();
            }

            $uploaded[] = ['id' => $fileId, 'name' => $displayName, 'status' => $status];
        }

        if (empty($uploaded) && !empty($errors)) {
            jsonResponse(false, implode(' | ', $errors));
        }

        $msg = count($uploaded) . ' file(s) uploaded' .
               ($status === 'Pending' ? ' — pending manager approval.' : ' successfully.') .
               (!empty($errors) ? ' Some files failed: ' . implode(', ', $errors) : '');

        jsonResponse(true, $msg, ['files' => $uploaded]);

    // ══════════════════════════════════════════════════════════
    // DOWNLOAD — stream file to browser
    // ══════════════════════════════════════════════════════════
    case 'download':
        $fileId = (int)($input['id'] ?? 0);
        if (!$fileId) redirect('DocumentsModule.php');

        $file = fetchFile($conn, $fileId, $userId, $userDept, $canManage);
        if (!$file) redirect('DocumentsModule.php');

        $absPath = __DIR__ . '/../' . $file['file_path'];
        if (!file_exists($absPath)) redirect('DocumentsModule.php?error=file_missing');

        // Increment download count
        $conn->prepare("UPDATE doc_files SET download_count=download_count+1 WHERE id=?")
             ->bind_param("i", $fileId) && true;
        $upd = $conn->prepare("UPDATE doc_files SET download_count=download_count+1 WHERE id=?");
        $upd->bind_param("i", $fileId);
        $upd->execute();

        auditDoc($conn, $userId, 'download', $fileId, null, "Downloaded '{$file['name']}'");

        $mime = $file['mime_type'] ?: 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . addslashes($file['original_name']) . '"');
        header('Content-Length: ' . filesize($absPath));
        header('Cache-Control: no-store');
        readfile($absPath);
        exit;

    // ══════════════════════════════════════════════════════════
    // DOWNLOAD VERSION
    // ══════════════════════════════════════════════════════════
    case 'download_version':
        $vId = (int)($input['vid'] ?? 0);
        if (!$vId) redirect('DocumentsModule.php');

        $vStmt = $conn->prepare(
            "SELECT v.*, f.name, f.original_name, f.mime_type
             FROM doc_versions v JOIN doc_files f ON f.id=v.file_id
             WHERE v.id=? LIMIT 1"
        );
        $vStmt->bind_param("i", $vId);
        $vStmt->execute();
        $version = $vStmt->get_result()->fetch_assoc();
        if (!$version) redirect('DocumentsModule.php');

        $absPath = __DIR__ . '/../' . $version['file_path'];
        if (!file_exists($absPath)) redirect('DocumentsModule.php?error=file_missing');

        header('Content-Type: ' . ($version['mime_type'] ?: 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="v' . $version['version'] . '_' . addslashes($version['original_name']) . '"');
        header('Content-Length: ' . filesize($absPath));
        header('Cache-Control: no-store');
        readfile($absPath);
        exit;

    // ══════════════════════════════════════════════════════════
    // GET FILE METADATA (for preview modal)
    // ══════════════════════════════════════════════════════════
    case 'get_file':
        $fileId = (int)($input['id'] ?? 0);
        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        $file = fetchFile($conn, $fileId, $userId, $userDept, $canManage);
        if (!$file) jsonResponse(false, 'File not found or access denied.');

        // Build public-accessible path
        $file['file_path'] = '../' . $file['file_path'];

        jsonResponse(true, 'OK', ['file' => $file]);

    // ══════════════════════════════════════════════════════════
    // GET VERSION HISTORY
    // ══════════════════════════════════════════════════════════
    case 'get_versions':
        $fileId = (int)($input['id'] ?? 0);
        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        // Check access
        $file = fetchFile($conn, $fileId, $userId, $userDept, $canManage);
        if (!$file) jsonResponse(false, 'Access denied.');

        $vStmt = $conn->prepare(
            "SELECT v.*, u.name AS uploader_name
             FROM doc_versions v JOIN users u ON u.id=v.uploaded_by
             WHERE v.file_id=? ORDER BY v.version DESC"
        );
        $vStmt->bind_param("i", $fileId);
        $vStmt->execute();
        $versions = $vStmt->get_result()->fetch_all(MYSQLI_ASSOC);

        jsonResponse(true, 'OK', ['versions' => $versions]);

    // ══════════════════════════════════════════════════════════
    // TOGGLE STAR
    // ══════════════════════════════════════════════════════════
    case 'toggle_star':
        $fileId = (int)($input['file_id'] ?? 0);
        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        // Check if already starred
        $ck = $conn->prepare("SELECT 1 FROM doc_stars WHERE user_id=? AND file_id=?");
        $ck->bind_param("ii", $userId, $fileId);
        $ck->execute();
        $alreadyStarred = (bool)$ck->get_result()->fetch_row();

        if ($alreadyStarred) {
            $del = $conn->prepare("DELETE FROM doc_stars WHERE user_id=? AND file_id=?");
            $del->bind_param("ii", $userId, $fileId);
            $del->execute();
            jsonResponse(true, 'Unstarred.', ['starred' => false]);
        } else {
            $ins = $conn->prepare("INSERT IGNORE INTO doc_stars (user_id, file_id) VALUES (?,?)");
            $ins->bind_param("ii", $userId, $fileId);
            $ins->execute();
            jsonResponse(true, 'Starred.', ['starred' => true]);
        }

    // ══════════════════════════════════════════════════════════
    // SHARE FILE
    // ══════════════════════════════════════════════════════════
    case 'share_file':
        $fileId    = (int)($input['file_id']    ?? 0);
        $shareType = trim($input['share_type']  ?? 'user');
        $targetUser= (int)($input['user_id']    ?? 0);
        $dept      = trim($input['department']  ?? '');
        $canEdit   = !empty($input['can_edit']) ? 1 : 0;

        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        // Verify ownership or admin
        $file = ownOrAdmin($conn, $fileId, $userId, $isAdmin);
        if (!$file) jsonResponse(false, 'You do not own this file.');

        // Validate target
        if ($shareType === 'user' && !$targetUser) jsonResponse(false, 'Please select a user.');
        if ($shareType === 'department' && !$dept)  jsonResponse(false, 'Please select a department.');

        $sharedWith = $shareType === 'user' ? $targetUser : null;
        $sharedDept = $shareType === 'department' ? $dept : null;
        $scope      = match($shareType) { 'company' => 'Company', 'department' => 'Department', default => 'User' };

        $stmt = $conn->prepare(
            "INSERT INTO doc_shares (file_id, shared_by, shared_with, department, scope, can_edit)
             VALUES (?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE can_edit=VALUES(can_edit)"
        );
        $stmt->bind_param("iiissi", $fileId, $userId, $sharedWith, $sharedDept, $scope, $canEdit);
        if (!$stmt->execute()) jsonResponse(false, 'Share failed.');

        // Notify recipient(s)
        $notifTitle = "{$userName} shared a document with you";
        $notifBody  = "'{$file['name']}' was shared with you.";
        if ($shareType === 'user' && $targetUser) {
            $notifStmt = $conn->prepare(
                "INSERT INTO notifications (user_id,title,body,type,ref_id,ref_type) VALUES (?,?,?,'document',?,'doc_file')"
            );
            $notifStmt->bind_param("issi", $targetUser, $notifTitle, $notifBody, $fileId);
            $notifStmt->execute();
        } elseif ($shareType === 'department') {
            $notifStmt = $conn->prepare(
                "INSERT INTO notifications (user_id,title,body,type,ref_id,ref_type)
                 SELECT id,?,?,'document',?,'doc_file' FROM users WHERE department=? AND is_active=1 AND id!=?"
            );
            $notifStmt->bind_param("ssisi", $notifTitle, $notifBody, $fileId, $dept, $userId);
            $notifStmt->execute();
        }

        auditDoc($conn, $userId, 'share', $fileId, null, "Shared '{$file['name']}' ($scope)");
        jsonResponse(true, 'File shared successfully.');

    // ══════════════════════════════════════════════════════════
    // APPROVE FILE (managers / admin only)
    // ══════════════════════════════════════════════════════════
    case 'approve_file':
        if (!$canManage) jsonResponse(false, 'Permission denied.', [], 403);
        $fileId = (int)($input['file_id'] ?? 0);
        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        $now  = date('Y-m-d H:i:s');
        $stmt = $conn->prepare(
            "UPDATE doc_files SET status='Approved', approved_by=?, approved_at=? WHERE id=?"
        );
        $stmt->bind_param("isi", $userId, $now, $fileId);
        if (!$stmt->execute() || !$stmt->affected_rows) jsonResponse(false, 'File not found or already approved.');

        // Notify uploader
        $fileRow = $conn->prepare("SELECT uploaded_by, name FROM doc_files WHERE id=? LIMIT 1");
        $fileRow->bind_param("i", $fileId);
        $fileRow->execute();
        $fr = $fileRow->get_result()->fetch_assoc();
        if ($fr) {
            $notifTitle = 'Document Approved ✓';
            $notifBody  = "'{$fr['name']}' has been approved and is now visible company-wide.";
            $notifStmt  = $conn->prepare(
                "INSERT INTO notifications (user_id,title,body,type,ref_id,ref_type) VALUES (?,?,?,'document',?,'doc_file')"
            );
            $notifStmt->bind_param("issi", $fr['uploaded_by'], $notifTitle, $notifBody, $fileId);
            $notifStmt->execute();
        }

        auditDoc($conn, $userId, 'approve', $fileId, null, "Approved document ID $fileId");
        jsonResponse(true, 'Document approved.');

    // ══════════════════════════════════════════════════════════
    // REJECT FILE (managers / admin only)
    // ══════════════════════════════════════════════════════════
    case 'reject_file':
        if (!$canManage) jsonResponse(false, 'Permission denied.', [], 403);
        $fileId  = (int)($input['file_id'] ?? 0);
        $reason  = trim($input['reason']   ?? '');
        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        $stmt = $conn->prepare("UPDATE doc_files SET status='Rejected' WHERE id=?");
        $stmt->bind_param("i", $fileId);
        $stmt->execute();

        // Notify uploader
        $fileRow = $conn->prepare("SELECT uploaded_by, name FROM doc_files WHERE id=? LIMIT 1");
        $fileRow->bind_param("i", $fileId);
        $fileRow->execute();
        $fr = $fileRow->get_result()->fetch_assoc();
        if ($fr) {
            $notifBody = "'{$fr['name']}' was not approved." . ($reason ? " Reason: $reason" : '');
            $notifStmt = $conn->prepare(
                "INSERT INTO notifications (user_id,title,body,type,ref_id,ref_type) VALUES (?,?,?,'document',?,'doc_file')"
            );
            $notifTitle = 'Document Rejected';
            $notifStmt->bind_param("issi", $fr['uploaded_by'], $notifTitle, $notifBody, $fileId);
            $notifStmt->execute();
        }

        auditDoc($conn, $userId, 'reject', $fileId, null, "Rejected document ID $fileId");
        jsonResponse(true, 'Document rejected.');

    // ══════════════════════════════════════════════════════════
    // DELETE FILE
    // ══════════════════════════════════════════════════════════
    case 'delete_file':
        $fileId = (int)($input['file_id'] ?? 0);
        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        $file = ownOrAdmin($conn, $fileId, $userId, $isAdmin);
        if (!$file) jsonResponse(false, 'You can only delete files you uploaded.');

        // Delete physical file
        $absPath = __DIR__ . '/../' . $file['file_path'];
        if (file_exists($absPath)) @unlink($absPath);

        // Delete all version files
        $vStmt = $conn->prepare("SELECT file_path FROM doc_versions WHERE file_id=?");
        $vStmt->bind_param("i", $fileId);
        $vStmt->execute();
        foreach ($vStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $v) {
            $vp = __DIR__ . '/../' . $v['file_path'];
            if (file_exists($vp)) @unlink($vp);
        }

        // Cascade handled by FK, but let's be explicit
        $conn->prepare("DELETE FROM doc_versions WHERE file_id=?")->bind_param("i",$fileId) && true;
        $dv = $conn->prepare("DELETE FROM doc_versions WHERE file_id=?");
        $dv->bind_param("i",$fileId); $dv->execute();

        $conn->prepare("DELETE FROM doc_stars WHERE file_id=?")->bind_param("i",$fileId) && true;
        $ds = $conn->prepare("DELETE FROM doc_stars WHERE file_id=?");
        $ds->bind_param("i",$fileId); $ds->execute();

        $conn->prepare("DELETE FROM doc_shares WHERE file_id=?")->bind_param("i",$fileId) && true;
        $dsh = $conn->prepare("DELETE FROM doc_shares WHERE file_id=?");
        $dsh->bind_param("i",$fileId); $dsh->execute();

        $conn->prepare("DELETE FROM doc_files WHERE id=?")->bind_param("i",$fileId) && true;
        $df = $conn->prepare("DELETE FROM doc_files WHERE id=?");
        $df->bind_param("i",$fileId); $df->execute();

        auditDoc($conn, $userId, 'delete', null, null, "Deleted file '{$file['name']}'");
        jsonResponse(true, 'File deleted.');

    // ══════════════════════════════════════════════════════════
    // CREATE FOLDER (form POST or AJAX)
    // ══════════════════════════════════════════════════════════
    case 'create_folder':
        $name     = trim($input['name']      ?? '');
        $parentId = !empty($input['parent_id']) ? (int)$input['parent_id'] : null;
        $color    = preg_match('/^#[0-9a-f]{6}$/i', $input['color'] ?? '') ? $input['color'] : '#3b82f6';
        $scope    = 'Personal';

        if (!$name) {
            if ($isAjax) jsonResponse(false, 'Folder name is required.');
            $_SESSION['flash_error'] = 'Folder name required.';
            redirect('DocumentsModule.php?view=my');
        }
        if (strlen($name) > 100) $name = substr($name, 0, 100);

        // Prevent duplicate at same level
        $ck = $conn->prepare(
            "SELECT id FROM doc_folders WHERE owner_id=? AND name=? AND " .
            ($parentId ? "parent_id=?" : "parent_id IS NULL") . " LIMIT 1"
        );
        if ($parentId) {
            $ck->bind_param("isi", $userId, $name, $parentId);
        } else {
            $ck->bind_param("is", $userId, $name);
        }
        $ck->execute();
        if ($ck->get_result()->fetch_row()) {
            if ($isAjax) jsonResponse(false, 'A folder with that name already exists here.');
            $_SESSION['flash_error'] = 'A folder with that name already exists.';
            redirect('DocumentsModule.php?view=my');
        }

        $stmt = $conn->prepare(
            "INSERT INTO doc_folders (name, parent_id, owner_id, scope, color) VALUES (?,?,?,?,?)"
        );
        $stmt->bind_param("siiss", $name, $parentId, $userId, $scope, $color);
        if (!$stmt->execute()) {
            if ($isAjax) jsonResponse(false, 'Could not create folder.');
            $_SESSION['flash_error'] = 'Could not create folder.';
            redirect('DocumentsModule.php?view=my');
        }
        $newFolderId = $conn->insert_id;
        auditDoc($conn, $userId, 'create_folder', null, $newFolderId, "Created folder '$name'");

        if ($isAjax) jsonResponse(true, 'Folder created.', ['folder_id' => $newFolderId]);
        $_SESSION['flash_success'] = "Folder '$name' created.";
        redirect('DocumentsModule.php?view=my&folder=' . $newFolderId);

    // ══════════════════════════════════════════════════════════
    // DELETE FOLDER
    // ══════════════════════════════════════════════════════════
    case 'delete_folder':
        $folderId = (int)($input['folder_id'] ?? 0);
        if (!$folderId) jsonResponse(false, 'Invalid folder ID.');

        // Verify ownership
        $fStmt = $conn->prepare("SELECT * FROM doc_folders WHERE id=? LIMIT 1");
        $fStmt->bind_param("i", $folderId);
        $fStmt->execute();
        $folder = $fStmt->get_result()->fetch_assoc();

        if (!$folder) jsonResponse(false, 'Folder not found.');
        if ($folder['is_system']) jsonResponse(false, 'System folders cannot be deleted.');
        if ($folder['owner_id'] != $userId && !$isAdmin) jsonResponse(false, 'You can only delete your own folders.');

        // Recursively delete all files inside (physical + DB)
        deleteFolderContents($conn, $folderId, $userId);

        // Delete folder
        $del = $conn->prepare("DELETE FROM doc_folders WHERE id=?");
        $del->bind_param("i", $folderId);
        $del->execute();

        auditDoc($conn, $userId, 'delete_folder', null, null, "Deleted folder '{$folder['name']}'");
        jsonResponse(true, 'Folder deleted.');

    // ══════════════════════════════════════════════════════════
    // RENAME FILE
    // ══════════════════════════════════════════════════════════
    case 'rename_file':
        $fileId  = (int)($input['file_id'] ?? 0);
        $newName = trim($input['name']     ?? '');
        if (!$fileId || !$newName) jsonResponse(false, 'Invalid request.');

        $file = ownOrAdmin($conn, $fileId, $userId, $isAdmin);
        if (!$file) jsonResponse(false, 'Permission denied.');

        // Keep extension
        $ext = $file['extension'] ?? pathinfo($file['name'], PATHINFO_EXTENSION);
        if ($ext && !str_ends_with($newName, ".$ext")) $newName .= ".$ext";

        $stmt = $conn->prepare("UPDATE doc_files SET name=? WHERE id=?");
        $stmt->bind_param("si", $newName, $fileId);
        $stmt->execute();

        auditDoc($conn, $userId, 'rename', $fileId, null, "Renamed to '$newName'");
        jsonResponse(true, 'File renamed.', ['name' => $newName]);

    // ══════════════════════════════════════════════════════════
    // MOVE FILE to another folder
    // ══════════════════════════════════════════════════════════
    case 'move_file':
        $fileId      = (int)($input['file_id']   ?? 0);
        $newFolderId = !empty($input['folder_id']) ? (int)$input['folder_id'] : null;
        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        $file = ownOrAdmin($conn, $fileId, $userId, $isAdmin);
        if (!$file) jsonResponse(false, 'Permission denied.');

        $stmt = $conn->prepare("UPDATE doc_files SET folder_id=? WHERE id=?");
        $stmt->bind_param("ii", $newFolderId, $fileId);
        $stmt->execute();

        auditDoc($conn, $userId, 'move', $fileId, null, "Moved '{$file['name']}' to folder $newFolderId");
        jsonResponse(true, 'File moved.');

    // ══════════════════════════════════════════════════════════
    // UPLOAD NEW VERSION (replace existing file)
    // ══════════════════════════════════════════════════════════
    case 'upload_version':
        $fileId = (int)($input['file_id'] ?? 0);
        if (!$fileId) jsonResponse(false, 'Invalid file ID.');

        $file = ownOrAdmin($conn, $fileId, $userId, $isAdmin);
        if (!$file) jsonResponse(false, 'Permission denied.');

        if (empty($_FILES['file']['name'])) jsonResponse(false, 'No file received.');

        $tmpPath  = $_FILES['file']['tmp_name'];
        $origName = $_FILES['file']['name'];
        $fileSize = $_FILES['file']['size'];
        $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        if ($fileSize > $maxFileSize) jsonResponse(false, 'File exceeds 50 MB.');
        if (!in_array($ext, $allowedExtensions)) jsonResponse(false, 'File type not allowed.');

        // Get next version number
        $vNum = ($file['version'] ?? 1) + 1;

        // Save file
        $relDir  = $userId . '/' . date('Y') . '/' . date('m') . '/';
        $absDir  = $uploadBase . $relDir;
        if (!is_dir($absDir)) mkdir($absDir, 0755, true);
        $storedName = bin2hex(random_bytes(12)) . '.' . $ext;
        $absPath    = $absDir . $storedName;
        $relPath    = 'uploads/documents/' . $relDir . $storedName;

        if (!move_uploaded_file($tmpPath, $absPath)) jsonResponse(false, 'Could not save file.');

        // Update main record
        $note = trim($input['version_note'] ?? "Version $vNum");
        $upd  = $conn->prepare(
            "UPDATE doc_files SET file_path=?, file_size=?, extension=?, version=?, updated_at=NOW() WHERE id=?"
        );
        $upd->bind_param("sisii", $relPath, $fileSize, $ext, $vNum, $fileId);
        $upd->execute();

        // Insert version record
        $vStmt = $conn->prepare(
            "INSERT INTO doc_versions (file_id, version, file_path, file_size, uploaded_by, note) VALUES (?,?,?,?,?,?)"
        );
        $vStmt->bind_param("issiis", $fileId, $vNum, $relPath, $fileSize, $userId, $note);
        $vStmt->execute();

        auditDoc($conn, $userId, 'upload_version', $fileId, null, "Uploaded v$vNum for '{$file['name']}'");
        jsonResponse(true, "Version $vNum uploaded.", ['version' => $vNum]);

    default:
        jsonResponse(false, 'Unknown action.', [], 400);
}

// ══════════════════════════════════════════════════════════════
//  HELPER FUNCTIONS
// ══════════════════════════════════════════════════════════════

/**
 * Fetch a file the current user is allowed to see.
 * Allowed if: owner, company-scoped+approved, dept-scoped+same dept, shared with user.
 */
function fetchFile(mysqli $conn, int $fileId, int $userId, string $dept, bool $canManage): ?array {
    $stmt = $conn->prepare(
        "SELECT f.*, u.name AS uploader_name
         FROM doc_files f JOIN users u ON u.id=f.uploaded_by
         WHERE f.id=?
           AND f.parent_file_id IS NULL
           AND (
                 f.uploaded_by = ?
              OR (f.scope='Company' AND (f.status='Approved' OR ?))
              OR (f.scope='Department' AND f.department=?)
              OR EXISTS (
                   SELECT 1 FROM doc_shares s
                   WHERE s.file_id=f.id
                     AND (s.shared_with=? OR s.scope='Company'
                          OR (s.scope='Department' AND f.department=?))
                 )
           )
         LIMIT 1"
    );
    $canManageInt = $canManage ? 1 : 0;
    $stmt->bind_param("iiisii", $fileId, $userId, $canManageInt, $dept, $userId, $dept);

    // bind_param with mixed types — rebuild properly
    $stmt = $conn->prepare(
        "SELECT f.*, u.name AS uploader_name
         FROM doc_files f JOIN users u ON u.id=f.uploaded_by
         WHERE f.id=? LIMIT 1"
    );
    $stmt->bind_param("i", $fileId);
    $stmt->execute();
    $file = $stmt->get_result()->fetch_assoc();
    if (!$file) return null;

    // Access check
    $isOwner   = $file['uploaded_by'] == $userId;
    $isCompany = $file['scope'] === 'Company' && ($file['status'] === 'Approved' || $canManage);
    $isDept    = $file['scope'] === 'Department' && $file['department'] === $dept;

    // Check shared
    $sharedStmt = $conn->prepare(
        "SELECT 1 FROM doc_shares WHERE file_id=? AND (shared_with=? OR scope='Company' OR (scope='Department' AND department=?)) LIMIT 1"
    );
    $sharedStmt->bind_param("iis", $fileId, $userId, $dept);
    $sharedStmt->execute();
    $isShared = (bool)$sharedStmt->get_result()->fetch_row();

    if (!$isOwner && !$isCompany && !$isDept && !$isShared && !$canManage) return null;
    return $file;
}

/**
 * Return file only if user owns it or is admin.
 */
function ownOrAdmin(mysqli $conn, int $fileId, int $userId, bool $isAdmin): ?array {
    $stmt = $conn->prepare("SELECT * FROM doc_files WHERE id=? LIMIT 1");
    $stmt->bind_param("i", $fileId);
    $stmt->execute();
    $file = $stmt->get_result()->fetch_assoc();
    if (!$file) return null;
    if (!$isAdmin && $file['uploaded_by'] != $userId) return null;
    return $file;
}

/**
 * Recursively delete folder contents (files + sub-folders).
 */
function deleteFolderContents(mysqli $conn, int $folderId, int $userId): void {
    // Delete files
    $fStmt = $conn->prepare("SELECT id, file_path FROM doc_files WHERE folder_id=?");
    $fStmt->bind_param("i", $folderId);
    $fStmt->execute();
    foreach ($fStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $absPath = __DIR__ . '/../' . $f['file_path'];
        if (file_exists($absPath)) @unlink($absPath);
        // Also delete version files
        $vStmt = $conn->prepare("SELECT file_path FROM doc_versions WHERE file_id=?");
        $vStmt->bind_param("i", $f['id']);
        $vStmt->execute();
        foreach ($vStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $v) {
            $vp = __DIR__ . '/../' . $v['file_path'];
            if (file_exists($vp)) @unlink($vp);
        }
        $conn->prepare("DELETE FROM doc_files WHERE id=?")->bind_param("i",$f['id']);
    }
    $conn->prepare("DELETE FROM doc_files WHERE folder_id=?")->bind_param("i",$folderId) && true;
    $dfq = $conn->prepare("DELETE FROM doc_files WHERE folder_id=?");
    $dfq->bind_param("i",$folderId); $dfq->execute();

    // Recurse into sub-folders
    $subStmt = $conn->prepare("SELECT id FROM doc_folders WHERE parent_id=?");
    $subStmt->bind_param("i", $folderId);
    $subStmt->execute();
    foreach ($subStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $sub) {
        deleteFolderContents($conn, $sub['id'], $userId);
        $delSub = $conn->prepare("DELETE FROM doc_folders WHERE id=?");
        $delSub->bind_param("i",$sub['id']); $delSub->execute();
    }
}

/**
 * Write to doc_activity log — non-fatal.
 */
function auditDoc(mysqli $conn, int $actorId, string $action, ?int $fileId, ?int $folderId, string $details): void {
    try {
        $s = $conn->prepare(
            "INSERT INTO doc_activity (file_id, folder_id, user_id, action, details) VALUES (?,?,?,?,?)"
        );
        $s->bind_param("iiiss", $fileId, $folderId, $actorId, $action, $details);
        $s->execute();
        // Also write to main audit_log for admin panel
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $al = $conn->prepare(
            "INSERT INTO audit_log (user_id, action, module, ref_id, details, ip_address) VALUES (?,?,'documents',?,?,?)"
        );
        $al->bind_param("isiss", $actorId, $action, $fileId, $details, $ip);
        $al->execute();
    } catch (Throwable $e) {
        error_log("doc audit: " . $e->getMessage());
    }
}

/**
 * Send JSON response and exit.
 */
function jsonResponse(bool $ok, string $msg, array $extra = [], int $code = 200): never {
    if ($code !== 200) http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge([
        'success' => $ok,
        'message' => $msg,
        'error'   => $ok ? '' : $msg,
    ], $extra));
    exit;
}

/**
 * Redirect (for non-AJAX form POSTs).
 */
function redirect(string $url): never {
    header("Location: $url");
    exit;
}