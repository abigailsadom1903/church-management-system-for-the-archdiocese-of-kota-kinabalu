<?php
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/church_helpers.php';
require __DIR__ . '/includes/sacrament_helpers.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Church Admins edit the notes and open/closed state of their own church's sacrament forms; the Super Admin views every church (view only).
$role = $_SESSION['role'] ?? '';
if (empty($_SESSION['user_id']) || !in_array($role, ['church_admin', 'super_admin'], true)) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$isSuper = $role === 'super_admin';
$dashboard = $isSuper ? 'superadmin/dashboard.php' : 'churchadmin/dashboard.php';
$canEdit = !$isSuper;   // the Super Admin monitors; the Church Admin manages
$flash = $_SESSION['sacrament_flash'] ?? null;
unset($_SESSION['sacrament_flash']);

$churches = $pdo->query('SELECT church_info_id, church_name FROM church_info ORDER BY church_name')->fetchAll();
$byId = array_column($churches, null, 'church_info_id');
$churchId = pick_church_id($pdo, $byId, $isSuper ? (int)($_GET['church'] ?? 0) : 0);   // a Church Admin's own church, never from the request
if (!can_manage_church($pdo, $churchId)) {
    header('Location: ' . $dashboard);
    exit;
}
$church = $byId[$churchId];

// Only sacraments with their own application form (Confession is booked from a calendar and has its own slot manager).
$forms = array_filter(SACRAMENTS, fn(array $s, string $k) => $k !== 'confession', ARRAY_FILTER_USE_BOTH);

// Every sacrament form (except Confession, which has its own slot manager) shows a notes sidebar.
$noteFields = [
    'baptism'      => ['line_date' => 'Date', 'line_brief' => 'Godparent Briefing', 'line_close' => 'Registration Deadline'],
    'eucharist'    => ['line_date' => 'Date', 'line_brief' => 'Note', 'line_close' => 'Registration Deadline'],
    'confirmation' => ['line_date' => 'Date', 'line_brief' => 'Note', 'line_close' => 'Registration Deadline'],
    'anointing'    => ['line_close' => 'After-hours Emergency Number'],
    'matrimony'    => ['line_date' => 'Date', 'line_brief' => 'Note', 'line_close' => 'Registration Deadline'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $type = (string)($_POST['sacrament'] ?? '');
    if (!isset($forms[$type])) {
        $_SESSION['sacrament_flash'] = 'That sacrament could not be found.';
        header('Location: sacrament-schedule.php' . ($isSuper ? '?church=' . $churchId : ''));
        exit;
    } elseif (!$canEdit) {
        $_SESSION['sacrament_flash'] = 'The Super Admin can view sacrament schedules but not change them.';
        header('Location: sacrament-schedule.php?church=' . $churchId);
        exit;
    } elseif (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $_SESSION['sacrament_flash'] = 'Your session expired. Please try again.';
    } else {
        $isOpen = !empty($_POST['is_open']) ? 1 : 0;
        // Last day to apply (optional). An invalid date is not saved; the rest of the card still is.
        $until = trim((string)($_POST['apply_until'] ?? ''));
        $untilDt = DateTime::createFromFormat('Y-m-d', $until);
        $untilNote = '';
        if ($until !== '' && (!$untilDt || $untilDt->format('Y-m-d') !== $until || $until < '2000-01-01' || $until > '2100-12-31')) {
            $until = '';
            $untilNote = ' The deadline was not a valid date, so it was left empty.';
        }
        // The switch and the date always agree: a past deadline means closed.
        //  - the date was just changed to a past day -> it wins, the form closes
        //  - the old deadline has passed but the switch was ticked -> the admin is reopening: the old date is cleared
        $today = date('Y-m-d');
        if ($until !== '' && $until < $today && $isOpen) {
            $stmt = $pdo->prepare('SELECT apply_until FROM sacrament_schedules WHERE church_id = ? AND sacrament = ?');
            $stmt->execute([$churchId, $type]);
            if ((string)$stmt->fetchColumn() === $until) {
                $until = '';
                $untilNote = ' The old deadline had passed, so it was cleared and applications are open again.';
            } else {
                $isOpen = 0;
                $untilNote = ' That deadline has already passed, so applications are closed.';
            }
        }
        $fields = $noteFields[$type] ?? [];
        $lineDate = isset($fields['line_date']) ? trim((string)($_POST['line_date'] ?? '')) : null;   // a DATE column: Y-m-d or nothing
        $dd = $lineDate ? DateTime::createFromFormat('Y-m-d', $lineDate) : null;
        if (!$dd || $dd->format('Y-m-d') !== $lineDate) $lineDate = null;
        $lineBrief = isset($fields['line_brief']) ? mb_substr(trim((string)($_POST['line_brief'] ?? '')), 0, 200) : null;
        $lineClose = isset($fields['line_close']) ? mb_substr(trim((string)($_POST['line_close'] ?? '')), 0, 150) : null;
        $pdo->prepare(
            'INSERT INTO sacrament_schedules (church_id, sacrament, line_date, line_brief, line_close, apply_until, is_open) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE line_date = VALUES(line_date), line_brief = VALUES(line_brief), line_close = VALUES(line_close),
                                     apply_until = VALUES(apply_until), is_open = VALUES(is_open)'
        )->execute([$churchId, $type, $lineDate ?: null, $lineBrief ?: null, $lineClose ?: null, $until ?: null, $isOpen]);
        $_SESSION['sacrament_flash'] = $forms[$type][0] . ' updated.' . $untilNote;
    }
    header('Location: sacrament-schedule.php' . ($isSuper ? '?church=' . $churchId : '') . '#' . $type);
    exit;
}

$stmt = $pdo->prepare('SELECT * FROM sacrament_schedules WHERE church_id = ?');
$stmt->execute([$churchId]);
$sched = [];
foreach ($stmt->fetchAll() as $row) $sched[$row['sacrament']] = $row;

// Live numbers for each form: waiting for a decision, approved, and sent this month.
$stmt = $pdo->prepare(
    "SELECT sacrament, SUM(status IN ('submitted', 'verifying', 'review')) AS waiting, SUM(status = 'approved') AS approved,
            SUM(COALESCE(submitted_at, created_at) >= ?) AS month
       FROM sacrament_applications WHERE church_id = ? AND status <> 'draft' GROUP BY sacrament"
);
$stmt->execute([date('Y-m-01'), $churchId]);
$nums = [];
foreach ($stmt->fetchAll() as $r) $nums[$r['sacrament']] = array_map('intval', $r);

// The state of each form, as parishioners see it.
$today = date('Y-m-d');
$state = [];
foreach ($forms as $key => $f) {
    $row = $sched[$key] ?? null;
    $until = $row['apply_until'] ?? null;
    $past = $until !== null && $until < $today;
    $open = ($row === null || (int)$row['is_open'] === 1) && !$past;
    $state[$key] = ['row' => $row, 'until' => $until, 'past' => $past, 'open' => $open,
                    'soon' => $open && $until !== null && $until <= date('Y-m-d', strtotime('+14 days'))];
}
$openCount = count(array_filter($state, fn($s) => $s['open']));
$soonNames = array_map(fn($k) => $forms[$k][0], array_keys(array_filter($state, fn($s) => $s['soon'])));
$waitingAll = array_sum(array_column($nums, 'waiting'));

// Example text for the empty boxes, so the admin knows what parishioners will read there.
$examples = [
    'line_date'  => ['default' => ''],
    'line_brief' => ['default' => 'e.g. Bring your baptism certificate on the day', 'baptism' => 'e.g. Saturday 5 December, 2:00 PM, Parish Hall'],
    'line_close' => ['default' => 'e.g. 30 November 2026', 'anointing' => 'e.g. 012-345 6789'],
];
$reviewUrl = fn(string $k, string $status = '') => 'sacrament-review.php?' . http_build_query(array_filter(['church' => $isSuper ? $churchId : '', 'sacrament' => $k, 'status' => $status]));

$pageTitle = 'Sacrament Forms';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page cat-page ssx">
    <?php admin_hero($dashboard, 'Back to dashboard', 'Sacraments · Forms', 'Sacrament Forms', 'The sacrament forms parishioners apply with, and how each one is set up for your parish.', (int)$churchId); ?>
    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>

    <?php if ($isSuper): ?>
        <form method="get" class="sr-church">
            <label for="ss-church">Select Church</label>
            <select id="ss-church" name="church" onchange="this.form.submit()">
                <?php foreach ($churches as $c): ?><option value="<?= (int)$c['church_info_id'] ?>" <?= (int)$c['church_info_id'] === $churchId ? 'selected' : '' ?>><?= e($c['church_name']) ?></option><?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn-save">Show</button></noscript>
        </form>
    <?php endif; ?>

    <!-- At a glance -->
    <section class="ssx-stats" aria-label="Forms at a glance">
        <div class="ssx-stat">
            <span class="ssx-stat-ico is-green"><?= sx_icon('check', 18) ?></span>
            <span><small>Taking applications</small><b><?= $openCount ?> <em>of <?= count($forms) ?> forms</em></b></span>
        </div>
        <div class="ssx-stat">
            <span class="ssx-stat-ico is-amber"><?= sx_icon('clock', 18) ?></span>
            <span><small>Closing within 14 days</small><b><?= $soonNames ? e(implode(', ', $soonNames)) : 'None' ?></b></span>
        </div>
        <a class="ssx-stat is-link" href="sacrament-review.php<?= $isSuper ? '?church=' . $churchId : '' ?>">
            <span class="ssx-stat-ico is-purple"><?= sx_icon('file', 18) ?></span>
            <span><small>Waiting for review</small><b><?= $waitingAll ?> <em><?= $waitingAll === 1 ? 'application' : 'applications' ?></em></b></span>
            <span class="ssx-go" aria-hidden="true"><?= sx_icon('right', 16) ?></span>
        </a>
    </section>

    <div class="ssx-grid">
        <?php foreach ($forms as $key => [$name, $icon, $colour]):
            $s = $state[$key]; $row = $s['row']; $until = $s['until'];
            $n = $nums[$key] ?? ['waiting' => 0, 'approved' => 0, 'month' => 0];
            $fields = $noteFields[$key] ?? [];
            [$pill, $pillCls] = !$s['open'] ? ['Closed', 'is-closed'] : ($s['soon'] ? ['Closing soon', 'is-soon'] : ['Open', 'is-open']);
            $line = !$s['open']
                ? ($s['past'] ? 'Closed since the deadline (' . sx_day($until) . ') passed.' : 'Parishioners see “Applications closed”.')
                : ($until ? 'Parishioners can apply until ' . sx_day($until) . '.' : 'Parishioners can apply any time.');
        ?>
            <section class="ssx-card <?= $s['open'] ? '' : 'is-closed' ?>" id="<?= e($key) ?>" style="--sac: <?= e($colour) ?>">
                <header class="ssx-head">
                    <span class="ssx-ico"><?= sx_icon($icon, 22) ?></span>
                    <div class="ssx-title">
                        <h2><?= e($name) ?></h2>
                        <p><?= e($line) ?></p>
                    </div>
                    <span class="ssx-pill <?= $pillCls ?>"><i></i><?= e($pill) ?></span>
                </header>

                <div class="ssx-nums">
                    <a href="<?= e($reviewUrl($key)) ?>"><b><?= $n['waiting'] ?></b><span>Waiting</span></a>
                    <a href="<?= e($reviewUrl($key, 'approved')) ?>"><b><?= $n['approved'] ?></b><span>Approved</span></a>
                    <a href="<?= e($reviewUrl($key)) ?>"><b><?= $n['month'] ?></b><span>This month</span></a>
                </div>

                <form method="post" action="sacrament-schedule.php<?= $isSuper ? '?church=' . $churchId : '' ?>" class="ssx-form">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="sacrament" value="<?= e($key) ?>">

                    <fieldset class="ssx-group">
                        <legend>Applications</legend>
                        <label class="ssx-switch">
                            <input type="checkbox" name="is_open" value="1" data-open <?= $s['open'] ? 'checked' : '' ?><?= $canEdit ? '' : ' disabled' ?>>
                            <span class="ssx-track" aria-hidden="true"><span></span></span>
                            <span class="ssx-switch-t"><b>Accepting applications</b><small>Off: parishioners see &ldquo;Applications closed&rdquo; instead of the form.</small></span>
                        </label>
                        <div class="pfield ssx-until">
                            <label for="<?= e($key) ?>_until">Close automatically on <span class="opt">(optional)</span></label>
                            <input type="date" id="<?= e($key) ?>_until" name="apply_until" value="<?= e((string)$until) ?>" data-until<?= $canEdit ? '' : ' disabled' ?>>
                            <small>The last day to apply. Leave empty to stay open until you switch it off.</small>
                        </div>
                        <?php if ($s['past']): ?><p class="ss-warn">The deadline (<?= e(sx_day($until)) ?>) has passed. Set a later date or switch applications on to reopen.</p><?php endif; ?>
                    </fieldset>

                    <fieldset class="ssx-group">
                        <legend>Shown beside the form</legend>
                        <?php if ($fields): ?>
                            <div class="ssx-fields">
                                <?php foreach ($fields as $col => $label): ?>
                                    <div class="pfield<?= $col === 'line_brief' || count($fields) === 1 ? ' is-wide' : '' ?>">
                                        <label for="<?= e($key . '_' . $col) ?>"><?= e($label) ?></label>
                                        <input type="<?= $col === 'line_date' ? 'date' : 'text' ?>" id="<?= e($key . '_' . $col) ?>" name="<?= e($col) ?>" maxlength="<?= $col === 'line_brief' ? 200 : 150 ?>" value="<?= e((string)($row[$col] ?? '')) ?>"<?= $canEdit ? '' : ' disabled' ?>
                                               placeholder="<?= e($examples[$col][$key] ?? $examples[$col]['default']) ?>">
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="ss-nonote">This form has no notes beside it.</p>
                        <?php endif; ?>
                    </fieldset>

                    <footer class="ssx-foot">
                        <a class="ssx-link" href="<?= e($reviewUrl($key)) ?>">View applications <?= sx_icon('right', 13) ?></a>
                        <?php if ($canEdit): ?>
                            <span class="ssx-dirty" data-dirty hidden>Unsaved changes</span>
                            <button type="submit" class="ssx-save" data-save disabled><?= sx_icon('check', 15) ?> Save</button>
                        <?php else: ?><span class="ssx-view">View only</span><?php endif; ?>
                    </footer>
                </form>
            </section>
        <?php endforeach; ?>
    </div>
</main>
<script>
// Keep "Accepting applications" and "Close automatically on" in agreement while editing:
// a date from today on switches it on, a past date switches it off, and switching on while the date has passed clears that date.
// The Save button lights up only when something in that card changed.
document.querySelectorAll('.ssx-form').forEach(function (form) {
    var date = form.querySelector('[data-until]'), box = form.querySelector('[data-open]');
    var save = form.querySelector('[data-save]'), dirty = form.querySelector('[data-dirty]');
    if (!date || !box || box.disabled) return;
    var t = new Date(), today = t.getFullYear() + '-' + String(t.getMonth() + 1).padStart(2, '0') + '-' + String(t.getDate()).padStart(2, '0');
    function snap() { return Array.prototype.map.call(form.elements, function (el) { return el.name + '=' + (el.type === 'checkbox' ? el.checked : el.value); }).join('&'); }
    var start = snap();
    function check() { var changed = snap() !== start; save.disabled = !changed; dirty.hidden = !changed; form.closest('.ssx-card').classList.toggle('is-dirty', changed); }
    date.addEventListener('change', function () { if (date.value) box.checked = date.value >= today; check(); });
    box.addEventListener('change', function () { if (box.checked && date.value && date.value < today) date.value = ''; check(); });
    form.addEventListener('input', check);
    form.addEventListener('change', check);
});
// Leaving with unsaved changes: ask first.
window.addEventListener('beforeunload', function (e) {
    if (document.querySelector('.ssx-card.is-dirty') && !window.__ssxSaving) { e.preventDefault(); e.returnValue = ''; }
});
document.querySelectorAll('.ssx-form').forEach(function (f) { f.addEventListener('submit', function () { window.__ssxSaving = true; }); });
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
