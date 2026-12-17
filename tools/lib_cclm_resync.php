<?php
declare(strict_types=1);
/**
 * 橄欖華宣換平台（WooCommerce）→ 書目網對帳：規則（純函式，不碰資料庫）
 * Asana 1221123310163357。熊叔叔 2026-12-04 TG「三題都照建議」：
 *   ① 舊有、新站沒有的：書留著，橄欖華宣的購買鈕標「已下架」（比照天道北美）
 *   ② 新站才有的：開發庫預演看重複後再匯入（走 tools/import.php，不在這支）
 *   ③ 新舊對得上的：換成新網址
 * 舊網址 /product/<數字> 現在全部 307 到商店首頁，所以對不上的購買鈕點了到不了那本書。
 *
 * 輸入
 *   $news     新爬蟲 crawler/data/cclm_wc_books.jsonl 的每一筆（source_url、item_no、isbn）
 *   $editions 資料庫裡 source='cclm' 的 edition：
 *             [edition_id => ['book_id'=>int, 'url'=>source_url, 'isbn13'=>?string, 'store'=>?string（貨號）,
 *                             'formats'=>[format_id => ['availability'=>?string]],
 *                             'links'=>[link_id => ['url'=>string]]]]   // 只放 link_type='buy'
 *   $books    [book_id => books.buy_links 原字串]（平面後備欄；裡面也有舊網址）
 *   $expect   ['moved'=>?int, 'gone'=>?int] 人看過試算後帶進來的數字；不符就停
 * 輸出（plan）
 *   ops：edition_url／link_url／book_links／availability；review：要人看的；counts；halt：停的原因或 null
 *
 * 「已下架」只寫 formats_prices.availability='Discontinued'：app/lib/book_detail.php 看到一個版本的格式全是
 *   Discontinued 就不給購買鈕（跟天道北美同一條規則）。連結不刪。新站又找得到時（對得上）會清回 NULL。
 */

const CCLM_MIN_NEWS = 500;   // 新站清單少於這個數＝爬蟲沒抓完，停

/** ISBN-13（978／979、檢查碼正確）才回；ISBN-10 轉 13；其他回 null */
function cclm_isbn13(?string $raw): ?string
{
    $s = strtoupper((string) preg_replace('/[^0-9Xx]/', '', (string) $raw));
    if (strlen($s) === 10) {
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $c = $s[$i];
            if ($c === 'X' && $i !== 9) return null;
            $sum += ($c === 'X' ? 10 : (int) $c) * (10 - $i);
        }
        if ($sum % 11 !== 0) return null;
        $s = '978' . substr($s, 0, 9);
        $t = 0;
        for ($i = 0; $i < 12; $i++) $t += (int) $s[$i] * ($i % 2 ? 3 : 1);
        return $s . ((10 - $t % 10) % 10);
    }
    if (strlen($s) !== 13 || !ctype_digit($s) || !in_array(substr($s, 0, 3), ['978', '979'], true)) return null;
    $t = 0;
    for ($i = 0; $i < 12; $i++) $t += (int) $s[$i] * ($i % 2 ? 3 : 1);
    return ((10 - $t % 10) % 10) === (int) $s[12] ? $s : null;
}

/** 把平面欄 buy_links 裡的舊網址換成新的；沒有任何一個換到就回 null（＝不用改） */
function cclm_swap_buy_links(?string $raw, array $map): ?string
{
    if ($raw === null || $raw === '') return null;
    $arr = json_decode($raw, true);
    if (!is_array($arr)) return null;
    $hit = false;
    foreach ($arr as $i => $l) {
        if (is_string($l) && isset($map[$l])) { $arr[$i] = $map[$l]; $hit = true; }
        elseif (is_array($l) && isset($l['url']) && is_string($l['url']) && isset($map[$l['url']])) { $arr[$i]['url'] = $map[$l['url']]; $hit = true; }
    }
    return $hit ? json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;   // 旗標跟 tools/import.php 寫入時一樣
}

function cclm_plan(array $news, array $editions, array $books, array $expect = []): array
{
    $plan = ['ops' => [], 'review' => [], 'counts' => [], 'halt' => null,
             'stat' => ['news' => count($news), 'editions' => count($editions), 'moved' => 0, 'already' => 0, 'gone' => 0,
                        'by_isbn' => 0, 'by_store' => 0, 'new_only' => 0]];
    if (count($news) < CCLM_MIN_NEWS) { $plan['halt'] = '新站清單只有 ' . count($news) . ' 筆（少於 ' . CCLM_MIN_NEWS . '），像是爬蟲沒抓完'; return $plan; }

    // 新站索引：網址、ISBN、貨號（同一個值出現兩次的記下來，之後對到它的一律人審）
    $byUrl = $byIsbn = $byStore = [];
    foreach ($news as $i => $r) {
        $u = trim((string) ($r['source_url'] ?? ''));
        if ($u === '') continue;
        $byUrl[$u] = $i;
        $isbn = cclm_isbn13($r['isbn'] ?? null);
        if ($isbn !== null) $byIsbn[$isbn][] = $i;
        $st = trim((string) ($r['item_no'] ?? ''));
        if ($st !== '') $byStore[$st][] = $i;
    }

    // 每個 edition 找新站的那一筆：已經是新網址 → ISBN → 貨號
    $pick = [];   // edition_id => [新站 index, 怎麼對上的]
    $taken = [];  // 新站 index => [edition_id…]
    foreach ($editions as $eid => $e) {
        $url = (string) ($e['url'] ?? '');
        if (isset($byUrl[$url])) { $pick[$eid] = [$byUrl[$url], 'url']; $taken[$byUrl[$url]][] = $eid; continue; }
        $cand = null; $how = null;
        if (!empty($e['isbn13']) && isset($byIsbn[$e['isbn13']])) { $cand = $byIsbn[$e['isbn13']]; $how = 'isbn'; }
        elseif (!empty($e['store']) && isset($byStore[$e['store']])) { $cand = $byStore[$e['store']]; $how = 'store'; }
        if ($cand === null) continue;
        if (count($cand) > 1) { $plan['review'][] = ['why' => "新站有 " . count($cand) . " 件同一個" . ($how === 'isbn' ? ' ISBN' : '貨號'), 'edition_id' => $eid, 'old_url' => $url, 'new_url' => $news[$cand[0]]['source_url']]; $pick[$eid] = null; continue; }
        $n = $news[$cand[0]];
        $nIsbn = cclm_isbn13($n['isbn'] ?? null);
        if ($how === 'store' && $nIsbn !== null && !empty($e['isbn13']) && $nIsbn !== $e['isbn13']) {
            $plan['review'][] = ['why' => "貨號相同但 ISBN 不同（庫 {$e['isbn13']}、新站 {$nIsbn}）", 'edition_id' => $eid, 'old_url' => $url, 'new_url' => $n['source_url']]; $pick[$eid] = null; continue;
        }
        $pick[$eid] = [$cand[0], $how]; $taken[$cand[0]][] = $eid;
    }
    // 兩個以上 edition 搶同一件新站商品 → 都不動，人審
    foreach ($taken as $i => $eids) {
        if (count($eids) < 2) continue;
        foreach ($eids as $eid) {
            $plan['review'][] = ['why' => '新站同一件商品對到 ' . count($eids) . ' 個 edition', 'edition_id' => $eid, 'old_url' => $editions[$eid]['url'] ?? '', 'new_url' => $news[$i]['source_url']];
            $pick[$eid] = null;
        }
    }

    $bookMap = [];   // book_id => [舊網址 => 新網址]
    foreach ($editions as $eid => $e) {
        if (array_key_exists($eid, $pick) && $pick[$eid] === null) continue;   // 人審的不動（不換網址、也不標下架）
        $url = (string) ($e['url'] ?? '');
        if (!isset($pick[$eid])) {   // 新站找不到 → 已下架
            $plan['stat']['gone']++;
            foreach ($e['formats'] ?? [] as $fid => $f) {
                if (($f['availability'] ?? null) !== 'Discontinued') $plan['ops'][] = ['type' => 'availability', 'format_id' => (int) $fid, 'edition_id' => (int) $eid, 'old' => $f['availability'] ?? null, 'new' => 'Discontinued'];
            }
            continue;
        }
        [$i, $how] = $pick[$eid];
        $new = trim((string) $news[$i]['source_url']);
        if ($how === 'url') $plan['stat']['already']++;
        else { $plan['stat']['moved']++; $plan['stat'][$how === 'isbn' ? 'by_isbn' : 'by_store']++; }
        if ($new !== $url) {
            $plan['ops'][] = ['type' => 'edition_url', 'edition_id' => (int) $eid, 'old' => $url, 'new' => $new];
            foreach ($e['links'] ?? [] as $lid => $l) {
                if (($l['url'] ?? null) === $url) $plan['ops'][] = ['type' => 'link_url', 'link_id' => (int) $lid, 'edition_id' => (int) $eid, 'old' => $url, 'new' => $new];
            }
            $bookMap[(int) $e['book_id']][$url] = $new;
        }
        foreach ($e['formats'] ?? [] as $fid => $f) {   // 之前標過下架、現在又找得到 → 清掉（Discontinued 是我們寫的）
            if (($f['availability'] ?? null) === 'Discontinued') $plan['ops'][] = ['type' => 'availability', 'format_id' => (int) $fid, 'edition_id' => (int) $eid, 'old' => 'Discontinued', 'new' => null];
        }
    }
    foreach ($bookMap as $bid => $map) {
        $old = $books[$bid] ?? null;
        $new = cclm_swap_buy_links($old, $map);
        if ($new !== null && $new !== $old) $plan['ops'][] = ['type' => 'book_links', 'book_id' => $bid, 'old' => $old, 'new' => $new];
    }
    $plan['stat']['new_only'] = count($news) - count(array_filter($taken, static fn ($e) => count($e) === 1));
    foreach ($plan['ops'] as $o) $plan['counts'][$o['type']] = ($plan['counts'][$o['type']] ?? 0) + 1;

    // 異常閘：這次下架的量本來就很大（新站不賣別家的書了），沒辦法用固定門檻 → 改成「人看過試算的數字，帶進來要一模一樣」
    foreach (['moved', 'gone'] as $k) {
        if (!isset($expect[$k])) { $plan['halt'] = "沒有帶 --expect-{$k}（先看下面的試算數字，確認後再帶）"; break; }
        if ((int) $expect[$k] !== $plan['stat'][$k]) { $plan['halt'] = "$k 算出來 {$plan['stat'][$k]}，跟帶進來的 {$expect[$k]} 不一樣"; break; }
    }
    return $plan;
}

/**
 * SQL 字串字面值：一律寫成 CONVERT(X十六進位 USING utf8mb4)，不用 PDO::quote。
 * 原因：PDO::quote 會把 JSON 裡的 " 跳脫成 \"，正式庫的 ccnda-db-run 不收含反斜線的字串（12/14 換網址 SQL 30,880 個被擋，
 * 當天手動換成等值的 " 才跑；小布 12/14 建議改產生器）。十六進位不需要任何跳脫，值一個位元組都不變。
 */
function cclm_sql_str(?string $v): string
{
    require_once __DIR__ . '/lib_sql.php';   // 12/18 搬到共用 lib（Asana 1221501602963336），這裡留轉呼叫
    return sql_str($v);
}
