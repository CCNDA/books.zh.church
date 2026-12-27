<?php
declare(strict_types=1);
// 測試站專用登入（test_login.php）測試。books_dev；用 tools/dev/mkjwt.php 的開發測試金鑰簽 Cloudflare Access JWT。
// 用法：php tests/test_test_login_dev.php（第三段 HTTP 測試要先放測試包裝的 config/app.local.php，見 PR #104 說明）
// 只動 sso_id 900000101～900000102 兩個測試會員，跑完刪掉。
ob_start();
require dirname(__DIR__) . '/app/lib/test_login.php';
$ok = $bad = 0;
function t(string $n, bool $c, string $i = ''): void { global $ok, $bad; if ($c) { $ok++; echo "  ✓ {$n}\n"; } else { $bad++; echo "  ✗ {$n} {$i}\n"; } }
$db = (string) db()->query('SELECT DATABASE()')->fetchColumn();
if ($db !== 'books_dev') { echo "不是 books_dev（{$db}），停\n"; exit(2); }
$cleanup = fn () => db()->exec("DELETE FROM members WHERE sso_id BETWEEN 900000101 AND 900000102 OR (sso_id = 12345 AND name = '真的會員號碼')");
$cleanup();

$root = dirname(__DIR__);
$jwt = fn (string $who) => trim((string) shell_exec('php ' . escapeshellarg("$root/tools/dev/mkjwt.php") . ' ' . escapeshellarg($who)));
$tmp = sys_get_temp_dir() . '/books_tl_test_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$audit = "$tmp/audit.jsonl";
$base = app_config();
$tl = ['enabled' => true, 'audit_file' => $audit, 'hosts' => ['test-books.ps194.net'], 'identities' => ['ituncle@ccra.tw', 'service:svc-ok'],
       'accounts' => ['A' => ['sso_id' => 900000101, 'name' => '書目網驗收測試A'], 'B' => ['sso_id' => 900000102, 'name' => '書目網驗收測試B'],
                      'C' => ['sso_id' => 12345, 'name' => '真的會員號碼'], 'bad' => ['sso_id' => 900000103, 'name' => 'x']]];
$cfg = fn (array $o = []) => $base + ['test_login' => $o + $tl];
$req = function (string $host, ?string $token) { $_SERVER['HTTP_HOST'] = $host; if ($token === null) unset($_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION']); else $_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION'] = $token; };
$good = $jwt('ituncle@ccra.tw');

echo "一、開關（全部成立才開，fail-closed）\n";
$why = null; $req('test-books.ps194.net', $good);
t('config 沒有 test_login（正式機的樣子）→ 不開', test_login_gate($base, $why) === null && $why === 'disabled', (string) $why);
t('enabled 不是嚴格 true（"1"）→ 不開', test_login_gate($cfg(['enabled' => '1']), $why) === null && $why === 'disabled');
t('沒設稽核 log → 不開', test_login_gate($cfg(['audit_file' => '']), $why) === null && $why === 'no-audit-file');
$req('books.zh.church', $good);
t('正式站網址：就算白名單寫了也不開', test_login_gate($cfg(['hosts' => ['books.zh.church']]), $why) === null && $why === 'prod-host');
$req('evil.example', $good);
t('不在網址白名單 → 不開', test_login_gate($cfg(), $why) === null && $why === 'host-not-allowed');
$req('test-books.ps194.net', null);
t('沒有 Cloudflare Access 憑證 → 不開', test_login_gate($cfg(), $why) === null && str_starts_with((string) $why, 'cf:'), (string) $why);
[$h, $p, $s] = explode('.', $good);
$cl = json_decode(base64_decode(strtr($p, '-_', '+/')), true); $cl['email'] = 'ituncle@ccra.tw';
$forged = $h . '.' . rtrim(strtr(base64_encode(json_encode($cl + ['x' => 1])), '+/', '-_'), '=') . '.' . $s;
$req('test-books.ps194.net', $forged);
t('憑證被竄改（簽章不符）→ 不開', test_login_gate($cfg(), $why) === null && str_starts_with((string) $why, 'cf:'), (string) $why);
$req('test-books.ps194.net', $jwt('someone@ccnda.org'));
t('憑證有效但身分不在白名單（連協會帳號也不行）→ 不開', test_login_gate($cfg(), $why) === null && str_starts_with((string) $why, 'identity-not-allowed'), (string) $why);
$req('test-books.ps194.net', $jwt('--svc=svc-other'));
t('服務權杖不在白名單 → 不開', test_login_gate($cfg(), $why) === null);
$req('test-books.ps194.net', $jwt('--svc=svc-ok'));
$g = test_login_gate($cfg(), $why);
t('白名單內的服務權杖 → 開', is_array($g) && $g['identity'] === 'service:svc-ok', (string) $why);
$req('test-books.ps194.net', $good);
$g = test_login_gate($cfg(['accounts' => []]), $why);
t('沒有測試會員 → 不開', $g === null && $why === 'no-accounts');
$g = test_login_gate($cfg(), $why);
t('全部成立 → 開，身分是 Cloudflare 驗過的 email', is_array($g) && $g['identity'] === 'ituncle@ccra.tw', (string) $why);
t('只收保留號碼段 900000100～900000199 的測試會員（真號碼 12345、鍵名不對的都丟掉）', is_array($g) && array_keys($g['accounts']) === ['A', 'B']);

echo "二、限流、同源\n";
$okN = 0; for ($i = 0; $i < 10; $i++) { $okN += test_login_rate_ok('rate@test', 1000, $tmp) ? 1 : 0; }
t('同一身分 10 分鐘內前 10 次放行', $okN === 10);
t('第 11 次擋下', test_login_rate_ok('rate@test', 1001, $tmp) === false);
t('10 分鐘後恢復', test_login_rate_ok('rate@test', 1000 + 601, $tmp) === true);
t('別的身分不受影響', test_login_rate_ok('other@test', 1001, $tmp) === true);
$_SERVER['HTTP_HOST'] = 'test-books.ps194.net';
$_SERVER['HTTP_ORIGIN'] = 'https://test-books.ps194.net'; t('Origin 同源 → 過', test_login_same_origin());
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example'; t('Origin 跨站 → 擋', !test_login_same_origin());
$_SERVER['HTTP_ORIGIN'] = 'null'; t('Origin null → 擋', !test_login_same_origin());
unset($_SERVER['HTTP_ORIGIN']); $_SERVER['HTTP_REFERER'] = 'https://test-books.ps194.net/test_login.php'; t('沒 Origin、Referer 同源 → 過', test_login_same_origin());
$_SERVER['HTTP_REFERER'] = 'https://test-books.ps194.net.evil.example/'; t('Referer 假冒前綴 → 擋', !test_login_same_origin());
unset($_SERVER['HTTP_REFERER']); t('兩個都沒有 → 擋', !test_login_same_origin());

echo "二之二、身分正規化、限流寫檔、deploy 防呆\n";
$req('test-books.ps194.net', $jwt('--svc= SVC-OK '));
$g = test_login_gate($cfg(), $why);
t('服務權杖 Client ID 前後空白、大小寫不同 → 正規化成同一個 service:svc-ok', is_array($g) && $g['identity'] === 'service:svc-ok', (string) $why);
$req('test-books.ps194.net', $jwt('ItUncle@CCRA.tw'));
$g = test_login_gate($cfg(), $why);
t('email 大小寫不同 → 回傳的身分是小寫（限流 key／稽核一致）', is_array($g) && $g['identity'] === 'ituncle@ccra.tw', (string) $why);
test_login_rate_ok('flush@test', 2000, $tmp);
$rf = $tmp . '/books_test_login_rate_' . hash('sha256', 'flush@test') . '.json';
t('限流檔放到指定的目錄，而且放鎖前已寫進檔案', is_file($rf) && json_decode((string) file_get_contents($rf), true) === [2000]);
$chk = function (string $php): int { global $tmp; $f = "$tmp/cfg_" . bin2hex(random_bytes(3)) . '.php'; file_put_contents($f, $php); exec('php ' . escapeshellarg(dirname(__DIR__) . '/deploy/check_no_test_login.php') . ' ' . escapeshellarg($f) . ' 2>/dev/null', $o, $rc); return $rc; };
t('deploy 防呆：沒有 test_login → 0', $chk("<?php return ['db' => []];") === 0);
t('deploy 防呆：單行陣列裡的 test_login 也抓得到 → 1', $chk("<?php return ['db' => [], 'test_login' => ['enabled' => true]];") === 1);
t('deploy 防呆：$c[\'test_login\'] = … 的寫法也抓得到 → 1', $chk("<?php \$c = ['db' => []];\n\$c['test_login'] = [];\nreturn \$c;") === 1);
t('deploy 防呆：只出現在註解裡 → 0（不誤報）', $chk("<?php /*\n 'test_login' => [],\n*/\nreturn ['db' => []];") === 0);
t('deploy 防呆：config 壞掉 → 2（停，不當成沒有）', $chk("<?php return ;;( ") === 2);

echo "三、實際用 HTTP 打（php -S）\n";
// 這段要 config/app.local.php 支援 TL_ENABLE／TL_CFG 環境變數（測試時暫放的包裝檔，見 PR 說明；不進版控）
if (!str_contains((string) @file_get_contents("$root/config/app.local.php"), 'TL_ENABLE')) { echo "config/app.local.php 不是測試包裝檔，略過 HTTP 測試\n"; $bad++; }
else {
    $serve = function (bool $enable) use ($root, $tl, $tmp): array {
        $port = random_int(20000, 29999);
        $env = 'TL_ENABLE=' . ($enable ? '1' : '0') . ' TL_CFG=' . escapeshellarg(json_encode($tl)) . ' TMPDIR=' . escapeshellarg($tmp);
        $pid = (int) shell_exec("$env php -d display_errors=1 -d error_reporting=E_ALL -d session.save_path=" . escapeshellarg($tmp) . " -S 127.0.0.1:$port -t " . escapeshellarg("$root/public") . " >/dev/null 2>&1 & echo \$!");
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) usleep(100000);
        return [$port, $pid];
    };
    $http = function (int $port, string $method, string $path, array $hdr = [], string $body = ''): array {
        $ch = curl_init("http://127.0.0.1:$port$path");
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
        if ($body !== '') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $r = (string) curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
        return [$code, substr($r, 0, $hs), substr($r, $hs)];
    };
    [$port, $pid] = $serve(true);
    $H = fn (array $x = []) => array_merge(['Host: test-books.ps194.net', 'CF-Visitor: {"scheme":"https"}'], $x);
    [$c] = $http($port, 'GET', '/test_login.php', $H());
    t('沒有 Cloudflare 憑證 → 404', $c === 404, (string) $c);
    [$c] = $http($port, 'GET', '/test_login.php', $H(['Cf-Access-Jwt-Assertion: ' . $jwt('someone@ccnda.org')]));
    t('不在白名單的身分 → 404', $c === 404, (string) $c);
    [$c] = $http($port, 'GET', '/test_login.php', ['Host: books.zh.church', 'Cf-Access-Jwt-Assertion: ' . $good]);
    t('用正式站網址打 → 404', $c === 404, (string) $c);
    [$c, $hd, $b] = $http($port, 'GET', '/test_login.php', $H(['Cf-Access-Jwt-Assertion: ' . $good]));
    t('白名單身分 → 200，看得到 A、B 兩顆按鈕', $c === 200 && substr_count($b, 'name="account"') === 2 && str_contains($b, '書目網驗收測試A'), (string) $c);
    t('頁面有防框架與 no-store 標頭', stripos($hd, "frame-ancestors 'none'") !== false && stripos($hd, 'Cache-Control: no-store') !== false);
    preg_match('/books_member=([^;]+)/', $hd, $m1); $cookie = 'books_member=' . ($m1[1] ?? '');
    preg_match('/name="csrf" value="([0-9a-f]+)"/', $b, $m2); $csrf = $m2[1] ?? '';
    $post = fn (array $f, array $x = []) => $http($port, 'POST', '/test_login.php', $H(array_merge(['Cf-Access-Jwt-Assertion: ' . $good, 'Cookie: ' . $cookie, 'Content-Type: application/x-www-form-urlencoded'], $x)), http_build_query($f));
    [$c] = $post(['account' => 'A'], ['Origin: https://test-books.ps194.net']);
    t('POST 沒帶 CSRF → 400', $c === 400, (string) $c);
    [$c] = $post(['account' => 'A', 'csrf' => $csrf], ['Origin: https://evil.example']);
    t('POST 跨站 Origin → 400', $c === 400, (string) $c);
    [$c] = $post(['account' => 'C', 'csrf' => $csrf], ['Origin: https://test-books.ps194.net']);
    t('POST 不在白名單的會員（真號碼）→ 400，沒有建會員', $c === 400 && (int) db()->query('SELECT COUNT(*) FROM members WHERE sso_id = 12345 AND name = "真的會員號碼"')->fetchColumn() === 0, (string) $c);
    [$c, $hd] = $post(['account' => 'A', 'csrf' => $csrf], ['Origin: https://test-books.ps194.net']);
    preg_match('/books_member=([^;]+)/', $hd, $m3);
    t('POST 正確 → 303 到 /me.php，換了新的 session id', $c === 303 && stripos($hd, 'Location: /me.php') !== false && !empty($m3[1]) && 'books_member=' . $m3[1] !== $cookie, (string) $c);
    [$c, , $b] = $http($port, 'GET', '/me.php', $H(['Cookie: books_member=' . ($m3[1] ?? '')]));
    t('拿新 session 打 /me.php → 200，是測試會員 A', $c === 200 && str_contains($b, '書目網驗收測試A'), (string) $c);
    $rows = array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) @file_get_contents($audit))));
    $evs = array_count_values(array_map(fn ($r) => (string) ($r['ev'] ?? ''), $rows));
    t('稽核 log：成功 1 筆、失敗 3 筆、擋門的都有記，而且記了身分', ($evs['login'] ?? 0) === 1 && ($evs['fail'] ?? 0) === 3 && ($evs['gate-deny'] ?? 0) >= 3
      && in_array('ituncle@ccra.tw', array_map(fn ($r) => (string) ($r['identity'] ?? ''), $rows), true), json_encode($evs));
    [$c, , $b] = array_pad($post(['account[]' => 'A', 'csrf' => $csrf], ['Origin: https://test-books.ps194.net']), 3, '');
    t('account 送成陣列 → 400，不噴 PHP Warning', $c === 400 && !str_contains((string) $b, 'Warning'), (string) $c);
    for ($i = 0; $i < 12; $i++) { [$c] = $post(['account' => 'A', 'csrf' => 'x'], ['Origin: https://test-books.ps194.net']); }
    t('同一身分連打 → 429', $c === 429, (string) $c);
    exec("kill $pid");
    [$port2, $pid2] = $serve(false);
    [$c] = $http($port2, 'GET', '/test_login.php', ['Host: test-books.ps194.net', 'Cf-Access-Jwt-Assertion: ' . $good]);
    [$c2] = $http($port2, 'POST', '/test_login.php', ['Host: test-books.ps194.net', 'Cf-Access-Jwt-Assertion: ' . $good], 'account=A');
    t('config 沒有 test_login（正式設定）：GET、POST 都 404，跟沒有這個網址一樣', $c === 404 && $c2 === 404, "$c $c2");
    exec("kill $pid2");
}
$cleanup();
exec('rm -rf ' . escapeshellarg($tmp));
echo "\n通過 {$ok}／失敗 {$bad}\n" . ($bad === 0 ? "ALL PASS\n" : "FAILED\n");
exit($bad === 0 ? 0 : 1);
