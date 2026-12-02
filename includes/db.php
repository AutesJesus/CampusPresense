<?php
    $dbHost = getenv('CAMPUSPRESENSE_DB_HOST') ?: '127.0.0.1';
    $dbUser = getenv('CAMPUSPRESENSE_DB_USER') ?: 'root';
    $dbPass = getenv('CAMPUSPRESENSE_DB_PASSWORD') ?: '';
    $dbName = getenv('CAMPUSPRESENSE_DB_NAME') ?: 'campus_presense';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli($dbHost, $dbUser, $dbPass);
    $conn->set_charset('utf8mb4');
    $conn->query("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $conn->select_db($dbName);

    // One clock for PHP and MySQL: the campus's local time (CAMPUSPRESENSE_TIMEZONE, default Asia/Manila).
    // Cloud servers usually run MySQL on UTC, which made every time on the site 8 hours behind. MySQL is told
    // the same offset for this connection, so NOW() / CURRENT_TIMESTAMP and TIMESTAMP columns (stored in UTC
    // inside MySQL) all read in local time, old rows included.
    $appTimezone = getenv('CAMPUSPRESENSE_TIMEZONE') ?: 'Asia/Manila';
    if (!in_array($appTimezone, timezone_identifiers_list(), true)) $appTimezone = 'Asia/Manila';
    date_default_timezone_set($appTimezone);
    $conn->query("SET time_zone = '" . (new DateTimeImmutable('now'))->format('P') . "'");

    $conn->query("
        CREATE TABLE IF NOT EXISTS admins (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            first_name VARCHAR(80) NOT NULL,
            last_name VARCHAR(80) NOT NULL,
            middle_name VARCHAR(80) NULL,
            has_middle_name TINYINT(1) NOT NULL DEFAULT 1,
            email VARCHAR(120) NOT NULL,
            phone VARCHAR(30) NOT NULL,
            department_course VARCHAR(150) NOT NULL,
            year_level TINYINT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB
    ");

    $adminColumnsResult = $conn->query('SHOW COLUMNS FROM admins');
    $adminColumns = [];
    while ($column = $adminColumnsResult->fetch_assoc()) {
        $adminColumns[$column['Field']] = true;
    }
    if (!isset($adminColumns['first_name'])) {
        $conn->query('ALTER TABLE admins ADD COLUMN first_name VARCHAR(80) NULL');
    }
    if (!isset($adminColumns['last_name'])) {
        $conn->query('ALTER TABLE admins ADD COLUMN last_name VARCHAR(80) NULL');
    }
    if (!isset($adminColumns['email'])) {
        $conn->query('ALTER TABLE admins ADD COLUMN email VARCHAR(120) NULL');
    }
    if (!isset($adminColumns['profile_picture'])) {
        $conn->query('ALTER TABLE admins ADD COLUMN profile_picture VARCHAR(255) NULL');
    }
    if (!isset($adminColumns['cover_picture'])) {
        $conn->query('ALTER TABLE admins ADD COLUMN cover_picture VARCHAR(255) NULL');
    }
    if (!isset($adminColumns['ui_theme'])) {
        $conn->query("ALTER TABLE admins ADD COLUMN ui_theme VARCHAR(10) NOT NULL DEFAULT 'light'");
    }
    // Two-step sign-in: a code emailed after the password (admin/verify_login.php).
    if (!isset($adminColumns['email_2fa_enabled'])) {
        $conn->query('ALTER TABLE admins ADD COLUMN email_2fa_enabled TINYINT(1) NOT NULL DEFAULT 0');
    }
    $mustChangePasswordColumnWasAdded = !isset($adminColumns['must_change_password']);
    if ($mustChangePasswordColumnWasAdded) {
        $conn->query('ALTER TABLE admins ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0');
    }
    // Email is contact information, not an account identity. Preserve lookups while allowing shared addresses.
    foreach (['users', 'admins'] as $emailTable) {
        $emailIndexes = [];
        foreach ($conn->query("SHOW INDEX FROM `{$emailTable}`")->fetch_all(MYSQLI_ASSOC) as $index) {
            $emailIndexes[$index['Key_name']]['columns'][(int) $index['Seq_in_index']] = $index['Column_name'];
            $emailIndexes[$index['Key_name']]['unique'] = (int) $index['Non_unique'] === 0;
        }
        $emailIndexName = 'idx_' . $emailTable . '_email';
        $hasSharedEmailIndex = isset($emailIndexes[$emailIndexName]) && !$emailIndexes[$emailIndexName]['unique'];
        foreach ($emailIndexes as $indexName => $index) {
            if ($index['unique'] && array_values($index['columns']) === ['email']) {
                $safeIndexName = str_replace('`', '``', $indexName);
                $conn->query("ALTER TABLE `{$emailTable}` DROP INDEX `{$safeIndexName}`");
            }
        }
        if (!$hasSharedEmailIndex) $conn->query("CREATE INDEX `{$emailIndexName}` ON `{$emailTable}` (email)");
    }

    // Add these fields to existing installations as well as new databases.
    $userColumns = $conn->query("SHOW COLUMNS FROM users");
    $existingColumns = [];
    while ($column = $userColumns->fetch_assoc()) {
        $existingColumns[$column['Field']] = true;
    }
    // When the phone app last asked this person about being named in the credits (asked once).
    if (!isset($existingColumns['credit_prompted_at'])) {
        $conn->query('ALTER TABLE users ADD COLUMN credit_prompted_at DATETIME NULL');
    }
    if (!isset($existingColumns['rfid_number'])) {
        $conn->query('ALTER TABLE users ADD COLUMN rfid_number VARCHAR(64) NULL');
    }
    if (!isset($existingColumns['year_level'])) {
        $conn->query('ALTER TABLE users ADD COLUMN year_level TINYINT UNSIGNED NULL AFTER department_course');
    }
    if (!isset($existingColumns['rfid_supported'])) {
        $conn->query('ALTER TABLE users ADD COLUMN rfid_supported TINYINT(1) NOT NULL DEFAULT 1');
    }
    if (!isset($existingColumns['profile_picture'])) {
        $conn->query('ALTER TABLE users ADD COLUMN profile_picture VARCHAR(255) NULL');
    }
    if (!isset($existingColumns['cover_picture'])) {
        $conn->query('ALTER TABLE users ADD COLUMN cover_picture VARCHAR(255) NULL');
    }
    if (!isset($existingColumns['is_banned'])) {
        $conn->query('ALTER TABLE users ADD COLUMN is_banned TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!isset($existingColumns['is_flagged'])) {
        $conn->query('ALTER TABLE users ADD COLUMN is_flagged TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!isset($existingColumns['flag_note'])) {
        $conn->query('ALTER TABLE users ADD COLUMN flag_note VARCHAR(255) NULL');
    }
    if (!isset($existingColumns['deleted_at'])) {
        $conn->query('ALTER TABLE users ADD COLUMN deleted_at TIMESTAMP NULL');
    }
    if (!isset($existingColumns['ui_theme'])) {
        $conn->query("ALTER TABLE users ADD COLUMN ui_theme VARCHAR(10) NOT NULL DEFAULT ''");
    }
    // Off unless the person turns it on (emergencies are texted regardless: campus_alerts.php).
    if (!isset($existingColumns['receive_sms_notifications'])) {
        $conn->query('ALTER TABLE users ADD COLUMN receive_sms_notifications TINYINT(1) NOT NULL DEFAULT 0');
    }
    // Phone app push notifications (Firebase): on unless the person turns them off (emergencies always push).
    if (!isset($existingColumns['receive_push_notifications'])) {
        $conn->query('ALTER TABLE users ADD COLUMN receive_push_notifications TINYINT(1) NOT NULL DEFAULT 1');
    }
    if (!isset($existingColumns['receive_email_notifications'])) {
        $conn->query('ALTER TABLE users ADD COLUMN receive_email_notifications TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!isset($existingColumns['email_2fa_enabled'])) {
        $conn->query('ALTER TABLE users ADD COLUMN email_2fa_enabled TINYINT(1) NOT NULL DEFAULT 0');
    }
    // The phone app's last inside / outside check when it opened, and its result or why it didn't count
    // ("too rough ±1200 m", "location off"): shown to Admins in Map Studio's In / out view. Never a location.
    if (!isset($existingColumns['presence_check_at'])) {
        $conn->query('ALTER TABLE users ADD COLUMN presence_check_at DATETIME NULL, ADD COLUMN presence_check_note VARCHAR(80) NULL');
    }
    // Where on campus the phone last was, for Occupancy: which mapped building and which ~25 m square (never
    // coordinates). Only the latest, only while inside the fence; cleared when outside (includes/presence.php).
    if (!isset($existingColumns['presence_area_at'])) {
        $conn->query('ALTER TABLE users ADD COLUMN presence_building_id INT UNSIGNED NULL, ADD COLUMN presence_cell VARCHAR(16) NULL, ADD COLUMN presence_area_at DATETIME NULL');
    }
    // A new building / square the phone reported once: it only replaces the kept one when the next reading agrees,
    // so GPS jitter doesn't hop people between squares or buildings (presence_area_update).
    if (!isset($existingColumns['presence_area_pending'])) {
        $conn->query('ALTER TABLE users ADD COLUMN presence_area_pending VARCHAR(40) NULL');
    }
    // When this person turned on "Count me on campus" with their account linked (null = off, or anonymous only).
    if (!isset($existingColumns['presence_linked_at'])) {
        $conn->query('ALTER TABLE users ADD COLUMN presence_linked_at DATETIME NULL');
    }
    if (!isset($existingColumns['email_verified_at'])) {
        $conn->query('ALTER TABLE users ADD COLUMN email_verified_at TIMESTAMP NULL');
    }
    // Accounts an admin adds (User Management) start with a temporary password the person must change first.
    if (!isset($existingColumns['must_change_password'])) {
        $conn->query('ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0');
    }
    // Sex (male / female / prefer_not, null = not given) and the free text for "Other" assistance; the assistance
    // choices themselves are rows in user_accessibility (includes/accessibility.php).
    if (!isset($existingColumns['sex'])) {
        $conn->query('ALTER TABLE users ADD COLUMN sex VARCHAR(12) NULL, ADD COLUMN assistance_other VARCHAR(120) NULL, ADD COLUMN accessibility_updated_at DATETIME NULL');
    }
    if (!isset($existingColumns['account_role'])) {
        $conn->query("ALTER TABLE users ADD COLUMN account_role VARCHAR(24) NOT NULL DEFAULT 'student'");
    }
    if (!isset($existingColumns['requested_role'])) {
        $conn->query("ALTER TABLE users ADD COLUMN requested_role VARCHAR(24) NOT NULL DEFAULT 'student'");
    }
    if (!isset($existingColumns['role_request_status'])) {
        $conn->query("ALTER TABLE users ADD COLUMN role_request_status VARCHAR(20) NOT NULL DEFAULT 'approved'");
    }
    $rfidIndex = $conn->query("SHOW INDEX FROM users WHERE Key_name = 'users_rfid_number_unique'");
    if ($rfidIndex->num_rows === 0) {
        $conn->query('CREATE UNIQUE INDEX users_rfid_number_unique ON users (rfid_number)');
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS rfid_scans (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NULL,
            rfid_number VARCHAR(64) NOT NULL,
            result VARCHAR(20) NOT NULL,
            scanned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_rfid_scans_scanned_at (scanned_at),
            CONSTRAINT fk_rfid_scans_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ");
    $conn->query("CREATE TABLE IF NOT EXISTS temporary_rfid_profiles (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        rfid_number VARCHAR(64) NOT NULL UNIQUE,
        full_name VARCHAR(200) NOT NULL,
        student_id VARCHAR(30) NOT NULL,
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
    if (!$conn->query("SHOW COLUMNS FROM temporary_rfid_profiles LIKE 'profile_picture'")->num_rows) {
        $conn->query('ALTER TABLE temporary_rfid_profiles ADD COLUMN profile_picture VARCHAR(255) NULL');
    }
    // Course, year level and sex, asked when staff add a temporary user (RFID only, no sign-in).
    if (!$conn->query("SHOW COLUMNS FROM temporary_rfid_profiles LIKE 'course'")->num_rows) {
        $conn->query('ALTER TABLE temporary_rfid_profiles ADD COLUMN course VARCHAR(150) NULL, ADD COLUMN year_level TINYINT UNSIGNED NULL, ADD COLUMN sex VARCHAR(12) NULL');
    }
    $scanColumnsResult = $conn->query('SHOW COLUMNS FROM rfid_scans');
    $scanColumns = [];
    while ($column = $scanColumnsResult->fetch_assoc()) {
        $scanColumns[$column['Field']] = true;
    }
    if (!isset($scanColumns['reader_location'])) {
        $conn->query("ALTER TABLE rfid_scans ADD COLUMN reader_location VARCHAR(120) NULL DEFAULT 'Main Gate'");
    }
    if (!isset($scanColumns['temporary_profile_id'])) {
        $conn->query('ALTER TABLE rfid_scans ADD COLUMN temporary_profile_id INT UNSIGNED NULL, ADD INDEX idx_scan_temporary (temporary_profile_id, scanned_at)');
    }
    if (!isset($scanColumns['direction'])) {
        $conn->query("ALTER TABLE rfid_scans ADD COLUMN direction VARCHAR(8) NULL AFTER result");
    }
    if (!isset($scanColumns['scanned_by_admin_id'])) {
        $conn->query('ALTER TABLE rfid_scans ADD COLUMN scanned_by_admin_id INT UNSIGNED NULL');
    }
    if (!isset($scanColumns['processing_duration_ms'])) {
        $conn->query('ALTER TABLE rfid_scans ADD COLUMN processing_duration_ms DECIMAL(10,2) NULL');
    }
    // Data-cleaning mark for analysis only (e.g. 'repeat_tap_6_10s': same card tapped again 6-10 s later). The tap is kept.
    if (!isset($scanColumns['review_flag'])) {
        $conn->query('ALTER TABLE rfid_scans ADD COLUMN review_flag VARCHAR(40) NULL DEFAULT NULL');
    }
    // Offline scanner: each tap has an ID made on the device, so a tap sent twice is saved once; synced_at is when it arrived.
    if (!isset($scanColumns['client_uuid'])) {
        $conn->query('ALTER TABLE rfid_scans ADD COLUMN client_uuid CHAR(36) NULL, ADD COLUMN synced_at DATETIME NULL, ADD UNIQUE KEY uq_rfid_scans_client_uuid (client_uuid)');
    }
    // Speed of offline scanning, for Analytics: how long saving the tap on the device took, and how long the
    // server took to save it when it synced. Live taps that carry a device ID aren't syncs (synced_at stays empty).
    if (!isset($scanColumns['device_save_ms'])) {
        $conn->query('ALTER TABLE rfid_scans ADD COLUMN device_save_ms DECIMAL(10,2) NULL, ADD COLUMN sync_server_ms DECIMAL(10,2) NULL');
        $conn->query('UPDATE rfid_scans SET synced_at = NULL WHERE client_uuid IS NOT NULL AND processing_duration_ms IS NOT NULL');
    }
    // 'card' = a tap at a scanner; 'phone' = an entry or exit the phone app saw (no tap): "Last seen outside (phone)".
    // Phone rows count for attendance and on-campus status, not for gate traffic (see includes/presence.php).
    if (!isset($scanColumns['source'])) {
        $conn->query("ALTER TABLE rfid_scans ADD COLUMN source VARCHAR(8) NOT NULL DEFAULT 'card'");
    }
    $scanRfidIndex = $conn->query("SHOW INDEX FROM rfid_scans WHERE Key_name = 'idx_rfid_scans_rfid_time'");
    if ($scanRfidIndex->num_rows === 0) {
        $conn->query('CREATE INDEX idx_rfid_scans_rfid_time ON rfid_scans (rfid_number, scanned_at)');
    }
    $scanAdminConstraint = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'rfid_scans' AND CONSTRAINT_NAME = 'fk_rfid_scans_admin'");
    if ($scanAdminConstraint->num_rows === 0) {
        $conn->query('ALTER TABLE rfid_scans ADD CONSTRAINT fk_rfid_scans_admin FOREIGN KEY (scanned_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL');
    }

    $conn->query("CREATE TABLE IF NOT EXISTS security_reports (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NULL,
        scan_id BIGINT UNSIGNED NULL,
        report_type VARCHAR(32) NOT NULL,
        rfid_number VARCHAR(64) NULL,
        details TEXT NOT NULL,
        lost_date DATE NULL,
        card_disabled TINYINT(1) NOT NULL DEFAULT 0,
        recovered_at TIMESTAMP NULL,
        replacement_rfid_number VARCHAR(64) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'open',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        resolved_at TIMESTAMP NULL,
        INDEX idx_security_reports_status_created (status, created_at),
        CONSTRAINT fk_security_reports_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $reportColumnsResult = $conn->query('SHOW COLUMNS FROM security_reports');
    $reportColumns = [];
    while ($column = $reportColumnsResult->fetch_assoc()) {
        $reportColumns[$column['Field']] = true;
    }
    if (!isset($reportColumns['scan_id'])) {
        $conn->query('ALTER TABLE security_reports ADD COLUMN scan_id BIGINT UNSIGNED NULL AFTER user_id');
    }
    if (!isset($reportColumns['lost_date'])) {
        $conn->query('ALTER TABLE security_reports ADD COLUMN lost_date DATE NULL AFTER details');
    }
    if (!isset($reportColumns['card_disabled'])) {
        $conn->query('ALTER TABLE security_reports ADD COLUMN card_disabled TINYINT(1) NOT NULL DEFAULT 0 AFTER lost_date');
    }
    if (!isset($reportColumns['recovered_at'])) {
        $conn->query('ALTER TABLE security_reports ADD COLUMN recovered_at TIMESTAMP NULL AFTER card_disabled');
    }
    if (!isset($reportColumns['replacement_rfid_number'])) {
        $conn->query('ALTER TABLE security_reports ADD COLUMN replacement_rfid_number VARCHAR(64) NULL AFTER recovered_at');
    }
    if (!isset($reportColumns['admin_note'])) {
        $conn->query('ALTER TABLE security_reports ADD COLUMN admin_note TEXT NULL AFTER status');
    }
    if (!isset($reportColumns['resolved_by_admin_id'])) {
        $conn->query('ALTER TABLE security_reports ADD COLUMN resolved_by_admin_id INT UNSIGNED NULL AFTER resolved_at');
    }
    $lostRfidIndex = $conn->query("SHOW INDEX FROM security_reports WHERE Key_name = 'idx_security_reports_rfid_type_created'");
    if ($lostRfidIndex->num_rows === 0) {
        $conn->query('CREATE INDEX idx_security_reports_rfid_type_created ON security_reports (rfid_number, report_type, created_at, id)');
    }

    $conn->query("CREATE TABLE IF NOT EXISTS admin_audit_logs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        admin_id INT UNSIGNED NULL,
        action VARCHAR(80) NOT NULL,
        entity_type VARCHAR(40) NOT NULL,
        entity_id BIGINT UNSIGNED NULL,
        details JSON NULL,
        ip_address VARCHAR(45) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_admin_audit_created (created_at),
        INDEX idx_admin_audit_entity (entity_type, entity_id),
        CONSTRAINT fk_admin_audit_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS admin_notification_dismissals (
        admin_id INT UNSIGNED NOT NULL,
        notification_type VARCHAR(24) NOT NULL,
        entity_id BIGINT UNSIGNED NOT NULL,
        dismissed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (admin_id, notification_type, entity_id),
        INDEX idx_admin_notification_dismissed (admin_id, dismissed_at)
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS authentication_attempts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_type VARCHAR(12) NOT NULL,
        username VARCHAR(50) NOT NULL,
        ip_address VARCHAR(45) NOT NULL,
        succeeded TINYINT(1) NOT NULL DEFAULT 0,
        attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_auth_attempt_limit (account_type, username, ip_address, succeeded, attempted_at)
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS user_email_challenges (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        purpose VARCHAR(24) NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_email_challenge (user_id, purpose, created_at),
        CONSTRAINT fk_user_email_challenge_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    // Concerns (support tickets) sent from the Hotlines page to one office, and their replies (includes/tickets.php).
    $conn->query("CREATE TABLE IF NOT EXISTS support_tickets (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        team VARCHAR(16) NOT NULL,
        category VARCHAR(32) NOT NULL,
        subject VARCHAR(120) NOT NULL,
        message TEXT NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'open',
        handled_by_admin_id INT UNSIGNED NULL,
        staff_unread TINYINT(1) NOT NULL DEFAULT 0,
        user_unread TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME NULL,
        INDEX idx_support_tickets_team (team, status, updated_at),
        INDEX idx_support_tickets_user (user_id, created_at),
        CONSTRAINT fk_support_tickets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_support_tickets_handler FOREIGN KEY (handled_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS support_ticket_replies (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ticket_id INT UNSIGNED NOT NULL,
        author_type VARCHAR(8) NOT NULL,
        admin_id INT UNSIGNED NULL,
        body TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_support_ticket_replies_ticket (ticket_id, id),
        CONSTRAINT fk_support_ticket_replies_ticket FOREIGN KEY (ticket_id) REFERENCES support_tickets(id) ON DELETE CASCADE,
        CONSTRAINT fk_support_ticket_replies_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    // The same for staff accounts: sign-in codes and the code that confirms turning two-step sign-in on.
    $conn->query("CREATE TABLE IF NOT EXISTS admin_email_challenges (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        admin_id INT UNSIGNED NOT NULL,
        purpose VARCHAR(24) NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_admin_email_challenge (admin_id, purpose, created_at),
        CONSTRAINT fk_admin_email_challenge_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS password_reset_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        used_at TIMESTAMP NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_password_reset_user (user_id, expires_at),
        CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS campus_announcements (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        admin_id INT UNSIGNED NULL,
        title VARCHAR(160) NOT NULL,
        message TEXT NOT NULL,
        recipient_count INT UNSIGNED NOT NULL DEFAULT 0,
        sent_count INT UNSIGNED NOT NULL DEFAULT 0,
        failed_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_campus_announcement_created (created_at),
        CONSTRAINT fk_campus_announcement_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $announcementColumnsResult = $conn->query('SHOW COLUMNS FROM campus_announcements');
    $announcementColumns = [];
    while ($column = $announcementColumnsResult->fetch_assoc()) {
        $announcementColumns[$column['Field']] = true;
    }
    if (!isset($announcementColumns['recipient_role'])) {
        $conn->query("ALTER TABLE campus_announcements ADD COLUMN recipient_role VARCHAR(24) NOT NULL DEFAULT 'all' AFTER message");
    }
    if (!isset($announcementColumns['alert_type'])) {
        $conn->query("ALTER TABLE campus_announcements ADD COLUMN alert_type VARCHAR(20) NOT NULL DEFAULT 'announcement' AFTER message");
    }
    if (!isset($announcementColumns['location_scope'])) {
        $conn->query("ALTER TABLE campus_announcements ADD COLUMN location_scope VARCHAR(20) NOT NULL DEFAULT 'all' AFTER recipient_role");
    }
    if (!isset($announcementColumns['app_count'])) {
        $conn->query('ALTER TABLE campus_announcements ADD COLUMN app_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER location_scope');
    }
    // Text messages (SMS) per alert: how many numbers, and how many the gateway accepted or refused.
    if (!isset($announcementColumns['sms_count'])) {
        $conn->query('ALTER TABLE campus_announcements ADD COLUMN sms_count INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN sms_sent INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN sms_failed INT UNSIGNED NOT NULL DEFAULT 0');
    }
    // Delivery speed for Analytics: milliseconds from pressing Send until the alert was in the app, the last
    // email went out, and the texts were handed to the phone gateway. Then, from the gateway's reports, how many
    // texts reached phones and how long (seconds) until they left the phone and reached the last phone.
    // sms_track holds the gateway's message IDs while those reports are still being collected.
    if (!isset($announcementColumns['app_ms'])) {
        $conn->query('ALTER TABLE campus_announcements ADD COLUMN app_ms INT UNSIGNED NULL, ADD COLUMN email_ms INT UNSIGNED NULL, ADD COLUMN sms_ms INT UNSIGNED NULL,
            ADD COLUMN sms_track TEXT NULL, ADD COLUMN sms_reached INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN sms_lost INT UNSIGNED NOT NULL DEFAULT 0,
            ADD COLUMN sms_out_seconds INT UNSIGNED NULL, ADD COLUMN sms_reach_seconds INT UNSIGNED NULL, ADD COLUMN sms_checked_at DATETIME NULL');
    }
    // Push notifications to the phone app: app installs the alert went to, how many Firebase took, and ms until done.
    if (!isset($announcementColumns['push_count'])) {
        $conn->query('ALTER TABLE campus_announcements ADD COLUMN push_count INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN push_sent INT UNSIGNED NOT NULL DEFAULT 0,
            ADD COLUMN push_failed INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN push_ms INT UNSIGNED NULL');
    }

    // "Custom" alert audiences: the filters or picked people (JSON, see alert_custom_parse) and a short description.
    if (!isset($announcementColumns['audience_custom'])) {
        $conn->query('ALTER TABLE campus_announcements ADD COLUMN audience_custom TEXT NULL AFTER location_scope, ADD COLUMN audience_label VARCHAR(255) NULL AFTER audience_custom');
    }

    // In-app notifications shown in the user portal's bell and Notifications page.
    $conn->query("CREATE TABLE IF NOT EXISTS user_notifications (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        category VARCHAR(20) NOT NULL,
        tone VARCHAR(20) NOT NULL DEFAULT 'info',
        title VARCHAR(200) NOT NULL,
        body TEXT NULL,
        link VARCHAR(255) NULL,
        announcement_id BIGINT UNSIGNED NULL,
        read_at TIMESTAMP NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_notifications_feed (user_id, created_at),
        INDEX idx_user_notifications_unread (user_id, read_at),
        CONSTRAINT fk_user_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    // Alert timing for Analytics: seen_at = first shown in the notification list or bell, opened_at = first clicked.
    // "Mark all as read" sets neither, so it never counts as having seen or opened anything.
    $notificationColumns = [];
    foreach ($conn->query('SHOW COLUMNS FROM user_notifications')->fetch_all(MYSQLI_ASSOC) as $column) $notificationColumns[$column['Field']] = true;
    if (!isset($notificationColumns['seen_at'])) $conn->query('ALTER TABLE user_notifications ADD COLUMN seen_at DATETIME NULL, ADD COLUMN opened_at DATETIME NULL');

    $conn->query("CREATE TABLE IF NOT EXISTS campus_geofences (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        south_lat DECIMAL(10,7) NULL,
        west_lng DECIMAL(10,7) NULL,
        north_lat DECIMAL(10,7) NULL,
        east_lng DECIMAL(10,7) NULL,
        updated_by_admin_id INT UNSIGNED NULL,
        pathway_geojson JSON NULL,
        osm_features_geojson JSON NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_campus_geofence_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $geofenceColumnsResult = $conn->query('SHOW COLUMNS FROM campus_geofences');
    $geofenceColumns = [];
    while ($column = $geofenceColumnsResult->fetch_assoc()) {
        $geofenceColumns[$column['Field']] = $column;
    }
    if (!isset($geofenceColumns['boundary_geojson'])) {
        $conn->query('ALTER TABLE campus_geofences ADD COLUMN boundary_geojson JSON NULL AFTER east_lng');
        $legacyGeofences = $conn->query('SELECT id, south_lat, west_lng, north_lat, east_lng FROM campus_geofences WHERE south_lat IS NOT NULL AND west_lng IS NOT NULL AND north_lat IS NOT NULL AND east_lng IS NOT NULL');
        $migrateLegacyFence = $conn->prepare('UPDATE campus_geofences SET boundary_geojson = ? WHERE id = ?');
        while ($legacyFence = $legacyGeofences->fetch_assoc()) {
            $south = (float) $legacyFence['south_lat']; $west = (float) $legacyFence['west_lng']; $north = (float) $legacyFence['north_lat']; $east = (float) $legacyFence['east_lng'];
            $legacyGeoJson = json_encode(['type' => 'Polygon', 'coordinates' => [[[$west, $south], [$east, $south], [$east, $north], [$west, $north], [$west, $south]]]], JSON_UNESCAPED_SLASHES);
            $legacyId = (int) $legacyFence['id'];
            $migrateLegacyFence->bind_param('si', $legacyGeoJson, $legacyId);
            $migrateLegacyFence->execute();
        }
        $migrateLegacyFence->close();
    }
    if (!isset($geofenceColumns['pathway_geojson'])) {
        $conn->query('ALTER TABLE campus_geofences ADD COLUMN pathway_geojson JSON NULL AFTER boundary_geojson');
    }
    if (!isset($geofenceColumns['osm_features_geojson'])) {
        $conn->query('ALTER TABLE campus_geofences ADD COLUMN osm_features_geojson JSON NULL AFTER pathway_geojson');
    }
    foreach (['south_lat', 'west_lng', 'north_lat', 'east_lng'] as $geofenceCoordinateColumn) {
        if (isset($geofenceColumns[$geofenceCoordinateColumn]) && $geofenceColumns[$geofenceCoordinateColumn]['Null'] !== 'YES') {
            $conn->query('ALTER TABLE campus_geofences MODIFY COLUMN ' . $geofenceCoordinateColumn . ' DECIMAL(10,7) NULL');
        }
    }

    // Emergency map: safety places, temporary danger areas and campus-wide emergency mode.
    $conn->query("CREATE TABLE IF NOT EXISTS campus_map_markers (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        marker_type VARCHAR(20) NOT NULL,
        name VARCHAR(120) NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'open',
        lat DECIMAL(10,7) NOT NULL,
        lng DECIMAL(10,7) NOT NULL,
        capacity INT UNSIGNED NULL,
        contact VARCHAR(120) NOT NULL DEFAULT '',
        description VARCHAR(500) NOT NULL DEFAULT '',
        is_public TINYINT(1) NOT NULL DEFAULT 1,
        updated_by_admin_id INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_campus_map_markers_type (marker_type),
        CONSTRAINT fk_campus_map_markers_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS campus_hazard_zones (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        hazard_type VARCHAR(20) NOT NULL,
        name VARCHAR(120) NOT NULL,
        note VARCHAR(500) NOT NULL DEFAULT '',
        geometry_geojson JSON NOT NULL,
        created_by_admin_id INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_campus_hazard_zones_admin FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $conn->query("CREATE TABLE IF NOT EXISTS campus_emergency_state (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        is_active TINYINT(1) NOT NULL DEFAULT 0,
        message VARCHAR(255) NOT NULL DEFAULT '',
        started_at TIMESTAMP NULL,
        updated_by_admin_id INT UNSIGNED NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_campus_emergency_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $emergencyColumns = [];
    $emergencyColumnsResult = $conn->query('SHOW COLUMNS FROM campus_emergency_state');
    while ($column = $emergencyColumnsResult->fetch_assoc()) $emergencyColumns[$column['Field']] = true;
    if (!isset($emergencyColumns['preset_name'])) {
        $conn->query('ALTER TABLE campus_emergency_state ADD COLUMN preset_name VARCHAR(80) NULL AFTER started_at');
    }
    if (!isset($emergencyColumns['restore_snapshot_json'])) {
        $conn->query('ALTER TABLE campus_emergency_state ADD COLUMN restore_snapshot_json JSON NULL AFTER preset_name');
    }
    // Saved emergency setups: place statuses and danger areas to put on the map in one step.
    $conn->query("CREATE TABLE IF NOT EXISTS campus_emergency_presets (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        message VARCHAR(255) NOT NULL DEFAULT '',
        notify TINYINT(1) NOT NULL DEFAULT 1,
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        snapshot_json JSON NOT NULL,
        updated_by_admin_id INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_campus_emergency_presets_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    // School ID number (student or employee number): shown to the user and usable to sign in.
    $idNumberColumn = $conn->query("SHOW COLUMNS FROM users LIKE 'id_number'")->fetch_assoc();
    if (!$idNumberColumn) {
        $conn->query('ALTER TABLE users ADD COLUMN id_number VARCHAR(30) NULL AFTER username, ADD UNIQUE KEY uniq_users_id_number (id_number)');
    }
    // Settings changed on the Advanced settings page (sign-in protection, lockdown switches).
    $conn->query("CREATE TABLE IF NOT EXISTS system_settings (
        name VARCHAR(60) NOT NULL PRIMARY KEY,
        value VARCHAR(255) NOT NULL,
        updated_by_admin_id INT UNSIGNED NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_system_settings_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    // Feature use in the user portal (page opens and a few buttons), for the Analytics page. Totals only
    // are ever shown; rows go when the account is deleted.
    $conn->query("CREATE TABLE IF NOT EXISTS usage_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        event VARCHAR(40) NOT NULL,
        user_id INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_usage_events_time (created_at),
        INDEX idx_usage_events_event_time (event, created_at),
        INDEX idx_usage_events_user_time (user_id, created_at),
        CONSTRAINT fk_usage_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    // When and which version of the Terms and Privacy Notice each person accepted at sign-up.
    $termsColumn = $conn->query("SHOW COLUMNS FROM users LIKE 'terms_accepted_at'")->fetch_assoc();
    if (!$termsColumn) {
        $conn->query('ALTER TABLE users ADD COLUMN terms_accepted_at DATETIME NULL, ADD COLUMN terms_version VARCHAR(20) NULL');
    }
    // Sign-in protection looks up failures per account (any address) and per address (any account).
    $attemptIndexes = [];
    $attemptIndexResult = $conn->query('SHOW INDEX FROM authentication_attempts');
    while ($index = $attemptIndexResult->fetch_assoc()) $attemptIndexes[$index['Key_name']] = true;
    if (!isset($attemptIndexes['idx_auth_account_time'])) {
        $conn->query('ALTER TABLE authentication_attempts ADD INDEX idx_auth_account_time (account_type, username, succeeded, attempted_at)');
    }
    if (!isset($attemptIndexes['idx_auth_address_time'])) {
        $conn->query('ALTER TABLE authentication_attempts ADD INDEX idx_auth_address_time (account_type, ip_address, succeeded, attempted_at)');
    }
    // Roles: staff accounts are Admin, Security or DRRM; what each role may do is in role_permissions.
    $staffColumns = [];
    $staffColumnsResult = $conn->query('SHOW COLUMNS FROM admins');
    while ($column = $staffColumnsResult->fetch_assoc()) $staffColumns[$column['Field']] = true;
    if (!isset($staffColumns['role'])) {
        $conn->query("ALTER TABLE admins ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER username");
    }
    if (!isset($staffColumns['is_active'])) {
        $conn->query('ALTER TABLE admins ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER role');
    }
    // A staff account made from an existing student or employee keeps a link to that user.
    if (!isset($staffColumns['linked_user_id'])) {
        $conn->query('ALTER TABLE admins ADD COLUMN linked_user_id INT UNSIGNED NULL AFTER is_active, ADD UNIQUE KEY uniq_admins_linked_user (linked_user_id), ADD CONSTRAINT fk_admins_linked_user FOREIGN KEY (linked_user_id) REFERENCES users(id) ON DELETE SET NULL');
    }
    $conn->query("CREATE TABLE IF NOT EXISTS role_permissions (
        role VARCHAR(20) NOT NULL,
        permission VARCHAR(40) NOT NULL,
        allowed TINYINT(1) NOT NULL DEFAULT 1,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (role, permission)
    ) ENGINE=InnoDB");
    // Buildings for occupancy monitoring: an outline (copied from the map), a capacity and its door readers.
    $conn->query("CREATE TABLE IF NOT EXISTS campus_buildings (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        capacity INT UNSIGNED NOT NULL DEFAULT 0,
        readers_json JSON NULL,
        polygon_geojson JSON NOT NULL,
        updated_by_admin_id INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_campus_buildings_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    // The custom campus map drawn in Map Studio (includes/custom_map.php): one JSON document, saved with a version
    // so two editors can't overwrite each other.
    $conn->query("CREATE TABLE IF NOT EXISTS custom_map (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        doc_json LONGTEXT NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        updated_by_admin_id INT UNSIGNED NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_custom_map_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    // Test checklist (admin/checklist.php): the team's manual test records, one row per scenario, plus the
    // header details ('meta') and each section's notes ('notes:RFID'). Test records only, no personal data.
    $conn->query("CREATE TABLE IF NOT EXISTS test_checklist (
        item VARCHAR(40) NOT NULL PRIMARY KEY,
        data_json TEXT NOT NULL,
        updated_by_admin_id INT UNSIGNED NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_test_checklist_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    // Emergency hotlines kept by admins and shown to users (call, text, copy).
    $conn->query("CREATE TABLE IF NOT EXISTS emergency_hotlines (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        category VARCHAR(20) NOT NULL DEFAULT 'other',
        name VARCHAR(100) NOT NULL,
        number VARCHAR(30) NOT NULL,
        alt_number VARCHAR(30) NOT NULL DEFAULT '',
        note VARCHAR(160) NOT NULL DEFAULT '',
        sms TINYINT(1) NOT NULL DEFAULT 0,
        is_pinned TINYINT(1) NOT NULL DEFAULT 0,
        is_visible TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        updated_by_admin_id INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_emergency_hotlines_admin FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");

    // "Remember me" sign-ins for the user portal (includes/remember.php): only a hash of each device's secret.
    $conn->query("CREATE TABLE IF NOT EXISTS user_remember_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        selector CHAR(24) NOT NULL,
        validator_hash CHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        user_agent VARCHAR(190) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME NULL,
        UNIQUE KEY uq_user_remember_selector (selector),
        INDEX idx_user_remember_user (user_id),
        CONSTRAINT fk_user_remember_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    // Staff "Remember me" (a week, includes/remember.php): same idea, for the admins table.
    $conn->query("CREATE TABLE IF NOT EXISTS admin_remember_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        admin_id INT UNSIGNED NOT NULL,
        selector CHAR(24) NOT NULL,
        validator_hash CHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        user_agent VARCHAR(190) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME NULL,
        UNIQUE KEY uq_admin_remember_selector (selector),
        INDEX idx_admin_remember_admin (admin_id),
        CONSTRAINT fk_admin_remember_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    // Phone app installs that get push notifications (includes/push.php): one Firebase token per install.
    $conn->query("CREATE TABLE IF NOT EXISTS user_push_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        token VARCHAR(512) NOT NULL,
        token_hash CHAR(64) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        last_seen DATETIME NULL,
        UNIQUE KEY uq_user_push_token (token_hash),
        INDEX idx_user_push_user (user_id),
        CONSTRAINT fk_user_push_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    // Phones confirming an alert push arrived (includes/push.php): one row per alert and app install, with the delay.
    $conn->query('CREATE TABLE IF NOT EXISTS push_receipts (
        announcement_id INT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        delay_ms INT UNSIGNED NOT NULL,
        received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (announcement_id, token_hash)
    ) ENGINE=InnoDB');

    // Anonymous on-campus counts from the phone app (includes/presence.php): a daily-changing device
    // fingerprint and when it was last heard. No account, name or location.
    $conn->query('CREATE TABLE IF NOT EXISTS campus_presence (
        device_day CHAR(64) NOT NULL PRIMARY KEY,
        last_seen DATETIME NOT NULL,
        INDEX idx_campus_presence_seen (last_seen)
    ) ENGINE=InnoDB');
    // Inside / outside the campus fence by phone, for people who linked "Count me on campus" to their account.
    // One row per stretch (a new row only when the side changes); never a location. Kept two days.
    $conn->query('CREATE TABLE IF NOT EXISTS user_geo_events (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        inside TINYINT(1) NOT NULL,
        started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_geo_events_user (user_id, started_at),
        INDEX idx_user_geo_events_started (started_at),
        CONSTRAINT fk_user_geo_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    // Accessibility / special assistance (includes/accessibility.php): one row per need (kind 'need': pwd, pregnant,
    // senior, mobility_temp, other, prefer_not) and per type of disability (kind 'pwd'). Indexed by kind and code for
    // counts, e.g. people needing assistance per building on the occupancy and heat maps.
    $conn->query('CREATE TABLE IF NOT EXISTS user_accessibility (
        user_id INT UNSIGNED NOT NULL,
        kind VARCHAR(8) NOT NULL,
        code VARCHAR(24) NOT NULL,
        PRIMARY KEY (user_id, kind, code),
        INDEX idx_user_accessibility_code (kind, code),
        CONSTRAINT fk_user_accessibility_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    // Usability survey (System Usability Scale, see includes/usability.php): one answer per person, latest kept.
    $conn->query('CREATE TABLE IF NOT EXISTS usability_responses (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        respondent_type VARCHAR(8) NOT NULL,
        respondent_id INT UNSIGNED NOT NULL,
        role VARCHAR(20) NOT NULL,
        answers CHAR(10) NOT NULL,
        score DECIMAL(5,2) NOT NULL,
        comment VARCHAR(500) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL,
        UNIQUE KEY uniq_usability_respondent (respondent_type, respondent_id),
        INDEX idx_usability_when (created_at)
    ) ENGINE=InnoDB');
    // Which wording the answers were given to: 1 = the classic SUS (half the statements negative), 2 = all positive.
    if (!$conn->query("SHOW COLUMNS FROM usability_responses LIKE 'version'")->num_rows) {
        $conn->query('ALTER TABLE usability_responses ADD COLUMN version TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER answers');
    }
    // The optional "favourite features" answer: keys of SUS_FEATURES, comma-separated (several can be picked).
    if (!$conn->query("SHOW COLUMNS FROM usability_responses LIKE 'favorite_feature'")->num_rows) {
        $conn->query('ALTER TABLE usability_responses ADD COLUMN favorite_feature VARCHAR(255) NULL AFTER comment');
    } elseif ((int) ($conn->query("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'usability_responses' AND column_name = 'favorite_feature'")->fetch_assoc()['n'] ?? 255) < 255) {
        $conn->query('ALTER TABLE usability_responses MODIFY favorite_feature VARCHAR(255) NULL');
    }

    // Credits on the About page (includes/credits.php): special thanks, and pilot testers who chose to be named.
    $conn->query('CREATE TABLE IF NOT EXISTS credits (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(10) NOT NULL,
        user_id INT UNSIGNED NULL,
        display_name VARCHAR(40) NOT NULL,
        note VARCHAR(80) NULL,
        is_hidden TINYINT(1) NOT NULL DEFAULT 0,
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL,
        UNIQUE KEY uniq_credits_user (user_id),
        INDEX idx_credits_kind (kind, is_hidden),
        CONSTRAINT fk_credits_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
    // Once: take out the placeholder special thanks the first version added (the section now thanks the pilot testers).
    $conn->query("INSERT IGNORE INTO system_settings (name, value) VALUES ('credits.placeholder_removed', '1')");
    if ($conn->affected_rows === 1) $conn->query("DELETE FROM credits WHERE kind = 'special' AND display_name = 'Chu Chu' AND user_id IS NULL");
    // Once: an empty theme means "not chosen yet" (dark in the phone app, light in a browser: user_ui_theme()). The
    // old default stored "light" for everyone, and almost nobody changed it, so those go back to "not chosen".
    $conn->query("INSERT IGNORE INTO system_settings (name, value) VALUES ('users.theme_unset', '1')");
    if ($conn->affected_rows === 1) {
        $conn->query("ALTER TABLE users MODIFY ui_theme VARCHAR(10) NOT NULL DEFAULT ''");
        $conn->query("UPDATE users SET ui_theme = '' WHERE ui_theme = 'light'");
    }
    // Once: text-message alerts start off for new accounts (people turn them on in Profile); existing choices stay.
    $conn->query("INSERT IGNORE INTO system_settings (name, value) VALUES ('users.sms_default_off', '1')");
    if ($conn->affected_rows === 1) {
        $conn->query('ALTER TABLE users MODIFY receive_sms_notifications TINYINT(1) NOT NULL DEFAULT 0');
    }

    // Occupancy history (includes/occupancy_history.php): the heat map's counts saved every 15 minutes (every 5 during
    // an emergency) so staff can look back. Counts only, never who: data_json holds totals, people per building and
    // per ~25 m area square, each split as {"sex|needs": count}.
    $conn->query('CREATE TABLE IF NOT EXISTS occupancy_history (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        slot_at DATETIME NOT NULL,
        sampled_at DATETIME NOT NULL,
        is_emergency TINYINT(1) NOT NULL DEFAULT 0,
        total INT UNSIGNED NOT NULL DEFAULT 0,
        data_json MEDIUMTEXT NOT NULL,
        UNIQUE KEY uniq_occupancy_history_slot (slot_at)
    ) ENGINE=InnoDB');
    // Drill report headcounts (includes/drill_report.php): people staff counted by hand at a place and time during a
    // drill, to compare with the saved Occupancy counts. place: 'campus', 'grounds' or 'b:<building id>'. Counts only.
    $conn->query('CREATE TABLE IF NOT EXISTS drill_headcounts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        counted_at DATETIME NOT NULL,
        place VARCHAR(20) NOT NULL,
        counted INT UNSIGNED NOT NULL,
        admin_id INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_drill_headcounts_at (counted_at)
    ) ENGINE=InnoDB');

    // Departments and programs for the Department / Course dropdown (includes/programs.php). Filled with the
    // campus's current offerings only when the table is first created; administrators edit it after that.
    if (!$conn->query("SHOW TABLES LIKE 'campus_programs'")->num_rows) {
        $conn->query("CREATE TABLE campus_programs (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            department VARCHAR(80) NOT NULL,
            name VARCHAR(150) NOT NULL,
            code VARCHAR(60) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_campus_programs_code (code)
        ) ENGINE=InnoDB");
        require_once __DIR__ . '/programs.php';
        $seed = $conn->prepare('INSERT IGNORE INTO campus_programs (department, name, code) VALUES (?, ?, ?)');
        foreach (PROGRAMS_DEFAULT as [$seedDepartment, $seedName, $seedCode]) {
            $seed->bind_param('sss', $seedDepartment, $seedName, $seedCode);
            $seed->execute();
        }
        $seed->close();
    }

    if ($mustChangePasswordColumnWasAdded) {
        $legacyAdmin = $conn->query("SELECT id, password_hash FROM admins WHERE username = 'admin' LIMIT 1")->fetch_assoc();
        if ($legacyAdmin && password_verify('admin', $legacyAdmin['password_hash'])) {
            $conn->query('UPDATE admins SET must_change_password = 1 WHERE id = ' . (int) $legacyAdmin['id']);
        }
    }

} catch (mysqli_sql_exception $e) {
    http_response_code(500);
    echo '<h1>Database connection failed</h1>';
    echo '<p>Start MySQL in XAMPP, then reload this page. The database will be created automatically.</p>';
    echo '<p>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
    exit;
}
