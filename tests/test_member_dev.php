<?php
declare(strict_types=1);
// 書目網會員登入流程測試（books_dev；用測試金鑰簽 token，不碰台灣聖經網）。用法：php tests/test_member_dev.php
// 只動 sso_id 900000001～900000003 這幾個測試會員，跑完刪掉。
ob_start();   // 先緩衝輸出，session_regenerate_id 才不會因為「已送出標頭」失敗
require dirname(__DIR__) . '/app/lib/member.php';
$ok = $bad = 0;
function t(string $n, bool $c, string $i = ''): void { global $ok, $bad; if ($c) { $ok++; echo "  ✓ {$n}\n"; } else { $bad++; echo "  ✗ {$n} {$i}\n"; } }
$db = (string) db()->query('SELECT DATABASE()')->fetchColumn();
if ($db !== 'books_dev') { echo "不是 books_dev（{$db}），停\n"; exit(2); }
$cleanup = fn () => db()->exec('DELETE FROM members WHERE sso_id BETWEEN 900000001 AND 900000003');
$cleanup();

$k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
$pub = openssl_pkey_get_details($k)['key'];
$b64 = fn ($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
function der2jose(string $der): string { $o = 2; $out = ''; for ($i = 0; $i < 2; $i++) { $len = ord($der[$o + 1]); $v = ltrim(substr($der, $o + 2, $len), "\x00"); $out .= str_pad($v, 32, "\x00", STR_PAD_LEFT); $o += 2 + $len; } return $out; }
$now = time();
$mk = function (array $c) use ($k, $b64): string { $h = $b64(json_encode(['alg' => 'ES256', 'typ' => 'JWT'])); $p = $b64(json_encode($c)); openssl_sign("$h.$p", $der, $k, OPENSSL_ALGO_SHA256); return "$h.$p." . $b64(der2jose($der)); };
$claims = fn (array $o = []) => $o + ['ID' => 900000001, 'Username' => 'u1', 'Name' => '測試會員甲', 'Avatar' => 'https://example.invalid/a.png', 'iss' => 'taiwanbible', 'iat' => $now - 5, 'exp' => $now + 3600, 'aud' => 7, 'ev' => 1];

// session 檔放自己的暫存目錄（php -S 那段也用同一個），跑完刪掉
$sessDir = sys_get_temp_dir() . '/books_member_test_' . bin2hex(random_bytes(4));
mkdir($sessDir, 0700);
session_save_path($sessDir);
session_id('test' . bin2hex(random_bytes(8)));
member_session();

// 1 沒按過「登入」就回呼 → 擋
$why = null; $id = member_handle_callback($mk($claims(['n' => 1])), 7, $now, $why, $pub);
t('沒有登入進行中 → 擋', $id === null && $why === 'not-pending', (string) $why);

// 2 正常登入：建會員、session 記 member_id、存的欄位對
$_SESSION['sso_pending_until'] = $now + 600;
$tok = $mk($claims());
$who = member_handle_callback($tok, 7, $now, $why, $pub);
t('回呼成功只記待確認：還沒登入、還沒建會員（小布 12/15 登入 CSRF）', is_array($who) && $who['name'] === '測試會員甲' && empty($_SESSION['member_id'])
  && (int) db()->query('SELECT COUNT(*) FROM members WHERE sso_id = 900000001')->fetchColumn() === 0, (string) $why);
$nonce = (string) ($_SESSION['sso_confirm']['nonce'] ?? '');
t('待確認有本站隨機碼（攻擊者讀不到）', strlen($nonce) === 64);
t('確認碼不對 → 不登入', member_confirm_login('x' . substr($nonce, 1), $now) === null && empty($_SESSION['member_id']));
t('確認碼不對一次就作廢（不能反覆猜）', !isset($_SESSION['sso_confirm']) && member_confirm_login($nonce, $now) === null);
$_SESSION['sso_pending_until'] = $now + 600;
member_handle_callback($mk($claims(['n' => 11])), 7, $now, $why, $pub);
t('確認碼空白 → 不登入', member_confirm_login('', $now) === null && empty($_SESSION['member_id']));
$_SESSION['sso_pending_until'] = $now + 600;
member_handle_callback($mk($claims(['n' => 12])), 7, $now, $why, $pub);
$nonce = (string) ($_SESSION['sso_confirm']['nonce'] ?? '');
$sidBefore = session_id(); $csrfBefore = (string) ($_SESSION['csrf'] ?? '');
$id = member_confirm_login($nonce, $now);
t('登入成功後 session id 換新、舊 id 的 session 檔刪掉（防 session 固定；小布 12/16 建議 1）', $id !== null && session_id() !== '' && session_id() !== $sidBefore
  && !is_file("{$sessDir}/sess_{$sidBefore}"), $sidBefore . ' → ' . session_id());
t('登入成功後 CSRF token 換新（小布 12/16 建議 1）', $csrfBefore !== '' && strlen((string) ($_SESSION['csrf'] ?? '')) === 64 && $_SESSION['csrf'] !== $csrfBefore);
$row = $id ? db()->query("SELECT * FROM members WHERE member_id = {$id}")->fetch() : null;
t('按確認才建會員、登入', $id !== null && (int) ($_SESSION['member_id'] ?? 0) === $id, (string) $why);
t('確認用過就清掉，不能再按一次', !isset($_SESSION['sso_confirm']) && member_confirm_login($nonce, $now) === null);
t('只存編號、暱稱、頭像', $row && (int) $row['sso_id'] === 900000001 && $row['name'] === '測試會員甲' && $row['avatar_url'] === 'https://example.invalid/a.png' && !array_key_exists('email', $row));
t('登入進行中用掉了', !isset($_SESSION['sso_pending_until']));

// 3 同一張 token 再來一次 → replay
$_SESSION['sso_pending_until'] = $now + 600;
$id2 = member_handle_callback($tok, 7, $now, $why, $pub); unset($_SESSION['sso_confirm']);
t('同一張 token 第二次 → replay', $id2 === null && $why === 'replay', (string) $why);

// 4 給別站（aud 6＝正式）的 token 拿到測試站 → aud
$_SESSION['sso_pending_until'] = $now + 600;
$id3 = member_handle_callback($mk($claims(['aud' => 6, 'n' => 2])), 7, $now, $why, $pub);
t('aud 不是本站 → 擋', $id3 === null && $why === 'aud', (string) $why);

// 5 同一人再登入：不重複建、暱稱更新、頭像非 https 不存
$_SESSION['sso_pending_until'] = $now + 600;
member_handle_callback($mk($claims(['Name' => '改名了', 'Avatar' => 'javascript:alert(1)', 'n' => 3])), 7, $now, $why, $pub);
$id4 = member_confirm_login((string) ($_SESSION['sso_confirm']['nonce'] ?? ''), $now);
$row = db()->query('SELECT COUNT(*) c, MAX(name) n, MAX(avatar_url) a FROM members WHERE sso_id = 900000001')->fetch();
t('同一人不重複建、暱稱更新', $id4 === $id && (int) $row['c'] === 1 && $row['n'] === '改名了', json_encode($row, JSON_UNESCAPED_UNICODE));
t('頭像不是 https 不存', $row['a'] === null);

// 5b 同一人再登入帶新 https 頭像：覆寫原本存的 avatar_url（SSO 修好後重登即更新；Asana 1221829411305081）
$_SESSION['sso_pending_until'] = $now + 600;
member_handle_callback($mk($claims(['Name' => '改名了', 'Avatar' => 'https://imgr2.taiwanbible.com/avatar/s150-demo.png', 'n' => 31])), 7, $now, $why, $pub);
$id4b = member_confirm_login((string) ($_SESSION['sso_confirm']['nonce'] ?? ''), $now);
$row = db()->query('SELECT COUNT(*) c, MAX(avatar_url) a FROM members WHERE sso_id = 900000001')->fetch();
t('再登入帶新 https 頭像時覆寫 avatar_url', $id4b === $id && (int) $row['c'] === 1 && $row['a'] === 'https://imgr2.taiwanbible.com/avatar/s150-demo.png', json_encode($row, JSON_UNESCAPED_UNICODE));

// 6 登入進行中過期 → 擋
$_SESSION['sso_pending_until'] = $now - 1;
$id5 = member_handle_callback($mk($claims(['ID' => 900000002, 'n' => 4])), 7, $now, $why, $pub);
t('登入進行中過期 → 擋', $id5 === null && $why === 'not-pending', (string) $why);

// 6b 待確認放太久（5 分鐘）→ 不登入
$_SESSION['sso_pending_until'] = $now + 600;
member_handle_callback($mk($claims(['ID' => 900000003, 'n' => 5])), 7, $now, $why, $pub);
$n3 = (string) ($_SESSION['sso_confirm']['nonce'] ?? '');
t('待確認超過 5 分鐘 → 不登入', $n3 !== '' && member_confirm_login($n3, $now + 301) === null
  && (int) db()->query('SELECT COUNT(*) FROM members WHERE sso_id = 900000003')->fetchColumn() === 0);

// 6c ID 超過 INT UNSIGNED → 回呼擋下（不在 INSERT 拋例外變 500）（小布 12/15 建議 2）
$_SESSION['sso_pending_until'] = $now + 600;
$big = member_handle_callback($mk($claims(['ID' => 4294967296, 'n' => 6])), 7, $now, $why, $pub);
t('ID 超過 4294967295 → 擋', $big === null && $why === 'id', (string) $why);

// 7 回去的網址只收站內路徑
t('safe_return 擋外站', member_safe_return('https://evil.example/') === '/' && member_safe_return('//evil.example') === '/' && member_safe_return('/\\evil') === '/' && member_safe_return('/me.php') === '/me.php');

// 9 頁面層（php -S 起 public/）：確認頁自己送防框架標頭；登出沒帶／帶錯 CSRF 回 400 而且沒登出（小布 12/16 建議 1、2）
$_SESSION['member_id'] = $id;
$sid = session_id();
session_write_close();   // php -S 要讀同一個 session 檔，先放開鎖
$port = 20000 + random_int(0, 9999);
$srv = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessDir, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
$http = function (string $method, string $path, array $post = [], string $cookie = '', string $cookieName = MEMBER_SESSION_NAME) use ($port): array {
    $body = http_build_query($post);
    $req = "{$method} {$path} HTTP/1.0\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n"
         . ($cookie !== '' ? "Cookie: {$cookieName}={$cookie}\r\n" : '')
         . ($method === 'POST' ? "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\n" : '')
         . "\r\n" . ($method === 'POST' ? $body : '');
    $fp = @fsockopen('127.0.0.1', $port, $en, $es, 5);
    if (!$fp) return [0, '', ''];
    fwrite($fp, $req);
    $res = (string) stream_get_contents($fp);
    fclose($fp);
    [$head, $b] = array_pad(explode("\r\n\r\n", $res, 2), 2, '');
    return [preg_match('#^HTTP/\S+ (\d+)#', $head, $m) ? (int) $m[1] : 0, $head, $b];
};
for ($i = 0; $i < 50; $i++) { $fp = @fsockopen('127.0.0.1', $port); if ($fp) { fclose($fp); break; } usleep(100000); }
// 9a 換金鑰後 session 改名（12/27）：帶舊名 books_member 的 cookie 不是登入狀態，新名才是
t('session 名稱已改成 books_member_r2', MEMBER_SESSION_NAME === 'books_member_r2');
[$c, , $b] = $http('GET', '/me.php', [], $sid);
t('新 cookie 名稱：/me.php 是登入狀態（看得到暱稱「改名了」）', $c === 200 && str_contains($b, '改名了'), (string) $c);
[$c, , $b] = $http('GET', '/me.php', [], $sid, 'books_member');
t('舊 cookie 名稱 books_member：/me.php 不是登入狀態（302 去登入）', $c === 302 && !str_contains($b, '改名了'), (string) $c);
// release/1.33.2-sso 從正式站 8dee757 開，沒有 M2-2 的 /api/me/books；改用短評端點驗 cookie 判斷（api/index.php get_book_reviews）
$bid = (int) db()->query('SELECT book_id FROM books WHERE is_published = 1 ORDER BY book_id LIMIT 1')->fetchColumn();
[$c, , $b] = $http('GET', "/api/books/{$bid}/reviews", [], $sid);
t('新 cookie 名稱：/api/books/{id}/reviews 的 me 是登入者（對照）', $c === 200 && str_contains($b, '"member_id"'), "{$bid} {$c}");
[$c, , $b] = $http('GET', "/api/books/{$bid}/reviews", [], $sid, 'books_member');
t('舊 cookie 名稱：/api/books/{id}/reviews 的 me 不是登入者', $c === 200 && !str_contains($b, '"member_id"'), "{$bid} {$c}");
// 9a-2 我的書庫（M2-2）：真的登入、真的加書。1.33.2 改 cookie 名時書庫端點還寫死舊名，登入的人一直被當成沒登入
$shelf = function (string $method, string $cookie, ?array $json = null, string $csrf = '') use ($port, $sid, $bid): array {
    $h = "Cookie: {$cookie}={$sid}\r\nContent-Type: application/json\r\n" . ($csrf !== '' ? "X-CSRF-Token: {$csrf}\r\n" : '');
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $h, 'content' => $json === null ? '' : json_encode($json), 'ignore_errors' => true]]);
    $r = json_decode((string) file_get_contents("http://127.0.0.1:{$port}/api/me/books/{$bid}", false, $ctx), true);
    return is_array($r) ? $r : [];
};
$r = $shelf('GET', MEMBER_SESSION_NAME); $tok9 = (string) ($r['data']['csrf'] ?? '');
t('書庫：登入的人問狀態 → login=true、有 CSRF、還沒加', ($r['data']['login'] ?? null) === true && strlen($tok9) === 64 && $r['data']['state'] === null);
$r = $shelf('GET', 'books_member');
t('書庫：舊 cookie 名稱 → login=false', ($r['data']['login'] ?? null) === false);
$r = $shelf('PUT', MEMBER_SESSION_NAME, ['state' => 'want']);
t('書庫：沒帶 CSRF 不能加', ($r['error']['code'] ?? '') === 'csrf_invalid', json_encode($r));
$r = $shelf('PUT', MEMBER_SESSION_NAME, ['state' => 'want'], $tok9);
t('書庫：標成想讀 → 存進去', ($r['data']['state'] ?? '') === 'want' && ($shelf('GET', MEMBER_SESSION_NAME)['data']['state'] ?? '') === 'want', json_encode($r));
$shelf('DELETE', MEMBER_SESSION_NAME, null, $tok9);
$r = $shelf('GET', MEMBER_SESSION_NAME);
t('書庫：移出 → 回到沒加', ($r['data']['login'] ?? null) === true && array_key_exists('state', $r['data']) && $r['data']['state'] === null);
// 9b 知道自己舊 sid 的人改用新 cookie 名：舊世代的 session 檔（沒有 _epoch）要被作廢，不是登入狀態（小秘 12/26 自動審查【高】）
$oldSid = 'old' . bin2hex(random_bytes(8));
file_put_contents("{$sessDir}/sess_{$oldSid}", 'member_id|i:' . (int) $id . ';csrf|s:64:"' . str_repeat('a', 64) . '";');
[$c, , $b] = $http('GET', '/me.php', [], $oldSid);
t('舊世代 session 檔＋新 cookie 名：/me.php 不是登入狀態（302 去登入）', $c === 302 && !str_contains($b, '改名了'), (string) $c);
t('舊世代 session 檔被刪掉（換新 id）', !is_file("{$sessDir}/sess_{$oldSid}"));
$oldSid2 = 'old' . bin2hex(random_bytes(8));
file_put_contents("{$sessDir}/sess_{$oldSid2}", 'member_id|i:' . (int) $id . ';');
[$c, , $b] = $http('GET', "/api/books/{$bid}/reviews", [], $oldSid2);
t('舊世代 session 檔＋新 cookie 名：/api/books/{id}/reviews 的 me 不是登入者', $c === 200 && !str_contains($b, '"member_id"'), "{$bid} {$c}");
[$c, $h] = $http('GET', '/login_confirm.php');
t("確認頁自己送 CSP frame-ancestors 'none'（不靠 nginx）", (bool) preg_match("#^Content-Security-Policy:.*frame-ancestors 'none'#mi", $h), "{$c} {$h}");
t('確認頁自己送 X-Frame-Options: DENY', (bool) preg_match('#^X-Frame-Options:\s*DENY\s*$#mi', $h), "{$c}");
[$c] = $http('POST', '/me.php', ['act' => 'logout'], $sid);
t('登出沒帶 CSRF → 400', $c === 400, (string) $c);
[$c] = $http('POST', '/me.php', ['act' => 'logout', 'csrf' => str_repeat('0', 64)], $sid);
t('登出帶錯 CSRF → 400', $c === 400, (string) $c);
session_id($sid); session_start();
$still = (int) ($_SESSION['member_id'] ?? 0); $csrfNow = (string) ($_SESSION['csrf'] ?? '');
session_write_close();
t('沒帶／帶錯 CSRF 的登出沒有登出', $still === $id);
[$c] = $http('POST', '/me.php', ['act' => 'logout', 'csrf' => $csrfNow], $sid);
session_id($sid); session_start();
t('對照：帶對的 CSRF 才登出（303、session 清掉）', $c === 303 && empty($_SESSION['member_id']), (string) $c);
proc_terminate($srv); proc_close($srv);

// 8 member_current、刪帳號
$_SESSION['member_id'] = $id;
$cur = member_current();
t('member_current 讀得到', $cur && (int) $cur['member_id'] === $id);
t('刪帳號', member_delete($id) && (int) db()->query('SELECT COUNT(*) FROM members WHERE sso_id = 900000001')->fetchColumn() === 0 && empty($_SESSION['member_id']));

$cleanup();
db()->exec("DELETE FROM sso_seen WHERE exp <= " . ($now + 3600));
session_write_close();
array_map('unlink', glob("{$sessDir}/sess_*") ?: []);
@rmdir($sessDir);
echo "\n" . ($bad ? "失敗 {$bad} 項" : "全綠：{$ok} 項通過") . "\n";
exit($bad ? 1 : 0);
