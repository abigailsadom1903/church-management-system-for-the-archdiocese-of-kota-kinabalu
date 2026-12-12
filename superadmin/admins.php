<?php
// Super Admin: every admin account. Add a Church Admin (or another Super Admin), give someone a new
// "set your password" link, or remove an account. New admins choose their own password through a
// one-time link (admin-setup.php), so nobody else ever knows it.
require __DIR__ . '/../includes/auth.php';
require_role('super_admin');
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/church_helpers.php';
require __DIR__ . '/../includes/admin_invite.php';

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$meId = (int)$_SESSION['user_id'];

$churches = $pdo->query('SELECT church_info_id, church_name, church_location FROM church_info ORDER BY church_name')->fetchAll();
$churchById = array_column($churches, null, 'church_info_id');

$flash = $_SESSION['admins_flash'] ?? null;
$newLink = $_SESSION['admins_link'] ?? null;   // shown once: the link is not stored anywhere readable
unset($_SESSION['admins_flash'], $_SESSION['admins_link']);
$errors = [];
$f = ['name' => '', 'email' => '', 'role' => 'church_admin', 'church' => (int)($_GET['church'] ?? 0)];

/** Keep the new link for the next page view, with what the Super Admin needs to send it on. */
function remember_link(array $admin, array $link, bool $isReset): void
{
    $_SESSION['admins_link'] = ['name' => $admin['admin_name'], 'email' => $admin['admin_email'], 'url' => $link[0], 'expires' => $link[1], 'reset' => $isReset];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $errors['form'] = 'Your session expired. Please try again.';
    } elseif ($action === 'add') {
        $f['name']   = trim($_POST['name'] ?? '');
        $f['email']  = mb_strtolower(trim($_POST['email'] ?? ''));
        $f['role']   = ($_POST['role'] ?? '') === 'super_admin' ? 'super_admin' : 'church_admin';
        $f['church'] = (int)($_POST['church'] ?? 0);

        if ($f['name'] === '' || mb_strlen($f['name']) > 100) $errors['name'] = 'Enter the full name (up to 100 characters).';
        if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($f['email']) > 100) {
            $errors['email'] = 'Enter a valid email address.';
        } else {
            $stmt = $pdo->prepare('SELECT 1 FROM admin WHERE admin_email = ?');
            $stmt->execute([$f['email']]);
            if ($stmt->fetch()) $errors['email'] = 'An admin account with this email already exists.';
        }
        if ($f['role'] === 'church_admin' && !isset($churchById[$f['church']])) $errors['church'] = 'Choose the church this admin will manage.';

        if (!$errors) {
            // A random password nobody knows: the account can only be used once they set their own.
            $pdo->prepare('INSERT INTO admin (admin_name, admin_email, admin_password, admin_role, church_id) VALUES (?, ?, ?, ?, ?)')
                ->execute([$f['name'], $f['email'], password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $f['role'],
                           $f['role'] === 'church_admin' ? $f['church'] : null]);
            $id = (int)$pdo->lastInsertId();
            $link = admin_invite_create($pdo, $id, site_root_url(1));
            remember_link(['admin_name' => $f['name'], 'admin_email' => $f['email']], $link, false);
            $_SESSION['admins_flash'] = $f['name'] . ' was added' . ($f['role'] === 'church_admin' ? ' as Church Admin of ' . $churchById[$f['church']]['church_name'] : ' as a Super Admin') . '.';
            header('Location: admins.php#link');
            exit;
        }
    } else {
        $stmt = $pdo->prepare('SELECT * FROM admin WHERE admin_id = ?');
        $stmt->execute([(int)($_POST['id'] ?? 0)]);
        $target = $stmt->fetch();
        if (!$target) {
            $errors['form'] = 'That admin account no longer exists.';
        } elseif ($action === 'link') {
            // New admin who lost their link, or someone who forgot their password.
            $link = admin_invite_create($pdo, (int)$target['admin_id'], site_root_url(1));
            remember_link($target, $link, true);
            $_SESSION['admins_flash'] = 'A new link was made for ' . $target['admin_name'] . '. Any older link no longer works.';
            header('Location: admins.php#link');
            exit;
        } elseif ($action === 'remove') {
            $supers = (int)$pdo->query("SELECT COUNT(*) FROM admin WHERE admin_role = 'super_admin'")->fetchColumn();
            if ((int)$target['admin_id'] === $meId) {
                $errors['form'] = 'You cannot remove your own account.';
            } elseif ($target['admin_role'] === 'super_admin' && $supers <= 1) {
                $errors['form'] = 'The last Super Admin cannot be removed.';
            } else {
                // Records they made stay (their links to this account are cleared by the database).
                $pdo->prepare('DELETE FROM admin WHERE admin_id = ?')->execute([(int)$target['admin_id']]);
                if ($target['admin_photo'] && preg_match('/^[\w.-]+$/', $target['admin_photo'])) @unlink(dirname(__DIR__) . '/uploads/admin_photos/' . $target['admin_photo']);
                $_SESSION['admins_flash'] = $target['admin_name'] . ' was removed and can no longer sign in.';
                header('Location: admins.php');
                exit;
            }
        }
    }
}

$admins = $pdo->query(
    "SELECT a.admin_id, a.admin_name, a.admin_email, a.admin_role, a.church_id, a.invite_expires, c.church_name
       FROM admin a LEFT JOIN church_info c ON c.church_info_id = a.church_id
   ORDER BY a.admin_role = 'super_admin' DESC, c.church_name, a.admin_name"
)->fetchAll();
$hasAdmin = [];
foreach ($admins as $a) if ($a['admin_role'] === 'church_admin' && $a['church_id']) $hasAdmin[(int)$a['church_id']] = true;
$noAdmin = array_filter($churches, fn($c) => empty($hasAdmin[(int)$c['church_info_id']]));

function fc(array $errors, string $key): string { return isset($errors[$key]) ? 'pfield has-error' : 'pfield'; }
function err(array $errors, string $key): void { if (isset($errors[$key])) echo '<span class="row-error">' . e($errors[$key]) . '</span>'; }

$pageTitle = 'Admins';
$roleLabel = 'Super Admin';
include __DIR__ . '/../includes/dashboard_header.php';

$nSuper = count(array_filter($admins, fn($a) => $a['admin_role'] === 'super_admin'));
$nPending = count(array_filter($admins, fn($a) => $a['invite_expires'] !== null));
$covered = count($churches) - count($noAdmin);
$coverPct = count($churches) ? (int)round($covered / count($churches) * 100) : 0;
$initials = fn(string $n) => mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($n)) ?: [], 0, 2))));
?>
<div class="adx">
    <header class="rgx-head adx-head">
        <span class="srx-head-ico" aria-hidden="true"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg></span>
        <div class="rgx-title">
            <span class="rgx-kicker">Access &middot; Who can manage the system</span>
            <h1>Admins</h1>
            <p class="rgx-facts"><span>New admins choose their own password through a one-time link that you send them.</span></p>
        </div>
        <a class="srx-new" href="#add" data-add><?= ann_icon('plus', 15) ?> Add admin</a>
    </header>

    <?php if ($flash): ?><div class="alert success cm-flash" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if (isset($errors['form'])): ?><div class="alert" role="alert"><?= e($errors['form']) ?></div><?php endif; ?>

    <?php if ($newLink):
        $expiresText = date('j M Y, g:i a', strtotime($newLink['expires']));
        $mail = 'mailto:' . rawurlencode($newLink['email']) . '?subject=' . rawurlencode($newLink['reset'] ? 'Reset your password - Archdiocese of Kota Kinabalu' : 'Your admin account - Archdiocese of Kota Kinabalu')
              . '&body=' . rawurlencode("Dear " . $newLink['name'] . ",\n\n" . ($newLink['reset'] ? 'Use this link to choose a new password' : 'An admin account has been created for you on the Church Management System. Use this link to choose your password') . ":\n\n" . $newLink['url'] . "\n\nThe link works once and expires on " . $expiresText . ".\n\nThank you.");
    ?>
        <section class="adx-link" id="link" aria-label="Set-password link">
            <span class="adx-link-ico" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
            <div class="adx-link-body">
                <h2><?= $newLink['reset'] ? 'New password link' : 'Last step: send this link' ?> to <?= e($newLink['name']) ?></h2>
                <p>They open it and choose their own password. It works <b>once</b> and expires on <b><?= e($expiresText) ?></b>. This is the only time the link is shown, so copy or email it now.</p>
                <div class="adm-link-row adx-link-row">
                    <input type="text" readonly value="<?= e($newLink['url']) ?>" id="adm-url" aria-label="Set-password link">
                    <button type="button" class="ctx-btn" id="adm-copy"><span>Copy link</span></button>
                    <a class="ctx-btn is-main" href="<?= e($mail) ?>"><?= ann_icon('mail', 14) ?> Email to <?= e($newLink['email']) ?></a>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <div class="cpx-kpis adx-kpis">
        <div class="cpx-kpi"><small>Admins</small><b><?= count($admins) ?></b><span><?= count($admins) - $nSuper ?> church &middot; <?= $nSuper ?> super</span></div>
        <div class="cpx-kpi"><small>Churches covered</small><b><?= $covered ?> <i>of <?= count($churches) ?></i></b><span class="cpx-meter" role="img" aria-label="<?= $coverPct ?>% of churches have an admin"><i style="width: <?= $coverPct ?>%"></i></span></div>
        <div class="cpx-kpi<?= $noAdmin ? ' is-warn' : '' ?>"><small>Without an admin</small><b><?= count($noAdmin) ?></b><span><?= $noAdmin ? 'Their parishioners get no replies' : 'Every church is covered' ?></span></div>
        <div class="cpx-kpi"><small>Links not used yet</small><b><?= $nPending ?></b><span><?= $nPending ? 'Waiting for them to set a password' : 'Everyone has signed in' ?></span></div>
    </div>

    <section class="ctx-card adx-list" id="list" aria-labelledby="adx-list-t">
        <header class="adx-list-head">
            <h2 id="adx-list-t">All admins <span class="cpx-count"><?= count($admins) ?></span></h2>
            <div class="adx-tools">
                <div class="rgx-seg" role="group" aria-label="Show">
                    <button type="button" class="is-on" data-show="all" aria-pressed="true">All</button>
                    <button type="button" data-show="church_admin" aria-pressed="false">Church</button>
                    <button type="button" data-show="super_admin" aria-pressed="false">Super</button>
                    <?php if ($nPending): ?><button type="button" data-show="pending" aria-pressed="false">Not signed in <span><?= $nPending ?></span></button><?php endif; ?>
                </div>
                <label class="rgx-find"><?= dash_icon('search', 15) ?><input type="search" id="adx-find" placeholder="Find by name, email or church" aria-label="Find an admin"></label>
            </div>
        </header>
        <ul class="adx-rows">
            <?php foreach ($admins as $a):
                $pending = $a['invite_expires'] !== null;
                $expired = $pending && strtotime($a['invite_expires']) < time();
                [$stText, $stClass] = !$pending ? ['Active', 'is-ok'] : ($expired ? ['Link expired', 'is-off'] : ['Link sent', 'is-wait']);
                $isMe = (int)$a['admin_id'] === $meId;
                $isSuperRow = $a['admin_role'] === 'super_admin';
            ?>
                <li class="adx-row" data-role="<?= e($a['admin_role']) ?>" data-pending="<?= $pending ? '1' : '0' ?>" data-find="<?= e(mb_strtolower($a['admin_name'] . ' ' . $a['admin_email'] . ' ' . $a['church_name'])) ?>">
                    <span class="adx-av<?= $isSuperRow ? ' is-super' : '' ?>" aria-hidden="true"><?= e($initials($a['admin_name'])) ?></span>
                    <div class="adx-who">
                        <b><?= e($a['admin_name']) ?><?= $isMe ? ' <small class="adx-you">You</small>' : '' ?></b>
                        <span><?= e($a['admin_email']) ?></span>
                    </div>
                    <div class="adx-role">
                        <span class="adx-badge <?= $isSuperRow ? 'is-super' : '' ?>"><?= $isSuperRow ? 'Super Admin' : 'Church Admin' ?></span>
                        <span class="adx-church"><?= $a['church_name'] ? e($a['church_name']) : ($isSuperRow ? 'Every church' : '&mdash;') ?></span>
                    </div>
                    <div class="adx-status">
                        <span class="adx-st <?= $stClass ?>"><?= $stText ?></span>
                        <?php if ($pending): ?><small><?= $expired ? 'Expired ' : 'Expires ' ?><?= e(date('j M', strtotime($a['invite_expires']))) ?></small><?php endif; ?>
                    </div>
                    <form method="post" action="admins.php" class="adx-act">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="id" value="<?= (int)$a['admin_id'] ?>">
                        <?php if (!$isMe): ?>
                            <button type="submit" name="action" value="link" class="ctx-btn<?= $expired ? ' is-main' : '' ?>" title="<?= $pending ? 'Make a new set-password link' : 'Reset their password with a new link' ?>"><?= $pending ? 'New link' : 'Reset password' ?></button>
                            <button type="submit" name="action" value="remove" class="adx-del" data-confirm="Remove <?= e($a['admin_name']) ?>? They will no longer be able to sign in. The records they created are kept." title="Remove" aria-label="Remove <?= e($a['admin_name']) ?>"><?= ann_icon('trash', 14) ?></button>
                        <?php else: ?>
                            <a class="ctx-btn" href="../account.php">My profile</a>
                        <?php endif; ?>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="cpx-empty" id="adx-none" hidden>No admins match.</p>
    </section>

    <div class="adx-grid">
        <section class="ctx-card adx-add" id="add" aria-labelledby="adx-add-t">
            <h2 id="adx-add-t"><?= ann_icon('plus', 16) ?> Add an admin</h2>
            <ol class="adx-steps"><li>Fill in their details</li><li>You get a one-time link</li><li>They open it and choose a password</li></ol>
            <form method="post" action="admins.php#add" class="form-stack" novalidate>
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="add">
                <div class="adx-roles" role="radiogroup" aria-label="Role">
                    <label class="efx-kind"><input type="radio" name="role" value="church_admin" <?= $f['role'] !== 'super_admin' ? 'checked' : '' ?>><span class="efx-kind-ic"><?= dash_icon('church', 18) ?></span><span class="efx-kind-t"><b>Church Admin</b><small>Runs one parish</small></span></label>
                    <label class="efx-kind"><input type="radio" name="role" value="super_admin" <?= $f['role'] === 'super_admin' ? 'checked' : '' ?>><span class="efx-kind-ic"><?= dash_icon('shield', 18) ?></span><span class="efx-kind-t"><b>Super Admin</b><small>Manages everything</small></span></label>
                </div>
                <div class="<?= fc($errors, 'church') ?>" id="adm-church-field"<?= $f['role'] === 'super_admin' ? ' hidden' : '' ?>>
                    <label for="adm-church">Church</label>
                    <select id="adm-church" name="church">
                        <option value="">Choose a church&hellip;</option>
                        <?php if ($noAdmin): ?><optgroup label="No admin yet">
                            <?php foreach ($noAdmin as $c): $cid = (int)$c['church_info_id']; ?><option value="<?= $cid ?>" <?= $cid === $f['church'] ? 'selected' : '' ?>><?= e($c['church_name']) ?> &ndash; <?= e($c['church_location']) ?></option><?php endforeach; ?>
                        </optgroup><?php endif; ?>
                        <optgroup label="Already has an admin">
                            <?php foreach ($churches as $c): $cid = (int)$c['church_info_id']; if (empty($hasAdmin[$cid])) continue; ?><option value="<?= $cid ?>" <?= $cid === $f['church'] ? 'selected' : '' ?>><?= e($c['church_name']) ?> &ndash; <?= e($c['church_location']) ?></option><?php endforeach; ?>
                        </optgroup>
                    </select>
                    <?php err($errors, 'church'); ?>
                </div>
                <div class="<?= fc($errors, 'name') ?>">
                    <label for="adm-name">Full name</label>
                    <input type="text" id="adm-name" name="name" maxlength="100" value="<?= e($f['name']) ?>" placeholder="e.g. Maria Gonzales" required<?= $f['church'] ? ' autofocus' : '' ?>>
                    <?php err($errors, 'name'); ?>
                </div>
                <div class="<?= fc($errors, 'email') ?>">
                    <label for="adm-email">Email address <span class="opt">(they sign in with it)</span></label>
                    <input type="email" id="adm-email" name="email" maxlength="100" value="<?= e($f['email']) ?>" placeholder="name@example.com" required>
                    <?php err($errors, 'email'); ?>
                </div>
                <button type="submit" class="ctx-btn is-main is-block"><?= ann_icon('plus', 14) ?> Add admin &amp; make link</button>
            </form>
        </section>

        <section class="ctx-card adx-missing" aria-labelledby="adx-miss-t">
            <h2 id="adx-miss-t">Churches without an admin <span class="cpx-count"><?= count($noAdmin) ?> of <?= count($churches) ?></span></h2>
            <?php if (!$noAdmin): ?>
                <p class="dbx-todo-none"><?= dash_icon('trend-up', 15) ?> Every church has a Church Admin.</p>
            <?php else: ?>
                <p class="adx-hint">Their parishioners can apply and send requests, but nobody answers them until a Church Admin is added.</p>
                <?php if (count($noAdmin) > 6): ?><label class="rgx-find adx-miss-find"><?= dash_icon('search', 15) ?><input type="search" id="adx-miss-find" placeholder="Find a church" aria-label="Find a church without an admin"></label><?php endif; ?>
                <ul class="adx-miss">
                    <?php foreach ($noAdmin as $c): ?>
                        <li data-find="<?= e(mb_strtolower($c['church_name'] . ' ' . $c['church_location'])) ?>">
                            <span><b><?= e($c['church_name']) ?></b><small><?= e($c['church_location']) ?></small></span>
                            <a class="ctx-btn" href="admins.php?church=<?= (int)$c['church_info_id'] ?>#add" data-church="<?= (int)$c['church_info_id'] ?>"><?= ann_icon('plus', 13) ?> Add admin</a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</div>

<script>
(function () {
    // The church list only matters for a Church Admin.
    var field = document.getElementById('adm-church-field'), church = document.getElementById('adm-church'), name = document.getElementById('adm-name');
    document.querySelectorAll('input[name="role"]').forEach(function (r) { r.addEventListener('change', function () { field.hidden = r.value !== 'church_admin' || !r.checked; }); });

    // "Add admin" next to a church fills the form instead of reloading the page.
    var still = matchMedia('(prefers-reduced-motion: reduce)').matches;
    function goForm(cid) {
        var cr = document.querySelector('input[name="role"][value="church_admin"]');
        if (cid) { cr.checked = true; field.hidden = false; church.value = cid; }
        document.getElementById('add').scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'start' });
        setTimeout(function () { name.focus({ preventScroll: true }); }, still ? 0 : 400);
    }
    document.querySelectorAll('.adx-miss a[data-church]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); goForm(a.dataset.church); }); });
    document.querySelectorAll('[data-add]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); goForm(''); }); });

    // Show / find admins
    var rows = document.querySelectorAll('.adx-row'), find = document.getElementById('adx-find'), none = document.getElementById('adx-none'), show = 'all';
    function apply() {
        var q = find.value.trim().toLowerCase(), n = 0;
        rows.forEach(function (r) {
            var ok = (show === 'all' || (show === 'pending' ? r.dataset.pending === '1' : r.dataset.role === show)) && (!q || r.dataset.find.indexOf(q) !== -1);
            r.hidden = !ok; if (ok) n++;
        });
        none.hidden = n > 0;
    }
    document.querySelectorAll('.adx-tools [data-show]').forEach(function (b) {
        b.addEventListener('click', function () {
            show = b.dataset.show;
            document.querySelectorAll('.adx-tools [data-show]').forEach(function (x) { x.classList.toggle('is-on', x === b); x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
            apply();
        });
    });
    find.addEventListener('input', apply);
    var mf = document.getElementById('adx-miss-find');
    if (mf) mf.addEventListener('input', function () { var q = mf.value.trim().toLowerCase(); document.querySelectorAll('.adx-miss li').forEach(function (li) { li.hidden = q && li.dataset.find.indexOf(q) === -1; }); });

    // Copy the set-password link
    var copy = document.getElementById('adm-copy');
    if (copy) copy.addEventListener('click', function () {
        var input = document.getElementById('adm-url'), label = copy.querySelector('span');
        input.select();
        (navigator.clipboard ? navigator.clipboard.writeText(input.value) : Promise.reject()).then(function () {
            label.textContent = 'Copied!';
            setTimeout(function () { label.textContent = 'Copy link'; }, 1800);
        }).catch(function () { document.execCommand('copy'); label.textContent = 'Copied!'; });
    });
})();
</script>
<?php include __DIR__ . '/../includes/dashboard_footer.php'; ?>
