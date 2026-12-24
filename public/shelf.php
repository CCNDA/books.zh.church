<?php
declare(strict_types=1);

/**
 * 我的書庫（/shelf.php）與公開書庫（/shelf.php?m={member_id}）（M2-2；Asana 1218125899197458）。
 *
 * - 公開模式（?m=ID）：不啟動 session；若會員不存在或未公開一律回 HTTP 404（不洩漏編號是否存在）。
 *   只輸出暱稱、頭像與三態上架中書單（不含台灣聖經網會員編號、不含加入／更新時間）；
 *   會員勾選允許收錄且書庫至少有 1 本上架書時開放搜尋引擎收錄並輸出 canonical，否則輸出 noindex。
 * - 個人模式（無 m）：需登入、Cache-Control: no-store、noindex；提供三態切換、移出、整庫公開開關與是否允許 Google 收錄開關。
 */

require_once dirname(__DIR__) . '/app/lib/db.php';
require_once dirname(__DIR__) . '/app/lib/member.php';
require_once dirname(__DIR__) . '/app/lib/shelves.php';
require_once dirname(__DIR__) . '/app/lib/release.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data: https:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");

$e = static fn (?string $s): string => htmlspecialchars((string) ($s ?? ''), ENT_QUOTES, 'UTF-8');

$rawM = isset($_GET['m']) && is_string($_GET['m']) ? trim($_GET['m']) : '';
$isPublicMode = ($rawM !== '');

$rawState = isset($_GET['state']) && is_string($_GET['state']) ? trim($_GET['state']) : '';
$state = shelf_valid_state($rawState) ?? 'want';
$page = max(1, (int) ($_GET['page'] ?? 1));

$pdo = db();
$flash = null;
$errMsg = null;

if ($isPublicMode) {
    $targetId = ctype_digit($rawM) ? (int) $rawM : 0;
    $view = null;
    if ($targetId > 0) {
        try {
            $view = shelf_public_view($pdo, $targetId, $state, $page, SHELF_PER_PAGE);
        } catch (PDOException $ex) {
            $view = null;
        }
    }

    if ($view === null) {
        http_response_code(404);
        header('X-Robots-Tag: noindex');
        ?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>找不到書庫｜屬靈共同書目</title>
<style>
:root{--paper:#f2f6f9;--card:#fff;--ink:#14303c;--ink-soft:#5c7482;--gold:#0e6d94;--line:#e2e8ee}
body{margin:0;background:var(--paper);color:var(--ink);font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.8}
main{max-width:680px;margin:60px auto;padding:0 20px;text-align:center}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:28px 22px}
a{color:var(--gold)}
</style>
</head>
<body>
<main>
  <div class="card">
    <h1 style="font-size:1.3rem;margin:0 0 8px">找不到這個書庫</h1>
    <p style="color:var(--ink-soft);margin:0 0 16px">這個書庫目前沒有公開，或網址可能有誤。</p>
    <p style="margin:0"><a href="/">← 回書目瀏覽</a></p>
  </div>
</main>
</body>
</html>
        <?php
        exit;
    }

    $allowIndex = (bool) $view['allow_index'];
    if (!$allowIndex) {
        header('X-Robots-Tag: noindex');
    }
    $member = $view['member'];
    $counts = $view['counts'];
    $items = $view['items'];
    $page = $view['page'];
    $pages = $view['pages'];
    $canonParams = ['m' => (string) $member['member_id']];
    if ($state !== 'want') {
        $canonParams['state'] = $state;
    }
    if ($page > 1) {
        $canonParams['page'] = (string) $page;
    }
    $canonicalUrl = 'https://books.zh.church/shelf.php?' . http_build_query($canonParams);
    $pageTitle = $member['name'] . ' 的書庫｜屬靈共同書目';
    $csrf = '';
    $settings = null;
} else {
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    member_session();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (!member_check_csrf()
            || ($origin !== '' && $host !== '' && !in_array($origin, ["https://{$host}", "http://{$host}"], true))) {
            http_response_code(400);
            echo '表單過期了，請重新整理再試一次';
            exit;
        }
        $me = member_current();
        if (!$me) {
            header('Location: /login.php?r=' . rawurlencode('/shelf.php'), true, 302);
            exit;
        }
        $mid = (int) $me['member_id'];
        $act = (string) ($_POST['act'] ?? '');
        $retState = shelf_valid_state($_POST['ret_state'] ?? null) ?? $state;
        $retPage = max(1, (int) ($_POST['ret_page'] ?? 1));
        $redirBase = '/shelf.php?state=' . rawurlencode($retState) . ($retPage > 1 ? '&page=' . $retPage : '');

        if (!shelf_rate_limit($mid)) {
            header('Location: ' . $redirBase . '&err=rate', true, 303);
            exit;
        }
        try {
            if ($act === 'settings') {
                $pub = ($_POST['shelf_public'] ?? '') === '1';
                $idx = ($_POST['shelf_indexable'] ?? '') === '1';
                shelf_update_settings($pdo, $mid, $pub, $idx);
                header('Location: ' . $redirBase . '&ok=settings', true, 303);
                exit;
            }
            if ($act === 'set_state') {
                $bid = (int) ($_POST['book_id'] ?? 0);
                $newState = (string) ($_POST['new_state'] ?? '');
                $res = shelf_set_book_state($pdo, $mid, $bid, $newState);
                header('Location: ' . $redirBase . ($res['ok'] ? '&ok=moved' : '&err=failed'), true, 303);
                exit;
            }
            if ($act === 'remove') {
                $bid = (int) ($_POST['book_id'] ?? 0);
                shelf_remove_book($pdo, $mid, $bid);
                header('Location: ' . $redirBase . '&ok=removed', true, 303);
                exit;
            }
        } catch (PDOException $ex) {
            header('Location: ' . $redirBase . '&err=unavailable', true, 303);
            exit;
        }
        header('Location: ' . $redirBase, true, 303);
        exit;
    }

    $me = member_current();
    if (!$me) {
        header('Location: /login.php?r=' . rawurlencode('/shelf.php'), true, 302);
        exit;
    }
    $mid = (int) $me['member_id'];
    $csrf = (string) $_SESSION['csrf'];
    $allowIndex = false;
    $canonicalUrl = '';
    $pageTitle = '我的書庫｜屬靈共同書目';
    $member = [
        'member_id'  => $mid,
        'name'       => (string) $me['name'],
        'avatar_url' => $me['avatar_url'] !== null ? (string) $me['avatar_url'] : null,
    ];

    try {
        $settings = shelf_get_settings($pdo, $mid) ?? [
            'member_id' => $mid, 'name' => $member['name'], 'avatar_url' => $member['avatar_url'],
            'public' => false, 'indexable' => true,
        ];
        $list = shelf_list_books($pdo, $mid, $state, $page, SHELF_PER_PAGE, true);
        $counts = $list['counts'];
        $items = $list['items'];
        $page = $list['page'];
        $pages = $list['pages'];
    } catch (PDOException $ex) {
        $settings = ['member_id' => $mid, 'name' => $member['name'], 'avatar_url' => $member['avatar_url'], 'public' => false, 'indexable' => true];
        $counts = ['want' => 0, 'reading' => 0, 'read' => 0, 'total' => 0];
        $items = [];
        $pages = 1;
        $errMsg = '書庫資料表尚未建立，功能即將啟用。';
    }

    $okCode = (string) ($_GET['ok'] ?? '');
    if ($okCode === 'settings') $flash = '已更新書庫公開設定。';
    elseif ($okCode === 'moved') $flash = '已更新書籍狀態。';
    elseif ($okCode === 'removed') $flash = '已移出書庫。';

    $errCode = (string) ($_GET['err'] ?? '');
    if ($errCode === 'rate') $errMsg = '操作次數過多，請稍後再試。';
    elseif ($errCode === 'unavailable') $errMsg = '書庫功能目前暫時無法使用。';
    elseif ($errCode === 'failed') $errMsg = '無法更新書籍狀態，請重新整理後再試。';
}

$tabUrl = static function (string $st, int $p = 1) use ($isPublicMode, $member): string {
    $params = [];
    if ($isPublicMode) {
        $params['m'] = (string) $member['member_id'];
    }
    $params['state'] = $st;
    if ($p > 1) {
        $params['page'] = (string) $p;
    }
    return '/shelf.php?' . http_build_query($params);
};
$publicShareUrl = 'https://books.zh.church/shelf.php?m=' . (int) $member['member_id'];
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if (!$allowIndex): ?><meta name="robots" content="noindex"><?php else: ?><link rel="canonical" href="<?= $e($canonicalUrl) ?>"><?php endif; ?>
<title><?= $e($pageTitle) ?></title>
<link rel="icon" type="image/svg+xml" href="/assets/logo-books.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32x32.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@500;700&family=Noto+Sans+TC:wght@400;500;700&display=swap" rel="stylesheet">
<style>
:root{--paper:#f2f6f9;--card:#fff;--ink:#14303c;--ink-soft:#5c7482;--gold:#0e6d94;--gold-soft:#f0c04a;--line:#e2e8ee;--accent:#177da8;--ok:#067647;--danger:#b42318}
*{box-sizing:border-box}
body{margin:0;background:var(--paper);color:var(--ink);font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.75}
a{color:var(--gold);text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:3px;text-decoration-color:rgba(14,109,148,.4)}
.serif{font-family:"Noto Serif TC","PMingLiU",serif}
header{border-bottom:3px double var(--gold-soft);background:var(--card)}
.hd-inner{max-width:960px;margin:0 auto;padding:18px 20px 14px;display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap}
.hd-title{margin:0;font-size:1.35rem;letter-spacing:.12em}
.hd-title a{color:var(--ink);display:inline-flex;align-items:center;gap:.4em;text-decoration:none}
.brand-logo{height:32px;width:32px}
.hd-nav{font-size:.88rem;color:var(--ink-soft)}
main{max-width:960px;margin:24px auto 0;padding:0 20px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:18px 20px;margin-bottom:16px}
.who{display:flex;align-items:center;gap:14px}
.who img,.who .ph{width:54px;height:54px;border-radius:50%;object-fit:cover;background:#2f8fb8;color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.35rem;flex:0 0 auto}
h1{font-size:1.35rem;margin:0}
.note{color:var(--ink-soft);font-size:.9rem;margin:4px 0 0}
.flash{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--ok);border-radius:6px;padding:10px 14px;margin-bottom:14px}
.err{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--danger);border-radius:6px;padding:10px 14px;margin-bottom:14px}
.tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px}
.tab{display:inline-flex;align-items:center;min-height:44px;padding:6px 16px;border-radius:999px;border:1px solid var(--line);background:var(--card);color:var(--ink);text-decoration:none;font-size:.92rem}
.tab.active{background:var(--accent);border-color:var(--accent);color:#fff;font-weight:500}
.book-list{list-style:none;margin:0;padding:0}
.book-row{display:flex;gap:14px;align-items:flex-start;padding:14px 0;border-bottom:1px solid var(--line)}
.book-row:last-child{border-bottom:0}
.b-cover{width:56px;height:78px;border-radius:5px;overflow:hidden;flex:0 0 56px;background:linear-gradient(150deg,#2f8fb8,#14617f);display:flex;align-items:center;justify-content:center;color:#e9f4fa;font-family:"Noto Serif TC",serif;font-size:1.3rem}
.b-cover img{width:100%;height:100%;object-fit:cover;display:block;background:#fff}
.b-info{flex:1;min-width:0}
.b-title{font-weight:500;font-size:1rem;margin:0 0 2px}
.b-author{color:var(--ink-soft);font-size:.88rem}
.b-acts{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
.b-acts form{display:inline}
button,.btn{font:inherit;font-size:.86rem;min-height:36px;padding:4px 12px;border-radius:6px;border:1px solid var(--gold);background:var(--card);color:var(--gold);cursor:pointer;display:inline-flex;align-items:center;text-decoration:none}
button.primary{background:var(--accent);border-color:var(--accent);color:#fff}
button.danger{border-color:var(--danger);color:var(--danger)}
button:hover,.btn:hover{background:var(--paper)}
button.primary:hover{background:#14617f}
.opt-row{display:flex;align-items:flex-start;gap:8px;margin:8px 0;cursor:pointer}
.opt-row input{margin-top:5px;width:18px;height:18px}
.share-box{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px;padding:10px 12px;background:var(--paper);border-radius:8px;font-size:.88rem}
.share-url{font-family:monospace;word-break:break-all;color:var(--ink)}
.pager{display:flex;gap:10px;align-items:center;margin-top:14px}
footer{margin-top:56px;border-top:1px solid var(--line);background:var(--card)}
.ft{max-width:960px;margin:0 auto;padding:18px 20px;font-size:.82rem;color:var(--ink-soft);display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px}
:focus-visible{outline:3px solid #f0c04a;outline-offset:2px}
</style>
</head>
<body>
<header>
  <div class="hd-inner">
    <div class="hd-title serif"><a href="/"><img class="brand-logo" src="/assets/logo-books.svg" alt="" aria-hidden="true">屬靈共同書目</a></div>
    <nav class="hd-nav"><a href="/">書目瀏覽</a> ・ <a href="/about.html">關於本站</a> ・ <a href="/me.php"><?= $isPublicMode ? '會員登入' : '我的帳號' ?></a></nav>
  </div>
</header>
<main>
<?php if ($flash): ?><div class="flash" role="status"><?= $e($flash) ?></div><?php endif; ?>
<?php if ($errMsg): ?><div class="err" role="alert"><?= $e($errMsg) ?></div><?php endif; ?>

<section class="card who" aria-label="書庫主人">
  <?php if ($member['avatar_url']): ?><img src="<?= $e($member['avatar_url']) ?>" alt=""><?php else: ?><div class="ph" aria-hidden="true"><?= $e(mb_substr($member['name'], 0, 1, 'UTF-8')) ?></div><?php endif; ?>
  <div>
    <h1 class="serif"><?= $isPublicMode ? $e($member['name']) . ' 的書庫' : '我的書庫' ?></h1>
    <p class="note">共 <?= (int) $counts['total'] ?> 本（想讀 <?= (int) $counts['want'] ?>・在讀 <?= (int) $counts['reading'] ?>・已讀 <?= (int) $counts['read'] ?>）</p>
  </div>
</section>

<?php if (!$isPublicMode && $settings !== null): ?>
<section class="card" aria-labelledby="hPub">
  <h2 id="hPub" style="font-size:1.05rem;margin:0 0 6px">公開設定</h2>
  <form method="post" action="/shelf.php" id="shelfSettingsForm">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="act" value="settings">
    <input type="hidden" name="ret_state" value="<?= $e($state) ?>">
    <input type="hidden" name="ret_page" value="<?= (int) $page ?>">
    <label class="opt-row">
      <input type="checkbox" name="shelf_public" value="1" id="chkPublic"<?= $settings['public'] ? ' checked' : '' ?>>
      <span><strong>公開我的書庫</strong>（預設不公開；開啟後，任何人都能透過公開網址瀏覽您的暱稱、頭像與書單，不會顯示 Email 或加入時間）</span>
    </label>
    <label class="opt-row" style="margin-left:24px">
      <input type="checkbox" name="shelf_indexable" value="1" id="chkIndexable"<?= $settings['indexable'] ? ' checked' : '' ?>>
      <span><strong>允許 Google 等搜尋引擎收錄</strong>（公開時預設開啟；若只想給有連結的人看，取消勾選即可加上 <code>noindex</code>；書庫至少有 1 本書才會開放收錄）</span>
    </label>
    <div style="margin-top:10px"><button type="submit" class="primary">儲存公開設定</button></div>
  </form>
  <?php if ($settings['public']): ?>
  <div class="share-box">
    <span>公開書庫網址：</span>
    <span class="share-url" id="shareUrl"><?= $e($publicShareUrl) ?></span>
    <a class="btn" href="/shelf.php?m=<?= (int) $member['member_id'] ?>" target="_blank" rel="noopener">開啟公開頁 ↗</a>
    <button type="button" id="copyShareBtn">複製連結</button>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<nav class="tabs" aria-label="書庫分類">
  <?php foreach (SHELF_STATES as $k => $label): ?>
    <a class="tab<?= $state === $k ? ' active' : '' ?>" href="<?= $e($tabUrl($k, 1)) ?>"<?= $state === $k ? ' aria-current="page"' : '' ?>><?= $e($label) ?>（<?= (int) $counts[$k] ?>）</a>
  <?php endforeach; ?>
</nav>

<section class="card" aria-label="<?= $e(SHELF_STATES[$state]) ?>清單">
  <?php if (!$items): ?>
    <p class="note" style="margin:0">目前「<?= $e(SHELF_STATES[$state]) ?>」還沒有書。<?= $isPublicMode ? '' : '<a href="/">去逛逛書目 →</a>' ?></p>
  <?php else: ?>
    <ul class="book-list">
    <?php foreach ($items as $it): $bid = (int) $it['book_id']; ?>
      <li class="book-row">
        <div class="b-cover">
          <?php if ($it['cover_url']): ?><img src="<?= $e($it['cover_url']) ?>" alt=""><?php else: ?><?= $e(mb_substr($it['title'], 0, 1, 'UTF-8')) ?><?php endif; ?>
        </div>
        <div class="b-info">
          <div class="b-title"><a href="/book/<?= $bid ?>"><?= $e($it['title']) ?></a></div>
          <?php if ($it['author']): ?><div class="b-author"><?= $e($it['author']) ?></div><?php endif; ?>
          <?php if (!$isPublicMode): ?>
          <div class="b-acts">
            <?php foreach (SHELF_STATES as $sk => $slabel): if ($sk === $state) continue; ?>
            <form method="post" action="/shelf.php">
              <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
              <input type="hidden" name="act" value="set_state">
              <input type="hidden" name="book_id" value="<?= $bid ?>">
              <input type="hidden" name="new_state" value="<?= $e($sk) ?>">
              <input type="hidden" name="ret_state" value="<?= $e($state) ?>">
              <input type="hidden" name="ret_page" value="<?= (int) $page ?>">
              <button type="submit">改為<?= $e($slabel) ?></button>
            </form>
            <?php endforeach; ?>
            <form method="post" action="/shelf.php">
              <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
              <input type="hidden" name="act" value="remove">
              <input type="hidden" name="book_id" value="<?= $bid ?>">
              <input type="hidden" name="ret_state" value="<?= $e($state) ?>">
              <input type="hidden" name="ret_page" value="<?= (int) $page ?>">
              <button type="submit" class="danger">移出書庫</button>
            </form>
          </div>
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
    </ul>
    <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="分頁">
      <?php if ($page > 1): ?><a class="btn" href="<?= $e($tabUrl($state, $page - 1)) ?>">上一頁</a><?php endif; ?>
      <span class="note" style="margin:0">第 <?= (int) $page ?> / <?= (int) $pages ?> 頁</span>
      <?php if ($page < $pages): ?><a class="btn" href="<?= $e($tabUrl($state, $page + 1)) ?>">下一頁</a><?php endif; ?>
    </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>
</main>
<footer><div class="ft"><span>© 2026 中華基督教網路發展協會(CCNDA)</span><span><a href="/changelog.php"><?= ($v = app_version()) !== '' ? 'v' . $e($v) : '版本資訊' ?></a></span></div></footer>
<?php if (!$isPublicMode): ?>
<script>
"use strict";
const copyBtn = document.getElementById("copyShareBtn");
if (copyBtn) {
  copyBtn.addEventListener("click", async () => {
    const u = document.getElementById("shareUrl")?.textContent || "";
    try { await navigator.clipboard.writeText(u); copyBtn.textContent = "✓ 已複製"; } catch (_) {}
  });
}
</script>
<?php endif; ?>
</body>
</html>
