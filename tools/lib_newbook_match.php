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
 * 站上 book_id 的現況，不跟隨轉向（第 1 件）。順序跟 public/book.php 一樣（小布 12/16 審查建議 1）：
 *   上架 → 200；沒上架（含不在 books）但 book_redirects 有 → 301 到新號，新號再照同樣規則判；
 *   都沒有 → 404（在 books 但下架＝「已下架」，不在 books＝「已刪除」）。
 * @param array<int,int> $published  book_id → is_published（books 表全部）
 * @param array<int,int> $redirects  old_book_id → new_book_id（book_redirects）
 * @return array{state:string, current:int, landed:string}
 *   state：上架／已下架／已合併／已刪除。已合併時 current 是一路追到的落點，
 *   landed 是落點的狀態（上架／已下架）；合併到一本也已下架的書，對照表寫「已合併→#N(已下架)」。
 *   追到的落點不在 books（站上 301 後 404 且書目也沒了）→ 已刪除。
 */
function nbm_resolve_book(int $id, array $published, array $redirects): array
{
    $cur = $id;
    $seen = [$id => true];
    while (($published[$cur] ?? 0) !== 1 && isset($redirects[$cur]) && (int) $redirects[$cur] !== $cur) {
        $cur = (int) $redirects[$cur];
        if (isset($seen[$cur])) {           // 轉址繞圈：當刪除看，別無限迴圈
            return ['state' => '已刪除', 'current' => $id, 'landed' => '已刪除'];
        }
        $seen[$cur] = true;
    }
    $landed = !isset($published[$cur]) ? '已刪除' : ($published[$cur] === 1 ? '上架' : '已下架');
    if ($cur === $id) {
        return ['state' => $landed, 'current' => $id, 'landed' => $landed];
    }
    if ($landed === '已刪除') {
        return ['state' => '已刪除', 'current' => $id, 'landed' => '已刪除'];
    }
    return ['state' => '已合併', 'current' => $cur, 'landed' => $landed];
}

/** 對照表「站上狀態」那格的字。 */
function nbm_state_text(array $st): string
{
    if ($st['state'] !== '已合併') {
        return $st['state'];
    }
    return "已合併→#{$st['current']}" . ($st['landed'] !== '上架' ? "({$st['landed']})" : '');
}

/**
 * import.php 實際拿來 ISBN 合併的那一個 13 碼（小布 12/16 審查必改 2）。
 * **逐字照 tools/import.php 的 norm_isbn()＋isbn_pair()＋pick_isbn()**：
 *   - 只看 isbn、isbn_meta 兩欄，**不看 barcode**
 *   - 正規化只留數字與 X；97[89] 開頭 13 碼原樣（import 不驗檢查碼）；9 碼＋[數字或X] 轉 13
 *   - 兩欄都有且轉 13 後不同 → 用 isbn_meta（校園 45997 那類，isbn 抓到相關商品的號）
 * 這裡寬一點或嚴一點，ok／hold 的判斷就會跟 import 對不上；改 import.php 時這裡要一起改。
 */
function nbm_import_isbn13(array $raw): ?string
{
    $one = function ($v): ?string {
        if ($v === null || $v === '' || $v === false) {
            return null;
        }
        $s = strtoupper((string) preg_replace('/[^0-9Xx]/', '', (string) $v));
        if (preg_match('/^97[89]\d{10}$/', $s)) {
            return $s;
        }
        if (preg_match('/^\d{9}[\dX]$/', $s)) {
            return nbm_isbn10_to_13($s);
        }
        return null;
    };
    $a = $one($raw['isbn'] ?? null);
    $m = $one($raw['isbn_meta'] ?? null);
    if ($a !== null && $m !== null && $a !== $m) {
        return $m;
    }
    return $a ?? $m;
}

/**
 * 一筆來源要放 ok 還是 hold（號碼這一段；書名比對在主程式）。
 * @param array<string,int>        $byIsbn  import.php 同定義的 ISBN 索引（isbn13 → book_id）
 * @param array<string,array<int>> $byKey   站上所有號碼鍵 → [book_id…]
 * @return array{class:string, ids:array<int>}
 *   import：import 會用 ISBN 合併 → ok
 *   ext   ：號碼在站上比得上、但 import 比不到（ISBN10、STORE、barcode、isbn/isbn_meta 不一致…）→ hold 給人看
 *   none  ：號碼都比不上 → 交給書名比對
 */
function nbm_classify(array $raw, array $byIsbn, array $byKey): array
{
    $k = nbm_import_isbn13($raw);
    if ($k !== null && isset($byIsbn[$k])) {
        return ['class' => 'import', 'ids' => [(int) $byIsbn[$k]]];
    }
    $ids = [];
    foreach (nbm_record_keys($raw) as $key) {
        foreach ($byKey[$key] ?? [] as $id) {
            $ids[(int) $id] = true;
        }
    }
    return $ids ? ['class' => 'ext', 'ids' => array_keys($ids)] : ['class' => 'none', 'ids' => []];
}

/** 對照表表頭（必改 1：多一欄要用 array_merge，陣列 + 是聯集會把那欄丟掉）。 */
function nbm_table_header(bool $live): array
{
    return array_merge(
        ['來源貨號', '來源書名', '來源作者', '來源ISBN',
         '站上book_id', '站上書名', '站上作者', '站上ISBN', '站上狀態', '比對方式',
         '來源出版社(參考,不當判準)', '站上出版社(參考)'],
        $live ? ['站上實測(不跟隨轉向)'] : []
    );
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
