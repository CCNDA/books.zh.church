<?php
declare(strict_types=1);

/**
 * 書目詳情頁(/book/{id} 短網址,nginx rewrite → book.php?id=N)
 * PHP 僅負責 og/meta(社群分享預覽)與 404 狀態碼;內容由前端呼叫 /api/books/{id} 渲染。
 */

$id   = (int) ($_GET['id'] ?? 0);
$book = null;
$dbError = false;
if ($id > 0) {
    try {
        // 和 API GET /api/books/{id} 用同一個函式（app/lib/book_detail.php），伺服器輸出與 API 內容不會分岔
        require dirname(__DIR__) . '/app/lib/book_detail.php';
        $book = book_detail($id);
    } catch (Throwable $ex) {
        $book = null; // DB 異常時仍出頁面,由前端重試
        $dbError = true;
    }
}
if (!$book && !$dbError && $id > 0) {
    // 2026-10-20 被合併掉的書號 301 到保留的那本（Asana 1219483419251976）。
    // 表不存在或查詢失敗時當作沒有轉址，照原本回 404。
    try {
        $st = db()->prepare('SELECT new_book_id FROM book_redirects WHERE old_book_id = :id');
        $st->execute([':id' => $id]);
        $to = (int) $st->fetchColumn();
    } catch (Throwable $ex) {
        $to = 0;
    }
    if ($to > 0 && $to !== $id) {
        header('Location: /book/' . $to, true, 301);
        exit;
    }
}
if (!$book) {
    // DB 異常回 503（暫時無法服務），不要回 404：404 會讓搜尋引擎把書目頁移出索引
    http_response_code($dbError ? 503 : 404);
}

function e(?string $s): string
{
    return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES, 'UTF-8');
}

/*
 * ── 伺服器端輸出（Asana 1219388521666079、1219388805512172）──────────────
 * 熊哥 2026-10-11：「屬靈共同書目要符合 AIO SEO 的最佳設定，另外還要符合視障無障礙使用」。
 * 原本內文全靠下方 JavaScript 呼叫 API 才畫出來 → 不執行 JS 的 AI 爬蟲（GPTBot、ClaudeBot、PerplexityBot…）
 * 與部分報讀情境只看得到空頁。現在伺服器先輸出同樣的 HTML（格式照著 JS 的 render() 寫，兩邊要一起改），
 * 資料也嵌在頁面裡（#bookData），JS 直接拿來用、不再多打一次 API。
 */
const SSR_ROLE_NAMES = ['author' => '作者', 'editor' => '編者', 'translator' => '譯者', 'illustrator' => '繪者',
                        'foreword' => '序文', 'advisor' => '顧問', 'proofreader' => '校對', 'contributor' => '合著'];
const SSR_PLATFORM_NAMES = ['campus' => '校園書房', 'logos' => '基道 BookFinder'];

function ssr_meta_row(string $label, ?string $value, bool $html = false): string
{
    if ($value === null || $value === '') {
        return '';
    }
    return '<div><dt>' . e($label) . '</dt><dd>' . ($html ? $value : e($value)) . '</dd></div>';
}

function ssr_contributor_rows(array $b): string
{
    if (!empty($b['contributors'])) {
        $out = '';
        foreach ($b['contributors'] as $role => $ps) {
            $names = array_map(static function (array $p): string {
                $label = e($p['name']) . (($p['credit_text'] ?? '') !== '' && $p['credit_text'] !== $p['name'] ? '(' . e($p['credit_text']) . ')' : '');
                return $p['person_id'] ? '<a href="/person/' . (int) $p['person_id'] . '">' . $label . '</a>' : $label;
            }, $ps);
            $out .= ssr_meta_row(SSR_ROLE_NAMES[$role] ?? $role, implode('、', $names), true);
        }
        return $out;
    }
    return ssr_meta_row('作者', $b['author'] ?? null) . ssr_meta_row('譯者', $b['translator'] ?? null) . ssr_meta_row('編者', $b['editors'] ?? null);
}

function ssr_publishers(array $b): array
{
    $seen = [];
    foreach ($b['editions'] ?? [] as $ed) {
        if (!empty($ed['publisher_id']) && !empty($ed['publisher_name']) && !isset($seen[$ed['publisher_id']])) {
            $seen[$ed['publisher_id']] = $ed['publisher_name'];
        }
    }
    return $seen;
}

/** 另有簡體／正體版的連結（簡繁互連③）。 */
function ssr_related_editions(array $b): string
{
    $out = [];
    foreach ($b['related_editions'] ?? [] as $r) {
        $out[] = e($r['script']) . '版：<a href="/book/' . (int) $r['book_id'] . '">' . e($r['title']) . '</a>';
    }
    return implode('<br>', $out);
}

function ssr_publisher_links(array $b): string
{
    $seen = ssr_publishers($b);
    if ($seen) {
        $out = [];
        foreach ($seen as $pid => $name) {
            $out[] = '<a href="/publisher/' . (int) $pid . '">' . e($name) . '</a>';
        }
        return implode('、', $out);
    }
    return ($b['publisher'] ?? '') !== '' ? e($b['publisher']) : '';
}

function ssr_series(array $b): string
{
    $s = implode('、', array_map(static fn(array $x): string =>
        $x['series_name'] . ($x['series_number'] ? ' #' . $x['series_number'] : ''), $b['series_list'] ?? []));
    return $s !== '' ? $s : (string) ($b['series'] ?? '');
}

/** schema.org JSON-LD：Book＋BreadcrumbList。只放資料庫真的有的欄位，沒有就不寫（不猜）。 */
function ssr_jsonld(array $b, string $url): string
{
    $people = static function (array $b, string $role, ?string $flat): array {
        $names = array_column($b['contributors'][$role] ?? [], 'name');
        if (!$names && $flat) {
            $names = preg_split('/\s*[、，,／\/]\s*/u', $flat, -1, PREG_SPLIT_NO_EMPTY);
        }
        return array_map(static fn(string $n): array => ['@type' => 'Person', 'name' => $n], $names);
    };
    $book = ['@type' => 'Book', '@id' => $url . '#book', 'url' => $url, 'name' => $b['title']];
    if (!empty($b['subtitle'])) { $book['alternativeHeadline'] = $b['subtitle']; }
    if ($a = $people($b, 'author', $b['author'] ?? null)) { $book['author'] = $a; }
    if ($t = $people($b, 'translator', $b['translator'] ?? null)) { $book['translator'] = $t; }
    $pubs = array_values(ssr_publishers($b)) ?: (($b['publisher'] ?? '') !== '' ? [$b['publisher']] : []);
    if ($pubs) { $book['publisher'] = ['@type' => 'Organization', 'name' => $pubs[0]]; }
    if (!empty($b['publish_date'])) { $book['datePublished'] = $b['publish_date']; }
    if ($isbn = ($b['isbn13'] ?: ($b['isbn10'] ?? ''))) { $book['isbn'] = $isbn; }
    if (!empty($b['page_count'])) { $book['numberOfPages'] = (int) $b['page_count']; }
    $bind = (string) ($b['binding'] ?? '');
    if (str_contains($bind, '精')) { $book['bookFormat'] = 'https://schema.org/Hardcover'; }
    elseif (str_contains($bind, '平')) { $book['bookFormat'] = 'https://schema.org/Paperback'; }
    elseif (str_contains($bind, '電子')) { $book['bookFormat'] = 'https://schema.org/EBook'; }
    $lang = (string) ($b['language'] ?? '');
    if ($lang !== '') {
        $book['inLanguage'] = str_contains($lang, '簡') ? 'zh-Hans' : (str_contains($lang, '英') ? 'en' : 'zh-Hant');
    }
    if (!empty($b['cover_url'])) { $book['image'] = $b['cover_url']; }
    $desc = trim((string) ($b['summary_short'] ?: ($b['summary'] ?? '')));
    if ($desc !== '') { $book['description'] = mb_substr(preg_replace('/\s+/u', ' ', $desc), 0, 300, 'UTF-8'); }
    if (!empty($b['category_name'])) { $book['genre'] = $b['category_name']; }

    $crumbs = [['@type' => 'ListItem', 'position' => 1, 'name' => '書目', 'item' => 'https://books.zh.church/']];
    if (!empty($b['category_name'])) {
        $crumbs[] = ['@type' => 'ListItem', 'position' => 2, 'name' => $b['category_name'], 'item' => 'https://books.zh.church/category/' . (int) $b['category_id']];
    }
    $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => $b['title'], 'item' => $url];

    $graph = ['@context' => 'https://schema.org', '@graph' => [$book, ['@type' => 'BreadcrumbList', 'itemListElement' => $crumbs]]];
    return json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
}

$title = $book ? $book['title'] : '找不到此書';
$desc  = '';
if ($book) {
    $desc = $book['summary_short'] ?: mb_substr((string) ($book['summary'] ?? ''), 0, 150, 'UTF-8');
    if ($book['author']) {
        $desc = $book['author'] . '著。' . $desc;
    }
    // 分享預覽（TG／LINE／FB）的描述一行就好：簡介裡的換行、連續空白收成一個空白（熊叔叔 2026-12-23 TG 傳 42551 預覽）
    $desc = trim(preg_replace('/\s+/u', ' ', $desc) ?? $desc); // 簡介有不合法 UTF-8 時 preg_replace 回 null：保留原文（小布 12/23）
}
// 分享預覽用的圖：有書封用書封，沒有用網站預設圖。補 secure_url／type／alt 和 twitter:image，
// 讓 TG 等抓預覽的程式更確定這張是主圖（熊叔叔 12/23：TG 預覽出現網站圖示、不是書封）
$ogImage = ($book && $book['cover_url']) ? $book['cover_url'] : 'https://books.zh.church/assets/og-image.png';
$ogImageType = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'][strtolower(pathinfo((string) parse_url($ogImage, PHP_URL_PATH), PATHINFO_EXTENSION))] ?? '';
$ogImageAlt = $book ? $title . ' 書封' : '屬靈共同書目';
$ogUrl = 'https://books.zh.church/book/' . $id;
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<!-- Google Analytics（GA4 G-58CPNJ5D6F，熊哥 2026-10-11；Asana 1219388348551239）。只裝前台，後台 /admin/ 不裝。 -->
<script async src="https://www.googletagmanager.com/gtag/js?id=G-58CPNJ5D6F"></script>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','G-58CPNJ5D6F');</script>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?>|屬靈共同書目</title>
<meta name="description" content="<?= e($desc) ?>">
<meta property="og:site_name" content="屬靈共同書目">
<meta property="og:type" content="book">
<meta property="og:title" content="<?= e($title) ?>">
<meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($ogUrl) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<?php if (str_starts_with($ogImage, 'https://')): ?>
<meta property="og:image:secure_url" content="<?= e($ogImage) ?>">
<?php endif; ?>
<?php if ($ogImageType !== ''): ?>
<meta property="og:image:type" content="<?= e($ogImageType) ?>">
<?php endif; ?>
<meta property="og:image:alt" content="<?= e($ogImageAlt) ?>">
<meta name="twitter:card" content="summary">
<meta name="twitter:image" content="<?= e($ogImage) ?>">
<meta name="twitter:image:alt" content="<?= e($ogImageAlt) ?>">
<link rel="canonical" href="<?= e($ogUrl) ?>">
<link rel="icon" type="image/svg+xml" href="/assets/logo-books.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32x32.png">
<link rel="icon" type="image/png" sizes="16x16" href="/assets/favicon-16x16.png">
<link rel="shortcut icon" href="/assets/favicon.ico">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">
<link rel="manifest" href="/assets/site.webmanifest">
<meta name="theme-color" content="#177da8">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@500;700&family=Noto+Sans+TC:wght@400;500;700&display=swap" rel="stylesheet">
<style>
:root{
  --paper:#f2f6f9; --card:#ffffff; --ink:#14303c; --ink-soft:#5c7482;
  --gold:#0e6d94; --gold-soft:#f0c04a; --line:#e2e8ee; --accent:#177da8;
}
*{box-sizing:border-box}
[hidden]{display:none!important}
body{margin:0;background:var(--paper);color:var(--ink);
  font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.7}
a{color:inherit;text-decoration:none}
.serif{font-family:"Noto Serif TC","PMingLiU",serif}

header{border-bottom:3px double var(--gold-soft);background:var(--card)}
.hd-inner{max-width:1080px;margin:0 auto;padding:20px 20px 14px;
  display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap}
.hd-title{margin:0;font-size:1.35rem;letter-spacing:.12em;font-weight:700;line-height:normal}
.hd-title a{display:inline-flex;align-items:center;gap:.4em;color:var(--ink)}
.brand-logo{height:34px;width:34px;flex:0 0 auto}
.hd-nav{font-size:.88rem;color:var(--ink-soft)}
.hd-nav a:hover{color:var(--gold)}

.crumb{max-width:1080px;margin:16px auto 0;padding:0 20px;font-size:.85rem;color:var(--ink-soft)}
.crumb a:hover{color:var(--gold)}

.wrap{max-width:1080px;margin:18px auto 0;padding:0 20px;display:flex;gap:32px;align-items:flex-start}
.cover{flex:0 0 200px;height:280px;border-radius:8px;overflow:hidden;position:relative;
  background:linear-gradient(150deg,#2f8fb8,#14617f);box-shadow:0 6px 18px rgba(20,48,60,.25)}
.cover img{width:100%;height:100%;object-fit:contain;display:block;background:#fff}
.cover .ph{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;
  color:#e9f4fa;font-size:4rem;font-family:"Noto Serif TC",serif;text-shadow:0 1px 3px rgba(0,0,0,.3)}
.cover .ph::after{content:"";position:absolute;left:18px;top:0;bottom:0;width:1px;background:rgba(255,255,255,.25)}

.info{flex:1;min-width:0}
h1{margin:0 0 4px;font-size:1.7rem;line-height:1.4}
.subtitle{color:var(--ink-soft);font-size:1.05rem;margin-bottom:2px}
.original{color:var(--ink-soft);font-size:.88rem;font-style:italic;margin-bottom:12px}
.meta{margin:14px 0 0;border-top:1px solid var(--line)}
.meta div{display:flex;padding:7px 0;border-bottom:1px solid var(--line);font-size:.92rem}
.meta dt{flex:0 0 92px;color:var(--ink-soft)}
.meta dd{margin:0;flex:1}
.meta a{color:var(--gold);border-bottom:1px dotted var(--gold-soft)}
.tagrow{margin-top:14px;display:flex;gap:8px;flex-wrap:wrap}
.tag{font-size:.8rem;color:var(--gold);border:1px solid var(--gold-soft);
  border-radius:999px;padding:3px 12px;background:rgba(240,192,74,.06)}
.btns{margin-top:18px;display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-block;padding:9px 20px;border-radius:8px;font-size:.92rem;cursor:pointer;
  border:1px solid var(--gold);color:var(--gold);background:none;font-family:inherit}
.btn:hover{background:rgba(240,192,74,.08)}
.btn.primary{background:var(--accent);border-color:var(--accent);color:#fff}
.btn.primary:hover{background:#14617f}
.btn.off{border-color:var(--line);color:var(--ink-soft);background:var(--paper);cursor:default}
.btn.off:hover{background:var(--paper)}
.btn.primary.oos{background:#6b8794;border-color:#6b8794}
.btn.primary.oos:hover{background:#5a7480}
.shelf-wrap{position:relative;margin:10px 0 6px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.shelf-btn{min-height:38px;padding:6px 16px}
.shelf-btn.on{background:rgba(14,109,148,.1);font-weight:500}
.shelf-menu{position:absolute;top:100%;left:0;margin-top:4px;z-index:30;min-width:170px;background:var(--card);border:1px solid var(--line);border-radius:8px;box-shadow:0 8px 22px rgba(20,48,60,.16);padding:6px}
.shelf-menu button,.shelf-menu a{display:block;width:100%;text-align:left;padding:8px 12px;border:0;background:none;color:var(--ink);font:inherit;font-size:.9rem;border-radius:6px;cursor:pointer;text-decoration:none}
.shelf-menu button:hover,.shelf-menu a:hover{background:var(--paper)}
.shelf-menu .danger{color:#b42318}
.shelf-menu hr{border:0;border-top:1px solid var(--line);margin:4px 0}
.shelf-msg{font-size:.85rem;color:var(--ink-soft)}

.sec{max-width:1080px;margin:34px auto 0;padding:0 20px}
.sec h2{font-size:1.15rem;margin:0 0 12px;border-left:4px solid var(--gold);padding-left:10px;letter-spacing:.08em}
.sec .body{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:18px 22px;font-size:.95rem}
.summary{white-space:pre-wrap}
.linklist{list-style:none;margin:0;padding:0}
.linklist li{padding:6px 0;border-bottom:1px dashed var(--line)}
.linklist li:last-child{border-bottom:0}
.linklist a{color:var(--gold)}
.linklist .note{color:var(--ink-soft);font-size:.85rem;margin-left:8px}

.msg{max-width:1080px;margin:70px auto;padding:0 20px;text-align:center;color:var(--ink-soft)}
.msg .big{font-size:2.4rem;margin-bottom:10px}
.msg a{color:var(--gold)}

footer{margin-top:60px;border-top:1px solid var(--line);background:var(--card)}
.ft{max-width:1080px;margin:0 auto;padding:22px 20px;font-size:.82rem;color:var(--ink-soft);
  display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
.ft a{color:var(--gold)}
.ft-logo{width:26px;height:26px;border-radius:4px;flex:0 0 auto}

@media (max-width:680px){
  .wrap{flex-direction:column;align-items:center}
  .info{width:100%}
  h1{font-size:1.4rem}
}
/* 無障礙：連結不能只靠顏色區分（WCAG 1.4.1） */
.hd-nav a,.ft a,main p a,main li a{text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:3px;text-decoration-color:rgba(14,109,148,.4)}
/* 無障礙：跳到主要內容（WCAG 2.4.1）、鍵盤焦點看得見（2.4.7） */
.skip{position:absolute;left:-9999px;top:8px;z-index:100;background:#14303c;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none}
.skip:focus{left:12px}
:focus-visible{outline:3px solid #f0c04a;outline-offset:2px}
/* 手機好點（v1.27.1）：連結與標籤可點高度至少 24px（WCAG 2.2 2.5.8）；搜尋鈕的字不斷成兩行 */
header nav a,footer a,.crumb a{display:inline-block;min-height:24px;line-height:24px}
.tag{display:inline-flex;align-items:center;min-height:24px;box-sizing:border-box}
.search-box button{white-space:nowrap}
/* M2-3 讀者評分與短評 */
.rv-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding-bottom:14px;border-bottom:1px solid var(--line)}
.rv-avg{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
.rv-avg-num{font-size:1.8rem;font-weight:700;color:var(--ink)}
.rv-stars{color:#d98a00;letter-spacing:1px}
.rv-cnt,.rv-date,.rv-hint{color:var(--ink-soft);font-size:.86rem}
.rv-sort{display:flex;gap:6px}
.rv-sort-btn{padding:6px 12px;min-height:32px;border-radius:6px;border:1px solid var(--line);background:var(--paper);color:var(--ink);cursor:pointer;font:inherit;font-size:.86rem}
.rv-sort-btn.on{background:var(--accent);border-color:var(--accent);color:#fff}
.rv-guest{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:16px 0;border-bottom:1px solid var(--line)}
.rv-form,.rv-mine{padding:16px 0;border-bottom:1px solid var(--line)}
.rv-form-row{display:flex;align-items:center;gap:8px;margin-bottom:10px;flex-wrap:wrap}
.rv-label{display:block;font-size:.9rem;font-weight:600;margin-bottom:6px}
.rv-star-group{display:inline-flex;gap:4px}
.rv-star-pick{width:36px;height:36px;border-radius:6px;border:1px solid var(--line);background:var(--paper);color:var(--ink-soft);font-size:1.25rem;line-height:1;cursor:pointer}
.rv-star-pick.on{color:#d98a00;border-color:#d98a00;background:#fffaf0}
.rv-textarea{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:8px;font:inherit;font-size:.94rem;line-height:1.65;resize:vertical;background:#fff;color:var(--ink)}
.rv-form-foot{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-top:8px}
.rv-counter{font-size:.84rem;color:var(--ink-soft)}
.rv-counter.ok{color:#157347;font-weight:600}
.rv-form-actions,.rv-mine-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.rv-sm{padding:6px 14px;min-height:34px;font-size:.86rem}
.rv-danger{border-color:#b42318;color:#b42318}
.rv-danger:hover{background:rgba(180,35,24,.06)}
.rv-msg{margin:8px 0 0;font-size:.86rem;color:#b42318}
.rv-mine-hd{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px}
.rv-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:.78rem}
.rv-badge.pub{background:#e6f4ea;color:#137333}
.rv-badge.hidden{background:#fce8e6;color:#b42318}
.rv-badge.pending{background:#fef7e0;color:#8a4500}
.rv-list{list-style:none;margin:0;padding:0}
.rv-card{padding:16px 0;border-bottom:1px dashed var(--line)}
.rv-card:last-child{border-bottom:0}
.rv-card-hd{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px}
.rv-av{width:28px;height:28px;border-radius:50%;object-fit:cover;flex:0 0 auto}
.rv-av-ph{display:inline-flex;align-items:center;justify-content:center;background:#2f8fb8;color:#fff;font-size:.82rem;font-weight:600}
.rv-author{font-weight:600;font-size:.92rem}
.rv-body{margin:0 0 10px;white-space:pre-wrap;word-break:break-word;line-height:1.75}
.rv-card-ft{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.rv-act{padding:5px 11px;min-height:30px;border-radius:6px;border:1px solid var(--line);background:var(--paper);color:var(--ink);cursor:pointer;font:inherit;font-size:.84rem}
.rv-act.on{background:#e6f2f8;border-color:var(--accent);color:var(--accent);font-weight:600}
.rv-act-report{color:var(--ink-soft)}
.rv-report-form{margin-top:10px;padding:12px;border-radius:8px;background:var(--paper);display:flex;gap:8px;flex-wrap:wrap;align-items:center;font-size:.86rem}
.rv-report-form select,.rv-report-form input[type=text]{padding:6px 8px;border:1px solid var(--line);border-radius:6px;font:inherit;background:#fff;color:var(--ink)}
.rv-report-form input[type=text]{flex:1 1 200px;min-width:160px}
.rv-pager{display:flex;justify-content:center;align-items:center;gap:12px;margin-top:16px}
/* M3-2 各地心得與影片 */
.er-list{list-style:none;margin:0;padding:0;display:grid;gap:16px}
.er-card{padding:16px;border:1px solid var(--line);border-radius:10px;background:var(--paper)}
.er-card-meta{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;font-size:.84rem;color:var(--ink-soft)}
.er-badge{display:inline-flex;align-items:center;padding:2px 9px;border-radius:999px;font-size:.76rem;font-weight:600}
.er-badge-article{background:#e6f2f8;color:var(--gold)}
.er-badge-video{background:#fef3e2;color:#8a4500}
.er-source{font-weight:500;color:var(--ink)}
.er-date{color:var(--ink-soft)}
.er-title{margin:0 0 8px;font-size:1.02rem;line-height:1.5;font-weight:600}
.er-title a{display:inline-block;min-height:24px;color:var(--gold);text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:3px;text-decoration-color:rgba(14,109,148,.45)}
.er-title a:hover{color:var(--ink)}
.er-summary{margin:0;font-size:.92rem;line-height:1.7;color:var(--ink);word-break:break-word}
.er-video-wrap{position:relative;width:100%;max-width:640px;aspect-ratio:16/9;margin:10px 0;border-radius:8px;overflow:hidden;background:#0f172a}
.er-iframe{position:absolute;inset:0;width:100%;height:100%;border:0}
.er-empty{margin:0;font-size:.9rem;color:var(--ink-soft)}
.er-pager{display:flex;justify-content:center;align-items:center;gap:12px;margin-top:16px}
</style>
<?php if ($book): ?>
<?php if (($ld = ssr_jsonld($book, $ogUrl)) !== ''): ?><script type="application/ld+json"><?= $ld ?></script><?php endif; ?>
<?php endif; ?>
</head>
<body>
<a class="skip" href="#main">跳到主要內容</a>
<header>
  <div class="hd-inner">
    <div class="hd-title serif"><a href="/"><img class="brand-logo" src="/assets/logo-books.svg" alt="" aria-hidden="true">屬靈共同書目</a></div>
    <nav class="hd-nav"><a href="/">書目瀏覽</a> ・ <a href="/about.html">關於本站</a> ・ <a href="/me.php">會員登入</a> ・ <a href="#" id="langToggle" aria-label="簡繁體切換"></a></nav>
  </div>
</header>

<main id="main">
<?php if ($book): $b = $book; ?>
<nav class="crumb" id="crumb" aria-label="麵包屑"><a href="/">書目</a> › <?php if ($b['category_name']): ?><a href="/category/<?= (int) $b['category_id'] ?>"><?= e($b['category_name']) ?></a> › <?php endif; ?><?= e($b['title']) ?></nav>
<article class="wrap" id="wrap">
  <div class="cover" id="cover"><?php if ($b['cover_url']): ?><img src="<?= e($b['cover_url']) ?>" alt="<?= e($b['title']) ?> 封面" data-ph="<?= e(mb_substr($b['title'], 0, 1, 'UTF-8')) ?>" onerror="var d=document.createElement('div');d.className='ph';d.textContent=this.dataset.ph;this.replaceWith(d)"><?php else: ?><div class="ph"><?= e(mb_substr($b['title'], 0, 1, 'UTF-8')) ?></div><?php endif; ?></div>
  <div class="info">
    <h1 class="serif" id="bTitle"><?= e($b['title']) ?></h1>
    <div class="subtitle" id="bSubtitle"<?= $b['subtitle'] ? '' : ' hidden' ?>><?= e($b['subtitle']) ?></div>
    <div class="original" id="bOriginal"<?= $b['original_title'] ? '' : ' hidden' ?>><?= e($b['original_title']) ?></div>
    <div class="shelf-wrap" id="shelfWrap"><button type="button" class="btn shelf-btn" id="shelfBtn" aria-haspopup="menu" aria-expanded="false">📚 加入書庫</button><div class="shelf-menu" id="shelfMenu" role="menu" hidden></div><span class="shelf-msg" id="shelfMsg" role="status" aria-live="polite"></span></div>
    <dl class="meta" id="bMeta"><?=
        ssr_contributor_rows($b)
      . ssr_meta_row('出版社', ssr_publisher_links($b), true)
      . ssr_meta_row('出版日期', $b['publish_date'])
      . ssr_meta_row('系列', ssr_series($b))
      . ssr_meta_row('頁數', $b['page_count'] !== null ? (string) $b['page_count'] : null)
      . ssr_meta_row('裝訂', $b['binding'])
      . ssr_meta_row('語言', $b['language'])
      . ssr_meta_row('ISBN', implode('、', array_filter([$b['isbn13'], $b['isbn10']])))
      . ssr_meta_row('版本說明', $b['edition_statement'])
      . ssr_meta_row('另有版本', ssr_related_editions($b), true)
    ?></dl>
    <div class="tagrow" id="bTags"><?php
      if ($b['category_name']) { echo '<a class="tag" href="/category/' . (int) $b['category_id'] . '">' . e($b['category_name']) . '</a>'; }
      foreach ($b['subjects'] ?? [] as $su) { echo '<span class="tag">' . e($su['label'] ?: $su['code']) . '</span>'; }
    ?></div>
    <div class="btns" id="bBtns"><?php
      foreach ($b['buy_links'] ?? [] as $l) {
          $url = is_string($l) ? $l : (string) ($l['url'] ?? '');
          if ($url === '' || !preg_match('#^https?://#i', $url)) { continue; }
          $label = is_string($l) ? '購書連結' : ($l['label'] ?: (SSR_PLATFORM_NAMES[$l['platform'] ?? ''] ?? ($l['platform'] ?: '購書連結')));
          $note = is_string($l) ? '' : (string) ($l['note'] ?? '');
          $st = is_string($l) ? null : ($l['status'] ?? null);
          // 2026-11-26 小芯：已下架不給購買鈕；缺貨標示、連結照留（Asana 1220919560670331）
          if ($st === 'discontinued') { echo '<span class="btn off" aria-disabled="true">' . e($label) . '：已下架</span>'; continue; }
          echo '<a class="btn primary' . ($st === 'out_of_stock' ? ' oos' : '') . '" href="' . e($url) . '"' . ($note !== '' ? ' title="' . e($note) . '"' : '') . ' target="_blank" rel="noopener nofollow">🛒 ' . e($label) . ($st === 'out_of_stock' ? '（缺貨）' : '') . '</a>';
      }
    ?><button class="btn" id="copyBtn">🔗 複製本頁連結</button></div>
  </div>
</article>
<section class="sec" id="secSummary"<?= $b['summary'] ? '' : ' hidden' ?>><h2 class="serif">內容簡介</h2><div class="body summary" id="bSummary"><?= e($b['summary']) ?></div></section>
<?php
  $linkItems = '';
  foreach ($b['links'] ?? [] as $l) {
      if (!preg_match('#^https?://#i', (string) $l['url'])) { continue; }
      $linkItems .= '<li><a href="' . e($l['url']) . '" target="_blank" rel="noopener nofollow">' . e(SSR_PLATFORM_NAMES[$l['platform'] ?? ''] ?? ($l['platform'] ?: ($l['link_type'] ?: $l['url']))) . '</a>'
                  . ($l['note'] ? '<span class="note">' . e($l['note']) . '</span>' : '') . '</li>';
  }
  $edItems = '';
  foreach ($b['editions'] ?? [] as $ed) {
      $bits = implode('・', array_map('e', edition_main_bits($ed)));   // 全空時顯示來源名稱(Asana 1221429119431127)
      $ids = implode('、', array_map(static fn($i) => e($i['type']) . ' ' . e($i['value']), $ed['identifiers'] ?? []));
      $fps = implode('、', array_map(static fn($f) => implode(' ', array_map('e', array_filter([$f['media_type'], $f['price'] !== null ? trim(($f['currency'] ?? '') . ' ' . $f['price']) : null]))), $ed['formats'] ?? []));
      $edItems .= '<li>' . $bits . ($ids !== '' ? '<span class="note">' . $ids . '</span>' : '') . ($fps !== '' ? '<span class="note">' . $fps . '</span>' : '') . '</li>';
  }
?>
<section class="sec" id="secLinks"<?= $linkItems !== '' ? '' : ' hidden' ?>><h2 class="serif">延伸連結</h2><div class="body"><ul class="linklist" id="bLinks"><?= $linkItems ?></ul></div></section>
<section class="sec" id="secEditions"<?= $edItems !== '' ? '' : ' hidden' ?>><h2 class="serif">版本資訊</h2><div class="body"><ul class="linklist" id="bEditions"><?= $edItems ?></ul></div></section>
<section class="sec" id="secReviews" hidden><h2 class="serif">讀者評分與短評</h2><div class="body" id="bReviews"></div></section>
<section class="sec" id="secExternalReviews" aria-labelledby="erHeading" hidden><h2 class="serif" id="erHeading">各地心得與影片</h2><div class="body" id="bExternalReviews"></div></section>
<div class="msg" id="msg" hidden></div>
<script type="application/json" id="bookData"><?= json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null' ?></script>
<?php elseif ($dbError): ?>
<?php /* DB 異常：留空殼給前端重試打 API（找不到書時不輸出空殼，頁面只留一個 h1） */ ?>
<div class="crumb" id="crumb" hidden></div>
<div class="wrap" id="wrap" hidden>
  <div class="cover" id="cover"></div>
  <div class="info">
    <h1 class="serif" id="bTitle"></h1>
    <div class="subtitle" id="bSubtitle" hidden></div>
    <div class="original" id="bOriginal" hidden></div>
    <div class="shelf-wrap" id="shelfWrap"><button type="button" class="btn shelf-btn" id="shelfBtn" aria-haspopup="menu" aria-expanded="false">📚 加入書庫</button><div class="shelf-menu" id="shelfMenu" role="menu" hidden></div><span class="shelf-msg" id="shelfMsg" role="status" aria-live="polite"></span></div>
    <dl class="meta" id="bMeta"></dl>
    <div class="tagrow" id="bTags"></div>
    <div class="btns" id="bBtns"></div>
  </div>
</div>
<div class="sec" id="secSummary" hidden><h2 class="serif">內容簡介</h2><div class="body summary" id="bSummary"></div></div>
<div class="sec" id="secLinks" hidden><h2 class="serif">延伸連結</h2><div class="body"><ul class="linklist" id="bLinks"></ul></div></div>
<div class="sec" id="secEditions" hidden><h2 class="serif">版本資訊</h2><div class="body"><ul class="linklist" id="bEditions"></ul></div></div>
<div class="msg" id="msg" hidden></div>
<?php else: ?>
<div class="msg" id="msg" data-notfound="1"><div class="big">📖</div><h1 style="font-size:1rem;font-weight:400;margin:0">找不到這本書,可能已下架或網址有誤。</h1><p><a href="/">← 回書目瀏覽</a></p></div>
<?php endif; ?>
</main>
<?php if ($book) { require_once dirname(__DIR__) . "/app/lib/ads.php"; echo ads_block(); } ?>
<footer><div class="ft">
  <span style="display:inline-flex;align-items:center;gap:8px"><img class="ft-logo" src="/assets/logo-ccnda.png" alt="CCNDA">© 2026 <a href="https://www.ccnda.org" target="_blank" rel="noopener">中華基督教網路發展協會(CCNDA)</a></span>
  <span><a href="/about.html">關於本站</a> ・ <a href="/api.html">開放 API</a> ・ <a href="/changelog.php" title="版本更新紀錄"><?php require_once dirname(__DIR__) . '/app/lib/release.php'; $ver = app_version(); echo $ver !== '' ? 'v' . htmlspecialchars($ver, ENT_QUOTES, 'UTF-8') : '版本資訊'; ?></a></span>
</div></footer>

<script src="<?= asset_url('/assets/lang.js') ?>"></script>
<script src="<?= asset_url('/assets/reviews.js') ?>" defer></script>
<script src="<?= asset_url('/assets/external-reviews.js') ?>" defer></script>
<script>
"use strict";
const API = "/api";
const bookId = (location.pathname.match(/\/book\/(\d+)/) || [])[1]
            || new URLSearchParams(location.search).get("id");

const $ = id => document.getElementById(id);
const esc = s => String(s ?? "").replace(/[&<>"']/g,
  c => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
/* 網址屬性（href、src）用 attr() 組：原始 HTML（還沒跑 JS）裡屬性值不能直接寫樣板變數，
   Google 會把樣板字串當網址去爬（如舊的查詢參數網址帶 %24%7Bb.category_id%7D；Asana 1221826502188304）。
   值一律 esc，畫出來的 DOM 跟原本一樣；tools/test_template_href.php 檢查。 */
const attr = (name, v) => ` ${name}="${esc(v)}"`;
const show = (id, on) => { $(id).hidden = !on; };
// 購書鈕、延伸連結只輸出 http／https 網址，跟上面伺服器端 preg_match('#^https?://#i') 同一規則（不 trim）；
// 其他（javascript:、data:、//host…）回 null，那顆鈕／那條連結整個不出（Asana 1221826515921283）
const safeUrl = u => typeof u === "string" && /^https?:\/\//i.test(u) ? u : null;

function metaRow(label, value, html){
  if (value === null || value === undefined || value === "") return "";
  return `<div><dt>${esc(label)}</dt><dd>${html ? value : esc(value)}</dd></div>`;
}

/* 貢獻者:正規化 contributors 優先,平面欄位後備 */
const ROLE_NAMES = { author:"作者", editor:"編者", translator:"譯者", illustrator:"繪者",
  foreword:"序文", advisor:"顧問", proofreader:"校對", contributor:"合著" };
const PLATFORM_NAMES = { campus:"校園書房", logos:"基道 BookFinder" };
function contributorRows(b){
  if (b.contributors){
    return Object.entries(b.contributors).map(([role, ps]) =>
      metaRow(ROLE_NAMES[role] || role,
        ps.map(p => {
          const label = esc(p.name) + (p.credit_text && p.credit_text !== p.name ? "(" + esc(p.credit_text) + ")" : "");
          return p.person_id ? `<a${attr("href", "/person/" + Number(p.person_id))}>${label}</a>` : label;
        }).join("、"),
        true)  // html:名稱已逐一 esc
    ).join("");
  }
  return metaRow("作者", b.author) + metaRow("譯者", b.translator) + metaRow("編者", b.editors);
}

/* 出版社:有 publisher_id 則做連結(可多版本多出版社),否則純文字後備 */
/* 另有簡體／正體版（簡繁互連③，API related_editions） */
function relatedEditions(b){
  return (b.related_editions || []).map(r =>
    `${esc(r.script)}版：<a${attr("href", "/book/" + Number(r.book_id))}>${esc(r.title)}</a>`).join("<br>");
}

function publisherLinks(b){
  const seen = new Map();
  for (const ed of (b.editions || [])){
    if (ed.publisher_id && ed.publisher_name && !seen.has(ed.publisher_id))
      seen.set(ed.publisher_id, ed.publisher_name);
  }
  if (seen.size)
    return [...seen].map(([pid, name]) =>
      `<a${attr("href", "/publisher/" + Number(pid))}>${esc(name)}</a>`).join("、");
  return b.publisher ? esc(b.publisher) : "";
}

function render(b){
  document.title = b.title + "|屬靈共同書目";
  $("crumb").innerHTML = `<a href="/">書目</a> › ` +
    (b.category_name ? `<a${attr("href", "/category/" + Number(b.category_id))}>${esc(b.category_name)}</a> › ` : "") +
    esc(b.title);
  show("crumb", true);

  $("cover").innerHTML = b.cover_url
    ? `<img${attr("src", b.cover_url)} alt="${esc(b.title)} 封面"
        data-ph="${esc(b.title.charAt(0))}" onerror="var d=document.createElement('div');d.className='ph';d.textContent=this.dataset.ph;this.replaceWith(d)">`
    : `<div class="ph">${esc(b.title.charAt(0))}</div>`;

  $("bTitle").textContent = b.title;
  if (b.subtitle){ $("bSubtitle").textContent = b.subtitle; show("bSubtitle", true); }
  if (b.original_title){ $("bOriginal").textContent = b.original_title; show("bOriginal", true); }

  const series = (b.series_list || []).map(s =>
    s.series_name + (s.series_number ? " #" + s.series_number : "")).join("、")
    || b.series || "";
  $("bMeta").innerHTML =
    contributorRows(b) +
    metaRow("出版社", publisherLinks(b), true) +
    metaRow("出版日期", b.publish_date) +
    metaRow("系列", series) +
    metaRow("頁數", b.page_count) +
    metaRow("裝訂", b.binding) +
    metaRow("語言", b.language) +
    metaRow("ISBN", [b.isbn13, b.isbn10].filter(Boolean).join("、")) +
    metaRow("版本說明", b.edition_statement) +
    metaRow("另有版本", relatedEditions(b), true);

  const tags = [];
  if (b.category_name) tags.push(`<a class="tag"${attr("href", "/category/" + Number(b.category_id))}>${esc(b.category_name)}</a>`);
  for (const su of (b.subjects || [])) tags.push(`<span class="tag">${esc(su.label || su.code)}</span>`);
  $("bTags").innerHTML = tags.join("");

  // 購書連結:API 已彙整所有來源(校園/基道/未來新增,{platform,label,url,note});容忍舊格式字串
  const btns = [];
  for (const l of (Array.isArray(b.buy_links) ? b.buy_links : [])){
    const url = safeUrl(typeof l === "string" ? l : l.url);
    if (!url) continue;
    const label = typeof l === "string" ? "購書連結" : (l.label || PLATFORM_NAMES[l.platform] || l.platform || l.name || "購書連結");
    const note = typeof l === "string" ? "" : (l.note || "");
    const st = typeof l === "string" ? null : (l.status || null);
    // 2026-11-26 小芯：已下架不給購買鈕；缺貨標示、連結照留（跟上面伺服器端同一規則）
    if (st === "discontinued"){ btns.push(`<span class="btn off" aria-disabled="true">${esc(label)}：已下架</span>`); continue; }
    btns.push(`<a class="btn primary${st === "out_of_stock" ? " oos" : ""}"${attr("href", url)}${note ? ` title="${esc(note)}"` : ""} target="_blank" rel="noopener nofollow">🛒 ${esc(label)}${st === "out_of_stock" ? "（缺貨）" : ""}</a>`);
  }
  btns.push(`<button class="btn" id="copyBtn">🔗 複製本頁連結</button>`);
  $("bBtns").innerHTML = btns.join("");
  $("copyBtn").addEventListener("click", async () => {
    try { await navigator.clipboard.writeText(document.querySelector('link[rel="canonical"]').href);
          $("copyBtn").textContent = "✓ 已複製"; } catch(_){}
  });
  show("wrap", true);

  if (b.summary){ $("bSummary").textContent = b.summary; show("secSummary", true); }

  // 延伸連結(推薦影音/文章 + 版本層連結)
  const links = (b.links || []).filter(l => safeUrl(l.url)).map(l =>
    `<li><a${attr("href", l.url)} target="_blank" rel="noopener nofollow">${esc(PLATFORM_NAMES[l.platform] || l.platform || l.link_type || l.url)}</a>` +
    (l.note ? `<span class="note">${esc(l.note)}</span>` : "") + `</li>`).join("");
  if (links){ $("bLinks").innerHTML = links; show("secLinks", true); }

  // 版本資訊
  const eds = (b.editions || []).map(ed => {
    let parts = [ed.publisher_name, ed.publish_date, ed.edition_statement, ed.binding,
      ed.page_count ? ed.page_count + " 頁" : null].filter(Boolean);
    if (!parts.length && (ed.source_label || ed.source)) parts = [ed.source_label || ed.source]; // 購書管道版本主文字全空 → 顯示來源名稱
    const bits = parts.map(esc).join("・");
    const ids = (ed.identifiers || []).map(i => `${esc(i.type)} ${esc(i.value)}`).join("、");
    const fps = (ed.formats || []).map(f =>
      [f.media_type, f.price !== null && f.price !== undefined ? (f.currency || "") + " " + f.price : null]
      .filter(Boolean).map(esc).join(" ")).join("、");
    return `<li>${bits}${ids ? `<span class="note">${ids}</span>` : ""}${fps ? `<span class="note">${esc(fps)}</span>` : ""}</li>`;
  }).join("");
  if (eds){ $("bEditions").innerHTML = eds; show("secEditions", true); }
}

async function main(){
  // 伺服器已輸出內容並嵌入資料（#bookData）：直接用，不再打 API；伺服器已判定找不到（data-notfound）就不用再查
  const embedded = $("bookData");
  const data = embedded ? JSON.parse(embedded.textContent) : null;
  if (data){
    render(data);
  } else {
    if ($("msg").dataset.notfound) return;
    if (!bookId){ return fail(); }
    let r;
    try { r = await fetch(API + "/books/" + bookId); } catch(_){ return fail(); }
    if (!r.ok) return fail(r.status === 404);
    const j = await r.json();
    if (!j.data) return fail();
    render(j.data);
  }

  // 點閱遙測:僅站外直達/分享進入時記(站內卡片點擊已在清單頁記過)
  const ref = document.referrer;
  if (!ref || new URL(ref).host !== location.host){
    try { navigator.sendBeacon(API + "/books/" + bookId + "/click",
      new Blob([JSON.stringify({source:"detail"})], {type:"application/json"})); } catch(_){}
  }
}
function fail(notFound){
  $("msg").innerHTML = `<div class="big">📖</div>` +
    (notFound !== false ? `<div>找不到這本書,可能已下架或網址有誤。</div>` : `<div>資料載入失敗,請稍後再試。</div>`) +
    `<p><a href="/">← 回書目瀏覽</a></p>`;
  show("msg", true);
}
const SHELF_LABELS = { want: "想讀", reading: "在讀", read: "已讀" };
function initShelf(bid){
  const btn = $("shelfBtn"), menu = $("shelfMenu"), msg = $("shelfMsg");
  if (!btn || !menu || !bid) return;
  let loggedIn = false, curState = null, csrf = "", busy = false;

  function closeMenu(){
    menu.hidden = true;
    btn.setAttribute("aria-expanded", "false");
  }
  function paintBtn(){
    if (!loggedIn){
      btn.textContent = "📚 加入書庫";
      btn.classList.remove("on");
      return;
    }
    if (curState && SHELF_LABELS[curState]){
      btn.textContent = "✓ " + SHELF_LABELS[curState] + " ▾";
      btn.classList.add("on");
    } else {
      btn.textContent = "📚 加入書庫 ▾";
      btn.classList.remove("on");
    }
  }
  function paintMenu(){
    menu.innerHTML = "";
    for (const [k, label] of Object.entries(SHELF_LABELS)){
      if (k === curState) continue;
      const it = document.createElement("button");
      it.type = "button";
      it.setAttribute("role", "menuitem");
      it.textContent = curState ? ("改為" + label) : label;
      it.addEventListener("click", () => saveState(k));
      menu.appendChild(it);
    }
    if (curState){
      const hr = document.createElement("hr");
      menu.appendChild(hr);
      const rm = document.createElement("button");
      rm.type = "button";
      rm.className = "danger";
      rm.setAttribute("role", "menuitem");
      rm.textContent = "移出書庫";
      rm.addEventListener("click", removeState);
      menu.appendChild(rm);
      const lnk = document.createElement("a");
      lnk.href = "/shelf.php?state=" + encodeURIComponent(curState);
      lnk.setAttribute("role", "menuitem");
      lnk.textContent = "前往我的書庫 →";
      menu.appendChild(lnk);
    }
  }
  async function saveState(st){
    if (busy) return;
    busy = true; closeMenu(); msg.textContent = "儲存中…";
    try {
      const r = await fetch(API + "/me/books/" + encodeURIComponent(bid), {
        method: "PUT", credentials: "same-origin",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
        body: JSON.stringify({ state: st })
      });
      const j = await r.json().catch(() => ({}));
      if (r.ok && j.data){
        curState = j.data.state;
        paintBtn(); paintMenu();
        msg.textContent = "已標記為「" + SHELF_LABELS[curState] + "」";
      } else {
        msg.textContent = j.error?.message || "儲存失敗，請稍後再試";
      }
    } catch (_) {
      msg.textContent = "連線失敗，請稍後再試";
    } finally { busy = false; }
  }
  async function removeState(){
    if (busy) return;
    busy = true; closeMenu(); msg.textContent = "移除中…";
    try {
      const r = await fetch(API + "/me/books/" + encodeURIComponent(bid), {
        method: "DELETE", credentials: "same-origin",
        headers: { "X-CSRF-Token": csrf }
      });
      const j = await r.json().catch(() => ({}));
      if (r.ok){
        curState = null;
        paintBtn(); paintMenu();
        msg.textContent = "已移出書庫";
      } else {
        msg.textContent = j.error?.message || "移出失敗，請稍後再試";
      }
    } catch (_) {
      msg.textContent = "連線失敗，請稍後再試";
    } finally { busy = false; }
  }

  btn.addEventListener("click", (ev) => {
    ev.stopPropagation();
    if (!loggedIn){
      location.href = "/login.php?r=" + encodeURIComponent("/book/" + bid);
      return;
    }
    const willOpen = menu.hidden;
    if (willOpen){
      paintMenu();
      menu.hidden = false;
      btn.setAttribute("aria-expanded", "true");
    } else {
      closeMenu();
    }
  });
  document.addEventListener("click", (ev) => {
    if (!menu.hidden && !$("shelfWrap").contains(ev.target)) closeMenu();
  });
  document.addEventListener("keydown", (ev) => {
    if (ev.key === "Escape" && !menu.hidden){ closeMenu(); btn.focus(); }
  });

  // 狀態由前端向 /api/me/books/{id} 動態取得，不寫進書目頁 HTML，確保不同人拿到完全相同的 HTML
  fetch(API + "/me/books/" + encodeURIComponent(bid), { credentials: "same-origin" })
    .then(r => r.ok ? r.json() : null)
    .then(j => {
      if (j && j.data && j.data.login){
        loggedIn = true;
        curState = j.data.state || null;
        csrf = j.data.csrf || "";
        paintBtn();
      }
    })
    .catch(() => {});
}
main().then(() => { if (bookId && !$("msg").dataset.notfound) initShelf(bookId); });
</script>
</body>
</html>
