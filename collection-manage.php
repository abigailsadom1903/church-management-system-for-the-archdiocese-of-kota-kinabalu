<?php
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/church_helpers.php';
require __DIR__ . '/includes/donation_helpers.php';
require __DIR__ . '/includes/report_tools.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Church Admins and the Super Admin only.
if (empty($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['church_admin', 'super_admin'], true)) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$isSuper = $_SESSION['role'] === 'super_admin';

$churches = $pdo->query('SELECT church_info_id, church_name, church_location FROM church_info ORDER BY church_name')->fetchAll();
$byId = array_column($churches, null, 'church_info_id');
$selectedId = pick_church_id($pdo, $byId, (int)($_POST['church'] ?? $_GET['church'] ?? 0));
// A Church Admin who asks for another church is sent to their own.
if (!can_manage_church($pdo, $selectedId)) {
    $own = pick_church_id($pdo, $byId, 0);
    if ($own === $selectedId || !can_manage_church($pdo, $own)) {
        header('Location: donations.php');
        exit;
    }
    header('Location: collection-manage.php?church=' . $own);
    exit;
}
$c = $byId[$selectedId];
$selfUrl = 'collection-manage.php?church=' . $selectedId;

$flash = $_SESSION['collection_flash'] ?? null;
unset($_SESSION['collection_flash']);
$errors = [];

// Editing an existing week (?edit=id). The church always comes from the record.
$editId = (int)($_POST['id'] ?? $_GET['edit'] ?? 0);
$editing = null;
if ($editId) {
    $stmt = $pdo->prepare("SELECT *, record_id AS collection_id FROM financial_records WHERE record_id = ? AND church_id = ? AND record_type = 'collection'");
    $stmt->execute([$editId, $selectedId]);
    $editing = $stmt->fetch() ?: null;
    if (!$editing) $editId = 0;
}

$lastSunday = date('Y-m-d', strtotime(date('w') === '0' ? 'today' : 'last sunday'));

// Sundays of the last 12 weeks with nothing recorded in their week (a collection on any day Mon-Sun counts).
$stmt = $pdo->prepare("SELECT week_date FROM financial_records WHERE record_type = 'collection' AND church_id = ? AND week_date >= ?");
$stmt->execute([$selectedId, date('Y-m-d', strtotime($lastSunday . ' -83 days'))]);
$have = $stmt->fetchAll(PDO::FETCH_COLUMN);
$missing = [];
for ($i = 0; $i < 12; $i++) {
    $sun = date('Y-m-d', strtotime($lastSunday . ' -' . (7 * $i) . ' days'));
    $mon = date('Y-m-d', strtotime($sun . ' -6 days'));
    if (!array_filter($have, fn($d) => $d >= $mon && $d <= $sun)) $missing[] = $sun;
}
// The form opens on the week asked for (a "missing" chip), else the latest missing Sunday, else last Sunday.
$askWeek = (string)($_GET['week'] ?? '');
$startWeek = preg_match('/^\d{4}-\d{2}-\d{2}$/', $askWeek) && $askWeek <= date('Y-m-d') ? $askWeek : ($missing[0] ?? $lastSunday);
$f = [
    'week'   => $editing['week_date'] ?? $startWeek,
    'amount' => $editing ? number_format((float)$editing['amount'], 2, '.', '') : '',
    'note'   => $editing['note'] ?? '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $errors['form'] = 'Your session expired. Please try again.';
    } elseif ($action === 'delete') {
        $pdo->prepare("DELETE FROM financial_records WHERE record_id = ? AND church_id = ? AND record_type = 'collection'")->execute([$editId, $selectedId]);
        $_SESSION['collection_flash'] = 'Weekly collection deleted.';
        header('Location: ' . $selfUrl);
        exit;
    } elseif ($action === 'save') {
        $f['week']   = trim($_POST['week'] ?? '');
        $f['amount'] = trim($_POST['amount'] ?? '');
        $f['note']   = trim($_POST['note'] ?? '');
        $amount = str_replace([',', ' '], '', preg_replace('/^\s*RM\s*/i', '', $f['amount']));

        $dt = DateTime::createFromFormat('Y-m-d', $f['week']);
        if (!$dt || $dt->format('Y-m-d') !== $f['week'] || $f['week'] < '2000-01-01') {
            $errors['week'] = 'Enter a valid date.';
        } elseif ($f['week'] > date('Y-m-d')) {
            $errors['week'] = 'The date cannot be in the future.';
        }
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $amount) || (float)$amount > 100000000) {
            $errors['amount'] = 'Enter an amount in RM, e.g. 1250.50.';
        }
        if (mb_strlen($f['note']) > 150) $errors['note'] = 'Keep the note under 150 characters.';

        if (!isset($errors['week'])) {
            $stmt = $pdo->prepare("SELECT record_id FROM financial_records WHERE record_type = 'collection' AND church_id = ? AND week_date = ? AND record_id <> ?");
            $stmt->execute([$selectedId, $f['week'], $editId]);
            if ($dupId = (int)$stmt->fetchColumn()) {
                $errors['week'] = 'A collection is already recorded for this date. Edit that entry instead.';
                $errors['dup'] = $dupId;
            }
        }

        if (!$errors) {
            $values = [$f['week'], number_format((float)$amount, 2, '.', ''), $f['note'] ?: null];
            if ($editing) {
                $pdo->prepare("UPDATE financial_records SET week_date = ?, amount = ?, note = ? WHERE record_id = ? AND church_id = ? AND record_type = 'collection'")
                    ->execute([...$values, $editId, $selectedId]);
            } else {
                $pdo->prepare("INSERT INTO financial_records (record_type, status, week_date, amount, note, church_id, created_by) VALUES ('collection', 'approved', ?, ?, ?, ?, ?)")
                    ->execute([...$values, $selectedId, (int)$_SESSION['user_id']]);
            }
            $_SESSION['collection_flash'] = $editing ? 'Weekly collection updated.' : 'Weekly collection added.';
            header('Location: ' . $selfUrl);
            exit;
        }
    }
}

$stmt = $pdo->prepare("SELECT record_id AS collection_id, week_date, amount, note FROM financial_records WHERE record_type = 'collection' AND church_id = ? ORDER BY week_date DESC" . (($_GET['export'] ?? '') === 'csv' ? '' : ' LIMIT 104'));
$stmt->execute([$selectedId]);
$rows = $stmt->fetchAll();

// ---- Generate Report: every recorded week, as a CSV ----
if (($_GET['export'] ?? '') === 'csv') {
    send_report('weekly-collection-' . $c['church_name'],
        ['Week of', 'Amount (RM)', 'Note', 'Church'],
        array_map(fn($r) => [$r['week_date'], number_format((float)$r['amount'], 2, '.', ''), $r['note'], $c['church_name']], $rows));
}
$chartRows = array_reverse(array_slice($rows, 0, 12));
$recent = array_map(fn($r) => (float)$r['amount'], $chartRows);

// Key numbers.
$latest = $rows[0] ?? null;
$prev = $rows[1] ?? null;
$change = $latest && $prev && (float)$prev['amount'] > 0 ? ((float)$latest['amount'] - (float)$prev['amount']) / (float)$prev['amount'] * 100 : null;
$avg12 = $recent ? array_sum($recent) / count($recent) : 0;
$year = date('Y');
$ytdRows = array_filter($rows, fn($r) => substr($r['week_date'], 0, 4) === $year);
$ytd = array_sum(array_column($ytdRows, 'amount'));
$best = $chartRows ? array_reduce($chartRows, fn($a, $r) => !$a || (float)$r['amount'] > (float)$a['amount'] ? $r : $a) : null;
$worst = $chartRows ? array_reduce($chartRows, fn($a, $r) => !$a || (float)$r['amount'] < (float)$a['amount'] ? $r : $a) : null;

/** "▲ 4.2%" / "▼ 1.0%" with a class for the colour. */
function wc_change(?float $pct): array
{
    if ($pct === null) return ['', ''];
    if (abs($pct) < 0.05) return ['No change', 'is-flat'];
    return [($pct > 0 ? '▲ ' : '▼ ') . number_format(abs($pct), 1) . '%', $pct > 0 ? 'is-up' : 'is-down'];
}
[$chgText, $chgCls] = wc_change($change);

function fc(array $errors, string $key): string { return isset($errors[$key]) ? 'pfield has-error' : 'pfield'; }

$pageTitle = 'Weekly Collection';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="dm-page wcx">
    <?php admin_hero('donation-manage.php?church=' . $selectedId, 'Back to Donations', 'Giving · Weekly collection', 'Weekly Collection', 'Record what ' . e($c['church_name']) . ' collects each week. Parishioners see these totals as a chart on the Donation &amp; Offering page.', (int)$selectedId); ?>

    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if (isset($errors['form'])): ?><div class="alert info-alert" role="alert"><?= e($errors['form']) ?></div><?php endif; ?>

    <?php if ($isSuper): ?>
        <form method="get" action="collection-manage.php" class="info-select" id="church-form">
            <label for="church">Church</label>
            <div class="select-wrap">
                <select id="church" name="church">
                    <?php foreach ($churches as $ch): ?>
                        <option value="<?= (int)$ch['church_info_id'] ?>" <?= (int)$ch['church_info_id'] === $selectedId ? 'selected' : '' ?>><?= e($ch['church_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn-primary">Show</button></noscript>
            </div>
        </form>
    <?php endif; ?>

    <div class="rpt-bar wc-toolbar">
        <a class="wcx-public no-print" href="donations.php?church=<?= $selectedId ?>#weekly-collection" target="_blank" rel="noopener"><?= don_icon('trend', 15) ?> View the public chart</a>
        <?php report_tools('collection-manage.php?church=' . $selectedId . '&export=csv', 'Print the weekly collection'); ?>
    </div>

    <?php print_heading('Weekly Collection', $c['church_name'], $rows ? [
        'Weeks recorded' => (string)count($rows),
        'From' => date('j M Y', strtotime(end($rows)['week_date'])), 'To' => date('j M Y', strtotime($rows[0]['week_date'])),
        'Total' => rm(array_sum(array_column($rows, 'amount'))),
    ] : []); ?>

    <!-- Key numbers -->
    <section class="wcx-kpis" aria-label="Key numbers">
        <div class="wcx-kpi is-main">
            <small>Latest week</small>
            <b><?= $latest ? rm($latest['amount']) : '—' ?></b>
            <span><?= $latest ? e(date('D, j M Y', strtotime($latest['week_date']))) : 'Nothing recorded yet' ?><?php if ($chgText): ?> <em class="wcx-chg <?= $chgCls ?>"><?= e($chgText) ?></em><?php endif; ?></span>
        </div>
        <div class="wcx-kpi">
            <small>12-week average</small>
            <b><?= $recent ? rm($avg12) : '—' ?></b>
            <span><?= count($recent) ?> <?= count($recent) === 1 ? 'week' : 'weeks' ?> recorded</span>
        </div>
        <div class="wcx-kpi">
            <small><?= e($year) ?> so far</small>
            <b><?= rm($ytd) ?></b>
            <span><?= count($ytdRows) ?> <?= count($ytdRows) === 1 ? 'week' : 'weeks' ?> this year</span>
        </div>
        <div class="wcx-kpi">
            <small>Best recent week</small>
            <b><?= $best ? rm($best['amount']) : '—' ?></b>
            <span><?= $best ? e(date('j M Y', strtotime($best['week_date']))) : 'In the last 12 weeks' ?></span>
        </div>
    </section>

    <?php if ($missing && !$editing): ?>
        <!-- Weeks still to record -->
        <section class="wcx-missing" aria-label="Weeks not recorded yet">
            <span class="wcx-missing-ico"><?= don_icon('clock', 18) ?></span>
            <div class="wcx-missing-t">
                <b><?= count($missing) ?> <?= count($missing) === 1 ? 'Sunday has' : 'Sundays have' ?> no collection recorded</b>
                <small>In the last 12 weeks. Click one to fill it in.</small>
            </div>
            <div class="wcx-chips">
                <?php foreach ($missing as $m): ?>
                    <a class="wcx-chip<?= $m === $f['week'] ? ' is-on' : '' ?>" href="<?= e($selfUrl) ?>&amp;week=<?= e($m) ?>#entry"><?= e(date('j M', strtotime($m))) ?></a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <div class="wc-layout">
        <form method="post" action="<?= e($selfUrl) ?>" class="panel wc-form wcx-form<?= $editing ? ' is-editing' : '' ?>" id="entry" novalidate>
            <div class="wcx-form-head">
                <h2><?= $editing ? 'Edit week' : 'Record a week' ?></h2>
                <?php if ($editing): ?><span class="wcx-tag">Editing</span><?php endif; ?>
            </div>
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="church" value="<?= $selectedId ?>">
            <input type="hidden" name="action" value="save">
            <?php if ($editing): ?><input type="hidden" name="id" value="<?= $editId ?>"><?php endif; ?>
            <div class="form-stack">
                <div class="<?= fc($errors, 'week') ?>">
                    <label for="wc-week">Collection date <span class="opt">(usually the Sunday)</span></label>
                    <input type="date" id="wc-week" name="week" max="<?= date('Y-m-d') ?>" value="<?= e($f['week']) ?>" required>
                    <?php if (isset($errors['week'])): ?><span class="row-error"><?= e($errors['week']) ?>
                        <?php if (isset($errors['dup'])): ?><a href="<?= e($selfUrl) ?>&amp;edit=<?= (int)$errors['dup'] ?>#entry">Edit it</a><?php endif; ?></span><?php endif; ?>
                </div>
                <div class="<?= fc($errors, 'amount') ?>">
                    <label for="wc-amount">Total collected</label>
                    <div class="amount-input wcx-amount"><span aria-hidden="true">RM</span><input type="text" id="wc-amount" name="amount" inputmode="decimal" placeholder="0.00" value="<?= e($f['amount']) ?>" required
                        <?php if ($latest && !$editing): ?>data-prev="<?= e((string)$latest['amount']) ?>" data-prev-date="<?= e(date('j M', strtotime($latest['week_date']))) ?>"<?php endif; ?>></div>
                    <span class="wcx-compare" id="wc-compare" aria-live="polite"><?= $latest && !$editing ? 'Last recorded: ' . rm($latest['amount']) . ' (' . e(date('j M', strtotime($latest['week_date']))) . ')' : '' ?></span>
                    <?php if (isset($errors['amount'])): ?><span class="row-error"><?= e($errors['amount']) ?></span><?php endif; ?>
                </div>
                <div class="<?= fc($errors, 'note') ?>">
                    <label for="wc-note">Note <span class="opt">(optional, shown to parishioners)</span></label>
                    <input type="text" id="wc-note" name="note" maxlength="150" placeholder="e.g. Includes second collection for missions" value="<?= e($f['note']) ?>">
                    <?php if (isset($errors['note'])): ?><span class="row-error"><?= e($errors['note']) ?></span><?php endif; ?>
                </div>
            </div>
            <div class="profile-actions">
                <?php if ($editing): ?><a href="<?= e($selfUrl) ?>" class="btn-cancel">Cancel</a><?php endif; ?>
                <button type="submit" class="btn-save"><?= don_icon('check', 15) ?> <?= $editing ? 'Save changes' : 'Add collection' ?></button>
            </div>
        </form>

        <section class="panel wc-preview">
            <div class="wcx-chart-head">
                <h2>Last <?= count($chartRows) ?: 12 ?> weeks</h2>
                <?php if ($recent): ?><span class="wcx-avg-key"><i></i> Average <?= rm($avg12) ?></span><?php endif; ?>
            </div>
            <?php if ($chartRows): ?>
                <?php render_collection_chart($chartRows); ?>
            <?php else: ?>
                <p class="empty">No weeks recorded yet. Add the first week and the chart will appear here.</p>
            <?php endif; ?>
        </section>
    </div>

    <div class="dm-table-card wcx-table">
        <div class="wcx-table-head">
            <h2>All recorded weeks</h2>
            <span><?= count($rows) ?> <?= count($rows) === 1 ? 'week' : 'weeks' ?></span>
        </div>
        <div class="table-wrap">
            <table class="dm-table">
                <thead><tr><th>Week of</th><th class="is-num">Amount</th><th class="is-num">Change</th><th>Note</th><th class="is-act">Actions</th></tr></thead>
                <tbody>
                <?php $month = null; foreach ($rows as $i => $r):
                    $m = substr($r['week_date'], 0, 7);
                    if ($m !== $month):
                        $month = $m;
                        $inMonth = array_filter($rows, fn($x) => substr($x['week_date'], 0, 7) === $m); ?>
                        <tr class="wcx-month"><td colspan="5"><b><?= e(date('F Y', strtotime($m . '-01'))) ?></b><span><?= count($inMonth) ?> <?= count($inMonth) === 1 ? 'week' : 'weeks' ?> &middot; <?= rm(array_sum(array_column($inMonth, 'amount'))) ?></span></td></tr>
                    <?php endif;
                    $older = $rows[$i + 1] ?? null;
                    [$ct, $cc] = wc_change($older && (float)$older['amount'] > 0 ? ((float)$r['amount'] - (float)$older['amount']) / (float)$older['amount'] * 100 : null);
                ?>
                    <tr<?= (int)$r['collection_id'] === $editId ? ' class="is-editing"' : '' ?>>
                        <td class="dn-date"><?= e(date('D, j M Y', strtotime($r['week_date']))) ?>
                            <?php if ($best && $r['collection_id'] === $best['collection_id'] && count($chartRows) > 2): ?><span class="wcx-flag is-best">Highest</span><?php endif; ?>
                            <?php if ($worst && $r['collection_id'] === $worst['collection_id'] && count($chartRows) > 2): ?><span class="wcx-flag is-low">Lowest</span><?php endif; ?></td>
                        <td class="dn-amount is-num"><?= rm($r['amount']) ?></td>
                        <td class="is-num"><?php if ($ct): ?><span class="wcx-chg <?= $cc ?>"><?= e($ct) ?></span><?php else: ?><span class="muted">&mdash;</span><?php endif; ?></td>
                        <td class="wcx-note"><?= $r['note'] ? e($r['note']) : '<span class="muted">&mdash;</span>' ?></td>
                        <td class="is-act">
                            <form method="post" action="<?= e($selfUrl) ?>" class="dm-actions">
                                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                                <input type="hidden" name="id" value="<?= (int)$r['collection_id'] ?>">
                                <a class="ico-btn sm" href="<?= e($selfUrl) ?>&amp;edit=<?= (int)$r['collection_id'] ?>#entry" title="Edit" aria-label="Edit week of <?= e($r['week_date']) ?>"><?= ann_icon('pencil', 13) ?></a>
                                <button type="submit" name="action" value="delete" class="ico-btn sm danger" data-confirm="Delete this week's collection? It will disappear from the public chart." title="Delete" aria-label="Delete week of <?= e($r['week_date']) ?>"><?= don_icon('trash', 14) ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="5" class="empty">No weekly collections recorded yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>
<script>
document.getElementById('church')?.addEventListener('change', function () { document.getElementById('church-form').submit(); });
// While typing the amount: compare it with the last recorded week.
(function () {
    var input = document.getElementById('wc-amount'), out = document.getElementById('wc-compare');
    if (!input || !out || !input.dataset.prev) return;
    var prev = parseFloat(input.dataset.prev), first = out.textContent;
    input.addEventListener('input', function () {
        var v = parseFloat(input.value.replace(/^\s*RM\s*/i, '').replace(/[,\s]/g, ''));
        if (!v || !prev) { out.textContent = first; out.className = 'wcx-compare'; return; }
        var pct = (v - prev) / prev * 100;
        out.className = 'wcx-compare ' + (Math.abs(pct) < .05 ? 'is-flat' : pct > 0 ? 'is-up' : 'is-down');
        out.textContent = (Math.abs(pct) < .05 ? 'Same as ' : (pct > 0 ? '▲ ' : '▼ ') + Math.abs(pct).toFixed(1) + '% vs ') + input.dataset.prevDate;
    });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
