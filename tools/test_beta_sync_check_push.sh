#!/bin/bash
# 排程端測試：beta-sync.sh 的 check_push 怎麼看 legacy:push-outbox 的結束碼（大沈 12/24：補排程測試）
#   0 → 繼續（含「另一支正在跑，跳過」）；1 → 繼續（出錯筆會重試、後面另查 failed）
#   4 → 🔴 exit 1（鎖檔開不了／flock 非競爭失敗，一筆都沒送）；其他非 0 → 🔴 exit 1；失敗時 push-outbox 輸出要印進 sync.log
# 用法：bash tools/test_beta_sync_check_push.sh [beta-sync.sh 路徑]
set -u
SCRIPT=${1:-$(dirname "$0")/beta-sync.sh}
fn=$(sed -n '/^log() {/p; /^check_push() {/,/^}/p' "$SCRIPT")
[ -n "$fn" ] && echo "$fn" | grep -q '^check_push()' || { echo "FAIL 找不到 check_push"; exit 1; }
pass=0; fail=0
t() { # t <push 結束碼> <期望 check_push 的結果：cont|exit1> <期望訊息片段（可空）>
  local out rc
  local pl; pl=$(mktemp); printf '🔴 回寫：鎖檔 x 上鎖失敗（不是被另一支佔住），這次一筆都沒送\n' > "$pl"
  out=$(MODE=inc bash -c "$fn"'
check_push "$1" "$2"; echo CONTINUED' _ "$1" "$pl" 2>&1); rc=$?; rm -f "$pl"
  if [ "$2" = cont ]; then
    if [ $rc = 0 ] && echo "$out" | grep -q CONTINUED; then pass=$((pass+1)); echo "ok  push=$1 → 繼續"; else fail=$((fail+1)); echo "FAIL push=$1 期望繼續，rc=$rc：$out"; fi
  else
    if [ $rc = 1 ] && ! echo "$out" | grep -q CONTINUED && echo "$out" | grep -q "🔴" && { [ -z "$3" ] || echo "$out" | grep -q "$3"; } && echo "$out" | grep -q "push-outbox｜.*上鎖失敗"; then pass=$((pass+1)); echo "ok  push=$1 → 🔴 exit 1"; else fail=$((fail+1)); echo "FAIL push=$1 期望 🔴 exit 1，rc=$rc：$out"; fi
  fi
}
t 0 cont ""
t 1 cont ""
t 4 exit1 "鎖檔開不了或上鎖失敗"
t 2 exit1 "結束碼 2"
t 255 exit1 "結束碼 255"
echo "check_push：$pass 過、$fail 敗"
[ $fail = 0 ]
