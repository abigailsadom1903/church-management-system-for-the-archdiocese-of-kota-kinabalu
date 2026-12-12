<?php
// "Your account at a glance" on the Home page, shown only to signed-in parishioners (role "user").
// Four plain rows (next event, catechesis, applications, donations) and a list of the latest status updates.
// Everything is inside a function so the home page's variables are never overwritten. Needs $pdo.

function render_user_overview(PDO $pdo): void
{
    if (($_SESSION['role'] ?? '') !== 'user' || empty($_SESSION['user_id'])) return;
    $uid = (int)$_SESSION['user_id'];
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $all = function (string $sql, array $args = []) use ($pdo) {
        try { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetchAll(); } catch (Throwable $ex) { return []; }   // a table may not exist yet
    };

    require_once __DIR__ . '/../sacrament_helpers.php';
    require_once __DIR__ . '/../pastoral_helpers.php';
    require_once __DIR__ . '/../catechesis_helpers.php';
    require_once __DIR__ . '/../donation_helpers.php';
    require_once __DIR__ . '/../event_helpers.php';

    $today = date('Y-m-d');
    $fmtDate = fn(?string $d) => $d ? date('j M Y', strtotime($d)) : '';
    // Status -> pill colour: approved green, rejected red, cancelled grey, anything still moving amber.
    $pillOf = fn(string $s) => match ($s) {
        'approved', 'given' => 'ok',
        'rejected', 'declined' => 'urgent',
        'cancelled' => 'muted',
        default => 'pending',
    };

    // ---- Upcoming events I registered for (registration is for one-off events only) ----
    $events = array_values(array_filter(
        $all('SELECT e.event_id, e.title, e.event_date, e.start_time, e.end_time, e.is_all_day, e.repeat_weekly, e.location
                FROM event_registrations r JOIN events e ON e.event_id = r.event_id
               WHERE r.user_id = ? AND e.event_date >= ?
               ORDER BY e.event_date, e.start_time', [$uid, $today]),
        fn($e) => time() < event_window($e, $e['event_date'])[1]   // drop today's events that have already ended
    ));
    $next = $events[0] ?? null;

    // ---- Catechesis: my active (and completed) enrolments ----
    $enrols = $all("SELECT en.status, en.attendance, p.program_id, p.title, p.total_sessions, p.frequency, p.weekday, p.start_time, p.end_time
                      FROM catechesis_enrolments en JOIN catechesis_programs p ON p.program_id = en.program_id
                     WHERE en.user_id = ? AND en.status IN ('active', 'completed')
                     ORDER BY en.status = 'active' DESC, en.updated_at DESC", [$uid]);
    $cat = $enrols[0] ?? null;
    $catPct = $cat ? cat_progress((int)$cat['attendance'], (int)$cat['total_sessions'], $cat['status']) : 0;

    // ---- Applications: sacraments and pastoral requests that were sent ----
    $sac = $all("SELECT application_id id, sacrament, church_id, status, admin_note, COALESCE(reviewed_at, submitted_at, created_at) at
                   FROM sacrament_applications WHERE user_id = ? AND status <> 'draft'", [$uid]);
    $pas = $all("SELECT request_id id, service, church_id, status, admin_note, COALESCE(reviewed_at, submitted_at, created_at) at
                   FROM pastoral_requests WHERE user_id = ? AND status <> 'draft'", [$uid]);
    $appCounts = ['ok' => 0, 'pending' => 0, 'urgent' => 0];
    foreach (array_merge($sac, $pas) as $a) {
        $k = $pillOf($a['status']);
        if (isset($appCounts[$k])) $appCounts[$k]++;
    }

    // ---- Donations I made while signed in ----
    $dons = $all("SELECT record_id id, amount, purpose, status, reject_reason, created_at, COALESCE(reviewed_at, created_at) at
                    FROM financial_records WHERE record_type = 'donation' AND donor_user_id = ? ORDER BY created_at DESC", [$uid]);
    $donCounts = ['approved' => 0, 'pending' => 0, 'rejected' => 0];
    $donYear = 0.0;
    foreach ($dons as $d) {
        $donCounts[$d['status']] = ($donCounts[$d['status']] ?? 0) + 1;
        if ($d['status'] === 'approved' && substr($d['created_at'], 0, 4) === date('Y')) $donYear += (float)$d['amount'];
    }

    // ---- Latest updates across applications, requests and donations (newest first) ----
    $updates = [];
    foreach ($sac as $a) {
        $updates[] = ['at' => $a['at'], 'icon' => 'book', 'tone' => 'purple',
            'title' => (SACRAMENTS[$a['sacrament']][0] ?? ucfirst($a['sacrament'])) . ($a['sacrament'] === 'confession' ? ' booking' : ' application'),
            'ref' => sx_ref((int)$a['id']), 'status' => sx_status($a['status'])[0], 'pill' => $pillOf($a['status']),
            'note' => $a['admin_note'], 'href' => 'sacrament-status.php?id=' . (int)$a['id']];
    }
    foreach ($pas as $a) {
        $updates[] = ['at' => $a['at'], 'icon' => 'hand', 'tone' => 'blue',
            'title' => pc_title($pdo, $a['service'], (int)$a['church_id']),
            'ref' => pc_ref((int)$a['id']), 'status' => pc_status($a['status'])[0], 'pill' => $pillOf($a['status']),
            'note' => $a['admin_note'], 'href' => 'pastoral-status.php?id=' . (int)$a['id']];
    }
    foreach ($dons as $d) {
        $updates[] = ['at' => $d['at'], 'icon' => 'heart', 'tone' => 'green',
            'title' => 'Donation ' . rm($d['amount']) . ' · ' . $d['purpose'],
            'ref' => donation_ref((int)$d['id']), 'status' => donation_status($d['status'])[0], 'pill' => $pillOf($d['status']),
            'note' => $d['status'] === 'rejected' ? $d['reject_reason'] : null, 'href' => 'donations.php'];
    }
    usort($updates, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
    // "Action needed": the newest application, request or donation turned down in the last 30 days.
    $alert = null;
    foreach ($updates as $u) {
        if ($u['pill'] === 'urgent' && strtotime((string)$u['at']) >= strtotime('-30 days')) { $alert = $u; break; }
    }
    $updates = array_slice($updates, 0, 3);


    // One plain row per area. The whole row is the link; "side" is a short note on the right.
    $rows = [];
    if ($next) {
        [$start, $end] = event_window($next, $next['event_date']);
        $rows[] = ['href' => 'event.php?id=' . (int)$next['event_id'], 'icon' => 'calendar', 'label' => 'Upcoming event', 'main' => $next['title'],
            'meta' => date('D, j M', strtotime($next['event_date'])) . ', ' . event_time_text($next) . (count($events) > 1 ? ' (and ' . (count($events) - 1) . ' more)' : ''),
            'side' => countdown_short($start, $end)];
    } else {
        $rows[] = ['href' => 'events.php', 'icon' => 'calendar', 'label' => 'Upcoming event', 'main' => 'No events registered',
            'meta' => 'See the parish calendar'];
    }
    if ($cat) {
        $rows[] = ['href' => 'catechesis.php', 'icon' => 'cap', 'label' => 'Catechesis', 'main' => $cat['title'],
            'meta' => (int)$cat['attendance'] . ' of ' . (int)$cat['total_sessions'] . ' lessons attended' . ($cat['status'] === 'completed' ? ', completed' : ', next lesson ' . date('j M', strtotime(cat_next_lesson($cat)))),
            'pct' => $catPct];
    } else {
        $rows[] = ['href' => 'catechesis.php', 'icon' => 'cap', 'label' => 'Catechesis', 'main' => 'Not enrolled',
            'meta' => 'See the programmes on offer'];
    }
    $appParts = array_filter([$appCounts['ok'] ? $appCounts['ok'] . ' approved' : '', $appCounts['pending'] ? $appCounts['pending'] . ' in progress' : '', $appCounts['urgent'] ? $appCounts['urgent'] . ' not approved' : '']);
    $appTotal = count($sac) + count($pas);
    $rows[] = ['href' => 'sacraments.php', 'icon' => 'book', 'label' => 'Applications', 'main' => $appTotal ? $appTotal . ($appTotal === 1 ? ' application' : ' applications') : 'None sent',
        'meta' => $appParts ? ucfirst(implode(', ', $appParts)) : 'Sacraments and pastoral care'];
    $donParts = array_filter([$donCounts['pending'] ? $donCounts['pending'] . ' waiting for confirmation' : '', $donCounts['rejected'] ? $donCounts['rejected'] . ' not accepted' : '']);
    $rows[] = ['href' => 'donations.php', 'icon' => 'heart', 'label' => 'Donations in ' . date('Y'), 'main' => 'RM ' . number_format($donYear, $donYear == floor($donYear) ? 0 : 2),
        'meta' => $donParts ? ucfirst(implode(', ', $donParts)) : ($dons ? 'Thank you for your giving' : 'No donations yet')];

    // ---- My Managed Events: events I was made an organizer of (current and up to a week past) ----
    $managed = [];
    try {
        require_once __DIR__ . '/../event_access.php';
        $weekAgo = date('Y-m-d', strtotime('-7 days'));
        $managed = array_slice(array_values(array_filter(ev_managed_events($pdo, $uid), fn($m) => $m['event_date'] >= $weekAgo)), 0, 5);
        // Unread community-chat messages: events I organize, and events I registered for (from today on).
        $chatUnread = ev_chat_unread($pdo, array_merge(array_column($managed, 'event_id'), array_column($events, 'event_id')), 'user', $uid);
    } catch (Throwable $ex) {
        $managed = [];
        $chatUnread = [];
    }
    // ---- My Teaching Programs: catechesis programs I was assigned to (teacher / catechist / facilitator) ----
    try {
        require_once __DIR__ . '/../catechesis_access.php';
        $teaching = cat_teaching_programs($pdo, $uid);
    } catch (Throwable $ex) {
        $teaching = [];
    }
    // ---- A priest's own assignments (only when this account is linked to a priest) ----
    $priestMe = null;
    $priestWaiting = 0;
    $priestNext = null;
    try {
        require_once __DIR__ . '/../priest_helpers.php';
        if ($priestMe = pa_my_priest($pdo)) {
            $st = $pdo->prepare("SELECT status, service, starts_at, ends_at FROM priest_assignments WHERE priest_id = ? AND status IN ('proposed','accepted') AND ends_at > NOW() ORDER BY starts_at");
            $st->execute([(int)$priestMe['priest_id']]);
            foreach ($st->fetchAll() as $pa) {
                if ($pa['status'] === 'proposed') $priestWaiting++;
                elseif (!$priestNext) $priestNext = $pa;
            }
        }
    } catch (Throwable $ex) {
        $priestMe = null;
    }
    $regUnread = 0;
    $regUnreadEvent = null;
    foreach ($events as $ev) {
        $n = $chatUnread[(int)$ev['event_id']] ?? 0;
        if ($n) { $regUnread += $n; $regUnreadEvent ??= $ev; }
    }
    if ($regUnread) {
        array_splice($rows, 1, 0, [[
            'href' => 'event-chat.php?id=' . (int)$regUnreadEvent['event_id'], 'icon' => 'megaphone', 'label' => 'Event chat',
            'main' => $regUnread . ' unread ' . ($regUnread === 1 ? 'message' : 'messages'),
            'meta' => $regUnreadEvent['title'], 'side' => 'Open',
        ]]);
    }

    // status word colour for recent updates
    $toneOf = ['ok' => 'is-ok', 'pending' => 'is-wait', 'urgent' => 'is-no', 'muted' => 'is-muted'];
    ?>
    <aside class="uo" aria-labelledby="uo-title">
        <div class="uo-head">
            <h2 id="uo-title">Overview</h2>
            <a href="profile.php">My profile</a>
        </div>
        <div class="uo-box" tabindex="0" role="region" aria-label="Overview of my account (scrollable)">
        <?php if ($alert): ?>
            <a class="uo-alert" href="<?= $h($alert['href']) ?>">
                Your <?= $h($alert['title']) ?> was <?= $h(strtolower($alert['status'])) ?>.
                <?php if (!empty($alert['note'])): ?><span class="uo-meta">Reason given: <?= $h($alert['note']) ?></span><?php endif; ?>
            </a>
        <?php endif; ?>
        <?php if ($managed): ?>
            <h3 class="uo-sub" id="uo-managed">My managed events</h3>
            <ul class="uo-list uo-managed">
                <?php foreach ($managed as $m): $mid = (int)$m['event_id']; $past = $m['event_date'] < $today; ?>
                    <li>
                        <a href="event-participants.php?id=<?= $mid ?>">
                            <span class="uo-ico" aria-hidden="true"><?= dash_icon('users', 17) ?></span>
                            <span class="uo-text">
                                <span class="uo-label">Organizer<?= $past ? ' &middot; past' : '' ?></span>
                                <span class="uo-title"><?= $h($m['title']) ?></span>
                                <span class="uo-meta"><?= $h(date('D, j M', strtotime($m['event_date'])) . ', ' . event_time_text($m)) ?> &middot; <?= (int)$m['arrived'] ?>/<?= (int)$m['people'] ?> checked in</span>
                            </span>
                        </a>
                        <span class="uo-org-links">
                            <a href="event-participants.php?id=<?= $mid ?>">Participants</a>
                            <?php if (!$past): ?><a href="event-participants.php?id=<?= $mid ?>#scan">Check-in</a><?php endif; ?>
                            <?php $n = $chatUnread[$mid] ?? 0; ?>
                            <a href="event-chat.php?id=<?= $mid ?>">Chat<?php if ($n): ?> <span class="chat-unread" aria-label="<?= $n ?> unread"><?= $n > 99 ? '99+' : $n ?></span><?php endif; ?></a>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($teaching): ?>
            <h3 class="uo-sub" id="uo-teaching">My teaching programs</h3>
            <ul class="uo-list uo-managed">
                <?php foreach ($teaching as $t): $tp = (int)$t['program_id'];
                    $nextDate = $t['upcoming'][0]['session_date'] ?? $t['next_scheduled']; ?>
                    <li>
                        <a href="catechesis-teach.php?program=<?= $tp ?>">
                            <span class="uo-ico" aria-hidden="true"><?= dash_icon('cap', 17) ?></span>
                            <span class="uo-text">
                                <span class="uo-label"><?= $h(CAT_TEACHER_ROLES[$t['role_label']] ?? 'Teacher') ?> &middot; <?= $h($t['church_name']) ?></span>
                                <span class="uo-title"><?= $h($t['title']) ?></span>
                                <span class="uo-meta"><?= (int)$t['students'] ?> students &middot; next <?= $h(date('D j M', strtotime($nextDate))) ?><?= $t['rate'] !== null ? ' &middot; ' . (int)$t['rate'] . '% attendance' : '' ?></span>
                            </span>
                        </a>
                        <span class="uo-org-links">
                            <a href="catechesis-teach.php?program=<?= $tp ?>&amp;view=students">Students</a>
                            <a href="catechesis-teach.php?program=<?= $tp ?>&amp;view=sessions">Sessions</a>
                            <?php if ($t['can_manage_attendance']): ?><a href="catechesis-teach.php?program=<?= $tp ?>&amp;view=attend">Take attendance</a><?php endif; ?>
                            <a href="catechesis-lessons.php?program=<?= $tp ?>">Lessons</a>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($priestMe): ?>
            <h3 class="uo-sub" id="uo-priest">My priest assignments</h3>
            <ul class="uo-list">
                <li><a href="priest-portal.php">
                    <span class="uo-ico" aria-hidden="true"><?= dash_icon('church', 17) ?></span>
                    <span class="uo-text">
                        <span class="uo-label"><?= $h($priestMe['church_name']) ?></span>
                        <span class="uo-title"><?= $priestWaiting ? $priestWaiting . ' waiting for your reply' : 'No replies needed' ?></span>
                        <span class="uo-meta"><?= $priestNext ? 'Next: ' . $h(pa_service_label($priestNext['service']) . ', ' . pa_time_text(strtotime($priestNext['starts_at']), strtotime($priestNext['ends_at']))) : 'No confirmed assignments coming up' ?></span>
                    </span>
                    <?php if ($priestWaiting): ?><span class="uo-side"><span class="chat-unread"><?= $priestWaiting ?></span></span><?php endif; ?>
                </a></li>
            </ul>
        <?php endif; ?>
        <?php if ($managed || $teaching || $priestMe): ?>
            <h3 class="uo-sub">My account</h3>
        <?php endif; ?>
        <ul class="uo-list">
            <?php foreach ($rows as $r): ?>
                <li>
                    <a href="<?= $h($r['href']) ?>">
                        <span class="uo-ico" aria-hidden="true"><?= dash_icon($r['icon'], 17) ?></span>
                        <span class="uo-text">
                            <span class="uo-label"><?= $h($r['label']) ?></span>
                            <span class="uo-title"><?= $h($r['main']) ?></span>
                            <?php if (isset($r['pct'])): ?><span class="uo-bar" role="progressbar" aria-valuenow="<?= $r['pct'] ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Catechesis progress"><span style="width: <?= $r['pct'] ?>%"></span></span><?php endif; ?>
                            <span class="uo-meta"><?= $h($r['meta']) ?></span>
                        </span>
                        <?php if (!empty($r['side'])): ?><span class="uo-side"><?= $h($r['side']) ?></span><?php endif; ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($updates): ?>
            <h3 class="uo-sub">Recent updates</h3>
            <ul class="uo-list is-updates">
                <?php foreach ($updates as $u): ?>
                    <li>
                        <a href="<?= $h($u['href']) ?>">
                            <span class="uo-text">
                                <span class="uo-title"><?= $h($u['title']) ?></span>
                                <span class="uo-meta"><?= $h($u['ref']) ?>, <?= $h($fmtDate($u['at'])) ?></span>
                            </span>
                            <span class="uo-status <?= $toneOf[$u['pill']] ?? 'is-muted' ?>"><?= $h($u['status']) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        </div>
    </aside>
    <?php
}
