<?php
// Helpers for the Forgot Password flow (forgot-password.php / reset-password.php).
// The email carries a 6-digit code (no link, so it works whatever address the site runs on); the person types it
// on reset-password.php together with their new password. Each account using the email address gets its own code.
// The code is kept in the account's own row (user.verify_token_hash / admin.invite_token_hash) with its expiry and
// wrong tries, see one_time_code.php.

require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/one_time_code.php';

const RESET_CODE_MINUTES = 15;
const RESET_CODE_TRIES = 5;
const RESET_REQUEST_COOLDOWN_SECONDS = 60;

/** Returns an error message if $password breaks the site's password rules, else null. */
function password_rule_error(string $password): ?string
{
    if (strlen($password) < 8 || !preg_match('/\d/', $password) || !preg_match('/[^A-Za-z0-9]/', $password)) {
        return 'Password must be at least 8 characters long, contain a number and a special symbol.';
    }
    return null;
}

/** Every account (admin or user table) that uses this email address. */
function find_accounts_by_email(PDO $pdo, string $email): array
{
    $accounts = [];

    $stmt = $pdo->prepare('SELECT admin_id, admin_name, admin_role FROM admin WHERE admin_email = ?');
    $stmt->execute([$email]);
    foreach ($stmt as $row) {
        $accounts[] = ['type' => 'admin', 'id' => (int)$row['admin_id'], 'name' => $row['admin_name'], 'role' => $row['admin_role']];
    }

    $stmt = $pdo->prepare('SELECT user_id, user_name FROM user WHERE user_email = ?');
    $stmt->execute([$email]);
    foreach ($stmt as $row) {
        $accounts[] = ['type' => 'user', 'id' => (int)$row['user_id'], 'name' => $row['user_name'], 'role' => 'user'];
    }

    return $accounts;
}

/** Table, id column and code column of an account type. */
function reset_columns(string $type): array
{
    return $type === 'admin' ? ['admin', 'admin_id', 'invite_token_hash'] : ['user', 'user_id', 'verify_token_hash'];
}

/** The code value stored on an account right now (raw). */
function reset_stored(PDO $pdo, string $type, int $id): ?string
{
    [$table, $idCol, $col] = reset_columns($type);
    $stmt = $pdo->prepare("SELECT $col FROM $table WHERE $idCol = ?");
    $stmt->execute([$id]);
    return $stmt->fetchColumn() ?: null;
}

/**
 * Creates a new reset code for an account (replacing any earlier one) and returns it,
 * or null if a code was already issued within the cooldown window.
 */
function create_reset_code(PDO $pdo, string $type, int $id): ?string
{
    $p = otc_unpack(reset_stored($pdo, $type, $id));
    if ($p && $p['purpose'] === OTC_RESET && $p['expires'] - RESET_CODE_MINUTES * 60 > time() - RESET_REQUEST_COOLDOWN_SECONDS) {
        return null;   // one was sent less than a minute ago
    }

    // Only the newest code works: it replaces the earlier one (and, for a parishioner, an unused email-verification code).
    $code = otc_new_code();
    [$table, $idCol, $col] = reset_columns($type);
    $pdo->prepare("UPDATE $table SET $col = ?, updated_at = updated_at WHERE $idCol = ?")
        ->execute([otc_pack(OTC_RESET, time() + RESET_CODE_MINUTES * 60, 0, otc_hash(OTC_RESET, $type, $id, $code)), $id]);

    return $code;
}

/** Emails a reset code. $account is a row from find_accounts_by_email(); its role is named, in case one address has two accounts. */
function send_reset_code_email(string $email, array $account, string $code): bool
{
    $kind = ['super_admin' => 'Super Admin', 'church_admin' => 'Church Admin'][$account['role']] ?? 'parishioner';
    $minutes = RESET_CODE_MINUTES;
    $subject = $code . ' is your password reset code - Archdiocese of Kota Kinabalu';
    $intro = "We received a request to reset the password of your {$kind} account. To choose a new password, enter this code on the reset page:";
    $after = "The code works for {$minutes} minutes and can be used once. If it runs out, you can ask for a new one on the same page.";
    $footer = 'If you did not ask to reset your password, you can ignore this email. Your password will stay the same.';

    $text = "Hello {$account['name']},\n\n{$intro}\n\n    {$code}\n\n{$after}\n\n"
          . "Never share this code. The parish office will never ask you for it.\n\n"
          . "{$footer}\n\nArchdiocese of Kota Kinabalu\n";
    $html = code_email_html('Hello, ' . $account['name'], $intro, 'Your password reset code', $code, $after, $footer);

    return send_plain_email($email, $subject, $text, [], $html);
}

/**
 * The account whose code was typed (['account_type', 'account_id']), for any account using this email address, or null.
 * A wrong code counts as a try against every live code of the address; after RESET_CODE_TRIES they stop working.
 */
function find_reset_by_code(PDO $pdo, string $email, string $code): ?array
{
    $live = [];
    foreach (find_accounts_by_email($pdo, $email) as $a) {
        $stored = reset_stored($pdo, $a['type'], $a['id']);
        $p = otc_unpack($stored);
        if ($p && $p['purpose'] === OTC_RESET && $p['expires'] > time() && $p['tries'] < RESET_CODE_TRIES) $live[] = [$a, $p, $stored];
    }
    foreach ($live as [$a, $p]) {
        if (otc_matches($p, $a['type'], $a['id'], $code)) return ['account_type' => $a['type'], 'account_id' => $a['id']];
    }
    foreach ($live as [$a, $p, $stored]) {
        [$table, $idCol, $col] = reset_columns($a['type']);
        $pdo->prepare("UPDATE $table SET $col = ?, updated_at = updated_at WHERE $idCol = ? AND $col = ?")->execute([otc_with_try($p), $a['id'], $stored]);
    }
    return null;
}

/** After the password was changed: the code is used up. A parishioner also proved the email address is theirs. */
function finish_reset(PDO $pdo, string $type, int $id): void
{
    if ($type === 'admin') {
        $pdo->prepare('UPDATE admin SET invite_token_hash = NULL, invite_expires = NULL WHERE admin_id = ?')->execute([$id]);
    } else {
        $pdo->prepare('UPDATE user SET verify_token_hash = NULL, user_verified = 1 WHERE user_id = ?')->execute([$id]);
    }
}
