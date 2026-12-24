# 舊站資料搬家對照（舊愛諾園 austwoon_unomember → 新版）

熊叔叔 2026-10-30 TG：「3都搬，切換日還沒確認」——會員所有狀態都搬，第二階段的資料也全部搬。
Asana 1215470856990770。舊站欄位的意思是讀舊站程式推出來的（各列寫出出處），不確定的標 ❓。

最後更新：2026-10-30（小芯）

## 一、第一階段：帳號（已完成，feat/migrate）

| 舊站 | 新版 | 怎麼搬 |
|---|---|---|
| basic（id、email、password、nickname、status） | users（legacy_id、email、password、name、legacy_status） | 密碼明文在 vm10 上就 bcrypt；status：1／3／5 未啟用（要重新驗證 email）、負數停權（suspended_at，不能登入）、其他（2、4、6、0、9）一般會員——照舊站 member/login.php：只擋 1／3／5 和負數；已經搬過的不再改（--refresh 才重寫） |
| profile | profiles | 性別、出生年、居住地、教會、職業、自我介紹；11/22 起另帶婚姻、子女、信仰、學歷、血型、菸酒、身高體重、語言／興趣／運動、金句、交友條件、戀愛觀問卷、真實姓名、市話、生日月日（只收新版選項裡的值）。舊站有、新版沒有的：個性小問答 q1～q10、交友目的、出生地、星座、LINE → 不搬（熊叔叔 11/22 TG 選甲） |
| photo（mainshow 2 通過、1 審核中） | profiles.photo_path（大頭照） | 重新轉成 600×600 JPEG、拿掉 EXIF；狀態 pending（要管理員審核） |
| certification（手機） | users.phone、phone_verified_at | 3 已認證、4 已過期照認證日搬；12 個月到期照新版規則；同一支手機已經在別的帳號就不搬 |

## 二、第二階段：要搬的資料（小芯建議的做法，🟠 要熊叔叔確認）

| 舊站表 | 筆數 | 新版 | 建議做法 |
|---|---|---|---|
| diary（日記） | 50,152（status 0：49,627、-1：525） | diaries | status 0 → 公開；status -1（後台隱藏）→ 先搬成「只有自己看得到」（🟠 暫定，等熊叔叔確認）；showup（後台推薦）新版沒有，不搬；pic → 日記照片（重新轉檔） |
| diary_reply（日記回覆） | 7,263 | diary_comments | status 0 搬、-1 不搬；不截斷（diary_comments.body 改 text，新版自己寫的還是限 500 字） |
| pray／pray_reply（「彼此代禱」，獨立的一頁） | 549／953 | diaries（標成代禱）＋ diary_comments | 新版代禱是日記的一種（A 禱告／代禱），所以舊站代禱搬成「代禱日記」 |
| photo（大頭照以外） | 31,503（含大頭照） | album_photos | 只搬 mainshow 0（一般照片）；-1（管理員退件的大頭照）不搬；舊站一人最多 10 張（含大頭照），新版相簿 9 張＋大頭照 1 張；相簿不用審核（10/29「1不用」） |
| relationship（好友） | 45,923 | friendships | 等級一樣（1 普通、2 聊天、3 真實）；舊站一對一列，新版也是一對一列（小的 id 在前）；新版已經有這一對就不動；成為好友的日期舊站沒有，用搬家那天 |
| guestbook（個人頁留言板） | 153,973 | notes（紙條） | 10/29「留言板＝傳紙條」：每則留言 → 一張紙條（留言者 → 頁主），有回覆的 → 再一張（頁主 → 留言者）；公開的、私密的都變紙條（紙條本來就只有雙方看得到） |
| gift（禮物） | 306,443 | gifts | 🔴 舊站 24 種（送女生 1–12、送男生 13–24，清單表沒有資料，只有圖 gift1～24.jpg），新版 12 種 → 要一張對照表；open=1 是「好人卡」（不想交往），新版沒有這個功能 → 🟠 不搬好人卡 |
| private_date（約會）＋ private_date_guestbook | 169＋302 | meetups | result 0 等回覆、1／2 準備參加、-1 婉拒、-2 有兩種：result_msg「超過約會時間未收到答覆」（data/check_if_expire.php）→ 等回覆（新版自己算成超過約會時間），其他（取消、沒參加）→ 取消、3 已參加；約會留言板 → meetup_messages（12/9 熊叔叔要新版也有留言板；匯出 --kind=dateguestbook，用 dateid 對約會，約會或留言的人沒搬、留言的人不是約會雙方的略過） |
| coin（積點紀錄）＋ basic.coin（目前積點） | 1,536,349 筆紀錄；15,903 位有積點、合計 1,995,198 點 | point_transactions、users.points | 建議只搬「目前積點」一筆（「舊站積點結轉」），紀錄不搬——舊站 type 0 有寫錯的資料、私密留言扣點新版沒有，逐筆對照容易對不起來 |
| testi（愛的見證） | 15（公開 10、待審 1、隱藏 4） | love_stories | status 1 → 公開、0 → 待審核、-1 → 不公開（照片也搬，以後要重新公開才有）；boyid／girlid → 男方、女方 |
| message（系統站內信） | 47,192 | — | 🟠 不搬：都是「你收到禮物」這類通知，新版改用推播／Email |
| forum、vote_guestbook、recommand、activity、aman | forum 2,039（其他沒數） | — | 🟠 新版沒有這些功能，不搬（要的話先匯出存檔） |

## 三、還沒決定的

1. 🔴 切換日（舊站要先停寫）——熊叔叔 10/30「切換日還沒確認」
2. 🔴 禮物 24 → 12 種的對照表（要看舊站 24 張圖）
3. 🟠 後台隱藏的日記、好人卡、約會留言板、站內信、論壇要不要搬
4. 🟠 社群會員（status 4）、特約作者（6）在新版當一般會員可以嗎
5. 🟠 照片 36G：新版正式站放在哪一台？照片要從 vm10 搬過去（或新版就在 vm10）
6. 筆數是 2026-10-30 14:3x 用 cora_ro 唯讀 COUNT 的；切換當天要重數一次

## 四、時間估計（切換當天）

- 匯出帳號：約 2 萬位 × bcrypt ≈ 16 分鐘（cora-lab 實測 1,203 位 57 秒）
- 照片：3 萬張重新轉檔，cora-lab 實測後補
- 其他表：一般 SQL；積點紀錄 153 萬筆、禮物 30 萬筆、留言 15 萬筆，如果只搬積點餘額，最大的是禮物和留言

## 五、照片：直接用舊站 R2 原檔，不搬（熊叔叔 11/22 TG 選甲）

熊叔叔：「之前就是為了新版才把照片都放去R2」。要用的照片全在舊站 R2 公開桶：相簿 20,364 張、大頭照 10,243 張、日記 7,472 張、見證 15 張。

- 匯出加 `--photo-ref`：不下載，只寫 `legacy:<目錄>/<檔名>`（目錄只收 member_photo/image、diary_pic、member_photo/testi_pic）。vm10 實測匯出三種內容 1 秒、0 個照片檔
- 新版存這個路徑；顯示時 `App\Support\PhotoStore::read()` 用 `LEGACY_PHOTO_URL`（舊站 R2_PUBLIC_URL）讀，檢查是圖片才送，一樣先過新版的權限檢查
- 新版手上沒有公開桶的寫入權限；公測期間舊站也還在用同一個檔，所以新版刪照片、管理員退件都只刪紀錄，不刪原檔
- 會員在新版重新上傳的照片照舊轉檔存進 avatars 磁碟（R2 私有桶 lu2026/）
- 原檔沒縮過：抽 39 張，26 張長邊超過 1200px、2 張帶 GPS 位置（舊站現在也是這樣公開）；之後要縮圖或去 GPS 另外做

舊做法（下載 → 轉檔 → 另存）一次要寫約 30 GB，vm10 只剩約 6 GB；`--images` 還留著，兩支匯出工具寫照片前都會檢查剩餘空間（`--min-free-gb`，預設 3），不夠就停（exit 3）。

## 六、久未登入段數帶入（切換當天順序）

- 🔴 切換當天：**最後一次匯出前，先在舊站跑完當天的 check_mail_queue**（h2019/ 排程那支），讓「排了還沒寄」（send=0）的久未登入信都寄出，再做最後一次 `legacy_export.php`。匯出把 send=0 也當成寄過；舊站排程停掉後才匯出的話，排了沒寄的人兩邊都收不到（小布 12/23 審 15bbab6 第 2 項，票 1221682184036567）
- 帶入規則：最後一封半年／一年通知信之後有登入就不帶；只靠 check_status 時，舊站最後登入要超過該段天數（180／365／730）才帶；check_status 3 記成 2（a79bae0）
- 新版久未登入功能 `ENABLED` 維持關閉，另案決定開啟時間

## 七、送禮回寫「轉人工」怎麼處理（Asana 1221048056233496；大沈 12/22、小布 12/23 審查）

`legacy:push-outbox` 寫舊站 gift 前，會先看舊站同一對、同一天有沒有已經在的那份。對得上（品項、換算後簡訊、台北送出時間三項全同，且沒被別份新版禮物綁走）就沿用；對不上就把那筆 outbox 標 `failed`、`last_error` 以「轉人工：」開頭，不自動重試。`beta-sync.sh` 看到 failed 會印 🔴、exit 3，每 15 分鐘一次，直到有人處理。

**誰處理**：小芯（公測值班）。下表「熊叔叔決定」的才 TG 問他；資料庫寫入照平常的權限走（小芯用 ccnda-db-run，或交熊叔叔 `mariadb -u root -p`）。

**先查**（不印簡訊內容；要比簡訊只比長度或 MD5）：

```sql
SELECT id, record_id, attempts, last_error FROM legacy_outbox WHERE model = 'Gift' AND status = 'failed';
-- 舊站（last_error 裡的 gift#N）
SELECT id, giftid, sender, sendee, send_timestamp, send_date, open, CHAR_LENGTH(message) AS len, MD5(message) AS md5 FROM gift WHERE id = N;
```

| last_error | 通常是什麼 | 怎麼處理 |
|---|---|---|
| 「舊站同一天已有 gift#N，簡訊／品項 不同」 | 會員同一天在舊站、新版各送了一份給同一人 | 舊站一天只能一份 → 新版這份**不寫回**，改 `skipped`。兩份都留在各自的站；舊站那份下一輪匯入會被新版唯一索引略過（新版看不到它），在票上記一筆 |
| 「…送出時間（舊站 X、新版換算 Y）不同」，品項、簡訊都一樣 | 多半是同一份：舊站那份是上次回寫寫進去的、時間被改過或時鐘差 | 確認雙方、日期、品項、簡訊 MD5 都對得上，就手動綁：`UPDATE gifts SET legacy_id = N WHERE id = <record_id> AND legacy_id IS NULL;` 再改 `skipped`。對不上就照上一列 |
| 「舊站同一天已有 2 份（gift#…）」 | 舊站自己就違反一天一份（舊資料） | 不寫回、改 `skipped`；TG 熊叔叔要不要清舊站重複的那份（熊叔叔決定） |
| 「舊站 gift#N 已經是新版禮物#M」 | 舊站那份已經匯入成新版 M；新版這份是同一天第二份 | 不寫回、改 `skipped` |

**改 skipped**（只改這一筆，last_error 前面留誰、哪天處理）：

```sql
UPDATE legacy_outbox SET status = 'skipped', last_error = CONCAT('人工略過 MM/DD 小芯：', last_error), updated_at = NOW()
WHERE id = <outbox id> AND status = 'failed';
```

同一份禮物後面若還有排著的 outbox，改完下一輪就會放行。每處理一筆，在 Asana 1221048056233496 留言（outbox id、哪一種、怎麼處理）。

**同時只跑一支**：指令自己有鎖（`storage/framework/legacy-push-outbox.lock`，flock）。手動下指令時剛好排程在跑，會印「另一支 legacy:push-outbox 正在跑，這次跳過」、回 0，等一下再下就好。

- **連續好幾輪都看到「跳過」**（sync.log 裡每 15 分鐘都是），就是有一支卡住一直拿著鎖：`fuser -v storage/framework/legacy-push-outbox.lock`（或 `lsof` 這個檔）查是哪個程序、跑多久了，確認是卡住的再停掉它
- **不要用 sudo 跑** `php artisan legacy:push-outbox`（或任何 artisan 指令）：鎖檔會變成 root 擁有，之後排程用 ubuntu 跑時開不了鎖檔。這時指令印 🔴、結束碼 4，beta-sync.sh 印 🔴、exit 1；修法是把鎖檔刪掉或改回 ubuntu 擁有（`sudo chown ubuntu: storage/framework/legacy-push-outbox.lock`），下一輪就恢復
