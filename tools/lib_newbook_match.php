<?php
declare(strict_types=1);
/**
 * check_new_books.php 的比對規則（2026-12-16，bappress ⑦，Asana 1220589757038674）。
 * 抽成函式庫是為了能單獨測（tools/test_newbook_match.php），規則本身只讀、不寫資料。
 *
 * 小霏 11/17 複核 98 列後要改的四件：
 *  1. 存在性不跟隨轉向：站上 book_id 被合併掉時，網址會 301 到保留的那本；
 *     跟著轉向只會看到「200 有這本」，看不出它其實已經是別本。
 *     → 不跟隨，自己看：book_redirects 有 → 「已合併→#新號」並改用新號比；
 *       books 有但沒上架 → 「已下架」（站上 /book/ 會 404，但書目還在，不是刪除）；
 *       兩邊都沒有 → 「已刪除」。
 *  2. 比站上所有 edition identifiers（ISBN13、ISBN10、STORE 欄裡放的 ISBN／條碼），
 *     不只 books.isbn13 和 identifiers 的 ISBN13。
 *  3. ISBN10 ↔ 13 互轉（驗檢查碼）：一邊 10 碼、一邊 13 碼也要比得上。
 *     979 開頭的 13 碼沒有 10 碼；檢查碼不對的不轉（多半是商品條碼，原樣比）。
 *  4. 出版社不當判準：浸宣（bappress）多半是經銷商，來源的出版社欄跟站上同一本書寫的常常不同，
 *     拿它當條件會把同一本判成不同書。比對鍵一律不看出版社，只印出來給人看。
 *     ※ import.php 的「書名＋出版社」自動合併（第三層）是共用邏輯，這裡**不動**。
 */

/** 只留數字與 X（大寫）。 */
function nbm_digits(?string $s): string
{
    return strtoupper((string) preg_replace('/[^0-9Xx]/', '', (string) $s));
}

function nbm_isbn10_valid(string $s): bool
{
    if (!preg_match('/^\d{9}[\dX]$/', $s)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $v = $s[$i] === 'X' ? 10 : (int) $s[$i];
        $sum += $v * (10 - $i);
    }
    return $sum % 11 === 0;
}

function nbm_isbn13_valid(string $s): bool
{
    if (!preg_match('/^\d{13}$/', $s)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 13; $i++) {
        $sum += (int) $s[$i] * ($i % 2 ? 3 : 1);
    }
    return $sum % 10 === 0;
}

function nbm_isbn10_to_13(string $isbn10): string
{
    $core = '978' . substr($isbn10, 0, 9);
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int) $core[$i] * ($i % 2 ? 3 : 1);
    }
    return $core . ((10 - $sum % 10) % 10);
}

/** 978 開頭的 ISBN13 → ISBN10；979 開頭沒有 10 碼，回 null。 */
function nbm_isbn13_to_10(string $isbn13): ?string
{
    if (!str_starts_with($isbn13, '978') || strlen($isbn13) !== 13) {
        return null;
    }
    $core = substr($isbn13, 3, 9);
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += (int) $core[$i] * (10 - $i);
    }
    $c = (11 - $sum % 11) % 11;
    return $core . ($c === 10 ? 'X' : (string) $c);
}

/**
 * 一個號碼 → 比對鍵（陣列，可能空）。
 *  - 合法 ISBN10 → 轉成 13 碼當鍵（所以 10 碼、13 碼兩邊都比得上）
 *  - 合法 ISBN13（978／979）→ 本身
 *  - 其他 13 碼且檢查碼對（EAN 商品條碼，例 4710623320701）→ 「EAN:」＋原值，不跟 ISBN 混
 *  - 太短、檢查碼不對 → 不當鍵（寧可漏比，不要拿錯號亂配）
 */
function nbm_id_keys(?string $raw): array
{
    $d = nbm_digits($raw);
    if (strlen($d) === 10 && nbm_isbn10_valid($d)) {
        return [nbm_isbn10_to_13($d)];
    }
    if (strlen($d) === 13 && nbm_isbn13_valid($d)) {
        return (str_starts_with($d, '978') || str_starts_with($d, '979')) ? [$d] : ['EAN:' . $d];
    }
    return [];
}

/**
 * 來源一筆 → 比對鍵（聯集）。看 isbn、isbn_meta、barcode 三欄；
 * ★ 刻意**不看 publisher**（第 4 件）。
 */
function nbm_record_keys(array $raw): array
{
    $keys = [];
    foreach (['isbn', 'isbn_meta', 'barcode'] as $f) {
        foreach (nbm_id_keys(isset($raw[$f]) ? (string) $raw[$f] : null) as $k) {
            $keys[$k] = true;
        }
    }
    // ★ 純數字字串當陣列鍵會變 int(PHP 陷阱),轉回字串再給呼叫端,不然 str_starts_with() 會 TypeError
    return array_map('strval', array_keys($keys));
}

/**
 * 站上 book_id 的現況，不跟隨轉向（第 1 件）。
 * @param array<int,int> $published  book_id → is_published（books 表全部）
 * @param array<int,int> $redirects  old_book_id → new_book_id（book_redirects）
 * @return array{state:string, current:int}  state：上架／已下架／已合併／已刪除
 *   已合併時 current 是一路追到底的保留號；追到的那本不在 books 就算已刪除。
 */
function nbm_resolve_book(int $id, array $published, array $redirects): array
{
    if (isset($published[$id])) {
        return ['state' => $published[$id] === 1 ? '上架' : '已下架', 'current' => $id];
    }
    $seen = [$id => true];
    $cur = $id;
    while (isset($redirects[$cur])) {
        $cur = (int) $redirects[$cur];
        if (isset($seen[$cur])) {           // 轉址繞圈：當刪除看，別無限迴圈
            return ['state' => '已刪除', 'current' => $id];
        }
        $seen[$cur] = true;
        if (isset($published[$cur])) {
            return ['state' => '已合併', 'current' => $cur];
        }
    }
    return ['state' => '已刪除', 'current' => $id];
}

/** 「/book/123」或「https://站/book/123」→ 123；不是書頁回 0。 */
function nbm_location_book_id(?string $loc): int
{
    if ($loc && preg_match('#(?:^|/)book/(\d+)(?:[/?\#]|$)#', $loc, $m)) {
        return (int) $m[1];
    }
    return 0;
}

/**
 * 實打站上書頁（--live）時的判讀：HTTP 狀態碼＋Location，**不跟隨轉向**。
 * 200 → 上架；301／308 到另一本書 → 已合併；404 → 不在站上（已下架或已刪除，資料庫才分得出來）；
 * 其他（5xx、Cloudflare 擋）→ 無法判定。
 */
function nbm_live_state(int $code, ?string $location): array
{
    if ($code === 200) {
        return ['state' => '上架', 'current' => 0];
    }
    if (($code === 301 || $code === 308) && ($to = nbm_location_book_id($location)) > 0) {
        return ['state' => '已合併', 'current' => $to];
    }
    if ($code === 404) {
        return ['state' => '不在站上', 'current' => 0];
    }
    return ['state' => '無法判定', 'current' => 0];
}
