<?php
declare(strict_types=1);

/**
 * 通吃版對帳：拿站方權威清單比對資料庫，找出「站上有、庫裡沒有」的書（漏抓）。
 * Asana 1221430047093478（母票 1218194268650259 對帳守門員）。基道另有 tools/reconcile_logos_codes.php。
 *
 * 為什麼：log 全綠不代表書都收到了（基道曾漏 22.8%）。12/11～12/12 實量以琳 1.43%、天恩 1.07%。
 *
 * 先產清單（會連站方網站，以琳約 55 分鐘、天恩約 2 分鐘）：
 *   cd crawler && python3 -u source_list.py --site elim
 * 再對帳（唯讀，不改資料庫）：
 *   php tools/reconcile_source.php --site=elim               # 印統計、寫 TSV 與補抓清單
 *   php tools/reconcile_source.php --site=grace --no-write   # 只印統計
 *   php tools/reconcile_source.php --site=elim --summary     # 只印一行（給 daily_new.sh）
 * 選項：--file=清單路徑（預設 crawler/data/<site>_source_list.jsonl）
 *       --max-pct=5（漏抓率超過就 [警告]）--max-age-days=8（清單超過幾天沒更新就 [警告]）
 * 產出（crawler/data/）：<site>_reconcile_YYYYMMDD.tsv（BOM，Excel 直開）、<site>_recover_keys.txt（一行一個站方鍵）
 * 結束碼：0＝跑完（有沒有警告看輸出）；1＝參數或檔案錯。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require __DIR__ . '/lib_reconcile.php';

$opt     = getopt('', ['site:', 'file::', 'no-write', 'summary', 'max-pct::', 'max-age-days::']);
$site    = (string) ($opt['site'] ?? '');
$root    = dirname(__DIR__);
$dataDir = $root . '/crawler/data';
try {
    $cfg = reconcile_site($site);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n用法：php tools/reconcile_source.php --site=elim [--no-write|--summary]\n");
    exit(1);
}
$file       = (string) ($opt['file'] ?? "$dataDir/{$site}_source_list.jsonl");
$summary    = array_key_exists('summary', $opt);
$noWrite    = $summary || array_key_exists('no-write', $opt);
$maxPct     = (float) ($opt['max-pct'] ?? 5);
$maxAgeDays = (float) ($opt['max-age-days'] ?? 8);

if (!is_file($file)) {
    // 給 daily_new.sh：沒清單也要印一行，不讓守門員默默不見
    echo "[警告] [對帳] {$cfg['label']}：找不到權威清單 {$file}（先跑 crawler/source_list.py --site {$site}）\n";
    exit($summary ? 0 : 1);
}

[$rows, $meta, $listErrors] = reconcile_read_list($site, $file);
$ageDays = null;
if ($meta !== null && !empty($meta['generated_at']) && ($ts = strtotime((string) $meta['generated_at'])) !== false) {
    $ageDays = (time() - $ts) / 86400;
}

require $root . '/app/lib/db.php';
$pdo = db();
$st = $pdo->prepare("SELECT url FROM links WHERE url LIKE ?");
$st->execute([$cfg['url_like']]);
$dbUrlKeys = [];
foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $url) {
    $k = reconcile_url_key($site, (string) $url);
    if ($k !== null && $k !== '') $dbUrlKeys[$k] = true;
}
$st = $pdo->prepare("SELECT i.id_value FROM identifiers i JOIN editions e ON e.edition_id = i.edition_id
                      WHERE i.id_type = 'STORE' AND e.source = ?");
$st->execute([$cfg['source']]);
$dbStore = [];
foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) {
    $v = reconcile_norm($site, (string) $v);
    if ($v !== '') $dbStore[$v] = true;
}

$r = reconcile_diff($rows, $dbUrlKeys, $dbStore);
$line = reconcile_summary_line($site, count($rows), count($r['missing']), $maxPct, $ageDays, $maxAgeDays, $listErrors);

if ($summary) {
    echo $line . "\n";
    exit(0);
}

printf("清單：%s（產生於 %s）\n", basename($file), $meta['generated_at'] ?? '不明');
printf("資料庫：%s 連結 %d 個鍵、STORE 識別碼 %d 個\n", $cfg['label'], count($dbUrlKeys), count($dbStore));
printf("\n== 對帳結果 ==\n站上 %d、兩邊都有 %d\n", count($rows), $r['matched']);
printf("站上有、庫裡沒有：%d（疑似漏抓）\n", count($r['missing']));
printf("庫裡有、站上沒有：%d（多半是站方下架，不用補）\n", count($r['extra']));

$byCat = [];
foreach ($r['missing'] as $row) {
    foreach ($row['cats'] ?: ['（無分類）'] as $c) $byCat[$c] = ($byCat[$c] ?? 0) + 1;
}
arsort($byCat);
if ($byCat) {
    printf("\n== 漏的分類前 10（含跨類重複）==\n");
    foreach (array_slice($byCat, 0, 10, true) as $c => $n) printf("  %-24s %6d\n", $c, $n);
}
echo "\n" . $line . "\n";

if ($noWrite) {
    echo "\n[--no-write] 沒有寫檔。\n";
    exit(0);
}

if (!is_dir($dataDir)) mkdir($dataDir, 0775, true);
$tsv  = $dataDir . "/{$site}_reconcile_" . date('Ymd') . '.tsv';
$keys = $dataDir . "/{$site}_recover_keys.txt";
$out = fopen($tsv, 'w');
fwrite($out, "\xEF\xBB\xBF");
fwrite($out, "站方鍵\t書名\t分類\t商品網址\n");
foreach ($r['missing'] as $k => $row) {
    fwrite($out, implode("\t", [
        $k,
        str_replace(["\t", "\n", "\r"], ' ', $row['name']),
        implode('；', $row['cats']),
        sprintf($cfg['item_url'], rawurlencode((string) $k)),
    ]) . "\n");
}
fclose($out);
file_put_contents($keys, $r['missing'] ? implode("\n", array_keys($r['missing'])) . "\n" : '');
printf("\n產出：\n  %s（%d 列）\n  %s\n", $tsv, count($r['missing']), $keys);
printf("下一步：照 crawler/data/%s_recover_keys.txt 補抓 → 開發庫 import 驗 → 正式庫走 tools/import.php；補完再跑一次本工具。\n", $site);
