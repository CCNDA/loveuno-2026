#!/usr/bin/env bash
# 切換前對帳（只讀）：vm10 上用 ubuntu 跑，不用 sudo。Asana 1221265817500786
#   tools/reconcile-credentials.sh [--limit=200] [--ids]
# 1. 新版匯出「舊站編號、雜湊、email sha256」→ 2. 舊站那端 password_verify（明文不出舊站查詢那一圈）→ 3. 新版分類計數
# 暫存檔都在 mktemp -d（700），結束就刪；連線設定照 beta-sync.sh 從 .env 的 LEGACY_DB_* 產臨時 cnf，值不印。
# bcrypt 強度 10 一位約 0.05～0.1 秒：先 --limit=200 量時間；用 nice -n 19。
set -euo pipefail
APP=/home/ubuntu/loveuno-2026
OLDDB=${OLDDB:-austwoon_unomember}
limit=0; ids=()
for a in "$@"; do
  case $a in
    --limit=*) limit=${a#--limit=} ;;
    --ids) ids=(--ids) ;;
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
nice -n 19 php artisan legacy:reconcile-credentials --result="$tmp/result.tsv" "${ids[@]}"
echo "費時 $(( $(date +%s) - start )) 秒"
