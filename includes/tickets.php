<?php
/**
 * Concerns (support tickets): a student or employee sends a concern to one office (Admin, DRRM or Security) from
 * the Hotlines page; that office's staff see it in their Tickets inbox, reply and set its status, and the sender
 * is notified of every reply. Security and DRRM staff only see their own office's tickets; Admins see every office.
 */

const TICKET_TEAMS = [
    'admin' => ['label' => 'Admin', 'hint' => 'Accounts, RFID cards, attendance records, the app', 'color' => '#b85f66'],
    'security' => ['label' => 'Security', 'hint' => 'Safety, suspicious activity, lost and found, gate concerns', 'color' => '#2f5fd0'],
    'drrm' => ['label' => 'DRRM', 'hint' => 'Hazards, disaster preparedness, emergency drills', 'color' => '#c98500'],
];
/** Categories per office (shown after choosing who to send to). */
const TICKET_CATEGORIES = [
    'admin' => ['account' => 'Account or sign-in', 'rfid' => 'RFID card or ID', 'attendance' => 'Attendance record', 'app' => 'App or website problem', 'other' => 'Something else'],
    'security' => ['safety' => 'Safety or suspicious activity', 'lost_found' => 'Lost and found', 'misconduct' => 'Harassment or misconduct', 'gate' => 'Gate or entry concern', 'other' => 'Something else'],
    'drrm' => ['hazard' => 'Hazard on campus', 'facility' => 'Damaged or unsafe facility', 'preparedness' => 'Emergency preparedness or drills', 'evacuation' => 'Evacuation route or safety place', 'other' => 'Something else'],
];
const TICKET_STATUSES = [
    'open' => ['label' => 'Open', 'tone' => 'warn'],
    'in_progress' => ['label' => 'In progress', 'tone' => 'info'],
    'resolved' => ['label' => 'Resolved', 'tone' => 'ok'],
];
const TICKET_HOURLY_LIMIT = 5;
const TICKET_COOLDOWN_SECONDS = 30;      // between two new concerns from one person
const TICKET_REPLY_COOLDOWN_SECONDS = 3; // between two messages from one person

/** Offices a staff member's inbox shows: Admins see every office, Security and DRRM only their own. */
function ticket_teams_for_staff(): array
{
    $role = staff_role();
    if ($role === 'admin' || $role === 'adviser') return array_keys(TICKET_TEAMS); // the adviser reads every office's (view only)
    return isset(TICKET_TEAMS[$role]) ? [$role] : [];
}

/** The office a staff member answers for (Admins: the Admin office). */
function ticket_home_team(): ?string
{
    $role = staff_role();
    return isset(TICKET_TEAMS[$role]) ? $role : null;
}

/** Validates and saves a new concern. Returns [ticketId, null] or [null, error message]. */
function ticket_create(mysqli $conn, int $userId, string $team, string $category, string $subject, string $message): array
{
    $subject = trim(preg_replace('/\s+/u', ' ', $subject));
    $message = trim($message);
    if (!isset(TICKET_TEAMS[$team])) return [null, 'Choose who to send your concern to.'];
    if (!isset(TICKET_CATEGORIES[$team][$category])) return [null, 'Choose what your concern is about.'];
    if (mb_strlen($subject) < 3 || mb_strlen($subject) > 120) return [null, 'Write a short subject (3 to 120 characters).'];
    if (mb_strlen($message) < 10 || mb_strlen($message) > 3000) return [null, 'Describe your concern in 10 to 3,000 characters.'];
    // On a slow connection the same concern can arrive twice: the copy is the one already saved, not a new one.
    $same = $conn->prepare('SELECT id FROM support_tickets WHERE user_id = ? AND team = ? AND subject = ? AND message = ? AND created_at > NOW() - INTERVAL 10 MINUTE ORDER BY id DESC LIMIT 1');
    $same->bind_param('isss', $userId, $team, $subject, $message);
    $same->execute();
    $existing = $same->get_result()->fetch_row();
    $same->close();
    if ($existing) return [(int) $existing[0], null];
    $last = $conn->prepare('SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) FROM support_tickets WHERE user_id = ?');
    $last->bind_param('i', $userId);
    $last->execute();
    $since = $last->get_result()->fetch_row()[0];
    $last->close();
    if ($since !== null && (int) $since < TICKET_COOLDOWN_SECONDS) return [null, 'You just sent a concern. Please wait ' . (TICKET_COOLDOWN_SECONDS - (int) $since) . ' seconds before sending another.'];
    $recent = $conn->prepare('SELECT COUNT(*) FROM support_tickets WHERE user_id = ? AND created_at > NOW() - INTERVAL 1 HOUR');
    $recent->bind_param('i', $userId);
    $recent->execute();
    $count = (int) $recent->get_result()->fetch_row()[0];
    $recent->close();
    if ($count >= TICKET_HOURLY_LIMIT) return [null, 'You have sent several concerns in the last hour. Please wait a bit before sending another, or call a hotline if it is urgent.'];
    $stmt = $conn->prepare('INSERT INTO support_tickets (user_id, team, category, subject, message) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('issss', $userId, $team, $category, $subject, $message);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return [$id, null];
}

/** One ticket with its sender, or null. */
function ticket_find(mysqli $conn, int $ticketId): ?array
{
    $stmt = $conn->prepare('SELECT t.*, u.first_name, u.last_name, u.username, u.id_number, u.account_role, u.department_course, a.username AS handler_username, a.first_name AS handler_first, a.last_name AS handler_last
        FROM support_tickets t JOIN users u ON u.id = t.user_id LEFT JOIN admins a ON a.id = t.handled_by_admin_id WHERE t.id = ? LIMIT 1');
    $stmt->bind_param('i', $ticketId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** The conversation of a ticket, oldest first (the first message is the concern itself). */
function ticket_thread(mysqli $conn, array $ticket): array
{
    $sender = trim($ticket['first_name'] . ' ' . $ticket['last_name']) ?: $ticket['username'];
    $thread = [['from' => 'user', 'name' => $sender, 'body' => $ticket['message'], 'at' => $ticket['created_at']]];
    $stmt = $conn->prepare('SELECT r.author_type, r.body, r.created_at, a.first_name, a.last_name, a.username, a.role FROM support_ticket_replies r LEFT JOIN admins a ON a.id = r.admin_id WHERE r.ticket_id = ? ORDER BY r.id');
    $id = (int) $ticket['id'];
    $stmt->bind_param('i', $id);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $staffName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: ($row['username'] ?? 'Staff');
        $thread[] = $row['author_type'] === 'staff'
            ? ['from' => 'staff', 'name' => $staffName . ' · ' . (TICKET_TEAMS[$ticket['team']]['label'] ?? 'Staff'), 'body' => $row['body'], 'at' => $row['created_at']]
            : ['from' => 'user', 'name' => $sender, 'body' => $row['body'], 'at' => $row['created_at']];
    }
    $stmt->close();
    return $thread;
}

/** Adds a reply. Staff replies notify the sender (in the app and by push) and move an open ticket to In progress. */
function ticket_reply(mysqli $conn, array $ticket, string $authorType, int $authorId, string $body): ?string
{
    $body = trim($body);
    if (mb_strlen($body) < 1 || mb_strlen($body) > 3000) return 'Write a reply of up to 3,000 characters.';
    if ($authorType === 'user' && $ticket['status'] === 'resolved') return 'This concern is resolved. Send a new concern if you need more help.';
    $adminId = $authorType === 'staff' ? $authorId : null;
    // The same message sent twice (slow connection, double tap) is saved once; quick repeats wait a moment.
    $recent = $conn->prepare('SELECT body, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age FROM support_ticket_replies WHERE ticket_id = ? AND author_type = ? AND admin_id <=> ? ORDER BY id DESC LIMIT 1');
    $ticketId = (int) $ticket['id'];
    $recent->bind_param('isi', $ticketId, $authorType, $adminId);
    $recent->execute();
    $previous = $recent->get_result()->fetch_assoc();
    $recent->close();
    if ($previous && $previous['body'] === $body && (int) $previous['age'] < 120) return null;
    if ($previous && (int) $previous['age'] < TICKET_REPLY_COOLDOWN_SECONDS) return 'Please wait a moment before sending another message.';
    $stmt = $conn->prepare('INSERT INTO support_ticket_replies (ticket_id, author_type, admin_id, body) VALUES (?, ?, ?, ?)');
    $id = (int) $ticket['id'];
    $stmt->bind_param('isis', $id, $authorType, $adminId, $body);
    $stmt->execute();
    $stmt->close();
    if ($authorType === 'staff') {
        $update = $conn->prepare("UPDATE support_tickets SET status = IF(status = 'open', 'in_progress', status), handled_by_admin_id = COALESCE(handled_by_admin_id, ?), user_unread = 1, updated_at = NOW() WHERE id = ?");
        $update->bind_param('ii', $authorId, $id);
        $update->execute();
        $update->close();
        notify_user($conn, (int) $ticket['user_id'], 'report', 'info', TICKET_TEAMS[$ticket['team']]['label'] . ' replied to your concern', '"' . $ticket['subject'] . '": ' . mb_substr($body, 0, 180), 'tickets.php#ticket-' . $id);
    } else {
        $update = $conn->prepare('UPDATE support_tickets SET staff_unread = 1, updated_at = NOW() WHERE id = ?');
        $update->bind_param('i', $id);
        $update->execute();
        $update->close();
    }
    return null;
}

/** Deletes a concern and its whole conversation (the sender, or staff of its office). */
function ticket_delete(mysqli $conn, array $ticket): void
{
    $id = (int) $ticket['id'];
    foreach (['DELETE FROM support_ticket_replies WHERE ticket_id = ?', 'DELETE FROM support_tickets WHERE id = ?'] as $sql) {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
    }
}

/** Changes a ticket's status (staff). Resolving it tells the sender. */
function ticket_set_status(mysqli $conn, array $ticket, string $status, int $adminId): ?string
{
    if (!isset(TICKET_STATUSES[$status])) return 'Choose a valid status.';
    if ($status === $ticket['status']) return null;
    $id = (int) $ticket['id'];
    $stmt = $conn->prepare("UPDATE support_tickets SET status = ?, handled_by_admin_id = COALESCE(handled_by_admin_id, ?), resolved_at = IF(? = 'resolved', NOW(), NULL), updated_at = NOW() WHERE id = ?");
    $stmt->bind_param('sisi', $status, $adminId, $status, $id);
    $stmt->execute();
    $stmt->close();
    if ($status === 'resolved') {
        notify_user($conn, (int) $ticket['user_id'], 'report', 'ok', 'Your concern was resolved', '"' . $ticket['subject'] . '" was marked resolved by ' . TICKET_TEAMS[$ticket['team']]['label'] . '.', 'tickets.php#ticket-' . $id);
    }
    return null;
}

/** New concerns (still Open, or with an unread user reply) waiting for a staff member's offices. */
function ticket_waiting_count(mysqli $conn): int
{
    $team = ticket_home_team();
    if ($team === null) return 0;
    $stmt = $conn->prepare("SELECT COUNT(*) FROM support_tickets WHERE team = ? AND (status = 'open' OR (staff_unread = 1 AND status <> 'resolved'))");
    $stmt->bind_param('s', $team);
    $stmt->execute();
    $count = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $count;
}

/** Icons for the offices (line icons, 24×24). */
const TICKET_TEAM_ICONS = [
    'admin' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M15 9h3M15 13h3M6 16a3 3 0 0 1 6 0"/>',
    'security' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/>',
    'drrm' => '<path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/>',
];

/** "45 min", "3 h", "2 d" for a number of minutes (null → "—"). */
function ticket_duration_text(?float $minutes): string
{
    if ($minutes === null) return '—';
    if ($minutes < 60) return max(1, (int) round($minutes)) . ' min';
    if ($minutes < 48 * 60) return round($minutes / 60, $minutes < 600 ? 1 : 0) . ' h';
    return round($minutes / 1440) . ' d';
}

/** Numbers for an office's inbox header: resolved this week, average first reply (30 days), longest wait. */
function ticket_office_stats(mysqli $conn, string $team): array
{
    $stmt = $conn->prepare("SELECT
        (SELECT COUNT(*) FROM support_tickets WHERE team = ? AND status = 'resolved' AND resolved_at > NOW() - INTERVAL 7 DAY) AS resolved_week,
        (SELECT AVG(TIMESTAMPDIFF(MINUTE, t.created_at, (SELECT MIN(r.created_at) FROM support_ticket_replies r WHERE r.ticket_id = t.id AND r.author_type = 'staff')))
            FROM support_tickets t WHERE t.team = ? AND t.created_at > NOW() - INTERVAL 30 DAY) AS first_reply,
        (SELECT TIMESTAMPDIFF(MINUTE, MIN(created_at), NOW()) FROM support_tickets WHERE team = ? AND status = 'open') AS longest_wait");
    $stmt->bind_param('sss', $team, $team, $team);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return ['resolvedWeek' => (int) $row['resolved_week'], 'firstReply' => $row['first_reply'] !== null ? (float) $row['first_reply'] : null, 'longestWait' => $row['longest_wait'] !== null ? (float) $row['longest_wait'] : null];
}
