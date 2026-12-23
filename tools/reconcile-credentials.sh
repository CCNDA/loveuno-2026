#!/usr/bin/env bash
# 切換前對帳（只讀）：vm10 上用 ubuntu 跑，不用 sudo。Asana 1221265817500786
#   tools/reconcile-credentials.sh [--limit=200] [--ids]
#   tools/reconcile-credentials.sh --prepare=<目錄> [--ids]  ← Q10 甲：舊站凍結後才跑，跑完立刻 --apply。
#       另外產名單 list.tsv 與覆蓋檔 emit.tsv（目錄 700、檔 600，含 email 與雜湊），最後印 legacy:apply-credentials 的試算；
#       真的寫要另外跑 --apply --expect=N；寫入成功後 shred -u 兩檔並 rmdir 目錄
# 1. 新版匯出「舊站編號、雜湊、email sha256」→ 2. 舊站那端 password_verify（明文不出舊站查詢那一圈）→ 3. 新版分類計數
# 暫存檔都在 mktemp -d（700），結束就刪；連線設定照 beta-sync.sh 從 .env 的 LEGACY_DB_* 產臨時 cnf，值不印。
# bcrypt 強度 10 一位約 0.05～0.1 秒：先 --limit=200 量時間；用 nice -n 19。
set -euo pipefail
APP=/home/ubuntu/loveuno-2026
OLDDB=${OLDDB:-austwoon_unomember}
limit=0; ids=(); prep=
usage() { echo "用法：$0 [--limit=N] [--ids] ｜ $0 --prepare=<目錄> [--ids]" >&2; exit 2; }
for a in "$@"; do
  case $a in
    --limit=*) limit=${a#--limit=} ;;
    --ids) ids=(--ids) ;;
    --prepare=*) prep=${a#--prepare=}; [ -n "$prep" ] || usage ;;
    *) usage ;;
  esac
done
[[ $limit =~ ^[0-9]+$ ]] || { echo "--limit 要是數字" >&2; exit 2; }
[ -z "$prep" ] || [ "$limit" = 0 ] || { echo "--prepare 不能跟 --limit 一起用" >&2; exit 2; }

umask 077
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT INT TERM HUP
cd "$APP"

# 照 beta-sync 從 .env 產臨時 cnf：帳號或密碼空的、帶引號的都不寫
mkcnf() {
  php -r '
    require "vendor/autoload.php"; $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $c = config("database.connections.legacy");
    if (($c["username"] ?? "") === "" || ($c["password"] ?? "") === "" || str_contains($c["username"] . $c["password"], "\"")) { exit(1); }
    file_put_contents($argv[1], "[client]\nuser=\"{$c["username"]}\"\npassword=\"{$c["password"]}\"\nhost=127.0.0.1\n");
  ' "$tmp/cnf" || { echo "🔴 讀不到舊站連線設定（.env 的 LEGACY_DB_USERNAME／PASSWORD）" >&2; exit 1; }
}

if [ -n "$prep" ]; then
  # 上一輪留下的名單、覆蓋檔先清掉；目錄裡有別的東西就不跑（小布 12/24 apply 第 4 項）
  install -d -m 700 "$prep"
  for f in list.tsv emit.tsv list.tsv.part emit.tsv.part; do
    if [ -e "$prep/$f" ]; then shred -u "$prep/$f"; fi
  done
  [ -z "$(ls -A "$prep")" ] || { echo "🔴 $prep 裡還有別的檔，先看過清掉再跑" >&2; exit 1; }
fi

start=$(date +%s)
mkcnf
nice -n 19 php artisan legacy:reconcile-credentials --export="$tmp/hashes.tsv" --limit="$limit"
nice -n 19 php tools/legacy_verify_credentials.php --cnf="$tmp/cnf" --db="$OLDDB" --in="$tmp/hashes.tsv" > "$tmp/result.tsv"
rm -f "$tmp/hashes.tsv" "$tmp/cnf"
if [ -z "$prep" ]; then
  nice -n 19 php artisan legacy:reconcile-credentials --result="$tmp/result.tsv" "${ids[@]}"
else
  nice -n 19 php artisan legacy:reconcile-credentials --result="$tmp/result.tsv" --write-ids="$prep/list.tsv" "${ids[@]}"
  # 第 2 次只匯出名單上的人、舊站那端產新雜湊與 email（cnf 上面用完刪了，重建）
  mkcnf
  php artisan legacy:reconcile-credentials --export="$tmp/only.tsv" --only="$prep/list.tsv"
  php tools/legacy_verify_credentials.php --cnf="$tmp/cnf" --db="$OLDDB" --in="$tmp/only.tsv" --emit > "$prep/emit.tsv.part"
  chmod 600 "$prep/emit.tsv.part"
  mv "$prep/emit.tsv.part" "$prep/emit.tsv"
  rm -f "$tmp/only.tsv" "$tmp/cnf"
  php artisan legacy:apply-credentials "$prep/list.tsv" "$prep/emit.tsv" "${ids[@]}"
  echo "要寫入（接著立刻做；兩檔 120 分鐘內有效）：先 tools/backup-db.sh，再 php artisan legacy:apply-credentials $prep/list.tsv $prep/emit.tsv --apply --expect=<上面的「共」>"
  echo "寫入成功後：shred -u $prep/list.tsv $prep/emit.tsv && rmdir $prep"
fi
echo "費時 $(( $(date +%s) - start )) 秒"
