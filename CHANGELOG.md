# 更新紀錄(CHANGELOG)

本檔記錄 books.zh.church(CCNDA 屬靈共同書目)每一版的重點變更。
版本號採語意化版本(SemVer):`主版本.次版本.修訂`。首頁 footer 顯示至次版本(如 `v1.0`)。

- **主版本**:重大架構或功能里程碑(例:正規化正式版、管理後台上線)
- **次版本**:新增功能(例:訂閱、進階篩選、使用者書庫)
- **修訂**:修 bug、資料修正、小調整

發布流程:更新 `VERSION` → 在本檔新增版本區塊 → commit → 建 git tag `vX.Y.Z` → `git push` → 主機 `./deploy/deploy.sh` → 同步首頁 footer 版號。

---

## [1.34.3] - 2027-01-07

休士頓證主的分類（Asana 1221840698953596）。接在 1.34.2 後面；沒有資料表異動，程式上線後在主機跑一次。

### 新增

- `tools/apply_cciusa_categories.php`：照休士頓證主官網的 47 種分類放到站內分類（對照表 `tools/cciusa_category_map.tsv`，小霏 2027-01-02 定），取代原本用書名關鍵字猜的。
  - 只有這家有的書才換主要分類；別家也有的書（含 `editions` 有別家版本的）只補標籤；人工定過分類的書不動，讀不到人工分類表就停。
  - 單獨指定的 13 本和下架的 3 本列在 `tools/cciusa_book_overrides.tsv`，書名對不上就停；不再看到官網分類是月曆、文具就下架。
  - 整批同一個交易：鎖住、改、讀回核對、存備份檔，主機和第二台都存好、雜湊一樣才提交（`tools/apply_cciusa_remote.sh`）；`--undo=檔案` 只還原這次改過的書，被別人改過就不還原；`--check=檔案` 只查不改。步驟見 `deploy/cciusa-categories.md`。
  - `--report=檔案` 列出主要分類會變或下架的書。

## [1.34.2] - 2027-01-03

休士頓證主（cciusa）重複版本和電子書（Asana 1221842255831721）。接在 1.34.1 後面；沒有資料表異動，另附一份資料修正檔，程式先上、資料後跑。

### 修正

- 匯入休士頓證主時，同一家店同一本書的第二個網址不再多開一個版本：貨號已經有的略過；貨號是新的但同 ISBN、同類型（紙本／電子書、繁體／簡體）已有版本的先不匯，列出來給人看，確定不同本再加 `--allow-same-isbn=貨號`。別家來源不受影響。
- 休士頓證主官網分類「電子書」的商品記成電子書、購書鈕標「休士頓證主(電子書)」；以前都當成紙本。

## [1.34.1] - 2027-01-03

小修正一包（PR #94、#101、#103、#105，和 1.34.0 驗收時看到的小問題）。沒有資料庫異動。

### 修正

- 手機版首頁書卡不再撐出橫向捲動：書名或簡介裡有很長的網址時，整頁會多出約 20px 可以左右滑。書卡可以斷行、欄寬最小 0（PR #94，Asana 1221829584112636）。
- 短評按「實用」之後再打開檢舉表單，實用數不會變回按之前的數字；網路慢、回應還沒到就打開檢舉也一樣，等回應時不能重複按（大蘇 1/2 驗收、小鹿 1/2 審查看到；只是畫面，資料一直是對的）。
- 重複書合併工具 `tools/merge_duplicate_books.php`：`--dry-run`（只看）與 `--commit`（寫入）一定要擇一，不認得的參數（含 `--help`）印用法就結束、不連資料庫（12/27 誤跑事故的防再發；PR #105，Asana 1221846636665545）。測試掛進自動檢查。
- Tecman 爬蟲：`--full --limit` 不再把紀錄檔存成只剩那幾筆，重抓失敗的下次會補抓；讀寫一律 utf-8；測試掛進自動檢查（PR #101）。
- 作者隱藏的事後檢查改成以書為單位：一本書至少要有一位作者看得到（PR #103；只改註解和檢查用的查詢）。

### 測試

- test_shelves.php 只看 get_me_book() 那一支有沒有用共用的 session 名稱；test_member_dev.php 取書改挑已上架的（小鹿 1/2 附註）。

## [1.34.0] - 2027-01-02

會員功能三項＋搜尋引擎索引修正，熊叔叔 1/1 同意一起上線。

### 新功能：我的書庫（M2-2；PR #90）

- 登入後可以把書標成「想讀」「在讀」「已讀」，在 `/shelf.php` 看自己的書庫。預設不公開；會員可以自己打開公開，也可以選擇不讓搜尋引擎收錄。
- 書庫的登入判斷改用 `MEMBER_SESSION_NAME`（1.33.2 改過 cookie 名，原本寫死舊名，登入的人按「加入書庫」會一直被叫去登入）；tests/test_member_dev.php 加 5 項，真的登入、加書、移出。
- 資料庫：`2026-12-24_member_books.sql`（新表 member_books、members 加兩欄），要先跑再換程式。

### 新功能：後台書目編修（M2-4；PR #74）

- 管理者在 `/admin/books.php` 修改書目資料；評論審核沿用現有的後台頁。

### 修正：登入後頭像沒有顯示（PR #93）

- 會員頭像破圖防護（M2-1；Asana 1221829411305081）：`/me.php` 與 `/login_confirm.php` 的頭像 `<img>` 改以同源外掛腳本 `/assets/avatar-fallback.js`（經 `asset_url()` 帶版號；CSP 維持嚴格 `script-src 'self'` 不開 `unsafe-inline`）監聽載入錯誤與已失敗狀態，圖片 404 時改顯示首字圓形佔位 `.ph`、不再破圖；`/login_confirm.php` 無頭像時亦補齊 `.ph` 佔位；新增離線測試 `tools/test_avatar_fallback.php`（掛進 CI）與 `tests/test_member_dev.php` 重登覆寫 `avatar_url` 驗證。

### 修正（PR #107，原編 1.33.3）：Search Console 索引錯誤（作者／出版社頁的標準網址、舊網址、空作者頁）

小秘 12/29 盤點 GSC（Asana 母票 1221869054782067、原票 1221826631776389）：「Google 選擇的標準網頁不同」1,716 頁、404 186 頁。

- 作者／出版社／分類頁直接打 `person.php?id=N`（`publisher.php`、`category.php` 同）→ 301 到短網址 `/person/N`（第 2 頁起帶 `?page=N`；出版社變體轉到正規社）。不存在、分頁超界、頁碼不是數字的照舊 404，不轉。nginx 的短網址 rewrite 不會觸發（REQUEST_URI 仍是 `/person/N`），nginx 設定不用改。
- 首頁只篩一位作者／一家出版社時，canonical 原本指 `person.php?id=N`，跟作者頁自己的 canonical `/person/N` 不同，Google 因此另選標準網頁 → 改指 `/person/N`、`/publisher/N`。首頁「看作者頁」連結同步改短網址。
- 首頁作者／出版社再加其他篩選（分類、換頁、另一位作者…），例如 `/?publisher=7043&category=37` → `noindex,follow`（組合太多）。
- 沒有上架書的作者／出版社／分類頁：照常 200 給人看，加 `noindex,follow`（sitemap 本來就只列有書的）。
- 不做：`/?person=N`、`/?publisher=N` 不 301 —— 作者頁「在搜尋頁篩選全部」按鈕就是這個網址，轉走會回不到篩選頁；改靠 canonical。`login.php?r=` 的 noindex 是刻意的（另票 1221849802838842）。被併掉的書號（book_redirects）本來就不在 sitemap（只列存在且上架的書）。
- 測試：tools/test_home_seo.js 13 項（舊版 index.html 7 項不過）；tests/test_pp_pages_dev.sh 45 項（舊版 entity_page.php 5 項不過），新增 tests/pp_router.php 讓 php -S 走跟 nginx 一樣的短網址；test_ad_slots_dev.sh、test_nginx_csp_dev.sh 改走短網址並驗 .php 會 301。

### 修正：以利「2014/4/1」這類月日不補 0 的出版日期解析錯

- tools/lib_pubdate.php 的 parse_date() 以前先刪掉非數字再切，「2014/4/1」→ 201441 → 月份 41 不合法、只剩年；「2001/1/12」→ 2001112 → 被切成 2001-11-02；「2016年11月第1版」被多收一個日。更早的版本直接存成 2014-41，正式庫 42 筆版本、32 本書已在 12/27 用 fix6 修正（Asana 1221359930458792）。
- 現在「四碼西元年＋分隔字＋月＋（分隔字＋日）」先照分隔字拆、補 0，再走原本的佔位值、年份當天數防呆。月份不合法只留年、日不合法只留年月，不硬湊；這兩種會記警告，import.php 匯入時印 `[出版日期]` 一行。民國寫法照舊。
- 所有來源（以利、天恩、浸宣、天道、logos…）都經過同一個 parse_date()，一起受益。
- tests/test_pubdate.php 加 18 項（舊版跑會失敗 12 項）。

## [1.33.2] - 2026-12-27

### 安全：換台灣聖經網 SSO 驗章公鑰，會員全部重新登入

- 台灣聖經網 SSO 換了新的簽章金鑰，`twsso` 驗章改用新公鑰（新指紋 2481c7c5b3190554）。
- 會員 session 名稱從 `books_member` 改成 `books_member_r2`（`MEMBER_SESSION_NAME` 常數）：舊 cookie 一律對不到 session，部署後所有會員要重新登入一次。
- 本版只含換金鑰的兩個修改（cherry-pick 自 PR #98），不含尚未上線的「我的書庫」（M2-2）。
- session 另記世代標記 `_epoch`（`MEMBER_SESSION_EPOCH`＝2）：沒有或不同的 session 整包清空並換新 id。只改名的話，知道自己舊 session id 的人改用新 cookie 名帶同一個 id 仍是登入狀態（小秘 12/26 每晚自動審查）。
- tools/sso_rotate_verify.php：換鑰驗收工具，`sig` 改白名單判（只有簽章之後才會出現的 why 才算 pass，壞檔與沒列到的印 unknown），結束碼 0／1／3 跟 sig 一致。
- tests/test_member_dev.php 9a：新名 cookie 是登入狀態、舊名不是；9b：舊世代 session 檔改帶新 cookie 名也不是登入狀態，舊檔會被刪掉。

## [1.33.1] - 2026-12-26

### 修正：休士頓證主（cciusa）、ccsg 匯入的出版社、出版日期是空的

- 這兩個爬蟲把欄位寫成 publisher_raw／pub_date，匯入程式只讀 publisher／publish_date，所以 12/26 匯進來的 cciusa 4,907 個版本、ccsg 539 個版本出版社和出版日期全空（cciusa 新書 671 本書層也空）。小霏抽查發現。
- tools/lib_import.php 加 imp_field_aliases()：正式欄位沒值才拿別名補（ustiendao 兩個都有的照舊）；import.php map_record() 一開頭呼叫。
- 新增 tools/backfill_pub_from_extra.php：從 books.extra 原始紀錄補回已匯入的空欄位，只補空的、可重跑；預設試跑。
- tools/test_lib_import.php 加 7 項、新增 tools/test_backfill_pub.php 9 項並掛進 CI（Asana 1221840943266840）。

## [1.33.0] - 2026-12-26

### 休士頓證主（cciusa）登記成匯入來源（只登記，資料匯入另跑）

- tools/lib_import.php 登記 cciusa：幣別 USD、購書平台名「休士頓證主」，`import.php --source=cciusa` 可以跑（小霏爬蟲 PR #88；Asana 1221580746915272）
- 書目頁購書連結排序、後台來源標籤、「關於本站」地區（美國）、封面轉存白名單一併登記
- 每日排程先不加（同 Tecman）：正式庫第一次全量匯入、數字核過後再決定
- 使用者看得到的改變要等匯入正式庫以後才出現（書目頁多出「休士頓證主」購書連結、關於本站多一個來源）

### 修正
- 書目頁前端重畫時，購書鈕、延伸連結比照伺服器端只輸出 http／https 網址：資料裡若有 `javascript:`、`data:`、`//別的網站` 之類的網址，那顆鈕／那條連結整個不出（原本伺服器端有擋、頁面載入後前端 render() 重畫沒擋）；補 tools/test_book_link_safeurl.js 並掛進自動檢查（小布審查發現，Asana 1221826515921283）。
- 衛理爬蟲詳細資料切欄位比照匯入端兩道防護：「出版社／出版／初版」前面要有空白才切；前段有沒配對的左括號不切。「出版社：道聲出版社：台北」不再被截成「道聲」、「天道書樓(分類：神學)」不再截成「天道書樓(」（小霏第二審建議，Asana 1221801474622154）。
- 首頁、書目頁的原始 HTML（還沒跑 JS）裡，作者／出版社／分類／另一版本／購書／延伸連結和封面的網址不再夾著沒代換的樣板變數（${…}）：Google 把它當真網址去爬，Search Console 有 /?category=%24%7Bb.category_id%7D 曝光，也從那裡發現書目頁。前端改用 attr() 組 href／src，畫面不變；tools/test_template_href.php 掛進 CI（Asana 1221826502188304）。

## [1.32.0] - 2026-12-24

### 新分類「職場工作」＋人工分類表（Asana 1219443739920971；熊叔叔 12/21 TG 甲；PR #82 小布、小雙審過 ca32b79）

- 新表 book_category_locks（人工分類）：17 支 apply_*_categories.php 遇到表上的書，瀏覽分類整段不動；classify_categories.php 選書排除（鎖定的書也不走非書下架判斷）
- merge_duplicate_books.php：合併時鎖定改掛主檔（主檔已鎖以主檔為準、衝突印一行）
- 資料：新增分類 U「職場工作」，小霏書單 778 本掛上並寫進人工分類表（2026-12-24_workplace_category.sql；還原 _undo.sql）

### 首頁只篩一位作者／出版社時 canonical 指向作者頁／出版社頁（Asana 1221696867820294 GSC；PR #77 小布、小雙審過 608394）

- public/index.html seoSync()：只剩單一 person／publisher、第 1 頁、沒有其他篩選時，canonical 改指 person.php?id=N／publisher.php?id=N；其餘照舊
- tools/test_home_seo.js 12 項，掛進 CI

## [1.31.3] - 2026-12-24

### 書目頁版本資訊：購書管道版本沒有書名等主文字時，改顯示來源名稱

- 購書管道版本列的主文字空白時（如 Tecman、天道北美的部分版本），改顯示來源書房名稱，名稱一律跳脫（小秘；大沈、小雙審過；Asana 1221429119431127）
- 其他書的版本列不變；新增 tests/test_edition_label.php

## [1.31.2] - 2026-12-24

### 新加坡 Tecman 書房爬蟲（crawler/tecman_crawler.py；只動爬蟲，網站畫面不變）

- 新爬蟲：依 sitemap lastmod 增量抓 Tecman 書房（新加坡）華文書，產 crawler/data/tecman_books.jsonl，不寫資料庫；純拼音書名標 needs_zh_title，交給 1.31.0 匯入端只准 ISBN 合併（小霏；Asana 1221580339963112）
- 簡轉繁共用函式（s2t、to_tw、looks_hans 等）從 ccsg 爬蟲搬到 crawler/common.py，ccsg 行為不變
- 匯入另跑：先在副本用全店 jsonl dry-run 對過，再上正式庫

## [1.31.1] - 2026-12-24

### 衛理書房爬蟲（crawler/methodist_crawler.py；只動爬蟲，網站畫面不變）

- 詳細資料切割補標籤，出版社欄不再吃進後面的「出版年月／出版年／出版日／原作名／書系／印刷時間／裝訂／…」（「基督教文藝出版社 出版年月： 2026-08」→「基督教文藝出版社」，出版日期也取得到）；「出 版日期」字間斷開、「裝訂／」也認（Asana 1221799352428616）
- 標籤表與匯入端（tools/lib_import.php）同一份 tools/pub_tail_labels.txt，兩邊測試互驗；新測試 tools/test_methodist_publisher.py 進 CI
- 只對之後新抓的商品生效；已入檔的舊紀錄靠 1.31.0 匯入端去尾巴＋出版社清理 SQL

## [1.31.0] - 2026-12-24

### 匯入器（tools/import.php；只動匯入工具，網站畫面不變）

- 規則判 hold 的人名（照原署名走、沒拆，例如「編繪:小秀」）站上沒有同名列就不建也不掛，跟 fix_person_names.php 同一條；原值仍在 books.author／extra，dry-run 與正式跑都列清單（Asana 1221699693119906）。注意：新匯入的書若只有部分署名被 hold，書目頁只顯示沒被 hold 的人（book.php 只在一個人都沒有時才退回 books.author），與 fix_person_names 重切的結果一致
- 登記新加坡 Tecman 書房（source=tecman）：幣別 SGD、購書平台名「Tecman 書房(新加坡)」（跟 tecman_links.php 同名）、封面轉存清單；同一個商品網址多列只取 lastmod 最新那列；商品名是拼音（needs_zh_title）的只准用 ISBN 合併到既有的書，比不到就不匯；併進去時署名、出版社只掛站上已有的同名，不建新的拼音人名／出版社，也不拿拼音補書的作者欄；lastmod 用時間比（不是字串比）（Asana 1221580339963112）
- 出版社欄去掉黏在後面的書目欄位（「群言出版社 出版時間 : 2014-01」→「群言出版社」；標籤前空白可有可無（但 出版社／出版／初版 前面要有空白）、標籤後接冒號才剝，剝完留下沒配對的括號就不剝；標籤表與衛理爬蟲同一份 tools/pub_tail_labels.txt），擋住新的髒出版社；既有 77 筆另案清理
- 登記表（SOURCE_CURRENCY、SOURCE_PLATFORM）與上面幾條規則搬到 tools/lib_import.php，tools/test_lib_import.php 單元測試進 CI

## [1.30.2] - 2026-12-23

### 改版不吃舊快取

- /assets/ 的 js 網址都帶 ?v=版號（PHP 頁用 asset_url()，靜態 html 寫死版號並由 tools/test_asset_version.php 檢查跟 VERSION 一致；1.30.1 的 lang.js 還是 ?v=1.30.0，就是這支測試抓到的）

## [1.30.1] - 2026-12-23

### 分享預覽（熊叔叔 12/23 TG：42551 在 TG 的預覽是網站圖示、不是書封）

- 書頁 og:image 補 og:image:secure_url、og:image:type、og:image:alt，加 twitter:image／twitter:image:alt
- og:description／description 的換行與連續空白收成一個空白（預覽一行）

## [1.30.0] - 上線日

### 頁尾廣告（Asana 1221697650481812；熊叔叔 12/21 TG 甲照版位草案做）

- 書頁、作者頁、出版社頁、首頁（含搜尋與篩選結果）在內容全部之後、頁尾之前放 Google Ad Manager 300x250：桌機 books_pc_300x250＋books_pc_300x250_b 並排、手機 books_m_300x250（版位代碼與開關在 public/assets/ads.js 開頭）
- 捲到附近才載 gpt.js、才要廣告（setConfig lazyLoad）；沒填滿收起空框（collapseDiv ON_NO_FILL），全部沒填滿連「廣告」字樣整塊收起；min-height 預留高度
- 不放：登入、會員 me、後台、關於、API 說明、更新紀錄、找不到的頁面
- nginx CSP：GPT 官方不支援網域白名單，script-src／connect-src 改 https:、新增 frame-src https:；object-src、frame-ancestors、base-uri、form-action 不變（上線要更新主機上的 nginx 設定）
- 測試：tools/test_ad_slots.php（CI）、tests/test_ad_slots_dev.sh（開發庫實際頁面）
- 給出版社的授權信草稿：「也不放廣告」改成「廣告只放在頁尾、不影響前往購買連結」（草稿尚未寄出）

## [1.29.0] - 2026-12-20

### 新來源：新加坡證主（ccsg，cc-sg.org）

- 爬蟲 crawler/ccsg_crawler.py（小霏）：商品 API（WooCommerce Store API）＋sitemap；簡體欄位轉台灣字形、原文存 hans；英文書（no_zh）、紅包封／十字架／禮品（not_book）、沒有 ISBN 的期刊（periodical）不進主檔，記 data/ccsg_skipped.jsonl
- 登記成來源：書目頁顯示「新加坡證主」（排序 21）、匯入幣別 SGD、後台簡稱「證主」、API 地區「新加坡」、封面搬 R2、關於本站加新加坡一列
- 每日新品：new_arrivals.py --source ccsg（collect_new），daily_new.sh 加 run_source ccsg；一輪最多 300 本（這個來源的 --max-pages 是「一輪最多幾本」，不是頁數，同 bappress）
  - pid 一律用商品 id：只在 sitemap 的書（多半缺貨）讀商品頁 <body> 的 postid-<id>（不用 data-product_id，那是相關商品）；缺貨↔補貨在 API 進出時 pid 不換、主檔不多一筆（小布 12/19 審查；cora-lab 快取 60 頁 postid＝API id 全符）
  - 只在 sitemap 的書抓頁前用網址判斷看過沒（主檔＋skipped 的 source_url；sitemap 與 API 網址字串相同）
  - 200 但沒有商品版面（沒有 postid：維護頁、驗證頁、改版）當成抓不到、刪掉那頁快取（polite_fetch 200 就寫快取，不刪永遠補不到）、下次補抓，不記 skipped；商品頁沒書名才記 no_title。非書照舊記 skipped
  - 商品 API 每日強制重抓，任何一頁失敗整輪算失敗（沒走完的話，API 後面頁的書會被當成「只在 sitemap」、pid 改用網址，同一本書入檔兩次）
  - sitemap 0 頁、這輪全部抓不到 → 排程記失敗，不記成「成功、0 本」
- 每日新品實跑 dry-run（12/19）：API 4 頁＋sitemap 1 次、這輪做 5 本，偵測到 5 本新書、沒寫檔
- books_dev 試匯入（--limit 60、--dry-run --fuzzy-all）：新書 16、合併 44；「同心同行」↔ #79447、「堅定不移的信心」↔ #105368 是書名相近、要人看的候選
- 第一次全量要先在主機另外跑 `python3 crawler/ccsg_crawler.py`（12/19 實測 578 件：商品 API 364＋只在 sitemap 214），之後才交給每日排程
- 測試：tests/test_ccsg_parse.py、tests/test_ccsg_collect.py（不連網）、tests/test_daily_new.sh 第 8b 節

### 作者欄：& ／＆ 與半形逗號有條件切人（Asana 1221230407641116）

- 現象：「屈偉豪&屈黎懿堅」「傅子萱, 林少軒」「G. K. Beale, Mitchell Kim」整串被當成一個人；books_dev 含 & 或半形逗號的 persons 1,678 列（含合譯 12 列）
- 改法：tools/lib_person.php 新增 pn_split_amp_comma()，在括號外的 & ＆ , 切開，**每一段都像完整人名才切**；機構名、縮寫（T&T）、英文「姓, 名」、夫妻同姓（「David & Claudia Arp」「史蒂文&亞里斯.肯瑞克」）、中英對照、一段文字一律照舊不切
  - 「, Jr.」「, O.P.」黏回前一段；「and others」「et al.」「(Eds.)」「(trans.)」不當人名
  - 角色給每一個人：開頭角色標籤（「主編:甲&乙」）、結尾角色字（「甲&乙 主編」「甲、乙 譯」「甲&乙等著」，前面都沒有角色時）、整串的「(Editors)」「(trans.)」「(譯)」
  - 沒有間隔點的中文段要以常見姓氏開頭才切（PN_SURNAMES_*）：「桑蒂&傑夫」「天恩&橄欖」「華神&校友會」「榮鳳,保羅合編著」不切；不以姓氏開頭的音譯名（加爾文、約翰派博…）與韓日名改為不切，跟 main 一樣
  - 姓氏表只寫繁體，簡體寫法用 PHP intl Transliterator（Traditional-Simplified）轉出來貼成常數（pn_gen_simp_surnames()，測試會重算比對；CI 加裝 intl），補上原本手寫漏掉的许韩万庄纪华时齐；「闫」轉換表轉不到，另列一個字的異體小表
  - 機構簡稱：任一段整段就是常見機構簡稱（PN_ORG_SHORT：宣道、高點、華神、文藝…）→ 整串不切，不論其他段多長（「華神&李小華」不切、「高明&文杰」照切）；頓號串（「王大明、華神、李小華」）同樣不切；簡體版由繁體表轉出（「华神&李小华」不切）；機構詞補「宣道會」「浸信會」「福音會」「聖經會」「文藝社」
  - 開頭的國籍／朝代標籤「(美)」「[英]」「〔韓〕」「【宋】」先拿掉再做括號人數檢查與原文名配對、配完接回去；括號後面接「合著」這類字尾註記也照樣檢查人數（原本這兩種都會跳過檢查，「(美)王大年&李小華 (John Smith & Mary Jones)」被切成「(美)王大年｜李小華 (John Smith & Mary Jones)」）
  - 順手修：「合譯」原本只剝「譯」（「黃淑惠合譯」→「黃淑惠合」）
- books_dev 唯讀重跑：1,024 列切法改變（1,104 個書目關聯）；資料庫還沒動，要另跑 fix_person_names.php
- 跨站比對：import.php 的 fuzzy_key() 先用 pn_fuzzy_author() 去掉第一作者的括號內容（( ) （ ） [ ] ［ ］ 【 】）再比，「戈登．費依 (Gordon D.Fee)」對得上「戈登．費依」；整個名字都在括號裡、或去掉後剩不到兩個字／只剩角色字（「編者 (John Smith)」）時照原值；兩邊括號裡都有英文名而且不是同一人（「約翰 (John Piper)」vs「約翰 (John Stott)」）時不自動合併。同一人逐字比（pn_latin_same_person()）：先洗掉頭銜（Dr. Rev. Prof. Mr. Mrs. Ms. Fr. Sir…）、角色字（editor、ed.、eds.、edited by、trans.、translated by）、et al.、不帶逗號的 Jr./Sr./II/III/IV，洗完還黏著 and／with／& 就判不同人；「姓, 名」先轉成「名 姓」，姓（最後一字）要完全一樣、名一樣或一方是縮寫；同位置兩邊都是完整中間名而且不同就是不同人（John Henry Smith≠John Paul Smith），有縮寫就不看，只有「EugenePeterson」這種連寫才整串字母比 —— John Smith≠John Smithson、Chen Ming≠Chen Mingyang、(Jo)≠(John Owen)，「Peterson, Eugene」=「Eugene Peterson」、「Eugene H. Peterson」=「EugenePeterson」（pn_fuzzy_paren_conflict()）。books_dev（main 對本版、同一個 key 算法）：794 本第一作者改變、新增合併機會 265 組（233 組是括號原文名／國籍去掉後對上，如 wdbook「萊特（Christopher J. H. Wright）」↔ campus「萊特」）、拆開既有配對 1 組（傅堂恩.傅凱蒂）；去括號太短／角色字、英文名衝突兩條在 books_dev 都是 0 組，數字不變；只影響之後的匯入，既有書不會自動合併
- tools/check_fuzzy_impact.php：新 key 照新版 fuzzy_key 去括號、英文名衝突的組不算合併機會（rev 2026-12-07.2）
- 測試：tools/test_lib_person.php 第 28～32 節；舊測試 4 條改成新行為（& 現在會切）
- 括號裡的原文名依序配回每個人：「斯托得 & 康納利 （John Stott & Douglas Connelly）」→「斯托得 （John Stott）」「康納利 （Douglas Connelly）」；括號外 N 人、括號裡剛好 N 個英文全名才配（認 ( （ [ ［ 【）；「、」切法配不上維持現狀，& 與逗號配不上**整串不切**交人工（「古倫神父&吳信如合著 (Anselm Grün)」）；括號裡 N 個不同姓的英文名時，中文看起來像夫妻同姓也照切（測試第 29、30 節）

### 會員登入（M2-1；Asana 1218124736678630）
- 新增：用台灣聖經網帳號登入（SSO）、「我的帳號」頁（/me.php）、刪除帳號；每頁右上角「會員登入」
- 只存台灣聖經網會員編號、暱稱、頭像、登入時間；不存 Email、密碼
- 安全：簽章 DER／JOSE 都收但只收標準編碼；同一張 token 只收一次（sso_seen）；回呼網址不進 access log
- 安全：從台灣聖經網回來後先顯示「要用〈暱稱＋頭像〉登入嗎？」，本人按確認（POST 帶本站隨機碼）才登入，防登入 CSRF（/login_confirm.php；小布 12/15 審查）
- 確認頁自己送 CSP frame-ancestors 'none'＋X-Frame-Options: DENY（不只靠 nginx 全站標頭）；確認頁加「如果你剛才沒有按「會員登入」，請按「不是我」」；測試補登入換 session id、CSRF 輪替、登出沒帶／帶錯 CSRF 回 400（小布 12/16 複審建議）
- 上線要：先跑 database/migrations/2026-11-28_members.sql；正式機 nginx 設定要手動加回呼那段（見 PR 說明）

## [1.28.1] - 2026-12-14

### 搜尋：關鍵字裡的 % _ \ 當一般字元、只打連字號不再配到全部書（PR #36、#38；Asana 1221187200651286、1221216228609436）
- public/api/index.php：LIKE 比對前跳脫 % _ \（ESCAPE），q=% 從配到全部 53,036 本變成只配真的含 % 的書
- 關鍵字只有連字號（「-」「--」）時照字面比對，不再因為正規化後變空字串而回全部書；帶連字號的 ISBN 照樣找得到
- tests/test_search_api_dev.sh：開發庫唯讀實測 6 項

### 書名尾巴的「缺貨／絕版」剝掉，改寫成版本的庫存狀態（PR #39；Asana 1221191350167065）
- tools/lib_title.php strip_title_stock()：缺貨／售完 → OutOfStock，絕版／斷版 → Discontinued；只剝四種位置，不確定一律 hold
- tools/import.php：新版本寫 formats_prices 時一併寫 availability
- tools/title_stock_fix.php：既有資料產 fix.sql／revert.sql／報表；正式庫照 ccnda-db-run 試跑再 --commit
- tests/test_title_stock.php


### 購書管道：新加坡 Tecman 書房（只補 13 本中文書的購書連結；Asana 1220591860639661）
- 熊叔叔 12/11「乙 只替幾十本中文書補購書連結」：不做完整 Tecman 爬蟲。Tecman 全站 1,420 件、中文 66 件（書 13、其餘聖經與禮品），只有 5 件寫 ISBN；用 ISBN／聖經貨號／書名＋作者人工對好 13 本一對一的（tools/tecman_links.tsv）
- tools/tecman_links.php 讀清單產 SQL（新增 source=tecman 的 edition＋購書連結＋新幣價格＋ISBN13；冪等），正式庫照 ccnda-db-run 試跑再 --commit
- 書目頁、API、後台登錄來源名稱「Tecman 書房(新加坡)」、地區「新加坡」，排在天道北美之後
- 另有 7 本（書目網重複書、要挑簡繁版本、可能對錯）先不接，交小霏挑


## [1.28.0] - 2026-12-08

### 每日新品：浸信會出版社併入每日排程（Asana 1219037200315460）

9/25 收錄的第十八個來源（shop.bappress.org）一直不在每日排程裡，站上那批書從那天起沒有再更新過，而且 cron、log 都看不出來。

- crawler/new_arrivals.py 加 `--source bappress`（collect_bappress）：掃所有分類的第 1 頁收貨號 → 跟 master 比 → 只抓新貨號的商品頁。不用 bappress_crawler.collect_new()（它會把第 1 頁上一千多個貨號各抓一次商品頁，約 1 小時）
  - 分類清單存快取 crawler/data/bappress_cats.json，7 天重探一次（探一次要試 250 個編號，約 10 分鐘）；重探結果比舊的少兩成以上就沿用舊的
  - 這些都算失敗（結束碼 2），不當成「沒新書」：master 是空的、拿不到分類清單、一個貨號都沒讀到、過半分類抓不到、新貨號超過 150 個（`--max-pages` 可以臨時調高）
  - 新書的分類用數字 id（第 1 頁歸屬＋商品頁分類欄對回 id）；重複建檔（-D 貨號）與同 ISBN 版本標註沿用 bappress_crawler.mark_dup_and_variants，只標在新的那一筆上
- crawler/daily_new.sh：
  - `run_source bappress`、`apply_map 浸信會出版社`
  - **匯入前守門**（guard_delta／import_delta）：列在 `GUARD_SOURCES`（預設只有 bappress）的來源，delta 先過 tools/check_new_books.php `--split`，書名在站上找得到的切到 `_guard_hold.jsonl`（不匯入，另出 `_guard_hold.tsv` 對照表），其餘才匯入。有擱置時摘要記 `guard:dup:bappress` fail（會進警報信）；守門工具不在或執行失敗＝不匯入、delta 保留。逾時後匯入那條路也一樣先過守門。其他來源的行為不變
- 測試：tools/test_bappress_daily.py 32 項（不連網，已加進 CI）；tests/test_daily_new.sh 加第 10 段 17 項（守門：擱置、工具壞掉、工具不在、逾時、全部擱置）

#### 已知限制

- 「掃第 1 頁」抓得到最近出版的新書（離線檢定：master 裡 2026-07 以後出版的 9 本都在某個分類第 1 頁），但新上架的舊書若排在分類深處看不到；12/5 留了第 1 頁快照，上線一週後再比一次
- 新商品讓既有商品的標記該改時（例如新上了另一個顏色的版本），既有那筆的購書連結標註不會自動補，log 會印 `[需人工看]`
- 站方有兩個分類同名（「讀經/研經」）：新書若屬於其中一個、又沒排在那個分類的第 1 頁，就對不回 id，少掛那一個分類（12/5 開發機試跑 3 本裡有 1 本這樣；其餘分類與 10/21 全量結果相同）
- 商品頁一直解析不到書名的貨號，每天會重抓一次（沒有接 ParseSkip）
- 被守門擱置的書已經寫進 master，隔天不會再出現；`_guard_hold.tsv` 是唯一的紀錄，要人看過再決定要不要手動匯入

#### 部署（主機）

沒有資料庫變更。主機 crawler/data/bappress_books.jsonl 是 9/22 的檔（3,833 筆），比開發機 10/21 重抓的少 MB006、MB007 兩個貨號，所以上線後第一輪會把這兩本當新貨號送進守門。第一輪也會重探分類清單（多約 10 分鐘）。

### 匯入與找重複（PR #40）
- 沒有 ISBN 的書比書名時，「修訂版／增訂版／二版…」放的位置不同也比得上（例：「氧OXYGEN-靈修系列10(修訂版)」與「《氧Oxygen》靈修系列修訂版10」）。只改位置、不刪版次詞，初版和修訂版仍然分開。


## [1.27.3] - 2026-12-06

### 效能：常用字搜尋 2～5 秒 → 0.1～0.3 秒（Asana 1219452076659635）

- 現象：搜尋「神」「的」「a」這種命中上萬本的字要 2～5 秒，命中越多越慢；命中少的字本來就快
- 原因：10/12 建的窄索引 `idx_id_pub_created`，正式庫的最佳化器沒有選它（開發庫有選），每一本命中的書都回 501MB 的 books 讀整列，而正式庫 buffer pool 只有 128MB
- 改法：public/api/index.php 關鍵字搜尋取 book_id 那一句，**只有關鍵字、沒有其他篩選時**加 `FORCE INDEX (idx_id_pub_created)`
  - 正式庫唯讀實測（同一句、前 20 本相同）：神 2.0～2.2 s → 0.13～0.27 s；的 3.9～4.5 s → 0.25～0.30 s；a 2.6～3.4 s → 0.12～0.18 s；% 4.8～5.0 s → 0.12～0.21 s
  - 帶分類時不加：正式庫實測加了反而從 0.15 s 變成 1.2～2.9 s。作者／出版社／語言／年份／來源沒有量，一律不加
- 測試：tests/test_search_same_dev.sh（開發庫，18 個網址新舊版回應逐字相同＋看實際送出的 SQL：只有關鍵字才有 FORCE INDEX）
- 注意：`idx_id_pub_created` 被拿掉的話這一句會直接出錯，migration `2026-10-12_idx_id_pub_created.sql` 不可以還原

### 工具：天道北美寫回工具併進 main（Asana 1220374760596931）

- tools/ustiendao_writeback.php、tools/lib_ustd_writeback.php、tools/test_ustd_writeback.php、tests/test_ustd_writeback_dev.sh：11/26 正式庫用過的版本，內容沒有改，之前一直留在分支上
- docs/ustiendao-writeback-design.md 加第 8 節「每週對照怎麼判讀」：對照報告要先過寫回工具（對資料庫現值），產生 0 句 UPDATE、人審 0、對不到 0 才算這週沒變化
- 前台沒有變化


## [1.27.2] - 2026-12-05

### 每日新品

- 基道：列表首頁回「空殼頁」（有版面、沒有商品）時，先隔 20／60／120 秒再試三次才放棄；原本一次就放棄、整個來源當天略過（12/1 發生一次，隔天自己恢復）
- 新增 tools/test_logos_first_page.py（不連網），並加進 CI


## [1.27.1] - 2026-12-02

### 手機

- 頁首、頁尾連結、書籍頁麵包屑與分類標籤的可點高度加到 24px（WCAG 2.2 2.5.8）；首頁、書籍頁、關於、API、更新紀錄五頁同一段樣式
- 搜尋鈕加 white-space:nowrap，窄螢幕不再斷成兩行

### API

- CORS 只開唯讀：`Access-Control-Allow-Methods` 從 `GET, POST, PATCH, DELETE, OPTIONS` 改成 `GET, OPTIONS`；`Allow-Headers` 拿掉 `X-Api-Key`、`Authorization`。這支入口沒有要金鑰的寫入端點；點擊回報是本站同網域呼叫，不受影響
- 新增 tools/test_api_cors.sh（不需資料庫），並加進 CI

### 手機（續）
- 檢查方式：無頭瀏覽器 375／390 寬走六個畫面，量橫向捲動、超出畫面的元素、小於 24px 的可點元素


## [1.25.0] - 2026-11-25

### 搜尋

- 搜尋畫面加「出版年」（從～到）與「來源書房」篩選（API /books 原本就有 year_from、year_to、source，這版只改畫面）
- 網址同步 year_from、year_to、source，可分享、上一頁還原；年份檢查 1800～明年、填反對調；不認得的書房代碼清掉
- 年份、書房篩選頁 noindex,follow，canonical 算進新參數

## [1.24.1] - 2026-11-20

### 封面

- **沒有檔名的封面網址不收、不轉存**：以琳、衛理的書沒有封面時，來源網站的 og:image 給的是站台根網址或目錄（例如 `https://www.elimbookstore.com.tw/`）。import.php 收到這種網址當作沒有封面；covers_to_r2.php 跳過資料庫裡既有的這類網址，不再每天下載失敗（Asana 1217982001242514）
- **來源已經 404 的封面不再每天重試**：所有候選網址都回 404／410 的書（多是基道早年、絕版書，站方圖檔已移除），covers_to_r2.php 記進 storage/covers_dead.tsv，之後同一筆、同一個網址就跳過；來源網址換了會自動再試，要全部重試加 --retry-dead。403、逾時、5xx 等其他失敗照舊重試（熊叔叔 2026-11-11 TG「甲 標成永久失敗、不再重試」）
- tests/test_covers_dead.sh：16 項（本機假來源站與假 R2，不連資料庫、不連外）

## [1.24.0] - 2026-11-17

### 新增
- 簡繁互連：同一本書的簡體版和正體版（ISBN 不同、站上是兩本）互相連起來。書目頁多一列「另有版本　正體版／簡體版：<書名連結>」，API GET /api/books/{id} 多 related_editions
  （熊叔叔 2026-09-14「簡體繁體在詳細內容頁可以註明有繁體和簡體版」；11/7 TG 選「甲 對照表＋後台確認」）
- 只顯示後台確認過「是同一本的簡繁版」的；自動比對（書名＋出版社，約八成準）出來的 464 組先進後台待判
- 後台 /admin/editions.php：左簡右正並排，是／不是／看不出來三個按鈕、可改判；「手動加一組」補自動規則配不到的（例如正體版書名多了副標）
- 資料表 edition_pairs（migration 2026-11-07_edition_pairs.sql，要熊叔叔先跑）＋載入工具 tools/load_edition_pairs.php（預設試跑、--apply 才寫，可重跑、不蓋判過的）
- 測試：tools/dev/admin_editions_e2e.sh（14 項）、tools/dev/related_editions_e2e.sh（10 項）

## [1.23.1] - 2026-11-16

### 修正
- 每日新品警報改成「讀不到才報」：原本某家書房連續 14 天 0 本新書就寄警報，小出版社本來就不常出書，一直誤報（熊叔叔 11/15 轉寄宇宙光、福音書房、突破、麥種四家的警報，查過四家爬蟲都正常、是真的沒新書）。
  現在爬蟲會回報當天清單讀到幾件，摘要「無新書」那列記「清單 N 件」；清單讀得到就不叫，清單讀到 0 件（網站改版、擋爬蟲）當天就叫，比原本等 14 天快。沒有件數的舊資料照舊用 14 天規則（熊叔叔 11/15 TG「甲 照建議改（讀不到才報）」）
- tests/test_send_alert_scanned.sh：警報新規則 7 項測試

## [1.23.0] - 2026-11-13

### 新增
- 開放 API 說明頁 /api.html：不用申請、不用金鑰的 JSON 介面怎麼查（關鍵字、分類、作者、出版社、出版年、來源書房、單本、最新／熱門），每段附 curl 例子；說明已開放跨網域（CORS）、請合理使用、引用與版權（熊叔叔 11/13 定：書目資料可自由引用請註明出處；內容簡介與書封版權屬各出版社，轉載請自行取得同意）
- 首頁、關於本站、書目頁、更新紀錄的「開放 API」連結改指向說明頁；llms.txt、sitemap 加上說明頁

### 安全
- 網站回應加上安全標頭：Content-Security-Policy、X-Frame-Options、Referrer-Policy（nginx 設定；HSTS、nosniff 原本由 Cloudflare 加）

### 修正
- /api.html 原本會被 nginx 的 /api 規則導去 API 程式而回 404，加精確比對讓它照網頁回


## [1.22.2] - 2026-11-13

### 修正
- 關於本站：「各書房書目每日自動更新」改成「定期自動更新」。排程每天跑，但不是每家書房每天都有抓到（有的書房隔幾天才有新品、偶爾站方故障會漏一天），原本的說法太滿

## [1.22.1] - 2026-11-12

### 修正
- 每日新品：基道（logos）單獨放寬到 90 分鐘（LOGOS_TIMEOUT，預設 5400 秒），其他來源照舊 1 小時。基道一天要翻約 206 頁、平常 34～40 分鐘，站方時好時壞時（11/12 逾時重試 12 次）會超過 1 小時被停掉、整輪記成沒有全部成功（熊叔叔 11/12 TG「甲 放寬到 90 分鐘」）
- 逾時訊息與「被強制停」的判斷改用該來源自己的上限
- tests/test_daily_new.sh 補第 9 組（基道 6 秒、其他 3 秒，各自停）

## [1.22.0] - 2026-11-11 —— 收錄天道北美網路書房（北美購書管道）

### 新增（購書管道＋新來源）

- **天道北美網路書房（www.ustiendao.com）**（熊叔叔 2026-11-10 TG 選「做，當北美購書管道」，同日再選「乙 新書也收（先沒有分類）」；Asana 1220373285067379，可行性 1220372458497220）：已收的書如果天道北美也有賣（ISBN 對得到），書目頁多一個「天道北美網路書房」購書連結，價格是美金；書目網沒有的中文書照一般流程收成新書（抽樣約 5%）
  - crawler/ustiendao_crawler.py：只走 sitemap 和書頁的 JSON-LD Product（gtin13、og:title、brand、mpn、price USD、availability）；首頁的 Cloudflare 驗證頁**不繞過**，書頁或 sitemap 也變成驗證頁就停下來回報。驗證頁是 **HTTP 403**：common.polite_fetch 會把它當一般錯誤重試 5 次（約 52 秒），所以本來源先自己 GET 一次，403／503＋驗證頁內文就只打這一次、不重試；這輪每頁都抓不到也算失敗（不記成「成功、0 本」）（小布 11/10 審查 7d10049 抓到）。只收合法 ISBN-13（978／979）、書名有中文字的；禮品、英文書記進 ustiendao_skipped.jsonl，不再重抓。站方 JSON 字串夾真的換行 → json.loads(strict=False)
  - 書名「中文 English」「中文 | English」切開：中文當書名、英文進原文書名（title_en），原值留 title_raw；跨站模糊比對才比得中。尾巴只是聖經版本代號（NIV、ESV…）不切
  - 站方書頁沒有分類 → 不做 apply_map，新書由 daily_new.sh 後段的 classify 關鍵字回填
  - 每日新品：new_arrivals.py --source ustiendao（sitemap 差集，一輪最多 300 頁，約 20 分鐘）
  - 登記：SOURCE_CURRENCY（USD）、購書平台名稱與排序（排在海外站最後）、API 地區（美國）、後台來源名、封面來源清單、關於本站
  - 第一次全量約 13k 頁、間隔 3～4 秒，約 12 小時：要在主機另外跑 `python3 crawler/ustiendao_crawler.py`，跑完先 `php tools/import.php --file=crawler/data/ustiendao_books.jsonl --source=ustiendao --dry-run --fuzzy-all` 看新書清單和模糊比對（抽查新書真的是新的），再拿掉 --dry-run 匯入、跑 classify_categories.php
  - ★ 新書會有一部分其實是站上已有、但沒有 ISBN 的書：站方作者常寫英文原名（MYRON AUGSBURG ↔ 奧米倫）、出版社寫簡稱（橄欖 ↔ 橄欖文化事業基金會），模糊比對和書名＋出版社比對都對不上。11/10 開發庫抽樣「新書 5 本」裡有 2 本是這種（81077 抽絲剝繭話信仰、73404／92273 異邦中的屬靈人）。第一次全量匯入前要先看 dry-run 的新書清單；匯入後跑 tools/find_title_publisher_duplicates.php，照既有重複書流程（人看過 → merge_duplicate_books.php）合併
  - 還沒做（另開票 1220374760596931）：改價、下架、有沒有貨每週對一次
  - 測試：tests/test_ustiendao_parse.py 47 項（不連網；含假 session：驗證頁 403 只請求 1 次、sitemap 被擋、整輪 404 都回失敗；拿 7d10049 的爬蟲跑同一支：驗證頁被打 10 次、回 []、sitemap 被擋直接丟例外）；tests/test_daily_new.sh 加第 8 段；cora-lab 實抓 60 頁 → 書 54、禮品 6，對開發庫匯入：ISBN 合併 49


### 正式機執行順序（v1.22.0）

1. `cd /home/ubuntu/books && ./deploy/deploy.sh`
2. **先暫停每日排程的 ustiendao**（全量抓取跟每日排程不能同時寫主檔）：`echo "ustiendao 第一次全量進行中" >> crawler/data/paused_sources.txt`
3. 第一次全量（約 13k 頁、12 小時）：`cd crawler && nohup python3 ustiendao_crawler.py > logs/ustiendao-full-$(date +%Y%m%d).log 2>&1 &`；跑完看最後一行「結果:ok …」，有「[停]」就是被擋了，回報、不繞過
4. 抽 20 本新書對照 mpn（作者欄）跟簡介裡寫的作者（小布 11/10 附註：mpn 不一定是作者）
5. `php tools/import.php --file=crawler/data/ustiendao_books.jsonl --source=ustiendao --dry-run --fuzzy-all`：看合併、新書清單；用書名在站上抽查新書是不是真的新的 → 數字報熊叔叔
6. 拿掉 --dry-run 匯入 → `php tools/classify_categories.php` → `php tools/find_title_publisher_duplicates.php` 走重複書流程
7. 拿掉 paused_sources.txt 裡 ustiendao 那一行（之後每日排程接手，一輪最多 300 頁）
8. 更新說明用實際數字寫、熊叔叔看過 → Discord；GitHub Issue #5、里程碑 v1.22.0 關閉

## [1.21.3] - 2026-11-10 —— 抓取失效【警報】信、列表頁 canonical

### 新功能（排程）

- **【警報】信 tools/send_alert.php**（Asana 1217767377517110）：有狀況才寄，主旨帶【警報】。會叫的：某來源抓取或匯入失敗、其他步驟失敗、關鍵步驟被略過、摘要檔不見或只有表頭、某來源連續 14 天都是 0 本新書、超過 26 小時沒有全部成功。同一個狀況（指紋＝種類＋來源＋錯誤種類）20 小時內只寄一次，紀錄在 crawler/logs/alert_state.json（上鎖、先寫暫存檔再改名；寄出成功才記）；收件人讀 alert.to，沒設就用 daily_report.to。daily_new.sh 在摘要信後面呼叫；「超過 26 小時」要另外排一個 crontab（--only=no-success，每 6 小時），寫在 deploy/cron-new-arrivals.md
- **暫停名單（1.21.2）的來源不會叫**：暫停記的是 skip，不算失敗、也不算進「連續 0 本」（中間暫停一天，連續天數就斷掉）
- **tools/lib_mail.php**：SES SMTP 寄信從 send_daily_report.php 抽出來，摘要信和警報信共用
- 還沒做：「商品節點 0 個」「關鍵欄位缺漏超過門檻」要各爬蟲自己回報（summary TSV 沒有這些資料）；網站改版抓到 0 個商品時，先由「連續 14 天 0 本」接住；某來源只壞一部分頁面（例如微讀第 2 頁以後失敗）不會叫
- 測試：cora-lab 假 SMTP＋自簽憑證 30 項全過（測試腳本會蓋 config/app.local.php，不放進 repo，存在 cora-lab ~/keep/books-alert/）；暫停 16 天不叫、對照組（同樣 16 天但抓了 0 本）會叫；tests/test_daily_new.sh 27 項全過

### 修正（搜尋引擎）

- **首頁列表／篩選／換頁的 canonical 不再一律寫成首頁**（Search Console 2026-11-09「Google 選擇的標準網頁與使用者不同」；Asana 1220369842396285）：`public/index.html` 拿掉寫死的 `<link rel="canonical" href="/">`，改由 `<head>` 裡的 `seoSync()` 依網址算：分類／作者／出版社篩選與第 2 頁以後指向自己（參數順序跟前端網址一樣：q、category、person、publisher、page；utm 等不認得的參數不算）；首頁、`?page=1`、不認得的參數 → `/`；站內搜尋結果（有 `q`）加 `<meta name="robots" content="noindex,follow">`。前端換頁（writeUrl）、上一頁（popstate）都會跟著更新。HTML 不寫死、只由 JS 設（開頁、換頁、上一頁都會重算同一個 link），是 Google 對 JS 設 canonical 的建議做法（避免兩個 canonical 打架）
- 測試：cora-lab 本機 php -S＋Playwright 12 項全過（9 種網址＋換頁、改搜尋、上一頁）；拿 main 原版跑同一支 9 項 FAIL（證明測得到原本的問題）

### 正式機執行順序（熊哥 11/7 TG 選甲：11/9 09:00 上、Discord 照草稿發；11/10 TG 選乙：canonical 修正併入，當天下午上）

1. `cd /home/ubuntu/books && ./deploy/deploy.sh`（1.21.3）
2. ubuntu crontab 加一行（小芯可以用 ubuntu 自己加）：`15 */6 * * * cd /home/ubuntu/books && php tools/send_alert.php --only=no-success >/dev/null 2>&1`
3. 收件人不用改：alert.to 沒設，沿用 daily_report.to（black@ccnda.net，11/7 實查）
4. 驗收：`php tools/send_alert.php --dry-run`（今天的摘要）、`--only=no-success --dry-run`；隔天 06:30 那輪跑完看 log 有「警報檢查完成」
5. Discord：`php tools/notify_discord.php --dry-run` 看內容 → 去掉 --dry-run 送出

### 驗收紀錄

- 小布 11/7 審查：c85e0c2「通過，附註」→ 附註①②改 0ad6207 → 再審「通過」
- 跟 1.21.1（每個來源逾時）、1.21.2（暫停名單）合在一起沒有衝突：暫停記 skip，不算失敗也不算連續 0 本

## [1.21.2] - 2026-11-03 —— 每日新品排程可以暫停單一來源

### 新功能（排程）

- **暫停名單** `crawler/data/paused_sources.txt`（一行一個「來源 原因」，# 開頭是註解）：列在裡面的來源這輪不抓、記 skip「暫停:原因」（不算失敗步驟，摘要信列在「略過」），其他照跑。檔案在 data/（不進 git、部署不會動），暫停／恢復只要在主機上改這個檔，不用重新部署（熊叔叔 11/3：cclm 網站維修中先暫停、恢復再開，Asana 1217767336780488）
- tests/test_daily_new.sh 加第 7 段（暫停、註解行不算、後面照跑、fail_steps=0）

## [1.21.1] - 2026-11-03 —— 每日新品排程不會再被一個來源卡住

### 修正（排程）

- **每日新品排程不會再被一個來源卡住一整天**（Asana 1217767336780488）：11/2 那一輪卡在 cclm 16 小時以上——站方一直回 503，每頁重試 5 次要 15 分鐘，沒有整體上限；只跑完 8／36 步，摘要信和 sitemap 都沒跑到（10/17 也發生過一次：cclm 跑了 94,037 秒）
  - crawler/daily_new.sh：每個來源最多 `SOURCE_TIMEOUT` 秒（預設 3600；近 30 天正常最久的 logos 2,428 秒），超過就停掉、記 fail、接著跑下一個來源；137 但沒跑到時間的記「被強制停（可能記憶體不足）」
  - **停掉也不漏書**：crawler/common.py `JsonlWriter` 加 `tee`，每筆首次寫入 master 的紀錄同時寫一行到 delta 並 flush（new_arrivals.py 一開始就決定 delta 路徑）；逾時時照樣把已寫出的 delta 匯入。原本 delta 要整輪結束才寫，中途停掉的書會只在 master、永遠不會匯入（小布 11/3 審查抓到）
  - 同時只跑一輪：`flock -n -o` 重新執行自己，上一輪還沒結束就略過這輪（寫 log、exit 0）；鎖只在外層 flock 行程手上，子行程留下孤兒也不會一直占住；鎖放在清空 summary 之前
  - 每個來源開跑前先刪掉同名 delta（同一分鐘重跑不會讀到上一輪的檔）
  - 驗證：cora-lab 假 ROOT（不連網、不碰資料庫）20 項＋tee 單元 6 項全過；第一版 a0c3751 跑同一組有 6 項失敗（漏書、137、孤兒占鎖）
  - 審查：小布 11/3 第二次審 dcef22b 通過（bruno-lab 實跑 20／6 全過、對照組 14／6）

## [1.21.0] - 2026-11-01 —— 真哪噠書系欄修正、每日新品摘要信

### 修正（資料）

- **真哪噠書系欄不再帶「名稱」標籤**（Asana 1218961225060659）：站方規格表的標籤是「系列名稱」，爬蟲只認得「系列」，把「名稱」當成書系開頭（「名稱 Meet 40」）。crawler/mezu_crawler.py 加「系列名稱」；退回比對時短標籤後面接著長標籤剩下的字就不算、標籤到冒號之間不再跨行（標籤沒有值時不會把下一行當成值）。同一個原因讓「語文別」沒有值時語言存成「別」、「裝訂方式：平裝」存成「方式：平裝」，一起修好
- **database/migrations/2026-10-31_mezu_series_label.sql**：既有 90 本書系剝掉標籤（5 本整格只有「名稱」改 NULL）、2 本語言「別」改 NULL、4 本裝訂剝掉「方式：」；跑完接 build_search_text.php --missing
- tests/test_mezu_series.py：書系、語言、裝訂共 11 個寫法的回歸測試（不連網）
- 驗證：40 頁真商品頁新舊版解析對照，只有書系、語言兩種預期中的差別（樣本裡沒有「裝訂方式」）

### 新功能(排程)

- **每日新品摘要信 tools/send_daily_report.php**(Asana 1217767336780488):讀 daily_new.sh 寫的 summary-YYYYMMDD.tsv、last_run.json、last_ok.json,加上全站累計(書目數、上架數、上架但沒有分類),寄一封 HTML＋純文字的摘要信。各來源一行(沒新書也列「無新書」)、其他步驟、耗時、log 檔名;失敗或略過的步驟、摘要檔不見、摘要只有表頭,都列在信最上面的「注意」
- 經 SES SMTP 寄出(STARTTLS、AUTH LOGIN,不用套件);寄件人用 config aws.ses_from／ses_from_name(中文顯示名有 MIME 編碼),收件人讀新的 daily_report.to,沒設就不寄。寄不出去等 30 秒重試一次,結果寫 crawler/logs/mail-YYYYMMDD.log(只記伺服器回應,不記帳密)
- `--dry-run` 只印內容、`--to=` 測試模式(只寄這個位址、主旨加〔測試〕)、`--date=` 指定哪一天
- daily_new.sh 最後一步呼叫它;信寄不出去只記 log,不算排程失敗
- 前一份摘要有、今天沒有的來源也列進「注意」;摘要檔不見或只有表頭時,主旨改成「摘要不完整,請查 log」,不會看起來像「今天沒新書」
- 件數仍是「偵測」數,還沒分新增／合併／封面轉存(summary TSV 只記這個,v1.19.2 起同)
- 還沒做(下一張票):抓取失效偵測與【警報】信、相同錯誤節流、「超過 26 小時沒成功」的心跳警報
- **摘要信版面（熊哥 2026-11-01 看預覽後改）**：信件用 table＋inline style；標頭顯示「全部完成／N 個步驟失敗／摘要不完整」；數字卡（今日偵測新書、書目總數、線上上架、上架但沒分類）；各來源有新書的在前、失敗／略過其次、沒新書的灰色在後（每個來源都列）；其他步驟全部完成收成一行；「注意」用來源中文名；上次全部成功改台北時間。純文字版不變
- btproduct 不在 BUY_PLATFORM_LABELS，摘要信改顯示「突破機構」（同 /api/sources 的 SOURCE_NAME_OVERRIDES）

### 正式機執行順序（熊哥）

1. `./deploy/deploy.sh`（1.21.0）
2. Navicat 跑 database/migrations/2026-10-31_mezu_series_label.sql：先看 A0 是 90／2／4 才 COMMIT，不對就 ROLLBACK
3. `php tools/build_search_text.php --missing`（改到的書重建搜尋文字）
4. config/app.local.php 加 `'daily_report' => ['to' => ['black@ccnda.net']]`（沒加就不寄）
5. `php tools/notify_discord.php --dry-run` 看內容 → 去掉 --dry-run 送出

### 驗收

- mezu：開發庫整支跑過再 ROLLBACK，A0 90／2／4 → E1 0／0／0；40 頁真商品頁新舊版解析對照；tests/test_mezu_series.py 11 個寫法
- 摘要信：cora-lab 假 SMTP（成功、535 重試、兩次失敗、伺服器關著）；正式站 10/31 摘要 --dry-run，正常與故意兩步失敗兩種版面截圖；熊哥 11/1 看預覽 OK
- 小布測試站複測 11/1 通過（release/v1.21.0 85e2f01）：mezu 五項（含搜尋「清晨嗎哪」49 本逐本檢查）、摘要信讀程式（收件人驗證、摘要不完整、寄信失敗不算排程失敗、HTML 跳脫、log 不寫帳密）

## [1.20.0] - 2026-10-22 —— 後台「重複書複核」頁

### 新功能（後台）

- **重複書複核頁 /admin/dup.php**：書房新商品裡、書名跟站上某本書很像的，在後台一筆一筆判「同一本（不匯入）／不同書（之後補匯入）／看不出來」。左邊書房商品（封面、作者、出版、ISBN、貨號、商品頁），右邊站上候選（編號、比對方式、作者、出版、書目頁）；三個分頁（待判／看不出來／已判）、每頁 20 組、已判可改判。按下去**只記錄**，不匯入、不合併（熊哥 2026-10-21 裁示 dup-import-A）。先只開給熊哥（沿用 /admin/ 的 Cloudflare Access，dup-who-A），先放 bappress 173 本（dup-scope-A）；表設計成可再加別的清單。後台頁首加「重複書複核」入口
- **database/migrations/2026-10-21_dup_review.sql**：dup_review 表（可重跑）
- **tools/load_dup_review.php**：把 check_new_books.php 的對照表匯進 dup_review（預設 dry-run、可重跑、不蓋已判；站上那本已不在就不列）

### 測試站用

- **後台登入可認指定的 Cloudflare 服務權杖**（app/lib/cf_access.php）：簽章、iss、aud、到期都驗過後，沒有 email、common_name 在 config `admin.service_tokens` 裡才放行，身分記成 service:名稱。**只有設定這一項才生效，正式站設定沒有，行為不變**。讓小布能在測試站複測後台頁
- tools/dev/mkjwt.php：開發站後台自動測試用的測試登入憑證

### 正式機執行順序（熊哥）

1. Navicat 跑 database/migrations/2026-10-21_dup_review.sql（最後一行 16）
2. `./deploy/deploy.sh`（1.20.0）
3. `php tools/load_dup_review.php --tsv=crawler/data/bappress_dup.tsv --jsonl=crawler/data/bappress_books.jsonl --source=bappress`（dry-run，先看「新增 N」筆數）→ 熊哥點頭後加 `--apply`
4. 開 /admin/dup.php 看到「待判（N）」
5. `php tools/notify_discord.php --dry-run` 看內容 → 去掉 --dry-run 送出

### 驗收

- 開發庫：188 列匯入（173 本）、重跑 0 新增；判定／改判、壞 CSRF／別站 Origin／壞參數 400、不存在 404、非協會信箱 403；Lighthouse 無障礙 100
- 小布真瀏覽器 12／12（10/22 01:3x，經 Cloudflare、service token）

### 合併風險

- 爆炸半徑：新增一張表、一個後台頁、一支匯入工具；cf_access 多一條只在有設定時才走的分支。前台、搜尋、既有後台審核沒改
- 能不能退回：程式回 v1.19.5 tag；dup_review 表留著不影響任何頁面

## [1.19.5] - 2026-10-21 —— 作者欄全形逗號切開、人工清單收尾

### 資料修正

- **作者欄的全形逗號「，」當成人名分隔**：tools/lib_person.php 的 PN_DELIMS 加入全形逗號。起因：85920「李志秋，張心瑋」被當成一個人。半形逗號照舊不切（「Smith, John」是同一人）、括號內不切（「吳國傑 （Ng， Nathan K. K.）」）；全形逗號切出來只剩 Ph.D.／S.J.／O.S.B.／Jr. 等學位會銜時黏回前一人。測試 tools/test_lib_person.php 第 27 節（Asana 1219676923286530，熊哥 2026-10-21 裁示 fwc-merge-A）
- **新增 tools/clean_fullwidth_comma_persons.php**：把已經黏在一起的全形逗號 person 換成切開後的幾個人——只動名字含全形逗號的那一筆關聯（每段找同名 person、沒有才新建，掛到同一本書，再刪舊那筆；舊 person 沒關聯了才刪）；hold／切不開的不碰；預設 dry-run、一個交易。不用 fix_person_names --book：它會把整本書所有署名欄重切，順手補進跟逗號無關的髒名字（小布複測第 7 項抓到 86026 又長出殘段）。只做全形逗號這批，全庫其他未重切的另案（熊哥 2026-10-21 裁示 fwc-resplit-A）
- **人工清單收尾 database/migrations/2026-10-21_person_manual_tail.sql**：v1.19.4 留給人工的 6 本書——刪 9 個重複髒名字；57500 譯者改掛既有「朱怡康」、90117 譯者併入「美國見證出版社 編輯委員會 (Testimony Publications)」、46464 繪者「派屈克柯里根」改名「派屈克．柯里根（Patrick Corrigan）」並由作者改為繪者（熊哥 2026-10-21 裁示 pc-merge-A、tp-merge-A）
- **新增試切清單 docs/review/2026-10-21_fullwidth_comma.tsv**：開發庫 202 個含全形逗號的 person 試切結果（173 切開、29 不變、40 需人工）。需人工的 40 個（多半是誤進人名欄的介紹文字、括號不成對）本版不動，併入全庫重切的另案（Asana 1219716935005910）

### 正式機執行順序（熊哥）

1. Navicat 備份
2. database/migrations/2026-10-21_person_manual_tail.sql（核對 A0／A1／E1～E3 後 COMMIT）
3. `php tools/clean_fullwidth_comma_persons.php`（dry-run，看「要換的關聯」約 181 筆、「不碰」47 個）→ `--apply`
4. 對第 3 步印出的書號，**加上 migration 動到的 6 本（43525 45119 46464 57500 86026 90117）**，跑 `php tools/build_search_text.php --book=N`（小布複測發現 86026 搜尋欄還是舊人名串）

### 合併風險

- 爆炸半徑：只動作者／譯者／繪者資料（persons、book_persons）與之後的匯入切法；書頁、搜尋、首頁程式沒改。第一作者原本是「甲，乙」的書，之後重匯時「書名＋第一作者」比對鍵會變。開發庫演練：換 181 筆關聯（新建 person 154、新增關聯 334、刪舊 person 155）、沒有書變成沒作者、重跑 0 筆
- 能不能退回：程式回 v1.19.4 tag 即可；資料改了不會自己回來 → 靠第 1 步的備份還原

## [1.19.4] - 2026-10-20 —— 重複書工具、作者欄書目尾巴、基道解析失敗不重抓

### 資料修正

- **作者欄不再夾 ISBN／書號／出版字樣**：衛理書房商品頁「作者」欄後面接著「ISBN」「書號」「出版」等欄位，爬蟲把整段當作者（例「唐澄暐 ISBN ： 9789865524272」）。crawler/methodist_crawler.py 詳細資料欄位切開時加上這幾個標籤；tools/lib_person.php 新增書目尾巴判斷——整段只有 ISBN 的當 filler（不是人），「人名＋ISBN／書號＋13 碼」或「人名＋出版：…」切掉尾巴（tail_note）；多人擠一列仍走重切（Asana 1219613623198535）
- **新增 tools/clean_credit_biblio_tail.php**：book_persons.credit_text（書頁人名後面括號裡的原始署名）也去掉書目尾巴，規則同 pn_cut_biblio_tail()；人工清單上的 person 與整段只有 ISBN 的不動；預設 dry-run。起因：人名清乾淨後書頁仍顯示「唐澄暐(唐澄暐 ISBN ： 9789865524272)」
- **新增審核清單 docs/review/2026-10-19_person_biblio_tail.tsv**：正式庫 107 個 person（114 本書）的處理方式；熊哥 2026-10-20 裁示：8 列只有 ISBN 的刪、書目尾巴整類放行（67 併入／12 改名）、「哥本哈根出版社」從作者刪、8 列重切後刪掉多餘的髒名字（database/migrations/2026-10-20_person_biblio_tail.sql → fix_person_names --book 15 本 → 2026-10-20_person_biblio_tail_step2.sql → tools/clean_credit_biblio_tail.php 清關聯的 credit_text → build_search_text 影響的書）、16 列留人工
- **新增複核清單 database/merge_lists/2026-10-14_title_publisher.tsv**：書名＋出版社相同的重複書，熊哥 10/14 複核 1,856 列、判定「併入」1,841 組，給 merge_duplicate_books.php --pairs 用（Asana 1219483419251976）

### SEO

- **被合併掉的書號 301 轉到保留的那本**：新增 book_redirects 表（database/migrations/2026-10-20_book_redirects.sql）。merge_duplicate_books.php 合併時把「舊書號 → 保留書號」寫進去，之前指向舊書號的轉址一併改指新目標（不留轉址鏈）；表不在就拒絕合併（exit 1）。book.php 找不到書時先查這張表，有就 301 到 /book/{保留書號}，沒有照舊 404。起因：測試庫彩排 1,841 組合併後，被併掉的書頁直接 404，正式站上線會讓 Google 已收錄的網址大量 404（Asana 1219483419251976）

### 工具

- **新增 tools/find_title_publisher_duplicates.php（唯讀）**：找出書名＋出版社相同（出版社用正規群組，校園／校園書房／校園書房出版社算同一家）、沒被合併的重複書，產出與 merge_duplicate_books.php --pairs 相容的複核清單。作者寫法不同但互相包含（含去掉括號英文名後）預填「併入」；兩邊都沒作者、同一家書房上兩筆留給人判斷；作者不同預填「不併」。起因：搜「張悅慈」出現三筆《邪惡與上帝新世界》（Asana 1219483419251976）
- **import.php 第三層比對「書名＋出版社」**：ISBN 與「書名＋第一作者」都沒對到時，找同書名、同一家出版社（正規群組）、作者相容、不同書房的上架書；剛好一本才合併，兩本以上不猜。判斷規則放 tools/lib_dupmatch.php，與上面的找重複工具共用。dry-run 合併明細多一欄「書名＋出版社」
- **基道（logos）解析失敗的商品碼 7 天內不重抓**：crawler/new_arrivals.py 新增 ParseSkip，解析不到書名的碼記進 data/logos_parse_skip.tsv（第一次／最後一次失敗日、次數），7 天內跳過、之後再試一次，成功就移出；網路錯誤不算解析失敗。原本每天重抓同一批、再無聲丟掉（Asana 1216651317073747）

### 文件

- **docs/database-current.md 補 10/07 之後的 6 個 migration、nonbook_guard_log 與 rockhouse_category_map 兩張表、books 索引現況**（Asana 1217927332453913）

## [1.19.3] - 2026-10-18 —— 修正校園書併錯書、Search Console 404、搜尋同步

### 資料修正

- **校園書房匯入改用商品自己的 ISBN**：import.php 新增 pick_isbn()——isbn（整頁第一個「ISBN：」，會抓到相關商品的號）與 isbn_meta（商品自己的 meta）換成 13 碼仍不同時，以 isbn_meta 為準並印「[ISBN 不一致]」；其他情況不變（Asana 1216590012421010）
- **新增 tools/split_misjoined.php**：拆開已被錯號併進別本書的 6 筆校園 edition（刪混入 edition 與其 identifiers／links／media、移除只屬於混入商品的作者、清 buy_links 平面欄位、換回 extra.campus 與 original_title）。預設 dry-run，--apply 才寫；每本一個交易、先核對才動，重跑不會多刪。books_dev 以正式庫複本完整彩排通過（6/6）
- **build_search_text.php --book 也同步 book_search**：原本單書模式只改 books，API 實際查的 book_search 不更新；新書若先跑 --book 再跑 --missing 會整本搜不到

### SEO

- **JS 裡不再出現像網址的書目路徑字串**：Google 把首頁卡片樣板的 href 與書頁「複製本頁連結」的前綴當連結去爬，Search Console 出現 /book/ 404。首頁卡片改由 fillBookLinks() 補連結、書頁複製連結改讀 canonical（Asana 1219536208818620）
- **robots.txt 拿掉 Content-Signal 指令**：Lighthouse 不認得這個指令，判 robots.txt 無效，正式站 4 頁 SEO 都被扣到 92（結票要 95）。熊哥 2026-10-15 選拿掉；開放搜尋與 AI 的政策改寫在註解。其餘規則不變（Asana 1219388780554980）

### 工具

- **新增 tools/a11y/check_axe.js**：發版前跑的無障礙自動檢查（axe-core 4.10.2，WCAG 2.0／2.1 A＋AA，前台 4 頁 × 桌機／手機），有違規 exit 1；只在開發者電腦跑，不部署（Asana 1219388780461074）

### 排程

- crawler/daily_new.sh 註解「十七站」改「十六站」（括號裡本來就只列 16 家）



## [1.19.2] - 2026-10-14 —— 排程摘要、對帳數字、維運總覽

### 排程

- **每日新品排程留下結構化摘要**：daily_new.sh 每一步（各站抓取、分類對映、分類回填、搜尋欄補值、兩個守門、sitemap）寫一行到 crawler/logs/summary-YYYYMMDD.tsv（狀態 ok／none／fail／skip、件數、秒數），跑完寫 crawler/logs/last_run.json（上次跑完：時間、log 檔名、偵測件數、失敗步驟數），全部步驟都沒失敗才另寫 last_ok.json（「超過 26 小時沒有成功」看這個；摘要讀不到記 -1、分類回填／搜尋欄補值／兩個守門被略過也算失敗，都不會更新它），log 結尾多一行摘要。件數是各站偵測到的新品數，匯入後新增／合併、封面轉存數還沒分開記；寄信本身等 SES 設定（Asana 1217767344711740）

### 工具

- **apply_logos_categories.php 的「未對照」拆成兩個數字**：「未收錄商品碼」（資料庫完全沒有）與「已收錄但下架」（有收、只是下架，不套分類），分兩行印。原本下架書也算成未對照，跟 reconcile_logos_codes.php 的數字對不起來（458 vs 79）。只改印出的統計，套分類的邏輯不變（Asana 1218194268650259）

### 文件

- **新增維運總覽 deploy/operations.md**：一頁看完正式站、設定與憑證放在哪（不含任何密碼）、每天的排程（UTC 與台北時間對照）、發布流程、常見症狀先看哪裡，以及還沒有的資料庫備份、摘要信、憑證輪換（Asana 1216467419399059）
- README 的部署方式改成 deploy.sh（原本還寫手動 FTP）


## [1.19.1] - 2026-10-13 —— 關鍵字搜尋再加速

### 效能

- **關鍵字搜尋再加速**（GitHub #2）：book_search 的 `LIKE %…%` 一定要掃全表，原本「算總數」和「取本頁 id」各掃一次；
  關鍵字路徑改用 `COUNT(*) OVER ()` 一次掃描同時拿總數與本頁，沒結果或頁數超過最後一頁才補跑 COUNT；
  沒有關鍵字的瀏覽／篩選走索引、維持原本寫法。books_dev 16 組查詢新舊輸出逐筆相同，關鍵字 API 約 300–450 ms → 130–160 ms。


## [1.19.0] - 2026-10-13 —— 收錄海天書樓（香港）

### 新增

- **收錄新來源：海天書樓（rockhouse，香港，HKD；上線後共 18 個來源）**（Asana 1217984724611028）。
  - `crawler/rockhouse_crawler.py`：全站清單以空白關鍵字搜尋分頁為準（338 件；讀到 0 件或與上一頁相同即停，防超界退化）。
    商品網址用 `ParentId`＋`productId` 自組 —— 連結裡的 `&currentPage` 會被 HTML 解析器當成 `&curren`（¤）實體吃掉。
    解析分類麵包屑、編號、品名、作者／譯者／裝訂／頁數（都寫在「簡單介紹」那段文字裡）、HKD 價格、大封面。
  - 非書籍（收錄判準一）：第一層分類是秩序單、吉儀封、音樂光碟、海天日月曆的不寫進匯入檔（2026-10-12 全量：338 件 → 書 168、非書籍 170）。
  - 站方沒有 ISBN：照熊哥決議（B）以書名＋第一作者寬鬆比對合併，比到的 39 本先列清單給熊哥看過（書名去掉標點後全部一樣）。
  - 分類對映：migration `2026-10-12_rockhouse_category_map.sql`（28 列）＋ `tools/apply_rockhouse_categories.php`；
    子分類優先（「歷史‧傳記 > 傳記」多為基督徒日記與回憶錄 → 見證）。
    站方沒掛分類的《中文聖經啟導本》依書名補回同一套書的分類（標 `category_inferred`）。
  - **每週一全量重抓**（熊哥：海天很小，不進每日新品，改每週「可以」）：`crawler/daily_new.sh` 星期一跑
    `rockhouse_crawler.py --refresh-list`（清單不用快取、只抓新商品）→ import → apply 分類；重跑冪等（已存在的全跳過）。
  - 恆用日曆系列 5 本照收（熊哥：「5本收」）；39 本合併熊哥看過清單：「合併的沒問題」。
- `tools/import.php --fuzzy-all`：dry-run 列出全部模糊比對命中（預設仍只列 30 筆樣本），給沒有 ISBN 的來源做合併核對。

## [1.18.1] - 2026-10-12 —— 分類清單與關鍵字搜尋加速、migration 對帳補登

### 效能

- **分類清單 `/api/categories` 8 秒 → 0.04 秒**：books 加複合索引 `(category_id, is_published)`
  （`database/migrations/2026-10-12_idx_category_pub.sql`）。原本每次都要掃全表數各分類上架書數。
- **關鍵字搜尋 2–3 秒 → 約 0.3 秒**：books 加窄索引 `(book_id, is_published, created_at)`
  （`database/migrations/2026-10-12_idx_id_pub_created.sql`），搜尋取 id、排序不再回表。
  兩支都用 `ALGORITHM=INPLACE, LOCK=NONE`，建索引期間網站照常服務。

### 維運

- **migration 對帳**：repo 61 支 .sql vs 正式庫 schema_migrations 43 筆，差的 18 支裡 10 支是「執行過但沒寫紀錄」，
  回溯補登（`2026-10-12_schema_migrations_backfill.sql`，只寫紀錄表、不動資料）；另 8 支是只有查詢的診斷檔，不補登。
  三支都跑完後正式庫 schema_migrations 應為 56 筆（43 + 10 + 本檔 1 + 兩支索引 2）。


## [1.18.0] - 2026-10-12 —— AI／搜尋引擎最佳化（書目頁伺服器輸出、JSON-LD、sitemap、robots、llms.txt）、視障無障礙 WCAG 2.1 AA

### 新增

- **書目頁伺服器端輸出書目內容**（熊哥：「屬靈共同書目要符合 AIO SEO 的最佳設定，另外還要符合視障無障礙使用」）。
  原本 `/book/{id}` 的書名、作者、簡介都靠 JavaScript 呼叫 API 才畫出來，不執行 JS 的 AI 爬蟲
  （GPTBot、ClaudeBot、PerplexityBot…）看到的是空頁。現在 `book.php` 直接輸出同樣的 HTML，
  資料也嵌在頁面裡（`#bookData`），前端直接拿來用、不再多打一次 API。
  - 取資料抽成 `app/lib/book_detail.php` 的 `book_detail()`，API `GET /api/books/{id}` 與書目頁共用（內容不會分岔；
    重構前後 API 輸出逐位元組比對一致）。
  - 伺服器輸出的格式照著前端 `render()` 寫：**兩邊要一起改**。
  - 資料庫異常回 503（不再回 404，避免搜尋引擎把書目頁移出索引）。
- **書目頁 JSON-LD**：schema.org `Book`（作者、譯者、出版社、出版日、ISBN、頁數、裝訂、語言、封面、簡介、分類）＋ `BreadcrumbList`；
  只放資料庫真的有的欄位。
- 書目頁封面載入失敗的替代字改由 `data-ph` 帶入（原本把 HTML escape 的字串塞進 onerror 的 JS 字串，書名首字是單引號時會出錯）；沒有語言資料的書不輸出 `inLanguage`。
- 書目頁內容包進 `<main>`，麵包屑改 `<nav aria-label="麵包屑">`（無障礙）。
- **sitemap**：`tools/build_sitemap.php` 產生 `public/sitemap.xml`（索引）＋ `public/sitemaps/pages.xml`、`books-N.xml`
  （只列上架書，每檔最多 45,000 筆），排進每日新品最後一步（`crawler/daily_new.sh`）。產出檔不進版控。
  書目頁刻意不寫 `<lastmod>`：`books.updated_at` 每天會被分類工具碰到，不代表內容有改。
- **robots.txt**：`Content-Signal: search=yes, ai-input=yes, ai-train=yes`（熊哥：AI 訓練「要」開放）；
  擋 `/admin/`（`/api/` 不擋，llms.txt 有介紹開放 API）；指向 sitemap。
- **llms.txt**：給 AI 看的網站說明（收錄範圍、主要頁面、開放 API、引用方式）。
- 每頁只留一個 `<h1>`：關於本站、書目頁、版本更新紀錄的標頭站名改成 `<div>`（樣式補 `font-weight:700;line-height:normal`，外觀不變）；
  首頁的站名就是主標題，維持 `<h1>`。找不到書的頁面不再輸出給前端用的空殼。
- 版本更新紀錄頁補 og／twitter 分享資訊。
- **視障無障礙（WCAG 2.1 AA）**：前台 4 頁與後台 4 個分頁 Lighthouse 無障礙都 100 分（原本首頁 91、關於 95、版本紀錄 93、後台 88）。
  - 簡繁切換按鈕的語音名稱改成包含畫面上的字（「切換為简体」／「切換為繁體」）
  - 首頁封面連結移出 Tab 順序（書名連結已到同一頁）；分類與作者／出版社數量小字對比不足 → 拿掉透明度
  - 文字中的連結加淡底線（不只靠顏色區分）
  - 版本紀錄頁標題層級 h1 → h2 → h3（原本 h1 直接跳 h4）
  - 每頁加「跳到主要內容」（首頁是「跳到搜尋」），鍵盤焦點用金色外框標示
  - 首頁「共 N 本」用 `aria-live` 通知報讀軟體
  - 後台：「手動」標籤改深藍（對比 4.26 → 足夠）、連結底線、跳到主要內容、焦點外框


## [1.17.0] - 2026-10-11 —— 非書籍守門、簡易後台（審核／上下架）、Google Analytics

### 新增

- **非書籍守門 `tools/guard_nonbook.php`，排進每日新品（`crawler/daily_new.sh`）。**
  v1.16.0 下架的 146 筆非書籍，隔天新品還是會原樣上架（`import.php` 新書一律 `is_published = 1`）。
  現在每日新品匯入後，檢查最近 26 小時新增的上架書：
  - A 級詞（上架書命中 0 本，例：播放器、馬克杯、手環、鋯石）→ 先下架（`is_published = 0`，不刪資料）
  - B 級詞（真的書名也會出現，例：貼紙、筆記本、項鍊、禮盒）→ 不動，只標記
  兩級都記在新表 `nonbook_guard_log`，在後台審核。規則只有一份：`tools/lib_nonbook.php`
  （新增 A 級詞前要先確認全站上架書命中 0 本；「十字架」試過放 B 級，命中 103 本幾乎都是神學書，所以不用）。
  - `--all`：全站盤點（只列不動）；`--all --flag-only`：全站命中的書都記成待審、一本都不下架
    （上線時跑一次，讓既有的 84 本 B 級進後台；熊哥：「這一批先保留，有後台再處理」）。
- **簡易後台 `/admin/`**（熊哥：「可以先做一個後台處理這些有問題的資訊」）。
  - **登入**：Cloudflare Access 保護 `/admin`、`/admin/*`，只允許協會 Google 帳號（@ccnda.org，不開一次性密碼）。
    PHP 端（`app/lib/cf_access.php`）再驗一次 Access 的 JWT（簽章、iss、aud、到期、email 網域），
    因為主機 IP 是公開的，不能只靠 Cloudflare 擋。沒設定 `config` 的 `admin` 區塊時一律 403。
  - **待審／已審**：守門擋下（A 級）或標記（B 級）的書，顯示封面、作者、出版社、ISBN、頁數、分類、簡介，
    以及**原始來源商品頁連結**（熊哥：「需要能看比較完整的資訊和連結到原始來源確認」）；按「上架」或「下架」，
    誰、什麼時候審的都記在 `nonbook_guard_log`；已審的可以改判。
  - **依編號下架**（熊哥：「有些是一般商務書籍，也需要下架」「一些系列套組不是單本書或是合併本，也需要下架」）：
    貼編號或書目頁網址（一次最多 50 本）→ 先預覽完整書目 → 再按確認才下架。
    原因：一般書籍（非屬靈）／套組／合輯（非單本）／非書籍／其他；紀錄 tier 記 `M`。
  - **已下架**（熊哥：「已下架的也要能有位置可以讓他上架，怕誤下架的時候可以恢復」）：
    所有下架中的書（約 1 萬本，大多是每日分類對映自動下架的禮品、CD、文具），可用編號或書名搜尋，按「上架」恢復。
  - 按鈕用詞只用「上架／下架」（熊哥：「要注意用詞避免誤會」）；版型和前台一致（熊哥：「前後台我希望能有相同的版型」）。
  - 表單有 CSRF token 和 Origin 檢查；頁面不快取、不能被嵌入；審核時間用台北時間。
- **Google Analytics（GA4 `G-58CPNJ5D6F`）**（熊哥：「這個網站還沒有上GA」）：
  前台 4 頁（首頁、關於本站、書目頁、版本更新紀錄）在 `<head>` 最前面加 gtag.js；後台不裝。
- **migration `2026-10-11_nonbook_guard_log.sql`**：建 `nonbook_guard_log`（`UNIQUE(book_id, action)`；
  `reviewed_at`／`reviewed_by` 給後台用）。沒有這張表時守門 exit 1 且不下架。

### 修正

- **後台按「上架」的書，每日程式不會再把它下架**（`app/lib/publish_lock.php`）。
  每日新品會重跑 16 支分類工具（`apply_*_categories.php`、`classify_categories.php`），每天對全部書重新判斷，
  對映到非書分類就下架 —— 後台恢復的書隔天早上又會被下架；`guard_nonbook.php` 的 26 小時窗口也一樣。
  現在這 17 處下架都接上 `keep_published_sql()`：最後一次後台判定是「上架」的書一律跳過；之後又按「下架」就不再保護。
  紀錄表不存在時回空字串（舊流程照常）。★ 以後新增會下架書的工具，UPDATE 一定要接 `keep_published_sql()`。
- 後台在測試站實測踩到的兩個問題（上線前已修）：
  - 按「下架」出現「表單已過期」：`Referrer-Policy: no-referrer` 讓 Chrome 把表單 Origin 送成 `null`，
    被 Origin 檢查擋掉 → 改 `same-origin`。表單檢查失敗時記一行原因到 error log（不含 token）。
  - 「登入憑證簽章不對」：小芯的自動測試切換了測試站設定。`cf_access.php` 改成依 iss 選信任設定，
    支援 `extra_trust`（只給開發站放自簽測試金鑰），測試不再切換設定。**正式站設定不要有 `extra_trust`。**

### 發布注意（熊哥在主機上做）

1. Navicat 對正式庫執行 `database/migrations/2026-10-11_nonbook_guard_log.sql`
2. `config/app.local.php` 加 `admin` 區塊（範例見 `config/app.example.php`；正式站 AUD 見 release-notes 或 Asana 1219387164843657）
3. `./deploy/deploy.sh`
4. `php tools/guard_nonbook.php --all --flag-only`（既有 84 本進後台待審，不下架）
5. `php tools/notify_discord.php --dry-run` → 確認後去掉 `--dry-run` 送出

## [1.16.0] - 2026-10-11 —— 版本更新紀錄頁、「關於本站」收錄來源改即時、下架非書籍 146 筆

### 新增

- **版本更新紀錄頁 `public/changelog.php`，footer 版號點進去看。**
  版本清單來自本檔的「## [x.y.z] - 日期 —— 標題」（每一版都有），有 `release-notes/vX.Y.Z.md`
  的版本附讀者版說明（可展開）。共用函式在 `app/lib/release.php`。
- **footer 版號改成自動讀 `VERSION`**：首頁、關於本站經 `GET /api/version`，單筆頁由 PHP 直接讀。
  ★ 原本首頁把「v1.15」寫死在 HTML（title 還寫 1.15.0），VERSION 已是 1.15.1 卻沒人同步；
    發布流程第 6 步「同步首頁 footer 版號」從此不必再手動做。
  ★ 讀不到 API 時仍顯示「版本資訊」連結，不會整塊消失。
- **「關於本站」的收錄來源改成即時：新增 `GET /api/sources`。**
  名稱沿用 `BUY_PLATFORM_LABELS`、官網網域直接取自 `editions.source_url`、地區看新常數 `SOURCE_REGIONS`，
  每家顯示上架書數，另列全站上架總數。
  ★ 原本 about.html 寫死 13 家，v1.11～v1.15 新增的天道書樓、突破、浸信會出版社、麥種都沒補上。
  ★ 新來源沒登記在 `SOURCE_REGIONS` 也會出現（地區「其他」），不會再被默默漏掉；
    about.html 內的靜態清單補齊 17 家，只在 JS 讀不到 API 時當備案。

- **`tools/lib_title.php`:書名促銷詞剝除規則(`strip_title_promo()`)。**
  `tools/import.php` 與 `tools/check_title_promo.php` **共用同一份** ——
  後者是這條規則的驗證者(產 dry-run 對照表給人勾),兩邊各寫一份會讓
  「驗過的規則」與「實際跑的規則」悄悄分家,而且不會有人發現。
  白名單(熊哥 2026-09-29 裁示):`NN折`、`特價`、`免運(費)`、`瑕疵`、`優惠`、`限時`。
  ★ **「限量」與「預購」不在白名單。** 「限量」命中最多(63/118)卻同時是三種東西:
    庫存狀態(elim 式「(限量)」前綴 32 本)、**版本標示**(《一九八四（限量精裝版）》
    《賈伯斯傳（限量硬殼精裝》）、非書禮盒;剝掉會讓限量精裝版與平裝本同名,
    **反而製造錯誤合併**。另有《無可限量：神手中的教會》本來就叫這名字。
  ★ 括號一律用 `\x{FF08}` unicode escape,不寫字面全形字元(陷阱 11:
    字面全形括號會退化成半形重複,退化後 regex 照樣編譯、只是靜默少比對一半)。

- **`tools/check_title_promo.php`(唯讀盤點 + dry-run 對照表)。**
  輸出 AUTO(規則可直接剝)/ HOLD(要人工判)/ EXCLUDED(本輪不動)三類,
  並標記疑似非書商品與剝完的同名候選。

### 變更

- **`tools/import.php`:`map_record()` 的 `title` 套用 `strip_title_promo()`。**
  書名是 `fuzzy_key()` 的輸入,促銷尾註讓跨站比對比不中 → 站上長出重複書
  (已實測:79674↔45452↔83271、79675↔102456、88945↔62842、87839↔57881)。
  規則不確定時回 `hold` 並退回原值,**絕不半套**。
  ★ 站方原始書名**不必另存** `title_raw`:`$extraRec = $raw` 整筆進
    `books.extra[來源]`,合併時 extra 只換本來源那一鍵,原值一直在。
  ★ 既有書名不會被每日排程改回去:合併的 UPDATE 裡沒有 `title`,
    且 `source_url` 已存在的紀錄在比對前就 `continue`(兩點都讀原始碼確認)。

### 資料修正

- 33 筆書名剝除促銷詞(`database/migrations/2026-09-29_title_strip_promo.sql`),
  每句帶 `AND title = '原書名'` → 重跑安全、對不上就 0 列。
  另 `2026-09-29_title_promo_audit.sql`(唯讀稽核)。

### 這一輪的兩個教訓(內部,不外流)

- ★★ **檢查項目本身有盲區時,通過檢查等於沒檢查。**
  dry-run 的撞名偵測只比「剝後書名 vs 站上既有書名」,**沒比同一批 AUTO 彼此之間** →
  96943「Good TV DVD 特價199元」與 96945「…特價99元」剝完雙雙變「Good TV DVD」,
  **價格是唯一區別,剝掉就分不出來**。已補同批互撞偵測(兩筆降 HOLD)+
  `2026-09-29b_title_revert_goodtv.sql` 還原。與 v1.15.1 的「判讀規則本身也可能錯」同型。
- ★ **《聖潔沒有瑕疵》(44157、80677)差點被剝成《聖潔沒有》** —— 「瑕疵」在白名單裡,
  而「字尾直接剝」那條規則會吃到它。字尾另立更窄的 `TP_TAIL_PROMO`,瑕疵不在裡面。
- ★ **已知殘留風險**:`lib_title.php` 一次只看一個書名,看不到同批撞名 →
  未來同站上架「X 特價199元」「X 特價99元」會被 fuzzy 併成一本。
  真正的解法是把非書商品擋在收錄判準那一關(Asana 1218562704413649)。

- **`tools/check_year_fallback.php`(唯讀守門)+ 併入 `crawler/daily_new.sh`。**
  v1.15.1 的年份篩選只看 `editions.publish_date`,**沒有 `books.publish_date` 後備層**;
  等價性靠「現行 `import.php` 一律把日期同時寫進兩張表」這個程式行為,不是資料庫約束。
  這支每日回查「有平面欄日期卻沒有任何 edition 日期」的上架書,
  正常回 0 本 `exit 0`,非 0 則列出書目與**來源分布**後 `exit 1`(排程記成 `[錯誤]`)。
  ★ 只印數字不夠 —— 要看是哪些書、哪個來源,才知道是哪支工具寫出來的。
  ★ 這類漏失沒有任何外部徵兆:網站照跑、書目頁照常顯示出版年,
    使用者看得到年份卻篩不到,不會有人回報。這一行是唯一的徵兆來源。
  2026-09-28 上線實跑:**0 本 ✓**。對應 Asana 1218643959919910 / 對帳守門員 1218194268650259。
  (SQL 版同一條查詢:`database/migrations/2026-09-28_year_fallback_guard.sql`。)

### 2026-10-03:persons 表人名規則(Asana 1218277971470042,尚未清理既有資料)

- **`tools/lib_person.php`:人名正規化規則(全專案唯一一份)。**
  `import.php`、`check_person_names.php`、`fix_person_names.php` 三邊共用。
  **分隔符與括號的定義也搬進來了**(`PN_DELIMS` / `PN_OPEN` / `PN_CLOSE`)——
  9/8 那個「全形分號兩個月從未被拆」的 bug,根因就是同一組分隔符寫了兩份、
  其中一份的 `U+FF1B` 退化成半形分號,錯的那份照樣編譯得過。
  規則契約沿用 `lib_title.php`:`hold` 非空就退回原值,**絕不半套**。
  - `decode_person_entities()` —— ★★ **必須排在切割之前**。entity 結尾的 `;`
    本身就是分隔符,「古倫神父(Anselm Gr&uuml;n)」先切再解碼會變成兩個人。
    **順序比內容重要**,所以切割與解碼合在 `pn_split_names()` 裡,不外包給呼叫端。
  - 角色詞剝除(`文`/`圖`/`譯`/`著`/`編`/`繪`…):只在**整列完全等於角色詞**
    或**「角色詞+冒號」前綴**時處理,一律完整比對。
    ★ `文`/`圖`/`作`/`繪` **不在字尾剝除清單**,否則「陳志文」會被剝成「陳志」。
  - 複合角色標籤 `文、圖:王小明` 在切割**之前**剝 → 同一人掛 author + illustrator 兩列。
    不先剝的話,「、」會被當分隔符,`文` 自成一列(票上那 34 本),王小明只剩繪者。
  - 字尾註記剝除(`梁家麟著`→`梁家麟`、`黃伯和編輯`/`黃伯和編`/`黃伯和主編`→`黃伯和`):
    長的詞先試;剝完 < 2 字或剝完仍是角色詞 → `hold`。
  - 整段文字偵測(長度 / 句末標點 / 括號不成對 / 冒號前不是角色詞 / 規格數字)
    → **只標記,不提供 clean**。這類沒有安全的自動解。
  - 異體字:`PN_VARIANTS` **只當信心指標,不做字形轉換**,且**刻意不含簡繁對應**。

- **`tools/test_lib_person.php`:100 項測試,重點是防誤傷。**
  「文子梁」「金玉梅」「陳志文」「王大文」「李文」一個都不准被動。
  另驗「preg 樣式裡不得出現字面全形字元」與 `PN_DELIMS` 的實際位元組
  (`3B EFBC9B E38081`)—— 9/8 的退化就是靠這種位元組比對才看得出來。
  ★ 全綠之後另跑了八組突變測試(把 `文` 加進字尾清單、角色詞改成包含比對、
    拿掉 decode、分隔符退化成半形…),每一組都要能被測到紅,**確認測試有牙齒**。

- **`tools/check_person_names.php`(唯讀盤點 + 產清理 SQL)。**
  七類分類盤點、異體字候選(同長度只差一字的通配鍵分群,不是 O(n²)),
  產 TSV 對照表與可分段執行的清理 SQL。
  ★ 產出的 SQL 含 **A0 前置檢查**:刪角色詞列會 CASCADE 掉 `book_persons`,
    先查「刪完就一個人都不剩」的書,回 0 列才可以往下跑。
  ★ 回查用 `COLLATE utf8mb4_bin` 比全形分號 —— `utf8mb4_unicode_ci` 把全形半形
    視為相等,不加 COLLATE 會把所有含半形分號的名字一起撈進來。
  ★ `long_text` 與「未知差異」的異體字候選**一律不產 SQL**,人工處理。

- **`tools/fix_person_names.php`(一次性修復,預設 dry-run)。**
  重讀 `books.extra[來源]` 的 `*_raw`(退而求其次用 `books.author`),
  以同一份規則重切、**只補不刪**(熊哥裁示);重切後不再出現的舊關聯只列清單,
  刪除一律走 `check_person_names.php` 產的清理 SQL。
  ★ 預設**全庫掃描**而非「撈含全形分號的書」——條件要描述「發生了什麼事」
    (重切結果和現況不一致),不是「資料長什麼樣」。`--fast` 是捷徑,會漏。

- **`tools/import.php`:`split_names()` 套用上述規則,`split_delims()` 改吃共用常數。**
  `book_persons.role` 改以署名為準(`圖:李小華` 出現在 `authors_raw` 也記 illustrator);
  沒剝到角色詞時維持原本的欄位角色。
  ★★ **已知的連帶影響:`split_names()` 也餵給 `fuzzy_key()` 建 `$fuzzyMap`。**
  「梁家麟著 → 梁家麟」這類收斂會讓**跨站模糊比對多命中幾筆** —— 這是要的效果,
  但上主機後必須先對既有來源跑 `--dry-run`,確認合併明細是小幅增加而不是暴增。

### 2026-10-03 主機第一次 dry-run 抓到的四件事(內部,不外流)

規則在沙箱全綠、對票上那六個例子也全對,**上主機對 36,682 列真資料一跑就露餡**。
四件都已修,並補成測試案例(167 項)。

1. ★★ **entity 判準太寬,盤出 43 列、票上 9/8 量的是 11。**
   `&` + 字母不等於 entity ——「Corrine L. Carvalho&Paul V. Niskanen」「CLOUD&TOWNSEND」
   「Tony&Tina牧師」是**兩個人名中間一個 & 號**,三十列都是誤報。
   → 沒有分號的殘骸,名稱必須真的在 **PHP 自己的 HTML entity 表**裡才算
   (`get_html_translation_table()`,1,511 個名稱),不再用樣式猜。
   **數字跟票上對不上,就是判準有問題** —— 這次是數字先講話的。

2. ★★ **字尾剝除少了 `lib_title.php` 早就有的 DANGLING 防線。**
   「伊爾文等著」→「伊爾文等」、「威廉．克萊因 等合著」→「威廉．克萊因 等」、
   「榮鳳,保羅合編著」→「榮鳳,保羅合」—— 查髒資料的工具自己造髒資料。
   → 補複合尾註(`等著`/`等合著`/`合編著`…)+ `PN_DANGLING`(剝完殘尾是半截連接詞就 hold)。
   ★ **同一個防線在 `lib_title.php` 寫過一次,移植規則時沒帶過來。**
     共用規則的新 lib,要先把舊 lib 的防線清單走一遍。

3. ★★ **自己修 bug 時製造一個更嚴重的 bug:「黃伯和編」被剝成「黃伯」。**
   為了處理「… 和著」把 `和著`/`和編` 加進字尾清單,它們比 `編` 長會先命中。
   → 兩個都拿掉;「… 和著」改由 DANGLING 擋成 hold 交人工。
   **寧可不剝,也不可以吃掉人家名字裡的字。**(測試案例已釘死「黃伯和編」。)

4. ★ **站方用 `\` 和斜線當署名分隔符(109 列),而斜線同時又拿來代替冒號。**
   「文:江淑文\圖:陳嘉鈴」的 `\` 分隔兩個人;「文／懶鬼KK」的 `／` 是冒號。
   **無法從字元本身判斷** → 只切在可以證明的位置:**角色詞緊接冒號或斜線,
   且它前面是開頭或分隔符**。「江淑文／圖:陳」的「文」前面是「淑」,不切 —— 名字不會被腰斬。
   斜線解析順序也有陷阱:**冒號要先試**(標籤內允許斜線),否則「文/圖:王小明」會變成「圖:王小明」。

### 2026-10-03 第二輪主機實測:一個會汙染資料的 bug + 兩個新切法

**★★★ 汙染型 bug:`check_person_names.php` 會把「好幾個人黏在一起」的列拿去改名。**
它用的是 `normalize_person_name()`(處理**單一**人名),那支不會切 ——
「文:江淑文\圖:陳嘉鈴」只剝掉開頭標籤,剩下的「江淑文\圖:陳嘉鈴」被當成新名字,
清理 SQL 會照這個改下去,**比原本更糟**。實測這一型 167 列裡佔大多數。
→ `normalize_person_name()` 開頭加 `needs_resplit`:同一條切割管線切得出多段就判要重切、
  退回原值,**絕不產生改名或合併計畫**。
★ 判斷條件寫的是「發生了什麼事」(切得出多段),不是「資料長什麼樣」(含某個字元)——
  共用檔守則;而且 `pn_segments()` 與 `pn_split_names()` 吃同一條管線,兩邊不會分家。

**新切法一:署名寫在人名後面。** 「巴刻著 趙中輝譯」「陸艾文著/高鳳仙譯」這一型在
long_text 裡有好幾百列,而且角色是現成的 → 作者與譯者各自歸位,不必猜。
切點條件很窄:註記詞後面必須緊接分隔符且後面還有字 ——
「黃伯和編輯」的「編」後面是「輯」不切,「梁淑儀 編」的「編」在結尾不切。
★ **「等」不當切點**:它的意思是「與其他人」,不是署名的結束。
★ 複合註記的角色要查得到:「等譯」查不到就退而查字尾,否則「高以峰等譯」會掉角色、
  靜默沿用欄位變成 author。

**新切法二:名字後面用明確分隔符掛角色詞。** 「雅樹 文」「游紫玲-文」「飯嶌玲子 繪」。
★ 這是全檔唯一讓「文」出現在字尾處理的地方,**分隔符是必要條件** ——
  「陳志文」「李文」「文子梁」沒有分隔符,一個都碰不到。條件放寬一個字都不行。

### 2026-10-03 第三輪:新切法自己造的三個傷

前一輪新加的「署名在後」切法上真資料跑完,**它自己造出三種誤傷**。
這一輪都修了,並加了一張**剝除詞分布表**,讓 2,400 列不必一列一列看。

1. **「李懷光原著」→「李懷光原」、「侯士庭新編」→「侯士庭新」。**
   `原著`/`新編` 比 `著`/`編` 長卻沒排前面 —— 跟「黃伯和編」是同一條規則,
   **當天第三次踩到「長的要先試」**。補上 `原著 新編 新譯 改寫 改編 審校 校對 編選 編註`。
2. ★★ **「約珥．薩頓 主編 (Joel Sutton)」被切成兩個人**,括號裡的英文名變成
   一個叫「(Joel Sutton)」的 person。**註記詞後面接左括號時不切** ——
   那是同一個人的註記,不是下一筆署名。
3. ★★ **剝完仍帶結構符號的結果不可以拿去改名。**
   「圖/賽卓．卡利耶羅 編文/道格．莫斯」剝掉開頭的「圖/」之後,
   剩下的還帶著「編文/道格．莫斯」,照樣會被當成新名字寫進 `persons.name`。
   → **只在真的剝了東西時**檢查結果有無 `:` `/` `\`,有就 hold。
   只檢查「要改的列」是刻意的:否則幾千列本來分類正確、沒有要動的資料會被重新歸類。
   ★ `.` 與 `&` 不在守門名單 —— 它們在單一署名裡也會出現,
     而 `/` `\` `:` 是站方用來分隔「一筆」與「下一筆」的結構符號。

### 2026-10-03 第四輪:分布表第一跑就釣出四個剝壞真名的詞

分布表的「併入既有列比例」把它們指出來 —— **剝完的名字站上一列都沒有,
就是剝出了一個不存在的人**。這四個混在 2,400 列明細裡沒有人會看到。

| 剝掉的詞 | 列數 | 併入既有 | 實際結果 |
|---|---|---|---|
| `新編` | 1 | **0%** | 吳小**新編** → 吳小(「吳小新」是人名) |
| `作者` | 3 | **0%** | 胖手收 插畫創**作者** → 胖手收 插畫創 |
| `譯者` | 2 | 50% | 創造科學翻**譯者** → 創造科學翻 |
| `審訂` | 10 | **10%** | 錢錕 總**審訂** → 錢錕 總 |

- **`著者`/`作者`/`編者`/`譯者`/`繪者`/`新編`/`校對` 改成「前面一定要有分隔符」才剝**
  (新常數 `PN_TAIL_NOTES_SPACED`)。「翻**譯者**」「創**作者**」的結尾就是註記詞本身 ——
  和「陳志**文**」不可當字尾剝是同一型,只是藏得更深。
  「李安琴 譯者」照剝、「創造科學翻譯者」一個字都不動。
- ★★ **黏在字尾又沒有分隔符時一律 hold,而且不可以往下掉到比較短的詞。**
  「吳小新編」與「侯士庭新編」在規則上**無法分辨**(一個是「吳小新」+「編」,
  一個是「侯士庭」+「新編」)→ 掉到「編」會剝出「侯士庭新」這種不存在的人。
  兩個都交人工。分不出來就不猜,這是本檔從頭到尾的那條線。
- 補 `總審訂`、`原文編譯`(又是「長的沒排前面」,當天第四次)。
- `PN_DANGLING` 補符號:「田頌恩◎審訂」→「田頌恩◎」、「郭承天..等 編著」→「郭承天..」。
- 中段署名的分隔符補 `.`/`．`/`、`:「孫揚光口述.吳淑玲編撰」是兩個人。
  ★ 不會誤判「華德.凱瑟著」—— 那個點不在註記詞後面,而在名字中間。

★ `原著` 刻意**留在**不需分隔符的主清單:「賈禮榮原著」實測 78% 併得進既有列。
  判準不是「這個詞看起來危不危險」,而是**實測的併入比例**。

### ★★ A0 前置檢查在第一次實跑就攔下 4 本書(當天最有價值的一行)

`A0` 是為了「刪角色詞列會 CASCADE 掉 book_persons」而加的,當時註解寫:
「這些書**理當**還有另一位真正的作者,但那是推論不是事實」。
2026-10-03 第一次實跑,它回了 **4 列** —— 推論是錯的:

| book_id | 來源 | `books.author` |
|---|---|---|
| 76395 她看見了天使 | elim | **文** |
| 80369 比比兔.繪本 | elim | **文** |
| 88294 章魚沒有骨頭 | taosheng | **作者** |
| 91761 炊養破舊思 | mezu | **其他** |

站方那一欄**就只填了角色詞或佔位詞**,沒有人名。
→ 刪掉之後這 4 本會變成無作者書,而**那是正確的**:
  它們現在在站上顯示的作者就是「文」「作者」「其他」,比沒有作者更糟。
★ 這是 2026-09-05「兩個數字兜不攏推出來的解釋,逐本查證後完全是錯的」的同型。
  **凡是會 CASCADE 的刪除,前面都要有一句能回 0 的前置檢查。**

### `fix_person_names.php`:兩個會教人忽略警報的問題

- ★★ **「0 本有差異」的警報只在全庫掃描時才有意義。** 用 `--book=` / `--source=`
  縮過範圍時,0 完全可能是正確答案(上面那 4 本就是)。
  **一個在正常情況下也會響的警報,會訓練人忽略它 —— 那比沒有警報更糟。**
- 署名解析後一個人都不剩時原本**靜默 `continue`**,看起來像工具漏掉了。
  改成計數並列出來:「署名無人名 N 本(站方只填角色詞/佔位詞)」。

### 清理 SQL 改成「逐詞放行」(`--notes=`)

`tail_note` 有 2,400 列,**沒有人會一列一列看**,而分布表顯示不同的詞品質差很多
(「著」653 列 73% vs「繪」73 列 22%)→ B(合併)/C(改名)兩段**預設一列都不產**。
看過分布表、挑出比例高且例子無誤的詞,才用 `--notes=著,主編,編著` 放行那幾個。
一次放行一批、跑完回查,比一次送 2,400 列安全得多。

★ **「併入既有列 0%」這個訊號會飽和。** 它抓到了四個剝壞真名的詞(列數 1–10),
  但修完之後剩下的 0% 全部是**對的**剝法,只是剝出來的名字站上本來就沒有獨立列
  (「插圖:青草地 → 青草地」「保羅．梅爾原文編譯 → 保羅．梅爾」)。
  列數只有 1–4 時這個比例是雜訊 —— **指標有效區間要講清楚,否則下一個人會繼續照它改**。

### 新增:剝除詞分布表(`check_person_names.php`)

按「剝掉了哪個詞」分組,列出列數、**併入既有列的比例**與三個例子。
★ 比例偏低的詞要特別看:剝出來的名字站上沒有,很可能是剝錯了。
「李懷光原著 → 李懷光原」就是這樣浮出來的 —— 混在 2,400 列明細裡沒有人會看到。

### 新增(同日補):`tools/check_fuzzy_impact.php`(唯讀)

★★ 原本打算用 `import.php --dry-run` 看「人名收斂對跨站模糊比對的影響」,
實跑結果是 **讀 30,795、新書 0、合併 0、ISBN 命中 0、模糊比對 0** ——
每一筆都因為 `source_url` 已存在而**在比對之前就 continue 了**。
那三個 0 不是「沒有影響」,是**這個方法量不到影響**。

這支改成直接對既有書算兩次 `fuzzy_key`(舊切法 vs 新切法),報:
新增的合併機會幾組、**被拆開的既有配對幾組(這個必須是 0**,人名收斂只會讓 key 變少)。
唯讀,不合併任何東西。

### 2026-10-03 第六、七輪:C 段逐列審才看得到的三種殘尾

清理 SQL 的 C 段(直接改名)是**最危險的一段** —— B 段併進既有列,錯了還有
「站上根本沒這個人」當剎車;C 段直接把名字改成工具算出來的字串,**沒有第二道關**。

先抽看 30 列就抓到 2 個;照比例推 339 列會有 20 幾個,於是**全列審**。三種:

| 原值 | 錯誤結果 | 成因 |
|---|---|---|
| 曾思瀚&鄧紹光**和著** | 曾思瀚&鄧紹光**和** | 只命中「著」,「和著」剝一半 |
| 白立德**著著** | 白立德**著** | 剝完仍以註記詞結尾 |
| 尹可名**撰著** | 尹可名**撰** | 「撰」不在 `PN_TAIL_NOTES`,殘尾檢查看不到 |

- 殘尾落在連接字(和/合/與/及/暨/等)→ hold。
  ★ 但**只在剩下的字串還含多人分隔符時**才算:「黃伯和編」剩「黃伯和」沒有分隔符,
    照剝 —— 票上那六筆就是要收斂到「黃伯和」,這條規則一次都不准擋到它。
    「和著」與「名字裡的和」在字形上分不開,只能靠這個旁證。
- 剝完**仍以註記詞結尾** → hold,不重複剝。重複剝看似更聰明,那是猜。
- 新增 `PN_TAIL_RESIDUE = ['撰','述','輯','繪','攝']`:第六輪的殘尾檢查只比對
  `PN_TAIL_NOTES`,而「撰」在 `PN_ROLE_WORDS` 裡,所以整條檢查對它視而不見。
  ★ **「文」「圖」「作」絕對不可以放進這張表** —— C 段實際就有「佛洛.麥克艾文著」
    「伍謂文主編」「詹姆斯．拉文 主編」「馮 煒 文 著」,放進去會擋掉四個真人。
- 複合詞補 `撰著`(當天第五次「長的沒排前面」)。

★ 改完把 B+C 全部 1,286 列拿原值重跑一次新規則對照:**只有那 2 列變動,0 列改判 hold**。
  規則改動的影響面要用實際資料量出來,不是用「應該不會影響到別的」推出來。

★★ **抽驗只能證明有問題,不能證明沒問題。** 30 列裡有 2 個壞的,
  推出來的 20 幾個最後實際是 25 列(2,461 → 2,436)。
  會直接寫進生產資料的那一段,沒有「抽看幾列覺得還好」這個選項。

### 2026-10-03 第八、九輪:已經寫進生產資料才被抓到的兩個

B1 清理 SQL 跑完 COMMIT 之後,分類盤點的數字對不上 ——
`tail_note + role_prefix` 應該掉 1,286(併 949 + 改名 337),實際只掉 **1,285**。
追那一列,翻出兩件事:

| person_id | 原值 | 寫進去的錯誤值 | 為什麼沒被攔下來 |
|---|---|---|---|
| 19648 | 林治平**主編著** | 林治平**主** | 「主」不在 `PN_TAIL_NOTES`,第七輪的殘尾檢查看不到 |
| 35343 | 郭榮剛 **共同主編** | 郭榮剛 **共同** | 同上,「同」也不在 |

★★ **它們改壞之後在規則眼中是「clean」的** —— 「林治平主」沒有任何尾註詞,
所以不但沒被攔下來,事後任何一輪回查也不會把它列出來。
**能把髒資料洗成「看起來乾淨」的規則,比會報錯的規則危險得多。**

- 補複合詞 `共同主編`/`共同編著`/`共同編譯`/`共同編`/`共同著`/`共同譯`/`主編著`/`主編譯`。
- `PN_TAIL_RESIDUE` 加「主」。
- ★ 「同」**放進去又拿掉**:它會把「周文同著 → 周文同」(站上真有這個人)擋成 hold。
  **誤傷一個真人,比漏掉一個複合詞嚴重。** 「共同*」改用複合詞涵蓋。

### 2026-10-03 第九輪:`馮 煒 文` —— 未放行機制第一次實際擋下東西

把 337 列**改名後的值**再丟回規則,發現 `馮 煒 文` 還會被剝成 `馮 煒`:
站方把「馮煒文」寫成字間加空白,而 `strip_person_trailing_role()` 的前提正是
「空白 = 分隔符」。這一列沒出事,純粹因為 `文` 一直在**未放行**名單裡 ——
而 `文` 是下一批(33 列、61%)就要放行的詞。

- 新增 `PN_AMBIGUOUS_TAIL = ['文','圖','作']`(本來就可能是名字用字的三個)。
  這三個詞要剝時,若剩下的部分**整串都是「單字+空白」**就 hold。
  「某某 文」「王小明 圖」照剝;「李 安 琴 譯」也照剝(「譯」不在這三個字裡)。

★★ **驗收方法本身比這兩個 bug 重要。**
第七輪我是拿「自己手挑的字集」去掃那 337 列 —— 只找得到我想得到的錯,所以漏了「主」。
第八輪改成**把已上線的 1,286 列全部拿原值重跑新規則、逐列比對**,
兩個 bug 當場現形。**抽驗只能證明有問題,不能證明沒問題;
會直接寫進生產資料的那一段,沒有「抽看幾列覺得還好」這個選項。**

### 2026-10-03 entity:13 列不是「修」出來的,是「刪」出來的

`古倫神父（Anselm Gr&uuml` 這一類,是當初匯入時 `&uuml;` 的**分號被當成多人分隔符**
切斷的,後半截「n）」另外長成一列。`fix_person_names.php` 對它們回報
「要新增 person 0 人」—— 不是沒事做,是**正確的那一列早就存在也掛好了**
(24122「古倫神父（Anselm Grün）」),留著的只是殘骸。

逐本查過 18 本書、確認每一本都還掛著完整正確的人,才刪掉 20 列(13 前半 + 7 後半)。
★ `John Townsend)` 本來也在名單裡,前置檢查發現它**另外掛了 4 本不相干的書** →
  從名單拿掉。那句檢查就是為了這個而存在的。

### 已知尚未處理(本輪不做,寫明以免被當成做完了)

- **既有 `book_persons.role` 不動。** 「黃伯和編」併進「黃伯和」之後那幾筆仍記 author
  (它本來就是從 `authors_raw` 進來的)。角色正確化只對**之後新匯入的書**生效。
- **整段文字誤入人名**(票上第五節)只產清單,人工處理。
- **異體字合併**的 SQL 預設是註解掉的,要逐對過目才拿掉 `--`。
  「只差一個已知異體字」仍可能是兩個不同的人。
- 清理 SQL 由工具依**當下實際資料**產生,所以本次沒有預先寫好的 migration 檔。

### 2026-10-07:檔案結構正規化 + 主機改用 GitHub 部署(FTP 停用)

repo 根從 `web/` 上移一層到專案根;`public/` 成為對外唯一入口;
`api/` 拆成 `public/api/index.php`(對外)與 `app/lib/`(不對外)。
安全模型從「nginx deny 黑名單擋」改為「白名單只開」—— config、app、tools、crawler、
database、docs、.git 全在 web root 之外,原本那條漏一條就外洩的黑名單直接刪掉。

- `d13c79e` 結構正規化(130 files changed, 25164 insertions(+), 86 deletions(-))
- `6cd20bf` `.sh` 執行位元進版控,忽略爬蟲鎖檔
- `cdd29a9` `deploy.sh` 抽查改打真實端點並加安全迴歸檢查
- `c2b3b90` `deploy.sh` 包進 `main()`;禁區檢查改為非 2xx/3xx 即通過

**部署方式**:本機 `git push` → 主機 `cd /home/ubuntu/books && ./deploy/deploy.sh`。
主機改為 git clone(唯讀 deploy key,Host 別名 `github-books`),舊的 FTP 目錄保留為
`/home/ubuntu/books.bak`。`deploy.sh` 逐段自我證明:工作區乾淨 → `git pull --ff-only` →
VERSION/HEAD 前後對照 → 憑證檔存在 → release-notes 存在 → 排程 `.sh` 執行位元 →
`php -l` 全掃 → 七項線上抽查(三項期望 200、四項期望被擋下)。

**32 處 require 改寫**(`/api/lib/` → `/app/lib/`),另手改 `public/book.php` 退一層、
`public/api/index.php` 退兩層。驗證靠「全 repo 殘留 `api/lib` = 0 筆」,不是看出來的。
`app/lib/db.php` 的 `dirname(__DIR__, 2) . '/config/app.local.php'` 不必改 —— 從
`app/lib/` 退兩層剛好還是 repo 根。

#### 本輪抓到的洞(每一個都沒有外部徵兆)

- ★★ **`assets/vendor/opencc-full.js` 被 gitignore 了。** 前端簡繁轉換的 1.1 MB 檔,
  原本靠 FTP 單獨補,所以這個洞存在兩個月沒被發現。改成主機 git clone 之後它不會
  跟著來,線上簡繁切換會死在線上。已解除忽略並進版控。
  ★ `.gitignore` 的 Composer `vendor/` **必須寫 `/vendor/`** —— 不加斜線會連
  `public/assets/vendor/` 一起擋掉,等於白改。
- ★★ **主機的 `book.php` 比 repo 少了三處功能**:簡繁切換按鈕、`lang.js` 載入、
  購書連結的 note→title tooltip。`assets/lang.js` 傳上去了、`book.php` 沒有 ——
  **確鑿的 FTP 漏傳,log 不會說、cron 正常、網站照跑**。切換之後這三項才第一次
  真的上線。這是改 git 部署最實際的收穫:這種漏傳在結構上不可能發生。
- ★★ **從 Windows commit 的 `.sh` 會掉執行位元。** clone 到主機是 `-rw-rw-r--`,
  而 cron 跑一個沒有 `x` 的腳本**不會噴錯到任何人看得到的地方**。要用
  `git update-index --chmod=+x` 寫進 index;Windows 端再設 `core.fileMode false`,
  否則工作區會永遠顯示那幾個檔已修改。
- ★★ **目錄改名切換後,reload nginx 不夠,必須同時 reload php-fpm。**
  舊 worker 與 PHP realpath 快取記住已消失的路徑 → 症狀是「有些請求 200、有些 404」,
  最難判讀的那種。錯誤 log 的指紋是 `FastCGI sent in stderr: "Primary script unknown"`。
- ★★ **會 `git pull` 的腳本必須整份包在 `main()` 裡再呼叫。** bash 是邊讀邊執行檔案的,
  腳本換掉自己時會照舊的位元組位置繼續讀 —— 本輪實際發生:**拉到新版卻跑完舊版,
  而那份「全綠報告」是舊版檢查產生的。**
- ★ **禁區檢查不要寫死成單一狀態碼。** 期望值設成 403,依據是「路徑快取異常期間」
  的一次觀測;穩定狀態其實是 404,於是每次部署都誤報。403/404 都算擋住,
  只有真的被服務到(2xx/3xx)才是失敗。**會誤報的守門員等於沒有守門員。**
- ★ **驗收指令本身也會騙人。** 用 grep 從首頁抓書號去測書籍頁,但首頁書目是 JS 載入的、
  HTML 裡沒有書號連結 → 變數抓空、路徑退化成又測一次首頁卻回 200,
  連「新功能是否存在」的檢查也一起誤判成通過。改成先打 API 取真實 `book_id`,
  才真的測到 `book.php`。與 v1.15.1 的「判讀規則本身也可能錯」同型。
- ★ **「同名同大小」不能推論整個目錄是副本。** `contents/knowledge/` 的 6 個檔確實是
  `docs/` 的副本,但 `contents/project-instructions.md`(1,838 bytes)與 `docs/` 那份
  (13,971 bytes)是兩個不同的檔,`README.md` 也是獨有。差點整個目錄刪掉;
  本輪改為整個挪到 `docs/_contents-legacy/` 保留,去重另做。

#### 工作目錄改為單一一份

熊哥裁示只留 `Z:\DD-code\books.zh.church`,C: 已清除 —— 兩份會混淆,9/16 與 10/03
都發生過 session 掛到舊的那一份、交付寫到他看不到的地方。作法是**從 GitHub 重新
clone**(不是把 C: 複製過去,避免混入舊檔),再補上 GitHub 拿不到的:
`config/*.local.*`、`history/`、`crawler/data`、`crawler/logs`。
`crawler/cache`(1.44 GB / 48,667 檔,HTTP 快取會自己重建)與 `crawler/venv`
(裡面寫死 `C:\...` 絕對路徑,搬過去就是壞的)刻意不搬。

★ Z: 是 SMB 網路磁碟,**`safe.directory` 必須設**,否則所有 git 指令會被
`dubious ownership` 擋下(SMB 對應不到 Windows 帳號,git 判定成別人的 repo):
`git config --global --add safe.directory '%(prefix)///192.168.193.230/files/DD-code/books.zh.church'`

#### 同日順帶查證

`crawler/.logos_cat_refresh.lock` 是 `flock -n 9` 的建議鎖,**鎖檔常駐是設計如此**,
不是「檔案存在就跳過」的旗標 → 10/6 留下的 0-byte 檔不會擋住下週的分類重爬。

#### 未竟事項(寫明以免被當成做完了)

`docs/_contents-legacy/` 去重、`/home/ubuntu/books.bak` 清理(觀察一週後)、
nginx 的 `location ~ /\.` 會擋掉 `/.well-known/`(目前憑證在 `/home/ubuntu/ssl/`、
Cloudflare Flexible,不受影響;**將來改用 certbot webroot 續約時必須加例外**,
否則續約會無聲失敗)。→ Asana 續作票 1219262380089108

---

### 資料修正（2026-10-11 正式庫已執行）

- **下架非書籍周邊商品 146 筆（`is_published = 0`，不刪資料）**：
  `database/migrations/2026-10-11_delist_nonbook_items.sql`，清單 A 106＋B 40（熊哥 2026-10-06 核可）。
  熊哥以 Navicat 在正式庫執行，小芯用唯讀帳號回讀：清單中上架 0、上架總數 54,842 → 54,696、
  schema_migrations 已登錄；正式站抽查 404。隱藏功能本來就存在（`books.is_published` 前台全面過濾），不需新欄位。

## [1.15.1] - 2026-09-28 —— 修:出版年份篩選 5.2 秒(全站最後一條逾秒的路徑)

`api/index.php` `get_books()` 的年份條件由「COALESCE(相關子查詢 MAX, 平面欄)」
改為 JOIN 一個先彙總、先用 `HAVING` 篩過的 `editions` 衍生表。

| 路徑 | 改版前 | 改版後 |
|---|---|---|
| `year_from=2020` | 5,072 ms | **516 ms** |
| `year_to=2015` | 4,970 ms | **534 ms** |
| `q=喜樂 & year_from` | 5,769 ms | **1,231 ms** |
| **`year_from & page=400`** | **9,866 ms** | **570 ms** |

### 診斷:真兇是 COUNT,不是取列

主機計時(MariaDB,`SQL_NO_CACHE`):

| 寫法 | COUNT |
|---|---|
| A 原 `COALESCE` 相關子查詢 | 5,140.7 ms |
| B `LEFT JOIN` 衍生表 + `COALESCE` | 5,011.4 ms |
| **C `JOIN` + `HAVING` 下推(採用)** | **167.2 ms** |
| D `EXISTS OR NOT EXISTS` 拆解 | 5,094.0 ms |
| `editions` 彙總本身(65,585 組) | 151.6 ms |

- COUNT 單獨一句 5,140 ms,而線上整條 API 是 5,072 ms → **時間幾乎全在 COUNT**,
  取列不到 100 ms。COUNT 沒有 LIMIT,必須對五萬多本上架書各跑一次相關子查詢。
- **彙總本身只要 152 ms** → 貴的從來不是彙總,是「對每一列各跑一次子查詢」。
  B 沒救是因為 `LEFT JOIN + COALESCE` 讓條件下不到衍生表裡;
  C 把條件下推到 `HAVING`,JOIN 的一邊先縮到約一萬列。
- ★ 先前三輪的盲點是「只量 COUNT 沒量取列」,本題**正好相反**。
- ★ 本輪原訂的判讀規則是「A、B 都慢 → 三個候選都救不了,改走 books 補實體欄」。
  照那條規則會去改 schema;擋下來的是多跑的那一句「彙總本身貴不貴」分離實驗。
  **判讀規則本身也可能錯。**

### ★ 已知取捨:拿掉了平面欄後備層

新寫法只看 `editions.publish_date`,沒有 `books.publish_date` 那層後備。
2026-09-28 實查:上架 54,783、有 edition 日期 42,964、
**「沒有任何 edition 日期卻有平面欄日期」= 0 本**;A/B/C/D 四種寫法的 COUNT
與三種取列的 `book_id` 逐筆相同。

那個 0 有程式路徑支撐:`tools/import.php` 的 `parse_date()` 回傳
`[books 用, edition 用]` 兩個值,要嘛都有值要嘛都是 null,同一次匯入寫入兩張表。
**但那是現行匯入程式的行為,不是資料庫層的保證** —— 哪天有工具只更新
`books.publish_date`,那些書會從年份篩選裡靜默消失,網站照跑、log 全綠。
→ 守門查詢 `database/migrations/2026-09-28_year_fallback_guard.sql`(應回 0 列),
**尚未**併入每日排程,登記於 Asana 對帳守門員任務。

### 其他

- 不帶年份時 `$yearJoin` 為空字串,SQL 與改版前一字不差;
  上線後複測無條件瀏覽/深分頁/關鍵字/來源四條路,無回歸。
- 首次請求 1,421 ms、第二次起 516 ms(衍生表物化與 buffer pool 冷啟動),非回歸。
- 參數 `:yf` / `:yt` 落在衍生表 `HAVING` 內,實測下推未失效,毋須改為內嵌年份值。
- 診斷 SQL:`database/migrations/2026-09-25_search_perf_round7_year.sql`。
- Asana:1218643959919910。

---

## [1.15.0] - 2026-09-25 —— 新增第十八來源:浸信會出版社(國際)網上書店(bappress,香港)

海外第一批第 4 站。收錄 **3,671 種**(匯入 3,704 筆 → 3,689 種 → 扣非書下架 16、
合併書原本已下架 2)。全站上架 **54,758**。

站方是香港浸信會出版社的網上書店,但**賣的不只自家書**:出版社欄大量是他社
(基道、天道、道聲、校園、橄欖、真哪噠、文藝、漢語聖經協會、麥種⋯),
因此合併率高達 **91.8%**(3,491 本以 ISBN 併入站上既有書),真正新增的是 213 本。
收這個來源最主要的價值是**替既有書補上一條香港購書管道**,不是書目數。

### 新增

- `crawler/bappress_crawler.py`(`CRAWLER_REV`):全量、`--probe`、`--new`、
  `--emit-map-sql`、`--reparse`、`--rebuild-catids`、`--postprocess`、`--audit-file`。
- `tools/apply_bappress_categories.php`、
  `database/migrations/2026-09-21_bappress_category_map.sql`(81 列)。
- **`tools/check_new_books.php`(新工具,唯讀,全站適用)**:匯入前把「會被判成新書的」
  拿去和站上書目做寬鬆比對,輸出候選對照表,並可 `--split` 切成可匯/待複核兩份。

### 本站與既有來源不同的四件事

- **分類選單不等於全站分類。** 首頁選單只有 75 個分類連結,掃 id 另得 6 個選單外分類
  (讀經/研經 529、中文聖經 84、英文聖經 72⋯),帶進 **624 種書(+19.4%)**。
  → 分類一律掃 id 範圍列舉,不從選單取。
- **`ISBN：` 那一欄多半不是 ISBN。** 驗檢查碼後 Barcode 欄 95.4% 合法、ISBN 欄只有 55.7%
  (內容常是站方書號 LP1111、BTS303⋯,還有 12 碼壞號)。→ ISBN 取 **Barcode** 欄,
  ISBN 欄寫 `store_code`。
- **`-D####` 後綴不是重複建檔標記。** 121 個 -D 貨號裡只有 11 個有並存主貨號,
  另 110 個是站上唯一一筆(後綴像供應商代碼)。→ 判準必須是「主貨號也存在才算重複」;
  若照「有 -D 就是重複」去判,**110 本書會失去唯一的購書連結且毫無徵兆**。
- **站方沒有一致地標非書。** 《世紀頌讚選輯CD》只掛「本社書籍」、沒掛「影音」。
  → 分類不足以判定非書,另以書名關鍵字產候選清單交人複核(本次人工下架 4 本)。

### 修正與強化(影響全站,不只本來源)

- **`tools/import.php`:`--dry-run` 新增「新書清單」輸出。** 原本只印「新書 N」,
  無法查核 —— 而那個 N 只代表「沒比對到」,不代表站上沒有(麥種曾報「新書 100」
  實際 95 本已存在)。現在逐筆列出並標示無 ISBN 者。
- **`tools/import.php`:重複建檔的紀錄整條 links 不寫。** 原只改了 `books.buy_links`
  平面欄,`links` 表照樣寫入 → 兩邊是聯集,**只改一半等於沒改**。
- **`tools/import.php`:新增通用 `variant_tag` 分支。** 同 ISBN 不同商品(藍/紅聖經)
  的購書連結標註,由爬蟲判定寫入,不必為每個來源加 source 分支。
- **`api/index.php`:購書平台排序補登四站,預設值 9 → 99。** 9 是「道聲」的排序值,
  等於**未登錄的平台會被靜默插進台灣書房中間** —— 麥種自 v1.13.0 上線起就是如此。
- **`tools/covers_to_r2.php`:`--source` 白名單改為單一常數 `COVER_SOURCES`。**
  原本寫死在兩處(驗證陣列 + 錯誤訊息),btproduct 就是這樣在 v1.12.0 漏登。

### 本次匯入的守門與數字

| 項目 | 數字 |
|---|---|
| 權威清單(分類收碼 ∪ sitemap) | 3,849 |
| 入檔 | 3,833(另 16 筆站方書名空白,未收) |
| 守門擋下待複核 | 129(書名在站上找得到) |
| 實際匯入 | 3,704 |
| ISBN 合併 | 3,491 |
| 新書 | 213 |
| 非書下架 | 16 |
| **上架種數** | **3,671** |
| 封面轉存 R2 | 165 成功 / 0 失敗 |

★ 權威清單 3,849 由三套不同程式、跨兩天各自算出同一個數字(瀏覽器 JS、
主機全量、rebuild-catids)。

### 尚未完成(另行處理)

- **未併入 `crawler/daily_new.sh`**:`new_arrivals.py` 尚不支援本來源,且守門擋下的
  129 本會從每日新品這條路溜回來 —— 併入前要先把 `check_new_books.php` 接進每日流程。
- 129 本待複核清單(`/tmp/bappress_dup.tsv`)交內容小組。
- `media` 有 3,409 筆仍指向站方原網址(非主封面,不影響顯示,R2 無備份)。

---

## [1.13.0] - 2026-09-14 —— 新增第十七來源:麥種傳道會(akow,美國)

海外第一批第 5 站,原排 v1.15.0;9/13 依實際開工順序重編為 v1.13.0
(海天書樓順延 v1.15.0,浸信會出版社維持 v1.14.0)。收錄 144 本,以聖經註釋與神學譯著為主。

### 新增

- `crawler/akow_crawler.py`:WooCommerce Store API 全量、probe、每日新品、分類對映表產生器、
  sitemap 對帳、五陷阱稽核報表。
- `tools/apply_akow_categories.php`、`database/migrations/2026-09-14_akow_category_map.sql`(46 列)。
- `new_arrivals.py` / `daily_new.sh` 併入 akow(`orderby=date` 倒序兩頁)。

### 本站與既有來源不同的三件事

- **票上兩個前提都是錯的**:原記「網路訂書是訂購頁不是購物車 → 只收書目、不掛購書連結」,
  實測是完整 WooCommerce 購物車(USD 結帳)→ **照常掛購書連結**;原記「有 JS 重定向牆 429」,
  主機 curl Store API 回 200,純 HTTP 可抓。
- **權威清單三方一致且零差集**:sitemap 144 = Store API 144 = shop 頁 144,URL 逐筆比對無差集。
  十七站以來第一次,因此本站每日新品不需要天道/突破那種每週全掃對帳。
- **分類兩層並用**:商品簡介裡另有比 15 個 product_cat 精確得多的站方細分類
  (「聖經論叢／詩篇」「神學類／救恩論」,32 種),以 `sub:` 前綴獨立成 subjects 列、
  `sort_order=110` 優先於 product_cat(5xx)。書系(光照/成長/焦點/種子/根基)不當主題,
  改寫入 `books.series`。簡繁兩種寫法各自登錄,不做字形轉換。

### 修正與強化(影響全站,不只本來源)

- **`tools/import.php` 新增 `ISBN_NOT_UNIQUE_SOURCES` 合併防線。**
  麥種母資料有「同一個 ISBN 掛在兩本不同書上」,且 akow.org 與 akow.tw 兩站一致
  → 是出版社母資料錯,不是單站手誤。實測四組:
  `9781951456115`《真正的快樂》/《現代神學精髓》、
  `9781939251176`《以西結書註釋(上下)》/《主耶穌的畫像》、
  `9781939251015`《舊約歷史書手冊》/《主耶穌的比喻》、
  `9781932184020`《喜樂平安的人生》/《當主耶穌面對世界》(後者已流進別家書店資料)。
  對這些來源,ISBN 命中須再通過「同一作品」判定(模糊鍵相同／一方包含另一方／
  最長共同子字串占短書名過半／簡繁同字數)才合併;判不出來不合併也不寫 isbn13,
  原值仍完整留在 `extra`。**其他十六站合併行為不變。**
- **ISBN 還原:原書號是「ISBN-13 去掉 978」而非 ISBN-10**(天道同族陷阱)。
  補 978 後檢查碼吻合即可確定性還原,17 本因此救回;ISBN 覆蓋率 23 → 51 本(35%),
  標籤有值卻還原不出 0 本。
- **出版日期混民國年**:`98040101` → 2009-04-01 等三本;另有 `20250431`(四月無 31 日)、
  九位數、雙冒號。西元優先、解不出才試民國,且一律標記推定方式供逐筆複核。
- **頁數多值不拆不加總**:`864+696`、`上774、下1724` 等保留原值於 `page_count_raw`。
- `tools/covers_to_r2.php`:`--source` 白名單補 `akow`;順帶補上自 v1.12.0 起就漏登的 `btproduct`。

### ★ 匯入後發現:模糊比對形同失效,九成「新書」其實是重複

線上抽查發現匯入工具報的「新書 100 本」裡,**有 95 本是站上已經有的書**
(《我不以為恥》《宣教士保羅》《聖經教牧學》書名一模一樣都沒併)。根因:

    // import.php fuzzy_key()
    if (!$title || !$firstAuthor) return null;   // 沒有作者就完全不比對

akow 只有 46% 的書有作者欄,站上既有的麥種書也有不少沒作者 ——
**任一邊缺作者,模糊比對就不會啟動**,必然長出新書。加上 akow 書名帶
「(正體)(繁)(正)」尾註且常用短書名(「大衛寶庫」vs 站上「大衛寶庫（1）：詩篇一至二十六篇」),
就算有作者也比不中。匯入時「模糊比對 0」的統計就是這個現象,當時未追下去。

處理:新增 `tools/find_akow_duplicates.php`(唯讀,產 review 清單)與
`merge_duplicate_books.php --pairs=FILE`(依人工複核過的配對合併,方向固定「新書→既有書」),
逐本複核 100 列後合併 95 組。

★ **`same_work()` 不能拿來找重複**:它當「否決條件」安全(ISBN 已指出候選),
當「搜尋條件」危險 —— 冊次剛好落在最長共同子字串忽略的字元上
(「每日效法基督1(正)」vs「每日效法基督：耶穌生平靈修365（3）」相似度 86%)。
find 工具因此另外比對冊次記號,對不上一律降為「待判」。

### 正體/簡體的處理原則(熊哥 2026-09-14 裁示)

**同 ISBN 就併、不同 ISBN 就拆。** 麥種的簡體版一律另編 ISBN(已知 4/4 案例:
耶穌所傳的福音 `...433`/`...662`、罪與恩典 `...594`/`...693`、
保羅的禱告 `...136`/`...792`、神的故事你的故事 `...501`/`...730`),
故簡繁各自獨立成書;少數站方給正簡兩版同一 ISBN 者(如麥種基督教要義)才併為一本兩版。
購書連結平台名加註「(正體)/(簡體)」以資識別。

### 書房家數更正

v1.12.0 的 release-notes 寫「共十六家」但只列了 15 個名字。依 2026-09-14 資料庫實查
(`SELECT e.source … GROUP BY e.source`),當時確為**十五家**,數字錯、名單對;
該篇已更正為十五家。加上麥種之後才真的是十六家。

★ 提醒:`release-notes/` **必須 FTP 到主機** —— `tools/notify_discord.php` 讀的是主機上的
`release-notes/v{VERSION}.md`,沒上傳就發不出公告。另該檔內容會**原樣送到 Discord**,
所以裡面不要寫內部檢討或 HTML 註解(本版一度寫了,發布前移除)。

### 數字(資料庫實查,非工具輸出)

匯入 144 個版本 → 合併重複後,站上**新增 5 種書、135 種補上麥種購書連結與美金定價**;
封面轉存 100/100 成功、0 失敗;站方分類套用 139 本(細分類決定 39 本、product_cat 決定 54 本、
46 本無主題分類交關鍵字分類器,落入「綜合其他」僅 1 本)。

---

## [1.12.1] - 2026-09-09 —— 修:單書分類覆蓋對不到書、多作者切割兩缺陷

v1.12.0 上線後首次線上抽查(9/8)發現三個缺陷,都在同一次調查裡追出來。
本版只動 `tools/` 底下的離線工具與資料,**沒有動網站程式**,首頁 footer 維持 `v1.12`。

### 修正

- **`btproduct_book_override` 19 筆裡有 12 筆 pid 抄錯**(9/5 逐本判讀「宗教」16 本時抄錯)。
  錯 pid 造成雙重傷害:被錯指的書分類被蓋錯、真正該覆蓋的書落回關鍵字猜測。
  實證:pid `29152561` 表上記「結連,一輩子」,實際指向「「未完成」套裝」(站方分類社會文化),
  被蓋成「聖經研究」。12 筆正確 pid 已逐本以線上資料查證後更新。

- **`tools/apply_btproduct_categories.php`:單書覆蓋對跨站合併書完全無效。**
  覆蓋被「跨站合併書不改 primary」的規則擋住 —— 16 本宗教書裡有 15 本是合併書,
  等於覆蓋機制對絕大多數目標沒作用。新增 `$forcePrim`:命中覆蓋表且有指定分類時
  強制改寫 `books.category_id`,但**不刪別站貢獻的 cat 標籤**(那是 `--override-all` 的行為),
  只改 primary 並追加自己的標籤。

- **`tools/import.php` `split_names()` 兩個缺陷**(影響全部十六個來源,不只突破機構):
  1. 字元集 hexdump 是 `5b 3b 3b e3 80 81 5d` = `[ ; ; 、 ]` —— **兩個半形分號、
     全形分號 U+FF1B 遺失**。以全形分號分隔的多作者從未被拆開(實測 47 本書、56 筆 person)。
     本案第二次踩到「含全形標點的 regex 會退化」(前例:全形冒號 `[:：]` → `[::]`)。
  2. 切割不看括號,把「Breakazine 創作小組 (彼、桀、onki、gi)」拆成四個 person。
     新增 `split_delims()` 做括號感知切割;括號不成對時印警告並保守退回直接切割。
  **兩處分隔符與括號一律改以 PHP `\u{}` escape 書寫**(純 ASCII,不會再退化)。

- `tools/merge_duplicate_books.php:53` 同一個全形分號退化,一併補回。

### 影響數字(皆回查資料庫/線上 API 確認,非工具自印)

- 分類修正 **20 本**:7 本被錯誤覆蓋汙染的已回到正確分類、13 本該覆蓋而未覆蓋的已生效。
- apply 重跑後 `合併書強制改 primary:15`;下架 19(教科書 16 + 站方測試資料 3)維持不變。
- 全站分類分布未受影響:文學 210、社會 152、心理 131、青少年家庭 50。

### 教訓

- **dry-run 報表一直在說謊**:`$primary = $mapped[0]` 從一開始就把覆蓋目標算進分布統計,
  不管後面有沒有真的寫進資料庫 —— 所以 9/5 跑 dry-run 看到的是「覆蓋已生效」的樣子。
  又一個「不要拿工具自印的數字當證據」的實例。
- **抄寫型 override 表需要防呆**:apply 應比對 pid 對到的書名與表上書名,不符就報警而非靜默覆蓋。
- 含全形標點的 regex 一律以 `\u{}` escape 書寫,並在發版前 hexdump 驗位元組。

---

## [1.12.0] - 2026-09-05 —— 新增第十六個來源:突破機構(香港,海外第二家)

香港突破機構(Breakthrough,1973 創立的青少年文化機構)/tc/book/,PHP 自建站,HKD,繁體。
**全站書籍 583 種**,是站上最小的一家。海外第一批第 2 站。

### 新增

- `crawler/btproduct_crawler.py`:清單、商品頁、封面、對帳一支到底。
- `database/migrations/2026-09-05_btproduct_category_map.sql`:
  `btproduct_category_map` 43 列(cat 主題 21 + ser 系列 22)
  + **`btproduct_book_override` 19 列**(單書分類覆蓋,新機制)。
- `tools/apply_btproduct_categories.php`:對映吃兩軸 + 單書覆蓋。
- `new_arrivals.py` 加 `collect_btproduct()`;`daily_new.sh` 加 btproduct(**週三 --full-scan 對帳**)。

### ★★ 權威清單是「空關鍵字查詢」

`product_list.php?product_key=`(關鍵字留空)走完分頁 = 全站 583 本。
第二本帳 `rss_book.php?lang=tc` 也是 583,兩本互相獨立卻一致。
而 cat + ser 兩軸聯集只有 **575,單向漏 8 本**(沒掛任何分類的孤兒書)——
靠走訪分類永遠抓不到,而且 log 全綠,正是基道七月漏 22.8% 的同一形狀。
本站**沒有 sitemap.xml**,所以「權威清單 vs cat/ser 聯集」是唯一的自我檢查,已內建為 `--reconcile`。

### ★★ 分頁超界會「篩選失效」,不是回空頁

分頁參數是 `page_num`(page/p/offset/start 全部靜默無效),每頁 **21 筆**(不是 20)。
超界時**整個 cat 篩選失效,退化成全站最新書籍 21 筆,照樣標「第1頁」、照樣帶「下一頁」**。
用「滿 21 筆就續抓」判斷會無限迴圈 + 把別類的書灌進這一類。
終止條件雙保險:①有「下一頁」才續抓 ②回來的「第N頁」標記須等於請求頁碼。

### 其他站方特性

- 商品頁是**兩欄表格**,label 格內只有「書名 :」值在下一格 → 一律走 td 配對,行尾式 regex 會全抓到空字串。
- 分類與系列是**多值**(`,` 分隔),已拆為多筆;分類碼用平台數字 id,系列前綴 `S`。
- ISBN 欄格式至少四種(含 ISBN10 與產品編號式斷字),**一律驗檢查碼**,驗不過只存證不寫號(4 本)。
- 書名混有庫存標記「(斷貨)(斷版)(少量)(極少)」共 72 本,**不清洗書名**,另記 `availability`。
- 站方測試資料(書名純數字)3 本寫入 `data/btproduct_suspect.tsv` 並下架,不靜默丟棄。
- 封面走 `/get_photo/?i=…&l=1000&m=w`(實測可取大圖)。

### ★ 第一個沒有線上購書的來源

商品頁無購物車(`buy.php` 只是批發聯絡資訊)。熊哥裁示:不產生購書連結,
商品頁網址以一般連結放在書籍資訊區 → `import.php` 新增 `NO_BUY_SOURCES`,
對這類來源寫 `links.link_type='official'` 而非 `'buy'`,
**並同步排除 `books.buy_links` 平面欄位** —— 只改 `links` 不夠,
`api/index.php` 的購書彙整是兩邊聯集,漏掉平面欄位仍會長出假的購書按鈕。
浸信會(bappress)、麥種(akow)沿用;海外共通決議 B 項(無購書連結的說明文字)因此不需要了。

### 資料

- 匯入:讀 583 → **新書 79、跨站合併 504**;無效 0、跳過 0、無欄位溢位。
- 合併明細:**ISBN 命中 498、模糊 6**(模糊比對 6 筆全部正確)。
  → 原本擔心 72 本庫存標記會害跨站合併失敗,實測 ISBN 命中率 85%,fuzzy 幾乎沒被用到,**不動比對邏輯**。
- 分類:單書覆蓋命中 19、分類完全靠系列軸 15、仍無對映 16、**下架 19**
  (btproduct-only 教科書 16 + 測試資料 3;跨站合併的不下架,`is_published` 在作品層)。
- primary 分布(上架 564):文學 291、社會 74、門徒造就 69、青少年家庭 38、心理 27、
  綜合其他 23、見證 13、聖經研究 10、教會復興 9…
- 封面轉存 R2:**560 / 564 = 99.3%**(4 本因同書另有基道失效封面排在前面而卡住,歸 1217982001242514)。
- 連結型別:**official 583、buy 0**。

---

## [1.11.1] - 2026-09-04 —— 基道分類對照併入每日流程,修掉三個「靜默漏抓」

站台功能無異動;本版全部是排程與爬蟲的可靠性修補。起因是基道新書分類被關鍵字亂猜
(CR306《離散激宕．站穩向前:香港教會研究2024》被歸到「青少年家庭」)。

### 新增

- `crawler/logos_cat_refresh.sh`:基道官網分類對照重爬的排程包裝。`python3 -u`、
  `timeout -s INT 21600`(6 小時,用 SIGINT 才會保存進度)、`flock -n` 單一實例鎖、
  逾時在 log 直接印補跑指令。cron 排**週二 22:00**(避開週一天道 --full-scan 與每日 06:30)。
- `crawler/daily_new.sh` 的 apply_map 加入基道 `apply_logos_categories.php`(12 → 13 站)。
- `logos_categories.py` 新增 `--resume`(繞過快取但保留進度)、`--max-age DAYS`(預設 7,
  無時間戳的舊格式進度一律重抓)、`--only` 可指定完整子分類路徑;進度每類記 `fetched_at`。

### 修正(都是「log 全綠但資料短少」那一類)

- **偶發空清單頁靜默吃掉一整頁**:站方會回「有『找到 N 項』但零商品」的頁面,
  `is_valid_list_page()` 認得 total 就不重抓 → 一次少 20 筆。改為 0 碼時先強制重抓該頁一次。
  實測:其他/期刊／主日學教材 713/733 → **733/733**;教會事工/差傳／佈道 670/690 → **690/690**。
  (兩次重跑觸發的是不同頁,證實是隨機而非特定壞頁。)
- **空分類被誤判為抓取失敗**:`bool(extract_total(...))` 對「找到 0 項」是 falsy。
  以瀏覽器讀選單複核:「童書」在站方選單裡存在但站方自己回 0 項,是空分類不是失敗。
- **nohup/cron 下 log 空白**:Python 對重導向 stdout 的塊緩衝讓進度訊息卡到程式結束才吐,
  一度誤判重爬卡死。程式改行緩衝,`daily_new.sh` 的 `new_arrivals.py` 也改 `python3 -u`。
- 清單頁重試上限降為 2(原本 5 次×60 秒退避,單頁最壞 15 分鐘);force 時不再重複抓第二次。
- 空頁、提早結束、每類涵蓋率不足 98% 都會出聲。

### 新增(對帳與補抓)

- `tools/reconcile_logos_codes.php`:拿站方分類清單的權威商品碼比對資料庫,三方對帳
  (站方有 DB 沒有 / DB 有站方沒有 / 兩邊都有),產出 TSV 與待補抓商品碼清單。
- `crawler/recover_logos.py`:依商品碼清單補抓,共用 `logos_crawler.parse_product`,
  可續跑,結尾強制印出 import 指令(手動跑爬蟲後忘了匯入 = 書靜默消失,8/28 踩過)。

### 資料

- 對照檔重建:64 類、**29,725 個商品碼**。
- **首次對帳發現漏抓 7,801 本**:資料庫 22,950 ÷ 站方 29,725 = **77.2%**,正好對上
  8/28 量到的「涵蓋率 77.8%」—— 那次只修了每日新品路徑(改 `sort=Code` 唯一鍵),
  七月全站建檔用的年份錨定清單從未回頭補,這是那個 bug 的欠帳。
- 補抓 7,791 本(10 本解析不到書名,已寫入 `data/logos_parse_failed.tsv`),
  匯入後**新書 5,836、跨站合併 1,955**。
- apply 對照到書 21,429 → **29,128 本**(logos-only 21,814、跨站合併 7,314),多分類 4,928。
- **未對照商品碼 8,236 → 79**(10 個解析失敗 + 69 個非書品項),降 99%。
- classify 待處理 0 本 —— 新書分類全部由官網對映就位,沒有一本落到關鍵字猜測。

## [1.11.0] - 2026-09-02 —— 新增第十五個來源:天道書樓(香港,海外第一家)

海外第一批五站的第 1 站。香港環球天道機構,OpenCart,HKD 定價,繁體。來源代碼 `tiendao`。

### 新增

- **天道書樓 1,233 件全站收錄**:新書 389 本、與既有書合併 844 本(合併率 68.5%,
  台灣書房已代理大量港書)、非書(禮品/影音/單張小冊)162 本由對映表下架。
- `crawler/tiendao_crawler.py` OpenCart 爬蟲。清單頁 `&limit=100`、超界回空頁故以
  「空頁即停」;導覽選單 95 個分類(sitemap 只有 86,以導覽為準),頂層有捷徑重複掛載、
  父類不含子類商品,故各類加總 5,734 含重複,**不是全站量**,須以 product_id 去重。
- `crawler/tiendao_isbn.py` **ISBN 三段式判定與 language 正規化的單一實作**,
  爬蟲與離線修正工具共用,避免兩套邏輯漂移。
- `crawler/verify_tiendao.py` / `diag_tiendao.py` / `fix_tiendao_isbn.py`
  對帳、定點診斷、離線修正三支工具。
- `database/migrations/2026-09-01_tiendao_category_map.sql` 95 筆對映
  (21 筆下架、37 筆僅存證);`tools/apply_tiendao_categories.php`。
- 每日新品接 `path=105`「最新出版」快路徑,偵測到新 pid 才走全分類取主題歸屬;
  **每週一改走 `--full-scan` 全分類對帳**(105 是站方手動維護的推薦位,
  離線檢定顯示全站出版日最新 30 本 100% 在內、但最新 60 本僅 88.3%,
  單靠它會永久漏掉「上架日新、出版日舊」的書)。
- `tools/import.php` 幣別改為 `SOURCE_CURRENCY` 對映表(爬蟲值優先、表當 fallback),
  移除只認 `logos=HKD` 的硬編碼三元式;購書平台名稱漏登由靜默產生空標題鈕改為當場中止。

### 修復

- **`tiendao_crawler` 的 ISBN 判定只檢格式不驗檢查碼**,導致 63 筆錯號被採用。
  根因是站方把舊書 ISBN10 機械加上 `978` 前綴卻沒重算檢查碼。改為三段式:
  有效 ISBN13 直採 / 有效 ISBN10 標準轉換 / 去 978 後為有效 ISBN10 則還原檢查碼
  (ISBN10 的 mod-11 保證前 9 碼正確,故還原是確定性的);兩欄各自驗證通過但答案
  不同則標 conflict 不寫號。修正後檢查碼不合 63 → **0**,救回 67 筆。
- **福音單張 TGP001-031 的 ISBN 與天註書逐一撞號**(站方在 ISBN 欄貼了一串連號)。
  若照原值匯入,`import.php` 會把 HK$16 的單張與 HK$160 的天註書併成同一個 Work,
  而流程是 import → apply,下架發生在合併之後、事後拆不開。改為匯入前清空並存證。
- `classify_categories.php:244`/`:299` 的 `echo "已處理 $done…"` —— 「…」(U+2026)
  位元組 `E2 80 A6` 全落在 PHP 變數名允許的 `\x80-\xff`,PHP 把 `$done…` 整個當成
  變數名 → Undefined variable、進度數字印不出來。改為 `{$done}`。
- `classify_categories.php:209` 的 `--orphans` 沒有專屬進度標籤,落到 else 分支印出
  「(僅未分類)」,與實際 WHERE(無 campus/logos 存證的**全部**上架書)不符。已改為印實際語意。
- `tools/covers_to_r2.php` 新增 `encode_url_path()`:只編 path 段、query 原樣、
  已編碼過的不再編(雙重編碼會把 `%E9` 變 `%25E9` 取回 404)。

### 已知待處理

- ISBN 仍無法驗證者 6 筆、兩欄衝突 1 筆(pid 501 賽氏簡明註釋,候選差在 978/979 前綴),
  已存 `extra.isbn_invalid` / `isbn_conflict`,清單交內容專案人工核對。
- 站內同 ISBN 保留 2 組,經查證均為**正確合併**(耶利米書註釋改版換名、走出黑洞補副標新版)。

---

## [1.10.1] - 2026-08-29 —— 修復:基道每日新書靜默失效、商品頁欄位從未解析

修 bug 與資料修正,無新功能、無新來源。起因是熊哥在基道站看到一本未收錄的新書
(CR306《離散激宕．站穩向前:香港教會研究2024》),追下去挖出四層問題。

### 修復

- **基道每日新書自 cron 上線起靜默失效約六週**。`new_arrivals.collect_logos()` 抓列表頁
  未帶 `force`,`common.polite_fetch` 命中磁碟快取直接回傳 → 每天讀同一份第 1 頁快照 →
  書碼全在 `writer.seen` → 早停 → 天天回報「無新書」而 log 全綠。
  其餘十二站的 collector 都有 `force=True`,只有基道漏掉。
  同款陷阱第二處:`logos_categories.py` 的 `--refresh` 只清進度檔不清頁面快取,一併修正。
- **早停對基道本來就不成立**。站方按「出版日期」而非上架日期倒序,新上架的舊書會落在
  清單深處(實測第 197 頁仍有首見的書)→ 改為**全掃列表不早停**;新增 `--min-pages` 省時模式。
- **分頁排序鍵並列造成 22% 資料從不顯示**。`sort=FirstPublishDate` 大量同日期,ASP 以 offset
  取頁時並列群組順序任意 → 相鄰頁互相重複。離線對帳:3,934 格 = 去重 3,061 + 重複 873(差 0)。
  → 改用唯一鍵 `sort=Code`,涵蓋率 **77.8% → 99.5%**、重複歸零。
  另加「整趟掃完後補抓失敗頁」與涵蓋率告警。
- **基道商品頁欄位從建站以來一次都沒解析到**。產品資訊由 `<script>` 的 `document.write`
  動態寫出,BeautifulSoup 不執行 JS,`ISBN：`/`出版日期：`/`頁數：` 等正則全部落空。
  → 新增 `logos_crawler.parse_info_script()` 直接對原始 HTML 抽鍵值對。

### 資料修正(基道 22,855 筆)

| 欄位 | 前 | 後 |
|---|---|---|
| publish_date 為 NULL | 約 22,900 | **78** |
| ISBN 覆蓋率 | 62.1% | **93.9%** |

另補回 page_count 21,351、dimensions 17,882、weight 13,359、translators_raw 9,616;
identifiers 21,179 列;補收 8/28-29 漏掉的新書 90 本(含 CR306)。

### 新增工具

- `crawler/reparse_logos.py` — 離線重解析(不發網路請求,只讀商品頁快取),只補空欄位
- `tools/backfill_logos_fields.php` — 把補回的欄位寫進資料庫,全走 `COALESCE` 只補空、冪等;
  **刻意不做合併**,只列出撞號清單供複核
- `tools/lib_isbn.php` — ISBN 正規化共用檔(`function_exists` 包住,未動 import.php)
- `crawler/logos_coverage.py` — 離線對帳分頁涵蓋率(讀快取,不發請求)

### 陷阱與教訓

- **★日期未補零會被 `parse_date()` 毀掉**:基道顯示「2026-7-15」,`import.php` 的
  `parse_date()` 先刪非數字再切 → `2026715`(7 碼)→ 月份變成 **71**。
  已加 `logos_crawler.norm_date()` 在來源端補零。
  **`parse_date()` 這個弱點對其他來源仍在,尚未修**(改它會動到十三站)。
- **「無新書」不等於「沒問題」**。靠快取的爬蟲,列表頁一律 `force`;
  告警要含「連續 N 天零新書」這類靜默指標,只看錯誤永遠抓不到。
- **接新來源前先確認站方排序依據**(上架日期 vs 出版日期)**與排序鍵是否唯一**。
  排序鍵有並列 + offset 分頁 = 靜默漏資料,對帳之前完全看不出來。
- **★不要拿工具自印的數字當證據**。回填工具兩個計數器都誤報,兩次都是查資料庫才知道真相:
  `rowCount()` 對 `INSERT IGNORE` 在本專案 PDO 設定下一律回 0(報「新增 0 列」、實際 21,179 列);
  `extra 補 spec_all` 報 113 本、實際 29,346 本(**此項原因未查明,誠實記錄**)。
  往後批次工具的統計,結尾一律直接查 DB 對帳。
- **PHP 全形字元陷阱再現**:`"已處理 $done…"` —— PHP 識別字允許 0x80-0xFF,全形刪節號
  被吃進變數名。變數插值一律 `{$var}`。(微讀書城那次已記過,仍再犯一次。)
- **驗證解析正確性的好方法**:拿 14,196 筆「商品碼本身就是 ISBN13」當獨立對照組,
  比對新解析器抓到的 ISBN 是否等於商品碼 → 一致率 97.88%。

### 已知待辦(已開工單)

- master jsonl 與資料庫無對帳機制:手動跑爬蟲未跑 import 會靜默吃掉整批書(1217967706140716)
- 補回 ISBN 後浮現 2,344 組 ISBN 撞號,合併另議
- 139 筆「商品碼 ISBN ≠ 頁面 ISBN」待人工複核(頁面值保留在 `extra.spec_all`)
- 基道官方分類未併入 `daily_new.sh` 的 apply_map,新書仍靠關鍵字猜(1216651317073747)
- `covers_to_r2` 積壓 589 筆失敗(1217982001242514)

---

## [1.10.0] - 2026-08-27 —— 新增書目來源:台灣教會公報社(buy.pctpress.org)

### 上線實績(8/27)
- Store API 走訪 **4,531 件**全數入檔(46 頁,抓取失敗 0)
- 匯入:新書 2,279、跨站合併 2,252(**ISBN 命中 2,129 = 94.7%** / 模糊 113 / 同檔 7)、版本 4,531
- apply:非書與促銷品下架 **1,150**;classify 補完未分類 → 未分類歸零
- 封面轉 R2 2,136 張(1 張失敗:中文檔名 `上主的家庭.jpg` HTTP 無回應,重跑會再試)
- 站上新增最大的一塊:台灣教會史料、台文/白話字出版品、主日學教材、香港代理書(基督教文藝、道風、天道、麥種)

### 新增
- 教會公報社爬蟲 `crawler/pctpress_crawler.py`:**第一個 WooCommerce 來源**(WordPress 6.9.4 + WooCommerce 10.8.1 + Enfold)。**走公開 Store API**(`/wp-json/wc/store/v1/products`、`/products/categories`)——商品 JSON 自帶 categories(一書多分類,不必逐分類走訪)、分類 API 自帶 count(對帳零猜測)、`sku`/`prices`/`images` 結構化;`description` 是標籤行(定價/作者/ISBN/出版日期)。全量只要幾分鐘,是目前十四站中最乾淨的來源
- **對映表由程式產生**:`pctpress_crawler.py --emit-map-sql` 依內建 `CAT_MAP`(129 筆)輸出 migration SQL,並把「站方新增而未對映」的分類列在檔尾 → 不必手打 129 列 id,日後站方加分類也會自動被抓出來
- 雙軌分類:`pctpress_category_map`(129 列 = 站台分類數,未對映 0)+ `tools/apply_pctpress_categories.php`
- 台語/客語/原民語出版品自動標 `language`(nan/hak/map),依分類 slug 或書名判斷——這是本站獨有、其他十三站沒有的一塊
- 每日新品:`new_arrivals.py --source pctpress`(Store API 取「書籍NEW」分類,一次就有完整欄位)+ `daily_new.sh` 十四站

### 變更
- `tools/import.php`、`api/index.php`(購書平台「教會公報社」排序 14)、`tools/covers_to_r2.php` 白名單加 pctpress

### 陷阱與教訓
- **父分類的 count 含子孫商品**,而商品只列「實際指派」的分類 → 父分類「抓到 < 站方」是正常的,對帳只能看葉分類。報表已分開統計「葉分類不符」,那個數字才要為零
- **★中文 slug 截斷會撞碼**:兩個不同分類同名「生命教育教材」,percent-encoded slug 截 40 字後完全相同,導致 43+8 兩類被併成 51 → **分類代碼改用 WooCommerce 分類 id(數字)**,slug 只留給人讀
- **抽樣偏差二度重演**:probe 抽樣預設取最新上架,前八件全是月曆與畫框,ISBN 只有 2/8,差點又誤判「這站沒 ISBN」。改成固定從「書籍」分類抽樣後是 5/8,全站實際 ISBN 命中 94.7%。**已把「抽樣抽主題大類」寫進 probe 程式,不再只靠記憶**
- 站方用「不提供」當佔位值(formatted_dimensions/weight),不可當有值;描述含 HTML 實體(`&#215;`)要 unescape;繪本用「文:/圖:」而非「作者:」;ISBN 標籤也可能寫成「國際條碼」
- **部署順序踩坑**:apply 工具漏傳主機,匯入後直接跑 classify,導致 1,150 件非書(紅包袋/春聯/程序單/月曆/CD)一度上架 → 補傳後 apply 修正。教訓:**FTP 對照表要逐項確認,匯入前先 `ls -l` 驗檔案在不在**

---

## [1.9.0] - 2026-08-25 —— 新增書目來源:臺灣福音書房(www.twgbr.org.tw)

### 上線實績(8/25)
- 走訪 51 個分類 → 不重複商品 **1,661 件**全數入檔(抓取失敗 0、非商品頁 0);分類件數與站方頁面逐一吻合
- 匯入:新書 1,455、跨站合併 206(ISBN 命中 112 / 模糊比對 65 / 同檔內重複 17)、版本 1,661
- apply 1,629 本:多分類 114、**非書與外文下架 415**、無主題分類 388 交 classify;未分類歸零
- primary 分布:門徒造就 555 / 聖經 306 / 見證 193 / 兒童教材 124 / 福音 50 / 詩本樂譜 13
- 封面轉 R2 1,042 張

### 新增
- 福音書房爬蟲 `crawler/twgbr_crawler.py`:**第一個 Shopline 來源**(TWD、繁體),網址走 locale 前綴 `/zh-hant/`,分類頁 SSR 可解析且 `?limit=72` 生效
- 站台三陷阱(寫入爬蟲檔頭):①**sitemap 不是權威清單**(索引檔三分片,zh-hant 分片只有約 30 個 products,全站 1,661 件根本沒進去)→ 清單走分類聯集;②**超界頁是空頁 + 文案「抱歉,這個商品類別沒有相關商品」**(不是 404、也不像真哪噠夾回末頁);③**中文 handle 編碼不對時站方回首頁且 HTTP 200** → 每頁以 og:type/JSON-LD/商品區塊三個訊號驗「真的是商品頁」
- **假商品格自動偵測**:每個清單頁固定夾帶 Shopline 樣板連結 `{{item.product_id}}`(連空頁也有)→ 以「超界頁的商品連結集合」當雜訊基準自動扣除,不寫死選擇器。扣除後件數與站方標示完全吻合
- 欄位解析:JSON-LD Product 優先(name/sku/description/offers)+ 頁面 `NT$` 對抓定價/售價;書名前置商品編號切成 `item_no`(含 `E4351-1` 這類英文版編號);簡介原是「著者：X ■ 簡介… ■ 目錄…」一整塊 → 拆成 summary / 目錄(存 extra)/ 著者;規格採集排除頁尾地址與客服電話
- ISBN:8/25 probe3 更正——**本站商品頁其實有 ISBN**(抽樣 8 本中 7 本,檢查碼全通過),故合併走「ISBN 優先、無 ISBN 才模糊比對」;模糊 65 筆逐筆檢視皆為書名與作者完全相同(李常受、倪柝聲、編輯部),無誤併
- 雙軌分類:`twgbr_category_map`(51 列 = 站台分類數)+ `tools/apply_twgbr_categories.php`
- 範圍決議(8/24):**全站抓入存證**,影音/電子/用品由對映表 unpublish;**外文書(英文/日語/其他語言六個分類)抓入但下架**(沿衛理書房)
- 每日新品:`new_arrivals.py --source twgbr`(先走「新品推介」,有新書才補走全部分類取歸屬)+ `daily_new.sh` 十三站

### 變更
- `tools/import.php`:白名單加 twgbr、購書連結標「福音書房」;**分類代碼 cap 20→40**(subjects.code 已加寬,原截斷讓 24 碼 ID handle 對不上對映表)
- `api/index.php`:`BUY_PLATFORM` 加福音書房(排序 13)
- `tools/covers_to_r2.php`:`--source` 白名單加 twgbr
- **`database/migrations/2026-08-25_widen_subjects_code.sql`**:`subjects.code` 20→40。福音書房「精選商品」的 handle 是 24 碼 ID,原欄寬會在匯入時炸 `1406 Data too long`——**這次在匯入前的「最長欄位值檢查」就攔到,沒有中斷匯入**(真哪噠 8/23 的教訓生效)
- 版號:本版取 v1.9.0(教會公報社因站方 robots.txt 全站禁止抓取而暫停,不占版號)

### 教訓
- **抽樣要抽對地方**:第一輪抽樣抽到「新品推介」(半年度訓練綱要、晨興聖言等內部出版品,本來就沒書號),誤判成「這站沒有 ISBN」,連合併策略都因此定錯;改抽一般書籍大類後才看到真相。probe 的抽樣分類要挑主題大類,不要挑促銷彙整

---

## [1.8.0] - 2026-08-23 —— 新增書目來源:真哪噠買書(MEZU)網(www.mezu.com.tw)

### 上線實績(8/23)
- 走訪 10,027 件全數入檔(略過 0)→ 匯入版本 10,027(1 筆重複網址去重)→ 新書 4,859(上架 4,633、非書下架 226)、跨站合併 5,167(ISBN 命中 2,829 / 模糊 2,325 / 同檔 4)
- apply 8,903 本:多分類 1,262、無主題分類 641 交 classify;classify 再處理 895 本(關鍵字 894、落入綜合其他 129=14.4%、非書下架 1)。**未分類歸零**
- primary 分布:靈修 4,349 / 神學 1,441 / 門徒造就 539 / 見證 390 / 福音 377 / 青少年家庭 347 / 健康 317 / 聖經 256 / 兒童教材 183 / 詩本樂譜 60 / 社會 3
- **ISBN 來源實績(驗證 8/23 兜底設計)**:handle 1,765 / 描述標籤 1,705 / 條碼欄 119 / 描述裸掃 75 = 3,664 本;三種兜底貢獻 1,959 本(佔 53%)。最大標籤組合 `[作者,譯者,出版社]` 1,937 件完全沒有 ISBN,全靠 handle 救回
- 封面轉 R2 4,440 張
- 8/23 決議:站方最大萬用類「生命造就」(3,978 件)對映**靈修**而非門徒造就(全歸門徒造就會讓該類暴增六成)

### 新增
- 真哪噠爬蟲 `crawler/mezu_crawler.py`:EasyStore 商城(TWD、繁體,浸信會特約書店兼營代編代印)。**站方無任何 JSON API**(`/products.json`、`?format=json` 皆回 HTML 首頁),改以 **`sitemap_products.xml`(34 分片 = 10,027 件)當權威全站清單**,119 個 collection 清單只負責蒐集分類歸屬(一書多分類)→ 站方改選單也不會漏抓(其「潮牌禮品」4 個子選單連結已 404)
- 站台四陷阱(寫入爬蟲檔頭與 `crawler/README.md`):①**超出末頁回傳末頁內容且 HTTP 200**(各款聖經 5 頁 240 件,`page=99` 仍回第 5 頁那 40 件)→ 停止條件改為「不足 50 件或本頁與前頁 handle 集合相同」;②分頁列只是「當前頁 ±5」的視窗,看不出總頁數;③**404 頁面仍含 4 個推薦商品連結**→ 每個網址都要驗 HTTP 狀態;④商品描述是 **Froala 富文本自由文字**,同欄位多種寫法(「出版社:」vs「出 版 商」+`&nbsp;`)
- 範圍決議(8/22):**全站 10,027 件抓入存證**,非書(喜樂影音/哪噠禮品/潮牌禮品/客製化月曆/月桌曆)由 `mezu_category_map` unpublish 下架(任一命中即下架,僅 mezu-only 書)
- 欄位決議(8/22):**原文優先、解析留待後續**——描述原文整段存 `extra.desc_raw`、通用「標籤→值」採集存 `extra.spec_all`(供事後統計標籤分布再決定對映),只有白名單欄位(ISBN/EAN/出版社/作者/譯者/出版日期/頁數/尺寸/重量/系列/語文/裝訂)入平面欄
- 分類決議(8/22):只有站方 **17 個主題分類**參與站內分類;出版社/總代理(約 70 個)與促銷彙整僅存證不歸類,出版社分類另作出版社欄位佐證(apply 工具只報表不寫入)
- 雙軌分類:`mezu_category_map`(119 列,與站台分類 100% 對齊)+ `tools/apply_mezu_categories.php`
- **ISBN 多來源兜底(8/23 probe 後補強)**:站方描述只有約 17% 有 ISBN 標籤,但 **handle 本身就是 ISBN 的有 1,937 件**(ISBN13 1,491、ISBN10 446;檢查碼實測 1,489/1,491 與 427/446 通過)→ 來源優先序「標籤 → 條碼欄(含「電腦條碼」)→ 描述裸掃 → handle」,後兩者**嚴驗檢查碼**、裸掃要求整段只有一個 ISBN(叢書列表會列別本書的 ISBN),寧缺勿錯;來源記於 `isbn_from` 供稽核。handle 像店內貨號者存 `item_no`(排除英文書名 slug),價格去小數尾零,`spec_all` 過濾目錄行與單字鍵,複合值(「頁數開本 尺寸:… 頁數:…」)再撈尺寸/頁數/重量
- 每日新品:`new_arrivals.py --source mezu`(先走「新品上架/注目優惠」約 8 頁;有新品才補走 119 個分類取歸屬)+ `daily_new.sh` 十一站(含九套 apply)
- `deploy/mezu-runbook.md`:上線步驟、FTP 上傳對照表、驗收 SQL、待覆核清單

### 變更
- `tools/import.php`:白名單加 mezu;購書連結標「真哪噠」
- `api/index.php`:`BUY_PLATFORM_LABELS`/`ORDER` 加真哪噠(排序 12)
- `tools/covers_to_r2.php`:`--source` 白名單加 mezu
- **`database/migrations/2026-08-23_widen_source_url.sql`**:`editions.source_url` 500→1000、`links.url` 700→1000。真哪噠中文 handle percent-encoding 後每個中文字佔 9 字元,最長網址 540 字元(全站僅 1 筆超過 500)撞上 `1406 Data too long`,匯入中途中斷;兩欄皆無索引,加寬零風險。**教訓:新來源 probe 階段就要量欄位長度上限**
- 版號規劃調整:M1-B 進階搜尋改用 **v1.9.0**(原規劃 v1.8.0)

---

## [1.7.0] - 2026-08-21 —— 新增書目來源:宇宙光全人關懷機構(bookstore.cosmiccare.org)

### 新增
- 宇宙光爬蟲 `crawler/cosmiccare_crawler.py`:自建 SSR 商城(ASP.NET MVC 系,TWD、繁體);清單 `/Product/List?Category=&Tag=&page=N`(每頁 16、末頁由 `>>` 宣告)、商品 `/Product/Detail/{商品代碼}`;書名取 `h2.product-title`(本站無 h1)、規格逐欄 `.detailsp`(掃全頁——尺寸/重量/頁數/裝訂在頁籤區之後)、內容頁籤以 `h3.tabcont-title` 取名(頁籤列 4 項但 pane 有 5 個,不可索引對位)、`og:image` 封面
- 範圍決議(8/21):**全站抓入存證**(1,671 件:書籍約 1,419、繪本 50、雜誌 120、影音 23、禮品 59),非書(影音/禮品/雜誌訂閱/海外運費)由對映表下架;代銷他社書全收(同 ISBN 自動跨站合併)
- 雜誌決議(8/21):《宇宙光雜誌》約 120 期收錄,新增站內分類**「期刊雜誌」**(categories code='T');該站 ISBN 欄放的是 ISSN 條碼(977…),爬蟲不會誤判為 ISBN13,不會與書籍誤合併
- 分類決議(8/21):作者系列 Tag(林治平/黃小石/魏外揚/諾曼．萊特/張德健長老作品)與★福利書**不參與分類**,`internal_name=NULL` 僅存證,分類改由其他主題 Tag 決定
- 雙軌分類:`cosmiccare_category_map`(51 列)+ `tools/apply_cosmiccare_categories.php`;對映表與爬蟲走訪清單 100% 對齊(零未對映)
- 每日新品:`new_arrivals.py --source cosmiccare`(先走 6 個大類彙整約 107 頁;有新品才補走 45 個 Tag 取分類歸屬)+ `daily_new.sh` 十站(含八套 apply)
- `tools/import.php` dry-run 新增**合併明細**:`ISBN 命中 / 模糊比對 / 同檔內重複` 三分,並列出最多 30 筆模糊配對供人眼核對;重用 import 自身比對邏輯,落實「合併率偏高先拆再匯」的慣例(宇宙光 77% 合併率:ISBN 1,158、模糊 118、同檔 6,零誤併)
- `tools/notify_discord.py`:Discord 版本公告的 Python 版(只用標準函式庫,無 PHP 環境如 Windows 本機也能跑),與 PHP 版同一份 `release-notes/vX.Y.Z.md` 文案、同樣的切則與 allowed_mentions 規則;webhook 依序取自環境變數 `DISCORD_WEBHOOK_URL`、`--webhook-file`、`config/app.local.php`

### 變更
- `tools/import.php`:白名單加 cosmiccare;購書連結標「宇宙光」
- `api/index.php`:`BUY_PLATFORM_LABELS`/`ORDER` 加宇宙光(排序 11)
- `tools/covers_to_r2.php`:`--source` 白名單加 cosmiccare
- 版號規劃調整:M1-B 進階搜尋改用 **v1.8.0**(原規劃 v1.7.0)

### 已知陷阱(寫進爬蟲註解)
- 清單頁側欄「熱門排行 TOP」與 Tag 頁頂端兩格「焦點」(`div.product.topsection`)都是商品連結且每頁重複 → 選擇器必須是 `div.product:not(.topsection)`
- 書籍 Tag「真實故事」的站方 Tag 值**開頭有一個半形空格**,少一格會 0 件(0 件分類不會印 log)

---

## [1.6.0] - 2026-08-21 —— 新增書目來源:道聲(taosheng.com.tw)、橄欖華宣(cclm.com.tw)

### 新增
- 道聲爬蟲 `crawler/taosheng_crawler.py`:Cyberbiz 商城(與格子外面同平台,TWD、繁體),全站入口 `/collections/all`(1,637 件);規格表格式異於格子外面(裝訂/頁數/規格/出版社/ISBN/出版日期/商品語言),沿用「規格欄位命中 ≥2」內容特徵辨識(實測 16/20);tags 可辨非書
- 橄欖華宣爬蟲 `crawler/cclm_crawler.py`:自建 SSR 商城(OpenCart 系,TWD、繁體);清單 `/{中文分類}?page=N`(每頁 15、id 遞減=新→舊,增量可整頁已見即停)、商品頁 `#additionalinformation` 規格(標籤與值被 inline 拆行 → 標籤字樣切割並切掉退貨條款)、`#description` 簡介、`.new-price`/`.old-price`、`og:image` 封面
- 範圍決議(8/19):道聲**全站抓入**、非書(影音/月曆/刮刮卡/桌遊/禮品/福音機)由對映表下架,代銷他社書全收(同 ISBN 自動跨站合併);橄欖華宣沿以琳「只抓書籍+聖經」——書籍全枝 + 聖經全枝(實抓 2,261 件;偵察推估的 4,400 是以「最大分頁 × 每頁 15」估算,實際多數頁不滿 15 件),文創/客製印刷/節期不抓,聖經周邊抓入但下架
- 雙軌分類:`taosheng_category_map`(67 列)+ `tools/apply_taosheng_categories.php`、`cclm_category_map`(100 列)+ `tools/apply_cclm_categories.php`;兩表皆與爬蟲走訪清單 100% 對齊(零未對映)
- 每日新品:`new_arrivals.py --source taosheng|cclm` + `daily_new.sh` 九站(含兩套 apply)
- 版本公告工具 `tools/notify_discord.php`:把 `release-notes/vX.Y.Z.md`(寫給一般使用者的更新說明,與 CHANGELOG 分工)發佈到 Discord webhook;超過 2000 字自動依段落切則、`allowed_mentions` 關閉避免誤 @everyone;webhook URL 放 `config/app.local.php` 的 `discord.webhook_url`(不進 git)

### 修正
- `cclm_crawler.py` 分頁走訪提前中斷(8/21):原「首次空頁/無新項即停」使「書籍」只走到第 3 頁,全站僅抓 1,595 件。cclm 分頁序列布滿長度不定的空洞頁(page 120/150 空,但 200/250/294 仍有商品),改以 `max_page_hint()` 取分頁列宣告的末頁為邊界、空洞頁略過續走,另加 `PAGE_MARGIN = 6` 滾動延伸 → 2,261 件(「全部書籍」42 → 2,169)
- `cclm_crawler.py` 增量模式空洞頁誤判:`all(p in stop_on_seen for p in got)` 對空集合回 True,加 `got and` 保護
- `cclm_crawler.py` + `cclm_category_map`:`聖經 > 註釋研讀` 網址由單段 `/注釋`(404)修正為兩段式 `/注釋/研讀`,對映表 code 同步 `注釋` → `研讀`

### 變更
- `tools/import.php`:白名單加 taosheng、cclm;購書連結標「道聲」「橄欖華宣」
- `api/index.php`:BUY_PLATFORM 加 taosheng=9(道聲)、cclm=10(橄欖華宣)
- `tools/covers_to_r2.php`:--source 白名單加 taosheng、cclm
- 首頁 footer 版號 v1.6;about.html 收錄書房清單加入道聲、橄欖華宣(台灣區)

### 部署
1. Navicat 跑 `database/migrations/2026-08-19_taosheng_category_map.sql` 與 `2026-08-19_cclm_category_map.sql`
2. FTP 上傳程式(見交付對照表)
3. 依 `crawler/README.md` 兩段落執行 probe → 全量 → 匯入 → 套分類 → 封面轉 R2(橄欖華宣清單 759 頁約 30 分鐘,加商品頁全程約 2 小時)
4. 對映表若已建過,`注釋` → `研讀` 改 code 用 `UPDATE cclm_category_map SET cclm_code='研讀' WHERE cclm_code='注釋';`

### 上線實績
- 道聲:抓 1,639 件 → 新書 698 + 跨站合併 941 → apply 1,609 本、非書下架 105、未對映 0 → 封面 595 張 0 失敗
- 橄欖華宣:抓 2,261 件 → 新書 400 + 跨站合併 1,860(其中 1,816 靠 ISBN、約 44 靠模糊比對) → apply 2,252 本、非書下架 5、未對映 0 → 封面 401 張 0 失敗

---

## [1.5.0] - 2026-08-18 —— 新增書目來源:格子外面(osb.com.tw)

### 新增
- 格子外面爬蟲 `crawler/osb_crawler.py`:台灣「格子外面」書房(前程文化),Cyberbiz 商城、TWD、全站繁體(不需 OpenCC)。清單走 `search_products.json` 公開 JSON(每頁 100;`products.json` 分頁失效不可用)、商品走 `/products/{handle}.json`;規格表(原書號/ISBN/出版日期/頁數/尺寸/語言/裝訂/出版社分類)散落 other_descriptions 且區塊語意不固定 → 以「規格欄位命中 ≥2」內容特徵辨識,先逐行比對、不足再退標籤切割;中文 handle 請求時 quote、source_url 存 percent-encoded 正規網址;封面取 photo_urls[].original
- 範圍(8/18 決議,沿以琳「只抓書籍+聖經」):全部書籍(osb,約 1,106 件)+ 聖經三分類(和合本/當代譯本/活頁筆記-聖經)+ ★新書到;文創禮品/前程教材/回頭書不抓,混入非書由對映表 unpublish(任一命中即下架,沿天恩規則)+ classify 關鍵字保底
- 雙軌分類:subjects(scheme='osb', code=collection handle,中文 handle 直接入 code)存證 + `osb_category_map`(62 列,internal_name 可 NULL=僅存證)+ `tools/apply_osb_categories.php`(查表一律 array_key_exists,沿 8/17 教訓);分類歸屬由清單走訪蒐集(書籍類型 43 + 幸福門訓 18 + 前程彙整)
- 每日新品:`new_arrivals.py --source osb`(每日重走全部分類清單約 85 請求,無排序假設,範圍內未見過的 handle 即新品)+ `daily_new.sh` 七站(含 apply_osb_categories 套用)

### 變更
- `tools/import.php`:來源白名單加 osb;購書連結標「格子外面」
- `api/index.php`:BUY_PLATFORM_LABELS/ORDER 加 osb=8(格子外面)
- `tools/covers_to_r2.php`:--source 白名單加 osb
- `about.html`:「資料來源」新增目前收錄書房清單,依地區分組(台灣:校園/以琳/天恩/格子外面;香港:基道 BookFinder;馬來西亞:衛理書房;電子書:微讀書城),名稱含官網連結
- 首頁 footer 版號 v1.5

### 部署
1. Navicat 跑 `database/migrations/2026-08-18_osb_category_map.sql`
2. FTP 上傳程式(osb_crawler.py、new_arrivals.py、daily_new.sh、import.php、apply_osb_categories.php、covers_to_r2.php、api/index.php、index.html)
3. 主機依 `crawler/README.md` 格子外面段落執行 probe → 全量 → 匯入 → 套分類 → 封面轉 R2

---

## [1.4.0] - 2026-08-17 —— 新增書目來源:衛理書房(methodistbookroom.com)

### 新增
- 衛理書房爬蟲 `crawler/methodist_crawler.py`:馬來西亞衛理公會書局,OpenCart 商城、全站 SSR、MYR 計價(本站第一個 MYR 來源)。分類樹由導覽選單動態解析(約 27 頂層 + 150 餘子分類,不寫死);商品分類歸屬由「清單走訪」蒐集(一書多分類,同以琳);商品頁以 route 正規網址抓取避免多網址重複快取;Product SKU 直接當 ISBN13(97x 開頭才認定,禮品為一般條碼不誤收);「详细资料」面板解析 作者/譯者/出版日期/頁數/尺寸/語言/裝訂/出版社原始分類;快取縮圖封面網址改寫回原圖
- 簡體處理沿微讀規則(8/9 決議):主欄位 OpenCC s2tw 轉繁入庫、原文存 extra.hans;is_hans 以「語言」欄位為準(8/12 教訓)
- 範圍(8/17 決議):全站抓入存證;非書(禮品/詩歌CD/桌遊/單張/會員費等)與外文書(英文/馬來文/印尼文,含外文聖經)由對映表下架(任一命中即下架,沿天恩規則)
- 雙軌分類:subjects(scheme='methodist', code=SEO slug 末段截 20 字)存證 + `methodist_category_map`(153 列,internal_name 可 NULL=僅存證)+ `tools/apply_methodist_categories.php`
- 每日新品:new_arrivals.py 新增 collect_methodist(導覽全分類 ?sort=p.date_added&order=DESC 日期倒序增量、無新品即停,8/17 實測排序參數有效);daily_new.sh 併入排程(六站)
- 匯入:import.php 支援 --source=methodist,購書連結「衛理書房」(簡體書標「衛理書房(簡體)」);api/index.php 購書排序 methodist=7;covers_to_r2 --source 支援 methodist + 衛理縮圖網址改寫候選

### 部署
- Navicat 先跑 `database/migrations/2026-08-17_methodist_category_map.sql`(執行前先 `SELECT name FROM categories` 核對表頭註解所列 18 個分類名皆存在)
- FTP 上傳:crawler/methodist_crawler.py、crawler/new_arrivals.py、crawler/daily_new.sh、tools/import.php、tools/apply_methodist_categories.php、tools/covers_to_r2.php、api/index.php、index.html、VERSION
- 主機:`methodist_crawler.py --probe` 貼回確認 → 全量(nohup)→ import(先 --dry-run)→ apply_methodist_categories(先 --dry-run)→ covers_to_r2 --source=methodist;cron 隔日自動跟進

---

## [1.3.0] - 2026-08-09 —— 新增書目來源:微讀書城(wdbook.com)

### 新增
- 微讀書城爬蟲 `crawler/wdbook_crawler.py`:WeDevote 純電子書店(USD),SSR 清單(/store/category/0「所有書籍」,上架新→舊)+ 商品頁 .info-area 欄位;全站約 2,022 件(8/9 決議:含免費電子書與套裝書),快取續跑;全站商品頁無 ISBN
- 簡體書處理(8/9 決議):書名/作者/譯者/出版社/簡介以 OpenCC s2t 轉繁體入主欄位(利跨站模糊合併與前台一致),原始簡體存 extra.hans;書名尾綴「(繁體版)/(簡體版)」去除後入檔(原名存 name_raw)
- 雙軌分類:subjects(scheme='wdbook', code=微讀分類 id)存證 + `wdbook_category_map`(鍵=分類 id;站方分類名稱隨語系浮動不可靠)+ `tools/apply_wdbook_categories.php`
- 每日新品:new_arrivals.py 新增 collect_wdbook(category/0 最新在前、無新品即停;「近期上架」頁為 JS widget 不採用,內容與 category/0 一致);daily_new.sh 併入排程
- 匯入:import.php 支援 --source=wdbook,全站視為電子書、與紙本同書合併(沿 8/6 天恩規則);購書連結「微讀書城」(簡體書標「微讀書城(簡體)」);api/index.php 購書排序 wdbook=6;covers_to_r2 --source 支援 wdbook
- crawler 依賴新增 opencc-python-reimplemented(簡繁轉換;未安裝時全量模式中止並提示)

### 部署
- Navicat 先跑 `database/migrations/2026-08-09_wdbook_category_map.sql`
- FTP 上傳:crawler/wdbook_crawler.py、crawler/new_arrivals.py、crawler/daily_new.sh、crawler/requirements.txt、tools/import.php、tools/apply_wdbook_categories.php、tools/covers_to_r2.php、api/index.php、index.html、VERSION
- 主機:venv `pip install "opencc-python-reimplemented>=0.1.7"` → `wdbook_crawler.py --probe` 貼回確認 → 全量 → import → apply_wdbook_categories → covers_to_r2 --source=wdbook

---

## [1.2.1] - 2026-08-06 —— 天恩爬蟲解析修正(主機 probe 回饋)

### 修正
- 商品頁欄位比對改「標籤與值之間必須有分隔(空白/冒號)」:選單「作者列表」、描述「作者簡介」曾被誤抓成作者
- 頁籤面板不再靠 id 排除描述,改逐面板比對、取欄位命中最多者(描述面板的零星誤中不再蓋過「資訊」面板);無面板頁(試讀冊)退回整頁前先摘除頁首選單/頁尾
- 「裝訂方式」標籤修正(值不再殘留「方式」);電子書編號以 sku(eb 碼)為準,不被商品頁顯示的紙本編號覆蓋(頁面值另存 item_no_page)
- classify_categories.php 非書關鍵字新增「試讀冊/試讀本」:天恩 0 元試讀冊無分類、走關鍵字時一併下架

### 部署
- FTP 上傳 crawler/graceph_crawler.py、tools/classify_categories.php、index.html;主機重跑 --probe 確認後開全量

---

## [1.2.0] - 2026-08-06 —— 新增書目來源:天恩出版社(graceph.com)

### 新增
- 天恩出版社爬蟲 `crawler/graceph_crawler.py`:WooCommerce Store API 商品清單(日期倒序)+ 商品頁「資訊」頁籤書目欄位;全站抓入(約 1,626 件),快取續跑
- 每日新品:`new_arrivals.py --source grace`(Store API 日期倒序、無新品即停)、`daily_new.sh` 加入 grace 與天恩分類套用
- 分類雙軌(沿以琳做法):`subjects(scheme='grace')` 原樣存證 + `grace_category_map` 對映站內分類(migration `2026-08-06_grace_category_map.sql` + `tools/apply_grace_categories.php`)
- 電子書(8/6 決議):照書上架、與紙本同書合併(同名同作者即使 eISBN 不同也併為同一作品的版本);價格記 `media_type='ebook'`,購書連結標示「天恩出版社(電子書)」與紙本並列
- 非書(文創禮品/質選文創好物/專輯有聲/虛擬商品/年度日月曆):全站抓入存證,匯入後由對映表下架(命中任一即下架,留庫可還原)
- API 購書平台常數補 `elim`/`grace`(含電子書),排序:校園→基道→以琳→天恩→天恩電子書

### 部署
- Navicat 跑 `database/migrations/2026-08-06_grace_category_map.sql` → FTP 上傳 6 檔(graceph_crawler.py、new_arrivals.py、daily_new.sh、tools/import.php、tools/apply_grace_categories.php、api/index.php)→ 主機先 `--probe` 驗證解析,再全量抓取+匯入(見 crawler/README.md)

---

## [1.1.2] - 2026-07-30 —— 新品分類:標籤反查代碼

### 修正
- 校園新品無分類代碼時誤走關鍵字分類(如 74695「新約聖經(新譯本.聖經註釋版)」被摘要「福音派」誤歸福音,應為聖經)
- 分類器新增 `campus_code_by_label()`:新品只有 category_text 標籤時,以標籤反查整站爬取建立的 subjects 代碼對照(先精確、後大類前綴),照來源權威歸位;查無才走關鍵字

### 部署
- FTP 上傳 `tools/classify_categories.php` → 主機重分校園來源書:`php tools/classify_categories.php --campus-only --dry-run` 確認分布後正式跑(勿用 --all)

---

## [1.1.1] - 2026-07-30 —— 非書商品下架 + 購書連結排序

### 修正
- 月曆等紙品新品被關鍵字誤判分類(如 74697「2027主題月曆」誤歸見證)。決議:非書商品(紙品/禮品)一律下架,沿 7/15 原則,不新增分類
- 分類器(tools/classify_categories.php):分類前先比對「校園來源標籤(紙品/禮品/文具)+ 書名(月曆/桌曆/賀卡/金句卡/書籤/拼圖…)」,命中即 is_published=0 並列入報表下架清單;每日新品 cron 既有流程自動生效
- API 購書連結排序:歷史資料 links.platform 存中文名(校園書房/基道 BookFinder),排序常數補中文鍵,確保校園→基道→其他順序

### 部署
- FTP 上傳 `api/index.php`、`tools/classify_categories.php`;既有已上架紙品以 SQL 下架(見 history/2026-07-30.md,先 SELECT 複核再 UPDATE);無 migration

---

## [1.1.0] - 2026-07-30 —— 簡繁體支援 + 多來源購書連結

華福大會後首次功能更新(M1 跟進)。

### 新增
- **簡繁體切換**:全站(首頁/詳情頁/關於本站)支援簡體中文顯示
  - 依瀏覽器語言自動偵測(zh-CN/SG/MY 預設簡體),頁首「简体/繁體」鈕手動切換,選擇記在瀏覽器
  - 顯示層即時轉換(OpenCC),資料一律以繁體儲存不變動;簡體關鍵字搜尋自動轉繁體查詢
  - 轉換器優先讀自站 `/assets/vendor/opencc-full.js`,失敗退 CDN;皆失敗維持繁體
- **多來源購書連結**:同書在校園書房、基道皆有上架時,詳情頁購書按鈕並列所有來源
  - API `/api/books/{id}` 彙整 links(link_type='buy')與 books.buy_links,URL 去重、平台固定排序
  - 統一格式 `{platform, label, url, note}`;未來新增來源只需擴充 API 平台常數,前端不需改
  - 延伸連結區塊不再重複顯示購書連結

### 部署
- 新檔:`assets/lang.js`;需另下載 opencc-js full.js 放 `assets/vendor/opencc-full.js`(見部署清單)
- 更新:`index.html`、`book.php`、`about.html`、`api/index.php`;無資料庫異動

---

## [1.0.0] - 2026-07-18 —— 華福大會 MVP

首個公開版本,於 2026 華福大會(7/20)展示。

### 功能
- 書籍完整資訊、封面(Cloudflare R2)、簡介
- 關鍵字搜尋:書名 / 作者 / 摘要 / 出版社 / ISBN / Tag
- 分類瀏覽(校園 12 類 + CategoryV11 擴充類)
- 書籍詳情頁:購書連結、推薦連結(YouTube/Blog/Podcast)
- 每書獨立短網址
- 開放 API(`/api/books`)
- Email 訂閱書訊(AWS SES)

### 資料
- 收錄校園書房 + 基道兩大書房,近 3 萬本上架書
- 跨站同 ISBN13 版本合併(雙幣價)
- 每日自動抓兩站新書入庫(cron 06:30)
- 基道官方分類套用:全站上架書 100% 有分類(NULL 歸零),官網原生階層分類存證

### 技術
- PHP 8.3 + MariaDB(utf8mb4),前後端分離 REST API
- 主機 Ubuntu + nginx + PHP-FPM,手動 FTP 部署
- 正式站 https://books.zh.church(HTTPS)

---

<!-- 後續版本(華福會後跟進)在此上方新增區塊 -->
