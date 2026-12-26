<?php
declare(strict_types=1);

/**
 * 會員補充建檔與書目異常回報（M2-5；Asana 1221810890524224）。
 *
 * - 需登入（未登入導向 /login.php?r=...，保留 type 與 book_id 參數）
 * - 支援兩種提報：
 *     1. ?type=new_book：補充站上尚未收錄的屬靈書籍
 *     2. ?type=book_issue&book_id=123：回報特定書目的資料錯誤／連結失效／重複／非書籍等異常
 * - 頁面下方顯示登入會員自己近期的提報狀態與審核回覆（不外露管理員 email）
 * - 完整 CSRF＋Origin 檢查、限流防呆、全欄位 htmlspecialchars 跳脫、1280/390px 響應式版面
 */

require_once dirname(__DIR__) . '/app/lib/db.php';
require_once dirname(__DIR__) . '/app/lib/member.php';
require_once dirname(__DIR__) . '/app/lib/release.php';
require_once dirname(__DIR__) . '/app/lib/user_submissions.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$qs = static fn (array $src, string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';
$e = static fn (mixed $s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES, 'UTF-8');

$rawType = $qs($_GET, 'type');
$type = isset(SUBMISSION_TYPES[$rawType]) ? $rawType : 'new_book';
$bookIdParam = submission_parse_book_ref($qs($_GET, 'book_id'));

// 未登入導向 /login.php，並保留原本要去的提報頁與 book_id
$returnQuery = ['type' => $type];
if ($type === 'book_issue' && $bookIdParam > 0) {
    $returnQuery['book_id'] = (string) $bookIdParam;
}
$returnPath = member_safe_return('/submit.php?' . http_build_query($returnQuery));

member_session();
$me = member_current();
if (!$me) {
    header('Location: /login.php?r=' . rawurlencode($returnPath), true, 302);
    exit;
}

$mid = (int) $me['member_id'];
$csrf = (string) $_SESSION['csrf'];
$pdo = db();
$tableReady = false;
try {
    $tableReady = submission_table_exists($pdo, 'user_submissions');
} catch (Throwable) {
    $tableReady = false;
}

$flash = null;
$error = null;
$form = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!member_check_csrf()
        || ($origin !== '' && $host !== '' && !in_array($origin, ["https://{$host}", "http://{$host}"], true))) {
        http_response_code(400);
        echo '<!DOCTYPE html><html lang="zh-Hant"><meta charset="utf-8"><title>表單過期</title>'
            . '<main style="font:16px sans-serif;margin:2em"><p>表單已過期，請回上一頁重新整理後再送出。</p></main>';
        exit;
    }

    $postType = $qs($_POST, 'submission_type');
    $type = isset(SUBMISSION_TYPES[$postType]) ? $postType : 'new_book';
    $bookIdParam = $type === 'book_issue' ? submission_parse_book_ref($qs($_POST, 'book_id')) : 0;

    if ($type === 'new_book') {
        $keys = ['title', 'subtitle', 'original_title', 'author', 'translator', 'publisher',
                 'publish_date', 'isbn', 'language', 'binding', 'page_count',
                 'source_url', 'cover_url', 'summary', 'note'];
    } else {
        $keys = ['issue_type', 'field_name', 'description', 'suggested_value', 'reference_url'];
    }
    foreach ($keys as $k) {
        $form[$k] = $qs($_POST, $k);
    }

    if (!$tableReady) {
        $error = '提報功能資料表尚未建立，請稍後再試。';
    } else {
        // 先完成純記憶體欄位驗證，通過後再扣每小時限流額度，避免使用者欄位打錯就白白消耗額度
        $preVal = submission_validate_payload($type, $form);
        if (!$preVal['ok']) {
            $error = (string) ($preVal['message'] ?? '提交失敗，請檢查欄位後再試');
        } elseif ($type === 'book_issue' && $bookIdParam <= 0) {
            $error = '請指定要回報的書目編號';
        } elseif (!submission_rate_limit($mid)) {
            $error = '您近一小時內提交次數已達上限，請稍後再試。';
        } else {
            try {
                $res = submission_create(
                    $pdo,
                    $mid,
                    $type,
                    $type === 'book_issue' ? $bookIdParam : null,
                    $form
                );
                if ($res['ok']) {
                    $redirParams = ['type' => $type, 'ok' => '1'];
                    if ($type === 'book_issue' && $bookIdParam > 0) {
                        $redirParams['book_id'] = (string) $bookIdParam;
                    }
                    header('Location: /submit.php?' . http_build_query($redirParams) . '#my-submissions', true, 303);
                    exit;
                }
                $error = (string) ($res['message'] ?? '提交失敗，請檢查欄位後再試');
            } catch (Throwable $ex) {
                error_log('[submit] create error: ' . $ex->getMessage());
                $error = '系統暫時無法儲存提報，請稍後再試。';
            }
        }
    }
}

if ($qs($_GET, 'ok') === '1' && $error === null) {
    $flash = $type === 'book_issue'
        ? '已收到您的書目異常回報！管理員審核後會於下方紀錄更新狀態。'
        : '已收到您的新書補充建檔申請！管理員審核後會於下方紀錄更新狀態。';
}

// 若為書目異常回報且有帶 book_id，查出該書摘要供使用者核對
$targetBook = null;
if ($type === 'book_issue' && $bookIdParam > 0) {
    try {
        $stBook = $pdo->prepare(
            'SELECT book_id, title, author, publisher, isbn13, isbn10 FROM books WHERE book_id = ? AND is_published = 1'
        );
        $stBook->execute([$bookIdParam]);
        $targetBook = $stBook->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable) {
        $targetBook = null;
    }
}

$myPage = max(1, (int) $qs($_GET, 'p'));
$myList = ['total' => 0, 'page' => 1, 'pages' => 1, 'counts' => ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'total' => 0], 'items' => []];
if ($tableReady) {
    try {
        $myList = submission_list_for_member($pdo, $mid, $myPage, 10);
    } catch (Throwable) {
        // 不影響表單呈現
    }
}

$val = static fn (string $k): string => (string) ($form[$k] ?? '');
$tabUrl = static function (string $t) use ($bookIdParam): string {
    $p = ['type' => $t];
    if ($t === 'book_issue' && $bookIdParam > 0) {
        $p['book_id'] = (string) $bookIdParam;
    }
    return '/submit.php?' . http_build_query($p);
};
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $e(SUBMISSION_TYPES[$type]) ?>｜屬靈共同書目</title>
<link rel="icon" type="image/svg+xml" href="/assets/logo-books.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32x32.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@500;700&family=Noto+Sans+TC:wght@400;500;700&display=swap" rel="stylesheet">
<style>
:root{
  --paper:#f2f6f9; --card:#ffffff; --ink:#14303c; --ink-soft:#5c7482;
  --gold:#0e6d94; --gold-soft:#f0c04a; --line:#e2e8ee; --accent:#177da8;
  --ok:#067647; --warn:#b54708; --danger:#b42318;
}
*{box-sizing:border-box}
body{margin:0;background:var(--paper);color:var(--ink);font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.75}
a{color:var(--gold);text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:3px;text-decoration-color:rgba(14,109,148,.4)}
.serif{font-family:"Noto Serif TC","PMingLiU",serif}
header{border-bottom:3px double var(--gold-soft);background:var(--card)}
.hd-inner{max-width:900px;margin:0 auto;padding:18px 20px 14px;display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap}
.hd-title{margin:0;font-size:1.35rem;letter-spacing:.12em}
.hd-title a{color:var(--ink);display:inline-flex;align-items:center;gap:.4em;text-decoration:none}
.brand-logo{height:32px;width:32px;flex:0 0 auto}
.hd-nav{font-size:.88rem;color:var(--ink-soft)}
main{max-width:900px;margin:24px auto 0;padding:0 20px}
h1{font-size:1.4rem;margin:0 0 6px}
h2{font-size:1.12rem;margin:0 0 10px}
.note{color:var(--ink-soft);font-size:.9rem;margin:4px 0 0}
.tabs{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0 16px}
.tab{display:inline-flex;align-items:center;min-height:44px;padding:6px 18px;border-radius:999px;border:1px solid var(--line);background:var(--card);color:var(--ink);text-decoration:none;font-size:.94rem}
.tab.active{background:var(--accent);border-color:var(--accent);color:#fff;font-weight:500}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:20px 22px;margin-bottom:18px}
.flash{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--ok);border-radius:6px;padding:10px 14px;margin-bottom:16px}
.err{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--danger);border-radius:6px;padding:10px 14px;margin-bottom:16px}
.target-box{background:var(--paper);border:1px solid var(--line);border-left:4px solid var(--accent);border-radius:8px;padding:12px 14px;margin-bottom:16px;font-size:.92rem}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.field{margin-bottom:14px}
.field label{display:block;font-weight:500;font-size:.92rem;margin-bottom:4px}
.req{color:var(--danger);margin-left:3px}
input[type=text],input[type=url],input[type=number],select,textarea{
  font:inherit;font-size:.94rem;width:100%;max-width:100%;padding:9px 11px;
  border:1px solid #c6d3dc;border-radius:8px;background:#fff;color:var(--ink);line-height:1.5
}
textarea{resize:vertical}
.hint{font-size:.82rem;color:var(--ink-soft);margin-top:3px}
.actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:16px}
button,.btn{
  font:inherit;font-size:.94rem;min-height:44px;padding:8px 20px;border-radius:8px;
  border:1px solid var(--accent);background:var(--accent);color:#fff;cursor:pointer;
  display:inline-flex;align-items:center;justify-content:center;text-decoration:none
}
button:hover,.btn:hover{background:#14617f;border-color:#14617f}
.btn.ghost{background:var(--card);color:var(--gold);border-color:var(--gold)}
.btn.ghost:hover{background:var(--paper)}
.sub-list{list-style:none;margin:0;padding:0}
.sub-item{padding:14px 0;border-bottom:1px dashed var(--line)}
.sub-item:last-child{border-bottom:0}
.sub-hd{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:4px}
.badge{display:inline-block;font-size:.78rem;padding:2px 9px;border-radius:999px;font-weight:500}
.badge.pending{background:#fef7e0;color:#8a4500}
.badge.approved{background:#e6f4ea;color:#137333}
.badge.rejected{background:#fce8e6;color:#b42318}
.badge.type{background:var(--paper);color:var(--ink-soft);border:1px solid var(--line)}
.sub-summary{margin:6px 0 0;font-size:.92rem;white-space:pre-wrap;overflow-wrap:anywhere}
.sub-reply{margin:8px 0 0;padding:8px 12px;border-radius:6px;background:var(--paper);border-left:3px solid var(--gold);font-size:.88rem;overflow-wrap:anywhere}
.pager{display:flex;gap:10px;align-items:center;margin-top:14px;flex-wrap:wrap}
footer{margin-top:56px;border-top:1px solid var(--line);background:var(--card)}
.ft{max-width:900px;margin:0 auto;padding:18px 20px;font-size:.82rem;color:var(--ink-soft);display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px}
.skip{position:absolute;left:-9999px;top:8px;z-index:100;background:#14303c;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none}
.skip:focus{left:12px}
:focus-visible{outline:3px solid #f0c04a;outline-offset:2px}
@media (max-width:640px){
  .grid2{grid-template-columns:1fr;gap:0}
  .card{padding:16px}
  main{padding:0 14px}
  .hd-inner{padding:14px}
}
</style>
</head>
<body>
<a class="skip" href="#main">跳到主要內容</a>
<header>
  <div class="hd-inner">
    <div class="hd-title serif"><a href="/"><img class="brand-logo" src="/assets/logo-books.svg" alt="" aria-hidden="true">屬靈共同書目</a></div>
    <nav class="hd-nav"><a href="/">書目瀏覽</a> ・ <a href="/shelf.php">我的書庫</a> ・ <a href="/me.php">我的帳號</a></nav>
  </div>
</header>

<main id="main">
  <h1 class="serif">會員補充建檔與書目異常回報</h1>
  <p class="note">感謝 <?= $e($me['name']) ?> 協助維護屬靈共同書目！所有提報都會由協會同工審核後處理，不會直接改動公開資料。</p>

  <nav class="tabs" aria-label="提報類型">
    <a class="tab<?= $type === 'new_book' ? ' active' : '' ?>" href="<?= $e($tabUrl('new_book')) ?>"<?= $type === 'new_book' ? ' aria-current="page"' : '' ?>>補充新書建檔</a>
    <a class="tab<?= $type === 'book_issue' ? ' active' : '' ?>" href="<?= $e($tabUrl('book_issue')) ?>"<?= $type === 'book_issue' ? ' aria-current="page"' : '' ?>>書目異常回報</a>
  </nav>

  <?php if ($flash): ?><div class="flash" role="status" tabindex="-1" autofocus><?= $e($flash) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="err" role="alert" tabindex="-1" autofocus><?= $e($error) ?></div><?php endif; ?>
  <?php if (!$tableReady): ?><div class="err" role="alert">提報功能資料表尚未建置完成，暫時無法送出表單。</div><?php endif; ?>

  <section class="card" aria-labelledby="hForm">
    <?php if ($type === 'new_book'): ?>
    <h2 id="hForm" class="serif">補充新書建檔</h2>
    <p class="note" style="margin-bottom:14px">若您在站上搜尋不到某本基督教屬靈書籍，歡迎填寫書目資訊提供我們審核收錄（標示 <span class="req">*</span> 為必填）。</p>
    <form method="post" action="/submit.php?type=new_book">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="submission_type" value="new_book">

      <div class="field">
        <label for="fTitle">書名<span class="req">*</span></label>
        <input type="text" id="fTitle" name="title" required maxlength="255" value="<?= $e($val('title')) ?>">
      </div>

      <div class="grid2">
        <div class="field">
          <label for="fSubtitle">副書名</label>
          <input type="text" id="fSubtitle" name="subtitle" maxlength="255" value="<?= $e($val('subtitle')) ?>">
        </div>
        <div class="field">
          <label for="fOrig">原文書名</label>
          <input type="text" id="fOrig" name="original_title" maxlength="255" value="<?= $e($val('original_title')) ?>">
        </div>
      </div>

      <div class="grid2">
        <div class="field">
          <label for="fAuthor">作者<span class="req">*</span></label>
          <input type="text" id="fAuthor" name="author" required maxlength="200" value="<?= $e($val('author')) ?>">
        </div>
        <div class="field">
          <label for="fTrans">譯者</label>
          <input type="text" id="fTrans" name="translator" maxlength="200" value="<?= $e($val('translator')) ?>">
        </div>
      </div>

      <div class="grid2">
        <div class="field">
          <label for="fPub">出版社<span class="req">*</span></label>
          <input type="text" id="fPub" name="publisher" required maxlength="150" value="<?= $e($val('publisher')) ?>">
        </div>
        <div class="field">
          <label for="fDate">出版日期</label>
          <input type="text" id="fDate" name="publish_date" maxlength="20" placeholder="例如 2026-05 或 2026" value="<?= $e($val('publish_date')) ?>">
          <div class="hint">格式：YYYY、YYYY-MM 或 YYYY-MM-DD</div>
        </div>
      </div>

      <div class="grid2">
        <div class="field">
          <label for="fIsbn">ISBN</label>
          <input type="text" id="fIsbn" name="isbn" maxlength="32" placeholder="ISBN-13（978/979 開頭）或 ISBN-10" value="<?= $e($val('isbn')) ?>">
          <div class="hint">可含連字號，系統會自動清理格式</div>
        </div>
        <div class="field">
          <label for="fPages">頁數</label>
          <input type="number" id="fPages" name="page_count" min="1" max="10000" value="<?= $e($val('page_count')) ?>">
        </div>
      </div>

      <div class="grid2">
        <div class="field">
          <label for="fLang">語言</label>
          <select id="fLang" name="language">
            <option value="">（未指定）</option>
            <?php foreach (SUBMISSION_LANGUAGES as $langOpt): ?>
            <option value="<?= $e($langOpt) ?>"<?= $val('language') === $langOpt ? ' selected' : '' ?>><?= $e($langOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="fBind">裝訂</label>
          <select id="fBind" name="binding">
            <option value="">（未指定）</option>
            <?php foreach (SUBMISSION_BINDINGS as $bindOpt): ?>
            <option value="<?= $e($bindOpt) ?>"<?= $val('binding') === $bindOpt ? ' selected' : '' ?>><?= $e($bindOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="field">
        <label for="fSrcUrl">出版社／書房參考網址</label>
        <input type="url" id="fSrcUrl" name="source_url" maxlength="500" placeholder="https://..." value="<?= $e($val('source_url')) ?>">
        <div class="hint">僅接受 http:// 或 https:// 公開網址，方便管理員核對書目資訊</div>
      </div>

      <div class="field">
        <label for="fCovUrl">封面圖片網址</label>
        <input type="url" id="fCovUrl" name="cover_url" maxlength="500" placeholder="https://..." value="<?= $e($val('cover_url')) ?>">
      </div>

      <div class="field">
        <label for="fSum">內容簡介</label>
        <textarea id="fSum" name="summary" rows="4" maxlength="2000" placeholder="選填，最多 2000 字"><?= $e($val('summary')) ?></textarea>
      </div>

      <div class="field">
        <label for="fNote">補充說明</label>
        <textarea id="fNote" name="note" rows="2" maxlength="500" placeholder="給審核同工的補充備註（選填，最多 500 字）"><?= $e($val('note')) ?></textarea>
      </div>

      <div class="actions">
        <button type="submit"<?= !$tableReady ? ' disabled' : '' ?>>送出建檔申請</button>
        <a class="btn ghost" href="/">返回書目瀏覽</a>
      </div>
    </form>

    <?php else: ?>
    <h2 id="hForm" class="serif">書目異常回報</h2>
    <p class="note" style="margin-bottom:14px">若您發現站上書目的作者、書名、ISBN、購書連結、封面有誤，或有重複／非書籍商品，請在此回報。</p>

    <?php if ($targetBook): ?>
    <div class="target-box">
      <strong>回報書目：</strong>
      <a href="/book/<?= (int) $targetBook['book_id'] ?>" target="_blank" rel="noopener">#<?= (int) $targetBook['book_id'] ?>《<?= $e($targetBook['title']) ?>》↗</a>
      <div class="note">
        <?php
          $metaBits = array_filter([
              $targetBook['author'] ? '作者：' . $targetBook['author'] : null,
              $targetBook['publisher'] ? '出版社：' . $targetBook['publisher'] : null,
              ($targetBook['isbn13'] ?: $targetBook['isbn10']) ? 'ISBN：' . ($targetBook['isbn13'] ?: $targetBook['isbn10']) : null,
          ]);
          echo $e(implode(' ・ ', $metaBits));
        ?>
      </div>
    </div>
    <?php elseif ($bookIdParam > 0): ?>
    <div class="err" role="alert">找不到編號 #<?= (int) $bookIdParam ?> 的上架書目，請確認編號或從該書目頁點選「回報書目異常」。</div>
    <?php endif; ?>

    <form method="post" action="/submit.php?type=book_issue<?= $bookIdParam > 0 ? '&amp;book_id=' . (int) $bookIdParam : '' ?>">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="submission_type" value="book_issue">

      <?php if ($targetBook): ?>
      <input type="hidden" name="book_id" value="<?= (int) $targetBook['book_id'] ?>">
      <?php else: ?>
      <div class="field">
        <label for="fBookId">書目編號或網址<span class="req">*</span></label>
        <input type="text" id="fBookId" name="book_id" required maxlength="200" placeholder="例如 12345 或 https://books.zh.church/book/12345" value="<?= $bookIdParam > 0 ? (int) $bookIdParam : '' ?>">
        <div class="hint">建議直接從該書目詳情頁點擊「回報書目異常／資料錯誤」進入，會自動帶入書目編號</div>
      </div>
      <?php endif; ?>

      <div class="grid2">
        <div class="field">
          <label for="fIssueType">異常類型<span class="req">*</span></label>
          <select id="fIssueType" name="issue_type" required>
            <option value="">請選擇異常類型…</option>
            <?php foreach (SUBMISSION_ISSUE_TYPES as $ik => $ilabel): ?>
            <option value="<?= $e($ik) ?>"<?= $val('issue_type') === $ik ? ' selected' : '' ?>><?= $e($ilabel) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="fField">涉及欄位（選填）</label>
          <select id="fField" name="field_name">
            <option value="">（未指定）</option>
            <?php foreach (SUBMISSION_ISSUE_FIELDS as $fn): ?>
            <option value="<?= $e($fn) ?>"<?= $val('field_name') === $fn ? ' selected' : '' ?>><?= $e($fn) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="field">
        <label for="fDesc">問題說明<span class="req">*</span></label>
        <textarea id="fDesc" name="description" required rows="4" maxlength="1500" placeholder="請簡述發現的錯誤或異常情況（至少 5 字，最多 1500 字）"><?= $e($val('description')) ?></textarea>
      </div>

      <div class="field">
        <label for="fSuggest">建議更正內容（選填）</label>
        <textarea id="fSuggest" name="suggested_value" rows="2" maxlength="500" placeholder="若您知道正確資訊，歡迎填寫（最多 500 字）"><?= $e($val('suggested_value')) ?></textarea>
      </div>

      <div class="field">
        <label for="fRefUrl">參考來源網址（選填）</label>
        <input type="url" id="fRefUrl" name="reference_url" maxlength="500" placeholder="https://..." value="<?= $e($val('reference_url')) ?>">
        <div class="hint">例如出版社官網或重複書目的網址（僅接受 http:// 或 https://）</div>
      </div>

      <div class="actions">
        <button type="submit"<?= !$tableReady ? ' disabled' : '' ?>>送出異常回報</button>
        <?php if ($targetBook): ?>
        <a class="btn ghost" href="/book/<?= (int) $targetBook['book_id'] ?>">返回書目頁</a>
        <?php else: ?>
        <a class="btn ghost" href="/">返回書目瀏覽</a>
        <?php endif; ?>
      </div>
    </form>
    <?php endif; ?>
  </section>

  <section class="card" id="my-submissions" aria-labelledby="hMySub">
    <h2 id="hMySub" class="serif">我的提報紀錄（共 <?= (int) $myList['counts']['total'] ?> 筆）</h2>
    <p class="note" style="margin-bottom:12px">待審核 <?= (int) $myList['counts']['pending'] ?>・已核准 <?= (int) $myList['counts']['approved'] ?>・已駁回 <?= (int) $myList['counts']['rejected'] ?></p>

    <?php if (!$myList['items']): ?>
    <p class="note" style="margin:0">目前還沒有提報紀錄。</p>
    <?php else: ?>
    <ul class="sub-list">
      <?php foreach ($myList['items'] as $it):
          $st = $it['status'];
          $tp = $it['submission_type'];
          $p = $it['payload'];
      ?>
      <li class="sub-item">
        <div class="sub-hd">
          <span class="badge <?= $e($st) ?>"><?= $e(SUBMISSION_STATUSES[$st] ?? $st) ?></span>
          <span class="badge type"><?= $e(SUBMISSION_TYPES[$tp] ?? $tp) ?></span>
          <strong>#<?= (int) $it['submission_id'] ?></strong>
          <?php if ($tp === 'new_book'): ?>
            <span>《<?= $e($p['title'] ?? '（未填書名）') ?>》</span>
            <?php if (!empty($p['author'])): ?><span class="note" style="margin:0">・<?= $e($p['author']) ?></span><?php endif; ?>
          <?php else: ?>
            <?php if ($it['book_id'] !== null && (int) $it['book_is_published'] === 1): ?>
              <a href="/book/<?= (int) $it['book_id'] ?>">#<?= (int) $it['book_id'] ?>《<?= $e($it['book_title'] ?? '') ?>》</a>
            <?php elseif ($it['book_id'] !== null): ?>
              <span>書目 #<?= (int) $it['book_id'] ?><?= $it['book_title'] ? '《' . $e($it['book_title']) . '》' : '' ?></span>
            <?php else: ?>
              <span>（原關聯書目已合併或移除）</span>
            <?php endif; ?>
            <?php if (!empty($p['issue_type'])): ?>
              <span class="note" style="margin:0">・<?= $e(SUBMISSION_ISSUE_TYPES[$p['issue_type']] ?? $p['issue_type']) ?></span>
            <?php endif; ?>
          <?php endif; ?>
          <span class="note" style="margin:0 0 0 auto"><?= $e(substr($it['created_at'], 0, 16)) ?></span>
        </div>

        <?php if ($tp === 'book_issue' && !empty($p['description'])): ?>
        <p class="sub-summary"><?= $e($p['description']) ?></p>
        <?php elseif ($tp === 'new_book'): ?>
        <p class="note" style="margin:4px 0 0">
          <?= $e(implode(' ・ ', array_filter([
              !empty($p['publisher']) ? '出版社：' . $p['publisher'] : null,
              !empty($p['isbn']) ? 'ISBN：' . $p['isbn'] : null,
              !empty($p['publish_date']) ? '出版：' . $p['publish_date'] : null,
          ]))) ?>
        </p>
        <?php endif; ?>

        <?php if ($it['reviewed_at'] !== null): ?>
        <div class="sub-reply">
          <strong>審核回覆</strong>（<?= $e(substr($it['reviewed_at'], 0, 16)) ?>）：
          <?= $it['review_note'] !== null && $it['review_note'] !== '' ? nl2br($e($it['review_note'])) : ($st === 'approved' ? '已確認並收錄處理，謝謝您的協助！' : '未填寫備註') ?>
        </div>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>

    <?php if ($myList['pages'] > 1): ?>
    <nav class="pager" aria-label="提報紀錄分頁">
      <?php if ($myList['page'] > 1): ?>
        <a class="btn ghost" href="<?= $e($tabUrl($type) . '&p=' . ($myList['page'] - 1) . '#my-submissions') ?>">上一頁</a>
      <?php endif; ?>
      <span class="note" style="margin:0">第 <?= (int) $myList['page'] ?> / <?= (int) $myList['pages'] ?> 頁</span>
      <?php if ($myList['page'] < $myList['pages']): ?>
        <a class="btn ghost" href="<?= $e($tabUrl($type) . '&p=' . ($myList['page'] + 1) . '#my-submissions') ?>">下一頁</a>
      <?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
  </section>
</main>

<footer><div class="ft">
  <span>© 2026 中華基督教網路發展協會(CCNDA)</span>
  <span><a href="/changelog.php"><?= ($v = app_version()) !== '' ? 'v' . $e($v) : '版本資訊' ?></a></span>
</div></footer>
</body>
</html>
