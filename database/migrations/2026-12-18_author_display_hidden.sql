-- 2026-12-18 作者欄同一位置只顯示一個（甲案：顯示層，不刪資料）
-- Asana 1221186469359288；熊叔叔 2026-12-18 TG 按鈕「甲 顯示層只留一個」。
-- ★ 要熊叔叔跑（有 DDL 和 CREATE OR REPLACE VIEW，ccnda-db-run 不能跑）。可以重複跑。
-- 1) book_persons 加 display_hidden：1 = 這一列在書目清單、書籍頁不顯示（同一位置的其他寫法）。
--    搜尋欄（book_search／search_text）照舊收所有寫法，不用重建。
-- 2) v_book_list 的 author／translator 子查詢排除 display_hidden = 1，其他欄位與順序完全不變
--    （底稿是 2026-08-03_publisher_canonical_v2.sql，跟 12/18 正式庫備份的檢視表定義逐欄對過）。
-- 加完欄位全部是 0，畫面不會變；要等另一支資料 SQL（ccnda-db-run 跑）把要隱藏的列設成 1。
-- 回滾：先 UPDATE book_persons SET display_hidden = 0;（畫面就回原樣）
--       要整個拿掉：先把 app/lib/book_detail.php、entity_detail.php 的 display_hidden 條件改回去並部署
--       （不然書籍頁、人名頁會報錯），再重跑 2026-08-03_publisher_canonical_v2.sql 第 2 段的檢視表，最後
--       ALTER TABLE book_persons DROP COLUMN display_hidden;
-- 事後檢查（persons 清理後也要跑，應回 0 筆；有就把該書最早一列作者 display_hidden 改回 0）：
--   SELECT book_id FROM book_persons WHERE role = 'author'
--    GROUP BY book_id HAVING SUM(display_hidden = 0) = 0;
--   以書為單位：一本書至少要有一位作者看得到（全部隱藏時畫面會退回 books.author 平面欄位）。
--   2026-12-27 改：原本以 (book_id, role_order) 為單位，但 12/30 cp4r1 起會刻意把重複的作者位置
--   整個隱藏（同書另一位置留著同一人），照舊句檢查會把那些書誤翻回來（小雙 cp4r1 審查；Asana 1221843817722999）。

ALTER TABLE book_persons
  ADD COLUMN IF NOT EXISTS display_hidden TINYINT(1) NOT NULL DEFAULT 0
  COMMENT '1=同一位置的其他寫法，清單與書籍頁不顯示（搜尋仍收）';

CREATE OR REPLACE VIEW v_book_list AS
SELECT
  b.book_id       AS book_id,
  b.title         AS title,
  b.subtitle      AS subtitle,
  b.original_title AS original_title,
  coalesce((select group_concat(p.name order by bp.role_order separator '、')
            from book_persons bp join persons p on p.person_id = bp.person_id
            where bp.book_id = b.book_id and bp.role = 'author' and bp.display_hidden = 0), b.author) AS author,
  coalesce((select group_concat(p.name order by bp.role_order separator '、')
            from book_persons bp join persons p on p.person_id = bp.person_id
            where bp.book_id = b.book_id and bp.role = 'translator' and bp.display_hidden = 0), b.translator) AS translator,
  coalesce((select cano.name_zh
            from editions e
            join publishers pub  on pub.publisher_id  = e.publisher_id
            join publishers cano on cano.publisher_id = coalesce(pub.canonical_id, pub.publisher_id)
            where e.book_id = b.book_id order by e.edition_id limit 1), b.publisher) AS publisher,
  coalesce((select e.publish_date from editions e
            where e.book_id = b.book_id and e.publish_date is not null
            order by e.publish_date desc limit 1), b.publish_date) AS publish_date,
  coalesce((select i.id_value from identifiers i join editions e on e.edition_id = i.edition_id
            where e.book_id = b.book_id and i.id_type = 'ISBN13'
            order by i.identifier_id limit 1), b.isbn13) AS isbn13,
  coalesce((select m.url_or_path from media m join editions e2 on e2.edition_id = m.edition_id
            where e2.book_id = b.book_id and m.media_type = 'cover'
            order by m.is_primary desc, m.media_id limit 1), b.cover_url) AS cover_url,
  b.summary_short AS summary_short,
  b.summary       AS summary,
  b.category_id   AS category_id,
  b.source        AS source,
  b.is_published  AS is_published,
  b.created_at    AS created_at
FROM books b;

-- 檢查（應回 0）：加完欄位、還沒跑資料 SQL 前，隱藏的列數
SELECT COUNT(*) AS hidden_rows FROM book_persons WHERE display_hidden = 1;
