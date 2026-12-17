<?php
declare(strict_types=1);
/**
 * 重匯時更新書名庫存備註寫的 availability（Asana 1221265923846737；小布 12/8 審 PR #39 ③）。
 *
 * 問題：import.php 只在「新建版本」時把書名庫存備註（--缺貨、(絕版)…）寫進 formats_prices.availability；
 * 已匯入的版本走 doneUrls 跳過，所以書房之後拿掉備註（又有貨）或加上備註，availability 都停在第一次匯入的值。
 *
 * 規則（小布 12/18 回覆三題）：
 *   1. 誰寫的用來源分：AVAIL_TOOL_SOURCES 裡的來源由各自工具管（cclm → cclm_resync、ustiendao →
 *      ustiendao_writeback），重匯一律不動；清單以外的來源由書名庫存備註管。
 *      （pctpress 4 筆 Discontinued 已查：原始書名都帶「(斷版)／(絕版)／ 絕版」，是備註那條路寫的，不列進清單。）
 *   2. 備註拿掉 → 改回 NULL（不寫 InStock：沒有證據說有貨，NULL＝不知道）。
 *   3. 判不出來（strip_title_stock 回 hold）→ 維持原值不動。
 *   另外：電子書不寫（備註只代表紙本，同 PR #39 ②）；只動 media_type='print' 的價格列。
 */

/** 由各自工具管 availability 的來源：重匯時備註那條路不碰。新增工具時加在這裡。 */
const AVAIL_TOOL_SOURCES = ['cclm', 'ustiendao'];

/**
 * @param string  $source  這次重匯的來源
 * @param ?string $stock   strip_title_stock() 的 stock（OutOfStock｜Discontinued｜null）
 * @param bool    $hold    strip_title_stock() 有沒有 hold
 * @param bool    $isEbook 這筆紀錄是不是電子書
 * @param array   $formats [format_id => ['media_type' => string, 'availability' => ?string]]（這個版本的價格列）
 * @return array  [['format_id' => int, 'old' => ?string, 'new' => ?string], ...]（只列要改的）
 */
function restock_ops(string $source, ?string $stock, bool $hold, bool $isEbook, array $formats): array
{
    if (in_array($source, AVAIL_TOOL_SOURCES, true) || $hold || $isEbook) {
        return [];
    }
    $ops = [];
    foreach ($formats as $fid => $f) {
        if (($f['media_type'] ?? null) !== 'print') continue;
        $old = $f['availability'] ?? null;
        if ($old !== $stock) $ops[] = ['format_id' => (int) $fid, 'old' => $old, 'new' => $stock];
    }
    return $ops;
}
