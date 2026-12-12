<?php
// Sends one photo or video from an event's Community Chat (includes/chat_media.php), after the same access check as
// the chat itself. A hidden message's file goes to moderators only. Videos support byte ranges, so they can be
// played and skipped through on phones (iPhone Safari needs this).
session_start();
require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/event_helpers.php';
require __DIR__ . '/includes/event_access.php';
require __DIR__ . '/includes/chat_media.php';

function no(int $code): never { http_response_code($code); header('Cache-Control: no-store'); exit; }

if (empty($_SESSION['user_id'])) no(403);
chat_media_ensure($pdo);

$st = $pdo->prepare('SELECT event_id, media_file, media_mime, hidden_at FROM event_chat_messages WHERE message_id = ? AND media_file IS NOT NULL');
$st->execute([(int)($_GET['m'] ?? 0)]);
$m = $st->fetch();
if (!$m) no(404);
$ev = ev_find($pdo, (int)$m['event_id']);
$acc = $ev ? ev_access($pdo, $ev) : null;
if (!$ev || !ev_can($acc, 'chat.read')) no(403);
if ($m['hidden_at'] !== null && !ev_can($acc, 'chat.moderate')) no(404);
$path = chat_media_path($m['media_file']);
if (!$path) no(404);
session_write_close();   // a long video download must not hold the session

$size = filesize($path);
$start = 0;
$end = $size - 1;
header('Content-Type: ' . $m['media_mime']);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline');
header('Cache-Control: private, max-age=86400');
header('Accept-Ranges: bytes');
if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $r)) {
    if ($r[1] === '' && $r[2] !== '') { $start = max(0, $size - (int)$r[2]); }
    else { $start = (int)$r[1]; if ($r[2] !== '') $end = min($end, (int)$r[2]); }
    if ($start > $end || $start >= $size) { header('Content-Range: bytes */' . $size); no(416); }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
header('Content-Length: ' . ($end - $start + 1));
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
$fh = fopen($path, 'rb');
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fh) && !connection_aborted()) {
    $chunk = fread($fh, (int)min(65536, $left));
    echo $chunk;
    $left -= strlen($chunk);
    flush();
}
fclose($fh);
