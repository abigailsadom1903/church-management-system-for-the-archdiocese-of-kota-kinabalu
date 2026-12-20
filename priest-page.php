<?php
// A priest's own page, opened from the private link in a WhatsApp message (includes/priest_page.php): download the
// timetable, see the visits, add or remove leave. No sign-in; only that priest's own records can be seen or changed.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/priest_page.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');   // the link must not leak to other sites
header('Cache-Control: no-store');
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

$key = (string)($_GET['k'] ?? $_POST['k'] ?? '');
$me = pp_find($pdo, $key);
$pid = $me ? (int)$me['priest_id'] : 0;
$visits = $me ? pp_visits($pdo, $pid) : [];
$self = 'priest-page.php?k=' . urlencode($key);

if ($me && isset($_GET['pdf'])) {
    $pdf = pp_timetable_pdf($me, $visits, pp_leave($pdo, $pid));
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="Timetable ' . trim(preg_replace('/[^A-Za-z0-9 ]+/', '', $me['priest_name'])) . ' ' . date('Y-m-d') . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

$error = null;
$clash = [];   // visits inside the leave being added: shown first, saved only after a second "yes"
$form = ['from' => '', 'to' => '', 'reason' => ''];
if ($me && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $done = function (string $msg) use ($self) { $_SESSION['ppage_flash'] = $msg; header('Location: ' . $self . '#leave'); exit; };
    $action = (string)($_POST['action'] ?? '');
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'The page was open too long. Please press the button again.';
    } elseif ($action === 'remove_leave') {
        $st = $pdo->prepare('DELETE FROM priest_leave WHERE leave_id = ? AND priest_id = ? AND ends_at > NOW()');
        $st->execute([(int)($_POST['leave_id'] ?? 0), $pid]);
        $done($st->rowCount() ? 'Your leave was removed.' : 'That leave was already removed.');
    } elseif ($action === 'add_leave') {
        foreach ($form as $k => $_) $form[$k] = mb_substr(trim((string)($_POST[$k] ?? '')), 0, 150);
        $t = pp_leave_times($form);   // whole days
        $mine = pp_leave($pdo, $pid);
        if (!$t) $error = 'Please choose the first day and the last day. The last day cannot be before the first day.';
        elseif ($t[0] < strtotime('today')) $error = 'Please choose today or a later day.';
        elseif ($t[1] > strtotime('+1 year')) $error = 'Please choose dates within one year.';
        elseif (array_filter($mine, fn($l) => strtotime($l['starts_at']) <= $t[0] && strtotime($l['ends_at']) >= $t[1])) $error = 'You are already on leave for those days.';
        elseif (count($mine) >= 20) $error = 'You already have many leave dates. Please contact the parish office.';
        else {
            $clash = array_filter($visits, fn($a) => strtotime($a['starts_at']) < $t[1] && strtotime($a['ends_at']) > $t[0]);
            if (!$clash || ($_POST['sure'] ?? '') === '1') {
                [$ok, $msg] = pa_record_leave($pdo, $me, $t[0], $t[1], $form['reason'], null);
                if ($ok) $done('Your leave is saved: ' . pp_leave_text(['starts_at' => date('Y-m-d H:i:s', $t[0]), 'ends_at' => date('Y-m-d H:i:s', $t[1])]) . '.' . ($clash ? ' The parish office will find another priest for your visits on those days.' : ''));
                $error = $msg;
            }
        }
    }
}
$leave = $me ? pp_leave($pdo, $pid) : [];
$flash = $_SESSION['ppage_flash'] ?? null;
unset($_SESSION['ppage_flash']);

$pageTitle = 'My timetable and leave';
$activeNav = '';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page pcx ppx is-own">
    <?php if (!$me): ?>
        <div class="pcx-card">
            <h1 class="ppx-off">This link no longer works</h1>
            <p>Please ask the parish office to send you a new one on WhatsApp.</p>
        </div>
    <?php else: ?>
    <div class="pcx-card">
        <header class="pcx-head"><h1><?= e($me['priest_name']) ?></h1><p><?= e($me['church_name']) ?></p></header>
        <?php if ($flash): ?><p class="pcx-note is-ok" role="status"><?= ev_icon('check', 22) ?> <span><?= e($flash) ?></span></p><?php endif; ?>
        <?php if ($error): ?><p class="pcx-note is-flag" role="alert"><?= ev_icon('bell', 22) ?> <span><?= e($error) ?></span></p><?php endif; ?>

        <?php if ($clash): ?>
            <section class="ppx-clash" role="alert">
                <h2>You have <?= count($clash) === 1 ? 'a visit' : count($clash) . ' visits' ?> on those days</h2>
                <ul><?php foreach ($clash as $a): ?><li><b><?= e(pa_service_label($a['service'])) ?></b>, <?= e(pa_time_text(strtotime($a['starts_at']), strtotime($a['ends_at']))) ?></li><?php endforeach; ?></ul>
                <p>If you take this leave, the parish office will find another priest.</p>
                <form method="post" action="<?= e($self) ?>">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="add_leave"><input type="hidden" name="sure" value="1">
                    <?php foreach ($form as $k => $v): ?><input type="hidden" name="<?= $k ?>" value="<?= e($v) ?>"><?php endforeach; ?>
                    <button type="submit" class="pcx-btn is-main">Yes, save my leave</button>
                    <a class="pcx-btn is-plain" href="<?= e($self) ?>">No, go back</a>
                </form>
            </section>
        <?php else: ?>
            <div class="ppx-go">
                <a class="pcx-btn is-main" href="<?= e($self) ?>&amp;pdf=1"><?= ev_icon('download', 22) ?> Download my timetable</a>
                <a class="pcx-btn is-plain" href="#leave"><?= ev_icon('calendar', 22) ?> Add my leave</a>
            </div>
        <?php endif; ?>

        <section class="ppx-visits">
        <h2 class="ppx-h"><?= ev_icon('clock', 24) ?> My visits</h2>
        <?php foreach ($visits as $a): $s = strtotime($a['starts_at']); ?>
            <div class="ppx-item">
                <p class="ppx-when"><?= e(date('l, j F Y', $s)) ?></p>
                <p class="ppx-time"><?= e(date('g:i A', $s) . ' to ' . date('g:i A', strtotime($a['ends_at']))) ?></p>
                <p><b><?= e(pa_service_label($a['service'])) ?></b> <span class="pcx-pill <?= $a['status'] === 'accepted' ? 'is-ok' : 'is-new' ?>"><?= $a['status'] === 'accepted' ? 'Confirmed' : 'Not answered yet' ?></span></p>
                <?php if ($a['place'] !== ''): ?><p class="ppx-place"><?= ev_icon('pin', 20) ?> <span><?= nl2br(e($a['place'])) ?><?php if ($a['lat'] !== null && $a['lng'] !== null): ?><br><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($a['lat'] . ',' . $a['lng'])) ?>" target="_blank" rel="noopener noreferrer">Open the map</a><?php endif; ?></span></p><?php endif; ?>
                <?php if ($a['status'] === 'proposed'): ?><p class="pcx-hint">Please answer Yes or No from the WhatsApp message for this visit.</p><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if (!$visits): ?><p>You have no visits at the moment.</p><?php endif; ?>
        </section>

        <section id="leave">
            <h2 class="ppx-h"><?= ev_icon('calendar', 24) ?> My leave</h2>
            <?php foreach ($leave as $l): ?>
                <form method="post" action="<?= e($self) ?>" class="ppx-leave">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="remove_leave"><input type="hidden" name="leave_id" value="<?= (int)$l['leave_id'] ?>">
                    <span><b><?= e(pp_leave_text($l)) ?></b><?= $l['reason'] ? '<br>' . e($l['reason']) : '' ?></span>
                    <button type="submit" class="pcx-btn is-plain" data-confirm="Remove your leave on <?= e(pp_leave_text($l)) ?>?" data-confirm-title="Remove this leave?" data-confirm-ok="Yes, remove">Remove</button>
                </form>
            <?php endforeach; ?>
            <?php if (!$leave): ?><p>You have no leave saved.</p><?php endif; ?>

            <?php if (!$clash): ?>
                <form method="post" action="<?= e($self) ?>" class="ppx-form">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="add_leave">
                    <h3>Add leave</h3>
                    <label>First day<input type="date" name="from" value="<?= e($form['from']) ?>" min="<?= e(date('Y-m-d')) ?>" required></label>
                    <label>Last day<input type="date" name="to" value="<?= e($form['to']) ?>" min="<?= e(date('Y-m-d')) ?>" required></label>
                    <label>Reason <small>(you can leave this empty)</small><input type="text" name="reason" value="<?= e($form['reason']) ?>" maxlength="150" placeholder="For example: annual retreat"></label>
                    <button type="submit" class="pcx-btn is-main">Save my leave</button>
                </form>
            <?php endif; ?>
        </section>
    </div>
    <p class="ppx-foot">This page is only for you. Please do not share the link.</p>
    <?php endif; ?>
</main>
<script>
// Choosing the first day moves the last day along with it.
(function () {
    var f = document.querySelector('.ppx-form');
    if (f) f.from.addEventListener('change', function () { f.to.min = f.from.value; if (!f.to.value || f.to.value < f.from.value) f.to.value = f.from.value; });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
