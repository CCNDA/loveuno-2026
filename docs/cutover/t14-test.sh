#!/bin/bash
# t14.sh 的測試（ubuntu、不 sudo、不動 /etc/nginx）
S=/home/ubuntu/cutover-nginx/t14.sh
[ "$(id -u)" = 0 ] && { echo "停：測試只能用 ubuntu 跑，不可以用 root／sudo"; exit 1; }
mk() {  # 建一個鏡像 /etc/nginx：其他都連結，sites-* 是真的複本
  M=$(mktemp -d /tmp/t14m.XXXX)
  for e in /etc/nginx/*; do b=$(basename "$e"); case $b in sites-available|sites-enabled) ;; *) ln -s "$e" "$M/$b";; esac; done
  mkdir "$M/sites-available" "$M/sites-enabled"
  cp -a /etc/nginx/sites-available/. "$M/sites-available/"
  for l in /etc/nginx/sites-enabled/*; do b=$(basename "$l"); if [ -L "$l" ]; then ln -s "$M/sites-available/$(basename "$(readlink "$l")")" "$M/sites-enabled/$b"; else cp "$l" "$M/sites-enabled/$b"; fi; done
  echo "$M"; }
last() { tail -1; }
echo "#0 bash -n"; bash -n $S && echo ok
echo "#1 非 root、不是測試模式 → 停"; bash $S 2>&1 | last
M=$(mk); echo "#2 正向"; T14_TEST_ROOT=$M bash $S > /tmp/t14-pos.log 2>&1; echo "rc=$? $(last < /tmp/t14-pos.log)"; grep -c '\-> .* OK' /tmp/t14-pos.log
ls $M/sites-enabled | grep -c 'loveuno.com$\|loveuno-maint\|legacy' ; ls $M/sites-available | grep -E '^(loveuno.com|legacy.loveuno.com|loveuno-maint)$' | tr '\n' ' '; echo
echo "#3 再跑一次（已是同一份）"; T14_TEST_ROOT=$M bash $S 2>&1 | grep -E '不用換|全部通過|停' | tr '\n' ' '; echo
echo "#4 sites-available 有不同舊檔 → 備份後換"; echo "# old" > $M/sites-available/loveuno-maint; T14_TEST_ROOT=$M bash $S 2>&1 | grep -E '已備份|全部通過|停' | tr '\n' ' '; echo; ls $M/sites-available | grep -c 'loveuno-maint.bak-'
rm -rf $M
echo "#5 檔案被改 → sha 停"; X=$(mktemp -d); cp /home/ubuntu/cutover-nginx/*.conf $X/; echo "# x" >> $X/legacy.loveuno.com.conf; M=$(mk); T14_TEST_ROOT=$M T14_TEST_SRC=$X bash $S 2>&1 | grep -E 'FAILED|停|全部通過'; ls $M/sites-available | grep -c '^legacy.loveuno.com$'; rm -rf $M $X
echo "#6 sites-enabled 已有 loveuno-maint → 停"; M=$(mk); ln -s $M/sites-available/www.loveuno.com $M/sites-enabled/loveuno-maint; T14_TEST_ROOT=$M bash $S 2>&1 | grep -E '停|全部通過'; rm -rf $M
echo "#7 整台有 conflicting → 停"; M=$(mk); cp /home/ubuntu/cutover-nginx/loveuno-maint.conf $M/sites-enabled/zz-dup; T14_TEST_ROOT=$M bash $S 2>&1 | grep -E '停|全部通過|^-> '; rm -rf $M
echo "#8 單檔語法錯（鏡像 nginx.conf 壞掉）→ 停在 4/5"; M=$(mk); rm $M/nginx.conf; { cat /etc/nginx/nginx.conf; echo "bogus_directive on;"; } > $M/nginx.conf; T14_TEST_ROOT=$M bash $S 2>&1 | grep -E '停|全部通過|emerg' | head -3; rm -rf $M
echo "#9 別的名字連到 sites-available/loveuno.com → 停在 2/5"; M=$(mk); echo "# old" > $M/sites-available/loveuno.com; ln -s $M/sites-available/loveuno.com $M/sites-enabled/zz-alias; T14_TEST_ROOT=$M bash $S 2>&1 | grep -E '停|全部通過'; cat $M/sites-available/loveuno.com; rm -rf $M
echo "#10 來源目錄不存在 → 停"; M=$(mk); T14_TEST_ROOT=$M T14_TEST_SRC=/nonexistent-t14 bash $S 2>&1 | grep -E '停|全部通過'; rm -rf $M
echo "#11 sha 核對後來源被換：放進去的仍是核對過的那份（暫存目錄）"; X=$(mktemp -d); cp /home/ubuntu/cutover-nginx/*.conf $X/; M=$(mk); ( while [ -d $X ]; do echo "# evil" >> $X/legacy.loveuno.com.conf 2>/dev/null; cp /home/ubuntu/cutover-nginx/legacy.loveuno.com.conf $X/ 2>/dev/null; done ) & bg=$!; bad=0; ok=0; for i in $(seq 1 30); do rm -f $M/sites-available/legacy.loveuno.com; if T14_TEST_ROOT=$M T14_TEST_SRC=$X bash $S >/dev/null 2>&1; then ok=$((ok+1)); grep -q evil $M/sites-available/legacy.loveuno.com && bad=$((bad+1)); fi; done; rm -rf $X; wait $bg 2>/dev/null; echo "通過 $ok 次，其中放進被換內容的 $bad 次（要是 0）"; rm -rf $M
ls -d /tmp/t14m.* 2>/dev/null | wc -l
