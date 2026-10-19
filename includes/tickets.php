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

/** Offices a staff member's inbox shows: Admins see every office, Security and DRRM only their own. */
function ticket_teams_for_staff(): array
{
    $role = staff_role();
    if ($role === 'admin') return array_keys(TICKET_TEAMS);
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
