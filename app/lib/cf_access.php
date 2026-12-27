<?php
declare(strict_types=1);

/**
 * Cloudflare Access 登入驗證（後台 /admin/ 用；Asana 1219387164843657）。
 *
 * 流程：使用者在 Cloudflare 那邊用協會 Google 帳號登入 → Cloudflare 轉送請求時帶上
 *   Cf-Access-Jwt-Assertion（RS256 簽章的 JWT）→ 這裡驗簽章、iss、aud、到期時間、email 網域。
 *
 * ★ 為什麼 PHP 還要再驗一次：主機 IP 是公開的，有人可以繞過 Cloudflare 直接連主機，
 *   自己塞一個 Cf-Access-Jwt-Assertion 標頭。只看「有沒有這個標頭」等於沒擋，一定要驗簽章。
 * ★ 任何一項不對都回 null（不放行）；沒設定也不放行。
 *
 * 公鑰：https://<team>/cdn-cgi/access/certs 的 public_certs（PEM），快取 1 小時；
 *   遇到沒看過的 kid（Cloudflare 換金鑰）才重抓，最快 60 秒一次。
 */

/**
 * 只驗 Cloudflare Access JWT：簽章、iss（信任清單）、aud、到期。都過回 claims，任何一項不對回 null（$why 寫原因）。
 * 不做 email 網域／白名單判斷——那是呼叫端（後台 cf_access_user、測試站專用登入 test_login.php）各自的規則。
 * @param array{access_team?: string, access_aud?: list<string>, certs_file?: string, extra_trust?: list<array>} $cfg
 */
function cf_access_claims(array $cfg, ?string &$why = null): ?array
{
    // 信任的發行者：主要那組（access_team／access_aud／certs_file），加上 extra_trust 裡的。
    // ★ extra_trust 只給開發站放「自簽測試金鑰」用，讓自動測試不用切換設定
    //   （2026-10-11 測試時切換設定，剛好擋到熊哥正在用測試站）。正式站設定不要有 extra_trust。
    $trust = [];
    foreach (array_merge([$cfg], (array) ($cfg['extra_trust'] ?? [])) as $t) {
        $tt = (string) ($t['access_team'] ?? '');
        $ta = array_values(array_filter((array) ($t['access_aud'] ?? []), 'is_string'));
        if ($tt !== '' && $ta !== []) {
            $trust["https://{$tt}"] = ['team' => $tt, 'auds' => $ta, 'certs_file' => $t['certs_file'] ?? null];
        }
    }
    if (!isset($trust['https://' . ($cfg['access_team'] ?? '')])) {
        $why = 'Cloudflare Access 尚未設定（config admin.access_team／access_aud）';
        return null;
    }

    $jwt = (string) ($_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION'] ?? '');
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        $why = '沒有 Cloudflare 登入憑證';
        return null;
    }
    [$h64, $p64, $s64] = $parts;
    $header = json_decode((string) cf_b64url($h64), true);
    $claims = json_decode((string) cf_b64url($p64), true);
    $sig = cf_b64url($s64);
    if (!is_array($header) || !is_array($claims) || $sig === null
        || ($header['alg'] ?? '') !== 'RS256' || !is_string($header['kid'] ?? null)) {
        $why = '登入憑證格式不對';
        return null;
    }

    // 先依 iss 挑出要用哪一組驗（還沒驗簽章，所以 iss 只拿來選，不代表可信）；不在信任清單直接拒絕
    $t = $trust[(string) ($claims['iss'] ?? '')] ?? null;
    if ($t === null) {
        $why = '登入憑證不是這個團隊發的';
        return null;
    }
    $pem = cf_access_cert($t['team'], $header['kid'], $t['certs_file']);
    if ($pem === null || openssl_verify("{$h64}.{$p64}", $sig, $pem, OPENSSL_ALGO_SHA256) !== 1) {
        $why = '登入憑證簽章不對';
        return null;
    }

    $now = time();
    $tokenAud = (array) ($claims['aud'] ?? []);
    if (array_intersect($t['auds'], $tokenAud) === []) {
        $why = '登入憑證不是給這個應用程式的';
        error_log('[admin] Cloudflare Access aud 不符，收到：' . implode(',', array_map('strval', $tokenAud)));
        return null;
    }
    if (!is_int($claims['exp'] ?? null) || $claims['exp'] < $now - 30
        || (is_int($claims['nbf'] ?? null) && $claims['nbf'] > $now + 60)) {
        $why = '登入已過期，請重新整理頁面';
        return null;
    }
    return $claims;
}

/**
 * @param array{access_team?: string, access_aud?: list<string>, email_domain?: string, emails?: list<string>, certs_file?: string} $cfg
 * @return array{email: string, claims: array}|null
 */
function cf_access_user(array $cfg, ?string &$why = null): ?array
{
    $claims = cf_access_claims($cfg, $why);
    if ($claims === null) {
        return null;
    }
    $domain = strtolower((string) ($cfg['email_domain'] ?? ''));
    if ($domain === '') {
        $why = '後台登入尚未設定（config admin.email_domain）';
        return null;
    }

    // 測試站讓「指定的 Cloudflare 服務權杖」進後台（小布複測用；2026-10-22，Asana 1219668289655146）。
    // ★ 只有 config admin.service_tokens（Client ID => 顯示名稱）有設才生效；正式站設定不要有這一項。
    //   服務權杖的 JWT 沒有 email，身分在 common_name（＝權杖的 Client ID，不是密鑰）；
    //   走到這裡時簽章、iss、aud、到期都已驗過，所以 common_name 是 Cloudflare 簽發的、不能偽造。
    $svc = (array) ($cfg['service_tokens'] ?? []);
    $cn = (string) ($claims['common_name'] ?? '');
    if ($svc !== [] && $cn !== '' && trim((string) ($claims['email'] ?? '')) === '' && isset($svc[$cn])) {
        return ['email' => 'service:' . $svc[$cn], 'claims' => $claims];
    }

    $email = strtolower(trim((string) ($claims['email'] ?? '')));
    if (!str_ends_with($email, '@' . $domain)) {
        $why = '只有 @' . $domain . ' 的帳號可以使用後台';
        return null;
    }
    $allow = array_map('strtolower', (array) ($cfg['emails'] ?? []));
    if ($allow !== [] && !in_array($email, $allow, true)) {
        $why = '這個帳號沒有後台權限';
        return null;
    }
    return ['email' => $email, 'claims' => $claims];
}

function cf_b64url(string $s): ?string
{
    $d = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $d === false ? null : $d;
}

/** 依 kid 取 PEM 公鑰；certs_file 只給開發站測試用（正式站設定不要有這一項）。 */
function cf_access_cert(string $team, string $kid, ?string $certsFile): ?string
{
    $cache = sys_get_temp_dir() . '/cf_access_certs_' . md5($team) . '.json';
    $load = static function (string $json): array {
        $out = [];
        foreach ((array) (json_decode($json, true)['public_certs'] ?? []) as $c) {
            if (is_string($c['kid'] ?? null) && is_string($c['cert'] ?? null)) {
                $out[$c['kid']] = $c['cert'];
            }
        }
        return $out;
    };

    if ($certsFile !== null) {
        return $load((string) @file_get_contents($certsFile))[$kid] ?? null;
    }

    $age = is_file($cache) ? time() - (int) filemtime($cache) : PHP_INT_MAX;
    $certs = $age < 3600 ? $load((string) @file_get_contents($cache)) : [];
    if (isset($certs[$kid])) {
        return $certs[$kid];
    }
    if ($age < 60) {
        return null; // 剛抓過還是沒有這個 kid，不要每個請求都去打 Cloudflare
    }

    $json = cf_http_get("https://{$team}/cdn-cgi/access/certs");
    if ($json === null || $load($json) === []) {
        @touch($cache); // 抓不到也記時間，60 秒內不重試
        return null;
    }
    @file_put_contents($cache, $json, LOCK_EX);
    return $load($json)[$kid] ?? null;
}

function cf_http_get(string $url): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return (is_string($body) && $code === 200) ? $body : null;
    }
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 5]]));
    return is_string($body) ? $body : null;
}
