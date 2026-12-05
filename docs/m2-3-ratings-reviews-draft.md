# M2-3 評分（五星）＋短評：資料表與 API 草稿

狀態：**草稿**（小芯 2026-11-15，Asana 1218125899210184）。還沒寫程式；先把資料形狀與規則定下來，等 M2-1 會員做好再實作。
依據：企劃書 20260711 第 77、124 行（五星＋70 字以上短評、每書一則、按讚實用度）。

## 0. 前提與相依

- **要先有 M2-1 會員**（Magic Link 登入，Asana 1218124736678630）：評分、短評、按讚都綁會員。本草稿假設會員表叫 `members(member_id, email, display_name, status, created_at)`，M2-1 定案後照實際名稱改。
- **不沿用現有 `reviews` 表**：那張是「外部書評／媒體引述」（source、quote、url，沒有會員欄位，見 docs/database-current.md 第 231 行），用途不同，混在一起會讓前台分不清「媒體說的」和「會員說的」。

## 1. 資料表

```sql
-- 會員短評（每位會員每本書一則；評分必填、短評必填且 ≥ 70 字）
CREATE TABLE member_reviews (
  review_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  book_id      INT UNSIGNED NOT NULL,
  member_id    INT UNSIGNED NOT NULL,
  rating       TINYINT UNSIGNED NOT NULL,          -- 1～5，程式端檢查（MariaDB CHECK 也加）
  body         TEXT NOT NULL,                       -- 短評本文；字數在伺服器端用 mb_strlen 檢查
  status       ENUM('pending','published','hidden') NOT NULL DEFAULT 'published',  -- 見決定 ②
  helpful_cnt  INT UNSIGNED NOT NULL DEFAULT 0,     -- 冗餘計數，排序用；以 review_helpful 為準
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  hidden_by    VARCHAR(190) NULL, hidden_at DATETIME NULL, hidden_reason VARCHAR(255) NULL,  -- M2-4 後台審核用
  UNIQUE KEY uq_book_member (book_id, member_id),   -- 每書一則
  KEY idx_book_status (book_id, status, helpful_cnt),
  KEY idx_member (member_id),
  CONSTRAINT fk_mr_book   FOREIGN KEY (book_id)   REFERENCES books(book_id),
  CONSTRAINT fk_mr_member FOREIGN KEY (member_id) REFERENCES members(member_id),
  CONSTRAINT ck_mr_rating CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 按「實用」：一人對一則一次；不能按自己的
CREATE TABLE review_helpful (
  review_id  INT UNSIGNED NOT NULL,
  member_id  INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (review_id, member_id),
  CONSTRAINT fk_rh_review FOREIGN KEY (review_id) REFERENCES member_reviews(review_id) ON DELETE CASCADE,
  CONSTRAINT fk_rh_member FOREIGN KEY (member_id) REFERENCES members(member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 檢舉短評（M2-4 A1／A2b；2026-12-06 補——原草稿只寫「被檢舉的進後台」，漏了檢舉表）
-- 一人對一則只算一次；作者被刪或短評被刪時，檢舉一起刪
CREATE TABLE review_reports (
  report_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  review_id   INT UNSIGNED NOT NULL,
  member_id   INT UNSIGNED NOT NULL,                 -- 檢舉人（一定是登入會員，熊叔叔 12/6 ①甲）
  reason      ENUM('ad','abuse','off_topic','other') NOT NULL,  -- 廣告／人身攻擊／與本書無關／其他
  note        VARCHAR(200) NULL,                     -- 補充，200 字內（mb_strlen）
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  handled_at  DATETIME NULL, handled_by VARCHAR(190) NULL,
  result      ENUM('kept','hidden') NULL,       -- 管理員處理結果；NULL＝待處理
  UNIQUE KEY uq_review_member (review_id, member_id),
  KEY idx_pending (handled_at, review_id),
  CONSTRAINT fk_rr_review FOREIGN KEY (review_id) REFERENCES member_reviews(review_id) ON DELETE CASCADE,
  CONSTRAINT fk_rr_member FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**自動隱藏（熊叔叔 12/6 ②乙）**：寫入一筆檢舉後，在**同一個交易**裡數這則短評「未處理（handled_at IS NULL）的不同檢舉人」；≥ `REVIEW_AUTOHIDE_THRESHOLD`（設定值，`config.php`／`.env`，預設 3）而且這則還是 published → `status='hidden', hidden_by='auto', hidden_at=NOW(), hidden_reason='自動隱藏：N 位會員檢舉'`。只隱藏、不刪。管理員「恢復」會把這些檢舉寫成 `result='kept'`（已處理），所以之後要再有門檻數的**新**檢舉人才會再藏。數人數用 `SELECT … FOR UPDATE` 鎖住這則短評那一列，避免兩個人同時檢舉時都沒觸發或重複觸發。

書的平均分不另存表：查詢時 `AVG(rating), COUNT(*) WHERE status='published'`；書多了再加快取欄位（`books.rating_avg／rating_cnt`，寫短評時一併更新）。

## 2. 規則（伺服器端檢查，前端只做提示）

| 規則 | 做法 |
|---|---|
| 評分 1～5 | 整數；資料庫 CHECK 再擋一次 |
| 短評 ≥ 70 字 | `mb_strlen(trim(去掉連續空白後))`；上限 2000 字 |
| 每書一則 | UNIQUE (book_id, member_id)；已寫過就改成「編輯」 |
| 不能按自己的實用 | API 檢查 member_id ≠ 作者 |
| 平均分顯示門檻 | 公開短評 ≥ 3 則才顯示平均（避免 1 則就定調）——見決定 ③ |
| 輸入安全 | 全部預備語句；輸出 htmlspecialchars；不收 HTML |
| 限流 | 同一會員每小時最多新增／編輯 10 次、按實用 60 次、檢舉 10 次 |
| 檢舉 | 只有登入會員；不能檢舉自己的；同一人同一則第二次回 200 但不多算（UNIQUE，INSERT IGNORE）；hidden 的不能再檢舉 |

## 3. API

| 方法 | 路徑 | 誰能用 | 說明 |
|---|---|---|---|
| GET | `/api/books/{id}/reviews?sort=helpful\|new&page=N` | 所有人 | 只回 published；每頁 20；附平均分與則數 |
| GET | `/api/me/reviews` | 會員 | 自己寫過的（含 pending／hidden 狀態） |
| POST | `/api/books/{id}/reviews` | 會員 | `{rating, body}`；已有則回 409，前端改走 PUT |
| PUT | `/api/reviews/{rid}` | 作者本人 | 改評分／本文；hidden 的不能改 |
| DELETE | `/api/reviews/{rid}` | 作者本人 | 真刪（含按讚） |
| POST | `/api/reviews/{rid}/helpful` | 會員 | 切換（按／取消）；回最新 helpful_cnt |
| POST | `/api/reviews/{rid}/report` | 會員 | `{reason, note}`；回 `{ok:true}`（不告訴檢舉人有沒有觸發自動隱藏）；沒登入 401、自己的 403 |

寫入類全部要登入（M2-1 的 session）＋ CSRF token；錯誤回 `{error:{code,message}}`，訊息用中文。

## 4. 熊叔叔的決定（2026-11-19 17:1x TG 按鈕，一題一則）

1. **短評先審後上？** → **甲 直接公開、事後檢舉下架**：status 預設 published；被檢舉的進後台待處理，管理員可改 hidden。
2. **70 字怎麼算？** → **甲 每個字元算 1、空白不算**：中文、英文字母、數字、標點各算 1；空白（含全形空白）、換行不算。前端計數器與後端驗證用同一套規則。
3. **平均分門檻？** → **甲 3 則以上才顯示**：published 評分 ≥ 3 才顯示平均星數；1～2 則只顯示「已有 N 人評分」。
4. **種子書評？** → **丙 不訂數量、自然累積**：企劃書「種子書評 ≥ 50 則」這項拿掉，上線後由真實讀者累積。
   （小芯問的時候提過：不由 AI 產生書評冒用一般會員名義。）

## 5. 測試要涵蓋

評分 0／6／小數被擋；69 字擋、70 字過（中英混合、全形空白）；同書第二則 409；按自己的實用被擋；別人的短評不能改刪；hidden 不出現在公開列表；平均分只算 published；限流第 11 次被擋；平均分 2 則時不顯示、3 則時顯示；全形空白與換行不計入 70 字。檢舉：沒登入 401、檢舉自己的 403、同一人兩次只算一筆；門檻 3 時第 2 位不藏、第 3 位藏（門檻改 2／5 跟著變）；兩人同時檢舉（第 2、3 位）只觸發一次；自動隱藏後公開列表與平均分不含、`/api/me/reviews` 看得到；恢復後同一批人不會再觸發；刪短評或刪會員時檢舉一起刪。
