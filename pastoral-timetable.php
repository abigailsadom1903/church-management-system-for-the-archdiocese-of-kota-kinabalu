<?php
// Priest timetable: every booking a priest has said yes to (priest_assignments with status accepted, plus the ones
// already completed), one week at a time, as a grid by day and hour and as a list for each day.
//   Church Admin: their own parish, all priests or one. Super Admin: any parish, view only.
//   A priest signed in with their linked account (see priest-portal.php): only their OWN week.
// Prints as one priest's week, with the place and who to call, to hand to the priest.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Priest Timetable');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/priest_helpers.php';
require __DIR__ . '/includes/report_tools.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$role = $_SESSION['role'] ?? '';
$me = pa_my_priest($pdo);   // a signed-in priest: their own timetable only
$isAdmin = in_array($role, ['church_admin', 'super_admin'], true);
if (!$isAdmin && !$me) { header('Location: index.php'); exit; }

$churches = $pdo->query('SELECT church_info_id, church_name FROM church_info ORDER BY church_name')->fetchAll();
$byId = array_column($churches, null, 'church_info_id');
if ($me) {
    $churchId = (int)$me['church_id'];
} else {
    $churchId = pick_church_id($pdo, $byId, $role === 'super_admin' ? (int)($_GET['church'] ?? 0) : 0);   // a Church Admin: own parish, never from the URL
    if (!pa_viewer_of($pdo, $churchId)) { header('Location: index.php'); exit; }
}
$church = $byId[$churchId];

// Priests on the timetable: a priest sees only themself; an admin all the parish's priests (also inactive ones, who
// may still have bookings) and can narrow it to one.
$priests = [];
foreach (pa_priests($pdo, $churchId, false) as $p) $priests[(int)$p['priest_id']] = $p;
if ($me) $priests = [(int)$me['priest_id'] => $priests[(int)$me['priest_id']] ?? $me];
$priestId = $me ? (int)$me['priest_id'] : (isset($priests[(int)($_GET['priest'] ?? 0)]) ? (int)$_GET['priest'] : 0);
$colour = [];   // each priest keeps one colour
$i = 0;
foreach (array_keys($priests) as $pid) $colour[$pid] = 'ptt-c' . ($i++ % 6);

// The week shown: Monday to Sunday around ?week= (any date in it); this week by default.
$given = (string)($_GET['week'] ?? '');
$day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $given) && strtotime($given) ? strtotime($given) : time();
$monday = strtotime(date('Y-m-d', $day) . ' -' . ((int)date('N', $day) - 1) . ' days');
$days = [];
for ($d = 0; $d < 7; $d++) $days[] = date('Y-m-d', strtotime('+' . $d . ' days', $monday));
$today = date('Y-m-d');

$sql = "SELECT a.*, p.priest_name, r.details, r.service AS req_service, u.user_name, u.user_phone, u.user_email
          FROM priest_assignments a
          JOIN church_priests p ON p.priest_id = a.priest_id
     LEFT JOIN pastoral_requests r ON r.request_id = a.request_id
     LEFT JOIN user u ON u.user_id = r.user_id
         WHERE a.church_id = ? AND a.status IN ('accepted', 'completed')
           AND a.starts_at >= ? AND a.starts_at < DATE_ADD(?, INTERVAL 1 DAY)";
$params = [$churchId, $days[0], $days[6]];
if ($priestId) { $sql .= ' AND a.priest_id = ?'; $params[] = $priestId; }
$st = $pdo->prepare($sql . ' ORDER BY a.starts_at, p.sort_order');
$st->execute($params);
$bookings = $st->fetchAll();

// Rows of the grid: 7 AM to 8 PM, stretched to fit any booking outside that.
$hours = [7, 20];
$grid = [];   // date => hour => [booking, ...]
foreach ($bookings as $a) {
    $t = strtotime($a['starts_at']);
    $hours[] = (int)date('G', $t);
    $grid[date('Y-m-d', $t)][(int)date('G', $t)][] = $a;
}
$hours = range(min($hours), max($hours));

/** What the booking is, and its request number. */
$what = fn(array $a) => pa_service_label($a['service']);
$sub = fn(array $a) => pc_ref((int)$a['request_id']);
/** Where the priest goes. */
$placeOf = function (array $a): string {
    $f = PA_SERVICES[$a['service']][2] ?? null;
    $d = json_decode((string)$a['details'], true) ?: [];
    return $f ? (string)($d[$f] ?? '') : 'Church office';
};
/** Who to call: the contact person on the form, else the person who asked. */
$contactOf = function (array $a): string {
    $d = json_decode((string)$a['details'], true) ?: [];
    $name = (string)($d['contact_name'] ?? '') ?: (string)($d['owner_name'] ?? '') ?: (string)$a['user_name'];
    $phone = (string)($d['contact_phone'] ?? '') ?: (string)($a['user_phone'] ?: $a['user_email']);
    return trim($name . ($phone !== '' ? ' · ' . $phone : ''));
};
/** Who it is for (patient, deceased, house owner, or the counselling session type). */
$forOf = function (array $a) use ($pdo): string {
    $d = json_decode((string)$a['details'], true) ?: [];
    return pc_summary((string)$a['req_service'], $d);
};
$link = fn(array $a) => $me ? 'priest-portal.php#a' . (int)$a['assignment_id']
    : 'pastoral-assign.php?id=' . (int)$a['request_id'];
$url = function (array $extra) use ($role, $churchId, $priestId, $monday, $me): string {
    $q = array_merge(['church' => $role === 'super_admin' ? $churchId : '', 'week' => date('Y-m-d', $monday), 'priest' => $me ? '' : ($priestId ?: '')], $extra);
    return 'pastoral-timetable.php?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null));
};
$weekLabel = date('j M', $monday) . ' – ' . date('j M Y', strtotime($days[6]));
$who = $priestId ? $priests[$priestId]['priest_name'] : 'All priests';

$pageTitle = $me ? 'My Timetable' : 'Priest Timetable';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page pa-page ptt-page">
    <?php if ($me): back_button('priest-portal.php', 'Back to my assignments');
    else: back_button('pastoral-schedule.php' . ($role === 'super_admin' ? '?church=' . $churchId : ''), 'Back to the priest schedule'); endif; ?>
    <section class="pa-hero no-print">
        <span class="pa-hero-ico" aria-hidden="true"><?= ev_icon('calendar', 24) ?></span>
        <div class="pa-hero-text">
            <p class="pa-kicker">Pastoral care &middot; <?= e($church['church_name']) ?></p>
            <h1><?= $me ? 'My Timetable' : 'Priest Timetable' ?></h1>
            <p class="pa-meta"><span><?= e($who) ?></span><span><?= count($bookings) ?> confirmed this week</span></p>
        </div>
    </section>

    <form method="get" class="sr-filter ptt-bar">
        <?php if ($role === 'super_admin' && !$me): ?>
            <select name="church" aria-label="Church" onchange="if (this.form.priest) this.form.priest.value=''; this.form.submit()">
                <?php foreach ($churches as $c): ?><option value="<?= (int)$c['church_info_id'] ?>" <?= (int)$c['church_info_id'] === $churchId ? 'selected' : '' ?>><?= e($c['church_name']) ?></option><?php endforeach; ?>
            </select>
        <?php endif; ?>
        <input type="hidden" name="week" value="<?= e(date('Y-m-d', $monday)) ?>">
        <?php if (!$me): ?>
            <select name="priest" aria-label="Priest" onchange="this.form.submit()">
                <option value="">All priests</option>
                <?php foreach ($priests as $pid => $p): ?><option value="<?= $pid ?>" <?= $priestId === $pid ? 'selected' : '' ?>><?= e($p['priest_name']) ?></option><?php endforeach; ?>
            </select>
        <?php endif; ?>
        <nav class="ptt-week" aria-label="Week">
            <a class="ptt-arrow" href="<?= e($url(['week' => date('Y-m-d', strtotime('-7 days', $monday))])) ?>" aria-label="Previous week">&lsaquo;</a>
            <b><?= e($weekLabel) ?></b>
            <a class="ptt-arrow" href="<?= e($url(['week' => date('Y-m-d', strtotime('+7 days', $monday))])) ?>" aria-label="Next week">&rsaquo;</a>
            <?php if (!in_array($today, $days, true)): ?><a class="ptt-today" href="<?= e($url(['week' => $today])) ?>">This week</a><?php endif; ?>
        </nav>
        <span class="sr-spacer"></span>
        <button type="button" class="sr-print" onclick="window.print()" aria-label="Print this week" title="<?= $priestId ? 'Print ' . e($who) . '’s week' : 'Print (choose one priest first to print their own week)' ?>"><?= sx_icon('print', 18) ?></button>
    </form>

    <?php print_heading('Pastoral Timetable: ' . $who, $church['church_name'], ['Week' => $weekLabel, 'Bookings' => (string)count($bookings)]); ?>

    <?php if (!$priests): ?>
        <p class="ann-empty">This parish has no priests yet.<?= $role === 'church_admin' ? ' Add them on <a href="priests-manage.php">Priests &amp; leave</a>.' : '' ?></p>
    <?php else: ?>
        <?php if (!$priestId && count($priests) > 1): ?>
            <ul class="ptt-key no-print" aria-label="Priests">
                <?php foreach ($priests as $pid => $p): ?><li><a class="<?= $colour[$pid] ?>" href="<?= e($url(['priest' => $pid])) ?>"><i></i><?= e($p['priest_name']) ?></a></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <div class="ptt-grid-wrap">
            <table class="ptt-grid">
                <caption class="sr-only">Confirmed bookings, <?= e($weekLabel) ?></caption>
                <thead>
                    <tr><th scope="col" class="ptt-hcol"><span class="sr-only">Time</span></th>
                        <?php foreach ($days as $d): ?><th scope="col" class="<?= $d === $today ? 'is-today' : '' ?>"><?= e(date('D', strtotime($d))) ?><b><?= e(date('j', strtotime($d))) ?></b></th><?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($hours as $h): ?>
                    <tr>
                        <th scope="row" class="ptt-hcol"><?= e(date('g A', mktime($h, 0))) ?></th>
                        <?php foreach ($days as $d): ?>
                            <td class="<?= $d === $today ? 'is-today' : '' ?>">
                                <?php foreach ($grid[$d][$h] ?? [] as $a): ?>
                                    <a class="ptt-item <?= $colour[(int)$a['priest_id']] ?? 'ptt-c0' ?><?= $a['status'] === 'completed' ? ' is-done' : '' ?>" href="<?= e($link($a)) ?>">
                                        <time><?= e(date('g:i', strtotime($a['starts_at'])) . '–' . date('g:i', strtotime($a['ends_at']))) ?></time>
                                        <b><?= e($what($a)) ?></b>
                                        <?php if (!$priestId): ?><span><?= e($a['priest_name']) ?></span><?php endif; ?>
                                        <small><?= e($sub($a)) ?></small>
                                    </a>
                                <?php endforeach; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <section class="ptt-agenda" aria-labelledby="ptt-ag">
            <h2 id="ptt-ag" class="pa-h2">This week<?= $priestId && !$me ? ': ' . e($who) : '' ?></h2>
            <?php if (!$bookings): ?>
                <p class="ann-empty">Nothing confirmed this week. A booking appears here once the priest says yes.</p>
            <?php else: ?>
                <?php $last = ''; foreach ($bookings as $a):
                    $d = date('Y-m-d', strtotime($a['starts_at']));
                    $place = $placeOf($a); $contact = $contactOf($a); $for = $forOf($a);
                ?>
                    <?php if ($d !== $last): if ($last !== '') echo '</ol>'; $last = $d; ?>
                        <h3 class="ptt-day<?= $d === $today ? ' is-today' : '' ?>"><?= e(date('l, j F', strtotime($d))) ?><?= $d === $today ? ' <span>Today</span>' : '' ?></h3>
                        <ol class="ptt-list">
                    <?php endif; ?>
                    <li class="<?= $a['status'] === 'completed' ? 'is-done' : '' ?>">
                        <time><?= e(date('g:i A', strtotime($a['starts_at']))) ?><small>to <?= e(date('g:i A', strtotime($a['ends_at']))) ?></small></time>
                        <div>
                            <p class="ptt-what"><b><?= e($what($a)) ?></b><?= $for !== '' ? ' &middot; ' . e($for) : '' ?>
                                <a class="no-print ptt-ref" href="<?= e($link($a)) ?>"><?= e($sub($a)) ?></a><span class="print-only ptt-ref"><?= e($sub($a)) ?></span>
                                <?php if ($a['status'] === 'completed'): ?><span class="pa-status is-done">Completed</span><?php endif; ?></p>
                            <?php if (!$priestId): ?><p><span class="ptt-dot <?= $colour[(int)$a['priest_id']] ?? 'ptt-c0' ?>"></span><?= e($a['priest_name']) ?></p><?php endif; ?>
                            <?php if ($place !== ''): ?><p class="ptt-place"><?= ev_icon('pin', 13) ?> <?= e($place) ?></p><?php endif; ?>
                            <?php if ($contact !== ''): ?><p class="ptt-contact">Contact: <?= e($contact) ?></p><?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
