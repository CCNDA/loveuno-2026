#!/usr/bin/env bash
# deploy/deploy.sh 的測試：暫存沙盒裡架假 origin＋假正式目錄＋假站（php -S），artisan／備份／composer 用替身記錄呼叫順序。
# 不碰資料庫、不碰正式機、不碰 GitHub。只在開發機跑。
# 用法：bash deploy/test_deploy.sh        票：Asana 1221503519924735
set -uo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
DEPLOY="${DEPLOY_UNDER_TEST:-$REPO/deploy/deploy.sh}"  # 陰性對照時換成改壞的版本
T="$(mktemp -d)"; PORT=$((18900 + RANDOM % 800)); SPID=""
cleanup() { [ -n "$SPID" ] && kill "$SPID" 2>/dev/null; rm -rf "$T"; }
trap cleanup EXIT
pass=0; failn=0
ok()  { echo "PASS $1"; pass=$((pass+1)); }
bad() { echo "FAIL $1"; failn=$((failn+1)); }

git clone -q --bare "$REPO" "$T/origin.git"
git -C "$T/origin.git" branch -f main "$(git -C "$REPO" rev-parse HEAD)" >/dev/null
git -C "$T/origin.git" symbolic-ref HEAD refs/heads/main
git clone -q -b main "$T/origin.git" "$T/live"; git clone -q -b main "$T/origin.git" "$T/dev"
for d in live dev; do git -C "$T/$d" config user.email t@example.invalid; git -C "$T/$d" config user.name t; done
mkdir -p "$T/live/vendor" "$T/live/storage/logs"; echo '<?php' > "$T/live/vendor/autoload.php"; echo 'APP_ENV=testing' > "$T/live/.env"
: > "$T/live/storage/logs/laravel.log"

# 替身：每次呼叫記一行到 calls；STUB_FAIL=<步驟> 讓那一步失敗；STUB_LOG_ERROR=1 讓 config:cache 寫一筆 ERROR
cat > "$T/artisan" <<EOF
#!/bin/sh
echo "artisan \$*" >> "$T/calls"
[ "\$STUB_FAIL" = "\$1" ] && exit 3
[ "\$1" = config:cache ] && [ -n "\$STUB_LOG_ERROR" ] && echo "[x] staging.CRITICAL: boom" >> storage/logs/laravel.log
exit 0
EOF
cat > "$T/backup" <<EOF
#!/bin/sh
echo "backup" >> "$T/calls"
[ "\$STUB_FAIL" = backup ] && { echo "🔴 mysqldump 失敗"; exit 1; }
echo "2026-12-19 06:00:00 ✅ loveuno2026-20261219-060000.sql.gz 30M；刪掉超過 14 天的 1 份：loveuno2026-20261201-000000.sql.gz"
echo "BACKUP_FILE=/home/ubuntu/backups/loveuno2026/loveuno2026-20261219-060000.sql.gz"
echo "（測試：BACKUP_FILE 之後還有別的檔名）已刪 /home/ubuntu/backups/loveuno2026/loveuno2026-20261201-000000.sql.gz"
EOF
cat > "$T/composer" <<EOF
#!/bin/sh
echo "composer \$*" >> "$T/calls"
[ "\$STUB_FAIL" = composer ] && exit 2
exit 0
EOF
chmod +x "$T/artisan" "$T/backup" "$T/composer"

# 假站：首頁帶 css?v=<live 的 VERSION>（STALE=1 時故意帶舊版號）；/up、/login、/css/app.css 200；其他 404
cat > "$T/router.php" <<EOF
<?php
\$p = parse_url(\$_SERVER["REQUEST_URI"], PHP_URL_PATH);
\$v = trim(@file_get_contents("$T/live/VERSION"));
if (is_file("$T/stale")) \$v = "0.0.0";
if (is_file("$T/no_up") && \$p === "/up") { http_response_code(404); return; }
if (is_file("$T/maint503") && \$p === "/up" && !is_file("$T/live/fixed_t.txt")) { http_response_code(503); return; }
if (is_file("$T/forbidden")) { http_response_code(403); return; }
if (is_file("$T/home302") && \$p === "/") { header("Location: https://loveuno.com/", true, 302); return; }
if (is_file("$T/home404") && \$p === "/") { http_response_code(404); return; }
if (is_file("$T/home500") && \$p === "/" && !is_file("$T/live/fixed_home_t.txt")) { http_response_code(500); return; }
if (is_file("$T/redirect")) { header("Location: https://loveuno.com" . \$p, true, 302); return; }
if (\$p === "/") { echo '<link href="https://beta.loveuno.com/css/app.css?v=' . \$v . '">'; return; }
if (in_array(\$p, ["/up", "/login", "/css/app.css"])) { echo "ok"; return; }
if (is_file("$T/leak") && \$p === "/.env") { echo "APP_KEY=x"; return; }
http_response_code(404);
EOF
php -S 127.0.0.1:$PORT "$T/router.php" >"$T/phpS.log" 2>&1 &
SPID=$!; sleep 1

# RUN_URL 換目標網址；NO_URL=1 不帶 LU_URL；AUTO_OPTS=1 不帶 LU_CURL_OPTS（用腳本從網址推的預設）
run() { (
  cd "$T/live" && umask "${UM:-0002}" || exit 99
  export LU_ROOT="$T/live" ARTISAN="$T/artisan" BACKUP_BIN="$T/backup" COMPOSER_BIN="$T/composer"
  export LU_URL="${RUN_URL:-http://127.0.0.1:$PORT}" LU_CURL_OPTS=""
  [ -n "${NO_URL:-}" ] && unset LU_URL
  [ -n "${AUTO_OPTS:-}" ] && unset LU_CURL_OPTS
  bash "$DEPLOY") >"$T/out" 2>&1; echo $?; }
push_dev() { git -C "$T/dev" add -A && git -C "$T/dev" commit -qm "$1" && git -C "$T/dev" push -q origin main; }
bump() { echo "$1" > "$T/dev/VERSION"; }
head_live() { git -C "$T/live" rev-parse HEAD; }
calls() { if [ -r "$T/calls" ]; then tr '\n' ' ' < "$T/calls"; else echo "讀不到呼叫紀錄"; fi; }
reset_calls() { : > "$T/calls"; }

# 1 沒有新 commit：不備份、不 migrate，但重建快取，抽查全過
reset_calls
[ "$(run)" = 0 ] && grep -q "沒有新 commit" "$T/out" && [ "$(calls)" = "artisan config:cache artisan view:clear " ] && ok "1 沒有新 commit" || { bad "1 $(calls)"; cat "$T/out"; }

# 2 新 commit（含 migration）：順序要是 備份 → migrate → config:cache → view:clear，不跑 composer
mkdir -p "$T/dev/database/migrations"; echo '<?php return 1;' > "$T/dev/database/migrations/2026_12_19_000000_test.php"; bump 9.9.1; push_dev "新版 9.9.1"
reset_calls; want="$(git -C "$T/dev" rev-parse HEAD)"
[ "$(run)" = 0 ] && [ "$(head_live)" = "$want" ] && [ "$(calls)" = "backup artisan down --retry=30 artisan config:cache artisan migrate --force artisan view:clear artisan up " ] \
  && grep -q "這次有新 migration" "$T/out" && grep -q "?v=9.9.1（新版已生效）" "$T/out" && ok "2 順序對、新版生效" || { bad "2 $(calls)"; cat "$T/out"; }

# 3 新版有語法錯誤：不備份、不 merge
before="$(head_live)"; printf '<?php\nfunction (\n' > "$T/dev/app_broken_test.php"; bump 9.9.2; push_dev "壞檔"
reset_calls
[ "$(run)" = 1 ] && [ "$(head_live)" = "$before" ] && [ -z "$(calls)" ] && grep -q "正式目錄沒有更新" "$T/out" && ok "3 語法錯誤擋在備份與上線前" || { bad "3 $(calls)"; cat "$T/out"; }
git -C "$T/dev" rm -q app_broken_test.php; push_dev "拿掉壞檔"

# 4 備份失敗：停、正式目錄不動、不印回滾（還沒動）
reset_calls
[ "$(STUB_FAIL=backup run)" = 1 ] && [ "$(head_live)" = "$before" ] && grep -q "備份失敗" "$T/out" && ! grep -q "git reset --hard" "$T/out" && ok "4 備份失敗不上線" || { bad "4"; cat "$T/out"; }

# 5 migrate 失敗（這次有新 migration）：回滾順序 rollback → reset → config:cache → up，附備份檔
echo '<?php return 2;' > "$T/dev/database/migrations/2026_12_19_000001_test2.php"; bump 9.9.3; push_dev "又一支 migration"
reset_calls
rc5="$(STUB_FAIL=migrate run)"
o5="$(grep -n -E "migrate:rollback|git reset --hard ${before:0:12}|config:cache &&|artisan up|/home/ubuntu/backups/loveuno2026/loveuno2026-20261219-060000.sql.gz（會蓋掉" "$T/out" | cut -d: -f1 | tr '\n' ' ')"
[ "$rc5" != 0 ] && [ "$(echo $o5 | wc -w)" = 5 ] && [ "$o5" = "$(echo $o5 | tr ' ' '\n' | sort -n | tr '\n' ' ')" ] && grep -q "這次 1 支新 migration" "$T/out" \
  && ok "5 migrate 失敗：回滾 4 步順序對、附備份檔" || { bad "5 行號 $o5"; cat "$T/out"; }
git -C "$T/live" reset -q --hard "$before"

# 6 composer.lock 有變：跑 composer；composer 失敗要印回滾＋composer 提示
echo "" >> "$T/dev/composer.lock"; push_dev "lock 變了"
reset_calls
[ "$(STUB_FAIL=composer run)" != 0 ] && grep -q "composer install --no-dev.*（這次 composer.lock 有變）" "$T/out" && grep -q "git reset --hard ${before:0:12}" "$T/out" && ok "6 composer 失敗印回滾" || { bad "6"; cat "$T/out"; }
git -C "$T/live" reset -q --hard "$before"
reset_calls
[ "$(run)" = 0 ] && grep -q "composer install --no-dev" "$T/calls" && ok "6b lock 有變跑 composer install --no-dev" || { bad "6b $(calls)"; cat "$T/out"; }
before="$(head_live)"

# 5b 沒有新 migration 的部署不進維護模式
[ "$(run)" = 0 ] || { bad "5b 前置：帶 migration 的版本應能部署"; cat "$T/out"; }
echo z >> "$T/dev/README_t.txt"; push_dev "沒有 migration 的版本"
reset_calls; [ "$(run)" = 0 ] && ! grep -q "artisan down" "$T/calls" && ok "5b 沒有新 migration 不 down" || { bad "5b $(calls)"; cat "$T/out"; }
before="$(head_live)"

# 5c 改到已經存在的 migration：停、正式目錄不動
before5c="$(head_live)"; echo '// 改' >> "$T/dev/database/migrations/2026_12_19_000000_test.php"; push_dev "改舊 migration"
reset_calls
[ "$(run)" = 1 ] && grep -q "改到已經存在的 migration" "$T/out" && [ "$(head_live)" = "$before5c" ] && [ -z "$(calls)" ] && ok "5c 改舊 migration 擋下" || { bad "5c $(calls)"; cat "$T/out"; }
git -C "$T/dev" revert --no-edit HEAD >/dev/null && git -C "$T/dev" push -q origin main
[ "$(run)" = 0 ] || { bad "5c 收尾"; cat "$T/out"; }; before="$(head_live)"

# 5d 有路由快取：停
touch "$T/live/bootstrap/cache/routes-v7.php" 2>/dev/null || { mkdir -p "$T/live/bootstrap/cache"; touch "$T/live/bootstrap/cache/routes-v7.php"; }
[ "$(run)" = 1 ] && grep -q "路由或事件快取" "$T/out" && ok "5d 有路由快取擋下" || { bad "5d"; cat "$T/out"; }
rm -f "$T/live/bootstrap/cache/routes-v7.php"

# 7 umask 不是 0002：停
[ "$(UM=0077 run)" = 1 ] && grep -q "umask 是 0077" "$T/out" && ok "7 umask 不對擋下" || { bad "7"; cat "$T/out"; }

# 8 手改追蹤檔：停
echo x >> "$T/live/VERSION"
[ "$(run)" = 1 ] && grep -q "未提交的修改" "$T/out" && ok "8 手改擋下" || { bad "8"; cat "$T/out"; }
git -C "$T/live" checkout -q -- VERSION

# 9 beta-sync 正在跑：停；tail 它的 log 不算
( exec -a "/bin/bash /home/ubuntu/loveuno-2026/tools/beta-sync.sh inc" sleep 30 ) & F1=$!; sleep 0.3
[ "$(run)" = 1 ] && grep -q "beta-sync／backup-db 正在跑" "$T/out" && ok "9 beta-sync 在跑擋下" || { bad "9"; cat "$T/out"; }
kill "$F1" 2>/dev/null; wait "$F1" 2>/dev/null
( exec -a "tail -f tools/beta-sync.sh.log" sleep 30 ) & F2=$!; sleep 0.3
[ "$(run)" = 0 ] && ok "9b tail log 不誤擋" || { bad "9b"; cat "$T/out"; }
kill "$F2" 2>/dev/null; wait "$F2" 2>/dev/null

# 15 從 ssh 下指令時，自己的祖先命令列含 tools/backup-db.sh：不能把自己當成排程而停（12/19 實跑踩到）
reset_calls
r15=$(T="$T" PORT="$PORT" DEPLOY="$DEPLOY" bash -c "$(declare -f run); run; : tools/backup-db.sh x")
[ "$r15" = 0 ] && ! grep -q "正在跑，停止部署" "$T/out" && ok "15 祖先命令列含 backup-db.sh 不會誤擋" || { bad "15"; cat "$T/out"; }

# 16 另一個無關程序真的在跑 tools/backup-db.sh：要停（陰性對照，確定沒把檢查整個拿掉）
bash -c 'sleep 30; : tools/backup-db.sh x' & BPID=$!
sleep 0.3
r16=$(run)
pkill -P "$BPID" 2>/dev/null; kill "$BPID" 2>/dev/null; wait "$BPID" 2>/dev/null
[ "$r16" != 0 ] && grep -q "正在跑，停止部署" "$T/out" && ok "16 別的程序在跑 backup-db.sh 會停" || { bad "16"; cat "$T/out"; }

# 10 設定快取沒生效（首頁版號是舊的）：要報錯
touch "$T/stale"
[ "$(run)" = 1 ] && grep -q "首頁 css 沒有 ?v=" "$T/out" && ok "10 版號沒生效會報錯" || { bad "10"; cat "$T/out"; }
rm -f "$T/stale"

# 11 部署中 laravel.log 多了 ERROR：要報錯
[ "$(STUB_LOG_ERROR=1 run)" = 1 ] && grep -q "laravel.log 多了 1 筆 ERROR 以上" "$T/out" && ok "11 新 ERROR 會報錯" || { bad "11"; cat "$T/out"; }

# 12 機密被服務到：要報錯
touch "$T/leak"
[ "$(run)" = 1 ] && grep -q "/.env .*被服務到了" "$T/out" && ok "12 機密外露會報錯" || { bad "12"; cat "$T/out"; }
rm -f "$T/leak"

# 13 分岔：停
git -C "$T/live" commit -q --allow-empty -m "主機自己的 commit"; echo y >> "$T/dev/README_t.txt"; push_dev "又一版"
[ "$(run)" = 1 ] && grep -q "不能 fast-forward" "$T/out" && ok "13 分岔擋下" || { bad "13"; cat "$T/out"; }
git -C "$T/live" reset -q --hard "$before"

# 17 沒帶 LU_URL：動手前就停（不備份、不 merge）
echo w >> "$T/dev/README_t.txt"; push_dev "部署目標測試用新版"
before17="$(head_live)"; reset_calls
[ "$(NO_URL=1 run)" = 1 ] && grep -q "沒有指定部署目標" "$T/out" && [ "$(head_live)" = "$before17" ] && [ -z "$(calls)" ] \
  && ok "17 沒帶 LU_URL 動手前就停" || { bad "17 $(calls)"; cat "$T/out"; }

# 18 目標站轉址（切換後的公測站）：動手前就停（陰性對照：舊版會 merge 完才在抽查失敗）
touch "$T/redirect"; reset_calls
[ "$(run)" = 1 ] && grep -q "會轉址到 https://loveuno.com/up" "$T/out" && [ "$(head_live)" = "$before17" ] && [ -z "$(calls)" ] \
  && ok "18 目標站轉址動手前就停" || { bad "18 $(calls)"; cat "$T/out"; }
rm -f "$T/redirect"

# 18b 目標站 /up 是 404（切換前的 loveuno.com 還是舊站）：動手前就停
touch "$T/no_up"; reset_calls
[ "$(run)" = 1 ] && grep -q "不是新版愛諾園" "$T/out" && [ "$(head_live)" = "$before17" ] && [ -z "$(calls)" ] \
  && ok "18b 目標站不是新版站動手前就停" || { bad "18b $(calls)"; cat "$T/out"; }
rm -f "$T/no_up"

# 18c／18d /up 正常、首頁卻轉走或 404：動手前就停（小鹿 1/2；陰性對照：舊版只看 /up，會備份＋merge 完才在抽查失敗）
for k in 302 404; do
  touch "$T/home$k"; reset_calls
  [ "$(run)" = 1 ] && grep -q "目標站 http://127.0.0.1:$PORT/up -> 200" "$T/out" && grep -q "!! http://127.0.0.1:$PORT/ 回 $k" "$T/out" \
    && [ "$(head_live)" = "$before17" ] && [ -z "$(calls)" ] \
    && ok "18c /up 正常、首頁 $k：動手前就停，沒備份沒合併" || { bad "18c 首頁 $k $(calls)"; cat "$T/out"; }
  rm -f "$T/home$k"
  [ "$(head_live)" = "$before17" ] || git -C "$T/live" reset -q --hard "$before17"
done

# 19 LU_URL 帶路徑或結尾斜線：停
[ "$(RUN_URL="http://127.0.0.1:$PORT/" run)" = 1 ] && grep -q "只寫到網域" "$T/out" && [ "$(head_live)" = "$before17" ] \
  && ok "19 LU_URL 結尾斜線擋下" || { bad "19"; cat "$T/out"; }

# 20 沒帶 LU_CURL_OPTS：預設 --resolve 要跟著 LU_URL 的網域與埠（不能寫死 beta），經本機連到假站、部署成功
reset_calls
[ "$(RUN_URL="http://loveuno.test:$PORT" AUTO_OPTS=1 run)" = 0 ] && [ "$(head_live)" != "$before17" ] && grep -q "目標站 http://loveuno.test:$PORT/up -> 200" "$T/out" \
  && ok "20 預設 --resolve 跟著 LU_URL" || { bad "20 $(calls)"; cat "$T/out"; }
before="$(head_live)"

# 21 目標站 /up 回 503（上次部署壞掉／維護模式）：照樣部署，新版修好後抽查通過（小雙 12/27：5xx 要能再部署修好）
touch "$T/maint503"; echo fix > "$T/dev/fixed_t.txt"; push_dev "修好 /up 的新版"
reset_calls; before21="$(head_live)"
[ "$(run)" = 0 ] && grep -q "目標站 http://127.0.0.1:$PORT/up -> 503" "$T/out" && [ "$(head_live)" != "$before21" ] \
  && ok "21 /up 503 照樣部署並修好" || { bad "21 $(calls)"; cat "$T/out"; }
rm -f "$T/maint503"

# 21b /up 正常、首頁 500（上一版首頁壞掉）：照樣部署，新版修好後抽查通過
touch "$T/home500"; echo fix > "$T/dev/fixed_home_t.txt"; push_dev "修好首頁的新版"
reset_calls; before21b="$(head_live)"
[ "$(run)" = 0 ] && grep -q "目標站 http://127.0.0.1:$PORT/ -> 500" "$T/out" && [ "$(head_live)" != "$before21b" ] \
  && ok "21b 首頁 500 照樣部署並修好" || { bad "21b $(calls)"; cat "$T/out"; }
rm -f "$T/home500"

# 22 目標站回 403（打到別的預設站台）：動手前就停（小雙 12/27：非 404 的 4xx 也要停）
echo v >> "$T/dev/README_t.txt"; push_dev "403 測試用新版"
touch "$T/forbidden"; reset_calls; before22="$(head_live)"
[ "$(run)" = 1 ] && grep -q "回 403" "$T/out" && [ "$(head_live)" = "$before22" ] && [ -z "$(calls)" ] \
  && ok "22 目標站 403 動手前就停" || { bad "22 $(calls)"; cat "$T/out"; }
rm -f "$T/forbidden"

# 23 LU_URL 網域帶怪字元：停（小雙 12/27 建議：hostport 白名單）
[ "$(RUN_URL="http://127.0.0.1:$PORT?x" run)" = 1 ] && grep -q "網域格式不對" "$T/out" && [ "$(head_live)" = "$before22" ] \
  && ok "23 LU_URL 怪字元擋下" || { bad "23"; cat "$T/out"; }

# 14 站沒回應（000）：動手前就停，不備份、不 merge（小雙 12/27：連不到時 deploy.sh 修不好，不能做完才失敗）
kill "$SPID"; wait "$SPID" 2>/dev/null; SPID=""; reset_calls
[ "$(run)" = 1 ] && grep -q "沒有回應" "$T/out" && [ "$(head_live)" = "$before22" ] && [ -z "$(calls)" ] \
  && ok "14 站沒回應動手前就停" || { bad "14 $(calls)"; cat "$T/out"; }

echo "通過 $pass／失敗 $failn"
[ "$failn" -eq 0 ]
