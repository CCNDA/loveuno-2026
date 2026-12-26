# 切換過渡頁 Worker

1/1 切換期間放在 Cloudflare 最前面的過渡頁（Asana 1221841340671021）。

- `MODE=block`：一般訪客看到「愛諾園正在搬家」，回 **503＋Retry-After＋noindex＋no-store**，請求不會到原站。
- 會放行、照常轉給原站的有三種：
  - 辦公室 IP（`ALLOW_IPS`）
  - 帶通行 cookie 的同工
  - 健康檢查路徑（`HEALTH_PATHS`，預設 `/up`）
- `MODE` 不是 `block`：全部照常轉給原站，Worker 等於不存在。這就是「一個開關放行」。

原站自己的保護照舊：舊站 nginx 503、新站 `artisan down`。Worker 只是讓對外畫面一致，而且有預計開放時間。

## 設定

| 名稱 | 種類 | 說明 |
|---|---|---|
| `MODE` | 變數 | `block` 才擋；其他值或沒設＝放行 |
| `CUTOVER_KV` | KV 綁定（選用） | 有綁就優先讀 key `mode`。改這一筆就生效，不用重新部署，但全球同步可能要約一分鐘 |
| `ALLOW_IPS` | 變數 | 逗號分隔，可寫 CIDR，IPv4／IPv6 都可以。**真的 IP 不進 repo**。寫壞的項目（例如尾巴多一個 `/`、前綴超出範圍、多段斜線）會被略過並記一行警告，不會放行全部；設完請用辦公室外的網路確認看到的是過渡頁 |
| `PASS_TOKEN` | secret | 同工通行碼；沒設就不能用 cookie 通行。請用 `openssl rand -hex 24` 產生，不要自己想短碼（通行頁沒有次數限制，安全靠長度） |
| `UNTIL` | 變數（選用） | 預計開放時間，ISO 8601 帶時區，例 `2027-01-01T15:00:00+08:00`。頁面顯示台灣時間，Retry-After 照它算（過期給 300 秒，最多一天） |
| `HEALTH_PATHS` | 變數（選用） | 逗號分隔，預設 `/up` |
| `SUPPORT_EMAIL` | 變數（選用） | 預設 `support@loveuno.com` |

路由只掛 `loveuno.com/*` 和 `www.loveuno.com/*`，**不要掛 `legacy.loveuno.com`**，那裡有 Cloudflare Access。

## 同工通行

1. 打開 `https://loveuno.com/__cutover-pass`，輸入通行碼。
2. 輸入正確會拿到 cookie `lu_cutover_pass`，兩天有效，有 HttpOnly、Secure、SameSite=Lax。

cookie 裡放的是通行碼的 HMAC，不是通行碼本身。換通行碼以後，舊 cookie 就失效了。

這只是過 Worker 這一關。要進新站，還是要帶新站自己 `artisan down` 的 secret cookie（切換手冊 T-0-2、T-0-11）。

## 為什麼不是 block 就放行

設錯值（打錯字、KV 讀不到）時，選擇讓網站照常通，而不是整站被過渡頁蓋住。切換中的資料安全靠原站的 503 和 `artisan down`，不靠 Worker。KV 讀取失敗時退回 `MODE`。

## 測試

```sh
cd deploy/cutover-worker && node --test   # Node 20 以上，不用裝套件
```

測試裡的 IP 都是文件保留位址（RFC 5737、RFC 3849）。

## 切換當天

- 啟用：`MODE` 改 `block`（或 KV `mode` 改 `block`），設好 `UNTIL`。
- 開放：改回 `open`。
- 退回：同樣改回 `open`，必要時再把路由拿掉。
- 驗證：
  - 不帶 cookie、從外部網路打 `/` 是 503，內文有「愛諾園正在搬家」。
  - 辦公室網路打 `/` 會到原站。
  - `/up` 會到原站。
