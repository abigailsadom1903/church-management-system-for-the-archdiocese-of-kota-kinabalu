<?php
// Session check-in (Bible Study and other "Session QR" programs): the address inside the QR code a teacher opens.
// The participant must be signed in to their own account, enrolled (active) in that program, 18 or over, and use the
// code while it is open on the session's day. Opening the link only shows a confirmation; the check-in itself is a
// POST with the CSRF token. Each person is marked once per session (duplicates and later re-scans change nothing),
// and a mark already made by the teacher is never overwritten.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Session Check-in');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/catechesis_access.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$pid = (int)($_GET['p'] ?? $_POST['p'] ?? 0);   // the program; its check-in code is for today's class
$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$state = 'bad';     // bad | ready | done | already | teacher | minor | notyou | limit
$msg = '';
$program = $enrol = $session = null;

// Wrong codes are counted per browser session; after 10 in 10 minutes this page stops trying.
$fails = array_filter((array)($_SESSION['cat_checkin_fails'] ?? []), fn($t) => $t > time() - 600);
if (count($fails) >= 10) {
    $state = 'limit';
} else {
    $program = cat_find_program($pdo, $pid);
    $session = $program ? cat_session_row($program, date('Y-m-d')) : null;
    $valid = $session && preg_match('/^[a-f0-9]{32}$/', $token) && $session['checkin_token'] !== null
        && hash_equals((string)$session['checkin_token'], $token) && cat_checkin_open($session)
        && $program['attendance_mode'] === 'session_qr';
    if (!$valid) $program = $session = null;
    if (!$valid) {
        $fails[] = time();
        $_SESSION['cat_checkin_fails'] = $fails;
    } elseif (($_SESSION['role'] ?? '') !== 'user') {
        $state = 'notyou';
    } else {
        $st = $pdo->prepare("SELECT en.*, u.user_name FROM catechesis_enrolments en JOIN user u ON u.user_id = en.user_id WHERE en.program_id = ? AND en.user_id = ? AND en.status = 'active'");
        $st->execute([(int)$program['program_id'], (int)$_SESSION['user_id']]);
        $enrol = $st->fetch() ?: null;
        if (!$enrol) {
            $state = 'notyou';
        } elseif (cat_is_minor($enrol)) {
            $state = 'minor';      // safeguarding: children are marked by their teacher, never by scanning
        } else {
            $was = cat_attendance_status($pdo, (int)$enrol['enrolment_id'], $session['session_date'], 0);
            if ($was === 'present') $state = 'already';
            elseif ($was !== null) $state = 'teacher';
            else $state = 'ready';
        }
    }
}

if ($state === 'ready' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $msg = 'Your session expired. Please scan the code again.';
    } elseif ((int)$enrol['attendance'] >= (int)$program['total_sessions']) {
        $msg = 'You have already attended every lesson of this program.';
    } else {
        cat_attendance_mark($pdo, (int)$enrol['enrolment_id'], $session['session_date'], 'present', (int)$_SESSION['user_id'], 'user', 'qr_session', 0);
        header('Location: catechesis-checkin.php?p=' . $pid . '&t=' . urlencode($token) . '&ok=1');
        exit;
    }
}
if ($state === 'already' && isset($_GET['ok'])) $state = 'done';

$pageTitle = 'Session Check-in';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="reg-page er-page ec-page">
    <?php if ($state === 'ready'): ?>
        <div class="ec-card is-ready">
            <span class="ec-ico"><?= ev_icon('ticket', 26) ?></span>
            <p class="ec-kicker">Session check-in</p>
            <h1><?= e($program['title']) ?></h1>
            <p class="ec-sub"><?= e(date('l, j F Y', strtotime($session['session_date']))) ?><?= $session['topic'] ? ' &middot; ' . e($session['topic']) : '' ?></p>
            <?php if ($msg): ?><p class="ec-warn"><?= e($msg) ?></p><?php endif; ?>
            <form method="post" action="catechesis-checkin.php" class="ec-actions">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="p" value="<?= $pid ?>"><input type="hidden" name="t" value="<?= e($token) ?>">
                <button type="submit" class="er-btn is-solid is-big"><?= ev_icon('check', 18) ?> Check me in as <?= e(cat_student_name($enrol)) ?></button>
            </form>
        </div>
    <?php else:
        [$cls, $icon, $title, $text] = match ($state) {
            'done', 'already' => ['is-in', 'check', $state === 'done' ? 'You are checked in' : 'Already checked in', 'Your attendance for ' . date('j F', strtotime($session['session_date'])) . ' is recorded. God bless!'],
            'teacher' => ['', 'user', 'Attendance already taken', 'Your teacher has already recorded your attendance for this session. Please speak to them if it needs changing.'],
            'minor'   => ['', 'user', 'Your teacher will mark you', 'Students under 18 are checked in by their teacher. Please let them know you are here.'],
            'notyou'  => ['is-bad', 'scan', 'Not enrolled in this class', 'This check-in is for participants enrolled in the program. Sign in with your own account, or ask your teacher to mark you.'],
            'limit'   => ['is-bad', 'scan', 'Too many attempts', 'Please wait a few minutes and scan the code shown by your teacher again.'],
            default   => ['is-bad', 'scan', 'Check-in is not open', 'This code is not valid or has expired. Please scan the code your teacher is showing now.'],
        }; ?>
        <div class="ec-card <?= $cls ?>">
            <span class="ec-ico"><?= ev_icon($icon, 26) ?></span>
            <h1><?= e($title) ?></h1>
            <p><?= e($text) ?></p>
            <p><a class="er-btn" href="catechesis.php">Back to Catechesis</a></p>
        </div>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
