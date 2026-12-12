<?php
// A student's own class QR code (Sunday School, Confirmation, First Communion and other "Student QR" programs).
// Shown only to the account that made the enrolment (for a child, the parent's account). The code is a random token
// that carries no name or other personal information; only the class's own teachers can turn it into a name.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('My Class QR');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/catechesis_access.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$st = $pdo->prepare("SELECT en.*, u.user_name, p.title, p.term_label, p.attendance_mode, c.church_name
                       FROM catechesis_enrolments en JOIN user u ON u.user_id = en.user_id
                       JOIN catechesis_programs p ON p.program_id = en.program_id JOIN church_info c ON c.church_info_id = p.church_id
                      WHERE en.enrolment_id = ? AND en.user_id = ? AND en.status IN ('active','completed')");
$st->execute([(int)($_GET['enrolment'] ?? 0), ($_SESSION['role'] ?? '') === 'user' ? (int)$_SESSION['user_id'] : 0]);
$en = $st->fetch();
if (!$en) {   // not yours, not active, or not a public user: same answer
    $_SESSION['catechesis_flash'] = 'That class QR code is not available.';
    header('Location: catechesis.php');
    exit;
}
$token = cat_enrolment_qr($pdo, (int)$en['enrolment_id']);

$pageTitle = 'My Class QR';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="reg-page er-page ec-page">
    <?php back_button('catechesis.php#my-progress', 'Back to Catechesis'); ?>
    <div class="ec-card is-ready ct-pass">
        <p class="ec-kicker">Class attendance QR</p>
        <h1><?= e(cat_student_name($en)) ?></h1>
        <p class="ec-sub"><?= e($en['title']) ?><?= $en['term_label'] ? ' ' . e($en['term_label']) : '' ?> &middot; <?= e($en['church_name']) ?></p>
        <div class="ct-qr" data-qr="CATQR:<?= e($token) ?>" role="img" aria-label="Class QR code"></div>
        <p class="ct-code" aria-label="Code"><?= e(implode(' ', str_split($token, 5))) ?></p>
        <p class="muted"><?php if ($en['attendance_mode'] === 'session_qr'): ?>In this class you usually check in by scanning the code your teacher shows. Keep this one as a back-up.
            <?php elseif ($en['attendance_mode'] === 'couple'): ?>Your facilitator records each partner's attendance. Show this if they ask for it.
            <?php else: ?>Show this to your teacher at the start of each class. It only works for this class and contains no personal details.<?php endif; ?></p>
    </div>
</main>
<script src="assets/js/vendor/qrcode.min.js?v=1.4.4"></script>
<script>
(function () {
    var box = document.querySelector('.ct-qr[data-qr]');
    if (!box || typeof qrcode !== 'function') return;
    var qr = qrcode(0, 'M'); qr.addData(box.dataset.qr); qr.make();
    box.innerHTML = qr.createSvgTag({ cellSize: 7, margin: 2, scalable: true });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
