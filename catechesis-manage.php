<?php
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/church_helpers.php';
require __DIR__ . '/includes/sacrament_helpers.php';
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/catechesis_helpers.php';
require __DIR__ . '/includes/report_tools.php';
require __DIR__ . '/includes/user_mail.php';
require __DIR__ . '/includes/catechesis_access.php';   // teacher counts and links

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Church Admins manage the programs of their church; the Super Admin views every church (view only).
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
$flash = $_SESSION['catechesis_flash'] ?? null;
unset($_SESSION['catechesis_flash']);

$churches = $pdo->query('SELECT church_info_id, church_name, church_email FROM church_info ORDER BY church_name')->fetchAll();
$byId = array_column($churches, null, 'church_info_id');
$programId = (int)($_GET['program'] ?? $_POST['program'] ?? 0);

// ---- Which church? A program decides it (and is checked); otherwise the admin's own church / the Super Admin's choice. --------
// The Super Admin has no home parish, so with no ?church= given yet they start at "All churches" (a cross-parish
// statistics view) rather than pick_church_id()'s usual fallback (the first church) — that fallback is right for
// the single-church pages that share it, but would silently hide every other parish's programs here.
$program = null;
if ($programId) {
    $stmt = $pdo->prepare('SELECT * FROM catechesis_programs WHERE program_id = ?');
    $stmt->execute([$programId]);
    $program = $stmt->fetch();
    // Super Admin: any church. Church Admin: only their own church's programs.
    if (!$program || !can_manage_church($pdo, (int)$program['church_id'])) {
        header('Location: catechesis-manage.php');
        exit;
    }
    $churchId = (int)$program['church_id'];
} elseif (!$isSuper) {
    $churchId = pick_church_id($pdo, $byId, 0);   // a Church Admin's own church, never from the request
    if (!can_manage_church($pdo, $churchId)) {
        header('Location: ' . $dashboard);
        exit;
    }
} elseif (array_key_exists('church', $_GET) && (string)$_GET['church'] !== '0') {
    $churchId = pick_church_id($pdo, $byId, (int)$_GET['church']);
} else {
    $churchId = 0;   // "All churches": the Super Admin's cross-parish statistics view
}
$church = $churchId ? $byId[$churchId] : null;
$canEdit = !$isSuper;   // the Super Admin monitors; the Church Admin manages

function refuse_super(bool $isSuper): void
{
    if ($isSuper) {
        $_SESSION['catechesis_flash'] = 'The Super Admin can view catechesis but not change it.';
        header('Location: catechesis-manage.php');
        exit;
    }
}

// ---- POST: delete a program ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_program') {
    refuse_super($isSuper);
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '') || !$program) {
        $_SESSION['catechesis_flash'] = 'That program could not be deleted.';
    } else {
        // the students' documents go with their enrolments
        $stmt = $pdo->prepare('SELECT files FROM catechesis_enrolments WHERE program_id = ?');
        $stmt->execute([$programId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) foreach ((json_decode((string)$json, true) ?: []) as $file) sx_delete_doc($file);
        foreach (cat_lessons($pdo, $programId, true) as $l) cat_lesson_delete_file($l['file']);   // and the lesson handouts
        $pdo->prepare('DELETE FROM catechesis_programs WHERE program_id = ?')->execute([$programId]);
        cat_delete_photo($program['photo'] ?? null);
        $_SESSION['catechesis_flash'] = $program['title'] . ' was deleted.';
    }
    header('Location: catechesis-manage.php');
    exit;
}

// ---- One program: enrolments -----------------------------------------------------------------------------
if ($program) {
    $error = '';
    // update one enrolment (attendance +/-, or status)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['attendance', 'set_status'], true)) {
        refuse_super($isSuper);
        $stmt = $pdo->prepare("SELECT en.enrolment_id, en.attendance, en.status, u.user_name, u.user_email FROM catechesis_enrolments en JOIN user u ON u.user_id = en.user_id WHERE en.enrolment_id = ? AND en.program_id = ? AND en.status <> 'draft'");
        $stmt->execute([(int)($_POST['eid'] ?? 0), $programId]);
        $row = $stmt->fetch();   // the enrolment must belong to THIS program (and so to this church)
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '') || !$row) {
            $error = 'That enrolment could not be updated.';
        } elseif ($_POST['action'] === 'attendance') {
            // one lesson date for one student: present, absent, or take the mark off again
            $day = (string)($_POST['date'] ?? '');
            $mark = (string)($_POST['mark'] ?? '');
            $dt = DateTime::createFromFormat('Y-m-d', $day);
            if (!$dt || $dt->format('Y-m-d') !== $day || $day > date('Y-m-d') || $day < '2000-01-01') {
                $error = 'Choose the date of the lesson (today or earlier).';
            } elseif (!in_array($mark, ['present', 'absent', 'remove'], true)) {
                $error = 'Choose Present or Absent.';
            } else {
                $chk = $pdo->prepare("SELECT status FROM catechesis_attendance_records WHERE record_type = 'attendance' AND enrolment_id = ? AND session_date = ? AND person = 0");
                $chk->execute([(int)$row['enrolment_id'], $day]);
                if ($mark === 'present' && $chk->fetchColumn() !== 'present' && (int)$row['attendance'] >= (int)$program['total_sessions']) {
                    $error = 'This student has already attended all ' . (int)$program['total_sessions'] . ' lessons of the program.';
                } else {
                    cat_attendance_mark($pdo, (int)$row['enrolment_id'], $day, $mark, (int)$_SESSION['user_id']);
                }
            }
        } elseif (in_array($_POST['status'] ?? '', ['active', 'completed', 'dropped'], true)) {
            $pdo->prepare('UPDATE catechesis_enrolments SET status = ? WHERE enrolment_id = ?')->execute([$_POST['status'], (int)$row['enrolment_id']]);
            if ($_POST['status'] !== $row['status']) {   // tell the student
                $sent = send_status_email($pdo, (int)$program['church_id'], $row['user_email'], $row['user_name'],
                    $program['title'] . ($program['term_label'] ? ' ' . $program['term_label'] : '') . ' enrolment', 'ENR-' . str_pad((string)$row['enrolment_id'], 5, '0', STR_PAD_LEFT),
                    cat_status($_POST['status'])[0], null, 'catechesis.php');
                $_SESSION['catechesis_flash'] = $row['user_name'] . ' is now "' . cat_status($_POST['status'])[0] . '".'
                    . ($sent ? ' They have been emailed at ' . $row['user_email'] . '.' : ' The email to them could not be sent.');
            }
        }
        if (!$error) {
            header('Location: catechesis-manage.php?program=' . $programId . '#e' . (int)$row['enrolment_id']);
            exit;
        }
    }

    // Notes (Church Admin): a short standing update for enrolled parishioners (next lesson changes, venue moves, etc.)
    $notesError = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_notes') {
        refuse_super($isSuper);
        $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 1000);
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
            $notesError = 'Your session expired. Please try again.';
        } else {
            $pdo->prepare('UPDATE catechesis_programs SET notes = ?, notes_updated_at = ? WHERE program_id = ?')
                ->execute([$notes !== '' ? $notes : null, $notes !== '' ? date('Y-m-d H:i:s') : null, $programId]);
            $_SESSION['catechesis_flash'] = $notes !== '' ? 'Note saved. Enrolled parishioners will see it on the program.' : 'Note cleared.';
            header('Location: catechesis-manage.php?program=' . $programId . '#notes');
            exit;
        }
    }

    // Broadcast (Church Admin): one email to every active student, sent by the site (each student separately,
    // so nobody sees the other addresses)
    $broadcast = !empty($_GET['broadcast']) && $canEdit;
    $bSubject = '';
    $bMessage = '';
    $bError = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'broadcast') {
        refuse_super($isSuper);
        $broadcast = true;
        $bSubject = mb_substr(trim((string)($_POST['subject'] ?? '')), 0, 150);
        $bMessage = mb_substr(trim(str_replace("\r\n", "\n", (string)($_POST['message'] ?? ''))), 0, 3000);
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) $bError = 'Your session expired. Please try again.';
        elseif ($bSubject === '' || $bMessage === '') $bError = 'Please write a subject and a message.';
        else {
            $stmt = $pdo->prepare("SELECT DISTINCT u.user_email FROM catechesis_enrolments en JOIN user u ON u.user_id = en.user_id WHERE en.program_id = ? AND en.status = 'active'");
            $stmt->execute([$programId]);
            $to = array_values(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN), fn($m) => filter_var($m, FILTER_VALIDATE_EMAIL)));
            $bName = $program['title'] . ($program['term_label'] ? ' ' . $program['term_label'] : '');
            $sent = 0;
            foreach ($to as $i => $address) {
                if (send_plain_email($address, $bSubject, $bMessage . "\n\n-- \n" . $bName . "\n" . $church['church_name'] . "\n", $church)) $sent++;
                elseif ($i === 0) break;   // the very first one failed: the mail account is not working, do not try the rest
            }
            if (!$to) $bError = 'There are no active students with an email address to send to.';
            elseif ($sent === 0) $bError = 'The message could not be sent just now. Please try again in a moment.';
            else {
                $_SESSION['catechesis_flash'] = 'Your message was emailed to ' . $sent . ($sent === 1 ? ' student.' : ' students.')
                    . ($sent < count($to) ? ' ' . (count($to) - $sent) . ' could not be reached.' : '');
                header('Location: catechesis-manage.php?program=' . $programId);
                exit;
            }
        }
    }

    // Take Attendance (Church Admin): the whole class for one lesson date, each active student present / absent / not marked
    $attend = !empty($_GET['attend']) && $canEdit;
    $attendDate = (string)($_GET['date'] ?? $_POST['date'] ?? date('Y-m-d'));
    $attendDt = DateTime::createFromFormat('Y-m-d', $attendDate);
    $attendDateOk = $attendDt && $attendDt->format('Y-m-d') === $attendDate && $attendDate <= date('Y-m-d') && $attendDate >= '2000-01-01';
    if (!$attendDateOk && $_SERVER['REQUEST_METHOD'] !== 'POST') $attendDate = date('Y-m-d');
    $attendError = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'class_attendance') {
        refuse_super($isSuper);
        $attend = true;
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) $attendError = 'Your session expired. Please try again.';
        elseif (!$attendDateOk) $attendError = 'Choose the date of the lesson (today or earlier).';
        else {
            // only this program's active students, never ids taken on trust from the form
            $stmt = $pdo->prepare("SELECT en.enrolment_id, en.attendance, a.status AS marked
                                     FROM catechesis_enrolments en
                                LEFT JOIN catechesis_attendance_records a ON a.record_type = 'attendance' AND a.enrolment_id = en.enrolment_id AND a.session_date = ? AND a.person = 0
                                    WHERE en.program_id = ? AND en.status = 'active'");
            $stmt->execute([$attendDate, $programId]);
            $sent = is_array($_POST['mark'] ?? null) ? $_POST['mark'] : [];
            $nPresent = $nAbsent = $nFull = 0;
            foreach ($stmt->fetchAll() as $row) {
                $eid = (int)$row['enrolment_id'];
                $mark = (string)($sent[$eid] ?? '');
                if ($mark === 'present' && $row['marked'] !== 'present' && (int)$row['attendance'] >= (int)$program['total_sessions']) { $nFull++; continue; }
                if ($mark === 'present' || $mark === 'absent') {
                    cat_attendance_mark($pdo, $eid, $attendDate, $mark, (int)$_SESSION['user_id']);
                    $mark === 'present' ? $nPresent++ : $nAbsent++;
                } elseif ($row['marked'] !== null) {
                    cat_attendance_mark($pdo, $eid, $attendDate, 'remove', (int)$_SESSION['user_id']);
                }
            }
            $_SESSION['catechesis_flash'] = 'Attendance saved for ' . date('j F Y', strtotime($attendDate)) . ': ' . $nPresent . ' present, ' . $nAbsent . ' absent.'
                . ($nFull ? ' ' . $nFull . ($nFull === 1 ? ' student has' : ' students have') . ' already attended every lesson and ' . ($nFull === 1 ? 'was' : 'were') . ' not marked.' : '');
            header('Location: catechesis-manage.php?program=' . $programId . '&attend=1&date=' . $attendDate . '#attend');
            exit;
        }
    }

    $stmt = $pdo->prepare(
        "SELECT en.*, u.user_name, u.user_email, u.user_phone
           FROM catechesis_enrolments en JOIN user u ON u.user_id = en.user_id
          WHERE en.program_id = ? AND en.status <> 'draft'
          ORDER BY FIELD(en.status, 'active', 'completed', 'dropped'), u.user_name"
    );
    $stmt->execute([$programId]);
    $enrolments = $stmt->fetchAll();
    $total = (int)$program['total_sessions'];
    $attRows = cat_attendance_rows($pdo, array_column($enrolments, 'enrolment_id'));   // the dated present / absent marks
    $lessons = cat_lessons($pdo, $programId);                                           // published lesson materials
    $lessonsDone = cat_lessons_done($pdo, array_column($enrolments, 'enrolment_id'));

    // Export List: a spreadsheet of the enrolments (both admins)
    if (!empty($_GET['export'])) {
        $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;   // no formulas from typed text
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="enrolments-' . $programId . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Name', 'Email', 'Phone', 'Status', 'Lessons attended', 'Total lessons', 'Progress %', 'Joined', 'Dates present', 'Dates absent']);
        foreach ($enrolments as $r) {
            $marks = $attRows[(int)$r['enrolment_id']] ?? [];
            $days = fn(string $st) => implode('; ', array_reverse(array_column(array_filter($marks, fn($m) => $m['status'] === $st), 'session_date')));
            fputcsv($out, [$safe($r['user_name']), $safe($r['user_email']), $safe($r['user_phone']), cat_status($r['status'])[0], $r['attendance'], $total, cat_progress((int)$r['attendance'], $total, $r['status']), $r['joined_at'] ? date('Y-m-d', strtotime($r['joined_at'])) : '', $days('present'), $days('absent')]);
        }
        fclose($out);
        exit;
    }

    $activeCount = 0;
    $progSum = 0;
    $progN = 0;
    foreach ($enrolments as $r) {
        if ($r['status'] === 'active') $activeCount++;
        if ($r['status'] !== 'dropped') { $progSum += cat_progress((int)$r['attendance'], $total, $r['status']); $progN++; }
    }
    $avg = $progN ? (int)round($progSum / $progN) : 0;

    $pageTitle = 'Program Overview';
    $activeNav = 'services';
    include __DIR__ . '/includes/header.php';

    // Figures for the summary strip
    $byStatus = array_count_values(array_column($enrolments, 'status'));
    $allPresent = $allAbsent = 0;
    foreach ($enrolments as $r) {
        [$p, $a] = cat_attendance_counts($attRows[(int)$r['enrolment_id']] ?? []);
        $allPresent += $p + cat_undated($r, $p);
        $allAbsent += $a;
    }
    $attRate = $allPresent + $allAbsent ? (int)round($allPresent / ($allPresent + $allAbsent) * 100) : null;
    $nextLesson = cat_next_lesson($program);
    $teachers = cat_teacher_counts($pdo, [$programId])[$programId] ?? 0;
    $initials = fn(string $n) => mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($n)) ?: [], 0, 2))));
    ?>
    <main class="sx-page cat-page cat-overview cpx">
        <?php back_button('catechesis-manage.php' . ($isSuper ? '?church=' . $churchId : ''), 'Back to programs'); ?>
        <header class="rgx-head cpx-head">
            <span class="cpx-cover" style="<?= e(cat_cover_style($program)) ?>" aria-hidden="true"><?= cat_icon('book', 26) ?></span>
            <div class="rgx-title">
                <span class="rgx-kicker">Program overview &middot; <?= e($program['category']) ?></span>
                <h1><?= e($program['title']) ?><?= $program['term_label'] ? ' <span class="cpx-term">' . e($program['term_label']) . '</span>' : '' ?></h1>
                <p class="rgx-facts">
                    <span><?= cat_icon('calendar', 14) ?> <?= e(cat_schedule_text($program)) ?></span>
                    <?php if (!empty($program['location'])): ?><span><?= cat_icon('pin', 14) ?> <?= e($program['location']) ?></span><?php endif; ?>
                    <span><?= cat_icon('book', 14) ?> <?= $total ?> lessons</span>
                    <?php if (!empty($church['church_name'])): ?><span><?= cat_icon('users', 14) ?> <?= e($church['church_name']) ?></span><?php endif; ?>
                </p>
            </div>
            <div class="cpx-head-tools">
                <?php if ($canEdit): ?>
                    <nav class="rgx-links cax-links no-print" aria-label="Program actions">
                        <a href="catechesis-manage.php?program=<?= $programId ?>&amp;broadcast=1#broadcast"><?= cat_icon('mail', 14) ?> Email students</a>
                        <a href="catechesis-program-form.php?id=<?= $programId ?>"><?= cat_icon('pencil', 14) ?> Edit program</a>
                    </nav>
                <?php endif; ?>
                <?php report_tools('catechesis-manage.php?program=' . $programId . '&export=1', 'Print the enrolment list'); ?>
            </div>
        </header>

        <?php cat_admin_tabs($programId, 'overview', ['overview' => count($enrolments), 'lessons' => count($lessons), 'teachers' => $teachers]); ?>
        <?php if (!$isSuper) cat_today_card(cat_today($pdo, $program), $program, $canEdit); ?>

        <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>
        <?php print_heading('Enrolments: ' . $program['title'] . ($program['term_label'] ? ' ' . $program['term_label'] : ''), $church['church_name'] ?? '', ['Students' => (string)count($enrolments)]); ?>

        <div class="cpx-kpis">
            <div class="cpx-kpi">
                <small>Students</small>
                <b><?= count($enrolments) ?></b>
                <span><?= (int)($byStatus['active'] ?? 0) ?> active &middot; <?= (int)($byStatus['completed'] ?? 0) ?> completed<?= !empty($byStatus['dropped']) ? ' &middot; ' . (int)$byStatus['dropped'] . ' dropped' : '' ?></span>
            </div>
            <div class="cpx-kpi">
                <small>Average progress</small>
                <b><?= $avg ?>%</b>
                <span class="cpx-meter" role="img" aria-label="Average progress <?= $avg ?>%"><i style="width: <?= $avg ?>%"></i></span>
            </div>
            <div class="cpx-kpi">
                <small>Attendance</small>
                <b><?= $attRate === null ? '&mdash;' : $attRate . '%' ?></b>
                <span><?= $allPresent ?> present &middot; <?= $allAbsent ?> absent</span>
            </div>
            <a class="cpx-kpi is-link" href="catechesis-lessons.php?program=<?= $programId ?>">
                <small>Lessons &amp; teachers</small>
                <b><?= count($lessons) ?> <i>lessons</i></b>
                <span><?= $teachers ?> teacher<?= $teachers === 1 ? '' : 's' ?> &middot; <?= $total ?> classes planned</span>
            </a>
        </div>

        <?php if ($broadcast && $canEdit): $bcCount = count(array_unique(array_column(array_filter($enrolments, fn($r) => $r['status'] === 'active' && filter_var($r['user_email'], FILTER_VALIDATE_EMAIL)), 'user_email'))); ?>
            <form method="post" action="catechesis-manage.php?program=<?= $programId ?>#broadcast" class="cat-class cat-bc" id="broadcast">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="broadcast">
                <input type="hidden" name="program" value="<?= $programId ?>">
                <div class="cat-class-head">
                    <h2>Broadcast</h2>
                    <span class="cat-bc-to"><?= cat_icon('mail', 14) ?> Emails <?= $bcCount ?> active <?= $bcCount === 1 ? 'student' : 'students' ?></span>
                </div>
                <?php if ($bError): ?><div class="alert info-alert" role="alert"><?= e($bError) ?></div><?php endif; ?>
                <label for="bc-subject">Subject</label>
                <input type="text" id="bc-subject" name="subject" maxlength="150" value="<?= e($bSubject) ?>" placeholder="e.g. No class this Sunday" required>
                <label for="bc-message">Message</label>
                <textarea id="bc-message" name="message" rows="6" maxlength="3000" required><?= e($bMessage) ?></textarea>
                <p class="cat-bc-note">Each student gets their own email from <?= e($church['church_name']) ?>; they cannot see each other's addresses.</p>
                <div class="cat-bc-actions"><a href="catechesis-manage.php?program=<?= $programId ?>">Cancel</a><button type="submit" class="reg-submit"<?= $bcCount ? '' : ' disabled' ?>>Send Email</button></div>
            </form>
        <?php endif; ?>

        <?php if ($attend && $canEdit): $class = array_values(array_filter($enrolments, fn($r) => $r['status'] === 'active')); ?>
            <section class="cat-class" id="attend" aria-labelledby="attend-title">
                <div class="cat-class-head">
                    <h2 id="attend-title">Take Attendance</h2>
                    <form method="get" action="catechesis-manage.php#attend" class="cat-class-date">
                        <input type="hidden" name="program" value="<?= $programId ?>">
                        <input type="hidden" name="attend" value="1">
                        <label for="attend-date">Lesson date</label>
                        <input type="date" id="attend-date" name="date" value="<?= e($attendDate) ?>" max="<?= e(date('Y-m-d')) ?>" onchange="this.form.submit()" required>
                        <noscript><button type="submit" class="cat-tool">Show</button></noscript>
                    </form>
                </div>
                <?php if ($attendError): ?><div class="alert info-alert" role="alert"><?= e($attendError) ?></div><?php endif; ?>
                <?php if (!$class): ?>
                    <p class="cat-att-empty">There are no active students in this program.</p>
                <?php else: ?>
                    <form method="post" action="catechesis-manage.php?program=<?= $programId ?>&amp;attend=1" class="cat-class-form">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="class_attendance">
                        <input type="hidden" name="program" value="<?= $programId ?>">
                        <input type="hidden" name="date" value="<?= e($attendDate) ?>">
                        <div class="cat-class-bar">
                            <span><?= e(date('l, j F Y', strtotime($attendDate))) ?> &middot; <?= count($class) ?> <?= count($class) === 1 ? 'student' : 'students' ?></span>
                            <span class="cat-class-all"><button type="button" data-all="present">All present</button><button type="button" data-all="absent">All absent</button></span>
                        </div>
                        <ul class="cat-class-list">
                            <?php foreach ($class as $r):
                                $eid = (int)$r['enrolment_id'];
                                $cur = '';
                                foreach ($attRows[$eid] ?? [] as $m) if ($m['session_date'] === $attendDate) $cur = $m['status'];
                                if (is_array($_POST['mark'] ?? null) && isset($_POST['mark'][$eid])) $cur = (string)$_POST['mark'][$eid];
                            ?>
                                <li>
                                    <span class="cat-class-name"><?= e($r['user_name']) ?></span>
                                    <span class="cat-class-pick" role="radiogroup" aria-label="Attendance of <?= e($r['user_name']) ?>">
                                        <label class="is-present"><input type="radio" name="mark[<?= $eid ?>]" value="present" <?= $cur === 'present' ? 'checked' : '' ?>><span>Present</span></label>
                                        <label class="is-absent"><input type="radio" name="mark[<?= $eid ?>]" value="absent" <?= $cur === 'absent' ? 'checked' : '' ?>><span>Absent</span></label>
                                        <label class="is-none"><input type="radio" name="mark[<?= $eid ?>]" value="" <?= $cur === '' ? 'checked' : '' ?>><span>Not marked</span></label>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <div class="cat-bc-actions"><a href="catechesis-manage.php?program=<?= $programId ?>">Close</a><button type="submit" class="reg-submit">Save Attendance</button></div>
                    </form>
                    <script>
                    document.querySelectorAll('.cat-class-all button').forEach(function (btn) {
                        btn.addEventListener('click', function () {
                            document.querySelectorAll('.cat-class-list input[value="' + btn.dataset.all + '"]').forEach(function (r) { r.checked = true; });
                        });
                    });
                    </script>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <div class="cpx-layout">
            <div class="cpx-main">
                <div class="cpx-bar">
                    <h2>Students <span class="cpx-count"><?= count($enrolments) ?></span></h2>
                    <?php if (count($enrolments) > 1): ?>
                        <div class="cpx-filter no-print">
                            <div class="rgx-seg" role="group" aria-label="Show students">
                                <button type="button" class="is-on" data-show="all" aria-pressed="true">All <span><?= count($enrolments) ?></span></button>
                                <?php foreach (['active' => 'Active', 'completed' => 'Completed', 'dropped' => 'Dropped'] as $st => $lab): if (empty($byStatus[$st])) continue; ?>
                                    <button type="button" data-show="<?= $st ?>" aria-pressed="false"><?= $lab ?> <span><?= (int)$byStatus[$st] ?></span></button>
                                <?php endforeach; ?>
                            </div>
                            <?php if (count($enrolments) > 4): ?>
                                <label class="rgx-find"><?= cat_icon('eye', 15) ?><input type="search" id="cpx-find" placeholder="Find a student" aria-label="Find a student by name or email"></label>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if (!$enrolments): ?>
                    <p class="cpx-empty"><?= cat_icon('users', 20) ?> Nobody has registered for this program yet.</p>
                <?php endif; ?>
                <p class="cpx-empty" id="cpx-none" hidden>No students match.</p>

                <?php foreach ($enrolments as $r):
                    $pct = cat_progress((int)$r['attendance'], $total, $r['status']);
                    [$stLabel, $stClass] = cat_status($r['status']);
                    $files = json_decode((string)$r['files'], true) ?: [];
                    $eid = (int)$r['enrolment_id'];
                    $marks = $attRows[$eid] ?? [];
                    [$nPresent, $nAbsent] = cat_attendance_counts($marks);
                    $undated = cat_undated($r, $nPresent);
                    $presentAll = $nPresent + $undated;
                    $links = [];
                    foreach (cat_config()['docs'] as $key => $doc) if (!empty($files[$key]) && sx_doc_path($files[$key])) $links[] = '<a href="catechesis-file.php?id=' . $eid . '&amp;doc=' . e($key) . '" target="_blank" rel="noopener">' . cat_icon('file', 12) . ' ' . e($doc[0]) . '</a>';
                ?>
                    <article class="cpx-enrol is-<?= e($r['status']) ?>" id="e<?= $eid ?>" data-st="<?= e($r['status']) ?>" data-find="<?= e(mb_strtolower($r['user_name'] . ' ' . $r['user_email'])) ?>">
                        <header class="cpx-enrol-head">
                            <span class="cpx-av" aria-hidden="true"><?= e($initials($r['user_name'])) ?></span>
                            <div class="cpx-who">
                                <h3><?= e($r['user_name']) ?> <span class="cat-status <?= $stClass ?>"><?= e($stLabel) ?></span></h3>
                                <p>
                                    <span><?= cat_icon('mail', 12) ?> <?= e($r['user_email']) ?></span>
                                    <span><?= cat_icon('calendar', 12) ?> Joined <?= e(date('j M Y', strtotime($r['joined_at'] ?: $r['created_at']))) ?></span>
                                    <?php if ($lessons): ?><span><?= cat_icon('book', 12) ?> <?= count(array_intersect_key($lessonsDone[$eid] ?? [], array_flip(array_column($lessons, 'lesson_id')))) ?> of <?= count($lessons) ?> lessons read</span><?php endif; ?>
                                </p>
                            </div>
                            <?php if ($canEdit): ?>
                                <form method="post" action="catechesis-manage.php?program=<?= $programId ?>" class="cpx-status" aria-label="Status of <?= e($r['user_name']) ?>">
                                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                                    <input type="hidden" name="action" value="set_status">
                                    <input type="hidden" name="program" value="<?= $programId ?>">
                                    <input type="hidden" name="eid" value="<?= $eid ?>">
                                    <?php foreach (['active' => 'Active', 'completed' => 'Completed', 'dropped' => 'Dropped'] as $st => $lab): ?>
                                        <button type="submit" name="status" value="<?= $st ?>" class="is-<?= $st ?><?= $r['status'] === $st ? ' is-on' : '' ?>" aria-pressed="<?= $r['status'] === $st ? 'true' : 'false' ?>"><?= $lab ?></button>
                                    <?php endforeach; ?>
                                </form>
                            <?php endif; ?>
                        </header>

                        <div class="cpx-enrol-body">
                            <div class="cpx-prog">
                                <div class="cpx-prog-top"><span>Curriculum progress</span><b><?= $pct ?>%</b></div>
                                <div class="cat-bar cpx-prog-bar" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Curriculum progress"><i style="width: <?= $pct ?>%"></i></div>
                                <small><?= (int)$r['attendance'] ?> of <?= $total ?> lessons attended</small>
                            </div>
                            <div class="cpx-att-sum">
                                <span class="is-present"><?= cat_icon('check', 13) ?> <?= $presentAll ?> present</span>
                                <span class="is-absent">&times; <?= $nAbsent ?> absent</span>
                            </div>
                        </div>
                        <?php if ($links): ?><p class="cpx-docs"><span>Documents</span> <?= implode(' ', $links) ?></p><?php endif; ?>

                        <details class="cpx-att">
                            <summary><?= cat_icon('calendar', 14) ?> Attendance record<?= $canEdit ? ' &amp; mark a lesson' : '' ?> <small>(<?= count($marks) + ($undated ? 1 : 0) ?>)</small></summary>
                            <div class="cpx-att-body">
                                <?php if ($canEdit): ?>
                                    <form method="post" action="catechesis-manage.php?program=<?= $programId ?>" class="cat-att-form">
                                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                                        <input type="hidden" name="action" value="attendance">
                                        <input type="hidden" name="program" value="<?= $programId ?>">
                                        <input type="hidden" name="eid" value="<?= $eid ?>">
                                        <input type="date" name="date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" aria-label="Lesson date for <?= e($r['user_name']) ?>" required>
                                        <button type="submit" name="mark" value="present" class="is-present"><?= cat_icon('check', 13) ?> Present</button>
                                        <button type="submit" name="mark" value="absent" class="is-absent">Absent</button>
                                    </form>
                                <?php endif; ?>
                                <?= cat_attendance_list($marks, $undated, !$canEdit ? null : fn(string $day) =>
                                    '<form method="post" action="catechesis-manage.php?program=' . $programId . '">'
                                    . '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '"><input type="hidden" name="action" value="attendance">'
                                    . '<input type="hidden" name="program" value="' . $programId . '"><input type="hidden" name="eid" value="' . $eid . '">'
                                    . '<input type="hidden" name="date" value="' . e($day) . '">'
                                    . '<button type="submit" name="mark" value="remove" class="cat-att-del" aria-label="Remove the mark for ' . e(date('j M Y', strtotime($day))) . '" title="Remove">&times;</button></form>') ?>
                            </div>
                        </details>
                    </article>
                <?php endforeach; ?>
            </div>

            <aside class="cpx-side">
                <?php if ($canEdit): ?>
                    <section class="cpx-notes" id="notes" aria-labelledby="cpx-notes-t">
                        <h2 id="cpx-notes-t"><?= cat_icon('pencil', 15) ?> Program notes</h2>
                        <p class="cpx-notes-hint">Shown to everyone enrolled: the next lesson&rsquo;s date, a venue change, anything they should know.</p>
                        <?php if ($notesError): ?><div class="alert info-alert" role="alert"><?= e($notesError) ?></div><?php endif; ?>
                        <form method="post" action="catechesis-manage.php?program=<?= $programId ?>">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                            <input type="hidden" name="action" value="update_notes">
                            <input type="hidden" name="program" value="<?= $programId ?>">
                            <textarea name="notes" rows="5" maxlength="1000" placeholder="e.g. Next lesson moved to 4 October, same time and place."><?= e((string)$program['notes']) ?></textarea>
                            <small class="cpx-notes-when"><?= $program['notes_updated_at'] ? 'Last updated ' . e(date('j M Y, g:i a', strtotime($program['notes_updated_at']))) : 'Not set yet. Nothing is shown to parishioners.' ?></small>
                            <button type="submit" class="cpx-save"><?= cat_icon('check', 14) ?> Save note</button>
                        </form>
                    </section>
                <?php elseif ($program['notes']): ?>
                    <section class="cpx-notes is-readonly" aria-labelledby="cpx-notes-t">
                        <h2 id="cpx-notes-t"><?= cat_icon('pencil', 15) ?> Program notes</h2>
                        <p><?= nl2br(e($program['notes'])) ?></p>
                        <?php if ($program['notes_updated_at']): ?><small class="cpx-notes-when">Last updated <?= e(date('j M Y, g:i a', strtotime($program['notes_updated_at']))) ?></small><?php endif; ?>
                    </section>
                <?php endif; ?>
                <section class="cpx-help">
                    <h3>How a class day works</h3>
                    <ol>
                        <li>On the day, press <b>Take attendance</b> in the card at the top.</li>
                        <li>Tick each student, or <b>scan their QR pass</b>, then save.</li>
                        <li>Made a mistake? Open the student&rsquo;s <b>attendance record</b> below to fix one date.</li>
                    </ol>
                </section>
            </aside>
        </div>
    </main>
    <script>
    (function () {
        // Show students by status, and find by name or email.
        var cards = document.querySelectorAll('.cpx-enrol'), find = document.getElementById('cpx-find'), none = document.getElementById('cpx-none');
        var show = 'all';
        function apply() {
            var q = find ? find.value.trim().toLowerCase() : '', n = 0;
            cards.forEach(function (c) {
                var on = (show === 'all' || c.dataset.st === show) && (!q || c.dataset.find.indexOf(q) !== -1);
                c.hidden = !on; if (on) n++;
            });
            none.hidden = n > 0 || !cards.length;
        }
        document.querySelectorAll('.cpx-filter [data-show]').forEach(function (b) {
            b.addEventListener('click', function () {
                show = b.dataset.show;
                document.querySelectorAll('.cpx-filter [data-show]').forEach(function (x) { var on = x === b; x.classList.toggle('is-on', on); x.setAttribute('aria-pressed', on ? 'true' : 'false'); });
                apply();
            });
        });
        if (find) find.addEventListener('input', apply);
        // Opening a student from a link (#e12) shows their attendance record.
        var hit = location.hash && document.querySelector('.cpx-enrol' + location.hash.replace(/[^#\w-]/g, ''));
        if (hit) { var det = hit.querySelector('.cpx-att'); if (det) det.open = true; }
    })();
    </script>
    <?php
    include __DIR__ . '/includes/footer.php';
    exit;
}

// ---- The list of programs, or (Super Admin, no church picked) a cross-parish statistics & report view -------
$isAll = $isSuper && $churchId === 0;
$programs = [];
$totalEnrol = 0;
$byChurchStats = [];   // Super Admin "All churches" only: church_id => [name, programs, enrolled, active, progSum, progN]
$catCounts = [];       // Super Admin "All churches" only: category => program count
$overallActive = 0;
$overallAvg = 0;

if ($isAll) {
    foreach ($churches as $c) {
        $byChurchStats[(int)$c['church_info_id']] = ['name' => $c['church_name'], 'programs' => 0, 'enrolled' => 0, 'active' => 0, 'progSum' => 0, 'progN' => 0];
    }
    $progRows = $pdo->query('SELECT program_id, church_id, category, total_sessions FROM catechesis_programs')->fetchAll();
    foreach ($progRows as $p) {
        $cid = (int)$p['church_id'];
        if (isset($byChurchStats[$cid])) $byChurchStats[$cid]['programs']++;
        $catCounts[$p['category']] = ($catCounts[$p['category']] ?? 0) + 1;
    }
    $progById = array_column($progRows, null, 'program_id');
    $enrolRows = $pdo->query("SELECT program_id, status, attendance FROM catechesis_enrolments WHERE status <> 'draft'")->fetchAll();
    foreach ($enrolRows as $en) {
        $p = $progById[$en['program_id']] ?? null;
        $cid = $p ? (int)$p['church_id'] : 0;
        if (!isset($byChurchStats[$cid])) continue;
        $byChurchStats[$cid]['enrolled']++;
        if ($en['status'] === 'active') { $byChurchStats[$cid]['active']++; $overallActive++; }
        if ($en['status'] !== 'dropped') { $byChurchStats[$cid]['progSum'] += cat_progress((int)$en['attendance'], (int)$p['total_sessions'], $en['status']); $byChurchStats[$cid]['progN']++; }
    }
    $totalPrograms = count($progRows);
    $totalEnrol = count($enrolRows);
    $progSum = array_sum(array_column($byChurchStats, 'progSum'));
    $progN = array_sum(array_column($byChurchStats, 'progN'));
    $overallAvg = $progN ? (int)round($progSum / $progN) : 0;
    arsort($catCounts);
} else {
    $stmt = $pdo->prepare(
        "SELECT p.*, (SELECT COUNT(*) FROM catechesis_enrolments en WHERE en.program_id = p.program_id AND en.status <> 'draft') AS enrolled
           FROM catechesis_programs p WHERE p.church_id = ? ORDER BY p.category, p.title"
    );
    $stmt->execute([$churchId]);
    $programs = $stmt->fetchAll();
    $totalEnrol = array_sum(array_column($programs, 'enrolled'));
    $teacherCounts = cat_teacher_counts($pdo, array_column($programs, 'program_id'));
}

// ---- Generate Report: every enrolment of this church (or of every church) ----
if (($_GET['export'] ?? '') === 'csv') {
    $stmt = $pdo->prepare(
        "SELECT c.church_name, p.title, p.term_label, p.category, p.total_sessions, en.status, en.attendance, en.joined_at, u.user_name, u.user_email, u.user_phone
           FROM catechesis_enrolments en
           JOIN catechesis_programs p ON p.program_id = en.program_id
           JOIN church_info c ON c.church_info_id = p.church_id
           JOIN user u ON u.user_id = en.user_id
          WHERE en.status <> 'draft'" . ($isAll ? '' : ' AND p.church_id = ?') . '
       ORDER BY c.church_name, p.category, p.title, u.user_name'
    );
    $stmt->execute($isAll ? [] : [$churchId]);
    send_report('catechesis-enrolments-' . ($isAll ? 'all-churches' : $church['church_name']),
        ['Church', 'Program', 'Term', 'Category', 'Student', 'Email', 'Phone', 'Status', 'Lessons attended', 'Total lessons', 'Progress %', 'Joined'],
        array_map(fn($r) => [
            $r['church_name'], $r['title'], $r['term_label'], $r['category'], $r['user_name'], $r['user_email'], $r['user_phone'], cat_status($r['status'])[0],
            $r['attendance'], $r['total_sessions'], cat_progress((int)$r['attendance'], (int)$r['total_sessions'], $r['status']), $r['joined_at'] ? date('Y-m-d', strtotime($r['joined_at'])) : '',
        ], $stmt->fetchAll()));
}

$pageTitle = 'Catechesis Management';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="sx-page cat-page">
    <?php admin_hero($dashboard, 'Back to dashboard', 'Faith formation · Catechesis', 'Catechesis Management', $isAll ? 'All churches &middot; statistics and reports.' : 'Programs, enrolments, teachers and attendance for your parish.', $isAll ? null : (int)$churchId); ?>
    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>

    <?php if ($isSuper): ?>
        <form method="get" class="sr-church">
            <label for="cm-church">Select Church</label>
            <select id="cm-church" name="church" onchange="this.form.submit()">
                <option value="0" <?= $isAll ? 'selected' : '' ?>>All churches</option>
                <?php foreach ($churches as $c): ?><option value="<?= (int)$c['church_info_id'] ?>" <?= (int)$c['church_info_id'] === $churchId ? 'selected' : '' ?>><?= e($c['church_name']) ?></option><?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn-save">Show</button></noscript>
        </form>
    <?php endif; ?>

    <div class="cat-newbar rpt-bar">
        <?php report_tools(report_csv_url(), 'Print this page'); ?>
        <?php if (!$isAll && $canEdit): ?><a class="sr-new" href="catechesis-program-form.php"><?= cat_icon('plus', 15) ?> New program</a><?php endif; ?>
    </div>
    <?php print_heading($isAll ? 'Catechesis: all churches' : 'Catechesis Programs', $isAll ? '' : $church['church_name']); ?>

    <?php if ($isAll):
        // Every program in the archdiocese, with what the Super Admin needs to follow it up.
        $all = $pdo->query(
            "SELECT p.*, c.church_name,
                    (SELECT COUNT(*) FROM catechesis_enrolments en WHERE en.program_id = p.program_id AND en.status <> 'draft') AS enrolled,
                    (SELECT COUNT(*) FROM catechesis_enrolments en WHERE en.program_id = p.program_id AND en.status = 'active') AS active_n
               FROM catechesis_programs p JOIN church_info c ON c.church_info_id = p.church_id
           ORDER BY c.church_name, p.title"
        )->fetchAll();
        $tCount = cat_teacher_counts($pdo, array_column($all, 'program_id'));
        $att = [];
        foreach ($pdo->query("SELECT en.program_id, SUM(a.status = 'present') AS p, SUM(a.status = 'absent') AS a
                                FROM catechesis_attendance_records a JOIN catechesis_enrolments en ON en.enrolment_id = a.enrolment_id
                               WHERE a.record_type = 'attendance' AND a.session_date >= CURDATE() - INTERVAL 12 MONTH GROUP BY en.program_id")->fetchAll() as $r) $att[(int)$r['program_id']] = $r;
        $rateOf = fn(int $pid) => isset($att[$pid]) && ($att[$pid]['p'] + $att[$pid]['a']) ? (int)round($att[$pid]['p'] / ($att[$pid]['p'] + $att[$pid]['a']) * 100) : null;
        $todayOf = [];
        foreach ($all as $p) $todayOf[(int)$p['program_id']] = cat_today($pdo, $p);
        $allP = array_sum(array_map(fn($r) => (int)$r['p'], $att)); $allA = array_sum(array_map(fn($r) => (int)$r['a'], $att));
        $overallRate = $allP + $allA ? (int)round($allP / ($allP + $allA) * 100) : null;
        $running = array_filter($byChurchStats, fn($s) => $s['programs'] > 0);
        $notRunning = array_filter($byChurchStats, fn($s) => $s['programs'] === 0);

        // Needs a look: the follow-ups a Super Admin can pass on to the parish
        $look = [];
        foreach ($all as $p) {
            $pid = (int)$p['program_id']; $t = $todayOf[$pid]; $name = $p['title'] . ($p['term_label'] ? ' ' . $p['term_label'] : '');
            if ($t['missed']) $look[] = ['warn', 'clock', $name . ': ' . count($t['missed']) . ' class date' . (count($t['missed']) === 1 ? '' : 's') . ' without attendance', $p['church_name'] . ' · last on ' . date('j M', strtotime($t['missed'][0]['session_date'])), $pid];
            if (!($tCount[$pid] ?? 0) && (int)$p['active_n']) $look[] = ['info', 'users', $name . ': no teacher assigned', $p['church_name'] . ' · ' . (int)$p['active_n'] . ' active student' . ((int)$p['active_n'] === 1 ? '' : 's'), $pid];
            if (!(int)$p['enrolled']) $look[] = ['info', 'users', $name . ': nobody has enrolled yet', $p['church_name'] . ' · ' . cat_schedule_text($p), $pid];
        }
    ?>
        <div class="cpx-kpis cma-kpis">
            <div class="cpx-kpi"><small>Parishes running catechesis</small><b><?= count($running) ?> <i>of <?= count($byChurchStats) ?></i></b><span class="cpx-meter"><i style="width: <?= count($byChurchStats) ? round(count($running) / count($byChurchStats) * 100) : 0 ?>%"></i></span></div>
            <div class="cpx-kpi"><small>Programs</small><b><?= (int)$totalPrograms ?></b><span><?= count($catCounts) ?> categor<?= count($catCounts) === 1 ? 'y' : 'ies' ?></span></div>
            <div class="cpx-kpi"><small>Students</small><b><?= (int)$overallActive ?> <i>active</i></b><span><?= (int)$totalEnrol ?> enrolled &middot; <?= $overallAvg ?>% average progress</span></div>
            <div class="cpx-kpi"><small>Attendance</small><b><?= $overallRate === null ? '&mdash;' : $overallRate . '%' ?></b><span><?= $allP ?> present &middot; <?= $allA ?> absent (12 months)</span></div>
        </div>

        <section class="ctx-card cma-look" aria-labelledby="cma-look-t">
            <h2 id="cma-look-t"><?= cat_icon('check', 16) ?> Needs a look <span class="cpx-count"><?= count($look) ?></span></h2>
            <?php if (!$look): ?>
                <p class="dbx-todo-none"><?= dash_icon('trend-up', 15) ?> Every program has a teacher, students and attendance taken.</p>
            <?php else: ?>
                <ul class="dbx-todo">
                    <?php foreach ($look as [$tone, $icon, $title, $text, $pid]): ?>
                        <li class="is-<?= $tone ?>">
                            <span class="dbx-todo-ico" aria-hidden="true"><?= cat_icon($icon, 17) ?></span>
                            <span class="dbx-todo-t"><b><?= e($title) ?></b><small><?= e($text) ?></small></span>
                            <a href="catechesis-manage.php?program=<?= $pid ?>">Open <span aria-hidden="true">&rarr;</span></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="ctx-card cma-programs" aria-labelledby="cma-prog-t">
            <header class="adx-list-head cma-head">
                <h2 id="cma-prog-t">All programs <span class="cpx-count"><?= count($all) ?></span></h2>
                <div class="adx-tools">
                    <?php if (count($catCounts) > 1): ?>
                        <div class="rgx-seg cma-cats" role="group" aria-label="Category">
                            <button type="button" class="is-on" data-cat="" aria-pressed="true">All</button>
                            <?php foreach ($catCounts as $cat => $n): ?><button type="button" data-cat="<?= e($cat) ?>" aria-pressed="false"><?= e($cat) ?> <span><?= (int)$n ?></span></button><?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (count($all) > 5): ?><label class="rgx-find"><?= cat_icon('eye', 15) ?><input type="search" id="cma-find" placeholder="Find a program or parish" aria-label="Find a program or parish"></label><?php endif; ?>
                </div>
            </header>
            <?php if (!$all): ?>
                <p class="cpx-empty">No catechesis programs have been created yet. Church Admins add them from their own Catechesis page.</p>
            <?php else: ?>
                <div class="ctx-table-wrap cma-table-wrap">
                    <table class="ctx-table cma-table">
                        <thead><tr><th>Program</th><th>Parish</th><th>Next class</th><th class="num">Students</th><th>Attendance</th><th class="num">Teachers</th><th><span class="sr-only">Open</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($all as $p): $pid = (int)$p['program_id']; $t = $todayOf[$pid]; $rt = $rateOf($pid); $nT = $tCount[$pid] ?? 0; ?>
                            <tr data-cat="<?= e($p['category']) ?>" data-find="<?= e(mb_strtolower($p['title'] . ' ' . $p['term_label'] . ' ' . $p['church_name'] . ' ' . $p['category'])) ?>">
                                <td data-label="Program"><span class="cma-prog"><span class="cma-dot" style="background: <?= e(cat_gradient($p['category'])) ?>" aria-hidden="true"></span><span><b><?= e($p['title']) ?><?= $p['term_label'] ? ' ' . e($p['term_label']) : '' ?></b><small><?= e($p['category']) ?></small></span></span></td>
                                <td data-label="Parish"><a class="cma-parish" href="catechesis-manage.php?church=<?= (int)$p['church_id'] ?>"><?= e($p['church_name']) ?></a></td>
                                <td data-label="Next class">
                                    <?php if ($t['kind'] === 'today' || $t['kind'] === 'start'): ?><span class="cma-when is-today">Today</span>
                                    <?php else: ?><span class="cma-when"><?= e(date('D j M', strtotime($t['date']))) ?></span><?php endif; ?>
                                    <?php if ($t['missed']): ?><small class="cma-miss"><?= count($t['missed']) ?> without attendance</small><?php endif; ?>
                                </td>
                                <td data-label="Students" class="num"><b><?= (int)$p['active_n'] ?></b><?= (int)$p['enrolled'] !== (int)$p['active_n'] ? ' <small class="muted">/ ' . (int)$p['enrolled'] . '</small>' : '' ?></td>
                                <td data-label="Attendance"><?php if ($rt === null): ?><span class="muted">Not taken yet</span><?php else: ?><span class="ctx-rate<?= $rt < 75 ? ' is-low' : '' ?>"><span class="ctx-meter"><i style="width: <?= $rt ?>%"></i></span><b><?= $rt ?>%</b></span><?php endif; ?></td>
                                <td data-label="Teachers" class="num"><?= $nT ? $nT : '<span class="cma-none">None</span>' ?></td>
                                <td data-label="Open" class="srx-act"><a class="srx-open" href="catechesis-manage.php?program=<?= $pid ?>">Open <?= cat_icon('arrow', 12) ?></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="cpx-empty" id="cma-none" hidden>No programs match.</p>
            <?php endif; ?>
        </section>

        <div class="cma-grid">
            <?php if ($running): ?>
                <section class="ctx-card" aria-labelledby="cma-par-t">
                    <h2 class="cma-h2" id="cma-par-t"><?= cat_icon('users', 16) ?> Parishes running catechesis</h2>
                    <ul class="cma-parishes">
                        <?php foreach ($running as $cid => $s): $avgP = $s['progN'] ? (int)round($s['progSum'] / $s['progN']) : 0; ?>
                            <li>
                                <a href="catechesis-manage.php?church=<?= (int)$cid ?>"><b><?= e($s['name']) ?></b></a>
                                <small><?= (int)$s['programs'] ?> program<?= $s['programs'] === 1 ? '' : 's' ?> &middot; <?= (int)$s['active'] ?> active of <?= (int)$s['enrolled'] ?> &middot; <?= $avgP ?>% progress</small>
                                <span class="ctx-meter"><i style="width: <?= $avgP ?>%"></i></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>
            <?php if ($notRunning): ?>
                <section class="ctx-card" aria-labelledby="cma-not-t">
                    <h2 class="cma-h2" id="cma-not-t"><?= cat_icon('calendar', 16) ?> No catechesis yet <span class="cpx-count"><?= count($notRunning) ?></span></h2>
                    <p class="adx-hint">These parishes have not added a program. Their Church Admin can add one from Catechesis &rarr; New program.</p>
                    <p class="cma-chips">
                        <?php foreach ($notRunning as $cid => $s): ?><a href="catechesis-manage.php?church=<?= (int)$cid ?>"><?= e($s['name']) ?></a><?php endforeach; ?>
                    </p>
                </section>
            <?php endif; ?>
        </div>
        <script>
        (function () {
            var rows = document.querySelectorAll('.cma-table tbody tr'), find = document.getElementById('cma-find'), none = document.getElementById('cma-none'), cat = '';
            function apply() {
                var q = find ? find.value.trim().toLowerCase() : '', n = 0;
                rows.forEach(function (r) { var ok = (!cat || r.dataset.cat === cat) && (!q || r.dataset.find.indexOf(q) !== -1); r.hidden = !ok; if (ok) n++; });
                if (none) none.hidden = n > 0;
            }
            document.querySelectorAll('.cma-cats [data-cat]').forEach(function (b) {
                b.addEventListener('click', function () {
                    cat = b.dataset.cat;
                    document.querySelectorAll('.cma-cats [data-cat]').forEach(function (x) { x.classList.toggle('is-on', x === b); x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
                    apply();
                });
            });
            if (find) find.addEventListener('input', apply);
        })();
        </script>
    <?php else: ?>
    <div class="cat-stats is-two">
        <div class="cat-stat"><b class="c-purple"><?= count($programs) ?></b><small>Total Programs</small></div>
        <div class="cat-stat"><b class="c-purple"><?= (int)$totalEnrol ?></b><small>Total Enrollments</small></div>
    </div>


    <?php if (!$programs): ?>
        <p class="ann-empty">No catechesis programs yet.<?= $canEdit ? ' Use <b>New program</b> to add one.' : '' ?></p>
    <?php else:
        // What each class needs today (class today, attendance missing...), for the cards and the "Today" strip.
        $todayOf = [];
        foreach ($programs as $p) $todayOf[(int)$p['program_id']] = cat_today($pdo, $p);
        $needs = array_filter($programs, fn($p) => in_array($todayOf[(int)$p['program_id']]['kind'], ['today', 'start'], true) || $todayOf[(int)$p['program_id']]['missed']);
    ?>
        <?php if ($needs && $canEdit): ?>
            <section class="cax-strip" aria-label="Classes that need you">
                <h2><?= cat_icon('check', 16) ?> Needs you today</h2>
                <ul>
                    <?php foreach ($needs as $p): $t = $todayOf[(int)$p['program_id']]; $pid = (int)$p['program_id']; ?>
                        <li>
                            <span class="cax-strip-t"><b><?= e($p['title']) ?><?= $p['term_label'] ? ' ' . e($p['term_label']) : '' ?></b>
                                <small><?php if ($t['kind'] === 'today'): ?>Class today &middot; <?= $t['marked'] ? $t['marked'] . ' of ' . $t['total'] . ' marked' : 'attendance not taken' ?><?php elseif ($t['kind'] === 'start'): ?>Class today &middot; not started yet<?php else: ?><?= count($t['missed']) ?> past class date<?= count($t['missed']) === 1 ? '' : 's' ?> without attendance<?php endif; ?></small></span>
                            <?php if ($t['kind'] === 'today'): ?>
                                <a class="ctx-btn is-main" href="catechesis-teach.php?program=<?= $pid ?>&amp;view=attend&amp;session=<?= (int)$t['session']['session_id'] ?>"><?= cat_icon('check', 14) ?> Take attendance</a>
                            <?php elseif ($t['kind'] === 'start'): ?>
                                <form method="post" action="catechesis-teach.php?program=<?= $pid ?>">
                                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="session_add">
                                    <input type="hidden" name="session_date" value="<?= e(date('Y-m-d')) ?>"><input type="hidden" name="then" value="attend">
                                    <button type="submit" class="ctx-btn is-main"><?= cat_icon('check', 14) ?> Start &amp; take attendance</button>
                                </form>
                            <?php else: ?>
                                <a class="ctx-btn" href="catechesis-teach.php?program=<?= $pid ?>&amp;view=attend&amp;session=<?= (int)$t['missed'][0]['session_id'] ?>">Catch up &rarr;</a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
        <div class="cat-grid">
            <?php foreach ($programs as $p): $t = $todayOf[(int)$p['program_id']]; ?>
                <article class="cat-card">
                    <div class="cat-card-img<?= cat_photo_url($p['photo'] ?? null) ? ' has-photo' : '' ?>" style="<?= e(cat_cover_style($p)) ?>"><span><?= e($p['category']) ?></span></div>
                    <div class="cat-card-body">
                        <?php if ($canEdit): ?>
                            <div class="cat-card-tools">
                                <a class="cat-icon-btn" href="catechesis-program-form.php?id=<?= (int)$p['program_id'] ?>" aria-label="Edit <?= e($p['title']) ?>"><?= cat_icon('pencil', 14) ?></a>
                                <form method="post" action="catechesis-manage.php" class="inline-form">
                                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                                    <input type="hidden" name="action" value="delete_program">
                                    <input type="hidden" name="program" value="<?= (int)$p['program_id'] ?>">
                                    <button type="submit" class="cat-icon-btn is-del" data-confirm="Delete <?= e($p['title']) ?> and all its enrolments? This cannot be undone." aria-label="Delete <?= e($p['title']) ?>"><?= cat_icon('trash', 14) ?></button>
                                </form>
                            </div>
                        <?php endif; ?>
                        <h3><?= e($p['title']) ?></h3>
                        <p class="cat-desc"><?= e($p['description']) ?></p>
                        <ul class="cat-meta">
                            <li><?= cat_icon('calendar', 15) ?> <span><?= e(cat_schedule_text($p)) ?></span></li>
                            <?php if ($p['location']): ?><li><?= cat_icon('pin', 15) ?> <span><?= e($p['location']) ?></span></li><?php endif; ?>
                            <li><?= cat_icon('users', 15) ?> <span><?= (int)$p['enrolled'] ?> enrolled &middot; <?= $nT = $teacherCounts[(int)$p['program_id']] ?? 0 ?> <?= $nT === 1 ? 'teacher' : 'teachers' ?></span></li>
                        </ul>
                        <p class="cax-when is-<?= e($t['kind']) ?><?= $t['missed'] ? ' has-missed' : '' ?>">
                            <?php if ($t['kind'] === 'today'): ?><?= cat_icon('check', 13) ?> Class today &middot; <?= $t['marked'] ? $t['marked'] . ' of ' . $t['total'] . ' marked' : 'attendance not taken'; ?>
                            <?php elseif ($t['kind'] === 'start'): ?><?= cat_icon('check', 13) ?> Class today &middot; not started
                            <?php elseif ($t['missed']): ?><?= cat_icon('clock', 13) ?> <?= count($t['missed']) ?> class date<?= count($t['missed']) === 1 ? '' : 's' ?> without attendance
                            <?php else: ?><?= cat_icon('calendar', 13) ?> Next class <?= e(date('D j M', strtotime($t['date']))) ?><?php endif; ?>
                        </p>
                        <div class="cat-card-btns cax-card-btns">
                            <a class="cat-btn" href="catechesis-manage.php?program=<?= (int)$p['program_id'] ?>">Open program &rarr;</a>
                            <?php if ($canEdit && $t['kind'] === 'today'): ?>
                                <a class="cat-btn is-alt" href="catechesis-teach.php?program=<?= (int)$p['program_id'] ?>&amp;view=attend&amp;session=<?= (int)$t['session']['session_id'] ?>"><?= cat_icon('check', 15) ?> Attendance</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
