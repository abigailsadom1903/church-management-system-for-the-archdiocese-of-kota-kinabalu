<?php
// Priest schedule for one parish: what needs reassignment, requests without a priest and upcoming bookings.
// Church Admin: their own parish. Super Admin: any parish, view only. Nobody else.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Priest Schedule');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/priest_helpers.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['church_admin', 'super_admin'], true)) { header('Location: index.php'); exit; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

$churches = $pdo->query('SELECT church_info_id, church_name FROM church_info ORDER BY church_name')->fetchAll();
$byId = array_column($churches, null, 'church_info_id');
$churchId = pick_church_id($pdo, $byId, $role === 'super_admin' ? (int)($_GET['church'] ?? 0) : 0);   // a Church Admin: own parish, never from the URL
if (!pa_viewer_of($pdo, $churchId)) { header('Location: index.php'); exit; }
$canEdit = pa_admin_of($pdo, $churchId);

// ---- What to show -----------------------------------------------------------------------------------------
$st = $pdo->prepare("SELECT a.*, p.priest_name, r.service AS req_service
                       FROM priest_assignments a LEFT JOIN church_priests p ON p.priest_id = a.priest_id
                  LEFT JOIN pastoral_requests r ON r.request_id = a.request_id
                      WHERE a.church_id = ? AND a.status IN ('proposed','accepted','needs_reassignment')
                        AND (a.ends_at > NOW() - INTERVAL 1 DAY OR a.status = 'needs_reassignment')
                      ORDER BY a.status <> 'needs_reassignment', a.starts_at");
$st->execute([$churchId]);
$live = $st->fetchAll();
$flagged = array_values(array_filter($live, fn($a) => $a['status'] === 'needs_reassignment'));
$upcoming = array_values(array_filter($live, fn($a) => $a['status'] !== 'needs_reassignment'));
$counts = ['flag' => count($flagged), 'wait' => count(array_filter($upcoming, fn($a) => $a['status'] === 'proposed')), 'ok' => count(array_filter($upcoming, fn($a) => $a['status'] === 'accepted'))];

// Requests that still need a priest: sent, not declined, and no live booking.
$st = $pdo->prepare("SELECT r.* FROM pastoral_requests r
                      WHERE r.church_id = ? AND r.status IN ('submitted','review','given') AND r.service IN ('" . implode("','", array_keys(PA_SERVICES)) . "')
                        AND NOT EXISTS (SELECT 1 FROM priest_assignments a WHERE a.request_id = r.request_id AND a.status <> 'cancelled')
                      ORDER BY r.created_at");
$st->execute([$churchId]);
$unassigned = array_values(array_filter($st->fetchAll(), fn($r) => !($w = pa_request_window($r)) || $w[1] > time()));
$priests = pa_priests($pdo, $churchId);

/** Short label for a booking (never the address or the person's name). */
$what = fn(array $a) => pa_service_label($a['service']) . ' · ' . pc_ref((int)$a['request_id']);
$link = fn(array $a) => 'pastoral-assign.php?id=' . (int)$a['request_id'];

$pageTitle = 'Priest Schedule';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page pa-page">
    <?php back_button($role === 'super_admin' ? 'superadmin/dashboard.php' : 'pastoral-manage.php', $role === 'super_admin' ? 'Back to dashboard' : 'Back to pastoral requests'); ?>
    <section class="pa-hero">
        <span class="pa-hero-ico" aria-hidden="true"><?= ev_icon('calendar', 24) ?></span>
        <div class="pa-hero-text">
            <p class="pa-kicker">Pastoral care &middot; <?= e($byId[$churchId]['church_name']) ?></p>
            <h1>Priest Schedule</h1>
            <p class="pa-meta"><span><?= count($priests) ?> active priests</span><span><?= count($unassigned) ?> requests without a priest</span></p>
        </div>
        <div class="pa-hero-links">
            <a class="pa-hero-link" href="pastoral-timetable.php<?= $role === 'super_admin' ? '?church=' . $churchId : '' ?>"><?= ev_icon('calendar', 14) ?> Weekly timetable</a>
            <?php if ($canEdit): ?><a class="pa-hero-link" href="priests-manage.php"><?= ev_icon('users', 14) ?> Priests &amp; leave</a><?php endif; ?>
        </div>
        <dl class="pa-stats">
            <div class="<?= $counts['flag'] ? 'is-flag' : '' ?>"><dt>Needs reassignment</dt><dd><?= $counts['flag'] ?></dd></div>
            <div><dt>Awaiting priest</dt><dd><?= $counts['wait'] ?></dd></div>
            <div><dt>Confirmed</dt><dd><?= $counts['ok'] ?></dd></div>
        </dl>
    </section>
    <?php if ($role === 'super_admin'): ?>
        <form method="get" class="sr-church"><label for="ps-church">Church</label>
            <select id="ps-church" name="church" onchange="this.form.submit()"><?php foreach ($churches as $c): ?><option value="<?= (int)$c['church_info_id'] ?>" <?= (int)$c['church_info_id'] === $churchId ? 'selected' : '' ?>><?= e($c['church_name']) ?></option><?php endforeach; ?></select></form>
    <?php endif; ?>

    <?php if ($flagged): ?>
        <section class="pa-card is-flag-card">
            <h2 class="pa-h2"><?= ev_icon('bell', 18) ?> Needs Reassignment</h2>
            <ul class="pa-rows">
                <?php foreach ($flagged as $a): ?>
                    <li class="pa-row is-flag">
                        <span class="pa-row-when"><?= e(pa_time_text(strtotime($a['starts_at']), strtotime($a['ends_at']))) ?></span>
                        <span class="pa-row-what"><b><?= e($what($a)) ?></b><small><?= e($a['priest_name'] ?: '—') ?> &middot; <?= $a['flag_reason'] === 'leave' ? 'on leave' : 'declined' ?></small></span>
                        <a class="pa-btn is-warn" href="<?= e($link($a)) ?>">Reassign</a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($unassigned): ?>
        <section class="pa-card">
            <h2 class="pa-h2">Requests without a priest</h2>
            <ul class="pa-rows">
                <?php foreach ($unassigned as $r): $w = pa_request_window($r); ?>
                    <li class="pa-row">
                        <span class="pa-row-when"><?= $w ? e(pa_time_text($w[0], $w[1])) : 'No time given' ?></span>
                        <span class="pa-row-what"><b><?= e(pa_service_label($r['service'])) ?> &middot; <?= e(pc_ref((int)$r['request_id'])) ?></b><small><?= e(pc_status($r['status'])[0]) ?></small></span>
                        <a class="pa-btn" href="pastoral-assign.php?id=<?= (int)$r['request_id'] ?>"><?= $canEdit ? 'Assign' : 'View' ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <section class="pa-card">
        <h2 class="pa-h2">Upcoming bookings</h2>
        <?php if (!$upcoming): ?><p class="ann-empty">Nothing booked yet.</p><?php endif; ?>
        <?php $day = ''; foreach ($upcoming as $a): $d = date('l j F', strtotime($a['starts_at'])); [$sl, $sc] = PA_STATUS[$a['status']]; ?>
            <?php if ($d !== $day): $day = $d; ?><h3 class="pa-day"><?= e($d) ?></h3><?php endif; ?>
            <a class="pa-row is-link" href="<?= e($link($a)) ?>">
                <span class="pa-row-when"><?= e(date('g:i', strtotime($a['starts_at'])) . '–' . date('g:i A', strtotime($a['ends_at']))) ?></span>
                <span class="pa-row-what"><b><?= e($what($a)) ?></b><small><?= e($a['priest_name'] ?: '—') ?></small></span>
                <span class="pa-status <?= e($sc) ?>"><?= e($sl) ?></span>
            </a>
        <?php endforeach; ?>
    </section>

</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
