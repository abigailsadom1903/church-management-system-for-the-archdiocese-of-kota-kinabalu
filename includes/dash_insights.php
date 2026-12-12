<?php
// The Church Admin dashboard's "Today's briefing" and "Needs attention" list (churchadmin/dashboard.php).
//   dash_facts()      what is going on, worked out from the database: plain sentences, the to-do list, and fact lines for the AI
//   dash_briefing()   the briefing: written by the AI from the fact lines, else the plain sentences; saved per church per day
//   dash_briefing_card() / dash_attention()   the two cards
// Privacy: the AI only ever sees counts, amounts, dates and event titles. Never a person's name, contact details or anything
// they wrote. admin-ai.php (action=dashboard) asks for a fresh briefing in the background.

require_once __DIR__ . '/gemini.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/review_queue.php';

/** "RM 1,240" or "RM 1,240.50". */
function dbx_rm(float $v): string
{
    return 'RM ' . number_format($v, fmod($v, 1.0) ? 2 : 0);
}

/** "today", "tomorrow", "in 9 days". */
function dbx_in_days(int $days): string
{
    return $days === 0 ? 'today' : ($days === 1 ? 'tomorrow' : 'in ' . $days . ' days');
}

/**
 * Everything the briefing and to-do list need, for one church. $d is an_data() for the last 12 months.
 * Returns ['lines' => fact lines for the AI, 'plain' => [[kind, text]], 'headline' => plain headline,
 *          'todo' => [[tone, icon, title, text, href, cta]], 'waiting' => total waiting for review].
 */
function dash_facts(PDO $pdo, int $churchId, array $d, string $base = '../'): array
{
    $cid = (int)$churchId;
    $all = $cid === 0;   // 0 = every church (the Super Admin's archdiocese view); $d is then an_data() for every church
    $in = fn(string $col = 'church_id') => $all ? '1=1' : "$col = $cid";
    $scope = $all ? null : $cid;
    $lines = $plain = $todo = [];
    $today = new DateTimeImmutable('today');

    // ---- Waiting for review, and how long the oldest has waited
    // Counted like the review tiles (includes/review_queue.php): new ones only; confession bookings are not applications.
    $wait = fn(string $table, string $extra = '') => an_one($pdo,
        "SELECT COUNT(*) AS n, COALESCE(MAX(DATEDIFF(CURDATE(), COALESCE(submitted_at, created_at))), 0) AS oldest,
                COALESCE(SUM(COALESCE(submitted_at, created_at) < CURDATE() - INTERVAL 7 DAY), 0) AS old
           FROM $table WHERE {$in()} AND status = 'submitted' $extra");
    $sac = $wait('sacrament_applications', "AND sacrament <> 'confession'");
    $pas = $wait('pastoral_requests');
    $don = an_one($pdo, "SELECT COUNT(*) AS n, COALESCE(MAX(DATEDIFF(CURDATE(), created_at)), 0) AS oldest FROM financial_records WHERE record_type = 'donation' AND {$in()} AND status = 'pending'");
    $n = ['sac' => (int)($sac['n'] ?? 0), 'pas' => (int)($pas['n'] ?? 0), 'don' => (int)($don['n'] ?? 0)];
    $waiting = array_sum($n);
    $oldest = max((int)($sac['oldest'] ?? 0), (int)($pas['oldest'] ?? 0), (int)($don['oldest'] ?? 0));
    $lines[] = "Waiting for review: {$n['sac']} sacrament applications (oldest " . (int)($sac['oldest'] ?? 0) . " days), {$n['pas']} pastoral care requests (oldest "
             . (int)($pas['oldest'] ?? 0) . " days), {$n['don']} online donations to confirm (oldest " . (int)($don['oldest'] ?? 0) . ' days).';
    if ($waiting) {
        $parts = array_filter([
            $n['sac'] ? $n['sac'] . ' sacrament application' . ($n['sac'] === 1 ? '' : 's') : '',
            $n['pas'] ? $n['pas'] . ' pastoral request' . ($n['pas'] === 1 ? '' : 's') : '',
            $n['don'] ? $n['don'] . ' donation' . ($n['don'] === 1 ? '' : 's') : '',
        ]);
        $plain[] = ['action', ($waiting === 1 ? '1 item is' : $waiting . ' items are') . ' waiting for your review: ' . implode(', ', $parts) . '.'
                   . ($oldest >= 3 ? ' The oldest has waited ' . $oldest . ' days.' : '')];
    }
    if ((int)($sac['old'] ?? 0)) $todo[] = ['warn', 'droplet', (int)$sac['old'] . ' sacrament application' . ((int)$sac['old'] === 1 ? ' has' : 's have') . ' waited over a week', 'The oldest was sent ' . (int)$sac['oldest'] . ' days ago.', $base . review_link($pdo, 'sacraments', $scope), 'Review'];
    if ((int)($pas['old'] ?? 0)) $todo[] = ['warn', 'hand', (int)$pas['old'] . ' pastoral request' . ((int)$pas['old'] === 1 ? ' has' : 's have') . ' waited over a week', 'Sick calls and funerals cannot wait long.', $base . review_link($pdo, 'pastoral', $scope), 'Review'];

    // ---- Sundays of the last 8 weeks with no weekly collection recorded (as collection-manage.php counts them); one church only
    if (!$all) {
    $lastSunday = $today->format('w') === '0' ? $today : $today->modify('last sunday');
    $have = array_column(an_rows($pdo, "SELECT week_date FROM financial_records WHERE record_type = 'collection' AND church_id = $cid AND week_date >= '" . $lastSunday->modify('-55 days')->format('Y-m-d') . "'"), 'week_date');
    $missing = [];
    for ($i = 0; $i < 8; $i++) {
        $sun = $lastSunday->modify('-' . (7 * $i) . ' days');
        $mon = $sun->modify('-6 days')->format('Y-m-d');
        $s = $sun->format('Y-m-d');
        if (!array_filter($have, fn($x) => $x >= $mon && $x <= $s)) $missing[] = $sun;
    }
    $lines[] = 'Sundays in the last 8 weeks with no weekly collection recorded: ' . ($missing ? count($missing) . ' (' . implode(', ', array_map(fn($x) => $x->format('j M'), $missing)) . ')' : 'none') . '.';
    if ($missing) {
        $dates = implode(', ', array_map(fn($x) => $x->format('j M'), array_slice($missing, 0, 3))) . (count($missing) > 3 ? ' and ' . (count($missing) - 3) . ' more' : '');
        $plain[] = ['action', 'No weekly collection recorded for ' . (count($missing) === 1 ? 'Sunday ' : count($missing) . ' Sundays: ') . $dates . '.'];
        $todo[] = ['warn', 'bank', (count($missing) === 1 ? '1 Sunday has' : count($missing) . ' Sundays have') . ' no collection recorded', $dates, $base . 'collection-manage.php?week=' . $missing[0]->format('Y-m-d'), 'Add'];
    }
    }

    // ---- The archdiocese: churches without an admin, and where the activity is (church names are not personal data)
    if ($all && !empty($d['churches'])) {
        $ch = $d['churches'];
        $noAdmin = array_values(array_filter($ch, fn($c) => !$c['admin_name']));
        $empty = array_filter($ch, fn($c) => !(int)$c['members']);
        $top = fn(string $k) => ($r = array_reduce($ch, fn($best, $c) => (float)$c[$k] > (float)($best[$k] ?? 0) ? $c : $best)) ? $r : null;
        $lines[] = 'Churches: ' . count($ch) . ' in total; ' . count($noAdmin) . ' without a church admin' . ($noAdmin ? ' (' . implode(', ', array_slice(array_column($noAdmin, 'church_name'), 0, 5)) . (count($noAdmin) > 5 ? ', ...' : '') . ')' : '')
                 . '; ' . count($empty) . ' with no registered parishioners yet.';
        foreach (['new_members' => 'most new parishioners', 'giving' => 'most giving', 'attendees' => 'most event sign-ups'] as $k => $what) {
            if ($t = $top($k)) $lines[] = 'Church with the ' . $what . ' in the last 12 months: ' . $t['church_name'] . ' (' . ($k === 'giving' ? dbx_rm((float)$t[$k]) : (int)$t[$k]) . ').';
        }
        if ($noAdmin) {
            $plain[] = ['action', count($noAdmin) . ' of ' . count($ch) . ' churches have no church admin yet, so nobody can answer their parishioners.'];
            $todo[] = ['warn', 'shield', count($noAdmin) . (count($noAdmin) === 1 ? ' church has' : ' churches have') . ' no church admin',
                implode(', ', array_slice(array_column($noAdmin, 'church_name'), 0, 3)) . (count($noAdmin) > 3 ? ' and ' . (count($noAdmin) - 3) . ' more' : ''),
                'admins.php?church=' . (int)$noAdmin[0]['church_info_id'] . '#add', 'Add admin'];
        }
    }

    // ---- One-off events in the next 14 days
    $events = an_rows($pdo,
        "SELECT e.event_id, e.title, e.event_date, e.registration_required, e.capacity,
                (SELECT COALESCE(SUM(r.people), 0) FROM event_registrations r WHERE r.event_id = e.event_id) AS people,
                (SELECT church_name FROM church_info WHERE church_info_id = e.church_id) AS church_name
           FROM events e
          WHERE {$in('e.church_id')} AND e.repeat_weekly = 0 AND e.category <> 'mass'
            AND e.event_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 14 DAY
       ORDER BY e.event_date, e.start_time LIMIT 5");
    $evLines = [];
    foreach ($events as $i => $e) {
        $date = new DateTimeImmutable($e['event_date']);
        $days = (int)$today->diff($date)->days;
        $reg = (int)$e['registration_required'];
        $people = (int)$e['people'];
        $cap = (int)$e['capacity'];
        if ($all) $e['title'] .= ' (' . $e['church_name'] . ')';
        $fill = $reg ? ($cap ? "$people of $cap places taken" : "$people registered, no limit") : 'no registration';
        $evLines[] = $e['title'] . ' on ' . $date->format('D j M') . ' (' . dbx_in_days($days) . '): ' . $fill;
        if ($i === 0) {
            $plain[] = ['event', $e['title'] . ' is ' . dbx_in_days($days) . ' (' . $date->format('D j M') . ')' . ($reg ? ': ' . $fill : '') . '.'];
        }
        $full = $reg && $cap && $people >= $cap * 0.8;
        if ($days <= 7 || $full) {
            $todo[] = [$full ? 'warn' : 'info', 'calendar', $e['title'] . ' ' . dbx_in_days($days),
                $date->format('l j M') . ($reg ? ' · ' . $fill . ($full && $people < $cap ? ', almost full' : ($full ? ', full' : '')) : ''),
                $base . ($reg ? 'event-participants.php?id=' : 'event.php?id=') . (int)$e['event_id'], $reg ? 'Registrants' : 'Open'];
        }
    }
    $lines[] = 'One-off events in the next 14 days: ' . ($evLines ? implode('; ', $evLines) : 'none') . '.';

    // ---- This month so far vs last month (from the 12-month series)
    $dayOf = (int)$today->format('j') . ' of ' . (int)$today->format('t');
    $pair = fn(array $pts) => [(float)(end($pts)['value'] ?? 0), (float)(prev($pts)['value'] ?? 0)];
    [$gNow, $gLast] = $pair(array_map(fn($a, $b) => ['value' => (float)$a['value'] + (float)$b['value']], $d['donations_monthly'], $d['collections_monthly']));
    [$mNow, $mLast] = $pair($d['members_monthly']);
    $giving = array_map(fn($a, $b) => (float)$a['value'] + (float)$b['value'], $d['donations_monthly'], $d['collections_monthly']);
    $bestAt = $giving ? array_search(max($giving), $giving) : false;
    $lines[] = "Today is day $dayOf of the month, so this month's figures are not complete.";
    $lines[] = 'Giving (approved online donations + weekly collections): this month so far ' . dbx_rm($gNow) . ', last month ' . dbx_rm($gLast)
             . ', last 12 months ' . dbx_rm(array_sum($giving)) . ($bestAt !== false && max($giving) > 0 ? ', best month ' . $d['donations_monthly'][$bestAt]['full'] . ' (' . dbx_rm(max($giving)) . ')' : '') . '.';
    $lines[] = 'New parishioners: this month so far ' . (int)$mNow . ', last month ' . (int)$mLast . ', total registered ' . (int)($d['members']['total'] ?? 0) . '.';
    $lines[] = 'Sacrament applications in the last 12 months: ' . (int)($d['sacraments']['cur'] ?? 0) . ' (previous 12 months ' . (int)($d['sacraments']['prev'] ?? 0) . ')'
             . ($d['sacrament_types'] ? '; most asked for: ' . implode(', ', array_map(fn($r) => $r['label'] . ' ' . (int)$r['value'], array_slice($d['sacrament_types'], 0, 3))) : '') . '.';
    $lines[] = 'Pastoral care requests in the last 12 months: ' . (int)($d['pastoral']['cur'] ?? 0) . ' (previous 12 months ' . (int)($d['pastoral']['prev'] ?? 0) . ').';
    $lines[] = 'Catechesis: ' . (int)($d['catechesis']['active'] ?? 0) . ' active students' . ($d['attendance_rate'] !== null ? ', attendance ' . $d['attendance_rate'] . '% in the last 12 months' : ', no attendance marked yet') . '.';

    if ($gNow > 0 || $gLast > 0) {
        $plain[] = ['trend', 'Giving so far this month is ' . dbx_rm($gNow) . ' (last month: ' . dbx_rm($gLast) . ').'];
    }
    if ($mNow > 0 || $mLast > 0) {
        $plain[] = ['trend', (int)$mNow . ' new parishioner' . ((int)$mNow === 1 ? '' : 's') . ' this month (last month: ' . (int)$mLast . ').'];
    }
    if (!$waiting) array_unshift($plain, ['good', 'Nothing is waiting for review. You are all caught up.']);

    $actions = count(array_filter($todo, fn($t) => $t[0] === 'warn'));
    $headline = $waiting || $actions
        ? ($waiting + $actions) . ' thing' . ($waiting + $actions === 1 ? ' needs' : 's need') . ' your attention today.'
        : 'All caught up. Here is how the ' . ($all ? 'archdiocese' : 'parish') . ' is doing.';

    return ['lines' => $lines, 'plain' => array_slice($plain, 0, 4), 'headline' => $headline, 'todo' => $todo, 'waiting' => $waiting];
}

/**
 * The briefing: ['headline', 'points' => [[kind, text]], 'ai' => bool, 'at' => 'H:i'].
 * $mode: 'cached' (only a saved AI briefing, or null), 'ask' (saved, else ask the AI), 'fresh' (always ask).
 * When the AI cannot answer, the plain sentences are returned with 'ai' => false.
 */
function dash_briefing(int $churchId, string $churchName, array $facts, string $mode = 'ask'): ?array
{
    $dir = dirname(__DIR__) . '/logs/admin-ai';
    $file = $dir . '/dash-' . md5(json_encode([$churchId, date('Y-m-d'), $facts['lines']])) . '.json';
    if ($mode !== 'fresh' && is_file($file) && is_array($saved = json_decode((string)@file_get_contents($file), true))) return $saved;
    if ($mode === 'cached') return null;

    $out = null;
    if (gemini_ready()) {
        $system = 'You write the short daily briefing at the top of a Catholic parish office dashboard (Archdiocese of Kota Kinabalu, Sabah, Malaysia) '
                . 'for the church admin (or, when the church is "All churches", for the super admin of the whole archdiocese, who looks after every parish). You get fact lines with counts, amounts in Malaysian ringgit (RM), dates and event titles. '
                . 'Write: "headline", one sentence (max 16 words) that sums up today; and "points", 3 or 4 short sentences (max 24 words each), '
                . 'most useful first: what to act on (things waiting long, missing collections, events soon or nearly full), then a notable change '
                . 'or trend, then something encouraging if true. Each point has "kind": "action" (something to do), "trend" (a change in numbers), '
                . '"event" (an upcoming event) or "good" (good news). Use ONLY the facts given and keep their numbers exact: never invent names, '
                . 'figures or reasons. The current month is not finished: never say a figure fell, dropped, stalled or went down because this month is lower than last month; only compare whole months. '
                . 'Today is ' . date('l j F Y') . '. Plain, warm, practical English; no greeting, no markdown, no emoji. '
                . 'Reply as JSON: {"headline": "...", "points": [{"kind": "action", "text": "..."}]}';
        $res = gemini_generate($system, [['role' => 'user', 'parts' => [['text' => "Church: $churchName\n- " . implode("\n- ", $facts['lines'])]]]], [
            'temperature' => 0.35, 'maxOutputTokens' => 600, 'responseMimeType' => 'application/json',
            'responseSchema' => ['type' => 'OBJECT', 'properties' => [
                'headline' => ['type' => 'STRING'],
                'points' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                    'kind' => ['type' => 'STRING', 'enum' => ['action', 'trend', 'event', 'good']],
                    'text' => ['type' => 'STRING'],
                ], 'required' => ['kind', 'text']]],
            ], 'required' => ['headline', 'points']],
        ], 20, 2);
        $j = json_decode(preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim((string)($res['text'] ?? ''))), true);
        if (is_array($j) && !empty($j['headline']) && !empty($j['points'])) {
            $clean = fn($s) => trim(preg_replace('/[*_#`]+/', '', strip_tags((string)$s)));
            $points = [];
            foreach ((array)$j['points'] as $p) {
                $text = $clean(is_array($p) ? ($p['text'] ?? '') : $p);
                $kind = is_array($p) && in_array($p['kind'] ?? '', ['action', 'trend', 'event', 'good'], true) ? $p['kind'] : 'trend';
                if ($text !== '') $points[] = [$kind, mb_substr($text, 0, 220)];
            }
            if ($points) $out = ['headline' => mb_substr($clean($j['headline']), 0, 160), 'points' => array_slice($points, 0, 4), 'ai' => true, 'at' => date('H:i')];
        }
    }
    if (!$out) return ['headline' => $facts['headline'], 'points' => $facts['plain'], 'ai' => false, 'at' => date('H:i')];

    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    @file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    foreach (glob("$dir/dash-*.json") ?: [] as $old) if (filemtime($old) < time() - 2 * 86400) @unlink($old);
    return $out;
}

/** Small icon for a briefing point. */
function dbx_kind_icon(string $kind): string
{
    $p = [
        'action' => '<path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
        'trend'  => '<path d="m22 7-8.5 8.5-5-5L2 17"/><path d="M16 7h6v6"/>',
        'event'  => '<rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/>',
        'good'   => '<path d="M20 6 9 17l-5-5"/>',
    ][$kind] ?? '<circle cx="12" cy="12" r="4"/>';
    return '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

/** The briefing card. $b from dash_briefing(); $pending = the page asks the AI in the background (no saved AI briefing yet). */
function dash_briefing_card(array $b, int $churchId, bool $pending): void
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $spark = '<path d="M12 2l1.9 5.6L19.5 9.5l-5.6 1.9L12 17l-1.9-5.6L4.5 9.5l5.6-1.9z"/>';
    ?>
    <section class="cx-ai is-ai dbx-ai" id="dbx-ai" data-church="<?= (int)$churchId ?>" data-csrf="<?= $h($_SESSION['csrf']) ?>" data-pending="<?= $pending ? '1' : '0' ?>" aria-labelledby="dbx-ai-title">
        <span class="cx-ai-ico" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><?= $spark ?><path class="ai-twinkle" d="M19 14l.9 2.6 2.6.9-2.6.9L19 21l-.9-2.6-2.6-.9 2.6-.9z" opacity=".7"/><path class="ai-twinkle is-late" d="M5 2.5l.6 1.7 1.7.6-1.7.6L5 7.1l-.6-1.7-1.7-.6 1.7-.6z" opacity=".8"/></svg></span>
        <div class="cx-ai-body">
            <p class="cx-ai-label" id="dbx-ai-title">Today&rsquo;s briefing
                <span class="cx-ai-badge" id="dbx-ai-badge"><svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><?= $spark ?></svg> <span><?= $b['ai'] ? 'AI summary' : 'Quick summary' ?></span></span>
            </p>
            <div id="dbx-ai-out" aria-live="polite">
                <?php if ($pending): ?><p class="cx-ai-thinking dbx-thinking">AI is reading today&rsquo;s numbers<span class="ai-dots"><i></i><i></i><i></i></span></p><?php endif; ?>
                <p class="dbx-head"><?= $h($b['headline']) ?></p>
                <ul class="dbx-points">
                    <?php foreach ($b['points'] as [$kind, $text]): ?>
                        <li class="is-<?= $h($kind) ?>"><span class="dbx-k"><?= dbx_kind_icon($kind) ?></span><span><?= $h($text) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="dbx-foot">
                <small class="dbx-note" id="dbx-ai-note"><?= $b['ai'] ? 'Written by AI at ' . $h(date('g:i A', strtotime($b['at']))) . ' from totals only. No names or contact details are shared. Check the figures below before acting.' : 'Worked out from your figures. No names or contact details are shared with the AI.' ?></small>
                <button type="button" class="dbx-refresh no-print" id="dbx-ai-go" title="Ask the AI to write today&rsquo;s briefing again"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/></svg> Refresh</button>
            </div>
        </div>
    </section>
    <script>
    (function () {
        var box = document.getElementById('dbx-ai'), out = document.getElementById('dbx-ai-out'), go = document.getElementById('dbx-ai-go');
        var note = document.getElementById('dbx-ai-note'), badge = document.querySelector('#dbx-ai-badge span');
        var icons = {};
        out.querySelectorAll('.dbx-points li').forEach(function (li) { icons[li.className.replace('is-', '')] = li.querySelector('.dbx-k').innerHTML; });
        var fallbackIcons = <?= json_encode(['action' => dbx_kind_icon('action'), 'trend' => dbx_kind_icon('trend'), 'event' => dbx_kind_icon('event'), 'good' => dbx_kind_icon('good')]) ?>;
        var still = matchMedia('(prefers-reduced-motion: reduce)').matches;
        function words(el, text) {
            if (still) { el.textContent = text; return; }
            text.split(/(\s+)/).forEach(function (w, i) {
                if (/^\s+$/.test(w)) { el.appendChild(document.createTextNode(w)); return; }
                var s = document.createElement('span'); s.className = 'cx-ai-w'; s.style.animationDelay = (i * 0.025) + 's'; s.textContent = w; el.appendChild(s);
            });
        }
        function draw(d) {
            out.innerHTML = '';
            var h = document.createElement('p'); h.className = 'dbx-head'; out.appendChild(h); words(h, d.headline);
            var ul = document.createElement('ul'); ul.className = 'dbx-points'; out.appendChild(ul);
            d.points.forEach(function (p) {
                var li = document.createElement('li'); li.className = 'is-' + p[0];
                var k = document.createElement('span'); k.className = 'dbx-k'; k.innerHTML = fallbackIcons[p[0]] || icons[p[0]] || ''; li.appendChild(k);
                var t = document.createElement('span'); li.appendChild(t); words(t, p[1]); ul.appendChild(li);
            });
            badge.textContent = d.ai ? 'AI summary' : 'Quick summary';
            var at = (d.at || '').split(':'), hr = +at[0];
            note.textContent = d.ai ? 'Written by AI at ' + ((hr % 12) || 12) + ':' + at[1] + ' ' + (hr < 12 ? 'AM' : 'PM') + ' from totals only. No names or contact details are shared. Check the figures below before acting.'
                                    : 'The AI is not available right now, so this summary was worked out from your figures.';
        }
        function ask(fresh) {
            go.disabled = true; go.classList.add('is-busy');
            if (fresh) {
                var t = document.createElement('p'); t.className = 'cx-ai-thinking dbx-thinking';
                t.innerHTML = 'AI is reading today&rsquo;s numbers<span class="ai-dots"><i></i><i></i><i></i></span>';
                out.insertBefore(t, out.firstChild);
            }
            var body = new FormData();
            body.append('action', 'dashboard'); body.append('church', box.dataset.church); body.append('csrf', box.dataset.csrf);
            if (fresh) body.append('fresh', '1');
            fetch('../admin-ai.php', { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (d && d.headline && d.points) draw(d);
                    else { var th = out.querySelector('.dbx-thinking'); if (th) th.remove(); if (d && d.error) note.textContent = d.error; }
                })
                .catch(function () { var th = out.querySelector('.dbx-thinking'); if (th) th.remove(); note.textContent = 'Could not reach the AI. The summary above is worked out from your figures.'; })
                .then(function () { go.disabled = false; go.classList.remove('is-busy'); });
        }
        go.addEventListener('click', function () { ask(true); });
        if (box.dataset.pending === '1') ask(false);
    })();
    </script>
    <?php
}

/** "Needs attention": the three review tiles, then the to-do list from dash_facts(). */
function dash_attention(PDO $pdo, int $churchId, array $todo, int $sacraments, int $pastoral, int $donations, string $base = '../'): void
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    ?>
    <h2 class="dash-section-title">Needs attention</h2>
    <section class="dbx-attn" aria-label="Needs attention">
        <div class="dash-attn dbx-tiles">
            <?php foreach ([
                ['Sacrament applications', $sacraments, 'sacraments', 'book'],
                ['Pastoral requests', $pastoral, 'pastoral', 'hand'],
                ['Donations to review', $donations, 'donations', 'heart'],
            ] as [$label, $n, $queue, $icon]):
                $href = $base . ($n ? review_link($pdo, $queue, $churchId ?: null) : REVIEW_QUEUES[$queue]['page']);
            ?>
                <a class="attn-card<?= $n ? ' has-items' : '' ?>" href="<?= $h($href) ?>">
                    <span class="attn-ico" aria-hidden="true"><?= dash_icon($icon, 21) ?></span>
                    <span class="attn-text">
                        <b><?= (int)$n ?></b>
                        <span><?= $h($label) ?></span>
                        <small><?= $n ? '<u>Review now &rarr;</u>' : 'All clear' ?></small>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
        <?php if ($todo): ?>
            <ul class="dbx-todo">
                <?php foreach ($todo as [$tone, $icon, $title, $text, $href, $cta]): ?>
                    <li class="is-<?= $h($tone) ?>">
                        <span class="dbx-todo-ico" aria-hidden="true"><?= dash_icon($icon, 17) ?></span>
                        <span class="dbx-todo-t"><b><?= $h($title) ?></b><small><?= $h($text) ?></small></span>
                        <a href="<?= $h($href) ?>"><?= $h($cta) ?> <span aria-hidden="true">&rarr;</span></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="dbx-todo-none"><?= dash_icon('trend-up', 15) ?> No missing collections, overdue requests or events in the next week.</p>
        <?php endif; ?>
    </section>
    <?php
}
