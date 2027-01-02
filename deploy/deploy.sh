#!/usr/bin/env bash
# 新版愛諾園公測站（beta.loveuno.com）部署：從 GitHub 拉 main，先驗再上，逐項自我證明
# 用法（vm10，ubuntu，不用 sudo）：cd /home/ubuntu/loveuno-2026 && LU_URL=<部署目標網址> ./deploy/deploy.sh
#   1/1 切換前：LU_URL=https://beta.loveuno.com；T-0-14 開站後：LU_URL=https://loveuno.com
#   LU_URL 必帶、沒有預設（Asana 1221831908994223，小薇 R-vera-1225-12 風險一）：切換後公測站轉址到正式站，
#   原本預設打 beta 要求 200 會整批判失敗；而且是 merge、migrate 都做完才發現。現在動手前先探 /up，轉址就停。
# 票：Asana 1221503519924735（比照書目網 deploy.sh；熊叔叔 12/15 核准①）；骨架同 poc_taiwanbible deploy/deploy.sh（小布 12/19 審過 b241e05）
#
# 順序（lu26-beta-deploy-config-cache 記憶）：檢查 → fetch → 暫存目錄 php -l → 整庫備份 → merge --ff-only
#   → composer install（lock 有變才跑）→ config:cache → migrate --force → view:clear → 抽查（小布 12/19：config:cache 要在 migrate 前）
#   - config:cache 一定要跑：公測站有設定快取，沒重建的話 config／.env 改動不生效也不報錯（12/1 踩過）
#   - 整庫備份用 tools/backup-db.sh（讀 ~/.my.cnf，驗 gzip＋Dump completed）；失敗就停，正式目錄還沒動
#   - 不設 umask（umask-and-deploy-verify：077 讓 artisan 快取寫出 600 → 500）；但開跑前檢查目前 umask 是 0002
#   - beta-sync（每 15 分鐘）、backup-db（每天）正在跑就不部署；長步驟（composer、migrate）前再檢查一次（小布 12/19 建議②）
#   - MERGED=1 在 merge 之前就設，merge 半途失敗也印回滾（小布 12/19 建議①）
#   - lock 有變時，merge 到 composer 跑完之間是「新程式配舊 vendor」，會有幾秒錯誤，已知
#   - 有新 migration 才 artisan down，view:clear 後 up；失敗時 trap 提示 up（小布 12/19）
#   - 回滾順序：新程式 migrate:rollback → git reset → composer → config:cache＋view:clear → up（小布 12/19）
#   - 抽查要驗「新版真的生效」：首頁 css 的 ?v= 要等於新 VERSION；laravel.log 不能多出 ERROR
#
# ★ 全部包在 main() 裡再呼叫，是刻意的，不要攤平（pull 會換掉腳本自己）。
#
# 環境變數：LU_URL（必帶，只寫到網域，例 https://loveuno.com）、LU_ROOT（預設 /home/ubuntu/loveuno-2026）、
#   LU_CURL_OPTS（預設 -k --resolve <LU_URL 的網域>:<埠>:127.0.0.1，連本機；用 -k 沒有中間人問題）、
#   COMPOSER_BIN（預設 composer）、ARTISAN（預設 php artisan）、BACKUP_BIN（預設 ./tools/backup-db.sh）
set -euo pipefail

ROOT=""; BEFORE=""; MERGED=0; LOCK_CHANGED=0; MIGRATED=0; DOWN=0; NEWMIGS=0; BACKUP_FILE=""; TMP=""
on_exit() {
  local rc=$?
  [ -n "$TMP" ] && rm -rf "$TMP"
  if [ "$rc" -ne 0 ] && [ "$MERGED" = 1 ]; then
    echo ""
    echo "!! 開始更新正式目錄之後失敗（exit $rc）。照順序回上一版（cd $ROOT）："
    local n=1
    if [ "$MIGRATED" = 1 ] && [ "$NEWMIGS" -gt 0 ]; then
      echo "   $n. 【趁新程式還在】php artisan migrate:status，看這次 $NEWMIGS 支新 migration 跑到哪"; n=$((n+1))
      echo "   $n. 有跑成的才退：php artisan migrate:rollback --step=<跑成的支數>（DDL 不在交易裡，中途失敗可能只做一半）"; n=$((n+1))
    fi
    echo "   $n. git reset --hard ${BEFORE:0:12}"; n=$((n+1))
    [ "$LOCK_CHANGED" = 1 ] && { echo "   $n. composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader（這次 composer.lock 有變）"; n=$((n+1)); }
    echo "   $n. php artisan config:cache && php artisan view:clear（設定快取是新程式建的，reset 後一定要重建）"; n=$((n+1))
    [ "$DOWN" = 1 ] && { echo "   $n. php artisan up（部署時進了維護模式，站現在是關著的）"; n=$((n+1)); }
    [ "$MIGRATED" = 1 ] && echo "   退不乾淨才用整庫備份：${BACKUP_FILE:-（備份檔）}（會蓋掉部署後的會員資料，最後手段）"
  fi
  return "$rc"
}
trap on_exit EXIT

main() {
  ROOT="${LU_ROOT:-/home/ubuntu/loveuno-2026}"
  local URL="${LU_URL:-}"
  if [ -z "$URL" ]; then
    echo "!! 沒有指定部署目標：請帶 LU_URL，停止（什麼都還沒動）"
    echo "   1/1 切換前：LU_URL=https://beta.loveuno.com ./deploy/deploy.sh"
    echo "   T-0-14 開站後：LU_URL=https://loveuno.com ./deploy/deploy.sh"
    exit 1
  fi
  local hostport="${URL#*://}" host port
  case "$URL" in http://*|https://*) ;; *) echo "!! LU_URL 要以 http:// 或 https:// 開頭：$URL，停止"; exit 1 ;; esac
  case "$hostport" in ""|*/*) echo "!! LU_URL 只寫到網域（不要結尾斜線或路徑）：$URL，停止"; exit 1 ;; esac
  # 白名單：只收 網域[:埠]，空白、?、# 等怪字元都擋（後面 $CURL_OPTS 沒加引號，怪字元會被拆詞；小雙 12/27 建議）
  [[ "$hostport" =~ ^[A-Za-z0-9.-]+(:[0-9]{1,5})?$ ]] || { echo "!! LU_URL 的網域格式不對（只能有英數、點、減號，加上 :埠）：$URL，停止"; exit 1; }
  host="${hostport%%:*}"
  if [ "$hostport" != "$host" ]; then port="${hostport##*:}"; elif [ "${URL%%://*}" = https ]; then port=443; else port=80; fi
  local CURL_OPTS="${LU_CURL_OPTS--k --resolve ${host}:${port}:127.0.0.1}"
  local COMPOSER="${COMPOSER_BIN:-composer}"
  local ARTISAN="${ARTISAN:-php artisan}"
  local BACKUP="${BACKUP_BIN:-./tools/backup-db.sh}"
  local fail=0 AFTER f
  cd "$ROOT"

  # shellcheck disable=SC2086
  code() { curl -s $CURL_OPTS -o /dev/null -m 20 -w "%{http_code}" "${URL}$1" || true; }
  check_ok() { # $1=路徑 $2=說明
    local c; c="$(code "$1")"
    if [ "$c" = 200 ]; then printf 'OK   %-28s -> %s  %s\n' "$1" "$c" "$2"
    else printf '!!   %-28s -> %s（期望 200）  %s\n' "$1" "$c" "$2"; fail=1; fi
  }
  check_blocked() {
    local c; c="$(code "$1")"
    case "$c" in
      2??|3??) printf '!!   %-28s -> %s 被服務到了！  %s\n' "$1" "$c" "$2"; fail=1 ;;
      *)       printf 'OK   %-28s -> %s 已擋下  %s\n' "$1" "$c" "$2" ;;
    esac
  }
  busy_check() { # 共用排程正在跑就停
    local running
    # 排除自己和所有祖先程序：從 ssh 下指令時，bash -c 的命令列可能含這兩個字串（12/19 實跑時比對到自己就停了）
    local chain=" " p=$$
    while :; do case "$p" in ""|*[!0-9]*) break;; esac; [ "$p" -gt 1 ] || break; chain="$chain$p "; p="$(ps -o ppid= -p "$p" 2>/dev/null | tr -d ' ')"; done
    running="$(pgrep -af 'tools/(beta-sync|backup-db)\.sh([[:space:]]|$)' | grep -v pgrep | awk -v c="$chain" 'index(c, " " $1 " ") == 0' || true)"
    if [ -n "$running" ]; then
      echo "!! beta-sync／backup-db 正在跑，停止部署（等它跑完再來）："; echo "$running"; exit 1
    fi
  }
  # 不綁 APP_ENV（staging.ERROR 也算），連 CRITICAL 以上一起數；log 是單一檔 laravel.log（vm10 LOG_STACK=single，12/19 查）
  local ERRPAT='\.(ERROR|CRITICAL|ALERT|EMERGENCY):'
  errcount() { grep -c -E "$ERRPAT" storage/logs/laravel.log 2>/dev/null || true; }

  echo "===== 部署前狀態 ====="
  BEFORE="$(git rev-parse HEAD)"
  echo "HEAD    = ${BEFORE:0:7}  VERSION = $(cat VERSION)"
  if [ "$(umask)" != 0002 ]; then echo "!! umask 是 $(umask)，不是 0002：artisan 寫出的快取 www-data 會讀不到，停止"; exit 1; fi
  if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "!! 主機工作區有未提交的修改，停止部署："; git status --short --untracked-files=no; exit 1
  fi
  busy_check
  local missing=0
  for f in .env vendor/autoload.php; do
    if [ -e "$f" ]; then echo "OK   $f"; else echo "缺少 $f"; missing=1; fi
  done
  [ "$missing" -eq 0 ] || { echo "!! 缺檔，停止"; exit 1; }
  # 路由／事件快取：12/19 公測站沒有；有的話這支腳本沒處理到，新路由會不生效，先停（小布 12/19 第 3 點）
  if compgen -G 'bootstrap/cache/routes-*.php' >/dev/null || [ -e bootstrap/cache/events.php ]; then
    echo "!! bootstrap/cache 有路由或事件快取，這支腳本沒處理，停止（要的話改成 php artisan optimize）"; exit 1
  fi
  # 目標站動手前先探，merge 之前就決定要不要停（小雙 12/27 二審：只讓 200 與 5xx 繼續）
  #   200：正常。5xx：上次部署壞掉（500/502）或停在維護模式（artisan down 回 503），要能再部署把它修好，照樣繼續、部署後抽查再驗。
  #   3xx：LU_URL 填成已經轉走的站（例如切換後的公測站）。404：不是新版站（例如切換前的 loveuno.com）。
  #   其他 4xx（400/403/421）與 000（連不到、TLS 失敗、nginx 444）：多半是打錯網域或埠，送到了別的預設站台；
  #   deploy.sh 不會修 nginx／vhost／埠，繼續做完備份＋merge＋migrate 也一定在抽查失敗，所以動手前就停。
  # /up 和首頁都要看：/up 正常、首頁卻轉走或 404 的站（例如站台規則分開寫），也要在備份前就停（小鹿 1/2 審 2.1.1）
  local pre code p
  for p in /up /; do
    # shellcheck disable=SC2086
    pre="$(curl -s $CURL_OPTS -o /dev/null -m 20 -w '%{http_code} %{redirect_url}' "${URL}${p}" || true)"
    code="${pre%% *}"
    case "$code" in
      200) echo "OK   目標站 ${URL}${p} -> 200" ;;
      5[0-9][0-9]) echo "注意 目標站 ${URL}${p} -> ${code}（5xx：可能是上次部署壞掉或停在維護模式，照樣繼續，部署後抽查會再驗）" ;;
      3[0-9][0-9]) echo "!! ${URL}${p} 回 ${code}，會轉址到 ${pre#* }"
          echo "   部署目標填錯了（1/1 切換後公測站會轉到正式站：要用 LU_URL=https://loveuno.com），停止（什麼都還沒動）"; exit 1 ;;
      404) echo "!! ${URL}${p} 回 404：那裡不是新版愛諾園（/up 或首頁不存在），停止（什麼都還沒動）"; exit 1 ;;
      4[0-9][0-9]) echo "!! ${URL}${p} 回 ${code}：多半是網域或埠打錯、送到了別的預設站台，停止（什麼都還沒動）"; exit 1 ;;
      000|"") echo "!! ${URL}${p} 沒有回應（連不到、TLS 失敗或被 nginx 直接斷線）：檢查 LU_URL 的網域與埠、nginx 是否在跑，停止（什麼都還沒動）"; exit 1 ;;
      *) echo "!! ${URL}${p} 回不認得的狀態碼 ${code}，停止（什麼都還沒動）"; exit 1 ;;
    esac
  done
  local err_before; err_before="$(errcount)"

  echo ""
  echo "===== git fetch ====="
  git fetch origin main
  AFTER="$(git rev-parse FETCH_HEAD)"
  if [ "$BEFORE" = "$AFTER" ]; then
    echo "(沒有新 commit，只做線上抽查)"
  else
    if ! git merge-base --is-ancestor "$BEFORE" "$AFTER"; then
      echo "!! 主機 HEAD 不在 origin/main 歷史裡（不能 fast-forward），停止部署"; exit 1
    fi
    echo "新 commit："; git log --oneline "$BEFORE..$AFTER"
    local migs modmigs
    modmigs="$(git diff --name-only --diff-filter=M "$BEFORE" "$AFTER" -- database/migrations)"
    if [ -n "$modmigs" ]; then
      echo "!! 改到已經存在的 migration（已跑過的不會重跑，多半是改錯地方），停止："; echo "$modmigs"; exit 1
    fi
    migs="$(git diff --name-only --diff-filter=A "$BEFORE" "$AFTER" -- database/migrations)"
    if [ -n "$migs" ]; then NEWMIGS="$(grep -c . <<<"$migs")"; echo "這次有新 migration（$NEWMIGS 支）："; echo "$migs"; fi

    echo ""
    echo "===== 新版 PHP 語法檢查（在暫存目錄，正式目錄還沒動）====="
    local err=0
    TMP="$(mktemp -d)"
    git archive "$AFTER" | tar -x -C "$TMP"
    while IFS= read -r -d '' f; do
      php -l "$f" >/dev/null 2>&1 || { echo "語法錯誤：${f#"$TMP"/}"; php -l "$f" 2>&1 | sed "s#$TMP/##" || true; err=1; }
    done < <(find "$TMP" -name '*.php' -not -path "$TMP/vendor/*" -print0)
    rm -rf "$TMP"; TMP=""
    if [ "$err" -ne 0 ]; then echo "!! 新版有語法錯誤，正式目錄沒有更新，停止"; exit 1; fi
    echo "全部通過"

    echo ""
    echo "===== 整庫備份（失敗就停，正式目錄還沒動）====="
    local blog; blog="$($BACKUP 2>&1)" || { echo "$blog"; echo "!! 備份失敗，停止"; exit 1; }
    echo "$blog"
    BACKUP_FILE="$(sed -n 's/^BACKUP_FILE=//p' <<<"$blog" | tail -1)"   # backup-db.sh 最後一行固定格式（小布 12/19 第 4 點）
    [ -n "$BACKUP_FILE" ] || { echo "!! 看不出備份檔名，停止"; exit 1; }

    echo ""
    echo "===== 更新正式目錄 ====="
    git diff --quiet "$BEFORE" "$AFTER" -- composer.lock || LOCK_CHANGED=1
    busy_check
    # 有新 migration 才進維護模式（新程式配舊 schema 那段才會真的壞；小布 12/19）；沒有就不 down
    if [ "$NEWMIGS" -gt 0 ]; then DOWN=1; $ARTISAN down --retry=30; fi
    MERGED=1
    git merge --ff-only "$AFTER"

    if [ "$LOCK_CHANGED" = 1 ]; then
      echo ""; echo "===== composer.lock 有變：composer install ====="
      "$COMPOSER" install --no-dev --no-interaction --prefer-dist --optimize-autoloader
    fi

    # 先重建設定快取再 migrate：設定有快取時 artisan 不讀 .env／config，舊快取會讓 migrate 連錯而不報錯（小布 12/19 第 2 點）
    echo ""; echo "===== config:cache（migrate 之前）====="
    $ARTISAN config:cache
    echo ""; echo "===== migrate ====="
    busy_check
    MIGRATED=1
    $ARTISAN migrate --force
  fi

  echo ""; echo "===== 重建快取 ====="
  [ "$BEFORE" = "$(git rev-parse HEAD)" ] && $ARTISAN config:cache   # 有更新的話 migrate 前已經建過
  $ARTISAN view:clear
  # 常駐 queue worker：12/19 公測站沒有（schedule:run 每分鐘重新啟動，會跑到新程式）；有的話要叫它重啟
  if pgrep -f 'artisan (queue:work|queue:listen|horizon)' >/dev/null; then $ARTISAN queue:restart; fi
  if [ "$DOWN" = 1 ]; then $ARTISAN up; DOWN=0; fi
  echo "HEAD    : ${BEFORE:0:7} -> $(git rev-parse --short HEAD)  VERSION = $(cat VERSION)"

  echo ""
  echo "===== 線上抽查 ====="
  check_ok      "/"                         "首頁"
  check_ok      "/up"                       "健康檢查"
  check_ok      "/login"                    "登入頁（會讀資料庫 session）"
  check_ok      "/css/app.css"              "前端資源"
  check_blocked "/.env"                     "憑證"
  check_blocked "/composer.json"            "專案檔"
  check_blocked "/storage/logs/laravel.log" "log"
  check_blocked "/vendor/autoload.php"      "套件"
  check_blocked "/.git/config"              "版控目錄"
  local ver page
  ver="$(cat VERSION)"
  # shellcheck disable=SC2086
  page="$(curl -s $CURL_OPTS -m 20 "${URL}/" || true)"
  if grep -q "app.css?v=${ver}" <<<"$page"; then echo "OK   首頁 css 帶 ?v=${ver}（新版已生效）"
  else echo "!!   首頁 css 沒有 ?v=${ver}（設定快取或新程式沒生效）"; fail=1; fi
  local err_after; err_after="$(errcount)"
  if [ "${err_after:-0}" -gt "${err_before:-0}" ]; then
    echo "!!   laravel.log 多了 $((err_after - err_before)) 筆 ERROR 以上："; grep -E "$ERRPAT" storage/logs/laravel.log | tail -3 | cut -c1-300; fail=1
  else echo "OK   laravel.log 沒有新增 ERROR"; fi

  if [ "$fail" -ne 0 ]; then
    echo ""; echo "!! 抽查有項目不符預期（這次有更新的話，回滾指令印在下面）"; exit 1
  fi
  echo ""; echo "===== 部署完成 ====="
}

main "$@"
