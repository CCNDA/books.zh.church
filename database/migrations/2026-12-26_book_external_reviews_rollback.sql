-- 書目網各地讀書心得與影片（M3-1）回退與恢復手冊與 SQL（對應 2026-12-26_book_external_reviews.sql）
--
-- 【執行回退前必做步驟（順序不可顛倒）】
-- 1. 備份／匯出既有資料（避免遺失讀者提報心得與審核紀錄）：
--      mysqldump --single-transaction --quick <db_name> book_external_reviews \
--        > /tmp/bak_book_external_reviews_$(date +%Y%m%d_%H%M%S).sql
--    並確認備份檔非空、核對筆數：
--      SELECT COUNT(*) AS before_cnt FROM book_external_reviews;
--
-- 2. 先停用或退版所有依賴 book_external_reviews 的程式（M3-2 前台展示／匯入、M3-3 提報表單與後台審核），
--    確認已無新請求讀寫此表。
--    （註：tools/merge_duplicate_books.php 已以 ext_review_table_exists($pdo) 保護，刪表後不會中斷書目合併。）
--
-- 3. 執行本檔 SQL（可重跑；清除資料表與對應的 schema_migrations 登記）：
--      sudo ccnda-db-run database/migrations/2026-12-26_book_external_reviews_rollback.sql --commit
--
-- 4. 驗證回退後狀態：
--      SHOW TABLES LIKE 'book_external_reviews';                                             -- 應為 0 筆
--      SELECT * FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'; -- 應為 0 筆
--
-- 【恢復步驟（重新啟用 M3-1 並還原資料）】
-- 1. 重新執行建表與登記遷移：
--      sudo ccnda-db-run database/migrations/2026-12-26_book_external_reviews.sql --commit
-- 2. 若需還原既有提報與審核資料，匯入回退前備份檔（並再重跑一次遷移檔確保 schema_migrations 登記完整）：
--      mysql <db_name> < /tmp/bak_book_external_reviews_<timestamp>.sql
--      sudo ccnda-db-run database/migrations/2026-12-26_book_external_reviews.sql --commit
-- 3. 驗證還原後筆數與登記：
--      SELECT COUNT(*) AS restored_cnt FROM book_external_reviews;
--      SELECT version, applied_at FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql';
-- 4. 確認無誤後，再重新部署／啟用 M3-2 與 M3-3 程式。

DROP TABLE IF EXISTS book_external_reviews;

DELETE FROM schema_migrations
 WHERE version = '2026-12-26_book_external_reviews.sql';
