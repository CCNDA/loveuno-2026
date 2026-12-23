-- 舊站停寫驗證（只讀）：切換手冊 docs/cutover-20270101.md T-1-10、T-0-3。Asana 1221265817500786
-- 用法：隔 5 分鐘跑兩次、輸出存兩個檔，diff 沒有差異＝停寫成功。
--   小芯（ubuntu，用公測站 LEGACY_DB 帳號產的臨時 cnf，見手冊 T-1-10）：
--     mariadb --defaults-extra-file=<cnf> austwoon_unomember < docs/cutover/old-site-write-check.sql > ~/writecheck-1.txt
--   熊叔叔：
--     mariadb -u root -p austwoon_unomember < docs/cutover/old-site-write-check.sql > ~/writecheck-1.txt
-- 設計：
-- - 只有 SELECT 與 CHECKSUM TABLE，不寫任何東西
-- - 舊站幾乎都是 MyISAM：COUNT(*) 直接讀表頭、MAX(id) 走主鍵，整張大表也是瞬間；抓得到新增與刪除
-- - 「改」抓不到筆數變化：會被改的表用 CHECKSUM TABLE（整表掃過、MyISAM 掃的時候會擋寫入）。
--   只挑會被改、又不大的表；diary 56 MB 約幾秒。12/31 先在開站狀態量一次時間，挑離峰
-- - 不比字串，所以不用加 COLLATE（正式庫 10.11、cora-lab 12.3 的定序差異碰不到）
-- - 封存表（message_2019、message_copy）、名錄同步表（church_directory、church_sync_state）不列
-- - 阿們在 aman（沒有時間欄，只能靠筆數與 checksum）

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

-- 登入、改資料不一定新增列：basic 的兩個時間欄
SELECT MAX(modify_date) AS basic_modify, MAX(login_date) AS basic_login FROM basic;
SELECT MAX(last_login_at) AS tb_link_login FROM tb_link;

-- 會被「改」的表
CHECKSUM TABLE basic, profile, certification, relationship, photo, aman, mail_queue, gift, diary;
