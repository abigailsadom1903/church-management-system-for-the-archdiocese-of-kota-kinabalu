<?php
// Tests for Event Organizers + the event community chat.
//
//   php tests/event_organizers_test.php                       (XAMPP: Apache and MySQL running)
//   php tests/event_organizers_test.php http://localhost/church-management-system/
//
// Part A checks the permission rules in includes/event_access.php directly.
// Part B signs in through the real login page as each kind of person and calls the real pages,
// so every backend endpoint is checked the way a browser (or an attacker with a hand-made request) would hit it.
// It creates its own temporary churches' events, accounts and registrations (all named "ZZTEST ...")
// and deletes them again at the end, even when a test fails.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/event_access.php';

$BASE = rtrim($argv[1] ?? 'http://localhost/church-management-system/', '/') . '/';
const PW = 'ZZtest#Pass2026';

$pass = 0; $fail = 0;
function check(bool $ok, string $what): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32mPASS\033[0m $what\n"; }
    else { $fail++; echo "  \033[31mFAIL\033[0m $what\n"; }
}
function section(string $t): void { echo "\n== $t ==\n"; }
function one(PDO $pdo, string $sql, array $a = []) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); }

// ---- Fixtures -------------------------------------------------------------------------------------
$churches = $pdo->query('SELECT church_info_id FROM church_info ORDER BY church_info_id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
if (count($churches) < 2) exit("Needs at least two churches in church_info.\n");
[$CH_A, $CH_B] = array_map('intval', $churches);

$ids = ['admin' => [], 'user' => [], 'event' => []];
function cleanup(PDO $pdo, array $ids): void
{
    if ($ids['event']) $pdo->exec('DELETE FROM events WHERE event_id IN (' . implode(',', $ids['event']) . ')');      // cascades: registrations, organizers, chat
    if ($ids['user'])  $pdo->exec('DELETE FROM user WHERE user_id IN (' . implode(',', $ids['user']) . ')');
    if ($ids['admin']) $pdo->exec('DELETE FROM admin WHERE admin_id IN (' . implode(',', $ids['admin']) . ')');
}
// Leftovers from an earlier run that stopped half way.
$pdo->exec("DELETE FROM events WHERE title LIKE 'ZZTEST %'");
$pdo->exec("DELETE FROM user WHERE user_email LIKE 'zztest.%@example.com'");
$pdo->exec("DELETE FROM admin WHERE admin_email LIKE 'zztest.%@example.com'");

register_shutdown_function(function () use ($pdo, &$ids) { cleanup($pdo, $ids); echo "\n(temporary test data removed)\n"; });

$hash = password_hash(PW, PASSWORD_DEFAULT);
function mk_admin(PDO $pdo, string $key, string $role, ?int $church, array &$ids): int
{
    global $hash;
    $pdo->prepare('INSERT INTO admin (admin_name, admin_email, admin_password, admin_role, church_id) VALUES (?, ?, ?, ?, ?)')
        ->execute(["ZZTEST $key", "zztest.$key@example.com", $hash, $role, $church]);
    return $ids['admin'][] = (int)$pdo->lastInsertId();
}
function mk_user(PDO $pdo, string $key, int $church, int $verified, array &$ids): int
{
    global $hash;
    $pdo->prepare('INSERT INTO user (church_id, user_name, user_email, user_password, user_verified) VALUES (?, ?, ?, ?, ?)')
        ->execute([$church, "ZZTEST $key", "zztest.$key@example.com", $hash, $verified]);
    return $ids['user'][] = (int)$pdo->lastInsertId();
}
function mk_event(PDO $pdo, string $key, int $church, int $reg, int $weekly, array &$ids): int
{
    $pdo->prepare('INSERT INTO events (church_id, title, category, event_type, event_date, start_time, registration_required, repeat_weekly) VALUES (?, ?, \'event\', \'Community\', ?, \'19:00:00\', ?, ?)')
        ->execute([$church, "ZZTEST $key", date('Y-m-d', strtotime('+10 days')), $reg, $weekly]);
    return $ids['event'][] = (int)$pdo->lastInsertId();
}
function mk_reg(PDO $pdo, int $event, int $user, string $name): array
{
    $code = ev_pass_code_test();
    $pdo->prepare('INSERT INTO event_registrations (event_id, user_id, name, email, people, pass_code) VALUES (?, ?, ?, ?, 2, ?)')
        ->execute([$event, $user, $name, strtolower(str_replace(' ', '.', $name)) . '@example.com', $code]);
    return [(int)$pdo->lastInsertId(), $code];
}
function ev_pass_code_test(): string { $a = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; $s = ''; for ($i = 0; $i < 12; $i++) $s .= $a[random_int(0, 30)]; return $s; }

$adminA = mk_admin($pdo, 'admin.a', 'church_admin', $CH_A, $ids);
$adminB = mk_admin($pdo, 'admin.b', 'church_admin', $CH_B, $ids);
$super  = mk_admin($pdo, 'super', 'super_admin', null, $ids);
$uOrg   = mk_user($pdo, 'organizer', $CH_A, 1, $ids);
$uPart  = mk_user($pdo, 'participant', $CH_A, 1, $ids);
$uOther = mk_user($pdo, 'other', $CH_A, 1, $ids);       // same parish, not registered
$uOut   = mk_user($pdo, 'outsider', $CH_B, 1, $ids);    // another parish
$uUnver = mk_user($pdo, 'unverified', $CH_A, 0, $ids);
$evA    = mk_event($pdo, 'Event A', $CH_A, 1, 0, $ids);
$evA2   = mk_event($pdo, 'Event A2', $CH_A, 1, 0, $ids);
$evB    = mk_event($pdo, 'Event B', $CH_B, 1, 0, $ids);
$evWeek = mk_event($pdo, 'Weekly', $CH_A, 0, 1, $ids);
[$ridPart, $codePart] = mk_reg($pdo, $evA, $uPart, 'ZZTEST participant');
[$ridOutA2] = mk_reg($pdo, $evA2, $uOut, 'ZZTEST outsider');
[, $codeA2] = mk_reg($pdo, $evA2, $uOther, 'ZZTEST other');

function as_who(string $role, int $id): void { $_SESSION = ['role' => $role, 'user_id' => $id]; }
function acc(PDO $pdo, int $eventId): array { return ev_access($pdo, ev_find($pdo, $eventId)); }

// =====================================================================================================
section('A. Permission rules (includes/event_access.php)');

as_who('church_admin', $adminA);
check(ev_can(acc($pdo, $evA), 'organizers.manage'), 'Church Admin can manage organizers of an event in their parish');
check(!ev_can(acc($pdo, $evB), 'organizers.manage'), 'Church Admin CANNOT manage organizers of another parish\'s event');
[$ok, $msg] = ev_org_assign($pdo, ev_find($pdo, $evWeek), $uOrg, $adminA);
check(!$ok, 'A weekly event without registration cannot take organizers');
[$ok] = ev_org_assign($pdo, ev_find($pdo, $evA), $uUnver, $adminA);
check(!$ok, 'An unverified account cannot be assigned');
[$ok] = ev_org_assign($pdo, ev_find($pdo, $evA), $uOut, $adminA);
check(!$ok, 'Church Admin cannot assign a member of another parish who is not registered for the event');
[$ok] = ev_org_assign($pdo, ev_find($pdo, $evA2), $uOut, $adminA);
check($ok, 'Church Admin CAN assign someone from another parish who registered for the event');
ev_org_revoke($pdo, ev_find($pdo, $evA2), $uOut, $adminA);
[$ok] = ev_org_assign($pdo, ev_find($pdo, $evA), $uOrg, $adminA);
check($ok, 'Church Admin assigns a verified parish member');
[$ok, $msg] = ev_org_assign($pdo, ev_find($pdo, $evA), $uOrg, $adminA);
check(!$ok && str_contains($msg, 'already'), 'Assigning the same person twice is refused');
$found = array_column(ev_org_candidates($pdo, ev_find($pdo, $evA), 'ZZTEST'), 'user_id');
check(in_array($uOther, $found) && in_array($uPart, $found), 'Search lists parish members and registrants');
check(!in_array($uOut, $found) && !in_array($uUnver, $found) && !in_array($uOrg, $found), 'Search hides other parishes, unverified accounts and current organizers');

as_who('super_admin', $super);
check(in_array($uOut, array_column(ev_org_candidates($pdo, ev_find($pdo, $evA), 'ZZTEST'), 'user_id')), 'Super Admin search covers every parish');

as_who('user', $uOrg);
$a = acc($pdo, $evA);
check($a['organizer'] && !$a['admin'], 'Organizer keeps the "user" role and is recognised as organizer of Event A');
check(ev_can($a, 'participants.view') && ev_can($a, 'checkin') && ev_can($a, 'chat.moderate') && ev_can($a, 'chat.post'), 'Organizer may view participants, check in and moderate chat');
check(!ev_can($a, 'participants.edit') && !ev_can($a, 'event.edit') && !ev_can($a, 'organizers.manage'), 'Organizer may NOT edit registrations, edit the event or manage organizers');
$a2 = acc($pdo, $evA2);
check(!ev_can($a2, 'participants.view') && !ev_can($a2, 'checkin') && !ev_can($a2, 'chat.read'), 'Organizer of Event A has no access to Event A2 (same parish)');
check(!ev_can($a, 'no.such.permission'), 'Unknown permissions are refused');

as_who('user', $uPart);
$p = acc($pdo, $evA);
check(ev_can($p, 'chat.read') && ev_can($p, 'chat.post') && !ev_can($p, 'chat.moderate') && !ev_can($p, 'participants.view'), 'Registered participant can chat but not moderate or see the list');

as_who('user', $uOther);
check(!ev_can(acc($pdo, $evA), 'chat.read'), 'A user who is not registered cannot read the event chat');
as_who('church_admin', $adminB);
check(!ev_can(acc($pdo, $evA), 'chat.read') && !ev_can(acc($pdo, $evA), 'participants.view'), 'Another parish\'s admin has no access to the event');

as_who('church_admin', $adminA);
ev_org_revoke($pdo, ev_find($pdo, $evA), $uOrg, $adminA);
as_who('user', $uOrg);
check(!ev_can(acc($pdo, $evA), 'checkin'), 'Revoked organizer loses access at once');
check((int)one($pdo, 'SELECT COUNT(*) FROM event_organizers WHERE event_id = ? AND user_id = ? AND revoked_at IS NOT NULL', [$evA, $uOrg]) === 1, 'Revoking keeps an audit row (revoked_at set)');
as_who('church_admin', $adminA);
[$ok] = ev_org_assign($pdo, ev_find($pdo, $evA), $uOrg, $adminA);
check($ok && ev_is_organizer($pdo, $evA, $uOrg), 'Re-assigning after a revoke re-opens access');
$_SESSION = [];

// =====================================================================================================
section('B. Real pages over HTTP (' . $BASE . ')');

$jars = [];
function http(string $who, string $path, array $post = null, bool $follow = false): array
{
    global $BASE, $jars;
    $jars[$who] ??= tempnam(sys_get_temp_dir(), 'zzt');
    $c = curl_init($BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jars[$who], CURLOPT_COOKIEFILE => $jars[$who], CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_TIMEOUT => 30]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = curl_exec($c);
    if ($raw === false) exit("Could not reach $BASE ($path): " . curl_error($c) . "\nIs Apache running?\n");
    $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    curl_close($c);
    $head = substr($raw, 0, $hs);
    return ['code' => $code, 'body' => substr($raw, $hs), 'location' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : '', 'head' => $head];
}
function csrf_of(string $html): string { return preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $m) ? $m[1] : ''; }
function login(string $who, string $role, string $email, string $formPage): string
{
    $page = http($who, 'login.php');
    $r = http($who, 'login.php', ['csrf' => csrf_of($page['body']), 'role' => $role, 'email' => $email, 'password' => PW]);
    if ($r['code'] !== 302) exit("Login failed for $email\n");
    if ($formPage === '') return 'signed-in';
    // The session's CSRF token changes at login; read it from a page this person is sure to have a form on.
    $t = csrf_of(http($who, $formPage)['body']);
    if ($t === '') exit("No CSRF token found for $email on $formPage\n");
    return $t;
}
function json_of(array $r): array { return json_decode($r['body'], true) ?: []; }

$tA   = login('adminA', 'church_admin', 'zztest.admin.a@example.com', "event-organizers.php?id=$evA");
$tB   = login('adminB', 'church_admin', 'zztest.admin.b@example.com', "event-organizers.php?id=$evB");
$tS   = login('super', 'super_admin', 'zztest.super@example.com', "event-organizers.php?id=$evB");
$tOrg = login('org', 'user', 'zztest.organizer@example.com', "event-chat.php?id=$evA");
$tPrt = login('part', 'user', 'zztest.participant@example.com', "event-chat.php?id=$evA");
login('other', 'user', 'zztest.other@example.com', '');
check($tA && $tB && $tS && $tOrg && $tPrt, 'Signed in as both Church Admins, Super Admin, organizer and participant through login.php');

// --- event-organizers.php ---
$r = http('adminA', "event-organizers.php?id=$evA");
check($r['code'] === 200 && str_contains($r['body'], 'ZZTEST organizer'), 'Church Admin opens Organizers page for own-parish event and sees the organizer');
$r = http('adminA', "event-organizers.php?id=$evB");
check($r['code'] === 302, 'Church Admin is turned away from another parish\'s Organizers page');
$r = http('adminA', "event-organizers.php?id=$evB", ['csrf' => $tA, 'action' => 'assign', 'user_id' => $uOut]);
check((int)one($pdo, 'SELECT COUNT(*) FROM event_organizers WHERE event_id = ?', [$evB]) === 0, 'Hand-made POST to assign on another parish\'s event is refused (nothing saved)');
$r = http('adminA', "event-organizers.php?id=$evA&format=json&q=ZZTEST");
$names = array_column(json_of($r)['results'] ?? [], 'name');
check(in_array('ZZTEST other', $names) && !in_array('ZZTEST outsider', $names), 'Live search JSON shows parish members only');
$r = http('adminA', "event-organizers.php?id=$evA", ['csrf' => $tA, 'action' => 'assign', 'user_id' => $uOut]);
check(!ev_is_organizer($pdo, $evA, $uOut) && str_contains($r['body'], 'cannot be added'), 'Assigning another parish\'s member by hand-made POST is refused');
$r = http('adminA', "event-organizers.php?id=$evA", ['csrf' => 'bad', 'action' => 'assign', 'user_id' => $uOther]);
check(!ev_is_organizer($pdo, $evA, $uOther), 'Assign without a valid CSRF token is refused');
$r = http('org', "event-organizers.php?id=$evA", ['csrf' => $tOrg, 'action' => 'assign', 'user_id' => $uOther]);
check(!ev_is_organizer($pdo, $evA, $uOther) && $r['code'] === 302, 'An organizer cannot assign other organizers');
$r = http('adminB', "event-organizers.php?id=$evA", ['csrf' => $tB, 'action' => 'revoke', 'user_id' => $uOrg]);
check(ev_is_organizer($pdo, $evA, $uOrg), 'Another parish\'s admin cannot revoke this event\'s organizer');
$r = http('adminA', 'events.php?view=manage');
check(str_contains($r['body'], "event-organizers.php?id=$evA"), 'Event Management page shows the Organizers button');

// --- dashboard ---
$r = http('org', 'index.php');
check(str_contains($r['body'], 'My managed events') && str_contains($r['body'], 'ZZTEST Event A'), 'Organizer\'s home dashboard lists "My managed events"');
$r = http('part', 'index.php');
check(!str_contains($r['body'], 'My managed events'), 'A non-organizer does not see the section');

// --- event-participants.php ---
$r = http('org', "event-participants.php?id=$evA");
check($r['code'] === 200 && str_contains($r['body'], 'ZZTEST participant'), 'Organizer can view the participant list');
check(!str_contains($r['body'], 'id="add-panel"') && !str_contains($r['body'], 'value="remove"'), 'Organizer page has no add / remove controls');
$r = http('org', "event-participants.php?id=$evA2");
check($r['code'] === 302, 'Organizer cannot open the list of an event they do not organize');
$r = http('org', "event-participants.php?id=$evA", ['csrf' => $tOrg, 'action' => 'remove', 'rid' => $ridPart]);
check((int)one($pdo, 'SELECT COUNT(*) FROM event_registrations WHERE registration_id = ?', [$ridPart]) === 1, 'Hand-made "remove registrant" POST by an organizer is refused');
$r = http('org', "event-participants.php?id=$evA", ['csrf' => $tOrg, 'action' => 'email', 'subject' => 'x', 'message' => 'y']);
check(str_contains($r['body'], 'Only the parish office'), 'Hand-made "email participants" POST by an organizer is refused');
$r = http('org', "event-participants.php?id=$evA&export=csv");
check(!str_contains($r['head'], 'text/csv'), 'Organizer cannot export the CSV');
$r = http('org', "event-participants.php?id=$evA", ['csrf' => $tOrg, 'action' => 'scan', 'code' => $codeA2]);
check((json_of($r)['ok'] ?? null) === false, 'Scanning a pass of another event is rejected');
$r = http('org', "event-participants.php?id=$evA", ['csrf' => $tOrg, 'action' => 'scan', 'code' => $codePart]);
check((json_of($r)['ok'] ?? false) && one($pdo, 'SELECT checked_in_at FROM event_registrations WHERE registration_id = ?', [$ridPart]), 'Organizer checks a participant in by scanning their QR pass');
$r = http('org', "event-participants.php?id=$evA", ['csrf' => $tOrg, 'action' => 'uncheck', 'rid' => $ridPart]);
check(one($pdo, 'SELECT checked_in_at FROM event_registrations WHERE registration_id = ?', [$ridPart]) === null, 'Organizer can undo a check-in');

// --- event-checkin.php (the address inside the QR code) ---
$r = http('org', 'event-checkin.php', ['csrf' => $tOrg, 'code' => $codePart, 'action' => 'in']);
check(one($pdo, 'SELECT checked_in_at FROM event_registrations WHERE registration_id = ?', [$ridPart]) !== null, 'Organizer checks in from the pass link');
$pdo->prepare('UPDATE event_registrations SET checked_in_at = NULL WHERE pass_code = ?')->execute([$codeA2]);
$r = http('org', 'event-checkin.php', ['csrf' => $tOrg, 'code' => $codeA2, 'action' => 'in']);
check(one($pdo, 'SELECT checked_in_at FROM event_registrations WHERE pass_code = ?', [$codeA2]) === null, 'Organizer cannot check in a pass for an event they do not organize');

// --- event-chat.php ---
$r = http('part', "event-chat.php?id=$evA", ['csrf' => $tPrt, 'ajax' => '1', 'action' => 'post', 'body' => 'Hello <script>alert(1)</script>']);
$d = json_of($r);
$partMsg = (int)(end($d['messages'])['id'] ?? 0);
check(($d['ok'] ?? false) && $partMsg > 0, 'Participant posts in the chat');
check((string)one($pdo, 'SELECT body FROM event_chat_messages WHERE message_id = ?', [$partMsg]) === 'Hello <script>alert(1)</script>', 'Message stored as plain text (the page escapes it when drawing)');
$r = http('adminA', "event-chat.php?id=$evA", ['csrf' => $tA, 'ajax' => '1', 'action' => 'post', 'body' => 'Welcome from the parish office']);
$adminMsg = (int)(end(json_of($r)['messages'])['id'] ?? 0);
check($adminMsg > 0, 'Church Admin posts in the chat');
$r = http('other', "event-chat.php?id=$evA&format=json");
check($r['code'] === 403, 'Non-registered user gets 403 from the chat API');
$r = http('adminB', "event-chat.php?id=$evA&format=json");
check($r['code'] === 403, 'Another parish\'s admin gets 403 from the chat API');
$r = http('part', "event-chat.php?id=$evA", ['csrf' => $tPrt, 'ajax' => '1', 'action' => 'hide', 'message_id' => $adminMsg]);
check($r['code'] === 403 && one($pdo, 'SELECT hidden_at FROM event_chat_messages WHERE message_id = ?', [$adminMsg]) === null, 'Participant cannot hide messages');
$r = http('org', "event-chat.php?id=$evA", ['csrf' => $tOrg, 'ajax' => '1', 'action' => 'hide', 'message_id' => $adminMsg]);
check($r['code'] === 403, 'Organizer cannot hide the parish team\'s message');
$r = http('org', "event-chat.php?id=$evA", ['csrf' => $tOrg, 'ajax' => '1', 'action' => 'hide', 'message_id' => $partMsg]);
check(($r['code'] === 200) && one($pdo, 'SELECT hidden_at FROM event_chat_messages WHERE message_id = ?', [$partMsg]) !== null, 'Organizer hides a participant\'s message');
$ids_seen = array_column(json_of(http('part', "event-chat.php?id=$evA&format=json"))['messages'] ?? [], 'id');
check(!in_array($partMsg, $ids_seen), 'Hidden message no longer reaches participants');
$r = http('org', "event-chat.php?id=$evA", ['csrf' => $tOrg, 'ajax' => '1', 'action' => 'mute', 'user_id' => $uPart]);
check($r['code'] !== 200, 'There is no mute action any more (moderators hide messages instead)');
$r = http('org', "event-chat.php?id=$evA", ['csrf' => $tOrg, 'ajax' => '1', 'action' => 'post', 'body' => 'Organizer here, doors open at 6:30']);
check($r['code'] === 200 && (end(json_of($r)['messages'])['badge'] ?? '') === 'Organizer', 'Organizer posts, shown with an "Organizer" badge');
$r = http('org', "event-chat.php?id=$evA2", ['csrf' => $tOrg, 'ajax' => '1', 'action' => 'post', 'body' => 'hi']);
check($r['code'] === 403, 'Organizer has no chat access on an event they do not organize');

// --- revoke over HTTP ---
$r = http('adminA', "event-organizers.php?id=$evA", ['csrf' => $tA, 'action' => 'revoke', 'user_id' => $uOrg]);
check(!ev_is_organizer($pdo, $evA, $uOrg), 'Church Admin revokes organizer access');
$r = http('org', "event-participants.php?id=$evA");
check($r['code'] === 302, 'Revoked organizer is turned away from the participant list');
$r = http('org', "event-participants.php?id=$evA", ['csrf' => $tOrg, 'action' => 'scan', 'code' => $codePart]);
check($r['code'] === 302 || (json_of($r)['ok'] ?? true) === false, 'Revoked organizer can no longer scan passes');
$r = http('org', "event-chat.php?id=$evA&format=json");
check($r['code'] === 403, 'Revoked organizer (not registered) loses chat access');
$r = http('org', 'index.php');
check(!str_contains($r['body'], 'ZZTEST Event A'), 'Event disappears from the revoked organizer\'s dashboard');
$r = http('super', "event-organizers.php?id=$evB", ['csrf' => $tS, 'action' => 'assign', 'user_id' => $uOut]);
check(ev_is_organizer($pdo, $evB, $uOut), 'Super Admin can assign organizers in any parish');

foreach ($jars as $j) @unlink($j);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
