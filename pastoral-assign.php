<?php
// Assignment screen for ONE pastoral request (house blessing, sick visit, funeral, counselling): choose a priest and
// a time from the verified list, record a WhatsApp reply.
// Church Admin of the request's parish: everything. Super Admin: view only. Everyone else: turned away.
// Every save re-runs the same server-side checks (leave, overlapping bookings), whatever the form or the assistant said.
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
$ref = pc_ref($id);
$point = pa_request_point($req);   // exact place: used here on the server only
$booking = pa_request_booking($pdo, $id);

// ---- Changes ------------------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $go = function (bool $ok, string $msg) use ($self) {
        $_SESSION[$ok ? 'assign_flash' : 'assign_error'] = $msg;
        header('Location: ' . $self);
        exit;
    };
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) $go(false, 'Your session expired. Please try again.');
    if (!$canEdit) $go(false, 'Only the Church Admin of ' . $req['church_name'] . ' can change assignments.');
    $adminId = (int)$_SESSION['user_id'];
    $s = strtotime((string)($_POST['date'] ?? '') . ' ' . (string)($_POST['start'] ?? ''));
    $len = max(15, min(480, (int)($_POST['minutes'] ?? 60)));

    if ($action === 'assign') {
        if (!$s) $go(false, 'Choose the date and time.');
        [$ok, $msg] = pa_assign_request($pdo, $req, (int)($_POST['priest_id'] ?? 0), $s, $s + $len * 60, $adminId);
        $go($ok, $msg);
    }
    if ($action === 'wa_send') {
        // A fresh answer link, then straight into the office's own WhatsApp with the message written (includes/priest_whatsapp.php)
        $dets = json_decode((string)$req['details'], true) ?: [];
        $pf = PA_SERVICES[$req['service']][2];
        [$ok, $url] = $booking ? pw_prepare($pdo, $booking, $req, $pf ? (string)($dets[$pf] ?? '') : 'Church office', $adminId) : [false, 'There is no booking to send.'];
        if (!$ok) $go(false, $url);
        header('Location: ' . $url);
        exit;
    }
    if (in_array($action, ['whatsapp_accept', 'whatsapp_decline', 'complete'], true)) {
        $a = $booking ? pa_find($pdo, (int)$booking['assignment_id']) : null;
        if (!$a || (int)$a['church_id'] !== $churchId) $go(false, 'There is no assignment to update.');
        if ($action === 'complete') [$ok, $msg] = pa_complete($pdo, $a, 'admin', $adminId);
        else [$ok, $msg] = pa_record_whatsapp($pdo, $a, $action === 'whatsapp_accept' ? 'accept' : 'decline', $adminId, (string)($_POST['note'] ?? ''));
        $go($ok, $msg);
    }
    $go(false, 'Unknown action.');
}
$flash = $_SESSION['assign_flash'] ?? null;
$error = $_SESSION['assign_error'] ?? null;
unset($_SESSION['assign_flash'], $_SESSION['assign_error']);

// ---- The time being looked at: from the assistant's link, else the booking, else what the requester asked for ----
$len = PA_SERVICES[$req['service']][1];
$ws = null;
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) && preg_match('/^\d{2}:\d{2}$/', (string)($_GET['start'] ?? ''))) {
    $ws = strtotime($_GET['date'] . ' ' . $_GET['start']);
    if (!empty($_GET['minutes'])) $len = max(15, min(480, (int)$_GET['minutes']));
} elseif ($booking && $booking['status'] !== 'completed') {
    $ws = strtotime($booking['starts_at']);
    $len = (int)((strtotime($booking['ends_at']) - $ws) / 60);
} elseif ($w = pa_request_window($req)) {
    $ws = max($w[0], time() + 15 * 60 - (time() % 900));
}
$ws ??= strtotime(date('Y-m-d H:00', strtotime('+1 hour')));
$we = $ws + $len * 60;
$exclude = $booking ? (int)$booking['assignment_id'] : 0;
$candidates = pa_candidates($pdo, $churchId, $ws, $we, $point, $exclude);
$suggest = pa_suggest($candidates);
$preselect = (int)($_GET['priest'] ?? ($booking ? $booking['priest_id'] : 0)) ?: (int)($suggest['priest_id'] ?? 0);
$details = json_decode((string)$req['details'], true) ?: [];
$placeText = ($f = PA_SERVICES[$req['service']][2]) ? (string)($details[$f] ?? '') : 'Church office';
$requested = pa_request_window($req);
$confirmer = null;
if ($booking && $booking['confirmed_via'] === 'whatsapp' && $booking['confirmed_by']) {
    $c = $pdo->prepare('SELECT admin_name FROM admin WHERE admin_id = ?');
    $c->execute([(int)$booking['confirmed_by']]);
    $confirmer = $c->fetchColumn() ?: 'an admin';
}

$pageTitle = 'Assign a Priest';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';

// The priests in the order the admin needs them: the best choice first, then the other free ones; busy ones apart.
$free = array_values(array_filter($candidates, fn($c) => $c['available']));
$busy = array_values(array_filter($candidates, fn($c) => !$c['available']));
if ($suggest) usort($free, fn($a, $b) => ($b['priest_id'] === $suggest['priest_id']) <=> ($a['priest_id'] === $suggest['priest_id']));
$open = !$booking || in_array($booking['status'], ['proposed', 'needs_reassignment', 'cancelled'], true);
$step = !$booking ? 1 : ($booking['status'] === 'needs_reassignment' ? 1 : ($booking['status'] === 'proposed' ? 2 : 3));
$lengths = array_unique(array_merge([30, 45, 60, 90, 120, 180], [(int)$len]));
sort($lengths);
$svcIcon = ['house_blessing' => 'church', 'sick_visit' => 'user', 'funeral_assistance' => 'calendar', 'counselling' => 'chat'][$req['service']] ?? 'user';
?>
<main class="sx-page pa-page pax">
    <?php back_button('pastoral-schedule.php', 'Back to the priest schedule'); ?>
    <header class="rgx-head pax-head">
        <span class="srx-head-ico" aria-hidden="true"><?= ev_icon($svcIcon, 26) ?></span>
        <div class="rgx-title">
            <span class="rgx-kicker">Assign a priest &middot; <?= e($ref) ?></span>
            <h1><?= e(pa_service_label($req['service'])) ?></h1>
            <p class="rgx-facts">
                <span><?= ev_icon('clock', 14) ?> Asked for: <b><?= $requested ? e(pa_time_text($requested[0], $requested[1])) : 'no time given' ?></b></span>
                <span><?= ev_icon('pin', 14) ?> <?= e($placeText !== '' ? mb_strimwidth($placeText, 0, 70, '…') : 'No place given') ?></span>
                <span><?= ev_icon('user', 14) ?> <?= e($req['user_name']) ?></span>
            </p>
        </div>
        <nav class="rgx-links" aria-label="Request"><a href="pastoral-manage.php?id=<?= $id ?>"><?= ev_icon('file', 14) ?> Full request</a></nav>
    </header>

    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if (!$canEdit): ?><p class="chat-tip"><?= ev_icon('shield', 15) ?> <span><b>View only.</b> Only the parish's Church Admin can assign priests.</span></p><?php endif; ?>

    <!-- Where this request is in the process -->
    <ol class="pax-steps" aria-label="Progress">
        <li class="<?= $step > 1 ? 'is-done' : 'is-now' ?>"><span>1</span> Choose a time &amp; priest</li>
        <li class="<?= $step > 2 ? 'is-done' : ($step === 2 ? 'is-now' : '') ?>"><span>2</span> Priest says yes</li>
        <li class="<?= $booking && $booking['status'] === 'completed' ? 'is-done' : ($step === 3 ? 'is-now' : '') ?>"><span>3</span> Visit done</li>
    </ol>

    <?php if ($booking): [$bl, $bc] = PA_STATUS[$booking['status']] ?? ['', '']; $flag = $booking['status'] === 'needs_reassignment'; ?>
        <section class="pax-booking <?= e($bc) ?>" aria-label="Current booking">
            <span class="rg-avatar <?= avatar_class((string)$booking['priest_name']) ?>" aria-hidden="true"><?= e(person_initials((string)($booking['priest_name'] ?: '?'))) ?></span>
            <div class="pax-booking-t">
                <small>Booked &middot; <span class="pa-status <?= e($bc) ?>"><?= e($bl) ?></span></small>
                <b><?= e($booking['priest_name'] ?: 'No priest') ?></b>
                <span><?= ev_icon('clock', 13) ?> <?= e(pa_time_text(strtotime($booking['starts_at']), strtotime($booking['ends_at']))) ?></span>
                <?php if ($flag): ?>
                    <p class="pax-why"><?= ev_icon('bell', 14) ?> <?= $booking['flag_reason'] === 'leave' ? 'This priest is on leave at that time.' : 'This priest said no' . ($booking['response_note'] ? ': &ldquo;' . e($booking['response_note']) . '&rdquo;' : '') . '.' ?> Choose someone else below.</p>
                <?php elseif ($booking['status'] === 'accepted'): ?>
                    <p class="pax-ok"><?= ev_icon('check', 14) ?> Confirmed <?= $booking['confirmed_via'] === 'whatsapp' ? ($booking['confirmed_by'] ? 'on WhatsApp (recorded by ' . e($confirmer) . ')' : 'by the priest from the WhatsApp link') : 'by the priest in the app' ?>, <?= e(date('j M, g:i A', strtotime($booking['confirmed_at']))) ?>.</p>
                <?php elseif ($booking['status'] === 'proposed'): ?>
                    <p class="pax-wait"><?= ev_icon('clock', 14) ?> Waiting for <?= e($booking['priest_name']) ?> to say yes<?= $booking['priest_user'] ? ' in the app' : '' ?><?= !empty($booking['reply_token']) ? ' or from the WhatsApp link (it updates here by itself)' : '' ?>. If they answer you by phone instead, press the matching button.</p>
                <?php endif; ?>
                <?php if ($canEdit && in_array($booking['status'], ['proposed', 'accepted'], true)):
                    $waNum = pw_priest_number($pdo, (int)$booking['priest_id']); $waSent = !empty($booking['reply_token']); ?>
                    <?php if ($waNum): ?>
                        <form method="post" action="<?= e($self) ?>" target="_blank" class="pax-wa">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="wa_send">
                            <button type="submit" class="pax-wa-btn" <?= $waSent ? 'data-confirm="Send again? The link in the earlier message will stop working."' : '' ?>><svg width="17" height="17" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.1 5.1 0 0 0 1.1 2.7 11.7 11.7 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.1-.3-.2-.5-.3z"/></svg> <?= $waSent ? 'Send on WhatsApp again' : 'Send on WhatsApp' ?></button>
                            <small><?= $waSent ? 'Sent. ' : '' ?>Opens your WhatsApp with the message to <?= e(pw_show($waNum)) ?>. Fr. taps Yes or No in it.</small>
                        </form>
                    <?php else: ?>
                        <p class="pax-sub"><?= ev_icon('phone', 13) ?> To send this on WhatsApp, add <?= e($booking['priest_name']) ?>&rsquo;s WhatsApp number on <a href="priests-manage.php#p<?= (int)$booking['priest_id'] ?>">Priests &amp; leave</a>.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if ($canEdit && in_array($booking['status'], ['proposed', 'accepted'], true)): ?>
                <form method="post" action="<?= e($self) ?>" class="pax-reply">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="note" value="" id="pax-note">
                    <?php if ($booking['status'] === 'proposed'): ?>
                        <button type="submit" name="action" value="whatsapp_accept" class="ctx-btn is-main pax-yes" data-note="Priest said yes"><?= ev_icon('check', 14) ?> Priest said yes</button>
                    <?php endif; ?>
                    <?php if ($booking['status'] === 'accepted' && strtotime($booking['starts_at']) <= time()): ?>
                        <button type="submit" name="action" value="complete" class="ctx-btn is-main"><?= ev_icon('check', 14) ?> Visit done</button>
                    <?php endif; ?>
                    <button type="submit" name="action" value="whatsapp_decline" class="ctx-btn is-danger" data-confirm="Record that the priest said no? You can then choose another priest." data-note="Priest said no"><?= $booking['status'] === 'accepted' ? 'Priest can no longer go' : 'Priest said no' ?></button>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($open): ?>
        <section class="ctx-card pax-find" id="find">
            <h2 class="pax-h2"><?= $booking ? 'Choose another priest or time' : 'When should the priest go?' ?></h2>

            <form method="get" action="pastoral-assign.php" class="pax-when" id="pax-when">
                <input type="hidden" name="id" value="<?= $id ?>">
                <?php if ($requested && $requested[0] > time() && date('Y-m-d H:i', $requested[0]) !== date('Y-m-d H:i', $ws)): ?>
                    <a class="pax-asked" href="pastoral-assign.php?id=<?= $id ?>&amp;date=<?= e(date('Y-m-d', $requested[0])) ?>&amp;start=<?= e(date('H:i', $requested[0])) ?>&amp;minutes=<?= (int)$len ?>"><?= ev_icon('clock', 13) ?> Use the time they asked for: <?= e(date('D j M, g:i A', $requested[0])) ?></a>
                <?php endif; ?>
                <label>Date<input type="date" name="date" value="<?= e(date('Y-m-d', $ws)) ?>" min="<?= e(date('Y-m-d')) ?>" required></label>
                <label>Time<input type="time" name="start" value="<?= e(date('H:i', $ws)) ?>" step="900" required></label>
                <label>How long<select name="minutes"><?php foreach ($lengths as $m): ?><option value="<?= $m ?>" <?= $m === (int)$len ? 'selected' : '' ?>><?= $m < 60 ? $m . ' min' : ($m % 60 ? floor($m / 60) . ' h ' . ($m % 60) . ' min' : ($m / 60) . ' hour' . ($m > 60 ? 's' : '')) ?></option><?php endforeach; ?></select></label>
                <noscript><button type="submit" class="ctx-btn">Show free priests</button></noscript>
                <span class="pax-loading" id="pax-loading" hidden>Checking who is free&hellip;</span>
            </form>

            <form method="post" action="<?= e($self) ?>" class="pax-pick" id="pax-pick">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="assign">
                <input type="hidden" name="date" value="<?= e(date('Y-m-d', $ws)) ?>"><input type="hidden" name="start" value="<?= e(date('H:i', $ws)) ?>"><input type="hidden" name="minutes" value="<?= (int)$len ?>">

                <h3 class="pax-h3"><?= count($free) ?> priest<?= count($free) === 1 ? ' is' : 's are' ?> free <?= e(pa_time_text($ws, $we)) ?></h3>
                <?php if (!$candidates): ?>
                    <p class="cpx-empty">No priests yet. Add them on <a href="priests-manage.php">Priests &amp; leave</a>.</p>
                <?php elseif (!$free): ?>
                    <p class="pax-none"><?= ev_icon('bell', 15) ?> Nobody is free at this time. Try another time above.</p>
                <?php endif; ?>
                <div class="pax-cands">
                    <?php foreach ($free as $i => $c): $isSug = $suggest && $c['priest_id'] === $suggest['priest_id']; $isCur = $booking && (int)$booking['priest_id'] === $c['priest_id']; ?>
                        <label class="pax-cand<?= $isSug ? ' is-sug' : '' ?>">
                            <input type="radio" name="priest_id" value="<?= $c['priest_id'] ?>" data-name="<?= e($c['name']) ?>" <?= $c['priest_id'] === $preselect ? 'checked' : '' ?>>
                            <span class="rg-avatar <?= avatar_class($c['name']) ?>" aria-hidden="true"><?= e(person_initials($c['name'])) ?></span>
                            <span class="pax-cand-t">
                                <b><?= e($c['name']) ?><?= $isSug ? ' <span class="pax-best">Best choice</span>' : '' ?><?= $isCur ? ' <span class="pax-cur">Booked now</span>' : '' ?></b>
                                <small>
                                    <span class="is-free"><?= ev_icon('check', 12) ?> Free</span>
                                    <?php if ($point && $c['distance_m'] !== null): ?><span><?= ev_icon('pin', 12) ?> <?= e(pa_dist_text($c['distance_m'])) ?> away</span><?php elseif ($point): ?><span class="is-unknown"><?= ev_icon('pin', 12) ?> <?= e(pa_loc_text($c)) ?></span><?php endif; ?>
                                    <span><?= $c['linked'] ? ev_icon('phone', 12) . ' Answers in the app' : ev_icon('chat', 12) . ' Contact by WhatsApp' ?></span>
                                </small>
                            </span>
                            <span class="pax-radio" aria-hidden="true"><?= ev_icon('check', 13) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php if ($busy): ?>
                    <details class="pax-busy">
                        <summary>Not free at this time (<?= count($busy) ?>)</summary>
                        <ul><?php foreach ($busy as $c): ?><li><span class="rg-avatar sm <?= avatar_class($c['name']) ?>" aria-hidden="true"><?= e(person_initials($c['name'])) ?></span><b><?= e($c['name']) ?></b><small><?= e($c['reason']) ?></small></li><?php endforeach; ?></ul>
                    </details>
                <?php endif; ?>

                <?php if ($canEdit && $free): ?>
                    <div class="efx-bar pax-bar">
                        <p id="pax-summary"><?= ev_icon('user', 14) ?> <span>Choose a priest above.</span></p>
                        <div><button type="submit" class="efx-save" id="pax-go" disabled><?= ev_icon('check', 15) ?> <?= $booking ? 'Change to this priest' : 'Assign priest' ?></button></div>
                    </div>
                    <p class="pax-after"><?= ev_icon('info', 13) ?> The priest is asked to say yes (in the app, or you tell them on WhatsApp). The request shows as <b>Awaiting priest</b> until they do.</p>
                <?php endif; ?>
            </form>
        </section>
    <?php endif; ?>
</main>
<script>
(function () {
    // Changing the time shows who is free straight away (no extra button).
    var when = document.getElementById('pax-when'), t;
    if (when) when.addEventListener('change', function () { clearTimeout(t); t = setTimeout(function () { document.getElementById('pax-loading').hidden = false; when.submit(); }, 350); });

    // The bottom bar says exactly what will be saved.
    var pick = document.getElementById('pax-pick'), go = document.getElementById('pax-go'), sum = document.getElementById('pax-summary');
    var when_text = <?= json_encode(pa_time_text($ws, $we)) ?>;
    function upd() {
        var r = pick && pick.querySelector('input[name="priest_id"]:checked');
        if (!go) return;
        go.disabled = !r;
        sum.querySelector('span').textContent = r ? r.dataset.name + ' · ' + when_text : 'Choose a priest above.';
    }
    if (pick) pick.addEventListener('change', upd);
    upd();

    // The reply buttons leave a short note in the history.
    document.querySelectorAll('.pax-reply [data-note]').forEach(function (b) { b.addEventListener('click', function () { document.getElementById('pax-note').value = b.dataset.note + ' (recorded by the office)'; }); });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
