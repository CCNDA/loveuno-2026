-- 舊站停寫驗證（只讀）：切換手冊 docs/cutover-20270101.md T-1-10、T-0-3。Asana 1221265817500786
-- 用法：隔 5 分鐘跑兩次、輸出存兩個檔，diff 沒有差異＝停寫成功（指令見手冊「停寫驗證跑法」）。
--   小芯（ubuntu，用公測站 LEGACY_DB 帳號產的臨時 cnf）；熊叔叔：mariadb -u root -p austwoon_unomember < 本檔 > 輸出檔
-- 設計：
-- - 只有 SELECT（含 information_schema），不寫任何東西、不掃整表，開站時也可以跑
-- - 新增、刪除：每表 COUNT(*)＋MAX(id)
-- - 改原列：時間欄 MAX（basic、tb_link 登入；guestbook 回覆、private_date 結果、pray 最後回覆——匯出就是靠這幾欄抓增量）
-- - 兜底：全庫每張表的引擎、update_time、MyISAM 的 data_length（MyISAM 的 update_time 是檔案修改時間，UPDATE 也會變；
--   InnoDB 的只在記憶體、幾分鐘內可比；MEMORY 表是 NULL）。清單外的表（登入紀錄、驗證碼…）有沒有被寫看這段
-- - 整表 CHECKSUM 另放 old-site-write-check-checksum.sql，只在 T-0-3 整站 503 之後跑（MyISAM 掃表會擋寫、寫又擋讀，開站時跑會卡站）
-- - 不比字串，所以不用加 COLLATE（正式庫 10.11、cora-lab 12.3 的定序差異碰不到）
-- - 封存表（message_2019、message_copy）、名錄同步表（church_directory、church_sync_state）不列 COUNT（兜底段仍看得到）
-- - 阿們在 aman（沒有時間欄，靠筆數與 checksum）

SELECT 'activity' AS t, COUNT(*) AS n, MAX(id) AS max_id FROM activity
UNION ALL SELECT 'aman', COUNT(*), MAX(id) FROM aman
UNION ALL SELECT 'basic', COUNT(*), MAX(id) FROM basic
UNION ALL SELECT 'certification', COUNT(*), MAX(id) FROM certification
UNION ALL SELECT 'coin', COUNT(*), MAX(id) FROM coin
UNION ALL SELECT 'diary', COUNT(*), MAX(id) FROM diary
UNION ALL SELECT 'diary_reply', COUNT(*), MAX(id) FROM diary_reply
UNION ALL SELECT 'forum', COUNT(*), MAX(id) FROM forum
UNION ALL SELECT 'forum_reply', COUNT(*), MAX(id) FROM forum_reply
UNION ALL SELECT 'gift', COUNT(*), MAX(id) FROM gift
UNION ALL SELECT 'guestbook', COUNT(*), MAX(id) FROM guestbook
UNION ALL SELECT 'mail_queue', COUNT(*), MAX(id) FROM mail_queue
UNION ALL SELECT 'message', COUNT(*), MAX(id) FROM message
UNION ALL SELECT 'new_update', COUNT(*), MAX(id) FROM new_update
UNION ALL SELECT 'photo', COUNT(*), MAX(id) FROM photo
UNION ALL SELECT 'pray', COUNT(*), MAX(id) FROM pray
UNION ALL SELECT 'pray_reply', COUNT(*), MAX(id) FROM pray_reply
UNION ALL SELECT 'private_date', COUNT(*), MAX(id) FROM private_date
UNION ALL SELECT 'private_date_guestbook', COUNT(*), MAX(id) FROM private_date_guestbook
UNION ALL SELECT 'profile', COUNT(*), MAX(id) FROM profile
UNION ALL SELECT 'recommand', COUNT(*), MAX(id) FROM recommand
UNION ALL SELECT 'relationship', COUNT(*), MAX(id) FROM relationship
UNION ALL SELECT 'testi', COUNT(*), MAX(id) FROM testi
UNION ALL SELECT 'vote_guestbook', COUNT(*), MAX(id) FROM vote_guestbook
UNION ALL SELECT 'tb_link', COUNT(*), NULL FROM tb_link;

-- 改原列的寫入（筆數不會變）：時間欄
SELECT MAX(modify_date) AS basic_modify, MAX(login_date) AS basic_login FROM basic;
SELECT MAX(last_login_at) AS tb_link_login FROM tb_link;
SELECT MAX(reply_timestamp) AS guestbook_reply FROM guestbook;
SELECT MAX(result_timestamp) AS private_date_result FROM private_date;
SELECT MAX(last_reply_time) AS pray_last_reply FROM pray;

-- 兜底：全庫每張表（不掃表、不鎖）
SELECT table_name, engine, update_time, IF(engine = 'MyISAM', data_length, NULL) AS myisam_bytes
FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name;
