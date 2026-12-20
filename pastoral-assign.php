<?php
// Assigning a priest to ONE pastoral request (house blessing, sick visit, funeral, counselling), on one simple card:
//   Assign & WhatsApp  - choose a free priest; the booking is saved and the office's own WhatsApp opens with the message
//   Confirm            - the priest told the office "yes" (their tap on the WhatsApp link or in the app confirms by itself)
//   Change Priest      - the same card again, to choose someone else or another time
// Church Admin of the request's parish: everything. Super Admin: view only. Everyone else: turned away.
// Every save re-runs the same server-side checks (leave, overlapping bookings), whatever the form said.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Assign a Priest');
require __DIR__ . '/includes/event_helpers.php';    // ev_icon()
require __DIR__ . '/includes/priest_helpers.php';
require __DIR__ . '/includes/priest_whatsapp.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$st = $pdo->prepare("SELECT r.*, u.user_name, c.church_name FROM pastoral_requests r JOIN user u ON u.user_id = r.user_id
                       JOIN church_info c ON c.church_info_id = r.church_id WHERE r.request_id = ? AND r.status <> 'draft'");
$st->execute([$id]);
$req = $st->fetch();
if (!$req || !pa_viewer_of($pdo, (int)$req['church_id']) || !isset(PA_SERVICES[$req['service']])) {
    header('Location: ' . (in_array($_SESSION['role'] ?? '', ['church_admin', 'super_admin'], true) ? 'pastoral-manage.php' : 'index.php'));
    exit;
}
$churchId = (int)$req['church_id'];
$canEdit = pa_admin_of($pdo, $churchId);
$self = 'pastoral-assign.php?id=' . $id;
$point = pa_request_point($req);   // exact place: used here on the server only
$booking = pa_request_booking($pdo, $id);

// What the open card compares with every few seconds, so a priest's answer shows up by itself.
$stateOf = fn(?array $b) => $b ? $b['status'] . '|' . $b['updated_at'] : 'none';
if (isset($_GET['state'])) {
    header('Content-Type: application/json');
    echo json_encode(['state' => $stateOf($booking)]);
    exit;
}

// ---- Changes ------------------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    // $url: the WhatsApp message to open. The page asks with ajax=1 and opens it in a new tab; without JavaScript we go there.
    $go = function (bool $ok, string $msg, ?string $url = null) use ($self) {
        if (!$url || !empty($_POST['ajax'])) $_SESSION[$ok ? 'assign_flash' : 'assign_error'] = $msg;
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => $ok, 'url' => $url]);
            exit;
        }
        header('Location: ' . ($url ?? $self));
        exit;
    };
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) $go(false, 'Your session expired. Please try again.');
    if (!$canEdit) $go(false, 'Only the Church Admin of ' . $req['church_name'] . ' can change assignments.');
    $adminId = (int)$_SESSION['user_id'];
    $details = json_decode((string)$req['details'], true) ?: [];
    $placeField = PA_SERVICES[$req['service']][2];
    $place = $placeField ? (string)($details[$placeField] ?? '') : 'Church office';

    if ($action === 'assign') {
        $s = strtotime((string)($_POST['date'] ?? '') . ' ' . (string)($_POST['start'] ?? ''));
        $len = max(15, min(480, (int)($_POST['minutes'] ?? 60)));
        if (!$s) $go(false, 'Choose the date and time.');
        $priestId = (int)($_POST['priest_id'] ?? 0);
        [$ok, $msg] = pa_assign_request($pdo, $req, $priestId, $s, $s + $len * 60, $adminId);
        if ($ok && !empty($_POST['whatsapp']) && pw_priest_number($pdo, $priestId)) {
            [$sent, $url] = pw_prepare($pdo, pa_request_booking($pdo, $id), $req, $place, $adminId);
            if ($sent) $go(true, $msg . ' Press Send in WhatsApp.', $url);
            $_SESSION['assign_error'] = 'Not sent on WhatsApp yet. ' . $url;   // the booking itself is saved
        }
        $go($ok, $msg);
    }
    if ($action === 'wa_send') {
        // A fresh answer link, then into the office's own WhatsApp with the message written (includes/priest_whatsapp.php)
        [$ok, $url] = $booking ? pw_prepare($pdo, $booking, $req, $place, $adminId) : [false, 'There is no booking to send.'];
        if (!$ok) $go(false, $url);
        $go(true, 'WhatsApp opened with a new message. Press Send there.', $url);
    }
    if (in_array($action, ['whatsapp_accept', 'whatsapp_decline', 'complete'], true)) {
        $a = $booking ? pa_find($pdo, (int)$booking['assignment_id']) : null;
        if (!$a || (int)$a['church_id'] !== $churchId) $go(false, 'There is no assignment to update.');
        if ($action === 'complete') [$ok, $msg] = pa_complete($pdo, $a, 'admin', $adminId);
        else [$ok, $msg] = pa_record_whatsapp($pdo, $a, $action === 'whatsapp_accept' ? 'accept' : 'decline', $adminId, (string)($_POST['note'] ?? ''));
        if ($ok && $action === 'whatsapp_decline') $msg = 'The priest was taken off this visit. Choose another priest.';
        $go($ok, $msg);
    }
    $go(false, 'Unknown action.');
}
$flash = $_SESSION['assign_flash'] ?? null;
$error = $_SESSION['assign_error'] ?? null;
unset($_SESSION['assign_flash'], $_SESSION['assign_error']);

// ---- Choosing a priest (new, needs a new priest, or "Change Priest"), or showing the booking? -------------------
$bStatus = $booking['status'] ?? null;
$live = in_array($bStatus, ['proposed', 'accepted'], true);
$changing = $canEdit && $live && isset($_GET['change']);
$picking = $canEdit && $req['status'] !== 'declined' && (!$booking || $bStatus === 'needs_reassignment' || $changing);

// The time: what the admin just picked, else the booking's, else what the parishioner asked for.
$len = PA_SERVICES[$req['service']][1];
$asked = pa_request_window($req);
$soonest = time() + 15 * 60 - (time() % 900);
$timePicked = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) && preg_match('/^\d{2}:\d{2}$/', (string)($_GET['start'] ?? ''));
if ($picking && $timePicked) {
    $ws = strtotime($_GET['date'] . ' ' . $_GET['start']);
    if (!empty($_GET['minutes'])) $len = max(15, min(480, (int)$_GET['minutes']));
} elseif ($booking) {
    $ws = strtotime($booking['starts_at']);
    $len = (int)((strtotime($booking['ends_at']) - $ws) / 60);
    if ($picking) $ws = max($ws, $soonest);
} else {
    $ws = $asked ? ($picking ? max($asked[0], $soonest) : $asked[0]) : null;
}
$hasTime = (bool)$ws;
$ws = $ws ?: strtotime(date('Y-m-d H:00', strtotime('+1 hour')));
$we = $ws + $len * 60;

$free = $busy = [];
$preselect = 0;
if ($picking) {
    $cands = pa_candidates($pdo, $churchId, $ws, $we, $point, $booking ? (int)$booking['assignment_id'] : 0);
    $free = array_values(array_filter($cands, fn($c) => $c['available']));
    $busy = array_values(array_filter($cands, fn($c) => !$c['available']));
    // Already chosen: the nearest free priest. When changing, someone other than the one booked now (unless only the time changed).
    $suggest = pa_suggest(array_values(array_filter($free, fn($c) => !$booking || $c['priest_id'] !== (int)$booking['priest_id'])));
    $freeIds = array_column($free, 'priest_id');
    $preselect = $changing && $timePicked && in_array((int)$booking['priest_id'], $freeIds, true) ? (int)$booking['priest_id'] : (int)($suggest['priest_id'] ?? $freeIds[0] ?? 0);
    $hasWa = [];
    foreach (pa_priests($pdo, $churchId) as $p) $hasWa[(int)$p['priest_id']] = pw_number($p['priest_whatsapp']) !== null;
}
$lengths = array_unique(array_merge([30, 45, 60, 90, 120, 180], [(int)$len]));
sort($lengths);
[$pill, $pillClass] = $booking ? (PA_STATUS[$bStatus] ?? ['', '']) : ($req['status'] === 'declined' ? ['Declined', 'is-off'] : ['Pending Assignment', 'is-new']);
$timeLine = date(date('A', $ws) === date('A', $we) ? 'g:i' : 'g:i A', $ws) . ' – ' . date('g:i A', $we);
$confirmer = null;
if ($booking && $booking['confirmed_via'] === 'whatsapp' && $booking['confirmed_by']) {
    $c = $pdo->prepare('SELECT admin_name FROM admin WHERE admin_id = ?');
    $c->execute([(int)$booking['confirmed_by']]);
    $confirmer = $c->fetchColumn() ?: 'an admin';
}
$waIcon = '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.1 5.1 0 0 0 1.1 2.7 11.7 11.7 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.1-.3-.2-.5-.3z"/></svg>';
$csrfField = '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';

$pageTitle = 'Assign a Priest';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page pcx">
    <?php back_button('pastoral-manage.php', 'Back to requests'); ?>
    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>

    <article class="pcx-card"<?= $bStatus === 'proposed' && !$picking ? ' data-state="' . e($stateOf($booking)) . '"' : '' ?>>
        <header class="pcx-head">
            <h1>Pastoral Care Request</h1>
            <p><?= e($req['church_name']) ?></p>
        </header>

        <div class="pcx-title">
            <h2><?= e(pa_service_label($req['service'])) ?></h2>
            <span class="pcx-pill <?= e($pillClass) ?>"><?= e($pill) ?></span>
        </div>
        <p class="pcx-ref"><?= e(pc_ref($id)) ?> &middot; <a href="pastoral-manage.php?id=<?= $id ?>">View full request</a></p>

        <?php if ($hasTime || $picking): ?>
            <p class="pcx-row"><?= ev_icon('calendar', 20) ?> <?= e(date('j F Y', $ws)) ?> <small><?= e(date('l', $ws)) ?></small></p>
            <p class="pcx-row"><?= ev_icon('clock', 20) ?> <?= e($timeLine) ?></p>
        <?php else: ?>
            <p class="pcx-row"><?= ev_icon('calendar', 20) ?> No time given</p>
        <?php endif; ?>

        <?php if ($picking): ?>
            <?php if (!$timePicked && $asked && $ws !== $asked[0] && !$booking): ?><p class="pcx-hint">They asked for <?= e(pa_time_text($asked[0], $asked[1])) ?>, which has passed. Choose a new time.</p><?php endif; ?>
            <details class="pcx-time"<?= !$free || !$hasTime ? ' open' : '' ?>>
                <summary>Change date or time</summary>
                <form method="get" action="pastoral-assign.php">
                    <input type="hidden" name="id" value="<?= $id ?>"><?php if ($changing): ?><input type="hidden" name="change" value="1"><?php endif; ?>
                    <label>Date<input type="date" name="date" value="<?= e(date('Y-m-d', $ws)) ?>" min="<?= e(date('Y-m-d')) ?>" required></label>
                    <label>Time<input type="time" name="start" value="<?= e(date('H:i', $ws)) ?>" required></label>
                    <label>How long<select name="minutes"><?php foreach ($lengths as $m): ?><option value="<?= $m ?>" <?= $m === (int)$len ? 'selected' : '' ?>><?= $m < 60 ? $m . ' min' : ($m % 60 ? floor($m / 60) . ' h ' . ($m % 60) . ' min' : ($m / 60) . ' hour' . ($m > 60 ? 's' : '')) ?></option><?php endforeach; ?></select></label>
                    <button type="submit" class="pcx-btn is-plain">Use this time</button>
                </form>
            </details>
        <?php endif; ?>

        <hr>

        <?php if ($bStatus === 'needs_reassignment'): ?>
            <p class="pcx-note is-flag"><?= ev_icon('bell', 16) ?> <span><b><?= e($booking['priest_name'] ?: 'The priest') ?></b> <?= $booking['flag_reason'] === 'leave' ? 'is on leave at that time.' : 'can&rsquo;t take this visit' . ($booking['response_note'] ? ': &ldquo;' . e($booking['response_note']) . '&rdquo;' : '') . '.' ?><?= $canEdit ? ' Choose another priest.' : '' ?></span></p>
        <?php elseif ($changing): ?>
            <p class="pcx-note"><?= ev_icon('info', 16) ?> <span>Booked now: <b><?= e($booking['priest_name']) ?></b>. The new priest will be asked to say yes.<?= $bStatus === 'accepted' ? ' The parishioner is emailed that the visit is being re-arranged.' : '' ?></span></p>
        <?php endif; ?>

        <?php if ($picking): ?>
            <form method="post" action="<?= e($self) ?>" class="pcx-form" data-whatsapp>
                <?= $csrfField ?><input type="hidden" name="action" value="assign"><input type="hidden" name="whatsapp" value="1">
                <input type="hidden" name="date" value="<?= e(date('Y-m-d', $ws)) ?>"><input type="hidden" name="start" value="<?= e(date('H:i', $ws)) ?>"><input type="hidden" name="minutes" value="<?= (int)$len ?>">
                <?php if ($free): ?>
                    <label class="pcx-label" for="pcx-priest">Assigned Priest</label>
                    <span class="pcx-select">
                        <select id="pcx-priest" name="priest_id" required>
                            <optgroup label="Free at this time">
                                <?php foreach ($free as $c): ?><option value="<?= $c['priest_id'] ?>" data-wa="<?= $hasWa[$c['priest_id']] ? 1 : 0 ?>" <?= $c['priest_id'] === $preselect ? 'selected' : '' ?>><?= e($c['name'] . ($booking && $c['priest_id'] === (int)$booking['priest_id'] ? ' (booked now)' : '') . ($c['distance_m'] !== null ? ' · ' . pa_dist_text($c['distance_m']) . ' away' : '')) ?></option><?php endforeach; ?>
                            </optgroup>
                            <?php if ($busy): ?><optgroup label="Not free">
                                <?php foreach ($busy as $c): ?><option disabled><?= e($c['name'] . ' · ' . $c['reason']) ?></option><?php endforeach; ?>
                            </optgroup><?php endif; ?>
                        </select>
                        <?= ev_icon('down', 18) ?>
                    </span>
                    <button type="submit" class="pcx-btn is-main" id="pcx-go"><?= $waIcon ?> <span><?= $hasWa[$preselect] ? 'Assign &amp; WhatsApp' : 'Assign Priest' ?></span></button>
                    <p class="pcx-hint" id="pcx-nowa"<?= $hasWa[$preselect] ? ' hidden' : '' ?>>This priest has no WhatsApp number yet. <a href="priests-manage.php">Add it here</a>.</p>
                <?php elseif ($busy): ?>
                    <p class="pcx-note is-wait"><?= ev_icon('bell', 16) ?> <span>No priest is free at this time. Change the date or time above.</span></p>
                    <ul class="pcx-busy"><?php foreach ($busy as $c): ?><li><b><?= e($c['name']) ?></b> <?= e($c['reason']) ?></li><?php endforeach; ?></ul>
                <?php else: ?>
                    <p class="pcx-note is-wait"><?= ev_icon('bell', 16) ?> <span>This church has no priests to assign yet. <a href="priests-manage.php">Open Priests &amp; leave</a>.</span></p>
                <?php endif; ?>
            </form>
            <?php if ($changing): ?>
                <div class="pcx-links">
                    <a href="<?= e($self) ?>">Cancel</a>
                    <form method="post" action="<?= e($self) ?>"><?= $csrfField ?><input type="hidden" name="note" value="Removed by the office">
                        <button type="submit" name="action" value="whatsapp_decline" data-confirm="<?= e($booking['priest_name']) ?> will be taken off this visit. You can choose another priest later." data-confirm-title="Remove this priest?" data-confirm-ok="Remove">Remove priest for now</button></form>
                </div>
            <?php endif; ?>

        <?php else: ?>
            <p class="pcx-label">Assigned Priest</p>
            <p class="pcx-priest"><?= $booking && $booking['priest_name'] ? '<span class="rg-avatar ' . avatar_class($booking['priest_name']) . '" aria-hidden="true">' . e(person_initials($booking['priest_name'])) . '</span> ' . e($booking['priest_name']) : 'Not assigned yet' ?></p>

            <?php if ($bStatus === 'proposed'): ?>
                <p class="pcx-note is-wait"><?= ev_icon('clock', 16) ?> <span>Waiting for the priest to say yes<?= $booking['reply_token'] ? ' from the WhatsApp link' : '' ?><?= $booking['priest_user'] ? ($booking['reply_token'] ? ' or' : '') . ' in the app' : '' ?>. This updates by itself.<?= $canEdit ? ' If they told you yes, press Confirm.' : '' ?></span></p>
            <?php elseif ($bStatus === 'accepted'): ?>
                <p class="pcx-note is-ok"><?= ev_icon('check', 16) ?> <span>Confirmed <?= $booking['confirmed_via'] === 'whatsapp' ? ($confirmer ? 'by ' . e($confirmer) : 'by the priest from the WhatsApp link') : 'by the priest in the app' ?>, <?= e(date('j M, g:i A', strtotime($booking['confirmed_at']))) ?>.</span></p>
            <?php elseif ($bStatus === 'completed'): ?>
                <p class="pcx-note is-ok"><?= ev_icon('check', 16) ?> <span>This visit is done.</span></p>
            <?php endif; ?>

            <?php if ($canEdit && $live): ?>
                <div class="pcx-acts">
                    <?php if ($bStatus === 'proposed'): ?>
                        <form method="post" action="<?= e($self) ?>"><?= $csrfField ?><button type="submit" name="action" value="whatsapp_accept" class="pcx-btn is-main"><?= ev_icon('check', 17) ?> Confirm</button></form>
                    <?php elseif (strtotime($booking['starts_at']) <= time()): ?>
                        <form method="post" action="<?= e($self) ?>"><?= $csrfField ?><button type="submit" name="action" value="complete" class="pcx-btn is-main"><?= ev_icon('check', 17) ?> Visit done</button></form>
                    <?php endif; ?>
                    <a class="pcx-btn is-plain" href="<?= e($self) ?>&amp;change=1">Change Priest</a>
                </div>
                <?php if ($bStatus === 'proposed'): ?>
                    <?php if (pw_priest_number($pdo, (int)$booking['priest_id'])): ?>
                        <form method="post" action="<?= e($self) ?>" class="pcx-links" data-whatsapp><?= $csrfField ?><input type="hidden" name="action" value="wa_send"><button type="submit"><?= $booking['reply_token'] ? 'Send the WhatsApp message again' : 'Send on WhatsApp' ?></button></form>
                    <?php else: ?>
                        <p class="pcx-hint">This priest has no WhatsApp number yet. <a href="priests-manage.php#p<?= (int)$booking['priest_id'] ?>">Add it here</a>.</p>
                    <?php endif; ?>
                <?php endif; ?>
            <?php elseif (!$canEdit): ?>
                <p class="pcx-hint">View only. The church&rsquo;s own admin assigns priests.</p>
            <?php endif; ?>
        <?php endif; ?>
    </article>
</main>
<script src="assets/js/wa-send.js?v=<?= @filemtime(__DIR__ . '/assets/js/wa-send.js') ?: 1 ?>"></script>
<script>
(function () {
    var self = <?= json_encode($self) ?>;
    // The button says what will happen for the chosen priest.
    var sel = document.getElementById('pcx-priest');
    if (sel) sel.addEventListener('change', function () {
        var wa = sel.selectedOptions[0].dataset.wa === '1';
        document.querySelector('#pcx-go span').textContent = wa ? 'Assign & WhatsApp' : 'Assign Priest';
        document.getElementById('pcx-nowa').hidden = wa;
    });

    // Waiting for the priest: show the answer as soon as it is in.
    var card = document.querySelector('.pcx-card[data-state]');
    if (card) setInterval(function () {
        if (document.hidden) return;
        fetch(self + '&state=1', { credentials: 'same-origin' }).then(function (r) { return r.json(); })
            .then(function (d) { if (d.state !== card.dataset.state) location.reload(); }).catch(function () {});
    }, 8000);
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
