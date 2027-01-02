<?php
declare(strict_types=1);

/**
 * 書目網會員（M2-1；Asana 1218124736678630）—— 2026-11-27 小芯
 * 熊叔叔 11/27 TG：登入「甲 台灣聖經網 SSO」；資料「甲 照建議」＝只存 SSO 編號、暱稱、頭像，不存 Email、密碼，
 * 公開只顯示暱稱和頭像，刪帳號時書庫和短評一起刪（書庫、短評表之後用外鍵 ON DELETE CASCADE 接 members）。
 *
 * session：名稱 MEMBER_SESSION_NAME（books_member_r2，12/27 前是 books_member）、path=/、HttpOnly、HTTPS 時 Secure、SameSite=Lax（台灣聖經網導回來是跨站的頂層 GET，Strict 會帶不到 cookie）。
 * 登入 CSRF：台灣聖經網回來的 state 是它自己的，本站比對不到 → 只有本站 login.php 剛開始的登入（10 分鐘內）才收 token；
 *   但「登入進行中」是 GET 設的，攻擊者可以先開本站 login.php 再把同一個視窗導到帶他自己 token 的回呼（小布 12/15 審查）。
 *   所以回呼驗完 token 不直接登入，只在 session 記「待確認」（暱稱、頭像、本站隨機碼，5 分鐘）→ 導到 /login_confirm.php
 *   顯示「要用〈暱稱＋頭像〉登入嗎？」，本人按 POST 按鈕（帶隨機碼）才登入。攻擊者讀不到受害者 session 裡的隨機碼，
 *   也不能用框架騙按（全站 frame-ancestors 'none'）。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/twsso.php';

// 2026-12-27 換 SSO 簽章金鑰時改名（舊名 books_member）：舊 cookie 一律對不到 session，等於全部登出，
//   包含可能用外流舊私鑰偽造登入的 session（小布、熊叔叔 12/26 按「清」；Asana 1221842944883776）
const MEMBER_SESSION_NAME = 'books_member_r2';
// 只改名擋不住「知道自己舊 sid 的人」：session 檔名只看 id（sess_<id>），改用新 cookie 名帶同一個舊 sid 還是讀得到舊檔（小秘 12/26 每晚自動審查【高】）。
//   所以 session 裡另記世代：沒有或不等於 MEMBER_SESSION_EPOCH 的一律清空、換新 id（舊檔刪掉）。之後再換金鑰時把數字加 1 即可。
const MEMBER_SESSION_EPOCH = 2;
const MEMBER_LOGIN_TTL = 600;   // 按「登入」後 10 分鐘內要回來
const MEMBER_CONFIRM_TTL = 300; // 回來後 5 分鐘內要按「確認登入」

function member_https(): bool
{
    return ($_SERVER['HTTPS'] ?? '') === 'on' || str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https');
}

function member_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name(MEMBER_SESSION_NAME);
    session_set_cookie_params(['path' => '/', 'secure' => member_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    if (($_SESSION['_epoch'] ?? null) !== MEMBER_SESSION_EPOCH) {   // 舊世代（12/27 換金鑰前）的 session：整包作廢
        $_SESSION = [];
        if (!headers_sent()) session_regenerate_id(true);
        $_SESSION['_epoch'] = MEMBER_SESSION_EPOCH;
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

/** 本站網址（scheme＋host）；host 一定要在 TWSSO_CLIENTS 裡，不然回 null（不信任隨便的 Host 標頭） */
function member_origin(): ?string
{
    $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    return twsso_client_id($host) !== null ? 'https://' . $host : null;
}

/** 登入後要回去的本站路徑：只收 / 開頭、不是 // 開頭的相對路徑，其他一律回首頁 */
function member_safe_return(?string $r): string
{
    $r = (string) $r;
    return (preg_match('#^/(?![/\\\\])[^\s]*$#', $r) && strlen($r) <= 300) ? $r : '/';
}

function member_current(): ?array
{
    member_session();
    $id = (int) ($_SESSION['member_id'] ?? 0);
    if ($id <= 0) return null;
    $st = db()->prepare('SELECT member_id, name, avatar_url, created_at, last_login_at FROM members WHERE member_id = :id');
    $st->execute([':id' => $id]);
    $m = $st->fetch();
    if (!$m) {   // 帳號已刪
        unset($_SESSION['member_id']);
        return null;
    }
    return $m;
}

/** token 防重放：同一張只收一次（雜湊記到 exp，順手清過期的） */
function member_sso_seen(string $hash, int $exp): bool
{
    $pdo = db();
    $pdo->prepare('DELETE FROM sso_seen WHERE exp < :now')->execute([':now' => time()]);
    $st = $pdo->prepare('INSERT IGNORE INTO sso_seen (token_hash, exp) VALUES (:h, :e)');
    $st->execute([':h' => $hash, ':e' => $exp]);
    return $st->rowCount() === 1;
}

/** 頭像只收 https 網址，太長或怪的不存 */
function member_clean_avatar($u): ?string
{
    $u = is_string($u) ? trim($u) : '';
    return ($u !== '' && strlen($u) <= 500 && preg_match('#^https://[^\s"<>]+$#i', $u)) ? $u : null;
}

/**
 * 回呼：驗 token，成功只記「待確認」（不登入、不寫會員表），回傳要顯示的暱稱、頭像；
 * 失敗回 null，$why 寫原因（只進 log）。$pubkey 只給測試用（正式一律用寫死的公鑰）。
 */
function member_handle_callback(string $token, int $clientId, int $now, ?string &$why = null, string $pubkey = TWSSO_PUBLIC_KEY): ?array
{
    $pending = (int) ($_SESSION['sso_pending_until'] ?? 0);
    unset($_SESSION['sso_pending_until']);
    if ($pending < $now) { $why = 'not-pending'; return null; }
    $r = twsso_verify($token, $clientId, $now, 'member_sso_seen', $pubkey);
    if (!$r['ok']) { $why = $r['why']; return null; }
    $c = $r['claims'];
    $name = mb_substr(trim((string) ($c['Name'] ?? '')), 0, 100, 'UTF-8');
    if ($name === '') $name = '會員';
    $_SESSION['sso_confirm'] = [
        'sso_id' => (int) $c['ID'], 'name' => $name, 'avatar' => member_clean_avatar($c['Avatar'] ?? null),
        'exp' => $now + MEMBER_CONFIRM_TTL, 'nonce' => bin2hex(random_bytes(32)),
    ];
    return ['name' => $name, 'avatar' => $_SESSION['sso_confirm']['avatar']];
}

/** 本人在 /login_confirm.php 按「確認登入」（POST 帶隨機碼）才真的登入；回傳 member_id，不對回 null */
function member_confirm_login(string $nonce, int $now): ?int
{
    $p = $_SESSION['sso_confirm'] ?? null;
    unset($_SESSION['sso_confirm']);   // 只能用一次；碼不對也作廢，不讓同一份待確認被反覆猜
    if (!is_array($p) || $nonce === '' || !hash_equals((string) ($p['nonce'] ?? ''), $nonce)) return null;
    if ((int) ($p['exp'] ?? 0) < $now) return null;
    $c = ['ID' => (int) $p['sso_id']];
    $name = (string) $p['name'];
    $st = db()->prepare(
        'INSERT INTO members (sso_id, name, avatar_url, created_at, last_login_at)
         VALUES (:sid, :n, :a, NOW(), NOW())
         ON DUPLICATE KEY UPDATE name = VALUES(name), avatar_url = VALUES(avatar_url), last_login_at = NOW()');
    $st->execute([':sid' => (int) $c['ID'], ':n' => $name, ':a' => $p['avatar']]);
    $st = db()->prepare('SELECT member_id FROM members WHERE sso_id = :sid');
    $st->execute([':sid' => (int) $c['ID']]);
    $id = (int) $st->fetchColumn();
    session_regenerate_id(true);
    $_SESSION['member_id'] = $id;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $id;
}

function member_check_csrf(): bool
{
    member_session();
    $t = (string) ($_POST['csrf'] ?? '');
    return $t !== '' && hash_equals((string) ($_SESSION['csrf'] ?? ''), $t);
}

function member_logout(): void
{
    member_session();
    $_SESSION = [];
    session_regenerate_id(true);
}

/** 刪帳號：刪 members 那一列（書庫、短評之後用外鍵一起刪），再登出 */
function member_delete(int $id): bool
{
    $st = db()->prepare('DELETE FROM members WHERE member_id = :id');
    $st->execute([':id' => $id]);
    member_logout();
    return $st->rowCount() === 1;
}

function member_e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** 無頭像或頭像載入失敗時顯示的首字佔位（空名回傳「會」） */
function member_avatar_initial(?string $name): string
{
    $t = trim((string) $name);
    if ($t === '') return '會';
    $ch = mb_substr($t, 0, 1, 'UTF-8');
    return $ch !== '' ? $ch : '會';
}
