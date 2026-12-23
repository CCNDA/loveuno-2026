#!/usr/bin/env bash
# 切換前對帳（只讀）：vm10 上用 ubuntu 跑，不用 sudo。Asana 1221265817500786
#   tools/reconcile-credentials.sh [--limit=200] [--ids]
#   tools/reconcile-credentials.sh --prepare=<目錄>   ← Q10 甲：另外產名單 list.tsv 與覆蓋檔 emit.tsv（目錄 700、檔 600，含 email 與雜湊，用完刪），
#                                                    最後印 legacy:apply-credentials 的試算；真的寫要另外跑 --apply --expect=N
# 1. 新版匯出「舊站編號、雜湊、email sha256」→ 2. 舊站那端 password_verify（明文不出舊站查詢那一圈）→ 3. 新版分類計數
# 暫存檔都在 mktemp -d（700），結束就刪；連線設定照 beta-sync.sh 從 .env 的 LEGACY_DB_* 產臨時 cnf，值不印。
# bcrypt 強度 10 一位約 0.05～0.1 秒：先 --limit=200 量時間；用 nice -n 19。
set -euo pipefail
APP=/home/ubuntu/loveuno-2026
OLDDB=${OLDDB:-austwoon_unomember}
limit=0; ids=(); prep=
for a in "$@"; do
  case $a in
    --limit=*) limit=${a#--limit=} ;;
    --ids) ids=(--ids) ;;
    --prepare=*) prep=${a#--prepare=} ;;
    *) echo "用法：$0 [--limit=N] [--ids]" >&2; exit 2 ;;
  esac
done
[[ $limit =~ ^[0-9]+$ ]] || { echo "--limit 要是數字" >&2; exit 2; }

umask 077
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cd "$APP"
php -r '
  require "vendor/autoload.php"; $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  $c = config("database.connections.legacy");
  if (($c["username"] ?? "") === "" || ($c["password"] ?? "") === "" || str_contains($c["username"] . $c["password"], "\"")) { exit(1); }
  file_put_contents($argv[1], "[client]\nuser=\"{$c["username"]}\"\npassword=\"{$c["password"]}\"\nhost=127.0.0.1\n");
' "$tmp/cnf" || { echo "🔴 讀不到舊站連線設定（.env 的 LEGACY_DB_USERNAME／PASSWORD）" >&2; exit 1; }

start=$(date +%s)
nice -n 19 php artisan legacy:reconcile-credentials --export="$tmp/hashes.tsv" --limit="$limit"
nice -n 19 php tools/legacy_verify_credentials.php --cnf="$tmp/cnf" --db="$OLDDB" --in="$tmp/hashes.tsv" > "$tmp/result.tsv"
rm -f "$tmp/hashes.tsv" "$tmp/cnf"
if [ -z "$prep" ]; then
  nice -n 19 php artisan legacy:reconcile-credentials --result="$tmp/result.tsv" "${ids[@]}"
else
  [ "$limit" = 0 ] || { echo "--prepare 不能跟 --limit 一起用" >&2; exit 2; }
  install -d -m 700 "$prep"
  nice -n 19 php artisan legacy:reconcile-credentials --result="$tmp/result.tsv" --write-ids="$prep/list.tsv" "${ids[@]}"
  # 第 2 次只匯出名單上的人、舊站那端產新雜湊與 email（重建 cnf：上面用完刪了）
  php -r '
    require "vendor/autoload.php"; $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $c = config("database.connections.legacy");
    file_put_contents($argv[1], "[client]\nuser=\"{$c["username"]}\"\npassword=\"{$c["password"]}\"\nhost=127.0.0.1\n");
  ' "$tmp/cnf"
  php artisan legacy:reconcile-credentials --export="$tmp/only.tsv" --only="$prep/list.tsv"
  php tools/legacy_verify_credentials.php --cnf="$tmp/cnf" --db="$OLDDB" --in="$tmp/only.tsv" --emit > "$prep/emit.tsv"
  chmod 600 "$prep/emit.tsv"
  rm -f "$tmp/only.tsv" "$tmp/cnf"
  php artisan legacy:apply-credentials "$prep/list.tsv" "$prep/emit.tsv"
  echo "要寫入：php artisan legacy:apply-credentials $prep/list.tsv $prep/emit.tsv --apply --expect=<上面的「共」>（先跑 tools/backup-db.sh）"
fi
echo "費時 $(( $(date +%s) - start )) 秒"
