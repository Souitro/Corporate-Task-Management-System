<?php
// utils/db.php — Database connection
// Credentials are loaded from .env — never hardcode them here.

require_once __DIR__ . '/env.php';

$host     = getenv('DB_HOST') ?: 'localhost';
$user     = getenv('DB_USER') ?: 'root';
$dbpass   = getenv('DB_PASSWORD') ?: '';
$database = getenv('DB_NAME') ?: 'corporate_tms';

// Connect to MySQL server
$conn = new mysqli($host, $user, $dbpass);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Create database if it doesn't exist, then select it
$conn->query("CREATE DATABASE IF NOT EXISTS `$database`");
$conn->select_db($database);

// ---------------------------------------------------------------
//  Run migrations only once — tracked via a db_version table.
//  This avoids running CREATE TABLE on every single page load.
// ---------------------------------------------------------------
$conn->query("CREATE TABLE IF NOT EXISTS db_version (version INT NOT NULL DEFAULT 0)");

$vRow    = $conn->query("SELECT version FROM db_version LIMIT 1")->fetch_assoc();
$current = (int)($vRow['version'] ?? 0);

if ($current < 5) {

    $conn->query("CREATE TABLE IF NOT EXISTS users (
        id                   INT AUTO_INCREMENT PRIMARY KEY,
        name                 VARCHAR(100)  NOT NULL,
        email                VARCHAR(100)  UNIQUE NOT NULL,
        password             VARCHAR(255)  NOT NULL,
        role                 VARCHAR(50)   NOT NULL,
        department           VARCHAR(50)   NOT NULL,
        avatar               VARCHAR(255),
        status               ENUM('Online','Busy','Offline') DEFAULT 'Offline',
        auth_code            VARCHAR(255),
        auth_expiry          DATETIME,
        must_change_password TINYINT(1)   DEFAULT 0,
        is_active            TINYINT(1)   DEFAULT 1,
        created_at           TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS tasks (
        id                  INT AUTO_INCREMENT PRIMARY KEY,
        title               VARCHAR(150) NOT NULL,
        description         TEXT,
        status              ENUM('To do','In Progress','Review','Done','Approved','Submitted') DEFAULT 'To do',
        priority            ENUM('Low','Medium','High','Critical') DEFAULT 'Medium',
        assigneeEmail       VARCHAR(100),
        department          VARCHAR(50),
        dueDate             DATE,
        visibleDepartments  VARCHAR(255) DEFAULT NULL,
        created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    // Add visibleDepartments to existing installs
    $conn->query("ALTER TABLE tasks ADD COLUMN IF NOT EXISTS visibleDepartments VARCHAR(255) DEFAULT NULL");
    // Fix status ENUM to match application values
    $conn->query("ALTER TABLE tasks MODIFY COLUMN status ENUM('To do','In Progress','Review','Done','Approved','Submitted') DEFAULT 'To do'");

    $conn->query("CREATE TABLE IF NOT EXISTS meetings (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        title        VARCHAR(150) NOT NULL,
        startTime    DATETIME     NOT NULL,
        endTime      DATETIME     NOT NULL,
        hostEmail    VARCHAR(100) NOT NULL,
        type         ENUM('Video','Voice','In-Person') DEFAULT 'Video',
        participants TEXT,
        created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS leave_request (
        id             INT AUTO_INCREMENT PRIMARY KEY,
        requesterEmail VARCHAR(100) NOT NULL,
        type           ENUM('Annual','Sick','Unpaid','Other') NOT NULL,
        startDate      DATE NOT NULL,
        endDate        DATE NOT NULL,
        reason         TEXT,
        status         ENUM('Pending','Approved','Rejected') DEFAULT 'Pending',
        created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS onboarding_checklists (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        user_id         INT NOT NULL,
        created_by      INT DEFAULT NULL,
        checklist_items JSON,
        notes           TEXT,
        completed_at    DATETIME DEFAULT NULL,
        created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS audit_log (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        user_id    INT DEFAULT NULL,
        action     VARCHAR(100) NOT NULL,
        module     VARCHAR(80)  DEFAULT NULL,
        ref_id     INT          DEFAULT NULL,
        details    TEXT,
        ip_address VARCHAR(45)  DEFAULT NULL,
        created_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS user_permissions (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        user_id     INT NOT NULL,
        module      VARCHAR(80) NOT NULL,
        can_view    TINYINT(1) DEFAULT 0,
        can_create  TINYINT(1) DEFAULT 0,
        can_edit    TINYINT(1) DEFAULT 0,
        can_delete  TINYINT(1) DEFAULT 0,
        can_approve TINYINT(1) DEFAULT 0,
        granted_by  INT DEFAULT NULL,
        granted_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_user_module (user_id, module)
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS system_settings (
        setting_key   VARCHAR(80) PRIMARY KEY,
        setting_value TEXT,
        updated_by    INT DEFAULT NULL,
        updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS departments (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        name        VARCHAR(100) UNIQUE NOT NULL,
        description TEXT,
        created_by  INT DEFAULT NULL,
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS notifications (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        user_id    INT  NOT NULL,
        title      VARCHAR(200) DEFAULT NULL,
        body       TEXT DEFAULT NULL,
        message    TEXT DEFAULT NULL,
        type       VARCHAR(50)  DEFAULT 'info',
        is_read    TINYINT(1)   DEFAULT 0,
        created_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
    )");
    // Add columns to existing installs that only have the old schema
    $conn->query("ALTER TABLE notifications ADD COLUMN IF NOT EXISTS title   VARCHAR(200) DEFAULT NULL");
    $conn->query("ALTER TABLE notifications ADD COLUMN IF NOT EXISTS body    TEXT DEFAULT NULL");
    $conn->query("ALTER TABLE notifications ADD COLUMN IF NOT EXISTS type    VARCHAR(50)  DEFAULT 'info'");

    // Seed default admin if no users exist
    $count = (int)$conn->query("SELECT COUNT(*) AS c FROM users")->fetch_assoc()['c'];
    if ($count === 0) {
        $adminHash = password_hash('Admin@1234', PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT INTO users (name, email, password, role, department, status)
                                VALUES (?, ?, ?, 'Admin', 'Management', 'Online')");
        $stmt->bind_param('sss', $name, $email, $adminHash);
        $name  = 'System Admin';
        $email = 'admin@corp.com';
        $stmt->execute();
    }

    // ── Chat / Messaging tables ──────────────────────────────────
    $conn->query("CREATE TABLE IF NOT EXISTS channels (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        name         VARCHAR(150) NOT NULL,
        description  TEXT DEFAULT NULL,
        channel_type ENUM('Public','Private','Direct') DEFAULT 'Public',
        department   VARCHAR(80)  DEFAULT NULL,
        created_by   INT          DEFAULT NULL,
        is_archived  TINYINT(1)   DEFAULT 0,
        created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $conn->query("CREATE TABLE IF NOT EXISTS channel_members (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        channel_id   INT NOT NULL,
        user_id      INT NOT NULL,
        role         ENUM('admin','member') DEFAULT 'member',
        last_read_at DATETIME DEFAULT NULL,
        joined_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_member (channel_id, user_id),
        INDEX (user_id)
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS chats_messages (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT NOT NULL,
        sender_id       INT NOT NULL,
        message         TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
        reply_to        INT DEFAULT NULL,
        is_edited       TINYINT(1) DEFAULT 0,
        is_deleted      TINYINT(1) DEFAULT 0,
        created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX (conversation_id),
        INDEX (sender_id)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $conn->query("CREATE TABLE IF NOT EXISTS message_reactions (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        message_id INT NOT NULL,
        user_id    INT NOT NULL,
        emoji      VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_reaction (message_id, user_id, emoji),
        INDEX (message_id)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $conn->query("CREATE TABLE IF NOT EXISTS user_status (
        user_id   INT PRIMARY KEY,
        status    ENUM('online','away','busy','offline') DEFAULT 'offline',
        last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");

    // Seed default General channel if none exist
    $chCount = (int)$conn->query("SELECT COUNT(*) AS c FROM channels")->fetch_assoc()['c'];
    if ($chCount === 0) {
        $conn->query("INSERT INTO channels (name, description, channel_type) VALUES
            ('general',   'Company-wide announcements and news', 'Public'),
            ('random',    'Non-work banter and fun stuff',       'Public'),
            ('it-support','IT help and support requests',        'Public')");
        // Add all existing users to the default channels
        $channelIds = [];
        $r = $conn->query("SELECT id FROM channels WHERE channel_type='Public'");
        while ($row = $r->fetch_assoc()) $channelIds[] = $row['id'];
        $users = $conn->query("SELECT id FROM users WHERE is_active=1")->fetch_all(MYSQLI_ASSOC);
        foreach ($users as $u) {
            foreach ($channelIds as $cid) {
                $conn->query("INSERT IGNORE INTO channel_members (channel_id, user_id) VALUES ($cid, {$u['id']})");
            }
        }
    }

    // Record migration version
    $vCount = (int)$conn->query("SELECT COUNT(*) AS c FROM db_version")->fetch_assoc()['c'];
    if ($vCount === 0) {
        $conn->query("INSERT INTO db_version (version) VALUES (5)");
    } else {
        $conn->query("UPDATE db_version SET version = 5");
    }
}
