<?php
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/church_helpers.php';
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/report_tools.php';
require_once __DIR__ . '/includes/mailer.php';
require __DIR__ . '/includes/event_access.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$ev = ev_find($pdo, $id);

// Who may open this page: the event's parish admins (Super Admin: any church; Church Admin: own church only)
// and this event's organizers. Organizers may only view and check people in; everything else is admin-only.
$acc = $ev ? ev_access($pdo, $ev) : null;
if (!$ev || !ev_can($acc, 'participants.view')) {
    header('Location: events.php');
    exit;
}
$isAdmin = ev_can($acc, 'participants.edit');
$canCheck = ev_can($acc, 'checkin');
$backUrl = $isAdmin ? 'events.php?church=' . (int)$ev['church_id'] . '&view=manage' : 'index.php#uo-managed';
$flash = $_SESSION['event_flash'] ?? null;
unset($_SESSION['event_flash']);
$error = '';
$addErrors = [];
$updErrors = [];
$add = ['name' => '', 'people' => 1, 'email' => '', 'phone' => ''];
$mailForm = null;   // subject + message of "Email All Participants" after a failed send
$mailError = '';
$mailRid = 0;       // registrant being emailed on their own; 0 = everyone
$editing = 0;   // registrant whose editor is open after a failed save

/** People already registered, optionally without one registration (when editing it). */
function places_used(PDO $pdo, int $eventId, int $exceptRid = 0): int
{
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(people), 0) FROM event_registrations WHERE event_id = ? AND registration_id <> ?');
    $stmt->execute([$eventId, $exceptRid]);
    return (int)$stmt->fetchColumn();
}

/** Checks one registrant's fields; returns [clean values, errors]. */
function check_registrant(PDO $pdo, array $ev, array $in, int $exceptRid = 0): array
{
    $v = ['name' => trim((string)($in['name'] ?? '')), 'people' => (int)($in['people'] ?? 1), 'email' => trim((string)($in['email'] ?? '')), 'phone' => trim((string)($in['phone'] ?? ''))];
    $err = [];
    if ($v['name'] === '' || mb_strlen($v['name']) > 100) $err['name'] = 'Enter a name.';
    if ($v['people'] < 1 || $v['people'] > 20) $err['people'] = 'Between 1 and 20 people.';
    if ($v['email'] !== '' && (!filter_var($v['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($v['email']) > 100)) $err['email'] = 'Enter a valid email.';
    if ($v['phone'] !== '' && !preg_match('/^\+?[0-9][0-9\s\-()]{6,25}$/', $v['phone'])) $err['phone'] = 'Enter a valid phone number.';
    if (!$err && $v['email'] !== '') {
        $dup = $pdo->prepare('SELECT 1 FROM event_registrations WHERE event_id = ? AND email = ? AND registration_id <> ?');
        $dup->execute([$ev['event_id'], $v['email'], $exceptRid]);
        if ($dup->fetchColumn()) $err['email'] = 'This email is already registered.';
    }
    if (!$err && $ev['capacity'] !== null) {
        $left = (int)$ev['capacity'] - places_used($pdo, (int)$ev['event_id'], $exceptRid);
        if ($v['people'] > $left) $err['people'] = $left > 0 ? "Only $left " . ($left === 1 ? 'place is' : 'places are') . ' left.' : 'The event is full.';
    }
    return [$v, $err];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'scan') {
        // The camera scanner on this page: check in one pass by its code (answered as JSON, the page stays open).
        header('Content-Type: application/json');
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) { echo json_encode(['ok' => false, 'msg' => 'Your session expired. Please reload the page.']); exit; }
        if (!$canCheck) { echo json_encode(['ok' => false, 'msg' => 'You can no longer check people in for this event.']); exit; }
        // The QR holds the check-in address (whatever site address it was made on) or just the code typed by hand.
        $raw = strtoupper(trim((string)($_POST['code'] ?? '')));
        $code = preg_match('/CODE=([A-Z0-9]{12})/', $raw, $m) ? $m[1] : preg_replace('/[\s-]/', '', $raw);
        $r = null;
        if (ev_pass_valid($code)) {
            $q = $pdo->prepare('SELECT r.*, e.title FROM event_registrations r JOIN events e ON e.event_id = r.event_id WHERE r.pass_code = ?');
            $q->execute([$code]);
            $r = $q->fetch();
        }
        if (!$r) { echo json_encode(['ok' => false, 'msg' => 'This is not a valid admission pass.']); exit; }
        if ((int)$r['event_id'] !== $id) { echo json_encode(['ok' => false, 'msg' => 'This pass is for another event: ' . $r['title'] . '.']); exit; }
        $already = (bool)$r['checked_in_at'];
        if (!$already) $pdo->prepare('UPDATE event_registrations SET checked_in_at = NOW() WHERE registration_id = ? AND checked_in_at IS NULL')->execute([(int)$r['registration_id']]);
        $d = ev_reg_details($r['details']);
        echo json_encode([
            'ok' => true, 'already' => $already, 'rid' => (int)$r['registration_id'], 'name' => $r['name'],
            'people' => people_label((int)$r['people']), 'with' => implode(', ', $d['participants']), 'access' => $d['access'],
            'time' => date('g:i A', $already ? strtotime($r['checked_in_at']) : time()),
        ]);
        exit;
    }
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif (($action === 'checkin' || $action === 'uncheck') && !$canCheck) {
        $error = 'You do not have permission to check people in for this event.';
    } elseif (in_array($action, ['remove', 'add', 'update', 'email'], true) && !$isAdmin) {
        // Organizers: the server refuses these even when the form is made by hand.
        $error = 'Only the parish office can change registrations or email participants.';
    } elseif ($action === 'checkin' || $action === 'uncheck') {
        // Check in (or undo) one registration of THIS event from its row.
        $rid = (int)($_POST['rid'] ?? 0);
        $pdo->prepare($action === 'checkin'
            ? 'UPDATE event_registrations SET checked_in_at = NOW() WHERE registration_id = ? AND event_id = ? AND checked_in_at IS NULL'
            : 'UPDATE event_registrations SET checked_in_at = NULL WHERE registration_id = ? AND event_id = ?')->execute([$rid, $id]);
        header('Location: event-participants.php?id=' . $id . '#r' . $rid);
        exit;
    } elseif ($action === 'remove') {
        // Only ever removes a registration that belongs to THIS event.
        $pdo->prepare('DELETE FROM event_registrations WHERE registration_id = ? AND event_id = ?')->execute([(int)($_POST['rid'] ?? 0), $id]);
        $_SESSION['event_flash'] = 'Registrant removed.';
        header('Location: event-participants.php?id=' . $id);
        exit;
    } elseif ($action === 'add') {
        [$add, $addErrors] = check_registrant($pdo, $ev, $_POST);
        if (!$addErrors) {
            $pdo->prepare('INSERT INTO event_registrations (event_id, user_id, name, email, phone, people) VALUES (?, NULL, ?, ?, ?, ?)')
                ->execute([$id, $add['name'], $add['email'] ?: null, $add['phone'] ?: null, $add['people']]);
            $_SESSION['event_flash'] = $add['name'] . ' was added.';
            header('Location: event-participants.php?id=' . $id);
            exit;
        }
    } elseif ($action === 'update') {
        $rid = (int)($_POST['rid'] ?? 0);
        $own = $pdo->prepare('SELECT 1 FROM event_registrations WHERE registration_id = ? AND event_id = ?');
        $own->execute([$rid, $id]);
        if (!$own->fetchColumn()) {
            $error = 'That registrant no longer exists.';
        } else {
            [$v, $errs] = check_registrant($pdo, $ev, $_POST, $rid);
            if (!$errs) {
                $pdo->prepare('UPDATE event_registrations SET name = ?, email = ?, phone = ?, people = ? WHERE registration_id = ? AND event_id = ?')
                    ->execute([$v['name'], $v['email'] ?: null, $v['phone'] ?: null, $v['people'], $rid, $id]);
                $_SESSION['event_flash'] = 'Registrant updated.';
                header('Location: event-participants.php?id=' . $id);
                exit;
            }
            $updErrors[$rid] = ['errors' => $errs, 'values' => $v];
            $editing = $rid;
        }
    } elseif ($action === 'email') {
        // Sent by the site itself, one email per participant, so nobody sees the other addresses.
        // With a rid it goes to that one registrant only (the "Email" button on their row).
        $mailRid = (int)($_POST['rid'] ?? 0);
        $mailForm = [
            'subject' => mb_substr(trim((string)($_POST['subject'] ?? '')), 0, 150),
            'message' => mb_substr(trim(str_replace("\r\n", "\n", (string)($_POST['message'] ?? ''))), 0, 3000),
        ];
        if ($mailForm['subject'] === '' || $mailForm['message'] === '') {
            $mailError = 'Please write a subject and a message.';
        } else {
            $one = null;
            if ($mailRid) {
                $stmt = $pdo->prepare('SELECT name, email FROM event_registrations WHERE registration_id = ? AND event_id = ?');
                $stmt->execute([$mailRid, $id]);
                $one = $stmt->fetch() ?: ['name' => '', 'email' => null];
                $found = [(string)$one['email']];
            } else {
                $stmt = $pdo->prepare('SELECT DISTINCT email FROM event_registrations WHERE event_id = ? AND email IS NOT NULL');
                $stmt->execute([$id]);
                $found = $stmt->fetchAll(PDO::FETCH_COLUMN);
            }
            $to = array_values(array_unique(array_filter(array_map('trim', $found), fn($m) => filter_var($m, FILTER_VALIDATE_EMAIL))));
            $sent = 0;
            foreach ($to as $i => $address) {
                if (send_plain_email($address, $mailForm['subject'], $mailForm['message'] . "\n", $ev)) $sent++;
                elseif ($i === 0) break;   // the very first one failed: the mail account is not working, do not try the rest
            }
            if (!$to) $mailError = $one ? 'This registrant has no email address.' : 'Nobody has given an email address yet.';
            elseif ($sent === 0) $mailError = 'The message could not be sent just now. Please try again in a moment.';
            else {
                $_SESSION['event_flash'] = $one ? 'Your message was emailed to ' . $one['name'] . '.'
                    : 'Your message was emailed to ' . $sent . ($sent === 1 ? ' participant.' : ' participants.')
                    . ($sent < count($to) ? ' ' . (count($to) - $sent) . ' could not be reached.' : '');
                header('Location: event-participants.php?id=' . $id);
                exit;
            }
        }
    }
}

$stmt = $pdo->prepare('SELECT * FROM event_registrations WHERE event_id = ? ORDER BY created_at, registration_id');
$stmt->execute([$id]);
$people = $stmt->fetchAll();
$participants = array_sum(array_column($people, 'people'));
$withEmail = count(array_filter($people, fn($p) => $p['email']));
$arrived = array_sum(array_map(fn($p) => $p['checked_in_at'] ? (int)$p['people'] : 0, $people));   // people checked in at the door
$parishNames = $pdo->query('SELECT church_info_id, church_name FROM church_info')->fetchAll(PDO::FETCH_KEY_PAIR);

// "Email All Participants" opens a compose form on this page, already filled in; the site sends the message.
$allEmails = array_values(array_unique(array_filter(array_map(
    fn($p) => filter_var(trim((string)$p['email']), FILTER_VALIDATE_EMAIL) ?: null, $people))));
$date = $ev['repeat_weekly'] ? (event_next_date($ev, date('Y-m-d')) ?? $ev['event_date']) : $ev['event_date'];
// The "Email" button on a row opens the same form for that one registrant ({name} becomes their name).
$mailDefault = [
    'subject' => 'Update: ' . $ev['title'] . ' - ' . date('l, j F Y', strtotime($date)),
    'message' => "Dear {name},\n\nWe have an update regarding the event.\n[Write your message here]\n\nThank you for registering. We look forward to seeing you.\n\n" . $ev['church_name'],
];
$mailOthers = count($allEmails) - 2;
$mailAllTo = implode(', ', array_slice($allEmails, 0, 2)) . ($mailOthers > 0 ? ', and ' . $mailOthers . ' other' . ($mailOthers === 1 ? '' : 's') : '');
// After a failed send the form comes back as it was, for the same recipient.
$mailOne = null;
foreach ($people as $p) {
    if ($mailRid && (int)$p['registration_id'] === $mailRid) $mailOne = $p;
}
if (!$mailOne) $mailRid = 0;
$mailForm = $mailForm ?? ['subject' => $mailDefault['subject'], 'message' => str_replace('{name}', 'Participants', $mailDefault['message'])];
$left = $ev['capacity'] !== null ? max(0, (int)$ev['capacity'] - $participants) : null;

// ---- Generate Report: everyone registered for this event, as a CSV ----
if (($_GET['export'] ?? '') === 'csv' && $isAdmin) {
    send_report('registrants-' . $ev['title'],
        ['Event', 'Date', 'Church', 'Name', 'Email', 'Phone', 'People', 'Registered'],
        array_map(fn($p) => [$ev['title'], $date, $ev['church_name'], $p['name'], $p['email'], $p['phone'], $p['people'], date('Y-m-d H:i', strtotime($p['created_at']))], $people));
}

$pageTitle = 'Registrants';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="rg-page">
    <?php back_button($backUrl, $isAdmin ? 'Back to events' : 'My managed events'); ?>
    <header class="rg-head rgx-head">
        <div class="ev-badge lg rgx-date" aria-label="<?= e(date('j F Y', strtotime($date))) ?>"><span><?= e(strtoupper(date('M', strtotime($date)))) ?></span><b><?= (int)date('j', strtotime($date)) ?></b><small><?= e(date('D', strtotime($date))) ?></small></div>
        <div class="rgx-title">
            <span class="rgx-kicker">Registrants</span>
            <h1><?= e($ev['title']) ?></h1>
            <p class="rgx-facts">
                <span><?= ev_icon('clock', 14) ?> <?= e(event_time_text($ev)) ?></span>
                <?php if ($ev['location']): ?><span><?= ev_icon('pin', 14) ?> <?= e($ev['location']) ?></span><?php endif; ?>
                <span><?= ev_icon('church', 14) ?> <?= e($ev['church_name']) ?></span>
                <?= countdown_badge($ev, $date) ?>
            </p>
        </div>
        <nav class="rgx-links no-print" aria-label="Event links">
            <a href="event.php?id=<?= $id ?>"><?= ev_icon('calendar', 14) ?> Event page</a>
            <a href="event-chat.php?id=<?= $id ?>"><?= ev_icon('mail', 14) ?> Community chat</a>
            <?php if (ev_can($acc, 'organizers.manage')): ?><a href="event-organizers.php?id=<?= $id ?>"><?= ev_icon('user', 14) ?> Organizers</a><?php endif; ?>
        </nav>
    </header>
    <?php if (!$isAdmin): ?>
        <div class="org-note" role="note"><?= ev_icon('user', 15) ?> <span>You are an <b>organizer</b> of this event: you can see who is coming and check people in. Changes to registrations go through the parish office.</span></div>
    <?php endif; ?>

    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php print_heading('Registrants: ' . $ev['title'], $ev['church_name'], ['Registrants' => (string)count($people), 'Participants' => (string)$participants]); ?>

    <?php $arrivedPct = $participants ? min(100, round($arrived / $participants * 100)) : 0; $regsIn = count(array_filter($people, fn($p) => $p['checked_in_at'])); ?>
    <section class="rgx-summary" aria-label="Attendance">
        <div class="rgx-attend">
            <div class="rgx-attend-top">
                <small>Arrived</small>
                <b><span id="rgx-arrived"><?= $arrived ?></span> <i>of <?= $participants ?> <?= $participants === 1 ? 'person' : 'people' ?></i></b>
                <em><?= $arrivedPct ?>%</em>
            </div>
            <i class="rgx-bar" aria-hidden="true"><i style="width: <?= $arrivedPct ?>%"></i></i>
            <span class="rgx-attend-sub"><?= $regsIn ?> of <?= count($people) ?> <?= count($people) === 1 ? 'registration' : 'registrations' ?> checked in</span>
        </div>
        <div class="rgx-stat"><small>Registrants</small><b><?= count($people) ?></b><span>sign-ups</span></div>
        <div class="rgx-stat"><small>People coming</small><b><?= $participants ?><?= $ev['capacity'] !== null ? '<i> / ' . (int)$ev['capacity'] . '</i>' : '' ?></b>
            <span><?= $ev['capacity'] !== null ? ($left ? $left . ' ' . ($left === 1 ? 'place' : 'places') . ' left' : 'Full') : 'No limit' ?></span></div>
        <div class="rgx-stat"><small>With email</small><b><?= $withEmail ?></b><span>can be emailed</span></div>
    </section>

    <div class="rg-toolbar">
        <?php if ($people && $canCheck): ?><button type="button" class="btn-scan" id="scan-open" aria-controls="scan-dialog"><?= ev_icon('scan', 16) ?> Scan passes</button><?php endif; ?>
        <?php if ($isAdmin): ?>
        <button type="button" class="btn-add" id="add-toggle" aria-expanded="<?= $addErrors ? 'true' : 'false' ?>" aria-controls="add-panel"><?= ev_icon('plus', 16) ?> Add Registrant</button>
        <?php if ($allEmails): ?>
            <button type="button" class="btn-email-all" id="mail-toggle" aria-expanded="<?= $mailError ? 'true' : 'false' ?>" aria-controls="mail-panel"><?= ev_icon('mail', 16) ?> Email All Participants</button>
            <button type="button" class="btn-copy-emails" data-emails="<?= e(implode(', ', $allEmails)) ?>" title="Copy the addresses to paste into any email"><?= ev_icon('copy', 15) ?> <span>Copy email addresses</span></button>
        <?php else: ?>
            <span class="btn-email-all is-off" title="Nobody has given an email address yet"><?= ev_icon('mail', 16) ?> Email All Participants</span>
        <?php endif; ?>
        <span class="sr-spacer"></span>
        <?php report_tools('event-participants.php?id=' . $id . '&export=csv', 'Print the registrant list'); ?>
        <?php endif; ?>
    </div>

    <?php if ($isAdmin): ?>
    <form method="post" action="event-participants.php?id=<?= $id ?>" class="rg-add" id="add-panel" <?= $addErrors ? '' : 'hidden' ?> novalidate>
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="add">
        <h2>Add Registrant</h2>
        <div class="rg-fields">
            <div class="<?= isset($addErrors['name']) ? 'pfield has-error' : 'pfield' ?>"><label for="a-name">Name</label><input type="text" id="a-name" name="name" maxlength="100" value="<?= e($add['name']) ?>" required><?php if (isset($addErrors['name'])): ?><span class="row-error"><?= e($addErrors['name']) ?></span><?php endif; ?></div>
            <div class="<?= isset($addErrors['people']) ? 'pfield has-error' : 'pfield' ?> rg-num"><label for="a-people">People</label><input type="number" id="a-people" name="people" min="1" max="20" value="<?= (int)$add['people'] ?>" required><?php if (isset($addErrors['people'])): ?><span class="row-error"><?= e($addErrors['people']) ?></span><?php endif; ?></div>
            <div class="<?= isset($addErrors['email']) ? 'pfield has-error' : 'pfield' ?>"><label for="a-email">Email <span class="opt">(optional)</span></label><input type="email" id="a-email" name="email" maxlength="100" value="<?= e($add['email']) ?>"><?php if (isset($addErrors['email'])): ?><span class="row-error"><?= e($addErrors['email']) ?></span><?php endif; ?></div>
            <div class="<?= isset($addErrors['phone']) ? 'pfield has-error' : 'pfield' ?>"><label for="a-phone">Phone <span class="opt">(optional)</span></label><input type="tel" id="a-phone" name="phone" maxlength="30" value="<?= e($add['phone']) ?>"><?php if (isset($addErrors['phone'])): ?><span class="row-error"><?= e($addErrors['phone']) ?></span><?php endif; ?></div>
        </div>
        <div class="rg-add-actions"><button type="button" class="btn-cancel" id="add-cancel">Cancel</button><button type="submit" class="btn-save">Add</button></div>
    </form>
    <?php endif; ?>

    <?php if ($allEmails && $isAdmin): ?>
    <form method="post" action="event-participants.php?id=<?= $id ?>#mail-panel" class="rg-add rg-mail" id="mail-panel" <?= $mailError ? '' : 'hidden' ?>>
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="email">
        <input type="hidden" name="rid" id="mail-rid" value="<?= $mailRid ?>">
        <h2 id="mail-title"><?= $mailOne ? 'Email ' . e($mailOne['name']) : 'Email All Participants' ?></h2>
        <p class="rg-mail-to">To: <span id="mail-to" data-all="<?= e($mailAllTo) ?>"><?= e($mailOne ? $mailOne['email'] : $mailAllTo) ?></span></p>
        <?php if ($mailError): ?><div class="alert info-alert" role="alert"><?= e($mailError) ?></div><?php endif; ?>
        <div class="pfield"><label for="m-subject">Subject</label><input type="text" id="m-subject" name="subject" maxlength="150" value="<?= e($mailForm['subject']) ?>" required></div>
        <div class="pfield"><label for="m-message">Message</label><textarea id="m-message" name="message" rows="8" maxlength="3000" required><?= e($mailForm['message']) ?></textarea></div>
        <p class="rg-mail-note" id="mail-note" data-all="Each participant gets their own email from <?= e($ev['church_name']) ?>; they cannot see each other's addresses." data-one="Only this person receives the email, sent from <?= e($ev['church_name']) ?>."></p>
        <div class="rg-add-actions"><button type="button" class="btn-cancel" id="mail-cancel">Cancel</button><button type="submit" class="btn-save" id="mail-send">Send</button></div>
    </form>
    <?php endif; ?>

    <?php if ($people): ?>
    <!-- At the door: show everyone / still to arrive / arrived, and find a name as you type -->
    <div class="rgx-filter no-print">
        <div class="rgx-seg" role="group" aria-label="Show">
            <button type="button" class="is-on" data-show="all">All <span><?= count($people) ?></span></button>
            <button type="button" data-show="out">Not arrived <span id="rgx-n-out"><?= count($people) - $regsIn ?></span></button>
            <button type="button" data-show="in">Checked in <span id="rgx-n-in"><?= $regsIn ?></span></button>
        </div>
        <label class="rgx-find"><?= ev_icon('search', 15) ?><input type="search" id="rgx-find" placeholder="Find a name, email or phone&hellip;" aria-label="Find a registrant" autocomplete="off"></label>
    </div>
    <p class="rgx-none" id="rgx-none" hidden>Nobody matches.</p>
    <?php endif; ?>

    <div class="rg-list">
        <?php foreach ($people as $p): $rid = (int)$p['registration_id'];
            $open = $editing === $rid; $u = $updErrors[$rid] ?? null; $val = $u['values'] ?? $p; $er = $u['errors'] ?? []; ?>
            <article class="rg-row rgx-row<?= $p['checked_in_at'] ? ' is-in' : '' ?>" id="r<?= $rid ?>" data-in="<?= $p['checked_in_at'] ? 1 : 0 ?>" data-find="<?= e(mb_strtolower($p['name'] . ' ' . $p['email'] . ' ' . preg_replace('/\D/', '', (string)$p['phone']) . ' ' . implode(' ', ev_reg_details($p['details'] ?? null)['participants']))) ?>">
                <span class="rg-avatar <?= avatar_class($p['name']) ?>" aria-hidden="true"><?= e(person_initials($p['name'])) ?></span>
                <div class="rg-info">
                    <h3><?= e($p['name']) ?> <span class="people-badge pb-<?= min(3, max(1, (int)$p['people'])) ?>"><?= e(people_label((int)$p['people'])) ?></span></h3>
                    <p><?= $p['email'] ? e($p['email']) : '<span class="muted">No email</span>' ?><?= $p['phone'] ? ' &middot; ' . e($p['phone']) : '' ?><span class="rgx-when"> &middot; Registered <?= e(date('j M', strtotime($p['created_at']))) ?></span></p>
                    <?php $pd = ev_reg_details($p['details'] ?? null); $bits = [];
                        if ($pd['participants']) $bits[] = '<b>With</b> ' . e(implode(', ', $pd['participants']));
                        if ($pd['parish_id'] && isset($parishNames[$pd['parish_id']])) $bits[] = '<b>Parish</b> ' . e($parishNames[$pd['parish_id']]);
                        if ($pd['first_time'] === 'yes') $bits[] = '<b>First time</b>';
                        if ($pd['access'] !== '') $bits[] = '<b class="rg-need">Needs</b> ' . e($pd['access']);
                        if ($pd['questions'] !== '') $bits[] = '<b>Question</b> ' . e($pd['questions']);
                        if ($bits): ?><ul class="rg-more"><?php foreach ($bits as $b): ?><li><?= $b ?></li><?php endforeach; ?></ul><?php endif; ?>
                </div>
                <div class="rg-actions">
                    <?php if ($canCheck): ?>
                    <form method="post" action="event-participants.php?id=<?= $id ?>" class="rg-check">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="rid" value="<?= $rid ?>">
                        <?php if ($p['checked_in_at']): ?>
                            <button type="submit" name="action" value="uncheck" class="btn-checkin is-in" data-confirm="Undo the check-in of <?= e($p['name']) ?>?" title="Checked in at <?= e(date('j M, g:i A', strtotime($p['checked_in_at']))) ?> &middot; click to undo"><?= ev_icon('check', 14) ?> Checked in <small>&middot; <?= e(date('g:i A', strtotime($p['checked_in_at']))) ?></small></button>
                        <?php else: ?>
                            <button type="submit" name="action" value="checkin" class="btn-checkin" title="Mark <?= e($p['name']) ?> as arrived"><?= ev_icon('scan', 14) ?> Check in</button>
                        <?php endif; ?>
                    </form>
                    <?php endif; ?>
                    <?php if ($isAdmin): ?>
                    <?php if ($p['email']): ?><button type="button" class="btn-mail" data-rid="<?= $rid ?>" data-name="<?= e($p['name']) ?>" data-email="<?= e($p['email']) ?>" aria-controls="mail-panel" title="Email <?= e($p['name']) ?> only"><?= ev_icon('mail', 14) ?> Email</button>
                    <?php else: ?><span class="btn-mail is-off"><?= ev_icon('mail', 14) ?> Email</span><?php endif; ?>
                    <button type="button" class="ico-btn sm rg-toggle" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="e<?= $rid ?>" title="Edit details" aria-label="Edit <?= e($p['name']) ?>"><?= ev_icon('down', 15) ?></button>
                    <form method="post" action="event-participants.php?id=<?= $id ?>" class="rg-del">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="rid" value="<?= $rid ?>">
                        <button type="submit" class="ico-btn sm danger" data-confirm="Remove <?= e($p['name']) ?> from this event? This cannot be undone." title="Remove" aria-label="Remove <?= e($p['name']) ?>"><?= ev_icon('trash', 14) ?></button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php if ($isAdmin): ?>
                <form method="post" action="event-participants.php?id=<?= $id ?>#r<?= $rid ?>" class="rg-edit" id="e<?= $rid ?>" <?= $open ? '' : 'hidden' ?> novalidate>
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="rid" value="<?= $rid ?>">
                    <div class="rg-fields">
                        <div class="<?= isset($er['name']) ? 'pfield has-error' : 'pfield' ?>"><label>Name</label><input type="text" name="name" maxlength="100" value="<?= e($val['name']) ?>"><?php if (isset($er['name'])): ?><span class="row-error"><?= e($er['name']) ?></span><?php endif; ?></div>
                        <div class="<?= isset($er['people']) ? 'pfield has-error' : 'pfield' ?> rg-num"><label>People</label><input type="number" name="people" min="1" max="20" value="<?= (int)$val['people'] ?>"><?php if (isset($er['people'])): ?><span class="row-error"><?= e($er['people']) ?></span><?php endif; ?></div>
                        <div class="<?= isset($er['email']) ? 'pfield has-error' : 'pfield' ?>"><label>Email</label><input type="email" name="email" maxlength="100" value="<?= e((string)$val['email']) ?>"><?php if (isset($er['email'])): ?><span class="row-error"><?= e($er['email']) ?></span><?php endif; ?></div>
                        <div class="<?= isset($er['phone']) ? 'pfield has-error' : 'pfield' ?>"><label>Phone</label><input type="tel" name="phone" maxlength="30" value="<?= e((string)$val['phone']) ?>"><?php if (isset($er['phone'])): ?><span class="row-error"><?= e($er['phone']) ?></span><?php endif; ?></div>
                    </div>
                    <p class="rg-meta">Registered <?= e(date('j M Y, g:i A', strtotime($p['created_at']))) ?><?= $p['user_id'] ? ' &middot; has an account' : '' ?></p>
                    <div class="rg-add-actions"><button type="submit" class="btn-save">Save changes</button></div>
                </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        <?php if (!$people): ?><p class="ann-empty">Nobody has registered yet.<?= $isAdmin ? ' Use &ldquo;Add Registrant&rdquo; to add someone who signed up by phone or in person.' : '' ?></p><?php endif; ?>
    </div>

    <?php if ($people && $canCheck): ?>
    <!-- Scan passes: the device camera reads admission-pass QR codes and checks people in one after another -->
    <dialog class="scan-dlg" id="scan-dialog" aria-labelledby="scan-title" data-csrf="<?= e($_SESSION['csrf']) ?>" data-url="event-participants.php?id=<?= $id ?>">
        <header class="scan-head">
            <div><h2 id="scan-title"><?= ev_icon('scan', 18) ?> Scan passes</h2><p><?= e($ev['title']) ?></p></div>
            <span class="scan-head-btns">
                <button type="button" class="scan-x sf-sound" id="scan-sound" aria-label="Sound"><?= ev_icon('bell', 16) ?></button>
                <button type="button" class="scan-x" id="scan-close" aria-label="Close the scanner">&times;</button>
            </span>
        </header>
        <div class="scan-cam" id="scan-cam">
            <video id="scan-video" playsinline muted></video>
            <span class="scan-frame" aria-hidden="true"></span>
            <p class="scan-cam-msg" id="scan-cam-msg">Starting the camera&hellip;</p>
        </div>
        <div class="scan-result" id="scan-result" role="status" aria-live="assertive" hidden></div>
        <ul class="sf-log" id="scan-log" aria-label="Just scanned" hidden></ul>
        <form class="scan-manual" id="scan-manual" autocomplete="off">
            <label for="scan-code">Or type the pass code</label>
            <div><input type="text" id="scan-code" maxlength="20" placeholder="e.g. 5K9B U224 TQQG" autocapitalize="characters" spellcheck="false"><button type="submit" class="btn-checkin">Check in</button></div>
        </form>
        <footer class="scan-foot"><span id="scan-count">0</span> checked in while scanning &middot; <button type="button" class="scan-done" id="scan-done">Done</button></footer>
    </dialog>
    <?php endif; ?>
</main>
<script src="assets/js/scan-feedback.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/scan-feedback.js') ?>"></script>
<script>
// Scan passes: camera QR reading (the browser's own BarcodeDetector) + typing the code; each pass is checked in at once.
(function () {
    var dlg = document.getElementById('scan-dialog'), openBtn = document.getElementById('scan-open');
    if (!dlg || !openBtn) return;
    var video = document.getElementById('scan-video'), camMsg = document.getElementById('scan-cam-msg'), cam = document.getElementById('scan-cam');
    var out = document.getElementById('scan-result'), countEl = document.getElementById('scan-count'), manual = document.getElementById('scan-manual'), codeIn = document.getElementById('scan-code');
    var stream = null, detector = null, timer = null, busy = false, last = '', lastAt = 0, count = 0, changed = false;

    // Tick, chime and flash (assets/js/scan-feedback.js); everything from the server goes in as plain text.
    var logEl = document.getElementById('scan-log');
    ScanFeedback.soundToggle(document.getElementById('scan-sound'));
    function show(kind, title, sub) { ScanFeedback.show(out, kind, title, sub, cam); }

    function send(text) {
        if (busy) return;
        busy = true;
        var body = new FormData();
        body.set('action', 'scan'); body.set('csrf', dlg.dataset.csrf); body.set('code', text);
        fetch(dlg.dataset.url, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.ok) { show('bad', 'Not checked in', d.msg); ScanFeedback.log(logEl, 'bad', 'Pass refused'); return; }
                changed = true;
                if (!d.already) { count++; countEl.textContent = count; }
                show(d.already ? 'again' : 'ok', d.name, (d.already ? 'Already checked in at ' : 'Checked in · ') + d.people + (d.with ? ' · with ' + d.with : '') + (d.already ? ' (' + d.time + ')' : ''));
                if (d.access) {   // assistance needed: keep it visible under the result
                    var em = document.createElement('em'); em.textContent = 'Assistance: ' + d.access; out.querySelector('.sf-txt').append(em);
                }
                ScanFeedback.log(logEl, d.already ? 'again' : 'ok', d.name + (d.already ? ' (already)' : ''));
                var row = document.getElementById('r' + d.rid);
                if (row) { row.classList.remove('sf-row-hit'); void row.offsetWidth; row.classList.add('sf-row-hit'); }
            })
            .catch(function () { show('bad', 'No connection', 'Could not reach the server. Please try again.'); })
            .then(function () { busy = false; });
    }

    function found(text) {
        if (!text) return;
        if (text === last && Date.now() - lastAt < 4000) return;   // the same pass held in front of the camera: once is enough
        last = text; lastAt = Date.now();
        send(text);
    }

    // Browsers without a built-in QR reader (iPhone, Chrome/Edge on Windows) use jsQR on a small copy of each frame.
    var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', { willReadFrequently: true });
    function tick() {
        if (video.readyState < 2 || busy) return;
        if (detector) {
            detector.detect(video).then(function (codes) { if (codes.length) found(codes[0].rawValue || ''); }).catch(function () {});
            return;
        }
        if (typeof jsQR !== 'function' || !video.videoWidth) return;
        var scale = Math.min(1, 640 / Math.max(video.videoWidth, video.videoHeight));
        canvas.width = Math.round(video.videoWidth * scale); canvas.height = Math.round(video.videoHeight * scale);
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var r = jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' });
        if (r && r.data) found(r.data);
    }

    // jsQR is only fetched (from this site) the first time the scanner opens in a browser that needs it.
    function needReader() {
        if ('BarcodeDetector' in window) {
            return BarcodeDetector.getSupportedFormats().then(function (f) {
                if (f.indexOf('qr_code') >= 0) { detector = new BarcodeDetector({ formats: ['qr_code'] }); return; }
                return loadJsQR();
            }).catch(loadJsQR);
        }
        return loadJsQR();
    }
    function loadJsQR() {
        if (typeof jsQR === 'function') return Promise.resolve();
        return new Promise(function (ok, fail) {
            var s = document.createElement('script');
            s.src = 'assets/js/vendor/jsQR.js?v=1.4.0';
            s.onload = ok; s.onerror = fail;
            document.head.appendChild(s);
        });
    }

    function start() {
        out.hidden = true; count = 0; countEl.textContent = '0'; changed = false; logEl.textContent = ''; logEl.hidden = true;
        if (!navigator.mediaDevices || !window.isSecureContext) {
            cam.classList.add('is-off');
            camMsg.textContent = 'The camera only works on a secure (https) address. Type the pass code below instead.';
            return;
        }
        camMsg.textContent = 'Starting the camera…';
        needReader().then(openCamera, function () {
            cam.classList.add('is-off');
            camMsg.textContent = 'The QR reader could not be loaded. Type the pass code below instead.';
        });
    }
    function openCamera() {
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false }).then(function (s) {
            stream = s; video.srcObject = s; video.play();
            cam.classList.remove('is-off');
            camMsg.textContent = 'Point the camera at the QR code on the pass.';
            timer = setInterval(tick, 350);
        }).catch(function () {
            cam.classList.add('is-off');
            camMsg.textContent = 'The camera could not be opened (permission blocked?). Type the pass code below instead.';
        });
    }
    function stop() {
        clearInterval(timer); timer = null;
        if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
        stream = null;
    }
    function close() {
        stop();
        if (dlg.open) dlg.close();
        if (changed) location.reload();   // show the new check-ins in the list
    }

    openBtn.addEventListener('click', function () { ScanFeedback.unlock(); dlg.showModal(); start(); });   // the tap that allows sound on iPad / iPhone
    if (location.hash === '#scan') { history.replaceState(null, '', location.pathname + location.search); openBtn.click(); }   // "Check-in" link on the event page
    document.getElementById('scan-close').addEventListener('click', close);
    document.getElementById('scan-done').addEventListener('click', close);
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
    manual.addEventListener('submit', function (e) {
        e.preventDefault();
        if (codeIn.value.trim()) { send(codeIn.value.trim()); codeIn.value = ''; }
    });
})();
</script>
<script>
(function () {
    var panel = document.getElementById('add-panel'), toggle = document.getElementById('add-toggle');
    function setAdd(open) { panel.hidden = !open; toggle.setAttribute('aria-expanded', open); if (open) panel.querySelector('input[name=name]').focus(); }
    if (panel && toggle) {   // organizers do not get the Add form
        toggle.addEventListener('click', function () { setAdd(panel.hidden); });
        document.getElementById('add-cancel').addEventListener('click', function () { setAdd(false); });
    }

    var mailPanel = document.getElementById('mail-panel'), mailToggle = document.getElementById('mail-toggle');
    if (mailPanel && mailToggle) {
        var mailDefault = <?= json_encode($mailDefault, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        var mailRid = document.getElementById('mail-rid'), mailTo = document.getElementById('mail-to'), mailNote = document.getElementById('mail-note');
        var mailBox = mailPanel.querySelector('textarea');
        // who: null = every participant, or the row's "Email" button = that one registrant only.
        var mailHome = document.createComment('mail-panel');
        mailPanel.before(mailHome);
        var mailFor = function (who, fresh) {
            // For one registrant the form pops open right under their row; for everyone, under the toolbar.
            if (who) who.closest('.rg-row').after(mailPanel); else mailHome.after(mailPanel);
            mailRid.value = who ? who.dataset.rid : 0;
            document.getElementById('mail-title').textContent = who ? 'Email ' + who.dataset.name : 'Email All Participants';
            mailTo.textContent = who ? who.dataset.email : mailTo.dataset.all;
            mailNote.textContent = who ? mailNote.dataset.one : mailNote.dataset.all;
            if (!fresh) return;
            document.getElementById('m-subject').value = mailDefault.subject;
            mailBox.value = mailDefault.message.replace('{name}', who ? who.dataset.name : 'Participants');
        };
        var setMail = function (open) {
            mailPanel.hidden = !open;
            mailToggle.setAttribute('aria-expanded', open && mailRid.value === '0');
            if (!open) return;
            // Start with the "[Write your message here]" line selected, ready to be typed over.
            var hint = '[Write your message here]', at = mailBox.value.indexOf(hint);
            mailBox.focus();
            if (at > -1) mailBox.setSelectionRange(at, at + hint.length);
            mailPanel.scrollIntoView({ block: 'center' });
        };
        // Clicking the button of the form that is already open closes it; another one switches the recipient.
        var openMail = function (who) {
            var rid = who ? who.dataset.rid : '0';
            if (!mailPanel.hidden && mailRid.value === rid) return setMail(false);
            mailFor(who, mailRid.value !== rid);
            setMail(true);
        };
        mailFor(document.querySelector('button.btn-mail[data-rid="' + mailRid.value + '"]'), false);
        mailToggle.addEventListener('click', function () { openMail(null); });
        document.querySelectorAll('button.btn-mail').forEach(function (btn) {
            btn.addEventListener('click', function () { openMail(btn); });
        });
        document.getElementById('mail-cancel').addEventListener('click', function () { setMail(false); });
        mailPanel.addEventListener('submit', function () { var b = document.getElementById('mail-send'); b.disabled = true; b.textContent = 'Sending...'; });
    }

    document.querySelectorAll('.rg-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var box = document.getElementById(btn.getAttribute('aria-controls'));
            var open = box.hidden;
            box.hidden = !open;
            btn.setAttribute('aria-expanded', open);
            btn.classList.toggle('is-open', open);
        });
        if (btn.getAttribute('aria-expanded') === 'true') btn.classList.add('is-open');
    });
})();
</script>
<script>
// Copy every participant's address, e.g. to paste into another email app.
document.querySelector('.btn-copy-emails')?.addEventListener('click', function () {
    var btn = this, label = btn.querySelector('span'), text = btn.dataset.emails;
    var done = function () { label.textContent = 'Copied!'; setTimeout(function () { label.textContent = 'Copy email addresses'; }, 1800); };
    if (navigator.clipboard) navigator.clipboard.writeText(text).then(done, function () { prompt('Copy these addresses:', text); });
    else prompt('Copy these addresses:', text);
});
</script>
<?= countdown_script() ?>
<script>
// At the door: All / Not arrived / Checked in, and find a registrant by name, email, phone or group member as you type.
(function () {
    var rows = Array.prototype.slice.call(document.querySelectorAll('.rgx-row')), find = document.getElementById('rgx-find');
    var segs = document.querySelectorAll('.rgx-seg [data-show]'), none = document.getElementById('rgx-none');
    if (!rows.length || !find) return;
    var show = 'all';
    function apply() {
        var q = find.value.trim().toLowerCase(), digits = q.replace(/\D/g, ''), seen = 0;
        rows.forEach(function (r) {
            var hay = r.dataset.find, inside = r.dataset.in === '1';
            var ok = (show === 'all' || (show === 'in') === inside) && (!q || hay.indexOf(q) >= 0 || (digits.length > 2 && hay.indexOf(digits) >= 0));
            r.hidden = !ok; if (ok) seen++;
        });
        none.hidden = seen > 0;
    }
    segs.forEach(function (b) {
        b.addEventListener('click', function () {
            show = b.dataset.show;
            segs.forEach(function (x) { x.classList.toggle('is-on', x === b); });
            apply();
        });
    });
    find.addEventListener('input', apply);
    // "/" jumps to the find box (handy on a laptop at the door).
    document.addEventListener('keydown', function (e) {
        if (e.key === '/' && !/input|textarea|select/i.test(document.activeElement.tagName)) { e.preventDefault(); find.focus(); }
    });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
