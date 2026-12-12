<?php
declare(strict_types=1);

/**
 * 通吃版對帳的純邏輯（不連資料庫、不連網路），給 tools/reconcile_source.php 與測試共用。
 * Asana 1221430047093478（母票 1218194268650259 對帳守門員）。
 *
 * 權威清單檔（crawler/source_list.py 產生，JSONL）：
 *   第一列 {"_meta": {"site": "elim", "complete": true, "generated_at": "2026-12-13T03:50:00+00:00", "count": 14852}}
 *   其餘每列 {"key": "26209", "alt": ["sku…"], "name": "書名", "cats": ["10000/10052"]}
 *
 * 比對鍵：
 *   - 資料庫的購書連結網址 → reconcile_url_key() 取出站方鍵（以琳 gid、天恩商品網址最後一段）
 *   - 資料庫的 STORE 識別碼（該站 editions.source）
 *   站方一列只要 key 或任一 alt 出現在上面兩者之一，就算「庫裡有」。
 */

const RECONCILE_SITES = [
    'elim' => [
        'label'     => '以琳',
        'source'    => 'elim',                       // editions.source
        'url_like'  => '%elimbookstore.com.tw%',
        'key_regex' => '/[?&]gid=(\d+)/',
        'lower'     => false,
        'item_url'  => 'https://www.elimbookstore.com.tw/shop.php?html=showgoods&gid=%s',
    ],
    'grace' => [
        'label'     => '天恩',
        'source'    => 'grace',
        'url_like'  => '%graceph.com%',
        'key_regex' => null,                         // 取網址路徑最後一段（解碼、小寫）
        'lower'     => true,
        'item_url'  => 'https://graceph.com/product/%s/',
    ],
];

function reconcile_site(string $site): array
{
    if (!isset(RECONCILE_SITES[$site])) {
        throw new InvalidArgumentException("不認得的站：{$site}（可用：" . implode('、', array_keys(RECONCILE_SITES)) . '）');
    }
    return RECONCILE_SITES[$site];
}

function reconcile_norm(string $site, string $v): string
{
    $v = trim($v);
    return reconcile_site($site)['lower'] ? mb_strtolower($v, 'UTF-8') : $v;
}

/** 購書連結網址 → 站方鍵；對不上回 null。 */
function reconcile_url_key(string $site, string $url): ?string
{
    $cfg = reconcile_site($site);
    if ($cfg['key_regex'] !== null) {
        return preg_match($cfg['key_regex'], $url, $m) ? reconcile_norm($site, $m[1]) : null;
    }
    $path = trim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
    if ($path === '') {
        return null;
    }
    $parts = explode('/', $path);
    return reconcile_norm($site, end($parts));
}

/**
 * 讀權威清單。回傳 [rows, meta, errors]；rows 是 key => ['alt'=>[], 'name'=>'', 'cats'=>[]]。
 * 清單本身有問題（沒有 _meta、站名不符、不完整、筆數對不上）都放進 errors，呼叫端要當警告印出來。
 */
function reconcile_read_list(string $site, string $file): array
{
    $rows = [];
    $meta = null;
    $errors = [];
    $fh = @fopen($file, 'r');
    if ($fh === false) {
        return [[], null, ["讀不到清單檔：$file"]];
    }
    while (($line = fgets($fh)) !== false) {
        $line = trim($line);
        if ($line === '') continue;
        $r = json_decode($line, true);
        if (!is_array($r)) { $errors[] = '有一列不是 JSON'; continue; }
        if (isset($r['_meta'])) { $meta = (array) $r['_meta']; continue; }
        if (!isset($r['key']) || trim((string) $r['key']) === '') { $errors[] = '有一列沒有 key'; continue; }
        $k = reconcile_norm($site, (string) $r['key']);
        $rows[$k] = [
            'alt'  => array_values(array_filter(array_map(fn($a) => reconcile_norm($site, (string) $a), (array) ($r['alt'] ?? [])), fn($a) => $a !== '')),
            'name' => (string) ($r['name'] ?? ''),
            'cats' => array_values(array_map('strval', (array) ($r['cats'] ?? []))),
        ];
    }
    fclose($fh);
    if ($meta === null) {
        $errors[] = '清單沒有 _meta 列（不是 source_list.py 產的？）';
    } else {
        if (($meta['site'] ?? '') !== $site) $errors[] = '清單站名是「' . ($meta['site'] ?? '') . "」不是 $site";
        if (($meta['complete'] ?? false) !== true) $errors[] = '清單標示不完整（走訪時有頁面抓失敗）';
        if (isset($meta['count']) && (int) $meta['count'] !== count($rows)) $errors[] = "清單宣稱 {$meta['count']} 筆、實際 " . count($rows) . ' 筆';
    }
    return [$rows, $meta, $errors];
}

/**
 * 比對。$dbUrlKeys：資料庫連結網址取出的鍵（set：key => true）；$dbStore：STORE 識別碼（set）。
 * 回傳 ['missing' => key => row, 'extra' => [key…], 'matched' => int]
 *   missing：站上有、庫裡沒有（疑似漏抓）
 *   extra  ：庫裡連結有、站上清單沒有（多半是站方下架，不用補）
 */
function reconcile_diff(array $rows, array $dbUrlKeys, array $dbStore): array
{
    $missing = [];
    $seen = [];
    foreach ($rows as $k => $row) {
        $hit = false;
        foreach (array_merge([(string) $k], $row['alt']) as $c) {
            $seen[$c] = true;
            if (isset($dbUrlKeys[$c]) || isset($dbStore[$c])) $hit = true;
        }
        if (!$hit) $missing[(string) $k] = $row;
    }
    $extra = array_values(array_map('strval', array_keys(array_diff_key($dbUrlKeys, $seen))));
    sort($extra);
    return ['missing' => $missing, 'extra' => $extra, 'matched' => count($rows) - count($missing)];
}

/**
 * daily_new.sh 用的一行摘要；超過門檻、清單太舊或有問題就加 [警告]。
 * $ageDays：清單產生到現在幾天（null＝不知道）。
 */
function reconcile_summary_line(string $site, int $total, int $missing, float $maxPct, ?float $ageDays, float $maxAgeDays, array $listErrors): string
{
    $label = reconcile_site($site)['label'];
    $pct = $total > 0 ? $missing / $total * 100 : 0.0;
    $why = [];
    if ($total === 0) $why[] = '權威清單是空的';
    if ($pct > $maxPct) $why[] = sprintf('漏抓率 %.2f%% 超過 %.1f%%', $pct, $maxPct);
    if ($ageDays === null) $why[] = '清單沒有產生時間';
    elseif ($ageDays > $maxAgeDays) $why[] = sprintf('清單已 %.1f 天沒更新', $ageDays);
    foreach ($listErrors as $e) $why[] = $e;
    $line = sprintf('[對帳] %s：站上 %d、庫裡缺 %d（%.2f%%）', $label, $total, $missing, $pct);
    return $why ? '[警告] ' . $line . '｜' . implode('；', array_unique($why)) : $line;
}
