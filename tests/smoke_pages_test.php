<?php
// Opens every page as a visitor, a parishioner, a Church Admin and the Super Admin, and fails on a PHP error, an
// uncaught database error or a server error. A quick check after a change to the database layout.
//   php tests/smoke_pages_test.php [base url]      (default http://localhost/church-management-system/)
require __DIR__ . '/lib.php';

$church = (int)one($pdo, "SELECT church_info_id FROM church_info WHERE church_name = 'Sacred Heart Cathedral'") ?: (int)one($pdo, 'SELECT MIN(church_info_id) FROM church_info');
zz_start($pdo);
zz_admin($pdo, 'super', 'super_admin', null);
zz_admin($pdo, 'cadmin', 'church_admin', $church);
zz_user($pdo, 'user', $church);
login('super', 'super_admin', 'zztest.super@example.com');
login('cadmin', 'church_admin', 'zztest.cadmin@example.com');
login('user', 'user', 'zztest.user@example.com');

// Some ids to open detail pages with (whatever exists in this database).
$id = fn(string $sql) => (int)one($pdo, $sql);
$program = $id("SELECT program_id FROM catechesis_programs WHERE church_id = $church ORDER BY program_id LIMIT 1");
$event = $id("SELECT event_id FROM events WHERE church_id = $church ORDER BY registration_required DESC, event_id DESC LIMIT 1");
$bulletin = $id("SELECT post_id FROM announcement_bulletin WHERE post_type = 'bulletin' ORDER BY post_id DESC LIMIT 1");
$announcement = $id("SELECT post_id FROM announcement_bulletin WHERE post_type = 'announcement' AND church_id = $church ORDER BY post_id DESC LIMIT 1");
$donation = $id("SELECT record_id FROM financial_records WHERE record_type = 'donation' AND church_id = $church ORDER BY record_id DESC LIMIT 1");
$request = $id("SELECT request_id FROM pastoral_requests WHERE church_id = $church ORDER BY request_id DESC LIMIT 1");
$app = $id("SELECT application_id FROM sacrament_applications WHERE church_id = $church ORDER BY application_id DESC LIMIT 1");

$public = ['index.php', 'login.php', 'register.php', 'forgot-password.php', 'reset-password.php', 'announcements.php', "announcements.php?church=$church",
    "announcements.php?church=$church&tab=bulletins", 'church-information.php', "church-information.php?church=$church", 'events.php', "event.php?id=$event",
    'donations.php', "donations.php?church=$church", 'mass-finder.php', 'privacy.php', 'terms.php', 'cookies.php', 'sacraments.php', 'catechesis.php', 'pastoral-care.php'];
if ($bulletin) $public[] = "bulletin-view.php?id=$bulletin";
$userPages = ['index.php', 'profile.php', 'account.php', 'my-events.php', 'catechesis.php', 'sacraments.php', 'sacrament-status.php', 'pastoral-status.php', 'pastoral-care.php',
    'sacrament-apply.php?type=baptism', 'sacrament-apply.php?type=anointing', 'sacrament-confession.php', "donations.php?church=$church", 'assistant.php', 'verify-email.php', "event-chat.php?id=$event"];
$adminPages = ['churchadmin/dashboard.php', 'announcements.php', "announcement-form.php?church=$church", "bulletin-form.php?church=$church", "bulletin-builder.php?church=$church",
    'catechesis-manage.php', "catechesis-manage.php?program=$program", "catechesis-teach.php?program=$program&view=attend", "catechesis-teach.php?program=$program&view=sessions",
    "catechesis-teach.php?program=$program&view=history", "catechesis-teach.php?program=$program&view=progress", "catechesis-lessons.php?program=$program",
    "catechesis-teachers.php?program=$program", "catechesis-program-form.php?id=$program", 'collection-manage.php', 'confession-manage.php', 'donation-manage.php', 'donation-settings.php',
    "event-form.php?church=$church", "event-participants.php?id=$event", "event-organizers.php?id=$event", "event-chat.php?id=$event", 'pastoral-manage.php', 'pastoral-services.php',
    'pastoral-schedule.php', 'pastoral-timetable.php', 'priests-manage.php', 'sacrament-review.php', 'sacrament-schedule.php', 'admin-ai.php', 'church-information.php', 'events.php'];
if ($announcement) $adminPages[] = "announcement-form.php?id=$announcement";
if ($donation) { $adminPages[] = "donation-review.php?id=$donation"; $adminPages[] = "donation-email-preview.php?id=$donation"; }
if ($request) $adminPages[] = "pastoral-assign.php?request=$request";
if ($app) $adminPages[] = "sacrament-review.php?id=$app";
$superPages = ['superadmin/dashboard.php', 'superadmin/statistics.php', 'superadmin/about.php', 'superadmin/admins.php', 'donation-report.php', 'donation-report.php?tab=summary',
    'report-all.php', 'catechesis-manage.php', 'donation-manage.php', 'announcements.php', 'church-information.php'];

$bad = '/(Fatal error|Warning:|Notice:|Deprecated:|Uncaught|SQLSTATE|PDOException|Stack trace)/';
foreach (['plain' => $public, 'user' => $userPages, 'cadmin' => $adminPages, 'super' => $superPages] as $who => $pages) {
    section("Pages as $who");
    foreach ($pages as $p) {
        $r = http($who, $p);
        $err = preg_match($bad, $r['body'], $m) ? $m[1] : '';
        $snip = $err ? ' -> ' . trim(preg_replace('/\s+/', ' ', strip_tags(substr($r['body'], max(0, strpos($r['body'], $err) - 20), 260)))) : '';
        check($r['code'] < 500 && $err === '', "$p (HTTP {$r['code']})$snip");
    }
}
finish();
