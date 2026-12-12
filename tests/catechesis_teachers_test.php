<?php
// Tests for catechesis teachers: assignment by the Church Admin, the teacher's permissions in their own programs only,
// class dates, manual / student-QR / session-QR / couple attendance, progress, the audit trail, and revoking.
//
//   php tests/catechesis_teachers_test.php                       (XAMPP: Apache and MySQL running)
//   php tests/catechesis_teachers_test.php http://localhost/church-management-system/
//
// Part A checks the rules directly; Part B signs in through login.php as each kind of person and calls the real pages,
// including hand-made requests that must be refused. Temporary "ZZTEST" data is created and removed at the end.
require __DIR__ . '/lib.php';
require __DIR__ . '/../includes/catechesis_access.php';

// The two kinds of rows in catechesis_attendance_records, for the checks below.
const ATT = "catechesis_attendance_records WHERE record_type = 'attendance' AND";
const LOG = "catechesis_attendance_records WHERE record_type = 'history' AND";

[$CH_A, $CH_B] = array_map('intval', $pdo->query('SELECT church_info_id FROM church_info ORDER BY church_info_id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
zz_start($pdo, fn() => $pdo->exec("DELETE FROM catechesis_programs WHERE title LIKE 'ZZTEST %'"));   // cascades: enrolments, teachers, attendance records

// ---- Fixtures --------------------------------------------------------------------------------------------
$adminA = zz_admin($pdo, 'cat.admin.a', 'church_admin', $CH_A);
$adminB = zz_admin($pdo, 'cat.admin.b', 'church_admin', $CH_B);
$super  = zz_admin($pdo, 'cat.super', 'super_admin', null);
$tFull  = zz_user($pdo, 'cat.teacher', $CH_A);
$tView  = zz_user($pdo, 'cat.viewer', $CH_A);
$plain  = zz_user($pdo, 'cat.plain', $CH_A);
$outB   = zz_user($pdo, 'cat.outsider', $CH_B);
$unver  = zz_user($pdo, 'cat.unverified', $CH_A, 0);
$adult  = zz_user($pdo, 'cat.adult', $CH_A);
$parent = zz_user($pdo, 'cat.parent', $CH_A);
$groom  = zz_user($pdo, 'cat.groom', $CH_A);

$mkProg = function (string $k, int $church, string $mode) use ($pdo): int {
    $pdo->prepare("INSERT INTO catechesis_programs (church_id, title, category, frequency, weekday, start_time, end_time, total_sessions, attendance_mode) VALUES (?, ?, 'Other', 'weekly', 0, '09:00:00', '10:00:00', 10, ?)")
        ->execute([$church, "ZZTEST $k", $mode]);
    return (int)$pdo->lastInsertId();
};
$enrol = function (int $prog, int $church, int $user, string $name, ?string $dob = null) use ($pdo): int {
    $d = ['full_name' => $name, 'dob' => $dob ?? '1990-01-01', 'ic' => '900101-12-3456', 'address' => '1 Secret Street', 'g_name' => $dob ? 'Mary Guardian' : '', 'g_phone' => $dob ? '+60 12-345 6789' : '', 'g_relationship' => $dob ? 'Mother' : ''];
    $pdo->prepare("INSERT INTO catechesis_enrolments (program_id, user_id, church_id, status, details, joined_at) VALUES (?, ?, ?, 'active', ?, NOW())")
        ->execute([$prog, $user, $church, json_encode($d)]);
    return (int)$pdo->lastInsertId();
};
$progSS     = $mkProg('Sunday School', $CH_A, 'student_qr');
$progBible  = $mkProg('Bible Study', $CH_A, 'session_qr');
$progCouple = $mkProg('Pre-Cana', $CH_A, 'couple');
$progOther  = $mkProg('Other Class', $CH_A, 'student_qr');
$progB      = $mkProg('Parish B Class', $CH_B, 'student_qr');
$eAdultSS   = $enrol($progSS, $CH_A, $adult, 'Adam Adult');
$eChildSS   = $enrol($progSS, $CH_A, $parent, 'Chloe Child', date('Y-m-d', strtotime('-10 years')));
$eAdultBib  = $enrol($progBible, $CH_A, $adult, 'Adam Adult');
$eChildBib  = $enrol($progBible, $CH_A, $parent, 'Chloe Child', date('Y-m-d', strtotime('-15 years')));
$eCouple    = $enrol($progCouple, $CH_A, $groom, 'Gary Groom');
$eOther     = $enrol($progOther, $CH_A, $plain, 'Olivia Other');
$eB         = $enrol($progB, $CH_B, $outB, 'Bea Parish B');
$pdo->prepare("INSERT INTO catechesis_lessons (program_id, position, title) VALUES (?, 1, 'Lesson one')")->execute([$progSS]);
$lessonSS = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO catechesis_lessons (program_id, position, title) VALUES (?, 1, 'Other lesson')")->execute([$progOther]);
$lessonOther = (int)$pdo->lastInsertId();
$P = fn(int $id) => cat_find_program($pdo, $id);
$as = function (string $role, int $id) { $_SESSION = ['role' => $role, 'user_id' => $id]; };
$today = date('Y-m-d');

// =====================================================================================================
section('A. Rules (includes/catechesis_access.php, catechesis_helpers.php)');

$as('church_admin', $adminA);
check(cat_can(cat_access($pdo, $P($progSS)), 'teachers.manage'), 'Church Admin can manage teachers of own-parish program');
check(!cat_can(cat_access($pdo, $P($progB)), 'teachers.manage') && !cat_can(cat_access($pdo, $P($progB)), 'roster.view'), 'Church Admin has no access to another parish\'s program');
$cands = array_column(cat_teacher_candidates($pdo, $P($progSS), 'ZZTEST'), 'user_id');
check(in_array($tFull, $cands) && !in_array($outB, $cands) && !in_array($unver, $cands), 'Teacher search: verified members of the parish only');
[$ok] = cat_teacher_assign($pdo, $P($progSS), $outB, $adminA, 'teacher', []);
check(!$ok, 'Cannot assign a member of another parish');
[$ok] = cat_teacher_assign($pdo, $P($progSS), $unver, $adminA, 'teacher', []);
check(!$ok, 'Cannot assign an unverified account');
[$ok] = cat_teacher_assign($pdo, $P($progSS), $tFull, $adminA, 'boss', []);
check(!$ok, 'Unknown role label is refused');
[$ok] = cat_teacher_assign($pdo, $P($progSS), $tView, $adminA, 'catechist', ['can_manage_attendance' => 1, 'bogus_flag' => 1]);
check($ok && !array_key_exists('bogus_flag', cat_teacher_row($pdo, $progSS, $tView)), 'Assign keeps only the known permission flags');
[$ok] = cat_teacher_update($pdo, $P($progSS), $tView, 'catechist', []);
$row = cat_teacher_row($pdo, $progSS, $tView);
check($ok && !$row['can_manage_attendance'] && !$row['can_manage_sessions'] && !$row['can_update_progress'], 'Update permissions: all switched off');
[$ok, $msg] = cat_teacher_assign($pdo, $P($progSS), $tView, $adminA, 'teacher', []);
check(!$ok && str_contains($msg, 'already'), 'Assigning the same person twice is refused');

$as('super_admin', $super);
$a = cat_access($pdo, $P($progB));
check(cat_can($a, 'roster.view') && !cat_can($a, 'teachers.manage') && !cat_can($a, 'attendance.manage'), 'Super Admin can look but not change (as in Catechesis Management)');

$as('user', $tView);
$a = cat_access($pdo, $P($progSS));
check($a['kind'] === 'teacher' && cat_can($a, 'roster.view') && !cat_can($a, 'attendance.manage') && !cat_can($a, 'sessions.manage') && !cat_can($a, 'progress.update'), 'View-only teacher: sees the class, cannot change it');
check(!cat_can($a, 'program.edit') && !cat_can($a, 'teachers.manage') && !cat_can($a, 'no.such.permission'), 'Teacher can never edit programs, assign teachers, or use unknown permissions');
check(!cat_can(cat_access($pdo, $P($progOther)), 'roster.view'), 'Teacher has no access to a program they are not assigned to');
$as('user', $plain);
check(!cat_can(cat_access($pdo, $P($progSS)), 'roster.view'), 'Ordinary public user has no access');
$_SESSION = [];

$tok = cat_enrolment_qr($pdo, $eAdultSS);
check((bool)preg_match('/^[A-HJ-NP-Z2-9]{20}$/', $tok) && cat_enrolment_qr($pdo, $eAdultSS) === $tok, 'Student QR token: 20 random characters, stable once made');
check(cat_parse_qr('CATQR:' . $tok) === $tok && cat_parse_qr(strtolower(implode(' ', str_split($tok, 5)))) === $tok && cat_parse_qr('Adam Adult') === null, 'QR reader accepts the code (scanned or typed), rejects anything else');
check(stripos($tok, 'ADAM') === false, 'The token contains no personal information');

cat_attendance_mark($pdo, $eCouple, $today, 'present', $adminA, 'admin', 'manual', 0);
check((int)one($pdo, 'SELECT attendance FROM catechesis_enrolments WHERE enrolment_id = ?', [$eCouple]) === 0, 'Couple: one partner present does not count the session');
cat_attendance_mark($pdo, $eCouple, $today, 'present', $adminA, 'admin', 'manual', 1);
check((int)one($pdo, 'SELECT attendance FROM catechesis_enrolments WHERE enrolment_id = ?', [$eCouple]) === 1, 'Couple: both partners present counts it');
cat_attendance_mark($pdo, $eCouple, $today, 'excused', $adminA, 'admin', 'manual', 1);
check((int)one($pdo, 'SELECT attendance FROM catechesis_enrolments WHERE enrolment_id = ?', [$eCouple]) === 0, 'Excused does not count as attended');
$logN = (int)one($pdo, 'SELECT COUNT(*) FROM ' . LOG . ' enrolment_id = ?', [$eCouple]);
cat_attendance_mark($pdo, $eCouple, $today, 'excused', $adminA, 'admin', 'manual', 1);
check($logN === 3 && (int)one($pdo, 'SELECT COUNT(*) FROM ' . LOG . ' enrolment_id = ?', [$eCouple]) === 3, 'Every change is logged; a repeat of the same mark writes nothing');
check(one($pdo, 'SELECT old_status FROM ' . LOG . ' enrolment_id = ? ORDER BY record_id DESC LIMIT 1', [$eCouple]) === 'present', 'Audit trail keeps the corrected value (present -> excused)');
foreach ([0, 1] as $pp) cat_attendance_mark($pdo, $eCouple, $today, 'remove', $adminA, 'admin', 'manual', $pp);

// =====================================================================================================
section('B. Real pages over HTTP (' . $GLOBALS['ZZ_BASE'] . ')');

$tA = login('adminA', 'church_admin', 'zztest.cat.admin.a@example.com', "catechesis-teachers.php?program=$progSS");
login('adminB', 'church_admin', 'zztest.cat.admin.b@example.com');
$tS = login('super', 'super_admin', 'zztest.cat.super@example.com', 'superadmin/admins.php');   // catechesis pages are view-only for them (no forms)

// --- Church Admin: Manage Teachers ---
$r = http('adminA', "catechesis-teachers.php?program=$progSS");
check($r['code'] === 200 && str_contains($r['body'], 'Assigned teachers') && str_contains($r['body'], 'ZZTEST cat.viewer'), 'Church Admin opens Manage Teachers and sees the assigned list');
check(http('adminA', "catechesis-teachers.php?program=$progB")['code'] === 302, 'Church Admin is turned away from another parish\'s program');
http('adminA', "catechesis-teachers.php?program=$progB", ['csrf' => $tA, 'action' => 'assign', 'user_id' => $tFull, 'role_label' => 'teacher']);
check(!cat_teacher_row($pdo, $progB, $tFull), 'Hand-made assign POST to another parish\'s program saves nothing');
$names = array_column(js(http('adminA', "catechesis-teachers.php?program=$progSS&format=json&q=ZZTEST"))['results'] ?? [], 'name');
check(in_array('ZZTEST cat.teacher', $names) && !in_array('ZZTEST cat.outsider', $names) && !in_array('ZZTEST cat.unverified', $names), 'Live search returns parish members only');
$r = http('adminA', "catechesis-teachers.php?program=$progSS", ['csrf' => $tA, 'action' => 'assign', 'user_id' => $outB, 'role_label' => 'teacher']);
check(!cat_teacher_row($pdo, $progSS, $outB) && str_contains($r['body'], 'cannot be assigned'), 'Hand-made assign of another parish\'s member is refused');
http('adminA', "catechesis-teachers.php?program=$progSS", ['csrf' => 'nope', 'action' => 'assign', 'user_id' => $tFull, 'role_label' => 'teacher']);
check(!cat_teacher_row($pdo, $progSS, $tFull), 'Assign without a valid CSRF token is refused');
$all = ['can_manage_attendance' => 1, 'can_manage_sessions' => 1, 'can_update_progress' => 1];
foreach ([$progSS, $progBible, $progCouple] as $pid) {
    http('adminA', "catechesis-teachers.php?program=$pid", ['csrf' => $tA, 'action' => 'assign', 'user_id' => $tFull, 'role_label' => $pid === $progCouple ? 'facilitator' : 'teacher', 'perm' => $all]);
}
$row = cat_teacher_row($pdo, $progSS, $tFull);
check($row && $row['can_manage_attendance'] && $row['can_manage_sessions'] && $row['can_update_progress'] && cat_teacher_row($pdo, $progCouple, $tFull)['role_label'] === 'facilitator', 'Church Admin assigns one teacher to several programs, with permissions and role');
check(count(cat_teachers_list($pdo, $progSS)) === 2, 'A program can have several teachers');
http('super', "catechesis-teachers.php?program=$progSS", ['csrf' => $tS, 'action' => 'assign', 'user_id' => $plain, 'role_label' => 'teacher']);
check(!cat_teacher_row($pdo, $progSS, $plain), 'Super Admin (view only) cannot assign');
check(str_contains(http('adminA', "catechesis-manage.php?program=$progSS")['body'], "catechesis-teachers.php?program=$progSS"), 'The program page has a Teachers tab');
check((int)one($pdo, 'SELECT COUNT(*) FROM user WHERE user_id = ?', [$tFull]) === 1 && (int)one($pdo, 'SELECT COUNT(*) FROM admin a JOIN user u ON u.user_email = a.admin_email WHERE u.user_id = ?', [$tFull]) === 0, 'The teacher is still a parishioner account, not an admin');

// --- Teacher: access boundaries ---
$tT = login('teacher', 'user', 'zztest.cat.teacher@example.com', "catechesis-teach.php?program=$progSS&view=sessions");
login('viewer', 'user', 'zztest.cat.viewer@example.com');   // token read later from the attendance page
check(http('teacher', "catechesis-teach.php?program=$progSS")['code'] === 200, 'Teacher opens their assigned program');
check(http('teacher', "catechesis-teach.php?program=$progOther")['code'] === 302, 'Teacher cannot open another program of the same parish');
check(http('teacher', "catechesis-teach.php?program=$progB")['code'] === 302, 'Teacher cannot open another parish\'s program');
check(http('teacher', 'churchadmin/dashboard.php')['code'] === 302, 'Teacher cannot open the Church Admin dashboard');
check(http('teacher', 'superadmin/dashboard.php')['code'] === 302, 'Teacher cannot open the Super Admin dashboard');
check(http('teacher', "catechesis-manage.php?program=$progSS")['code'] === 302, 'Teacher cannot open Catechesis Management');
check(http('teacher', 'catechesis-program-form.php')['code'] === 302, 'Teacher cannot open the new-program form');
http('teacher', 'catechesis-manage.php', ['csrf' => $tT, 'action' => 'delete_program', 'program' => $progSS]);
check((bool)$P($progSS), 'Hand-made "delete program" POST by a teacher deletes nothing');
http('teacher', "catechesis-teachers.php?program=$progSS", ['csrf' => $tT, 'action' => 'assign', 'user_id' => $plain, 'role_label' => 'teacher']);
check(!cat_teacher_row($pdo, $progSS, $plain), 'Teacher cannot assign other teachers');
http('teacher', "catechesis-teachers.php?program=$progSS", ['csrf' => $tT, 'action' => 'revoke', 'user_id' => $tView]);
check((bool)cat_teacher_row($pdo, $progSS, $tView), 'Teacher cannot revoke other teachers');
$pdo->prepare('UPDATE catechesis_enrolments SET files = ? WHERE enrolment_id = ?')->execute([json_encode(['ic_copy' => 'x.pdf']), $eChildSS]);
check(http('teacher', "catechesis-file.php?id=$eChildSS&doc=ic_copy")['code'] === 404, 'Teacher cannot download students\' registration documents');

// --- Teacher: students (safeguarding) ---
$r = http('teacher', "catechesis-teach.php?program=$progSS&view=students");
check(str_contains($r['body'], 'Chloe Child') && str_contains($r['body'], 'Under 18') && str_contains($r['body'], 'Mary Guardian'), 'Teacher sees the student, the under-18 flag and the guardian contact');
check(!str_contains($r['body'], '900101-12-3456') && !str_contains($r['body'], 'Secret Street') && !str_contains($r['body'], 'zztest.cat.parent@'), 'Teacher never sees IC numbers, addresses or account emails');
check(!str_contains($r['body'], 'Olivia Other') && !str_contains($r['body'], 'Bea Parish B'), 'Only this class\'s students are listed');

// --- Class dates (they follow the program schedule; "another date" opens attendance for it) ---
$sidSS = cat_session_id($today);
$r = http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'session_add', 'session_date' => $today]);
check(str_contains($r['location'], "view=attend&session=$sidSS"), 'Teacher opens attendance for today\'s date');
$r = http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'session_add', 'session_date' => date('Y-m-d', strtotime('+7 days'))]);
check(!str_contains($r['location'], 'view=attend&session='), 'Attendance cannot be opened for a future date');
$nextSS = cat_next_lesson($P($progSS), date('Y-m-d', strtotime('+1 day')));
check(str_contains(http('teacher', "catechesis-teach.php?program=$progSS&view=sessions")['body'], date('l, j F Y', strtotime($nextSS))), 'Class dates list the next dates of the schedule');
$sidOther = 20261399;   // not a date
check(cat_session_find($pdo, $progSS, $sidOther) === null && cat_session_find($pdo, $progSS, $sidSS)['session_date'] === $today, 'A class date id is the date itself; impossible dates are refused');
$r = http('teacher', "catechesis-teach.php?program=$progOther", ['csrf' => $tT, 'action' => 'session_add', 'session_date' => $today]);
check(!str_contains($r['location'], "program=$progOther&view=attend"), 'Teacher cannot open attendance in a program they do not teach');

// --- Manual attendance, corrections, IDOR ---
$save = fn(array $marks) => http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'attendance_save', 'session_id' => $sidSS, 'mark' => $marks]);
$save([$eAdultSS => [0 => 'present'], $eChildSS => [0 => 'excused'], $eOther => [0 => 'present']]);
check(one($pdo, 'SELECT status FROM ' . ATT . ' enrolment_id = ? AND session_date = ?', [$eAdultSS, $today]) === 'present'
    && one($pdo, 'SELECT status FROM ' . ATT . ' enrolment_id = ? AND session_date = ?', [$eChildSS, $today]) === 'excused', 'Teacher records Present and Excused manually');
check(one($pdo, 'SELECT 1 FROM ' . ATT . ' enrolment_id = ?', [$eOther]) === false, 'IDOR: a student of another program sent in the form is ignored');
check((int)one($pdo, 'SELECT attendance FROM catechesis_enrolments WHERE enrolment_id = ?', [$eAdultSS]) === 1 && (int)one($pdo, 'SELECT attendance FROM catechesis_enrolments WHERE enrolment_id = ?', [$eChildSS]) === 0, 'Lessons attended counts Present only');
$save([$eAdultSS => [0 => 'absent'], $eChildSS => [0 => 'excused']]);
check(one($pdo, "SELECT CONCAT(old_status, '>', new_status, ':', actor_type, ':', actor_id) FROM " . LOG . " enrolment_id = ? ORDER BY record_id DESC LIMIT 1", [$eAdultSS]) === "present>absent:user:$tFull", 'Correction logged with old value, new value and the teacher who made it');
check((int)one($pdo, 'SELECT COUNT(*) FROM ' . ATT . ' enrolment_id = ? AND session_date = ?', [$eAdultSS, $today]) === 1, 'Still one mark per student per session (no duplicates)');
check(str_contains(http('teacher', "catechesis-teach.php?program=$progSS&view=history")['body'], 'Changes and corrections'), 'Attendance history shows the change log');

// --- Student QR scanning ---
$scan = fn(string $code, int $sid = 0) => js(http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'scan', 'session_id' => $sid ?: $sidSS, 'code' => $code]));
$d = $scan('CATQR:' . $tok);
check(($d['ok'] ?? false) && !$d['already'] && $d['name'] === 'Adam Adult' && $d['corrected'] === 'absent' && ($d['eid'] ?? 0) === $eAdultSS, 'Scanning the student\'s QR marks them present (correcting the earlier absent) and names the row to tick');
check(($scan('CATQR:' . $tok)['already'] ?? false) === true, 'Scanning the same QR again: "already present", no duplicate');
$otherTok = cat_enrolment_qr($pdo, $eOther);
$d = $scan('CATQR:' . $otherTok);
check(($d['ok'] ?? true) === false && !str_contains(json_encode($d), 'Olivia'), 'A QR from another class is rejected without revealing who it belongs to');
check(($scan('not a code')['ok'] ?? true) === false, 'Garbage codes are rejected');
check(($scan('CATQR:' . $tok, $sidOther)['ok'] ?? true) === false, 'Scanning into an impossible class date is refused');

// --- View-only teacher ---
$tV = csrf_of(http('viewer', "catechesis-teach.php?program=$progSS&view=attend")['body']);
check($tV !== '', 'View-only teacher has a valid session token (so the refusals below are real permission checks)');
check(http('viewer', "catechesis-teach.php?program=$progSS&view=students")['code'] === 200, 'View-only teacher can see the class');
http('viewer', "catechesis-teach.php?program=$progSS", ['csrf' => $tV, 'action' => 'attendance_save', 'session_id' => $sidSS, 'mark' => [$eChildSS => [0 => 'present']]]);
check(one($pdo, 'SELECT status FROM ' . ATT . ' enrolment_id = ? AND session_date = ?', [$eChildSS, $today]) === 'excused', 'View-only teacher cannot record attendance');
$r = http('viewer', "catechesis-teach.php?program=$progSS", ['csrf' => $tV, 'action' => 'session_add', 'session_date' => $today]);
check(!str_contains($r['location'], 'view=attend&session='), 'View-only teacher cannot open attendance for another date');
http('viewer', "catechesis-teach.php?program=$progSS", ['csrf' => $tV, 'action' => 'progress_status', 'eid' => $eAdultSS, 'status' => 'completed']);
check(one($pdo, 'SELECT status FROM catechesis_enrolments WHERE enrolment_id = ?', [$eAdultSS]) === 'active', 'View-only teacher cannot update progress');

// --- Progress ---
http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'progress_lesson', 'eid' => $eAdultSS, 'lesson_id' => $lessonSS, 'done' => '1']);
check((bool)one($pdo, 'SELECT 1 FROM catechesis_lesson_progress WHERE enrolment_id = ? AND lesson_id = ?', [$eAdultSS, $lessonSS]), 'Teacher ticks a lesson done for a student');
http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'progress_lesson', 'eid' => $eAdultSS, 'lesson_id' => $lessonOther, 'done' => '1']);
check(!one($pdo, 'SELECT 1 FROM catechesis_lesson_progress WHERE lesson_id = ?', [$lessonOther]), 'IDOR: a lesson of another program is refused');
http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'progress_status', 'eid' => $eOther, 'status' => 'completed']);
check(one($pdo, 'SELECT status FROM catechesis_enrolments WHERE enrolment_id = ?', [$eOther]) === 'active', 'IDOR: cannot change the status of another program\'s student');
http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'progress_status', 'eid' => $eAdultSS, 'status' => 'dropped']);
check(one($pdo, 'SELECT status FROM catechesis_enrolments WHERE enrolment_id = ?', [$eAdultSS]) === 'active', 'Teacher cannot drop a student (only "completed" / "in progress")');
http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'progress_status', 'eid' => $eAdultSS, 'status' => 'completed']);
check(one($pdo, 'SELECT status FROM catechesis_enrolments WHERE enrolment_id = ?', [$eAdultSS]) === 'completed', 'Teacher marks the course completed');
$pdo->prepare("UPDATE catechesis_enrolments SET status = 'active' WHERE enrolment_id = ?")->execute([$eAdultSS]);

// --- Couples (Pre-Marriage) ---
$sidC = cat_session_id($today);
http('teacher', "catechesis-teach.php?program=$progCouple", ['csrf' => $tT, 'action' => 'partner_name', 'eid' => $eCouple, 'partner_name' => 'Bella Bride']);
check(one($pdo, "SELECT JSON_UNQUOTE(JSON_EXTRACT(details, '$.partner_name')) FROM catechesis_enrolments WHERE enrolment_id = ?", [$eCouple]) === 'Bella Bride'
    && one($pdo, "SELECT JSON_UNQUOTE(JSON_EXTRACT(details, '$.full_name')) FROM catechesis_enrolments WHERE enrolment_id = ?", [$eCouple]) === 'Gary Groom', 'Facilitator records the partner\'s name (kept in the enrolment details, the rest untouched)');
http('teacher', "catechesis-teach.php?program=$progCouple", ['csrf' => $tT, 'action' => 'attendance_save', 'session_id' => $sidC, 'mark' => [$eCouple => [0 => 'present', 1 => 'absent']]]);
check((int)one($pdo, 'SELECT COUNT(*) FROM ' . ATT . ' enrolment_id = ?', [$eCouple]) === 2 && (int)one($pdo, 'SELECT attendance FROM catechesis_enrolments WHERE enrolment_id = ?', [$eCouple]) === 0, 'Each partner is recorded separately; the session only counts when both attend');
http('teacher', "catechesis-teach.php?program=$progCouple", ['csrf' => $tT, 'action' => 'attendance_save', 'session_id' => $sidC, 'mark' => [$eCouple => [0 => 'present', 1 => 'present']]]);
check((int)one($pdo, 'SELECT attendance FROM catechesis_enrolments WHERE enrolment_id = ?', [$eCouple]) === 1, 'Facilitator verifies both present: completion progress goes up');
check(str_contains(http('teacher', "catechesis-teach.php?program=$progCouple&view=progress")['body'], 'sessions attended by both partners'), 'Progress shows completion for the couple');

// --- Session QR (Bible Study) ---
$sidB = cat_session_id($today);
http('teacher', "catechesis-teach.php?program=$progSS", ['csrf' => $tT, 'action' => 'checkin_open', 'session_id' => $sidSS]);
check(one($pdo, 'SELECT checkin_token FROM catechesis_programs WHERE program_id = ?', [$progSS]) === null, 'Session check-in cannot be opened for a "student QR" program');
http('teacher', "catechesis-teach.php?program=$progBible", ['csrf' => $tT, 'action' => 'checkin_open', 'session_id' => $sidB, 'minutes' => 30]);
$stok = (string)one($pdo, 'SELECT checkin_token FROM catechesis_programs WHERE program_id = ?', [$progBible]);
check((bool)preg_match('/^[a-f0-9]{32}$/', $stok) && abs(strtotime((string)one($pdo, 'SELECT checkin_expires FROM catechesis_programs WHERE program_id = ?', [$progBible])) - time() - 1800) < 60, 'Teacher opens a 30-minute check-in with a random 128-bit code');
check(str_contains(http('teacher', "catechesis-teach.php?program=$progBible&view=attend&session=$sidB")['body'], 'catechesis-checkin.php?p=' . $progBible . '&amp;t=' . $stok), 'The page shows the session QR');

login('adult', 'user', 'zztest.cat.adult@example.com');
login('parent', 'user', 'zztest.cat.parent@example.com');
login('plain', 'user', 'zztest.cat.plain@example.com');
$url = "catechesis-checkin.php?p=$progBible&t=$stok";
$r = http('adult', $url);
check(str_contains($r['body'], 'Check me in as Adam Adult'), 'Enrolled adult opens the link and is asked to confirm');
check(one($pdo, 'SELECT 1 FROM ' . ATT . ' enrolment_id = ?', [$eAdultBib]) === false, 'Opening the link alone records nothing');
http('adult', 'catechesis-checkin.php', ['p' => $progBible, 't' => $stok]);
check(one($pdo, 'SELECT 1 FROM ' . ATT . ' enrolment_id = ?', [$eAdultBib]) === false, 'Check-in without the CSRF token records nothing');
http('adult', 'catechesis-checkin.php', ['csrf' => csrf_of($r['body']), 'p' => $progBible, 't' => $stok]);
check(one($pdo, 'SELECT CONCAT(status, ":", method) FROM ' . ATT . ' enrolment_id = ?', [$eAdultBib]) === 'present:qr_session', 'Adult checks in: present, by session QR');
http('adult', 'catechesis-checkin.php', ['csrf' => csrf_of($r['body']), 'p' => $progBible, 't' => $stok]);
check((int)one($pdo, 'SELECT COUNT(*) FROM ' . ATT . ' enrolment_id = ?', [$eAdultBib]) === 1 && str_contains(http('adult', $url)['body'], 'Already checked in'), 'Checking in twice changes nothing');
check(str_contains(http('parent', $url)['body'], 'Your teacher will mark you') && one($pdo, 'SELECT 1 FROM ' . ATT . ' enrolment_id = ?', [$eChildBib]) === false, 'Safeguarding: an under-18 enrolment cannot self check-in');
check(str_contains(http('plain', $url)['body'], 'Not enrolled'), 'Someone not enrolled cannot check in');
check(str_contains(http('adult', "catechesis-checkin.php?p=$progBible&t=" . str_repeat('0', 32))['body'], 'not open'), 'A wrong code is refused');
$pdo->prepare('UPDATE catechesis_programs SET checkin_expires = NOW() - INTERVAL 1 MINUTE WHERE program_id = ?')->execute([$progBible]);
check(str_contains(http('adult', $url)['body'], 'not open'), 'An expired code is refused');
$pdo->prepare('UPDATE catechesis_programs SET checkin_expires = NOW() + INTERVAL 10 MINUTE WHERE program_id = ?')->execute([$progBible]);
http('teacher', "catechesis-teach.php?program=$progBible", ['csrf' => $tT, 'action' => 'checkin_close', 'session_id' => $sidB]);
check(str_contains(http('adult', $url)['body'], 'not open'), 'After the teacher closes check-in the code stops working');
for ($i = 0; $i < 12; $i++) http('plain', "catechesis-checkin.php?p=$progBible&t=" . bin2hex(random_bytes(16)));
check(str_contains(http('plain', $url)['body'], 'Too many attempts'), 'Repeated wrong codes are rate-limited');

// --- Student's own QR ---
$r = http('adult', "catechesis-pass.php?enrolment=$eAdultSS");
check($r['code'] === 200 && str_contains($r['body'], 'data-qr="CATQR:' . $tok . '"'), 'Student sees their own class QR (token only, no personal data in the code)');
check(http('plain', "catechesis-pass.php?enrolment=$eAdultSS")['code'] === 302, 'Nobody else can open that QR');

// --- Dashboard ---
check(str_contains(($h = http('teacher', 'index.php')['body']), 'My teaching programs') && str_contains($h, 'ZZTEST Sunday School'), 'Teacher\'s home dashboard lists "My teaching programs"');
$c = http('teacher', 'catechesis.php')['body'];
check(str_contains($c, 'My Teaching Programs') && str_contains($c, 'Manage program'), 'Catechesis page shows the teaching program cards');
check(!str_contains(http('plain', 'index.php')['body'], 'My teaching programs'), 'An ordinary user does not see the section');

// --- Lesson materials by teachers ---
$lessonCount = fn() => (int)one($pdo, 'SELECT COUNT(*) FROM catechesis_lessons WHERE program_id = ?', [$progSS]);
$pdf = sys_get_temp_dir() . '/zz-handout.pdf';
file_put_contents($pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
$fake = sys_get_temp_dir() . '/zz-fake.pdf';
file_put_contents($fake, "<?php echo 'not a pdf'; ?>");
$lessonPost = fn(string $title, array $extra = []) => $extra + ['csrf' => $tT, 'action' => 'save_lesson', 'program' => $progSS, 'lesson' => 'new', 'title' => $title, 'body' => 'Read chapter 1.'];

$r = http('teacher', "catechesis-lessons.php?program=$progSS");
check($r['code'] === 200 && str_contains($r['body'], 'ask the parish office'), 'Teacher without the lesson permission can read the materials page (view only)');
$n = $lessonCount();
http('teacher', "catechesis-lessons.php?program=$progSS", $lessonPost('Sneaky lesson'));
check($lessonCount() === $n, 'Teacher without the permission cannot add a lesson (hand-made POST refused)');
http('adminA', "catechesis-teachers.php?program=$progSS", ['csrf' => $tA, 'action' => 'update', 'user_id' => $tFull, 'role_label' => 'teacher', 'perm' => $all + ['can_manage_lessons' => 1]]);
check((int)cat_teacher_row($pdo, $progSS, $tFull)['can_manage_lessons'] === 1, 'Church Admin grants "Manage lesson materials"');
check(str_contains(http('teacher', "catechesis-lessons.php?program=$progSS")['body'], 'Add lesson'), 'The permission applies on the teacher\'s next request');

http('teacher', "catechesis-lessons.php?program=$progSS", $lessonPost('Teacher handout', ['is_published' => '']), ['file' => [$pdf, 'Week 1 handout.pdf']]);
$tl = $pdo->query("SELECT * FROM catechesis_lessons WHERE title = 'Teacher handout'")->fetch();
check($tl && $tl['created_by_type'] === 'user' && (int)$tl['created_by_id'] === $tFull && cat_lesson_path($tl['file']) && $tl['file_name'] === 'Week 1 handout.pdf', 'Teacher uploads a lesson with a PDF handout (stored privately, recorded as theirs)');
check(!str_contains((string)$tl['file'], 'Week'), 'The stored file gets a random name, not the uploaded one');
$n = $lessonCount();
$r = http('teacher', "catechesis-lessons.php?program=$progSS", $lessonPost('Fake file'), ['file' => [$fake, 'notes.pdf']]);
check($lessonCount() === $n && str_contains($r['body'], 'Please choose a PDF'), 'A file that only pretends to be a PDF is rejected');
check(http('teacher', "catechesis-lesson-file.php?id={$tl['lesson_id']}")['code'] === 200, 'Teacher can open their draft handout');
check(http('adult', "catechesis-lesson-file.php?id={$tl['lesson_id']}")['code'] === 404, 'Students cannot open a draft handout');
http('teacher', "catechesis-lessons.php?program=$progSS", ['csrf' => $tT, 'action' => 'publish', 'program' => $progSS, 'lid' => $tl['lesson_id']]);
check(http('adult', "catechesis-lesson-file.php?id={$tl['lesson_id']}")['code'] === 200, 'Teacher publishes it: enrolled students can download the handout');
check(http('plain', "catechesis-lesson-file.php?id={$tl['lesson_id']}")['code'] === 404, 'Someone not in the class still cannot download it');
check(http('teacher', "catechesis-learn.php?program=$progSS")['code'] === 200, 'Teacher can "Preview as student"');

http('teacher', "catechesis-lessons.php?program=$progSS", ['csrf' => $tT, 'action' => 'delete_lesson', 'program' => $progSS, 'lid' => $lessonSS]);
check((bool)one($pdo, 'SELECT 1 FROM catechesis_lessons WHERE lesson_id = ?', [$lessonSS]), 'Teacher cannot delete a lesson the parish office added');
http('teacher', "catechesis-lessons.php?program=$progSS", $lessonPost('Hijack', ['lesson' => $lessonOther, 'title' => 'Hijacked title']));
check(one($pdo, 'SELECT title FROM catechesis_lessons WHERE lesson_id = ?', [$lessonOther]) === 'Other lesson', 'IDOR: another program\'s lesson cannot be edited through this program');
$pdo->prepare("DELETE FROM catechesis_lessons WHERE title = 'Hijacked title'")->execute();
$n = (int)one($pdo, 'SELECT COUNT(*) FROM catechesis_lessons WHERE program_id = ?', [$progOther]);
http('teacher', "catechesis-lessons.php?program=$progOther", $lessonPost('Wrong class', ['program' => $progOther]));
check((int)one($pdo, 'SELECT COUNT(*) FROM catechesis_lessons WHERE program_id = ?', [$progOther]) === $n && http('teacher', "catechesis-lessons.php?program=$progOther")['code'] === 302, 'Teacher cannot open or add lessons in a program they do not teach');
$tV2 = csrf_of(http('viewer', "catechesis-teach.php?program=$progSS&view=attend")['body']);
$n = $lessonCount();
http('viewer', "catechesis-lessons.php?program=$progSS", ['csrf' => $tV2] + $lessonPost('Viewer lesson'));
check($lessonCount() === $n, 'View-only teacher cannot add lessons');
$storedFile = $tl['file'];
http('teacher', "catechesis-lessons.php?program=$progSS", ['csrf' => $tT, 'action' => 'delete_lesson', 'program' => $progSS, 'lid' => $tl['lesson_id']]);
clearstatcache();   // this test process checked the file earlier; PHP would otherwise answer from its stat cache
check(!one($pdo, 'SELECT 1 FROM catechesis_lessons WHERE lesson_id = ?', [$tl['lesson_id']]) && !cat_lesson_path($storedFile), 'Teacher deletes their own lesson, and its handout file is removed');
@unlink($pdf); @unlink($fake);

// --- The existing Church Admin attendance screen still works (regression) ---
$yday = date('Y-m-d', strtotime('-1 day'));
$tA = csrf_of(http('adminA', "catechesis-manage.php?program=$progSS&attend=1")['body']) ?: $tA;
http('adminA', "catechesis-manage.php?program=$progSS&attend=1", ['csrf' => $tA, 'action' => 'class_attendance', 'program' => $progSS, 'date' => $yday, 'mark' => [$eChildSS => 'present']]);
check(one($pdo, 'SELECT CONCAT(status, ":", person, ":", actor_type) FROM ' . ATT . ' enrolment_id = ? AND session_date = ?', [$eChildSS, $yday]) === 'present:0:admin', 'Catechesis Management "Take Attendance" still records (student row, by admin)');
check((int)one($pdo, "SELECT COUNT(*) FROM " . LOG . " enrolment_id = ? AND session_date = ? AND actor_type = 'admin' AND actor_id = ?", [$eChildSS, $yday, $adminA]) === 1, '...and is now in the audit trail too');
http('adminA', "catechesis-manage.php?program=$progSS", ['csrf' => $tA, 'action' => 'attendance', 'program' => $progSS, 'eid' => $eChildSS, 'date' => $yday, 'mark' => 'remove']);
check(one($pdo, 'SELECT 1 FROM ' . ATT . ' enrolment_id = ? AND session_date = ?', [$eChildSS, $yday]) === false, 'Removing a mark from Catechesis Management still works');

// --- Revoke ---
http('adminA', "catechesis-teachers.php?program=$progSS", ['csrf' => $tA, 'action' => 'revoke', 'user_id' => $tFull]);
check(!cat_teacher_row($pdo, $progSS, $tFull) && (int)one($pdo, 'SELECT COUNT(*) FROM catechesis_teachers WHERE program_id = ? AND user_id = ? AND revoked_at IS NOT NULL', [$progSS, $tFull]) === 1, 'Church Admin revokes; the record is kept with revoked_at');
check(http('teacher', "catechesis-teach.php?program=$progSS")['code'] === 302, 'Revoked teacher is turned away on the very next request');
check(http('teacher', "catechesis-lessons.php?program=$progSS")['code'] === 302, 'Revoked teacher loses the lesson materials too');
check(($scan('CATQR:' . $tok)['ok'] ?? true) === false, 'Revoked teacher can no longer scan');
$save([$eAdultSS => [0 => 'excused']]);
check(one($pdo, 'SELECT status FROM ' . ATT . ' enrolment_id = ? AND session_date = ?', [$eAdultSS, $today]) === 'present', 'Revoked teacher can no longer change attendance');
check(!str_contains(http('teacher', 'index.php')['body'], 'ZZTEST Sunday School'), 'The program leaves the revoked teacher\'s dashboard');
check(http('teacher', "catechesis-teach.php?program=$progBible")['code'] === 200, 'Their other assignments are untouched');

finish();
