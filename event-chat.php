<?php
// Event Community Chat: one private conversation per event.
//
//   Who can read and post: people registered for the event, its organizers, and the parish admins
//     (registration = confirmed place; there is no separate approval step in event_registrations).
//   Moderate (hide / restore): organizers and parish admins. Organizers cannot touch the
//     parish team's messages or other organizers' messages.
//   Official announcements and pinned messages: parish admins only.
//   After the event has ended the chat is read-only for everyone (moderation and pins still work, to tidy up).
//
//   GET  ?id=EVENT                     the page
//   GET  ?id=EVENT&format=json&sig=..  the conversation (polled every few seconds; "unchanged" when nothing moved)
//   POST action=post|hide|unhide|pin|unpin|read (+ csrf) -> JSON (or back to the page without JavaScript)
// Every request re-checks access from the database (includes/event_access.php), so a removed registration,
// a revoked organizer takes effect on the very next request.
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/login_gate.php';
require_signed_in('Event Chat');
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/event_access.php';
require __DIR__ . '/includes/chat_media.php';   // photos and videos

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
chat_media_ensure($pdo);

const CHAT_MAX_LEN = 1000;
const CHAT_SHOWN = 200;     // newest messages sent to the page
const CHAT_MAX_PINS = 5;

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$ev = ev_find($pdo, $id);
$acc = $ev ? ev_access($pdo, $ev) : null;
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$wantsJson = ($_GET['format'] ?? '') === 'json' || ($isPost && ($_POST['ajax'] ?? '') === '1');

function chat_reply(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

if (!$ev || !ev_can($acc, 'chat.read')) {
    if ($wantsJson) chat_reply(['ok' => false, 'msg' => 'You do not have access to this chat.'], 403);
    $_SESSION['event_flash'] = 'The community chat is for people registered for the event.';
    header('Location: ' . ($ev ? 'event.php?id=' . $id : 'events.php'));
    exit;
}
$isMod = ev_can($acc, 'chat.moderate');

/** User ids of this event's active organizers, as keys. */
function chat_organizer_ids(PDO $pdo, int $eventId): array
{
    $st = $pdo->prepare('SELECT user_id FROM event_organizers WHERE event_id = ? AND revoked_at IS NULL');
    $st->execute([$eventId]);
    return array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
}

/** May this moderator hide / restore this message? Admins: any. Organizers: participants' messages and their own. */
function chat_can_hide(array $acc, array $msg, array $orgIds): bool
{
    if ($acc['admin']) return true;
    if (!$acc['organizer'] || $msg['author_type'] !== 'user') return false;
    $author = (int)$msg['author_id'];
    return $author === $acc['id'] || !isset($orgIds[$author]);
}

/** "Today", "Yesterday" or "Monday, 16 November" for the day separators. */
function chat_day_label(string $at): string
{
    $d = date('Y-m-d', strtotime($at));
    if ($d === date('Y-m-d')) return 'Today';
    if ($d === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    return date($d >= date('Y-01-01') ? 'l, j F' : 'l, j F Y', strtotime($at));
}

/** Everything the page needs to draw the conversation, already filtered for this viewer. */
function chat_payload(PDO $pdo, array $ev, array $acc, bool $isMod): array
{
    $eventId = (int)$ev['event_id'];
    $orgIds = chat_organizer_ids($pdo, $eventId);
    $canPin = ev_can($acc, 'chat.pin');

    $shape = function (array $m) use ($acc, $isMod, $orgIds, $canPin): array {
        $author = (int)$m['author_id'];
        $isUser = $m['author_type'] === 'user';
        return [
            'id'           => (int)$m['message_id'],
            'name'         => $m['author_name'],
            'initials'     => person_initials($m['author_name']),
            'avatar'       => avatar_class($m['author_name']),
            'badge'        => !$isUser ? 'Parish team' : (isset($orgIds[$author]) ? 'Organizer' : ''),
            'mine'         => $m['author_type'] === $acc['type'] && $author === $acc['id'],
            'time'         => date('j M, g:i A', strtotime($m['created_at'])),
            'iso'          => date('c', strtotime($m['created_at'])),
            'ts'           => strtotime($m['created_at']),                 // groups messages sent close together
            'clock'        => date('g:i A', strtotime($m['created_at'])),
            'day'          => date('Y-m-d', strtotime($m['created_at'])),
            'day_label'    => chat_day_label($m['created_at']),
            'body'         => $m['body'],
            'media'        => $m['media_file'] ? ['kind' => $m['media_kind'], 'url' => 'event-chat-media.php?m=' . (int)$m['message_id'], 'w' => (int)$m['media_w'], 'h' => (int)$m['media_h'], 'size' => chat_media_size_text((int)$m['media_size'])] : null,
            'announcement' => (bool)$m['is_announcement'],
            'pinned'       => $m['pinned_at'] !== null,
            'hidden'       => $m['hidden_at'] !== null,
            'can_hide'     => $isMod && chat_can_hide($acc, $m, $orgIds),
            'can_pin'      => $canPin && $m['hidden_at'] === null,
        ];
    };

    $st = $pdo->prepare('SELECT * FROM event_chat_messages WHERE event_id = ?' . ($isMod ? '' : ' AND hidden_at IS NULL')
        . ' ORDER BY message_id DESC LIMIT ' . CHAT_SHOWN);
    $st->execute([$eventId]);
    $messages = array_map($shape, array_reverse($st->fetchAll()));

    // Pinned messages are fetched on their own, so a pin stays at the top even when it is older than the newest 200.
    $st = $pdo->prepare('SELECT * FROM event_chat_messages WHERE event_id = ? AND pinned_at IS NOT NULL AND hidden_at IS NULL ORDER BY pinned_at DESC LIMIT ' . CHAT_MAX_PINS);
    $st->execute([$eventId]);
    $pinned = array_map($shape, $st->fetchAll());

    $me = [
        'can_post'     => ev_can($acc, 'chat.post'),
        'can_announce' => ev_can($acc, 'chat.announce'),
        'closed'       => $acc['closed'],
        'moderator'    => $isMod,
    ];
    $data = ['messages' => $messages, 'pinned' => $pinned, 'me' => $me];
    return ['ok' => true, 'sig' => md5(json_encode($data))] + $data;
}

// ---- Changes --------------------------------------------------------------------------------------
if ($isPost) {
    $action = $_POST['action'] ?? '';
    $fail = function (string $msg, int $status = 400) use ($wantsJson, $id) {
        if ($wantsJson) chat_reply(['ok' => false, 'msg' => $msg], $status);
        $_SESSION['chat_flash'] = $msg;
        header('Location: event-chat.php?id=' . $id);
        exit;
    };
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) $fail('Your session expired. Please reload the page.', 403);

    /** The message named in the form, only if it belongs to THIS event. */
    $findMsg = function () use ($pdo, $id, $fail): array {
        $st = $pdo->prepare('SELECT * FROM event_chat_messages WHERE message_id = ? AND event_id = ?');
        $st->execute([(int)($_POST['message_id'] ?? 0), $id]);
        return $st->fetch() ?: $fail('That message no longer exists.', 404);
    };

    if ($action === 'read') {
        // Read receipt: only moves this person's own "seen up to" marker forward.
        ev_chat_mark_read($pdo, $id, $acc['type'], $acc['id'], (int)($_POST['last_id'] ?? 0));
        chat_reply(['ok' => true]);
    } elseif ($action === 'post') {
        $announce = ($_POST['announce'] ?? '') === '1';
        if ($acc['closed']) $fail('This event has ended, so its chat is now read-only.', 403);
        if ($announce && !ev_can($acc, 'chat.announce')) $fail('Only the parish team can post official announcements.', 403);
        if (!ev_can($acc, 'chat.post')) $fail('You cannot post in this chat.', 403);
        // Plain text only: line breaks kept, other control characters removed. It is escaped when drawn.
        $body = trim(preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", (string)($_POST['body'] ?? ''))) ?? '');
        $body = preg_replace("/\n{3,}/", "\n\n", $body);
        $hasFile = isset($_FILES['media']) && (int)$_FILES['media']['error'] !== UPLOAD_ERR_NO_FILE;
        if ($body === '' && !$hasFile) $fail('Write a message or add a photo or video first.');
        if (mb_strlen($body) > CHAT_MAX_LEN) $fail('Messages can be up to ' . CHAT_MAX_LEN . ' characters.');
        // Flood control: one message every 2 seconds, at most 20 a minute, per person per event.
        $st = $pdo->prepare('SELECT COALESCE(SUM(created_at > NOW() - INTERVAL 2 SECOND), 0), COUNT(*) FROM event_chat_messages
                              WHERE event_id = ? AND author_type = ? AND author_id = ? AND created_at > NOW() - INTERVAL 1 MINUTE');
        $st->execute([$id, $acc['type'], $acc['id']]);
        [$recent, $perMinute] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
        if ($recent > 0 || $perMinute >= 20) $fail('You are sending messages too quickly. Please wait a moment.', 429);
        $media = null;
        if ($hasFile) {
            if ($announce) $fail('Official announcements are text only. Send the photo or video as a normal message.');
            $st = $pdo->prepare('SELECT COUNT(*) FROM event_chat_messages WHERE event_id = ? AND author_type = ? AND author_id = ? AND media_file IS NOT NULL AND created_at > NOW() - INTERVAL 10 MINUTE');
            $st->execute([$id, $acc['type'], $acc['id']]);
            if ((int)$st->fetchColumn() >= 10) $fail('You have sent a lot of photos and videos just now. Please wait a few minutes.', 429);
            [$okFile, $media] = chat_media_store($_FILES['media']);
            if (!$okFile) $fail($media);
        }

        $st = $acc['type'] === 'admin'
            ? $pdo->prepare('SELECT admin_name FROM admin WHERE admin_id = ?')
            : $pdo->prepare('SELECT user_name FROM user WHERE user_id = ?');
        $st->execute([$acc['id']]);
        $name = (string)($st->fetchColumn() ?: 'Member');
        $pdo->prepare('INSERT INTO event_chat_messages (event_id, author_type, author_id, author_name, body, media_file, media_kind, media_mime, media_size, media_w, media_h, is_announcement) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $acc['type'], $acc['id'], mb_substr($name, 0, 100), $body, $media['file'] ?? null, $media['kind'] ?? null, $media['mime'] ?? null, $media['size'] ?? null, $media['w'] ?? null, $media['h'] ?? null, $announce ? 1 : 0]);
        ev_chat_mark_read($pdo, $id, $acc['type'], $acc['id'], (int)$pdo->lastInsertId());   // your own message is never "unread"
    } elseif ($action === 'hide' || $action === 'unhide') {
        if (!$isMod) $fail('Only moderators can hide messages.', 403);
        $msg = $findMsg();
        if (!chat_can_hide($acc, $msg, chat_organizer_ids($pdo, $id))) $fail('Organizers cannot hide messages from the parish team or other organizers.', 403);
        if ($action === 'hide') {   // a hidden message is also taken off the pinned bar
            $pdo->prepare('UPDATE event_chat_messages SET hidden_at = NOW(), hidden_by_type = ?, hidden_by_id = ?, pinned_at = NULL, pinned_by = NULL WHERE message_id = ? AND event_id = ?')
                ->execute([$acc['type'], $acc['id'], (int)$msg['message_id'], $id]);
        } else {
            $pdo->prepare('UPDATE event_chat_messages SET hidden_at = NULL, hidden_by_type = NULL, hidden_by_id = NULL WHERE message_id = ? AND event_id = ?')
                ->execute([(int)$msg['message_id'], $id]);
        }
    } elseif ($action === 'pin' || $action === 'unpin') {
        if (!ev_can($acc, 'chat.pin')) $fail('Only the parish team can pin messages.', 403);
        $msg = $findMsg();
        if ($action === 'pin') {
            if ($msg['hidden_at'] !== null) $fail('Restore the message before pinning it.');
            $st = $pdo->prepare('SELECT COUNT(*) FROM event_chat_messages WHERE event_id = ? AND pinned_at IS NOT NULL AND message_id <> ?');
            $st->execute([$id, (int)$msg['message_id']]);
            if ((int)$st->fetchColumn() >= CHAT_MAX_PINS) $fail('Up to ' . CHAT_MAX_PINS . ' messages can be pinned. Unpin one first.');
            $pdo->prepare('UPDATE event_chat_messages SET pinned_at = NOW(), pinned_by = ? WHERE message_id = ? AND event_id = ?')
                ->execute([$acc['id'], (int)$msg['message_id'], $id]);
        } else {
            $pdo->prepare('UPDATE event_chat_messages SET pinned_at = NULL, pinned_by = NULL WHERE message_id = ? AND event_id = ?')
                ->execute([(int)$msg['message_id'], $id]);
        }
    } else {
        $fail('Unknown action.');
    }
    if ($wantsJson) chat_reply(chat_payload($pdo, $ev, ev_access($pdo, $ev), $isMod));
    header('Location: event-chat.php?id=' . $id . '#chat-end');
    exit;
}

if ($wantsJson) {
    $data = chat_payload($pdo, $ev, $acc, $isMod);
    if (hash_equals($data['sig'], (string)($_GET['sig'] ?? ''))) chat_reply(['ok' => true, 'unchanged' => true]);   // nothing new: tiny reply
    chat_reply($data);
}

$flash = $_SESSION['chat_flash'] ?? null;
unset($_SESSION['chat_flash']);
$initial = chat_payload($pdo, $ev, $acc, $isMod);
$lastRead = ev_chat_last_read($pdo, $id, $acc['type'], $acc['id']);   // where the "New messages" line goes
$roleLabel = $acc['admin'] ? 'Parish team' : ($acc['organizer'] ? 'Organizer' : 'Participant');

$pageTitle = 'Community Chat';
$activeNav = 'services';
include __DIR__ . '/includes/header.php';
?>
<main class="rg-page chat-page">
    <a class="chat-back" href="event.php?id=<?= $id ?>"><?= ev_icon('left', 14) ?> Event page</a>
    <section class="chat-hero" aria-labelledby="chat-title">
        <span class="chat-hero-ico" aria-hidden="true"><?= ev_icon('chat', 26) ?></span>
        <div class="chat-hero-text">
            <p class="chat-hero-kicker">Community chat</p>
            <h1 id="chat-title"><?= e($ev['title']) ?></h1>
            <p class="chat-hero-meta">
                <span><?= ev_icon('calendar', 14) ?> <?= e(date('D, j M Y', strtotime($ev['event_date']))) ?></span>
                <span><?= ev_icon('clock', 14) ?> <?= e(event_time_text($ev)) ?></span>
                <span><?= ev_icon('church', 14) ?> <?= e($ev['church_name']) ?></span>
            </p>
        </div>
        <div class="chat-hero-side">
            <span class="chat-role">You &middot; <?= e($roleLabel) ?></span>
            <nav class="chat-hero-links" aria-label="Event tools">
                <?php if (ev_can($acc, 'participants.view')): ?><a href="event-participants.php?id=<?= $id ?>"><?= ev_icon('users', 14) ?> Participants</a><?php endif; ?>
                <?php if (ev_can($acc, 'organizers.manage')): ?><a href="event-organizers.php?id=<?= $id ?>"><?= ev_icon('user', 14) ?> Organizers</a><?php endif; ?>
            </nav>
        </div>
    </section>
    <?php if ($flash): ?><div class="alert info-alert" role="alert"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($isMod && !$acc['closed']): ?>
        <p class="chat-tip"><?= ev_icon('shield', 15) ?> <span><b>You're a moderator.</b> Hover over a message to hide it<?= ev_can($acc, 'chat.pin') ? ', or pin it to the top' : '' ?>. Hidden messages stay faded for moderators only.</span></p>
    <?php endif; ?>

    <section class="chat-box" aria-label="Community chat">
        <div class="chat-closed" id="chat-closed" role="status" <?= $acc['closed'] ? '' : 'hidden' ?>><?= ev_icon('clock', 15) ?> This event has ended. The chat is now read-only.</div>
        <div class="chat-pins" id="chat-pins" aria-label="Pinned messages" hidden></div>
        <div class="chat-list" id="chat-list" role="log" aria-live="polite" aria-label="Messages" tabindex="0"
             data-url="event-chat.php?id=<?= $id ?>&amp;format=json" data-post="event-chat.php?id=<?= $id ?>" data-csrf="<?= e($_SESSION['csrf']) ?>"
             data-last-read="<?= $lastRead ?>" data-event="<?= $id ?>"></div>
        <noscript><p class="ann-empty">Please turn on JavaScript to see the conversation.</p></noscript>
        <span id="chat-end"></span>
        <button type="button" class="chat-jump" id="chat-jump" hidden>New messages &darr;</button>
        <form method="post" action="event-chat.php?id=<?= $id ?>" class="chat-form" id="chat-form" enctype="multipart/form-data" <?= ev_can($acc, 'chat.post') ? '' : 'hidden' ?>>
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="post">
            <label for="chat-body" class="sr-only">Message</label>
            <?php if (ev_can($acc, 'chat.announce')): ?>
                <label class="chat-announce"><input type="checkbox" name="announce" value="1" id="chat-announce"> <span><?= ev_icon('megaphone', 13) ?> Post as official announcement</span></label>
            <?php endif; ?>
            <div class="chat-attach-preview" id="chat-preview" hidden>
                <span class="chat-attach-thumb" id="chat-thumb"></span>
                <span class="chat-attach-t"><b id="chat-file-name"></b><small id="chat-file-info"></small><span class="chat-progress" id="chat-progress" hidden><i></i></span></span>
                <button type="button" class="chat-attach-x" id="chat-file-x" aria-label="Remove the attachment" title="Remove">&times;</button>
            </div>
            <div class="chat-compose">
                <label class="chat-attach" title="Add a photo or video" aria-label="Add a photo or video">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/></svg>
                    <input type="file" name="media" id="chat-file" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/webm,video/quicktime" class="sr-only">
                </label>
                <button type="button" class="chat-attach chat-cam" id="chat-cam" title="Take a photo or video" aria-label="Take a photo or video with the camera">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/></svg>
                </button>
                <input type="file" id="chat-cam-photo" accept="image/*" capture="environment" class="sr-only" tabindex="-1" aria-hidden="true">
                <input type="file" id="chat-cam-video" accept="video/*" capture="environment" class="sr-only" tabindex="-1" aria-hidden="true">
                <textarea id="chat-body" name="body" rows="1" maxlength="<?= CHAT_MAX_LEN ?>" placeholder="Write a message, or add a photo or video…"></textarea>
                <button type="submit" class="chat-send" id="chat-send" aria-label="Send message" title="Send (Enter)"><?= ev_icon('send', 18) ?></button>
            </div>
            <p class="chat-attach-hint">Photos up to 8 MB, videos up to 30 MB. You can also paste or drag a photo here.</p>
        </form>
        <div class="chat-drop" id="chat-drop" hidden><span>Drop the photo or video to send it</span></div>
        <div class="chat-cam-menu" id="chat-cam-menu" hidden>
            <button type="button" data-cam="photo"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/></svg> Take a photo</button>
            <button type="button" data-cam="video"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 8-6 4 6 4V8Z"/><rect width="14" height="12" x="2" y="6" rx="2"/></svg> Record a video</button>
        </div>
        <dialog class="chat-camdlg" id="chat-camdlg" aria-label="Camera">
            <header><b>Camera</b><button type="button" class="chat-viewer-x" id="chat-cam-close" aria-label="Close the camera">&times;</button></header>
            <div class="chat-cam-stage"><video id="chat-cam-live" playsinline muted autoplay></video><span class="chat-cam-rec" id="chat-cam-rec" hidden>&#9679; <span id="chat-cam-time">0:00</span></span><p class="chat-cam-msg" id="chat-cam-msg">Starting the camera&hellip;</p></div>
            <div class="chat-cam-btns">
                <button type="button" class="chat-cam-flip" id="chat-cam-flip" title="Switch camera" aria-label="Switch camera" hidden><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 7h-3l-2-3H9L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2Z"/><path d="m15 13-3-3-3 3"/><path d="M12 10v6"/></svg></button>
                <button type="button" class="chat-cam-shot" id="chat-cam-shot" disabled>Take photo</button>
                <button type="button" class="chat-cam-video" id="chat-cam-vid" disabled>Record video</button>
            </div>
            <p class="chat-cam-note">Videos stop by themselves after 60 seconds.</p>
        </dialog>
        <dialog class="chat-viewer" id="chat-viewer" aria-label="Photo">
            <button type="button" class="chat-viewer-x" id="chat-viewer-x" aria-label="Close">&times;</button>
            <img id="chat-viewer-img" alt="">
            <a class="chat-viewer-open" id="chat-viewer-open" href="#" target="_blank" rel="noopener">Open full size</a>
        </dialog>
        <p class="chat-err" id="chat-err" role="alert" hidden></p>
    </section>
</main>
<script>
(function () {
    var list = document.getElementById('chat-list'), form = document.getElementById('chat-form'), body = document.getElementById('chat-body');
    var pins = document.getElementById('chat-pins'), jump = document.getElementById('chat-jump'), announce = document.getElementById('chat-announce');
    var err = document.getElementById('chat-err'), closedNote = document.getElementById('chat-closed');
    var initial = <?= json_encode($initial, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var sig = '', dividerAfter = +list.dataset.lastRead, sentRead = dividerAfter, newestId = 0, pending = 0, baseTitle = document.title;

    // Every value from the server is escaped before it goes into the page.
    function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function showErr(msg) { err.textContent = msg; err.hidden = !msg; }

    var ico = <?= json_encode(['megaphone' => ev_icon('megaphone', 14), 'pinned' => ev_icon('pinned', 13), 'chat' => ev_icon('chat', 30)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    // Moderation buttons: shown under the bubble when the message is hovered or focused (always on touch screens).
    function tools(m) {
        var t = '';
        if (m.can_pin) t += '<button type="button" data-act="' + (m.pinned ? 'unpin' : 'pin') + '" data-mid="' + m.id + '">' + (m.pinned ? 'Unpin' : 'Pin') + '</button>';
        if (m.can_hide) t += '<button type="button" data-act="' + (m.hidden ? 'unhide' : 'hide') + '" data-mid="' + m.id + '" class="is-warn">' + (m.hidden ? 'Restore' : 'Hide') + '</button>';
        return t ? '<div class="chat-tools">' + t + '</div>' : '';
    }
    function badge(m) { return m.badge ? ' <span class="chat-badge is-' + (m.badge === 'Organizer' ? 'org' : 'team') + '">' + esc(m.badge) + '</span>' : ''; }
    function flags(m) {
        return (m.pinned ? '<span class="chat-flag is-pin">' + ico.pinned + ' Pinned</span>' : '') +
               (m.hidden ? '<span class="chat-flag">Hidden</span>' : '');
    }
    // A photo opens in the viewer; a video plays in the bubble. Sizes are reserved so the list does not jump while loading.
    function media(m) {
        if (!m.media) return '';
        var u = esc(m.media.url);
        if (m.media.kind === 'video') return '<video class="chat-video" src="' + u + '" controls preload="metadata" playsinline></video>';
        var ratio = m.media.w && m.media.h ? ' style="aspect-ratio: ' + m.media.w + ' / ' + m.media.h + '"' : '';
        return '<button type="button" class="chat-photo" data-full="' + u + '" aria-label="Open the photo from ' + esc(m.name) + '"><img src="' + u + '" alt="Photo from ' + esc(m.name) + '" loading="lazy"' + ratio + '></button>';
    }
    // cont = same person as the message just above, within 5 minutes: no repeated avatar and name.
    function msgHtml(m, cont) {
        if (m.announcement) {
            return '<article class="chat-msg is-announce' + (m.hidden ? ' is-hidden' : '') + '" id="m' + m.id + '"><div class="chat-ann">' +
                '<p class="chat-ann-head"><span class="chat-ann-ico">' + ico.megaphone + '</span> Official announcement' + flags(m) + '</p>' +
                '<p class="chat-text">' + esc(m.body) + '</p>' +
                '<p class="chat-ann-foot"><b>' + esc(m.name) + '</b>' + badge(m) + ' <time datetime="' + esc(m.iso) + '">' + esc(m.clock) + '</time></p>' +
                '</div>' + tools(m) + '</article>';
        }
        return '<article class="chat-msg' + (m.mine ? ' is-mine' : '') + (cont ? ' is-cont' : '') + (m.hidden ? ' is-hidden' : '') + '" id="m' + m.id + '">' +
            (m.mine ? '' : '<span class="rg-avatar sm ' + esc(m.avatar) + '" aria-hidden="true">' + (cont ? '' : esc(m.initials)) + '</span>') +
            '<div class="chat-col">' +
            (!m.mine && !cont ? '<p class="chat-meta"><b>' + esc(m.name) + '</b>' + badge(m) + '</p>' : '') +
            '<div class="chat-bubble' + (m.media ? ' has-media' : '') + (m.media && !m.body ? ' is-media-only' : '') + '">' + media(m) + (m.body ? '<p class="chat-text">' + esc(m.body) + '</p>' : '') +
            '<p class="chat-stamp">' + flags(m) + '<time datetime="' + esc(m.iso) + '" title="' + esc(m.time) + '">' + esc(m.clock) + '</time></p></div>' +
            tools(m) + '</div></article>';
    }

    function draw(d) {
        if (d.unchanged || d.sig === sig) return;
        sig = d.sig;
        var atBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 60, before = newestId;
        var html = '', divided = false, prev = null;
        d.messages.forEach(function (m) {
            var newDay = !prev || prev.day !== m.day, newHere = !divided && dividerAfter && m.id > dividerAfter && !m.mine;
            if (newDay) html += '<p class="chat-day"><span>' + esc(m.day_label) + '</span></p>';
            if (newHere) { html += '<p class="chat-divider"><span>New messages</span></p>'; divided = true; }
            var cont = !newDay && !newHere && prev && !prev.announcement && prev.name === m.name && prev.mine === m.mine && m.ts - prev.ts < 300;
            html += msgHtml(m, cont);
            prev = m;
        });
        list.innerHTML = html || '<div class="chat-empty"><span>' + ico.chat + '</span><b>No messages yet</b><p>' + (d.me.can_post ? 'Say hello to everyone coming to this event!' : 'Messages from participants will appear here.') + '</p></div>';
        pins.innerHTML = d.pinned.map(function (m) {
            return '<a class="chat-pin" href="#m' + m.id + '"><span class="chat-pin-ico">' + (m.announcement ? ico.megaphone : ico.pinned) + '</span><span class="chat-pin-t"><b>' + (m.announcement ? 'Announcement' : 'Pinned') + ' &middot; ' + esc(m.name) + '</b><span>' + esc(m.body || (m.media ? (m.media.kind === 'video' ? 'Video' : 'Photo') : '')) + '</span></span></a>';
        }).join('');
        pins.hidden = !d.pinned.length;
        form.hidden = !d.me.can_post;
        closedNote.hidden = !d.me.closed;

        var others = d.messages.filter(function (m) { return !m.mine && !m.hidden; });
        newestId = d.messages.length ? d.messages[d.messages.length - 1].id : 0;
        var fresh = before ? others.filter(function (m) { return m.id > before; }).length : 0;
        if (atBottom || !before) list.scrollTop = list.scrollHeight;
        else if (fresh) jump.hidden = false;
        if (document.hidden && fresh) { pending += fresh; document.title = '(' + pending + ') ' + baseTitle; }
        markRead();
    }

    // Read receipt: only while the page is actually being looked at.
    function markRead() {
        if (document.hidden || newestId <= sentRead) return;
        sentRead = newestId;
        var fd = new FormData();
        fd.set('csrf', list.dataset.csrf); fd.set('ajax', '1'); fd.set('action', 'read'); fd.set('last_id', newestId);
        fetch(list.dataset.post, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () { sentRead = 0; });
    }

    function send(fields) {
        var fd = new FormData();
        fd.set('csrf', list.dataset.csrf); fd.set('ajax', '1');
        Object.keys(fields).forEach(function (k) { fd.set(k, fields[k]); });
        return fetch(list.dataset.post, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (!d.ok) { showErr(d.msg); return false; } showErr(''); draw(d); return true; })
            .catch(function () { showErr('Could not reach the server. Please try again.'); return false; });
    }

    function poll() {
        if (document.hidden && pending > 20) return;   // keep the badge counting in the background, but not forever
        fetch(list.dataset.url + '&sig=' + encodeURIComponent(sig), { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { if (r.status === 403) { location.href = 'event.php?id=' + list.dataset.event; } return r.json(); })
            .then(function (d) { if (d && d.ok) draw(d); })
            .catch(function () {});
    }

    // ---- Photos and videos --------------------------------------------------------------------------------------
    var fileIn = document.getElementById('chat-file'), preview = document.getElementById('chat-preview'), thumb = document.getElementById('chat-thumb');
    var fName = document.getElementById('chat-file-name'), fInfo = document.getElementById('chat-file-info'), prog = document.getElementById('chat-progress');
    var drop = document.getElementById('chat-drop'), picked = null, thumbUrl = '';
    var IMG_MAX = 8 * 1048576, VID_MAX = 30 * 1048576, TYPES = /^(image\/(jpeg|png|webp|gif)|video\/(mp4|webm|quicktime))$/;
    function mb(b) { return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
    function clearFile() {
        picked = null; fileIn.value = ''; preview.hidden = true; prog.hidden = true;
        if (thumbUrl) { URL.revokeObjectURL(thumbUrl); thumbUrl = ''; }
        thumb.innerHTML = '';
    }
    // A photo is made smaller in the browser (at most 1600 px, JPEG): quicker to send on mobile data, and the
    // camera's hidden details (such as where it was taken) are not copied into the new picture. GIFs are kept as they are.
    function shrink(file) {
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return Promise.resolve(file);
        return new Promise(function (ok) {
            var img = new Image(), url = URL.createObjectURL(file);
            img.onload = function () {
                var k = Math.min(1, 1600 / Math.max(img.naturalWidth, img.naturalHeight));
                var c = document.createElement('canvas');
                c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
                var x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(url);
                c.toBlob(function (b) { ok(b && b.size < file.size * 1.2 ? new File([b], (file.name || 'photo').replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file); }, 'image/jpeg', 0.85);
            };
            img.onerror = function () { URL.revokeObjectURL(url); ok(file); };
            img.src = url;
        });
    }
    function pick(file) {
        if (!file) return;
        if (!TYPES.test(file.type)) { showErr('Only photos (JPG, PNG, WebP, GIF) and videos (MP4, WebM, MOV) can be sent.'); return; }
        var isVid = file.type.indexOf('video/') === 0;
        if (file.size > (isVid ? VID_MAX : IMG_MAX * 4)) { showErr('That ' + (isVid ? 'video' : 'photo') + ' is too big (' + mb(file.size) + '). The limit is ' + (isVid ? '30 MB' : '8 MB') + '.'); return; }
        showErr('');
        shrink(file).then(function (f) {
            if (!isVid && f.size > IMG_MAX) { showErr('That photo is too big (' + mb(f.size) + '). The limit is 8 MB.'); return; }
            picked = f;
            if (thumbUrl) URL.revokeObjectURL(thumbUrl);
            thumbUrl = URL.createObjectURL(f);
            thumb.innerHTML = isVid ? '<video src="' + thumbUrl + '" muted playsinline></video><span class="chat-attach-play">&#9658;</span>' : '<img src="' + thumbUrl + '" alt="">';
            fName.textContent = isVid ? 'Video' : 'Photo';
            fInfo.textContent = mb(f.size) + ' · add a caption below if you like';
            preview.hidden = false; prog.hidden = true;
            body.focus();
        });
    }
    fileIn.addEventListener('change', function () { pick(fileIn.files[0]); });
    camera();
    document.getElementById('chat-file-x').addEventListener('click', clearFile);
    body.addEventListener('paste', function (e) {   // paste a screenshot or copied photo straight in
        var item = Array.prototype.find.call((e.clipboardData || {}).items || [], function (i) { return i.kind === 'file' && /^(image|video)\//.test(i.type); });
        if (item) { e.preventDefault(); pick(item.getAsFile()); }
    });
    var box = document.querySelector('.chat-box'), depth = 0;
    if (!form.hidden) {
        box.addEventListener('dragenter', function (e) { if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') >= 0) { depth++; drop.hidden = false; } });
        box.addEventListener('dragleave', function () { if (--depth <= 0) { depth = 0; drop.hidden = true; } });
        box.addEventListener('dragover', function (e) { e.preventDefault(); });
        box.addEventListener('drop', function (e) { e.preventDefault(); depth = 0; drop.hidden = true; if (e.dataTransfer.files[0]) pick(e.dataTransfer.files[0]); });
    }

    // ---- The camera --------------------------------------------------------------------------------------------
    // A phone opens its own camera app (the file inputs with capture). A computer shows the webcam here: take a
    // photo, or record a short video (up to 60 seconds). Either way the result goes to the same preview as a chosen file.
    function camera() {
        var btn = document.getElementById('chat-cam'), menu = document.getElementById('chat-cam-menu');
        var inPhoto = document.getElementById('chat-cam-photo'), inVideo = document.getElementById('chat-cam-video');
        var dlg = document.getElementById('chat-camdlg'), live = document.getElementById('chat-cam-live'), msg = document.getElementById('chat-cam-msg');
        var shot = document.getElementById('chat-cam-shot'), vid = document.getElementById('chat-cam-vid'), flip = document.getElementById('chat-cam-flip');
        var recBadge = document.getElementById('chat-cam-rec'), recTime = document.getElementById('chat-cam-time');
        var phone = matchMedia('(pointer: coarse)').matches && /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent);
        var stream = null, rec = null, chunks = [], timer = null, facing = 'user', started = 0;
        if (!btn) return;
        inPhoto.addEventListener('change', function () { pick(inPhoto.files[0]); inPhoto.value = ''; });
        inVideo.addEventListener('change', function () { pick(inVideo.files[0]); inVideo.value = ''; });

        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            if (phone) { menu.hidden = !menu.hidden; return; }        // phone: choose photo or video, then its camera opens
            open();
        });
        menu.addEventListener('click', function (e) {
            var b = e.target.closest('[data-cam]');
            if (!b) return;
            menu.hidden = true;
            (b.dataset.cam === 'video' ? inVideo : inPhoto).click();
        });
        document.addEventListener('click', function (e) { if (!menu.hidden && !menu.contains(e.target)) menu.hidden = true; });

        function stop() {
            clearInterval(timer);
            if (rec && rec.state !== 'inactive') { rec.onstop = null; rec.stop(); }
            rec = null; recBadge.hidden = true; vid.textContent = 'Record video'; vid.classList.remove('is-rec');
            if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
            stream = null; live.srcObject = null;
        }
        function start() {
            stop();
            shot.disabled = vid.disabled = true; msg.hidden = false; msg.textContent = 'Starting the camera…';
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.isSecureContext) {
                msg.textContent = 'The camera only works on a secure (https) address. Use the photo button to choose a file instead.';
                return;
            }
            navigator.mediaDevices.getUserMedia({ video: { facingMode: facing, width: { ideal: 1280 }, height: { ideal: 720 } }, audio: true })
                .catch(function () { return navigator.mediaDevices.getUserMedia({ video: { facingMode: facing }, audio: false }); })
                .then(function (s) {
                    stream = s; live.srcObject = s; msg.hidden = true;
                    shot.disabled = false; vid.disabled = typeof MediaRecorder === 'undefined';
                    navigator.mediaDevices.enumerateDevices().then(function (d) { flip.hidden = d.filter(function (x) { return x.kind === 'videoinput'; }).length < 2; });
                })
                .catch(function () { msg.textContent = 'The camera could not be opened. Check that the browser may use it, or use the photo button instead.'; });
        }
        function open() { if (dlg.showModal) dlg.showModal(); start(); }
        function close() { stop(); if (dlg.open) dlg.close(); }
        document.getElementById('chat-cam-close').addEventListener('click', close);
        dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
        flip.addEventListener('click', function () { facing = facing === 'user' ? 'environment' : 'user'; start(); });

        shot.addEventListener('click', function () {
            if (!stream || !live.videoWidth) return;
            var c = document.createElement('canvas');
            c.width = live.videoWidth; c.height = live.videoHeight;
            c.getContext('2d').drawImage(live, 0, 0);
            c.toBlob(function (b) { if (!b) return; close(); pick(new File([b], 'photo.jpg', { type: 'image/jpeg' })); }, 'image/jpeg', 0.9);
        });
        vid.addEventListener('click', function () {
            if (!stream) return;
            if (rec) { rec.stop(); return; }                          // second press: stop and use it
            var type = ['video/mp4', 'video/webm;codecs=vp9,opus', 'video/webm'].find(function (t) { return MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(t); }) || '';
            try { rec = new MediaRecorder(stream, type ? { mimeType: type, videoBitsPerSecond: 2500000 } : undefined); } catch (x) { msg.hidden = false; msg.textContent = 'This browser cannot record video. Use the photo button to choose a video file.'; return; }
            chunks = [];
            rec.ondataavailable = function (e) { if (e.data && e.data.size) chunks.push(e.data); };
            rec.onstop = function () {
                var mime = (rec && rec.mimeType || type || 'video/webm').split(';')[0];
                var blob = new Blob(chunks, { type: mime });
                close();
                if (blob.size) pick(new File([blob], 'video.' + (mime === 'video/mp4' ? 'mp4' : 'webm'), { type: mime }));
            };
            rec.start(1000);
            started = Date.now(); recBadge.hidden = false; recTime.textContent = '0:00';
            vid.textContent = 'Stop & use'; vid.classList.add('is-rec'); shot.disabled = true;
            timer = setInterval(function () {
                var sec = Math.floor((Date.now() - started) / 1000);
                recTime.textContent = Math.floor(sec / 60) + ':' + ('0' + sec % 60).slice(-2);
                if (sec >= 60 && rec && rec.state === 'recording') rec.stop();
            }, 250);
        });
    }

    // The photo viewer
    var viewer = document.getElementById('chat-viewer'), vImg = document.getElementById('chat-viewer-img'), vOpen = document.getElementById('chat-viewer-open');
    list.addEventListener('click', function (e) {
        var p = e.target.closest('.chat-photo');
        if (!p) return;
        vImg.src = p.dataset.full; vOpen.href = p.dataset.full;
        if (viewer.showModal) viewer.showModal(); else window.open(p.dataset.full, '_blank');
    });
    document.getElementById('chat-viewer-x').addEventListener('click', function () { viewer.close(); });
    viewer.addEventListener('click', function (e) { if (e.target === viewer) viewer.close(); });

    // Sending: text, a file, or both. A file goes up with a progress bar.
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = body.value.trim();
        if (!text && !picked) return;
        if (picked && announce && announce.checked) { showErr('Official announcements are text only. Untick it to send the photo or video.'); return; }
        var btn = document.getElementById('chat-send');
        btn.disabled = true;
        var fd = new FormData();
        fd.set('csrf', list.dataset.csrf); fd.set('ajax', '1'); fd.set('action', 'post'); fd.set('body', text);
        fd.set('announce', announce && announce.checked ? '1' : '');
        if (picked) fd.set('media', picked, picked.name || 'upload');
        var xhr = new XMLHttpRequest();
        xhr.open('POST', list.dataset.post);
        if (picked) {
            prog.hidden = false; prog.firstChild.style.width = '0%';
            xhr.upload.onprogress = function (ev) { if (ev.lengthComputable) { prog.firstChild.style.width = Math.round(ev.loaded / ev.total * 100) + '%'; fInfo.textContent = 'Sending… ' + Math.round(ev.loaded / ev.total * 100) + '%'; } };
        }
        xhr.onload = function () {
            btn.disabled = false;
            var d = null;
            try { d = JSON.parse(xhr.responseText); } catch (x) {}
            if (!d) { showErr(xhr.status === 413 ? 'That file is too big to send.' : 'Could not send. Please try again.'); prog.hidden = true; return; }
            if (!d.ok) { showErr(d.msg); prog.hidden = true; if (picked) fInfo.textContent = mb(picked.size); return; }
            showErr(''); draw(d);
            body.value = ''; grow(); clearFile(); if (announce) announce.checked = false;
            list.scrollTop = list.scrollHeight; body.focus();
        };
        xhr.onerror = function () { btn.disabled = false; prog.hidden = true; showErr('Could not reach the server. Please try again.'); };
        xhr.send(fd);
    });
    // Photos load after the list is drawn: keep the view at the bottom while they do.
    list.addEventListener('load', function (e) { if (e.target.tagName === 'IMG' && list.scrollHeight - list.scrollTop - list.clientHeight < 400) list.scrollTop = list.scrollHeight; }, true);
    body.addEventListener('keydown', function (e) {   // Enter sends, Shift+Enter makes a new line
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); }
    });
    function grow() { body.style.height = 'auto'; body.style.height = Math.min(body.scrollHeight, 160) + 'px'; }   // the box grows with the text
    body.addEventListener('input', grow);
    list.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-act]');
        if (!b) return;
        send({ action: b.dataset.act, message_id: b.dataset.mid });
    });
    list.addEventListener('scroll', function () {
        if (list.scrollHeight - list.scrollTop - list.clientHeight < 60) jump.hidden = true;
    });
    jump.addEventListener('click', function () { list.scrollTop = list.scrollHeight; jump.hidden = true; });
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { pending = 0; document.title = baseTitle; markRead(); poll(); }
    });

    draw(initial);
    var divider = list.querySelector('.chat-divider');   // open at the first unread message, if there is one
    if (divider) list.scrollTop = divider.offsetTop - 12;   // .chat-list is position: relative
    setInterval(poll, 4000);
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
