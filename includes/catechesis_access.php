<?php
// Catechesis program-level permissions: what the signed-in account may do in ONE catechesis program.
//
// The three account roles are unchanged ($_SESSION['role'] = super_admin / church_admin / user).
// A public user becomes a TEACHER (teacher / catechist / course facilitator) of a program only through an active
// row in catechesis_teachers, with the permissions the Church Admin ticked there. It is read from the database on
// every request, so changing or revoking an assignment works at once.
//
//   church_admin = can_manage_church() for the program's parish (never another parish)
//   super_admin  = may look at everything, changes nothing (same as catechesis-manage.php)
//   teacher      = a public user with an active assignment to THIS program
//
// Every teacher page asks cat_can($access, '<permission>') before showing or changing anything.

require_once __DIR__ . '/church_helpers.php';
require_once __DIR__ . '/catechesis_helpers.php';

/**
 * Who holds each permission. "teacher:flag" = an assigned teacher whose assignment has that flag ticked.
 * Anything not listed is refused (so teachers can never create / delete programs or assign teachers).
 */
const CAT_PERMISSIONS = [
    'program.edit'      => ['church_admin'],
    'teachers.manage'   => ['church_admin'],
    'teachers.view'     => ['church_admin', 'super_admin'],
    'roster.view'       => ['church_admin', 'super_admin', 'teacher'],
    'sessions.view'     => ['church_admin', 'super_admin', 'teacher'],
    'attendance.view'   => ['church_admin', 'super_admin', 'teacher'],
    'sessions.manage'   => ['church_admin', 'teacher:can_manage_sessions'],
    'attendance.manage' => ['church_admin', 'teacher:can_manage_attendance'],
    'progress.update'   => ['church_admin', 'teacher:can_update_progress'],
    'lessons.view'      => ['church_admin', 'super_admin', 'teacher'],          // incl. drafts and handouts
    'lessons.manage'    => ['church_admin', 'teacher:can_manage_lessons'],      // add / edit / publish / reorder / upload
];
const CAT_TEACHER_ROLES = ['teacher' => 'Teacher', 'catechist' => 'Catechist', 'facilitator' => 'Course Facilitator'];
const CAT_TEACHER_FLAGS = [
    'can_manage_attendance' => ['Take attendance', 'Mark present / absent / excused, scan student QR codes, open session check-in'],
    'can_manage_sessions'   => ['Manage class sessions', 'Add, edit and cancel the class sessions'],
    'can_update_progress'   => ['Update progress', 'Tick lessons done, mark a student\'s course completed, partner names'],
    'can_manage_lessons'    => ['Manage lesson materials', 'Add and edit lessons, upload handouts, publish them to students (delete only their own)'],
];
const CAT_MODES = [
    'student_qr' => ['Student QR codes', 'Each student has a QR code; the teacher scans it (Sunday School, Confirmation, First Communion).'],
    'session_qr' => ['Session QR check-in', 'The teacher opens a session; adult participants scan its QR code to check in (Bible Study, RCIA).'],
    'couple'     => ['Couples (both partners)', 'The facilitator records each partner separately for every session (Pre-Marriage / Pre-Cana).'],
];
const CAT_CHECKIN_MINUTES = [15, 30, 60, 90, 120, 180];

/** One program with its parish name, or null. */
function cat_find_program(PDO $pdo, int $programId): ?array
{
    $st = $pdo->prepare('SELECT p.*, c.church_name FROM catechesis_programs p JOIN church_info c ON c.church_info_id = p.church_id WHERE p.program_id = ?');
    $st->execute([$programId]);
    return $st->fetch() ?: null;
}

/** The active assignment of this public user to this program, or null. */
function cat_teacher_row(PDO $pdo, int $programId, int $userId): ?array
{
    if ($programId <= 0 || $userId <= 0) return null;
    $st = $pdo->prepare('SELECT * FROM catechesis_teachers WHERE program_id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([$programId, $userId]);
    return $st->fetch() ?: null;
}

/** What the signed-in account is to this program. $program must come from the database (cat_find_program). */
function cat_access(PDO $pdo, array $program): array
{
    $role = $_SESSION['role'] ?? '';
    $id = (int)($_SESSION['user_id'] ?? 0);
    $acc = ['kind' => '', 'type' => '', 'id' => $id, 'program_id' => (int)$program['program_id'], 'teacher' => null];
    if (!$id) return $acc;
    if ($role === 'church_admin' || $role === 'super_admin') {
        $acc['type'] = 'admin';
        if (can_manage_church($pdo, (int)$program['church_id'])) $acc['kind'] = $role;   // a Church Admin: own parish only
    } elseif ($role === 'user') {
        $acc['type'] = 'user';
        $acc['teacher'] = cat_teacher_row($pdo, (int)$program['program_id'], $id);
        if ($acc['teacher']) $acc['kind'] = 'teacher';
    }
    return $acc;
}

/** May the account described by cat_access() do $permission? */
function cat_can(array $acc, string $permission): bool
{
    foreach (CAT_PERMISSIONS[$permission] ?? [] as $who) {
        [$kind, $flag] = array_pad(explode(':', $who, 2), 2, null);
        if ($acc['kind'] !== $kind) continue;
        if ($flag === null || !empty($acc['teacher'][$flag])) return true;
    }
    return false;
}

// ---- Assigning teachers (Church Admin) -----------------------------------------------------------------

/**
 * Public users who may be made teachers of $program: verified members of the program's own parish who are not
 * already active teachers of it. Used both for the search box and for the final save, so a hand-made request
 * cannot reach anyone the search would not show (no other parish's members).
 */
function cat_teacher_candidates(PDO $pdo, array $program, string $q = '', int $onlyUserId = 0, int $limit = 10): array
{
    $sql = 'SELECT u.user_id, u.user_name, u.user_email
              FROM user u
             WHERE u.user_verified = 1 AND u.church_id = ?
               AND NOT EXISTS (SELECT 1 FROM catechesis_teachers t WHERE t.program_id = ? AND t.user_id = u.user_id AND t.revoked_at IS NULL)';
    $args = [(int)$program['church_id'], (int)$program['program_id']];
    if ($onlyUserId > 0) { $sql .= ' AND u.user_id = ?'; $args[] = $onlyUserId; }
    foreach (array_slice(preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY), 0, 4) as $word) {
        $like = '%' . addcslashes($word, '%_\\') . '%';
        $sql .= ' AND (u.user_name LIKE ? OR u.user_email LIKE ?)';
        array_push($args, $like, $like);
    }
    $st = $pdo->prepare($sql . ' ORDER BY u.user_name LIMIT ' . max(1, min(50, $limit)));
    $st->execute($args);
    return $st->fetchAll();
}

/** Only the known flags, as 0 / 1. */
function cat_clean_flags(array $in): array
{
    $out = [];
    foreach (array_keys(CAT_TEACHER_FLAGS) as $f) $out[$f] = !empty($in[$f]) ? 1 : 0;
    return $out;
}

/** Assigns (or re-assigns after a revoke). The CALLER must have checked cat_can($acc, 'teachers.manage'). Returns [ok, message]. */
function cat_teacher_assign(PDO $pdo, array $program, int $userId, int $adminId, string $roleLabel, array $flags): array
{
    if (!isset(CAT_TEACHER_ROLES[$roleLabel])) return [false, 'Choose Teacher, Catechist or Course Facilitator.'];
    $who = cat_teacher_candidates($pdo, $program, '', $userId, 1)[0] ?? null;
    if (!$who) {
        return [false, cat_teacher_row($pdo, (int)$program['program_id'], $userId)
            ? 'That person is already assigned to this program.'
            : 'That person cannot be assigned. Choose a verified member of ' . $program['church_name'] . '.'];
    }
    $f = cat_clean_flags($flags);
    $pdo->prepare('INSERT INTO catechesis_teachers (program_id, user_id, role_label, can_manage_attendance, can_manage_sessions, can_update_progress, can_manage_lessons, assigned_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE role_label = VALUES(role_label), can_manage_attendance = VALUES(can_manage_attendance),
                       can_manage_sessions = VALUES(can_manage_sessions), can_update_progress = VALUES(can_update_progress),
                       can_manage_lessons = VALUES(can_manage_lessons),
                       assigned_by = VALUES(assigned_by), created_at = NOW(), revoked_at = NULL, revoked_by = NULL')
        ->execute([(int)$program['program_id'], $userId, $roleLabel, $f['can_manage_attendance'], $f['can_manage_sessions'], $f['can_update_progress'], $f['can_manage_lessons'], $adminId ?: null]);
    return [true, $who['user_name'] . ' is now a ' . CAT_TEACHER_ROLES[$roleLabel] . ' of ' . $program['title'] . '.'];
}

/** Changes the role and permissions of an active assignment. Same caller check as above. */
function cat_teacher_update(PDO $pdo, array $program, int $userId, string $roleLabel, array $flags): array
{
    if (!isset(CAT_TEACHER_ROLES[$roleLabel])) return [false, 'Choose Teacher, Catechist or Course Facilitator.'];
    $f = cat_clean_flags($flags);
    $st = $pdo->prepare('UPDATE catechesis_teachers SET role_label = ?, can_manage_attendance = ?, can_manage_sessions = ?, can_update_progress = ?, can_manage_lessons = ?
                          WHERE program_id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([$roleLabel, $f['can_manage_attendance'], $f['can_manage_sessions'], $f['can_update_progress'], $f['can_manage_lessons'], (int)$program['program_id'], $userId]);
    if (!cat_teacher_row($pdo, (int)$program['program_id'], $userId)) return [false, 'That person is not assigned to this program.'];
    return [true, 'Permissions updated.'];
}

/** Removes access straight away (the row stays, with revoked_at, as a record). Same caller check as above. */
function cat_teacher_revoke(PDO $pdo, array $program, int $userId, int $adminId): array
{
    $st = $pdo->prepare('UPDATE catechesis_teachers SET revoked_at = NOW(), revoked_by = ? WHERE program_id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([$adminId ?: null, (int)$program['program_id'], $userId]);
    if (!$st->rowCount()) return [false, 'That person is not assigned to this program.'];
    return [true, 'The assignment was revoked; their access ended immediately.'];
}

/** Active teachers of one program. */
function cat_teachers_list(PDO $pdo, int $programId): array
{
    $st = $pdo->prepare('SELECT t.*, u.user_name, u.user_email, u.user_phone, a.admin_name AS assigned_by_name
                           FROM catechesis_teachers t JOIN user u ON u.user_id = t.user_id LEFT JOIN admin a ON a.admin_id = t.assigned_by
                          WHERE t.program_id = ? AND t.revoked_at IS NULL ORDER BY t.created_at');
    $st->execute([$programId]);
    return $st->fetchAll();
}

/** Active teacher counts per program: [program_id => n]. */
function cat_teacher_counts(PDO $pdo, array $programIds): array
{
    $ids = array_values(array_filter(array_map('intval', $programIds)));
    if (!$ids) return [];
    $st = $pdo->prepare('SELECT program_id, COUNT(*) FROM catechesis_teachers WHERE revoked_at IS NULL AND program_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY program_id');
    $st->execute($ids);
    return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

// ---- Students, sessions, QR codes -----------------------------------------------------------------------

/** The student's name as given on the enrolment form (a parent may enrol a child), else the account name. */
function cat_student_name(array $enrolment): string
{
    $d = json_decode((string)($enrolment['details'] ?? ''), true) ?: [];
    $n = trim((string)($d['full_name'] ?? ''));
    return $n !== '' ? $n : (string)($enrolment['user_name'] ?? 'Student');
}

/** Is the student under 18 (from the date of birth on the enrolment form)? */
function cat_is_minor(array $enrolment): bool
{
    $d = json_decode((string)($enrolment['details'] ?? ''), true) ?: [];
    return !empty($d['dob']) && cat_age((string)$d['dob']) < 18;
}

/** The guardian's name and phone for a minor (the only contact details teachers get), or null. */
function cat_guardian(array $enrolment): ?array
{
    if (!cat_is_minor($enrolment)) return null;
    $d = json_decode((string)($enrolment['details'] ?? ''), true) ?: [];
    return ['name' => (string)($d['g_name'] ?? ''), 'phone' => (string)($d['g_phone'] ?? ''), 'relationship' => (string)($d['g_relationship'] ?? '')];
}

/** A new student QR token: 20 characters without look-alikes (about 98 bits). Carries no personal information. */
function cat_new_qr_token(): string
{
    $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < 20; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
    return $s;
}

/** Pulls a student token out of what a scanner read ("CATQR:XXXX..." or the code typed by hand); null if it is not one. */
function cat_parse_qr(string $raw): ?string
{
    $raw = strtoupper(trim($raw));
    $code = preg_match('/CATQR:([A-Z0-9]{20})/', $raw, $m) ? $m[1] : preg_replace('/[\s-]/', '', $raw);
    return preg_match('/^[A-HJ-NP-Z2-9]{20}$/', $code) ? $code : null;
}

/** The enrolment's QR token, created the first time it is needed. */
function cat_enrolment_qr(PDO $pdo, int $enrolmentId): string
{
    $st = $pdo->prepare('SELECT qr_token FROM catechesis_enrolments WHERE enrolment_id = ?');
    $st->execute([$enrolmentId]);
    $tok = (string)$st->fetchColumn();
    for ($try = 0; $tok === '' && $try < 5; $try++) {
        $new = cat_new_qr_token();
        try {
            $pdo->prepare('UPDATE catechesis_enrolments SET qr_token = ?, updated_at = updated_at WHERE enrolment_id = ? AND qr_token IS NULL')->execute([$new, $enrolmentId]);
        } catch (PDOException $ex) {
            continue;   // the same code already exists somewhere (practically never): try another
        }
        $st->execute([$enrolmentId]);
        $tok = (string)$st->fetchColumn();
    }
    return $tok;
}

// ---- Class dates -------------------------------------------------------------------------------------------------
// There is no table of sessions: a program's class dates are the dates of its schedule (weekly, or the last <weekday>
// of the month) plus any other date that has attendance (an extra or moved class). The Session QR check-in code is
// kept on the program itself (catechesis_programs.checkin_token / checkin_expires) and only works on that day.

/** Upcoming class dates listed after today's. */
const CAT_UPCOMING_DATES = 4;

/** The id of a class date in links and forms: the date as a number (2026-11-16 -> 20261116). */
function cat_session_id(string $date): int
{
    return (int)str_replace('-', '', $date);
}

/** One class date of a program, as a row. */
function cat_session_row(array $program, string $date): array
{
    $exp = (string)($program['checkin_expires'] ?? '');
    $open = !empty($program['checkin_token']) && $exp !== '' && substr($exp, 0, 10) === $date;
    return [
        'session_id' => cat_session_id($date), 'program_id' => (int)$program['program_id'], 'session_date' => $date,
        'start_time' => $program['start_time'], 'end_time' => $program['end_time'], 'topic' => null, 'status' => 'scheduled',
        'checkin_token' => $open ? $program['checkin_token'] : null, 'checkin_expires' => $open ? $exp : null,
    ];
}

/**
 * All class dates of a program, newest first: the schedule's dates since the program was created (at most a year
 * back) up to the next CAT_UPCOMING_DATES, and every other date that has attendance.
 */
function cat_sessions(PDO $pdo, int $programId): array
{
    $program = cat_find_program($pdo, $programId);
    if (!$program) return [];
    $today = date('Y-m-d');
    $dates = [];
    $d = cat_next_lesson($program, max(substr((string)$program['created_at'], 0, 10), date('Y-m-d', strtotime('-1 year'))));
    for ($ahead = 0, $guard = 0; $ahead < CAT_UPCOMING_DATES && $guard < 400; $guard++) {
        $dates[$d] = true;
        if ($d >= $today) $ahead++;
        $d = cat_next_lesson($program, date('Y-m-d', strtotime($d . ' +1 day')));
    }
    $st = $pdo->prepare("SELECT DISTINCT a.session_date FROM catechesis_attendance_records a JOIN catechesis_enrolments en ON en.enrolment_id = a.enrolment_id
                          WHERE a.record_type = 'attendance' AND en.program_id = ?");
    $st->execute([$programId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $day) $dates[$day] = true;
    krsort($dates);
    return array_map(fn($day) => cat_session_row($program, (string)$day), array_keys($dates));
}

/** One class date of THIS program from its id (the date as a number), or null for an impossible date. */
function cat_session_find(PDO $pdo, int $programId, int $sessionId): ?array
{
    $dt = DateTime::createFromFormat('!Ymd', (string)$sessionId);
    if (!$dt || $dt->format('Ymd') !== (string)$sessionId) return null;
    $date = $dt->format('Y-m-d');
    if ($date < '2000-01-01' || $date > date('Y-m-d', strtotime('+1 year'))) return null;
    $program = cat_find_program($pdo, $programId);
    return $program ? cat_session_row($program, $date) : null;
}

/** Is the session's check-in QR usable right now? */
function cat_checkin_open(array $session): bool
{
    return $session['checkin_token'] !== null && $session['status'] === 'scheduled'
        && $session['session_date'] === date('Y-m-d') && strtotime((string)$session['checkin_expires']) > time();
}

/** The next $n lesson dates from the program's schedule, from today. */
function cat_schedule_dates(array $program, int $n = 4): array
{
    $out = [];
    $d = date('Y-m-d');
    while (count($out) < $n) {
        $d = cat_next_lesson($program, $d);
        $out[] = $d;
        $d = date('Y-m-d', strtotime($d . ' +1 day'));
    }
    return $out;
}

/**
 * The programs this public user teaches (active assignments), with what the dashboard shows:
 * parish, schedule, students, next sessions and an attendance summary.
 */
function cat_teaching_programs(PDO $pdo, int $userId): array
{
    $st = $pdo->prepare(
        "SELECT p.*, c.church_name, t.role_label, t.can_manage_attendance, t.can_manage_sessions, t.can_update_progress, t.can_manage_lessons,
                (SELECT COUNT(*) FROM catechesis_lessons l WHERE l.program_id = p.program_id) AS lesson_count,
                (SELECT COUNT(*) FROM catechesis_enrolments en WHERE en.program_id = p.program_id AND en.status IN ('active','completed')) AS students,
                (SELECT COUNT(*) FROM catechesis_enrolments en WHERE en.program_id = p.program_id AND en.status = 'completed') AS completed,
                (SELECT COUNT(*) FROM catechesis_attendance_records a JOIN catechesis_enrolments en ON en.enrolment_id = a.enrolment_id WHERE a.record_type = 'attendance' AND en.program_id = p.program_id AND a.status = 'present') AS n_present,
                (SELECT COUNT(*) FROM catechesis_attendance_records a JOIN catechesis_enrolments en ON en.enrolment_id = a.enrolment_id WHERE a.record_type = 'attendance' AND en.program_id = p.program_id) AS n_marked
           FROM catechesis_teachers t JOIN catechesis_programs p ON p.program_id = t.program_id JOIN church_info c ON c.church_info_id = p.church_id
          WHERE t.user_id = ? AND t.revoked_at IS NULL ORDER BY p.title"
    );
    $st->execute([$userId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['upcoming'] = array_map(fn($d) => ['session_date' => $d, 'topic' => null], cat_schedule_dates($r, 3));
        $r['next_scheduled'] = cat_next_lesson($r);   // from the weekly / monthly rule
        $r['rate'] = (int)$r['n_marked'] ? (int)round($r['n_present'] / $r['n_marked'] * 100) : null;
    }
    return $rows;
}

// ---- Church Admin: one set of tabs and a "today" card for every page of a program ---------------------------------
// The program used to be spread over separate pages (overview, class workspace, lessons, teachers), each with its own
// links back. Every page of a program now shows the same tabs, so the admin always sees where they are.

/** The tabs: key => [label, icon, url]. */
function cat_admin_tab_list(int $programId): array
{
    $t = 'catechesis-teach.php?program=' . $programId . '&view=';
    return [
        'overview' => ['Students', 'users', 'catechesis-manage.php?program=' . $programId],
        'attend'   => ['Take attendance', 'check', $t . 'attend'],
        'sessions' => ['Class dates', 'calendar', $t . 'sessions'],
        'history'  => ['History', 'clock', $t . 'history'],
        'progress' => ['Progress', 'up', $t . 'progress'],
        'lessons'  => ['Lessons', 'book', 'catechesis-lessons.php?program=' . $programId],
        'teachers' => ['Teachers', 'users', 'catechesis-teachers.php?program=' . $programId],
    ];
}

/** Prints the tab bar. $active: a key of cat_admin_tab_list(). $badges: key => small number shown on the tab. */
function cat_admin_tabs(int $programId, string $active, array $badges = []): void
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    echo '<nav class="ctx-tabs cax-tabs no-print" aria-label="This program">';
    foreach (cat_admin_tab_list($programId) as $k => [$label, $icon, $url]) {
        $on = $k === $active;
        echo '<a href="' . $h($url) . '" class="' . ($on ? 'is-active' : '') . ($k === 'attend' ? ' is-key' : '') . '"' . ($on ? ' aria-current="page"' : '') . '>'
           . cat_icon($icon, 15) . ' ' . $h($label) . (isset($badges[$k]) ? ' <span>' . (int)$badges[$k] . '</span>' : '') . '</a>';
    }
    echo '</nav>';
}

/**
 * What the admin should do about this program today, worked out from the class dates and the attendance marked:
 *   ['kind' => 'today'   (a class today: take / finish attendance), 'session' => row, 'marked' => n, 'total' => n]
 *   ['kind' => 'start'   (today is a class day but no class date is added yet)]
 *   ['kind' => 'next'    (nothing today), 'date' => Y-m-d, 'added' => bool]
 * plus 'missed' => [session rows of the last 21 days with no attendance at all] and 'total' => active students.
 */
function cat_today(PDO $pdo, array $program): array
{
    $pid = (int)$program['program_id'];
    $today = date('Y-m-d');
    $st = $pdo->prepare("SELECT COUNT(*) FROM catechesis_enrolments WHERE program_id = ? AND status = 'active'");
    $st->execute([$pid]);
    $total = (int)$st->fetchColumn();
    // how many students have a mark on each recent date
    $st = $pdo->prepare("SELECT a.session_date, COUNT(DISTINCT a.enrolment_id) AS n FROM catechesis_attendance_records a
                           JOIN catechesis_enrolments e ON e.enrolment_id = a.enrolment_id
                          WHERE a.record_type = 'attendance' AND e.program_id = ? AND a.person = 0 AND a.session_date >= ? GROUP BY a.session_date");
    $st->execute([$pid, date('Y-m-d', strtotime('-21 days'))]);
    $markedOn = array_column($st->fetchAll(), 'n', 'session_date');

    $sessions = cat_sessions($pdo, $pid);   // newest first
    $todaySession = null;
    $missed = [];
    $next = null;
    foreach ($sessions as $s) {
        if ($s['status'] !== 'scheduled') continue;
        if ($s['session_date'] === $today) $todaySession = $s;
        elseif ($s['session_date'] < $today && $s['session_date'] >= date('Y-m-d', strtotime('-21 days')) && empty($markedOn[$s['session_date']])) $missed[] = $s;
        elseif ($s['session_date'] > $today) $next = $s;   // ends on the soonest one
    }
    $out = ['total' => $total, 'missed' => $total ? $missed : []];
    if ($todaySession) return $out + ['kind' => 'today', 'session' => $todaySession, 'marked' => (int)($markedOn[$today] ?? 0)];
    if (cat_next_lesson($program) === $today && $total) return $out + ['kind' => 'start'];
    $schedNext = cat_next_lesson($program, date('Y-m-d', strtotime('+1 day')));
    $date = $next && $next['session_date'] <= $schedNext ? $next['session_date'] : $schedNext;
    return $out + ['kind' => 'next', 'date' => $date, 'added' => (bool)($next && $next['session_date'] === $date)];
}

/** The "Today" card at the top of a program: one clear thing to do, and any class date left without attendance. */
function cat_today_card(array $t, array $program, bool $canEdit): void
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $pid = (int)$program['program_id'];
    $teach = 'catechesis-teach.php?program=' . $pid;
    $time = $program['start_time'] ? ' at ' . date('g:i A', strtotime($program['start_time'])) : '';
    ?>
    <section class="cax-today is-<?= $h($t['kind']) ?>" aria-label="Today">
        <span class="cax-today-ico" aria-hidden="true"><?= cat_icon($t['kind'] === 'next' ? 'calendar' : 'check', 22) ?></span>
        <div class="cax-today-t">
            <?php if ($t['kind'] === 'today'): $done = $t['total'] && $t['marked'] >= $t['total']; ?>
                <small>Class today<?= $h($time) ?></small>
                <b><?= $done ? 'Attendance is done for today' : ($t['marked'] ? $t['marked'] . ' of ' . $t['total'] . ' students marked so far' : 'Attendance not taken yet') ?></b>
                <span><?= $t['session']['topic'] ? $h($t['session']['topic']) . ' &middot; ' : '' ?><?= $t['total'] ?> active student<?= $t['total'] === 1 ? '' : 's' ?></span>
            <?php elseif ($t['kind'] === 'start'): ?>
                <small>Today is a class day<?= $h($time) ?></small>
                <b>Start today&rsquo;s class and take attendance</b>
                <span>This opens today&rsquo;s class list.</span>
            <?php else: $days = (int)round((strtotime($t['date']) - strtotime(date('Y-m-d'))) / 86400); ?>
                <small>Next class</small>
                <b><?= $h(date('l j F', strtotime($t['date']))) ?><?= $h($time) ?></b>
                <span><?= $days === 1 ? 'Tomorrow' : 'In ' . $days . ' days' ?>. <?= $t['added'] ? 'It is on the class dates.' : 'Attendance can be taken on the day.' ?></span>
            <?php endif; ?>
        </div>
        <div class="cax-today-go">
            <?php if ($t['kind'] === 'today' && $canEdit): ?>
                <a class="ctx-btn is-main is-big" href="<?= $h($teach) ?>&amp;view=attend&amp;session=<?= (int)$t['session']['session_id'] ?>"><?= cat_icon('check', 16) ?> <?= $t['marked'] ? 'Open class list' : 'Take attendance' ?></a>
            <?php elseif ($t['kind'] === 'start' && $canEdit): ?>
                <form method="post" action="<?= $h($teach) ?>">
                    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="session_add">
                    <input type="hidden" name="session_date" value="<?= $h(date('Y-m-d')) ?>"><input type="hidden" name="then" value="attend">
                    <button type="submit" class="ctx-btn is-main is-big"><?= cat_icon('check', 16) ?> Start &amp; take attendance</button>
                </form>
            <?php elseif ($t['kind'] === 'next'): ?>
                <a class="ctx-btn" href="<?= $h($teach) ?>&amp;view=sessions"><?= cat_icon('calendar', 15) ?> Class dates</a>
            <?php endif; ?>
        </div>
        <?php if ($t['missed'] && $canEdit): ?>
            <div class="cax-missed">
                <span><?= cat_icon('clock', 14) ?> No attendance taken for:</span>
                <?php foreach (array_slice($t['missed'], 0, 4) as $m): ?>
                    <a href="<?= $h($teach) ?>&amp;view=attend&amp;session=<?= (int)$m['session_id'] ?>"><?= $h(date('D j M', strtotime($m['session_date']))) ?> &rarr;</a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <?php
}

