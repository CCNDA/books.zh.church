<?php
declare(strict_types=1);

/**
 * 書目網各地讀書心得與影片核心邏輯庫（M3-1；母票 Asana 1221671980210643；規格票 1220695769004271）。
 *
 * 定案規格（熊叔叔 2026-12-19 晚 TG 第二批 #65「三題照建議」：一甲、二甲、三甲）：
 *   - 只放標題＋來源名稱＋連結＋一兩句簡介（≤ 100 字，不摘錄原文）；影片用 YouTube 官方嵌入。
 *   - 人工提報（會員或網友）一律進 pending，後台審核通過（approved）才在前台顯示。
 *   - 同一正規化 URL 不可重複（以 url_hash UNIQUE 保護）。
 *     ※ 注意：文章網址僅將主機名小寫、移除預設埠（:80／:443）、去除 fragment、將根路徑 "/" 統一為空路徑，
 *       路徑大小寫、非根結尾斜線、query 與百分比編碼皆保留原樣（例：/a 與 /%61 會視為不同 hash），
 *       因此僅擋下相同正規化字串重複，不保證能辨識所有指向同一內容的變體網址。
 *   - URL 驗證邊界（僅供瀏覽器點擊外連／YouTube 嵌入，伺服器端不發起 HTTP 抓取）：
 *     - article：僅做語法與字面主機檢查（限 http/https、阻斷 javascript:/data: 等協定、userinfo 與明顯內網／本機名稱／私有保留 IP 字面值）。
 *       ※ 重要限制：不執行 DNS 解析，亦不構成伺服器端防 SSRF／DNS rebinding 防護。
 *         本模組僅把網址呈現給瀏覽器使用；未來若需由伺服器主動抓取外部網址（例：擷取標題或預覽圖），
 *         抓取端必須於每次連線與每次重導自行解析全部 IP、驗證皆為公開位址並固定連線至已驗證 IP。
 *     - video：僅允許合法 YouTube 網址（youtube.com/watch?v=...、youtu.be/...、youtube.com/shorts/...、embed、live），
 *       嚴格白名單 [A-Za-z0-9_-]{11}，並只輸出 https://www.youtube-nocookie.com/embed/<11碼ID>。
 *   - 純文字與輸出轉義契約：
 *     - title、source_name、summary、submitted_by、reject_reason 一律為純文字，輸入端拒絕 HTML 標記（< 與 >）；
 *       書名請使用全形書名號（《》／〈〉）。
 *     - 所有前台與後台 HTML 輸出點（元素內容與 HTML 屬性）仍須依情境呼叫 ext_review_escape_html()
 *       或前端 DOM textContent 進行轉義（縱深防禦）。
 */

const EXT_REVIEW_TYPES = [
    'article' => '文章心得',
    'video'   => 'YouTube 影片',
];

const EXT_REVIEW_STATUSES = [
    'pending'  => '待審核',
    'approved' => '已核准',
    'rejected' => '已退回',
];

const EXT_REVIEW_TITLE_MAX         = 200;
const EXT_REVIEW_SOURCE_MAX        = 100;
const EXT_REVIEW_SUMMARY_MAX       = 100;
const EXT_REVIEW_URL_MAX           = 500;
const EXT_REVIEW_SUBMITTER_MAX     = 190;
const EXT_REVIEW_REVIEWER_MAX      = 190;
const EXT_REVIEW_REJECT_REASON_MAX = 255;
const EXT_REVIEW_PER_PAGE          = 20;

const EXT_REVIEW_YOUTUBE_ID_RE = '/^[A-Za-z0-9_-]{11}$/';
const EXT_REVIEW_EMBED_PREFIX  = 'https://www.youtube-nocookie.com/embed/';

/** 取得台北時間（Y-m-d H:i:s），避免 MariaDB／SQLite 時區差異。 */
function ext_review_now_taipei(?int $ts = null): string
{
    $dt = new DateTimeImmutable('@' . ($ts ?? time()));
    return $dt->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s');
}

function ext_review_is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function ext_review_lock_suffix(PDO $pdo): string
{
    return ext_review_is_mysql($pdo) ? ' FOR UPDATE' : '';
}

/** 檢查 book_external_reviews 表是否已建立（支援 MariaDB 與 SQLite）。 */
function ext_review_table_exists(PDO $pdo): bool
{
    try {
        if (ext_review_is_mysql($pdo)) {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
            );
            $st->execute([':t' => 'book_external_reviews']);
            return (bool) $st->fetchColumn();
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t");
        $st->execute([':t' => 'book_external_reviews']);
        return (bool) $st->fetchColumn();
    } catch (Throwable) {
        return false;
    }
}

/** 檢查字串是否含 ASCII 控制字元（0x00–0x1F、0x7F）。 */
function ext_review_has_control_chars(string $s): bool
{
    return preg_match('/[\x00-\x1F\x7F]/', $s) === 1;
}

/**
 * 檢查純文字欄位是否夾帶 HTML 標記角括號（< 或 >）。
 * 標題、來源名稱、簡介、提報人、退回原因一律採純文字契約，拒絕任何 HTML 標記。
 */
function ext_review_has_html_markup(string $s): bool
{
    return preg_match('/[<>]/', $s) === 1;
}

/**
 * 供前台／後台 HTML 樣板輸出純文字欄位時使用的標準轉義函式（元素內容與 HTML 屬性皆適用）。
 * 縱深防禦：即使輸入端已拒絕 HTML 標記，所有 HTML 輸出點仍須呼叫本函式或使用 DOM textContent。
 */
function ext_review_escape_html(?string $s): string
{
    return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 單行純文字整理：去前後空白、把連續空白壓成單一空白（拒絕控制字元）。 */
function ext_review_clean_line(mixed $val): ?string
{
    if (!is_string($val)) {
        return null;
    }
    if (ext_review_has_control_chars($val)) {
        return null;
    }
    $clean = trim((string) preg_replace('/\s+/u', ' ', $val));
    return $clean;
}

/**
 * 檢查 IPv4 字串是否屬於私有、本機、鏈路本地、CGNAT 或保留網段。
 * 回傳 true 代表「不可對外收錄（應阻斷）」。
 */
function ext_review_is_private_ipv4(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return true;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return true;
    }
    $long = ip2long($ip);
    if ($long === false) {
        return true;
    }
    $u = (int) sprintf('%u', $long);
    $blockedRanges = [
        [0x00000000, 0x00FFFFFF], // 0.0.0.0/8（本機網路）
        [0x0A000000, 0x0AFFFFFF], // 10.0.0.0/8（RFC 1918）
        [0x64400000, 0x647FFFFF], // 100.64.0.0/10（RFC 6598 CGNAT）
        [0x7F000000, 0x7FFFFFFF], // 127.0.0.0/8（Loopback）
        [0xA9FE0000, 0xA9FEFFFF], // 169.254.0.0/16（Link-Local / 雲端 Metadata）
        [0xAC100000, 0xAC1FFFFF], // 172.16.0.0/12（RFC 1918）
        [0xC0000000, 0xC00000FF], // 192.0.0.0/24（IETF 協定保留）
        [0xC0000200, 0xC00002FF], // 192.0.2.0/24（TEST-NET-1）
        [0xC0A80000, 0xC0A8FFFF], // 192.168.0.0/16（RFC 1918）
        [0xC6120000, 0xC613FFFF], // 198.18.0.0/15（Benchmark）
        [0xC6336400, 0xC63364FF], // 198.51.100.0/24（TEST-NET-2）
        [0xCB007100, 0xCB0071FF], // 203.0.113.0/24（TEST-NET-3）
        [0xE0000000, 0xFFFFFFFF], // 224.0.0.0/4 以上（Multicast & Reserved）
    ];
    foreach ($blockedRanges as [$start, $end]) {
        if ($u >= $start && $u <= $end) {
            return true;
        }
    }
    return false;
}

/**
 * 依字面語法檢查主機名稱或 IP 是否指向明顯內網、本機、私有／保留位址或畸形 IP 表示法。
 * 回傳 true 代表「不允許（應阻斷）」。
 *
 * ※ 限制說明：僅檢查主機字串語法與字面 IP，不進行 DNS 解析；
 *   不能單獨作為伺服器端 HTTP 抓取的 SSRF／DNS rebinding 防護。
 */
function ext_review_is_private_or_reserved_host(string $host): bool
{
    $h = strtolower(trim($host));
    $h = rtrim($h, '.');
    if ($h === '') {
        return true;
    }

    // 處理 IPv6 方括號表示（如 [::1]）
    if (str_starts_with($h, '[') && str_ends_with($h, ']')) {
        $h = substr($h, 1, -1);
    }
    if ($h === '') {
        return true;
    }

    // 1. 明確內網／本機保留名稱與後綴
    $blockedExact = [
        'localhost',
        'ip6-localhost',
        'ip6-loopback',
        'metadata',
        'metadata.google.internal',
        'instance-data',
    ];
    if (in_array($h, $blockedExact, true)) {
        return true;
    }
    $blockedSuffixes = [
        '.localhost',
        '.local',
        '.internal',
        '.lan',
        '.home.arpa',
        '.localdomain',
        '.intranet',
        '.corp',
        '.arpa',
    ];
    foreach ($blockedSuffixes as $sfx) {
        if (str_ends_with($h, $sfx)) {
            return true;
        }
    }

    // 2. IPv6 檢查（含 IPv4-mapped IPv6 如 ::ffff:127.0.0.1）
    if (str_contains($h, ':')) {
        if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return true;
        }
        $bin = @inet_pton($h);
        if (!is_string($bin) || strlen($bin) !== 16) {
            return true;
        }
        // :: 與 ::1
        if ($bin === str_repeat("\x00", 16) || $bin === str_repeat("\x00", 15) . "\x01") {
            return true;
        }
        $b0 = ord($bin[0]);
        $b1 = ord($bin[1]);
        // fc00::/7（Unique Local）、fe80::/10（Link-Local）、fec0::/10（Site-Local）、ff00::/8（Multicast）
        if (($b0 & 0xFE) === 0xFC) {
            return true;
        }
        if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) {
            return true;
        }
        if ($b0 === 0xFE && ($b1 & 0xC0) === 0xC0) {
            return true;
        }
        if ($b0 === 0xFF) {
            return true;
        }
        // IPv4-mapped IPv6 (::ffff:a.b.c.d) 或 IPv4-compatible (::a.b.c.d)
        $prefix12 = substr($bin, 0, 12);
        if ($prefix12 === str_repeat("\x00", 10) . "\xFF\xFF" || $prefix12 === str_repeat("\x00", 12)) {
            $mappedV4 = @inet_ntop(substr($bin, 12, 4));
            if (!is_string($mappedV4) || ext_review_is_private_ipv4($mappedV4)) {
                return true;
            }
        }
        if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
        return false;
    }

    // 3. 阻斷十進位／八進位／十六進位／簡寫 IPv4 繞過（例：2130706433、0x7f000001、0177.0.0.1、127.1）
    if (preg_match('/^(?:0x[0-9a-f]+|0[0-7]*|[0-9]+)(?:\.(?:0x[0-9a-f]+|0[0-7]*|[0-9]+)){0,3}$/i', $h) === 1) {
        if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return true;
        }
        return ext_review_is_private_ipv4($h);
    }

    // 4. 一般網域名稱必須含點號（拒絕無點號內網主機如 db、redis），且每段符合 DNS 標籤規範
    if (!str_contains($h, '.')) {
        return true;
    }
    $labels = explode('.', $h);
    if (count($labels) < 2) {
        return true;
    }
    foreach ($labels as $lbl) {
        if ($lbl === '' || strlen($lbl) > 63) {
            return true;
        }
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $lbl) !== 1) {
            return true;
        }
    }
    $tld = $labels[count($labels) - 1];
    if (preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $tld) !== 1) {
        return true;
    }

    return false;
}

/**
 * 嚴格驗證 YouTube 11 碼影片 ID 並產出官方隱私增強嵌入網址。
 * 任何非白名單字元或長度不符皆回傳 null（防 XSS 與任意 iframe 來源）。
 */
function ext_review_embed_url(?string $videoId): ?string
{
    if ($videoId === null || preg_match(EXT_REVIEW_YOUTUBE_ID_RE, $videoId) !== 1) {
        return null;
    }
    return EXT_REVIEW_EMBED_PREFIX . $videoId;
}

/** 依 11 碼合法影片 ID 產出正規化 YouTube 觀看網址。 */
function ext_review_canonical_youtube_url(?string $videoId): ?string
{
    if ($videoId === null || preg_match(EXT_REVIEW_YOUTUBE_ID_RE, $videoId) !== 1) {
        return null;
    }
    return 'https://www.youtube.com/watch?v=' . $videoId;
}

/**
 * 嚴格解析 YouTube 影片網址並回傳合法 11 碼影片 ID。
 * 僅支援：
 *   - https://(www.|m.|music.)?youtube.com/watch?v=<11碼ID>
 *   - https://(www.|m.)?youtube.com/shorts/<11碼ID>
 *   - https://(www.|m.)?youtube.com/live/<11碼ID>
 *   - https://(www.)?youtube.com/embed/<11碼ID>
 *   - https://(www.)?youtube-nocookie.com/embed/<11碼ID>
 *   - https://(www.)?youtu.be/<11碼ID>
 * 非法協定、偽造網域、含 userinfo、非 11 碼白名單 ID 或其他影片平台一律回傳 null。
 */
function ext_review_parse_youtube_id(string $rawUrl): ?string
{
    $url = trim($rawUrl);
    if ($url === '' || strlen($url) > EXT_REVIEW_URL_MAX) {
        return null;
    }
    if (ext_review_has_control_chars($url) || preg_match('/[\s<>"\'\\\\]/', $url) === 1) {
        return null;
    }

    $parts = parse_url($url);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }
    // 拒絕 userinfo（防 https://youtube.com@evil.com/watch?v=...）
    if (isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    // 僅允許預設埠或未指定埠
    if (isset($parts['port']) && !in_array((int) $parts['port'], [80, 443], true)) {
        return null;
    }

    $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
    $path = (string) ($parts['path'] ?? '');
    $query = (string) ($parts['query'] ?? '');

    $id = null;
    if (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
        if (preg_match('#^/([A-Za-z0-9_-]{11})/?$#', $path, $m) === 1) {
            $id = $m[1];
        }
    } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com'], true)) {
        if ($path === '/watch' || $path === '/watch/') {
            if ($query !== '') {
                $q = [];
                parse_str($query, $q);
                if (isset($q['v']) && is_string($q['v']) && preg_match(EXT_REVIEW_YOUTUBE_ID_RE, $q['v']) === 1) {
                    $id = $q['v'];
                }
            }
        } elseif (preg_match('#^/(?:shorts|embed|live)/([A-Za-z0-9_-]{11})/?$#', $path, $m) === 1) {
            $id = $m[1];
        }
    } elseif (in_array($host, ['youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
        if (preg_match('#^/embed/([A-Za-z0-9_-]{11})/?$#', $path, $m) === 1) {
            $id = $m[1];
        }
    } else {
        return null;
    }

    if ($id === null || preg_match(EXT_REVIEW_YOUTUBE_ID_RE, $id) !== 1) {
        return null;
    }
    return $id;
}

/**
 * 驗證並正規化外部連結（依 type 分流：article／video）。
 * 僅供瀏覽器點擊外連或 YouTube 官方嵌入使用；article 類型不解析 DNS，
 * 不可將本函式回傳 ok=true 當作伺服器端發起 HTTP 抓取的 SSRF 放行依據。
 *
 * @return array{ok:bool,code?:string,message?:string,url?:string,url_hash?:string,video_id?:?string,embed_url?:?string}
 */
function ext_review_validate_url(string $type, mixed $rawUrl): array
{
    if (!isset(EXT_REVIEW_TYPES[$type])) {
        return ['ok' => false, 'code' => 'bad_type', 'message' => '類型僅限 article（文章心得）或 video（YouTube 影片）'];
    }
    if (!is_string($rawUrl)) {
        return ['ok' => false, 'code' => 'invalid_url', 'message' => '請輸入正確的網址'];
    }
    $url = trim($rawUrl);
    if ($url === '') {
        return ['ok' => false, 'code' => 'invalid_url', 'message' => '請輸入網址'];
    }
    if (strlen($url) > EXT_REVIEW_URL_MAX) {
        return ['ok' => false, 'code' => 'url_too_long', 'message' => sprintf('網址長度不可超過 %d 字元', EXT_REVIEW_URL_MAX)];
    }
    if (ext_review_has_control_chars($url) || preg_match('/[\s<>"\'\\\\]/', $url) === 1) {
        return ['ok' => false, 'code' => 'invalid_url', 'message' => '網址格式不正確或包含不允許字元'];
    }

    if ($type === 'video') {
        $vid = ext_review_parse_youtube_id($url);
        if ($vid === null) {
            return [
                'ok'      => false,
                'code'    => 'invalid_youtube_url',
                'message' => '影片連結僅接受合法的 YouTube 網址（youtube.com／youtu.be）',
            ];
        }
        $canonical = (string) ext_review_canonical_youtube_url($vid);
        return [
            'ok'        => true,
            'url'       => $canonical,
            'url_hash'  => hash('sha256', $canonical),
            'video_id'  => $vid,
            'embed_url' => ext_review_embed_url($vid),
        ];
    }

    // type === 'article'
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return ['ok' => false, 'code' => 'invalid_url', 'message' => '網址格式不正確'];
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return ['ok' => false, 'code' => 'invalid_url_scheme', 'message' => '文章連結僅允許 http 或 https 網址'];
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return ['ok' => false, 'code' => 'invalid_url', 'message' => '網址不可包含帳號或密碼資訊'];
    }
    $rawHost = (string) ($parts['host'] ?? '');
    if ($rawHost === '' || ext_review_is_private_or_reserved_host($rawHost)) {
        return ['ok' => false, 'code' => 'private_host_blocked', 'message' => '不允許內網、本機或無效的主機網址'];
    }

    $portStr = '';
    if (isset($parts['port'])) {
        $port = (int) $parts['port'];
        if ($port < 1 || $port > 65535) {
            return ['ok' => false, 'code' => 'invalid_url', 'message' => '網址連接埠不正確'];
        }
        $isDefault = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);
        if (!$isDefault) {
            $portStr = ':' . $port;
        }
    }

    $normHost = strtolower(rtrim($rawHost, '.'));
    $path = (string) ($parts['path'] ?? '');
    // 僅將根路徑 "/" 正規化為空路徑；非根路徑結尾斜線具語意（/story/ 與 /story 可能對應不同資源），保留原樣不移除
    if ($path === '/') {
        $path = '';
    }
    $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

    // 去除 fragment，避免同一篇文章靠不同錨點重複收錄
    $canonical = $scheme . '://' . $normHost . $portStr . $path . $query;
    if (strlen($canonical) > EXT_REVIEW_URL_MAX) {
        return ['ok' => false, 'code' => 'url_too_long', 'message' => sprintf('網址長度不可超過 %d 字元', EXT_REVIEW_URL_MAX)];
    }

    return [
        'ok'        => true,
        'url'       => $canonical,
        'url_hash'  => hash('sha256', $canonical),
        'video_id'  => null,
        'embed_url' => null,
    ];
}

/** 驗證並整理簡介欄位（可選，≤ 100 字）。 */
function ext_review_validate_summary(mixed $raw): array
{
    if ($raw === null) {
        return ['ok' => true, 'value' => null];
    }
    if (!is_string($raw)) {
        return ['ok' => false, 'code' => 'bad_summary', 'message' => '簡介必須為文字'];
    }
    $norm = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $raw);
    if (ext_review_has_control_chars($norm)) {
        return ['ok' => false, 'code' => 'bad_summary', 'message' => '簡介不可包含控制字元'];
    }
    $clean = trim((string) preg_replace('/\s+/u', ' ', $norm));
    if ($clean === '') {
        return ['ok' => true, 'value' => null];
    }
    if (ext_review_has_html_markup($clean)) {
        return ['ok' => false, 'code' => 'summary_html_not_allowed', 'message' => '簡介僅限純文字，不可包含 HTML 標記（< 或 >）'];
    }
    $len = mb_strlen($clean, 'UTF-8');
    if ($len > EXT_REVIEW_SUMMARY_MAX) {
        return [
            'ok'      => false,
            'code'    => 'summary_too_long',
            'message' => sprintf('簡介不可超過 %d 字（目前 %d 字）', EXT_REVIEW_SUMMARY_MAX, $len),
        ];
    }
    return ['ok' => true, 'value' => $clean];
}

/**
 * 驗證整筆提報輸入（type、title、source_name、url、summary、submitted_by）。
 *
 * @return array{ok:bool,code?:string,message?:string,data?:array<string,mixed>}
 */
function ext_review_validate_submission(array $input): array
{
    $type = is_string($input['type'] ?? null) ? trim($input['type']) : '';
    if (!isset(EXT_REVIEW_TYPES[$type])) {
        return ['ok' => false, 'code' => 'bad_type', 'message' => '類型僅限 article（文章心得）或 video（YouTube 影片）'];
    }

    $urlRes = ext_review_validate_url($type, $input['url'] ?? null);
    if (!$urlRes['ok']) {
        return ['ok' => false, 'code' => $urlRes['code'], 'message' => $urlRes['message']];
    }

    $title = ext_review_clean_line($input['title'] ?? null);
    if ($title === null || $title === '') {
        return ['ok' => false, 'code' => 'bad_title', 'message' => '請輸入標題'];
    }
    if (ext_review_has_html_markup($title)) {
        return ['ok' => false, 'code' => 'title_html_not_allowed', 'message' => '標題僅限純文字，不可包含 HTML 標記（< 或 >）'];
    }
    if (mb_strlen($title, 'UTF-8') > EXT_REVIEW_TITLE_MAX) {
        return ['ok' => false, 'code' => 'title_too_long', 'message' => sprintf('標題不可超過 %d 字', EXT_REVIEW_TITLE_MAX)];
    }

    $source = ext_review_clean_line($input['source_name'] ?? null);
    if ($source === null || $source === '') {
        return ['ok' => false, 'code' => 'bad_source_name', 'message' => '請輸入來源名稱'];
    }
    if (ext_review_has_html_markup($source)) {
        return ['ok' => false, 'code' => 'source_name_html_not_allowed', 'message' => '來源名稱僅限純文字，不可包含 HTML 標記（< 或 >）'];
    }
    if (mb_strlen($source, 'UTF-8') > EXT_REVIEW_SOURCE_MAX) {
        return ['ok' => false, 'code' => 'source_name_too_long', 'message' => sprintf('來源名稱不可超過 %d 字', EXT_REVIEW_SOURCE_MAX)];
    }

    $sumRes = ext_review_validate_summary($input['summary'] ?? null);
    if (!$sumRes['ok']) {
        return ['ok' => false, 'code' => $sumRes['code'], 'message' => $sumRes['message']];
    }

    $submitter = null;
    if (array_key_exists('submitted_by', $input) && $input['submitted_by'] !== null) {
        $sb = ext_review_clean_line($input['submitted_by']);
        if ($sb === null || ext_review_has_html_markup($sb)) {
            return ['ok' => false, 'code' => 'bad_submitted_by', 'message' => '提報人格式不正確或包含不允許的 HTML 標記'];
        }
        if ($sb !== '') {
            if (mb_strlen($sb, 'UTF-8') > EXT_REVIEW_SUBMITTER_MAX) {
                return ['ok' => false, 'code' => 'submitted_by_too_long', 'message' => sprintf('提報人欄位不可超過 %d 字', EXT_REVIEW_SUBMITTER_MAX)];
            }
            $submitter = $sb;
        }
    }

    return [
        'ok'   => true,
        'data' => [
            'type'         => $type,
            'title'        => $title,
            'source_name'  => $source,
            'url'          => $urlRes['url'],
            'url_hash'     => $urlRes['url_hash'],
            'video_id'     => $urlRes['video_id'],
            'embed_url'    => $urlRes['embed_url'],
            'summary'      => $sumRes['value'],
            'submitted_by' => $submitter,
        ],
    ];
}

/**
 * 格式化單筆紀錄（$publicOnly=true 時隱藏內部審核與提報人資訊）。
 * 回傳值中 title／source_name／summary 等皆為純文字（未做 HTML 編碼，供 JSON API 使用）；
 * PHP 樣板渲染至 HTML 時，呼叫端須以 ext_review_escape_html() 依輸出情境轉義。
 */
function ext_review_format_row(array $r, bool $publicOnly = false): array
{
    $videoId = ($r['type'] === 'video' && is_string($r['video_id'] ?? null)) ? $r['video_id'] : null;
    $out = [
        'id'          => (int) $r['id'],
        'book_id'     => (int) $r['book_id'],
        'type'        => (string) $r['type'],
        'title'       => (string) $r['title'],
        'source_name' => (string) $r['source_name'],
        'url'         => (string) $r['url'],
        'video_id'    => $videoId,
        'embed_url'   => $videoId !== null ? ext_review_embed_url($videoId) : null,
        'summary'     => $r['summary'] !== null ? (string) $r['summary'] : null,
        'approved_at' => $r['approved_at'] !== null ? (string) $r['approved_at'] : null,
    ];
    if (!$publicOnly) {
        $out['status']        = (string) $r['status'];
        $out['submitted_by']  = $r['submitted_by'] !== null ? (string) $r['submitted_by'] : null;
        $out['reviewed_by']   = $r['reviewed_by'] !== null ? (string) $r['reviewed_by'] : null;
        $out['reviewed_at']   = $r['reviewed_at'] !== null ? (string) $r['reviewed_at'] : null;
        $out['reject_reason'] = $r['reject_reason'] !== null ? (string) $r['reject_reason'] : null;
        $out['created_at']    = (string) $r['created_at'];
        if (array_key_exists('book_title', $r)) {
            $out['book_title'] = $r['book_title'] !== null ? (string) $r['book_title'] : null;
        }
        if (array_key_exists('book_published', $r)) {
            $out['book_published'] = (int) $r['book_published'] === 1;
        }
    }
    return $out;
}

/** 依編號取得單筆完整紀錄（後台或內部使用）。 */
function ext_review_get(PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT er.*, b.title AS book_title, b.is_published AS book_published
           FROM book_external_reviews er
           JOIN books b ON b.book_id = er.book_id
          WHERE er.id = ?'
    );
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ? ext_review_format_row($row, false) : null;
}

/**
 * 建立一筆待審核的外部讀書心得／影片提報（一律強制 status='pending'）。
 * 重複 URL 回 409 duplicate_url；書籍不存在或未上架回 404 book_not_found。
 *
 * @return array{ok:bool,status:int,code?:string,message?:string,data?:array<string,mixed>}
 */
function ext_review_create(PDO $pdo, int $bookId, array $input, ?int $ts = null): array
{
    if ($bookId <= 0) {
        return ['ok' => false, 'status' => 404, 'code' => 'book_not_found', 'message' => '找不到此書'];
    }
    $v = ext_review_validate_submission($input);
    if (!$v['ok']) {
        return ['ok' => false, 'status' => 400, 'code' => $v['code'], 'message' => $v['message']];
    }
    $d = $v['data'];

    $stBook = $pdo->prepare('SELECT book_id FROM books WHERE book_id = ? AND is_published = 1');
    $stBook->execute([$bookId]);
    if ($stBook->fetchColumn() === false) {
        return ['ok' => false, 'status' => 404, 'code' => 'book_not_found', 'message' => '找不到此書或書籍已下架'];
    }

    // 先檢查是否已有相同正規化 URL
    $stDup = $pdo->prepare('SELECT id FROM book_external_reviews WHERE url_hash = ?');
    $stDup->execute([$d['url_hash']]);
    if ($stDup->fetchColumn() !== false) {
        return ['ok' => false, 'status' => 409, 'code' => 'duplicate_url', 'message' => '此連結已被提報或收錄，請勿重複提交'];
    }

    $now = ext_review_now_taipei($ts);
    try {
        $ins = $pdo->prepare(
            "INSERT INTO book_external_reviews
               (book_id, type, title, source_name, url, url_hash, video_id, summary, submitted_by, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $ins->execute([
            $bookId,
            $d['type'],
            $d['title'],
            $d['source_name'],
            $d['url'],
            $d['url_hash'],
            $d['video_id'],
            $d['summary'],
            $d['submitted_by'],
            $now,
        ]);
        $id = (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '23000') {
            return ['ok' => false, 'status' => 409, 'code' => 'duplicate_url', 'message' => '此連結已被提報或收錄，請勿重複提交'];
        }
        throw $e;
    }

    return [
        'ok'     => true,
        'status' => 201,
        'data'   => [
            'id'           => $id,
            'book_id'      => $bookId,
            'type'         => $d['type'],
            'title'        => $d['title'],
            'source_name'  => $d['source_name'],
            'url'          => $d['url'],
            'video_id'     => $d['video_id'],
            'embed_url'    => $d['embed_url'],
            'summary'      => $d['summary'],
            'submitted_by' => $d['submitted_by'],
            'status'       => 'pending',
            'reviewed_by'  => null,
            'reviewed_at'  => null,
            'reject_reason' => null,
            'created_at'   => $now,
            'approved_at'  => null,
        ],
    ];
}

/**
 * 前台查詢：取得指定上架書目「已核准」的各地心得與影片列表（只回傳公開安全欄位）。
 * 書不存在或未上架回傳 null。
 */
function ext_review_list_approved_for_book(
    PDO $pdo,
    int $bookId,
    int $page = 1,
    int $perPage = EXT_REVIEW_PER_PAGE
): ?array {
    if ($bookId <= 0) {
        return null;
    }
    $stBook = $pdo->prepare('SELECT book_id FROM books WHERE book_id = ? AND is_published = 1');
    $stBook->execute([$bookId]);
    if ($stBook->fetchColumn() === false) {
        return null;
    }

    $page = max(1, $page);
    $perPage = min(50, max(1, $perPage));
    $offset = ($page - 1) * $perPage;

    $stCnt = $pdo->prepare("SELECT COUNT(*) FROM book_external_reviews WHERE book_id = ? AND status = 'approved'");
    $stCnt->execute([$bookId]);
    $total = (int) $stCnt->fetchColumn();

    $st = $pdo->prepare(
        "SELECT id, book_id, type, title, source_name, url, video_id, summary, approved_at
           FROM book_external_reviews
          WHERE book_id = :bid AND status = 'approved'
          ORDER BY approved_at DESC, id DESC
          LIMIT :lim OFFSET :off"
    );
    $st->bindValue(':bid', $bookId, PDO::PARAM_INT);
    $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();

    $items = array_map(
        static fn (array $r): array => ext_review_format_row($r, true),
        $st->fetchAll(PDO::FETCH_ASSOC)
    );

    return [
        'book_id'     => $bookId,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 1,
        'items'       => $items,
    ];
}

/** 供後台導覽列顯示待審總數（表未建時回 0 不拋錯）。 */
function ext_review_pending_count(PDO $pdo): int
{
    if (!ext_review_table_exists($pdo)) {
        return 0;
    }
    return (int) $pdo->query("SELECT COUNT(*) FROM book_external_reviews WHERE status = 'pending'")->fetchColumn();
}

/**
 * 後台查詢：依狀態（pending／approved／rejected／all）與選填類型（article／video）分頁列出提報。
 */
function ext_review_list_admin(
    PDO $pdo,
    string $status = 'pending',
    int $page = 1,
    int $perPage = EXT_REVIEW_PER_PAGE,
    ?string $type = null
): array {
    if ($status !== 'all' && !isset(EXT_REVIEW_STATUSES[$status])) {
        $status = 'pending';
    }
    if ($type !== null && !isset(EXT_REVIEW_TYPES[$type])) {
        $type = null;
    }

    $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
    foreach ($pdo->query('SELECT status, COUNT(*) AS cnt FROM book_external_reviews GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string) $r['status'];
        if (isset($counts[$k])) {
            $counts[$k] = (int) $r['cnt'];
        }
    }

    $where = [];
    $params = [];
    if ($status !== 'all') {
        $where[] = 'er.status = :st';
        $params[':st'] = $status;
    }
    if ($type !== null) {
        $where[] = 'er.type = :tp';
        $params[':tp'] = $type;
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $stCnt = $pdo->prepare("SELECT COUNT(*) FROM book_external_reviews er {$whereSql}");
    foreach ($params as $k => $v) {
        $stCnt->bindValue($k, $v);
    }
    $stCnt->execute();
    $total = (int) $stCnt->fetchColumn();

    $perPage = min(100, max(1, $perPage));
    $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;
    $page = max(1, min($page, $totalPages));
    $offset = ($page - 1) * $perPage;

    $orderSql = match ($status) {
        'pending'  => 'er.created_at ASC, er.id ASC',
        'approved' => 'er.approved_at DESC, er.id DESC',
        default    => 'er.reviewed_at DESC, er.id DESC',
    };

    $st = $pdo->prepare(
        "SELECT er.*, b.title AS book_title, b.is_published AS book_published
           FROM book_external_reviews er
           JOIN books b ON b.book_id = er.book_id
           {$whereSql}
          ORDER BY {$orderSql}
          LIMIT :lim OFFSET :off"
    );
    foreach ($params as $k => $v) {
        $st->bindValue($k, $v);
    }
    $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();

    $items = array_map(
        static fn (array $r): array => ext_review_format_row($r, false),
        $st->fetchAll(PDO::FETCH_ASSOC)
    );

    return [
        'status'      => $status,
        'type'        => $type,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
        'counts'      => $counts,
        'items'       => $items,
    ];
}

/**
 * 後台核准提報（pending → approved）。
 * 僅 pending 狀態可核准，已審核（approved／rejected）一律回 409 already_reviewed。
 * $edits 可於核准時同步補寫／修訂 summary（≤ 100 字）、title（≤ 200 字）、source_name（≤ 100 字）。
 *
 * @return array{ok:bool,status:int,code?:string,message?:string,data?:array<string,mixed>}
 */
function ext_review_approve(PDO $pdo, int $id, string $reviewedBy, ?array $edits = null, ?int $ts = null): array
{
    $by = ext_review_clean_line($reviewedBy);
    if ($by === null || $by === '' || ext_review_has_html_markup($by) || mb_strlen($by, 'UTF-8') > EXT_REVIEW_REVIEWER_MAX) {
        return ['ok' => false, 'status' => 400, 'code' => 'bad_reviewer', 'message' => '審核人資訊不正確'];
    }

    $newTitle = null;
    $hasTitle = false;
    $newSource = null;
    $hasSource = false;
    $newSummary = null;
    $hasSummary = false;

    if ($edits !== null) {
        if (array_key_exists('title', $edits)) {
            $t = ext_review_clean_line($edits['title']);
            if ($t === null || $t === '') {
                return ['ok' => false, 'status' => 400, 'code' => 'bad_title', 'message' => '標題不可空白'];
            }
            if (ext_review_has_html_markup($t)) {
                return ['ok' => false, 'status' => 400, 'code' => 'title_html_not_allowed', 'message' => '標題僅限純文字，不可包含 HTML 標記（< 或 >）'];
            }
            if (mb_strlen($t, 'UTF-8') > EXT_REVIEW_TITLE_MAX) {
                return ['ok' => false, 'status' => 400, 'code' => 'title_too_long', 'message' => sprintf('標題不可超過 %d 字', EXT_REVIEW_TITLE_MAX)];
            }
            $newTitle = $t;
            $hasTitle = true;
        }
        if (array_key_exists('source_name', $edits)) {
            $s = ext_review_clean_line($edits['source_name']);
            if ($s === null || $s === '') {
                return ['ok' => false, 'status' => 400, 'code' => 'bad_source_name', 'message' => '來源名稱不可空白'];
            }
            if (ext_review_has_html_markup($s)) {
                return ['ok' => false, 'status' => 400, 'code' => 'source_name_html_not_allowed', 'message' => '來源名稱僅限純文字，不可包含 HTML 標記（< 或 >）'];
            }
            if (mb_strlen($s, 'UTF-8') > EXT_REVIEW_SOURCE_MAX) {
                return ['ok' => false, 'status' => 400, 'code' => 'source_name_too_long', 'message' => sprintf('來源名稱不可超過 %d 字', EXT_REVIEW_SOURCE_MAX)];
            }
            $newSource = $s;
            $hasSource = true;
        }
        if (array_key_exists('summary', $edits)) {
            $sr = ext_review_validate_summary($edits['summary']);
            if (!$sr['ok']) {
                return ['ok' => false, 'status' => 400, 'code' => $sr['code'], 'message' => $sr['message']];
            }
            $newSummary = $sr['value'];
            $hasSummary = true;
        }
    }

    $now = ext_review_now_taipei($ts);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM book_external_reviews WHERE id = ?' . ext_review_lock_suffix($pdo));
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 404, 'code' => 'not_found', 'message' => '找不到這筆提報'];
        }
        if ($row['status'] !== 'pending') {
            $pdo->rollBack();
            $label = EXT_REVIEW_STATUSES[(string) $row['status']] ?? (string) $row['status'];
            return ['ok' => false, 'status' => 409, 'code' => 'already_reviewed', 'message' => "此筆提報已審核（{$label}），不可重複審核"];
        }

        $finalTitle = $hasTitle ? $newTitle : (string) $row['title'];
        $finalSource = $hasSource ? $newSource : (string) $row['source_name'];
        $finalSummary = $hasSummary ? $newSummary : ($row['summary'] !== null ? (string) $row['summary'] : null);

        $upd = $pdo->prepare(
            "UPDATE book_external_reviews
                SET status = 'approved',
                    title = ?,
                    source_name = ?,
                    summary = ?,
                    reviewed_by = ?,
                    reviewed_at = ?,
                    approved_at = ?,
                    reject_reason = NULL
              WHERE id = ? AND status = 'pending'"
        );
        $upd->execute([$finalTitle, $finalSource, $finalSummary, $by, $now, $now, $id]);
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
        'data'   => ext_review_get($pdo, $id),
    ];
}

/**
 * 後台退回提報（pending → rejected）。
 * 僅 pending 狀態可退回，且必須填寫退回原因（1～255 字）；已審核一律回 409 already_reviewed。
 *
 * @return array{ok:bool,status:int,code?:string,message?:string,data?:array<string,mixed>}
 */
function ext_review_reject(PDO $pdo, int $id, string $reviewedBy, mixed $reason, ?int $ts = null): array
{
    $by = ext_review_clean_line($reviewedBy);
    if ($by === null || $by === '' || ext_review_has_html_markup($by) || mb_strlen($by, 'UTF-8') > EXT_REVIEW_REVIEWER_MAX) {
        return ['ok' => false, 'status' => 400, 'code' => 'bad_reviewer', 'message' => '審核人資訊不正確'];
    }

    $cleanReason = ext_review_clean_line($reason);
    if ($cleanReason === null || $cleanReason === '') {
        return ['ok' => false, 'status' => 400, 'code' => 'reject_reason_required', 'message' => '退回必須填寫原因'];
    }
    if (ext_review_has_html_markup($cleanReason)) {
        return ['ok' => false, 'status' => 400, 'code' => 'reject_reason_html_not_allowed', 'message' => '退回原因僅限純文字，不可包含 HTML 標記（< 或 >）'];
    }
    if (mb_strlen($cleanReason, 'UTF-8') > EXT_REVIEW_REJECT_REASON_MAX) {
        return [
            'ok'      => false,
            'status'  => 400,
            'code'    => 'reject_reason_too_long',
            'message' => sprintf('退回原因不可超過 %d 字', EXT_REVIEW_REJECT_REASON_MAX),
        ];
    }

    $now = ext_review_now_taipei($ts);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT status FROM book_external_reviews WHERE id = ?' . ext_review_lock_suffix($pdo));
        $st->execute([$id]);
        $curStatus = $st->fetchColumn();
        if ($curStatus === false) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 404, 'code' => 'not_found', 'message' => '找不到這筆提報'];
        }
        if ($curStatus !== 'pending') {
            $pdo->rollBack();
            $label = EXT_REVIEW_STATUSES[(string) $curStatus] ?? (string) $curStatus;
            return ['ok' => false, 'status' => 409, 'code' => 'already_reviewed', 'message' => "此筆提報已審核（{$label}），不可重複審核"];
        }

        $upd = $pdo->prepare(
            "UPDATE book_external_reviews
                SET status = 'rejected',
                    reviewed_by = ?,
                    reviewed_at = ?,
                    approved_at = NULL,
                    reject_reason = ?
              WHERE id = ? AND status = 'pending'"
        );
        $upd->execute([$by, $now, $cleanReason, $id]);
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
        'data'   => ext_review_get($pdo, $id),
    ];
}

/**
 * 重複書合併時搬移 book_external_reviews（供 tools/merge_duplicate_books.php 在刪副檔前呼叫）。
 * url_hash 為全表唯一，改掛 book_id 不會撞唯一鍵；回傳搬移筆數。
 */
function ext_review_merge_book(PDO $pdo, int $primaryBookId, int $dupBookId): int
{
    if ($primaryBookId <= 0 || $dupBookId <= 0 || $primaryBookId === $dupBookId) {
        return 0;
    }
    $st = $pdo->prepare('UPDATE book_external_reviews SET book_id = ? WHERE book_id = ?');
    $st->execute([$primaryBookId, $dupBookId]);
    return $st->rowCount();
}
