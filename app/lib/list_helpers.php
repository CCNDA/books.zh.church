<?php
declare(strict_types=1);

/**
 * 列表頁（/category/<id>、/person/<id>、/publisher/<id>）與 sitemap 共用的純函式。
 * 不連資料庫，讓 CI 與單元測試可以直接驗證分頁邊界、網址格式與 <lastmod> 轉換。
 */

const ENTITY_PAGE_BOOKS = 50; // 列表頁每頁書數（Asana 1221344504318212）
const LIST_SITE_BASE = 'https://books.zh.church';

/**
 * 嚴格解析正整數參數（頁碼、ID）：僅接受純數字且 >= 1，拒絕 0、負數、陣列、夾帶字元（如 "12abc"）與前導零。
 */
function entity_parse_positive_int(mixed $raw): ?int
{
    if (is_int($raw)) {
        return $raw > 0 ? $raw : null;
    }
    if (!is_string($raw)) {
        return null;
    }
    $s = trim($raw);
    if (!preg_match('/^[1-9]\d*$/', $s)) {
        return null;
    }
    $v = filter_var($s, FILTER_VALIDATE_INT);
    return ($v !== false && $v > 0) ? $v : null;
}

/**
 * 列表頁站內路徑：第 1 頁不帶 ?page=1，第 2 頁起帶 ?page=N。
 */
function entity_list_path(string $type, int $id, int $page = 1): string
{
    $base = '/' . $type . '/' . $id;
    return $page > 1 ? $base . '?page=' . $page : $base;
}

/**
 * 列表頁完整 canonical 網址。
 */
function entity_list_url(string $type, int $id, int $page = 1, string $site = LIST_SITE_BASE): string
{
    return rtrim($site, '/') . entity_list_path($type, $id, $page);
}

/**
 * 計算分頁資訊。
 * - $total === 0 時 total_pages 為 1，第 1 頁合法（顯示無書），第 2 頁起判 out_of_range。
 * - $page < 1 或 $page > total_pages 時 out_of_range = true（呼叫端回 404 + noindex）。
 *
 * @return array{page:int, per_page:int, total:int, total_pages:int, offset:int, out_of_range:bool, prev_page:?int, next_page:?int}
 */
function entity_pagination(int $total, int $page, int $perPage = ENTITY_PAGE_BOOKS): array
{
    $total = max(0, $total);
    $perPage = max(1, $perPage);
    $totalPages = max(1, (int) ceil($total / $perPage));
    $outOfRange = ($page < 1 || $page > $totalPages);
    $safePage = $outOfRange ? 1 : $page;

    return [
        'page'         => $page,
        'per_page'     => $perPage,
        'total'        => $total,
        'total_pages'  => $totalPages,
        'offset'       => ($safePage - 1) * $perPage,
        'out_of_range' => $outOfRange,
        'prev_page'    => (!$outOfRange && $page > 1) ? ($page - 1) : null,
        'next_page'    => (!$outOfRange && $page < $totalPages) ? ($page + 1) : null,
    ];
}

/**
 * 將資料庫 UTC timestamp（books.updated_at）轉成 sitemap 規範的 W3C 日期（YYYY-MM-DD，預設轉台北時區）。
 * 空值、無效日期或 0000-00-00 回 null（呼叫端略過 <lastmod>，不輸出壞日期）。
 */
function sitemap_format_lastmod(?string $updatedAt, string $targetTz = 'Asia/Taipei'): ?string
{
    if ($updatedAt === null) {
        return null;
    }
    $s = trim($updatedAt);
    if ($s === '' || str_starts_with($s, '0000-00-00')) {
        return null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $s, new DateTimeZone($targetTz));
        if ($dt === false || $dt->format('Y-m-d') !== $s) {
            return null;
        }
        return $s;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $s)) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $s, new DateTimeZone('UTC'));
        if ($dt === false || $dt->format('Y-m-d H:i:s') !== $s) {
            return null;
        }
        return $dt->setTimezone(new DateTimeZone($targetTz))->format('Y-m-d');
    }
    try {
        $dt = new DateTimeImmutable($s, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone($targetTz))->format('Y-m-d');
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * 展開單一類型（category / person / publisher）所有有書項目的可索引分頁網址。
 *
 * @param list<array{id:int|string, book_count:int|string}> $rows
 * @return list<string>
 */
function sitemap_expand_list_urls(
    string $type,
    array $rows,
    int $perPage = ENTITY_PAGE_BOOKS,
    string $site = LIST_SITE_BASE
): array {
    $perPage = max(1, $perPage);
    $urls = [];
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $cnt = (int) ($row['book_count'] ?? 0);
        if ($id <= 0 || $cnt <= 0) {
            continue;
        }
        $pages = (int) ceil($cnt / $perPage);
        for ($p = 1; $p <= $pages; $p++) {
            $urls[] = entity_list_url($type, $id, $p, $site);
        }
    }
    return $urls;
}
