-- 舊站停寫驗證・整表 CHECKSUM（只讀）：只在 T-0-3 舊站整站 503、排程停了之後跑（手冊 T-0-3）。Asana 1221265817500786
-- 開站時不要跑：MyISAM 掃表時加讀鎖，登入寫 basic 會排隊，排隊的寫又擋住後面所有讀 basic 的查詢，整站卡住（小布 12/24）
-- 時間估：T-1-10 兜底段的 myisam_bytes 加總 ÷ 100～300 MB/s；InnoDB 表一樣整表掃（不擋寫）
-- 用法同 old-site-write-check.sql：隔 5 分鐘跑兩次、diff 沒有差異
-- 挑「會被改、匯出會帶」的表；gift 的 open_timestamp、guestbook 回覆改原列由主檔的時間欄抓，85 MB 的 guestbook 不放這裡

CHECKSUM TABLE basic, profile, certification, relationship, photo, aman, mail_queue, gift, diary;
