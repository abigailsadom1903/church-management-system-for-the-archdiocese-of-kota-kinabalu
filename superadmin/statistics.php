<?php
require __DIR__ . '/../includes/auth.php';
require_role('super_admin');
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/site_content.php';

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

const STAT_MAX = 999999999;

$rows   = site_stats();
$values = array_column($rows, 'stat_value', 'stat_key');
$errors = [];
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $formError = 'Your session expired. Please try again.';
    } else {
        $clean = [];
        foreach ($rows as $r) {
            $key = $r['stat_key'];
            $raw = (string)($_POST['stats'][$key] ?? '');
            $values[$key] = $raw;                       // keep what they typed if we redisplay the form
            $num = str_replace([',', ' '], '', $raw);   // accept "250,255"
            $int = filter_var($num, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => STAT_MAX]]);
            if ($int === false) {
                $errors[$key] = 'Enter a whole number between 0 and ' . number_format(STAT_MAX) . '.';
            } else {
                $clean[$key] = $int;
            }
        }

        if (!$errors) {
            if (site_data_save(['stats' => $clean, 'stats_changed' => ['at' => date('Y-m-d H:i:s'), 'by' => (string)($_SESSION['user_name'] ?? '')]])) {
                header('Location: ../index.php?saved=1');
                exit;
            }
            $formError = 'The figures could not be saved (the uploads/site folder is not writable).';
        }
    }
}

$pageTitle = 'Edit Statistics';
$roleLabel = 'Super Admin';
include __DIR__ . '/../includes/dashboard_header.php';

// Same icons as the Home page strip (includes/sections/home.php)
$statIcons = [
    'population'  => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    'parishes'    => '<path d="m18 7 4 2v11a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9l4-2"/><path d="M14 22v-4a2 2 0 0 0-4 0v4"/><path d="M18 22V5l-6-3-6 3v17"/><path d="M12 7v5"/><path d="M10 9h4"/>',
    'outstations' => '<path d="M21 10c0 7-9 12-9 12s-9-5-9-12a9 9 0 0 1 18 0Z"/><path d="M12 7v6"/><path d="M9.5 9.5h5"/>',
    'priests'     => '<circle cx="12" cy="7" r="4"/><path d="M5.5 21a6.5 6.5 0 0 1 13 0"/><path d="M11 14.5h2v3h-2Z"/>',
];
$icon = fn(string $k, int $s = 22) => '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($statIcons[$k] ?? '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>') . '</svg>';
$changed = site_data()['stats_changed'] ?? null;
$last = $changed ? ['updated_at' => $changed['at'] ?? null, 'admin_name' => $changed['by'] ?? ''] : null;
$hints = ['population' => 'Baptised Catholics in the archdiocese', 'parishes' => 'Parish churches', 'outstations' => 'Chapels and mission stations', 'priests' => 'Priests serving in the archdiocese'];
$churchCount = (int)$pdo->query('SELECT COUNT(*) FROM church_info')->fetchColumn();
?>
<div class="adx stx">
    <?php back_button('dashboard.php', 'Back to dashboard'); ?>
    <header class="rgx-head adx-head">
        <span class="srx-head-ico" aria-hidden="true"><?= dash_icon('chart', 26) ?></span>
        <div class="rgx-title">
            <span class="rgx-kicker">Home page &middot; The Archdiocese at a glance</span>
            <h1>Home page statistics</h1>
            <p class="rgx-facts"><span>These four figures are shown to every visitor on the public Home page.</span><?php if ($last && $last['updated_at']): ?><span><?= dash_icon('pencil', 13) ?> Last changed <?= e(date('j M Y', strtotime($last['updated_at']))) ?><?= $last['admin_name'] ? ' by ' . e($last['admin_name']) : '' ?></span><?php endif; ?></p>
        </div>
        <a class="ctx-btn" href="../index.php#home" target="_blank" rel="noopener"><?= dash_icon('globe', 15) ?> View on the site</a>
    </header>

    <?php if ($formError): ?><div class="alert" role="alert"><?= e($formError) ?></div><?php endif; ?>

    <form method="post" action="statistics.php" novalidate class="stx-form">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <div class="stx-grid">
            <?php foreach ($rows as $r): $k = $r['stat_key']; ?>
                <label class="ctx-card stx-card<?= isset($errors[$k]) ? ' has-error' : '' ?>" for="stat-<?= e($k) ?>">
                    <span class="stx-ico"><?= $icon($k) ?></span>
                    <span class="stx-label"><b><?= e($r['stat_label']) ?></b><small><?= e($hints[$k] ?? '') ?></small></span>
                    <input type="text" inputmode="numeric" id="stat-<?= e($k) ?>" name="stats[<?= e($k) ?>]" value="<?= e((string)$values[$k]) ?>" data-key="<?= e($k) ?>" required<?= ($_GET['focus'] ?? '') === $k ? ' autofocus' : '' ?> autocomplete="off">
                    <?php if (isset($errors[$k])): ?><span class="row-error"><?= e($errors[$k]) ?></span>
                    <?php elseif ($k === 'parishes' && (int)$values[$k] !== $churchCount): ?><span class="stx-note"><?= dash_icon('church', 12) ?> <?= $churchCount ?> churches are listed in the system</span><?php endif; ?>
                </label>
            <?php endforeach; ?>
        </div>

        <section class="stx-preview" aria-label="Preview">
            <p class="stx-preview-k"><?= dash_icon('globe', 13) ?> Preview: how the Home page shows it</p>
            <div class="stx-strip">
                <?php foreach ($rows as $r): $k = $r['stat_key']; ?>
                    <div><span class="stx-strip-ico"><?= $icon($k, 20) ?></span><b data-show="<?= e($k) ?>"><?= is_numeric(str_replace([',', ' '], '', (string)$values[$k])) ? number_format((int)str_replace([',', ' '], '', (string)$values[$k])) : '&mdash;' ?></b><span><?= e($r['stat_label']) ?></span></div>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="efx-bar">
            <p><?= dash_icon('pencil', 14) ?> Commas are fine, e.g. 250,255. Saving opens the Home page so you can check it.</p>
            <div>
                <a href="dashboard.php" class="efx-cancel">Cancel</a>
                <button type="submit" class="efx-save"><?= dash_icon('trend-up', 15) ?> Save changes</button>
            </div>
        </div>
    </form>
</div>
<script>
(function () {
    // The preview follows what is typed.
    document.querySelectorAll('.stx-card input').forEach(function (inp) {
        var out = document.querySelector('[data-show="' + inp.dataset.key + '"]');
        inp.addEventListener('input', function () {
            var n = inp.value.replace(/[,\s]/g, '');
            out.textContent = /^\d+$/.test(n) ? Number(n).toLocaleString('en-US') : '—';
        });
    });
})();
</script>
<?php include __DIR__ . '/../includes/dashboard_footer.php'; ?>
