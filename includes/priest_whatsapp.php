<?php
// Sending an assignment to a priest on WhatsApp, and letting them answer with one tap (Option 1: no WhatsApp API).
//   The office presses "Send on WhatsApp": a message with a one-time answer link opens in the office's own WhatsApp.
//   The priest taps the link (priest-reply.php) and presses "Yes, I can go" or "No, I can't go". No sign-in needed:
//   the link itself is the key. Only a hash of it is stored; a new message replaces the old link; it ends with the booking.
// Link previews in WhatsApp open the link too, so opening it never answers: only the button on the page does.

require_once __DIR__ . '/priest_helpers.php';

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
 * Makes a fresh answer link for a booking (the old one stops working) and returns the wa.me address with the message,
 * or [false, reason]. $req: the pastoral request row (with church_name), $placeText: where to go, in words.
 */
function pw_prepare(PDO $pdo, array $booking, array $req, string $placeText, int $adminId): array
{
    if (!in_array($booking['status'], ['proposed', 'accepted'], true)) return [false, 'This booking is not waiting for the priest.'];
    $num = pw_priest_number($pdo, (int)$booking['priest_id']);
    if (!$num) return [false, 'Add ' . ($booking['priest_name'] ?: 'the priest') . '\'s WhatsApp number on Priests & leave first.'];

    $token = bin2hex(random_bytes(24));
    $expires = date('Y-m-d H:i:s', max(strtotime($booking['ends_at']), time() + 3600));
    $pdo->prepare('UPDATE priest_assignments SET reply_token = ?, reply_expires = ? WHERE assignment_id = ?')
        ->execute([hash('sha256', $token), $expires, (int)$booking['assignment_id']]);

    $link = ev_site_root() . 'priest-reply.php?t=' . $token;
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
