<?php
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/church_helpers.php';
require __DIR__ . '/includes/event_helpers.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

// Editing (?id=) or creating (?church=). When editing, the church always comes from the record.
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$existing = null;
if ($id) {
    $stmt = $pdo->prepare(
        'SELECT e.*, (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id = e.event_id) AS regs,
                (SELECT COALESCE(SUM(r.people), 0) FROM event_registrations r WHERE r.event_id = e.event_id) AS people
           FROM events e WHERE e.event_id = ?'
    );
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        header('Location: events.php');
        exit;
    }
    $churchId = (int)$existing['church_id'];
} else {
    $churchId = (int)($_GET['church'] ?? $_POST['church'] ?? 0);
}

// Super Admin: any church. Church Admin: only their own. Anyone else is sent back.
if (!can_manage_church($pdo, $churchId)) {
    header('Location: events.php' . ($churchId ? '?church=' . $churchId : ''));
    exit;
}
$stmt = $pdo->prepare('SELECT church_name, church_location FROM church_info WHERE church_info_id = ?');
$stmt->execute([$churchId]);
$church = $stmt->fetch();

$errors = [];
$f = [
    'title'    => $existing['title'] ?? '',
    'category' => $existing['category'] ?? 'event',
    'type'     => $existing['event_type'] ?? '',
    'date'     => $existing['event_date'] ?? (($_GET['date'] ?? '') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date']) ? $_GET['date'] : date('Y-m-d')),
    'all_day'  => !empty($existing['is_all_day']),
    'start'    => isset($existing['start_time']) && $existing['start_time'] ? substr($existing['start_time'], 0, 5) : '',
    'end'      => isset($existing['end_time']) && $existing['end_time'] ? substr($existing['end_time'], 0, 5) : '',
    'location' => $existing['location'] ?? '',
    'desc'     => $existing['description'] ?? '',
    'repeat'   => !empty($existing['repeat_weekly']),
    'until'    => $existing['repeat_until'] ?? '',
    'register' => !empty($existing['registration_required']),
    'capacity' => $existing['capacity'] ?? '',
];

function valid_date(string $d): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d && $d >= '2000-01-01' && $d <= '2100-12-31';
}
function valid_time(string $t): bool
{
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $f['title']    = trim($_POST['title'] ?? '');
    $f['category'] = ($_POST['category'] ?? '') === 'mass' ? 'mass' : 'event';
    $f['type']     = trim($_POST['type'] ?? '');
    $f['date']     = trim($_POST['date'] ?? '');
    $f['all_day']  = !empty($_POST['all_day']);
    $f['start']    = trim($_POST['start'] ?? '');
    $f['end']      = trim($_POST['end'] ?? '');
    $f['location'] = trim($_POST['location'] ?? '');
    $f['desc']     = trim(str_replace("\r\n", "\n", $_POST['desc'] ?? ''));
    $f['repeat']   = ($_POST['repeat'] ?? '') === 'weekly';
    $f['until']    = trim($_POST['until'] ?? '');
    $f['register'] = !empty($_POST['register']);
    $f['capacity'] = trim($_POST['capacity'] ?? '');

    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $errors['form'] = 'Your session expired. Please try again.';
    } else {
        if ($f['title'] === '' || mb_strlen($f['title']) > 150) $errors['title'] = 'Enter a title (up to 150 characters).';
        if ($f['type'] === '') $f['type'] = $f['category'] === 'mass' ? 'Mass' : 'Event';
        if (mb_strlen($f['type']) > 50) $errors['type'] = 'Keep the label under 50 characters.';
        if (!valid_date($f['date'])) $errors['date'] = 'Enter a valid date.';

        if (!$f['all_day']) {
            if (!valid_time($f['start'])) $errors['start'] = 'Enter a start time, or tick "All day event".';
            if ($f['end'] !== '' && !valid_time($f['end'])) $errors['end'] = 'Enter a valid end time.';
            elseif ($f['end'] !== '' && !isset($errors['start']) && $f['end'] <= $f['start']) $errors['end'] = 'The end time must be after the start time.';
        }
        if (mb_strlen($f['location']) > 150) $errors['location'] = 'Keep the location under 150 characters.';
        if (mb_strlen($f['desc']) > 3000) $errors['desc'] = 'Keep the description under 3,000 characters.';

        if ($f['repeat']) {
            if ($f['until'] !== '' && !valid_date($f['until'])) $errors['until'] = 'Enter a valid date.';
            elseif ($f['until'] !== '' && !isset($errors['date']) && $f['until'] < $f['date']) $errors['until'] = 'The repeat cannot end before the first date.';
            $f['register'] = false;   // registration is for one-off events only
            if ($existing && (int)$existing['regs'] > 0) $errors['repeat'] = 'This event already has ' . (int)$existing['regs'] . ' registrations, so it cannot be turned into a repeating event.';
        } else {
            $f['until'] = '';
        }

        $capacity = null;
        if ($f['register'] && $f['capacity'] !== '') {
            $capacity = filter_var($f['capacity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
            if ($capacity === false) { $errors['capacity'] = 'Enter a number of places between 1 and 100,000, or leave it empty.'; $capacity = null; }
            elseif ($existing && $capacity < (int)$existing['people']) $errors['capacity'] = 'There are already ' . (int)$existing['people'] . ' people registered, so the capacity cannot be lower.';
        }

        if (!$errors) {
            $values = [
                $f['title'], $f['category'], $f['type'], $f['date'],
                $f['all_day'] ? null : $f['start'], $f['all_day'] || $f['end'] === '' ? null : $f['end'], $f['all_day'] ? 1 : 0,
                $f['location'] ?: null, $f['desc'] ?: null,
                $f['repeat'] ? 1 : 0, $f['repeat'] ? ($f['until'] ?: null) : null,
                $f['register'] ? 1 : 0, $f['register'] ? $capacity : null,
            ];
            if ($existing) {
                $pdo->prepare('UPDATE events SET title=?, category=?, event_type=?, event_date=?, start_time=?, end_time=?, is_all_day=?, location=?, description=?, repeat_weekly=?, repeat_until=?, registration_required=?, capacity=? WHERE event_id = ?')
                    ->execute([...$values, $id]);
            } else {
                $pdo->prepare('INSERT INTO events (title, category, event_type, event_date, start_time, end_time, is_all_day, location, description, repeat_weekly, repeat_until, registration_required, capacity, church_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([...$values, $churchId, (int)$_SESSION['user_id']]);
            }
            $_SESSION['event_flash'] = $existing ? 'Event updated.' : 'Event created.';
            header('Location: events.php?church=' . $churchId . '&month=' . substr($f['date'], 0, 7));
            exit;
        }
    }
}

function fc(array $errors, string $key): string { return isset($errors[$key]) ? 'pfield has-error' : 'pfield'; }

$pageTitle = $existing ? 'Edit Mass Schedule or Event' : 'Create Mass Schedule or Event';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
$typeLabel = $f['type'] !== '' ? $f['type'] : ($f['category'] === 'mass' ? 'Mass' : 'Event');
$prevTs = valid_date($f['date']) ? strtotime($f['date']) : time();
?>
<main class="form-page efx">
    <?php back_button('events.php?church=' . $churchId, 'Back to calendar'); ?>
    <header class="rgx-head efx-head">
        <span class="efx-head-icon" aria-hidden="true"><?= ev_icon($existing ? 'pencil' : 'calendar', 26) ?></span>
        <div class="rgx-title">
            <span class="rgx-kicker"><?= $existing ? 'Editing' : 'New on the calendar' ?></span>
            <h1><?= $existing ? 'Edit Mass Schedule or Event' : 'Create Mass Schedule or Event' ?></h1>
            <p class="rgx-facts">
                <span><?= ev_icon('church', 14) ?> <?= e($church['church_name']) ?></span>
                <?php if (!empty($church['church_location'])): ?><span><?= ev_icon('pin', 14) ?> <?= e($church['church_location']) ?></span><?php endif; ?>
            </p>
        </div>
        <?php if ($existing): ?>
            <nav class="rgx-links" aria-label="Event links">
                <a href="event.php?id=<?= $id ?>"><?= ev_icon('arrow', 14) ?> View event</a>
                <?php if (!empty($existing['registration_required'])): ?><a href="event-participants.php?id=<?= $id ?>"><?= ev_icon('users', 14) ?> Registrants (<?= (int)$existing['regs'] ?>)</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </header>

    <?php if (isset($errors['form'])): ?><div class="alert info-alert" role="alert"><?= e($errors['form']) ?></div><?php endif; ?>
    <?php if ($errors && !isset($errors['form'])): ?><div class="alert info-alert" role="alert">Please check the highlighted fields.</div><?php endif; ?>

    <form method="post" action="event-form.php" class="efx-form" id="event-form" novalidate>
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <?php if ($existing): ?><input type="hidden" name="id" value="<?= $id ?>"><?php else: ?><input type="hidden" name="church" value="<?= $churchId ?>"><?php endif; ?>

        <div class="efx-layout">
            <div class="efx-main">
                <!-- 1. What -->
                <section class="efx-card" aria-labelledby="efx-s1">
                    <header class="efx-card-head"><span class="efx-step">1</span><div><h2 id="efx-s1">What is it?</h2><p>Choose the kind of entry and give it a clear name.</p></div></header>

                    <fieldset class="efx-kinds">
                        <legend class="sr-only">Type</legend>
                        <label class="efx-kind">
                            <input type="radio" name="category" value="event" <?= $f['category'] !== 'mass' ? 'checked' : '' ?>>
                            <span class="efx-kind-ic"><?= ev_icon('calendar', 20) ?></span>
                            <span class="efx-kind-t"><b>Event</b><small>Talks, meetings, retreats and parish gatherings</small></span>
                            <span class="efx-kind-dot" aria-hidden="true"><?= ev_icon('check', 12) ?></span>
                        </label>
                        <label class="efx-kind">
                            <input type="radio" name="category" value="mass" <?= $f['category'] === 'mass' ? 'checked' : '' ?>>
                            <span class="efx-kind-ic"><?= ev_icon('church', 20) ?></span>
                            <span class="efx-kind-t"><b>Mass Schedule</b><small>Regular Masses, also shown in the Mass finder</small></span>
                            <span class="efx-kind-dot" aria-hidden="true"><?= ev_icon('check', 12) ?></span>
                        </label>
                    </fieldset>

                    <div class="<?= fc($errors, 'title') ?>">
                        <label for="title">Title</label>
                        <input type="text" id="title" name="title" maxlength="150" value="<?= e($f['title']) ?>" placeholder="e.g. Sunday Mass, Parish Family Day" required <?= $existing ? '' : 'autofocus' ?>>
                        <?php if (isset($errors['title'])): ?><span class="row-error"><?= e($errors['title']) ?></span><?php endif; ?>
                    </div>

                    <div class="<?= fc($errors, 'type') ?>">
                        <label for="type">Calendar label &amp; colour <span class="opt">(optional)</span></label>
                        <input type="text" id="type" name="type" maxlength="50" list="type-list" placeholder="e.g. Mass, Meeting, Youth, Adoration" value="<?= e($f['type']) ?>">
                        <datalist id="type-list"><?php foreach (EVENT_TYPES as $t): ?><option value="<?= e($t) ?>"><?php endforeach; ?></datalist>
                        <div class="efx-chips" role="group" aria-label="Quick labels">
                            <?php foreach (EVENT_TYPES as $t): ?>
                                <button type="button" class="efx-chip <?= event_type_class($t) ?>" data-label="<?= e($t) ?>"><i aria-hidden="true"></i><?= e($t) ?></button>
                            <?php endforeach; ?>
                        </div>
                        <?php if (isset($errors['type'])): ?><span class="row-error"><?= e($errors['type']) ?></span><?php endif; ?>
                    </div>
                </section>

                <!-- 2. When -->
                <section class="efx-card" aria-labelledby="efx-s2">
                    <header class="efx-card-head"><span class="efx-step">2</span><div><h2 id="efx-s2">When</h2><p>Date and time, and whether it happens every week.</p></div></header>

                    <div class="pf-row">
                        <div class="<?= fc($errors, 'date') ?>">
                            <label for="date"><?= $f['repeat'] ? 'First date' : 'Date' ?></label>
                            <input type="date" id="date" name="date" value="<?= e($f['date']) ?>" required>
                            <?php if (isset($errors['date'])): ?><span class="row-error"><?= e($errors['date']) ?></span><?php endif; ?>
                        </div>
                        <label class="efx-toggle efx-toggle-inline">
                            <input type="checkbox" name="all_day" id="all_day" value="1" <?= $f['all_day'] ? 'checked' : '' ?>>
                            <span class="efx-switch" aria-hidden="true"></span>
                            <span class="efx-toggle-t"><b>All day</b><small>No start or end time</small></span>
                        </label>
                    </div>

                    <div class="pf-row" id="time-row">
                        <div class="<?= fc($errors, 'start') ?>">
                            <label for="start">Start time</label>
                            <input type="time" id="start" name="start" value="<?= e($f['start']) ?>">
                            <?php if (isset($errors['start'])): ?><span class="row-error"><?= e($errors['start']) ?></span><?php endif; ?>
                        </div>
                        <div class="<?= fc($errors, 'end') ?>">
                            <label for="end">End time <span class="opt">(optional)</span></label>
                            <input type="time" id="end" name="end" value="<?= e($f['end']) ?>">
                            <?php if (isset($errors['end'])): ?><span class="row-error"><?= e($errors['end']) ?></span><?php endif; ?>
                        </div>
                    </div>
                    <p class="efx-hint" id="duration" hidden></p>

                    <div class="efx-option <?= isset($errors['repeat']) ? 'has-error' : '' ?>">
                        <label class="efx-toggle">
                            <input type="checkbox" name="repeat" id="repeat" value="weekly" <?= $f['repeat'] ? 'checked' : '' ?>>
                            <span class="efx-switch" aria-hidden="true"></span>
                            <span class="efx-toggle-t"><b>Repeats every week</b><small id="repeat-desc">On the same day each week, e.g. a Sunday Mass</small></span>
                            <span class="efx-option-ic" aria-hidden="true"><?= ev_icon('repeat', 18) ?></span>
                        </label>
                        <?php if (isset($errors['repeat'])): ?><span class="row-error"><?= e($errors['repeat']) ?></span><?php endif; ?>
                        <div class="<?= fc($errors, 'until') ?> efx-sub" id="until-wrap">
                            <label for="until">Repeat until <span class="opt">(optional, empty = no end)</span></label>
                            <input type="date" id="until" name="until" value="<?= e($f['until']) ?>">
                            <?php if (isset($errors['until'])): ?><span class="row-error"><?= e($errors['until']) ?></span><?php endif; ?>
                        </div>
                    </div>
                </section>

                <!-- 3. Where & details -->
                <section class="efx-card" aria-labelledby="efx-s3">
                    <header class="efx-card-head"><span class="efx-step">3</span><div><h2 id="efx-s3">Where &amp; details</h2><p>Help people find it and know what to expect.</p></div></header>

                    <div class="<?= fc($errors, 'location') ?>">
                        <label for="location">Location <span class="opt">(optional)</span></label>
                        <input type="text" id="location" name="location" maxlength="150" placeholder="e.g. Main Cathedral, Parish Hall" value="<?= e($f['location']) ?>">
                        <?php if (isset($errors['location'])): ?><span class="row-error"><?= e($errors['location']) ?></span><?php endif; ?>
                    </div>

                    <div class="<?= fc($errors, 'desc') ?>">
                        <label for="desc">Description <span class="opt">(optional)</span></label>
                        <textarea id="desc" name="desc" rows="5" maxlength="3000" placeholder="What is happening, who it is for, what to bring&hellip;"><?= e($f['desc']) ?></textarea>
                        <span class="efx-count"><span id="desc-count"><?= mb_strlen($f['desc']) ?></span> / 3,000</span>
                        <?php if (isset($errors['desc'])): ?><span class="row-error"><?= e($errors['desc']) ?></span><?php endif; ?>
                    </div>
                </section>

                <!-- 4. Registration -->
                <section class="efx-card" aria-labelledby="efx-s4">
                    <header class="efx-card-head"><span class="efx-step">4</span><div><h2 id="efx-s4">Registration</h2><p>Ask people to sign up and get a QR admission pass.</p></div></header>

                    <p class="efx-note" id="register-off" hidden><?= ev_icon('info', 15) ?> Registration is only for one-off events. Turn off &ldquo;Repeats every week&rdquo; to use it.</p>
                    <div class="efx-option" id="register-wrap">
                        <label class="efx-toggle">
                            <input type="checkbox" name="register" id="register" value="1" <?= $f['register'] ? 'checked' : '' ?>>
                            <span class="efx-switch" aria-hidden="true"></span>
                            <span class="efx-toggle-t"><b>Requires registration</b><small>Shows a Register button on the event</small></span>
                            <span class="efx-option-ic" aria-hidden="true"><?= ev_icon('ticket', 18) ?></span>
                        </label>
                        <div class="<?= fc($errors, 'capacity') ?> efx-sub" id="capacity-wrap">
                            <label for="capacity">Places available <span class="opt">(people; empty = unlimited)</span></label>
                            <input type="number" id="capacity" name="capacity" min="1" max="100000" placeholder="Unlimited" value="<?= e((string)$f['capacity']) ?>">
                            <?php if ($existing && (int)$existing['people'] > 0): ?><span class="efx-hint"><?= (int)$existing['people'] ?> already registered, so it cannot go lower than that.</span><?php endif; ?>
                            <?php if (isset($errors['capacity'])): ?><span class="row-error"><?= e($errors['capacity']) ?></span><?php endif; ?>
                        </div>
                    </div>
                </section>
            </div>

            <aside class="efx-side" aria-label="Preview">
                <p class="efx-side-k">Preview on the calendar</p>
                <article class="efx-prev">
                    <div class="ev-badge efx-prev-date"><span id="pv-mon"><?= e(strtoupper(date('M', $prevTs))) ?></span><b id="pv-day"><?= (int)date('j', $prevTs) ?></b><small id="pv-wd"><?= e(date('D', $prevTs)) ?></small></div>
                    <div class="efx-prev-t">
                        <span class="efx-prev-tag <?= event_type_class($typeLabel) ?>" id="pv-tag"><?= e($typeLabel) ?></span>
                        <h3 id="pv-title"><?= $f['title'] !== '' ? e($f['title']) : 'Untitled' ?></h3>
                        <p><?= ev_icon('clock', 13) ?> <span id="pv-time">&mdash;</span></p>
                        <p id="pv-loc-row"><?= ev_icon('pin', 13) ?> <span id="pv-loc"><?= e($f['location'] ?: $church['church_name']) ?></span></p>
                    </div>
                </article>
                <ul class="efx-prev-flags">
                    <li id="pv-repeat" hidden><?= ev_icon('repeat', 13) ?> <span></span></li>
                    <li id="pv-reg" hidden><?= ev_icon('ticket', 13) ?> <span></span></li>
                    <li id="pv-finder" hidden><?= ev_icon('search', 13) ?> Listed in the Mass finder</li>
                </ul>
                <div class="efx-tips">
                    <h3>Good to know</h3>
                    <ul>
                        <li>Picking <b>Mass Schedule</b> turns on &ldquo;Repeats every week&rdquo; for you.</li>
                        <li>The calendar label sets the colour people see.</li>
                        <li>Registered people get a QR pass you can scan at the door.</li>
                    </ul>
                </div>
            </aside>
        </div>

        <div class="efx-bar">
            <p><?= ev_icon('info', 14) ?> Shown on the <?= e($church['church_name']) ?> calendar straight away.</p>
            <div>
                <a href="events.php?church=<?= $churchId ?>" class="efx-cancel">Cancel</a>
                <button type="submit" class="efx-save"><?= ev_icon($existing ? 'check' : 'plus', 15) ?> <?= $existing ? 'Save changes' : 'Create' ?></button>
            </div>
        </div>
    </form>
</main>
<script>
// Show only the fields that apply, and keep the preview in step with the form.
(function () {
    var $ = function (id) { return document.getElementById(id); };
    var form = $('event-form');
    var allDay = $('all_day'), timeRow = $('time-row'), start = $('start'), end = $('end'), dur = $('duration');
    var repeat = $('repeat'), untilWrap = $('until-wrap'), until = $('until'), registerWrap = $('register-wrap'), registerOff = $('register-off');
    var register = $('register'), capWrap = $('capacity-wrap'), capacity = $('capacity');
    var title = $('title'), type = $('type'), date = $('date'), loc = $('location'), desc = $('desc');
    var creating = <?= $existing ? 'false' : 'true' ?>;
    var churchName = <?= json_encode($church['church_name']) ?>;
    var known = ['mass', 'adoration', 'confession', 'meeting', 'practice', 'youth', 'community', 'retreat'];
    var MON = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
    var WD = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    function category() { var c = form.querySelector('input[name="category"]:checked'); return c ? c.value : 'event'; }
    function typeClass(t) { var s = (t.trim().split(' ')[0] || '').toLowerCase().replace(/[^a-z]/g, ''); return 'ev-t-' + (known.indexOf(s) >= 0 ? s : 'other'); }
    function fmt(t) { var p = t.split(':'), h = +p[0]; return (h % 12 || 12) + ':' + p[1] + ' ' + (h < 12 ? 'AM' : 'PM'); }
    function parseDate(v) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || ''); return m ? new Date(+m[1], m[2] - 1, +m[3]) : null; }

    function sync() {
        timeRow.hidden = allDay.checked;
        untilWrap.hidden = !repeat.checked;
        registerWrap.hidden = repeat.checked;     // registration is for one-off events only
        registerOff.hidden = !repeat.checked;
        capWrap.hidden = repeat.checked || !register.checked;
        document.querySelector('label[for="date"]').textContent = repeat.checked ? 'First date' : 'Date';

        var d = parseDate(date.value);
        if (d) { $('pv-mon').textContent = MON[d.getMonth()]; $('pv-day').textContent = d.getDate(); $('pv-wd').textContent = WD[d.getDay()].slice(0, 3); }
        $('repeat-desc').textContent = d ? 'Every ' + WD[d.getDay()] + ', starting from the date above' : 'On the same day each week, e.g. a Sunday Mass';

        var label = type.value.trim() || (category() === 'mass' ? 'Mass' : 'Event');
        var tag = $('pv-tag'); tag.textContent = label; tag.className = 'efx-prev-tag ' + typeClass(label);
        $('pv-title').textContent = title.value.trim() || 'Untitled';
        $('pv-loc').textContent = loc.value.trim() || churchName;

        var time = '—', minutes = 0;
        if (allDay.checked) time = 'All day';
        else if (start.value) {
            time = fmt(start.value) + (end.value ? ' – ' + fmt(end.value) : '');
            if (end.value) { var a = start.value.split(':'), b = end.value.split(':'); minutes = (b[0] * 60 + +b[1]) - (a[0] * 60 + +a[1]); }
        }
        $('pv-time').textContent = time;
        dur.hidden = allDay.checked || !end.value || !start.value;
        dur.className = 'efx-hint' + (minutes <= 0 ? ' is-bad' : '');
        dur.textContent = minutes > 0 ? 'Lasts ' + (minutes >= 60 ? Math.floor(minutes / 60) + ' h ' : '') + (minutes % 60 ? minutes % 60 + ' min' : '') : 'The end time must be after the start time.';

        var pr = $('pv-repeat'); pr.hidden = !repeat.checked;
        if (d && repeat.checked) { var u = parseDate(until.value); pr.querySelector('span').textContent = 'Every ' + WD[d.getDay()] + (u ? ' until ' + u.getDate() + ' ' + MON[u.getMonth()].charAt(0) + MON[u.getMonth()].slice(1).toLowerCase() + ' ' + u.getFullYear() : ''); }
        var rg = $('pv-reg'); rg.hidden = repeat.checked || !register.checked;
        rg.querySelector('span').textContent = 'Registration' + (capacity.value ? ' · ' + capacity.value + ' places' : ' · unlimited places');
        $('pv-finder').hidden = category() !== 'mass';

        Array.prototype.forEach.call(document.querySelectorAll('.efx-chip'), function (c) { c.classList.toggle('is-on', c.dataset.label.toLowerCase() === type.value.trim().toLowerCase()); });
        $('desc-count').textContent = desc.value.length;
    }

    // A new Mass Schedule almost always repeats weekly, so tick that for the admin (they can untick it).
    Array.prototype.forEach.call(form.querySelectorAll('input[name="category"]'), function (r) {
        r.addEventListener('change', function () { if (creating && category() === 'mass') repeat.checked = true; sync(); });
    });
    Array.prototype.forEach.call(document.querySelectorAll('.efx-chip'), function (c) {
        c.addEventListener('click', function () { type.value = type.value.trim().toLowerCase() === c.dataset.label.toLowerCase() ? '' : c.dataset.label; sync(); });
    });
    [allDay, repeat, register].forEach(function (el) { el.addEventListener('change', sync); });
    [title, type, date, start, end, loc, desc, until, capacity].forEach(function (el) { el.addEventListener('input', sync); el.addEventListener('change', sync); });
    sync();
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
