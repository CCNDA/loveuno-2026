#!/bin/bash
# nginx-swap.sh —— 愛諾園切換：nginx 換檔三步包成一支（手冊 docs/cutover-20270101.md T-0-3、T-0-9、§七）
#   t03       舊站整站停機頁：拿掉 www.loveuno.com、連上 loveuno-maint
#   t09       換新站：拿掉 loveuno-maint、beta.loveuno.com，連上 loveuno.com、legacy.loveuno.com
#   rollback  回到 T-0-3 之前：拿掉 loveuno-maint／loveuno.com／legacy.loveuno.com，從 cutover-nginx-before.tgz 只解回
#             sites-enabled/www.loveuno.com、beta.loveuno.com 兩個連結（別站的設定不動）
# 熊叔叔用 root 跑（先 install 到 /root 再核對 sha256，見手冊）。
# 規則（小甯 12/30）：換檔任何一步失敗就停，先接回原本的連結、核對連結目標正確；沒核對過不 reload。
#   nginx -t 沒過、或有 conflicting server name，一樣接回原本的連結、不 reload。
# 每一步印出來；不對就印「停：原因」結束；成功最後印「<步驟> 完成」。
# 總票 1221265817500786
set -u
export LC_ALL=C

NGX=${T14_TEST_ROOT:-/etc/nginx}   # 只給小芯在 ubuntu 下測試用（root 帶這個變數會直接停）
TEST=${T14_TEST_ROOT:+1}
BK=/root/cutover-nginx; [ -n "$TEST" ] && BK="$NGX/bk"   # 備份放只有 root 能動的地方（小布 12/30 附註 B）
SA="$NGX/sites-available"; SE="$NGX/sites-enabled"
MODE=${1:-}
OUT=""

stop() { echo; echo "停：$*"; exit 1; }

if [ "$(id -u)" = 0 ] && { [ -n "${T14_TEST_ROOT:-}" ] || [ -n "${T14_TEST_SRC:-}" ]; }; then
  stop "root 底下不可以帶 T14_TEST_ROOT／T14_TEST_SRC（sudo -E 或 sudo VAR=… 會帶進來），拿掉再跑"
fi
if [ -z "$TEST" ] && [ "$(id -u)" != 0 ]; then stop "要用 root 跑（照手冊那一行）"; fi
case "$MODE" in t03|t09|rollback) ;; *) stop "要帶 t03、t09 或 rollback 其中一個";; esac

# 三個新檔在 T-1-4 放進 sites-available 時的 sha256（dec350e／69cc2a0）
want_sha() { case $1 in
  loveuno.com) echo eba9d791b716eadf6c7b69bb17ad70b8872b65064c2a68148313428a5542b3ee;;
  legacy.loveuno.com) echo 08bb52b5f92798e681a361f415cc84071335f06891bddb5b5243e5c28273ee8b;;
  loveuno-maint) echo 0e4147da5dbbcee9c40821c63df117532ff27fdefdfce40a54c1f58553bea98c;;
  *) echo "";; esac; }

# nginx -t 判讀（同 t14.sh）：正式模式一定要 rc=0＋syntax is ok＋test is successful＋沒有 conflicting server name
ngx_ok() {
  grep -q "conflicting server name" "$1" && return 1
  grep -q "syntax is ok" "$1" || return 1
  [ "$2" -eq 0 ] && grep -q "test is successful" "$1" && return 0
  if [ -n "$TEST" ]; then
    others=$(grep "\[emerg\]" "$1" | grep -vc "failed (13: Permission denied)")
    [ "$others" -eq 0 ] && return 0
  fi
  return 1
}
ngx_test() {  # $1 = 輸出檔；回傳 0＝可以 reload
  rm -f "$1"
  if [ -n "$TEST" ]; then
    sed "s#/etc/nginx/sites-enabled/\*#$SE/*#" "$NGX/nginx.conf" > "$NGX/ngx-swap-test.conf"
    nginx -t -c "$NGX/ngx-swap-test.conf" > "$1" 2>&1; rc=$?; rm -f "$NGX/ngx-swap-test.conf"
  else
    nginx -t > "$1" 2>&1; rc=$?
  fi
  grep -v "protocol options redefined" "$1"
  ngx_ok "$1" "$rc"
}
do_reload() { if [ -n "$TEST" ]; then echo "（測試模式：不真的 reload）"; return 0; fi; systemctl reload nginx; }

linked_to() {  # $1 = sites-enabled 裡的名字, $2 = sites-available 裡的名字；連結存在且指到那個檔才回 0
  [ -L "$SE/$1" ] && [ "$(readlink -f "$SE/$1")" = "$(readlink -f "$SA/$2")" ]
}
absent() { [ ! -e "$SE/$1" ] && [ ! -L "$SE/$1" ]; }
nobody_links() {  # sites-enabled 沒有任何一項指到 sites-available/$1
  t=$(readlink -m "$SA/$1")
  for e in "$SE"/*; do [ "$(readlink -m "$e")" = "$t" ] && return 1; done; return 0
}

# ---------- t03／t09：拿掉 REMOVE、連上 ADD ----------
swap() {  # $1 = 步驟名, $2 = 備份檔, $3 = 輸出檔, REMOVE／ADD 是陣列
  step=$1; tgz=$2; OUT=$3
  echo "== 1/6 核對現在的狀態"
  for n in "${REMOVE[@]}"; do linked_to "$n" "$n" || stop "sites-enabled/$n 不是指到 sites-available/$n 的連結（可能已經換過了）。什麼都沒動，告訴小芯"; done
  for n in "${ADD[@]}"; do
    absent "$n" || stop "sites-enabled/$n 已經存在（可能已經換過了）。什麼都沒動，告訴小芯"
    [ -f "$SA/$n" ] || stop "sites-available/$n 不存在（T-1-4 沒放？）。什麼都沒動，告訴小芯"
    got=$(sha256sum "$SA/$n" | cut -d' ' -f1)
    [ "$got" = "$(want_sha "$n")" ] || stop "sites-available/$n 的 sha256 跟審過的不一樣。什麼都沒動，告訴小芯"
    nobody_links "$n" || stop "sites-enabled 裡已經有別的名字連到 sites-available/$n。什麼都沒動，告訴小芯"
  done
  declare -gA RAW; for n in "${REMOVE[@]}"; do RAW[$n]=$(readlink "$SE/$n"); done
  echo "OK"

  echo "== 2/6 備份 sites-available、sites-enabled"
  if [ -e "$tgz" ]; then echo "$tgz 已經有了，不覆蓋（保留第一次拍的原樣）"
  else
    mkdir -p -m 700 "$(dirname "$tgz")" || stop "建備份目錄失敗。什麼都沒動，告訴小芯"
    tar -C "$NGX" -czf "$tgz" sites-available sites-enabled || { rm -f "$tgz"; stop "備份失敗。什麼都沒動，告訴小芯"; }
    tar -tzf "$tgz" > /dev/null || { rm -f "$tgz"; stop "備份檔讀不出來。什麼都沒動，告訴小芯"; }
    echo "已備份 $tgz"
  fi

  echo "== 3/6 換連結"
  trap 'restore "中途被中斷（斷線或 Ctrl-C）"' HUP INT TERM   # 小布 12/30 附註 C
  for n in "${REMOVE[@]}"; do rm "$SE/$n" || restore "拿掉 sites-enabled/$n 失敗"; echo "拿掉 $n"; done
  for n in "${ADD[@]}"; do ln -s "$SA/$n" "$SE/$n" || restore "連上 sites-enabled/$n 失敗"; echo "連上 $n"; done

  echo "== 4/6 核對換好的連結"
  for n in "${REMOVE[@]}"; do absent "$n" || restore "sites-enabled/$n 還在"; done
  for n in "${ADD[@]}"; do linked_to "$n" "$n" || restore "sites-enabled/$n 沒有指到 sites-available/$n"; done
  echo "OK"

  echo "== 5/6 nginx -t（輸出也存在 $OUT）"
  ngx_test "$OUT" || restore "nginx -t 沒過或有 conflicting server name"
  echo "OK"
  trap - HUP INT TERM

  echo "== 6/6 reload"
  do_reload || restore "systemctl reload nginx 失敗（nginx 還在跑舊設定）"
  echo "reloaded"
}

restore() {  # 換檔途中出錯：接回原本的連結、核對，不 reload
  why=$1
  trap '' HUP INT TERM   # 接回途中不再被中斷（也避免 trap 重複進來）
  echo; echo "🔴 $why → 接回原本的連結（不 reload）"
  for n in "${ADD[@]}"; do [ -L "$SE/$n" ] && rm -f "$SE/$n"; done
  for n in "${REMOVE[@]}"; do
    if absent "$n"; then ln -s "${RAW[$n]}" "$SE/$n" || echo "接回 $n 失敗"; fi
  done
  bad=""
  for n in "${REMOVE[@]}"; do linked_to "$n" "$n" || bad="$bad $n"; done
  for n in "${ADD[@]}"; do absent "$n" || bad="$bad $n"; done
  if [ -z "$bad" ]; then
    echo "已接回並核對：連結跟換之前一樣。再跑一次 nginx -t 看看（只看、不 reload）："
    rm -f "$OUT.after-restore"; ngx_test "$OUT.after-restore" > /dev/null; tail -2 "$OUT.after-restore"
    stop "$why。網站還是換之前的樣子（沒有 reload），把上面整段貼給小芯"
  fi
  stop "$why，而且接回後核對不對（$bad）。sites-enabled 現在不是原狀，誰都不要 reload，馬上告訴小芯"
}

post_check() {  # reload 之後從本機看一次（不經 Cloudflare）
  [ -n "$TEST" ] && { echo "（測試模式：略過 curl）"; return 0; }
  b=$(mktemp)
  # reload 送完信號就返回，worker 換新設定要一點時間：每秒看一次，最多 10 次（小布 12/30：立刻 curl 100 次有 49 次是舊設定）
  for i in 1 2 3 4 5 6 7 8 9 10; do
    sleep 1
    code=$(curl -sk --max-time 15 --resolve loveuno.com:443:127.0.0.1 -o "$b" -w '%{http_code}' https://loveuno.com/)
    [ "$code" = "$2" ] && grep -q "$1" "$b" && break
  done
  echo "本機 https://loveuno.com/ → $code；$1 出現 $(grep -c "$1" "$b") 次"
  ok=1; [ "$code" = "$2" ] || ok=0; grep -q "$1" "$b" || ok=0
  rm -f "$b"; return $((1-ok))
}

case "$MODE" in
t03)
  REMOVE=(www.loveuno.com); ADD=(loveuno-maint)
  swap T-0-3 "$BK/cutover-nginx-before.tgz" "$BK/ngx-t3.txt"   # 輸出放 root 的 700 目錄，不放 /tmp（claude[bot] 12/31：/tmp 固定檔名可被 symlink）
  post_check LOVEUNO-LEGACY-MAINT 503 || stop "reload 了，但本機看到的不是停機頁（要 503＋LOVEUNO-LEGACY-MAINT）。不要再動，告訴小芯，熊叔叔決定要不要跑 rollback"
  echo; echo "T-0-3 換檔完成"
  ;;
t09)
  REMOVE=(loveuno-maint beta.loveuno.com); ADD=(loveuno.com legacy.loveuno.com)
  swap T-0-9 "$BK/cutover-nginx-503.tgz" "$BK/ngx-t9.txt"
  post_check "Under Construction" 503 || stop "reload 了，但本機看到的不是新站維護頁（要 503＋Under Construction）。不要再動，告訴小芯，熊叔叔決定要不要跑 rollback"
  echo; echo "T-0-9 換檔完成"
  ;;
rollback)
  OUT="$BK/ngx-rb.txt"; tgz="$BK/cutover-nginx-before.tgz"
  echo "== 1/5 核對備份檔"
  [ -f "$tgz" ] || stop "找不到 $tgz。什麼都沒動，告訴小芯"
  list=$(tar -tzf "$tgz") || stop "$tgz 讀不出來。什麼都沒動，告訴小芯"
  [ "$(stat -c %u "$tgz")" = "$(id -u)" ] || stop "$tgz 的擁有者不對（應該是跑 t03 的 root）。什麼都沒動，告訴小芯"
  for p in sites-enabled/www.loveuno.com sites-enabled/beta.loveuno.com; do
    printf '%s\n' "$list" | grep -qx "$p" || stop "$tgz 裡沒有 $p。什麼都沒動，告訴小芯"
    # 拿掉任何東西之前，先核對備份裡這個連結指到同名檔（小布 12/30 附註 F：舊 tgz 會解出指錯的連結）
    n=${p#sites-enabled/}
    line=$(tar -tvzf "$tgz" "$p") || stop "讀不出 $tgz 裡的 $p。什麼都沒動，告訴小芯"
    [ "${line:0:1}" = "l" ] || stop "$tgz 裡的 $p 不是連結。什麼都沒動，告訴小芯"
    tgt=${line##* -> }
    case $tgt in /*) ;; *) tgt="$SE/$tgt";; esac
    [ "$(readlink -m "$tgt")" = "$(readlink -m "$SA/$n")" ] || stop "$tgz 裡的 $p 指到 $tgt，不是 sites-available/$n（可能是舊的備份）。什麼都沒動，告訴小芯"
  done
  echo "OK"
  echo "== 2/5 拿掉新連結、從備份只解回 www.loveuno.com、beta.loveuno.com 兩個連結"
  for n in loveuno-maint loveuno.com legacy.loveuno.com; do
    if [ -e "$SE/$n" ] || [ -L "$SE/$n" ]; then rm -f "$SE/$n" || stop "拿掉 sites-enabled/$n 失敗。sites-enabled 現在不是原狀，誰都不要 reload，告訴小芯"; echo "拿掉 $n"; fi
  done
  tar -C "$NGX" -xzf "$tgz" sites-enabled/www.loveuno.com sites-enabled/beta.loveuno.com || stop "解備份失敗。sites-enabled 現在不是原狀，誰都不要 reload，告訴小芯"
  echo "已解 $tgz"
  echo "== 3/5 核對連結"
  bad=""
  for n in www.loveuno.com beta.loveuno.com; do linked_to "$n" "$n" || bad="$bad $n(沒接回)"; done
  for n in loveuno-maint loveuno.com legacy.loveuno.com; do absent "$n" || bad="$bad $n(還在)"; done
  [ -z "$bad" ] || stop "連結不對：$bad。sites-enabled 現在不是原狀，誰都不要 reload，告訴小芯"
  echo "OK"
  echo "== 4/5 nginx -t（輸出也存在 $OUT）"
  ngx_test "$OUT" || stop "nginx -t 沒過或有 conflicting server name。sites-enabled 已經不是原狀，誰都不要 reload（別站改設定也不要），把上面整段貼給小芯"
  echo "OK"
  echo "== 5/5 reload"
  do_reload || stop "systemctl reload nginx 失敗，告訴小芯"
  echo "reloaded"
  post_check h2019 200 || stop "reload 了，但本機看到的不是舊站首頁（要 200＋h2019），告訴小芯"
  echo; echo "rollback 換檔完成"
  ;;
esac
