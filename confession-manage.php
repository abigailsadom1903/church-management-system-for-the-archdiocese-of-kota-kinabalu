<?php
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/church_helpers.php';
require __DIR__ . '/includes/sacrament_helpers.php';
require __DIR__ . '/includes/user_mail.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Church Admins and the Super Admin only.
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

// The church: a Church Admin's own church (never from the form); the Super Admin can choose.
$churches = $pdo->query('SELECT church_info_id, church_name FROM church_info ORDER BY church_name')->fetchAll();
$byId = array_column($churches, null, 'church_info_id');
$churchId = pick_church_id($pdo, $byId, (int)($_GET['church'] ?? $_POST['church'] ?? 0));
if (!can_manage_church($pdo, $churchId)) {
    header('Location: ' . $dashboard);
    exit;
}
$church = $byId[$churchId];

$today = date('Y-m-d');
$validDate = function (string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d && $d >= '2000-01-01' && $d <= '2100-12-31';
};
$date = (string)($_GET['date'] ?? $_POST['date'] ?? '');
if (!$validDate($date)) $date = '';
$month = (string)($_GET['month'] ?? ($date ? substr($date, 0, 7) : date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');

$flash = $_SESSION['confession_flash'] ?? null;
unset($_SESSION['confession_flash']);
$error = '';
$form = null;   // values to show in the Add/Edit form after a failed save
$notesDraft = null;   // the notes as typed, after a failed save

/** The active (not cancelled) bookings of a day, per time. */
function day_bookings(PDO $pdo, int $churchId, string $date): array
{
    $stmt = $pdo->prepare(
        "SELECT a.application_id, a.status, a.details, u.user_name, u.user_phone
           FROM sacrament_applications a JOIN user u ON u.user_id = a.user_id
          WHERE a.sacrament = 'confession' AND a.church_id = ? AND a.status <> 'draft'
            AND JSON_UNQUOTE(JSON_EXTRACT(a.details, '$.date')) = ?"
    );
    $stmt->execute([$churchId, $date]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $d = json_decode((string)$r['details'], true) ?: [];
        $r['time'] = (string)($d['time'] ?? '');
        $out[] = $r;
    }
    usort($out, fn($a, $b) => strcmp($a['time'], $b['time']) ?: $a['application_id'] <=> $b['application_id']);
    return $out;
}

// ---- POST actions ---------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif ($action === 'save_notes') {
        $notes = trim(str_replace("\r\n", "\n", (string)($_POST['notes'] ?? '')));
        if (mb_strlen($notes) > 1000) {
            $error = 'Please keep the notes under 1,000 characters.';
            $notesDraft = $notes;
        } else {
            $pdo->prepare("INSERT INTO sacrament_schedules (church_id, sacrament, notes) VALUES (?, 'confession', ?)
                           ON DUPLICATE KEY UPDATE notes = VALUES(notes)")->execute([$churchId, $notes !== '' ? $notes : null]);
            $_SESSION['confession_flash'] = $notes !== '' ? 'Notes saved. Parishioners see them when they book confession.' : 'Notes removed.';
            header('Location: confession-manage.php?' . http_build_query(array_filter(['church' => $churchId, 'month' => $month, 'date' => $date])) . '#notes');
            exit;
        }
    } elseif ($action === 'save_slots') {
        $loc = mb_substr(trim((string)($_POST['location'] ?? '')), 0, 100);
        $max = (int)($_POST['max'] ?? 0);
        $times = array_values(array_unique(array_filter((array)($_POST['times'] ?? []), fn($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t))));
        sort($times);
        $repeat = in_array((int)($_POST['repeat'] ?? 0), [4, 8, 12], true) ? (int)$_POST['repeat'] : 0;   // also the same weekday for the next N weeks
        $form = ['location' => $loc, 'max' => $max ?: 1, 'times' => $times, 'repeat' => $repeat];
        if ($date === '' || $date < $today) $error = 'Choose a date that is today or later.';
        elseif ($max < 1 || $max > 50) $error = 'Max bookings per slot must be between 1 and 50.';
        elseif (!$times) $error = 'Add at least one time.';
        elseif (count($times) > 24) $error = 'That is too many time slots for one day.';
        else {
            $booked = [];   // active bookings per time
            foreach (day_bookings($pdo, $churchId, $date) as $b) if (!in_array($b['status'], ['cancelled', 'rejected'], true)) $booked[$b['time']] = ($booked[$b['time']] ?? 0) + 1;
            $existing = array_keys(sx_confession_slots($pdo, $churchId, $date, $date)[$date] ?? []);
            foreach (array_diff($existing, $times) as $gone) {
                if (!empty($booked[$gone])) { $error = sx_time_label($gone) . ' has bookings. Cancel them first, or keep that time.'; break; }
            }
            foreach ($times as $t) {
                if (!$error && ($booked[$t] ?? 0) > $max) $error = sx_time_label($t) . ' already has ' . $booked[$t] . ' bookings, so the maximum cannot be lower.';
            }
            // Repeating: the same times are added to the same weekday of the next weeks. Those days keep any other
            // times they already have; a time there may not end up with fewer places than it has bookings.
            $more = [];
            for ($k = 1; $k <= $repeat; $k++) $more[] = date('Y-m-d', strtotime($date . ' +' . (7 * $k) . ' days'));
            if (!$error && $more) {
                $later = sx_confession_slots($pdo, $churchId, $more[0], end($more));
                foreach ($more as $d) foreach ($times as $t) {
                    if (!$error && ($later[$d][$t]['booked'] ?? 0) > $max) $error = date('j M', strtotime($d)) . ' at ' . sx_time_label($t) . ' already has ' . $later[$d][$t]['booked'] . ' bookings, so the maximum cannot be lower.';
                }
            }
            if (!$error) {
                $pdo->beginTransaction();
                $del = $pdo->prepare('DELETE FROM confession_slot WHERE church_id = ? AND slot_date = ? AND slot_time = ?');
                foreach (array_diff($existing, $times) as $gone) $del->execute([$churchId, $date, $gone . ':00']);
                $up = $pdo->prepare('INSERT INTO confession_slot (church_id, slot_date, slot_time, location, max_bookings) VALUES (?, ?, ?, ?, ?)
                                     ON DUPLICATE KEY UPDATE location = VALUES(location), max_bookings = VALUES(max_bookings)');
                foreach (array_merge([$date], $more) as $d) foreach ($times as $t) $up->execute([$churchId, $d, $t . ':00', $loc !== '' ? $loc : null, $max]);
                $pdo->commit();
                $_SESSION['confession_flash'] = 'Slots saved for ' . date('l j F Y', strtotime($date))
                    . ($repeat ? ' and the next ' . $repeat . ' ' . date('l', strtotime($date)) . 's' : '') . '.';
                header('Location: confession-manage.php?' . http_build_query(['church' => $churchId, 'month' => substr($date, 0, 7), 'date' => $date]));
                exit;
            }
        }
    } elseif ($action === 'delete_day') {
        $active = array_filter(day_bookings($pdo, $churchId, $date), fn($b) => !in_array($b['status'], ['cancelled', 'rejected'], true));
        if ($date === '') $error = 'Choose a day first.';
        elseif ($active) $error = 'This day has bookings. Cancel them before removing its slots.';
        else {
            $pdo->prepare('DELETE FROM confession_slot WHERE church_id = ? AND slot_date = ?')->execute([$churchId, $date]);
            $_SESSION['confession_flash'] = 'The slots for ' . date('j F Y', strtotime($date)) . ' were removed.';
            header('Location: confession-manage.php?' . http_build_query(['church' => $churchId, 'month' => substr($date, 0, 7)]));
            exit;
        }
    } elseif ($action === 'cancel_booking' || $action === 'delete_booking') {
        // The booking's church is read from the record, never trusted from the form.
        $stmt = $pdo->prepare("SELECT a.application_id, a.church_id, a.status, a.details, u.user_name, u.user_email FROM sacrament_applications a JOIN user u ON u.user_id = a.user_id WHERE a.application_id = ? AND a.sacrament = 'confession'");
        $stmt->execute([(int)($_POST['id'] ?? 0)]);
        $row = $stmt->fetch();
        if (!$row || !can_manage_church($pdo, (int)$row['church_id'])) {
            $error = 'That booking could not be found.';
        } elseif ($action === 'cancel_booking') {
            $pdo->prepare("UPDATE sacrament_applications SET status = 'cancelled', admin_note = 'Cancelled by the parish office.', reviewed_by = ?, reviewed_at = NOW() WHERE application_id = ? AND status <> 'draft'")
                ->execute([(int)$_SESSION['user_id'], (int)$row['application_id']]);
            if (!in_array($row['status'], ['draft', 'cancelled'], true)) {   // tell the parishioner
                $booked = json_decode((string)$row['details'], true) ?: [];
                send_confession_cancelled_email($pdo, (int)$row['church_id'], $row['user_email'], $row['user_name'], sx_ref((int)$row['application_id']), (string)($booked['date'] ?? ''), (string)($booked['time'] ?? ''));
            }
            $_SESSION['confession_flash'] = 'Booking cancelled.';
        } else {
            $pdo->prepare("DELETE FROM sacrament_applications WHERE application_id = ? AND sacrament = 'confession'")->execute([(int)$row['application_id']]);
            $_SESSION['confession_flash'] = 'Booking deleted.';
        }
        if (!$error) {
            header('Location: confession-manage.php?' . http_build_query(['church' => $churchId, 'month' => $month, 'date' => $date]));
            exit;
        }
    }
}

// ---- What to show ---------------------------------------------------------------------------------
$monthStart = $month . '-01';
$daysInMonth = (int)date('t', strtotime($monthStart));
$startDow = (int)date('w', strtotime($monthStart));
$prevMonth = date('Y-m', strtotime($monthStart . ' -1 month'));
$nextMonth = date('Y-m', strtotime($monthStart . ' +1 month'));
$monthSlots = sx_confession_slots($pdo, $churchId, $monthStart, date('Y-m-t', strtotime($monthStart)));

$daySlots = $date ? ($monthSlots[$date] ?? sx_confession_slots($pdo, $churchId, $date, $date)[$date] ?? []) : [];
$bookings = $date ? day_bookings($pdo, $churchId, $date) : [];
$activeCount = count(array_filter($bookings, fn($b) => !in_array($b['status'], ['cancelled', 'rejected'], true)));

// The overview strip: the next 30 days.
$soon = sx_confession_slots($pdo, $churchId, $today, date('Y-m-d', strtotime($today . ' +30 days')));
$soonTimes = $soonCap = $soonBooked = 0;
foreach ($soon as $slots) foreach ($slots as $s) { $soonTimes++; $soonCap += $s['max']; $soonBooked += $s['booked']; }
$nextDay = array_key_first($soon);
$nextSlots = $nextDay ? $soon[$nextDay] : [];
$todaySlots = $soon[$today] ?? [];
$todayBooked = array_sum(array_column($todaySlots, 'booked'));

/** "9:00 AM – 10:30 AM" for a day's times (first to last). */
function cm_span(array $slots): string
{
    if (!$slots) return '';
    $t = array_keys($slots);
    return count($t) === 1 ? sx_time_label($t[0]) : sx_time_label($t[0]) . ' – ' . sx_time_label(end($t));
}

// The Add / Edit form: the saved day, or what was typed before an error, or a blank one.
if (!$form) {
    $first = $daySlots ? reset($daySlots) : null;
    $form = ['location' => $first['location'] ?? '', 'max' => $first['max'] ?? 1, 'times' => array_keys($daySlots), 'repeat' => 0];
}
function cm_url(array $q): string { return 'confession-manage.php?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null)); }
$q = ['church' => $churchId];

// The day's schedule: every time of the day with its bookings (a booking at a time that no longer exists still shows).
$schedule = [];
foreach ($daySlots as $t => $s) $schedule[$t] = $s + ['people' => []];
foreach ($bookings as $b) {
    $schedule[$b['time']] ??= ['location' => '', 'max' => 0, 'booked' => 0, 'people' => []];
    $schedule[$b['time']]['people'][] = $b;
}
ksort($schedule);
$dayCap = array_sum(array_column($daySlots, 'max'));

$pageTitle = 'Confession Management';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page cm-page cmx">
    <?php admin_hero($dashboard, 'Back to dashboard', 'Sacraments · Reconciliation', 'Confession Management', 'Confession times, notes for parishioners and the booking list for your parish.', (int)$churchId); ?>

    <?php if ($isSuper): ?>
        <form method="get" class="sx-pick">
            <label for="cm-church">Church</label>
            <select id="cm-church" name="church" onchange="this.form.submit()">
                <?php foreach ($churches as $c): ?><option value="<?= (int)$c['church_info_id'] ?>" <?= (int)$c['church_info_id'] === $churchId ? 'selected' : '' ?>><?= e($c['church_name']) ?></option><?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn-save">Show</button></noscript>
        </form>
    <?php endif; ?>

    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>

    <!-- At a glance: the next 30 days -->
    <section class="cmx-stats" aria-label="Confession at a glance">
        <a class="cmx-stat is-next" href="<?= $nextDay ? e(cm_url($q + ['month' => substr($nextDay, 0, 7), 'date' => $nextDay])) . '#day' : '#slot-form' ?>">
            <span class="cmx-stat-ico"><?= sx_icon('calendar', 18) ?></span>
            <span class="cmx-stat-t">
                <small>Next confession</small>
                <b><?= $nextDay ? e($nextDay === $today ? 'Today' : date('D, j M', strtotime($nextDay))) : 'None scheduled' ?></b>
                <em><?= $nextDay ? e(count($nextSlots) . (count($nextSlots) === 1 ? ' time' : ' times') . ' · ' . cm_span($nextSlots)) : 'Add times below' ?></em>
            </span>
        </a>
        <div class="cmx-stat">
            <span class="cmx-stat-ico"><?= sx_icon('clock', 18) ?></span>
            <span class="cmx-stat-t"><small>Next 30 days</small><b><?= count($soon) ?> <?= count($soon) === 1 ? 'day' : 'days' ?></b><em><?= $soonTimes ?> time <?= $soonTimes === 1 ? 'slot' : 'slots' ?></em></span>
        </div>
        <div class="cmx-stat">
            <span class="cmx-stat-ico"><?= sx_icon('user', 18) ?></span>
            <span class="cmx-stat-t"><small>Places booked</small><b><?= $soonBooked ?> <span>of <?= $soonCap ?></span></b>
                <i class="cmx-bar" aria-hidden="true"><i style="width: <?= $soonCap ? min(100, round($soonBooked / $soonCap * 100)) : 0 ?>%"></i></i></span>
        </div>
        <div class="cmx-stat">
            <span class="cmx-stat-ico"><?= sx_icon('check', 18) ?></span>
            <span class="cmx-stat-t"><small>Today</small><b><?= $todaySlots ? $todayBooked . ' ' . ($todayBooked === 1 ? 'booking' : 'bookings') : 'No confession' ?></b><em><?= $todaySlots ? e(cm_span($todaySlots)) : e(date('l, j M')) ?></em></span>
        </div>
    </section>

    <div class="cm-top">
        <section class="cm-cal-card" aria-label="Choose a date">
            <div class="cf-month">
                <a class="cf-arrow" href="<?= e(cm_url($q + ['month' => $prevMonth])) ?>" aria-label="Previous month"><?= sx_icon('left', 18) ?></a>
                <h2><?= e(date('F Y', strtotime($monthStart))) ?></h2>
                <a class="cf-arrow" href="<?= e(cm_url($q + ['month' => $nextMonth])) ?>" aria-label="Next month"><?= sx_icon('right', 18) ?></a>
            </div>
            <?php if ($month !== date('Y-m')): ?><a class="cmx-today" href="<?= e(cm_url($q + ['month' => date('Y-m'), 'date' => $today])) ?>">Back to today</a><?php endif; ?>
            <div class="cf-cal" role="grid">
                <?php foreach (['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'] as $i => $d): ?><span class="cf-dow<?= $i === 0 ? ' is-sun' : '' ?>" role="columnheader"><?= $d ?></span><?php endforeach; ?>
                <?php for ($i = 0; $i < $startDow; $i++): ?><span></span><?php endfor; ?>
                <?php for ($d = 1; $d <= $daysInMonth; $d++):
                    $iso = sprintf('%s-%02d', $month, $d);
                    $sun = ($startDow + $d - 1) % 7 === 0;
                    $s = $monthSlots[$iso] ?? [];
                    $full = $s && !array_filter($s, fn($x) => $x['booked'] < $x['max']);
                    $bk = array_sum(array_column($s, 'booked'));
                    $tip = $s ? count($s) . (count($s) === 1 ? ' time' : ' times') . ' · ' . $bk . ' booked' . ($full ? ' · full' : '') : 'No confession times';
                    $cls = 'cf-day' . ($sun ? ' is-sun' : '') . ($iso === $date ? ' is-selected' : '') . ($s ? ' has-slots' : '') . ($full ? ' is-full' : '') . ($iso === $today ? ' is-today' : '') . ($iso < $today ? ' is-past' : '');
                ?>
                    <a class="<?= $cls ?>" href="<?= e(cm_url($q + ['month' => $month, 'date' => $iso])) ?>#slot-form" title="<?= e(date('D j M', strtotime($iso)) . ': ' . $tip) ?>"<?= $iso === $date ? ' aria-current="date"' : '' ?>><?= $d ?></a>
                <?php endfor; ?>
            </div>
            <ul class="cmx-legend">
                <li><i class="is-open"></i> Times open</li>
                <li><i class="is-full"></i> Fully booked</li>
                <li><i class="is-today"></i> Today</li>
            </ul>
        </section>

        <form method="post" action="confession-manage.php" class="cm-form cmx-form" id="slot-form">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="save_slots">
            <input type="hidden" name="church" value="<?= $churchId ?>">
            <input type="hidden" name="month" value="<?= e($month) ?>">
            <div class="cmx-form-head">
                <div>
                    <h2><?= $daySlots ? 'Edit confession times' : 'Add confession times' ?></h2>
                    <p><?= $date ? e(date('l, j F Y', strtotime($date))) : 'Choose a day on the calendar, or pick a date below.' ?></p>
                </div>
                <?php if ($daySlots): ?><span class="cmx-pill"><?= count($daySlots) ?> <?= count($daySlots) === 1 ? 'time' : 'times' ?> saved</span><?php endif; ?>
            </div>
            <?php if ($date && $date < $today): ?><p class="cmx-past"><?= sx_icon('info', 15) ?> This day has passed, so its times can no longer be changed.</p><?php endif; ?>

            <div class="cmx-row">
                <div class="pfield">
                    <label for="cm-date">Date <span class="req">*</span></label>
                    <input type="date" id="cm-date" name="date" value="<?= e($date) ?>" min="<?= e($today) ?>" required data-url="<?= e(cm_url($q)) ?>">
                </div>
                <div class="pfield">
                    <label for="cm-repeat">Repeat</label>
                    <select id="cm-repeat" name="repeat">
                        <option value="0">Only this day</option>
                        <?php foreach ([4, 8, 12] as $w): ?><option value="<?= $w ?>" <?= (int)($form['repeat'] ?? 0) === $w ? 'selected' : '' ?>>Weekly for <?= $w ?> more weeks</option><?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="cmx-row">
                <div class="pfield">
                    <label for="cm-loc">Location</label>
                    <input type="text" id="cm-loc" name="location" maxlength="100" placeholder="e.g. Confessional, Main Church" value="<?= e($form['location']) ?>">
                </div>
                <div class="pfield is-small">
                    <label for="cm-max">Places per time</label>
                    <input type="number" id="cm-max" name="max" min="1" max="50" value="<?= (int)$form['max'] ?>" required>
                </div>
            </div>

            <div class="pfield cmx-times">
                <span class="sx-label">Times <small id="cm-count"></small></span>
                <div class="cm-chips" id="cm-chips" data-times="<?= e(json_encode($form['times'])) ?>"></div>
                <div class="cmx-add">
                    <div class="cmx-add-one">
                        <input type="time" id="cm-time" step="300" value="09:00" aria-label="Time to add">
                        <button type="button" class="cmx-btn" id="cm-add-time"><?= sx_icon('plus', 14) ?> Add time</button>
                    </div>
                    <details class="cmx-range">
                        <summary>Add a range of times</summary>
                        <div class="cmx-range-row">
                            <label>From <input type="time" id="cm-from" step="300" value="09:00"></label>
                            <label>To <input type="time" id="cm-to" step="300" value="11:00"></label>
                            <label>Every <select id="cm-every"><option value="10">10 min</option><option value="15" selected>15 min</option><option value="20">20 min</option><option value="30">30 min</option><option value="60">1 hour</option></select></label>
                            <button type="button" class="cmx-btn" id="cm-add-range">Add range</button>
                        </div>
                    </details>
                </div>
            </div>

            <div class="cm-form-actions">
                <?php if ($date): ?><a class="cm-cancel" href="<?= e(cm_url($q + ['month' => $month])) ?>">Clear</a><?php endif; ?>
                <button type="submit" class="cm-create"<?= $date && $date < $today ? ' disabled' : '' ?>><?= sx_icon('check', 15) ?> <?= $daySlots ? 'Save changes' : 'Create slots' ?></button>
            </div>
        </form>
    </div>

    <?php if ($date): ?>
    <!-- The chosen day: every time with its places and who booked -->
    <section class="cmx-day" id="day" aria-label="Confession schedule for <?= e(date('j F Y', strtotime($date))) ?>">
        <header class="cmx-day-head">
            <div>
                <span class="cmx-kicker">Day schedule</span>
                <h2><?= e(date('l, j F Y', strtotime($date))) ?></h2>
                <p><?= $daySlots ? e(count($daySlots) . (count($daySlots) === 1 ? ' time' : ' times') . ' · ' . $activeCount . ' of ' . $dayCap . ' places booked' . (($l = reset($daySlots)['location'] ?? '') ? ' · ' . $l : '')) : 'No confession times on this day.' ?></p>
            </div>
            <div class="cmx-day-tools no-print">
                <?php if ($bookings): ?><button type="button" class="cmx-tool" onclick="window.print()"><?= sx_icon('print', 15) ?> Print day list</button><?php endif; ?>
                <?php if ($daySlots && $date >= $today): ?>
                    <a class="cmx-tool" href="#slot-form"><?= sx_icon('pencil', 14) ?> Edit times</a>
                    <form method="post" action="confession-manage.php" class="inline-form">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="delete_day">
                        <input type="hidden" name="church" value="<?= $churchId ?>">
                        <input type="hidden" name="month" value="<?= e($month) ?>">
                        <input type="hidden" name="date" value="<?= e($date) ?>">
                        <button type="submit" class="cmx-tool is-danger" data-confirm="Remove all confession times for <?= e(date('j F Y', strtotime($date))) ?>? This cannot be undone."><?= sx_icon('trash', 14) ?> Remove day</button>
                    </form>
                <?php endif; ?>
            </div>
        </header>

        <?php if (!$schedule): ?>
            <div class="cmx-empty">
                <span><?= sx_icon('clock', 22) ?></span>
                <b>Nothing scheduled yet</b>
                <p><?= $date >= $today ? 'Add the confession times for this day with the form above.' : 'There were no confession times on this day.' ?></p>
            </div>
        <?php else: ?>
            <ol class="cmx-slots">
                <?php foreach ($schedule as $t => $s):
                    $live = array_values(array_filter($s['people'], fn($b) => !in_array($b['status'], ['cancelled', 'rejected'], true)));
                    $n = count($live); $max = (int)$s['max'];
                    $state = !$max ? 'is-gone' : ($n >= $max ? 'is-full' : ($n ? 'is-some' : 'is-free'));
                ?>
                    <li class="cmx-slot <?= $state ?>">
                        <div class="cmx-slot-time">
                            <b><?= e(sx_time_label($t)) ?></b>
                            <?php if ($max): ?>
                                <span class="cmx-cap"><i class="cmx-bar"><i style="width: <?= min(100, round($n / $max * 100)) ?>%"></i></i><?= $n ?> / <?= $max ?></span>
                                <small><?= $n >= $max ? 'Full' : ($max - $n) . ' ' . ($max - $n === 1 ? 'place' : 'places') . ' left' ?></small>
                            <?php else: ?><small>Time removed</small><?php endif; ?>
                        </div>
                        <div class="cmx-people">
                            <?php if (!$s['people']): ?><p class="cmx-none">No bookings yet</p><?php endif; ?>
                            <?php foreach ($s['people'] as $b):
                                $cancelled = in_array($b['status'], ['cancelled', 'rejected'], true);
                                $parts = preg_split('/\s+/', trim($b['user_name']));
                                $ini = strtoupper(mb_substr($parts[0] ?? '', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : ''));
                            ?>
                                <div class="cmx-person<?= $cancelled ? ' is-cancelled' : '' ?>">
                                    <span class="cm-ini" aria-hidden="true"><?= e($ini) ?></span>
                                    <div class="cmx-person-t">
                                        <b><?= e($b['user_name']) ?></b>
                                        <small><?= e(sx_ref((int)$b['application_id'])) ?><?php if ($b['user_phone']): ?> &middot; <a href="tel:<?= e(preg_replace('/[^+0-9]/', '', $b['user_phone'])) ?>"><?= e($b['user_phone']) ?></a><?php endif; ?></small>
                                    </div>
                                    <span class="sx-badge <?= $cancelled ? 'is-draft' : 'is-ok' ?>"><?= $cancelled ? 'Cancelled' : 'Confirmed' ?></span>
                                    <form method="post" action="confession-manage.php" class="inline-form no-print">
                                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                                        <input type="hidden" name="church" value="<?= $churchId ?>">
                                        <input type="hidden" name="month" value="<?= e($month) ?>">
                                        <input type="hidden" name="date" value="<?= e($date) ?>">
                                        <input type="hidden" name="id" value="<?= (int)$b['application_id'] ?>">
                                        <?php if (!$cancelled): ?><button type="submit" name="action" value="cancel_booking" class="cm-cancel-btn" data-confirm="Cancel <?= e($b['user_name']) ?>'s booking? They will be emailed. This cannot be undone.">Cancel</button><?php endif; ?>
                                        <button type="submit" name="action" value="delete_booking" class="cm-trash is-grey" data-confirm="Delete this booking record? This cannot be undone." aria-label="Delete booking" title="Delete record"><?= sx_icon('trash', 14) ?></button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php
    $stmt = $pdo->prepare("SELECT notes FROM sacrament_schedules WHERE church_id = ? AND sacrament = 'confession'");
    $stmt->execute([$churchId]);
    $savedNotes = (string)$stmt->fetchColumn();
    ?>
    <form method="post" action="confession-manage.php" class="cm-notes cmx-notes" id="notes">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="save_notes">
        <input type="hidden" name="church" value="<?= (int)$churchId ?>">
        <?php if ($date): ?><input type="hidden" name="date" value="<?= e($date) ?>"><?php endif; ?>
        <input type="hidden" name="month" value="<?= e($month) ?>">
        <div class="cm-notes-head">
            <span class="cmx-notes-ico"><?= sx_icon('dialogue', 18) ?></span>
            <div>
                <h2>Notes for parishioners</h2>
                <p>Shown on the Confession booking page of <?= e($church['church_name']) ?>, next to the booking summary.</p>
            </div>
        </div>
        <textarea name="notes" id="cm-notes" rows="4" maxlength="1000" aria-label="Notes for parishioners" placeholder="e.g. Please arrive 10 minutes early. Confession is also heard after the Saturday evening Mass."><?= e($notesDraft ?? $savedNotes) ?></textarea>
        <div class="cm-notes-foot">
            <span class="cm-notes-hint"><span id="cm-notes-n">0</span> / 1,000 characters &middot; leave empty to show no notes</span>
            <button type="submit" class="btn-save">Save notes</button>
        </div>
    </form>
</main>
<script>
(function () {
    // Times: chips with a remove button; single time or a range ("9:00 to 11:00 every 15 min").
    var chips = document.getElementById('cm-chips'), countEl = document.getElementById('cm-count'), times = [];
    try { times = JSON.parse(chips.dataset.times || '[]'); } catch (e) {}
    function label(t) { var p = t.split(':'), h = +p[0]; return (h % 12 || 12) + ':' + p[1] + ' ' + (h < 12 ? 'AM' : 'PM'); }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function draw() {
        times.sort();
        chips.innerHTML = '';
        times.forEach(function (t) {
            var c = document.createElement('span');
            c.className = 'cm-chip';
            c.innerHTML = '<span></span><button type="button" aria-label="Remove ' + label(t) + '">&times;</button><input type="hidden" name="times[]" value="' + t + '">';
            c.firstChild.textContent = label(t);
            c.querySelector('button').addEventListener('click', function () { times = times.filter(function (x) { return x !== t; }); draw(); });
            chips.appendChild(c);
        });
        if (!times.length) chips.innerHTML = '<span class="cm-chip-none">No times yet. Add one below, or add a range.</span>';
        countEl.textContent = times.length ? '(' + times.length + ')' : '';
    }
    function add(t) { if (t && times.indexOf(t) === -1 && times.length < 24) times.push(t); }
    document.getElementById('cm-add-time').addEventListener('click', function () { add(document.getElementById('cm-time').value); draw(); });
    document.getElementById('cm-add-range').addEventListener('click', function () {
        var f = document.getElementById('cm-from').value, to = document.getElementById('cm-to').value, step = +document.getElementById('cm-every').value;
        if (!f || !to) return;
        var a = +f.slice(0, 2) * 60 + +f.slice(3), b = +to.slice(0, 2) * 60 + +to.slice(3);
        for (var m = a; m <= b; m += step) add(pad(Math.floor(m / 60)) + ':' + pad(m % 60));
        draw();
    });
    draw();

    // Picking a date in the form opens that day (its saved times load into the form).
    var dateIn = document.getElementById('cm-date');
    dateIn.addEventListener('change', function () {
        if (/^\d{4}-\d{2}-\d{2}$/.test(dateIn.value)) location.href = dateIn.dataset.url + '&month=' + dateIn.value.slice(0, 7) + '&date=' + dateIn.value + '#slot-form';
    });

    // Notes: live character count.
    var notes = document.getElementById('cm-notes'), n = document.getElementById('cm-notes-n');
    function count() { n.textContent = notes.value.length.toLocaleString(); }
    notes.addEventListener('input', count); count();
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
