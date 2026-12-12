<?php
// Tests for the Event Community Chat (event-chat.php + includes/event_access.php).
//
//   php tests/event_chat_test.php                       (XAMPP: Apache and MySQL running)
//   php tests/event_chat_test.php http://localhost/church-management-system/
//
// Part A checks the rules directly (read-only after the event, unread counts, read markers).
// Part B signs in through login.php as each kind of person and calls the real chat endpoint, including
// hand-made requests that must be refused. Temporary "ZZTEST" data is created and removed again at the end.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/event_access.php';

$BASE = rtrim($argv[1] ?? 'http://localhost/church-management-system/', '/') . '/';
const PW = 'ZZtest#Pass2026';

$pass = 0; $fail = 0;
function check(bool $ok, string $what): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32mPASS\033[0m $what\n"; } else { $fail++; echo "  \033[31mFAIL\033[0m $what\n"; }
}
function section(string $t): void { echo "\n== $t ==\n"; }
function one(PDO $pdo, string $sql, array $a = []) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); }

// ---- Fixtures ----------------------------------------------------------------------------------------
[$CH_A, $CH_B] = array_map('intval', $pdo->query('SELECT church_info_id FROM church_info ORDER BY church_info_id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
$pdo->exec("DELETE FROM events WHERE title LIKE 'ZZTEST %'");
$pdo->exec("DELETE FROM user WHERE user_email LIKE 'zztest.%@example.com'");
$pdo->exec("DELETE FROM admin WHERE admin_email LIKE 'zztest.%@example.com'");
$ids = ['admin' => [], 'user' => [], 'event' => []];
register_shutdown_function(function () use ($pdo, &$ids) {
    if ($ids['event']) $pdo->exec('DELETE FROM events WHERE event_id IN (' . implode(',', $ids['event']) . ')');   // cascades to chat and registrations
    if ($ids['user'])  $pdo->exec('DELETE FROM user WHERE user_id IN (' . implode(',', $ids['user']) . ')');
    if ($ids['admin']) $pdo->exec('DELETE FROM admin WHERE admin_id IN (' . implode(',', $ids['admin']) . ')');
    echo "\n(temporary test data removed)\n";
});
$hash = password_hash(PW, PASSWORD_DEFAULT);
$mkAdmin = function (string $k, string $role, ?int $ch) use ($pdo, $hash, &$ids): int {
    $pdo->prepare('INSERT INTO admin (admin_name, admin_email, admin_password, admin_role, church_id) VALUES (?, ?, ?, ?, ?)')->execute(["ZZTEST $k", "zztest.$k@example.com", $hash, $role, $ch]);
    return $ids['admin'][] = (int)$pdo->lastInsertId();
};
$mkUser = function (string $k, int $ch) use ($pdo, $hash, &$ids): int {
    $pdo->prepare('INSERT INTO user (church_id, user_name, user_email, user_password, user_verified) VALUES (?, ?, ?, ?, 1)')->execute([$ch, "ZZTEST $k", "zztest.$k@example.com", $hash]);
    return $ids['user'][] = (int)$pdo->lastInsertId();
};
$mkEvent = function (string $k, int $ch, string $date, ?string $start = '19:00:00', ?string $end = '21:00:00') use ($pdo, &$ids): int {
    $pdo->prepare('INSERT INTO events (church_id, title, category, event_type, event_date, start_time, end_time, registration_required) VALUES (?, ?, \'event\', \'Community\', ?, ?, ?, 1)')
        ->execute([$ch, "ZZTEST $k", $date, $start, $end]);
    return $ids['event'][] = (int)$pdo->lastInsertId();
};
$register = function (int $ev, int $user, string $name) use ($pdo): int {
    $pdo->prepare('INSERT INTO event_registrations (event_id, user_id, name, email) VALUES (?, ?, ?, ?)')->execute([$ev, $user, $name, "zz.$ev.$user@example.com"]);
    return (int)$pdo->lastInsertId();
};
$say = function (int $ev, string $type, int $author, string $body, int $announce = 0) use ($pdo): int {   // a message written straight to the table (setup only)
    // back-dated, so setup messages never trip the real 2-second flood limit (that made the run timing-dependent)
    $pdo->prepare('INSERT INTO event_chat_messages (event_id, author_type, author_id, author_name, body, is_announcement, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW() - INTERVAL 1 HOUR)')
        ->execute([$ev, $type, $author, 'ZZTEST ' . $type, $body, $announce]);
    return (int)$pdo->lastInsertId();
};

$adminA = $mkAdmin('chat.admin.a', 'church_admin', $CH_A);
$adminB = $mkAdmin('chat.admin.b', 'church_admin', $CH_B);
$p1 = $mkUser('chat.p1', $CH_A);
$p2 = $mkUser('chat.p2', $CH_A);
$org = $mkUser('chat.org', $CH_A);
$outsider = $mkUser('chat.out', $CH_A);
$evLive  = $mkEvent('Chat Live', $CH_A, date('Y-m-d', strtotime('+5 days')));
$evOther = $mkEvent('Chat Other', $CH_A, date('Y-m-d', strtotime('+6 days')));
$evPast  = $mkEvent('Chat Past', $CH_A, date('Y-m-d', strtotime('-1 day')));
$evB     = $mkEvent('Chat B', $CH_B, date('Y-m-d', strtotime('+5 days')));
$register($evLive, $p1, 'ZZTEST chat.p1');
$regP2 = $register($evLive, $p2, 'ZZTEST chat.p2');
$register($evOther, $p2, 'ZZTEST chat.p2');
$register($evPast, $p1, 'ZZTEST chat.p1');
$pdo->prepare('INSERT INTO event_organizers (event_id, user_id, assigned_by) VALUES (?, ?, ?)')->execute([$evLive, $org, $adminA]);
$otherMsg = $say($evOther, 'user', $p2, 'Message in the other event');
$bMsg = $say($evB, 'admin', $adminB, 'Message in parish B');

// =====================================================================================================
section('A. Rules: read-only after the event, unread counts');

$base = ['event_date' => date('Y-m-d'), 'start_time' => null, 'end_time' => null, 'is_all_day' => 0, 'repeat_weekly' => 0, 'repeat_until' => null];
check(!ev_chat_closed(['event_date' => date('Y-m-d', strtotime('+1 day')), 'start_time' => '19:00:00', 'end_time' => '21:00:00'] + $base), 'Future event: chat open');
check(ev_chat_closed(['event_date' => date('Y-m-d', strtotime('-1 day'))] + $base), 'Yesterday\'s event: chat read-only');
check(ev_chat_closed(['start_time' => '08:00:00', 'end_time' => '09:00:00'] + $base, strtotime('today 10:00')), 'Read-only as soon as today\'s event has ended (09:00 end, now 10:00)');
check(!ev_chat_closed(['start_time' => '08:00:00', 'end_time' => '09:00:00'] + $base, strtotime('today 08:30')), 'Still open while the event is on');
check(!ev_chat_closed(['repeat_weekly' => 1, 'event_date' => '2020-01-05'] + $base), 'Weekly event with no last date never closes');

$_SESSION = ['role' => 'user', 'user_id' => $p1];
$a = ev_access($pdo, ev_find($pdo, $evPast));
check($a['closed'] && ev_can($a, 'chat.read') && !ev_can($a, 'chat.post'), 'Participant of a past event can read but not post');
$_SESSION = ['role' => 'church_admin', 'user_id' => $adminA];
$a = ev_access($pdo, ev_find($pdo, $evPast));
check(!ev_can($a, 'chat.post') && !ev_can($a, 'chat.announce') && ev_can($a, 'chat.moderate') && ev_can($a, 'chat.pin'), 'Admin cannot post after the event, but can still moderate and pin');
$a = ev_access($pdo, ev_find($pdo, $evLive));
check(ev_can($a, 'chat.announce') && ev_can($a, 'chat.pin'), 'Church Admin can announce and pin on own-parish event');
$_SESSION = ['role' => 'user', 'user_id' => $org];
$a = ev_access($pdo, ev_find($pdo, $evLive));
check(ev_can($a, 'chat.moderate') && !ev_can($a, 'chat.announce') && !ev_can($a, 'chat.pin'), 'Organizer moderates but cannot announce or pin');
$_SESSION = [];

$m1 = $say($evLive, 'admin', $adminA, 'First');
$m2 = $say($evLive, 'user', $p2, 'Second');
$mOwn = $say($evLive, 'user', $p1, 'My own');
$mHidden = $say($evLive, 'user', $p2, 'Hidden one');
$pdo->prepare('UPDATE event_chat_messages SET hidden_at = NOW() WHERE message_id = ?')->execute([$mHidden]);
check((ev_chat_unread($pdo, [$evLive, $evOther], 'user', $p1)[$evLive] ?? 0) === 2, 'Unread counts others\' visible messages only (own and hidden left out)');
ev_chat_mark_read($pdo, $evLive, 'user', $p1, $m1);
check((ev_chat_unread($pdo, [$evLive], 'user', $p1)[$evLive] ?? 0) === 1, 'Read marker moves forward');
ev_chat_mark_read($pdo, $evLive, 'user', $p1, 1);
check(ev_chat_last_read($pdo, $evLive, 'user', $p1) === $m1, 'Read marker never moves backwards');
ev_chat_mark_read($pdo, $evLive, 'user', $p1, 999999999);
$m5 = $say($evLive, 'user', $p2, 'After the big marker');
check((ev_chat_unread($pdo, [$evLive], 'user', $p1)[$evLive] ?? 0) === 1, 'A made-up huge marker is capped, so later messages still count as unread');
check((ev_chat_unread($pdo, [$evLive], 'admin', $adminA)[$evLive] ?? 0) === 3, 'Admin\'s unread count is their own (their message left out, three from participants counted)');

// =====================================================================================================
section('B. Real chat endpoint over HTTP (' . $BASE . ')');

$jars = [];
function http(string $who, string $path, ?array $post = null): array
{
    global $BASE, $jars;
    $jars[$who] ??= tempnam(sys_get_temp_dir(), 'zzc');
    $c = curl_init($BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jars[$who], CURLOPT_COOKIEFILE => $jars[$who], CURLOPT_TIMEOUT => 30]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = curl_exec($c);
    if ($raw === false) exit("Could not reach $BASE: " . curl_error($c) . "\n");
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $out = ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
    curl_close($c);
    return $out;
}
function csrf_of(string $html): string { return preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $m) ? $m[1] : ''; }
function login(string $who, string $role, string $email, string $formPage): string
{
    $r = http($who, 'login.php', ['csrf' => csrf_of(http($who, 'login.php')['body']), 'role' => $role, 'email' => $email, 'password' => PW]);
    if ($r['code'] !== 302) exit("Login failed for $email\n");
    if ($formPage === '') return 'signed-in';
    $t = csrf_of(http($who, $formPage)['body']);
    if ($t === '') exit("No CSRF token for $email on $formPage\n");
    return $t;
}
function js(array $r): array { return json_decode($r['body'], true) ?: []; }
function chat(string $who, int $ev, string $token, array $f): array { return http($who, "event-chat.php?id=$ev", $f + ['csrf' => $token, 'ajax' => '1']); }

$tA  = login('adminA', 'church_admin', 'zztest.chat.admin.a@example.com', "event-organizers.php?id=$evLive");
login('adminB', 'church_admin', 'zztest.chat.admin.b@example.com', '');
$t1  = login('p1', 'user', 'zztest.chat.p1@example.com', "event-chat.php?id=$evLive");
$t2  = login('p2', 'user', 'zztest.chat.p2@example.com', "event-chat.php?id=$evLive");
$tO  = login('org', 'user', 'zztest.chat.org@example.com', "event-chat.php?id=$evLive");
login('out', 'user', 'zztest.chat.out@example.com', '');
$h = http('fresh-visitor', 'login.php');   // a new visitor, so the server sets a session cookie
check(stripos($h['head'], 'HttpOnly') !== false && stripos($h['head'], 'SameSite=Lax') !== false, 'Session cookie is HttpOnly and SameSite=Lax');

// --- who gets in ---
check(http('p1', "event-chat.php?id=$evLive&format=json")['code'] === 200, 'Registered participant can open the chat');
check(http('org', "event-chat.php?id=$evLive&format=json")['code'] === 200, 'Organizer (not registered) can open the chat');
check(http('out', "event-chat.php?id=$evLive&format=json")['code'] === 403, 'Same-parish user who is not registered: 403');
check(http('adminB', "event-chat.php?id=$evLive&format=json")['code'] === 403, 'Another parish\'s admin: 403');
$anon = http('anon', "event-chat.php?id=$evLive&format=json");
check(!isset(js($anon)['messages']), 'Signed-out visitor gets no messages');
check(http('p1', "event-chat.php?id=$evOther&format=json")['code'] === 403, 'Participant cannot read another event\'s chat by changing the id');
check(chat('p1', $evOther, $t1, ['action' => 'post', 'body' => 'sneaky'])['code'] === 403, 'Participant cannot post into another event\'s chat');
check(chat('adminA', $evB, $tA, ['action' => 'post', 'body' => 'cross-parish'])['code'] === 403, 'Church Admin cannot post into another parish\'s event chat');

// --- messages, escaping, polling ---
$r = chat('p1', $evLive, $t1, ['action' => 'post', 'body' => '<script>alert("x")</script> hello']);
$d = js($r);
$last = end($d['messages']);
check($r['code'] === 200 && $last['body'] === '<script>alert("x")</script> hello' && $last['name'] === 'ZZTEST chat.p1' && $last['time'] !== '', 'Post returns the message with sender name and time (body kept as plain text)');
$page = http('p2', "event-chat.php?id=$evLive")['body'];
check(!str_contains($page, '<script>alert("x")</script>') && str_contains($page, '<script>'), 'Page never puts a message into the HTML unescaped');
check(chat('p1', $evLive, $t1, ['action' => 'post', 'body' => 'again right away'])['code'] === 429, 'Flood control: second message within 2 seconds is refused');
check(chat('p1', $evLive, $t1, ['action' => 'post', 'body' => '   '])['code'] === 400, 'Empty message is refused');
check(chat('p1', $evLive, $t1, ['action' => 'post', 'body' => str_repeat('a', 1001)])['code'] === 400, 'Message over 1000 characters is refused');
$before = (int)one($pdo, 'SELECT COUNT(*) FROM event_chat_messages WHERE event_id = ?', [$evLive]);
sleep(2);   // past the flood limit, so only the missing token can stop these
$r1 = http('p1', "event-chat.php?id=$evLive", ['action' => 'post', 'body' => 'no token', 'ajax' => '1']);
$r2 = http('p1', "event-chat.php?id=$evLive", ['action' => 'post', 'body' => 'wrong token', 'ajax' => '1', 'csrf' => str_repeat('a', 64)]);
check($r1['code'] === 403 && $r2['code'] === 403 && (int)one($pdo, 'SELECT COUNT(*) FROM event_chat_messages WHERE event_id = ?', [$evLive]) === $before, 'POST with a missing or wrong CSRF token is refused (403, nothing saved)');
$sig = js(http('p2', "event-chat.php?id=$evLive&format=json"))['sig'] ?? '';
check(!empty(js(http('p2', "event-chat.php?id=$evLive&format=json&sig=$sig"))['unchanged']), 'Poll with an up-to-date signature gets a tiny "unchanged" reply');
$say($evLive, 'user', $p1, 'Something new');
check(empty(js(http('p2', "event-chat.php?id=$evLive&format=json&sig=$sig"))['unchanged']), 'Poll after a new message gets the new conversation');

// --- announcements ---
check(chat('p2', $evLive, $t2, ['action' => 'post', 'body' => 'I am official', 'announce' => '1'])['code'] === 403, 'Participant cannot post an official announcement');
check(chat('org', $evLive, $tO, ['action' => 'post', 'body' => 'Organizer official', 'announce' => '1'])['code'] === 403, 'Organizer cannot post an official announcement');
$r = chat('adminA', $evLive, $tA, ['action' => 'post', 'body' => 'Parking is at the school field', 'announce' => '1']);
$ann = end(js($r)['messages']);
check($ann['announcement'] === true && $ann['badge'] === 'Parish team', 'Church Admin posts an official announcement');

// --- unread counts on the pages ---
check((ev_chat_unread($pdo, [$evLive], 'user', $p2)[$evLive] ?? 0) > 0, 'Participant has unread messages after the announcement');
check(str_contains(http('p2', 'my-events.php')['body'], 'class="chat-unread"'), 'My registrations shows an unread badge');
check(str_contains(http('p2', "event.php?id=$evLive")['body'], 'class="chat-unread"'), 'Event page shows an unread badge on the chat button');
check(str_contains(http('p2', 'index.php')['body'], 'unread message'), 'Home dashboard shows the unread event-chat row');
$rr = chat('p2', $evLive, $t2, ['action' => 'read', 'last_id' => $ann['id']]);
check(!str_contains(http('p2', "event.php?id=$evLive")['body'], 'class="chat-unread"'), 'Read receipt clears the unread count (remembered by the browser)');
check((bool)preg_match('/^Set-Cookie: ev_chat_read=[^
]*HttpOnly/mi', $rr['head']), 'The read marker is kept in an HttpOnly cookie, not in the database');
check(chat('p1', $evOther, $t1, ['action' => 'read', 'last_id' => 999])['code'] === 403, 'Cannot set a read marker on another event\'s chat');

// --- pinning ---
check(chat('p2', $evLive, $t2, ['action' => 'pin', 'message_id' => $m2])['code'] === 403, 'Participant cannot pin');
check(chat('org', $evLive, $tO, ['action' => 'pin', 'message_id' => $m2])['code'] === 403, 'Organizer cannot pin');
check(chat('adminA', $evLive, $tA, ['action' => 'pin', 'message_id' => $otherMsg])['code'] === 404, 'Admin cannot pin a message of another event through this event (404)');
check(chat('adminA', $evLive, $tA, ['action' => 'pin', 'message_id' => $bMsg])['code'] === 404, 'Admin cannot reach another parish\'s message (404)');
$r = chat('adminA', $evLive, $tA, ['action' => 'pin', 'message_id' => $ann['id']]);
check($r['code'] === 200, 'Church Admin pins the announcement');
check(in_array($ann['id'], array_column(js(http('p1', "event-chat.php?id=$evLive&format=json"))['pinned'] ?? [], 'id')), 'Participants see it on the pinned bar');
foreach ([$m1, $m2, $mOwn, $m5] as $mid) chat('adminA', $evLive, $tA, ['action' => 'pin', 'message_id' => $mid]);
$extra = $say($evLive, 'user', $p2, 'One too many to pin');
$r = chat('adminA', $evLive, $tA, ['action' => 'pin', 'message_id' => $extra]);
check($r['code'] === 400 && str_contains(js($r)['msg'] ?? '', 'Up to 5'), 'At most 5 pinned messages');
check(chat('adminA', $evLive, $tA, ['action' => 'pin', 'message_id' => $mHidden])['code'] === 400, 'A hidden message cannot be pinned');
chat('adminA', $evLive, $tA, ['action' => 'hide', 'message_id' => $m2]);
$pins = array_column(js(http('p1', "event-chat.php?id=$evLive&format=json"))['pinned'] ?? [], 'id');
check(!in_array($m2, $pins) && one($pdo, 'SELECT pinned_at FROM event_chat_messages WHERE message_id = ?', [$m2]) === null, 'Hiding a pinned message also unpins it');
check(chat('org', $evLive, $tO, ['action' => 'hide', 'message_id' => $ann['id']])['code'] === 403, 'Organizer cannot hide the parish team\'s announcement');
chat('adminA', $evLive, $tA, ['action' => 'unpin', 'message_id' => $ann['id']]);
check(one($pdo, 'SELECT pinned_at FROM event_chat_messages WHERE message_id = ?', [$ann['id']]) === null, 'Church Admin unpins');

// --- read-only after the event ---
$r = http('p1', "event-chat.php?id=$evPast");
check($r['code'] === 200 && str_contains($r['body'], 'The chat is now read-only') && !preg_match('/id="chat-closed"[^>]*hidden/', $r['body']), 'Past event: chat opens with the read-only notice');
$tP = csrf_of($r['body']);
check(chat('p1', $evPast, $tP ?: $t1, ['action' => 'post', 'body' => 'too late'])['code'] === 403, 'Participant cannot post after the event');
check(chat('adminA', $evPast, $tA, ['action' => 'post', 'body' => 'late notice', 'announce' => '1'])['code'] === 403, 'Admin cannot post after the event either');
$pastMsg = $say($evPast, 'user', $p1, 'Written during the event');
check(chat('adminA', $evPast, $tA, ['action' => 'hide', 'message_id' => $pastMsg])['code'] === 200, 'Admin can still hide messages after the event (clean-up)');
check(js(http('p1', "event-chat.php?id=$evPast&format=json"))['me']['can_post'] === false, 'JSON tells the page the chat is closed (no compose box)');

// --- access removed straight away ---
$pdo->prepare('DELETE FROM event_registrations WHERE registration_id = ?')->execute([$regP2]);
check(http('p2', "event-chat.php?id=$evLive&format=json")['code'] === 403, 'Removing a registration removes chat access on the next request');

foreach ($jars as $j) @unlink($j);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
