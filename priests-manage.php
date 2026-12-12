<?php
// Priests & Leave (Church Admin of the parish only):
//   - link a priest to an existing verified parishioner account (so they can sign in, accept / decline, share location)
//   - mark a priest active / inactive for assignments
//   - record leave: overlapping UPCOMING assignments are flagged "Needs Reassignment" at once (completed ones untouched)
//   - see how fresh each priest's shared location is (the exact point is shown to this admin only)
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Priests & Leave');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/priest_helpers.php';
require __DIR__ . '/includes/priest_whatsapp.php';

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
    $go = function (bool $ok, string $msg, string $anchor = '') {
        $_SESSION[$ok ? 'pm_flash' : 'pm_error'] = $msg;
        header('Location: priests-manage.php' . $anchor);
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
        case 'toggle_active':
            $pdo->prepare('UPDATE church_priests SET is_active = 1 - is_active WHERE priest_id = ? AND church_id = ?')->execute([(int)$priest['priest_id'], $churchId]);
            $go(true, $priest['priest_name'] . ($priest['is_active'] ? ' will not be offered for new assignments.' : ' can be given assignments again.'), $anchor);
        case 'add_leave':
            $s = strtotime((string)($_POST['from'] ?? ''));
            $e = strtotime((string)($_POST['to'] ?? ''));
            if (!$s || !$e) $go(false, 'Choose when the leave starts and ends.', $anchor);
            [$ok, $msg] = pa_record_leave($pdo, $priest, $s, $e, (string)($_POST['reason'] ?? ''), $adminId);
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
$leave = $pdo->prepare('SELECT l.* FROM priest_leave l JOIN church_priests p ON p.priest_id = l.priest_id WHERE p.church_id = ? AND l.ends_at > NOW() ORDER BY l.starts_at');
$leave->execute([$churchId]);
$leaveBy = [];
foreach ($leave->fetchAll() as $l) $leaveBy[(int)$l['priest_id']][] = $l;
$linkFor = (int)($_GET['link'] ?? 0);
$linkQ = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);

$pageTitle = 'Priests & Leave';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page pa-page">
    <?php back_button('pastoral-schedule.php', 'Back to the priest schedule'); ?>
    <section class="pa-hero">
        <span class="pa-hero-ico" aria-hidden="true"><?= ev_icon('users', 24) ?></span>
        <div class="pa-hero-text">
            <p class="pa-kicker">Pastoral care</p>
            <h1>Priests &amp; Leave</h1>
            <p class="pa-meta"><span>Link accounts so priests can answer in the app. Leave flags clashing bookings straight away.</span></p>
        </div>
    </section>
    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>

    <?php foreach ($priests as $p): $pid = (int)$p['priest_id']; ?>
        <article class="pa-card pa-priest<?= $p['is_active'] ? '' : ' is-inactive' ?>" id="p<?= $pid ?>">
            <div class="pa-priest-top">
                <span class="rg-avatar <?= avatar_class($p['priest_name']) ?>" aria-hidden="true"><?= e(person_initials($p['priest_name'])) ?></span>
                <div class="pa-priest-t">
                    <h2><?= e($p['priest_name']) ?><?= $p['is_active'] ? '' : ' <span class="pa-status is-off">Not assignable</span>' ?></h2>
                    <p><?= e($p['priest_title'] ?: 'Priest') ?> &middot; <?= $p['user_id'] ? 'Signs in as ' . e($p['user_name']) . ' (' . e($p['user_email']) . ')' : 'No account linked: replies are recorded from WhatsApp' ?></p>
                </div>
                <div class="pa-priest-acts">
                    <form method="post" action="priests-manage.php"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="priest_id" value="<?= $pid ?>">
                        <?php if ($p['user_id']): ?><button type="submit" name="action" value="unlink" class="pa-btn is-sm" data-confirm="Unlink <?= e($p['priest_name']) ?>'s account? They will no longer see their assignments in the app.">Unlink account</button>
                        <?php else: ?><a class="pa-btn is-sm" href="priests-manage.php?link=<?= $pid ?>#p<?= $pid ?>">Link account</a><?php endif; ?>
                        <button type="submit" name="action" value="toggle_active" class="pa-btn is-sm"><?= $p['is_active'] ? 'Set not assignable' : 'Set assignable' ?></button>
                    </form>
                </div>
            </div>

            <?php if ($linkFor === $pid && !$p['user_id']): ?>
                <div class="pa-link">
                    <form method="get" action="priests-manage.php#p<?= $pid ?>" class="pa-wa-row"><input type="hidden" name="link" value="<?= $pid ?>">
                        <input type="search" name="q" value="<?= e($linkQ) ?>" placeholder="Search parishioner accounts by name or email" aria-label="Search accounts"><button type="submit" class="pa-btn is-sm">Search</button></form>
                    <?php foreach ($linkable($linkQ) as $u): ?>
                        <form method="post" action="priests-manage.php" class="pa-link-row"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="link"><input type="hidden" name="priest_id" value="<?= $pid ?>"><input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                            <span><b><?= e($u['user_name']) ?></b> <small><?= e($u['user_email']) ?></small></span><button type="submit" class="pa-btn is-ok is-sm">Link</button></form>
                    <?php endforeach; ?>
                    <p class="pa-sub">Only verified accounts of this parish that are not linked to another priest are listed.</p>
                </div>
            <?php endif; ?>

            <form method="post" action="priests-manage.php" class="pw-num">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="set_whatsapp"><input type="hidden" name="priest_id" value="<?= $pid ?>">
                <label for="wa<?= $pid ?>">WhatsApp number <span class="opt">(assignments are sent here)</span></label>
                <div><input type="tel" id="wa<?= $pid ?>" name="whatsapp" maxlength="20" value="<?= e(pw_show($p['priest_whatsapp'] ?? null)) ?>" placeholder="e.g. 012-345 6789" inputmode="tel"><button type="submit" class="pa-btn is-sm">Save</button></div>
            </form>

            <div class="pa-leave">
                <p class="pa-label">Leave</p>
                <?php foreach ($leaveBy[$pid] ?? [] as $lv): ?>
                    <form method="post" action="priests-manage.php" class="pa-leave-row"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_leave"><input type="hidden" name="priest_id" value="<?= $pid ?>"><input type="hidden" name="leave_id" value="<?= (int)$lv['leave_id'] ?>">
                        <span><?= e(date('D j M, g:i A', strtotime($lv['starts_at'])) . ' – ' . date('D j M, g:i A', strtotime($lv['ends_at']))) ?><?= $lv['reason'] ? ' &middot; ' . e($lv['reason']) : '' ?></span>
                        <button type="submit" class="pa-btn is-sm" data-confirm="Remove this leave?">Remove</button></form>
                <?php endforeach; ?>
                <form method="post" action="priests-manage.php" class="pa-when">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="add_leave"><input type="hidden" name="priest_id" value="<?= $pid ?>">
                    <label>From<input type="datetime-local" name="from" required></label>
                    <label>To<input type="datetime-local" name="to" required></label>
                    <label>Reason <span class="opt">(admin only)</span><input type="text" name="reason" maxlength="150" placeholder="e.g. Annual retreat"></label>
                    <button type="submit" class="pa-btn is-warn">Record leave</button>
                </form>
            </div>
        </article>
    <?php endforeach; ?>
    <?php if (!$priests): ?><p class="ann-empty">No priests yet. Add them on the church information page.</p><?php endif; ?>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
