<?php
// Priest schedule for one parish, on one card: totals, a priest filter, what still needs a priest, and the upcoming
// appointments day by day. Every item opens its assignment card (pastoral-assign.php).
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
$st = $pdo->prepare("SELECT a.*, p.priest_name
                       FROM priest_assignments a LEFT JOIN church_priests p ON p.priest_id = a.priest_id
                      WHERE a.church_id = ? AND a.status IN ('proposed','accepted','needs_reassignment')
                        AND (a.ends_at > NOW() - INTERVAL 1 DAY OR a.status = 'needs_reassignment')
                      ORDER BY a.starts_at");
$st->execute([$churchId]);
$live = $st->fetchAll();

// The priest filter: the parish's active priests, and anyone else who still has a booking here.
$priests = array_column(pa_priests($pdo, $churchId), 'priest_name', 'priest_id');
foreach ($live as $a) if ($a['priest_id']) $priests += [$a['priest_id'] => $a['priest_name']];
$only = isset($priests[(int)($_GET['priest'] ?? 0)]) ? (int)$_GET['priest'] : 0;
if ($only) $live = array_filter($live, fn($a) => (int)$a['priest_id'] === $only);
$flagged = array_filter($live, fn($a) => $a['status'] === 'needs_reassignment');
$upcoming = array_filter($live, fn($a) => $a['status'] !== 'needs_reassignment');
$nOk = count(array_filter($upcoming, fn($a) => $a['status'] === 'accepted'));

// Requests that still need a priest: sent, not declined, no live booking, and not in the past.
$unassigned = [];
if (!$only) {
    $st = $pdo->prepare("SELECT r.* FROM pastoral_requests r
                          WHERE r.church_id = ? AND r.status IN ('submitted','review','given') AND r.service IN ('" . implode("','", array_keys(PA_SERVICES)) . "')
                            AND NOT EXISTS (SELECT 1 FROM priest_assignments a WHERE a.request_id = r.request_id AND a.status <> 'cancelled')
                          ORDER BY r.created_at");
    $st->execute([$churchId]);
    $unassigned = array_filter($st->fetchAll(), fn($r) => !($w = pa_request_window($r)) || $w[1] > time());
}

/** One appointment card; it opens the assignment card. Never the address or the parishioner's name. $s, $e: null = no time given. */
function schedule_card(int $requestId, string $service, ?int $s, ?int $e, string $pill, string $pillClass, string $who, bool $withDate = false): void
{
    $time = !$s ? 'No time given' : ($withDate ? pa_time_text($s, $e) : date(date('A', $s) === date('A', $e) ? 'g:i' : 'g:i A', $s) . ' – ' . date('g:i A', $e));
    ?>
    <a class="psx-item<?= $pillClass === 'is-flag' ? ' is-flag' : '' ?>" href="pastoral-assign.php?id=<?= $requestId ?>">
        <span class="psx-top"><span><?= e($time) ?></span><span class="pcx-pill <?= e($pillClass) ?>"><?= e($pill) ?></span></span>
        <b><?= e(pa_service_label($service)) ?></b>
        <small><?= e(pc_ref($requestId)) ?></small>
        <span class="psx-who"><?= ev_icon('user', 18) ?> <?= e($who) ?></span>
    </a>
    <?php
}

$churchQ = $role === 'super_admin' ? '?church=' . $churchId : '';
$pageTitle = 'Priest Schedule';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page pcx psx">
    <?php back_button($role === 'super_admin' ? 'superadmin/dashboard.php' : 'pastoral-manage.php', $role === 'super_admin' ? 'Back to dashboard' : 'Back to requests'); ?>
    <div class="pcx-card">
        <header class="pcx-head psx-head">
            <?= ev_icon('calendar', 32) ?>
            <div><h1>Pastoral Care Schedule</h1><p><?= e($byId[$churchId]['church_name']) ?></p></div>
        </header>

        <dl class="psx-stats">
            <div><dd><?= count($upcoming) ?></dd><dt>Appointment<?= count($upcoming) === 1 ? '' : 's' ?></dt></div>
            <div><dd><?= $nOk ?></dd><dt>Confirmed</dt></div>
            <div><dd><?= count($upcoming) - $nOk ?></dd><dt>Awaiting Reply</dt></div>
        </dl>

        <form method="get" class="psx-filter">
            <?php if ($role === 'super_admin'): ?>
                <span class="pcx-select"><select name="church" aria-label="Church" onchange="if (this.form.priest) this.form.priest.value = 0; this.form.submit()"><?php foreach ($churches as $c): ?><option value="<?= (int)$c['church_info_id'] ?>" <?= (int)$c['church_info_id'] === $churchId ? 'selected' : '' ?>><?= e($c['church_name']) ?></option><?php endforeach; ?></select><?= ev_icon('down', 18) ?></span>
            <?php endif; ?>
            <span class="pcx-select"><select name="priest" aria-label="Priest" onchange="this.form.submit()"><option value="0">All priests</option><?php foreach ($priests as $pid => $name): ?><option value="<?= (int)$pid ?>" <?= (int)$pid === $only ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select><?= ev_icon('down', 18) ?></span>
            <noscript><button type="submit" class="pcx-btn is-plain">Show</button></noscript>
        </form>

        <?php if ($flagged || $unassigned): ?>
            <h2 class="psx-day is-flag"><?= ev_icon('bell', 20) ?> Needs a priest</h2>
            <?php
            foreach ($flagged as $a) schedule_card((int)$a['request_id'], $a['service'], strtotime($a['starts_at']), strtotime($a['ends_at']), PA_STATUS[$a['status']][0], 'is-flag',
                ($a['priest_name'] ?: 'The priest') . ($a['flag_reason'] === 'leave' ? ' is on leave' : ' can’t take it'), true);
            foreach ($unassigned as $r) { $w = pa_request_window($r); schedule_card((int)$r['request_id'], $r['service'], $w[0] ?? null, $w[1] ?? null, 'Pending Assignment', 'is-new', 'Not assigned yet', true); }
            ?>
        <?php endif; ?>

        <?php $day = '';
        foreach ($upcoming as $a) {
            $s = strtotime($a['starts_at']);
            if (date('Y-m-d', $s) !== $day) {
                $day = date('Y-m-d', $s);
                echo '<h2 class="psx-day">' . ev_icon('calendar', 20) . ' ' . e(date('j F Y', $s)) . ' <small>' . e($day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('+1 day')) ? 'Tomorrow' : date('l', $s))) . '</small></h2>';
            }
            schedule_card((int)$a['request_id'], $a['service'], $s, strtotime($a['ends_at']), PA_STATUS[$a['status']][0], PA_STATUS[$a['status']][1], $a['priest_name'] ?: 'No priest');
        }
        if (!$upcoming): ?><p class="psx-empty"><?= $only ? e($priests[$only]) . ' has no upcoming appointments.' : 'No upcoming appointments.' ?></p><?php endif; ?>

        <div class="pcx-links">
            <a href="pastoral-timetable.php<?= $churchQ ?>">Weekly timetable</a>
            <?php if ($canEdit): ?><a href="priests-manage.php">Priests &amp; leave</a><?php endif; ?>
        </div>
    </div>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
