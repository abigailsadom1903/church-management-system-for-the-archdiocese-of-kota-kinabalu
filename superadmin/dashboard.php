<?php
require __DIR__ . '/../includes/auth.php';
require_role('super_admin');
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/church_helpers.php';
require __DIR__ . '/../includes/report_tools.php';
require __DIR__ . '/../includes/analytics.php';
require __DIR__ . '/../includes/dash_insights.php';

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

// The filter row scopes everything below it: one church (?church=) or every church, over ?range= months.
$months = an_months($_GET['range'] ?? null);
$churchNames = $pdo->query('SELECT church_info_id, church_name FROM church_info ORDER BY church_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$churchId = (int)($_GET['church'] ?? 0);
if (!isset($churchNames[$churchId])) $churchId = 0;   // 0 = every church

$data = an_data($pdo, $churchId ?: null, $months);
// The briefing always looks at the last 12 months (of every church, or the one picked), whatever period the charts show.
$facts = dash_facts($pdo, $churchId, $months === 12 ? $data : an_data($pdo, $churchId ?: null, 12));

$stats = $pdo->query(
    "SELECT (SELECT COUNT(*) FROM church_info)                            AS churches,
            (SELECT COUNT(*) FROM admin WHERE admin_role = 'church_admin') AS church_admins"
)->fetch();

$stmt = $pdo->prepare(
    "SELECT u.user_name, u.user_verified, u.created_at, c.church_name
       FROM user u
  LEFT JOIN church_info c ON c.church_info_id = u.church_id
      WHERE ? = 0 OR u.church_id = ?
   ORDER BY u.created_at DESC, u.user_id DESC
      LIMIT 6"
);
$stmt->execute([$churchId, $churchId]);
$recent = $stmt->fetchAll();

$pageTitle = 'Super Admin Dashboard';
$roleLabel = 'Super Admin';
include __DIR__ . '/../includes/dashboard_header.php';
?>
<div class="dash-home">
<?php
dash_greeting('Super Admin', $churchId ? $churchNames[$churchId] : 'Archdiocese of Kota Kinabalu',
    $churchId
        ? 'Figures for this church only. Pick &ldquo;All churches&rdquo; below to see the whole archdiocese.'
        : (int)$stats['churches'] . ' churches &middot; ' . (int)$stats['church_admins'] . ' church admins',
    '../report-all.php' . ($churchId ? '?church=' . $churchId : ''));
// Same order as the Church Admin dashboard: briefing, needs attention, analytics (tabs), then the churches and people.
$brief = dash_briefing($churchId, $churchId ? $churchNames[$churchId] : 'All churches of the Archdiocese of Kota Kinabalu', $facts, 'cached');
dash_briefing_card($brief ?? ['headline' => $facts['headline'], 'points' => $facts['plain'], 'ai' => false, 'at' => date('H:i')], $churchId, $brief === null);
dash_attention($pdo, $churchId, $facts['todo'], $dashSacraments, $dashPastoral, $dashPending);
?>

<div class="anx-head">
    <h2 class="dash-section-title">Analytics</h2>
    <?php an_filters($months, $churchNames, $churchId); ?>
</div>
<p class="an-period">Showing <?= e(strtolower(AN_RANGES[$months])) ?><?= $churchId ? ' for ' . e($churchNames[$churchId]) : ' for every church' ?>, from <?= e($data['start']->format('j M Y')) ?> to today.</p>
<?php an_render_tabs($data); ?>

<?php an_churches_table($data); ?>

<section class="panel dbx-members" id="parishioners">
    <?php if ($userFlash = $_SESSION['user_flash'] ?? null): unset($_SESSION['user_flash']); ?>
        <div class="alert success cm-flash" role="status"><?= e($userFlash) ?></div>
    <?php endif; ?>
    <div class="panel-head">
        <h2>Newest parishioners <span class="panel-sub"><?= number_format((float)($data['members']['total'] ?? 0)) ?> registered<?= $churchId ? '' : ' across the archdiocese' ?></span></h2>
        <div class="panel-tools"><a class="btn-new" href="../user-form.php<?= $churchId ? '?church=' . $churchId : '' ?>"><?= ann_icon('plus', 16) ?> Add Parishioner</a></div>
    </div>
    <?php if ($recent): ?>
        <ul class="dbx-people">
            <?php foreach ($recent as $u): ?>
                <li>
                    <span class="dbx-av" aria-hidden="true"><?= e(mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($u['user_name'])), 0, 2))))) ?></span>
                    <span class="dbx-people-t"><b><?= e($u['user_name']) ?></b><small><?= e($u['church_name'] ?? 'No home parish') ?> &middot; joined <?= e(date('j M Y', strtotime($u['created_at']))) ?></small></span>
                    <?php if ($u['user_verified']): ?><span class="dbx-ok" title="Email address verified">Verified</span><?php else: ?><span class="dbx-wait" title="Has not verified their email address yet">Not verified</span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p class="empty">No registrations yet.</p>
    <?php endif; ?>
</section>
</div>
<?php include __DIR__ . '/../includes/dashboard_footer.php'; ?>
