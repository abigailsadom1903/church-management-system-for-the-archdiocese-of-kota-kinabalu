<?php
// Tests for the database layout of the data dictionary (Tables 4.11 - 4.35): exactly those 25 tables, and the
// features that were moved onto them — announcements and bulletins (announcement_bulletin), donations and weekly
// collections (financial_records), one-time email codes (user.verify_token_hash / admin.invite_token_hash),
// sacrament dates (sacrament_schedules.line_date as a DATE), the church history and its source (church_history),
// and the site settings kept in a file instead of a table.
//
//   php tests/dictionary_tables_test.php [base url]
//
// Temporary "ZZTEST" data is created and removed at the end.
require __DIR__ . '/lib.php';
require __DIR__ . '/../includes/password_reset.php';
require __DIR__ . '/../includes/user_mail.php';
require __DIR__ . '/../includes/church_helpers.php';
require __DIR__ . '/../includes/site_content.php';

const DICTIONARY_TABLES = ['admin', 'user', 'church_info', 'announcement_bulletin', 'catechesis_programs', 'catechesis_enrolments',
    'catechesis_attendance_records', 'church_priests', 'financial_records', 'confession_slot', 'events', 'event_registrations',
    'newsletter_subscribers', 'pastoral_requests', 'pastoral_services', 'sacrament_applications', 'sacrament_schedules', 'church_gallery',
    'catechesis_teachers', 'catechesis_lessons', 'catechesis_lesson_progress', 'event_organizers', 'event_chat_messages', 'priest_assignments', 'priest_leave'];

$siteFile = site_data_file();
$siteBefore = is_file($siteFile) ? file_get_contents($siteFile) : null;
zz_start($pdo, function () use ($pdo, $siteFile, &$siteBefore) {
    $pdo->exec("DELETE f FROM financial_records f JOIN church_info c ON c.church_info_id = f.church_id WHERE c.church_name LIKE 'ZZTEST %'");
    $pdo->exec("DELETE FROM church_info WHERE church_name LIKE 'ZZTEST %'");   // cascades: posts, schedules ...
    foreach (glob(__DIR__ . '/../uploads/receipts/receipt-*') as $f) if (str_contains((string)@file_get_contents($f, false, null, 0, 64), 'ZZTEST')) @unlink($f);
    if ($siteBefore === null) @unlink($siteFile); else file_put_contents($siteFile, $siteBefore);   // put the real settings back
});
$pdo->exec("INSERT INTO church_info (church_name, church_location, donation_bank_name, donation_account_name, donation_account_number)
            VALUES ('ZZTEST Parish', 'Test', 'ZZ Bank', 'ZZ Parish Account', '000111222')");
$CH = (int)$pdo->lastInsertId();
$admin = zz_admin($pdo, 'dict.admin', 'church_admin', $CH);
$super = zz_admin($pdo, 'dict.super', 'super_admin', null);
$user  = zz_user($pdo, 'dict.user', $CH);
$one = fn(string $sql, array $a = []) => one($pdo, $sql, $a);

// =====================================================================================================
section('A. The database has exactly the 25 tables of the data dictionary');
$have = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
sort($have);
$want = DICTIONARY_TABLES;
sort($want);
check($have === $want, count($have) . ' tables, the same as the data dictionary' . (($d = array_merge(array_diff($have, $want), array_diff($want, $have))) ? ' (differs: ' . implode(', ', $d) . ')' : ''));
$cols = fn(string $t) => $pdo->query("SHOW COLUMNS FROM $t")->fetchAll(PDO::FETCH_COLUMN);
check($cols('announcement_bulletin') === ['post_id', 'church_id', 'post_type', 'title', 'body', 'category', 'topic', 'language', 'is_urgent', 'is_pinned', 'publish_date',
    'expires_date', 'notified_at', 'file_name', 'cover_image', 'created_by', 'created_at', 'updated_at'], 'announcement_bulletin has the columns of Table 4.14, in order');
check($cols('financial_records') === ['record_id', 'record_type', 'church_id', 'donor_user_id', 'donor_name', 'donor_phone', 'donor_email', 'purpose', 'message', 'amount',
    'payment_method', 'receipt_file', 'status', 'reject_reason', 'reviewed_by', 'reviewed_at', 'email_sent_at', 'week_date', 'note', 'created_by', 'created_at', 'updated_at'], 'financial_records has the columns of Table 4.19, in order');
check($cols('user') === ['user_id', 'admin_id', 'church_id', 'user_name', 'user_email', 'user_password', 'user_phone', 'date_of_birth', 'user_address', 'user_photo',
    'user_verified', 'verify_token_hash', 'created_at', 'updated_at'], 'user has the columns of Table 4.12, in order');

// =====================================================================================================
section('B. One-time email codes without a table of their own');
$p = otc_unpack(otc_pack(OTC_RESET, time() + 900, 2, otc_hash(OTC_RESET, 'user', 7, '123456')));
check($p && $p['purpose'] === 'r' && $p['tries'] === 2 && otc_matches($p, 'user', 7, '123456') && !otc_matches($p, 'user', 8, '123456') && !otc_matches($p, 'user', 7, '123457'), 'A packed code keeps its purpose, expiry and tries; it only matches its own account and code');
check(strlen(otc_pack(OTC_RESET, time() + 900, 9, otc_hash(OTC_RESET, 'user', 7, '1'))) <= 64 && otc_unpack(hash('sha256', 'x')) === null, 'It fits user.verify_token_hash (64), and an invite link hash is never read as a code');

// Email verification
$pdo->prepare('UPDATE user SET user_verified = 0 WHERE user_id = ?')->execute([$user]);
$pdo->prepare('UPDATE user SET verify_token_hash = ? WHERE user_id = ?')->execute([otc_pack(OTC_VERIFY, time() + 900, 0, otc_hash(OTC_VERIFY, 'user', $user, '424242')), $user]);
check(verify_email_code($pdo, $user, '111111') === 'wrong' && otc_unpack($one('SELECT verify_token_hash FROM user WHERE user_id = ?', [$user]))['tries'] === 1, 'A wrong verification code counts a try');
check(verify_email_code($pdo, $user, '424242') === 'ok' && (int)$one('SELECT user_verified FROM user WHERE user_id = ?', [$user]) === 1 && $one('SELECT verify_token_hash FROM user WHERE user_id = ?', [$user]) === null, 'The right code verifies the email and is used up');
$pdo->prepare('UPDATE user SET verify_token_hash = ? WHERE user_id = ?')->execute([otc_pack(OTC_VERIFY, time() - 1, 0, otc_hash(OTC_VERIFY, 'user', $user, '424242')), $user]);
check(verify_email_code($pdo, $user, '424242') === 'expired', 'An expired code is refused');
$pdo->prepare('UPDATE user SET verify_token_hash = ? WHERE user_id = ?')->execute([otc_pack(OTC_VERIFY, time() + 900, VERIFY_CODE_TRIES, otc_hash(OTC_VERIFY, 'user', $user, '424242')), $user]);
check(verify_email_code($pdo, $user, '424242') === 'locked', 'After too many wrong tries even the right code is refused');

// Password reset (parishioner and admin)
$pdo->prepare('UPDATE user SET verify_token_hash = NULL WHERE user_id = ?')->execute([$user]);
$code = create_reset_code($pdo, 'user', $user);
check($code !== null && create_reset_code($pdo, 'user', $user) === null, 'A reset code is made, and a second one within a minute is refused');
check(find_reset_by_code($pdo, 'zztest.dict.user@example.com', $code === '000000' ? '000001' : '000000') === null
    && otc_unpack($one('SELECT verify_token_hash FROM user WHERE user_id = ?', [$user]))['tries'] === 1, 'A wrong reset code counts a try');
check(verify_email_code($pdo, $user, $code) === 'none', 'A reset code cannot be used to verify an email address');
$found = find_reset_by_code($pdo, 'zztest.dict.user@example.com', $code);
check($found === ['account_type' => 'user', 'account_id' => $user], 'The right reset code finds the account');
finish_reset($pdo, 'user', $user);
check($one('SELECT verify_token_hash FROM user WHERE user_id = ?', [$user]) === null && find_reset_by_code($pdo, 'zztest.dict.user@example.com', $code) === null, 'After the reset the code is used up');
$acode = create_reset_code($pdo, 'admin', $admin);
check(find_reset_by_code($pdo, 'zztest.dict.admin@example.com', $acode) === ['account_type' => 'admin', 'account_id' => $admin]
    && $one('SELECT invite_expires FROM admin WHERE admin_id = ?', [$admin]) === null, 'Admins get reset codes too (in invite_token_hash; it is not shown as a pending invite)');
finish_reset($pdo, 'admin', $admin);
$pdo->prepare('UPDATE admin SET invite_token_hash = ? WHERE admin_id = ?')->execute([otc_pack(OTC_RESET, time() + 900, RESET_CODE_TRIES, otc_hash(OTC_RESET, 'admin', $admin, '555555')), $admin]);
check(find_reset_by_code($pdo, 'zztest.dict.admin@example.com', '555555') === null, 'A code with too many wrong tries no longer works');
$pdo->prepare('UPDATE admin SET invite_token_hash = NULL WHERE admin_id = ?')->execute([$admin]);

// =====================================================================================================
section('C. Church history and its source share church_history');
$stored = church_history_store("Founded in 1903.\n\n1903 – Mission founded", 'https://example.org/history');
check(church_history_parts($stored) === ["Founded in 1903.\n\n1903 – Mission founded", 'https://example.org/history'], 'History text and source are stored together and read back apart');
check(church_history_parts('Only text') === ['Only text', ''] && church_history_store('', '') === null, 'History without a source, and nothing at all, are handled');

// =====================================================================================================
section('D. Real pages over HTTP (' . $GLOBALS['ZZ_BASE'] . ')');
$tA = login('admin', 'church_admin', 'zztest.dict.admin@example.com', "announcement-form.php?church=$CH");
$tS = login('super', 'super_admin', 'zztest.dict.super@example.com', 'superadmin/statistics.php');
$tU = login('user', 'user', 'zztest.dict.user@example.com', "donations.php?church=$CH");

// Announcements
http('admin', 'announcement-form.php', ['csrf' => $tA, 'church' => $CH, 'title' => 'ZZTEST notice', 'message' => 'Hello parish', 'category' => 'General', 'priority' => 'urgent', 'date' => date('Y-m-d'), 'expires' => '']);
$ann = $pdo->query("SELECT * FROM announcement_bulletin WHERE church_id = $CH AND title = 'ZZTEST notice'")->fetch();
check($ann && $ann['post_type'] === 'announcement' && (int)$ann['is_urgent'] === 1, 'Church Admin posts an announcement (post_type announcement)');
check(str_contains(http('user', "announcements.php?church=$CH")['body'], 'ZZTEST notice'), 'It is shown on the Announcements page');
http('admin', 'announcements.php', ['csrf' => $tA, 'action' => 'toggle_pin', 'id' => $ann['post_id']]);
check((int)$one('SELECT is_pinned FROM announcement_bulletin WHERE post_id = ?', [$ann['post_id']]) === 1, 'It can be pinned');

// Bulletins (uploaded PDF and Bulletin Builder)
$pdf = sys_get_temp_dir() . '/zz-bulletin.pdf';
file_put_contents($pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
http('admin', 'bulletin-form.php', ['csrf' => $tA, 'church' => $CH, 'title' => 'ZZTEST bulletin', 'topic' => 'Advent', 'lang' => 'en', 'date' => date('Y-m-d')], ['pdf' => [$pdf, 'week.pdf']]);
$bul = $pdo->query("SELECT * FROM announcement_bulletin WHERE church_id = $CH AND title = 'ZZTEST bulletin'")->fetch();
check($bul && $bul['post_type'] === 'bulletin' && $bul['file_name'] && $bul['language'] === 'en', 'Church Admin uploads a PDF bulletin (post_type bulletin)');
$page = http('user', "announcements.php?church=$CH&tab=bulletins")['body'];
check(str_contains($page, 'ZZTEST bulletin') && !str_contains(http('user', "announcements.php?church=$CH")['body'], 'ZZTEST bulletin'), 'Bulletins are on the Bulletins tab only, announcements on theirs');
$tA = csrf_of(http('admin', "bulletin-builder.php?church=$CH")['body']) ?: $tA;
http('admin', 'bulletin-builder.php', ['csrf' => $tA, 'church' => $CH, 'action' => 'publish', 'title' => 'ZZTEST built', 'lang' => 'en', 'date' => date('Y-m-d'), 'intro' => 'Welcome', 'ann' => [$ann['post_id']]]);
$built = $pdo->query("SELECT * FROM announcement_bulletin WHERE church_id = $CH AND title = 'ZZTEST built'")->fetch();
check($built && $built['post_type'] === 'bulletin' && $built['file_name'] === null && json_decode((string)$built['body'], true), 'The Bulletin Builder saves its snapshot in body');
check($built && str_contains(http('user', "bulletin-view.php?id={$built['post_id']}")['body'], 'Welcome'), 'The built bulletin can be viewed');
http('admin', 'announcements.php', ['csrf' => $tA, 'action' => 'delete_bulletin', 'id' => $bul['post_id']]);
check(!$one('SELECT 1 FROM announcement_bulletin WHERE post_id = ?', [$bul['post_id']]), 'A bulletin can be deleted');
http('admin', 'announcements.php', ['csrf' => $tA, 'action' => 'delete_bulletin', 'id' => $ann['post_id']]);
check((bool)$one('SELECT 1 FROM announcement_bulletin WHERE post_id = ?', [$ann['post_id']]), '"Delete bulletin" with an announcement\'s id deletes nothing');
@unlink($pdf);

// Donations
$receipt = sys_get_temp_dir() . '/zz-receipt.pdf';
file_put_contents($receipt, "%PDF-1.4\n% ZZTEST receipt\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
http('user', 'donations.php', ['csrf' => $tU, 'church' => $CH, 'name' => 'ZZTEST Donor', 'phone' => '012-3456789', 'email' => 'zztest.dict.user@example.com',
    'amount' => '50.00', 'purpose' => 'Building Fund', 'message' => '', 'method' => 'bank'], ['receipt' => [$receipt, 'receipt.pdf']]);
$don = $pdo->query("SELECT * FROM financial_records WHERE church_id = $CH AND record_type = 'donation'")->fetch();
check($don && $don['status'] === 'pending' && $don['payment_method'] === 'bank' && (float)$don['amount'] === 50.0 && (int)$don['donor_user_id'] === $user, 'A parishioner\'s donation is a pending "donation" record');
$tA = csrf_of(http('admin', 'donation-manage.php')['body']) ?: $tA;
check(str_contains(http('admin', 'donation-manage.php')['body'], 'ZZTEST Donor'), 'It is listed for the Church Admin');
http('admin', "donation-review.php?id={$don['record_id']}", ['csrf' => $tA, 'action' => 'approve', 'id' => $don['record_id']]);
check($one('SELECT status FROM financial_records WHERE record_id = ?', [$don['record_id']]) === 'approved', 'The Church Admin approves it');
check(http('admin', "receipt.php?id={$don['record_id']}")['code'] === 200 && http('user', "receipt.php?id={$don['record_id']}")['code'] !== 200, 'The receipt is shown to the admin only');
@unlink($receipt);

// Weekly collections
$sun = date('Y-m-d', strtotime(date('w') === '0' ? 'today' : 'last sunday'));
http('admin', "collection-manage.php?church=$CH", ['csrf' => $tA, 'church' => $CH, 'action' => 'save', 'week' => $sun, 'amount' => '1250.50', 'note' => 'ZZTEST week']);
$col = $pdo->query("SELECT * FROM financial_records WHERE church_id = $CH AND record_type = 'collection'")->fetch();
check($col && (float)$col['amount'] === 1250.5 && $col['week_date'] === $sun && $col['status'] === 'approved', 'A weekly collection is a "collection" record');
http('admin', "collection-manage.php?church=$CH", ['csrf' => $tA, 'church' => $CH, 'action' => 'save', 'week' => $sun, 'amount' => '99']);
check((int)$one("SELECT COUNT(*) FROM financial_records WHERE church_id = ? AND record_type = 'collection'", [$CH]) === 1, 'A second collection on the same date is refused');
$cm = http('admin', "collection-manage.php?church=$CH")['body'];
check(str_contains($cm, '1,250.50') && !str_contains(http('admin', 'donation-manage.php')['body'], 'ZZTEST week'), 'Collections and donations are listed on their own pages');
check((int)$one("SELECT COUNT(*) FROM financial_records WHERE church_id = ? AND record_type = 'donation' AND status = 'pending'", [$CH]) === 0, 'A collection never shows up as a donation waiting for review');
http('admin', "collection-manage.php?church=$CH", ['csrf' => $tA, 'church' => $CH, 'action' => 'delete', 'id' => $col['record_id']]);
check(!$one('SELECT 1 FROM financial_records WHERE record_id = ?', [$col['record_id']]), 'A collection can be deleted');
http('admin', "collection-manage.php?church=$CH", ['csrf' => $tA, 'church' => $CH, 'action' => 'delete', 'id' => $don['record_id']]);
check((bool)$one('SELECT 1 FROM financial_records WHERE record_id = ?', [$don['record_id']]), 'Deleting a "collection" with a donation\'s id deletes nothing');

// Sacrament notes: line_date is a DATE; Anointing's emergency number is in line_close
$tA = csrf_of(http('admin', 'sacrament-schedule.php')['body']) ?: $tA;
http('admin', 'sacrament-schedule.php', ['csrf' => $tA, 'sacrament' => 'baptism', 'line_date' => '2027-01-17', 'line_brief' => 'Bring the certificate', 'line_close' => '10 January 2027', 'is_open' => '1']);
check($one("SELECT line_date FROM sacrament_schedules WHERE church_id = ? AND sacrament = 'baptism'", [$CH]) === '2027-01-17', 'The baptism date is saved as a date');
http('admin', 'sacrament-schedule.php', ['csrf' => $tA, 'sacrament' => 'baptism', 'line_date' => 'next Sunday', 'is_open' => '1']);
check($one("SELECT line_date FROM sacrament_schedules WHERE church_id = ? AND sacrament = 'baptism'", [$CH]) === null, 'Text that is not a date is not stored as one');
http('admin', 'sacrament-schedule.php', ['csrf' => $tA, 'sacrament' => 'anointing', 'line_close' => '012-345 6789', 'is_open' => '1']);
check($one("SELECT line_close FROM sacrament_schedules WHERE church_id = ? AND sacrament = 'anointing'", [$CH]) === '012-345 6789', 'The Anointing emergency number is saved');
$pdo->prepare("UPDATE user SET church_id = ? WHERE user_id = ?")->execute([$CH, $user]);
check(str_contains(http('user', 'sacrament-apply.php?type=anointing')['body'], 'tel:0123456789'), 'Parishioners see the emergency number as a phone link');

// Church history from the Church Information page
$tA = csrf_of(http('admin', "church-information.php?church=$CH")['body']) ?: $tA;
http('admin', "church-information.php?church=$CH", ['csrf' => $tA, 'church' => $CH, 'history' => 'ZZTEST parish story.', 'history_source' => 'https://example.org/zz']);
check(church_history_parts($one('SELECT church_history FROM church_info WHERE church_info_id = ?', [$CH])) === ['ZZTEST parish story.', 'https://example.org/zz'], 'The history and its source are saved into church_history');
$ci = http('user', "church-information.php?church=$CH")['body'];
check(str_contains($ci, 'ZZTEST parish story.') && str_contains($ci, 'example.org/zz') && !str_contains($ci, 'Source: https'), 'The page shows the history and a "Summarised from" link (not the raw Source line)');
http('admin', "church-information.php?church=$CH", ['csrf' => $tA, 'church' => $CH, 'clear' => 'history_source']);
check($one('SELECT church_history FROM church_info WHERE church_info_id = ?', [$CH]) === 'ZZTEST parish story.', 'Removing the source keeps the history');

// Site settings (file, not a table)
$sp = http('super', 'superadmin/statistics.php')['body'];
$vals = [];
foreach (SITE_STATS_DEFAULTS as $k => $_) $vals[$k] = preg_match('/name="stats\[' . $k . '\]"[^>]*value="([^"]*)"/', $sp, $m) ? str_replace(',', '', $m[1]) : '0';
http('super', 'superadmin/statistics.php', ['csrf' => $tS, 'stats' => ['priests' => '47'] + $vals]);
check(str_contains(http('plain', 'index.php')['body'], '47') && (int)(json_decode((string)@file_get_contents($siteFile), true)['stats']['priests'] ?? 0) === 47, 'The Super Admin edits a Home page figure; it is saved in the site settings file');
check(http('plain', 'uploads/site/site-data.json')['code'] === 403 || str_contains((string)@file_get_contents(__DIR__ . '/../uploads/site/.htaccess'), 'site-data.json'), 'The settings file is not served to browsers (Apache)');

finish();
