<?php
// Photos and videos in the event Community Chat (event-chat.php), served by event-chat-media.php.
//   Files live in uploads/event_chat/ (no web access: Require all denied) under random names, and are only sent to
//   people who may read that event's chat. A hidden message's file is only sent to moderators.
//   The type is checked from the file's contents (not its name or what the browser says), and a photo must really be
//   an image. The page shrinks photos in the browser before upload, which also drops the camera's location data.

const CHAT_MEDIA_DIR = __DIR__ . '/../uploads/event_chat';
const CHAT_IMAGE_MAX = 8 * 1024 * 1024;     // 8 MB
const CHAT_VIDEO_MAX = 30 * 1024 * 1024;    // 30 MB (PHP here accepts up to 40 MB per request)
const CHAT_MEDIA_TYPES = [
    'image/jpeg' => ['image', 'jpg'], 'image/png' => ['image', 'png'], 'image/webp' => ['image', 'webp'], 'image/gif' => ['image', 'gif'],
    'video/mp4' => ['video', 'mp4'], 'video/webm' => ['video', 'webm'], 'video/quicktime' => ['video', 'mov'],
];

/** Makes the private folder for chat photos and videos (once). The media_* columns are part of event_chat_messages. */
function chat_media_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    if (!is_dir(CHAT_MEDIA_DIR)) @mkdir(CHAT_MEDIA_DIR, 0755, true);
    $ht = CHAT_MEDIA_DIR . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, "# Chat photos and videos are private: only event-chat-media.php sends them, after checking access.\nRequire all denied\n");
}

/** "2.4 MB" */
function chat_media_size_text(int $bytes): string
{
    return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int)round($bytes / 1024)) . ' KB';
}

/**
 * Checks and keeps one uploaded file ($_FILES['media']). Returns [true, [file, kind, mime, size, w, h]] or [false, message].
 * Nothing is stored unless every check passes.
 */
function chat_media_store(array $f): array
{
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return [false, 'That file is too big. Photos can be up to ' . chat_media_size_text(CHAT_IMAGE_MAX) . ', videos up to ' . chat_media_size_text(CHAT_VIDEO_MAX) . '.'];
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) return [false, 'The file could not be uploaded. Please try again.'];
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset(CHAT_MEDIA_TYPES[$mime])) return [false, 'Only photos (JPG, PNG, WebP, GIF) and videos (MP4, WebM, MOV) can be sent.'];
    [$kind, $ext] = CHAT_MEDIA_TYPES[$mime];
    $size = (int)filesize($f['tmp_name']);
    $max = $kind === 'image' ? CHAT_IMAGE_MAX : CHAT_VIDEO_MAX;
    if ($size <= 0) return [false, 'That file is empty.'];
    if ($size > $max) return [false, 'That ' . ($kind === 'image' ? 'photo' : 'video') . ' is too big (' . chat_media_size_text($size) . '). The limit is ' . chat_media_size_text($max) . '.'];
    $w = $h = null;
    if ($kind === 'image') {
        $info = @getimagesize($f['tmp_name']);
        if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 60000000) return [false, 'That photo could not be read. Please try another one.'];
        [$w, $h] = [min(65535, (int)$info[0]), min(65535, (int)$info[1])];
    }
    if (!is_dir(CHAT_MEDIA_DIR) && !@mkdir(CHAT_MEDIA_DIR, 0755, true)) return [false, 'The file could not be saved. Please tell the parish office.'];
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], CHAT_MEDIA_DIR . '/' . $name)) return [false, 'The file could not be saved. Please try again.'];
    return [true, ['file' => $name, 'kind' => $kind, 'mime' => $mime, 'size' => $size, 'w' => $w, 'h' => $h]];
}

/** Full path of a stored file, only for names this code made. */
function chat_media_path(?string $file): ?string
{
    if (!$file || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif|mp4|webm|mov)$/', $file)) return null;
    $p = CHAT_MEDIA_DIR . '/' . $file;
    return is_file($p) ? $p : null;
}
