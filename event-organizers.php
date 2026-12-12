<?php
// Event Organizers: a Church Admin (or the Super Admin) picks public users to help run ONE event.
// Organizers keep their normal "user" account; see includes/event_access.php for what they may do.
//   GET  ?id=EVENT                     the page (current organizers + search)
//   GET  ?id=EVENT&format=json&q=...   live search results for the search box
//   POST action=assign|revoke, user_id the change itself
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Event Organizers');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/event_access.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$ev = ev_find($pdo, $id);
$acc = $ev ? ev_access($pdo, $ev) : null;
$wantsJson = ($_GET['format'] ?? '') === 'json';

// Only the admins of THIS event's parish (or the Super Admin). The parish comes from the event record.
if (!$ev || !ev_can($acc, 'organizers.manage')) {
    if ($wantsJson) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['ok' => false, 'msg' => 'Not allowed.']); exit; }
    $_SESSION['event_flash'] = 'You can only manage organizers for events of your own parish.';
    header('Location: events.php?view=manage');
    exit;
}
$takes = ev_takes_organizers($ev);
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);

/** One search result as plain data (the page and the live search draw the same thing). */
function org_candidate_out(array $u): array
{
    $tags = [];
    if ($u['registered']) $tags[] = 'Registered for this event';
    if ($u['same_parish']) $tags[] = 'Parish member';
    elseif ($u['church_name']) $tags[] = $u['church_name'];
    return ['id' => (int)$u['user_id'], 'name' => $u['user_name'], 'email' => $u['user_email'], 'initials' => person_initials($u['user_name']), 'avatar' => avatar_class($u['user_name']), 'tags' => $tags];
}

if ($wantsJson) {
    header('Content-Type: application/json');
    $found = $takes ? array_map('org_candidate_out', ev_org_candidates($pdo, $ev, $q)) : [];
    echo json_encode(['ok' => true, 'results' => $found]);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $uid = (int)($_POST['user_id'] ?? 0);
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif ($action === 'assign') {
        [$ok, $msg] = ev_org_assign($pdo, $ev, $uid, (int)$_SESSION['user_id']);
        if ($ok) {
            ev_org_notify($pdo, $ev, $uid);
            $_SESSION['event_flash'] = $msg;
            header('Location: event-organizers.php?id=' . $id);
            exit;
        }
        $error = $msg;
    } elseif ($action === 'revoke') {
        [$ok, $msg] = ev_org_revoke($pdo, $ev, $uid, (int)$_SESSION['user_id']);
        if ($ok) {
            $_SESSION['event_flash'] = $msg;
            header('Location: event-organizers.php?id=' . $id);
            exit;
        }
        $error = $msg;
    }
}
$flash = $_SESSION['event_flash'] ?? null;
unset($_SESSION['event_flash']);

$organizers = ev_org_list($pdo, $id);
$results = $takes ? array_map('org_candidate_out', ev_org_candidates($pdo, $ev, $q)) : [];
$isSuper = ($_SESSION['role'] ?? '') === 'super_admin';

$pageTitle = 'Event Organizers';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
$evTs = strtotime($ev['event_date']);
?>
<main class="rg-page org-page orx">
    <?php back_button('events.php?church=' . (int)$ev['church_id'] . '&view=manage', 'Back to events'); ?>
    <header class="rg-head rgx-head">
        <div class="ev-badge lg rgx-date" aria-label="<?= e(date('j F Y', $evTs)) ?>"><span><?= e(strtoupper(date('M', $evTs))) ?></span><b><?= (int)date('j', $evTs) ?></b><small><?= e(date('D', $evTs)) ?></small></div>
        <div class="rgx-title">
            <span class="rgx-kicker">Organizers</span>
            <h1><?= e($ev['title']) ?></h1>
            <p class="rgx-facts">
                <span><?= ev_icon('clock', 14) ?> <?= e(event_time_text($ev)) ?></span>
                <?php if (!empty($ev['location'])): ?><span><?= ev_icon('pin', 14) ?> <?= e($ev['location']) ?></span><?php endif; ?>
                <span><?= ev_icon('church', 14) ?> <?= e($ev['church_name']) ?></span>
            </p>
        </div>
        <nav class="rgx-links" aria-label="Event links">
            <a href="event-participants.php?id=<?= $id ?>"><?= ev_icon('users', 14) ?> Registrants</a>
            <a href="event-chat.php?id=<?= $id ?>"><?= ev_icon('mail', 14) ?> Community chat</a>
        </nav>
    </header>

    <?php if ($flash): ?><div class="alert success info-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert info-alert" role="alert"><?= e($error) ?></div><?php endif; ?>

    <div class="orx-layout">
        <div class="orx-main">
            <section class="orx-card" aria-labelledby="orx-current">
                <header class="orx-card-head">
                    <h2 id="orx-current">Current organizers</h2>
                    <span class="orx-count"><?= count($organizers) ?></span>
                </header>
                <?php foreach ($organizers as $o): ?>
                    <article class="orx-person">
                        <span class="rg-avatar <?= avatar_class($o['user_name']) ?>" aria-hidden="true"><?= e(person_initials($o['user_name'])) ?></span>
                        <div class="orx-person-t">
                            <h3><?= e($o['user_name']) ?> <span class="org-badge"><?= ev_icon('user', 11) ?> Organizer</span></h3>
                            <p><?= e($o['user_email']) ?><?= $o['user_phone'] ? ' &middot; ' . e($o['user_phone']) : '' ?></p>
                            <p class="orx-added">Added <?= e(date('j M Y', strtotime($o['assigned_at']))) ?><?= $o['assigned_by_name'] ? ' by ' . e($o['assigned_by_name']) : '' ?></p>
                        </div>
                        <form method="post" action="event-organizers.php?id=<?= $id ?>">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                            <input type="hidden" name="action" value="revoke">
                            <input type="hidden" name="user_id" value="<?= (int)$o['user_id'] ?>">
                            <button type="submit" class="orx-revoke" data-confirm="Remove <?= e($o['user_name']) ?> as organizer? They will lose access to the participant list, check-in and chat moderation for this event straight away."><?= ev_icon('trash', 14) ?> Revoke</button>
                        </form>
                    </article>
                <?php endforeach; ?>
                <?php if (!$organizers): ?>
                    <div class="orx-empty"><span><?= ev_icon('user', 20) ?></span><b>No organizers yet</b><p><?= $takes ? 'Pick someone below to help run this event.' : 'This event cannot have organizers yet.' ?></p></div>
                <?php endif; ?>
            </section>

            <?php if ($takes): ?>
                <section class="orx-card" id="assign" aria-labelledby="orx-assign">
                    <header class="orx-card-head">
                        <h2 id="orx-assign">Assign an organizer</h2>
                    </header>
                    <form method="get" action="event-organizers.php#assign" class="orx-search" role="search">
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <label class="orx-find"><?= ev_icon('search', 16) ?><input type="search" name="q" id="org-q" value="<?= e($q) ?>" placeholder="Search by name or email&hellip;" aria-label="Search public users by name or email" maxlength="80" autocomplete="off"></label>
                        <noscript><button type="submit" class="btn-new">Search</button></noscript>
                    </form>
                    <p class="orx-scope"><?= ev_icon('info', 13) ?> <?= $isSuper ? 'Showing every verified public user.' : 'Showing verified members of ' . e($ev['church_name']) . ' and anyone registered for this event.' ?></p>

                    <div class="orx-results org-results" id="org-results" aria-live="polite" data-url="event-organizers.php?id=<?= $id ?>&amp;format=json" data-csrf="<?= e($_SESSION['csrf']) ?>" data-post="event-organizers.php?id=<?= $id ?>">
                        <?php foreach ($results as $u): ?>
                            <article class="orx-person">
                                <span class="rg-avatar <?= e($u['avatar']) ?>" aria-hidden="true"><?= e($u['initials']) ?></span>
                                <div class="orx-person-t">
                                    <h3><?= e($u['name']) ?></h3>
                                    <p><?= e($u['email']) ?></p>
                                    <?php if ($u['tags']): ?><p class="orx-tags"><?php foreach ($u['tags'] as $t): ?><span class="<?= str_starts_with($t, 'Registered') ? 'is-reg' : '' ?>"><?= e($t) ?></span><?php endforeach; ?></p><?php endif; ?>
                                </div>
                                <form method="post" action="event-organizers.php?id=<?= $id ?>">
                                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                                    <input type="hidden" name="action" value="assign">
                                    <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                    <button type="submit" class="orx-assign"><?= ev_icon('plus', 14) ?> Assign</button>
                                </form>
                            </article>
                        <?php endforeach; ?>
                        <?php if (!$results): ?><p class="orx-none"><?= $q !== '' ? 'Nobody matches &ldquo;' . e($q) . '&rdquo;.' : 'No one to suggest yet. Try searching by name or email.' ?></p><?php endif; ?>
                    </div>
                </section>
            <?php else: ?>
                <p class="ann-empty">Organizers can only be added to one-off events that take registration. Turn on &ldquo;Requires Registration&rdquo; in <a href="event-form.php?id=<?= $id ?>">Edit event</a> first.</p>
            <?php endif; ?>
        </div>

        <aside class="orx-side" aria-label="What organizers can do">
            <h2><?= ev_icon('user', 16) ?> What organizers can do</h2>
            <p>Parishioners who help run <b>this event only</b>. They keep their normal account.</p>
            <ul class="orx-can">
                <li><?= ev_icon('users', 14) ?> See the participant list</li>
                <li><?= ev_icon('scan', 14) ?> Check people in with QR passes</li>
                <li><?= ev_icon('mail', 14) ?> Moderate the community chat</li>
            </ul>
            <h3>They cannot</h3>
            <ul class="orx-cannot">
                <li>Edit or delete the event</li>
                <li>Change registrations</li>
                <li>Email participants</li>
            </ul>
            <p class="orx-side-foot">You can revoke their access at any time. They are told by email when they are added.</p>
        </aside>
    </div>
</main>
<script>
// Live search: results update while typing (the Search button still works without JavaScript).
(function () {
    var box = document.getElementById('org-results'), input = document.getElementById('org-q');
    if (!box || !input) return;
    var timer = null, seq = 0;
    function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function draw(list, q) {
        if (!list.length) { box.innerHTML = '<p class="orx-none">' + (q ? 'Nobody matches &ldquo;' + esc(q) + '&rdquo;.' : 'No one to suggest yet. Try searching by name or email.') + '</p>'; return; }
        box.innerHTML = list.map(function (u) {
            return '<article class="orx-person"><span class="rg-avatar ' + esc(u.avatar) + '" aria-hidden="true">' + esc(u.initials) + '</span>' +
                '<div class="orx-person-t"><h3>' + esc(u.name) + '</h3><p>' + esc(u.email) + '</p>' +
                (u.tags.length ? '<p class="orx-tags">' + u.tags.map(function (t) { return '<span class="' + (t.indexOf('Registered') === 0 ? 'is-reg' : '') + '">' + esc(t) + '</span>'; }).join('') + '</p>' : '') + '</div>' +
                '<form method="post" action="' + esc(box.dataset.post) + '">' +
                '<input type="hidden" name="csrf" value="' + esc(box.dataset.csrf) + '"><input type="hidden" name="action" value="assign">' +
                '<input type="hidden" name="user_id" value="' + (+u.id) + '"><button type="submit" class="orx-assign">+ Assign</button></form></article>';
        }).join('');
    }
    input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () {
            var q = input.value.trim(), mine = ++seq;
            fetch(box.dataset.url + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) { if (mine === seq && d.ok) draw(d.results, q); })
                .catch(function () {});
        }, 250);
    });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
