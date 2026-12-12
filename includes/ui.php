<?php
// Small shared UI pieces. Loaded by includes/header.php, so every page can use them.

/**
 * A "Back" button for the top of a service page. The main service pages go back to the Services section
 * of the home page; their sub-pages go back to the page they came from.
 */
function back_button(string $href = 'index.php#services', string $label = 'Back to Services'): void
{
    ?>
    <a class="back-btn" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
        <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
    </a>
    <?php
}

/**
 * The top of an admin management page, in the same style as the Announcements page: back button,
 * gold eyebrow, large serif title, a short intro and (for one church) the parish photo card on the right.
 * $intro is HTML: escape any data in it before passing it. With no $churchId the text spans the full width.
 */
function admin_hero(string $backHref, string $backLabel, string $eyebrow, string $title, string $intro = '', ?int $churchId = null): void
{
    global $pdo;
    $church = null;
    if ($churchId && $pdo) {
        $st = $pdo->prepare('SELECT church_name, church_location, church_photo FROM church_info WHERE church_info_id = ?');
        $st->execute([$churchId]);
        $church = $st->fetch() ?: null;
    }
    $photo = null;
    if ($church) {
        require_once __DIR__ . '/church_helpers.php';
        $photo = church_photo_url($church['church_photo']);
    }
    $h = fn(?string $s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    ?>
    <section class="ah-hero">
        <?php back_button($backHref, $backLabel); ?>
        <div class="ah-row<?= $church ? '' : ' no-photo' ?>">
            <div class="ah-text">
                <span class="ah-eyebrow"><?= $h($eyebrow) ?></span>
                <h1><?= $h($title) ?></h1>
                <?php if ($intro !== ''): ?><p><?= $intro ?></p><?php endif; ?>
            </div>
            <?php if ($church): ?>
                <figure class="ah-photo">
                    <?php if ($photo): ?>
                        <img src="<?= $h($photo) ?>" alt="<?= $h($church['church_name']) ?>">
                    <?php else: ?>
                        <span class="ah-ph"><svg width="54" height="54" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m18 7 4 2v11a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9l4-2"/><path d="M14 22v-4a2 2 0 0 0-2-2a2 2 0 0 0-2 2v4"/><path d="M18 22V5l-6-3-6 3v17"/><path d="M12 7v5"/><path d="M10 9h4"/></svg></span>
                    <?php endif; ?>
                    <figcaption>
                        <span class="ah-pin"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg></span>
                        <span><b><?= $h($church['church_name']) ?></b><?php if ($church['church_location']): ?><small><?= $h($church['church_location']) ?></small><?php endif; ?></span>
                    </figcaption>
                </figure>
            <?php endif; ?>
        </div>
    </section>
    <?php
}

/** The red "Sign Out" button, the same for parishioners (profile page) and admins (dashboard header). */
function signout_button(string $href): void
{
    ?>
    <a class="back-btn is-signout" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>">
        Sign Out
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg>
    </a>
    <?php
}

/** Small line icons for the dashboards (24x24, drawn in the current text colour). */
function dash_icon(string $name, int $size = 20): string
{
    $paths = [
        'chart'    => '<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>',
        'church'   => '<path d="m18 7 4 2v11a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9l4-2"/><path d="M14 22v-4a2 2 0 0 0-4 0v4"/><path d="M18 22V5l-6-3-6 3v17"/><path d="M12 7v5"/><path d="M10 9h4"/>',
        'megaphone'=> '<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
        'file'     => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M16 13H8"/><path d="M16 17H8"/><path d="M10 9H8"/>',
        'calendar' => '<rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/>',
        'heart'    => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>',
        'bank'     => '<line x1="3" x2="21" y1="22" y2="22"/><line x1="6" x2="6" y1="18" y2="11"/><line x1="10" x2="10" y1="18" y2="11"/><line x1="14" x2="14" y1="18" y2="11"/><line x1="18" x2="18" y1="18" y2="11"/><polygon points="12 2 20 7 4 7"/>',
        'users'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'user-plus'=> '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" x2="19" y1="8" y2="14"/><line x1="22" x2="16" y1="11" y2="11"/>',
        'user-x'   => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="17" x2="22" y1="8" y2="13"/><line x1="22" x2="17" y1="8" y2="13"/>',
        'shield'   => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
        'globe'    => '<circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/>',
        'chevron'  => '<path d="m6 9 6 6 6-6"/>',
        'droplet'  => '<path d="M12 22a7 7 0 0 0 7-7c0-2-1-3.9-3-5.5s-3.5-4-4-6.5c-.5 2.5-2 4.9-4 6.5C6 11.1 5 13 5 15a7 7 0 0 0 7 7z"/>',
        'book'     => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
        'arrow'    => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'search'   => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'cap'      => '<path d="M21.42 10.92a1 1 0 0 0-.02-1.84L12.83 5.18a2 2 0 0 0-1.66 0L2.6 9.08a1 1 0 0 0 0 1.83l8.57 3.91a2 2 0 0 0 1.66 0z"/><path d="M22 10v6"/><path d="M6 12.5V16a6 3 0 0 0 12 0v-3.5"/>',
        'hand'     => '<path d="M11 14h2a2 2 0 1 0 0-4h-3c-.6 0-1.1.2-1.4.6L3 16"/><path d="m7 20 1.6-1.4c.3-.4.8-.6 1.4-.6h4c1.1 0 2.1-.4 2.8-1.2l4.6-4.4a2 2 0 0 0-2.75-2.91l-4.2 3.9"/><path d="m2 15 6 6"/><path d="M19.5 8.5c.7-.7 1.5-1.6 1.5-2.7A2.73 2.73 0 0 0 16 4a2.78 2.78 0 0 0-5 1.8c0 1.2.8 2 1.5 2.8L16 12Z"/>',
        'trend-up' => '<polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/>',
        'trend-down' => '<polyline points="22 17 13.5 8.5 8.5 13.5 2 7"/><polyline points="16 17 22 17 22 11"/>',
        'pencil'   => '<path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/><path d="m15 5 4 4"/>',
    ];
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

/** An admin's own uploaded photo (account.php), as a path from the site root, or null. */
function admin_own_photo(?string $file): ?string
{
    if (!$file || !preg_match('/^[\w.-]+$/', $file)) return null;
    return is_file(dirname(__DIR__) . '/uploads/admin_photos/' . $file) ? 'uploads/admin_photos/' . $file : null;
}

/**
 * An admin's profile picture, as a path from the site root, or null (parishioners, nothing to show):
 *   1. the photo they uploaded on My Profile (account.php)
 *   2. otherwise: Super Admin -> the Catholic Archdiocesan Centre (assets/images/super-admin.png),
 *                 Church Admin -> their church's photo (e.g. "uploads/church_photos/x.jpg")
 */
function admin_profile_photo(): ?string
{
    global $pdo;
    static $cache = [];
    $role = $_SESSION['role'] ?? '';
    if (!in_array($role, ['super_admin', 'church_admin'], true) || empty($_SESSION['user_id']) || !isset($pdo)) return null;
    $id = (int)$_SESSION['user_id'];
    if (array_key_exists($id, $cache)) return $cache[$id];

    $row = [];
    try {
        $stmt = $pdo->prepare('SELECT a.admin_photo, c.church_photo FROM admin a LEFT JOIN church_info c ON c.church_info_id = a.church_id WHERE a.admin_id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch() ?: [];
    } catch (PDOException $ex) { /* database not reachable */ }

    if ($own = admin_own_photo($row['admin_photo'] ?? null)) return $cache[$id] = $own;

    $path = null;
    if ($role === 'super_admin') {
        if (is_file(dirname(__DIR__) . '/assets/images/super-admin.png')) $path = 'assets/images/super-admin.png';
    } else {
        $file = (string)($row['church_photo'] ?? '');
        if ($file !== '' && preg_match('/^[\w.-]+$/', $file)) {
            foreach (['uploads/church_photos/', 'assets/images/churches/'] as $dir) {   // same places as church_photo_url()
                if (is_file(dirname(__DIR__) . '/' . $dir . $file)) { $path = $dir . $file; break; }
            }
        }
    }
    return $cache[$id] = $path;
}

/** A stat tile for the dashboards. */
function dash_stat(string $icon, int $number, string $label): void
{
    ?>
    <div class="stat">
        <span class="stat-ico"><?= dash_icon($icon, 22) ?></span>
        <div><span class="stat-num"><?= $number ?></span><span class="stat-label"><?= htmlspecialchars($label) ?></span></div>
    </div>
    <?php
}

/**
 * Greeting card at the top of the Super Admin and Church Admin dashboards, in the same style as the
 * parishioner's home page ("Good evening, Abigail!"): date, greeting, the church or archdiocese, and a summary line.
 * $subHtml is trusted HTML written by the dashboard (escape any data in it first). $reportUrl feeds report_tools().
 */
function dash_greeting(string $roleLabel, string $place, string $subHtml, string $reportUrl): void
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $hour = (int)date('G');
    $greet = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    ?>
    <header class="dash-hero home-greet dash-greet">
        <div class="home-greet-text">
            <span class="home-greet-date">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/></svg>
                <?= $h(date('l, j F Y')) ?> <span class="dash-greet-role">&middot; <?= $h($roleLabel) ?></span>
            </span>
            <h1 class="home-welcome"><?= $h($greet) ?>, <span><?= $h(trim((string)($_SESSION['user_name'] ?? ''))) ?></span>!</h1>
            <p class="dash-greet-place"><?= dash_icon('church', 17) ?> <?= $h($place) ?></p>
            <p class="dash-sub"><?= $subHtml ?></p>
        </div>
        <div class="dash-hero-side">
            <?php if (function_exists('report_tools')) report_tools($reportUrl, 'Print this dashboard'); ?>
        </div>
    </header>
    <?php
}

/** "Waiting for review" on both admin dashboards: one white band of three tiles, like "The Archdiocese at a glance". */
function dash_review_band(PDO $pdo, ?int $churchScope, int $sacraments, int $pastoral, int $donations): void
{
    require_once __DIR__ . '/review_queue.php';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    ?>
    <h2 class="dash-section-title">Waiting for review</h2>
    <section class="dash-attn" aria-label="Waiting for review">
        <?php foreach ([
            ['Sacrament applications', $sacraments, 'sacraments', 'book'],
            ['Pastoral requests', $pastoral, 'pastoral', 'hand'],
            ['Donations to review', $donations, 'donations', 'heart'],
        ] as [$label, $n, $queue, $icon]):
            $href = '../' . ($n ? review_link($pdo, $queue, $churchScope) : REVIEW_QUEUES[$queue]['page']);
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
    </section>
    <?php
}

/**
 * The "Decision" panel at the foot of an application / request review page (Church Admin):
 * a note for the parishioner, buttons for the in-between steps, and clear Reject / Approve buttons.
 * Each button sends its own status, so there is no dropdown to set first. Rejecting needs a reason.
 *
 * $o: action, csrf, id, back, ref (e.g. "APP-00084"), status (current), badge [label, css class], note,
 *     steps [status => label] (in-between steps), approve / reject [status, button label, status name],
 *     who ("applicant"), kind ("application")
 */
function render_decision_panel(array $o): void
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    [$okStatus, $okLabel, $okDone] = $o['approve'];
    [$noStatus, $noLabel, $noDone] = $o['reject'];
    $kind = $o['kind'] ?? 'application';
    $cur = $o['status'];
    $who = $o['who'] ?? 'applicant';
    $check = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';
    $cross = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
    $arrow = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>';
    ?>
    <form method="post" action="<?= $h($o['action']) ?>" class="dp" id="decision">
        <input type="hidden" name="csrf" value="<?= $h($o['csrf']) ?>">
        <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
        <div class="dp-head">
            <h2>Decision</h2>
            <span class="dp-current">Current status <span class="sx-badge <?= $h($o['badge'][1]) ?>"><?= $h($o['badge'][0]) ?></span></span>
        </div>

        <label class="dp-note">
            <span>Note for the <?= $h($who) ?> <small>(emailed with the update; needed to <?= $h(strtolower($noLabel)) ?>)</small></span>
            <textarea name="note" rows="6" maxlength="255" placeholder="e.g. Please re-upload a clearer copy of the birth certificate."><?= $h($o['note']) ?></textarea>
            <span class="dp-hint" role="alert" hidden>Please write a reason for the <?= $h($who) ?> before you <?= $h(strtolower($noLabel)) ?>.</span>
        </label>
        <?php if (!empty($o['ai'])): /* AI writes the note: admin-ai.php, includes/admin_ai.php */ ?>
            <div class="dp-ai" data-dp-ai data-kind="<?= $h($o['ai']['kind']) ?>" data-id="<?= (int)$o['id'] ?>" data-csrf="<?= $h($o['csrf']) ?>" data-url="<?= $h($o['ai']['url'] ?? 'admin-ai.php') ?>">
                <span class="dp-ai-label"><svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path class="ai-twinkle" d="M12 2l1.9 5.6L19.5 9.5l-5.6 1.9L12 17l-1.9-5.6L4.5 9.5l5.6-1.9z"/></svg> Write it with AI</span>
                <button type="button" class="dp-ai-chip" data-intent="approve">Approval note</button>
                <button type="button" class="dp-ai-chip" data-intent="info">Ask for more info</button>
                <button type="button" class="dp-ai-chip" data-intent="decline" title="Type the reason in a few words first; the AI turns it into a kind note"><?= $h($noLabel) ?> reason</button>
                <small class="dp-ai-msg" role="status"></small>
            </div>
        <?php endif; ?>

        <div class="dp-actions">
            <?php if ($o['steps']): ?>
                <div class="dp-steps" role="group" aria-label="Move to an in-between step">
                    <span class="dp-steps-label">Move to</span>
                    <?php foreach ($o['steps'] as $st => $label): ?>
                        <button type="submit" name="status" value="<?= $h($st) ?>" class="dp-step<?= $st === $cur ? ' is-current' : '' ?>"<?= $st === $cur ? ' aria-current="step"' : '' ?>>
                            <?= $h($label) ?><?= $st === $cur ? '' : ' ' . $arrow ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="dp-final">
                <button type="submit" name="status" value="<?= $h($noStatus) ?>" class="dp-btn is-reject<?= $cur === $noStatus ? ' is-current' : '' ?>" data-dp-reject
                        data-confirm-tone="reject" data-confirm-ok="<?= $h($noLabel) ?>" data-confirm-title="<?= $h($noLabel . ' this ' . $kind . '?') ?>"
                        data-confirm="<?= $h($o['ref'] . ' will be marked as ' . strtolower($noDone) . '. The ' . $who . ' will be emailed your note as the reason.') ?>"><?= $cross ?> <?= $h($cur === $noStatus ? $o['badge'][0] : $noLabel) ?></button>
                <button type="submit" name="status" value="<?= $h($okStatus) ?>" class="dp-btn is-approve<?= $cur === $okStatus ? ' is-current' : '' ?>"
                        data-confirm-tone="approve" data-confirm-ok="<?= $h($okLabel) ?>" data-confirm-title="<?= $h($okLabel . ' this ' . $kind . '?') ?>"
                        data-confirm="<?= $h($o['ref'] . ' will be marked as ' . strtolower($okDone) . ' and the ' . $who . ' will be notified by email.') ?>"><?= $check ?> <?= $h($cur === $okStatus ? $o['badge'][0] : $okLabel) ?></button>
            </div>
        </div>
        <a class="rv-back dp-back" href="<?= $h($o['back']) ?>">&larr; Back to the list</a>
    </form>
    <script>
    // Rejecting needs a reason: stop before the confirm box opens if the note is empty.
    (function () {
        var f = document.getElementById('decision'), btn = f && f.querySelector('[data-dp-reject]');
        if (!btn) return;
        var note = f.querySelector('textarea[name=note]'), hint = f.querySelector('.dp-hint');
        f.addEventListener('click', function (ev) {
            if (ev.target.closest('[data-dp-reject]') && !note.value.trim()) {
                ev.preventDefault(); ev.stopImmediatePropagation();
                hint.hidden = false; note.classList.add('is-invalid'); note.focus();
            }
        }, true);
        note.addEventListener('input', function () { if (note.value.trim()) { hint.hidden = true; note.classList.remove('is-invalid'); } });
    })();
    // "Write it with AI": what the admin typed (if anything) is the gist; the AI's note replaces it for checking before saving.
    (function () {
        var box = document.querySelector('[data-dp-ai]');
        if (!box) return;
        var note = document.querySelector('#decision textarea[name=note]'), msg = box.querySelector('.dp-ai-msg'), chips = box.querySelectorAll('.dp-ai-chip');
        var undo = null;
        box.addEventListener('click', function (ev) {
            var chip = ev.target.closest('.dp-ai-chip');
            if (!chip) return;
            if (chip.dataset.intent === 'decline' && !note.value.trim()) {
                msg.className = 'dp-ai-msg is-err'; msg.textContent = 'Type the reason in a few words first (e.g. "birth certificate unclear"), then press it again.';
                note.focus(); return;
            }
            var body = new FormData();
            body.set('action', 'reply'); body.set('kind', box.dataset.kind); body.set('id', box.dataset.id);
            body.set('intent', chip.dataset.intent); body.set('gist', note.value.trim()); body.set('csrf', box.dataset.csrf);
            chips.forEach(function (c) { c.disabled = true; });
            chip.classList.add('is-busy'); msg.className = 'dp-ai-msg'; msg.textContent = 'Writing…';
            fetch(box.dataset.url, { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (!d.text) { msg.className = 'dp-ai-msg is-err'; msg.textContent = d.error || 'The AI could not write a note just now.'; return; }
                    undo = note.value;
                    note.value = d.text;
                    note.dispatchEvent(new Event('input', { bubbles: true }));
                    note.classList.remove('ai-filled'); void note.offsetWidth; note.classList.add('ai-filled');
                    msg.className = 'dp-ai-msg is-ok';
                    msg.innerHTML = 'Written by AI. Please read it and change anything before you save. ';
                    if (undo) {
                        var u = document.createElement('button'); u.type = 'button'; u.className = 'dp-ai-undo'; u.textContent = 'Undo';
                        u.addEventListener('click', function () { note.value = undo; msg.textContent = ''; note.focus(); });
                        msg.appendChild(u);
                    }
                })
                .catch(function () { msg.className = 'dp-ai-msg is-err'; msg.textContent = 'The AI could not be reached. Please try again.'; })
                .then(function () { chips.forEach(function (c) { c.disabled = false; }); chip.classList.remove('is-busy'); });
        });
    })();
    </script>
    <?php
}
