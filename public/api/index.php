<?php
declare(strict_types=1);

/**
 * REST API 前端控制器
 * GET /api/categories        分類清單(含各類書數)
 * GET /api/books             書目清單:q(關鍵字)、category(分類id)、page、per_page
 *                            讀 v_book_list 檢視表(關聯優先、平面後備)
 * GET /api/books/{id}        單書完整資訊(含 contributors/editions/series/subjects/links)
 * GET /api/books/latest      新進書(limit,預設 6)
 * GET /api/books/popular     本月熱門(當月點擊數排序;limit,預設 6)
 * GET /api/persons/{id}      作者頁:姓名、各角色書數、合作過的人(前 10)
 * GET /api/publishers/{id}   出版社頁:名稱(正規名)、書數、常出分類(前 5)、出版年份範圍
 * POST /api/books/{id}/click 點擊回報(公開遙測:僅記 book_id/來源/關鍵字,無個資,
 *                            故為「寫入需 X-Api-Key」規範之例外)
 */

require dirname(__DIR__, 2) . '/app/lib/db.php';
require dirname(__DIR__, 2) . '/app/lib/response.php';
require dirname(__DIR__, 2) . '/app/lib/release.php';
require dirname(__DIR__, 2) . '/app/lib/book_detail.php';
require dirname(__DIR__, 2) . '/app/lib/entity_detail.php'; // 作者頁／出版社頁資料
require dirname(__DIR__, 2) . '/app/lib/lang_group.php';   // LANG_GROUPS（語言篩選）
require_once dirname(__DIR__, 2) . '/app/lib/member.php';       // M2-1 會員登入與 CSRF
require_once dirname(__DIR__, 2) . '/app/lib/shelves.php';      // M2-2 我的書庫
require_once dirname(__DIR__, 2) . '/app/lib/reviews.php';      // M2-3 評分與短評
require_once dirname(__DIR__, 2) . '/app/lib/review_reports.php'; // M2-4 短評檢舉與自動隱藏

/**
 * 購書平台顯示名與排序(新增來源時在此擴充即可;platform 代碼由匯入器寫入
 * links.platform / books.buy_links[].platform,未列入者以 platform 原值當顯示名)
 */
// BUY_PLATFORM_LABELS 已搬到 app/lib/book_detail.php（書目頁伺服器輸出也要用）
// 「關於本站」收錄來源的地區（GET /api/sources 用）。名稱沿用 BUY_PLATFORM_LABELS（在 app/lib/book_detail.php），
// 官網網域直接從 editions.source_url 取，不另外維護網址。
// ★ 新來源忘了登記在這裡也不會被漏掉：API 一律列出資料庫裡有上架書的來源，沒登記的地區顯示「其他」。
//   （2026-10-11 起改即時；原本 about.html 寫死清單，v1.11～v1.15 新增的天道、突破、浸信會、麥種都沒補上。）
const SOURCE_REGIONS = ['campus' => '台灣', 'elim' => '台灣', 'grace' => '台灣', 'osb' => '台灣',
                        'taosheng' => '台灣', 'cclm' => '台灣', 'cosmiccare' => '台灣', 'mezu' => '台灣',
                        'twgbr' => '台灣', 'pctpress' => '台灣',
                        'logos' => '香港', 'tiendao' => '香港', 'btproduct' => '香港', 'bappress' => '香港',
                        'rockhouse' => '香港',
                        'methodist' => '馬來西亞', 'akow' => '美國', 'ustiendao' => '美國', 'tecman' => '新加坡', 'ccsg' => '新加坡', 'cciusa' => '美國', 'wdbook' => '電子書'];
// BUY_PLATFORM_LABELS 沒登記的來源，在「關於本站」用的名稱。只影響 /api/sources，不動購書連結的標籤。
// ★ btproduct（突破機構）不在 BUY_PLATFORM_LABELS：2026-10-11 抽查一本突破的書（38599），購書連結裡也沒有突破，
//   兩者是否相關留待除錯階段查，這裡先不改 BUY_PLATFORM_LABELS。
const SOURCE_NAME_OVERRIDES = ['btproduct' => '突破機構'];
const SOURCE_REGION_ORDER = ['台灣' => 1, '香港' => 2, '馬來西亞' => 3, '美國' => 4, '電子書' => 5, '其他' => 9];

// 排序鍵同時涵蓋代碼與中文名(歷史資料 links.platform/buy_links 存的是中文名)
// BUY_PLATFORM_ORDER 已搬到 app/lib/book_detail.php（書目頁伺服器輸出也要用）

// CORS：對外公告的是唯讀 API，別的網站只開 GET（v1.27.1；小布 11/13 審查附註）。
// 原本列了 POST／PATCH／DELETE 與 X-Api-Key、Authorization，但這支入口沒有任何要金鑰的寫入端點。
// 唯一的 POST（/books/{id}/click 點擊回報）是本站頁面自己打的，同網域不需要 CORS。
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: GET, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// 解析路徑:去掉前綴 /api
$uri  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = preg_replace('#^.*?/api#', '', $uri) ?: '/';
$path = rtrim($path, '/') ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method === 'GET' && $path === '/version') {
        json_data(['version' => app_version()]);
    }
    if ($method === 'GET' && $path === '/sources') {
        get_sources();
    }
    if ($method === 'GET' && $path === '/categories') {
        get_categories();
    }
    if ($method === 'GET' && $path === '/books') {
        get_books();
    }
    if ($method === 'GET' && $path === '/books/latest') {
        get_books_latest();
    }
    if ($method === 'GET' && $path === '/books/popular') {
        get_books_popular();
    }
    if ($method === 'GET' && $path === '/persons') {
        get_persons();
    }
    if ($method === 'GET' && $path === '/publishers') {
        get_publishers();
    }
    if ($method === 'GET' && preg_match('#^/persons/(\d+)$#', $path, $m)) {
        get_person((int) $m[1]);
    }
    if ($method === 'GET' && preg_match('#^/publishers/(\d+)$#', $path, $m)) {
        get_publisher((int) $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/books/(\d+)/click$#', $path, $m)) {
        post_book_click((int) $m[1]);
    }
    if ($method === 'GET' && preg_match('#^/books/(\d+)/reviews$#', $path, $m)) {
        get_book_reviews((int) $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/books/(\d+)/reviews$#', $path, $m)) {
        post_book_review((int) $m[1]);
    }
    if ($method === 'GET' && $path === '/me/reviews') {
        get_me_reviews();
    }
    if ($method === 'PUT' && preg_match('#^/reviews/(\d+)$#', $path, $m)) {
        put_review((int) $m[1]);
    }
    if ($method === 'DELETE' && preg_match('#^/reviews/(\d+)$#', $path, $m)) {
        delete_review((int) $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/reviews/(\d+)/helpful$#', $path, $m)) {
        post_review_helpful((int) $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/reviews/(\d+)/report$#', $path, $m)) {
        post_review_report((int) $m[1]);
    }
    if ($method === 'GET' && $path === '/me/books') {
        get_me_books();
    }
    if ($method === 'GET' && preg_match('#^/me/books/(\d+)$#', $path, $m)) {
        get_me_book((int) $m[1]);
    }
    if ($method === 'PUT' && preg_match('#^/me/books/(\d+)$#', $path, $m)) {
        put_me_book((int) $m[1]);
    }
    if ($method === 'DELETE' && preg_match('#^/me/books/(\d+)$#', $path, $m)) {
        delete_me_book((int) $m[1]);
    }
    if ($method === 'PUT' && $path === '/me/shelf') {
        put_me_shelf();
    }
    if ($method === 'GET' && preg_match('#^/members/(\d+)/books$#', $path, $m)) {
        get_member_books((int) $m[1]);
    }
    if ($method === 'GET' && preg_match('#^/books/(\d+)/category-suggestion$#', $path, $m)) {
        get_book_category_suggestion((int) $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/books/(\d+)/category-suggestions$#', $path, $m)) {
        post_book_category_suggestion((int) $m[1]);
    }
    if ($method === 'GET' && preg_match('#^/books/(\d+)$#', $path, $m)) {
        get_book((int) $m[1]);
    }
    json_error('找不到端點', 404);
} catch (PDOException $e) {
    error_log('[api] DB error: ' . $e->getMessage());
    json_error('資料庫錯誤', 500);
}

/**
 * GET /api/sources —— 收錄來源（「關於本站」用）：每個來源的名稱、地區、官網、上架書數。
 * 書數以 editions.source 計，同一本書被兩站收錄會各算一次（看的是「這家收了幾本」）；
 * total 是全站上架書數（不重複）。2026-10-11 cora-lab 實測查詢 0.16 秒。
 */
/**
 * 使用者輸入拿去做「包含」比對（LIKE '%…%'）時用：先把 \ % _ 跳脫，再前後加 %。
 * 2026-12-06（Asana 1221187200651286）：原本沒跳脫，搜「%」等於全部、搜「100%」或「C_S」會被當成萬用字元。
 * MariaDB LIKE 預設跳脫字元就是反斜線，參數走預備語句，所以這裡只處理 LIKE 自己的特殊字元。
 */
function like_contains(string $s): string
{
    return '%' . addcslashes($s, '\\%_') . '%';
}

function get_sources(): never
{
    $rows = db()->query(
        "SELECT e.source,
                COUNT(DISTINCT e.book_id) AS book_count,
                MIN(SUBSTRING_INDEX(SUBSTRING_INDEX(e.source_url, '/', 3), '/', -1)) AS host
           FROM editions e
           JOIN books b ON b.book_id = e.book_id AND b.is_published = 1
          WHERE e.source IS NOT NULL AND e.source <> ''
          GROUP BY e.source"
    )->fetchAll();
    $items = [];
    foreach ($rows as $r) {
        $code   = (string) $r['source'];
        $region = SOURCE_REGIONS[$code] ?? '其他';
        $host   = (string) ($r['host'] ?? '');
        $items[] = [
            'code'       => $code,
            'name'       => SOURCE_NAME_OVERRIDES[$code] ?? BUY_PLATFORM_LABELS[$code] ?? $code,
            'region'     => $region,
            'url'        => preg_match('/^[a-z0-9.-]+$/i', $host) ? 'https://' . $host : null,
            'book_count' => (int) $r['book_count'],
        ];
    }
    usort($items, static fn(array $a, array $b): int =>
        [SOURCE_REGION_ORDER[$a['region']] ?? 9, -$a['book_count']] <=> [SOURCE_REGION_ORDER[$b['region']] ?? 9, -$b['book_count']]);
    $total = (int) db()->query('SELECT COUNT(*) FROM books WHERE is_published = 1')->fetchColumn();
    json_data(['total' => $total, 'sources' => $items]);
}

function get_categories(): never
{
    $sql = 'SELECT c.category_id, c.code, c.name, c.sort_order,
                   COUNT(b.book_id) AS book_count
            FROM categories c
            LEFT JOIN books b ON b.category_id = c.category_id AND b.is_published = 1
            GROUP BY c.category_id, c.code, c.name, c.sort_order
            ORDER BY c.sort_order, c.code';
    $rows = db()->query($sql)->fetchAll();
    foreach ($rows as &$r) {
        $r['category_id'] = (int) $r['category_id'];
        $r['sort_order']  = (int) $r['sort_order'];
        $r['book_count']  = (int) $r['book_count'];
    }
    json_data($rows);
}

/** 作者/貢獻者:關鍵字搜尋(q)或熱門(依著作數);供探索面板自動完成 */
function get_persons(): never
{
    $q     = trim((string) ($_GET['q'] ?? ''));
    $limit = min(50, max(1, (int) ($_GET['limit'] ?? 15)));
    $where  = '';
    $params = [];
    if ($q !== '') {
        $where = 'WHERE p.name LIKE :q1 OR p.name_en LIKE :q2';
        $params[':q1'] = like_contains($q);
        $params[':q2'] = like_contains($q);
    }
    $sql = "SELECT p.person_id, p.name, p.name_en, COUNT(DISTINCT bp.book_id) AS book_count
            FROM persons p
            JOIN book_persons bp ON bp.person_id = p.person_id
            JOIN books b ON b.book_id = bp.book_id AND b.is_published = 1
            $where
            GROUP BY p.person_id, p.name, p.name_en
            ORDER BY book_count DESC, p.name
            LIMIT :limit";
    $stmt = db()->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['person_id']  = (int) $r['person_id'];
        $r['book_count'] = (int) $r['book_count'];
    }
    json_data($rows);
}

/** 出版社:關鍵字搜尋(q)或熱門(依出版書數) */
function get_publishers(): never
{
    $q     = trim((string) ($_GET['q'] ?? ''));
    $limit = min(50, max(1, (int) ($_GET['limit'] ?? 15)));
    $where  = '';
    $params = [];
    if ($q !== '') {
        $where = 'WHERE cano.name_zh LIKE :q1';
        $params[':q1'] = like_contains($q);
    }
    // 依 canonical 合併同社變體:群組鍵 = COALESCE(canonical_id, publisher_id),顯示正規列名稱
    $sql = "SELECT COALESCE(pub.canonical_id, pub.publisher_id) AS publisher_id,
                   cano.name_zh AS name_zh,
                   COUNT(DISTINCT e.book_id) AS book_count
            FROM publishers pub
            JOIN publishers cano ON cano.publisher_id = COALESCE(pub.canonical_id, pub.publisher_id)
            JOIN editions e ON e.publisher_id = pub.publisher_id
            JOIN books b ON b.book_id = e.book_id AND b.is_published = 1
            $where
            GROUP BY publisher_id, name_zh
            ORDER BY book_count DESC, name_zh
            LIMIT :limit";
    $stmt = db()->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['publisher_id'] = (int) $r['publisher_id'];
        $r['book_count']   = (int) $r['book_count'];
    }
    json_data($rows);
}

/** GET /api/persons/{id} —— 作者頁資料（app/lib/entity_detail.php，頁面 person.php 共用） */
function get_person(int $id): never
{
    $d = person_detail($id);
    $d ? json_data($d) : json_error('找不到這位作者', 404);
}

/** GET /api/publishers/{id} —— 出版社頁資料（變體 id 回正規社；app/lib/entity_detail.php，頁面 publisher.php 共用） */
function get_publisher(int $id): never
{
    $d = publisher_detail($id);
    $d ? json_data($d) : json_error('找不到這家出版社', 404);
}

function get_books(): never
{
    $q         = trim((string) ($_GET['q'] ?? ''));
    $category  = (int) ($_GET['category'] ?? 0);
    $person    = (int) ($_GET['person'] ?? 0);     // 作者/貢獻者 person_id 篩選
    $publisher = (int) ($_GET['publisher'] ?? 0);  // 出版社 publisher_id 篩選
    $yearFrom  = trim((string) ($_GET['year_from'] ?? ''));  // 出版年下限(YYYY)
    $yearTo    = trim((string) ($_GET['year_to'] ?? ''));    // 出版年上限(YYYY)
    $source    = trim((string) ($_GET['source'] ?? ''));     // 來源書房代碼(logos/campus/…)
    $lang      = trim((string) ($_GET['lang'] ?? ''));       // 語言分組 zh-Hant／zh-Hans／en／multi／other（book_lang 小表）
    $deep      = ($_GET['deep'] ?? '') === '1';              // 1=關鍵字也搜摘要內文(慢)
    $page      = max(1, (int) ($_GET['page'] ?? 1));
    $perPage   = min(50, max(1, (int) ($_GET['per_page'] ?? 20)));

    // ★★ 2026-09-19:篩選與計數一律以 books b 為基準,**完全不碰 v_book_list**。
    //   理由見下方 COUNT 前的註解。v_book_list 只在「拿到本頁 20 個 book_id 之後」
    //   用來取顯示欄位(eq_ref 20 列),不再參與過濾。
    $where  = ['b.is_published = 1'];
    $params = [];
    $joins  = '';   // 額外 JOIN;關鍵字搜尋會接上 book_search 瘦表(見下方說明)

    if ($q !== '') {
        // 2026-09-17(M1-B):原本對 v.title/subtitle/author/translator/publisher/summary
        // 六欄各做一次 LIKE。而 author/translator/publisher 在 v_book_list 裡是
        // 「相關子查詢 + GROUP_CONCAT」→ 每一列都要執行子查詢,65,290 列 × 6 個,
        // 這就是搜尋慢的真因(2026-08-17 判定,2026-09-16 由 view DDL 證實)。
        // 改查 books.search_text 單欄(由 tools/build_search_text.php 維護),
        // 該欄已涵蓋 書名/副標/原文名/作者/譯者/出版社/系列/關鍵字/摘要/ISBN/商品代碼,
        // 因此原本的 isbn13 精確比對與 identifiers EXISTS 都已被涵蓋,一併移除。
        // ★ 不用 FULLTEXT:MariaDB 無 ngram 分詞,對中文無效。
        // ★ 為什麼是兩個 LIKE 而不是一個:搜尋欄裡的 ISBN 沒有連字號,
        //   而使用者可能輸入「978-986-6674-49-5」,故另備一個去連字號的樣式。
        //   注意:原生預備語句不可重複使用同名參數,故逐一編號。
        //
        // ★★ 2026-09-17 改為預設查 search_key(不含摘要)。實測原因:
        //   `search_text LIKE '%…%'` 是 type=ALL 全表掃描(LIKE 中間比對用不到索引),
        //   而 search_text 平均 463 字 × 65,290 列 ≈ 90MB 文字 → 實測 4,946 ms。
        //   瓶頸不在 v_book_list(COUNT 走 view 5,644ms vs 走 books 4,946ms,只差 12%)。
        //   search_key 不含摘要、平均僅 59 字(比值 7.85)→ 預期約 630 ms。
        //   需要搜摘要內文時帶 deep=1,代價是回到數秒級。
        //
        // ★★★ 2026-09-17 第三輪(前兩輪的假設都被實測推翻,記在這裡避免重蹈):
        //   ✗ 假設 v_book_list 被具體化 → EXPLAIN 證明是 MERGE,子查詢都走索引 rows=1
        //   ✗ 假設 search_text 太長 → 拆出 91 字的 search_key 後線上仍 12 秒
        //   ✓ 真因:books 表 DATA_LENGTH **501 MB**(每列 7.7KB,大頭是 extra/summary/
        //     buy_links)。InnoDB 全表掃描以 page 為單位**讀整列**,成本由整列大小決定,
        //     與搜尋欄長度幾乎無關(掃 search_key 4,738ms vs search_text 5,316ms,只差 12%)。
        //   ⇒ 解法是把搜尋欄搬到只有兩欄的 book_search 瘦表(14 MB):
        //     同一個查詢 4,543ms → **389ms**(11.7 倍)。
        //
        // ★ 必須寫成 JOIN 而不是 EXISTS:JOIN 讓最佳化器可以拿 14MB 的瘦表當驅動表,
        //   掃出少數 book_id 後用 PRIMARY 回 books 取那幾列;
        //   寫成 EXISTS 會變成對 books 每一列執行子查詢 = 又掃 501 MB。
        //   ★ 2026-09-19:但瘦表當驅動表的前提是查詢裡沒有 v_book_list(見 COUNT 註解)。
        if ($deep) {
            $where[] = '(b.search_text LIKE :q1 OR b.search_text LIKE :q2)';
        } else {
            $joins   = ' JOIN book_search bs ON bs.book_id = b.book_id';
            $where[] = '(bs.search_key LIKE :q1 OR bs.search_key LIKE :q2)';
        }
        $params[':q1'] = like_contains($q);
        // q2 給「ISBN 帶連字號、庫裡存不帶」用。整串都是連字號時拿掉會變空字串 → '%%' 配到全部書
        // （Asana 1221216228609436），這時 q2 改用跟 q1 一樣的值。不能拿掉這個條件：
        // 上面「只有關鍵字才強制索引」是用 $where 的筆數判斷，SQL 形狀要維持不變。
        $q2 = str_replace('-', '', $q);
        $params[':q2'] = like_contains($q2 === '' ? $q : $q2);
    }
    if ($category > 0) {
        // ★ v_book_list 的 category_id 就是 b.category_id 原樣輸出(2026-07-16 view DDL 第 36 行),
        //   改用 b.category_id **語意完全相同**,不是近似。
        $where[] = 'b.category_id = :cat';
        $params[':cat'] = $category;
    }
    if ($person > 0) {
        $where[] = 'EXISTS (SELECT 1 FROM book_persons bp
                            WHERE bp.book_id = b.book_id AND bp.person_id = :person)';
        $params[':person'] = $person;
    }
    if ($publisher > 0) {
        // 展開同一正規群組的所有 publisher_id(含變體),以便點任一名稱都涵蓋整社
        $pst = db()->prepare(
            "SELECT publisher_id FROM publishers
             WHERE COALESCE(canonical_id, publisher_id) =
                   (SELECT COALESCE(canonical_id, publisher_id) FROM publishers WHERE publisher_id = :pid)");
        $pst->execute([':pid' => $publisher]);
        $pubIds = array_map('intval', $pst->fetchAll(PDO::FETCH_COLUMN));
        $inList = $pubIds ? implode(',', $pubIds) : (string) (int) $publisher;  // 皆為整數,無注入風險
        $where[] = "EXISTS (SELECT 1 FROM editions e2
                            WHERE e2.book_id = b.book_id AND e2.publisher_id IN ($inList))";
    }
    // ── 2026-09-17(M1-B)出版年範圍篩選 ───────────────────────
    // 年份必須與列表顯示的年份**同源**,否則會出現「篩 2020–2026 卻顯示 2015」。
    // 顯示值來自 v_book_list,其定義(2026-07-16 view DDL 第 25-27 行)是:
    //   coalesce((select e.publish_date from editions e
    //             where e.book_id = b.book_id and e.publish_date is not null
    //             order by e.publish_date desc limit 1), b.publish_date)
    //
    // ★★ 2026-09-19:原本直接寫 v.publish_date,代價是只要帶 year_from/year_to,
    //   COUNT 就被迫回去碰 v_book_list,438ms 的好處全部消失(見 COUNT 前註解)。
    //   這裡改成在 books 上**原地重建同一個運算式**:
    //     MAX(publish_date) ≡ 「order by publish_date desc limit 1」
    //       —— 欄位是 varchar(10),兩者同為字典序;MAX 本身忽略 NULL,
    //          因此 view 裡的 `is not null` 條件是多餘的,拿掉不改變結果。
    //     外層 COALESCE 保留 books 平面欄 fallback —— ★ 這一層不能省:
    //       只寫 EXISTS(editions …) 會漏掉「只有 books.publish_date 有值」的書,
    //       是會靜默少算筆數的改法。
    //   走 idx_ed_book_pubdate (book_id, publish_date),相關子查詢只對候選列執行。
    //
    // 格式混用 YYYY / YYYY-MM / YYYY-MM-DD,故用字串比對(前綴語意):
    //   '2020' >= '2020' ✓、'2026-12' <= '2026-12-31' ✓
    //   ★ 絕不可用 YEAR() 等函式包欄位,索引會失效。
    // ══ ★★ 2026-09-28 第七輪:年份條件改成 JOIN 一個「先彙總、先篩過」的衍生表 ══
    //
    // 【為什麼要改】上面那個 COALESCE(相關子查詢) 寫法,**COUNT 一句就要 5.14 秒**,
    //   而線上整條 API 才 5.07 秒 —— 年份篩選的時間幾乎全部花在 COUNT。
    //   COUNT 沒有 LIMIT,必須對五萬多本上架書各跑一次那個子查詢。
    //   ★ 這與前三輪的盲點正好相反(前三輪只量 COUNT 沒量取列,本題反而是 COUNT)。
    //     先用線上黑箱分離出來(per_page=1 也要 4.1 秒 → 有一筆與取列數無關的固定成本),
    //     再用主機計時查詢證實。
    //
    // 【四個寫法都量過才選的】2026-09-28 主機實測(見 database/migrations/
    //   2026-09-25_search_perf_round7_year.sql 與當日 Asana 1218643959919910 留言):
    //     A 原 COALESCE 相關子查詢        COUNT 5,140.7 ms
    //     B LEFT JOIN 衍生表 + COALESCE   COUNT 5,011.4 ms   ← 幾乎沒改善,淘汰
    //     C JOIN + HAVING 下推(本寫法)   COUNT   167.2 ms   ← 快 31 倍
    //     D EXISTS OR NOT EXISTS 拆解      COUNT 5,094.0 ms   ← 淘汰
    //     editions 彙總本身(65,585 組)    只要   151.6 ms
    //   ⇒ 貴的從來不是彙總,是「對 books 每一列各跑一次子查詢」。
    //     B 沒救的原因:LEFT JOIN + COALESCE 讓條件下不到衍生表裡,仍逐列評估全表。
    //     C 把條件下推到 HAVING,JOIN 的一邊先縮到約一萬列,只比純彙總多 15 ms。
    //   year_to 288.7 ms、深分頁(OFFSET 8000)228.2 ms,皆在 300 ms 內。
    //
    // ★★★【本寫法拿掉了平面欄後備層 —— 刻意的,但它靠的是資料現況,不是語意等價】
    //   原式 COALESCE(MAX(editions.publish_date), books.publish_date) 有第二層後備,
    //   本寫法只看 editions。兩者在今天的資料上輸出**完全相同**:
    //     2026-09-28 實查:上架 54,783 本,其中「沒有任何 edition 日期、卻有 books
    //     平面欄日期」= **0 本**;A/B/C/D 四種寫法的 COUNT、第 1 頁、深分頁、
    //     關鍵字+年份的 book_id 逐筆相同。
    //   為什麼是 0:tools/import.php 的 parse_date() 回傳 [books 用, edition 用] 兩個值,
    //   要嘛都有值、要嘛都是 null,且同一次匯入同時寫入兩張表
    //   → 不會產生「只有平面欄有日期」的書。
    //   ★ 但這是**現行匯入程式的行為,不是資料庫層的保證**。哪天有工具只更新
    //     books.publish_date(手動 SQL、單表 reparse…),這裡就會**靜默漏書**。
    //     守住它的對帳查詢寫在 database/migrations/2026-09-28_year_fallback_guard.sql,
    //     **尚未**併入每日排程(登記在「對帳守門員」任務 1218194268650259)。
    //
    // ★ 格式混用 YYYY / YYYY-MM / YYYY-MM-DD,仍用字串比對(前綴語意),
    //   '2020' >= '2020' ✓、'2026-12' <= '2026-12-31' ✓;絕不可用 YEAR() 包欄位。
    // ★ HAVING 用 select 別名 pd,與實測 SQL 形狀完全一致 —— 換成 MAX(publish_date)
    //   雖然語意相同,但那是沒量過的形狀,不要順手改。
    $yearHaving = [];
    if ($yearFrom !== '' && preg_match('/^\d{4}$/', $yearFrom)) {
        $yearHaving[]  = 'pd >= :yf';
        $params[':yf'] = $yearFrom;
    }
    if ($yearTo !== '' && preg_match('/^\d{4}$/', $yearTo)) {
        $yearHaving[]  = 'pd <= :yt';
        $params[':yt'] = $yearTo . '-12-31';
    }
    $yearJoin = '';
    if ($yearHaving) {
        $yearJoin = ' JOIN (SELECT book_id, MAX(publish_date) AS pd
                              FROM editions
                             WHERE publish_date IS NOT NULL
                             GROUP BY book_id
                            HAVING ' . implode(' AND ', $yearHaving) . ') yr
                           ON yr.book_id = b.book_id';
    }
    // ── 2026-09-17(M1-B)來源書房篩選 ───────────────────────
    // ★ 不可用 v.source:那是 books.source 平面欄(單值),
    //   一本書被多家書房收錄時只會有一個值 → 會漏掉跨站書
    //   (全站 65,290 本裡有 16,164 本掛 2 個以上來源)。
    //   必須查 editions,走 idx_ed_book_source (book_id, source)。
    if ($source !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM editions es
                            WHERE es.book_id = b.book_id AND es.source = :src)';
        $params[':src'] = $source;
    }
    // ── 2026-11-26 語言篩選（M1-B；Asana 1220724721485985）──────────
    // ★ 不在 books 上加欄位（約 500MB，正式庫 ALTER 會整表重建）；分組存在 book_lang 小表，
    //   由 tools/build_book_lang.php 全量重建。只收 LANG_GROUPS 裡的代碼，其他值當沒帶（不報錯）。
    // ★ 約三分之二的書沒有語言資料（book_lang 沒有那一列），選了語言就看不到它們——搜尋頁要註明。
    if ($lang !== '' && array_key_exists($lang, LANG_GROUPS)) {
        $where[] = 'EXISTS (SELECT 1 FROM book_lang bl
                            WHERE bl.book_id = b.book_id AND bl.lang_group = :lang)';
        $params[':lang'] = $lang;
    }
    $whereSql = implode(' AND ', $where);

    // ══ ★★ 2026-09-19:查詢改成兩段,關鍵是「過濾階段不碰 v_book_list」 ══
    //
    // 【真因】原本寫 `FROM v_book_list v JOIN books b ON b.book_id = v.book_id`。
    //   v_book_list 是 MERGE 演算法,展開後自己就是 `FROM books`,外面又 JOIN 一次
    //   → **books 被 JOIN 了兩次**。EXPLAIN:
    //       id=1 PRIMARY b  type=ALL   rows=53251   ← 全表掃描(501 MB)
    //       id=1 PRIMARY b  eq_ref PRIMARY 1        ← 同一張 books 又出現一次
    //       id=1 PRIMARY bs eq_ref PRIMARY 1
    //   那個 `JOIN books b` 是歷史遺留(原本 q 要用 b.isbn10),改掉 q 之後只剩負擔。
    //
    // 【實測 2026-09-17,同樣命中 3 筆】
    //   ① 原寫法(JOIN view + JOIN 瘦表)          5,239 ms
    //   ② 改 IN 子查詢,但仍 JOIN view            5,285 ms
    //   ③ 純 books + 瘦表,完全不碰 view            438 ms   ← 本次採用
    //   ⇒ 關鍵不是 JOIN vs IN,是**碰不碰 v_book_list**。
    //
    // 【為什麼可以不碰】過濾用到的欄位在 view 裡全是 books 原樣輸出:
    //   is_published / category_id / created_at / book_id ——
    //   唯一的例外是 publish_date(coalesce 最新版日期),已在上面原地重建同一運算式。
    //
    // 【顯示欄位仍然走 view】第二段用本頁的 ≤50 個 book_id 去 view 取
    //   author/translator/publisher/isbn13/cover_url(那些才是 view 存在的理由),
    //   走 PRIMARY eq_ref,子查詢只執行 20 次,不是 65,290 次。
    // COUNT 沒有 ORDER BY,最佳化器本來就會拿瘦表當驅動表 —— 實測 0.288s,維持原形不動。
    // ★ 2026-09-28:$yearJoin 接在 $joins 之後(年份條件已下推到它的 HAVING 裡,
    //   不再出現在 $whereSql)。沒帶年份參數時 $yearJoin 是空字串,這句與改版前完全相同。
    // ★ 2026-10-12（GitHub #2）：關鍵字搜尋的瓶頸是 book_search 對全表做 LIKE '%…%'，
    //   COUNT 一次、取本頁 id 又一次 = 掃兩遍。關鍵字路徑改在下面用 COUNT(*) OVER ()
    //   一次掃描同時拿總數與本頁（books_dev 實測：兩句合計約 360ms → 一句約 160ms）。
    //   沒有關鍵字的瀏覽／篩選走索引、不掃全表，維持原本的 COUNT。
    $total = null;
    if ($joins === '') {
        $stmt = db()->prepare("SELECT COUNT(*) FROM books b$joins$yearJoin WHERE $whereSql");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
    }

    // ══ ★★★ 2026-09-19 第五輪:ORDER BY + LIMIT 會讓最佳化器翻轉執行計畫 ══
    //
    // 同樣的 WHERE、同樣命中 3 筆,只差一個
    // `ORDER BY b.created_at DESC, b.book_id DESC LIMIT 20`:
    //     COUNT(無 ORDER BY)                0.288 s
    //     取 book_id(有 ORDER BY)          4.776 s   ← 差 16 倍
    //     同一句把 ORDER BY 拿掉             0.153 s   ← 證明問題出在 ORDER BY
    //
    // 排序 3 筆不可能花 4.5 秒。EXPLAIN 顯示最佳化器把驅動表從 13.5 MB 的 book_search
    // 換成了 511 MB 的 books(type=ALL rows=50323, Using filesort)——
    // 它以為「照 created_at 掃 books 可以早點湊滿 20 筆」,而符合的只有 3 筆 → 一路掃到底。
    //
    // 【三個候選解的實測(命中 3 筆)】
    //   ① STRAIGHT_JOIN 強制瘦表當驅動表     0.167 s   ← 採用
    //   ② IN 子查詢                         4.793 s
    //   ③ 衍生表先過濾                       5.208 s
    //   ★ ②③ 都沒用,因為最佳化器一樣會翻轉;只有 STRAIGHT_JOIN 是命令而非建議。
    //   ★ 另以命中 447 筆的關鍵字複測 ①:0.388 s(只有 3 筆時「早停」佔不到便宜,
    //     所以一定要用命中多的詞再測一次,否則會高估)。
    //
    // ★ STRAIGHT_JOIN 依 FROM 的書寫順序決定 join 順序 → book_search 必須寫在前面。
    //   只在「有關鍵字且非 deep」時套用;沒有瘦表可 JOIN 時用 hint 沒有意義。
    //   deep=1 那條路仍需 books(search_text 在那),維持原樣、接受慢。
    // ★ 2026-09-28:兩種形狀都要接上 $yearJoin。
    //   STRAIGHT_JOIN 依書寫順序決定 join 順序 → bs(瘦表)→ books → 年份衍生表,
    //   瘦表仍是驅動表,第五輪的結論不受影響。
    // ★★ 2026-12-05 第六輪：正式庫的最佳化器沒有選 10/12 建的窄索引（Asana 1219452076659635）
    //   idx_id_pub_created (book_id, is_published, created_at) 就是為這一句建的（回 books 只讀索引、不讀整列），
    //   開發庫 EXPLAIN 是 key=idx_id_pub_created／Using index；但正式庫 12/5 EXPLAIN 是 key=PRIMARY／Using where
    //   —— 每一本命中的書都回 501MB 的 books 讀一整列，而正式庫 innodb_buffer_pool 只有 128MB。
    //   所以時間跟「命中幾本」成正比（正式庫唯讀實測，同一句、前 20 本相同）：
    //     神 5,967 本  2.0～2.2 s → 0.13～0.27 s      的 18,753 本  3.9～4.5 s → 0.25～0.30 s
    //     a 15,981 本  2.6～3.4 s → 0.12～0.18 s      % 53,857 本  4.8～5.0 s → 0.12～0.21 s
    //     禱告 1,054 本  0.14～0.46 s → 0.14～0.19 s（命中少的本來就快）
    //   「建了索引」不等於「會用它」：統計值不同，兩台選的計畫就不同。這裡用 FORCE INDEX 寫死，不靠統計值。
    //   ★★ 只在「只有關鍵字、沒有其他篩選」時才加。我原本以為帶別的篩選「頂多跟原本一樣」，正式庫一量是錯的：
    //     神＋分類（728 本）  原本 0.15 s → 加了 FORCE INDEX 1.2～1.3 s
    //     的＋分類（3,799 本）原本 0.15 s → 加了 FORCE INDEX 2.8～2.9 s
    //     WHERE 用到索引以外的欄位（category_id）時，被逼著走這支索引再回表，比最佳化器自己挑的計畫慢很多。
    //     作者／出版社／語言／年份／來源這幾種我沒有在正式庫量，所以一律不加、維持原本的計畫。
    //     判斷方式：$where 只剩「已上架」「關鍵字」兩條、而且沒有年份的 JOIN。之後這個函式再加新的篩選條件，
    //     只要是往 $where 加一條，這裡自然就不會套用，不用記得回來改。
    //   ★ 這個索引要是被拿掉，這一句會直接出錯（Key doesn't exist）而不是悄悄變慢：
    //     migration 2026-10-12_idx_id_pub_created.sql 不可以還原。
    if ($joins !== '') {
        $kwOnly   = count($where) === 2 && $yearJoin === '';
        $fromRows = 'book_search bs JOIN books b' . ($kwOnly ? ' FORCE INDEX (idx_id_pub_created)' : '')
                  . ' ON b.book_id = bs.book_id' . $yearJoin;
        $hint     = 'STRAIGHT_JOIN ';
    } else {
        // 無關鍵字的瀏覽/篩選:單表,靠 idx_pub_created (is_published, created_at, book_id)
        //   實測 建索引前 5.004 s → 建索引後 0.0004 s(Using index,filesort 消失)。
        $fromRows = 'books b' . $yearJoin;
        $hint     = '';
    }

    $offset = ($page - 1) * $perPage;
    // 第一段:只取本頁的 book_id(不碰 view)
    //   ORDER BY b.created_at ≡ 原本的 v.created_at(view 第 39 行為 b.created_at 原樣輸出)
    $withTotal = $total === null ? ', COUNT(*) OVER () AS total' : '';
    $stmt = db()->prepare(
        "SELECT {$hint}b.book_id{$withTotal} FROM $fromRows
         WHERE $whereSql
         ORDER BY b.created_at DESC, b.book_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $idRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $ids = array_map(static fn(array $r): int => (int) $r['book_id'], $idRows);
    if ($total === null) {
        if ($idRows) {
            $total = (int) $idRows[0]['total'];
        } else {
            // 沒有結果，或頁數超過最後一頁：這時才補一次 COUNT（第 1 頁沒結果就是 0）
            $total = 0;
            if ($page > 1) {
                $stmt = db()->prepare("SELECT COUNT(*) FROM books b$joins$yearJoin WHERE $whereSql");
                $stmt->execute($params);
                $total = (int) $stmt->fetchColumn();
            }
        }
    }

    // 第二段:用這幾個 id 去 view 取顯示欄位
    $rows = [];
    if ($ids) {
        $ph = [];
        foreach ($ids as $i => $_) {
            $ph[] = ':b' . $i;   // ★ EMULATE_PREPARES=false,參數不可同名,逐一編號
        }
        $stmt = db()->prepare(
            "SELECT v.book_id, v.title, v.subtitle, v.original_title, v.author, v.translator,
                    v.publisher, v.publish_date, v.isbn13, v.cover_url,
                    v.summary_short, v.summary, v.category_id, c.name AS category_name
               FROM v_book_list v
               LEFT JOIN categories c ON c.category_id = v.category_id
              WHERE v.book_id IN (" . implode(',', $ph) . ")"
        );
        foreach ($ids as $i => $id) {
            $stmt->bindValue(':b' . $i, $id, PDO::PARAM_INT);
        }
        $stmt->execute();
        // IN 不保證回傳順序 → 依第一段的 id 順序重排,排序語意才不會被悄悄改掉
        $byId = [];
        foreach ($stmt->fetchAll() as $r) {
            $byId[(int) $r['book_id']] = $r;
        }
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $rows[] = $byId[$id];
            }
        }
        $rows = finish_cards($rows);
    }

    // 篩選標籤(供前端顯示「作者/出版社:XXX 的書」標題)
    $filter = null;
    if ($person > 0) {
        $st = db()->prepare('SELECT name, name_en FROM persons WHERE person_id = :id');
        $st->execute([':id' => $person]);
        if ($row = $st->fetch()) {
            $filter = ['type' => 'person', 'id' => $person,
                       'name' => $row['name'], 'name_en' => $row['name_en']];
        }
    } elseif ($publisher > 0) {
        $st = db()->prepare(
            'SELECT c.name_zh FROM publishers p
             JOIN publishers c ON c.publisher_id = COALESCE(p.canonical_id, p.publisher_id)
             WHERE p.publisher_id = :id');
        $st->execute([':id' => $publisher]);
        if (($nm = $st->fetchColumn()) !== false) {
            $filter = ['type' => 'publisher', 'id' => $publisher, 'name' => $nm];
        }
    }

    json_data([
        'items'    => $rows,
        'total'    => $total,
        'page'     => $page,
        'per_page' => $perPage,
        'pages'    => (int) ceil($total / $perPage),
        'filter'   => $filter,
    ]);
}

/** 卡片欄位共用處理(型別轉換+短摘要後備) */
function finish_cards(array $rows): array
{
    foreach ($rows as &$r) {
        $r['book_id']     = (int) $r['book_id'];
        $r['category_id'] = $r['category_id'] !== null ? (int) $r['category_id'] : null;
        if (isset($r['click_count'])) {
            $r['click_count'] = (int) $r['click_count'];
        }
        if (array_key_exists('summary', $r)) {
            if ($r['summary_short'] === null && $r['summary'] !== null) {
                $r['summary_short'] = mb_substr($r['summary'], 0, 150, 'UTF-8');
            }
            unset($r['summary']);
        }
    }
    return $rows;
}

/** 新進書:依建檔時間新到舊 */
function get_books_latest(): never
{
    $limit = min(20, max(1, (int) ($_GET['limit'] ?? 6)));
    $stmt = db()->prepare(
        "SELECT v.book_id, v.title, v.subtitle, v.author, v.translator, v.publisher,
                v.publish_date, v.cover_url, v.summary_short, v.summary, v.category_id,
                c.name AS category_name
         FROM v_book_list v
         LEFT JOIN categories c ON c.category_id = v.category_id
         WHERE v.is_published = 1
         ORDER BY v.created_at DESC, v.book_id DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    json_data(finish_cards($stmt->fetchAll()));
}

/** 本月熱門:當月(本月 1 日起)點擊數排序;無資料回空陣列,前端自行隱藏區塊 */
function get_books_popular(): never
{
    $limit = min(20, max(1, (int) ($_GET['limit'] ?? 6)));
    $stmt = db()->prepare(
        "SELECT v.book_id, v.title, v.subtitle, v.author, v.translator, v.publisher,
                v.publish_date, v.cover_url, v.summary_short, v.summary, v.category_id,
                c.name AS category_name, COUNT(k.click_id) AS click_count
         FROM book_clicks k
         JOIN v_book_list v ON v.book_id = k.book_id AND v.is_published = 1
         LEFT JOIN categories c ON c.category_id = v.category_id
         WHERE k.clicked_at >= DATE_FORMAT(NOW(), '%Y-%m-01')
         GROUP BY v.book_id, v.title, v.subtitle, v.author, v.translator, v.publisher,
                  v.publish_date, v.cover_url, v.summary_short, v.summary, v.category_id, c.name
         ORDER BY click_count DESC, v.book_id DESC
         LIMIT :limit"
    );
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    json_data(finish_cards($stmt->fetchAll()));
}

/** 點擊回報(sendBeacon 友善:body 為 JSON 字串;失敗一律靜默) */
function post_book_click(int $id): never
{
    $body   = json_decode(file_get_contents('php://input') ?: '', true);
    $body   = is_array($body) ? $body : [];
    $source = preg_replace('/[^a-z_]/', '', (string) ($body['source'] ?? 'list'));
    $source = $source !== '' ? substr($source, 0, 20) : 'list';
    $q      = trim((string) ($body['q'] ?? ''));
    $q      = $q === '' ? null : mb_substr($q, 0, 200, 'UTF-8');
    try {
        $stmt = db()->prepare('INSERT INTO book_clicks (book_id, source, q) VALUES (:id, :src, :q)');
        $stmt->execute([':id' => $id, ':src' => $source, ':q' => $q]);
    } catch (PDOException $e) {
        // 不存在的 book_id(FK 擋下)等情況靜默;遙測失敗不影響前端
    }
    json_data(['ok' => true]);
}

function get_book(int $id): never
{
    // 組資料在 app/lib/book_detail.php（書目頁 book.php 伺服器端輸出共用同一份，內容才不會分岔）
    $book = book_detail($id);
    if ($book === null) {
        json_error('找不到此書', 404);
    }
    json_data($book);
}
// ── M2-3 評分與短評端點（Asana 1218125899210184）────────────────────────

function json_review_error(string $code, string $message, int $status = 400): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => ['code' => $code, 'message' => $message]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function review_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

function review_require_member_and_csrf(array $body, bool $needCsrf = true): array
{
    header_remove('Access-Control-Allow-Origin');
    header('Cache-Control: no-store');
    $m = member_current();
    if (!$m) {
        json_review_error('unauthorized', '請先登入會員', 401);
    }
    if ($needCsrf) {
        $tok = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf'] ?? ''));
        $expected = (string) ($_SESSION['csrf'] ?? '');
        if ($tok === '' || $expected === '' || !hash_equals($expected, $tok)) {
            json_review_error('csrf_invalid', '安全驗證失效，請重新整理頁面後再試', 403);
        }
    }
    return $m;
}

function get_book_reviews(int $bookId): never
{
    header_remove('Access-Control-Allow-Origin');
    header('Cache-Control: no-store');
    $sort = (string) ($_GET['sort'] ?? 'helpful');
    $page = max(1, (int) ($_GET['page'] ?? 1));

    // 僅在已有會員 session cookie 時讀取登入狀態，避免匿名訪客被動產生 session cookie
    $me = null;
    if (isset($_COOKIE[MEMBER_SESSION_NAME])) {
        $m = member_current();
        if ($m) {
            $me = [
                'member_id'  => (int) $m['member_id'],
                'name'       => (string) $m['name'],
                'avatar_url' => $m['avatar_url'] !== null ? (string) $m['avatar_url'] : null,
                'csrf'       => (string) ($_SESSION['csrf'] ?? ''),
            ];
        }
    }

    try {
        $res = review_list_for_book(db(), $bookId, $sort, $page, REVIEW_PER_PAGE, $me ? $me['member_id'] : null);
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '42S02') {
            json_review_error('unavailable', '短評功能尚未啟用', 503);
        }
        throw $e;
    }
    if ($res === null) {
        json_review_error('book_not_found', '找不到此書', 404);
    }
    $res['me'] = $me;
    json_data($res);
}

function get_me_reviews(): never
{
    $m = review_require_member_and_csrf([], false);
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $res = review_list_for_member(db(), (int) $m['member_id'], $page, REVIEW_PER_PAGE);
    $res['csrf'] = (string) ($_SESSION['csrf'] ?? '');
    json_data($res);
}

function post_book_review(int $bookId): never
{
    $body = review_read_json_body();
    $m = review_require_member_and_csrf($body, true);
    $mid = (int) $m['member_id'];
    if (!review_rate_limit($mid, 'write')) {
        json_review_error('rate_limited', '每小時新增或編輯短評次數已達上限，請稍後再試', 429);
    }
    $res = review_create(db(), $bookId, $mid, $body['rating'] ?? null, $body['body'] ?? null);
    if (!$res['ok']) {
        json_review_error($res['code'], $res['message'], $res['status']);
    }
    json_data($res['data'], $res['status']);
}

function put_review(int $reviewId): never
{
    $body = review_read_json_body();
    $m = review_require_member_and_csrf($body, true);
    $mid = (int) $m['member_id'];
    if (!review_rate_limit($mid, 'write')) {
        json_review_error('rate_limited', '每小時新增或編輯短評次數已達上限，請稍後再試', 429);
    }
    $res = review_update(db(), $reviewId, $mid, $body['rating'] ?? null, $body['body'] ?? null);
    if (!$res['ok']) {
        json_review_error($res['code'], $res['message'], $res['status']);
    }
    json_data($res['data'], $res['status']);
}

function delete_review(int $reviewId): never
{
    $body = review_read_json_body();
    $m = review_require_member_and_csrf($body, true);
    $mid = (int) $m['member_id'];
    $res = review_delete(db(), $reviewId, $mid);
    if (!$res['ok']) {
        json_review_error($res['code'], $res['message'], $res['status']);
    }
    json_data($res['data'], $res['status']);
}

function post_review_helpful(int $reviewId): never
{
    $body = review_read_json_body();
    $m = review_require_member_and_csrf($body, true);
    $mid = (int) $m['member_id'];
    if (!review_rate_limit($mid, 'helpful')) {
        json_review_error('rate_limited', '每小時按實用次數已達上限，請稍後再試', 429);
    }
    $res = review_toggle_helpful(db(), $reviewId, $mid);
    if (!$res['ok']) {
        json_review_error($res['code'], $res['message'], $res['status']);
    }
    json_data($res['data'], $res['status']);
}

function post_review_report(int $reviewId): never
{
    $body = review_read_json_body();
    $m = review_require_member_and_csrf($body, true);
    $mid = (int) $m['member_id'];
    if (!review_rate_limit($mid, 'report')) {
        json_review_error('rate_limited', '每小時檢舉次數已達上限，請稍後再試', 429);
    }
    $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';
    $note = array_key_exists('note', $body) && is_string($body['note']) ? $body['note'] : null;
    $r = review_report(db(), $reviewId, $mid, $reason, $note);
    if (!$r['ok']) {
        $map = [
            'not_found'     => [404, '找不到這則短評'],
            'own'           => [403, '不能檢舉自己的短評'],
            'hidden'        => [409, '這則短評目前無法檢舉'],
            'bad_reason'    => [400, '請選擇正確的檢舉原因'],
            'note_too_long' => [400, '補充說明不可超過 200 字'],
        ];
        [$st, $msg] = $map[$r['error'] ?? ''] ?? [400, '無法送出檢舉'];
        json_review_error((string) ($r['error'] ?? 'report_failed'), $msg, $st);
    }
    // 依規格不告訴檢舉人是否觸發自動隱藏或是否重複計數
    json_data(['ok' => true]);
}

// ── M2-2 會員書庫端點（Asana 1218125899197458）────────────────────────────

function json_shelf_error(string $code, string $message, int $status = 400): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => ['code' => $code, 'message' => $message]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function shelf_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

function shelf_require_member(array $body, bool $needCsrf = true): array
{
    header_remove('Access-Control-Allow-Origin');
    header('Cache-Control: no-store');
    $m = member_current();
    if (!$m) {
        json_shelf_error('unauthorized', '請先登入會員', 401);
    }
    if ($needCsrf) {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($origin !== '' && $host !== '' && !in_array($origin, ["https://{$host}", "http://{$host}"], true)) {
            json_shelf_error('origin_invalid', '來源網域不符', 403);
        }
        $tok = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf'] ?? ''));
        $expected = (string) ($_SESSION['csrf'] ?? '');
        if ($tok === '' || $expected === '' || !hash_equals($expected, $tok)) {
            json_shelf_error('csrf_invalid', '安全驗證失效，請重新整理頁面後再試', 403);
        }
    }
    return $m;
}

function shelf_handle_pdo_missing(PDOException $e): never
{
    if ((string) $e->getCode() === '42S02' || (string) $e->getCode() === '42S22') {
        json_shelf_error('unavailable', '書庫功能尚未啟用', 503);
    }
    throw $e;
}

/** GET /api/me/books?state=want|reading|read&page=N */
function get_me_books(): never
{
    $m = shelf_require_member([], false);
    $mid = (int) $m['member_id'];
    $rawState = (string) ($_GET['state'] ?? '');
    if ($rawState !== '' && shelf_valid_state($rawState) === null) {
        json_shelf_error('bad_state', '狀態只能為 want（想讀）、reading（在讀）或 read（已讀）', 400);
    }
    $state = $rawState !== '' ? $rawState : 'want';
    $page = max(1, (int) ($_GET['page'] ?? 1));
    try {
        $res = shelf_list_books(db(), $mid, $state, $page, SHELF_PER_PAGE, true);
        $settings = shelf_get_settings(db(), $mid);
    } catch (PDOException $e) {
        shelf_handle_pdo_missing($e);
    }
    $res['shelf'] = [
        'public'    => $settings ? $settings['public'] : false,
        'indexable' => $settings ? $settings['indexable'] : true,
    ];
    $res['csrf'] = (string) ($_SESSION['csrf'] ?? '');
    json_data($res);
}

/** GET /api/me/books/{id} — 書目頁每次都會問；未登入回 200 {login:false}，且不對匿名訪客寫入 session cookie */
function get_me_book(int $bookId): never
{
    header_remove('Access-Control-Allow-Origin');
    header('Cache-Control: no-store');
    if (!isset($_COOKIE[MEMBER_SESSION_NAME])) {
        json_data(['login' => false, 'state' => null]);
    }
    $m = member_current();
    if (!$m) {
        json_data(['login' => false, 'state' => null]);
    }
    try {
        $state = shelf_get_book_state(db(), (int) $m['member_id'], $bookId);
    } catch (PDOException $e) {
        shelf_handle_pdo_missing($e);
    }
    json_data([
        'login' => true,
        'state' => $state,
        'csrf'  => (string) ($_SESSION['csrf'] ?? ''),
    ]);
}

/** PUT /api/me/books/{id} — {state: want|reading|read} */
function put_me_book(int $bookId): never
{
    $body = shelf_read_json_body();
    $m = shelf_require_member($body, true);
    $mid = (int) $m['member_id'];
    if (!shelf_rate_limit($mid)) {
        json_shelf_error('rate_limited', '每小時變更書庫次數已達上限，請稍後再試', 429);
    }
    try {
        $res = shelf_set_book_state(db(), $mid, $bookId, $body['state'] ?? null);
    } catch (PDOException $e) {
        shelf_handle_pdo_missing($e);
    }
    if (!$res['ok']) {
        json_shelf_error($res['code'], $res['message'], $res['status']);
    }
    json_data($res['data'], $res['status']);
}

/** DELETE /api/me/books/{id} — 移出書庫 */
function delete_me_book(int $bookId): never
{
    $body = shelf_read_json_body();
    $m = shelf_require_member($body, true);
    $mid = (int) $m['member_id'];
    if (!shelf_rate_limit($mid)) {
        json_shelf_error('rate_limited', '每小時變更書庫次數已達上限，請稍後再試', 429);
    }
    try {
        $res = shelf_remove_book(db(), $mid, $bookId);
    } catch (PDOException $e) {
        shelf_handle_pdo_missing($e);
    }
    if (!$res['ok']) {
        json_shelf_error($res['code'], $res['message'], $res['status']);
    }
    json_data($res['data'], $res['status']);
}

/** PUT /api/me/shelf — {public: bool, indexable?: bool} */
function put_me_shelf(): never
{
    $body = shelf_read_json_body();
    $m = shelf_require_member($body, true);
    $mid = (int) $m['member_id'];
    if (!shelf_rate_limit($mid)) {
        json_shelf_error('rate_limited', '每小時變更書庫次數已達上限，請稍後再試', 429);
    }
    $public = $body['public'] ?? null;
    $indexable = array_key_exists('indexable', $body) ? $body['indexable'] : null;
    try {
        $res = shelf_update_settings(db(), $mid, $public, $indexable);
    } catch (PDOException $e) {
        shelf_handle_pdo_missing($e);
    }
    if (!$res['ok']) {
        json_shelf_error($res['code'], $res['message'], $res['status']);
    }
    json_data($res['data'], $res['status']);
}

/** GET /api/members/{member_id}/books?state=...&page=N — 公開書庫（未公開或不存在一律 404） */
function get_member_books(int $memberId): never
{
    $rawState = (string) ($_GET['state'] ?? '');
    if ($rawState !== '' && shelf_valid_state($rawState) === null) {
        json_shelf_error('bad_state', '狀態只能為 want（想讀）、reading（在讀）或 read（已讀）', 400);
    }
    $state = $rawState !== '' ? $rawState : 'want';
    $page = max(1, (int) ($_GET['page'] ?? 1));
    try {
        $view = shelf_public_view(db(), $memberId, $state, $page, SHELF_PER_PAGE);
    } catch (PDOException $e) {
        shelf_handle_pdo_missing($e);
    }
    if ($view === null) {
        json_shelf_error('not_found', '找不到這個書庫', 404);
    }
    json_data($view);
}

/** 檢查同源請求（會員寫入端點共用）。 */
function api_same_origin_ok(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') {
        return false;
    }
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        return in_array(strtolower($origin), ["https://{$host}", "http://{$host}"], true);
    }
    $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '') {
        $refHost = strtolower((string) parse_url($ref, PHP_URL_HOST));
        $refPort = parse_url($ref, PHP_URL_PORT);
        $refFull = $refPort ? "{$refHost}:{$refPort}" : $refHost;
        return $refFull === $host;
    }
    return false;
}

/** GET /api/books/{id}/category-suggestion —— 會員分類建議狀態（Asana 1219954691392791） */
function get_book_category_suggestion(int $bookId): never
{
    header_remove('Access-Control-Allow-Origin');
    header('Cache-Control: no-store');
    header('Vary: Cookie');
    require_once dirname(__DIR__, 2) . '/app/lib/member.php';
    require_once dirname(__DIR__, 2) . '/app/lib/category_suggestions.php';

    $pdo = db();
    if (!cat_suggest_table_exists($pdo)) {
        json_data(['enabled' => false, 'logged_in' => false]);
    }
    $st = $pdo->prepare('SELECT book_id, category_id FROM books WHERE book_id = ? AND is_published = 1');
    $st->execute([$bookId]);
    $book = $st->fetch(PDO::FETCH_ASSOC);
    if (!$book) {
        json_error('找不到此書', 404);
    }

    $member = member_current();
    if ($member === null) {
        json_data([
            'enabled'             => true,
            'logged_in'           => false,
            'current_category_id' => $book['category_id'] !== null ? (int) $book['category_id'] : null,
        ]);
    }

    $pending = cat_suggest_member_pending($pdo, $bookId, (int) $member['member_id']);
    json_data([
        'enabled'             => true,
        'logged_in'           => true,
        'csrf'                => (string) ($_SESSION['csrf'] ?? ''),
        'current_category_id' => $book['category_id'] !== null ? (int) $book['category_id'] : null,
        'pending'             => $pending,
        'categories'          => $pending === null ? cat_suggest_categories($pdo) : [],
    ]);
}

/** POST /api/books/{id}/category-suggestions —— 登入會員送出分類修改建議（Asana 1219954691392791） */
function post_book_category_suggestion(int $bookId): never
{
    header_remove('Access-Control-Allow-Origin');
    header('Cache-Control: no-store');
    header('Vary: Cookie');
    if (!api_same_origin_ok()) {
        json_error('來源驗證失敗，請重新整理頁面後再試', 403);
    }
    require_once dirname(__DIR__, 2) . '/app/lib/member.php';
    require_once dirname(__DIR__, 2) . '/app/lib/category_suggestions.php';

    $member = member_current();
    if ($member === null) {
        json_error('請先登入會員', 401);
    }

    $body = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($body)) {
        json_error('請求格式不對', 400);
    }
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf'] ?? ''));
    if ($csrf === '' || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $csrf)) {
        json_error('頁面安全權杖已過期，請重新整理後再試', 403);
    }

    $pdo = db();
    if (!cat_suggest_table_exists($pdo)) {
        json_error('分類修改建議功能尚未啟用', 503);
    }

    $targetCatId = (int) ($body['suggested_category_id'] ?? 0);
    $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';
    $res = cat_suggest_submit($pdo, $bookId, (int) $member['member_id'], $targetCatId, $reason);
    if (!$res['ok']) {
        $code = match ($res['error']) {
            'not_found'         => 404,
            'duplicate_pending' => 409,
            'rate_limited'      => 429,
            default             => 400,
        };
        json_error((string) ($res['message'] ?? '無法送出建議'), $code);
    }

    json_data([
        'suggestion_id'           => $res['suggestion_id'],
        'suggested_category_id'   => $targetCatId,
        'suggested_category_name' => $res['suggested_category_name'],
        'status'                  => 'pending',
    ], 201);
}
