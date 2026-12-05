# M2-2 我的書庫（想讀／在讀／已讀）：資料表與 API 草稿

Asana：1220541219188359（母票 1218125899197458）｜寫於 2026-12-05｜格式照 `docs/m2-3-ratings-reviews-draft.md`

## 0. 前提與相依

- **要先有 M2-1 會員**（台灣聖經網 SSO，Asana 1218124736678630，分支 `feat/m2-members`，還沒上線）。本草稿用它現在的名稱：表 `members(member_id, sso_id, name, avatar_url, created_at, last_login_at)`、`app/lib/member.php` 的 `member_session()／member_current()／member_check_csrf()`。M2-1 合併前如果改名，這裡跟著改。
  - 票上原本寫的 `user_books(user_id, …)`，照 M2-1 的命名改成 **`member_books(member_id, …)`**。
- 已經定的（熊叔叔 2026-11-27 TG「甲 可以，照這樣開工」，決策地圖 1220949450083087）：**三態＝想讀／在讀／已讀；預設不公開，會員自己打開才有公開頁。**
- 熊叔叔 2026-11-27「甲 照建議」：公開只顯示暱稱和頭像；刪帳號時書庫一起刪（外鍵 `ON DELETE CASCADE`）。
- 書庫只收**上架中**的書（`books.is_published = 1`）。書之後被下架：留在書庫資料裡，但列表不顯示、計數不算；重新上架就回來。

## 1. 資料表

```sql
-- 會員書庫：一位會員對一本書只有一個狀態
CREATE TABLE IF NOT EXISTS member_books (
  member_id  INT UNSIGNED NOT NULL,
  book_id    INT UNSIGNED NOT NULL,
  state      ENUM('want','reading','read') NOT NULL COMMENT '想讀／在讀／已讀',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '第一次加入書庫',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '最後一次改狀態',
  PRIMARY KEY (member_id, book_id),                   -- 等於票上寫的 UNIQUE(user, book)
  KEY idx_mb_member_state (member_id, state, updated_at),  -- 我的書庫分頁
  KEY idx_mb_book (book_id),                          -- 這本書有幾人收藏
  CONSTRAINT fk_mb_member FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE,
  CONSTRAINT fk_mb_book   FOREIGN KEY (book_id)   REFERENCES books(book_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='會員書庫（M2-2）';

-- 公開設定：整個書庫一個開關（不是每本書各自設定，見 §4 待決定 ①）
ALTER TABLE members
  ADD COLUMN shelf_public TINYINT(1) NOT NULL DEFAULT 0 COMMENT '書庫公開：0 不公開（預設）、1 公開';
```

- 票上寫的「`is_public` 放在 user_books 每一列」改成「`members.shelf_public` 一個開關」：熊叔叔定的是「會員自己打開才有**公開頁**」，是整頁的開關；每本書各自設定要多一套畫面，先不做（§4 ①）。
- `books` 沒有 `ON DELETE CASCADE`：書目網的書不真刪（下架＝`is_published=0`；重複書合併時 `tools/merge_duplicate_books.php` 要把 `member_books` 的 book_id 一起改到保留的那本，同一會員兩本都有時留 `updated_at` 新的——**合併工具要跟著改，列進開工清單**）。
- migration 檔 `database/migrations/2026-12-xx_member_books.sql`，可重跑；`ALTER` 用 `ADD COLUMN IF NOT EXISTS`。

## 2. 規則（伺服器端檢查，前端只做提示）

| 規則 | 做法 |
|---|---|
| 三態互斥 | 一本書一個狀態；再選別的就是改狀態（`INSERT … ON DUPLICATE KEY UPDATE state`） |
| 移出書庫 | 刪掉那一列（真刪；沒有「第四態」） |
| 只收上架中的書 | 寫入前查 `books.is_published = 1`，不是就 404 |
| 書庫上限 | 每位會員最多 5,000 本（防灌資料）；超過回 409 |
| 預設不公開 | `shelf_public = 0`；公開頁在關閉時回 404（不是 403——不讓人知道這個編號有沒有會員） |
| 公開頁顯示什麼 | 暱稱、頭像、三個分頁的書（封面、書名、作者）；**不顯示**加入時間、不顯示 SSO 編號 |
| 輸入安全 | 全部預備語句；state 只收三個值；輸出 `htmlspecialchars` |
| 限流 | 同一會員每小時最多改 300 次 |
| 快取 | 所有 `/api/me/*` 回應 `Cache-Control: no-store`；公開頁 `noindex`（§4 ②） |

## 3. API 與頁面

| 方法 | 路徑 | 誰能用 | 說明 |
|---|---|---|---|
| GET | `/api/me/books?state=want\|reading\|read&page=N` | 會員 | 自己的書庫；每頁 30；附三態各幾本 |
| GET | `/api/me/books/{id}` | 會員 | 這本書我的狀態：`{state: "want"\|"reading"\|"read"\|null}`；沒登入回 `{login: false}`（200，不是 401，書目頁每次都會問） |
| PUT | `/api/me/books/{id}` | 會員 | `{state}`；新增或改狀態；回最新狀態 |
| DELETE | `/api/me/books/{id}` | 會員 | 移出書庫 |
| PUT | `/api/me/shelf` | 會員 | `{public: true\|false}` 書庫公開開關 |
| GET | `/api/members/{member_id}/books?state=…&page=N` | 所有人 | 公開書庫；`shelf_public = 0` 或會員不存在一律 404 |

寫入類全部要登入（M2-1 的 session `books_member`）＋ CSRF（`member_check_csrf()`，JSON 請求用 `X-CSRF-Token` 標頭帶）；錯誤回 `{error:{code,message}}`，訊息用中文。

頁面：

- **書目頁 `book.php`「加入書庫」**：書名區塊下一顆按鈕。
  - 沒登入：顯示「加入書庫」，按了去 `/login.php?r=/book/{id}`，登入回來**不自動加**（回到書目頁自己再按一次，避免登入流程夾帶寫入）。
  - 已登入、不在書庫：「加入書庫 ▾」→ 想讀／在讀／已讀。
  - 已在書庫：按鈕顯示現在的狀態（例「✓ 在讀 ▾」）→ 可改另外兩個或「移出書庫」。
  - 狀態用 JS 打 `GET /api/me/books/{id}` 拿，**不寫進 HTML**：書目頁所有人拿到的 HTML 要一樣，才不會被快取成別人的狀態。
  - 鍵盤可操作（按鈕＋選單、`aria-expanded`、Esc 關）、手機寬不擠到書名。
- **我的書庫 `/shelf.php`**（要登入）：三個分頁＋各幾本；每本可改狀態、移出；最上面「公開我的書庫」開關＋公開後的網址。`/me.php` 加一個連結過來。
- **公開書庫 `/shelf.php?m={member_id}`**：只讀；`noindex`。

## 4. 要熊叔叔決定的

1. **公開是整個書庫一個開關，還是每本書可以各自藏？** 甲 整個書庫一個開關（建議；畫面簡單，11/27 定的「打開才有公開頁」就是這樣）／乙 每本書可以另外設「不公開」。
2. **公開書庫要不要讓 Google 收錄？** 甲 不要（`noindex`；建議，會員暱稱不會出現在搜尋結果）／乙 要。
3. **書目頁要不要顯示「N 人想讀／已讀」？** 甲 先不顯示（建議；剛上線數字都是 0～1，等有量再開）／乙 一上線就顯示。
4. **「已讀」要不要記讀完的日期？** 甲 不記（建議；Goodreads 有，但多一個欄位要填）／乙 可以選填日期。

## 5. 測試要涵蓋

沒登入 PUT／DELETE 回 401、GET 狀態回 `login:false`；沒帶 CSRF 被擋；state 給第四個值 400；下架的書、不存在的書 404；同一本連按兩次只有一列；想讀→在讀→已讀 `updated_at` 會變、`created_at` 不變；移出後再加是新的一列；別人的 member_id 改不到（API 路徑沒有 member_id，只認 session）；`shelf_public=0` 時公開 API 與公開頁都是 404、打開後看得到、再關掉又是 404；公開頁的 HTML／JSON 裡沒有 sso_id、沒有時間；刪帳號後 `member_books` 那位的列是 0；書被下架後列表與計數不含它、重新上架後回來；5,001 本被擋；限流第 301 次被擋；合併重複書後書庫指到保留的那本、不重複；書目頁沒登入與登入兩種人拿到的 HTML 逐位元組相同。
