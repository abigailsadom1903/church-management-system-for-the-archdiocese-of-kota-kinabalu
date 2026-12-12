<?php
// Shared helpers for the command-line tests in this folder: assertions, an HTTP client with one cookie jar per
// person, sign-in through the real login.php, and temporary "ZZTEST" accounts that are removed at the end.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config/db.php';

const ZZ_PW = 'ZZtest#Pass2026';
$GLOBALS['ZZ_BASE'] = rtrim($argv[1] ?? 'http://localhost/church-management-system/', '/') . '/';
$GLOBALS['zz'] = ['pass' => 0, 'fail' => 0, 'jars' => [], 'admin' => [], 'user' => [], 'cleanup' => []];

function check(bool $ok, string $what): void
{
    $GLOBALS['zz'][$ok ? 'pass' : 'fail']++;
    echo $ok ? "  \033[32mPASS\033[0m $what\n" : "  \033[31mFAIL\033[0m $what\n";
}
function section(string $t): void { echo "\n== $t ==\n"; }
function one(PDO $pdo, string $sql, array $a = []) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); }
function finish(): never
{
    foreach ($GLOBALS['zz']['jars'] as $j) @unlink($j);
    echo "\n{$GLOBALS['zz']['pass']} passed, {$GLOBALS['zz']['fail']} failed\n";
    exit($GLOBALS['zz']['fail'] ? 1 : 0);
}

/** Removes earlier leftovers now, and everything made by zz_admin / zz_user (plus $extra callbacks) at the end. */
function zz_start(PDO $pdo, callable ...$extra): void
{
    $pdo->exec("DELETE FROM user WHERE user_email LIKE 'zztest.%@example.com'");
    $pdo->exec("DELETE FROM admin WHERE admin_email LIKE 'zztest.%@example.com'");
    foreach ($extra as $f) $f();
    register_shutdown_function(function () use ($pdo, $extra) {
        foreach ($extra as $f) $f();
        $pdo->exec("DELETE FROM user WHERE user_email LIKE 'zztest.%@example.com'");
        $pdo->exec("DELETE FROM admin WHERE admin_email LIKE 'zztest.%@example.com'");
        echo "\n(temporary test data removed)\n";
    });
}
function zz_admin(PDO $pdo, string $key, string $role, ?int $church): int
{
    $pdo->prepare('INSERT INTO admin (admin_name, admin_email, admin_password, admin_role, church_id) VALUES (?, ?, ?, ?, ?)')
        ->execute(["ZZTEST $key", "zztest.$key@example.com", password_hash(ZZ_PW, PASSWORD_DEFAULT), $role, $church]);
    return (int)$pdo->lastInsertId();
}
function zz_user(PDO $pdo, string $key, int $church, int $verified = 1): int
{
    $pdo->prepare('INSERT INTO user (church_id, user_name, user_email, user_password, user_verified) VALUES (?, ?, ?, ?, ?)')
        ->execute([$church, "ZZTEST $key", "zztest.$key@example.com", password_hash(ZZ_PW, PASSWORD_DEFAULT), $verified]);
    return (int)$pdo->lastInsertId();
}

/** One request as $who (each person keeps their own cookies). $files = [field => [path, upload name]] sends multipart. */
function http(string $who, string $path, ?array $post = null, array $files = []): array
{
    $jars = &$GLOBALS['zz']['jars'];
    $jars[$who] ??= tempnam(sys_get_temp_dir(), 'zzt');
    $c = curl_init($GLOBALS['ZZ_BASE'] . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jars[$who], CURLOPT_COOKIEFILE => $jars[$who], CURLOPT_TIMEOUT => 30]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        if ($files) {   // multipart: flat fields only
            foreach ($files as $field => [$file, $name]) $post[$field] = new CURLFile($file, '', $name);
            curl_setopt($c, CURLOPT_POSTFIELDS, $post);
        } else {
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
        }
    }
    $raw = curl_exec($c);
    if ($raw === false) exit("Could not reach {$GLOBALS['ZZ_BASE']}: " . curl_error($c) . "\nIs Apache running?\n");
    $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $head = substr($raw, 0, $hs);
    $out = ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => $head, 'body' => substr($raw, $hs),
            'location' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : ''];
    curl_close($c);
    return $out;
}
function csrf_of(string $html): string { return preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $m) ? $m[1] : ''; }
function js(array $r): array { return json_decode($r['body'], true) ?: []; }

/** Signs in through login.php; returns the session's CSRF token read from $formPage ('' = do not need one). */
function login(string $who, string $role, string $email, string $formPage = ''): string
{
    $r = http($who, 'login.php', ['csrf' => csrf_of(http($who, 'login.php')['body']), 'role' => $role, 'email' => $email, 'password' => ZZ_PW]);
    if ($r['code'] !== 302) exit("Login failed for $email\n");
    if ($formPage === '') return '';
    $t = csrf_of(http($who, $formPage)['body']);
    if ($t === '') exit("No CSRF token for $email on $formPage\n");
    return $t;
}
