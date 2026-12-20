<?php
// Tests for priest assignments, leave, accept / decline, WhatsApp confirmation, and access.
//
//   php tests/priest_assignment_test.php                       (XAMPP: Apache and MySQL running)
//
// It builds two temporary parishes ("ZZTEST ..."), priests and requests, and removes them at the end.
require __DIR__ . '/lib.php';
require __DIR__ . '/../includes/priest_helpers.php';

zz_start($pdo, fn() => $pdo->exec("DELETE FROM church_info WHERE church_name LIKE 'ZZTEST %'"));   // cascades priests, requests, bookings

// ---- Fixtures ----------------------------------------------------------------------------------------------
$pdo->exec("INSERT INTO church_info (church_name, church_location) VALUES ('ZZTEST Parish A', 'Test'), ('ZZTEST Parish B', 'Test')");
$TA = (int)one($pdo, "SELECT church_info_id FROM church_info WHERE church_name = 'ZZTEST Parish A'");
$TB = (int)one($pdo, "SELECT church_info_id FROM church_info WHERE church_name = 'ZZTEST Parish B'");
$adminA = zz_admin($pdo, 'pa.admin.a', 'church_admin', $TA);
$adminB = zz_admin($pdo, 'pa.admin.b', 'church_admin', $TB);
$super  = zz_admin($pdo, 'pa.super', 'super_admin', null);
$uA = zz_user($pdo, 'pa.fra', $TA);  $uB = zz_user($pdo, 'pa.frb', $TA);  $uC = zz_user($pdo, 'pa.frc', $TA);
$uR = zz_user($pdo, 'pa.requester', $TA);  $uX = zz_user($pdo, 'pa.other', $TA);

$priest = function (string $name, int $church, ?int $user) use ($pdo): int {
    $pdo->prepare('INSERT INTO church_priests (church_id, user_id, priest_name, priest_title) VALUES (?, ?, ?, ?)')->execute([$church, $user, $name, 'Assistant Priest']);
    return (int)$pdo->lastInsertId();
};
$A = $priest('ZZTEST Fr A', $TA, $uA);
$B = $priest('ZZTEST Fr B', $TA, $uB);
$C = $priest('ZZTEST Fr C', $TA, $uC);
$D = $priest('ZZTEST Fr D', $TA, null);            // no account: WhatsApp only, no location
$Z = $priest('ZZTEST Fr Z', $TB, null);            // another parish

$R  = [5.9800, 116.0700];                          // the house to bless
$P2 = [5.9900, 116.0800];                          // a later booking of Fr C
$H  = [5.9500, 116.1000];                          // Hospital A
$pdo->prepare('INSERT INTO priest_leave (priest_id, starts_at, ends_at, reason) VALUES (?, NOW() - INTERVAL 1 HOUR, NOW() + INTERVAL 1 DAY, ?)')->execute([$A, 'Retreat']);

$day = fn(int $n, string $hm) => date('Y-m-d', strtotime("+$n day")) . 'T' . $hm;
$request = function (string $service, array $d) use ($pdo, $TA, $uR): int {
    $pdo->prepare("INSERT INTO pastoral_requests (user_id, church_id, service, details, status, submitted_at) VALUES (?, ?, ?, ?, 'submitted', NOW())")
        ->execute([$uR, $TA, $service, json_encode($d)]);
    return (int)$pdo->lastInsertId();
};
$blessing = fn(array $pt, string $at, string $owner = 'Olivia Owner') => $request('house_blessing', ['owner_name' => $owner, 'address' => '12 Secret Lane, Likas', 'address_geo' => $pt[0] . ',' . $pt[1], 'preferred_at' => $at, 'contact_phone' => '0123456789', 'notes' => "Grandmother of $owner is very ill"]);
$sick = fn(string $at, string $patient) => $request('sick_visit', ['patient_name' => $patient, 'communion' => 'yes', 'location' => 'Hospital A, Ward 3', 'location_geo' => $H[0] . ',' . $H[1], 'visit_at' => $at, 'contact_name' => 'Sam Son', 'contact_phone' => '0199999999', 'relationship' => 'Son']);
$reqHB   = $blessing($R, $day(0, date('H:00', strtotime('+2 hour'))), 'Henry Homeowner');
$reqS1   = $sick($day(1, '15:00'), 'Patricia Patient');
$reqS2   = $sick($day(1, '15:00'), 'Peter Patient');
$reqFun  = $request('funeral_assistance', ['deceased_name' => 'Late Larry', 'date_of_death' => date('Y-m-d'), 'funeral_at' => $day(2, '09:00'), 'venue' => 'Family home', 'venue_geo' => $R[0] . ',' . $R[1], 'contact_name' => 'Fiona', 'contact_phone' => '0111111111', 'relationship' => 'Daughter']);
$reqHB2  = $blessing($R, $day(2, '10:00'));
$reqHB3  = $blessing($P2, $day(3, '09:00'));
$reqHB4  = $blessing([$P2[0] + 0.0009, $P2[1]], $day(3, '11:00'));
$reqS3   = $sick($day(0, '10:00'), 'Rita Today');
$reqS4   = $sick($day(0, '10:00'), 'Ron Yesterday');
$reqOfB  = (function () use ($pdo, $TB, $uR) {   // a request of the other parish
    $pdo->prepare("INSERT INTO pastoral_requests (user_id, church_id, service, details, status) VALUES (?, ?, 'house_blessing', '{}', 'submitted')")->execute([$uR, $TB]);
    return (int)$pdo->lastInsertId();
})();
$get = fn(int $req) => $pdo->query('SELECT * FROM pastoral_requests WHERE request_id = ' . $req)->fetch();
$byName = fn(array $cands, int $pid) => current(array_filter($cands, fn($c) => $c['priest_id'] === $pid)) ?: null;

// ---- Sign in ------------------------------------------------------------------------------------------------
$tA = login('adminA', 'church_admin', 'zztest.pa.admin.a@example.com', "pastoral-assign.php?id=$reqHB");
$tB = login('adminB', 'church_admin', 'zztest.pa.admin.b@example.com', 'priests-manage.php');
login('super', 'super_admin', 'zztest.pa.super@example.com');
$tFrA = login('frA', 'user', 'zztest.pa.fra@example.com', 'profile.php');   // the session's token (priest-portal.php only has forms once there are assignments)
$tFrB = login('frB', 'user', 'zztest.pa.frb@example.com', 'profile.php');
$tFrC = login('frC', 'user', 'zztest.pa.frc@example.com', 'profile.php');
login('req', 'user', 'zztest.pa.requester@example.com');
login('other', 'user', 'zztest.pa.other@example.com');
$assign = fn(int $req, int $p, int $s, int $min, string $who = 'adminA', ?string $tok = null) => http($who, "pastoral-assign.php?id=$req",
    ['csrf' => $tok ?? $GLOBALS['tA'], 'action' => 'assign', 'priest_id' => $p, 'date' => date('Y-m-d', $s), 'start' => date('H:i', $s), 'minutes' => $min]);
$booking = fn(int $req) => pa_request_booking($pdo, $req);

// =====================================================================================================
section('1. Father A is on leave; Father B is the first available priest and is suggested');
$s = time();
$cands = pa_candidates($pdo, $TA, $s, $s + 3600, $R);
$a = $byName($cands, $A); $b = $byName($cands, $B); $c = $byName($cands, $C);
check(!$a['available'] && str_starts_with($a['reason'], 'On leave'), 'Father A is not available: on leave');
check($b['available'] && $b['distance_m'] === null && $b['loc'] === 'none', 'Father B is available; with no confirmed booking nearby his distance is unknown');
check(pa_suggest($cands)['priest_id'] === $B, 'Father B is the suggestion (the first available priest)');
$page = http('adminA', "pastoral-assign.php?id=$reqHB&date=" . date('Y-m-d', $s + 300) . '&start=' . date('H:i', $s + 300))['body'];
check((bool)preg_match('/<option value="' . $B . '"[^>]*selected>ZZTEST Fr B</', $page), 'The assignment card has Father B already chosen');
check((bool)preg_match('/<option disabled>ZZTEST Fr A · On leave/', $page), 'Father A is listed as not free (on leave) and cannot be chosen');

section('4. A priest whose distance is unknown can still be chosen manually');
check($c['available'] && $c['distance_m'] === null, 'Father C is available with an unknown distance');
$assign($reqHB, $C, $s + 300, 60);
check(($bk = $booking($reqHB)) && (int)$bk['priest_id'] === $C && $bk['status'] === 'proposed', 'Admin selects Father C manually: assigned, awaiting his reply');
$assign($reqHB2, $A, strtotime($day(0, '23:00')), 30);
check(!$booking($reqHB2), 'Saving Father A while he is on leave is refused by the server');

section('2. A sick visit is booked with Father B, who accepts it in the app');
$rs = strtotime($day(1, '14:00'));
$assign($reqS1, $B, $rs, 30);
$sb = $booking($reqS1);
check($sb && (int)$sb['priest_id'] === $B && $sb['status'] === 'proposed', 'Sick visit assigned to Father B, awaiting his reply');
http('frB', 'priest-portal.php', ['csrf' => $tFrB, 'action' => 'accept', 'assignment_id' => (int)$sb['assignment_id']]);
check(one($pdo, 'SELECT CONCAT(status, ":", confirmed_via) FROM priest_assignments WHERE assignment_id = ?', [(int)$sb['assignment_id']]) === 'accepted:priest', 'He accepts it in the app');
$st = http('req', "pastoral-status.php?id=$reqS1")['body'];
check(str_contains($st, 'Confirmed') && str_contains($st, '2:00–2:30 PM'), 'The requester sees "Confirmed" and the confirmed time');
$tt = http('adminA', 'pastoral-timetable.php?week=' . date('Y-m-d', $rs))['body'];
check(str_contains($tt, pc_ref($reqS1)) && str_contains($tt, 'ZZTEST Fr B'), 'The confirmed visit is on the weekly timetable');

section('3. A funeral booking blocks an overlapping house blessing or home visit for the same priest');
$fs = strtotime($day(2, '09:00'));
$assign($reqFun, $B, $fs, 120);
$fb = $booking($reqFun);
$noWarn = fn(string $html) => !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Undefined (array key|variable)/', $html);
$page = http('adminA', "pastoral-assign.php?id=$reqFun")['body'];
check(str_contains($page, 'Waiting for') && str_contains($page, 'in the app') && $noWarn($page), 'A proposed booking\'s screen says the priest can answer in the app, with no PHP warnings');
$page = http('adminA', "pastoral-assign.php?id=$reqS1")['body'];
check(str_contains($page, 'Confirmed') && $noWarn($page), 'A confirmed visit\'s screen shows it as confirmed, with no PHP warnings');
http('adminA', "pastoral-assign.php?id=$reqFun", ['csrf' => $tA, 'action' => 'whatsapp_accept', 'note' => 'Replied 2:15 PM']);
$fb = pa_find($pdo, (int)$fb['assignment_id']);
check($fb['status'] === 'accepted' && $fb['confirmed_via'] === 'whatsapp' && (int)$fb['confirmed_by'] === $adminA && $fb['confirmed_at'] !== null, 'Funeral assigned to Father B; WhatsApp confirmation recorded with the admin and the time');
$b = $byName(pa_candidates($pdo, $TA, strtotime($day(2, '10:00')), strtotime($day(2, '11:00')), $R), $B);
check(!$b['available'] && str_starts_with($b['reason'], 'Booked: Funeral'), 'House blessing 10–11 a.m. the same day: Father B shows "Booked: Funeral"');
$b = $byName(pa_candidates($pdo, $TA, strtotime($day(2, '10:30')), strtotime($day(2, '11:00')), $R), $B);
check(!$b['available'], 'A home visit at 10:30 is blocked too');
$assign($reqHB2, $B, strtotime($day(2, '10:00')), 60);
check(!$booking($reqHB2), 'Saving Father B for the overlapping blessing is refused by the server');

section('5. A future appointment uses the priest\'s schedule and his confirmed planned location');
$assign($reqHB3, $C, strtotime($day(3, '09:00')), 60);
$c3 = $booking($reqHB3);
check((int)$c3['priest_id'] === $C, 'Father C is assigned the 9 a.m. blessing on day 3');
$cands = pa_candidates($pdo, $TA, strtotime($day(3, '11:00')), strtotime($day(3, '12:00')), [$P2[0] + 0.0009, $P2[1]]);
$c = $byName($cands, $C);
check($c['distance_m'] === null, 'While his 9 a.m. booking is not yet confirmed, it is not used as his location');
http('frC', 'priest-portal.php', ['csrf' => $tFrC, 'action' => 'accept', 'assignment_id' => (int)$c3['assignment_id']]);
$cands = pa_candidates($pdo, $TA, strtotime($day(3, '11:00')), strtotime($day(3, '12:00')), [$P2[0] + 0.0009, $P2[1]]);
$c = $byName($cands, $C); $b = $byName($cands, $B);
check($c['loc'] === 'planned' && $c['distance_m'] < 200, 'Once confirmed, the 11 a.m. request is measured from that booking (' . round($c['distance_m']) . ' m)');
check($b['distance_m'] === null && $b['loc'] === 'none', 'Father B has no confirmed booking near that time, so his distance is unknown');
check(pa_suggest($cands)['priest_id'] === $C, 'So Father C is suggested for day 3');
$c = $byName(pa_candidates($pdo, $TA, strtotime($day(3, '09:30')), strtotime($day(3, '10:30')), $R), $C);
check(!$c['available'], 'His schedule blocks an overlapping time on day 3');

// =====================================================================================================
section('7. Church Admins and priests see only what their permissions allow');
check(http('adminB', "pastoral-assign.php?id=$reqHB")['code'] === 302, 'Another parish\'s admin cannot open the assignment screen');
$assign($reqHB2, $Z, strtotime($day(4, '10:00')), 60, 'adminB', $tB);
check(!$booking($reqHB2), '...nor assign it (with their own valid session)');
check(!str_contains(http('adminB', 'priests-manage.php')['body'], 'ZZTEST Fr B') && !str_contains(http('adminB', 'pastoral-schedule.php')['body'], 'ZZTEST Fr B'), 'Their priest list and schedule show only their own parish');
$pm = http('adminA', 'priests-manage.php')['body'];
check(str_contains($pm, 'ZZTEST Fr B') && !str_contains($pm, 'Share my location') && !str_contains($pm, 'Open map'), 'The parish\'s own admin manages its priests (no live locations are kept)');
check(http('super', 'priests-manage.php')['code'] === 302, 'The Super Admin does not manage a parish\'s priests');
$sp = http('super', "pastoral-schedule.php?church=$TA");
check($sp['code'] === 200 && !str_contains($sp['body'], 'priests-manage.php'), 'The Super Admin can view the schedule, without the controls');
check(!str_contains(http('adminA', 'pastoral-schedule.php')['body'], 'Hospital round'), 'Hospital rounds are gone from the schedule');
$port = http('frA', 'priest-portal.php')['body'];
check(!str_contains($port, 'Late Larry') && !str_contains($port, 'Funeral'), 'Father A\'s page shows none of Father B\'s assignments');
$before = one($pdo, 'SELECT status FROM priest_assignments WHERE assignment_id = ?', [(int)$fb['assignment_id']]);
http('frA', 'priest-portal.php', ['csrf' => $tFrA, 'action' => 'decline', 'assignment_id' => (int)$fb['assignment_id']]);
check(one($pdo, 'SELECT status FROM priest_assignments WHERE assignment_id = ?', [(int)$fb['assignment_id']]) === $before, 'Father A cannot decline Father B\'s funeral by sending its number');
foreach (['pastoral-assign.php?id=' . $reqHB, 'pastoral-schedule.php', 'priests-manage.php'] as $u) check(http('frA', $u)['code'] === 302, 'A priest cannot open ' . strtok($u, '?'));
$port = http('frC', 'priest-portal.php')['body'];
$pending = $booking($reqHB);
check((int)$pending['priest_id'] === $C && $pending['status'] === 'proposed' && str_contains($port, pc_ref($reqHB)), 'Father C sees the blessing he has not answered yet (service, time, place)');
check(!str_contains($port, 'Henry Homeowner'), '...but not the family\'s name until he accepts it');
check(!str_contains($port, 'Grandmother of Henry Homeowner'), '...nor the pastoral note');
check(str_contains($port, 'Olivia Owner') && str_contains($port, '0123456789'), 'For the blessing he accepted (day 3) he does see the name and contact details');
check(http('req', 'priest-portal.php')['code'] === 302 && http('req', "pastoral-assign.php?id=$reqHB")['code'] === 302, 'A requester cannot open the priest or admin pages');
$st = http('req', "pastoral-status.php?id=$reqFun")['body'];
check(str_contains($st, 'Confirmed') && !preg_match('/5\.9\d{3}|116\.\d{3}/', $st), 'The requester sees their confirmed time and no locations');
check(http('other', "pastoral-status.php?id=$reqFun")['code'] === 302, 'Nobody else can open that request\'s status');

// =====================================================================================================
section('Priests accept or decline their own assignments');
http('frC', 'priest-portal.php', ['csrf' => $tFrC, 'action' => 'decline', 'assignment_id' => (int)$pending['assignment_id'], 'note' => 'Hospital duty']);
$p = pa_find($pdo, (int)$pending['assignment_id']);
check($p['status'] === 'needs_reassignment' && $p['flag_reason'] === 'declined' && $p['response_note'] === 'Hospital duty', 'Father C declines: "Needs Reassignment", with his reason for the admin');
$st = http('req', "pastoral-status.php?id=$reqHB")['body'];
check(str_contains($st, 'Being rescheduled') && !str_contains($st, 'Hospital duty'), 'The requester sees "Being rescheduled" (not the priest\'s reason)');
check(str_contains(http('adminA', 'pastoral-schedule.php')['body'], 'Needs Reassignment'), 'The schedule lists it under Needs Reassignment');
$assign($reqHB, $D, time() + 600, 60);
check((int)$booking($reqHB)['priest_id'] === $D && $booking($reqHB)['status'] === 'proposed', 'Admin chooses another priest (Father D)');

// =====================================================================================================
section('6. Newly recorded leave flags upcoming assignments and leaves completed ones alone');
$book = function (int $req, string $from, string $to, string $status) use ($pdo, $TA, $B): int {
    $pdo->prepare("INSERT INTO priest_assignments (church_id, kind, request_id, priest_id, service, starts_at, ends_at, status, confirmed_via, confirmed_at, completed_at)
                   VALUES (?, 'request', ?, ?, 'sick_visit', $from, $to, ?, 'priest', NOW(), " . ($status === 'completed' ? $to : 'NULL') . ")")->execute([$TA, $req, $B, $status]);
    return (int)$pdo->lastInsertId();
};
$today = $book($reqS3, 'NOW() - INTERVAL 10 MINUTE', 'NOW() + INTERVAL 20 MINUTE', 'accepted');
$past = $book($reqS4, 'NOW() - INTERVAL 1 DAY', 'NOW() - INTERVAL 23 HOUR', 'completed');
$tA = csrf_of(http('adminA', 'priests-manage.php')['body']) ?: $tA;
http('adminA', 'priests-manage.php', ['csrf' => $tA, 'action' => 'add_leave', 'priest_id' => $B, 'from' => date('Y-m-d', strtotime('-2 day')), 'to' => date('Y-m-d', strtotime('+3 day')), 'reason' => 'Sick leave']);
$statusOf = fn(int $id) => one($pdo, 'SELECT CONCAT(status, ":", COALESCE(flag_reason, "")) FROM priest_assignments WHERE assignment_id = ?', [$id]);
check($statusOf($today) === 'needs_reassignment:leave' && $statusOf((int)$sb['assignment_id']) === 'needs_reassignment:leave' && $statusOf((int)$fb['assignment_id']) === 'needs_reassignment:leave', 'Leave flags today\'s visit, tomorrow\'s visit and the funeral: "Needs Reassignment"');
check($statusOf($past) === 'completed:', 'Yesterday\'s completed booking is untouched');
check(str_contains(http('req', "pastoral-status.php?id=$reqS4")['body'], 'Completed'), 'The requester of the completed visit sees "Completed"');
check(str_contains(http('req', "pastoral-status.php?id=$reqS1")['body'], 'Being rescheduled'), 'The requester of a flagged visit sees "Being rescheduled"');
$tA = csrf_of(http('adminA', "pastoral-assign.php?id=$reqS1")['body']) ?: $tA;
// Father D already has the blessing from 10 minutes from now: moving today's visit onto that time must be refused.
$assign($reqS3, $D, time() + 300, 30);
check((int)$booking($reqS3)['priest_id'] === $B, 'Moving today\'s visit onto a time Father D is already booked is refused (nothing moves)');
$assign($reqS1, $D, $rs, 30);
check((int)$booking($reqS1)['priest_id'] === $D && $booking($reqS1)['status'] === 'proposed', 'Tomorrow\'s visit is reassigned to Father D');
check(str_contains(http('req', "pastoral-status.php?id=$reqS1")['body'], 'Being confirmed'), 'Its requester sees it being confirmed again');

// =====================================================================================================
section('8. The one-card assignment: Assign & WhatsApp, Confirm, Change Priest');
require_once __DIR__ . '/../includes/priest_whatsapp.php';
$pdo->prepare("UPDATE church_priests SET priest_whatsapp = '60123456789' WHERE priest_id = ?")->execute([$C]);
$reqC = $sick($day(5, '10:00'), 'Carl Card');
$send = fn(array $f) => js(http('adminA', "pastoral-assign.php?id=$reqC", $f + ['csrf' => $tA, 'ajax' => '1']));
$card = fn(string $q = '', string $who = 'adminA') => http($who, "pastoral-assign.php?id=$reqC$q")['body'];
$page = $card();
check(str_contains($page, 'Pending Assignment') && str_contains($page, 'Assigned Priest') && str_contains($page, '10:00 – 10:30 AM') && $noWarn($page), 'A new request shows "Pending Assignment", its time and the priest list');
check(str_contains(http('adminA', 'pastoral-manage.php')['body'], 'class="pm-assign" href="pastoral-assign.php?id=' . $reqC . '"'), 'The request list has an Assign button for it');
$f = ['action' => 'assign', 'whatsapp' => '1', 'date' => substr($day(5, ''), 0, 10), 'start' => '10:00', 'minutes' => 30];
$r = $send(['priest_id' => $Z] + $f);
check(($r['ok'] ?? null) === false && !$booking($reqC), 'A priest of another parish is refused');
// On the office PC the link must be the Cloudflare one, never localhost. (A test server never starts a real link.)
$_SERVER['SCRIPT_NAME'] = '/church-management-system/pastoral-assign.php';   // as on the website (this runs on the command line)
$realTunnel = pw_public_root();
if (!$realTunnel) {
    if (parse_url($GLOBALS['ZZ_BASE'], PHP_URL_PORT)) {   // not on Apache: there the link would really be started
        $r = $send(['priest_id' => $C] + $f);
        check(($r['ok'] ?? false) && $r['url'] === null && $booking($reqC)['status'] === 'proposed' && $booking($reqC)['reply_token'] === null && str_contains($card(), 'could not be started'),
            'No link possible: the booking is saved, no localhost link is sent, and the card says why');
    }
    $fake = proc_open([PHP_BINARY, '-S', 'localhost:20245', __DIR__ . '/fake_tunnel.php'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
    register_shutdown_function(fn() => proc_terminate($fake));
    for ($i = 0; $i < 20 && !pw_public_root(); $i++) usleep(200000);
}
$r = $send(['priest_id' => $C] + $f);
parse_str((string)parse_url($r['url'] ?? '', PHP_URL_QUERY), $wa);
$tok1 = preg_match('/priest-reply\.php\?t=([a-f0-9]{48})/', $wa['text'] ?? '', $m) ? $m[1] : '';
check(($r['ok'] ?? false) && str_starts_with((string)$r['url'], 'https://wa.me/60123456789?') && $tok1 !== '' && $booking($reqC)['status'] === 'proposed', 'Assign & WhatsApp saves the booking and gives the WhatsApp message with the answer link');
check(str_contains($wa['text'] ?? '', "Please tap to answer Yes or No:\nhttps://") && str_contains($wa['text'], '.trycloudflare.com/') && !preg_match('/localhost|127\.0\.0\.1/', $wa['text']), 'The link in the message is the Cloudflare one, not localhost');
check(str_starts_with($wa['text'], "Dear ZZTEST Fr C,\n\nThe parish office of ZZTEST Parish A would like to ask you for a Sick Visit (" . pc_ref($reqC) . "):\n📅 ") && str_contains($wa['text'], '10:00–10:30 AM') && str_contains($wa['text'], "\n📍 Hospital A, Ward 3\n") && str_ends_with($wa['text'], 'Thank you, Father.'), 'The message reads as designed: greeting, service, date, place, link, thanks');
check(!str_contains($wa['text'] ?? 'Carl Card', 'Carl Card'), 'The WhatsApp message does not name the patient');
$page = $card();
check(str_contains($page, 'Awaiting Reply') && str_contains($page, 'Confirm</button>') && str_contains($page, 'Change Priest') && $noWarn($page), 'Then the card shows Awaiting Reply, with Confirm and Change Priest');
$state = json_decode($card('&state=1'), true)['state'] ?? '';
$r = $send(['priest_id' => $D] + $f);
check(($r['ok'] ?? false) && $r['url'] === null && (int)$booking($reqC)['priest_id'] === $D, 'Change Priest: moved to Father D (no WhatsApp number, so no message)');
check($tok1 !== '' && pw_find_by_token($pdo, $tok1) === null, 'Father C\'s old answer link stops working, so he cannot answer for Father D');
http('adminA', "pastoral-assign.php?id=$reqC", ['csrf' => $tA, 'action' => 'whatsapp_accept']);
check($booking($reqC)['status'] === 'accepted' && str_contains($card(), 'Confirmed by ZZTEST'), 'Confirm: the visit is confirmed, with the admin who confirmed it');
$now = json_decode($card('&state=1'), true)['state'] ?? '';
check($state !== '' && $now !== '' && $now !== $state, 'The open card can see that the booking changed, so it refreshes by itself');
$page = $card('&change=1');
check(str_contains($page, 'ZZTEST Fr D (booked now)') && !preg_match('/<option value="' . $D . '"[^>]*selected/', $page) && $noWarn($page), 'Change Priest suggests somebody else than the one booked now');
$page = $card('', 'super');
check(str_contains($page, 'View only') && !str_contains($page, 'name="action"') && !str_contains($card('&change=1', 'super'), 'name="action"'), 'The Super Admin sees the card without any buttons');
check(http('frA', "pastoral-assign.php?id=$reqC&state=1")['code'] === 302, 'A priest account cannot read the card\'s state');

section('9. The schedule card: totals, priest filter, days');
$nums = fn(string $h) => preg_match_all('/<dd>(\d+)<\/dd>/', $h, $m) ? array_map('intval', $m[1]) : [];
$count = fn(string $where) => (int)one($pdo, "SELECT COUNT(*) FROM priest_assignments WHERE church_id = ? AND ends_at > NOW() - INTERVAL 1 DAY AND $where", [$TA]);
$sch = http('adminA', 'pastoral-schedule.php')['body'];
check($nums($sch) === [$count("status IN ('proposed','accepted')"), $count("status = 'accepted'"), $count("status = 'proposed'")] && $nums($sch)[0] > 0 && $noWarn($sch), 'Appointments, Confirmed and Awaiting Reply are the real numbers');
check(str_contains($sch, date('j F Y', strtotime($day(5, '10:00')))) && str_contains($sch, 'href="pastoral-assign.php?id=' . $reqC . '"'), 'An appointment is listed under its date and opens its card');
check(!preg_match('/Carl Card|Patricia Patient|Secret Lane|Hospital A/', $sch), 'No names or addresses of parishioners on the schedule');
$reqN = $sick($day(6, '10:00'), 'Nora New');
$sch = http('adminA', 'pastoral-schedule.php')['body'];
check(str_contains($sch, 'Needs a priest') && str_contains($sch, 'pastoral-assign.php?id=' . $reqN . '"') && str_contains($sch, 'Pending Assignment'), 'A request without a priest is at the top');
$one = http('adminA', "pastoral-schedule.php?priest=$D")['body'];
check($nums($one)[0] === $count("status IN ('proposed','accepted') AND priest_id = " . (int)$D) && str_contains($one, 'id=' . $reqC . '"') && !str_contains($one, 'id=' . $reqN . '"')
    && !preg_match('/psx-who">.*?<\/svg>\s*ZZTEST Fr [ABC]/s', $one), 'Choosing a priest shows only his appointments and totals');
check($nums(http('adminA', "pastoral-schedule.php?priest=$Z")['body']) === $nums($sch), 'A priest of another parish in the address is ignored');

// =====================================================================================================
section('10. The priest\'s own page from WhatsApp: leave and timetable, without signing in');
require_once __DIR__ . '/../includes/priest_page.php';
$tA = csrf_of(http('adminA', 'priests-manage.php')['body']);
$r = js(http('adminA', 'priests-manage.php', ['csrf' => $tA, 'action' => 'send_page', 'priest_id' => $C, 'ajax' => '1']));
parse_str((string)parse_url($r['url'] ?? '', PHP_URL_QUERY), $wa);
$wa['text'] ??= '';
$k = preg_match('/https:\/\/[a-z0-9-]+\.trycloudflare\.com\/\S*priest-page\.php\?k=(\S+)/', $wa['text'], $m) ? $m[1] : '';
check(str_starts_with((string)($r['url'] ?? ''), 'https://wa.me/60123456789?') && $k !== '' && str_contains($wa['text'], 'Dear ZZTEST Fr C,'), 'The office sends Father C his page: a WhatsApp message with a Cloudflare link');
$r = js(http('adminA', 'priests-manage.php', ['csrf' => $tA, 'action' => 'send_page', 'priest_id' => $D, 'ajax' => '1']));
check(($r['ok'] ?? null) === false && ($r['url'] ?? null) === null, 'A priest without a number: nothing to send');
$r = js(http('adminA', 'priests-manage.php', ['csrf' => $tA, 'action' => 'send_page', 'priest_id' => $Z, 'ajax' => '1']));
check(($r['ok'] ?? null) === false, 'A priest of another parish cannot be sent a page');

$dayOf = fn(int $n) => date('Y-m-d', strtotime("+$n day"));
$visit = fn(int $n, string $hm, string $status) => (function () use ($pdo, $TA, $C, $sick, $day, $n, $hm, $status) {
    $s = $day($n, $hm);
    $pdo->prepare("INSERT INTO priest_assignments (church_id, request_id, priest_id, service, starts_at, ends_at, status) VALUES (?, ?, ?, 'sick_visit', ?, ? + INTERVAL 30 MINUTE, ?)")
        ->execute([$TA, $sick($s, 'Vera Visit'), $C, $s, $s, $status]);
    return (int)$pdo->lastInsertId();
})();
$v1 = $visit(20, '10:00', 'accepted');
$v2 = $visit(40, '10:00', 'proposed');
$url = "priest-page.php?k=$k";
$pg = http('phone', $url);   // a phone that has never signed in
check($pg['code'] === 200 && str_contains($pg['body'], 'ZZTEST Fr C') && str_contains($pg['body'], date('l, j F Y', strtotime($dayOf(20)))) && str_contains($pg['body'], 'Download my timetable') && $noWarn($pg['body']), 'Father C opens it without signing in and sees his visits');
check(!preg_match('/Vera Visit|ZZTEST Fr [ABD]|Sam Son/', $pg['body']), 'No parishioner names and no other priest on it');
$sig = substr($k, -40);
check(str_contains(http('x1', 'priest-page.php?k=' . substr($k, 0, -1) . (substr($k, -1) === '0' ? '1' : '0'))['body'], 'no longer works')
    && str_contains(http('x1', "priest-page.php?k=$B-" . explode('-', $k)[1] . "-$sig")['body'], 'no longer works')
    && str_contains(http('x1', "priest-page.php?k=$C-" . date('Ymd', strtotime('+5 year')) . "-$sig")['body'], 'no longer works')
    && str_contains(http('x1', 'priest-page.php')['body'], 'no longer works'), 'A changed link (signature, another priest, a later date, or none) is refused');
$old = $pdo->query("SELECT * FROM church_priests WHERE priest_id = $C")->fetch();
$past = (int)date('Ymd', strtotime('-1 day'));
check(pp_find($pdo, $C . '-' . $past . '-' . pp_sign($old, $past)) === null, 'A link past its last day is refused');

$pdf = http('phone', "$url&pdf=1");
$xref = preg_match('/startxref\n(\d+)/', $pdf['body'], $m) ? (int)$m[1] : -1;
check(stripos($pdf['head'], 'application/pdf') !== false && stripos($pdf['head'], 'attachment; filename="Timetable ZZTEST Fr C') !== false && str_starts_with($pdf['body'], '%PDF-1.4') && substr($pdf['body'], $xref, 4) === 'xref', 'The timetable downloads as a PDF file');
check(str_contains($pdf['body'], '(' . date('l, j F Y', strtotime($dayOf(20))) . ')') && str_contains($pdf['body'], '(Sick Visit)') && str_contains($pdf['body'], '(Confirmed)') && str_contains($pdf['body'], '(Not answered yet)') && !str_contains($pdf['body'], 'Vera Visit'), 'It lists the visits by day, without the patient\'s name');
$many = array_fill(0, 30, ['starts_at' => $dayOf(1) . ' 09:00:00', 'ends_at' => $dayOf(1) . ' 09:30:00', 'service' => 'sick_visit', 'status' => 'accepted', 'request_id' => 1, 'place' => 'Wad (3) \\ Queen – 病房 ' . str_repeat('Jalan ', 30)]);
$big = pp_timetable_pdf($old + ['church_name' => 'ZZTEST Parish A'], $many, []);
check(preg_match('/\/Count (\d+)/', $big, $m) && (int)$m[1] > 2 && str_contains($big, '\\(3\\)') && preg_match_all('/%%EOF/', $big) === 1, 'A long timetable runs over several pages; brackets and other alphabets do not break it');

$tok = csrf_of($pg['body']);
$save = fn(array $f, string $who = 'phone') => http($who, $url, $f + ['csrf' => $tok, 'action' => 'add_leave', 'k' => $k]);
$leaves = fn() => $pdo->query("SELECT * FROM priest_leave WHERE priest_id = $C ORDER BY leave_id")->fetchAll();
$n0 = count($leaves());
http('phone', $url, ['csrf' => 'wrong', 'action' => 'add_leave', 'k' => $k, 'from' => $dayOf(30), 'to' => $dayOf(31)]);
$save(['from' => $dayOf(-2), 'to' => $dayOf(1)]);
$save(['from' => $dayOf(31), 'to' => $dayOf(30)]);
$save(['from' => 'soon', 'to' => '']);
check(count($leaves()) === $n0, 'Refused: no valid form token, a day in the past, the last day before the first, text instead of a date');
$save(['from' => $dayOf(30), 'to' => $dayOf(32), 'reason' => 'Retreat <b>']);
$l = $leaves()[$n0] ?? null;
check($l && $l['starts_at'] === $dayOf(30) . ' 00:00:00' && $l['ends_at'] === $dayOf(32) . ' 23:59:00' && $l['created_by'] === null, 'Father C adds three whole days of leave from his phone');
$pm = http('adminA', 'priests-manage.php')['body'];
check(str_contains($pm, pp_leave_text($l)) && str_contains($pm, 'Added by the priest') && str_contains($pm, 'Retreat &lt;b&gt;') && $noWarn($pm), 'The parish office sees it at once, marked "Added by the priest"');
check(!current(array_filter(pa_candidates($pdo, $TA, strtotime($dayOf(31) . ' 10:00'), strtotime($dayOf(31) . ' 11:00'), null), fn($c) => $c['priest_id'] === $C))['available'], 'He is no longer offered for visits on those days');
$ask = $save(['from' => $dayOf(20), 'to' => $dayOf(20)]);
check(str_contains($ask['body'], 'You have a visit on those days') && count($leaves()) === $n0 + 1 && one($pdo, 'SELECT status FROM priest_assignments WHERE assignment_id = ?', [$v1]) === 'accepted', 'Leave over a visit: he is asked first, and nothing is saved yet');
$save(['from' => $dayOf(20), 'to' => $dayOf(20), 'sure' => '1']);
check(count($leaves()) === $n0 + 2 && one($pdo, 'SELECT status FROM priest_assignments WHERE assignment_id = ?', [$v1]) === 'needs_reassignment' && one($pdo, 'SELECT status FROM priest_assignments WHERE assignment_id = ?', [$v2]) === 'proposed', 'After "Yes" it is saved and only that visit goes to "Needs Reassignment"');
$ofB = (int)one($pdo, 'SELECT leave_id FROM priest_leave WHERE priest_id = ? LIMIT 1', [$B]);
http('phone', $url, ['csrf' => $tok, 'action' => 'remove_leave', 'k' => $k, 'leave_id' => $ofB]);
http('phone', $url, ['csrf' => $tok, 'action' => 'remove_leave', 'k' => $k, 'leave_id' => (int)$l['leave_id']]);
check($ofB && one($pdo, 'SELECT 1 FROM priest_leave WHERE leave_id = ?', [$ofB]) && !one($pdo, 'SELECT 1 FROM priest_leave WHERE leave_id = ?', [(int)$l['leave_id']]), 'He can remove his own leave, never another priest\'s');
http('adminA', 'priests-manage.php', ['csrf' => $tA, 'action' => 'set_whatsapp', 'priest_id' => $C, 'whatsapp' => '012-999 8888']);
check(str_contains(http('phone', $url)['body'], 'no longer works') && http('phone', "$url&pdf=1")['code'] === 200 && !str_starts_with(http('phone', "$url&pdf=1")['body'], '%PDF'), 'Changing his WhatsApp number stops the links sent before');

finish();
