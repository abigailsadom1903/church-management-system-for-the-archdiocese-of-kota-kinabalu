<?php
// The page a priest opens from the WhatsApp message (includes/priest_whatsapp.php): one booking, and two buttons.
// No sign-in: the secret link is the key. Opening the page changes nothing (WhatsApp previews open links too);
// only pressing a button answers.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/priest_page.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');   // the link must not leak to other sites
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$a = pw_find_by_token($pdo, $token);
$done = null;
$fail = null;

if ($a && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $fail = 'The page was open too long. Please press the button again.';
    } else {
        [$ok, $msg] = pw_answer($pdo, $a, (string)($_POST['answer'] ?? ''), (string)($_POST['note'] ?? ''));
        $ok ? $done = [$_POST['answer'] === 'yes', $msg] : $fail = $msg;
        $a = pw_find_by_token($pdo, $token) ?: $a;   // after a "no" the link no longer works; keep the details on screen
    }
}

$details = $a ? (json_decode((string)$a['details'], true) ?: []) : [];
$placeField = $a ? (PA_SERVICES[$a['req_service']][2] ?? null) : null;
$place = $placeField ? (string)($details[$placeField] ?? '') : ($a ? 'The church office' : '');

// Their own page (timetable and leave), for the priest this booking is for.
$ownPage = null;
if ($a) {
    $st = $pdo->prepare('SELECT * FROM church_priests WHERE priest_id = ?');
    $st->execute([(int)$a['priest_id']]);
    if (($p = $st->fetch()) && pw_number($p['priest_whatsapp'])) $ownPage = 'priest-page.php?k=' . pp_token($p);
}

$pageTitle = 'Your answer';
$activeNav = '';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page prx">
    <?php if (!$a): ?>
        <section class="prx-card is-off">
            <span class="prx-ico" aria-hidden="true"><?= ev_icon('clock', 26) ?></span>
            <h1>This link no longer works</h1>
            <p>It may have been replaced by a newer message, or the visit has already passed. Please contact the parish office if you need to change anything.</p>
        </section>
    <?php else: $when = pa_time_text(strtotime($a['starts_at']), strtotime($a['ends_at'])); ?>
        <section class="prx-card<?= $done ? ($done[0] ? ' is-yes' : ' is-no') : '' ?>">
            <p class="prx-k"><?= e($a['church_name']) ?> &middot; <?= e(pc_ref((int)$a['req_id'])) ?></p>
            <h1><?= $done ? ($done[0] ? 'Thank you, Father' : 'Thank you for telling us') : 'Can you go, ' . e($a['priest_name']) . '?' ?></h1>
            <?php if ($done): ?><p class="prx-msg" role="status"><?= e($done[1]) ?></p><?php endif; ?>
            <?php if ($fail): ?><p class="prx-err" role="alert"><?= e($fail) ?></p><?php endif; ?>

            <dl class="prx-facts">
                <div><dt><?= ev_icon('user', 15) ?> What</dt><dd><?= e(pa_service_label($a['req_service'])) ?></dd></div>
                <div><dt><?= ev_icon('clock', 15) ?> When</dt><dd><?= e($when) ?></dd></div>
                <?php if ($place !== ''): ?><div><dt><?= ev_icon('pin', 15) ?> Where</dt><dd><?= nl2br(e($place)) ?><?php if (!empty($a['lat']) && !empty($a['lng'])): ?><br><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($a['lat'] . ',' . $a['lng'])) ?>" target="_blank" rel="noopener">Open in Google Maps</a><?php endif; ?></dd></div><?php endif; ?>
            </dl>

            <?php if (!$done): ?>
                <?php if ($a['status'] === 'proposed' || ($a['status'] === 'accepted' && !$done)): ?>
                    <form method="post" action="priest-reply.php" class="prx-form">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="t" value="<?= e($token) ?>">
                        <?php if ($a['status'] === 'proposed'): ?>
                            <button type="submit" name="answer" value="yes" class="prx-yes"><?= ev_icon('check', 18) ?> Yes, I can go</button>
                        <?php else: ?>
                            <p class="prx-msg"><?= ev_icon('check', 15) ?> You said yes. If something has changed, you can still tell us below.</p>
                        <?php endif; ?>
                        <details class="prx-no-box"<?= $a['status'] === 'accepted' ? ' open' : '' ?>>
                            <summary><?= $a['status'] === 'accepted' ? 'I can no longer go' : 'No, I can\'t go' ?></summary>
                            <label for="prx-note">Reason <span>(optional, for the parish office)</span></label>
                            <input type="text" id="prx-note" name="note" maxlength="200" placeholder="e.g. I am away that day">
                            <button type="submit" name="answer" value="no" class="prx-no">Send &ldquo;No&rdquo;</button>
                        </details>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php if ($ownPage): ?><a class="prx-own" href="<?= e($ownPage) ?>"><?= ev_icon('calendar', 20) ?> My timetable and leave</a><?php endif; ?>
        <p class="prx-foot">Only you received this link. You can close this page after answering.</p>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
