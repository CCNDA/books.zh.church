-- ============================================================
-- 合併後舊作者編號轉址表 person_redirects
--
-- 背景：清理作者名字時把重複的作者併成一位，被併的 person_id 整列刪除，舊網址 /person/{id} 變 404。
--   做法跟 book_redirects 一樣：記「舊編號 → 保留的編號」，person.php 找不到作者時查這裡，301 轉過去。
-- ★ 只記「併到一位」的；拆成兩位以上、或不是人名直接刪掉的不記，維持 404。
-- ★ 不設外鍵：舊編號在 persons 已不存在；保留的那位若之後又被併，要把指向它的列一併改指新編號
--   （tools/lib_person.php 的 pn_redirect_sql() 會產這兩句）。
-- ★ 這支只建表，歷次合併的對照在 2027-01-02_person_redirects_data.sql。表還沒建時網站照舊回 404。
-- 可重跑：CREATE TABLE IF NOT EXISTS；schema_migrations ON DUPLICATE KEY 只更新 note。
-- 還原：留空表就等於沒有轉址，不必刪表。
-- ============================================================

CREATE TABLE IF NOT EXISTS person_redirects (
  old_person_id INT UNSIGNED NOT NULL COMMENT '被併掉、已不存在的作者編號',
  new_person_id INT UNSIGNED NOT NULL COMMENT '保留的作者編號(301 目標)',
  reason        VARCHAR(64)  NOT NULL DEFAULT 'merge' COMMENT '哪一批合併紀錄',
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (old_person_id),
  KEY idx_new_person (new_person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('2027-01-02_person_redirects.sql', NOW(), '合併後舊作者編號 301 轉址表')
ON DUPLICATE KEY UPDATE note = VALUES(note);
