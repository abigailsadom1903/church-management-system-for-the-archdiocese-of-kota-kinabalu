<?php
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/church_helpers.php';
require __DIR__ . '/includes/donation_helpers.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Super Admin only: bank details for every church on one page.
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin') {
    header('Location: ' . (empty($_SESSION['user_id']) ? 'login.php' : 'donations.php'));
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$churches = $pdo->query(
    'SELECT church_info_id, church_name, church_location, donation_bank_name, donation_account_name, donation_account_number, donation_qr_image
       FROM church_info ORDER BY church_name'
)->fetchAll();
$byId = array_column($churches, null, 'church_info_id');

$flash = $_SESSION['donation_flash'] ?? null;
unset($_SESSION['donation_flash']);
$errors = [];
$form = [];   // what is shown in the inputs
foreach ($churches as $c) {
    $form[$c['church_info_id']] = ['bank' => (string)$c['donation_bank_name'], 'name' => (string)$c['donation_account_name'], 'no' => (string)$c['donation_account_number']];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $errors['form'] = 'Your session expired. Please try again.';

    } elseif ($action === 'save_all') {
        $clean = [];
        foreach ($byId as $id => $c) {
            // A church that was not part of the submitted form is left exactly as it is (never cleared by omission).
            if (!isset($_POST['rows'][$id]) || !is_array($_POST['rows'][$id])) continue;
            $r = $_POST['rows'][$id];
            $row = ['bank' => trim((string)($r['bank'] ?? '')), 'name' => trim((string)($r['name'] ?? '')), 'no' => trim((string)($r['no'] ?? ''))];
            $form[$id] = $row;
            $filled = array_filter($row, fn($v) => $v !== '');
            if ($filled && count($filled) < 3) {
                $errors[$id] = 'Fill in all three fields, or leave all three empty.';
            } elseif (mb_strlen($row['bank']) > 100 || mb_strlen($row['name']) > 100) {
                $errors[$id] = 'Keep the bank and account names under 100 characters.';
            } elseif ($row['no'] !== '' && !preg_match('/^[0-9][0-9 \-]{4,38}$/', $row['no'])) {
                $errors[$id] = 'The account number should contain digits only (spaces and dashes allowed).';
            }
            $clean[$id] = $row;
        }

        if (!$errors) {
            // All or nothing: either every row saves or none does.
            $upd = $pdo->prepare('UPDATE church_info SET donation_bank_name = ?, donation_account_name = ?, donation_account_number = ? WHERE church_info_id = ?');
            $changed = 0;
            $pdo->beginTransaction();
            foreach ($clean as $id => $row) {
                $c = $byId[$id];
                if ($row['bank'] === (string)$c['donation_bank_name'] && $row['name'] === (string)$c['donation_account_name'] && $row['no'] === (string)$c['donation_account_number']) continue;
                $upd->execute([$row['bank'] ?: null, $row['name'] ?: null, $row['no'] ?: null, $id]);
                $changed++;
            }
            $pdo->commit();
            $_SESSION['donation_flash'] = $changed ? "Saved payment details for $changed " . ($changed === 1 ? 'church.' : 'churches.') : 'No changes to save.';
            header('Location: donation-settings.php');
            exit;
        }
    }
}

// A church is only really ready when its details are real: the seeded "(SAMPLE)" accounts do not count.
$isSample = fn(array $c) => stripos((string)$c['donation_account_name'], '(SAMPLE)') !== false || preg_match('/^[0\s\-]+$/', (string)$c['donation_account_number']);
$ready = $sampleN = $noneN = $qrN = 0;
foreach ($churches as $c) {
    $set = $c['donation_bank_name'] && $c['donation_account_name'] && $c['donation_account_number'];
    if (!$set) $noneN++; elseif ($isSample($c)) $sampleN++; else $ready++;
    if (qr_image_url($c['donation_qr_image'])) $qrN++;
}

$pageTitle = 'Payment Details - All Churches';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="dm-page ds-page dsx">
    <?php back_button('donation-report.php', 'Back to donation reports'); ?>
    <header class="rgx-head srx-head">
        <span class="srx-head-ico" aria-hidden="true"><?= don_icon('bank', 26) ?></span>
        <div class="rgx-title">
            <span class="rgx-kicker">Giving &middot; Payment details</span>
            <h1>Bank details for donations</h1>
            <p class="rgx-facts"><span>The account each church shows to donors. Donors send real money to it, so enter each parish&rsquo;s own account exactly as its office gave it to you.</span></p>
        </div>
        <nav class="rgx-links" aria-label="Donation pages">
            <a href="donation-report.php"><?= don_icon('trend', 14) ?> Reports</a>
            <a href="donation-manage.php"><?= don_icon('heart', 14) ?> Manage donations</a>
        </nav>
    </header>

    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if (isset($errors['form'])): ?><div class="alert info-alert" role="alert"><?= e($errors['form']) ?></div><?php endif; ?>
    <?php if ($errors && !isset($errors['form'])): ?><div class="alert info-alert" role="alert">Nothing was saved. Please fix the <?= count($errors) ?> highlighted <?= count($errors) === 1 ? 'row' : 'rows' ?>.</div><?php endif; ?>

    <div class="cpx-kpis">
        <div class="cpx-kpi"><small>Ready for donations</small><b><?= $ready ?> <i>of <?= count($churches) ?></i></b><span class="cpx-meter"><i style="width: <?= count($churches) ? round($ready / count($churches) * 100) : 0 ?>%"></i></span></div>
        <div class="cpx-kpi<?= $sampleN ? ' is-warn' : '' ?>"><small>Still sample details</small><b><?= $sampleN ?></b><span><?= $sampleN ? 'Donors see a made-up account' : 'None left' ?></span></div>
        <div class="cpx-kpi"><small>Not set up</small><b><?= $noneN ?></b><span>Shows &ldquo;Online giving is not set up yet&rdquo;</span></div>
        <div class="cpx-kpi"><small>DuitNow QR</small><b><?= $qrN ?></b><span>Added by Church Admins</span></div>
    </div>

    <?php if ($sampleN): ?>
        <div class="srx-alert dsx-alert">
            <span class="srx-alert-ico" aria-hidden="true"><?= don_icon('shield', 20) ?></span>
            <div><b><?= $sampleN ?> churches still show sample bank details</b><span>A donor could try to pay into &ldquo;0000 0000 0000&rdquo;. Enter the real account, or press <b>Clear</b> so the church shows &ldquo;not set up yet&rdquo; until you have it.</span></div>
            <button type="button" class="srx-alert-go" data-show-btn="todo">Show only these</button>
        </div>
    <?php endif; ?>

    <form method="post" action="donation-settings.php" class="ds-form" id="dsx-form" novalidate>
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="save_all">
        <section class="ctx-card adx-list">
            <header class="adx-list-head">
                <h2>Churches <span class="cpx-count"><?= count($churches) ?></span></h2>
                <div class="adx-tools">
                    <div class="rgx-seg" role="group" aria-label="Show">
                        <button type="button" class="is-on" data-show="all" aria-pressed="true">All</button>
                        <button type="button" data-show="todo" aria-pressed="false">Needs real details <span><?= $sampleN + $noneN ?></span></button>
                        <button type="button" data-show="ready" aria-pressed="false">Ready <span><?= $ready ?></span></button>
                    </div>
                    <label class="rgx-find"><?= don_icon('search', 15) ?><input type="search" id="dsx-find" placeholder="Find a church" aria-label="Find a church"></label>
                </div>
            </header>
            <div class="table-wrap">
                <table class="dm-table ds-table dsx-table">
                    <thead><tr><th>Church</th><th>Bank</th><th>Account name</th><th>Account number</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($churches as $c): $id = (int)$c['church_info_id']; $r = $form[$id];
                        $ok = $r['bank'] !== '' && $r['name'] !== '' && $r['no'] !== '';
                        $sample = $ok && (stripos($r['name'], '(SAMPLE)') !== false || preg_match('/^[0\s\-]+$/', $r['no']));
                        $state = !$ok ? 'none' : ($sample ? 'sample' : 'ready'); ?>
                        <tr class="is-<?= $state ?><?= isset($errors[$id]) ? ' has-error' : '' ?>" data-state="<?= $state ?>" data-find="<?= e(mb_strtolower($c['church_name'] . ' ' . $c['church_location'])) ?>">
                            <td><span class="dn-name"><?= e($c['church_name']) ?></span><span class="dn-sub"><?= e($c['church_location']) ?></span></td>
                            <td><input type="text" name="rows[<?= $id ?>][bank]" value="<?= e($r['bank']) ?>" maxlength="100" placeholder="e.g. Public Bank Berhad" list="dsx-banks" aria-label="Bank for <?= e($c['church_name']) ?>"></td>
                            <td><input type="text" name="rows[<?= $id ?>][name]" value="<?= e($r['name']) ?>" maxlength="100" placeholder="Account name" aria-label="Account name for <?= e($c['church_name']) ?>"></td>
                            <td><input type="text" name="rows[<?= $id ?>][no]" value="<?= e($r['no']) ?>" maxlength="40" inputmode="numeric" placeholder="Account number" aria-label="Account number for <?= e($c['church_name']) ?>"></td>
                            <td class="dsx-st">
                                <?php if ($sample): ?><span class="adx-st is-wait">Sample</span>
                                <?php elseif ($ok): ?><span class="adx-st is-ok">Ready</span>
                                <?php else: ?><span class="adx-st is-off">Not set up</span><?php endif; ?>
                                <?php if (qr_image_url($c['donation_qr_image'])): ?><span class="dn-sub">+ DuitNow QR</span><?php endif; ?>
                                <?php if ($ok): ?><button type="button" class="dsx-clear" data-clear title="Empty this row, so the church shows &ldquo;not set up yet&rdquo;">Clear</button><?php endif; ?>
                                <?php if (isset($errors[$id])): ?><span class="row-error"><?= e($errors[$id]) ?></span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="cpx-empty" id="dsx-none" hidden>No churches match.</p>
        </section>
        <datalist id="dsx-banks">
            <?php foreach (['Affin Bank Berhad', 'Alliance Bank Malaysia Berhad', 'AmBank (M) Berhad', 'Bank Islam Malaysia Berhad', 'Bank Rakyat', 'CIMB Bank Berhad', 'Hong Leong Bank Berhad', 'HSBC Bank Malaysia Berhad', 'Maybank (Malayan Banking Berhad)', 'OCBC Bank (Malaysia) Berhad', 'Public Bank Berhad', 'RHB Bank Berhad', 'Standard Chartered Bank Malaysia Berhad', 'UOB Malaysia Berhad'] as $b): ?><option value="<?= e($b) ?>"><?php endforeach; ?>
        </datalist>

        <div class="efx-bar">
            <p id="dsx-changes"><?= don_icon('shield', 14) ?> Church Admins can also edit their own church&rsquo;s details and add a DuitNow QR on their Manage Donations page.</p>
            <div>
                <a href="donation-settings.php" class="efx-cancel">Undo changes</a>
                <button type="submit" class="efx-save"><?= don_icon('check', 15) ?> Save all</button>
            </div>
        </div>
    </form>
</main>
<script>
(function () {
    var form = document.getElementById('dsx-form'), rows = form.querySelectorAll('tbody tr'), find = document.getElementById('dsx-find'), none = document.getElementById('dsx-none'), show = 'all';
    var msg = document.getElementById('dsx-changes'), first = msg.innerHTML;
    function apply() {
        var q = find.value.trim().toLowerCase(), n = 0;
        rows.forEach(function (r) {
            var st = r.dataset.state, ok = (show === 'all' || (show === 'ready' ? st === 'ready' : st !== 'ready')) && (!q || r.dataset.find.indexOf(q) !== -1);
            r.hidden = !ok; if (ok) n++;
        });
        none.hidden = n > 0;
    }
    function pick(v) {
        show = v;
        document.querySelectorAll('[data-show]').forEach(function (x) { x.classList.toggle('is-on', x.dataset.show === v); x.setAttribute('aria-pressed', x.dataset.show === v ? 'true' : 'false'); });
        apply();
    }
    document.querySelectorAll('[data-show]').forEach(function (b) { b.addEventListener('click', function () { pick(b.dataset.show); }); });
    document.querySelectorAll('[data-show-btn]').forEach(function (b) { b.addEventListener('click', function () { pick(b.dataset.showBtn); form.scrollIntoView({ behavior: 'smooth', block: 'start' }); }); });
    find.addEventListener('input', apply);

    // Count the rows that changed, so nothing is lost by leaving the page.
    function changed() {
        var n = 0;
        rows.forEach(function (r) {
            var diff = Array.prototype.some.call(r.querySelectorAll('input'), function (i) { return i.value !== i.defaultValue; });
            r.classList.toggle('is-changed', diff); if (diff) n++;
        });
        msg.innerHTML = n ? '<b>' + n + ' church' + (n === 1 ? '' : 'es') + ' changed</b> &middot; not saved yet' : first;
        msg.classList.toggle('is-dirty', n > 0);
        return n;
    }
    form.addEventListener('input', changed);
    form.querySelectorAll('[data-clear]').forEach(function (b) {
        b.addEventListener('click', function () { b.closest('tr').querySelectorAll('input').forEach(function (i) { i.value = ''; }); changed(); });
    });
    var saving = false;
    form.addEventListener('submit', function () { saving = true; });
    window.addEventListener('beforeunload', function (e) { if (!saving && changed()) { e.preventDefault(); e.returnValue = ''; } });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
