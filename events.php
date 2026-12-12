<?php
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Church Calendar');   // visitors get "please login or register" instead of this page
require __DIR__ . '/includes/church_helpers.php';
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/liturgical.php';
require __DIR__ . '/includes/calendar_ai.php';
require __DIR__ . '/includes/event_access.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$role = $_SESSION['role'] ?? '';
$isSuper = !empty($_SESSION['user_id']) && $role === 'super_admin';
$isChurchAdmin = !empty($_SESSION['user_id']) && $role === 'church_admin';

$churches = $pdo->query('SELECT church_info_id, church_name, church_location, church_photo FROM church_info ORDER BY church_name')->fetchAll();
$byId = array_column($churches, null, 'church_info_id');

// ---- What to show: church (0 = all churches), filter, month, view, day, search --------------
// A Church Admin only ever sees and manages their own church: any ?church= in the URL is ignored
// for them, exactly like the other admin pages (donation-manage.php, sacrament-review.php, ...).
// The Super Admin has no home parish, so with no ?church= given yet they start at "All churches"
// rather than pick_church_id()'s usual fallback (the first church) — that fallback is right for the
// single-church pages that share it, but would silently hide every other church's events here.
// A public parishioner may still browse any church's calendar, so their ?church= is honoured as before.
if ($isChurchAdmin) {
    $churchId = pick_church_id($pdo, $byId, 0);
} elseif (array_key_exists('church', $_GET) && (string)$_GET['church'] === '0') {
    $churchId = 0;
} elseif ($isSuper && !array_key_exists('church', $_GET)) {
    $churchId = 0;
} else {
    $churchId = pick_church_id($pdo, $byId, (int)($_GET['church'] ?? 0));
}
$filter = in_array($_GET['type'] ?? '', ['mass', 'event'], true) ? $_GET['type'] : '';
$month  = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
$monthStart = $month . '-01';
$monthEnd   = date('Y-m-t', strtotime($monthStart));
$today = date('Y-m-d');
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);

$canManageSelected = $churchId > 0 && can_manage_church($pdo, $churchId);
$showManageTab = $canManageSelected || ($isSuper && $churchId === 0);
$view = ($_GET['view'] ?? '') === 'manage' && $showManageTab ? 'manage' : 'calendar';

// Calendar grid: whole weeks, Sunday to Saturday.
$gridFrom = date('Y-m-d', strtotime($monthStart . ' -' . (int)date('w', strtotime($monthStart)) . ' days'));
$gridTo   = date('Y-m-d', strtotime($monthEnd . ' +' . (6 - (int)date('w', strtotime($monthEnd))) . ' days'));
$day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) && $_GET['day'] >= $gridFrom && $_GET['day'] <= $gridTo ? $_GET['day'] : '';

/** URL of this page keeping the current church / filter / month; $over changes parts of it. */
function cal_url(array $over = []): string
{
    global $churchId, $filter, $month, $view, $q;
    $keepSearch = $view === 'calendar' && !array_key_exists('view', $over);   // the search stays on while browsing the calendar
    $p = array_merge(['q' => $keepSearch ? $q : '', 'church' => $churchId, 'type' => $filter, 'month' => $month, 'view' => $view === 'manage' ? 'manage' : '', 'day' => ''], $over);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null);   // note: church=0 must stay, so 0 is kept
    if ($month === date('Y-m') && ($p['month'] ?? '') === date('Y-m')) unset($p['month']);
    return 'events.php?' . http_build_query($p, '', '&amp;');
}

$flash = $_SESSION['event_flash'] ?? null;
unset($_SESSION['event_flash']);
$error = '';

// ---- POST: delete an event ------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_event') {
    $stmt = $pdo->prepare('SELECT church_id FROM events WHERE event_id = ?');
    $stmt->execute([(int)($_POST['id'] ?? 0)]);
    $row = $stmt->fetch();
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif (!$row || !can_manage_church($pdo, (int)$row['church_id'])) {
        $error = 'You do not have permission to delete this event.';   // the church comes from the record, never the form
    } else {
        $pdo->prepare('DELETE FROM events WHERE event_id = ?')->execute([(int)$_POST['id']]);
        $_SESSION['event_flash'] = 'Event deleted.';
        header('Location: ' . html_entity_decode(cal_url(['view' => 'manage'])));
        exit;
    }
}

// ---- Load the events ------------------------------------------------------------------------
/** Events that can appear between $from and $to, for the chosen church / filter. */
function load_events(PDO $pdo, int $churchId, string $filter, string $from, string $to): array
{
    $where = ['e.event_date <= ?', '((e.repeat_weekly = 0 AND e.event_date >= ?) OR (e.repeat_weekly = 1 AND (e.repeat_until IS NULL OR e.repeat_until >= ?)))'];
    $params = [$to, $from, $from];
    if ($churchId > 0) { $where[] = 'e.church_id = ?'; $params[] = $churchId; }
    if ($filter !== '') { $where[] = 'e.category = ?'; $params[] = $filter; }
    $stmt = $pdo->prepare('SELECT e.*, c.church_name FROM events e JOIN church_info c ON c.church_info_id = e.church_id WHERE ' . implode(' AND ', $where));
    $stmt->execute($params);
    return $stmt->fetchAll();
}

$byDate = [];
$upcoming = [];
$stats = ['events' => 0, 'registrants' => 0, 'participants' => 0];
$regUpcoming = $regPast = $otherUpcoming = $otherPast = [];
$found = [];

if ($view === 'calendar') {
    foreach (load_events($pdo, $churchId, $filter, $gridFrom, $gridTo) as $ev) {
        foreach (event_occurrences($ev, $gridFrom, $gridTo) as $d) $byDate[$d][] = ['date' => $d, 'event' => $ev];
    }
    foreach ($byDate as &$list) sort_occurrences($list);
    unset($list);

    // "Upcoming": the next few things from today, independent of the month being viewed.
    $horizon = date('Y-m-d', strtotime('+60 days'));
    foreach (load_events($pdo, $churchId, $filter, $today, $horizon) as $ev) {
        foreach (event_occurrences($ev, $today, $horizon) as $d) $upcoming[] = ['date' => $d, 'event' => $ev];
    }
    sort_occurrences($upcoming);
    $upcoming = array_slice($upcoming, 0, 8);

    // Search (?q=): every mass / event from today on that matches, one row per event at its next date.
    // Each word typed must appear somewhere in the title, kind, place, description or church name.
    $found = [];
    if ($q !== '') {
        $where = ['1 = 1'];
        $params = [];
        foreach (array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY), 0, 6) as $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $where[] = '(e.title LIKE ? OR e.event_type LIKE ? OR e.location LIKE ? OR e.description LIKE ? OR c.church_name LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }
        if ($churchId > 0) { $where[] = 'e.church_id = ?'; $params[] = $churchId; }
        if ($filter !== '') { $where[] = 'e.category = ?'; $params[] = $filter; }
        $stmt = $pdo->prepare('SELECT e.*, c.church_name FROM events e JOIN church_info c ON c.church_info_id = e.church_id WHERE ' . implode(' AND ', $where));
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $ev) {
            $next = event_next_date($ev, $today);
            if ($next !== null) $found[] = ['date' => $next, 'event' => $ev];
        }
        sort_occurrences($found);
    }
} else {
    // The numbers at the top: events that take registrations, sign-ups, and the people they cover.
    $churchSql = $churchId > 0 ? ' AND e.church_id = ?' : '';
    $stmt = $pdo->prepare(
        'SELECT COUNT(DISTINCT e.event_id) AS events, COUNT(r.registration_id) AS registrants, COALESCE(SUM(r.people), 0) AS participants,
                COALESCE(SUM(CASE WHEN r.checked_in_at IS NOT NULL THEN r.people ELSE 0 END), 0) AS arrived
           FROM events e LEFT JOIN event_registrations r ON r.event_id = e.event_id
          WHERE e.registration_required = 1 AND e.repeat_weekly = 0' . $churchSql
    );
    $stmt->execute($churchId > 0 ? [$churchId] : []);
    $stats = $stmt->fetch();

    // Search: event title / location, or the name / email of anyone registered.
    $scopeSql = $churchSql;
    $sp = $churchId > 0 ? [$churchId] : [];
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $scopeSql .= ' AND (e.title LIKE ? OR e.location LIKE ? OR EXISTS (SELECT 1 FROM event_registrations rr WHERE rr.event_id = e.event_id AND (rr.name LIKE ? OR rr.email LIKE ?)))';
        array_push($sp, $like, $like, $like, $like);
    }

    $stmt = $pdo->prepare(
        'SELECT e.*, c.church_name, COUNT(r.registration_id) AS regs, COALESCE(SUM(r.people), 0) AS people,
                COALESCE(SUM(CASE WHEN r.checked_in_at IS NOT NULL THEN r.people ELSE 0 END), 0) AS arrived,
                (SELECT COUNT(*) FROM event_organizers o WHERE o.event_id = e.event_id AND o.revoked_at IS NULL) AS organizers
           FROM events e JOIN church_info c ON c.church_info_id = e.church_id
      LEFT JOIN event_registrations r ON r.event_id = e.event_id
          WHERE e.registration_required = 1 AND e.repeat_weekly = 0' . $scopeSql . '
       GROUP BY e.event_id ORDER BY e.event_date, e.start_time'
    );
    $stmt->execute($sp);
    $regEvents = $stmt->fetchAll();
    // Unread community-chat messages per event, for the admin looking at this list.
    $chatUnread = ($isSuper || $isChurchAdmin) ? ev_chat_unread($pdo, array_column($regEvents, 'event_id'), 'admin', (int)$_SESSION['user_id']) : [];

    $stmt = $pdo->prepare(
        'SELECT e.*, c.church_name FROM events e JOIN church_info c ON c.church_info_id = e.church_id
          WHERE NOT (e.registration_required = 1 AND e.repeat_weekly = 0)' . $scopeSql . ' ORDER BY e.event_date, e.start_time'
    );
    $stmt->execute($sp);
    $otherEvents = $stmt->fetchAll();

    $canCache = [];
    $split = function (array $events, array &$upcomingOut, array &$pastOut) use (&$canCache, $pdo, $today): void {
        foreach ($events as $ev) {
            $cid = (int)$ev['church_id'];
            $ev['can_manage'] = $canCache[$cid] ??= can_manage_church($pdo, $cid);
            $next = event_next_date($ev, $today);
            if ($next !== null) { $ev['shown_date'] = $next; $upcomingOut[] = $ev; }
            else { $ev['shown_date'] = $ev['repeat_weekly'] && $ev['repeat_until'] ? $ev['repeat_until'] : $ev['event_date']; $pastOut[] = $ev; }
        }
        usort($upcomingOut, fn($a, $b) => [$a['shown_date'], (string)$a['start_time']] <=> [$b['shown_date'], (string)$b['start_time']]);
        usort($pastOut, fn($a, $b) => $b['shown_date'] <=> $a['shown_date']);
        $pastOut = array_slice($pastOut, 0, 30);
    };
    $split($regEvents, $regUpcoming, $regPast);
    $split($otherEvents, $otherUpcoming, $otherPast);
}

$dayList = $day ? ($byDate[$day] ?? []) : [];
$prevMonth = date('Y-m', strtotime($monthStart . ' -1 month'));
$nextMonth = date('Y-m', strtotime($monthStart . ' +1 month'));
$churchLabel = $churchId > 0 ? $byId[$churchId]['church_name'] : 'All churches';

// ---- Calendar page extras: the numbers at the top, the church photo, the season, the chosen day ----
if ($view === 'calendar') {
    // Numbers for this month (not affected by the Mass / Event filter).
    $sundayMasses = $langs = $monthEvents = [];
    foreach (load_events($pdo, $churchId, '', $monthStart, $monthEnd) as $ev) {
        $occ = event_occurrences($ev, $monthStart, $monthEnd);
        if (!$occ) continue;
        if ($ev['category'] === 'mass') {
            foreach ($occ as $d) if ((int)date('w', strtotime($d)) === 0) { $sundayMasses[$ev['event_id']] = true; break; }
            if ($lang = cal_language($ev['title'])) $langs[mb_strtolower($lang)] = true;
        } else {
            $monthEvents[$ev['event_id']] = true;
        }
    }
    $calStats = [count($sundayMasses), count($langs), count($monthEvents)];

    $heroPhoto = $churchId > 0 ? church_photo_url($byId[$churchId]['church_photo'] ?? null) : null;
    $season = lit_season($today);


    // The day shown in the side card: the day that was tapped, otherwise today.
    $focusDay = $day ?: $today;
    if (isset($byDate[$focusDay])) {
        $focusItems = $byDate[$focusDay];
    } else {
        $focusItems = [];
        foreach (load_events($pdo, $churchId, $filter, $focusDay, $focusDay) as $ev) {
            foreach (event_occurrences($ev, $focusDay, $focusDay) as $d) $focusItems[] = ['date' => $d, 'event' => $ev];
        }
        sort_occurrences($focusItems);
    }

    // "This week" summary: shown at once when it was written earlier today, otherwise fetched after the page loads.
    $aiSummary = calendar_summary($pdo, $churchId, $filter, $churchId > 0 ? $churchLabel : 'all churches', true);
    $aiUrl = 'calendar-summary.php?' . http_build_query(['church' => $churchId, 'type' => $filter], '', '&amp;');

    // How many upcoming events the signed-in parishioner has registered for (badge on "My Registrations").
    $myRegCount = 0;
    if ($role === 'user') {
        $st = $pdo->prepare('SELECT COUNT(*) FROM event_registrations r JOIN events e ON e.event_id = r.event_id WHERE r.user_id = ? AND e.event_date >= ?');
        $st->execute([(int)$_SESSION['user_id'], $today]);
        $myRegCount = (int)$st->fetchColumn();
    }
}

/** The language in a Mass title, e.g. "Sunday Mass (Mandarin)" -> "Mandarin"; null if none. */
function cal_language(string $title): ?string
{
    return preg_match('/\(([^)]+)\)\s*$/', $title, $m) ? trim($m[1]) : null;
}

/** Short time for a calendar chip: "7:30" in the morning, "7:00pm" after noon. */
function cal_chip_time(?string $t): string
{
    if (!$t) return '';
    $ts = strtotime($t);
    return date('g:i', $ts) . ((int)date('G', $ts) >= 12 ? 'pm' : '');
}

$pageTitle = $view === 'manage' ? 'Event Management' : 'Church Calendar';
$activeNav = 'services';

/** The Calendar | Participants switch (shown to admins only). */
$tabs = function () use ($showManageTab, $view): void {
    if (!$showManageTab) return; ?>
    <nav class="cal-tabs" aria-label="Calendar or participants">
        <a href="<?= cal_url(['view' => '']) ?>" class="<?= $view === 'calendar' ? 'is-active' : '' ?>">Calendar</a>
        <a href="<?= cal_url(['view' => 'manage']) ?>" class="<?= $view === 'manage' ? 'is-active' : '' ?>">Participants</a>
    </nav>
<?php };

/** One event that takes registrations: date, places filled, check-in, Manage, and a "more" menu. */
$chatUnread ??= [];
$renderRegRow = function (array $ev) use ($q, $chatUnread, $today): void {
    $cls = event_type_class($ev['event_type']);
    $ts = strtotime($ev['shown_date']);
    $people = (int)$ev['people']; $cap = (int)$ev['capacity']; $arrived = (int)($ev['arrived'] ?? 0);
    $pct = $cap ? min(100, round($people / $cap * 100)) : null;
    $started = $ev['shown_date'] <= $today;
    $unread = $ev['can_manage'] ? ($chatUnread[(int)$ev['event_id']] ?? 0) : 0; ?>
    <article class="mg-row emx-row <?= $cls ?><?= $cap && $people >= $cap ? ' is-full' : '' ?>">
        <div class="ev-badge emx-date" aria-label="<?= e(date('j F Y', $ts)) ?>"><span><?= e(strtoupper(date('M', $ts))) ?></span><b><?= (int)date('j', $ts) ?></b><small><?= e(date('D', $ts)) ?></small></div>
        <div class="mg-main">
            <h3><a href="event.php?id=<?= (int)$ev['event_id'] ?>"><?= e($ev['title']) ?></a> <span class="ev-tag <?= $cls ?>"><?= e($ev['event_type']) ?></span></h3>
            <p class="ev-meta">
                <span><?= ev_icon('clock', 14) ?> <?= e(event_time_text($ev)) ?></span>
                <?php if ($ev['location']): ?><span><?= ev_icon('pin', 14) ?> <?= e($ev['location']) ?></span><?php endif; ?>
                <?php if ((int)$ev['organizers']): ?><span><?= ev_icon('user', 14) ?> <?= (int)$ev['organizers'] ?> <?= (int)$ev['organizers'] === 1 ? 'organizer' : 'organizers' ?></span><?php endif; ?>
            </p>
            <?= countdown_badge($ev, $ev['shown_date']) ?>
        </div>
        <div class="emx-fill">
            <div class="emx-fill-top"><b><?= $people ?></b><?= $cap ? '<i>/ ' . $cap . '</i>' : '' ?><span><?= $people === 1 ? 'person' : 'people' ?> &middot; <?= (int)$ev['regs'] ?> <?= (int)$ev['regs'] === 1 ? 'sign-up' : 'sign-ups' ?></span></div>
            <i class="emx-bar"><i style="width: <?= $pct ?? ($people ? 100 : 0) ?>%"></i></i>
            <small><?= $cap ? ($people >= $cap ? 'Full' : ($cap - $people) . ' ' . ($cap - $people === 1 ? 'place' : 'places') . ' left') : 'No limit' ?>
                <?php if ($started || $arrived): ?> &middot; <span class="emx-in"><?= ev_icon('check', 11) ?> <?= $arrived ?> checked in</span><?php endif; ?></small>
        </div>
        <div class="emx-acts">
            <?php if ($ev['can_manage']): ?>
                <?php if ($unread): ?><a class="btn-new btn-org emx-chat" href="event-chat.php?id=<?= (int)$ev['event_id'] ?>" title="<?= $unread ?> unread messages"><?= ev_icon('mail', 14) ?> Chat <span class="chat-unread"><?= $unread > 99 ? '99+' : $unread ?></span></a><?php endif; ?>
                <a class="btn-manage" href="event-participants.php?id=<?= (int)$ev['event_id'] ?>"><?= ev_icon('users', 15) ?> Manage</a>
            <?php endif; ?>
            <details class="emx-menu">
                <summary class="ico-btn" aria-label="More for <?= e($ev['title']) ?>" title="More"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg></summary>
                <div class="emx-pop">
                    <a href="event.php?id=<?= (int)$ev['event_id'] ?>"><?= ev_icon('calendar', 14) ?> View event page</a>
                    <?php if ($ev['can_manage']): ?>
                        <a href="event-form.php?id=<?= (int)$ev['event_id'] ?>"><?= ev_icon('pencil', 14) ?> Edit event</a>
                        <a href="event-organizers.php?id=<?= (int)$ev['event_id'] ?>"><?= ev_icon('user', 14) ?> Organizers<?= (int)$ev['organizers'] ? ' <em>' . (int)$ev['organizers'] . '</em>' : '' ?></a>
                        <?php if (!$unread): ?><a href="event-chat.php?id=<?= (int)$ev['event_id'] ?>"><?= ev_icon('mail', 14) ?> Community chat</a><?php endif; ?>
                        <form method="post" action="<?= cal_url(['view' => 'manage']) ?>">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                            <input type="hidden" name="action" value="delete_event">
                            <input type="hidden" name="id" value="<?= (int)$ev['event_id'] ?>">
                            <button type="submit" class="is-danger" data-confirm="Delete this event and its <?= (int)$ev['regs'] ?> registrations? This cannot be undone."><?= ev_icon('trash', 14) ?> Delete event</button>
                        </form>
                    <?php endif; ?>
                    <p class="emx-pop-note"><?= ev_icon('church', 13) ?> <?= e($ev['church_name']) ?></p>
                </div>
            </details>
        </div>
    </article>
<?php };

/** One event without registration (a Mass schedule, a notice...): compact row with edit / delete. */
$renderOtherRow = function (array $ev): void { ?>
    <article class="ev-row">
        <div class="ev-badge" aria-label="<?= e(date('j F Y', strtotime($ev['shown_date']))) ?>"><span><?= e(strtoupper(date('M', strtotime($ev['shown_date'])))) ?></span><b><?= (int)date('j', strtotime($ev['shown_date'])) ?></b></div>
        <div class="ev-main">
            <h3><a href="event.php?id=<?= (int)$ev['event_id'] ?>&amp;date=<?= e($ev['shown_date']) ?>"><?= e($ev['title']) ?></a> <span class="ev-tag <?= event_type_class($ev['event_type']) ?>"><?= e($ev['event_type']) ?></span></h3>
            <p class="ev-meta">
                <span><?= ev_icon('clock', 14) ?> <?= e(event_time_text($ev)) ?></span>
                <?php if ($ev['location']): ?><span><?= ev_icon('pin', 14) ?> <?= e($ev['location']) ?></span><?php endif; ?>
                <span><?= ev_icon('church', 14) ?> <?= e($ev['church_name']) ?></span>
                <?php if ($ev['repeat_weekly']): ?><span><?= ev_icon('repeat', 14) ?> Every <?= e(date('l', strtotime($ev['event_date']))) ?></span><?php endif; ?>
            </p>
            <?= countdown_badge($ev, $ev['shown_date']) ?>
        </div>
        <?php if ($ev['can_manage']): ?>
            <form method="post" action="<?= cal_url(['view' => 'manage']) ?>" class="ev-actions">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="delete_event">
                <input type="hidden" name="id" value="<?= (int)$ev['event_id'] ?>">
                <a class="ico-btn sm" href="event-form.php?id=<?= (int)$ev['event_id'] ?>" title="Edit" aria-label="Edit <?= e($ev['title']) ?>"><?= ev_icon('pencil', 14) ?></a>
                <button type="submit" class="ico-btn sm danger" data-confirm="Delete this event? This cannot be undone." title="Delete" aria-label="Delete <?= e($ev['title']) ?>"><?= ev_icon('trash', 14) ?></button>
            </form>
        <?php endif; ?>
    </article>
<?php };

include __DIR__ . '/includes/header.php';
?>
<main class="cal-page<?= $view === 'calendar' ? ' is-cal' : '' ?>">
<?php if ($view === 'calendar'): ?>
    <!-- Hero: title, this month's numbers, the church photo and the liturgical season -->
    <section class="cx-hero">
        <div class="cx-wrap cx-hero-inner">
            <div class="cx-hero-text">
                <?php back_button('index.php#services', 'Back to Services'); ?>
                <p class="cx-eyebrow">Parish life &middot; Masses &amp; gatherings</p>
                <h1>Church Calendar</h1>
                <p class="cx-lead">Find a Mass in your language, join a parish gathering, and keep track of what you&rsquo;ve registered for.</p>
                <dl class="cx-stats">
                    <div><dt>Sunday Masses</dt><dd><?= $calStats[0] ?></dd></div>
                    <div><dt>Languages</dt><dd><?= $calStats[1] ?></dd></div>
                    <div><dt>Events this month</dt><dd><?= $calStats[2] ?></dd></div>
                </dl>
                <!-- Which church's calendar: sits beside the church photo it changes -->
                <div class="cx-hero-church">
                    <p class="cx-hero-church-l" id="cal-church-l">Showing the calendar for</p>
                    <?php if ($isChurchAdmin): ?>
                        <span class="cx-church is-fixed"><?= ev_icon('church', 16) ?> <?= e($churchLabel) ?></span>
                    <?php else: ?>
                        <form method="get" action="events.php" class="cx-church" id="cal-church-form">
                            <?= ev_icon('church', 16) ?>
                            <?php if ($filter): ?><input type="hidden" name="type" value="<?= e($filter) ?>"><?php endif; ?>
                            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
                            <label for="cal-church" class="sr-only">Church</label>
                            <select id="cal-church" name="church" aria-label="Church" data-church-picker>
                                <option value="0" data-name="All churches" data-loc="Every parish" <?= $churchId === 0 ? 'selected' : '' ?>>All churches</option>
                                <?php foreach ($churches as $ch): ?>
                                    <option value="<?= (int)$ch['church_info_id'] ?>" data-name="<?= e($ch['church_name']) ?>" data-loc="<?= e($ch['church_location']) ?>" data-photo="<?= e((string)church_photo_url($ch['church_photo'])) ?>" <?= (int)$ch['church_info_id'] === $churchId ? 'selected' : '' ?>><?= e($ch['church_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="cx-hero-art">
                <div class="cx-photo<?= $heroPhoto ? '' : ' is-empty' ?>">
                    <?php if ($heroPhoto): ?>
                        <img src="<?= e($heroPhoto) ?>" alt="<?= e($churchLabel) ?>">
                    <?php else: ?>
                        <svg class="cx-photo-art" viewBox="0 0 200 140" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"><path d="M100 8v22M92 16h16"/><path d="M60 70 100 34l40 36"/><path d="M68 66v66h64V66"/><path d="M92 132v-22a8 8 0 0 1 16 0v22"/><circle cx="100" cy="64" r="8"/><path d="M20 132V92l40-22M180 132V92l-40-22"/><path d="M10 132h180"/></g></svg>
                        <span class="cx-photo-name"><?= e($churchLabel) ?></span>
                    <?php endif; ?>
                </div>
                <div class="cx-season tone-<?= e($season['tone']) ?>">
                    <span class="cx-season-ico" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg></span>
                    <span><small>Liturgical season</small><b><?= e($season['name']) ?> &middot; <?= e($season['next']) ?></b></span>
                </div>
            </div>
        </div>
    </section>

    <div class="cx-wrap cx-body">
        <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>

        <!-- One bar: Mass / Event filter, search, my registrations (the church is picked in the hero, beside its photo) -->
        <div class="cx-toolbar">
            <nav class="cx-filter" aria-label="Show">
                <a href="<?= cal_url(['type' => '']) ?>" class="<?= $filter === '' ? 'is-active' : '' ?>">All</a>
                <a href="<?= cal_url(['type' => 'mass']) ?>" class="<?= $filter === 'mass' ? 'is-active' : '' ?>">Masses</a>
                <a href="<?= cal_url(['type' => 'event']) ?>" class="<?= $filter === 'event' ? 'is-active' : '' ?>">Events</a>
            </nav>
            <form method="get" action="events.php" class="cx-search" role="search">
                <input type="hidden" name="church" value="<?= $churchId ?>">
                <?php if ($filter): ?><input type="hidden" name="type" value="<?= e($filter) ?>"><?php endif; ?>
                <?php if ($month !== date('Y-m')): ?><input type="hidden" name="month" value="<?= e($month) ?>"><?php endif; ?>
                <?= ev_icon('search', 16) ?>
                <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search a Mass, language or event" aria-label="Search masses and events" maxlength="100">
                <?php if ($q !== ''): ?><a href="<?= cal_url(['q' => '']) ?>" class="cal-search-clear" aria-label="Clear the search">&times;</a><?php endif; ?>
            </form>
            <?php $tabs(); ?>
            <?php if ($role === 'user'): ?>
                <a class="cx-nearme" href="mass-finder.php"><?= ev_icon('pin', 15) ?> Masses near me</a>
                <a class="cx-myreg" href="my-events.php"><?= ev_icon('check', 15) ?> My Registrations<?php if ($myRegCount): ?> <span class="cx-myreg-n"><?= $myRegCount ?></span><?php endif; ?></a>
            <?php endif; ?>
        </div>

        <?php if ($q !== ''): $shown = array_slice($found, 0, 40); ?>
            <section class="cal-found" id="results" aria-label="Search results">
                <div class="cal-found-head">
                    <h2><?= count($found) ?> <?= count($found) === 1 ? 'result' : 'results' ?> for &ldquo;<?= e($q) ?>&rdquo; <span><?= e($churchLabel) ?><?= $filter ? ' &middot; ' . ($filter === 'mass' ? 'Masses' : 'Events') : '' ?></span></h2>
                    <div class="cal-found-tools">
                        <?php if ($churchId > 0 && !$isChurchAdmin): ?><a href="<?= cal_url(['church' => 0]) ?>#results">Search all churches</a><?php endif; ?>
                        <a href="<?= cal_url(['q' => '']) ?>">Clear search</a>
                    </div>
                </div>
                <?php if (!$found): ?>
                    <p class="up-empty">No upcoming Mass or event matches your search. Try a shorter word<?= $churchId > 0 && !$isChurchAdmin ? ', or search all churches' : '' ?>.</p>
                <?php endif; ?>
                <div class="cal-found-list">
                    <?php foreach ($shown as $it): $ev = $it['event']; $reg = $ev['registration_required'] && !$ev['repeat_weekly']; ?>
                        <a class="cal-found-item <?= event_type_class($ev['event_type']) ?>" href="event.php?id=<?= (int)$ev['event_id'] ?>&amp;date=<?= e($it['date']) ?>">
                            <span class="cal-found-date"><small><?= e(strtoupper(date('M', strtotime($it['date'])))) ?></small><b><?= (int)date('j', strtotime($it['date'])) ?></b><small><?= e(date('D', strtotime($it['date']))) ?></small></span>
                            <span class="cal-found-main">
                                <strong><?= e($ev['title']) ?></strong>
                                <span><?= e(event_time_text($ev)) ?><?= $ev['location'] ? ' &middot; ' . e($ev['location']) : '' ?></span>
                                <span class="cal-found-church"><?= e($ev['church_name']) ?></span>
                            </span>
                            <span class="cal-found-tags">
                                <i><?= e($ev['event_type']) ?></i>
                                <?php if ($ev['repeat_weekly']): ?><i class="is-plain">Every <?= e(date('l', strtotime($it['date']))) ?></i><?php endif; ?>
                                <?php if ($reg): ?><i class="is-reg">Registration</i><?php endif; ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php if (count($found) > count($shown)): ?><p class="up-empty">Showing the first <?= count($shown) ?>. Add another word to narrow the search.</p><?php endif; ?>
            </section>
        <?php endif; ?>


        <!-- "This week": a short summary of the next 7 days, written by AI from this calendar -->
        <!-- is-ai: the AI look (glowing border, sparkles, word-by-word text); left off when the summary is the plain fallback -->
        <section class="cx-ai<?= $aiSummary ? ($aiSummary['ai'] ? ' is-ai' : '') : ' is-loading is-ai' ?>" id="cx-ai" data-url="<?= $aiUrl ?>" aria-live="polite">
            <span class="cx-ai-ico" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2l1.9 5.6L19.5 9.5l-5.6 1.9L12 17l-1.9-5.6L4.5 9.5l5.6-1.9z"/><path class="ai-twinkle" d="M19 14l.9 2.6 2.6.9-2.6.9L19 21l-.9-2.6-2.6-.9 2.6-.9z" opacity=".7"/><path class="ai-twinkle is-late" d="M5 2.5l.6 1.7 1.7.6-1.7.6L5 7.1l-.6-1.7-1.7-.6 1.7-.6z" opacity=".8"/></svg></span>
            <div class="cx-ai-body">
                <p class="cx-ai-label">This week <?= $churchId > 0 ? 'at ' . e($churchLabel) : 'across the parishes' ?>
                    <span class="cx-ai-range"><?= e($aiSummary['range'] ?? '') ?></span>
                    <span class="cx-ai-badge"<?= $aiSummary && !$aiSummary['ai'] ? ' hidden' : '' ?>><svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2l1.9 5.6L19.5 9.5l-5.6 1.9L12 17l-1.9-5.6L4.5 9.5l5.6-1.9z"/></svg> AI summary</span></p>
                <p class="cx-ai-text"><?= $aiSummary ? e($aiSummary['text']) : '<span class="cx-ai-thinking">AI is reading this week&rsquo;s calendar<span class="ai-dots"><i></i><i></i><i></i></span></span><span class="cx-ai-skel"></span><span class="cx-ai-skel is-short"></span>' ?></p>
                <p class="cx-ai-note">Written by AI from this calendar. Please check exact times in the calendar below.</p>
            </div>
        </section>
        <div class="cx-layout">
            <!-- Month grid -->
            <section class="cx-cal" aria-label="Calendar for <?= e(date('F Y', strtotime($monthStart))) ?>">
                <div class="cx-cal-head">
                    <h2><?= e(date('F', strtotime($monthStart))) ?> <span class="cx-year"><?= e(date('Y', strtotime($monthStart))) ?></span> <small><?= e($churchLabel) ?></small></h2>
                    <div class="cx-cal-tools">
                        <?php if ($canManageSelected): ?>
                            <a class="btn-new" href="event-form.php?church=<?= $churchId ?>"><?= ev_icon('plus', 15) ?> New Event</a>
                        <?php endif; ?>
                        <a class="cx-today" href="<?= cal_url(['month' => date('Y-m')]) ?>">Today</a>
                        <a class="cx-arrow" href="<?= cal_url(['month' => $prevMonth]) ?>" aria-label="Previous month"><?= ev_icon('left', 16) ?></a>
                        <a class="cx-arrow" href="<?= cal_url(['month' => $nextMonth]) ?>" aria-label="Next month"><?= ev_icon('right', 16) ?></a>
                    </div>
                </div>

                <div class="cx-grid" role="grid">
                    <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $dow): ?><div class="cx-dow" role="columnheader"><?= $dow ?></div><?php endforeach; ?>
                    <?php for ($d = $gridFrom; $d <= $gridTo; $d = date('Y-m-d', strtotime($d . ' +1 day'))):
                        $items = $byDate[$d] ?? [];
                        $feast = lit_feast($d);
                        $cls = 'cx-cell' . (substr($d, 0, 7) !== $month ? ' is-other' : '') . ((int)date('w', strtotime($d)) === 0 ? ' is-sun' : '')
                             . ($d === $today ? ' is-today' : '') . ($d === $day ? ' is-selected' : '');
                        $dayUrl = cal_url(['day' => $d, 'month' => $month]);
                    ?>
                        <div class="<?= $cls ?>" role="gridcell" data-href="<?= $dayUrl ?>">
                            <a class="cx-daynum" href="<?= $dayUrl ?>" aria-label="<?= e(date('l, j F', strtotime($d))) ?><?= $feast ? ', ' . e($feast[0]) : '' ?><?= $items ? ', ' . count($items) . ' on the calendar' : '' ?>"><?= (int)date('j', strtotime($d)) ?></a>
                            <?php if ($feast): ?><span class="cx-feast is-<?= e($feast[1]) ?>"><?= e($feast[0]) ?></span><?php endif; ?>
                            <?php foreach (array_slice($items, 0, 3) as $it): $ev = $it['event']; $isMass = $ev['category'] === 'mass'; ?>
                                <a class="cx-chip <?= $isMass ? 'is-mass' : 'is-event' ?>" href="event.php?id=<?= (int)$ev['event_id'] ?>&amp;date=<?= $d ?>"
                                   title="<?= e($ev['title'] . ' · ' . event_time_text($ev) . ($churchId === 0 ? ' · ' . $ev['church_name'] : '')) ?>">
                                    <i aria-hidden="true"></i><?php if (!$ev['is_all_day'] && $ev['start_time']): ?><b><?= e(cal_chip_time($ev['start_time'])) ?></b><?php endif; ?>
                                    <span><?= e($isMass ? (cal_language($ev['title']) ?? $ev['title']) : $ev['title']) ?></span>
                                </a>
                            <?php endforeach; ?>
                            <?php if (count($items) > 3): ?><a class="cx-more" href="<?= $dayUrl ?>">+<?= count($items) - 3 ?> more</a><?php endif; ?>
                        </div>
                    <?php endfor; ?>
                </div>
                <div class="cx-legend">
                    <span class="is-mass"><i></i>Mass</span>
                    <span class="is-event"><i></i>Parish event</span>
                    <span class="is-feast"><em>Italic</em> Feast or solemnity</span>
                    <span class="cx-legend-tip">Tap a day to see its full schedule</span>
                </div>
            </section>

            <aside class="cx-side">
                <!-- The tapped day (or today) -->
                <section class="cx-day">
                    <div class="cx-day-head">
                        <span class="cx-day-tile"><small><?= e(strtoupper(date('D', strtotime($focusDay)))) ?></small><b><?= (int)date('j', strtotime($focusDay)) ?></b></span>
                        <h2><?= $focusDay === $today ? 'Today &middot; ' : '' ?><?= e(date('l, j F', strtotime($focusDay))) ?></h2>
                        <?php if ($day): ?><a class="cx-day-clear" href="<?= cal_url(['day' => '']) ?>" aria-label="Back to today">&times;</a><?php endif; ?>
                    </div>
                    <?php if ($f = lit_feast($focusDay)): ?><p class="cx-day-feast"><?= e($f[0]) ?></p><?php endif; ?>
                    <?php if (!$focusItems): ?>
                        <p class="cx-day-empty">Nothing scheduled on this day<?= $filter ? ' in this filter' : '' ?>.</p>
                    <?php else: ?>
                        <ul class="cx-day-list">
                            <?php foreach ($focusItems as $it): $ev = $it['event']; ?>
                                <li class="<?= $ev['category'] === 'mass' ? 'is-mass' : 'is-event' ?>">
                                    <a href="event.php?id=<?= (int)$ev['event_id'] ?>&amp;date=<?= e($focusDay) ?>">
                                        <span class="cx-day-time"><?= $ev['is_all_day'] ? 'All day' : e(fmt_time($ev['start_time'])) ?></span>
                                        <span class="cx-day-title"><?= e($ev['title']) ?><small><?= e($ev['location'] ?: $ev['church_name']) ?><?= $churchId === 0 && $ev['location'] ? ' &middot; ' . e($ev['church_name']) : '' ?></small></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>

                <!-- Upcoming, grouped by day -->
                <section class="cx-up">
                    <div class="cx-up-head"><h2>Upcoming</h2><span class="week-badge">Week <?= (int)date('W') ?></span></div>
                    <?php if (!$upcoming): ?><p class="cx-day-empty">No upcoming Masses or events<?= $filter ? ' in this filter' : '' ?>.</p><?php endif; ?>
                    <?php $groups = []; foreach ($upcoming as $u) $groups[$u['date']][] = $u; ?>
                    <?php foreach ($groups as $gDate => $items): $gFeast = lit_feast($gDate); ?>
                        <div class="cx-up-day">
                            <span class="cx-up-date"><small><?= e(strtoupper(date('D', strtotime($gDate)))) ?></small><b><?= (int)date('j', strtotime($gDate)) ?></b></span>
                            <div class="cx-up-items">
                                <?php if ($gFeast): ?><p class="cx-feast-line"><?= e($gFeast[0]) ?></p><?php endif; ?>
                                <?php foreach ($items as $it): $ev = $it['event']; $reg = $ev['registration_required'] && !$ev['repeat_weekly']; ?>
                                    <div class="cx-up-item">
                                        <a class="cx-up-title" href="event.php?id=<?= (int)$ev['event_id'] ?>&amp;date=<?= $gDate ?>"><?= e($ev['title']) ?></a>
                                        <span class="cx-up-meta"><?= $ev['is_all_day'] ? 'All day' : e(fmt_time($ev['start_time'])) ?> &middot; <?= e($ev['location'] ?: $ev['church_name']) ?></span>
                                        <?= countdown_badge($ev, $gDate) ?>
                                        <?php if ($reg): ?><a class="up-reg" href="event.php?id=<?= (int)$ev['event_id'] ?>&amp;date=<?= $gDate ?>#register">Register &rarr;</a><?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </section>
            </aside>
        </div>
    </div>

<?php else: ?>
    <?php back_button('index.php#services', 'Back to Services'); ?>
    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>
    <div class="cal-toolbar">
        <?php if ($isChurchAdmin): ?>
            <span class="cal-church-fixed"><?= ev_icon('church', 15) ?> <?= e($churchLabel) ?></span>
        <?php else: ?>
            <form method="get" action="events.php" class="cal-church" id="cal-church-form">
                <input type="hidden" name="view" value="manage">
                <label for="cal-church" class="sr-only">Church</label>
                <select id="cal-church" name="church" aria-label="Church" data-church-picker>
                    <option value="0" data-name="All churches" data-loc="Every parish" <?= $churchId === 0 ? 'selected' : '' ?>>All churches</option>
                    <?php foreach ($churches as $ch): ?>
                        <option value="<?= (int)$ch['church_info_id'] ?>" data-name="<?= e($ch['church_name']) ?>" data-loc="<?= e($ch['church_location']) ?>" data-photo="<?= e((string)church_photo_url($ch['church_photo'])) ?>" <?= (int)$ch['church_info_id'] === $churchId ? 'selected' : '' ?>><?= e($ch['church_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        <?php endif; ?>
    </div>
    <section class="ev-manage emx">
        <div class="mg-top">
            <h1>Event Management</h1>
            <div class="mg-top-tools">
                <?php $tabs(); ?>
                <?php if ($canManageSelected): ?><a class="btn-primary-lg" href="event-form.php?church=<?= $churchId ?>"><?= ev_icon('plus', 16) ?> New Event</a><?php endif; ?>
            </div>
        </div>

        <?php
        $partic = (int)$stats['participants']; $arrivedAll = (int)$stats['arrived'];
        // Weekly Masses grouped by their day ("Sundays: 7:30 AM Mandarin, 9:30 AM English ..."); other events stay as rows.
        $massDays = []; $otherRows = [];
        foreach ($otherUpcoming as $ev) {
            if ($ev['category'] === 'mass' && $ev['repeat_weekly']) $massDays[(int)date('w', strtotime($ev['event_date']))][] = $ev;
            else $otherRows[] = $ev;
        }
        ksort($massDays);
        foreach ($massDays as &$list) usort($list, fn($a, $b) => strcmp((string)$a['start_time'], (string)$b['start_time']) ?: strcmp($a['church_name'], $b['church_name']));
        unset($list);
        $massCount = array_sum(array_map('count', $massDays));
        ?>
        <div class="emx-kpis">
            <div class="emx-kpi"><span class="emx-kpi-ico is-purple"><?= ev_icon('calendar', 18) ?></span><div><small>Upcoming with registration</small><b><?= count($regUpcoming) ?></b><em><?= (int)$stats['events'] ?> in all</em></div></div>
            <div class="emx-kpi"><span class="emx-kpi-ico is-green"><?= ev_icon('user', 18) ?></span><div><small>Sign-ups</small><b><?= (int)$stats['registrants'] ?></b><em>registrations made</em></div></div>
            <div class="emx-kpi"><span class="emx-kpi-ico is-indigo"><?= ev_icon('users', 18) ?></span><div><small>People coming</small><b><?= $partic ?></b><em>including family &amp; groups</em></div></div>
            <div class="emx-kpi"><span class="emx-kpi-ico is-gold"><?= ev_icon('check', 18) ?></span><div><small>Checked in</small><b><?= $arrivedAll ?> <i><?= $partic ? round($arrivedAll / $partic * 100) . '%' : '' ?></i></b><em>scanned at the door</em></div></div>
        </div>

        <div class="emx-bar-row">
            <nav class="emx-tabs" role="tablist" aria-label="Show">
                <button type="button" role="tab" class="is-on" data-pane="up" aria-selected="true">Upcoming <span><?= count($regUpcoming) ?></span></button>
                <button type="button" role="tab" data-pane="past" aria-selected="false">Past <span><?= count($regPast) ?></span></button>
                <button type="button" role="tab" data-pane="mass" aria-selected="false">Masses &amp; other <span><?= $massCount + count($otherRows) ?></span></button>
            </nav>
            <form method="get" action="events.php" class="mg-search" role="search">
                <input type="hidden" name="view" value="manage">
                <input type="hidden" name="church" value="<?= $churchId ?>">
                <?= ev_icon('search', 16) ?>
                <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search events or participants..." aria-label="Search events or participants" maxlength="100">
                <?php if ($q !== ''): ?><a href="<?= cal_url(['view' => 'manage']) ?>" class="mg-clear">Clear</a><?php endif; ?>
            </form>
        </div>

        <?php if ($q !== ''): ?><p class="bul-found"><?= count($regUpcoming) + count($regPast) + count($otherUpcoming) + count($otherPast) ?> matching events for &ldquo;<?= e($q) ?>&rdquo;</p><?php endif; ?>

        <div class="emx-pane" data-pane="up">
            <?php if ($regUpcoming): ?><div class="mg-list"><?php foreach ($regUpcoming as $ev) $renderRegRow($ev); ?></div>
            <?php else: ?><div class="emx-empty"><?= ev_icon('calendar', 22) ?><b><?= $q !== '' ? 'No upcoming events match your search' : 'No upcoming events with registration' ?></b><p>Create an event and tick &ldquo;Requires Registration&rdquo; to take sign-ups.</p></div><?php endif; ?>
        </div>

        <div class="emx-pane" data-pane="past">
            <h2 class="ann-heading ann-heading-sub emx-nojs">Past events with registration</h2>
            <?php if ($regPast): ?><div class="mg-list is-past"><?php foreach ($regPast as $ev) $renderRegRow($ev); ?></div>
            <?php else: ?><div class="emx-empty"><?= ev_icon('clock', 22) ?><b>No past events yet</b></div><?php endif; ?>
        </div>

        <div class="emx-pane" data-pane="mass">
            <h2 class="ann-heading ann-heading-sub emx-nojs">Mass schedules &amp; events without registration</h2>
            <?php if ($massDays): ?>
                <div class="emx-masses">
                    <?php foreach ($massDays as $dow => $list): ?>
                        <section class="emx-mday">
                            <h3><?= e(['Sundays', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays'][$dow]) ?> <span><?= count($list) ?> <?= count($list) === 1 ? 'Mass' : 'Masses' ?></span></h3>
                            <ul>
                                <?php foreach ($list as $ev): $lang = cal_language($ev['title']); ?>
                                    <li>
                                        <b class="emx-mtime"><?= e(fmt_time($ev['start_time'])) ?></b>
                                        <span class="emx-mt"><a href="event.php?id=<?= (int)$ev['event_id'] ?>&amp;date=<?= e($ev['shown_date']) ?>"><?= e(preg_replace('/\s*\([^)]*\)\s*$/', '', $ev['title'])) ?></a>
                                            <?php if ($lang): ?><em class="emx-lang"><?= e($lang) ?></em><?php endif; ?>
                                            <small><?= e($ev['location'] ?: $ev['church_name']) ?><?= $churchId === 0 ? ' &middot; ' . e($ev['church_name']) : '' ?></small></span>
                                        <?php if ($ev['can_manage']): ?>
                                            <form method="post" action="<?= cal_url(['view' => 'manage']) ?>" class="ev-actions">
                                                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                                                <input type="hidden" name="action" value="delete_event">
                                                <input type="hidden" name="id" value="<?= (int)$ev['event_id'] ?>">
                                                <a class="ico-btn sm" href="event-form.php?id=<?= (int)$ev['event_id'] ?>" title="Edit" aria-label="Edit <?= e($ev['title']) ?>"><?= ev_icon('pencil', 14) ?></a>
                                                <button type="submit" class="ico-btn sm danger" data-confirm="Delete this Mass time? This cannot be undone." title="Delete" aria-label="Delete <?= e($ev['title']) ?>"><?= ev_icon('trash', 14) ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </section>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($otherRows): ?>
                <h2 class="ann-heading ann-heading-sub">Other events</h2>
                <div class="ev-list"><?php foreach ($otherRows as $ev) $renderOtherRow($ev); ?></div>
            <?php endif; ?>
            <?php if ($otherPast): ?>
                <h2 class="ann-heading ann-heading-sub">Past events</h2>
                <div class="ev-list is-past"><?php foreach ($otherPast as $ev) $renderOtherRow($ev); ?></div>
            <?php endif; ?>
            <?php if (!$massDays && !$otherRows && !$otherPast): ?><div class="emx-empty"><?= ev_icon('church', 22) ?><b>No Mass times or other events</b></div><?php endif; ?>
        </div>
    </section>
<?php endif; ?>
</main>
<script>
// "This week" summary: fetched after the page has loaded when it was not ready yet.
(function () {
    var box = document.getElementById('cx-ai');
    if (!box) return;
    var textEl = box.querySelector('.cx-ai-text');
    // AI text appears word by word, as if being written (the words are all in the page; CSS only fades them in).
    function reveal(text) {
        textEl.textContent = '';
        var words = text.split(/(\s+)/), step = Math.min(45, 1800 / Math.max(1, words.length / 2));
        words.forEach(function (w, i) {
            if (/^\s+$/.test(w)) { textEl.appendChild(document.createTextNode(w)); return; }
            var s = document.createElement('span');
            s.className = 'cx-ai-w';
            s.style.animationDelay = Math.round(i / 2 * step) + 'ms';
            s.textContent = w;
            textEl.appendChild(s);
        });
    }
    if (!box.classList.contains('is-loading')) {
        if (box.classList.contains('is-ai')) reveal(textEl.textContent.trim());
        return;
    }
    fetch(box.dataset.url.replace(/&amp;/g, '&'), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
        .then(function (d) {
            if (!d || !d.text) throw 0;
            box.querySelector('.cx-ai-range').textContent = d.range || '';
            box.querySelector('.cx-ai-badge').hidden = !d.ai;
            box.classList.toggle('is-ai', !!d.ai);
            box.classList.remove('is-loading');
            if (d.ai) reveal(d.text); else textEl.textContent = d.text;
        })
        .catch(function () { box.hidden = true; });   // the calendar below still has everything
})();
// Tapping anywhere in a day box opens that day (links inside it still work as usual).
document.querySelectorAll('.cx-cell[data-href]').forEach(function (cell) {
    cell.addEventListener('click', function (ev) {
        if (ev.target.closest('a')) return;
        location.href = cell.dataset.href.replace(/&amp;/g, '&');
    });
});
var calChurch = document.getElementById('cal-church');   // not there for a church admin (fixed church)
if (calChurch) calChurch.addEventListener('change', function () {
    document.getElementById('cal-church-form').submit();
});
// Event Management tabs: Upcoming / Past / Masses & other. While searching, every section stays visible.
(function () {
    var tabs = document.querySelectorAll('.emx-tabs [data-pane]'), panes = document.querySelectorAll('.emx-pane');
    if (!tabs.length || document.querySelector('.mg-search input[name=q]').value) return;
    document.querySelector('.emx').classList.add('has-tabs');
    function show(name) {
        tabs.forEach(function (t) { var on = t.dataset.pane === name; t.classList.toggle('is-on', on); t.setAttribute('aria-selected', on); });
        panes.forEach(function (p) { p.hidden = p.dataset.pane !== name; });
        try { sessionStorage.setItem('emx-tab', name); } catch (e) {}
    }
    tabs.forEach(function (t) { t.addEventListener('click', function () { show(t.dataset.pane); }); });
    var saved = null; try { saved = sessionStorage.getItem('emx-tab'); } catch (e) {}
    show(saved && document.querySelector('.emx-pane[data-pane="' + saved + '"]') ? saved : 'up');
})();
// "More" menus: only one open at a time, and a click elsewhere closes it.
document.addEventListener('click', function (ev) {
    document.querySelectorAll('.emx-menu[open]').forEach(function (m) { if (!m.contains(ev.target)) m.removeAttribute('open'); });
});
document.querySelectorAll('.rg-toggle').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var box = document.getElementById(btn.getAttribute('aria-controls'));
        box.hidden = !box.hidden;
        btn.setAttribute('aria-expanded', !box.hidden);
        btn.classList.toggle('is-open', !box.hidden);
    });
});
</script>
<?= countdown_script() ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
