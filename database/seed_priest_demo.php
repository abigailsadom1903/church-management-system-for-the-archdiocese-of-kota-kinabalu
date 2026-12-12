<?php
// Demo data for showing priest assignments to an examiner, in Sacred Heart Cathedral (the demo Church Admin's parish).
//
//   php database/seed_priest_demo.php            add (or refresh) the demo        (times are set relative to NOW)
//   php database/seed_priest_demo.php --remove   take every demo record out again
//
// Everything it adds is labelled "(Demo)" / "DEMO" and is removed by --remove; real priests and requests are not touched.
// Priest sign-ins (password Password123!, local testing only):
//   demo.fr.anthony@example.com   Fr. Anthony (Demo)  ON LEAVE today
//   demo.fr.benedict@example.com  Fr. Benedict (Demo) available; confirmed funeral
//   demo.fr.clement@example.com   Fr. Clement (Demo)  confirmed house blessing (his planned location for later bookings)
// Requests are made by the existing demo parishioner (demo.user@example.com).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/priest_helpers.php';

const DEMO_CHURCH = 1;
$requester = (int)$pdo->query("SELECT user_id FROM user WHERE user_email = 'demo.user@example.com'")->fetchColumn();
$church = $pdo->query('SELECT church_name FROM church_info WHERE church_info_id = ' . DEMO_CHURCH)->fetchColumn();
if (!$requester || !$church) exit("Needs church #1 and the demo parishioner (database/demo_user.sql).\n");

function demo_remove(PDO $pdo): void
{
    $pdo->exec("DELETE a FROM priest_assignments a JOIN church_priests p ON p.priest_id = a.priest_id WHERE p.priest_name LIKE '%(Demo)'");
    $pdo->exec("DELETE FROM pastoral_requests WHERE details LIKE '%\"demo\":true%'");
    $pdo->exec("DELETE FROM church_priests WHERE priest_name LIKE '%(Demo)'");
    $pdo->exec("DELETE FROM user WHERE user_email LIKE 'demo.fr.%@example.com'");
}
demo_remove($pdo);
if (in_array('--remove', $argv, true)) exit("Demo priests, requests and bookings removed.\n");

// ---- Places: the demo house, a later booking, a hospital for the sick visits (Likas / Kota Kinabalu area) ------
$house = [5.9804, 116.0735];
$p2    = [5.9930, 116.0850];
$hosp  = [5.9563, 116.0900];

// ---- Priests with sign-ins ------------------------------------------------------------------------------------
$hash = password_hash('Password123!', PASSWORD_DEFAULT);
$priests = [];
foreach (['anthony' => 'Fr. Anthony (Demo)', 'benedict' => 'Fr. Benedict (Demo)', 'clement' => 'Fr. Clement (Demo)'] as $key => $name) {
    $pdo->prepare('INSERT INTO user (church_id, user_name, user_email, user_password, user_verified) VALUES (?, ?, ?, ?, 1)')
        ->execute([DEMO_CHURCH, $name, "demo.fr.$key@example.com", $hash]);
    $uid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO church_priests (church_id, user_id, priest_name, priest_title, sort_order) VALUES (?, ?, ?, 'Assistant Priest', 90)")->execute([DEMO_CHURCH, $uid, $name]);
    $priests[$key] = (int)$pdo->lastInsertId();
}
$pdo->prepare("INSERT INTO priest_leave (priest_id, starts_at, ends_at, reason) VALUES (?, NOW() - INTERVAL 1 HOUR, NOW() + INTERVAL 1 DAY, 'Annual retreat')")->execute([$priests['anthony']]);

// ---- Requests from the demo parishioner (marked "demo") -------------------------------------------------------
$day = fn(int $n, string $hm) => date('Y-m-d', strtotime("+$n day")) . 'T' . $hm;
$req = function (string $service, array $d) use ($pdo, $requester): int {
    $pdo->prepare("INSERT INTO pastoral_requests (user_id, church_id, service, details, status, submitted_at) VALUES (?, ?, ?, ?, 'submitted', NOW())")
        ->execute([$requester, DEMO_CHURCH, $service, json_encode($d + ['demo' => true])]);
    return (int)$pdo->lastInsertId();
};
$bless = fn(array $pt, string $at, string $who) => $req('house_blessing', ['owner_name' => $who, 'address' => 'DEMO address, Likas, Kota Kinabalu', 'address_geo' => $pt[0] . ',' . $pt[1], 'preferred_at' => $at, 'contact_phone' => '0100000000', 'notes' => 'DEMO pastoral note (never sent to the AI)']);
$sick = fn(string $at, string $who) => $req('sick_visit', ['patient_name' => $who, 'communion' => 'yes', 'location' => 'Hospital A (Demo), Ward 3', 'location_geo' => $hosp[0] . ',' . $hosp[1], 'visit_at' => $at, 'contact_name' => 'DEMO Contact', 'contact_phone' => '0100000001', 'relationship' => 'Family']);

$nowBless = $bless($house, date('Y-m-d\TH:i', strtotime('+10 minutes')), 'DEMO Family Now');          // "nearest priest ... now"
$sick1 = $sick($day(1, '15:00'), 'DEMO Patient One');
$sick2 = $sick($day(1, '15:00'), 'DEMO Patient Two');
$funeralTomorrow = $req('funeral_assistance', ['deceased_name' => 'DEMO Deceased', 'date_of_death' => date('Y-m-d'), 'funeral_at' => $day(1, '09:00'), 'venue' => 'DEMO family home', 'venue_geo' => $house[0] . ',' . $house[1], 'contact_name' => 'DEMO', 'contact_phone' => '0100000002', 'relationship' => 'Son']);
$blocked = $bless($house, $day(2, '10:00'), 'DEMO Family Clash');                                         // clashes with Fr. Benedict's funeral
$planned = $bless($p2, $day(3, '09:00'), 'DEMO Family Planned');                                          // Fr. Clement, confirmed
$future = $bless([$p2[0] + 0.0009, $p2[1]], $day(3, '11:00'), 'DEMO Family Later');                        // measured from his planned location

// ---- Bookings ---------------------------------------------------------------------------------------------------
$book = function (array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO priest_assignments (church_id, kind, request_id, priest_id, service, starts_at, ends_at, lat, lng, status, confirmed_via, confirmed_at)
                   VALUES (?, 'request', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute($row);
    $id = (int)$pdo->lastInsertId();
    return $id;
};
$t = fn(int $n, string $hm) => date('Y-m-d H:i:s', strtotime(date('Y-m-d', strtotime("+$n day")) . " $hm"));
$funeral2 = $req('funeral_assistance', ['deceased_name' => 'DEMO Deceased Two', 'date_of_death' => date('Y-m-d'), 'funeral_at' => $day(2, '09:00'), 'venue' => 'DEMO funeral parlour', 'venue_geo' => $house[0] . ',' . $house[1], 'contact_name' => 'DEMO', 'contact_phone' => '0100000003', 'relationship' => 'Daughter']);
$book([DEMO_CHURCH, $funeral2, $priests['benedict'], 'funeral_assistance', $t(2, '09:00'), $t(2, '11:00'), $house[0], $house[1], 'accepted', 'priest', date('Y-m-d H:i:s')]);
$book([DEMO_CHURCH, $planned, $priests['clement'], 'house_blessing', $t(3, '09:00'), $t(3, '10:00'), $p2[0], $p2[1], 'accepted', 'priest', date('Y-m-d H:i:s')]);

echo "Demo ready in $church.\n";
echo "  Requests: " . implode(', ', array_map('pc_ref', [$nowBless, $sick1, $sick2, $funeralTomorrow, $blocked, $future])) . "\n";
echo "  Assign now:     pastoral-assign.php?id=$nowBless   (Fr. Benedict suggested, Fr. Anthony on leave, Fr. Clement 'Distance unknown')\n";
echo "  Funeral clash:  pastoral-assign.php?id=$blocked\n";
echo "  Planned place:  pastoral-assign.php?id=$future\n";
echo "Remove with:  php database/seed_priest_demo.php --remove\n";
