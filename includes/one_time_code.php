<?php
// One-time 6-digit codes sent by email: verifying a parishioner's email address (user_mail.php) and resetting a
// password (password_reset.php). There is no separate table for them: the code lives in one column of the account
// itself, user.verify_token_hash (VARCHAR 64) or admin.invite_token_hash (VARCHAR 255).
//
// The stored value packs what the code is for, when it stops working, how many wrong tries were made and a
// SHA-256 of the code (never the code itself):
//
//     <purpose><expiry time, base 36>.<wrong tries>.<SHA-256, base64>      at most 55 characters
//
// purpose: 'v' = verify email, 'r' = reset password. An admin's set-password invite link is a plain SHA-256 in hex
// (admin_invite.php), which never looks like this, so the two cannot be mixed up.

const OTC_VERIFY = 'v';
const OTC_RESET  = 'r';

/** A new random 6-digit code. */
function otc_new_code(): string
{
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/** SHA-256 (raw bytes) of a code. The purpose and account are part of it, so codes never clash between accounts. */
function otc_hash(string $purpose, string $type, int $id, string $code): string
{
    return hash('sha256', $purpose . ':' . $type . ':' . $id . ':' . $code, true);
}

/** The value to store for a code. */
function otc_pack(string $purpose, int $expires, int $tries, string $rawHash): string
{
    return $purpose . base_convert((string)$expires, 10, 36) . '.' . min(9, max(0, $tries)) . '.' . base64_encode($rawHash);
}

/** ['purpose', 'expires', 'tries', 'hash'] of a stored value, or null if there is no code in it. */
function otc_unpack(?string $value): ?array
{
    if (!$value || !preg_match('~^([vr])([0-9a-z]{1,10})\.(\d)\.([A-Za-z0-9+/]{43}=)$~', $value, $m)) return null;
    return ['purpose' => $m[1], 'expires' => (int)base_convert($m[2], 36, 10), 'tries' => (int)$m[3], 'hash' => base64_decode($m[4])];
}

/** True when $code is the code behind $packed (purpose and account must match too). */
function otc_matches(array $packed, string $type, int $id, string $code): bool
{
    return preg_match('/^\d{6}$/', $code) === 1 && hash_equals($packed['hash'], otc_hash($packed['purpose'], $type, $id, $code));
}

/** The same stored value with one more wrong try counted. */
function otc_with_try(array $packed): string
{
    return otc_pack($packed['purpose'], $packed['expires'], $packed['tries'] + 1, $packed['hash']);
}
