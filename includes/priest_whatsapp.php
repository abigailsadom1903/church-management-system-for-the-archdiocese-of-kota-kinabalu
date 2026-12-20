<?php
// Sending an assignment to a priest on WhatsApp, and letting them answer with one tap (Option 1: no WhatsApp API).
//   The office presses "Send on WhatsApp": a message with a one-time answer link opens in the office's own WhatsApp.
//   The priest taps the link (priest-reply.php) and presses "Yes, I can go" or "No, I can't go". No sign-in needed:
//   the link itself is the key. Only a hash of it is stored; a new message replaces the old link; it ends with the booking.
// Link previews in WhatsApp open the link too, so opening it never answers: only the button on the page does.

require_once __DIR__ . '/priest_helpers.php';
require_once __DIR__ . '/event_helpers.php';    // ev_site_root()

/** Shown when there is no address a priest's phone could open (pw_public_root). */
const PW_NO_LINK = 'The link for the priest\'s phone could not be started. Check that this computer is on the internet, then press the button again.';

/** A Malaysian WhatsApp number in the form wa.me wants ("60123456789"), or null if it does not look like one. */
function pw_number(?string $raw): ?string
{
    $d = preg_replace('/\D+/', '', (string)$raw);
    if ($d === '') return null;
    if (str_starts_with($d, '0')) $d = '60' . substr($d, 1);   // 012-345 6789 -> 6012345 6789
    return preg_match('/^\d{9,15}$/', $d) ? $d : null;
}

/** "+60 12-345 6789"-style display of a stored number. */
function pw_show(?string $digits): string
{
    $d = (string)$digits;
    return $d === '' ? '' : '+' . $d;
}

/** The priest's WhatsApp number (digits) for a booking, or null. */
function pw_priest_number(PDO $pdo, ?int $priestId): ?string
{
    if (!$priestId) return null;
    $st = $pdo->prepare('SELECT priest_whatsapp FROM church_priests WHERE priest_id = ?');
    $st->execute([$priestId]);
    return pw_number($st->fetchColumn() ?: null);
}

/**
 * This site's address as the priest's phone can open it, e.g. "https://name.trycloudflare.com/church-management-system/",
 * or null when there is none. On a real server, or when the office itself is signed in through the Cloudflare link, that
 * is simply the current address. On the office PC (localhost) it is the running Cloudflare link; with $start, the link
 * is started when none is running (the first send after switching the PC on; it then stays on until the PC is off).
 * Visitors who come through the link reach this site only: see the .htaccess files in htdocs and phpMyAdmin.
 */
function pw_public_root(bool $start = false): ?string
{
    $here = ev_site_root();
    $host = (string)parse_url($here, PHP_URL_HOST);
    $local = $host === 'localhost' || ($ip = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    if (!$local) return $here;
    $path = parse_url($here, PHP_URL_PATH) ?: '/';
    $name = pw_tunnel_name();
    if (!$name && $start) $name = pw_tunnel_start($path);
    return $name ? 'https://' . $name . $path : null;
}

/** The name of the Cloudflare link that is running and connected now, or null. cloudflared tells it on a local port. */
function pw_tunnel_name(): ?string
{
    $get = function (int $port, string $what) {
        $c = curl_init("http://localhost:$port/$what");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 1200, CURLOPT_PROXY => '']);
        return $c;
    };
    $multi = curl_multi_init();
    $asks = [];
    foreach (range(20241, 20245) as $port) curl_multi_add_handle($multi, $asks[$port] = $get($port, 'quicktunnel'));
    $name = null;
    do {   // stops at the first answer; closed ports take a second to say so
        curl_multi_exec($multi, $running);
        while ($done = curl_multi_info_read($multi)) {
            $got = json_decode((string)curl_multi_getcontent($done['handle']), true)['hostname'] ?? '';
            if (!is_string($got) || !preg_match('/^[a-z0-9-]+\.trycloudflare\.com$/', $got)) continue;
            $ready = $get((int)array_search($done['handle'], $asks, true), 'ready');   // not after the internet was lost
            curl_exec($ready);
            if (curl_getinfo($ready, CURLINFO_RESPONSE_CODE) === 200) $name = $got;
        }
        if ($running && !$name) curl_multi_select($multi, 0.1);
    } while ($running && !$name);
    foreach ($asks as $c) curl_multi_remove_handle($multi, $c);
    curl_multi_close($multi);
    return $name;
}

/** Starts the Cloudflare link and waits until phones can open $path through it. Its name, or null when that failed. */
function pw_tunnel_start(string $path): ?string
{
    // Only the office PC's own Apache does this, never a command-line or test server.
    if (PHP_SAPI !== 'apache2handler' || PHP_OS_FAMILY !== 'Windows') return null;
    $exe = current(array_filter(['C:\Program Files (x86)\cloudflared\cloudflared.exe', 'C:\Program Files\cloudflared\cloudflared.exe'], 'is_file'));
    if (!$exe) return null;
    set_time_limit(120);
    $lock = fopen(dirname(__DIR__) . '/logs/phone-link.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return null;   // two people sending at once start one link
    try {
        $name = pw_tunnel_name();
        if (!$name) {
            // Through Windows (WMI), so it runs on its own: it does not hold this request or Apache's port.
            $cmd = '"' . $exe . '" tunnel --no-autoupdate --url http://localhost:80';
            $ps = "\$r = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = '$cmd' }; exit \$r.ReturnValue";
            exec('powershell -NoProfile -NonInteractive -EncodedCommand ' . base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8')), $_, $code);
            if ($code !== 0) return null;
            for ($until = time() + 40; !$name && time() < $until;) { usleep(300000); $name = pw_tunnel_name(); }
            if (!$name) return null;
        }
        // A new name takes a few seconds to reach the internet. A phone that looks too early remembers "not found" for
        // minutes, so ask Cloudflare's public DNS first, then open the page there.
        for ($until = time() + 45; time() < $until; sleep(1)) {
            $c = curl_init('https://1.1.1.1/dns-query?type=A&name=' . $name);
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_HTTPHEADER => ['Accept: application/dns-json']]);
            $ip = current(array_filter(array_column(json_decode((string)curl_exec($c), true)['Answer'] ?? [], 'data'), fn($d) => filter_var($d, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)));
            if (!$ip) continue;
            $c = curl_init('https://' . $name . $path . 'priest-reply.php');
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_RESOLVE => ["$name:443:$ip"]]);
            curl_exec($c);
            if (curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200) return $name;
        }
        return null;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Makes a fresh answer link for a booking (the old one stops working) and returns the wa.me address with the message,
 * or [false, reason]. $req: the pastoral request row (with church_name), $placeText: where to go, in words.
 */
function pw_prepare(PDO $pdo, array $booking, array $req, string $placeText, int $adminId): array
{
    if (!in_array($booking['status'], ['proposed', 'accepted'], true)) return [false, 'This booking is not waiting for the priest.'];
    $num = pw_priest_number($pdo, (int)$booking['priest_id']);
    if (!$num) return [false, 'Add ' . ($booking['priest_name'] ?: 'the priest') . '\'s WhatsApp number on Priests & leave first.'];
    $root = pw_public_root(true);
    if (!$root) return [false, PW_NO_LINK];

    $token = bin2hex(random_bytes(24));
    $expires = date('Y-m-d H:i:s', max(strtotime($booking['ends_at']), time() + 3600));
    $pdo->prepare('UPDATE priest_assignments SET reply_token = ?, reply_expires = ? WHERE assignment_id = ?')
        ->execute([hash('sha256', $token), $expires, (int)$booking['assignment_id']]);

    $link = $root . 'priest-reply.php?t=' . $token;
    $when = pa_time_text(strtotime($booking['starts_at']), strtotime($booking['ends_at']));
    $msg = 'Dear ' . $booking['priest_name'] . ",\n\n"
         . 'The parish office of ' . $req['church_name'] . ' would like to ask you for a ' . pa_service_label($req['service']) . ' (' . pc_ref((int)$req['request_id']) . "):\n"
         . '📅 ' . $when . "\n"
         . ($placeText !== '' ? '📍 ' . mb_strimwidth($placeText, 0, 90, '…') . "\n" : '')
         . "\nPlease tap to answer Yes or No:\n" . $link . "\n\nThank you, Father.";
    return [true, 'https://wa.me/' . $num . '?text=' . rawurlencode($msg)];
}

/** The booking behind an answer link, if the link is still valid; else null. */
function pw_find_by_token(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $st = $pdo->prepare("SELECT a.*, p.priest_name, c.church_name, r.service AS req_service, r.details, r.request_id AS req_id
                           FROM priest_assignments a
                           JOIN church_priests p ON p.priest_id = a.priest_id
                           JOIN church_info c ON c.church_info_id = a.church_id
                      LEFT JOIN pastoral_requests r ON r.request_id = a.request_id
                          WHERE a.reply_token = ? AND a.reply_expires > NOW() AND a.kind = 'request'");
    $st->execute([hash('sha256', $token)]);
    return $st->fetch() ?: null;
}

/** The priest's answer from the link. [ok, message]. Same rules as answering in the app. */
function pw_answer(PDO $pdo, array $a, string $answer, string $note = ''): array
{
    $note = mb_substr(trim($note), 0, 255);
    $id = (int)$a['assignment_id'];
    if ($answer === 'yes') {
        if ($a['status'] === 'accepted') return [true, 'You have already said yes. Thank you, Father.'];
        if ($a['status'] !== 'proposed') return [false, 'This request is no longer waiting for your answer. The parish office may have arranged someone else.'];
        $pdo->prepare("UPDATE priest_assignments SET status = 'accepted', confirmed_via = 'whatsapp', confirmed_by = NULL, confirmed_at = NOW(), response_note = NULL WHERE assignment_id = ?")->execute([$id]);
        pa_notify_requesters($pdo, $id, 'confirmed');
        return [true, 'Thank you, Father. The visit is confirmed and the parish office can see it.'];
    }
    if ($answer === 'no') {
        if (!in_array($a['status'], ['proposed', 'accepted'], true) || strtotime($a['ends_at']) <= time()) return [false, 'This request can no longer be changed here. Please contact the parish office.'];
        pa_flag($pdo, $id, 'declined', $note ?: 'Said no from the WhatsApp link');
        $pdo->prepare('UPDATE priest_assignments SET reply_token = NULL, reply_expires = NULL WHERE assignment_id = ?')->execute([$id]);
        return [true, 'Thank you for letting us know. The parish office will arrange another priest.'];
    }
    return [false, 'Please choose Yes or No.'];
}
