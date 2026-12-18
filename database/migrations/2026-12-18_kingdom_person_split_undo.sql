-- 書目網：基道亂碼人名拆分與重複合併（反向）（Asana 1221434921836363，2026-12-18 小芯產生，產生器 gen_split.py）
-- ★ 一定要在 2026-12-12_kingdom_mojibake.sql 上線之後跑（開頭守門會檢查名字已經是修好的中文，不是就中止）。
-- ★ 只能用 sudo ccnda-db-run 跑：先試跑、看最後 guard 是 OK 才 --commit。本檔沒有 DDL、沒有交易控制、沒有反斜線。
SET @n = 0;
-- 開頭守門：拆分已套用（24448、26129 不在；25942 叫羅勃．伯恩斯坦；29410 叫楊惠君）
SELECT IF((SELECT COUNT(*) FROM persons WHERE person_id IN (24448, 26129)) = 0 AND (SELECT COUNT(*) FROM persons WHERE (person_id = 25942 AND name = CONVERT(X'E7BE85E58B83EFBC8EE4BCAFE681A9E696AFE59DA6' USING utf8mb4) COLLATE utf8mb4_unicode_ci) OR (person_id = 29410 AND name = CONVERT(X'E6A58AE683A0E5909B' USING utf8mb4) COLLATE utf8mb4_unicode_ci)) = 2, 'OK', (SELECT 1 UNION SELECT 2)) AS pre_guard;
INSERT INTO persons (person_id, name) SELECT 24448, CONVERT(X'E898BFE68B89EFBC8EE9A6ACE5858BE7BD95' USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM persons WHERE person_id = 24448);
SET @n = @n + ROW_COUNT();
UPDATE book_persons SET person_id = 24448 WHERE book_person_id = 53037 AND book_id = 58895 AND person_id = 24512;
SET @n = @n + ROW_COUNT();
SET @p_mary = (SELECT MIN(person_id) FROM persons WHERE name = CONVERT(X'E791AAE9BA97EFBC8EE69C97E58FA4E898AD' USING utf8mb4) COLLATE utf8mb4_unicode_ci);
DELETE FROM book_persons WHERE book_id = 61087 AND person_id = @p_mary AND role = 'author' AND role_order = 1;
SET @n = @n + ROW_COUNT();
DELETE FROM persons WHERE person_id = @p_mary AND name = CONVERT(X'E791AAE9BA97EFBC8EE69C97E58FA4E898AD' USING utf8mb4) COLLATE utf8mb4_unicode_ci AND NOT EXISTS (SELECT 1 FROM book_persons WHERE person_id = @p_mary);
SET @n = @n + ROW_COUNT();
UPDATE persons SET name = CONVERT(X'E7BE85E58B83EFBC8EE4BCAFE681A9E696AFE59DA6E38081E791AAE9BA97EFBC8EE69C97E58FA4E898AD' USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE person_id = 25942 AND name = CONVERT(X'E7BE85E58B83EFBC8EE4BCAFE681A9E696AFE59DA6' USING utf8mb4) COLLATE utf8mb4_unicode_ci;
SET @n = @n + ROW_COUNT();
UPDATE book_persons SET credit_text = CONVERT(X'E7BE85E58B83EFBC8EE4BCAFE681A9E696AFE59DA6E38081E791AAE9BA97EFBC8EE69C97E58FA4E898AD' USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE book_person_id = 56697 AND book_id = 61087 AND credit_text = CONVERT(X'E7BE85E58B83EFBC8EE4BCAFE681A9E696AFE59DA6' USING utf8mb4) COLLATE utf8mb4_unicode_ci;
SET @n = @n + ROW_COUNT();
DELETE FROM book_persons WHERE book_id = 66387 AND person_id = 29410 AND role = 'author' AND role_order = 1;
SET @n = @n + ROW_COUNT();
UPDATE persons SET name = CONVERT(X'E999B3E4BAAEE681ADE38081E6A58AE683A0E5909B' USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE person_id = 29410 AND name = CONVERT(X'E6A58AE683A0E5909B' USING utf8mb4) COLLATE utf8mb4_unicode_ci;
SET @n = @n + ROW_COUNT();
UPDATE book_persons SET person_id = 29410 WHERE book_person_id = 64573 AND book_id = 66387 AND person_id = 28350;
SET @n = @n + ROW_COUNT();
UPDATE book_persons SET credit_text = CONVERT(X'E999B3E4BAAEE681ADE38081E6A58AE683A0E5909B' USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE book_person_id = 64573 AND book_id = 66387 AND credit_text = CONVERT(X'E999B3E4BAAEE681AD' USING utf8mb4) COLLATE utf8mb4_unicode_ci;
SET @n = @n + ROW_COUNT();
INSERT INTO persons (person_id, name) SELECT 26129, CONVERT(X'E59C96EFBC8FE8B3BDE58D932EE58DA1E588A9E880B6E7BE85E38081E69687EFBC8FE98193E6A0BC' USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM persons WHERE person_id = 26129);
SET @n = @n + ROW_COUNT();
INSERT INTO book_persons (book_person_id, book_id, person_id, role, role_order, credit_text) SELECT 57192, 46727, 26129, 'author', 0, CONVERT(X'E59C96EFBC8FE8B3BDE58D932EE58DA1E588A9E880B6E7BE85E38081E69687EFBC8FE98193E6A0BC' USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM book_persons WHERE book_person_id = 57192);
SET @n = @n + ROW_COUNT();
DELETE FROM schema_migrations WHERE version = '2026-12-18_kingdom_person_split.sql';
SELECT @n AS rows_changed;
SELECT IF(@n = 12, 'OK', (SELECT 1 UNION SELECT 2)) AS guard;
