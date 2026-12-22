<?php
declare(strict_types=1);

/**
 * 後台：書目編修共用邏輯（M2-4；Asana 1218124616097280）。
 *
 * - 只改 books 平面欄位與上下架狀態（is_published = 0/1），絕不刪除任何書目列。
 * - 上架／下架異動同步寫入 nonbook_guard_log（與 public/admin/index.php 及 app/lib/publish_lock.php 同一套機制）。
 * - 儲存後同步更新該書的 books.search_key、books.search_text 與 book_search.search_key，讓前台搜尋立即反映。
 */

const ADMIN_BOOK_EDIT_FIELDS = [
    'title', 'subtitle', 'author', 'translator', 'publisher',
    'publish_date', 'category_id', 'language', 'keywords', 'summary', 'is_published',
];

const ADMIN_BOOK_DELIST_REASONS = [
    '後台書目編修下架',
    '一般書籍（非屬靈）',
    '套組／合輯（非單本）',
    '非書籍',
    '重複或錯誤書目',
    '其他',
];

const ADMIN_BOOK_SEARCH_KEY_MAX = 1500;
const ADMIN_BOOK_SUMMARY_SEARCH_MAX = 2000;

/**
 * 從編號或書目網址取出 book_id（與 public/admin/index.php 的 parse_book_ids 同規則，避免誤抓網址主機數字）。
 */
function admin_book_parse_id(string $raw): int
{
    $s = trim($raw);
    if ($s === '') {
        return 0;
    }
    if (preg_match('/^\d{1,9}$/', $s)) {
        return (int) $s;
    }
    if (preg_match('#/book/(\d{1,9})(?:\D|$)#', $s, $m) || preg_match('#[?&]id=(\d{1,9})(?:\D|$)#', $s, $m)) {
        return (int) $m[1];
    }
    return 0;
}

/** 跳脫 LIKE 萬用字元（%、_、\）。 */
function admin_book_like_escape(string $s): string
{
    return addcslashes($s, '\\%_');
}

/** 驗證出版日（空值、YYYY、YYYY-MM 或 YYYY-MM-DD 真實日期）。 */
function admin_book_valid_publish_date(string $s): bool
{
    if ($s === '') {
        return true;
    }
    if (preg_match('/^(\d{4})$/', $s, $m)) {
        $y = (int) $m[1];
        return $y >= 1800 && $y <= 2100;
    }
    if (preg_match('/^(\d{4})-(\d{2})$/', $s, $m)) {
        $y = (int) $m[1];
        $mo = (int) $m[2];
        return $y >= 1800 && $y <= 2100 && $mo >= 1 && $mo <= 12;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        return $y >= 1800 && $y <= 2100 && checkdate($mo, $d, $y);
    }
    return false;
}

/**
 * 驗證並正規化後台書目編修表單資料。
 *
 * @param array<string,mixed> $input
 * @param list<int> $validCategoryIds
 * @return array{0: array<string,mixed>, 1: list<string>} [$clean, $errors]
 */
function admin_book_validate_fields(array $input, array $validCategoryIds): array
{
    $str = static fn (string $k): string => is_string($input[$k] ?? null) ? trim($input[$k]) : '';
    $errors = [];

    $title = $str('title');
    if ($title === '') {
        $errors[] = '書名為必填欄位。';
    } elseif (mb_strlen($title, 'UTF-8') > 255) {
        $errors[] = '書名不可超過 255 字。';
    }

    $optLimits = [
        'subtitle'   => ['副書名', 255],
        'author'     => ['作者', 255],
        'translator' => ['譯者', 255],
        'publisher'  => ['出版社', 100],
        'language'   => ['語言', 50],
        'keywords'   => ['關鍵字', 500],
        'summary'    => ['書介', 10000],
    ];
    $clean = ['title' => $title];
    foreach ($optLimits as $key => [$label, $max]) {
        $v = $str($key);
        if ($v !== '' && mb_strlen($v, 'UTF-8') > $max) {
            $errors[] = "{$label}不可超過 {$max} 字。";
        }
        $clean[$key] = $v === '' ? null : $v;
    }

    $pubDate = $str('publish_date');
    if (!admin_book_valid_publish_date($pubDate)) {
        $errors[] = '出版日格式需為 YYYY、YYYY-MM 或 YYYY-MM-DD（有效日期），或留空。';
    }
    $clean['publish_date'] = $pubDate === '' ? null : $pubDate;

    $catRaw = $str('category_id');
    if ($catRaw === '') {
        $clean['category_id'] = null;
    } elseif (!preg_match('/^\d+$/', $catRaw) || !in_array((int) $catRaw, $validCategoryIds, true)) {
        $errors[] = '選擇的主分類不存在。';
        $clean['category_id'] = null;
    } else {
        $clean['category_id'] = (int) $catRaw;
    }

    $pubRaw = is_int($input['is_published'] ?? null)
        ? (string) $input['is_published']
        : $str('is_published');
    if ($pubRaw !== '0' && $pubRaw !== '1') {
        $errors[] = '上下架狀態只能為上架（1）或下架（0）。';
        $clean['is_published'] = 1;
    } else {
        $clean['is_published'] = (int) $pubRaw;
    }

    return [$clean, $errors];
}

/**
 * 比對編輯前後有哪些欄位真的異動（供日誌與避免無意義寫入）。
 *
 * @param array<string,mixed> $before
 * @param array<string,mixed> $after
 * @return list<string>
 */
function admin_book_diff_fields(array $before, array $after): array
{
    $changed = [];
    foreach (ADMIN_BOOK_EDIT_FIELDS as $k) {
        $old = $before[$k] ?? null;
        $new = $after[$k] ?? null;
        if ($k === 'is_published') {
            if ((int) $old !== (int) $new) {
                $changed[] = $k;
            }
            continue;
        }
        if ($k === 'category_id') {
            $o = ($old === null || $old === '') ? null : (int) $old;
            $n = ($new === null || $new === '') ? null : (int) $new;
            if ($o !== $n) {
                $changed[] = $k;
            }
            continue;
        }
        $o = ($old === null || $old === '') ? null : (string) $old;
        $n = ($new === null || $new === '') ? null : (string) $new;
        if ($o !== $n) {
            $changed[] = $k;
        }
    }
    return $changed;
}

/**
 * 組合單書搜尋索引字串（對應 tools/build_search_text.php 結構）。
 *
 * @param array<string,mixed> $book
 * @return array{0: string, 1: string} [$searchKey, $searchText]
 */
function admin_book_build_search_fields(
    array $book,
    string $persons = '',
    string $publishers = '',
    string $identifiers = ''
): array {
    $parts = [];
    foreach (['title', 'subtitle', 'original_title', 'author', 'translator', 'publisher', 'series', 'keywords', 'isbn13', 'isbn10'] as $col) {
        $v = trim((string) ($book[$col] ?? ''));
        if ($v !== '') {
            $parts[] = $v;
        }
    }
    foreach ([$persons, $publishers, $identifiers] as $extra) {
        $v = trim($extra);
        if ($v !== '') {
            $parts[] = $v;
        }
    }
    $searchKey = mb_substr(implode(' ', $parts), 0, ADMIN_BOOK_SEARCH_KEY_MAX, 'UTF-8');
    $summary = trim((string) ($book['summary'] ?? ''));
    if ($summary !== '') {
        $summary = mb_substr($summary, 0, ADMIN_BOOK_SUMMARY_SEARCH_MAX, 'UTF-8');
        $searchText = trim($searchKey . "\n\n" . $summary);
    } else {
        $searchText = $searchKey;
    }
    return [$searchKey, $searchText];
}

/** 檢查資料表是否存在。 */
function admin_book_has_table(PDO $pdo, string $table): bool
{
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
    );
    $st->execute([':t' => $table]);
    return (bool) $st->fetchColumn();
}

/** 載入全部主分類清單（供下拉與驗證共用）。 */
function admin_book_categories(PDO $pdo): array
{
    return $pdo->query('SELECT category_id, code, name FROM categories ORDER BY sort_order, category_id')
        ->fetchAll(PDO::FETCH_ASSOC);
}

/** 搜尋書目列表（支援書目編號、/book/ID 網址、書名、作者、出版社、ISBN）。 */
function admin_book_search(PDO $pdo, string $q, string $status, int $page, int $pageSize): array
{
    $q = trim($q);
    $conds = [];
    $params = [];

    if ($status === 'published') {
        $conds[] = 'b.is_published = 1';
    } elseif ($status === 'unpublished') {
        $conds[] = 'b.is_published = 0';
    }

    if ($q !== '') {
        $parsedId = admin_book_parse_id($q);
        if ($parsedId > 0 && (preg_match('/^\d{1,9}$/', $q) || str_contains($q, '/book/') || str_contains($q, 'id='))) {
            $conds[] = 'b.book_id = :bid';
            $params[':bid'] = $parsedId;
        } else {
            $like = '%' . admin_book_like_escape($q) . '%';
            $conds[] = "(b.title LIKE :q1 ESCAPE '\\\\' OR b.author LIKE :q2 ESCAPE '\\\\' OR b.publisher LIKE :q3 ESCAPE '\\\\' OR b.isbn13 LIKE :q4 ESCAPE '\\\\' OR b.isbn10 LIKE :q5 ESCAPE '\\\\')";
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
        }
    }

    $where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';
    $cntSt = $pdo->prepare("SELECT COUNT(*) FROM books b {$where}");
    $cntSt->execute($params);
    $total = (int) $cntSt->fetchColumn();

    $pages = max(1, (int) ceil($total / max(1, $pageSize)));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * $pageSize;

    $sql = "SELECT b.book_id, b.title, b.author, b.publisher, b.publish_date, b.isbn13,
                   b.category_id, c.name AS category_name, b.source, b.is_published, b.updated_at
              FROM books b
              LEFT JOIN categories c ON c.category_id = b.category_id
              {$where}
             ORDER BY b.updated_at DESC, b.book_id DESC
             LIMIT " . (int) $pageSize . ' OFFSET ' . (int) $offset;
    $st = $pdo->prepare($sql);
    $st->execute($params);

    return [
        'total' => $total,
        'page'  => $page,
        'pages' => $pages,
        'rows'  => $st->fetchAll(PDO::FETCH_ASSOC),
    ];
}

/** 載入單本書完整編修資料。 */
function admin_book_load(PDO $pdo, int $bookId): ?array
{
    if ($bookId <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT b.book_id, b.title, b.subtitle, b.original_title, b.author, b.translator,
                b.publisher, b.publish_date, b.isbn13, b.isbn10, b.category_id, b.language,
                b.series, b.keywords, b.summary, b.source, b.is_published, b.created_at, b.updated_at,
                c.name AS category_name
           FROM books b
           LEFT JOIN categories c ON c.category_id = b.category_id
          WHERE b.book_id = :id'
    );
    $st->execute([':id' => $bookId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * 同步上下架異動到 nonbook_guard_log（與 public/admin/index.php 及 publish_lock.php 對齊）。
 */
function admin_book_sync_publish_log(PDO $pdo, int $bookId, int $newPub, string $title, ?string $source, string $reason, string $me): void
{
    if (!admin_book_has_table($pdo, 'nonbook_guard_log')) {
        return;
    }
    $action = $newPub === 1 ? 'restored' : 'confirmed';
    $word = mb_substr(trim($reason) !== '' ? trim($reason) : ($newPub === 1 ? '後台書目編修上架' : '後台書目編修下架'), 0, 20, 'UTF-8');

    $orig = $pdo->prepare(
        "SELECT log_id, tier, word, title_snapshot, source FROM nonbook_guard_log
          WHERE book_id = :id AND action IN ('hidden','flagged') ORDER BY log_id LIMIT 1 FOR UPDATE"
    );
    $orig->execute([':id' => $bookId]);
    $o = $orig->fetch(PDO::FETCH_ASSOC);

    if ($o) {
        $pdo->prepare(
            'INSERT INTO nonbook_guard_log (book_id, tier, word, action, title_snapshot, source, reviewed_at, reviewed_by)
             VALUES (:id, :tier, :word, :action, :title, :src, NOW(), :by)
             ON DUPLICATE KEY UPDATE reviewed_at = NOW(), reviewed_by = VALUES(reviewed_by)'
        )->execute([
            ':id' => $bookId, ':tier' => $o['tier'], ':word' => $o['word'], ':action' => $action,
            ':title' => $o['title_snapshot'], ':src' => $o['source'], ':by' => $me,
        ]);
        $pdo->prepare('UPDATE nonbook_guard_log SET reviewed_at = NOW(), reviewed_by = :by WHERE log_id = :lid')
            ->execute([':by' => $me, ':lid' => $o['log_id']]);
        return;
    }

    $ins = $pdo->prepare(
        "INSERT INTO nonbook_guard_log (book_id, tier, word, action, title_snapshot, source, reviewed_at, reviewed_by)
         VALUES (:id, 'M', :word, :action, :title, :src, NOW(), :by)
         ON DUPLICATE KEY UPDATE reviewed_at = NOW(), reviewed_by = VALUES(reviewed_by)"
    );
    foreach (['hidden', $action] as $act) {
        $ins->execute([
            ':id' => $bookId, ':word' => $word, ':action' => $act,
            ':title' => mb_substr($title, 0, 500, 'UTF-8'), ':src' => $source, ':by' => $me,
        ]);
    }
}

/** 同步單書的 books.search_key、books.search_text 與 book_search.search_key。 */
function admin_book_sync_search(PDO $pdo, int $bookId, array $mergedBook): void
{
    $persons = '';
    if (admin_book_has_table($pdo, 'book_persons') && admin_book_has_table($pdo, 'persons')) {
        $st = $pdo->prepare(
            "SELECT GROUP_CONCAT(DISTINCT CONCAT_WS(' ', p.name, p.name_en) SEPARATOR ' ')
               FROM book_persons bp JOIN persons p ON p.person_id = bp.person_id
              WHERE bp.book_id = :id"
        );
        $st->execute([':id' => $bookId]);
        $persons = (string) ($st->fetchColumn() ?: '');
    }

    $publishers = '';
    if (admin_book_has_table($pdo, 'editions') && admin_book_has_table($pdo, 'publishers')) {
        $st = $pdo->prepare(
            "SELECT GROUP_CONCAT(DISTINCT CONCAT_WS(' ', cano.name_zh, cano.name_en) SEPARATOR ' ')
               FROM editions e
               JOIN publishers pub ON pub.publisher_id = e.publisher_id
               JOIN publishers cano ON cano.publisher_id = COALESCE(pub.canonical_id, pub.publisher_id)
              WHERE e.book_id = :id"
        );
        $st->execute([':id' => $bookId]);
        $publishers = (string) ($st->fetchColumn() ?: '');
    }

    $identifiers = '';
    if (admin_book_has_table($pdo, 'editions') && admin_book_has_table($pdo, 'identifiers')) {
        $st = $pdo->prepare(
            "SELECT GROUP_CONCAT(DISTINCT i.id_value SEPARATOR ' ')
               FROM editions e JOIN identifiers i ON i.edition_id = e.edition_id
              WHERE e.book_id = :id"
        );
        $st->execute([':id' => $bookId]);
        $identifiers = (string) ($st->fetchColumn() ?: '');
    }

    [$searchKey, $searchText] = admin_book_build_search_fields($mergedBook, $persons, $publishers, $identifiers);

    $pdo->prepare('UPDATE books SET search_key = :sk, search_text = :st WHERE book_id = :id')
        ->execute([':sk' => $searchKey, ':st' => $searchText, ':id' => $bookId]);

    if (admin_book_has_table($pdo, 'book_search')) {
        $pdo->prepare(
            'INSERT INTO book_search (book_id, search_key) VALUES (:id, :sk)
             ON DUPLICATE KEY UPDATE search_key = VALUES(search_key)'
        )->execute([':id' => $bookId, ':sk' => $searchKey]);
    }
}

/**
 * 交易式儲存書目編修結果。回傳 null 表示成功，回傳字串表示失敗原因。
 *
 * @param array<string,mixed> $clean 已經由 admin_book_validate_fields 驗證的欄位
 * @param list<string>|null $changedOut 若提供則帶出實際異動欄位清單
 */
function admin_book_save(
    PDO $pdo,
    int $bookId,
    array $clean,
    string $me,
    ?string $seenUpdatedAt = null,
    string $reason = '',
    ?array &$changedOut = null
): ?string {
    $changedOut = [];
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare(
            'SELECT book_id, title, subtitle, original_title, author, translator, publisher,
                    publish_date, isbn13, isbn10, category_id, language, series, keywords, summary, source,
                    is_published, updated_at
               FROM books WHERE book_id = :id FOR UPDATE'
        );
        $st->execute([':id' => $bookId]);
        $cur = $st->fetch(PDO::FETCH_ASSOC);
        if (!$cur) {
            $pdo->rollBack();
            return "找不到第 {$bookId} 本書目。";
        }
        if ($seenUpdatedAt !== null && $seenUpdatedAt !== '' && (string) $cur['updated_at'] !== $seenUpdatedAt) {
            $pdo->rollBack();
            return '這本書在您編輯期間已被更新，請重新載入確認最新內容後再儲存。';
        }

        $changed = admin_book_diff_fields($cur, $clean);
        $changedOut = $changed;
        if ($changed === []) {
            $pdo->rollBack();
            return null;
        }

        $pdo->prepare(
            'UPDATE books
                SET title = :title,
                    subtitle = :subtitle,
                    author = :author,
                    translator = :translator,
                    publisher = :publisher,
                    publish_date = :publish_date,
                    category_id = :category_id,
                    language = :language,
                    keywords = :keywords,
                    summary = :summary,
                    is_published = :is_published
              WHERE book_id = :id'
        )->execute([
            ':title'        => $clean['title'],
            ':subtitle'     => $clean['subtitle'],
            ':author'       => $clean['author'],
            ':translator'   => $clean['translator'],
            ':publisher'    => $clean['publisher'],
            ':publish_date' => $clean['publish_date'],
            ':category_id'  => $clean['category_id'],
            ':language'     => $clean['language'],
            ':keywords'     => $clean['keywords'],
            ':summary'      => $clean['summary'],
            ':is_published' => (int) $clean['is_published'],
            ':id'           => $bookId,
        ]);

        if ((int) $cur['is_published'] !== (int) $clean['is_published']) {
            admin_book_sync_publish_log(
                $pdo,
                $bookId,
                (int) $clean['is_published'],
                (string) $clean['title'],
                $cur['source'] !== null ? (string) $cur['source'] : null,
                $reason,
                $me
            );
        }

        $merged = array_merge($cur, $clean);
        admin_book_sync_search($pdo, $bookId, $merged);

        $pdo->commit();
        error_log(sprintf(
            '[admin/books] book_id=%d by=%s changed=%s is_published=%d',
            $bookId,
            $me,
            implode(',', $changed),
            (int) $clean['is_published']
        ));
        return null;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[admin/books] save failed book_id=' . $bookId . ' err=' . $e->getMessage());
        return '儲存失敗，請稍後再試或查看伺服器日誌。';
    }
}
