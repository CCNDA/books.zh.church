<?php
declare(strict_types=1);

/**
 * 會員補充建檔與書目異常回報＋後台審核（M2-5；Asana 1221810890524224）。
 *
 * 功能範圍：
 *   - 兩種提報類型：new_book（補充新書建檔）、book_issue（書目異常回報）
 *   - 嚴格白名單欄位驗證（型別、必填、長度上限、ISBN 清理與格式檢查、URL 僅允許 http/https）
 *   - 防重複待審（同會員同書同異常類型、同會員同新書／同 ISBN；新書 ISBN 已在庫中則提醒改用異常回報）
 *   - 灌水防呆：檔案鎖滑動視窗限流（每小時 10 筆）＋ 待審上限（每人同時最多 20 筆待審）
 *   - 後台審核狀態機：僅 pending 可核准或駁回，寫入 reviewed_by / reviewed_at / review_note；
 *     駁回必填原因；new_book 核准可選擇於 books 建立 is_published = 0 之未公開草稿（絕不自動公開）
 *   - 相容 MariaDB／MySQL 與 SQLite :memory:（供 tools/test_user_submissions.php 離線單元測試）
 */

const SUBMISSION_TYPES = [
    'new_book'   => '補充新書建檔',
    'book_issue' => '書目異常回報',
];

const SUBMISSION_STATUSES = [
    'pending'  => '待審核',
    'approved' => '已核准',
    'rejected' => '已駁回',
];

const SUBMISSION_ISSUE_TYPES = [
    'wrong_info'  => '書目資料錯誤（書名／作者／出版社／ISBN 等）',
    'broken_link' => '購書或延伸連結失效／錯誤',
    'duplicate'   => '重複書目',
    'non_book'    => '非書籍商品或不宜收錄',
    'cover_issue' => '封面圖片錯誤或無法顯示',
    'other'       => '其他異常',
];

const SUBMISSION_ISSUE_FIELDS = [
    '書名',
    '作者或譯者',
    '出版社',
    '出版日期',
    'ISBN',
    '購書或延伸連結',
    '封面圖片',
    '分類或主題',
    '簡介或版本資訊',
    '其他',
];

const SUBMISSION_LANGUAGES = [
    '繁體中文',
    '簡體中文',
    '英文',
    '中英對照',
    '其他',
];

const SUBMISSION_BINDINGS = [
    '平裝',
    '精裝',
    '電子書',
    '其他',
];

const SUBMISSION_PER_PAGE    = 20;
const SUBMISSION_RATE_WINDOW = 3600;
const SUBMISSION_RATE_LIMIT  = 10;
const SUBMISSION_MAX_PENDING = 20;

/** 取得目前台北時間（Y-m-d H:i:s），避免 MariaDB／SQLite 時區不一致。 */
function submission_now_taipei(?int $ts = null): string
{
    $dt = new DateTimeImmutable('@' . ($ts ?? time()));
    return $dt->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s');
}

function submission_is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function submission_lock_suffix(PDO $pdo): string
{
    return submission_is_mysql($pdo) ? ' FOR UPDATE' : '';
}

function submission_table_exists(PDO $pdo, string $table = 'user_submissions'): bool
{
    if (submission_is_mysql($pdo)) {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
        );
        $st->execute([':t' => $table]);
        return (bool) $st->fetchColumn();
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('table','view') AND name = :t");
    $st->execute([':t' => $table]);
    return (bool) $st->fetchColumn();
}

/** 從書目編號或書目頁網址（/book/123 或 ?id=123）取出正整數 book_id，失敗回 0。 */
function submission_parse_book_ref(mixed $raw): int
{
    if (is_int($raw)) {
        return $raw > 0 ? $raw : 0;
    }
    if (!is_string($raw)) {
        return 0;
    }
    $s = trim($raw);
    if (preg_match('/^\d{1,9}$/', $s)) {
        return (int) $s;
    }
    if (preg_match('#/book/(\d{1,9})(?:\D|$)#', $s, $m) || preg_match('#[?&](?:book_id|id)=(\d{1,9})(?:\D|$)#', $s, $m)) {
        return (int) $m[1];
    }
    return 0;
}

/** 清理文字輸入：移除 NUL 與控制字元（保留換行），正規化換行並去頭尾空白。 */
function submission_clean_text(mixed $v, bool $multiline = false): string
{
    if (!is_string($v)) {
        return '';
    }
    $s = str_replace(["\r\n", "\r"], "\n", $v);
    if ($multiline) {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    } else {
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    }
    return trim($s);
}

/**
 * 嚴格檢查網址：僅允許 http:// 或 https://，必須有合法網域主機名，禁空白、引號、角括號與 userinfo。
 *
 * @return array{ok:bool,url:?string,message:?string}
 */
function submission_clean_url(mixed $v, int $maxLen = 500): array
{
    if ($v === null || $v === '') {
        return ['ok' => true, 'url' => null, 'message' => null];
    }
    if (!is_string($v)) {
        return ['ok' => false, 'url' => null, 'message' => '網址格式不正確'];
    }
    $u = trim($v);
    if ($u === '') {
        return ['ok' => true, 'url' => null, 'message' => null];
    }
    if (strlen($u) > $maxLen) {
        return ['ok' => false, 'url' => null, 'message' => "網址長度不可超過 {$maxLen} 字元"];
    }
    if (preg_match('/[\x00-\x20\x7F<>"\'`\\\\]/', $u)) {
        return ['ok' => false, 'url' => null, 'message' => '網址不可包含空白或非法字元'];
    }
    if (!preg_match('#^https?://#i', $u)) {
        return ['ok' => false, 'url' => null, 'message' => '網址僅允許 http:// 或 https:// 開頭'];
    }
    $parts = parse_url($u);
    if (!is_array($parts)) {
        return ['ok' => false, 'url' => null, 'message' => '網址格式不正確'];
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return ['ok' => false, 'url' => null, 'message' => '網址僅允許 http:// 或 https:// 開頭'];
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return ['ok' => false, 'url' => null, 'message' => '網址不可包含帳號或密碼資訊'];
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
        || filter_var($host, FILTER_VALIDATE_IP) !== false
        || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host)) {
        return ['ok' => false, 'url' => null, 'message' => '網址必須包含有效的公開網域名稱'];
    }
    return ['ok' => true, 'url' => $u, 'message' => null];
}

/**
 * ISBN 清理與格式驗證：去除連字號與空白後，須為合法 ISBN-13（978/979 開頭 13 碼，驗 mod 10 檢查碼）
 * 或 ISBN-10（10 碼，末碼可為 X，驗 mod 11 檢查碼，X=10）。
 *
 * @return array{ok:bool,isbn:?string,isbn13:?string,isbn10:?string,message:?string}
 */
function submission_clean_isbn(mixed $v): array
{
    if ($v === null || $v === '') {
        return ['ok' => true, 'isbn' => null, 'isbn13' => null, 'isbn10' => null, 'message' => null];
    }
    if (!is_string($v)) {
        return ['ok' => false, 'isbn' => null, 'isbn13' => null, 'isbn10' => null, 'message' => 'ISBN 格式不正確'];
    }
    $raw = trim($v);
    if ($raw === '') {
        return ['ok' => true, 'isbn' => null, 'isbn13' => null, 'isbn10' => null, 'message' => null];
    }
    // 僅移除常見分隔符（半全形空白與連字號）；若有其他非法字元直接退回
    $cleaned = strtoupper(preg_replace('/[\s\-\x{2010}-\x{2015}\x{FF0D}\x{3000}]+/u', '', $raw) ?? '');
    if (preg_match('/^97[89]\d{10}$/', $cleaned)) {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $cleaned[$i] * ($i % 2 ? 3 : 1);
        }
        $check = (10 - ($sum % 10)) % 10;
        if ((int) $cleaned[12] !== $check) {
            return ['ok' => false, 'isbn' => null, 'isbn13' => null, 'isbn10' => null, 'message' => 'ISBN 檢查碼不正確'];
        }
        return ['ok' => true, 'isbn' => $cleaned, 'isbn13' => $cleaned, 'isbn10' => null, 'message' => null];
    }
    if (preg_match('/^\d{9}[\dX]$/', $cleaned)) {
        $sum10 = 0;
        for ($i = 0; $i < 10; $i++) {
            $digit = $cleaned[$i] === 'X' ? 10 : (int) $cleaned[$i];
            $sum10 += $digit * (10 - $i);
        }
        if ($sum10 % 11 !== 0) {
            return ['ok' => false, 'isbn' => null, 'isbn13' => null, 'isbn10' => null, 'message' => 'ISBN 檢查碼不正確'];
        }
        $core = '978' . substr($cleaned, 0, 9);
        $sum13 = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum13 += (int) $core[$i] * ($i % 2 ? 3 : 1);
        }
        $isbn13 = $core . ((10 - ($sum13 % 10)) % 10);
        return ['ok' => true, 'isbn' => $cleaned, 'isbn13' => $isbn13, 'isbn10' => $cleaned, 'message' => null];
    }
    return [
        'ok'      => false,
        'isbn'    => null,
        'isbn13'  => null,
        'isbn10'  => null,
        'message' => 'ISBN 須為 13 碼（978／979 開頭）或 10 碼數字（可含連字號）',
    ];
}

/** 驗證出版日期格式：允許空值、YYYY、YYYY-MM、YYYY-MM-DD（年份 1800–2100）。 */
function submission_clean_pubdate(mixed $v): array
{
    if ($v === null || $v === '') {
        return ['ok' => true, 'value' => null, 'message' => null];
    }
    if (!is_string($v)) {
        return ['ok' => false, 'value' => null, 'message' => '出版日期格式不正確'];
    }
    $s = trim(str_replace('/', '-', $v));
    if ($s === '') {
        return ['ok' => true, 'value' => null, 'message' => null];
    }
    if (preg_match('/^(\d{4})$/', $s, $m)) {
        $y = (int) $m[1];
        if ($y < 1800 || $y > 2100) {
            return ['ok' => false, 'value' => null, 'message' => '出版年份需介於 1800 至 2100'];
        }
        return ['ok' => true, 'value' => $m[1], 'message' => null];
    }
    if (preg_match('/^(\d{4})-(\d{1,2})$/', $s, $m)) {
        $y = (int) $m[1];
        $mo = (int) $m[2];
        if ($y < 1800 || $y > 2100 || $mo < 1 || $mo > 12) {
            return ['ok' => false, 'value' => null, 'message' => '出版日期格式需為 YYYY、YYYY-MM 或 YYYY-MM-DD'];
        }
        return ['ok' => true, 'value' => sprintf('%04d-%02d', $y, $mo), 'message' => null];
    }
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m)) {
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        if ($y < 1800 || $y > 2100 || !checkdate($mo, $d, $y)) {
            return ['ok' => false, 'value' => null, 'message' => '出版日期不是有效的日曆日期'];
        }
        return ['ok' => true, 'value' => sprintf('%04d-%02d-%02d', $y, $mo, $d), 'message' => null];
    }
    return ['ok' => false, 'value' => null, 'message' => '出版日期格式需為 YYYY、YYYY-MM 或 YYYY-MM-DD'];
}

/** 標題／作者去重比對鍵（轉小寫、去空白與標點）。 */
function submission_norm_key(string $s): string
{
    $s = preg_replace('/[\s\p{P}\p{S}]+/u', '', $s) ?? $s;
    return mb_strtolower($s, 'UTF-8');
}

/**
 * 嚴格白名單驗證並清理提報內容。
 * 未知欄位一律忽略不入庫。
 *
 * @return array{ok:bool,code?:string,message?:string,payload?:array<string,mixed>}
 */
function submission_validate_payload(string $type, array $input): array
{
    if (!isset(SUBMISSION_TYPES[$type])) {
        return ['ok' => false, 'code' => 'bad_type', 'message' => '不支援的提報類型'];
    }

    if ($type === 'new_book') {
        $title = submission_clean_text($input['title'] ?? '');
        if ($title === '') {
            return ['ok' => false, 'code' => 'missing_title', 'message' => '請填寫書名'];
        }
        if (mb_strlen($title, 'UTF-8') > 255) {
            return ['ok' => false, 'code' => 'title_too_long', 'message' => '書名不可超過 255 字'];
        }

        $author = submission_clean_text($input['author'] ?? '');
        if ($author === '') {
            return ['ok' => false, 'code' => 'missing_author', 'message' => '請填寫作者'];
        }
        if (mb_strlen($author, 'UTF-8') > 200) {
            return ['ok' => false, 'code' => 'author_too_long', 'message' => '作者不可超過 200 字'];
        }

        $publisher = submission_clean_text($input['publisher'] ?? '');
        if ($publisher === '') {
            return ['ok' => false, 'code' => 'missing_publisher', 'message' => '請填寫出版社'];
        }
        if (mb_strlen($publisher, 'UTF-8') > 150) {
            return ['ok' => false, 'code' => 'publisher_too_long', 'message' => '出版社不可超過 150 字'];
        }

        $subtitle = submission_clean_text($input['subtitle'] ?? '');
        if (mb_strlen($subtitle, 'UTF-8') > 255) {
            return ['ok' => false, 'code' => 'subtitle_too_long', 'message' => '副書名不可超過 255 字'];
        }

        $originalTitle = submission_clean_text($input['original_title'] ?? '');
        if (mb_strlen($originalTitle, 'UTF-8') > 255) {
            return ['ok' => false, 'code' => 'original_title_too_long', 'message' => '原文書名不可超過 255 字'];
        }

        $translator = submission_clean_text($input['translator'] ?? '');
        if (mb_strlen($translator, 'UTF-8') > 200) {
            return ['ok' => false, 'code' => 'translator_too_long', 'message' => '譯者不可超過 200 字'];
        }

        $pdRes = submission_clean_pubdate($input['publish_date'] ?? null);
        if (!$pdRes['ok']) {
            return ['ok' => false, 'code' => 'bad_publish_date', 'message' => (string) $pdRes['message']];
        }

        $isbnRes = submission_clean_isbn($input['isbn'] ?? null);
        if (!$isbnRes['ok']) {
            return ['ok' => false, 'code' => 'bad_isbn', 'message' => (string) $isbnRes['message']];
        }

        $language = submission_clean_text($input['language'] ?? '');
        if ($language !== '' && mb_strlen($language, 'UTF-8') > 40) {
            return ['ok' => false, 'code' => 'language_too_long', 'message' => '語言欄位不可超過 40 字'];
        }

        $binding = submission_clean_text($input['binding'] ?? '');
        if ($binding !== '' && mb_strlen($binding, 'UTF-8') > 40) {
            return ['ok' => false, 'code' => 'binding_too_long', 'message' => '裝訂欄位不可超過 40 字'];
        }

        $pageCount = null;
        $rawPages = $input['page_count'] ?? null;
        if ($rawPages !== null && $rawPages !== '') {
            if (is_int($rawPages)) {
                $pc = $rawPages;
            } elseif (is_string($rawPages) && preg_match('/^\d{1,5}$/', trim($rawPages))) {
                $pc = (int) trim($rawPages);
            } else {
                return ['ok' => false, 'code' => 'bad_page_count', 'message' => '頁數必須為 1 到 10000 的整數'];
            }
            if ($pc < 1 || $pc > 10000) {
                return ['ok' => false, 'code' => 'bad_page_count', 'message' => '頁數必須為 1 到 10000 的整數'];
            }
            $pageCount = $pc;
        }

        $srcRes = submission_clean_url($input['source_url'] ?? null, 500);
        if (!$srcRes['ok']) {
            return ['ok' => false, 'code' => 'bad_source_url', 'message' => '參考網址錯誤：' . $srcRes['message']];
        }

        $covRes = submission_clean_url($input['cover_url'] ?? null, 500);
        if (!$covRes['ok']) {
            return ['ok' => false, 'code' => 'bad_cover_url', 'message' => '封面網址錯誤：' . $covRes['message']];
        }

        $summary = submission_clean_text($input['summary'] ?? '', true);
        if (mb_strlen($summary, 'UTF-8') > 2000) {
            return ['ok' => false, 'code' => 'summary_too_long', 'message' => '內容簡介不可超過 2000 字'];
        }

        $note = submission_clean_text($input['note'] ?? '', true);
        if (mb_strlen($note, 'UTF-8') > 500) {
            return ['ok' => false, 'code' => 'note_too_long', 'message' => '補充說明不可超過 500 字'];
        }

        return [
            'ok'      => true,
            'payload' => [
                'title'          => $title,
                'subtitle'       => $subtitle !== '' ? $subtitle : null,
                'original_title' => $originalTitle !== '' ? $originalTitle : null,
                'author'         => $author,
                'translator'     => $translator !== '' ? $translator : null,
                'publisher'      => $publisher,
                'publish_date'   => $pdRes['value'],
                'isbn'           => $isbnRes['isbn'],
                'isbn13'         => $isbnRes['isbn13'],
                'isbn10'         => $isbnRes['isbn10'],
                'language'       => $language !== '' ? $language : null,
                'binding'        => $binding !== '' ? $binding : null,
                'page_count'     => $pageCount,
                'source_url'     => $srcRes['url'],
                'cover_url'      => $covRes['url'],
                'summary'        => $summary !== '' ? $summary : null,
                'note'           => $note !== '' ? $note : null,
            ],
        ];
    }

    // book_issue
    $issueType = submission_clean_text($input['issue_type'] ?? '');
    if (!isset(SUBMISSION_ISSUE_TYPES[$issueType])) {
        return ['ok' => false, 'code' => 'bad_issue_type', 'message' => '請選擇正確的異常類型'];
    }

    $fieldName = submission_clean_text($input['field_name'] ?? '');
    if ($fieldName !== '' && mb_strlen($fieldName, 'UTF-8') > 60) {
        return ['ok' => false, 'code' => 'field_name_too_long', 'message' => '涉及欄位名稱不可超過 60 字'];
    }

    $description = submission_clean_text($input['description'] ?? '', true);
    $nonWsLen = mb_strlen(preg_replace('/[\s\x{3000}]+/u', '', $description) ?? '', 'UTF-8');
    if ($nonWsLen < 5) {
        return ['ok' => false, 'code' => 'description_too_short', 'message' => '問題說明至少需 5 個字（不含空白）'];
    }
    if (mb_strlen($description, 'UTF-8') > 1500) {
        return ['ok' => false, 'code' => 'description_too_long', 'message' => '問題說明不可超過 1500 字'];
    }

    $suggested = submission_clean_text($input['suggested_value'] ?? '', true);
    if (mb_strlen($suggested, 'UTF-8') > 500) {
        return ['ok' => false, 'code' => 'suggested_too_long', 'message' => '建議更正內容不可超過 500 字'];
    }

    $refRes = submission_clean_url($input['reference_url'] ?? null, 500);
    if (!$refRes['ok']) {
        return ['ok' => false, 'code' => 'bad_reference_url', 'message' => '參考網址錯誤：' . $refRes['message']];
    }

    return [
        'ok'      => true,
        'payload' => [
            'issue_type'      => $issueType,
            'field_name'      => $fieldName !== '' ? $fieldName : null,
            'description'     => $description,
            'suggested_value' => $suggested !== '' ? $suggested : null,
            'reference_url'   => $refRes['url'],
        ],
    ];
}

/**
 * 會員每小時滑動視窗限流（檔案鎖實作，比照 shelves.php／reviews.php）。
 * 回傳 true＝允許（並記入本次）；false＝超過上限。
 */
function submission_rate_limit(
    int $memberId,
    ?string $dir = null,
    ?int $now = null,
    int $limit = SUBMISSION_RATE_LIMIT
): bool {
    $now ??= time();
    $uidTag = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'u';
    $dir ??= sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'books_sub_rl_' . $uidTag;
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'm_' . max(0, $memberId) . '.json';
    $fh = @fopen($file, 'c+');
    if (!$fh) {
        error_log(sprintf('[submissions] rate limit file open failed (member_id=%d): %s', $memberId, $file));
        return true;
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return true;
        }
        $raw = stream_get_contents($fh);
        $times = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($times)) {
            $times = [];
        }
        $cutoff = $now - SUBMISSION_RATE_WINDOW;
        $kept = array_values(array_filter(
            $times,
            static fn ($t): bool => is_int($t) && $t > $cutoff && $t <= $now + 60
        ));
        if (count($kept) >= $limit) {
            return false;
        }
        $kept[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) json_encode($kept));
        fflush($fh);
        return true;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** 安全解碼 payload_json，損毀時回空陣列。 */
function submission_decode_payload(mixed $raw): array
{
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * 建立一筆會員提報（補充建檔或書目異常回報）。
 *
 * @return array{ok:bool,status:int,code?:string,message?:string,data?:array<string,mixed>}
 */
function submission_create(
    PDO $pdo,
    int $memberId,
    string $type,
    ?int $bookId,
    array $input,
    ?int $ts = null,
    int $maxPending = SUBMISSION_MAX_PENDING
): array {
    if ($memberId <= 0) {
        return ['ok' => false, 'status' => 401, 'code' => 'unauthorized', 'message' => '請先登入會員'];
    }

    $val = submission_validate_payload($type, $input);
    if (!$val['ok']) {
        return ['ok' => false, 'status' => 422, 'code' => (string) $val['code'], 'message' => (string) $val['message']];
    }
    $payload = $val['payload'];

    if ($type === 'book_issue') {
        if ($bookId === null || $bookId <= 0) {
            return ['ok' => false, 'status' => 400, 'code' => 'missing_book_id', 'message' => '請指定要回報的書目編號'];
        }
    } else {
        // new_book 建立時一律不帶入外部 book_id
        $bookId = null;
    }

    $now = submission_now_taipei($ts);
    $lock = submission_lock_suffix($pdo);

    $pdo->beginTransaction();
    try {
        // 鎖定會員列以確保併發下的待審上限與重複檢查一致
        $stM = $pdo->prepare('SELECT member_id FROM members WHERE member_id = ?' . $lock);
        $stM->execute([$memberId]);
        if ($stM->fetchColumn() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 401, 'code' => 'unauthorized', 'message' => '請先登入會員'];
        }

        // 待審上限防灌水
        $stPendCnt = $pdo->prepare("SELECT COUNT(*) FROM user_submissions WHERE member_id = ? AND status = 'pending'");
        $stPendCnt->execute([$memberId]);
        if ((int) $stPendCnt->fetchColumn() >= $maxPending) {
            $pdo->rollBack();
            return [
                'ok'      => false,
                'status'  => 429,
                'code'    => 'too_many_pending',
                'message' => "您目前待審核的提報已達上限（{$maxPending} 筆），請待管理員審核後再提交",
            ];
        }

        if ($type === 'book_issue') {
            $stB = $pdo->prepare('SELECT book_id, title FROM books WHERE book_id = ? AND is_published = 1');
            $stB->execute([$bookId]);
            $book = $stB->fetch(PDO::FETCH_ASSOC);
            if (!$book) {
                $pdo->rollBack();
                return ['ok' => false, 'status' => 404, 'code' => 'book_not_found', 'message' => '找不到此書或書目已下架'];
            }

            // 防重複待審：同一會員對同一本書相同異常類型不可重複提交待審
            $stDup = $pdo->prepare(
                "SELECT payload_json FROM user_submissions
                  WHERE member_id = ? AND submission_type = 'book_issue' AND book_id = ? AND status = 'pending'"
            );
            $stDup->execute([$memberId, $bookId]);
            foreach ($stDup->fetchAll(PDO::FETCH_COLUMN) as $pj) {
                $old = submission_decode_payload($pj);
                if (($old['issue_type'] ?? null) === $payload['issue_type']) {
                    $pdo->rollBack();
                    return [
                        'ok'      => false,
                        'status'  => 409,
                        'code'    => 'duplicate_pending',
                        'message' => '您已針對這本書提交過相同類型的待審異常回報，請等待管理員審核',
                    ];
                }
            }
        } else {
            // new_book：若提供了 ISBN 且書庫已有上架中的相同 ISBN，提醒改用異常回報
            if (!empty($payload['isbn13']) || !empty($payload['isbn10'])) {
                $conds = [];
                $args = [];
                if (!empty($payload['isbn13'])) {
                    $conds[] = 'isbn13 = ?';
                    $args[] = $payload['isbn13'];
                }
                if (!empty($payload['isbn10'])) {
                    $conds[] = 'isbn10 = ?';
                    $args[] = $payload['isbn10'];
                }
                $stEx = $pdo->prepare(
                    'SELECT book_id, title FROM books WHERE is_published = 1 AND (' . implode(' OR ', $conds) . ') LIMIT 1'
                );
                $stEx->execute($args);
                $exBook = $stEx->fetch(PDO::FETCH_ASSOC);
                if ($exBook) {
                    $pdo->rollBack();
                    return [
                        'ok'      => false,
                        'status'  => 409,
                        'code'    => 'book_already_exists',
                        'message' => sprintf(
                            '站上已收錄相同 ISBN 的書目（#%d《%s》），無須重複建檔；若資料有誤請改用「書目異常回報」',
                            (int) $exBook['book_id'],
                            (string) $exBook['title']
                        ),
                    ];
                }
            }

            // 防重複待審：同一會員不可重複提交同 ISBN 或同「書名＋作者」的待審新書
            $newKey = submission_norm_key((string) $payload['title']) . '|' . submission_norm_key((string) $payload['author']);
            $stDup = $pdo->prepare(
                "SELECT payload_json FROM user_submissions
                  WHERE member_id = ? AND submission_type = 'new_book' AND status = 'pending'"
            );
            $stDup->execute([$memberId]);
            foreach ($stDup->fetchAll(PDO::FETCH_COLUMN) as $pj) {
                $old = submission_decode_payload($pj);
                $sameIsbn = !empty($payload['isbn13']) && !empty($old['isbn13']) && $payload['isbn13'] === $old['isbn13'];
                $oldKey = submission_norm_key((string) ($old['title'] ?? '')) . '|' . submission_norm_key((string) ($old['author'] ?? ''));
                if ($sameIsbn || ($newKey !== '|' && $newKey === $oldKey)) {
                    $pdo->rollBack();
                    return [
                        'ok'      => false,
                        'status'  => 409,
                        'code'    => 'duplicate_pending',
                        'message' => '您已提交過這本書的待審建檔申請，請等待管理員審核',
                    ];
                }
            }
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 400, 'code' => 'encode_failed', 'message' => '資料編碼失敗，請檢查輸入文字'];
        }

        $stIns = $pdo->prepare(
            "INSERT INTO user_submissions
               (member_id, submission_type, book_id, payload_json, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'pending', ?, ?)"
        );
        $stIns->execute([$memberId, $type, $bookId, $json, $now, $now]);
        $sid = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'ok'     => true,
        'status' => 201,
        'data'   => [
            'submission_id'   => $sid,
            'member_id'       => $memberId,
            'submission_type' => $type,
            'book_id'         => $bookId,
            'payload'         => $payload,
            'status'          => 'pending',
            'created_at'      => $now,
            'updated_at'      => $now,
        ],
    ];
}

/**
 * 查詢會員自己的提報紀錄（不外露管理員 email）。
 *
 * @return array{total:int,page:int,per_page:int,pages:int,counts:array{pending:int,approved:int,rejected:int,total:int},items:list<array<string,mixed>>}
 */
function submission_list_for_member(
    PDO $pdo,
    int $memberId,
    int $page = 1,
    int $perPage = SUBMISSION_PER_PAGE
): array {
    $perPage = max(1, min(50, $perPage));
    $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'total' => 0];
    $stCnt = $pdo->prepare('SELECT status, COUNT(*) AS cnt FROM user_submissions WHERE member_id = ? GROUP BY status');
    $stCnt->execute([$memberId]);
    foreach ($stCnt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string) $r['status'];
        if (isset($counts[$k])) {
            $counts[$k] = (int) $r['cnt'];
            $counts['total'] += (int) $r['cnt'];
        }
    }

    $total = $counts['total'];
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * $perPage;

    $st = $pdo->prepare(
        'SELECT s.submission_id, s.submission_type, s.book_id, s.payload_json, s.status,
                s.reviewed_at, s.review_note, s.created_at, s.updated_at,
                b.title AS book_title, b.is_published AS book_is_published
           FROM user_submissions s
           LEFT JOIN books b ON b.book_id = s.book_id
          WHERE s.member_id = :mid
          ORDER BY s.created_at DESC, s.submission_id DESC
          LIMIT :lim OFFSET :off'
    );
    $st->bindValue(':mid', $memberId, PDO::PARAM_INT);
    $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();

    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[] = [
            'submission_id'     => (int) $r['submission_id'],
            'submission_type'   => (string) $r['submission_type'],
            'book_id'           => $r['book_id'] !== null ? (int) $r['book_id'] : null,
            'book_title'        => $r['book_title'] !== null ? (string) $r['book_title'] : null,
            'book_is_published' => $r['book_is_published'] !== null ? (int) $r['book_is_published'] : null,
            'payload'           => submission_decode_payload($r['payload_json']),
            'status'            => (string) $r['status'],
            'reviewed_at'       => $r['reviewed_at'] !== null ? (string) $r['reviewed_at'] : null,
            'review_note'       => $r['review_note'] !== null ? (string) $r['review_note'] : null,
            'created_at'        => (string) $r['created_at'],
            'updated_at'        => (string) $r['updated_at'],
        ];
    }

    return [
        'total'    => $total,
        'page'     => $page,
        'per_page' => $perPage,
        'pages'    => $pages,
        'counts'   => $counts,
        'items'    => $items,
    ];
}

/** 供後台導覽列顯示待審數量；資料表未建立時回 null。 */
function submission_pending_count(PDO $pdo): ?int
{
    try {
        if (!submission_table_exists($pdo, 'user_submissions')) {
            return null;
        }
        return (int) $pdo->query("SELECT COUNT(*) FROM user_submissions WHERE status = 'pending'")->fetchColumn();
    } catch (Throwable) {
        return null;
    }
}

/**
 * 後台列表：依審核狀態與提報類型篩選＋分頁。
 *
 * @return array{status:string,type:?string,page:int,per_page:int,total:int,pages:int,counts:array{pending:int,approved:int,rejected:int,all:int},items:list<array<string,mixed>>}
 */
function submission_list_admin(
    PDO $pdo,
    ?string $status = 'pending',
    ?string $type = null,
    int $page = 1,
    int $perPage = SUBMISSION_PER_PAGE
): array {
    $status = ($status !== null && (isset(SUBMISSION_STATUSES[$status]) || $status === 'all')) ? $status : 'pending';
    $type = ($type !== null && isset(SUBMISSION_TYPES[$type])) ? $type : null;
    $perPage = max(1, min(100, $perPage));

    // 各狀態數量（若選定類型則反映該類型下的各狀態數量）
    $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'all' => 0];
    if ($type !== null) {
        $stCnt = $pdo->prepare('SELECT status, COUNT(*) AS cnt FROM user_submissions WHERE submission_type = ? GROUP BY status');
        $stCnt->execute([$type]);
    } else {
        $stCnt = $pdo->query('SELECT status, COUNT(*) AS cnt FROM user_submissions GROUP BY status');
    }
    foreach ($stCnt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string) $r['status'];
        if (isset($counts[$k])) {
            $counts[$k] = (int) $r['cnt'];
            $counts['all'] += (int) $r['cnt'];
        }
    }

    $where = [];
    $params = [];
    if ($status !== 'all') {
        $where[] = 's.status = :st';
        $params[':st'] = $status;
    }
    if ($type !== null) {
        $where[] = 's.submission_type = :tp';
        $params[':tp'] = $type;
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $total = $counts[$status];
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * $perPage;

    // 待審由舊到新（先來先審）；已審由最近審核時間新到舊
    $orderSql = $status === 'pending'
        ? 's.created_at ASC, s.submission_id ASC'
        : 'COALESCE(s.reviewed_at, s.updated_at) DESC, s.submission_id DESC';

    $sql = "SELECT s.submission_id, s.member_id, s.submission_type, s.book_id, s.payload_json,
                   s.status, s.reviewed_by, s.reviewed_at, s.review_note, s.created_at, s.updated_at,
                   m.name AS member_name,
                   b.title AS book_title, b.is_published AS book_is_published
              FROM user_submissions s
              JOIN members m ON m.member_id = s.member_id
              LEFT JOIN books b ON b.book_id = s.book_id
              {$whereSql}
             ORDER BY {$orderSql}
             LIMIT :lim OFFSET :off";
    $st = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $st->bindValue($k, $v);
    }
    $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();

    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $payload = submission_decode_payload($r['payload_json']);
        $existingDraft = null;
        if ((string) $r['status'] === 'pending' && (string) $r['submission_type'] === 'new_book'
            && (!empty($payload['isbn13']) || !empty($payload['isbn10']))) {
            $conds = [];
            $args = [];
            if (!empty($payload['isbn13'])) {
                $conds[] = 'isbn13 = ?';
                $args[] = (string) $payload['isbn13'];
            }
            if (!empty($payload['isbn10'])) {
                $conds[] = 'isbn10 = ?';
                $args[] = (string) $payload['isbn10'];
            }
            $stDr = $pdo->prepare(
                'SELECT book_id, title FROM books WHERE is_published = 0 AND (' . implode(' OR ', $conds) . ') ORDER BY book_id DESC LIMIT 1'
            );
            $stDr->execute($args);
            $dr = $stDr->fetch(PDO::FETCH_ASSOC);
            if ($dr) {
                $existingDraft = ['book_id' => (int) $dr['book_id'], 'title' => (string) $dr['title']];
            }
        }
        $items[] = [
            'submission_id'       => (int) $r['submission_id'],
            'member_id'           => (int) $r['member_id'],
            'member_name'         => (string) $r['member_name'],
            'submission_type'     => (string) $r['submission_type'],
            'book_id'             => $r['book_id'] !== null ? (int) $r['book_id'] : null,
            'book_title'          => $r['book_title'] !== null ? (string) $r['book_title'] : null,
            'book_is_published'   => $r['book_is_published'] !== null ? (int) $r['book_is_published'] : null,
            'payload'             => $payload,
            'existing_draft_book' => $existingDraft,
            'status'              => (string) $r['status'],
            'reviewed_by'         => $r['reviewed_by'] !== null ? (string) $r['reviewed_by'] : null,
            'reviewed_at'         => $r['reviewed_at'] !== null ? (string) $r['reviewed_at'] : null,
            'review_note'         => $r['review_note'] !== null ? (string) $r['review_note'] : null,
            'created_at'          => (string) $r['created_at'],
            'updated_at'          => (string) $r['updated_at'],
        ];
    }

    return [
        'status'   => $status,
        'type'     => $type,
        'page'     => $page,
        'per_page' => $perPage,
        'total'    => $total,
        'pages'    => $pages,
        'counts'   => $counts,
        'items'    => $items,
    ];
}

/**
 * 後台管理員審核提報（狀態機防重複審核：僅 pending 可轉為 approved 或 rejected）。
 * 當 decision = 'approved' 且 submission_type = 'new_book' 且 createDraftBook = true 時，
 * 會在 books 建立一筆 is_published = 0 的未公開草稿（絕不自動公開），並將新建 book_id 回填至本筆提報。
 *
 * @return array{ok:bool,status:int,code?:string,message?:string,data?:array<string,mixed>}
 */
function submission_review(
    PDO $pdo,
    int $submissionId,
    string $decision,
    string $reviewedBy,
    string $reviewNote = '',
    bool $createDraftBook = false,
    ?int $ts = null
): array {
    $reviewedBy = submission_clean_text($reviewedBy);
    if ($reviewedBy === '' || mb_strlen($reviewedBy, 'UTF-8') > 190) {
        return ['ok' => false, 'status' => 403, 'code' => 'unauthorized', 'message' => '缺少有效的審核管理員身分'];
    }
    if ($decision !== 'approved' && $decision !== 'rejected') {
        return ['ok' => false, 'status' => 400, 'code' => 'bad_decision', 'message' => '審核決定僅允許核准（approved）或駁回（rejected）'];
    }
    if ($submissionId <= 0) {
        return ['ok' => false, 'status' => 404, 'code' => 'not_found', 'message' => '找不到此筆提報'];
    }

    $note = submission_clean_text($reviewNote, true);
    if ($decision === 'rejected' && $note === '') {
        return ['ok' => false, 'status' => 400, 'code' => 'missing_note', 'message' => '駁回時必須填寫原因，方便提報會員了解'];
    }
    if (mb_strlen($note, 'UTF-8') > 500) {
        return ['ok' => false, 'status' => 400, 'code' => 'note_too_long', 'message' => '審核備註不可超過 500 字'];
    }
    $noteVal = $note !== '' ? $note : null;

    $now = submission_now_taipei($ts);
    $lock = submission_lock_suffix($pdo);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'SELECT submission_id, member_id, submission_type, book_id, payload_json, status
               FROM user_submissions
              WHERE submission_id = ?' . $lock
        );
        $st->execute([$submissionId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 404, 'code' => 'not_found', 'message' => "找不到第 {$submissionId} 筆提報"];
        }
        if ((string) $row['status'] !== 'pending') {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 409, 'code' => 'already_reviewed', 'message' => '此筆提報已經審核過，無法重複審核'];
        }

        $linkedBookId = $row['book_id'] !== null ? (int) $row['book_id'] : null;
        $draftCreated = false;

        if ($decision === 'approved' && $row['submission_type'] === 'new_book' && $createDraftBook) {
            $p = submission_decode_payload($row['payload_json']);
            $title = submission_clean_text($p['title'] ?? '');
            if ($title === '') {
                $pdo->rollBack();
                return ['ok' => false, 'status' => 400, 'code' => 'invalid_payload', 'message' => '提報內容缺少書名，無法建立草稿'];
            }
            $buyLinks = [];
            if (!empty($p['source_url']) && submission_clean_url($p['source_url'])['ok']) {
                $buyLinks[] = ['platform' => 'user_submission', 'label' => '會員提供參考連結', 'url' => $p['source_url']];
            }
            // 注意：book_detail()（公開 API /api/books/{id} 與 book.php #bookData）會原樣輸出 books.extra，
            // 因此此處只記非敏感的來源追蹤欄位；審核人 email、member_id 與會員備註皆留在 user_submissions（僅後台可見）。
            $extra = [
                'user_submission' => [
                    'submission_id' => $submissionId,
                    'source_url'    => $p['source_url'] ?? null,
                    'approved_at'   => $now,
                ],
            ];
            $stBook = $pdo->prepare(
                "INSERT INTO books
                   (title, subtitle, original_title, author, translator, publisher, publish_date,
                    isbn13, isbn10, page_count, binding, language, cover_url, summary,
                    buy_links, extra, source, is_published)
                 VALUES
                   (:t, :sub, :ot, :au, :tr, :pub, :pd,
                    :i13, :i10, :pc, :bd, :lg, :cov, :sum,
                    :bl, :ex, 'user_submission', 0)"
            );
            $stBook->execute([
                ':t'   => mb_substr($title, 0, 255, 'UTF-8'),
                ':sub' => isset($p['subtitle']) && is_string($p['subtitle']) ? mb_substr($p['subtitle'], 0, 255, 'UTF-8') : null,
                ':ot'  => isset($p['original_title']) && is_string($p['original_title']) ? mb_substr($p['original_title'], 0, 255, 'UTF-8') : null,
                ':au'  => isset($p['author']) && is_string($p['author']) ? mb_substr($p['author'], 0, 200, 'UTF-8') : null,
                ':tr'  => isset($p['translator']) && is_string($p['translator']) ? mb_substr($p['translator'], 0, 200, 'UTF-8') : null,
                ':pub' => isset($p['publisher']) && is_string($p['publisher']) ? mb_substr($p['publisher'], 0, 150, 'UTF-8') : null,
                ':pd'  => isset($p['publish_date']) && is_string($p['publish_date']) ? $p['publish_date'] : null,
                ':i13' => isset($p['isbn13']) && is_string($p['isbn13']) ? $p['isbn13'] : null,
                ':i10' => isset($p['isbn10']) && is_string($p['isbn10']) ? $p['isbn10'] : null,
                ':pc'  => isset($p['page_count']) && is_int($p['page_count']) ? $p['page_count'] : null,
                ':bd'  => isset($p['binding']) && is_string($p['binding']) ? mb_substr($p['binding'], 0, 40, 'UTF-8') : null,
                ':lg'  => isset($p['language']) && is_string($p['language']) ? mb_substr($p['language'], 0, 40, 'UTF-8') : null,
                ':cov' => isset($p['cover_url']) && is_string($p['cover_url']) && submission_clean_url($p['cover_url'])['ok'] ? $p['cover_url'] : null,
                ':sum' => isset($p['summary']) && is_string($p['summary']) ? $p['summary'] : null,
                ':bl'  => json_encode($buyLinks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':ex'  => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $linkedBookId = (int) $pdo->lastInsertId();
            $draftCreated = true;
        }

        $stUp = $pdo->prepare(
            "UPDATE user_submissions
                SET status = ?, reviewed_by = ?, reviewed_at = ?, review_note = ?, book_id = ?, updated_at = ?
              WHERE submission_id = ? AND status = 'pending'"
        );
        $stUp->execute([$decision, $reviewedBy, $now, $noteVal, $linkedBookId, $now, $submissionId]);
        if ($stUp->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 409, 'code' => 'already_reviewed', 'message' => '此筆提報已經審核過，無法重複審核'];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'ok'     => true,
        'status' => 200,
        'data'   => [
            'submission_id' => $submissionId,
            'status'        => $decision,
            'book_id'       => $linkedBookId,
            'draft_created' => $draftCreated,
            'reviewed_by'   => $reviewedBy,
            'reviewed_at'   => $now,
            'review_note'   => $noteVal,
        ],
    ];
}
