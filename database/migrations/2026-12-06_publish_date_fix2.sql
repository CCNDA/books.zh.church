-- 書目網出版日期修正第二批（Asana 1221190706089723；檢核點 4 抽樣 12/5 抽到 #39454 出版日 1901-01-01）
-- ★ 只能用 sudo ccnda-db-run 跑（先試跑、數字對才 --commit），不要用 Navicat。本檔沒有 DDL：
--   舊值沿用 11/27 建的 pubdate_fix_bak_20261127（主鍵 tbl+id；同一列 11/27 已存過舊值的就不再存，留最早的那個）。
-- ★ 順序：先部署新版 tools/lib_pubdate.php，再跑本檔（books 匯入是 COALESCE(publish_date, 新值)，清成 NULL 後舊版匯入會把假日期補回去）。
-- 兩類：
--   E 佔位值 1901-01-01（浸信會出版社網店「沒有日期」）→ NULL。1900-01-01／1899-12-30／0000-00-00 11/27 已清，這裡一併再掃（之後匯入的漏網）。
--   F 年份被當成天數：1905-05～1905-09 的完整日期，換算（距 1899-12-30 的天數）落在 1950～明年 → 改成那個年份（只留年）；不合理的 → NULL。
-- ★ 守門數字是「試跑時印出來的數字」：第一次試跑一定會被擋（下面寫的是開發庫的數字），照印出來的三個數字改最後一行再試跑一次，對了才 --commit。
SET @ny = YEAR(CURDATE()) + 1;
SET @e = 0;
SET @b = 0;
SET @k = 0;

-- E 版本
INSERT IGNORE INTO pubdate_fix_bak_20261127 (tbl, id, old_publish_date)
SELECT 'editions', edition_id, publish_date FROM editions
 WHERE LEFT(publish_date, 10) IN ('1901-01-01', '1900-01-01', '1899-12-30', '0000-00-00');
SET @k = @k + ROW_COUNT();
UPDATE editions SET publish_date = NULL
 WHERE LEFT(publish_date, 10) IN ('1901-01-01', '1900-01-01', '1899-12-30', '0000-00-00');
SET @e = @e + ROW_COUNT();

-- F 版本
INSERT IGNORE INTO pubdate_fix_bak_20261127 (tbl, id, old_publish_date)
SELECT 'editions', edition_id, publish_date FROM editions
 WHERE publish_date REGEXP '^1905-((05|07|08)-(0[1-9]|[12][0-9]|3[01])|(06|09)-(0[1-9]|[12][0-9]|30))$';
SET @k = @k + ROW_COUNT();
UPDATE editions
   SET publish_date = IF(DATEDIFF(publish_date, '1899-12-30') BETWEEN 1950 AND @ny, CAST(DATEDIFF(publish_date, '1899-12-30') AS CHAR), NULL)
 WHERE publish_date REGEXP '^1905-((05|07|08)-(0[1-9]|[12][0-9]|3[01])|(06|09)-(0[1-9]|[12][0-9]|30))$';
SET @e = @e + ROW_COUNT();

-- G 版本：真哪噠的 1905-06／1905-07（只有年月；同一種錯但天數已經被截掉、換算不回來）→ NULL
INSERT IGNORE INTO pubdate_fix_bak_20261127 (tbl, id, old_publish_date)
SELECT 'editions', edition_id, publish_date FROM editions WHERE source = 'mezu' AND publish_date IN ('1905-06', '1905-07');
SET @k = @k + ROW_COUNT();
UPDATE editions SET publish_date = NULL WHERE source = 'mezu' AND publish_date IN ('1905-06', '1905-07');
SET @e = @e + ROW_COUNT();

-- E 書（書只存到月）
INSERT IGNORE INTO pubdate_fix_bak_20261127 (tbl, id, old_publish_date)
SELECT 'books', book_id, publish_date FROM books WHERE LEFT(publish_date, 7) IN ('1901-01', '1900-01', '1899-12', '0000-00');
SET @k = @k + ROW_COUNT();
UPDATE books SET publish_date = NULL WHERE LEFT(publish_date, 7) IN ('1901-01', '1900-01', '1899-12', '0000-00');
SET @b = @b + ROW_COUNT();

-- F 書：書上只有 1905-06 這種年月，換算不回來 → 用這本書【所有】版本裡最早的 1950～2099 年份（不只被修的那幾個版本；書的年份本來就該是最早那版；這句跑在上面版本修正之後，所以讀到的是修好的值）；沒有就清空
--   只動「這本書有版本在 F／G 被修過」的書（備份表裡這本書的版本舊值是 1905-0x），不會碰到別的 1905 年的書
INSERT IGNORE INTO pubdate_fix_bak_20261127 (tbl, id, old_publish_date)
SELECT 'books', b.book_id, b.publish_date FROM books b
 WHERE b.publish_date REGEXP '^1905-0[5-9]'
   AND EXISTS (SELECT 1 FROM editions e JOIN pubdate_fix_bak_20261127 k ON k.tbl = 'editions' AND k.id = e.edition_id
                WHERE e.book_id = b.book_id AND k.old_publish_date REGEXP '^1905-0[5-9]');
SET @k = @k + ROW_COUNT();
UPDATE books b
   SET b.publish_date = (SELECT MIN(LEFT(e.publish_date, 4)) FROM editions e
                          WHERE e.book_id = b.book_id AND e.publish_date REGEXP '^(19[5-9][0-9]|20[0-9][0-9])')
 WHERE b.publish_date REGEXP '^1905-0[5-9]'
   AND EXISTS (SELECT 1 FROM editions e JOIN pubdate_fix_bak_20261127 k ON k.tbl = 'editions' AND k.id = e.edition_id
                WHERE e.book_id = b.book_id AND k.old_publish_date REGEXP '^1905-0[5-9]');
SET @b = @b + ROW_COUNT();

INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('2026-12-06_publish_date_fix2.sql', NOW(), '出版日期修正第二批：1901-01-01 佔位值清空、1905-0x 年份被當天數還原（舊值在 pubdate_fix_bak_20261127）')
ON DUPLICATE KEY UPDATE note = VALUES(note);

SELECT @e AS editions_changed, @b AS books_changed, @k AS backed_up;
-- 改完還剩的可疑年份（1905 的只應該剩「只有年月」或 5～9 月以外的，逐筆看）
SELECT 'left_editions' t, publish_date, COUNT(*) n FROM editions
 WHERE publish_date REGEXP '^(1899|1900|1901|1905|0000)' GROUP BY publish_date;
SELECT 'left_books' t, publish_date, COUNT(*) n FROM books
 WHERE publish_date REGEXP '^(1899|1900|1901|1905|0000)' GROUP BY publish_date;
-- 守門：下面三個數字是開發庫 books_dev 12/5 的數字（開發庫沒跑過 11/27 那支，所以含 1899／1900 那批）；正式庫照試跑印出來的改
SELECT IF(@e = 1274 AND @b = 901 AND @k = 2175, 'OK', (SELECT 1 UNION SELECT 2)) AS guard;
