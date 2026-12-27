<?php
declare(strict_types=1);

/**
 * 測試站專用會員登入（不經台灣聖經網 SSO）——只給驗收用（Asana 1221845948888074、PR #104；大蘇 12/27 M2-3 驗收被 SSO 的 Turnstile 擋住）。
 *
 * ★ 預設不存在：以下「全部」成立才開，任何一項不成立一律當作沒有這個網址（404），fail-closed：
 *   1. config test_login.enabled === true（嚴格 true；正式機 config 不要有 test_login 這一段，deploy.sh 也會擋）
 *   2. 連的是 books_dev 資料庫（SELECT DATABASE()）
 *   3. Host 不是正式站（books.zh.church 寫死拒絕），而且在 test_login.hosts 白名單裡
 *   4. 請求帶著 Cloudflare Access 的 JWT，簽章／iss／aud／到期都驗過（cf_access_claims，跟後台同一套驗章），
 *      而且身分（email，或服務權杖的 Client ID）在 test_login.identities 白名單裡
 *   → 也就是說：沒過 Cloudflare Access 的人連頁面都看不到；過了 Access 但不是白名單的人也看不到。
 * ★ 不用另外發 token：身分由 Cloudflare Access 證明（大蘇本來就要先過 Access 才進得了測試站），
 *   所以沒有「怎麼把密碼／token 安全交給他」的問題，也沒有可外流的長效憑證。
 * ★ 只能登入 test_login.accounts 列的測試會員（sso_id 限 900000100～900000199 這段保留號碼，跟真的台灣聖經網會員不會撞），
 *   登入時在 books_dev 建／更新這兩列，不碰真的會員。
 * ★ 送出要 POST＋本站 CSRF＋同源 Origin；每個身分 10 分鐘最多 10 次；每次成功／失敗都寫稽核 log（test_login.audit_file，沒設就不開）。
 */

require_once __DIR__ . '/member.php';
require_once __DIR__ . '/cf_access.php';

const TEST_LOGIN_PROD_HOSTS = ['books.zh.church', 'www.books.zh.church'];
const TEST_LOGIN_SSO_MIN = 900000100;
const TEST_LOGIN_SSO_MAX = 900000199;
const TEST_LOGIN_RATE_MAX = 10;
const TEST_LOGIN_RATE_WINDOW = 600;

function test_login_host(): string
{
    return strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
}

/**
 * 回傳 ['identity' => 'xxx', 'cfg' => [...]]；任何一項不成立回 null（呼叫端一律回 404）。
 * $why 只寫進稽核 log，不給使用者看。
 */
function test_login_gate(array $config, ?string &$why = null): ?array
{
    $cfg = $config['test_login'] ?? null;
    if (!is_array($cfg) || ($cfg['enabled'] ?? null) !== true) { $why = 'disabled'; return null; }
    $audit = (string) ($cfg['audit_file'] ?? '');
    if ($audit === '') { $why = 'no-audit-file'; return null; }

    $host = test_login_host();
    if ($host === '' || in_array($host, TEST_LOGIN_PROD_HOSTS, true)) { $why = 'prod-host'; return null; }
    $hosts = array_map('strtolower', array_values(array_filter((array) ($cfg['hosts'] ?? []), 'is_string')));
    if (!in_array($host, $hosts, true)) { $why = 'host-not-allowed'; return null; }

    try {
        $dbName = (string) db()->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable $e) {
        $dbName = '';
    }
    if ($dbName !== 'books_dev') { $why = 'not-books_dev'; return null; }

    $accounts = test_login_accounts($cfg);
    if ($accounts === []) { $why = 'no-accounts'; return null; }

    // Cloudflare Access 驗章（簽章、iss、aud、到期）：沿用後台的團隊／aud／公鑰設定，但不套後台的 email 網域規則
    // （大蘇不是 @ccnda.org），改由 test_login.identities 白名單決定誰能用。
    $whyCf = null;
    $claims = cf_access_claims((array) ($config['admin'] ?? []), $whyCf);
    if ($claims === null) { $why = 'cf:' . (string) $whyCf; return null; }

    $email = strtolower(trim((string) ($claims['email'] ?? '')));
    $cn = trim((string) ($claims['common_name'] ?? ''));
    $identity = strtolower($email !== '' ? $email : ($cn !== '' ? 'service:' . $cn : ''));   // 限流 key、稽核 log 跟白名單比對都用同一個小寫值
    $allow = array_map('strtolower', array_values(array_filter((array) ($cfg['identities'] ?? []), 'is_string')));
    if ($identity === '' || !in_array($identity, $allow, true)) { $why = 'identity-not-allowed:' . $identity; return null; }

    return ['identity' => $identity, 'cfg' => $cfg, 'accounts' => $accounts];
}

/** @return array<string, array{sso_id:int, name:string}> 鍵是按鈕代號（A、B…） */
function test_login_accounts(array $cfg): array
{
    $out = [];
    foreach ((array) ($cfg['accounts'] ?? []) as $key => $a) {
        if (!is_string($key) || !preg_match('/^[A-Z]$/', $key) || !is_array($a)) continue;
        $sid = $a['sso_id'] ?? null;
        $name = trim((string) ($a['name'] ?? ''));
        if (!is_int($sid) || $sid < TEST_LOGIN_SSO_MIN || $sid > TEST_LOGIN_SSO_MAX || $name === '') continue;
        $out[$key] = ['sso_id' => $sid, 'name' => mb_substr($name, 0, 100, 'UTF-8')];
    }
    return $out;
}

/** 每個身分 10 分鐘最多 10 次（成功失敗都算）；超過回 false */
function test_login_rate_ok(string $identity, int $now, ?string $dir = null): bool
{
    $dir = $dir ?? sys_get_temp_dir();
    $f = $dir . '/books_test_login_rate_' . hash('sha256', $identity) . '.json';
    $fh = @fopen($f, 'c+');
    if ($fh === false) return false;   // 記不了次數就不放行
    try {
        flock($fh, LOCK_EX);
        $hits = json_decode((string) stream_get_contents($fh), true);
        $hits = array_values(array_filter(is_array($hits) ? $hits : [], fn ($t) => is_int($t) && $t > $now - TEST_LOGIN_RATE_WINDOW));
        if (count($hits) >= TEST_LOGIN_RATE_MAX) return false;
        $hits[] = $now;
        ftruncate($fh, 0); rewind($fh);
        fwrite($fh, json_encode($hits));
        fflush($fh);   // 放鎖前寫進檔案，下一個拿到鎖的請求才不會讀到空檔而重置計數
        return true;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function test_login_audit(string $file, array $row): void
{
    if ($file === '') return;
    $row = ['at' => date('c')] + $row + ['ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 'host' => test_login_host()];
    @file_put_contents($file, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

/** 同源檢查：有 Origin 就要等於本站；沒有 Origin 就看 Referer 的 origin（兩個都沒有不放行） */
function test_login_same_origin(): bool
{
    $self = 'https://' . test_login_host();
    $o = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($o !== '') return hash_equals($self, strtolower($o));
    $r = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($r === '') return false;
    $p = parse_url($r);
    return is_array($p) && strtolower(($p['scheme'] ?? '') . '://' . ($p['host'] ?? '')) === $self && !isset($p['port']);
}

/** 登入指定測試會員：在 books_dev 建／更新那一列，換 session id、換 CSRF；回傳 member_id */
function test_login_as(array $acct): int
{
    $pdo = db();
    $st = $pdo->prepare(
        'INSERT INTO members (sso_id, name, avatar_url, created_at, last_login_at)
         VALUES (:sid, :n, NULL, NOW(), NOW())
         ON DUPLICATE KEY UPDATE name = VALUES(name), last_login_at = NOW()');
    $st->execute([':sid' => $acct['sso_id'], ':n' => $acct['name']]);
    $st = $pdo->prepare('SELECT member_id FROM members WHERE sso_id = :sid');
    $st->execute([':sid' => $acct['sso_id']]);
    $id = (int) $st->fetchColumn();
    member_session();
    unset($_SESSION['sso_confirm'], $_SESSION['sso_pending_until']);
    session_regenerate_id(true);
    $_SESSION['member_id'] = $id;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $id;
}
