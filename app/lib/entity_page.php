<?php
declare(strict_types=1);

/**
 * 分類頁 category.php／作者頁 person.php／出版社頁 publisher.php 共用的伺服器端輸出。
 * 2026-11-27 小芯（Asana 1220588345978224）；2026-12-17 擴充分類頁、可索引短網址與 50 本分頁（Asana 1221344504318212）。
 * 跟 book.php 一樣全部由 PHP 輸出（AI 爬蟲、報讀軟體不執行 JS 也看得到書目連結；熊哥 10/11 AIO SEO＋無障礙要求）。
 * 簡介沒有來源，先不放（熊叔叔 11/24 TG「甲」）。
 * 可索引路徑：/category/<id>、/person/<id>、/publisher/<id>（第 2 頁起 ?page=N），每頁 ENTITY_PAGE_BOOKS 本；
 * 原本的 /?category=、/?person=、/?publisher= 互動篩選頁照舊保留。
 */

require_once __DIR__ . '/entity_detail.php';
require_once __DIR__ . '/release.php';

const ENTITY_ROLE_NAMES = ['author' => '作者', 'editor' => '編者', 'translator' => '譯者', 'illustrator' => '繪者',
                           'foreword' => '序文', 'advisor' => '顧問', 'proofreader' => '校對', 'contributor' => '合著'];

function ent_e(?string $s): string
{
    return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES, 'UTF-8');
}

function render_entity_page(string $type): void
{
    $isCategory  = $type === 'category';
    $isPerson    = $type === 'person';
    $isPublisher = $type === 'publisher';

    $id = entity_parse_positive_int($_GET['id'] ?? null) ?? 0;
    $rawPage = $_GET['page'] ?? null;
    $pageInvalid = false;
    if ($rawPage === null || $rawPage === '') {
        $page = 1;
    } else {
        $parsedPage = entity_parse_positive_int($rawPage);
        if ($parsedPage === null) {
            $page = 1;
            $pageInvalid = true;
        } else {
            $page = $parsedPage;
        }
    }

    $d = null;
    $dbError = false;
    $mergedInto = null;
    $books = [];
    $pg = entity_pagination(0, 1);
    if ($id > 0) {
        try {
            if ($isCategory) {
                $d = category_detail($id);
            } elseif ($isPerson) {
                $d = person_detail($id);
                if (!$d && !$pageInvalid) {
                    $mergedInto = person_redirect_target($id);
                }
            } else {
                $d = publisher_detail($id);
            }
            if ($d) {
                $pg = entity_pagination((int) $d['book_count'], $pageInvalid ? 0 : $page, ENTITY_PAGE_BOOKS);
                if (!$pg['out_of_range'] && (int) $d['book_count'] > 0) {
                    $entityId = $isCategory
                        ? (int) $d['category_id']
                        : ($isPerson ? (int) $d['person_id'] : (int) $d['publisher_id']);
                    $books = entity_books($type, $entityId, $page, ENTITY_PAGE_BOOKS);
                }
            }
        } catch (Throwable $ex) {
            error_log('[' . $type . '.php] ' . $ex->getMessage());
            $d = null;
            $dbError = true;
        }
    }

    // 被併掉的作者編號 301 到保留的那位（做法同 book.php 的 book_redirects）。一律到第 1 頁：併過去之後原本的頁數對不上
    if ($mergedInto !== null) {
        header('Location: ' . entity_list_url('person', $mergedInto, 1), true, 301);
        return;
    }

    $pageOutOfRange = ($d !== null && $pg['out_of_range']);
    $ok = ($d !== null && !$pageOutOfRange);
    if (!$ok) {
        // DB 異常回 503（暫時無法服務），不要回 404：404 會讓搜尋引擎把頁面移出索引
        http_response_code($dbError ? 503 : 404);
    }

    $kind  = $isCategory ? '分類' : ($isPerson ? '作者' : '出版社');
    $self  = $isCategory ? 'category' : ($isPerson ? 'person' : 'publisher');
    $canonId = $d
        ? ($isCategory ? (int) $d['category_id'] : ($isPerson ? (int) $d['person_id'] : (int) $d['publisher_id']))
        : $id;
    $baseUrl = entity_list_url($self, $canonId, 1);
    $url     = entity_list_url($self, $canonId, $ok ? $page : 1);
    $prevUrl = ($ok && $pg['prev_page'] !== null) ? entity_list_url($self, $canonId, $pg['prev_page']) : null;
    $nextUrl = ($ok && $pg['next_page'] !== null) ? entity_list_url($self, $canonId, $pg['next_page']) : null;
    $listUrl = '/?' . $self . '=' . $canonId;

    // 2026-12-29 小芯（Asana 1221869054782067，GSC「Google 選擇的標準網頁不同」1,716 頁、person.php 404 186 頁）：
    // 直接打 person.php 帶 id（舊網址、外部連結）→ 301 到短網址 /person/N（第 2 頁起帶 ?page=N）。
    // nginx 把 /person/N rewrite 成 person.php，REQUEST_URI 仍是 /person/N，所以只有直接打 .php 的會轉。
    // 找不到、分頁超界、頁碼不是數字的照舊 404（不轉，免得把不存在的網址轉成 200）。
    $reqPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if ($ok && str_ends_with($reqPath, '.php')) {
        header('Location: ' . $url, true, 301);
        return;
    }
    // 沒有上架書的作者／出版社／分類頁：內容只有名字，Google 判成重複頁；照常回 200 給人看，但不要收錄（sitemap 本來就不列）
    $thin = $ok && (int) $d['book_count'] === 0;

    if ($d) {
        $name = (string) $d['name'];
    } elseif ($dbError) {
        $name = '暫時無法載入';
    } elseif ($isCategory) {
        $name = '找不到這個分類';
    } elseif ($isPerson) {
        $name = '找不到這位作者';
    } else {
        $name = '找不到這家出版社';
    }

    // meta description：一句話說清楚是什麼、有幾本
    $desc = '';
    if ($ok && $isCategory) {
        $desc = '屬靈共同書目「' . $d['name'] . '」分類共收錄 ' . $d['book_count'] . ' 本書'
              . ($pg['total_pages'] > 1 ? '（第 ' . $page . ' / ' . $pg['total_pages'] . ' 頁）' : '') . '。';
    } elseif ($ok && $isPerson) {
        $rs = implode('、', array_map(static fn(array $r): string =>
            (ENTITY_ROLE_NAMES[$r['role']] ?? $r['role']) . ' ' . $r['book_count'] . ' 本', $d['roles']));
        $desc = $d['name'] . ($d['name_en'] ? '（' . $d['name_en'] . '）' : '') . '在屬靈共同書目收錄 ' . $d['book_count'] . ' 本書' . ($rs !== '' ? '：' . $rs : '') . '。';
    } elseif ($ok && $isPublisher) {
        $yr = $d['year_from'] ? '，出版年份 ' . $d['year_from'] . '–' . $d['year_to'] : '';
        $cs = implode('、', array_column($d['top_categories'], 'name'));
        $desc = $d['name'] . '在屬靈共同書目收錄 ' . $d['book_count'] . ' 本書' . $yr . ($cs !== '' ? '；常出：' . $cs : '') . '。';
    }

    $ld = '';
    if ($ok) {
        if ($isCategory) {
            $ent = ['@type' => 'CollectionPage', '@id' => $url . '#collection', 'name' => $d['name'], 'url' => $url];
        } elseif ($isPerson) {
            $ent = ['@type' => 'Person', '@id' => $baseUrl . '#person', 'name' => $d['name'], 'url' => $baseUrl];
            if ($d['name_en']) { $ent['alternateName'] = $d['name_en']; }
        } else {
            $ent = ['@type' => 'Organization', '@id' => $baseUrl . '#org', 'name' => $d['name'], 'url' => $baseUrl];
        }
        $crumbs = [
            ['@type' => 'ListItem', 'position' => 1, 'name' => '書目', 'item' => LIST_SITE_BASE . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $d['name'], 'item' => $baseUrl],
        ];
        if ($page > 1) {
            $crumbs[] = ['@type' => 'ListItem', 'position' => 3, 'name' => '第 ' . $page . ' 頁', 'item' => $url];
        }
        $ld = json_encode(['@context' => 'https://schema.org', '@graph' => [$ent, ['@type' => 'BreadcrumbList', 'itemListElement' => $crumbs]]],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
    }
    $ver = app_version();
    $pageTitle = $ok && $page > 1 ? $name . '（第 ' . $page . ' 頁）' : $name;
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<script async src="https://www.googletagmanager.com/gtag/js?id=G-58CPNJ5D6F"></script>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','G-58CPNJ5D6F');</script>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= ent_e($pageTitle) ?>｜<?= $kind ?>｜屬靈共同書目</title>
<meta name="description" content="<?= ent_e($desc) ?>">
<meta property="og:site_name" content="屬靈共同書目">
<meta property="og:type" content="<?= $isPerson ? 'profile' : 'website' ?>">
<meta property="og:title" content="<?= ent_e($pageTitle) ?>">
<meta property="og:description" content="<?= ent_e($desc) ?>">
<meta property="og:url" content="<?= ent_e($url) ?>">
<meta property="og:image" content="https://books.zh.church/assets/og-image.png">
<meta name="twitter:card" content="summary">
<?php if ($ok): ?>
<link rel="canonical" href="<?= ent_e($url) ?>">
<?php if ($thin): ?><meta name="robots" content="noindex,follow">
<?php endif; ?>
<?php if ($prevUrl !== null): ?><link rel="prev" href="<?= ent_e($prevUrl) ?>"><?php endif; ?>
<?php if ($nextUrl !== null): ?><link rel="next" href="<?= ent_e($nextUrl) ?>"><?php endif; ?>
<?php else: ?>
<meta name="robots" content="noindex">
<?php endif; ?>
<link rel="icon" type="image/svg+xml" href="/assets/logo-books.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32x32.png">
<link rel="shortcut icon" href="/assets/favicon.ico">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">
<meta name="theme-color" content="#177da8">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@500;700&family=Noto+Sans+TC:wght@400;500;700&display=swap" rel="stylesheet">
<style>
:root{--paper:#f2f6f9;--card:#ffffff;--ink:#14303c;--ink-soft:#5c7482;--gold:#0e6d94;--gold-soft:#f0c04a;--line:#e2e8ee;--accent:#177da8}
*{box-sizing:border-box}
[hidden]{display:none!important}
body{margin:0;background:var(--paper);color:var(--ink);font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.7}
a{color:inherit;text-decoration:none}
.serif{font-family:"Noto Serif TC","PMingLiU",serif}
header{border-bottom:3px double var(--gold-soft);background:var(--card)}
.hd-inner{max-width:1080px;margin:0 auto;padding:20px 20px 14px;display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap}
.hd-title{margin:0;font-size:1.35rem;letter-spacing:.12em;font-weight:700;line-height:normal}
.hd-title a{display:inline-flex;align-items:center;gap:.4em;color:var(--ink)}
.brand-logo{height:34px;width:34px;flex:0 0 auto}
.hd-nav{font-size:.88rem;color:var(--ink-soft)}
.hd-nav a:hover{color:var(--gold)}
.crumb{max-width:1080px;margin:16px auto 0;padding:0 20px;font-size:.85rem;color:var(--ink-soft)}
.crumb a:hover{color:var(--gold)}
.head{max-width:1080px;margin:18px auto 0;padding:0 20px}
.kind{display:inline-block;font-size:.8rem;color:var(--gold);border:1px solid var(--gold-soft);border-radius:999px;padding:2px 12px;background:rgba(240,192,74,.06)}
h1{margin:8px 0 2px;font-size:1.7rem;line-height:1.4}
.en{color:var(--ink-soft);font-size:1rem;font-style:italic}
.stats{margin:12px 0 0;display:flex;gap:10px;flex-wrap:wrap;padding:0;list-style:none}
.stats li{background:var(--card);border:1px solid var(--line);border-radius:8px;padding:6px 14px;font-size:.92rem}
.stats b{font-size:1.15rem;color:var(--gold);margin-right:2px}
.sec{max-width:1080px;margin:30px auto 0;padding:0 20px}
.sec h2{font-size:1.15rem;margin:0 0 12px;border-left:4px solid var(--gold);padding-left:10px;letter-spacing:.08em}
.sec .body{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:16px 20px;font-size:.95rem}
.chips{display:flex;gap:8px;flex-wrap:wrap;margin:0;padding:0;list-style:none}
.chips a{display:inline-block;font-size:.88rem;color:var(--gold);border:1px solid var(--gold-soft);border-radius:999px;padding:3px 12px;background:rgba(240,192,74,.06)}
.chips a:hover{background:rgba(240,192,74,.16)}
.chips .n{color:var(--ink-soft);font-size:.8rem;margin-left:4px}
.books{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:16px}
.books a{display:block;color:var(--ink)}
.books .cv{aspect-ratio:5/7;border-radius:6px;overflow:hidden;background:linear-gradient(150deg,#2f8fb8,#14617f);display:flex;align-items:center;justify-content:center;color:#e9f4fa;font-size:2.2rem;font-family:"Noto Serif TC",serif;box-shadow:0 3px 10px rgba(20,48,60,.18)}
.books .cv img{width:100%;height:100%;object-fit:contain;background:#fff;display:block}
.books .t{margin-top:6px;font-size:.9rem;line-height:1.45;font-weight:500}
.books .m{font-size:.8rem;color:var(--ink-soft);line-height:1.4}
.books a:hover .t{color:var(--gold)}
.more{margin-top:16px}
.btn{display:inline-block;padding:9px 20px;border-radius:8px;font-size:.92rem;background:var(--accent);color:#fff}
.btn:hover{background:#14617f}
.pager{margin-top:24px;display:flex;align-items:center;justify-content:center;gap:12px;flex-wrap:wrap}
.pg-btn{display:inline-flex;align-items:center;justify-content:center;min-height:38px;padding:6px 16px;border-radius:8px;font-size:.92rem;border:1px solid var(--gold);color:var(--gold);background:var(--card)}
.pg-btn:hover{background:rgba(240,192,74,.12)}
.pg-btn.off{border-color:var(--line);color:var(--ink-soft);background:var(--paper);cursor:default}
.pg-info{font-size:.9rem;color:var(--ink-soft);padding:0 4px}
.empty{color:var(--ink-soft);font-size:.95rem;margin:0}
.msg{max-width:1080px;margin:70px auto;padding:0 20px;text-align:center;color:var(--ink-soft)}
.msg .big{font-size:2.4rem;margin-bottom:10px}
.msg a{color:var(--gold)}
footer{margin-top:60px;border-top:1px solid var(--line);background:var(--card)}
.ft{max-width:1080px;margin:0 auto;padding:22px 20px;font-size:.82rem;color:var(--ink-soft);display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
.ft a{color:var(--gold)}
.ft-logo{width:26px;height:26px;border-radius:4px;flex:0 0 auto}
@media (max-width:680px){h1{font-size:1.4rem}.books{grid-template-columns:repeat(2,1fr)}}
.hd-nav a,.ft a,.msg a{text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:3px;text-decoration-color:rgba(14,109,148,.4)}
.skip{position:absolute;left:-9999px;top:8px;z-index:100;background:#14303c;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none}
.skip:focus{left:12px}
:focus-visible{outline:3px solid #f0c04a;outline-offset:2px}
</style>
<?php if ($ld !== ''): ?><script type="application/ld+json"><?= $ld ?></script><?php endif; ?>
</head>
<body>
<a class="skip" href="#main">跳到主要內容</a>
<header>
  <div class="hd-inner">
    <div class="hd-title serif"><a href="/"><img class="brand-logo" src="/assets/logo-books.svg" alt="" aria-hidden="true">屬靈共同書目</a></div>
    <nav class="hd-nav"><a href="/">書目瀏覽</a> ・ <a href="/about.html">關於本站</a> ・ <a href="#" id="langToggle" aria-label="簡繁體切換"></a></nav>
  </div>
</header>
<main id="main">
<?php if ($ok): ?>
<nav class="crumb" aria-label="麵包屑"><a href="/">書目</a> › <?php if ($page > 1): ?><a href="<?= ent_e(entity_list_path($self, $canonId, 1)) ?>"><?= ent_e($d['name']) ?></a> › 第 <?= $page ?> 頁<?php else: ?><?= ent_e($d['name']) ?><?php endif; ?></nav>
<div class="head">
  <span class="kind"><?= $kind ?></span>
  <h1 class="serif"><?= ent_e($d['name']) ?></h1>
<?php if ($isPerson && $d['name_en']): ?>  <div class="en" lang="en"><?= ent_e($d['name_en']) ?></div>
<?php endif; ?>
  <ul class="stats" aria-label="收錄統計">
    <li><b><?= (int) $d['book_count'] ?></b> 本書</li>
<?php if ($isPerson): foreach ($d['roles'] as $r): ?>
    <li><?= ent_e(ENTITY_ROLE_NAMES[$r['role']] ?? $r['role']) ?> <b><?= (int) $r['book_count'] ?></b> 本</li>
<?php endforeach; elseif ($isPublisher && $d['year_from']): ?>
    <li>出版年份 <b><?= (int) $d['year_from'] ?></b>–<b><?= (int) $d['year_to'] ?></b></li>
<?php endif; ?>
  </ul>
</div>
<?php if ($isPerson && $d['collaborators']): ?>
<section class="sec" aria-labelledby="hCo"><h2 class="serif" id="hCo">合作過的人</h2><div class="body"><ul class="chips">
<?php foreach ($d['collaborators'] as $c): ?>
  <li><a href="<?= ent_e(entity_list_path('person', (int) $c['person_id'])) ?>"><?= ent_e($c['name']) ?><span class="n">（<?= (int) $c['shared_books'] ?> 本）</span></a></li>
<?php endforeach; ?>
</ul></div></section>
<?php endif; ?>
<?php if ($isPublisher && $d['top_categories']): ?>
<section class="sec" aria-labelledby="hCat"><h2 class="serif" id="hCat">常出的分類</h2><div class="body"><ul class="chips">
<?php foreach ($d['top_categories'] as $c): ?>
  <li><a href="<?= ent_e($listUrl) ?>&amp;category=<?= (int) $c['category_id'] ?>"><?= ent_e($c['name']) ?><span class="n">（<?= (int) $c['book_count'] ?> 本）</span></a></li>
<?php endforeach; ?>
</ul></div></section>
<?php endif; ?>
<section class="sec" aria-labelledby="hBooks"><h2 class="serif" id="hBooks">收錄的書<?= $pg['total_pages'] > 1 ? '（第 ' . $page . ' / ' . $pg['total_pages'] . ' 頁）' : '' ?></h2>
<?php if ($books): ?>
<ul class="books">
<?php foreach ($books as $bk): $t = (string) $bk['title']; ?>
  <li><a href="/book/<?= (int) $bk['book_id'] ?>"><div class="cv" data-ph="<?= ent_e(mb_substr($t, 0, 1, 'UTF-8')) ?>"><?php if ($bk['cover_url'] && preg_match('#^https?://#i', (string) $bk['cover_url'])): ?><img src="<?= ent_e($bk['cover_url']) ?>" alt="" loading="lazy" onerror="this.replaceWith(document.createTextNode(this.parentNode.dataset.ph||''))"><?php else: ?><?= ent_e(mb_substr($t, 0, 1, 'UTF-8')) ?><?php endif; ?></div><div class="t"><?= ent_e($t) ?></div><div class="m"><?= ent_e(implode('・', array_filter([$isPerson ? null : $bk['author'], $bk['publish_date']]))) ?></div></a></li>
<?php endforeach; ?>
</ul>
<?php else: ?>
<p class="empty">目前尚無上架書目。</p>
<?php endif; ?>
<?php if ($pg['total_pages'] > 1): ?>
<nav class="pager" aria-label="分頁導覽">
<?php if ($pg['prev_page'] !== null): ?>
  <a class="pg-btn" rel="prev" href="<?= ent_e(entity_list_path($self, $canonId, $pg['prev_page'])) ?>">← 上一頁</a>
<?php else: ?>
  <span class="pg-btn off" aria-disabled="true">← 上一頁</span>
<?php endif; ?>
  <span class="pg-info">第 <?= $page ?> / <?= $pg['total_pages'] ?> 頁</span>
<?php if ($pg['next_page'] !== null): ?>
  <a class="pg-btn" rel="next" href="<?= ent_e(entity_list_path($self, $canonId, $pg['next_page'])) ?>">下一頁 →</a>
<?php else: ?>
  <span class="pg-btn off" aria-disabled="true">下一頁 →</span>
<?php endif; ?>
</nav>
<?php endif; ?>
<?php if ((int) $d['book_count'] > 0): ?>
<p class="more"><a class="btn" href="<?= ent_e($listUrl) ?>">在搜尋頁篩選全部 <?= (int) $d['book_count'] ?> 本（可依年份、書房篩選）</a></p>
<?php endif; ?>
</section>
<?php elseif ($pageOutOfRange): ?>
<div class="msg"><div class="big">📖</div><h1 style="font-size:1rem;font-weight:400;margin:0">「<?= ent_e($d['name']) ?>」沒有這一頁（共 <?= $pg['total_pages'] ?> 頁）。</h1><p><a href="<?= ent_e(entity_list_path($self, $canonId, 1)) ?>">← 回到第 1 頁</a> ・ <a href="/">回書目瀏覽</a></p></div>
<?php elseif ($dbError): ?>
<div class="msg"><div class="big">⏳</div><h1 style="font-size:1rem;font-weight:400;margin:0">暫時無法載入，請稍後再試。</h1><p><a href="/">← 回書目瀏覽</a></p></div>
<?php else: ?>
<div class="msg"><div class="big">📖</div><h1 style="font-size:1rem;font-weight:400;margin:0"><?= ent_e($name) ?>，可能網址有誤。</h1><p><a href="/">← 回書目瀏覽</a></p></div>
<?php endif; ?>
</main>
<?php if ($ok) { require_once __DIR__ . "/ads.php"; echo ads_block(); } ?>
<footer><div class="ft">
  <span style="display:inline-flex;align-items:center;gap:8px"><img class="ft-logo" src="/assets/logo-ccnda.png" alt="CCNDA">© 2026 <a href="https://www.ccnda.org" target="_blank" rel="noopener">中華基督教網路發展協會(CCNDA)</a></span>
  <span><a href="/about.html">關於本站</a> ・ <a href="/api.html">開放 API</a> ・ <a href="/changelog.php" title="版本更新紀錄"><?= $ver !== '' ? 'v' . ent_e($ver) : '版本資訊' ?></a></span>
</div></footer>
<script src="<?= asset_url('/assets/lang.js') ?>"></script>
</body>
</html>
<?php
}
