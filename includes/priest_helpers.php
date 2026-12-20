<?php
// Priest assignments for pastoral care: access rules, the scheduling / proximity check, and every change.
//
// Who may do what (checked from the database on every request):
//   Church Admin  - their own parish only: assign, reassign, leave, record WhatsApp replies, see exact locations
//   Super Admin   - may look at schedules (view only, like the rest of pastoral care); no exact priest locations
//   Priest        - a public user linked to a church_priests row: only their OWN assignments (accept / decline /
//                   complete) and their own location; the request's address only for their own live assignments
//   Requester     - their own request's status and confirmed time (pastoral-status.php); never a priest's location
//
// ONE scheduling check (pa_candidates) is used by the assignment screen, the schedule board and the AI assistant,
// so the AI can only ever explain results the server has verified.
require_once __DIR__ . '/church_helpers.php';
require_once __DIR__ . '/sacrament_helpers.php';
require_once __DIR__ . '/pastoral_helpers.php';

/** Services a priest can be assigned to: [label, default minutes, the form field holding the place]. */
const PA_SERVICES = [
    'house_blessing'     => ['House Blessing', 60, 'address'],
    'sick_visit'         => ['Sick Visit', 30, 'location'],
    'funeral_assistance' => ['Funeral', 120, 'venue'],
    'counselling'        => ['Counselling', 60, null],     // at the church office: no travel
];
const PA_TRAVEL_BUFFER_MIN = 15;       // minutes kept free between two bookings of the same priest
const PA_PLANNED_WINDOW_H = 4;         // a confirmed booking this close in time gives the priest's planned location
const PA_STATUS = [
    'proposed'           => ['Awaiting Reply', 'is-wait'],
    'accepted'           => ['Confirmed', 'is-ok'],
    'needs_reassignment' => ['Needs Reassignment', 'is-flag'],
    'completed'          => ['Completed', 'is-done'],
    'cancelled'          => ['Cancelled', 'is-off'],
];

// ---- Setup and access -----------------------------------------------------------------------------------

/** May the signed-in account CHANGE scheduling for this parish? (Church Admin of that parish only.) */
function pa_admin_of(PDO $pdo, int $churchId): bool
{
    return ($_SESSION['role'] ?? '') === 'church_admin' && can_manage_church($pdo, $churchId);
}

/** May the signed-in account LOOK at this parish's schedule? (its Church Admin, or the Super Admin.) */
function pa_viewer_of(PDO $pdo, int $churchId): bool
{
    return in_array($_SESSION['role'] ?? '', ['church_admin', 'super_admin'], true) && can_manage_church($pdo, $churchId);
}

/** The priest record linked to the signed-in public user, or null. */
function pa_my_priest(PDO $pdo): ?array
{
    if (($_SESSION['role'] ?? '') !== 'user' || empty($_SESSION['user_id'])) return null;
    $st = $pdo->prepare('SELECT p.*, c.church_name FROM church_priests p JOIN church_info c ON c.church_info_id = p.church_id WHERE p.user_id = ?');
    $st->execute([(int)$_SESSION['user_id']]);
    return $st->fetch() ?: null;
}

// ---- Small helpers ----------------------------------------------------------------------------------------

/** "lat,lng" -> [lat, lng] (validated), or null. */
function pa_point(?string $s): ?array
{
    if (!preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', (string)$s, $m)) return null;
    [$lat, $lng] = [(float)$m[1], (float)$m[2]];
    return ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) ? [$lat, $lng] : null;
}

/** Where a request takes place: the exact point its form saved ("Use my current location"), or null. Server-side only. */
function pa_request_point(array $req): ?array
{
    $field = PA_SERVICES[$req['service']][2] ?? null;
    if (!$field) return null;
    $d = json_decode((string)$req['details'], true) ?: [];
    return pa_point($d[$field . '_geo'] ?? null);
}

/** The time the requester asked for, as [start, end] timestamps (service's default length), or null. */
function pa_request_window(array $req): ?array
{
    $field = PC_SLOT_FIELD[$req['service']] ?? null;
    $d = json_decode((string)$req['details'], true) ?: [];
    $t = $field ? strtotime((string)($d[$field] ?? '')) : false;
    if (!$t) return null;
    return [$t, $t + 60 * (PA_SERVICES[$req['service']][1] ?? 60)];
}

/** "Sat 30 Nov, 9:00–10:00 AM". */
function pa_time_text(int $s, int $e): string
{
    $sameHalf = date('A', $s) === date('A', $e);
    return date('D j M', $s) . ', ' . date($sameHalf ? 'g:i' : 'g:i A', $s) . '–' . date('g:i A', $e);
}

function pa_dist_text(?float $m): string
{
    if ($m === null) return 'Distance unknown';
    return $m < 1000 ? round($m / 10) * 10 . ' m' : number_format($m / 1000, 1) . ' km';
}

function pa_service_label(string $service): string
{
    return PA_SERVICES[$service][0] ?? ucfirst(str_replace('_', ' ', $service));
}

/** Active priests of a parish. */
function pa_priests(PDO $pdo, int $churchId, bool $activeOnly = true): array
{
    $st = $pdo->prepare('SELECT p.*, u.user_name, u.user_email FROM church_priests p LEFT JOIN user u ON u.user_id = p.user_id
                          WHERE p.church_id = ?' . ($activeOnly ? ' AND p.is_active = 1' : '') . ' ORDER BY p.sort_order, p.priest_name');
    $st->execute([$churchId]);
    return $st->fetchAll();
}

// ---- The scheduling / proximity check -------------------------------------------------------------------

/** The priest's leave overlapping [s, e), or null. */
function pa_leave_at(PDO $pdo, int $priestId, int $s, int $e): ?array
{
    $st = $pdo->prepare('SELECT * FROM priest_leave WHERE priest_id = ? AND starts_at < ? AND ends_at > ? ORDER BY starts_at LIMIT 1');
    $st->execute([$priestId, date('Y-m-d H:i:s', $e), date('Y-m-d H:i:s', $s)]);
    return $st->fetch() ?: null;
}

/** The priest's booking that clashes with [s, e) (travel buffer included), or null. Funerals and everything else. */
function pa_busy_at(PDO $pdo, int $priestId, int $s, int $e, int $exceptAssignment = 0): ?array
{
    $buf = PA_TRAVEL_BUFFER_MIN * 60;
    $st = $pdo->prepare("SELECT assignment_id, service, starts_at, ends_at FROM priest_assignments
                          WHERE priest_id = ? AND status IN ('proposed','accepted','completed') AND assignment_id <> ?
                            AND starts_at < ? AND ends_at > ? ORDER BY starts_at LIMIT 1");
    $st->execute([$priestId, $exceptAssignment, date('Y-m-d H:i:s', $e + $buf), date('Y-m-d H:i:s', $s - $buf)]);
    return $st->fetch() ?: null;
}

/**
 * Where the priest will be for a booking [s, e): the place of their nearest CONFIRMED booking that day (their planned
 * location), else unknown.
 * @return array ['point' => [lat, lng]|null, 'source' => planned|none]
 */
function pa_location_at(PDO $pdo, int $priestId, int $s, int $e, ?int $now = null): array
{
    $planned = pa_planned_location($pdo, $priestId, $s, $e);
    return $planned ? ['point' => $planned, 'source' => 'planned'] : ['point' => null, 'source' => 'none'];
}

/** The place of the priest's CONFIRMED booking nearest in time to [s, e) on the same day (within PA_PLANNED_WINDOW_H), or null. */
function pa_planned_location(PDO $pdo, int $priestId, int $s, int $e): ?array
{
    $win = PA_PLANNED_WINDOW_H * 3600;
    $st = $pdo->prepare("SELECT lat, lng, starts_at, ends_at FROM priest_assignments
                          WHERE priest_id = ? AND status = 'accepted' AND lat IS NOT NULL AND DATE(starts_at) = ?
                            AND ends_at > ? AND starts_at < ?");
    $st->execute([$priestId, date('Y-m-d', $s), date('Y-m-d H:i:s', $s - $win), date('Y-m-d H:i:s', $e + $win)]);
    $best = null;
    foreach ($st->fetchAll() as $b) {
        $gap = min(abs($s - strtotime($b['ends_at'])), abs(strtotime($b['starts_at']) - $e));
        if (!$best || $gap < $best[0]) $best = [$gap, [(float)$b['lat'], (float)$b['lng']]];
    }
    return $best[1] ?? null;
}

/**
 * Every active priest of the parish for a booking [s, e) at $point (or no place): available or not, why, and how far.
 * Sorted: available first, nearest first, "Distance unknown" after the known ones. NO distance limit: the nearest
 * available priest is suggested however far away.
 */
function pa_candidates(PDO $pdo, int $churchId, int $s, int $e, ?array $point, int $exceptAssignment = 0, ?int $now = null): array
{
    $out = [];
    foreach (pa_priests($pdo, $churchId) as $p) {
        $pid = (int)$p['priest_id'];
        $c = ['priest_id' => $pid, 'name' => $p['priest_name'], 'title' => (string)$p['priest_title'], 'linked' => (bool)$p['user_id'],
              'available' => true, 'reason' => '', 'distance_m' => null, 'loc' => 'none'];
        if ($l = pa_leave_at($pdo, $pid, $s, $e)) {
            $c['available'] = false;
            $c['reason'] = 'On leave until ' . date('D j M, g:i A', strtotime($l['ends_at']));
        } elseif ($b = pa_busy_at($pdo, $pid, $s, $e, $exceptAssignment)) {
            $c['available'] = false;
            $c['reason'] = 'Booked: ' . pa_service_label($b['service']) . ' ' . pa_time_text(strtotime($b['starts_at']), strtotime($b['ends_at']));
        }
        $loc = pa_location_at($pdo, $pid, $s, $e, $now);
        $c['loc'] = $loc['source'];
        if ($point && $loc['point']) $c['distance_m'] = distance_m($point[0], $point[1], $loc['point'][0], $loc['point'][1]);
        $out[] = $c;
    }
    usort($out, fn($a, $b) => [!$a['available'], $a['distance_m'] === null, $a['distance_m'] ?? 0, $a['name']]
                          <=> [!$b['available'], $b['distance_m'] === null, $b['distance_m'] ?? 0, $b['name']]);
    return $out;
}

/** The suggestion: the nearest available priest with a known distance, else the first available one. */
function pa_suggest(array $candidates): ?array
{
    foreach ($candidates as $c) if ($c['available'] && $c['distance_m'] !== null) return $c;
    foreach ($candidates as $c) if ($c['available']) return $c;
    return null;
}

// ---- Reading assignments --------------------------------------------------------------------------------

/** One assignment with its priest; null when it does not exist. */
function pa_find(PDO $pdo, int $assignmentId): ?array
{
    $st = $pdo->prepare('SELECT a.*, p.priest_name, p.user_id AS priest_user
                           FROM priest_assignments a LEFT JOIN church_priests p ON p.priest_id = a.priest_id WHERE a.assignment_id = ?');
    $st->execute([$assignmentId]);
    return $st->fetch() ?: null;
}

/** The booking that serves a request, for the requester and the admin. */
function pa_request_booking(PDO $pdo, int $requestId): ?array
{
    $st = $pdo->prepare("SELECT a.*, p.priest_name, p.user_id AS priest_user
                           FROM priest_assignments a LEFT JOIN church_priests p ON p.priest_id = a.priest_id
                          WHERE a.request_id = ? AND a.status <> 'cancelled' LIMIT 1");
    $st->execute([$requestId]);
    return $st->fetch() ?: null;
}

// ---- Changes (callers check pa_admin_of / pa_my_priest first; each function re-checks what it can) ----------

/** Is this priest a usable choice for [s, e)? Returns null when fine, else the reason. Re-checked on every save. */
function pa_why_not(PDO $pdo, int $churchId, int $priestId, int $s, int $e, int $exceptAssignment = 0): ?string
{
    $st = $pdo->prepare('SELECT 1 FROM church_priests WHERE priest_id = ? AND church_id = ? AND is_active = 1');
    $st->execute([$priestId, $churchId]);
    if (!$st->fetchColumn()) return 'Choose an active priest of this parish.';
    if ($e <= $s) return 'The end time must be after the start time.';
    if ($s < time() - 15 * 60) return 'Choose a time that has not passed yet.';
    if ($l = pa_leave_at($pdo, $priestId, $s, $e)) return 'That priest is on leave until ' . date('D j M, g:i A', strtotime($l['ends_at'])) . '.';
    if ($b = pa_busy_at($pdo, $priestId, $s, $e, $exceptAssignment)) return 'That priest is already booked (' . pa_service_label($b['service']) . ', ' . pa_time_text(strtotime($b['starts_at']), strtotime($b['ends_at'])) . ').';
    return null;
}

/** Assign (or reassign / reschedule) one request to a priest. Status becomes "Awaiting Reply". [ok, message]. */
function pa_assign_request(PDO $pdo, array $req, int $priestId, int $s, int $e, int $adminId): array
{
    if (!isset(PA_SERVICES[$req['service']])) return [false, 'This kind of request does not need a priest assignment.'];
    if (in_array($req['status'], ['draft', 'declined'], true)) return [false, 'This request is ' . ($req['status'] === 'draft' ? 'not sent yet' : 'declined') . '.'];
    $st = $pdo->prepare('SELECT * FROM priest_assignments WHERE request_id = ?');
    $st->execute([(int)$req['request_id']]);
    $old = $st->fetch() ?: null;
    if ($old && $old['status'] === 'completed') return [false, 'This visit is already completed.'];
    if ($why = pa_why_not($pdo, (int)$req['church_id'], $priestId, $s, $e, $old ? (int)$old['assignment_id'] : 0)) return [false, $why];
    $pt = pa_request_point($req);
    $args = [$priestId, date('Y-m-d H:i:s', $s), date('Y-m-d H:i:s', $e), $pt[0] ?? null, $pt[1] ?? null];
    if ($old) {
        // The parishioner was told the visit is confirmed: say it is being re-arranged (with the old priest and time).
        if ($old['status'] === 'accepted') pa_notify_requesters($pdo, (int)$old['assignment_id'], 'changing');
        // The old answer link is cleared too: it must never answer for the new booking.
        $pdo->prepare("UPDATE priest_assignments SET priest_id = ?, starts_at = ?, ends_at = ?, lat = ?, lng = ?, status = 'proposed',
                              flag_reason = NULL, flagged_at = NULL, confirmed_via = NULL, confirmed_by = NULL, confirmed_at = NULL, response_note = NULL,
                              reply_token = NULL, reply_expires = NULL
                        WHERE assignment_id = ?")->execute([...$args, (int)$old['assignment_id']]);
        $aid = (int)$old['assignment_id'];
    } else {
        $pdo->prepare("INSERT INTO priest_assignments (church_id, kind, request_id, priest_id, service, starts_at, ends_at, lat, lng, created_by)
                       VALUES (?, 'request', ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([(int)$req['church_id'], (int)$req['request_id'], $priestId, $req['service'], ...array_slice($args, 1), $adminId]);
        $aid = (int)$pdo->lastInsertId();
    }
    if ($req['status'] === 'submitted') $pdo->prepare("UPDATE pastoral_requests SET status = 'review' WHERE request_id = ?")->execute([(int)$req['request_id']]);
    return [true, pa_priest_name($pdo, $priestId) . ' was asked to take ' . pc_ref((int)$req['request_id']) . ' on ' . pa_time_text($s, $e) . '. Waiting for their reply.'];
}

function pa_priest_name(PDO $pdo, int $priestId): string
{
    $st = $pdo->prepare('SELECT priest_name FROM church_priests WHERE priest_id = ?');
    $st->execute([$priestId]);
    return (string)($st->fetchColumn() ?: 'another priest');
}

/** The priest answers their own assignment. $answer: accept | decline. [ok, message]. */
function pa_priest_respond(PDO $pdo, array $a, array $priest, string $answer, string $note = ''): array
{
    if ((int)$a['priest_id'] !== (int)$priest['priest_id']) return [false, 'That assignment is not yours.'];
    $note = mb_substr(trim($note), 0, 255);
    if ($answer === 'accept') {
        if ($a['status'] !== 'proposed') return [false, 'This assignment is no longer waiting for your reply.'];
        $pdo->prepare("UPDATE priest_assignments SET status = 'accepted', confirmed_via = 'priest', confirmed_by = NULL, confirmed_at = NOW() WHERE assignment_id = ?")
            ->execute([(int)$a['assignment_id']]);
        pa_notify_requesters($pdo, (int)$a['assignment_id'], 'confirmed');
        return [true, 'Thank you. The assignment is confirmed.'];
    }
    if ($answer === 'decline') {
        if (!in_array($a['status'], ['proposed', 'accepted'], true) || strtotime($a['ends_at']) <= time()) return [false, 'This assignment can no longer be declined.'];
        pa_flag($pdo, (int)$a['assignment_id'], 'declined', $note ?: null);
        return [true, 'You declined. The parish office will arrange someone else.'];
    }
    return [false, 'Unknown answer.'];
}

/** The admin records a reply the priest sent by WhatsApp, with the admin and the time recorded. [ok, message]. */
function pa_record_whatsapp(PDO $pdo, array $a, string $answer, int $adminId, string $note = ''): array
{
    $note = mb_substr(trim($note), 0, 255);
    if ($answer === 'accept') {
        if ($a['status'] !== 'proposed') return [false, 'Only an assignment awaiting the priest can be confirmed.'];
        $pdo->prepare("UPDATE priest_assignments SET status = 'accepted', confirmed_via = 'whatsapp', confirmed_by = ?, confirmed_at = NOW(), response_note = ? WHERE assignment_id = ?")
            ->execute([$adminId, $note ?: null, (int)$a['assignment_id']]);
        pa_notify_requesters($pdo, (int)$a['assignment_id'], 'confirmed');
        return [true, 'WhatsApp confirmation recorded. The assignment is confirmed.'];
    }
    if ($answer === 'decline') {
        if (!in_array($a['status'], ['proposed', 'accepted'], true)) return [false, 'This assignment can no longer be declined.'];
        pa_flag($pdo, (int)$a['assignment_id'], 'declined', $note ?: 'Declined by WhatsApp');
        return [true, 'WhatsApp decline recorded. The assignment needs reassignment.'];
    }
    return [false, 'Unknown answer.'];
}

function pa_flag(PDO $pdo, int $assignmentId, string $reason, ?string $note = null): void
{
    // A visit the parishioner was told is confirmed: tell them it is being re-arranged (pa_notify_requesters)
    $was = $pdo->prepare('SELECT status FROM priest_assignments WHERE assignment_id = ?');
    $was->execute([$assignmentId]);
    $wasConfirmed = $was->fetchColumn() === 'accepted';
    $pdo->prepare("UPDATE priest_assignments SET status = 'needs_reassignment', flag_reason = ?, flagged_at = NOW(), response_note = COALESCE(?, response_note) WHERE assignment_id = ?")
        ->execute([$reason, $note, $assignmentId]);
    if ($wasConfirmed) pa_notify_requesters($pdo, $assignmentId, 'changing');
}

/**
 * Records leave and flags every UPCOMING assignment of that priest that overlaps it as "Needs Reassignment".
 * Completed assignments are never touched. [ok, message, flagged count].
 */
function pa_record_leave(PDO $pdo, array $priest, int $s, int $e, string $reason, ?int $adminId): array   // $adminId null: the priest did it
{
    if ($e <= $s) return [false, 'The leave must end after it starts.', 0];
    $pdo->prepare('INSERT INTO priest_leave (priest_id, starts_at, ends_at, reason, created_by) VALUES (?, ?, ?, ?, ?)')
        ->execute([(int)$priest['priest_id'], date('Y-m-d H:i:s', $s), date('Y-m-d H:i:s', $e), mb_substr(trim($reason), 0, 150) ?: null, $adminId]);
    $st = $pdo->prepare("SELECT assignment_id FROM priest_assignments WHERE priest_id = ? AND status IN ('proposed','accepted')
                          AND ends_at > NOW() AND starts_at < ? AND ends_at > ?");
    $st->execute([(int)$priest['priest_id'], date('Y-m-d H:i:s', $e), date('Y-m-d H:i:s', $s)]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $aid) {
        pa_flag($pdo, $aid, 'leave');
    }
    return [true, 'Leave recorded for ' . $priest['priest_name'] . '.' . ($ids ? ' ' . count($ids) . ' upcoming ' . (count($ids) === 1 ? 'assignment needs' : 'assignments need') . ' reassignment.' : ''), count($ids)];
}

/** A booking is done. Only a confirmed one that has started. */
function pa_complete(PDO $pdo, array $a, string $actorType, int $actorId): array
{
    if ($a['status'] !== 'accepted') return [false, 'Only a confirmed assignment can be completed.'];
    if (strtotime($a['starts_at']) > time()) return [false, 'This assignment has not started yet.'];
    $pdo->prepare("UPDATE priest_assignments SET status = 'completed', completed_at = NOW() WHERE assignment_id = ?")->execute([(int)$a['assignment_id']]);
    return [true, 'Marked as completed.'];
}

// ---- Telling the parishioner ----------------------------------------------------------------------------------------

/**
 * Emails the parishioner(s) a booking serves: 'confirmed' when the priest says yes (in the app, from the WhatsApp link,
 * or recorded by the office), 'changing' when a confirmed visit falls through (the priest says no or goes on leave).
 * Never stops the caller: a mail problem is only noted in the history.
 */
function pa_notify_requesters(PDO $pdo, int $assignmentId, string $kind): void
{
    require_once __DIR__ . '/user_mail.php';
    $a = pa_find($pdo, $assignmentId);
    if (!$a) return;
    $st = $pdo->prepare("SELECT r.request_id, r.service, r.church_id, u.user_name, u.user_email
                           FROM pastoral_requests r JOIN user u ON u.user_id = r.user_id
                          WHERE r.request_id = ?");
    $st->execute([(int)$a['request_id']]);
    $when = pa_time_text(strtotime($a['starts_at']), strtotime($a['ends_at']));
    $sent = 0;
    foreach ($st->fetchAll() as $r) {
        if (!filter_var($r['user_email'], FILTER_VALIDATE_EMAIL)) continue;
        try {
            $church = mail_church($pdo, (int)$r['church_id']);
            $parish = $church['church_name'] ?? 'your parish';
            $what = pa_service_label($r['service']);
            $ref = pc_ref((int)$r['request_id']);
            $first = preg_split('/\s+/', trim((string)$r['user_name']))[0] ?: 'there';
            $link = site_base_url() . '/pastoral-status.php?id=' . (int)$r['request_id'];
            if ($kind === 'confirmed') {
                $subject = "Your {$what} {$ref} is confirmed - {$parish}";
                $body = "Hello {$first},\n\nGood news: your {$what} ({$ref}) is confirmed.\n\n"
                      . 'Priest: ' . ($a['priest_name'] ?: 'a priest of the parish') . "\nWhen: {$when}\n"
                      . "\nIf this time no longer suits you, please contact the parish office.\n\nYou can see the details here:\n{$link}\n\nParish Office\n{$parish}\n";
            } else {
                $subject = "Your {$what} {$ref}: a new priest is being arranged - {$parish}";
                $body = "Hello {$first},\n\n" . ($a['priest_name'] ?: 'The priest') . " is no longer able to come for your {$what} ({$ref}) on {$when}.\n\n"
                      . "The parish office is arranging another priest and will let you know once it is confirmed. You do not need to do anything.\n\n"
                      . "You can follow it here:\n{$link}\n\nParish Office\n{$parish}\n";
            }
            if (send_plain_email($r['user_email'], $subject, $body, $church)) $sent++;
        } catch (Throwable $ex) {
            // keep going: the booking itself is already saved
        }
    }
}
