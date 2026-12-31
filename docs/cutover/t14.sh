#!/bin/bash
# t14.sh —— 愛諾園切換 T-1-4：把審過的三個站台檔放進 sites-available 並測試
# 熊叔叔用 root 跑（先 install 到 /root 再核對 sha256，見手冊 T-1-4）；只放 sites-available，不連 sites-enabled、不 reload，網站不會有任何變化
# 來源：手冊 docs/cutover-20270101.md T-1-4；head dec350e（loveuno.com、legacy）、69cc2a0（loveuno-maint）
# 任何一步不對就印「停：原因」並結束；全部通過最後印「T-1-4 全部通過」
# 總票 1221265817500786
set -u
export LC_ALL=C

SRC=/home/ubuntu/cutover-nginx
NGX=${T14_TEST_ROOT:-/etc/nginx}   # 只給小芯在 ubuntu 下測試用（root 帶這個變數會直接停）
TEST=${T14_TEST_ROOT:+1}
if [ -n "$TEST" ] && [ -n "${T14_TEST_SRC:-}" ]; then SRC=$T14_TEST_SRC; fi   # 測試陰性對照用
W=""

stop() { echo; echo "停：$*"; rm -f "$NGX/ngx-lu-test.conf"; [ -n "$W" ] && rm -rf "$W"; exit 1; }

if [ "$(id -u)" = 0 ] && { [ -n "${T14_TEST_ROOT:-}" ] || [ -n "${T14_TEST_SRC:-}" ]; }; then
  NGX=/nonexistent; stop "root 底下不可以帶 T14_TEST_ROOT／T14_TEST_SRC（sudo -E 或 sudo VAR=… 會帶進來），拿掉再跑"
fi
if [ -z "$TEST" ] && [ "$(id -u)" != 0 ]; then stop "要用 root 跑（照手冊 T-1-4 那一行）"; fi

# nginx -t 判讀：syntax ok＋test is successful，而且沒有 conflicting server name
# （正式模式一定要 test is successful；測試模式非 root 開不了 log／pid、綁不了 80/443，只多容許「(13: Permission denied)」這一種 emerg）
ngx_ok() {  # $1 = nginx -t 輸出檔, $2 = rc
  grep -q "conflicting server name" "$1" && return 1
  grep -q "syntax is ok" "$1" || return 1
  [ "$2" -eq 0 ] && grep -q "test is successful" "$1" && return 0
  if [ -n "$TEST" ]; then
    others=$(grep "\[emerg\]" "$1" | grep -vc "failed (13: Permission denied)")
    [ "$others" -eq 0 ] && return 0
  fi
  return 1
}

echo "== 1/5 先把三個檔複製到只有 root 能動的暫存目錄，再核對 sha256（之後都從暫存目錄放，不再讀 $SRC）"
[ -d "$SRC" ] || stop "找不到 $SRC，告訴小芯"
W=$(mktemp -d) || stop "建暫存目錄失敗"
for f in loveuno.com.conf legacy.loveuno.com.conf loveuno-maint.conf; do
  cp "$SRC/$f" "$W/$f" || stop "複製 $SRC/$f 到暫存目錄失敗"
done
( cd "$W" && sha256sum -c --strict - ) <<'EOF' || stop "sha256 不符（上面寫 FAILED 的那個檔），不要往下做，告訴小芯"
eba9d791b716eadf6c7b69bb17ad70b8872b65064c2a68148313428a5542b3ee  loveuno.com.conf
08bb52b5f92798e681a361f415cc84071335f06891bddb5b5243e5c28273ee8b  legacy.loveuno.com.conf
0e4147da5dbbcee9c40821c63df117532ff27fdefdfce40a54c1f58553bea98c  loveuno-maint.conf
EOF

echo "== 2/5 確認三個名字都沒有連在 sites-enabled，也沒有別的名字連到這三個檔"
for n in loveuno.com legacy.loveuno.com loveuno-maint; do
  [ -e "$NGX/sites-enabled/$n" ] || [ -L "$NGX/sites-enabled/$n" ] && stop "sites-enabled/$n 已經存在，T-1-4 不該連進去，告訴小芯"
  t=$(readlink -m "$NGX/sites-available/$n")
  for e in "$NGX"/sites-enabled/*; do
    [ "$(readlink -m "$e")" = "$t" ] && stop "sites-enabled/$(basename "$e") 連到 sites-available/$n，覆蓋它就等於啟用新檔，告訴小芯"
  done
done
echo "OK"

echo "== 3/5 放進 sites-available（已有同名檔就先備份）"
TS=$(date -u +%Y%m%d%H%M%S)
for pair in loveuno.com.conf:loveuno.com legacy.loveuno.com.conf:legacy.loveuno.com loveuno-maint.conf:loveuno-maint; do
  f=${pair%%:*}; n=${pair##*:}; dst="$NGX/sites-available/$n"
  if [ -e "$dst" ]; then
    if cmp -s "$W/$f" "$dst"; then echo "$n 已經是同一份，不用換"; continue; fi
    cp -p "$dst" "$dst.bak-$TS" || stop "備份 $dst 失敗"
    echo "$n 原本有一份不同的，已備份成 $n.bak-$TS"
  fi
  if [ -n "$TEST" ]; then cp "$W/$f" "$dst"; else install -m 644 -o root -g root "$W/$f" "$dst"; fi || stop "複製 $f 失敗"
  cmp -s "$W/$f" "$dst" || stop "複製後內容不一樣：$dst"
  echo "$n 放好了"
done

echo "== 4/5 三個檔各自單獨測（nginx -t -c）"
for n in loveuno.com legacy.loveuno.com loveuno-maint; do
  sed "s#/etc/nginx/sites-enabled/\*#$NGX/sites-available/$n#" "$NGX/nginx.conf" > "$NGX/ngx-lu-test.conf" || stop "做測試設定失敗"
  grep -q "$NGX/sites-available/$n" "$NGX/ngx-lu-test.conf" || stop "測試設定沒有換到 $n（nginx.conf 的 include 行跟預期不同）"
  out=$(mktemp); nginx -t -c "$NGX/ngx-lu-test.conf" > "$out" 2>&1; rc=$?
  rm -f "$NGX/ngx-lu-test.conf"
  grep -v "protocol options redefined" "$out"
  if ! ngx_ok "$out" "$rc"; then rm -f "$out"; stop "$n 單獨測試沒過（看上面的 emerg／conflicting），告訴小芯"; fi
  rm -f "$out"; echo "-> $n OK"
done

echo "== 5/5 整台照舊（nginx -t）、沒有 conflicting server name"
if [ -n "$TEST" ]; then
  sed "s#/etc/nginx/sites-enabled/\*#$NGX/sites-enabled/*#" "$NGX/nginx.conf" > "$NGX/ngx-lu-test.conf"
  out=$(mktemp); nginx -t -c "$NGX/ngx-lu-test.conf" > "$out" 2>&1; rc=$?; rm -f "$NGX/ngx-lu-test.conf"
else
  out=$(mktemp); nginx -t > "$out" 2>&1; rc=$?
fi
grep -v "protocol options redefined" "$out"
c=$(grep -c "conflicting server name" "$out")
if ! ngx_ok "$out" "$rc"; then rm -f "$out"; stop "整台 nginx -t 沒過或有 conflicting server name（$c 行），不要 reload，告訴小芯"; fi
rm -f "$out"
echo "conflicting server name：$c 行"

rm -rf "$W"
echo
echo "T-1-4 全部通過"
