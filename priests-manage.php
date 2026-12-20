<?php
// Priests & Leave (Church Admin of the parish only), in large print: one card per priest.
//   - send the priest their own page on WhatsApp: they add their leave and download their timetable there (priest-page.php)
//   - record or remove leave: overlapping UPCOMING visits are flagged "Needs Reassignment" at once (completed ones untouched)
//   - more settings: the WhatsApp number, whether the priest is given visits, and an optional website account
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Priests & Leave');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/priest_helpers.php';
require __DIR__ . '/includes/priest_page.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (($_SESSION['role'] ?? '') !== 'church_admin') { header('Location: index.php'); exit; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$st = $pdo->prepare("SELECT church_id FROM admin WHERE admin_id = ? AND admin_role = 'church_admin'");
$st->execute([(int)$_SESSION['user_id']]);
$churchId = (int)$st->fetchColumn();
if (!pa_admin_of($pdo, $churchId)) { header('Location: index.php'); exit; }
$adminId = (int)$_SESSION['user_id'];

/** One priest of THIS parish (IDOR guard). */
$priestOf = function (int $id) use ($pdo, $churchId): ?array {
    $st = $pdo->prepare('SELECT * FROM church_priests WHERE priest_id = ? AND church_id = ?');
    $st->execute([$id, $churchId]);
    return $st->fetch() ?: null;
};
/** Verified parishioners who are not linked to any priest yet (also used to re-check the final save). */
$linkable = function (string $q = '', int $only = 0) use ($pdo, $churchId): array {
    $sql = 'SELECT u.user_id, u.user_name, u.user_email FROM user u WHERE u.user_verified = 1 AND u.church_id = ?
               AND NOT EXISTS (SELECT 1 FROM church_priests p WHERE p.user_id = u.user_id)';
    $args = [$churchId];
    if ($only) { $sql .= ' AND u.user_id = ?'; $args[] = $only; }
    if ($q !== '') { $sql .= ' AND (u.user_name LIKE ? OR u.user_email LIKE ?)'; $like = '%' . addcslashes($q, '%_\\') . '%'; array_push($args, $like, $like); }
    $st = $pdo->prepare($sql . ' ORDER BY u.user_name LIMIT 8');
    $st->execute($args);
    return $st->fetchAll();
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $go = function (bool $ok, string $msg, string $anchor = '', ?string $url = null) {
        $_SESSION[$ok ? 'pm_flash' : 'pm_error'] = $msg;
        if (!empty($_POST['ajax'])) {   // assets/js/wa-send.js
            header('Content-Type: application/json');
            echo json_encode(['ok' => $ok, 'url' => $url]);
            exit;
        }
        header('Location: ' . ($url ?? 'priests-manage.php' . $anchor));
        exit;
    };
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) $go(false, 'Your session expired. Please try again.');
    $action = (string)($_POST['action'] ?? '');

    $priest = $priestOf((int)($_POST['priest_id'] ?? 0));
    if (!$priest) $go(false, 'That priest is not in your parish.');
    $anchor = '#p' . (int)$priest['priest_id'];
    switch ($action) {
        case 'link':
            $uid = (int)($_POST['user_id'] ?? 0);
            if (!$linkable('', $uid)) $go(false, 'Choose a verified parishioner account that is not linked to another priest.', $anchor);
            $pdo->prepare('UPDATE church_priests SET user_id = ? WHERE priest_id = ? AND church_id = ?')->execute([$uid, (int)$priest['priest_id'], $churchId]);
            $go(true, $priest['priest_name'] . ' can now sign in with that account to see and answer their assignments.', $anchor);
        case 'unlink':
            $pdo->prepare('UPDATE church_priests SET user_id = NULL WHERE priest_id = ? AND church_id = ?')->execute([(int)$priest['priest_id'], $churchId]);
            $go(true, $priest['priest_name'] . '\'s account was unlinked. Their access ended immediately.', $anchor);
        case 'set_whatsapp':
            $raw = trim((string)($_POST['whatsapp'] ?? ''));
            $num = pw_number($raw);
            if ($raw !== '' && !$num) $go(false, 'Enter the WhatsApp number with digits only, e.g. 012-345 6789 or +60 12-345 6789.', $anchor);
            $pdo->prepare('UPDATE church_priests SET priest_whatsapp = ? WHERE priest_id = ? AND church_id = ?')->execute([$num, (int)$priest['priest_id'], $churchId]);
            $go(true, $num ? $priest['priest_name'] . '\x27s WhatsApp number was saved. Assignments can now be sent to them on WhatsApp.' : 'WhatsApp number removed.', $anchor);
        case 'send_page':
            $st = $pdo->prepare('SELECT church_name FROM church_info WHERE church_info_id = ?');
            $st->execute([$churchId]);
            [$ok, $url] = pp_message($priest, (string)$st->fetchColumn());
            if (!$ok) $go(false, $url, $anchor);
            $go(true, 'WhatsApp opened with the message for ' . $priest['priest_name'] . '. Press Send there.', $anchor, $url);
        case 'toggle_active':
            $pdo->prepare('UPDATE church_priests SET is_active = 1 - is_active WHERE priest_id = ? AND church_id = ?')->execute([(int)$priest['priest_id'], $churchId]);
            $go(true, $priest['priest_name'] . ($priest['is_active'] ? ' will not be given new visits.' : ' can be given visits again.'), $anchor);
        case 'add_leave':
            $t = pp_leave_times($_POST);
            if (!$t) $go(false, 'Choose the first day and the last day of the leave. The last day cannot be before the first.', $anchor);
            [$ok, $msg] = pa_record_leave($pdo, $priest, $t[0], $t[1], (string)($_POST['reason'] ?? ''), $adminId);
            $go($ok, $msg . ($ok ? ' See the priest schedule.' : ''), $anchor);
        case 'delete_leave':
            $pdo->prepare('DELETE FROM priest_leave WHERE leave_id = ? AND priest_id = ?')->execute([(int)($_POST['leave_id'] ?? 0), (int)$priest['priest_id']]);
            $go(true, 'Leave removed. (Assignments already flagged stay flagged until you reassign or reschedule them.)', $anchor);
    }
    $go(false, 'Unknown action.');
}
$flash = $_SESSION['pm_flash'] ?? null;
$error = $_SESSION['pm_error'] ?? null;
unset($_SESSION['pm_flash'], $_SESSION['pm_error']);

$priests = pa_priests($pdo, $churchId, false);
usort($priests, fn($a, $b) => $b['is_active'] <=> $a['is_active']);   // those who take visits first
$leave = $pdo->prepare('SELECT l.* FROM priest_leave l JOIN church_priests p ON p.priest_id = l.priest_id WHERE p.church_id = ? AND l.ends_at > NOW() ORDER BY l.starts_at');
$leave->execute([$churchId]);
$leaveBy = [];
foreach ($leave->fetchAll() as $l) $leaveBy[(int)$l['priest_id']][] = $l;
$linkFor = (int)($_GET['link'] ?? 0);
$linkQ = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$waIcon = '<svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.1 5.1 0 0 0 1.1 2.7 11.7 11.7 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.1-.3-.2-.5-.3z"/></svg>';
/** The hidden fields every form about one priest needs. */
$hidden = fn(int $pid, string $action = '') => '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '"><input type="hidden" name="priest_id" value="' . $pid . '">' . ($action !== '' ? '<input type="hidden" name="action" value="' . $action . '">' : '');

$pageTitle = 'Priests & Leave';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page pcx ppx is-office">
    <?php back_button('pastoral-schedule.php', 'Back to the priest schedule'); ?>
    <header class="pcx-head">
        <h1>Priests &amp; Leave</h1>
        <p>Send a priest their own page on WhatsApp. There they can add their leave and download their timetable, with no password.</p>
    </header>
    <?php if ($flash): ?><p class="pcx-note is-ok" role="status"><?= ev_icon('check', 22) ?> <span><?= e($flash) ?></span></p><?php endif; ?>
    <?php if ($error): ?><p class="pcx-note is-flag" role="alert"><?= ev_icon('bell', 22) ?> <span><?= e($error) ?></span></p><?php endif; ?>

    <?php foreach ($priests as $p):
        $pid = (int)$p['priest_id'];
        $mine = $leaveBy[$pid] ?? [];
        $awayNow = array_filter($mine, fn($l) => strtotime($l['starts_at']) <= time());
        $num = pw_number($p['priest_whatsapp']);
        [$pill, $pillClass] = !$p['is_active'] ? ['Not taking visits', 'is-off'] : ($awayNow ? ['On leave', 'is-new'] : ['Available', 'is-ok']);
    ?>
        <article class="pcx-card<?= $p['is_active'] ? '' : ' is-inactive' ?>" id="p<?= $pid ?>">
            <div class="ppx-top">
                <span class="rg-avatar <?= avatar_class($p['priest_name']) ?>" aria-hidden="true"><?= e(person_initials($p['priest_name'])) ?></span>
                <div><h2><?= e($p['priest_name']) ?></h2><p><?= e($p['priest_title'] ?: 'Priest') ?></p></div>
                <span class="pcx-pill <?= $pillClass ?>"><?= $pill ?></span>
            </div>

            <?php foreach ($mine as $lv): ?>
                <form method="post" action="priests-manage.php" class="ppx-leave">
                    <?= $hidden($pid, 'delete_leave') ?><input type="hidden" name="leave_id" value="<?= (int)$lv['leave_id'] ?>">
                    <span><b>Leave: <?= e(pp_leave_text($lv)) ?></b><?= $lv['reason'] ? '<br>' . e($lv['reason']) : '' ?><?= $lv['created_by'] === null ? '<br><small>Added by the priest</small>' : '' ?></span>
                    <button type="submit" class="pcx-btn is-plain" data-confirm="Remove this leave of <?= e($p['priest_name']) ?>?" data-confirm-title="Remove this leave?" data-confirm-ok="Yes, remove">Remove</button>
                </form>
            <?php endforeach; ?>

            <?php if ($num): ?>
                <p class="ppx-num"><?= ev_icon('phone', 20) ?> <span>WhatsApp: <b><?= e(pw_show($num)) ?></b></span></p>
                <form method="post" action="priests-manage.php" data-whatsapp="#p<?= $pid ?>" class="ppx-send">
                    <?= $hidden($pid, 'send_page') ?>
                    <button type="submit" class="pcx-btn is-main"><?= $waIcon ?> Send their page on WhatsApp</button>
                </form>
            <?php else: ?>
                <form method="post" action="priests-manage.php" class="ppx-form is-first">
                    <?= $hidden($pid, 'set_whatsapp') ?>
                    <label>WhatsApp number<input type="tel" name="whatsapp" maxlength="20" placeholder="012-345 6789" inputmode="tel" required></label>
                    <button type="submit" class="pcx-btn is-main">Save number</button>
                </form>
            <?php endif; ?>

            <details class="ppx-more">
                <summary><?= ev_icon('calendar', 22) ?> Add leave for this priest</summary>
                <form method="post" action="priests-manage.php" class="ppx-form">
                    <?= $hidden($pid, 'add_leave') ?>
                    <label>First day<input type="date" name="from" required></label>
                    <label>Last day<input type="date" name="to" required></label>
                    <label class="is-wide">Reason <small>(you can leave this empty)</small><input type="text" name="reason" maxlength="150" placeholder="For example: annual retreat"></label>
                    <details class="ppx-times"><summary>Only part of a day?</summary>
                        <label>Starts at<input type="time" name="from_time"></label>
                        <label>Ends at<input type="time" name="to_time"></label>
                    </details>
                    <button type="submit" class="pcx-btn is-main">Save leave</button>
                </form>
            </details>

            <details class="ppx-more"<?= $linkFor === $pid ? ' open' : '' ?>>
                <summary><?= ev_icon('pencil', 22) ?> More settings</summary>
                <?php if ($num): ?>
                    <form method="post" action="priests-manage.php" class="ppx-form">
                        <?= $hidden($pid, 'set_whatsapp') ?>
                        <label class="is-wide">WhatsApp number<input type="tel" name="whatsapp" maxlength="20" value="<?= e(pw_show($num)) ?>" inputmode="tel"></label>
                        <button type="submit" class="pcx-btn is-plain">Save number</button>
                        <p class="pcx-hint">Changing the number also stops the links sent to the old one.</p>
                    </form>
                <?php endif; ?>
                <form method="post" action="priests-manage.php" class="ppx-set">
                    <?= $hidden($pid) ?>
                    <p><b>Visits.</b> <?= $p['is_active'] ? 'This priest can be given visits.' : 'This priest is not offered for visits.' ?></p>
                    <button type="submit" name="action" value="toggle_active" class="pcx-btn is-plain"><?= $p['is_active'] ? 'Stop giving visits' : 'Start giving visits' ?></button>
                </form>
                <form method="post" action="priests-manage.php" class="ppx-set">
                    <?= $hidden($pid) ?>
                    <p><b>Website account (optional).</b> <?= $p['user_id'] ? 'Signs in as ' . e($p['user_name']) . ' (' . e($p['user_email']) . ').' : 'None. The priest answers on WhatsApp.' ?></p>
                    <?php if ($p['user_id']): ?><button type="submit" name="action" value="unlink" class="pcx-btn is-plain" data-confirm="<?= e($p['priest_name']) ?> will no longer see their visits when signed in on the website." data-confirm-title="Remove this account?" data-confirm-ok="Yes, remove">Remove account</button>
                    <?php elseif ($linkFor !== $pid): ?><a class="pcx-btn is-plain" href="priests-manage.php?link=<?= $pid ?>#p<?= $pid ?>">Choose an account</a><?php endif; ?>
                </form>
                <?php if ($linkFor === $pid && !$p['user_id']): ?>
                    <form method="get" action="priests-manage.php#p<?= $pid ?>" class="ppx-form"><input type="hidden" name="link" value="<?= $pid ?>">
                        <label class="is-wide">Find the priest&rsquo;s account<input type="search" name="q" value="<?= e($linkQ) ?>" placeholder="Name or email"></label>
                        <button type="submit" class="pcx-btn is-plain">Search</button>
                        <p class="pcx-hint">Only verified accounts of this parish that no other priest uses are listed.</p></form>
                    <?php foreach ($linkable($linkQ) as $u): ?>
                        <form method="post" action="priests-manage.php" class="ppx-set"><?= $hidden($pid, 'link') ?><input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                            <p><b><?= e($u['user_name']) ?></b><br><?= e($u['user_email']) ?></p><button type="submit" class="pcx-btn is-plain">Use this account</button></form>
                    <?php endforeach; ?>
                <?php endif; ?>
            </details>
        </article>
    <?php endforeach; ?>
    <?php if (!$priests): ?><p class="ann-empty">No priests yet. Add them on the church information page.</p><?php endif; ?>
</main>
<script src="assets/js/wa-send.js?v=<?= @filemtime(__DIR__ . '/assets/js/wa-send.js') ?: 1 ?>"></script>
<script>
document.querySelectorAll('.ppx-form input[name=from]').forEach(function (from) {
    from.addEventListener('change', function () { var to = from.form.to; to.min = from.value; if (!to.value || to.value < from.value) to.value = from.value; });
});
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
