<?php
// Teaching workspace for ONE catechesis program: Students, Class Sessions, Take Attendance, Attendance History, Progress.
// Used by the program's assigned teachers (public users, with the permissions the Church Admin gave them) and by the
// parish's Church Admin. The Super Admin may look but not change anything. Every action re-checks access from the
// database (includes/catechesis_access.php), so a revoked or changed assignment applies on the very next request.
//
// What a teacher sees about students is kept small on purpose: the name, an "under 18" flag, attendance and progress,
// and for minors the guardian's name and phone. Never IC numbers, addresses, birth dates or uploaded documents.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Class Sessions');
require __DIR__ . '/includes/event_helpers.php';        // ev_icon(), person_initials(), avatar_class(), ev_site_root()
require __DIR__ . '/includes/catechesis_access.php';
require __DIR__ . '/includes/user_mail.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$programId = (int)($_GET['program'] ?? $_POST['program'] ?? 0);
$program = cat_find_program($pdo, $programId);
$acc = $program ? cat_access($pdo, $program) : null;
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$action = $isPost ? (string)($_POST['action'] ?? '') : '';

if (!$program || !cat_can($acc, 'roster.view')) {
    if ($action === 'scan') { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'msg' => 'You no longer have access to this class.']); exit; }
    $_SESSION['catechesis_flash'] = 'You do not have access to that program.';
    header('Location: ' . (in_array($_SESSION['role'] ?? '', ['church_admin', 'super_admin'], true) ? 'catechesis-manage.php' : 'catechesis.php'));
    exit;
}
$canSessions = cat_can($acc, 'sessions.manage');
$canAttend = cat_can($acc, 'attendance.manage');
$canProgress = cat_can($acc, 'progress.update');
$isAdmin = in_array($acc['kind'], ['church_admin', 'super_admin'], true);
$mode = $program['attendance_mode'] ?? 'student_qr';
$couple = $mode === 'couple';
$today = date('Y-m-d');
$total = (int)$program['total_sessions'];
$views = ['students' => 'My Students', 'sessions' => 'Class Sessions', 'attend' => 'Take Attendance', 'history' => 'Attendance History', 'progress' => 'Student Progress'];
$view = isset($views[$_GET['view'] ?? '']) ? $_GET['view'] : (isset($views[$_POST['view'] ?? '']) ? $_POST['view'] : 'students');
$self = 'catechesis-teach.php?program=' . $programId;
// Teachers get a short workspace: today's class first, then one list of students (with their progress), history and
// lessons. The admin keeps the full set (cat_admin_tabs).
$isTeacherView = ($acc['kind'] ?? '') === 'teacher';
if ($isTeacherView) {
    if (!isset($_GET['view']) && !isset($_POST['view'])) $view = 'attend';
    if ($view === 'progress') $view = 'students';
}
// Admins have one Students page for a program (the overview); the teachers' "My Students" list is for teachers.
if (!$isPost && $view === 'students' && in_array($acc['kind'], ['church_admin', 'super_admin'], true)) {
    header('Location: catechesis-manage.php?program=' . $programId);
    exit;
}

/** Active and completed enrolments of this program (the class), with the account name. */
function class_list(PDO $pdo, int $programId): array
{
    $st = $pdo->prepare("SELECT en.*, u.user_name, u.user_email FROM catechesis_enrolments en JOIN user u ON u.user_id = en.user_id
                          WHERE en.program_id = ? AND en.status IN ('active','completed') ORDER BY en.status = 'completed', u.user_name");
    $st->execute([$programId]);
    return array_map(fn($r) => $r + ['partner_name' => cat_partner_name($r)], $st->fetchAll());
}
/** One enrolment of THIS program only (IDOR guard), or null. */
function class_member(PDO $pdo, int $programId, int $enrolmentId, array $statuses = ['active', 'completed']): ?array
{
    $st = $pdo->prepare('SELECT en.*, u.user_name, u.user_email FROM catechesis_enrolments en JOIN user u ON u.user_id = en.user_id
                          WHERE en.enrolment_id = ? AND en.program_id = ? AND en.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')');
    $st->execute(array_merge([$enrolmentId, $programId], $statuses));
    $r = $st->fetch();
    return $r ? $r + ['partner_name' => cat_partner_name($r)] : null;
}

// ---- Changes ------------------------------------------------------------------------------------------
if ($isPost) {
    $isJson = $action === 'scan';
    $done = function (string $msg, string $toView, string $extra = '') use ($self, $isJson) {
        if ($isJson) { header('Content-Type: application/json'); echo json_encode(['ok' => true, 'msg' => $msg]); exit; }
        $_SESSION['teach_flash'] = $msg;
        header('Location: ' . $self . '&view=' . $toView . $extra);
        exit;
    };
    $fail = function (string $msg, string $toView = '', string $extra = '') use ($self, $isJson, $view) {
        if ($isJson) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'msg' => $msg]); exit; }
        $_SESSION['teach_error'] = $msg;
        header('Location: ' . $self . '&view=' . ($toView ?: $view) . $extra);
        exit;
    };
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) $fail('Your session expired. Please try again.');
    $sid = (int)($_POST['session_id'] ?? 0);
    $time = fn(string $k) => preg_match('/^\d{2}:\d{2}$/', (string)($_POST[$k] ?? '')) ? $_POST[$k] . ':00' : null;

    switch ($action) {
        case 'session_add':
            // Class dates come from the program's schedule. "Another date" opens attendance for a past or today's date.
            if (!$canSessions && !$canAttend) $fail('You do not have permission to take attendance.', 'sessions');
            $date = (string)($_POST['session_date'] ?? '');
            $dt = DateTime::createFromFormat('Y-m-d', $date);
            if (!$dt || $dt->format('Y-m-d') !== $date || $date < '2000-01-01') $fail('Choose a valid date.', 'sessions');
            if ($date > $today) $fail('Attendance is taken on or after the day of the class. Upcoming class dates follow the program schedule (' . cat_schedule_text($program) . ').', 'sessions');
            header('Location: ' . $self . '&view=attend&session=' . cat_session_id($date));
            exit;

        case 'checkin_open':
        case 'checkin_close':
            if (!$canAttend) $fail('You do not have permission to take attendance.', 'attend');
            $s = cat_session_find($pdo, $programId, $sid) ?: $fail('That class date does not exist.', 'attend');
            if ($action === 'checkin_close') {
                $pdo->prepare('UPDATE catechesis_programs SET checkin_token = NULL, checkin_expires = NULL WHERE program_id = ?')->execute([$programId]);
                $done('Check-in closed.', 'attend', '&session=' . $sid);
            }
            if ($mode !== 'session_qr') $fail('Session check-in is only used by programs set to "Session QR check-in".', 'attend', '&session=' . $sid);
            if ($s['session_date'] !== $today) $fail('Check-in can only be opened on the day of the class.', 'attend', '&session=' . $sid);
            $minutes = in_array((int)($_POST['minutes'] ?? 0), CAT_CHECKIN_MINUTES, true) ? (int)$_POST['minutes'] : 60;
            $pdo->prepare('UPDATE catechesis_programs SET checkin_token = ?, checkin_expires = ? WHERE program_id = ?')
                ->execute([bin2hex(random_bytes(16)), date('Y-m-d H:i:s', min(time() + $minutes * 60, strtotime('tomorrow') - 1)), $programId]);
            $done('Check-in is open for ' . $minutes . ' minutes.', 'attend', '&session=' . $sid);

        case 'attendance_save':
        case 'scan':
            if (!$canAttend) $fail('You do not have permission to take attendance.', 'attend');
            $s = cat_session_find($pdo, $programId, $sid);
            if (!$s || $s['status'] !== 'scheduled' || $s['session_date'] > $today) $fail('Choose a scheduled session that has started (today or earlier).', 'attend');
            $date = $s['session_date'];
            $markedBefore = $pdo->prepare("SELECT status FROM catechesis_attendance_records WHERE record_type = 'attendance' AND enrolment_id = ? AND session_date = ? AND person = ?");

            if ($action === 'scan') {
                $code = cat_parse_qr((string)($_POST['code'] ?? ''));
                $st = $pdo->prepare("SELECT en.*, u.user_name FROM catechesis_enrolments en JOIN user u ON u.user_id = en.user_id WHERE en.qr_token = ? AND en.program_id = ? AND en.status = 'active'");
                $st->execute([(string)$code, $programId]);
                $r = $code ? $st->fetch() : false;
                // Same reply for "no such code" and "a student of another class": nothing about other classes leaks.
                if (!$r) $fail('This QR code is not for a student in this class.');
                $markedBefore->execute([(int)$r['enrolment_id'], $date, 0]);
                $was = $markedBefore->fetchColumn() ?: null;
                if ($was === 'present') { header('Content-Type: application/json'); echo json_encode(['ok' => true, 'already' => true, 'name' => cat_student_name($r), 'eid' => (int)$r['enrolment_id']]); exit; }
                if ((int)$r['attendance'] >= $total) $fail(cat_student_name($r) . ' has already attended all ' . $total . ' lessons.');
                cat_attendance_mark($pdo, (int)$r['enrolment_id'], $date, 'present', $acc['id'], $acc['type'], 'qr_student', 0);
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'already' => false, 'name' => cat_student_name($r), 'eid' => (int)$r['enrolment_id'], 'minor' => cat_is_minor($r), 'corrected' => $was]);
                exit;
            }

            // Manual attendance for the whole class. Only this program's ACTIVE students; never ids taken on trust.
            $sent = is_array($_POST['mark'] ?? null) ? $_POST['mark'] : [];
            $n = ['present' => 0, 'absent' => 0, 'excused' => 0, 'full' => 0];
            foreach (array_filter(class_list($pdo, $programId), fn($r) => $r['status'] === 'active') as $r) {
                $eid = (int)$r['enrolment_id'];
                foreach ($couple ? [0, 1] : [0] as $person) {
                    $mark = (string)($sent[$eid][$person] ?? '');
                    if (!in_array($mark, ['present', 'absent', 'excused', ''], true)) continue;
                    $markedBefore->execute([$eid, $date, $person]);
                    $was = $markedBefore->fetchColumn() ?: null;
                    if ($mark === 'present' && $was !== 'present' && (int)$r['attendance'] >= $total) { $n['full']++; continue; }
                    if ($mark === '') { if ($was !== null) cat_attendance_mark($pdo, $eid, $date, 'remove', $acc['id'], $acc['type'], 'manual', $person); continue; }
                    cat_attendance_mark($pdo, $eid, $date, $mark, $acc['id'], $acc['type'], 'manual', $person);
                    $n[$mark]++;
                }
            }
            $done('Attendance saved for ' . date('j F Y', strtotime($date)) . ': ' . $n['present'] . ' present, ' . $n['absent'] . ' absent, ' . $n['excused'] . ' excused.'
                . ($n['full'] ? ' ' . $n['full'] . ' already had every lesson and ' . ($n['full'] === 1 ? 'was' : 'were') . ' not changed.' : ''), 'attend', '&session=' . $sid);

        case 'progress_lesson':
        case 'progress_status':
        case 'partner_name':
            if (!$canProgress) $fail('You do not have permission to update student progress.', 'progress');
            $r = class_member($pdo, $programId, (int)($_POST['eid'] ?? 0)) ?: $fail('That student is not in this class.', 'progress');
            $eid = (int)$r['enrolment_id'];
            if ($action === 'partner_name') {
                if (!$couple) $fail('Partner names are only used by couples programs.', 'students');
                cat_set_partner_name($pdo, $eid, (string)($_POST['partner_name'] ?? ''));
                $done('Partner name saved.', 'students');
            }
            if ($action === 'progress_lesson') {
                $l = $pdo->prepare('SELECT lesson_id FROM catechesis_lessons WHERE lesson_id = ? AND program_id = ?');   // the lesson must be THIS program's
                $l->execute([(int)($_POST['lesson_id'] ?? 0), $programId]);
                $lid = (int)$l->fetchColumn();
                if (!$lid) $fail('That lesson is not part of this program.', 'progress');
                if (($_POST['done'] ?? '') === '1') $pdo->prepare('INSERT IGNORE INTO catechesis_lesson_progress (enrolment_id, lesson_id) VALUES (?, ?)')->execute([$eid, $lid]);
                else $pdo->prepare('DELETE FROM catechesis_lesson_progress WHERE enrolment_id = ? AND lesson_id = ?')->execute([$eid, $lid]);
                $done('Progress updated for ' . cat_student_name($r) . '.', 'progress', '#p' . $eid);
            }
            // Course status: teachers may mark a course completed (or re-open it); dropping a student stays with the Church Admin.
            $new = ($_POST['status'] ?? '') === 'completed' ? 'completed' : 'active';
            if ($new !== $r['status']) {
                $pdo->prepare('UPDATE catechesis_enrolments SET status = ? WHERE enrolment_id = ? AND program_id = ?')->execute([$new, $eid, $programId]);
                send_status_email($pdo, (int)$program['church_id'], (string)$r['user_email'], (string)$r['user_name'],
                    $program['title'] . ($program['term_label'] ? ' ' . $program['term_label'] : '') . ' enrolment', 'ENR-' . str_pad((string)$eid, 5, '0', STR_PAD_LEFT),
                    cat_status($new)[0], null, 'catechesis.php');
            }
            $done(cat_student_name($r) . ' is now "' . cat_status($new)[0] . '".', 'progress', '#p' . $eid);
    }
    $fail('Unknown action.');
}

// ---- Data for the page ---------------------------------------------------------------------------------
$flash = $_SESSION['teach_flash'] ?? null;
$error = $_SESSION['teach_error'] ?? null;
unset($_SESSION['teach_flash'], $_SESSION['teach_error']);

$students = class_list($pdo, $programId);
$active = array_values(array_filter($students, fn($r) => $r['status'] === 'active'));
$eids = array_column($students, 'enrolment_id');
$marks = cat_attendance_rows($pdo, $eids, null);          // every person's marks, newest first
$sessions = cat_sessions($pdo, $programId);
$byDate = array_column($sessions, null, 'session_date');
$lessons = cat_lessons($pdo, $programId);
$lessonsDone = cat_lessons_done($pdo, $eids);

/** [present, absent, excused] of one person of one enrolment. */
$countsOf = function (int $eid, int $person = 0) use ($marks): array {
    return cat_attendance_counts(array_filter($marks[$eid] ?? [], fn($m) => $m['person'] === $person));
};
/** Mark of one person on one date ('' = not marked). */
$markOn = function (int $eid, string $date, int $person = 0) use ($marks): string {
    foreach ($marks[$eid] ?? [] as $m) if ($m['session_date'] === $date && $m['person'] === $person) return $m['status'];
    return '';
};

// Take Attendance: the chosen session, else today's, else the latest one that has started.
$takeable = array_values(array_filter($sessions, fn($s) => $s['status'] === 'scheduled' && $s['session_date'] <= $today));
$current = null;
if ($view === 'attend') {
    $want = (int)($_GET['session'] ?? 0);
    foreach ($takeable as $s) if ((int)$s['session_id'] === $want) $current = $s;
    // Another date (an extra or moved class), not on the schedule: today or earlier only.
    if (!$current && $want && ($ws = cat_session_find($pdo, $programId, $want)) && $ws['session_date'] <= $today) {
        $current = $ws;
        $takeable[] = $ws;
        usort($takeable, fn($a, $b) => strcmp($b['session_date'], $a['session_date']));
    }
    $current ??= $byDate[$today] ?? null;
    if ($current && ($current['status'] !== 'scheduled')) $current = null;
    $current ??= $takeable[0] ?? null;
}

// Attendance History: totals per session date, and the audit trail of changes.
$perDate = [];
foreach ($marks as $rows) foreach ($rows as $m) $perDate[$m['session_date']][$m['status']] = ($perDate[$m['session_date']][$m['status']] ?? 0) + 1;
krsort($perDate);
$log = [];
if ($view === 'history') {
    $st = $pdo->prepare("SELECT l.*, en.user_id, en.details, u.user_name, COALESCE(a.admin_name, au.user_name) AS actor_name
                           FROM catechesis_attendance_records l
                           JOIN catechesis_enrolments en ON en.enrolment_id = l.enrolment_id
                           JOIN user u ON u.user_id = en.user_id
                      LEFT JOIN admin a ON l.actor_type = 'admin' AND a.admin_id = l.actor_id
                      LEFT JOIN user au ON l.actor_type = 'user' AND au.user_id = l.actor_id
                          WHERE l.record_type = 'history' AND en.program_id = ? ORDER BY l.record_id DESC LIMIT 60");
    $st->execute([$programId]);
    $log = array_map(fn($l) => $l + ['partner_name' => cat_partner_name($l)], $st->fetchAll());
}

$roleLabel = $acc['kind'] === 'teacher' ? (CAT_TEACHER_ROLES[$acc['teacher']['role_label']] ?? 'Teacher') : ($acc['kind'] === 'super_admin' ? 'Super Admin (view only)' : 'Church Admin');
$checkinUrl = $current && cat_checkin_open($current) ? ev_site_root() . 'catechesis-checkin.php?p=' . $programId . '&t=' . $current['checkin_token'] : null;
$statusWord = ['present' => 'Present', 'absent' => 'Absent', 'excused' => 'Excused'];

$pageTitle = 'Class Sessions';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';

// Figures for the header strip
$allP = $allA = 0;
foreach ($students as $r) { [$p, $a] = $countsOf((int)$r['enrolment_id']); $allP += $p + cat_undated($r, $p); $allA += $a; }
$rate = $allP + $allA ? (int)round($allP / ($allP + $allA) * 100) : null;
$nextSession = null;
foreach (array_reverse($sessions) as $s) if ($s['status'] === 'scheduled' && $s['session_date'] >= $today) { $nextSession = $s; break; }
$nextDate = $nextSession['session_date'] ?? cat_next_lesson($program);
$daysTo = (int)round((strtotime($nextDate) - strtotime($today)) / 86400);
$upcoming = array_values(array_filter($sessions, fn($s) => $s['session_date'] >= $today));
$pastSessions = array_values(array_filter($sessions, fn($s) => $s['session_date'] < $today));
$tabIcons = ['students' => 'users', 'sessions' => 'calendar', 'attend' => 'check', 'history' => 'clock', 'progress' => 'book'];
$tabCount = ['students' => count($students), 'sessions' => count($sessions)];
$methodWord = ['manual' => 'Manual', 'qr_student' => 'Student QR', 'qr_session' => 'Self check-in'];
$pctBar = fn(int $pct) => '<span class="ctx-meter" aria-hidden="true"><i style="width: ' . max(0, min(100, $pct)) . '%"></i></span>';
?>
<main class="rg-page ct-page ct-teach ctx">
    <?php if ($isAdmin): back_button('catechesis-manage.php', 'Back to all programs');
          else: back_button('index.php#uo-teaching', 'Back to my teaching programs'); endif; ?>

    <header class="rgx-head ctx-head">
        <span class="cpx-cover" style="<?= e(cat_cover_style($program)) ?>" aria-hidden="true"><?= cat_icon('book', 26) ?></span>
        <div class="rgx-title">
            <span class="rgx-kicker">Class workspace &middot; <?= e($roleLabel) ?></span>
            <h1><?= e($program['title']) ?><?= $program['term_label'] ? ' <span class="cpx-term">' . e($program['term_label']) . '</span>' : '' ?></h1>
            <p class="rgx-facts">
                <span><?= ev_icon('church', 14) ?> <?= e($program['church_name']) ?></span>
                <span><?= ev_icon('calendar', 14) ?> <?= e(cat_schedule_text($program)) ?></span>
                <?php if ($program['location']): ?><span><?= ev_icon('pin', 14) ?> <?= e($program['location']) ?></span><?php endif; ?>
            </p>
        </div>
        <nav class="rgx-links" aria-label="Program links">
            <?php if (!$isAdmin): ?><a href="catechesis.php#teaching"><?= cat_icon('book', 14) ?> All my programs</a><?php endif; ?>
        </nav>
    </header>

    <?php if ($acc['kind'] === 'super_admin'): ?>
        <div class="org-note" role="note"><?= ev_icon('shield', 15) ?> <span>You are viewing this class as <b>Super Admin</b> (view only).</span></div>
    <?php endif; ?>
    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>

    <?php if ($isAdmin): ?>
    <div class="cpx-kpis ctx-kpis">
        <div class="cpx-kpi"><small>Students</small><b><?= count($students) ?></b><span><?= count($active) ?> active &middot; <?= count($students) - count($active) ?> completed</span></div>
        <div class="cpx-kpi"><small>Attendance</small><b><?= $rate === null ? '&mdash;' : $rate . '%' ?></b><?= $rate === null ? '<span>Nothing marked yet</span>' : $pctBar($rate) ?></div>
        <div class="cpx-kpi"><small>Lessons</small><b><?= $total ?></b><span><?= count($pastSessions) ?> class date<?= count($pastSessions) === 1 ? '' : 's' ?> so far</span></div>
        <div class="cpx-kpi is-next"><small>Next class</small><b><?= e(date('D j M', strtotime($nextDate))) ?></b><span><?= $daysTo <= 0 ? 'Today' : ($daysTo === 1 ? 'Tomorrow' : 'In ' . $daysTo . ' days') ?><?= $nextSession ? '' : ' &middot; not added yet' ?></span></div>
    </div>
    <?php endif; ?>

    <?php if ($isAdmin): cat_admin_tabs($programId, $view, ['overview' => count($students), 'sessions' => count($sessions), 'lessons' => count(cat_lessons($pdo, $programId, true))]); else: ?>
    <nav class="ctx-tabs" aria-label="Class workspace">
        <?php
        $tTabs = ['attend' => "Today's class", 'students' => 'Students', 'history' => 'History'] + ($canSessions ? ['sessions' => 'Class dates'] : []);
        foreach ($tTabs as $k => $label): ?>
            <a href="<?= $self ?>&amp;view=<?= $k ?>" class="<?= $view === $k ? 'is-active' : '' ?>"<?= $view === $k ? ' aria-current="page"' : '' ?>><?= cat_icon($tabIcons[$k], 15) ?> <?= e($label) ?><?php if (isset($tabCount[$k])): ?> <span><?= $tabCount[$k] ?></span><?php endif; ?></a>
        <?php endforeach; ?>
        <a href="catechesis-lessons.php?program=<?= $programId ?>" class="is-link"><?= cat_icon('file', 15) ?> Lessons <span><?= count(cat_lessons($pdo, $programId, true)) ?></span></a>
    </nav>
    <?php endif; ?>

    <?php if ($view === 'students' && !$isTeacherView): ?>
        <div class="ctx-students">
            <?php foreach ($students as $r): $eid = (int)$r['enrolment_id']; $name = cat_student_name($r); $g = cat_guardian($r);
                [$p, $a, $x] = $countsOf($eid); [$stLabel, $stClass] = cat_status($r['status']); $pct = cat_progress((int)$r['attendance'], $total, $r['status']); ?>
                <article class="ctx-card ctx-student is-<?= e($r['status']) ?>">
                    <header class="ctx-card-head">
                        <span class="rg-avatar <?= avatar_class($name) ?>" aria-hidden="true"><?= e(person_initials($name)) ?></span>
                        <div class="ctx-who">
                            <h3><?= e($name) ?> <span class="cat-status <?= $stClass ?>"><?= e($stLabel) ?></span><?php if ($g): ?> <span class="ct-minor">Under 18</span><?php endif; ?></h3>
                            <?php if ($g): ?><p><?= ev_icon('user', 12) ?> Guardian: <?= e($g['name'] ?: '—') ?><?= $g['relationship'] ? ' (' . e($g['relationship']) . ')' : '' ?><?= $g['phone'] ? ' &middot; ' . e($g['phone']) : '' ?></p>
                            <?php elseif ($isAdmin): ?><p><?= ev_icon('mail', 12) ?> <?= e($r['user_email']) ?></p><?php endif; ?>
                            <?php if ($couple): ?><p>Partner: <?= $r['partner_name'] ? e($r['partner_name']) : '<span class="muted">not recorded</span>' ?></p><?php endif; ?>
                        </div>
                    </header>
                    <div class="ctx-prog"><span>Course <b><?= $pct ?>%</b></span><?= $pctBar($pct) ?></div>
                    <p class="ctx-chips">
                        <span class="is-present"><?= cat_icon('check', 12) ?> <?= $p + cat_undated($r, $p) ?> present</span>
                        <span class="is-absent">&times; <?= $a ?> absent</span>
                        <span class="is-excused"><?= $x ?> excused</span>
                    </p>
                    <?php if ($couple && $canProgress): ?>
                        <form method="post" action="<?= $self ?>" class="ct-inline">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="partner_name"><input type="hidden" name="eid" value="<?= $eid ?>">
                            <label class="sr-only" for="pn<?= $eid ?>">Partner's name</label>
                            <input type="text" id="pn<?= $eid ?>" name="partner_name" maxlength="100" value="<?= e((string)$r['partner_name']) ?>" placeholder="Partner's name">
                            <button type="submit" class="btn-new">Save</button>
                        </form>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if (!$students): ?><p class="cpx-empty"><?= cat_icon('users', 18) ?> Nobody is enrolled in this program yet.</p><?php endif; ?>

    <?php elseif ($view === 'sessions'): ?>
        <div class="ctx-split<?= $canSessions ? '' : ' is-single' ?>">
            <div class="ctx-sessions">
                <?php foreach (['Coming up' => array_reverse($upcoming), 'Past sessions' => $pastSessions] as $groupTitle => $group): if (!$group) continue; ?>
                    <h2 class="ctx-group"><?= e($groupTitle) ?> <span><?= count($group) ?></span></h2>
                    <?php foreach ($group as $s): $sid = (int)$s['session_id']; $c = $perDate[$s['session_date']] ?? []; $ts = strtotime($s['session_date']); $isToday = $s['session_date'] === $today; ?>
                        <article class="ctx-card ctx-session<?= $s['status'] === 'cancelled' ? ' is-cancelled' : '' ?><?= $isToday ? ' is-today' : '' ?>" id="s<?= $sid ?>">
                            <div class="ctx-session-main">
                                <div class="ev-badge ctx-date" aria-hidden="true"><span><?= e(strtoupper(date('M', $ts))) ?></span><b><?= (int)date('j', $ts) ?></b><small><?= e(date('D', $ts)) ?></small></div>
                                <div class="ctx-who">
                                    <h3><?= $s['topic'] ? e($s['topic']) : 'Class session' ?><?= $s['status'] === 'cancelled' ? ' <span class="cat-status is-dropped">Cancelled</span>' : ($isToday ? ' <span class="cat-status is-active">Today</span>' : '') ?></h3>
                                    <p><?= ev_icon('clock', 12) ?> <?= e(date('l, j F Y', $ts)) ?><?= $s['start_time'] ? ' &middot; ' . e(fmt_time($s['start_time'])) . ($s['end_time'] ? ' – ' . e(fmt_time($s['end_time'])) : '') : '' ?></p>
                                    <?php if ($c): ?>
                                        <p class="ctx-chips">
                                            <span class="is-present"><?= cat_icon('check', 12) ?> <?= (int)($c['present'] ?? 0) ?> present</span>
                                            <span class="is-absent">&times; <?= (int)($c['absent'] ?? 0) ?> absent</span>
                                            <span class="is-excused"><?= (int)($c['excused'] ?? 0) ?> excused</span>
                                        </p>
                                    <?php elseif ($s['status'] === 'scheduled' && $s['session_date'] <= $today): ?>
                                        <p class="ctx-pending"><?= ev_icon('info', 12) ?> Attendance not taken yet</p>
                                    <?php endif; ?>
                                </div>
                                <div class="ctx-actions">
                                    <?php if ($s['status'] === 'scheduled' && $s['session_date'] <= $today): ?><a class="ctx-btn is-main" href="<?= $self ?>&amp;view=attend&amp;session=<?= $sid ?>"><?= ev_icon('check', 14) ?> <?= $canAttend ? ($c ? 'Update attendance' : 'Take attendance') : 'View attendance' ?></a><?php endif; ?>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                <?php if (!$sessions): ?><p class="cpx-empty"><?= ev_icon('calendar', 18) ?> No class dates yet. They follow the program schedule.<?= $canSessions ? '' : '' ?></p><?php endif; ?>
            </div>

            <?php if ($canSessions): ?>
                <aside class="ctx-side">
                    <form method="post" action="<?= $self ?>" class="ctx-card ctx-add">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="session_add">
                        <h2><?= ev_icon('plus', 16) ?> Another date</h2>
                        <p class="muted">Class dates follow the program schedule: <?= e(cat_schedule_text($program)) ?>. For an extra or moved class, open attendance for its date (today or earlier).</p>
                        <div class="ctx-form">
                            <label class="is-wide">Date<input type="date" name="session_date" value="<?= e($today) ?>" max="<?= e($today) ?>" required></label>
                        </div>
                        <button type="submit" class="ctx-btn is-main is-block"><?= ev_icon('check', 14) ?> Take attendance</button>
                    </form>
                </aside>
            <?php endif; ?>
        </div>

    <?php elseif ($view === 'attend'): ?>
        <?php if ($isTeacherView) { $tdy = cat_today($pdo, $program); if ($tdy['kind'] !== 'today') cat_today_card($tdy, $program, $tdy['kind'] === 'start' ? $canSessions : $canAttend); } ?>
        <?php if (!$takeable): ?>
            <div class="cpx-empty ctx-empty-big">
                <?= ev_icon('calendar', 22) ?>
                <span>There is no session to take attendance for yet. Attendance is taken on or after the session&rsquo;s day.</span>
                <?php if ($canSessions && !isset($byDate[$today]) && !$isTeacherView): ?>
                    <form method="post" action="<?= $self ?>">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="session_add">
                        <input type="hidden" name="session_date" value="<?= e($today) ?>"><input type="hidden" name="then" value="attend">
                        <button type="submit" class="ctx-btn is-main"><?= ev_icon('plus', 14) ?> Start today's session</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php else: $date = $current['session_date']; $sid = (int)$current['session_id']; ?>
            <div class="ctx-card ctx-toolbar">
                <form method="get" action="catechesis-teach.php" class="ctx-pick">
                    <input type="hidden" name="program" value="<?= $programId ?>"><input type="hidden" name="view" value="attend">
                    <label for="ct-session">Session</label>
                    <select id="ct-session" name="session" onchange="this.form.submit()">
                        <?php foreach ($takeable as $s): ?><option value="<?= (int)$s['session_id'] ?>" <?= (int)$s['session_id'] === $sid ? 'selected' : '' ?>><?= e(date('D, j M Y', strtotime($s['session_date'])) . ($s['topic'] ? ' – ' . $s['topic'] : '')) ?></option><?php endforeach; ?>
                    </select>
                    <noscript><button type="submit" class="btn-new">Show</button></noscript>
                </form>
                <?php if ($active): ?><div class="ctx-tally" aria-live="polite"><b id="ctx-marked">0</b> of <?= count($active) * ($couple ? 2 : 1) ?> marked <?= $pctBar(0) ?></div><?php endif; ?>
                <?php if ($canAttend && $mode !== 'couple' && $active): ?><button type="button" class="btn-scan" id="scan-open"><?= ev_icon('scan', 16) ?> Scan student QR</button><?php endif; ?>
            </div>

            <?php if ($mode === 'session_qr'): ?>
                <section class="cat-class ct-qrbox ctx-qrbox" aria-label="Session check-in">
                    <h2>Session check-in</h2>
                    <?php if ($checkinUrl): ?>
                        <p>Participants scan this code with their phone while signed in. Open until <b><?= e(date('g:i A', strtotime($current['checkin_expires']))) ?></b>. Under-18s are marked by you instead.</p>
                        <div class="ct-qr" data-qr="<?= e($checkinUrl) ?>" role="img" aria-label="Session check-in QR code"></div>
                        <?php if ($canAttend): ?>
                            <form method="post" action="<?= $self ?>"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="checkin_close"><input type="hidden" name="session_id" value="<?= $sid ?>"><button type="submit" class="btn-danger sm">Close check-in</button></form>
                        <?php endif; ?>
                    <?php elseif ($date !== $today): ?>
                        <p class="muted">Self check-in is only possible on the day of the session. Mark attendance below.</p>
                    <?php elseif ($canAttend): ?>
                        <form method="post" action="<?= $self ?>" class="ct-inline">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="checkin_open"><input type="hidden" name="session_id" value="<?= $sid ?>">
                            <label for="ct-min">Open for</label>
                            <select id="ct-min" name="minutes"><?php foreach (CAT_CHECKIN_MINUTES as $m): ?><option value="<?= $m ?>" <?= $m === 60 ? 'selected' : '' ?>><?= $m ?> minutes</option><?php endforeach; ?></select>
                            <button type="submit" class="btn-manage"><?= ev_icon('scan', 14) ?> Open check-in QR</button>
                        </form>
                    <?php else: ?>
                        <p class="muted">Check-in is closed.</p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php if (!$active): ?>
                <p class="cpx-empty"><?= cat_icon('users', 18) ?> There are no active students in this program.</p>
            <?php else: ?>
                <form method="post" action="<?= $self ?>" class="ctx-card ctx-roster" id="ctx-roster">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="attendance_save"><input type="hidden" name="session_id" value="<?= $sid ?>">
                    <div class="ctx-roster-head">
                        <div><h2><?= $date === $today ? "Today's class &middot; " : ($isTeacherView ? 'Last class &middot; ' : '') ?><?= e(date('l, j F Y', strtotime($date))) ?></h2><p><?= count($active) ?> <?= $couple ? (count($active) === 1 ? 'couple' : 'couples') : (count($active) === 1 ? 'student' : 'students') ?><?= $current['topic'] ? ' &middot; ' . e($current['topic']) : '' ?></p></div>
                        <?php if ($canAttend): ?><span class="cat-class-all ctx-all"><button type="button" data-all="present"><?= cat_icon('check', 13) ?> All present</button><button type="button" data-all="absent">All absent</button></span><?php endif; ?>
                    </div>
                    <ul class="cat-class-list ctx-list">
                        <?php foreach ($active as $r): $eid = (int)$r['enrolment_id'];
                            foreach ($couple ? [0, 1] : [0] as $person):
                                $who = $person ? ($r['partner_name'] ?: 'Partner of ' . cat_student_name($r)) : cat_student_name($r);
                                $cur = $markOn($eid, $date, $person); ?>
                            <li class="<?= $person ? 'is-partner' : '' ?>">
                                <span class="cat-class-name"><span class="rg-avatar <?= avatar_class($who) ?>" aria-hidden="true"><?= e(person_initials($who)) ?></span><span><?= e($who) ?><?php if (!$person && cat_is_minor($r)): ?> <span class="ct-minor">Under 18</span><?php endif; ?><?php if ($couple): ?> <small class="muted"><?= $person ? 'Partner' : 'Enrolled' ?></small><?php endif; ?></span></span>
                                <span class="cat-class-pick" role="radiogroup" aria-label="Attendance of <?= e($who) ?>">
                                    <?php foreach (['present' => 'Present', 'absent' => 'Absent', 'excused' => 'Excused', '' => 'Not marked'] as $v => $lab): ?>
                                        <label class="is-<?= $v ?: 'none' ?>"><input type="radio" name="mark[<?= $eid ?>][<?= $person ?>]" value="<?= $v ?>" <?= $cur === $v ? 'checked' : '' ?> <?= $canAttend ? '' : 'disabled' ?>><span><?= $lab ?></span></label>
                                    <?php endforeach; ?>
                                </span>
                            </li>
                        <?php endforeach; endforeach; ?>
                    </ul>
                    <?php if ($canAttend): ?>
                        <div class="ctx-savebar">
                            <p class="ctx-savecount"><span class="is-present"><b data-n="present">0</b> present</span><span class="is-absent"><b data-n="absent">0</b> absent</span><span class="is-excused"><b data-n="excused">0</b> excused</span><span><b data-n="">0</b> not marked</span></p>
                            <button type="submit" class="ctx-btn is-main"><?= ev_icon('check', 14) ?> Save attendance</button>
                        </div>
                    <?php endif; ?>
                </form>
            <?php endif; ?>

            <?php if ($canAttend && $mode !== 'couple' && $active): ?>
                <dialog class="scan-dlg" id="scan-dialog" aria-labelledby="scan-title" data-csrf="<?= e($_SESSION['csrf']) ?>" data-url="<?= e($self) ?>" data-session="<?= $sid ?>">
                    <header class="scan-head">
                        <div><h2 id="scan-title"><?= ev_icon('scan', 18) ?> Scan student QR</h2><p><?= e(date('D, j M Y', strtotime($date))) ?></p></div>
                        <span class="scan-head-btns">
                            <button type="button" class="scan-x sf-sound" id="scan-sound" aria-label="Sound"><?= ev_icon('bell', 16) ?></button>
                            <button type="button" class="scan-x" id="scan-close" aria-label="Close the scanner">&times;</button>
                        </span>
                    </header>
                    <div class="scan-cam" id="scan-cam"><video id="scan-video" playsinline muted></video><span class="scan-frame" aria-hidden="true"></span><p class="scan-cam-msg" id="scan-cam-msg">Starting the camera&hellip;</p></div>
                    <div class="scan-result" id="scan-result" role="status" aria-live="assertive" hidden></div>
                    <ul class="sf-log" id="scan-log" aria-label="Just scanned" hidden></ul>
                    <form class="scan-manual" id="scan-manual" autocomplete="off">
                        <label for="scan-code">Or type the student's code</label>
                        <div><input type="text" id="scan-code" maxlength="30" autocapitalize="characters" spellcheck="false"><button type="submit" class="btn-checkin">Mark present</button></div>
                    </form>
                    <footer class="scan-foot"><span id="scan-count">0</span> marked while scanning &middot; <button type="button" class="scan-done" id="scan-done">Done</button></footer>
                </dialog>
            <?php endif; ?>
        <?php endif; ?>

    <?php elseif ($view === 'history'): ?>
        <div class="ctx-hist">
            <section class="ctx-card" aria-labelledby="ctx-h1">
                <header class="ctx-sec-head"><h2 id="ctx-h1"><?= ev_icon('calendar', 16) ?> By session</h2><span><?= count($perDate) ?> date<?= count($perDate) === 1 ? '' : 's' ?> marked</span></header>
                <?php if (!$perDate): ?><p class="cpx-empty">No attendance has been recorded yet.</p><?php else: ?>
                    <div class="reg-table-wrap ctx-table-wrap">
                        <table class="ctx-table">
                            <thead><tr><th>Date</th><th>Topic</th><th class="num">Present</th><th class="num">Absent</th><th class="num">Excused</th><th>Turnout</th></tr></thead>
                            <tbody>
                            <?php foreach ($perDate as $d => $c): $cp = (int)($c['present'] ?? 0); $ca = (int)($c['absent'] ?? 0); $cx = (int)($c['excused'] ?? 0); $sum = max(1, $cp + $ca + $cx); ?>
                                <tr>
                                    <td data-label="Date"><b><?= e(date('D, j M Y', strtotime($d))) ?></b></td>
                                    <td data-label="Topic"><?= isset($byDate[$d]) ? e((string)$byDate[$d]['topic'] ?: 'Class session') : '<span class="muted">No session record</span>' ?></td>
                                    <td data-label="Present" class="num is-present"><?= $cp ?></td>
                                    <td data-label="Absent" class="num is-absent"><?= $ca ?></td>
                                    <td data-label="Excused" class="num is-excused"><?= $cx ?></td>
                                    <td data-label="Turnout"><span class="ctx-stack" role="img" aria-label="<?= $cp ?> present, <?= $ca ?> absent, <?= $cx ?> excused"><i class="is-present" style="flex-grow: <?= $cp ?>"></i><i class="is-absent" style="flex-grow: <?= $ca ?>"></i><i class="is-excused" style="flex-grow: <?= $cx ?>"></i></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="ctx-card" aria-labelledby="ctx-h2">
                <header class="ctx-sec-head"><h2 id="ctx-h2"><?= cat_icon('users', 16) ?> By student</h2><span>Attendance rate = present &divide; (present + absent)</span></header>
                <div class="reg-table-wrap ctx-table-wrap">
                    <table class="ctx-table">
                        <thead><tr><th>Student</th><th class="num">Present</th><th class="num">Absent</th><th class="num">Excused</th><th>Attendance rate</th></tr></thead>
                        <tbody>
                        <?php foreach ($students as $r): $eid = (int)$r['enrolment_id'];
                            foreach ($couple ? [0, 1] : [0] as $person): [$p, $a, $x] = $countsOf($eid, $person); $p += $person ? 0 : cat_undated($r, $p);
                                $nm = $person ? ($r['partner_name'] ?: 'Partner') : cat_student_name($r); $rt = ($p + $a) ? (int)round($p / ($p + $a) * 100) : null; ?>
                            <tr>
                                <td data-label="Student"><span class="ctx-person"><span class="rg-avatar <?= avatar_class($nm) ?>" aria-hidden="true"><?= e(person_initials($nm)) ?></span><b><?= e($nm) ?></b></span></td>
                                <td data-label="Present" class="num is-present"><?= $p ?></td><td data-label="Absent" class="num is-absent"><?= $a ?></td><td data-label="Excused" class="num is-excused"><?= $x ?></td>
                                <td data-label="Attendance rate"><?php if ($rt === null): ?>&mdash;<?php else: ?><span class="ctx-rate<?= $rt < 75 ? ' is-low' : '' ?>"><?= $pctBar($rt) ?><b><?= $rt ?>%</b></span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="ctx-card" aria-labelledby="ctx-h3">
                <header class="ctx-sec-head"><h2 id="ctx-h3"><?= ev_icon('clock', 16) ?> Changes and corrections</h2><span>Newest first</span></header>
                <?php if (!$log): ?><p class="cpx-empty">No attendance changes recorded yet.</p><?php else: ?>
                    <ol class="ctx-log">
                        <?php foreach ($log as $i => $l): $who = (int)$l['person'] === 1 ? ($l['partner_name'] ?: 'Partner') : cat_student_name($l); $newSt = $l['new_status'] ?? ''; ?>
                            <li class="<?= $l['old_status'] !== null ? 'is-correction' : '' ?> is-<?= e($newSt ?: 'none') ?>"<?= $i >= 8 ? ' data-more hidden' : '' ?>>
                                <span class="ctx-log-dot" aria-hidden="true"></span>
                                <div>
                                    <p><b><?= e($who) ?></b> &middot; <?= e(date('j M', strtotime($l['session_date']))) ?>: <?= e($statusWord[$l['old_status']] ?? 'not marked') ?> &rarr; <b class="ctx-st"><?= e($statusWord[$newSt] ?? 'not marked') ?></b></p>
                                    <small><time><?= e(date('j M, g:i A', strtotime($l['created_at']))) ?></time> &middot; by <?= e($l['actor_name'] ?: 'unknown') ?> <span class="ctx-method"><?= e($methodWord[$l['method']] ?? $l['method']) ?></span><?= $l['old_status'] !== null ? ' <span class="ctx-method is-fix">Correction</span>' : '' ?></small>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <?php if (count($log) > 8): ?><button type="button" class="ctx-more" id="ctx-more">Show all <?= count($log) ?> changes</button><?php endif; ?>
                <?php endif; ?>
            </section>
        </div>

    <?php else: /* progress */ ?>
        <?php if (!$canProgress): ?><p class="org-note"><?= ev_icon('user', 15) ?> <span>You can see progress here; updating it needs the "Update progress" permission from the parish office.</span></p><?php endif; ?>
        <div class="ctx-progress">
            <?php foreach ($students as $r): $eid = (int)$r['enrolment_id']; $pct = cat_progress((int)$r['attendance'], $total, $r['status']); [$stLabel, $stClass] = cat_status($r['status']); $nm = cat_student_name($r);
                $doneN = count(array_intersect_key($lessonsDone[$eid] ?? [], array_flip(array_column($lessons, 'lesson_id')))); ?>
                <article class="cpx-enrol is-<?= e($r['status']) ?>" id="p<?= $eid ?>">
                    <header class="cpx-enrol-head">
                        <span class="cpx-av" aria-hidden="true"><?= e(person_initials($nm)) ?></span>
                        <div class="cpx-who">
                            <h3><?= e($nm) ?><?= $couple && $r['partner_name'] ? ' &amp; ' . e($r['partner_name']) : '' ?> <span class="cat-status <?= $stClass ?>"><?= e($stLabel) ?></span><?php if (cat_is_minor($r)): ?> <span class="ct-minor">Under 18</span><?php endif; ?></h3>
                            <p>
                                <span><?= cat_icon('check', 12) ?> <?= (int)$r['attendance'] ?> of <?= $total ?> <?= $couple ? 'sessions attended by both partners' : 'lessons attended' ?></span>
                                <?php if ($lessons): ?><span><?= cat_icon('book', 12) ?> <?= $doneN ?> of <?= count($lessons) ?> lesson materials done</span><?php endif; ?>
                                <?php if ($isTeacherView && ($g = cat_guardian($r))): ?><span><?= ev_icon('phone', 12) ?> Guardian: <?= e($g['name'] ?: '—') ?><?= $g['phone'] ? ' &middot; ' . e($g['phone']) : '' ?></span><?php endif; ?>
                            </p>
                        </div>
                        <?php if ($canProgress): ?>
                            <form method="post" action="<?= $self ?>" class="cpx-status" aria-label="Course status of <?= e($nm) ?>">
                                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="progress_status"><input type="hidden" name="eid" value="<?= $eid ?>">
                                <?php foreach (['active' => 'In progress', 'completed' => 'Completed'] as $st => $lab): ?>
                                    <button type="submit" name="status" value="<?= $st ?>" class="is-<?= $st ?><?= $r['status'] === $st ? ' is-on' : '' ?>" aria-pressed="<?= $r['status'] === $st ? 'true' : 'false' ?>"><?= $lab ?></button>
                                <?php endforeach; ?>
                            </form>
                        <?php endif; ?>
                    </header>
                    <div class="cpx-enrol-body ctx-prog-body">
                        <div class="cpx-prog">
                            <div class="cpx-prog-top"><span>Course completion</span><b><?= $pct ?>%</b></div>
                            <div class="cat-bar cpx-prog-bar" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Course completion"><i style="width: <?= $pct ?>%"></i></div>
                        </div>
                    </div>
                    <?php if ($lessons): ?>
                        <ul class="ct-lessons ctx-lessons" aria-label="Lesson materials">
                            <?php foreach ($lessons as $l): $isDone = isset($lessonsDone[$eid][(int)$l['lesson_id']]); ?>
                                <li class="<?= $isDone ? 'is-done' : '' ?>">
                                    <?php if ($canProgress): ?>
                                        <form method="post" action="<?= $self ?>">
                                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="progress_lesson">
                                            <input type="hidden" name="eid" value="<?= $eid ?>"><input type="hidden" name="lesson_id" value="<?= (int)$l['lesson_id'] ?>"><input type="hidden" name="done" value="<?= $isDone ? '0' : '1' ?>">
                                            <button type="submit" aria-pressed="<?= $isDone ? 'true' : 'false' ?>" title="<?= $isDone ? 'Mark as not done' : 'Mark as done' ?>"><span class="ctx-tick"><?= $isDone ? cat_icon('check', 12) : '' ?></span><span><?= (int)$l['position'] ?>. <?= e($l['title']) ?></span></button>
                                        </form>
                                    <?php else: ?><span class="ctx-lesson-ro"><span class="ctx-tick"><?= $isDone ? cat_icon('check', 12) : '' ?></span><span><?= (int)$l['position'] ?>. <?= e($l['title']) ?></span></span><?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
            <?php if (!$students): ?><p class="cpx-empty"><?= cat_icon('users', 18) ?> Nobody is enrolled in this program yet.</p><?php endif; ?>
        </div>
    <?php endif; ?>
</main>
<script>
(function () {
    // Take Attendance: live counts of each mark, and how many of the class are marked.
    var roster = document.getElementById('ctx-roster');
    if (roster) {
        var tallyB = document.getElementById('ctx-marked'), tallyBar = document.querySelector('.ctx-tally .ctx-meter i');
        var total = roster.querySelectorAll('.cat-class-pick').length;
        var count = function () {
            var n = { present: 0, absent: 0, excused: 0, '': 0 };
            roster.querySelectorAll('.cat-class-pick input:checked').forEach(function (r) { n[r.value] = (n[r.value] || 0) + 1; });
            roster.querySelectorAll('[data-n]').forEach(function (b) { b.textContent = n[b.dataset.n] || 0; });
            var marked = total - n[''];
            if (tallyB) tallyB.textContent = marked;
            if (tallyBar) tallyBar.style.width = (total ? Math.round(marked / total * 100) : 0) + '%';
        };
        roster.addEventListener('change', count);
        roster.querySelectorAll('[data-all]').forEach(function (b) { b.addEventListener('click', function () { setTimeout(count, 0); }); });
        count();
    }
    // History: show every change
    var more = document.getElementById('ctx-more');
    if (more) more.addEventListener('click', function () { document.querySelectorAll('.ctx-log [data-more]').forEach(function (li) { li.hidden = false; }); more.remove(); });
})();
</script>
<script src="assets/js/vendor/qrcode.min.js?v=1.4.4"></script>
<script src="assets/js/scan-feedback.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/scan-feedback.js') ?>"></script>
<script>
(function () {
    // Session check-in QR (drawn here; it only holds the check-in address with a random code)
    var box = document.querySelector('.ct-qr[data-qr]');
    if (box && typeof qrcode === 'function') { var qr = qrcode(0, 'M'); qr.addData(box.dataset.qr); qr.make(); box.innerHTML = qr.createSvgTag({ cellSize: 6, margin: 2, scalable: true }); }
    // "From the schedule" date chips fill the Add session date
    document.querySelectorAll('.ct-chip').forEach(function (b) { b.addEventListener('click', function () { b.form.session_date.value = b.dataset.date; }); });
    document.querySelectorAll('.cat-class-all button').forEach(function (btn) {
        btn.addEventListener('click', function () { document.querySelectorAll('.cat-class-list input[value="' + btn.dataset.all + '"]').forEach(function (r) { r.checked = true; }); });
    });

    // Student QR scanner: the camera (BarcodeDetector, or jsQR where the browser has none) or the code typed by hand.
    var dlg = document.getElementById('scan-dialog'), openBtn = document.getElementById('scan-open');
    if (!dlg || !openBtn) return;
    var video = document.getElementById('scan-video'), camMsg = document.getElementById('scan-cam-msg'), cam = document.getElementById('scan-cam');
    var out = document.getElementById('scan-result'), countEl = document.getElementById('scan-count'), codeIn = document.getElementById('scan-code');
    var stream = null, detector = null, timer = null, busy = false, last = '', lastAt = 0, count = 0, changed = false;
    var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', { willReadFrequently: true });
    var logEl = document.getElementById('scan-log');
    ScanFeedback.soundToggle(document.getElementById('scan-sound'));
    // Tick the student's "Present" in the class list behind the dialog straight away, and flash their row.
    function markRow(eid) {
        var r = document.querySelector('input[name="mark[' + eid + '][0]"][value="present"]');
        if (!r) return;
        r.checked = true;
        var li = r.closest('li');
        if (li) { li.classList.remove('sf-row-hit'); void li.offsetWidth; li.classList.add('sf-row-hit'); }
    }
    function show(kind, title, sub) { ScanFeedback.show(out, kind, title, sub, cam); }
    function send(text) {
        if (busy) return; busy = true;
        var fd = new FormData();
        fd.set('action', 'scan'); fd.set('csrf', dlg.dataset.csrf); fd.set('session_id', dlg.dataset.session); fd.set('code', text);
        fetch(dlg.dataset.url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.ok) { show('bad', 'Not recognised', d.msg); ScanFeedback.log(logEl, 'bad', 'Unknown code'); return; }
            changed = true;
            if (d.eid) markRow(d.eid);
            if (d.already) {
                show('again', d.name, 'Already marked present for this session');
                ScanFeedback.log(logEl, 'again', d.name + ' (already)');
            } else {
                count++; countEl.textContent = count;
                show('ok', d.name, (d.corrected ? 'Marked present (was ' + d.corrected + ')' : 'Marked present') + (d.minor ? ' · under 18' : ''));
                ScanFeedback.log(logEl, 'ok', d.name);
            }
        }).catch(function () { show('bad', 'No connection', 'Could not reach the server. Please try again.'); }).then(function () { busy = false; });
    }
    function found(t) { if (!t || (t === last && Date.now() - lastAt < 4000)) return; last = t; lastAt = Date.now(); send(t); }
    function tick() {
        if (video.readyState < 2 || busy) return;
        if (detector) { detector.detect(video).then(function (c) { if (c.length) found(c[0].rawValue || ''); }).catch(function () {}); return; }
        if (typeof jsQR !== 'function' || !video.videoWidth) return;
        var sc = Math.min(1, 640 / Math.max(video.videoWidth, video.videoHeight));
        canvas.width = Math.round(video.videoWidth * sc); canvas.height = Math.round(video.videoHeight * sc);
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        var img = ctx.getImageData(0, 0, canvas.width, canvas.height), r = jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' });
        if (r && r.data) found(r.data);
    }
    function loadJsQR() {
        if (typeof jsQR === 'function') return Promise.resolve();
        return new Promise(function (ok, no) { var s = document.createElement('script'); s.src = 'assets/js/vendor/jsQR.js?v=1.4.0'; s.onload = ok; s.onerror = no; document.head.appendChild(s); });
    }
    function reader() {
        if ('BarcodeDetector' in window) return BarcodeDetector.getSupportedFormats().then(function (f) { if (f.indexOf('qr_code') >= 0) { detector = new BarcodeDetector({ formats: ['qr_code'] }); return; } return loadJsQR(); }).catch(loadJsQR);
        return loadJsQR();
    }
    function start() {
        out.hidden = true; count = 0; countEl.textContent = '0'; logEl.textContent = ''; logEl.hidden = true;
        if (!navigator.mediaDevices || !window.isSecureContext) { cam.classList.add('is-off'); camMsg.textContent = 'The camera only works on a secure (https) address. Type the code below instead.'; return; }
        reader().then(function () {
            return navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
        }).then(function (s) {
            stream = s; video.srcObject = s; video.play(); cam.classList.remove('is-off');
            camMsg.textContent = 'Point the camera at the student\'s QR code.'; timer = setInterval(tick, 350);
        }).catch(function () { cam.classList.add('is-off'); camMsg.textContent = 'The camera could not be opened. Type the code below instead.'; });
    }
    function close() {
        clearInterval(timer); if (stream) stream.getTracks().forEach(function (t) { t.stop(); }); stream = null;
        if (dlg.open) dlg.close();
        if (changed) location.reload();
    }
    openBtn.addEventListener('click', function () { ScanFeedback.unlock(); dlg.showModal(); start(); });   // the tap that allows sound on iPad / iPhone
    document.getElementById('scan-close').addEventListener('click', close);
    document.getElementById('scan-done').addEventListener('click', close);
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
    document.getElementById('scan-manual').addEventListener('submit', function (e) { e.preventDefault(); if (codeIn.value.trim()) { send(codeIn.value.trim()); codeIn.value = ''; } });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
