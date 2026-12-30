#!/bin/bash
# nginx-swap.sh 的測試（只能 ubuntu 跑；鏡像 /etc/nginx，不動正式設定、不 reload）
[ "$(id -u)" = 0 ] && { echo "停：測試只能用 ubuntu 跑，不可以用 root／sudo"; exit 1; }
S=${1:-/home/ubuntu/cutover-nginx/nginx-swap.sh}
mk() {
  M=$(mktemp -d /tmp/swm.XXXX)
  for e in /etc/nginx/*; do b=$(basename "$e"); case $b in sites-available|sites-enabled) ;; *) ln -s "$e" "$M/$b";; esac; done
  mkdir "$M/sites-available" "$M/sites-enabled"
  cp -a /etc/nginx/sites-available/. "$M/sites-available/"
  for l in /etc/nginx/sites-enabled/*; do b=$(basename "$l"); if [ -L "$l" ]; then ln -s "$M/sites-available/$(basename "$(readlink "$l")")" "$M/sites-enabled/$b"; else cp "$l" "$M/sites-enabled/$b"; fi; done
  C=/home/ubuntu/cutover-nginx
  cp $C/loveuno.com.conf $M/sites-available/loveuno.com; cp $C/legacy.loveuno.com.conf $M/sites-available/legacy.loveuno.com; cp $C/loveuno-maint.conf $M/sites-available/loveuno-maint
  echo "$M"; }
st() { ( cd $1/sites-enabled && for n in www.loveuno.com beta.loveuno.com loveuno-maint loveuno.com legacy.loveuno.com; do [ -L $n ] && printf '%s→%s ' $n "$(basename "$(readlink $n)")"; done; echo ); }
run() { T14_TEST_ROOT=$M bash $S "$@" 2>&1; }
summ() { grep -E '^停：|完成$|^🔴|已接回|^拿掉|^連上' | tr '\n' ' '; echo; }

echo "#0 bash -n"; bash -n $S && echo ok
echo "#1 非 root 正式模式 → 停"; bash $S t03 2>&1 | tail -1
M=$(mk)
echo "#2 沒帶參數 → 停"; run | tail -1
echo "#3 t03 正向"; echo "  前：$(st $M)"; run t03 | summ; echo "  後：$(st $M)"; ls $M/bk
echo "#4 t03 再跑 → 停在 1/6、沒動"; run t03 | summ; echo "  後：$(st $M)"
echo "#5 t09 正向"; run t09 | summ; echo "  後：$(st $M)"; ls $M/bk
echo "#6 rollback 正向"; run rollback | summ; echo "  後：$(st $M)"
rm -rf $M
M=$(mk); echo "#7 loveuno-maint 內容被改 → t03 停在 1/6"; echo "# x" >> $M/sites-available/loveuno-maint; run t03 | summ; echo "  後：$(st $M)"; ls $M/bk 2>/dev/null | wc -l; rm -rf $M
M=$(mk); echo "#8 t03 時 nginx -t 有 conflicting（多一個同名檔）→ 接回、不 reload"; cp /home/ubuntu/cutover-nginx/loveuno-maint.conf $M/sites-enabled/zz-dup; mv $M/sites-enabled/zz-dup $M/zz-dup; echo "  前：$(st $M)"; mv $M/zz-dup $M/sites-enabled/zz-dup
  run t03 | summ; echo "  後：$(st $M)"; rm -rf $M
M=$(mk); echo "#9 t03 時連 loveuno-maint 失敗（假 ln 只擋這一個）→ 接回原本連結"; F=$(mktemp -d); printf '#!/bin/sh\nfor a; do last=$a; done\ncase $last in *sites-enabled/loveuno-maint) exit 1;; esac\nexec /bin/ln "$@"\n' > $F/ln; chmod +x $F/ln
  PATH=$F:$PATH T14_TEST_ROOT=$M bash $S t03 2>&1 | summ; echo "  後：$(st $M)"; rm -rf $F $M
M=$(mk); echo "#9b 連什麼都失敗（假 ln 全擋）→ 接回也失敗，要印誰都不要 reload"; F=$(mktemp -d); printf '#!/bin/sh\nexit 1\n' > $F/ln; chmod +x $F/ln
  PATH=$F:$PATH T14_TEST_ROOT=$M bash $S t03 2>&1 | summ; echo "  後：$(st $M)"; rm -rf $F $M
M=$(mk); echo "#10 t09 時 nginx.conf 壞 → 接回 maint＋beta"; run t03 > /dev/null; rm $M/nginx.conf; { cat /etc/nginx/nginx.conf; echo "bogus_directive on;"; } > $M/nginx.conf
  run t09 | summ; echo "  後：$(st $M)"; rm -rf $M
M=$(mk); echo "#11 rollback 沒有備份檔 → 停、沒動"; echo "  前：$(st $M)"; run rollback | summ; echo "  後：$(st $M)"; rm -rf $M
M=$(mk); echo "#12 t03 之後直接 rollback（T-0-9 前回滾）→ www 回來、maint 拿掉"; run t03 > /dev/null; run rollback | summ; echo "  後：$(st $M)"; rm -rf $M
M=$(mk); echo "#13 rollback 時 nginx -t 沒過 → 停、不 reload"; run t03 > /dev/null; cp /home/ubuntu/cutover-nginx/loveuno-maint.conf $M/sites-enabled/zz-dup2; run rollback | summ; rm -rf $M
M=$(mk); echo "#14 t03 之後別站改了，rollback 不會把別站退回去"; run t03 > /dev/null; echo "# v2" >> $M/sites-available/books.zh.church; run rollback | summ; tail -1 $M/sites-available/books.zh.church; echo "  後：$(st $M)"; rm -rf $M
M=$(mk); echo "#15 換連結途中被 TERM（假 ln 第一次送信號給腳本、之後正常）→ trap 接回並核對"; F=$(mktemp -d); printf '#!/bin/sh\nif [ ! -e %s/sent ]; then touch %s/sent; kill -TERM $PPID; sleep 2; exit 1; fi\nexec /bin/ln "$@"\n' $F $F > $F/ln; chmod +x $F/ln
  PATH=$F:$PATH T14_TEST_ROOT=$M bash $S t03 2>&1 | summ; echo "  後：$(st $M)"; rm -rf $F $M
M=$(mk); echo "#16 舊 tgz 裡 www 指到別的檔 → rollback 停在 1/5、什麼都沒動"; mkdir -p $M/bk; ( cd $M && mv sites-enabled/www.loveuno.com /tmp/swm-www.$$ && ln -s $M/sites-available/books.zh.church sites-enabled/www.loveuno.com && tar -czf bk/cutover-nginx-before.tgz sites-available sites-enabled && rm sites-enabled/www.loveuno.com && mv /tmp/swm-www.$$ sites-enabled/www.loveuno.com ); run t03 > /dev/null; echo "  前：$(st $M)"; run rollback | summ; echo "  後：$(st $M)"; rm -rf $M
ls -d /tmp/swm.* 2>/dev/null | wc -l
