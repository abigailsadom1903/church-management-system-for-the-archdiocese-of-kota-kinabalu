<?php
// Event-level permissions: what the signed-in account may do on ONE event.
//
// The three account roles are unchanged ($_SESSION['role'] = super_admin / church_admin / user).
// On top of them, a public user can be an ORGANIZER of a particular event (table event_organizers),
// which is checked per event, on every request, straight from the database, so revoking works at once.
//
//   admin       = can_manage_church() for the event's church (Super Admin: any; Church Admin: own parish only)
//   organizer   = a public user with an active (not revoked) event_organizers row for this event
//   participant = a public user registered for this event
//
// Every page that touches an event asks ev_can($access, '<permission>') before doing anything.
// Needs church_helpers.php (can_manage_church) — required below.

require_once __DIR__ . '/church_helpers.php';
require_once __DIR__ . '/event_helpers.php';   // event_window(): when an event ends (the chat turns read-only)

/** Which kinds of people hold each permission. Anything not listed here is refused. */
const EV_PERMISSIONS = [
    'event.edit'        => ['admin'],                              // edit / delete the event itself
    'organizers.manage' => ['admin'],                              // assign and revoke organizers
    'participants.view' => ['admin', 'organizer'],                 // see the registrant list
    'participants.edit' => ['admin'],                              // add / edit / remove registrants, email them, export
    'checkin'           => ['admin', 'organizer'],                 // QR scanning, check in / undo
    'chat.read'         => ['admin', 'organizer', 'participant'],
    'chat.post'         => ['admin', 'organizer', 'participant'],
    'chat.moderate'     => ['admin', 'organizer'],                 // hide / restore messages
    'chat.announce'     => ['admin'],                              // post an official announcement
    'chat.pin'          => ['admin'],                              // pin / unpin messages at the top of the chat
];

/** Permissions that write new messages: refused for everyone once the event is over (the chat is read-only). */
const EV_CHAT_WRITE = ['chat.post', 'chat.announce'];

/** Is the event over, so its chat is read-only? (One-off: after its end time. Weekly: after its last date. Never-ending: never.) */
function ev_chat_closed(array $ev, ?int $now = null): bool
{
    if (!isset($ev['event_date'])) return false;
    $now = $now ?? time();
    if (!empty($ev['repeat_weekly'])) {
        return !empty($ev['repeat_until']) && $now >= event_window($ev, $ev['repeat_until'])[1];
    }
    return $now >= event_window($ev, $ev['event_date'])[1];
}

// ---- Unread counts ----------------------------------------------------------------------------------------------
// How far each person has read each chat is remembered in their browser (a cookie, 180 days) and in the session,
// not in the database: ["<u|a><account id>:<event id>" => last message id seen]. Only the newest 100 are kept.

const EV_CHAT_READ_COOKIE = 'ev_chat_read';

/** The whole "seen up to" map of this browser. */
function ev_chat_read_map(): array
{
    $map = [];
    $cookie = json_decode((string)($_COOKIE[EV_CHAT_READ_COOKIE] ?? ''), true);
    foreach ([is_array($cookie) ? $cookie : [], (array)($_SESSION[EV_CHAT_READ_COOKIE] ?? [])] as $src) {
        foreach ($src as $k => $v) {
            if (is_string($k) && preg_match('/^[ua]\d+:\d+$/', $k)) $map[$k] = max((int)($map[$k] ?? 0), (int)$v);
        }
    }
    return $map;
}

function ev_chat_read_key(int $eventId, string $readerType, int $readerId): string
{
    return ($readerType === 'admin' ? 'a' : 'u') . $readerId . ':' . $eventId;
}

/** Unread chat messages per event for one reader: [event_id => count]. Hidden messages and the reader's own do not count. */
function ev_chat_unread(PDO $pdo, array $eventIds, string $readerType, int $readerId): array
{
    $eventIds = array_values(array_unique(array_filter(array_map('intval', $eventIds))));
    if (!$eventIds || !in_array($readerType, ['user', 'admin'], true) || $readerId <= 0) return [];
    $in = implode(',', array_fill(0, count($eventIds), '?'));
    $st = $pdo->prepare(
        "SELECT event_id, message_id FROM event_chat_messages
          WHERE event_id IN ($in) AND hidden_at IS NULL AND NOT (author_type = ? AND author_id = ?)"
    );
    $st->execute(array_merge($eventIds, [$readerType, $readerId]));
    $map = ev_chat_read_map();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$ev, $msg]) {
        if ((int)$msg > (int)($map[ev_chat_read_key((int)$ev, $readerType, $readerId)] ?? 0)) $out[(int)$ev] = ($out[(int)$ev] ?? 0) + 1;
    }
    return $out;
}

/** Remembers that this reader has seen the chat up to $lastId (never moves backwards, never past the newest message). */
function ev_chat_mark_read(PDO $pdo, int $eventId, string $readerType, int $readerId, int $lastId): void
{
    if (!in_array($readerType, ['user', 'admin'], true) || $readerId <= 0) return;
    $max = $pdo->prepare('SELECT COALESCE(MAX(message_id), 0) FROM event_chat_messages WHERE event_id = ?');
    $max->execute([$eventId]);
    $lastId = min(max(0, $lastId), (int)$max->fetchColumn());
    $map = ev_chat_read_map();
    $key = ev_chat_read_key($eventId, $readerType, $readerId);
    if ($lastId <= (int)($map[$key] ?? 0)) return;
    unset($map[$key]);
    $map[$key] = $lastId;                       // newest last, so the oldest are dropped first
    $map = array_slice($map, -100, null, true);
    $_SESSION[EV_CHAT_READ_COOKIE] = $map;
    $_COOKIE[EV_CHAT_READ_COOKIE] = json_encode($map);
    if (!headers_sent() && PHP_SAPI !== 'cli') {
        setcookie(EV_CHAT_READ_COOKIE, $_COOKIE[EV_CHAT_READ_COOKIE], ['expires' => time() + 180 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    }
}

/** The id of the last message this reader had seen (0 = none). */
function ev_chat_last_read(PDO $pdo, int $eventId, string $readerType, int $readerId): int
{
    return (int)(ev_chat_read_map()[ev_chat_read_key($eventId, $readerType, $readerId)] ?? 0);
}

/** One event with its church name, or null. */
function ev_find(PDO $pdo, int $eventId): ?array
{
    $st = $pdo->prepare('SELECT e.*, c.church_name, c.church_email FROM events e JOIN church_info c ON c.church_info_id = e.church_id WHERE e.event_id = ?');
    $st->execute([$eventId]);
    return $st->fetch() ?: null;
}

/** The signed-in account as [type, id]: ['admin', admin_id], ['user', user_id] or ['', 0] for nobody. */
function ev_actor(): array
{
    $role = $_SESSION['role'] ?? '';
    $id = (int)($_SESSION['user_id'] ?? 0);
    if (!$id) return ['', 0];
    if ($role === 'super_admin' || $role === 'church_admin') return ['admin', $id];
    if ($role === 'user') return ['user', $id];
    return ['', 0];
}

/** Is this public user an active organizer of this event? */
function ev_is_organizer(PDO $pdo, int $eventId, int $userId): bool
{
    if ($eventId <= 0 || $userId <= 0) return false;
    $st = $pdo->prepare('SELECT 1 FROM event_organizers WHERE event_id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([$eventId, $userId]);
    return (bool)$st->fetchColumn();
}

/**
 * What the signed-in account is to this event. $ev needs at least event_id and church_id,
 * and both must come from the database (never from the form or URL).
 */
function ev_access(PDO $pdo, array $ev): array
{
    $eventId = (int)$ev['event_id'];
    [$type, $id] = ev_actor();
    $acc = ['type' => $type, 'id' => $id, 'event_id' => $eventId, 'admin' => false, 'organizer' => false, 'participant' => false,
            'closed' => ev_chat_closed($ev)];
    if ($type === 'admin') {
        $acc['admin'] = can_manage_church($pdo, (int)$ev['church_id']);
    } elseif ($type === 'user') {
        $acc['organizer'] = ev_is_organizer($pdo, $eventId, $id);
        $st = $pdo->prepare('SELECT 1 FROM event_registrations WHERE event_id = ? AND user_id = ?');
        $st->execute([$eventId, $id]);
        $acc['participant'] = (bool)$st->fetchColumn();
    }
    return $acc;
}

/** May the account described by ev_access() do $permission on that event? Unknown permissions are refused. */
function ev_can(array $acc, string $permission): bool
{
    if (in_array($permission, EV_CHAT_WRITE, true) && !empty($acc['closed'])) return false;   // read-only after the event
    foreach (EV_PERMISSIONS[$permission] ?? [] as $kind) {
        if (!empty($acc[$kind])) return true;
    }
    return false;
}

/** Can organizers be added to this event? (They run check-in and the participant list, which only one-off registration events have.) */
function ev_takes_organizers(array $ev): bool
{
    return (int)$ev['registration_required'] === 1 && (int)$ev['repeat_weekly'] === 0;
}

// ---- Assigning organizers -----------------------------------------------------------------------

/**
 * Public users a Church Admin may pick as organizers for $ev, matching $q (name or email), or the one
 * user $onlyUserId. The same rule is used for the search box AND for the final save, so a hand-made
 * request cannot reach anyone the search would not show:
 *   - verified public accounts only;
 *   - a Church Admin sees members of the event's own parish and people registered for this event
 *     (never other parishes' members); the Super Admin sees every public user;
 *   - people who are already active organizers of the event are left out.
 */
function ev_org_candidates(PDO $pdo, array $ev, string $q = '', int $onlyUserId = 0, int $limit = 10): array
{
    $eventId = (int)$ev['event_id'];
    $churchId = (int)$ev['church_id'];
    $sql = 'SELECT u.user_id, u.user_name, u.user_email, u.user_photo, c.church_name,
                   (u.church_id <=> ?) AS same_parish,
                   EXISTS (SELECT 1 FROM event_registrations r WHERE r.event_id = ? AND r.user_id = u.user_id) AS registered
              FROM user u LEFT JOIN church_info c ON c.church_info_id = u.church_id
             WHERE u.user_verified = 1
               AND NOT EXISTS (SELECT 1 FROM event_organizers o WHERE o.event_id = ? AND o.user_id = u.user_id AND o.revoked_at IS NULL)';
    $args = [$churchId, $eventId, $eventId];
    if (($_SESSION['role'] ?? '') !== 'super_admin') {
        $sql .= ' AND (u.church_id = ? OR EXISTS (SELECT 1 FROM event_registrations r2 WHERE r2.event_id = ? AND r2.user_id = u.user_id))';
        array_push($args, $churchId, $eventId);
    }
    if ($onlyUserId > 0) {
        $sql .= ' AND u.user_id = ?';
        $args[] = $onlyUserId;
    }
    $q = trim($q);
    if ($q !== '') {
        foreach (array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY), 0, 4) as $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $sql .= ' AND (u.user_name LIKE ? OR u.user_email LIKE ?)';
            array_push($args, $like, $like);
        }
    }
    $sql .= ' ORDER BY registered DESC, same_parish DESC, u.user_name LIMIT ' . max(1, min(50, $limit));
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/**
 * Makes $userId an organizer of $ev. The CALLER must already have checked ev_can($acc, 'organizers.manage').
 * Returns [ok, message].
 */
function ev_org_assign(PDO $pdo, array $ev, int $userId, int $adminId): array
{
    if (!ev_takes_organizers($ev)) return [false, 'Organizers can only be added to one-off events that take registration.'];
    $who = ev_org_candidates($pdo, $ev, '', $userId, 1)[0] ?? null;
    if (!$who) {
        return [false, ev_is_organizer($pdo, (int)$ev['event_id'], $userId)
            ? 'That person is already an organizer of this event.'
            : 'That person cannot be added. Choose a verified member of this parish, or someone registered for this event.'];
    }
    $st = $pdo->prepare(
        'INSERT INTO event_organizers (event_id, user_id, assigned_by, assigned_at) VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by), assigned_at = NOW(), revoked_at = NULL, revoked_by = NULL'
    );
    $st->execute([(int)$ev['event_id'], $userId, $adminId ?: null]);
    return [true, $who['user_name'] . ' is now an organizer of ' . $ev['title'] . '.'];
}

/** Takes organizer access away. The CALLER must already have checked ev_can($acc, 'organizers.manage'). Returns [ok, message]. */
function ev_org_revoke(PDO $pdo, array $ev, int $userId, int $adminId): array
{
    $st = $pdo->prepare('UPDATE event_organizers SET revoked_at = NOW(), revoked_by = ? WHERE event_id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([$adminId ?: null, (int)$ev['event_id'], $userId]);
    if (!$st->rowCount()) return [false, 'That person is not an organizer of this event.'];
    $n = $pdo->prepare('SELECT user_name FROM user WHERE user_id = ?');
    $n->execute([$userId]);
    return [true, 'Organizer access removed for ' . ($n->fetchColumn() ?: 'that person') . '.'];
}

/** Active organizers of one event, with who added them. */
function ev_org_list(PDO $pdo, int $eventId): array
{
    $st = $pdo->prepare(
        'SELECT o.user_id, o.assigned_at, u.user_name, u.user_email, u.user_phone, u.user_photo, a.admin_name AS assigned_by_name
           FROM event_organizers o JOIN user u ON u.user_id = o.user_id LEFT JOIN admin a ON a.admin_id = o.assigned_by
          WHERE o.event_id = ? AND o.revoked_at IS NULL ORDER BY o.assigned_at'
    );
    $st->execute([$eventId]);
    return $st->fetchAll();
}

/** Events this public user organizes (active assignments), soonest first, with registration counts. */
function ev_managed_events(PDO $pdo, int $userId): array
{
    $st = $pdo->prepare(
        'SELECT e.event_id, e.title, e.event_type, e.event_date, e.start_time, e.end_time, e.is_all_day, e.repeat_weekly, e.repeat_until,
                e.location, e.capacity, c.church_name,
                (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id = e.event_id) AS regs,
                (SELECT COALESCE(SUM(r.people), 0) FROM event_registrations r WHERE r.event_id = e.event_id) AS people,
                (SELECT COALESCE(SUM(r.people), 0) FROM event_registrations r WHERE r.event_id = e.event_id AND r.checked_in_at IS NOT NULL) AS arrived
           FROM event_organizers o JOIN events e ON e.event_id = o.event_id JOIN church_info c ON c.church_info_id = e.church_id
          WHERE o.user_id = ? AND o.revoked_at IS NULL
          ORDER BY e.event_date < CURDATE(), CASE WHEN e.event_date < CURDATE() THEN -TO_DAYS(e.event_date) ELSE TO_DAYS(e.event_date) END, e.start_time'
    );
    $st->execute([$userId]);
    return $st->fetchAll();
}

/** Lets the person know by email that they were made an organizer. Never stops the page if mail is not set up. */
function ev_org_notify(PDO $pdo, array $ev, int $userId): void
{
    try {
        require_once __DIR__ . '/mailer.php';
        $st = $pdo->prepare('SELECT user_name, user_email FROM user WHERE user_id = ?');
        $st->execute([$userId]);
        $u = $st->fetch();
        if (!$u || !filter_var($u['user_email'], FILTER_VALIDATE_EMAIL)) return;
        $body = "Dear {$u['user_name']},\n\n{$ev['church_name']} has made you an organizer of \"{$ev['title']}\" on "
              . date('l, j F Y', strtotime($ev['event_date'])) . ".\n\nAs an organizer you can see who is coming, check people in by scanning their "
              . "admission passes, and look after the event's community chat. Sign in and open \"My Managed Events\" on your home page to start.\n\n"
              . "Your own account stays the same; this access is for this event only.\n\n" . $ev['church_name'];
        send_plain_email($u['user_email'], 'You are an organizer of ' . $ev['title'], $body, $ev);
    } catch (Throwable $ex) {
        // mail problems are not the admin's concern here; the assignment itself is saved
    }
}
