<?php
// My Assignments: the page of a priest who signs in with the parishioner account their Church Admin linked to them.
// Only THEIR OWN assignments (re-checked on every action): accept / decline, mark done, share location.
// Request details: while an assignment waits for the priest's reply, only the service, time and place; the full details
// (names, contact person, notes) once they have accepted it. Nothing about other priests or other requests.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('My Assignments');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/priest_helpers.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$me = pa_my_priest($pdo);
if (!$me) {   // not a linked priest: nothing to see here
    header('Location: index.php');
    exit;
}
$pid = (int)$me['priest_id'];

/** One of MY assignments, or null (IDOR guard). */
$mine = function (int $aid) use ($pdo, $pid): ?array {
    $a = pa_find($pdo, $aid);
    return $a && (int)$a['priest_id'] === $pid ? $a : null;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $go = function (bool $ok, string $msg, string $anchor = '') {
        $_SESSION[$ok ? 'pp_flash' : 'pp_error'] = $msg;
        header('Location: priest-portal.php' . $anchor);
        exit;
    };
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) $go(false, 'Your session expired. Please try again.');
    $action = (string)($_POST['action'] ?? '');
    $a = $mine((int)($_POST['assignment_id'] ?? 0));
    if (!$a) $go(false, 'That assignment is not yours.');
    $anchor = '#a' . (int)$a['assignment_id'];
    [$ok, $msg] = match ($action) {
        'accept'         => pa_priest_respond($pdo, $a, $me, 'accept'),
        'decline'        => pa_priest_respond($pdo, $a, $me, 'decline', (string)($_POST['note'] ?? '')),
        'complete'       => pa_complete($pdo, $a, 'user', (int)$_SESSION['user_id']),
        default          => [false, 'Unknown action.'],
    };
    $go($ok, $msg, $anchor);
}
$flash = $_SESSION['pp_flash'] ?? null;
$error = $_SESSION['pp_error'] ?? null;
unset($_SESSION['pp_flash'], $_SESSION['pp_error']);

$st = $pdo->prepare("SELECT a.*, r.details, r.service AS req_service, r.church_id AS req_church
                       FROM priest_assignments a
                  LEFT JOIN pastoral_requests r ON r.request_id = a.request_id
                      WHERE a.priest_id = ? AND a.status IN ('proposed','accepted') AND a.ends_at > NOW() - INTERVAL 12 HOUR
                      ORDER BY a.starts_at");
$st->execute([$pid]);
$live = $st->fetchAll();
$waiting = array_values(array_filter($live, fn($a) => $a['status'] === 'proposed'));
$confirmed = array_values(array_filter($live, fn($a) => $a['status'] === 'accepted'));
$lv = $pdo->prepare('SELECT * FROM priest_leave WHERE priest_id = ? AND ends_at > NOW() ORDER BY starts_at');
$lv->execute([$pid]);
$myLeave = $lv->fetchAll();

/** The place of a booking, as the priest needs it. */
$placeOf = function (array $a): string {
    $f = PA_SERVICES[$a['service']][2] ?? null;
    $d = json_decode((string)$a['details'], true) ?: [];
    return $f ? (string)($d[$f] ?? '') : 'Church office';
};
/** The request's full answers (only shown for bookings the priest has accepted). */
$detailsOf = function (array $a) use ($pdo): array {
    $cfg = pc_form($pdo, $a['req_service'], (int)$a['req_church']);
    $d = json_decode((string)$a['details'], true) ?: [];
    $out = [];
    foreach ($cfg ? sx_fields($cfg) : [] as $k => $fd) {
        $v = sx_show($fd, (string)($d[$k] ?? ''));
        if ($v !== '') $out[$fd['l']] = $v;
    }
    return $out;
};

$pageTitle = 'My Assignments';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page pa-page">
    <?php back_button('index.php', 'Back to home'); ?>
    <section class="pa-hero">
        <span class="pa-hero-ico" aria-hidden="true"><?= ev_icon('church', 24) ?></span>
        <div class="pa-hero-text">
            <p class="pa-kicker"><?= e($me['church_name']) ?></p>
            <h1>My Assignments</h1>
            <p class="pa-meta"><span><?= e($me['priest_name']) ?></span><span><?= count($waiting) ?> waiting for your reply</span><span><?= count($confirmed) ?> confirmed</span></p>
        </div>
        <div class="pa-hero-links">
            <a class="pa-hero-link" href="pastoral-timetable.php"><?= ev_icon('calendar', 14) ?> My timetable</a>
        </div>
    </section>
    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>

    <section class="pa-card">
        <h2 class="pa-h2">Waiting for your reply</h2>
        <?php foreach ($waiting as $a): $aid = (int)$a['assignment_id']; ?>
            <article class="pa-mine is-wait" id="a<?= $aid ?>">
                <div class="pa-mine-t"><b><?= e(pa_service_label($a['service'])) ?><?= $a['request_id'] ? ' &middot; ' . e(pc_ref((int)$a['request_id'])) : '' ?></b>
                    <span><?= ev_icon('calendar', 13) ?> <?= e(pa_time_text(strtotime($a['starts_at']), strtotime($a['ends_at']))) ?></span>
                    <span><?= ev_icon('pin', 13) ?> <?= e($placeOf($a)) ?></span></div>
                <form method="post" action="priest-portal.php" class="pa-wa-row">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="assignment_id" value="<?= $aid ?>">
                    <button type="submit" name="action" value="accept" class="pa-btn is-ok"><?= ev_icon('check', 14) ?> Accept</button>
                    <input type="text" name="note" maxlength="255" placeholder="Reason, if declining (optional)" aria-label="Reason for declining">
                    <button type="submit" name="action" value="decline" class="pa-btn is-warn" data-confirm="Decline this assignment? The parish office will arrange someone else.">Decline</button>
                </form>
            </article>
        <?php endforeach; ?>
        <?php if (!$waiting): ?><p class="ann-empty">Nothing is waiting for your reply.</p><?php endif; ?>
    </section>

    <section class="pa-card">
        <h2 class="pa-h2">Confirmed</h2>
        <?php foreach ($confirmed as $a): $aid = (int)$a['assignment_id']; $started = strtotime($a['starts_at']) <= time(); ?>
            <article class="pa-mine is-ok" id="a<?= $aid ?>">
                <div class="pa-mine-t"><b><?= e(pa_service_label($a['service'])) ?><?= $a['request_id'] ? ' &middot; ' . e(pc_ref((int)$a['request_id'])) : '' ?></b>
                    <span><?= ev_icon('calendar', 13) ?> <?= e(pa_time_text(strtotime($a['starts_at']), strtotime($a['ends_at']))) ?></span>
                    <span><?= ev_icon('pin', 13) ?> <?= e($placeOf($a)) ?><?php if ($a['lat'] !== null): ?> &middot; <a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($a['lat'] . ',' . $a['lng'])) ?>" target="_blank" rel="noopener">Map</a><?php endif; ?></span></div>
                <dl class="pa-dl"><?php foreach ($detailsOf($a) as $k => $v): ?><dt><?= e($k) ?></dt><dd><?= nl2br(e($v)) ?></dd><?php endforeach; ?></dl>
                <?php if ($started): ?><form method="post" action="priest-portal.php"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="assignment_id" value="<?= $aid ?>"><button type="submit" name="action" value="complete" class="pa-btn">Mark completed</button></form><?php endif; ?>
                <form method="post" action="priest-portal.php" class="pa-wa-row is-quiet">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="assignment_id" value="<?= $aid ?>">
                    <input type="text" name="note" maxlength="255" placeholder="Can no longer go? Reason (optional)" aria-label="Reason">
                    <button type="submit" name="action" value="decline" class="pa-btn is-warn is-sm" data-confirm="Withdraw from this confirmed assignment? The parish office will be told to reassign it.">Withdraw</button>
                </form>
            </article>
        <?php endforeach; ?>
        <?php if (!$confirmed): ?><p class="ann-empty">No confirmed assignments.</p><?php endif; ?>
    </section>

    <?php if ($myLeave): ?>
        <section class="pa-card"><h2 class="pa-h2">My leave</h2>
            <ul class="pa-rows"><?php foreach ($myLeave as $l): ?><li class="pa-row"><span class="pa-row-what"><b><?= e(date('D j M, g:i A', strtotime($l['starts_at'])) . ' – ' . date('D j M, g:i A', strtotime($l['ends_at']))) ?></b></span></li><?php endforeach; ?></ul>
        </section>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
