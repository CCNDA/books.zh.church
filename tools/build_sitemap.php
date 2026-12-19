<?php
declare(strict_types=1);

/**
 * 產生 sitemap（Asana 1219388780554980、1221344504318212）。每日新品跑完後執行（crawler/daily_new.sh），也可以手動跑。
 *
 *   php tools/build_sitemap.php            # 寫 public/sitemap.xml（索引）＋ public/sitemaps/{pages,books-N,lists-N}.xml
 *   php tools/build_sitemap.php --dry-run  # 只印數量
 *
 * - 固定頁（pages.xml）：首頁、關於本站、開放 API、版本更新紀錄
 * - 書目頁（books-N.xml）：只列上架書（is_published = 1），每檔最多 SITEMAP_MAX（45,000）個網址；
 *   每本書帶 <lastmod>（取自 books.updated_at，資料庫存 UTC，轉成台北日期 YYYY-MM-DD；空值或壞日期則略過）。
 *   ★ 註：2026-10-11 曾因全站批次補值而暫緩 lastmod；核對每日排程（apply_*_categories.php / classify_categories.php /
 *   build_search_text.php --missing）後，MariaDB 對值未變的 UPDATE 不會異動 updated_at，故 2026-12-17 啟用（甲＋丙）。
 * - 列表頁（lists-N.xml）：有上架書的 /category/<id>、/person/<id>、/publisher/<id>（正規社）及其分頁（?page=2..N），
 *   每頁 ENTITY_PAGE_BOOKS 本，與 app/lib/entity_page.php 的 canonical 完全一致。
 * - 先寫 .tmp 再改名，爬蟲不會讀到寫一半的檔
 * - 產出檔在 .gitignore（/public/sitemap.xml、/public/sitemaps/），不進版控
 */

require dirname(__DIR__) . '/app/lib/db.php';
require dirname(__DIR__) . '/app/lib/list_helpers.php';

date_default_timezone_set('Asia/Taipei'); // 主機是 UTC；索引與 <lastmod> 用台北日期

const SITE = LIST_SITE_BASE;
const SITEMAP_MAX = 45000;

$dry = in_array('--dry-run', $argv, true);
$pub = dirname(__DIR__) . '/public';
$dir = $pub . '/sitemaps';

// 和書目頁（app/lib/book_detail.php）同一個條件：books JOIN v_book_list 且上架，才不會列出 404 的頁
$books = db()->query(
    'SELECT b.book_id, b.updated_at
       FROM books b
       JOIN v_book_list v ON v.book_id = b.book_id
      WHERE b.is_published = 1
      ORDER BY b.book_id'
)->fetchAll();
if (!$books) {
    fwrite(STDERR, "查到 0 本上架書（資料庫異常？）—— 中止，不動既有的 sitemap\n");
    exit(1);
}

// 列表頁：分類／作者／出版社（正規社），只列有上架書者
$catRows = db()->query(
    'SELECT c.category_id AS id, COUNT(b.book_id) AS book_count
       FROM categories c
       JOIN books b ON b.category_id = c.category_id AND b.is_published = 1
      GROUP BY c.category_id
     HAVING book_count > 0
      ORDER BY c.category_id'
)->fetchAll();

$personRows = db()->query(
    'SELECT bp.person_id AS id, COUNT(DISTINCT bp.book_id) AS book_count
       FROM book_persons bp
       JOIN books b ON b.book_id = bp.book_id AND b.is_published = 1
      GROUP BY bp.person_id
     HAVING book_count > 0
      ORDER BY bp.person_id'
)->fetchAll();

$publisherRows = db()->query(
    'SELECT COALESCE(p.canonical_id, p.publisher_id) AS id, COUNT(DISTINCT e.book_id) AS book_count
       FROM publishers p
       JOIN editions e ON e.publisher_id = p.publisher_id
       JOIN books b ON b.book_id = e.book_id AND b.is_published = 1
      GROUP BY COALESCE(p.canonical_id, p.publisher_id)
     HAVING book_count > 0
      ORDER BY id'
)->fetchAll();

$listUrls = array_merge(
    sitemap_expand_list_urls('category', $catRows, ENTITY_PAGE_BOOKS, SITE),
    sitemap_expand_list_urls('person', $personRows, ENTITY_PAGE_BOOKS, SITE),
    sitemap_expand_list_urls('publisher', $publisherRows, ENTITY_PAGE_BOOKS, SITE)
);

$static = ['/', '/about.html', '/api.html', '/changelog.php'];
$bookChunks = array_chunk($books, SITEMAP_MAX);
$listChunks = $listUrls ? array_chunk($listUrls, SITEMAP_MAX) : [];

printf(
    "上架書 %d 本 → %d 個 books 檔；列表頁 %d 個網址（分類 %d、作者 %d、出版社 %d）→ %d 個 lists 檔（每檔最多 %d）＋ 固定頁 %d 個\n",
    count($books),
    count($bookChunks),
    count($listUrls),
    count($catRows),
    count($personRows),
    count($publisherRows),
    count($listChunks),
    SITEMAP_MAX,
    count($static)
);
if ($dry) {
    exit(0);
}

if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
    fwrite(STDERR, "建不了 {$dir}\n");
    exit(1);
}

function write_atomic(string $path, string $xml): void
{
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $xml) === false || !rename($tmp, $path)) {
        fwrite(STDERR, "寫入失敗：{$path}\n");
        exit(1);
    }
    @chmod($path, 0644);
}

function xml_e(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

$head = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
$urlset = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

// 固定頁
$xml = $head . $urlset;
foreach ($static as $p) {
    $xml .= '  <url><loc>' . xml_e(SITE . $p) . "</loc></url>\n";
}
write_atomic($dir . '/pages.xml', $xml . "</urlset>\n");

// 書目頁（含 <lastmod>）
$files = ['pages.xml'];
$withLastmod = 0;
foreach ($bookChunks as $i => $chunk) {
    $xml = $head . $urlset;
    foreach ($chunk as $row) {
        $id = (int) $row['book_id'];
        $lastmod = sitemap_format_lastmod(isset($row['updated_at']) ? (string) $row['updated_at'] : null);
        $lmXml = '';
        if ($lastmod !== null) {
            $lmXml = '<lastmod>' . $lastmod . '</lastmod>';
            $withLastmod++;
        }
        $xml .= '  <url><loc>' . SITE . '/book/' . $id . '</loc>' . $lmXml . "</url>\n";
    }
    $name = 'books-' . ($i + 1) . '.xml';
    write_atomic($dir . '/' . $name, $xml . "</urlset>\n");
    $files[] = $name;
}

// 列表頁（分類／作者／出版社＋分頁）
foreach ($listChunks as $i => $chunk) {
    $xml = $head . $urlset;
    foreach ($chunk as $u) {
        $xml .= '  <url><loc>' . xml_e($u) . "</loc></url>\n";
    }
    $name = 'lists-' . ($i + 1) . '.xml';
    write_atomic($dir . '/' . $name, $xml . "</urlset>\n");
    $files[] = $name;
}

// 清掉上一輪多出來的 books-N.xml 與 lists-N.xml（書或列表頁變少時）
foreach (array_merge(glob($dir . '/books-*.xml') ?: [], glob($dir . '/lists-*.xml') ?: []) as $old) {
    if (!in_array(basename($old), $files, true)) {
        @unlink($old);
    }
}

// 索引
$today = date('Y-m-d');
$xml = $head . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($files as $f) {
    $xml .= '  <sitemap><loc>' . SITE . '/sitemaps/' . $f . '</loc><lastmod>' . $today . "</lastmod></sitemap>\n";
}
write_atomic($pub . '/sitemap.xml', $xml . "</sitemapindex>\n");
printf("寫好 sitemap.xml（索引 %d 個檔；書目頁含 lastmod %d / %d 本）\n", count($files), $withLastmod, count($books));
