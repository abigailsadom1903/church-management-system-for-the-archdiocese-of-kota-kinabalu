<?php
require __DIR__ . '/../includes/auth.php';
require_role('church_admin');
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/church_helpers.php';
require __DIR__ . '/../includes/report_tools.php';
require __DIR__ . '/../includes/analytics.php';
require __DIR__ . '/../includes/dash_insights.php';

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

$adminId = (int)$_SESSION['user_id'];

$stmt = $pdo->prepare(
    "SELECT a.church_id, c.church_name, c.church_location, c.church_contact_details, c.church_office_hours, " . PRIEST_NAMES_SQL . " AS church_priest
       FROM admin a
  LEFT JOIN church_info c ON c.church_info_id = a.church_id
      WHERE a.admin_id = ?"
);
$stmt->execute([$adminId]);
$church = $stmt->fetch();
$churchId = (int)($church['church_id'] ?? 0);   // 0 = not linked to a church, matches no users

$months = an_months($_GET['range'] ?? null);
$data = $churchId ? an_data($pdo, $churchId, $months) : null;   // never fall back to every church
// The briefing always looks at the last 12 months, whatever period the charts show.
$facts = $churchId ? dash_facts($pdo, $churchId, $months === 12 ? $data : an_data($pdo, $churchId, 12)) : null;

$stmt = $pdo->prepare(
    "SELECT user_name, user_verified, created_at
       FROM user WHERE church_id = ?
   ORDER BY created_at DESC, user_id DESC LIMIT 6"
);
$stmt->execute([$churchId]);
$members = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM financial_records WHERE record_type = 'donation' AND church_id = ? AND status = 'pending'");
$stmt->execute([$churchId]);
$pendingDonations = (int)$stmt->fetchColumn();

$pageTitle = 'Church Admin Dashboard';
$roleLabel = 'Church Admin';
$dashPending = $pendingDonations;   // shown as a badge on the navbar's Donations item
include __DIR__ . '/../includes/dashboard_header.php';
?>
<div class="dash-home">
<?php
$waiting = array_filter([
    'sacrament application' => $dashSacraments, 'pastoral request' => $dashPastoral, 'donation' => $dashPending,
]);
$waitingText = implode(', ', array_map(fn($what, $n) => $n . ' ' . $what . ($n === 1 ? '' : 's'), array_keys($waiting), $waiting));
dash_greeting('Church Admin', $church['church_name'] ?? 'No church assigned',
    $waiting ? e($waitingText . ' waiting for your review') . '.' : 'Nothing is waiting for review. Manage your parish announcements, bulletins, events and donations.',
    '../report-all.php');
if ($facts) {
    // A saved AI briefing shows straight away; otherwise the plain one shows and the AI is asked in the background.
    $brief = dash_briefing($churchId, (string)$church['church_name'], $facts, 'cached');
    dash_briefing_card($brief ?? ['headline' => $facts['headline'], 'points' => $facts['plain'], 'ai' => false, 'at' => date('H:i')], $churchId, $brief === null);
    dash_attention($pdo, $churchId, $facts['todo'], $dashSacraments, $dashPastoral, $dashPending);
} else {
    dash_review_band($pdo, $churchId, $dashSacraments, $dashPastoral, $dashPending);
}
?>

<?php if ($data): ?>
    <div class="anx-head">
        <h2 class="dash-section-title">Analytics</h2>
        <?php an_filters($months); ?>
    </div>
    <p class="an-period">Showing <?= e(strtolower(AN_RANGES[$months])) ?>, from <?= e($data['start']->format('j M Y')) ?> to today.</p>
    <?php an_render_tabs($data); ?>
<?php endif; ?>

<section class="panel dbx-members" id="parishioners">
    <?php if ($userFlash = $_SESSION['user_flash'] ?? null): unset($_SESSION['user_flash']); ?>
        <div class="alert success cm-flash" role="status"><?= e($userFlash) ?></div>
    <?php endif; ?>
    <div class="panel-head">
        <h2>Newest parishioners <span class="panel-sub"><?= number_format((float)($data['members']['total'] ?? 0)) ?> registered</span></h2>
        <?php if ($churchId): ?>
            <div class="panel-tools">
                <a class="panel-link" href="../church-information.php">Church information &rarr;</a>
                <a class="btn-new" href="../user-form.php"><?= ann_icon('plus', 16) ?> Add Parishioner</a>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($members): ?>
        <ul class="dbx-people">
            <?php foreach ($members as $m): ?>
                <li>
                    <span class="dbx-av" aria-hidden="true"><?= e(mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($m['user_name'])), 0, 2))))) ?></span>
                    <span class="dbx-people-t"><b><?= e($m['user_name']) ?></b><small>Joined <?= e(date('j M Y', strtotime($m['created_at']))) ?></small></span>
                    <?php if ($m['user_verified']): ?><span class="dbx-ok" title="Email address verified">Verified</span><?php else: ?><span class="dbx-wait" title="Has not verified their email address yet">Not verified</span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p class="empty"><?= $churchId ? 'No parishioners have registered with your church yet.' : 'Your account is not linked to a church yet. Please contact the Super Admin.' ?></p>
    <?php endif; ?>
</section>
</div>
<?php include __DIR__ . '/../includes/dashboard_footer.php'; ?>
