<?php
// Manage Teachers: a Church Admin assigns verified public users of their parish as Teacher / Catechist /
// Course Facilitator of ONE catechesis program, chooses what they may do, and can change or revoke it.
// The Super Admin may look (view only), like everywhere else in Catechesis Management.
//   GET  ?program=ID                    the page
//   GET  ?program=ID&format=json&q=...  live search results
//   POST action=assign|update|revoke    the change (CSRF-checked)
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Manage Teachers');
require __DIR__ . '/includes/event_helpers.php';        // person_initials(), avatar_class()
require __DIR__ . '/includes/catechesis_access.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$programId = (int)($_GET['program'] ?? $_POST['program'] ?? 0);
$program = cat_find_program($pdo, $programId);
$acc = $program ? cat_access($pdo, $program) : null;
$wantsJson = ($_GET['format'] ?? '') === 'json';

// Only this program's parish admins (and the Super Admin, to look). The parish comes from the program record.
if (!$program || !cat_can($acc, 'teachers.view')) {
    if ($wantsJson) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['ok' => false]); exit; }
    $_SESSION['catechesis_flash'] = 'You can only manage teachers for programs of your own parish.';
    header('Location: ' . (in_array($_SESSION['role'] ?? '', ['church_admin', 'super_admin'], true) ? 'catechesis-manage.php' : 'catechesis.php'));
    exit;
}
$canManage = cat_can($acc, 'teachers.manage');
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);

if ($wantsJson) {
    header('Content-Type: application/json');
    $rows = $canManage ? cat_teacher_candidates($pdo, $program, $q) : [];
    echo json_encode(['ok' => true, 'results' => array_map(fn($u) => [
        'id' => (int)$u['user_id'], 'name' => $u['user_name'], 'email' => $u['user_email'],
        'initials' => person_initials($u['user_name']), 'avatar' => avatar_class($u['user_name']),
    ], $rows)]);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $uid = (int)($_POST['user_id'] ?? 0);
    $role = (string)($_POST['role_label'] ?? '');
    $flags = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif (!$canManage) {
        $error = 'Only the Church Admin of ' . $program['church_name'] . ' can change teacher assignments.';
    } else {
        [$ok, $msg] = match ($action) {
            'assign' => cat_teacher_assign($pdo, $program, $uid, (int)$_SESSION['user_id'], $role, $flags),
            'update' => cat_teacher_update($pdo, $program, $uid, $role, $flags),
            'revoke' => cat_teacher_revoke($pdo, $program, $uid, (int)$_SESSION['user_id']),
            default  => [false, 'Unknown action.'],
        };
        if ($ok) {
            $_SESSION['catechesis_flash'] = $msg;
            header('Location: catechesis-teachers.php?program=' . $programId);
            exit;
        }
        $error = $msg;
    }
}
$flash = $_SESSION['catechesis_flash'] ?? null;
unset($_SESSION['catechesis_flash']);

$teachers = cat_teachers_list($pdo, $programId);
$results = $canManage ? cat_teacher_candidates($pdo, $program, $q) : [];

/** Role select + the three permission boxes, as used in both the assign and the update forms. */
function teacher_fields(string $role, array $flags): void
{ ?>
    <div class="ct-perm">
        <label class="ct-role"><span>Role</span>
            <select name="role_label">
                <?php foreach (CAT_TEACHER_ROLES as $k => $label): ?><option value="<?= e($k) ?>" <?= $role === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
        </label>
        <?php foreach (CAT_TEACHER_FLAGS as $f => [$label, $hint]): ?>
            <label class="ct-flag" title="<?= e($hint) ?>"><input type="checkbox" name="perm[<?= e($f) ?>]" value="1" <?= !empty($flags[$f]) ? 'checked' : '' ?>> <?= e($label) ?></label>
        <?php endforeach; ?>
    </div>
<?php }

$pageTitle = 'Manage Teachers';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="rg-page ct-page">
    <?php back_button('catechesis-manage.php', 'Back to all programs'); ?>
    <header class="rgx-head ctx-head">
        <span class="cpx-cover" style="<?= e(cat_cover_style($program)) ?>" aria-hidden="true"><?= cat_icon('users', 26) ?></span>
        <div class="rgx-title">
            <span class="rgx-kicker">Teachers</span>
            <h1><?= e($program['title']) ?><?= $program['term_label'] ? ' <span class="cpx-term">' . e($program['term_label']) . '</span>' : '' ?></h1>
            <p class="rgx-facts"><span><?= ev_icon('church', 14) ?> <?= e($program['church_name']) ?></span><span><?= ev_icon('calendar', 14) ?> <?= e(cat_schedule_text($program)) ?></span></p>
        </div>
    </header>
    <?php cat_admin_tabs($programId, 'teachers', ['teachers' => count($teachers)]); ?>

    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>

    <section class="rg-summary">
        <p class="rg-facts">
            <span><?= ev_icon('church', 15) ?> <?= e($program['church_name']) ?></span>
            <span><?= ev_icon('calendar', 15) ?> <?= e(cat_schedule_text($program)) ?></span>
            <span><?= ev_icon('scan', 15) ?> <?= e(CAT_MODES[$program['attendance_mode']][0] ?? '') ?></span>
        </p>
        <div class="org-explain">
            <p><b>Teachers, catechists and course facilitators</b> keep their normal parishioner account. For <b>this program only</b> they can see the class list and attendance, plus whatever you tick:</p>
            <ul>
                <?php foreach (CAT_TEACHER_FLAGS as [$label, $hint]): ?><li title="<?= e($hint) ?>"><?= ev_icon('check', 14) ?> <?= e($label) ?></li><?php endforeach; ?>
            </ul>
            <p class="muted">They cannot create or delete programs, assign teachers, see registration documents, IC numbers or addresses, or open the Church Admin dashboard. For students under 18 they see only the guardian's name and phone.</p>
        </div>
    </section>

    <h2 class="ann-heading ann-heading-sub">Assigned teachers (<?= count($teachers) ?>)</h2>
    <div class="rg-list">
        <?php foreach ($teachers as $t): $tid = (int)$t['user_id']; ?>
            <article class="rg-row ct-teacher">
                <span class="rg-avatar <?= avatar_class($t['user_name']) ?>" aria-hidden="true"><?= e(person_initials($t['user_name'])) ?></span>
                <div class="rg-info">
                    <h3><?= e($t['user_name']) ?> <span class="org-badge is-team"><?= e(CAT_TEACHER_ROLES[$t['role_label']] ?? 'Teacher') ?></span></h3>
                    <p><?= e($t['user_email']) ?><?= $t['user_phone'] ? ' &middot; ' . e($t['user_phone']) : '' ?></p>
                    <p class="rg-meta">Assigned <?= e(date('j M Y', strtotime($t['created_at']))) ?><?= $t['assigned_by_name'] ? ' by ' . e($t['assigned_by_name']) : '' ?>
                        &middot; <?= e(implode(', ', array_map(fn($f) => CAT_TEACHER_FLAGS[$f][0], array_keys(array_filter(array_intersect_key($t, CAT_TEACHER_FLAGS))))) ?: 'View only') ?></p>
                </div>
                <?php if ($canManage): ?>
                    <details class="ct-edit">
                        <summary>Permissions</summary>
                        <form method="post" action="catechesis-teachers.php?program=<?= $programId ?>">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="user_id" value="<?= $tid ?>">
                            <?php teacher_fields($t['role_label'], $t); ?>
                            <button type="submit" class="btn-new">Save permissions</button>
                        </form>
                    </details>
                    <form method="post" action="catechesis-teachers.php?program=<?= $programId ?>" class="rg-actions">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="revoke">
                        <input type="hidden" name="user_id" value="<?= $tid ?>">
                        <button type="submit" class="btn-danger sm" data-confirm="Revoke <?= e($t['user_name']) ?>'s assignment? They lose access to this program's students, sessions and attendance immediately."><?= ev_icon('trash', 14) ?> Revoke</button>
                    </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        <?php if (!$teachers): ?><p class="ann-empty">No teachers assigned yet.<?= $canManage ? ' Search below to assign one.' : '' ?></p><?php endif; ?>
    </div>

    <?php if ($canManage): ?>
        <h2 class="ann-heading ann-heading-sub" id="assign">Assign a teacher</h2>
        <form method="get" action="catechesis-teachers.php#assign" class="mg-search org-search" role="search">
            <input type="hidden" name="program" value="<?= $programId ?>">
            <?= ev_icon('search', 16) ?>
            <input type="search" name="q" id="ct-q" value="<?= e($q) ?>" placeholder="Search parishioners by name or email..." aria-label="Search parishioners by name or email" maxlength="80" autocomplete="off">
            <button type="submit" class="btn-new">Search</button>
        </form>
        <p class="org-scope muted">Showing verified members of <?= e($program['church_name']) ?>.</p>

        <div class="rg-list" id="ct-results" aria-live="polite" data-url="catechesis-teachers.php?program=<?= $programId ?>&amp;format=json">
            <?php foreach ($results as $u): ?>
                <article class="rg-row ct-cand" data-id="<?= (int)$u['user_id'] ?>">
                    <span class="rg-avatar <?= avatar_class($u['user_name']) ?>" aria-hidden="true"><?= e(person_initials($u['user_name'])) ?></span>
                    <div class="rg-info"><h3><?= e($u['user_name']) ?></h3><p><?= e($u['user_email']) ?></p></div>
                    <form method="post" action="catechesis-teachers.php?program=<?= $programId ?>" class="ct-assign">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="assign">
                        <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                        <?php teacher_fields('teacher', ['can_manage_attendance' => 1, 'can_manage_sessions' => 1, 'can_manage_lessons' => 1]); ?>
                        <button type="submit" class="btn-manage"><?= ev_icon('plus', 14) ?> Assign</button>
                    </form>
                </article>
            <?php endforeach; ?>
            <?php if (!$results): ?><p class="ann-empty"><?= $q !== '' ? 'Nobody matches &ldquo;' . e($q) . '&rdquo;.' : 'No parishioners to suggest yet.' ?></p><?php endif; ?>
        </div>
        <template id="ct-form-tpl"><?php // one assign form, copied for each live-search result ?>
            <form method="post" action="catechesis-teachers.php?program=<?= $programId ?>" class="ct-assign">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="assign">
                <input type="hidden" name="user_id" value="">
                <?php teacher_fields('teacher', ['can_manage_attendance' => 1, 'can_manage_sessions' => 1, 'can_manage_lessons' => 1]); ?>
                <button type="submit" class="btn-manage"><?= ev_icon('plus', 14) ?> Assign</button>
            </form>
        </template>
    <?php endif; ?>
</main>
<?php if ($canManage): ?>
<script>
// Live search while typing (the Search button works without JavaScript too).
(function () {
    var box = document.getElementById('ct-results'), input = document.getElementById('ct-q'), tpl = document.getElementById('ct-form-tpl');
    if (!box || !input || !tpl) return;
    var timer = null, seq = 0;
    function row(u) {
        var a = document.createElement('article'); a.className = 'rg-row ct-cand';
        var av = document.createElement('span'); av.className = 'rg-avatar ' + u.avatar; av.setAttribute('aria-hidden', 'true'); av.textContent = u.initials;
        var info = document.createElement('div'); info.className = 'rg-info';
        var h = document.createElement('h3'); h.textContent = u.name;
        var p = document.createElement('p'); p.textContent = u.email;
        info.append(h, p);
        var form = tpl.content.firstElementChild.cloneNode(true);
        form.querySelector('input[name=user_id]').value = u.id;
        a.append(av, info, form);
        return a;
    }
    input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () {
            var q = input.value.trim(), mine = ++seq;
            fetch(box.dataset.url + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (mine !== seq || !d.ok) return;
                    box.textContent = '';
                    if (!d.results.length) { var e = document.createElement('p'); e.className = 'ann-empty'; e.textContent = q ? 'Nobody matches "' + q + '".' : 'No parishioners to suggest yet.'; box.append(e); return; }
                    d.results.forEach(function (u) { box.append(row(u)); });
                }).catch(function () {});
        }, 250);
    });
})();
</script>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
