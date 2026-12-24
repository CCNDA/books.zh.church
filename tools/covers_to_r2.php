<?php
declare(strict_types=1);

/**
 * 封面轉存 R2(D5 配套,可續跑)
 *
 * 流程:media(cover,url_or_path 仍=來源網址)且 books.cover_url 為空者,
 * 每書取第一張 → 下載 → SigV4 PUT 到 R2({prefix}{book_id}.jpg)→
 * 更新 books.cover_url 與 media.url_or_path 為公開網址。
 *
 * 用法(主機 SSH):
 *   php tools/covers_to_r2.php --limit=50 --dry-run   # 先看要處理哪些
 *   php tools/covers_to_r2.php --limit=500            # 分批跑,重跑自動續
 *   php tools/covers_to_r2.php                        # 全量
 *
 * 節流:每張間隔 0.6-1.2 秒(對來源站禮貌);失敗記數跳過,重跑再試。
 *
 * 永久失敗(Asana 1217982001242514,熊叔叔 2026-11-11 TG「甲 標成永久失敗、不再重試」):
 *   所有候選網址都回 404/410 的,記進 storage/covers_dead.tsv(media_id、網址、狀態碼、日期),
 *   之後同一筆 media、同一個網址就不再下載。來源網址換了(爬蟲重抓到新封面)會自動再試。
 *   php tools/covers_to_r2.php --retry-dead           # 忽略清單、全部再試一次(例如改過網址編碼後)
 *   其他失敗(逾時、403、5xx、非圖片)不記,照舊每次重試。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require dirname(__DIR__) . '/app/lib/db.php';

/* --source 可接受的來源白名單(不影響不帶參數的全站轉存,只擋單來源指定)。
 * ★ 這張清單原本寫死在兩個地方(驗證陣列 + 錯誤訊息字串),結果 btproduct 自 v1.12.0
 *   起漏登、收 akow 時才發現。改成單一常數,兩處都由它產生,不會再各說各話。
 * 新增來源時只改這一行。 */
const COVER_SOURCES = ['campus', 'logos', 'elim', 'grace', 'wdbook', 'methodist',
                       'osb', 'taosheng', 'cclm', 'cosmiccare', 'mezu', 'twgbr',
                       'pctpress', 'tiendao', 'btproduct', 'akow', 'bappress', 'rockhouse', 'ustiendao', 'ccsg', 'tecman', 'cciusa'];

$opt   = getopt('', ['limit::', 'dry-run', 'source::', 'retry-dead']);
$limit = (int) ($opt['limit'] ?? 0);
$srcFilter = (string) ($opt['source'] ?? '');  // 只轉指定來源(見 COVER_SOURCES)
$dry   = array_key_exists('dry-run', $opt);
$retryDead = array_key_exists('retry-dead', $opt);
const DEAD_FILE = __DIR__ . '/../storage/covers_dead.tsv';

/** 讀永久失敗清單:media_id => 網址 */
function dead_load(): array
{
    $out = [];
    if (!is_file(DEAD_FILE)) return $out;
    foreach (file(DEAD_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $f = explode("\t", $line);
        if (count($f) >= 2 && ctype_digit($f[0])) $out[(int) $f[0]] = $f[1];
    }
    return $out;
}

/** 加一筆永久失敗(同一 media 換了網址就再加一行,讀取時以最後一行為準) */
function dead_add(int $mediaId, string $url, int $code): void
{
    $dir = dirname(DEAD_FILE);
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $url = str_replace(["\t", "\n", "\r"], ' ', $url);
    file_put_contents(DEAD_FILE, "$mediaId\t$url\t$code\t" . date('Y-m-d') . "\n", FILE_APPEND | LOCK_EX);
}

$r2 = app_config()['r2'] ?? null;
if (!$r2 || empty($r2['access_key_id'])) {
    exit("config/app.local.php 缺 r2 設定\n");
}
$endpoint = rtrim($r2['endpoint'], '/');
$bucket   = $r2['bucket'];
$prefix   = trim($r2['prefix'] ?? 'books/', '/') . '/';
$public   = rtrim($r2['public_url'], '/');

// ── SigV4(R2/S3 相容,region=auto) ─────────────────────
function r2_put(string $endpoint, string $bucket, string $key, string $body,
                string $contentType, string $ak, string $sk): bool
{
    $host    = parse_url($endpoint, PHP_URL_HOST);
    $uri     = '/' . $bucket . '/' . str_replace('%2F', '/', rawurlencode($key));
    $amzDate = gmdate('Ymd\THis\Z');
    $date    = gmdate('Ymd');
    $region  = 'auto';
    $service = 's3';
    $payloadHash = hash('sha256', $body);

    $headers = [
        'content-type'         => $contentType,
        'host'                 => $host,
        'x-amz-content-sha256' => $payloadHash,
        'x-amz-date'           => $amzDate,
    ];
    ksort($headers);
    $canonicalHeaders = '';
    $signedHeaders = [];
    foreach ($headers as $k => $v) {
        $canonicalHeaders .= $k . ':' . trim($v) . "\n";
        $signedHeaders[] = $k;
    }
    $signedHeadersStr = implode(';', $signedHeaders);
    $canonicalRequest = "PUT\n$uri\n\n$canonicalHeaders\n$signedHeadersStr\n$payloadHash";
    $scope = "$date/$region/$service/aws4_request";
    $stringToSign = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonicalRequest);
    $kDate    = hash_hmac('sha256', $date, 'AWS4' . $sk, true);
    $kRegion  = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', $service, $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);

    $auth = "AWS4-HMAC-SHA256 Credential=$ak/$scope, SignedHeaders=$signedHeadersStr, Signature=$signature";
    $ch = curl_init($endpoint . $uri);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'PUT',
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => [
            'Authorization: ' . $auth,
            'Content-Type: ' . $contentType,
            'x-amz-content-sha256: ' . $payloadHash,
            'x-amz-date: ' . $amzDate,
        ],
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $code >= 200 && $code < 300;
}

/**
 * 以琳 og:image 的「預設檔名」路徑是錯的:根目錄 /s{條碼}.jpg 一律 404,
 * 實際檔案在 /shop_images/{條碼}.jpg(大圖)與 /shop_images/s{條碼}.jpg(縮圖)
 * (2026-08-02 實測)。回傳依序嘗試的候選網址:大圖 → 縮圖 → 原網址。
 */
function url_candidates(string $url): array
{
    if (preg_match('#^(https?://www\.elimbookstore\.com\.tw)/s?([^/]+\.jpe?g)$#i', $url, $m)) {
        return [
            $m[1] . '/shop_images/' . $m[2],        // 大圖(無 s 前綴)
            $m[1] . '/shop_images/s' . $m[2],       // 縮圖
            $url,                                    // 原網址(保底)
        ];
    }
    // 衛理書房(methodistbookroom):og:image 偶為 /image/cache/...-420x420.jpg
    // 縮圖網址;優先試改寫回原圖路徑(爬蟲已改寫,此處保底處理歷史資料)
    if (preg_match('#^(https?://methodistbookroom\.com)/image/cache/(.+)-\d+x\d+(\.[a-z]+)$#i', $url, $m)) {
        return [$m[1] . '/image/' . $m[2] . $m[3], $url];
    }
    return [$url];
}

/**
 * URL 的 path 段做 percent-encoding(保留 /),query 不動。
 *
 * 為什麼不直接 rawurlencode 整條:那會把 `://` 與 `?` 也編掉。
 * 為什麼要防雙重編碼:來源站若已給編碼後的網址,再編一次 `%E9` 會變成 `%25E9`,
 * 取回 404 —— 而 404 在本工具只會記一行「HTTP 404」,很難回推是自己編壞的。
 */
function encode_url_path(string $url): string
{
    $parts = parse_url($url);
    if ($parts === false || !isset($parts['host']) || ($parts['path'] ?? '') === '') {
        return str_replace(' ', '%20', $url);
    }
    $path = $parts['path'];
    if (preg_match('/%[0-9A-Fa-f]{2}/', $path) === 1) {
        $enc = str_replace(' ', '%20', $path);      // 已編碼過,只補空格
    } else {
        $enc = implode('/', array_map('rawurlencode', explode('/', $path)));
    }
    $out = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];
    if (isset($parts['port'])) {
        $out .= ':' . $parts['port'];
    }
    $out .= $enc;
    if (isset($parts['query']) && $parts['query'] !== '') {
        $out .= '?' . $parts['query'];
    }
    return $out;
}

function fetch_image(string $url, ?string &$why = null, ?int &$code = null): ?array
{
    // 以琳(elimbookstore)擋非瀏覽器請求:圖檔需瀏覽器 UA + Referer 才回 200
    // (2026-07-31 實測;瀏覽器直開同網址皆正常,bot UA 大面積失敗)。
    $ua      = 'CCNDA-BooksBot/1.0 (+https://books.zh.church; cover mirror)';
    $headers = ['From: cowork@ccnda.org'];
    $host    = (string) (parse_url($url, PHP_URL_HOST) ?: '');
    if (stripos($host, 'elimbookstore.com.tw') !== false) {
        $ua        = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
                   . '(KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
        $headers[] = 'Referer: https://www.elimbookstore.com.tw/';
        $headers[] = 'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8';
        usleep(random_int(1000000, 1500000)); // 對以琳額外放慢,避免觸發 WAF
    }
    // 檔名可能帶空格/括號(如「01cover (1).png」)或**中文**(天道 9/2 實測:
    // 「邁向豐盛的職場人生_平面書影_封面-600x844.jpg」),未編碼會讓 curl 連線失敗
    // 或被伺服器拒絕。只編 path 段,query 原樣保留;已編碼過的不再編(避免 %25XX)。
    $url = encode_url_path($url);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ct   = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($code !== 200 || !$body || strlen($body) < 500) {
        $why = "HTTP $code" . ($body === false || $body === '' ? '/無回應' : (strlen((string) $body) < 500 ? '/內容過小' : ''));
        return null;
    }
    if (!preg_match('#image/(jpe?g|png|webp|gif|avif|x-ms-bmp|bmp)#i', $ct, $m)) {
        // 部分主機回 octet-stream,以magic bytes判斷
        $sig = substr($body, 0, 12);
        if (str_starts_with($sig, "\xFF\xD8")) { $m = [1 => 'jpeg']; }
        elseif (str_starts_with($sig, "\x89PNG")) { $m = [1 => 'png']; }
        elseif (substr($sig, 4, 8) === 'ftypavif') { $m = [1 => 'avif']; }  // 以琳新圖用 avif
        elseif (str_starts_with($sig, 'BM')) { $m = [1 => 'bmp']; }          // 以琳偶見 bmp
        else { $why = "非圖片($ct)"; return null; }
    }
    $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : (strtolower($m[1]) === 'x-ms-bmp' ? 'bmp' : strtolower($m[1]));
    $ct2 = $ext === 'jpg' ? 'image/jpeg' : 'image/' . $ext;
    return [$body, $ext, $ct2];
}

// ── 主流程 ───────────────────────────────────────────────

$pdo = db();
$srcCond = '';
if ($srcFilter !== '') {
    if (!in_array($srcFilter, COVER_SOURCES, true)) {
        exit("--source 只接受 " . implode('|', COVER_SOURCES) . "\n");
    }
    $srcCond = " AND e.source = " . $pdo->quote($srcFilter);
}
$sql = "SELECT t.book_id, t.media_id, m2.url_or_path AS src
        FROM (SELECT b.book_id, MIN(m.media_id) AS media_id
              FROM books b
              JOIN editions e ON e.book_id = b.book_id
              JOIN media m ON m.edition_id = e.edition_id AND m.media_type = 'cover'
              WHERE b.is_published = 1 AND b.cover_url IS NULL AND m.url_or_path LIKE 'http%'
                -- 沒有檔名的網址(站台根網址、目錄)不是圖片,下載一定失敗,不要每天重試(Asana 1217982001242514)
                AND m.url_or_path NOT LIKE '%/'
              $srcCond
              GROUP BY b.book_id) t
        JOIN media m2 ON m2.media_id = t.media_id
        ORDER BY t.book_id";
$rows = $pdo->query($sql)->fetchAll();
$dead = $retryDead ? [] : dead_load();
$skipped = 0;
if ($dead) {
    $rows = array_values(array_filter($rows, function ($r) use ($dead, &$skipped) {
        $hit = ($dead[(int) $r['media_id']] ?? null) === $r['src'];
        if ($hit) $skipped++;
        return !$hit;
    }));
}
echo '待轉存:' . count($rows) . ' 本' . ($srcFilter ? "(僅 $srcFilter)" : '')
   . ($skipped ? "(另有 $skipped 本來源已 404,不再重試;要再試加 --retry-dead)" : '') . "\n";

$ok = $fail = $newDead = 0;
foreach ($rows as $i => $r) {
    if ($limit && ($ok + $fail) >= $limit) break;
    if ($dry) { echo "  [{$r['book_id']}] {$r['src']}\n"; $ok++; continue; }

    usleep(random_int(600000, 1200000));
    $img = null;
    $allGone = true;   // 每個候選網址都回 404/410 才算來源已無封面
    foreach (url_candidates($r['src']) as $cand) {
        $code = 0;
        $img = fetch_image($cand, $why, $code);
        if ($img) break;
        if ($code !== 404 && $code !== 410) $allGone = false;
    }
    if (!$img) {
        echo "  [下載失敗 " . ($why ?? '?') . "] book {$r['book_id']} {$r['src']}\n";
        $fail++;
        if ($allGone) { dead_add((int) $r['media_id'], $r['src'], $code); $newDead++; }
        continue;
    }
    [$body, $ext, $ct] = $img;
    $key = $prefix . $r['book_id'] . '.' . $ext;
    if (!r2_put($endpoint, $bucket, $key, $body, $ct, $r2['access_key_id'], $r2['secret_access_key'])) {
        echo "  [R2 上傳失敗] book {$r['book_id']}\n"; $fail++; continue;
    }
    $publicUrl = $public . '/' . $key;
    $pdo->prepare("UPDATE books SET cover_url = :u WHERE book_id = :id")
        ->execute([':u' => $publicUrl, ':id' => $r['book_id']]);
    $pdo->prepare("UPDATE media SET url_or_path = :u WHERE media_id = :m")
        ->execute([':u' => $publicUrl, ':m' => $r['media_id']]);
    $ok++;
    if ($ok % 50 === 0) echo "  進度:$ok 成功 / $fail 失敗(共 " . count($rows) . ")\n";
}
echo ($dry ? "[dry-run] " : "") . "完成:$ok 成功、$fail 失敗"
   . ($newDead ? "(其中 $newDead 本來源 404/410,記入 storage/covers_dead.tsv 不再重試)" : '')
   . "(其他失敗重跑會再試)\n";
