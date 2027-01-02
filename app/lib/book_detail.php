<?php
declare(strict_types=1);

/**
 * 單本書目的完整資料（API GET /api/books/{id} 與書目頁 book.php 共用）。
 * 2026-10-11 由 public/api/index.php 的 get_book() 抽出（Asana 1219388521666079：書目頁伺服器端輸出書目內容）：
 *   原本書目頁只在 <head> 有 meta，內文靠 JavaScript 呼叫 API 才畫出來 → 不執行 JS 的 AI 爬蟲看到空頁。
 *   兩邊用同一個函式，伺服器輸出與 API 回傳的內容才不會分岔。
 * 找不到（或未上架）回 null。呼叫端要先 require app/lib/db.php。
 */

require_once __DIR__ . '/db.php';

const BUY_PLATFORM_LABELS = ['campus' => '校園書房', 'logos' => '基道 BookFinder',
                             'elim' => '以琳書房', 'grace' => '天恩出版社',
                             'wdbook' => '微讀書城', 'methodist' => '衛理書房',
                             'osb' => '格子外面', 'taosheng' => '道聲',
                             'cclm' => '橄欖華宣',
                             'cosmiccare' => '宇宙光',
                             'mezu' => '真哪噠',
                             'twgbr' => '福音書房',
                             'pctpress' => '教會公報社',
                             // 海外(2026-09 起,一站一版 v1.11.0～v1.16.0)
                             'tiendao' => '天道書樓',      // 香港,v1.11.0
                             'akow' => '麥種傳道會',        // 美國,v1.13.0
                             'bappress' => '浸信會出版社',  // 香港,v1.15.0
                             'rockhouse' => '海天書樓',     // 香港,v1.16.0(先登錄備用)
                             'ustiendao' => '天道北美網路書房',  // 美國,北美購書管道(2026-11)
                             'tecman' => 'Tecman 書房(新加坡)',  // 新加坡,只補幾十本中文書的購書連結(2026-12,tools/tecman_links.php)
                             'ccsg' => '新加坡證主',          // 新加坡,cc-sg.org(2026-12,熊叔叔 12/18「4家都開」;Asana 1221584442428995)
                             'cciusa' => '休士頓證主'];       // 美國,cc-us.org(2026-12,同上「4家都開」;Asana 1221580746915272)

/**
 * 版本列的來源名稱(Asana 1221429119431127,小布 12/12 審 PR #43 建議一):
 * 購書管道來源(tecman、ustiendao…)的版本沒有出版社/日期/版次/裝訂/頁數,主文字會全空,
 * 讀者看不出這列是什麼;主文字空白時改顯示來源名稱。沒登記的來源回原代碼,沒有來源回 null。
 */
function edition_source_label(?string $source): ?string
{
    if ($source === null || $source === '') {
        return null;
    }
    return BUY_PLATFORM_LABELS[$source] ?? $source;
}

/** 版本列主文字(未跳脫的片段陣列);出版社等全空時退回來源名稱。book.php 伺服器輸出用,前端 render() 同一規則。 */
function edition_main_bits(array $ed): array
{
    $bits = array_values(array_filter([
        $ed['publisher_name'] ?? null, $ed['publish_date'] ?? null, $ed['edition_statement'] ?? null,
        $ed['binding'] ?? null, !empty($ed['page_count']) ? $ed['page_count'] . ' 頁' : null,
    ], static fn($v) => $v !== null && $v !== ''));
    if ($bits === []) {
        $label = $ed['source_label'] ?? edition_source_label($ed['source'] ?? null);
        if ($label !== null && $label !== '') {
            $bits = [$label];
        }
    }
    return $bits;
}

const BUY_PLATFORM_ORDER  = ['campus' => 1, '校園書房' => 1, 'logos' => 2, '基道 BookFinder' => 2, '基道' => 2,
                             'elim' => 3, '以琳書房' => 3, 'grace' => 4, '天恩出版社' => 4, '天恩出版社(電子書)' => 5,
                             'wdbook' => 6, '微讀書城' => 6, '微讀書城(簡體)' => 6,
                             'methodist' => 7, '衛理書房' => 7, '衛理書房(簡體)' => 7,
                             'osb' => 8, '格子外面' => 8,
                             'taosheng' => 9, '道聲' => 9,
                             'cclm' => 10, '橄欖華宣' => 10,
                             'cosmiccare' => 11, '宇宙光' => 11,
                             'mezu' => 12, '真哪噠' => 12,
                             'twgbr' => 13, '福音書房' => 13,
                             'pctpress' => 14, '教會公報社' => 14,
                             // 海外站排在台灣站之後(讀者多數在台灣,台灣購書管道優先顯示)
                             'tiendao' => 15, '天道書樓' => 15,
                             // ★ 2026-09-22 補登。麥種(v1.13.0)自上線起就沒登錄過,
                             //   而未登錄者的預設值是 9 → 麥種的購書連結一直被排在
                             //   「道聲」那一格,混在台灣書房中間,與上面那條註解的意圖相反。
                             //   ★ 變體標註的字串要各自登錄:匯入器寫進 links.platform 的是
                             //     「麥種傳道會(正體)」這種**完整字串**,不是代碼;
                             //     少登一種就會落回預設值(天恩(電子書)、微讀書城(簡體)
                             //     早就是這樣處理的)。
                             'akow' => 16, '麥種傳道會' => 16,
                             '麥種傳道會(正體)' => 16, '麥種傳道會(簡體)' => 16,
                             'bappress' => 17, '浸信會出版社' => 17,
                             'rockhouse' => 18, '海天書樓' => 18,
                             'ustiendao' => 19, '天道北美網路書房' => 19,
                             'tecman' => 20, 'Tecman 書房(新加坡)' => 20,
                             'ccsg' => 21, '新加坡證主' => 21,
                             'cciusa' => 22, '休士頓證主' => 22, '休士頓證主(簡體)' => 22, '休士頓證主(電子書)' => 22];

function book_detail(int $id): ?array
{
    // 基底:books 平面欄位 + v_book_list 的關聯優先欄位覆蓋
    $stmt = db()->prepare(
        'SELECT b.*,
                v.author   AS v_author,   v.translator   AS v_translator,
                v.publisher AS v_publisher, v.publish_date AS v_publish_date,
                v.isbn13   AS v_isbn13,   v.cover_url    AS v_cover_url,
                c.code AS category_code, c.name AS category_name
         FROM books b
         JOIN v_book_list v ON v.book_id = b.book_id
         LEFT JOIN categories c ON c.category_id = b.category_id
         WHERE b.book_id = :id AND b.is_published = 1'
    );
    $stmt->execute([':id' => $id]);
    $book = $stmt->fetch();
    if (!$book) {
        return null;
    }

    // 關聯優先欄位覆蓋平面欄位
    foreach (['author', 'translator', 'publisher', 'publish_date', 'isbn13', 'cover_url'] as $f) {
        if ($book['v_' . $f] !== null) {
            $book[$f] = $book['v_' . $f];
        }
        unset($book['v_' . $f]);
    }

    $book['book_id']      = (int) $book['book_id'];
    $book['category_id']  = $book['category_id'] !== null ? (int) $book['category_id'] : null;
    $book['page_count']   = $book['page_count'] !== null ? (int) $book['page_count'] : null;
    $book['is_published'] = (int) $book['is_published'];
    $book['buy_links']    = $book['buy_links'] ? json_decode($book['buy_links'], true) : [];
    $book['extra']        = $book['extra'] ? json_decode($book['extra'], true) : null;

    // 貢獻者(多人多角色,含署名原文)
    $stmt = db()->prepare(
        'SELECT bp.role, bp.role_order, bp.credit_text, p.person_id, p.name, p.name_en
         FROM book_persons bp JOIN persons p ON p.person_id = bp.person_id
         WHERE bp.book_id = :id AND bp.display_hidden = 0   -- 同一位置的其他寫法不顯示（2026-12-18 甲案，Asana 1221186469359288）
         ORDER BY FIELD(bp.role, \'author\',\'editor\',\'translator\',\'illustrator\',
                        \'foreword\',\'advisor\',\'proofreader\',\'contributor\'), bp.role_order'
    );
    $stmt->execute([':id' => $id]);
    $contributors = [];
    foreach ($stmt->fetchAll() as $r) {
        $contributors[$r['role']][] = [
            'person_id'   => (int) $r['person_id'],
            'name'        => $r['name'],
            'name_en'     => $r['name_en'],
            'credit_text' => $r['credit_text'],
        ];
    }
    $book['contributors'] = $contributors ?: null;

    // 版本(含出版者、識別碼、格式/價格);出版者顯示正規社名(canonical),id 也回正規列
    $stmt = db()->prepare(
        'SELECT e.edition_id, e.edition_statement, e.publish_date, e.place_of_publication,
                e.page_count, e.binding, e.dimensions, e.source, e.source_url,
                COALESCE(praw.canonical_id, praw.publisher_id) AS publisher_id,
                pub.name_zh AS publisher_name
         FROM editions e
         LEFT JOIN publishers praw ON praw.publisher_id = e.publisher_id
         LEFT JOIN publishers pub  ON pub.publisher_id  = COALESCE(praw.canonical_id, praw.publisher_id)
         WHERE e.book_id = :id ORDER BY e.publish_date DESC, e.edition_id ASC'
    );
    $stmt->execute([':id' => $id]);
    $editions = $stmt->fetchAll();
    if ($editions) {
        $eids = array_column($editions, 'edition_id');
        $ph = implode(',', array_fill(0, count($eids), '?'));

        $st = db()->prepare("SELECT edition_id, id_type, id_value, note FROM identifiers WHERE edition_id IN ($ph)");
        $st->execute($eids);
        $idsByEd = [];
        foreach ($st->fetchAll() as $r) {
            $idsByEd[$r['edition_id']][] = ['type' => $r['id_type'], 'value' => $r['id_value'], 'note' => $r['note']];
        }

        $st = db()->prepare("SELECT edition_id, media_type, file_format, price, currency, availability FROM formats_prices WHERE edition_id IN ($ph)");
        $st->execute($eids);
        $fpByEd = [];
        foreach ($st->fetchAll() as $r) {
            $fpByEd[$r['edition_id']][] = [
                'media_type' => $r['media_type'], 'file_format' => $r['file_format'],
                'price' => $r['price'] !== null ? (float) $r['price'] : null,
                'currency' => $r['currency'], 'availability' => $r['availability'],
            ];
        }

        foreach ($editions as &$e) {
            $eid = $e['edition_id'];
            $e['edition_id']    = (int) $eid;
            $e['publisher_id']  = $e['publisher_id'] !== null ? (int) $e['publisher_id'] : null;
            $e['page_count']    = $e['page_count'] !== null ? (int) $e['page_count'] : null;
            $e['identifiers']   = $idsByEd[$eid] ?? [];
            $e['formats']     = $fpByEd[$eid] ?? [];
            $e['source_label']  = edition_source_label($e['source'] ?? null);
        }
        unset($e);
    }
    $book['editions'] = $editions;

    // 系列
    $stmt = db()->prepare(
        'SELECT s.series_name, bs.series_number
         FROM book_series bs JOIN series s ON s.series_id = bs.series_id
         WHERE bs.book_id = :id'
    );
    $stmt->execute([':id' => $id]);
    $book['series_list'] = $stmt->fetchAll();

    // 主題分類(多套系統)
    $stmt = db()->prepare(
        'SELECT s.scheme, s.code, s.label
         FROM book_subjects bsub JOIN subjects s ON s.subject_id = bsub.subject_id
         WHERE bsub.book_id = :id ORDER BY bsub.weight DESC'
    );
    $stmt->execute([':id' => $id]);
    $book['subjects'] = $stmt->fetchAll();

    // 連結(作品層 + 版本層)
    $stmt = db()->prepare(
        'SELECT l.link_type, l.platform, l.url, l.note, l.edition_id
         FROM links l
         WHERE l.book_id = :id1
            OR l.edition_id IN (SELECT edition_id FROM editions WHERE book_id = :id2)
         ORDER BY l.link_type, l.link_id'
    );
    $stmt->execute([':id1' => $id, ':id2' => $id]);
    $linkRows = $stmt->fetchAll();

    // 購書連結彙整:links(link_type='buy',正規層)+ books.buy_links(平面後備)
    // URL 去重、平台固定排序;統一格式 {platform, label, url, note},來源增加時只需擴充上方常數
    // 2026-11-26 小芯（Asana 1220919560670331，熊叔叔「三題都照建議」）：購書鈕帶 status
    //   discontinued＝這個版本【所有】格式都是 Discontinued，或連結備註有「[天道北美已下架]」→ 前台不給購買鈕
    //     （小布 11/26：只有部分格式下架＝還買得到，照舊顯示購買鈕；跟 out_of_stock 一樣用「全部」標準）
    //   out_of_stock＝這個版本所有格式都是 OutOfStock → 前台標「缺貨」、連結照留
    //   available＝其他（照舊）。對外 API 一律有值，串接端好判斷。標記字樣只用來判斷，不顯示在備註裡。
    $statusByEd = [];
    foreach ($book['editions'] ?? [] as $ed) {
        $avs = array_map(static fn ($f) => $f['availability'] ?? null, $ed['formats'] ?? []);
        if ($avs && count(array_filter($avs, static fn ($a) => $a === 'Discontinued')) === count($avs)) {
            $statusByEd[$ed['edition_id']] = 'discontinued';
        } elseif ($avs && count(array_filter($avs, static fn ($a) => $a === 'OutOfStock')) === count($avs)) {
            $statusByEd[$ed['edition_id']] = 'out_of_stock';
        }
    }
    $goneMark = '[天道北美已下架]';
    $buy = [];
    $addBuy = static function (?string $platform, string $url, ?string $note = null, ?string $label = null, ?string $status = null) use (&$buy, $goneMark): void {
        $url = trim($url);
        if ($url === '' || isset($buy[$url])) {
            return;
        }
        if ($note !== null && str_contains($note, $goneMark)) {
            $status = 'discontinued';
            $note = trim(str_replace($goneMark, '', $note));
        }
        $buy[$url] = [
            'platform' => $platform,
            'label'    => ($label !== null && $label !== '')
                          ? $label
                          : (BUY_PLATFORM_LABELS[$platform] ?? ($platform !== null && $platform !== '' ? $platform : '購書連結')),
            'url'      => $url,
            'note'     => ($note !== null && $note !== '') ? $note : null,
            'status'   => $status ?? 'available',
        ];
    };
    $others = [];
    foreach ($linkRows as $r) {
        if ($r['link_type'] === 'buy') {
            $addBuy($r['platform'], (string) $r['url'], $r['note'], null,
                    $r['edition_id'] !== null ? ($statusByEd[(int) $r['edition_id']] ?? null) : null);
        } else {
            $others[] = $r;
        }
    }
    foreach ((array) $book['buy_links'] as $l) {
        if (is_string($l)) {
            $addBuy(null, $l);
        } elseif (is_array($l)) {
            $addBuy(isset($l['platform']) ? (string) $l['platform'] : null,
                    (string) ($l['url'] ?? ''),
                    isset($l['note']) ? (string) $l['note'] : null,
                    isset($l['label']) ? (string) $l['label'] : null);
        }
    }
    $buy = array_values($buy);
    // ★ 2026-09-22:預設值由 9 改為 99。
    //   9 是「道聲」的排序值,等於**沒登錄的平台會被靜默插進台灣書房中間**
    //   (麥種自 v1.13.0 上線起就是這樣)。沒登錄代表我們不知道它該排哪,
    //   正確行為是排到最後、讓它顯眼,而不是躲在中間看不出來。
    usort($buy, static fn (array $a, array $b): int =>
        [BUY_PLATFORM_ORDER[$a['platform']] ?? 99, $a['label']]
        <=> [BUY_PLATFORM_ORDER[$b['platform']] ?? 99, $b['label']]);
    $book['buy_links'] = $buy;    // 所有購書來源(校園/基道/未來新增)
    $book['links']     = $others; // 延伸連結(已排除購書,避免與按鈕重複)
    $book['related_editions'] = book_related_editions($id); // 另有簡體／正體版(簡繁互連③,只含後台確認過的)

    return $book;
}

/**
 * 同一本書的另一個文字版本（簡體 ↔ 正體），只回後台判「是同一本的簡繁版」（decision=same）而且還在架上的。
 * 簡繁互連③（Asana 1220314648578598）；對照表 edition_pairs 由 tools/load_edition_pairs.php 載入、/admin/editions.php 確認。
 * 表還沒建（migration 還沒跑）時回空陣列，書目頁照常顯示。
 *
 * @return list<array{book_id:int, title:string, script:string, url:string}>
 */
function book_related_editions(int $id): array
{
    try {
        $stmt = db()->prepare(
            "SELECT p.simp_book_id, p.trad_book_id, o.book_id, o.title
               FROM edition_pairs p
               JOIN books o ON o.book_id = IF(p.simp_book_id = :id1, p.trad_book_id, p.simp_book_id)
              WHERE p.decision = 'same' AND (p.simp_book_id = :id2 OR p.trad_book_id = :id3) AND o.is_published = 1
              ORDER BY o.book_id"
        );
        $stmt->execute([':id1' => $id, ':id2' => $id, ':id3' => $id]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) === 1146) {   // 表不存在
            return [];
        }
        throw $e;
    }
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $oid = (int) $r['book_id'];
        $out[] = [
            'book_id' => $oid,
            'title'   => (string) $r['title'],
            'script'  => $oid === (int) $r['simp_book_id'] ? '簡體' : '正體',
            'url'     => '/book/' . $oid,
        ];
    }
    return $out;
}
