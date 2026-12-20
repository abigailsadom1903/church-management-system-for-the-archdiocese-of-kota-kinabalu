<?php
// The priest's own page (priest-page.php), opened from a private link the parish office sends on WhatsApp: their
// visits, their leave, and their timetable as a PDF. No sign-in: the link itself is the key.
//
// Nothing is stored for a link. It holds the priest's number, its last day and a signature (HMAC-SHA256) made with a
// secret key kept in logs/priest-link.key (blocked from the web, never in git). The signature also covers the priest's
// WhatsApp number, so changing or removing that number on "Priests & Leave" stops every link sent before.

require_once __DIR__ . '/priest_whatsapp.php';

const PP_LINK_DAYS = 60;

/** The secret that signs the links; made on first use. */
function pp_key(): string
{
    $file = dirname(__DIR__) . '/logs/priest-link.key';
    for ($i = 0; $i < 10; $i++) {
        $key = (string)@file_get_contents($file);
        if (strlen($key) === 64) return $key;
        if ($fh = @fopen($file, 'x')) {   // 'x': only one request can make it
            fwrite($fh, bin2hex(random_bytes(32)));
            fclose($fh);
        } else {
            usleep(50000);
        }
    }
    throw new RuntimeException('logs/priest-link.key could not be made: is the logs folder writable?');
}

function pp_sign(array $priest, int $day): string
{
    return substr(hash_hmac('sha256', implode('|', ['priest-page', $priest['priest_id'], $priest['church_id'], $priest['priest_whatsapp'], $day]), pp_key()), 0, 40);
}

/** The key part of a priest's link: "<priest>-<last day>-<signature>". */
function pp_token(array $priest): string
{
    $day = (int)date('Ymd', strtotime('+' . PP_LINK_DAYS . ' days'));
    return $priest['priest_id'] . '-' . $day . '-' . pp_sign($priest, $day);
}

/** The priest a link belongs to (with church_name), or null when it is wrong, too old, or their number has changed. */
function pp_find(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^(\d{1,9})-(\d{8})-([a-f0-9]{40})$/', $token, $m) || $m[2] < date('Ymd')) return null;
    $st = $pdo->prepare('SELECT p.*, c.church_name FROM church_priests p JOIN church_info c ON c.church_info_id = p.church_id WHERE p.priest_id = ?');
    $st->execute([(int)$m[1]]);
    $p = $st->fetch();
    return $p && pw_number($p['priest_whatsapp']) && hash_equals(pp_sign($p, (int)$m[2]), $m[3]) ? $p : null;
}

/** The WhatsApp message with the priest's link: [true, wa.me address] or [false, why not]. */
function pp_message(array $priest, string $churchName): array
{
    $num = pw_number($priest['priest_whatsapp']);
    if (!$num) return [false, 'Save a WhatsApp number for ' . $priest['priest_name'] . ' first.'];
    $root = pw_public_root(true);
    if (!$root) return [false, PW_NO_LINK];
    $msg = 'Dear ' . $priest['priest_name'] . ",\n\n"
         . 'This is your own page from the parish office of ' . $churchName . ". Tap the link to:\n"
         . "📅 See and download your timetable\n"
         . "✏️ Add or change your leave\n\n"
         . $root . 'priest-page.php?k=' . pp_token($priest)
         . "\n\nNo password is needed, so please keep this link to yourself.\n\nThank you, Father.";
    return [true, 'https://wa.me/' . $num . '?text=' . rawurlencode($msg)];
}

// ---- Visits and leave ---------------------------------------------------------------------------------------------

/** The priest's visits that are not over yet (confirmed, and asked but not answered), soonest first, each with its 'place'. */
function pp_visits(PDO $pdo, int $priestId): array
{
    $st = $pdo->prepare("SELECT a.*, r.details FROM priest_assignments a LEFT JOIN pastoral_requests r ON r.request_id = a.request_id
                          WHERE a.priest_id = ? AND a.status IN ('proposed','accepted') AND a.ends_at > NOW() ORDER BY a.starts_at");
    $st->execute([$priestId]);
    return array_map(function (array $a): array {
        $field = PA_SERVICES[$a['service']][2] ?? null;
        $d = json_decode((string)$a['details'], true) ?: [];
        return ['place' => $field ? trim((string)($d[$field] ?? '')) : 'Church office'] + $a;
    }, $st->fetchAll());
}

/** The priest's leave that is not over yet. */
function pp_leave(PDO $pdo, int $priestId): array
{
    $st = $pdo->prepare('SELECT * FROM priest_leave WHERE priest_id = ? AND ends_at > NOW() ORDER BY starts_at');
    $st->execute([$priestId]);
    return $st->fetchAll();
}

/**
 * [start, end] of the leave typed in a form: whole days from "from" to "to" (empty = one day), or between the optional
 * times. Null when the dates are not valid.
 */
function pp_leave_times(array $post): ?array
{
    $date = fn(string $v) => ($d = DateTime::createFromFormat('!Y-m-d', $v)) && $d->format('Y-m-d') === $v ? $v : null;
    $time = fn(string $k, string $else) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($post[$k] ?? '')) ? $post[$k] : $else;
    $from = $date((string)($post['from'] ?? ''));
    $to = ($post['to'] ?? '') === '' ? $from : $date((string)$post['to']);
    if (!$from || !$to) return null;
    $s = strtotime($from . ' ' . $time('from_time', '00:00'));
    $e = strtotime($to . ' ' . $time('to_time', '23:59'));
    return $e > $s ? [$s, $e] : null;
}

/** "Mon 4 – Fri 8 January 2027", or with the times when it is not whole days. */
function pp_leave_text(array $leave): string
{
    $s = strtotime($leave['starts_at']);
    $e = strtotime($leave['ends_at']);
    if (date('H:i', $s) !== '00:00' || date('H:i', $e) !== '23:59') return date('D j M, g:i A', $s) . ' – ' . date('D j M Y, g:i A', $e);
    if (date('Ymd', $s) === date('Ymd', $e)) return date('D j F Y', $s);
    return date(date('Ym', $s) === date('Ym', $e) ? 'D j' : (date('Y', $s) === date('Y', $e) ? 'D j F' : 'D j F Y'), $s) . ' – ' . date('D j F Y', $e);
}

// ---- The timetable as a PDF -----------------------------------------------------------------------------------------

/** The priest's timetable (visits by day, then leave) as an A4 PDF in large print. Written by hand: no library needed. */
function pp_timetable_pdf(array $priest, array $visits, array $leave): string
{
    // Widths of Helvetica's characters 32-126 (thousandths of the size), to wrap long places.
    static $w = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
    $win = function (string $t): string {   // the PDF's built-in fonts only know Western letters
        $t = preg_replace('/\s+/u', ' ', $t) ?? '';
        return implode('', array_map(fn($c) => mb_convert_encoding($c, 'Windows-1252', 'UTF-8'), mb_str_split($t)));
    };
    $width = function (string $t, float $size, bool $bold) use ($w): float {
        $sum = 0;
        for ($i = 0, $n = strlen($t); $i < $n; $i++) $sum += $w[ord($t[$i]) - 32] ?? 556;
        return $sum * $size / 1000 * ($bold ? 1.08 : 1);
    };
    $wrap = function (string $t, float $size, bool $bold, float $max) use ($width): array {
        $lines = [''];
        foreach (explode(' ', $t) as $word) {
            while ($width($word, $size, $bold) > $max) {   // one very long word: cut it
                $cut = max(1, (int)floor(strlen($word) * $max / $width($word, $size, $bold)) - 1);
                if (end($lines) !== '') $lines[] = '';
                $lines[count($lines) - 1] = substr($word, 0, $cut);
                $lines[] = '';
                $word = substr($word, $cut);
            }
            $try = ltrim(end($lines) . ' ' . $word);
            if ($width($try, $size, $bold) <= $max) $lines[count($lines) - 1] = $try;
            else $lines[] = $word;
        }
        return $lines;
    };

    $pages = [];
    $y = 0;
    $put = function (string $op) use (&$pages) { $pages[count($pages) - 1] .= $op . "\n"; };
    $text = function (float $x, float $y, string $t, float $size, bool $bold = false, string $rgb = '0.17 0.17 0.17') use ($put) {
        $put(sprintf('BT /F%d %.1F Tf %s rg %.2F %.2F Td (%s) Tj ET', $bold ? 2 : 1, $size, $rgb, $x, $y, addcslashes($t, "\\()")));
    };
    $box = fn(float $x, float $y, float $wd, float $h, string $rgb) => $put(sprintf('%s rg %.2F %.2F %.2F %.2F re f', $rgb, $x, $y, $wd, $h));
    $room = function (float $need) use (&$pages, &$y) {   // a new page when $need points no longer fit
        if (!$pages || $y - $need < 60) { $pages[] = ''; $y = 790; }
    };
    $purple = '0.29 0.05 0.43';
    $grey = '0.38 0.36 0.42';

    $room(0);
    $box(0, 742, 595, 100, $purple);
    $box(0, 738, 595, 4, '0.83 0.65 0.17');
    $text(45, 797, $win('My Timetable'), 26, true, '1 1 1');
    $text(45, 766, $win($priest['priest_name'] . '  ·  ' . $priest['church_name']), 13, false, '0.93 0.88 0.97');
    $y = 712;
    $text(45, $y, $win('Printed ' . date('j F Y, g:i A') . '. The parish office may change visits after this.'), 10.5, false, $grey);
    $y -= 18;

    $day = '';
    foreach ($visits as $a) {
        $s = strtotime($a['starts_at']);
        $e = strtotime($a['ends_at']);
        $place = $wrap($win($a['place'] !== '' ? $a['place'] : 'Place not given'), 13, false, 330);
        $need = 46 + 17 * count($place);
        $new = date('Y-m-d', $s) !== $day;
        $room($need + ($new ? 44 : 0));
        if ($new) {
            $day = date('Y-m-d', $s);
            $y -= 30;
            $box(45, $y - 8, 505, 28, '0.95 0.93 0.98');
            $text(55, $y, $win(date('l, j F Y', $s)), 15, true, $purple);
            $y -= 14;
        }
        $y -= 20;
        $text(55, $y, $win(date('g:i A', $s)), 15, true);
        $text(55, $y - 17, $win('to ' . date('g:i A', $e)), 12, false, $grey);
        $text(175, $y, $win(pa_service_label($a['service'])), 15, true);
        $ok = $a['status'] === 'accepted';
        $label = $ok ? 'Confirmed' : 'Not answered yet';
        $text(545 - $width($label, 11, true), $y, $label, 11, true, $ok ? '0.11 0.42 0.23' : '0.63 0.29 0');
        foreach ($place as $i => $line) $text(175, $y - 18 - 17 * $i, $line, 13);
        $y -= 18 + 17 * count($place);
        $text(175, $y, $win(pc_ref((int)$a['request_id'])), 10.5, false, $grey);
        $y -= 8;
        $box(55, $y, 485, 0.7, '0.88 0.85 0.91');
    }
    if (!$visits) { $y -= 30; $text(45, $y, 'You have no visits at the moment.', 14); }

    if ($leave) {
        $room(70);
        $y -= 34;
        $text(45, $y, 'My leave', 16, true, $purple);
        foreach ($leave as $l) { $room(24); $y -= 22; $text(55, $y, $win(pp_leave_text($l)), 13); }
    }

    // Put the file together: catalog, page list, two fonts, then a page and its content for each page.
    $obj = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', 4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
    $kids = [];
    foreach ($pages as $i => $ops) {
        $foot = sprintf('BT /F1 9 Tf %s rg 45 32 Td (%s) Tj ET', $grey, 'Page ' . ($i + 1) . ' of ' . count($pages));
        $n = 5 + $i * 2;
        $kids[] = "$n 0 R";
        $obj[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($n + 1) . ' 0 R >>';
        $obj[$n + 1] = '<< /Length ' . strlen($ops . $foot) . " >>\nstream\n" . $ops . $foot . "\nendstream";
    }
    $obj[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $at = [];
    foreach ($obj as $n => $body) { $at[$n] = strlen($pdf); $pdf .= "$n 0 obj\n$body\nendobj\n"; }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($obj) + 1) . "\n0000000000 65535 f \n";
    foreach ($at as $pos) $pdf .= sprintf("%010d 00000 n \n", $pos);
    return $pdf . "trailer\n<< /Size " . (count($obj) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
