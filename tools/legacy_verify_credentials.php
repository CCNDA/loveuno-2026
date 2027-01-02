<?php
// 切換前對帳（只讀）：在舊站那台（vm10）比對舊站明文密碼與新版雜湊、舊站 email 與新版 email。
// 小布 12/24 審 9e46698 第 2 項：明文不離開舊站這一端，方向反過來——新版把「舊站編號、雜湊、email 的 sha256」交過來，
// 這支在這裡 password_verify，只帶回編號與結果代碼（email 對不上時帶回舊站 email 的 sha256，讓新版判斷有沒有被別的帳號占用）。
//
// 用法：php tools/legacy_verify_credentials.php --cnf=<唯讀設定檔> [--db=austwoon_unomember] --in=<新版匯出的 TSV> > 結果.tsv
//   輸入每行：legacy_id <TAB> 新版雜湊 <TAB> sha256(新版 email 小寫去空白)
//   輸出每行：legacy_id <TAB> 密碼結果 <TAB> email 結果 <TAB> sha256(舊站 email)｜-
//     密碼結果：same／diff／legacy_empty／bad_hash（新版雜湊不是 bcrypt）／legacy_missing（舊站沒有這個編號）
//     email 結果：same／diff／legacy_empty／-（舊站沒有這個編號）
// --emit（Q10 甲用；只給 reconcile --export --only=<要覆蓋的名單> 匯出的那幾位）：
//   輸出每行：legacy_id <TAB> 新版雜湊（照輸入原樣，給新版確認匯出後沒變）<TAB> 新版 email sha256（同）
//             <TAB> 舊站明文的新 bcrypt 雜湊（強度 12；舊站明文空的寫 -）<TAB> 舊站 email（小寫去空白；空的寫 -）
//             <TAB> 舊站 basic.status（覆蓋 email 時決定 email_verified_at；小布 12/24 apply 第 3 項）
//   明文一樣不離開這一圈，帶出去的是雜湊；email 本身要帶出去才能覆蓋（同一台主機、600 暫存檔，用完刪）
// - 只 SELECT；不寫舊站、不寫新版、不寫任何檔（輸出走 stdout，呼叫端負責 600 權限與刪除）
// - 明文逐列取用、用完即丟，不收進陣列；不印明文、雜湊、email
// - 例外不帶參數（zend.exception_ignore_args），PDO 錯誤只印「查詢失敗」
// Asana 1221265817500786

declare(strict_types=1);

ini_set('zend.exception_ignore_args', '1');
ini_set('display_errors', 'stderr');

$opts = getopt('', ['cnf:', 'in:', 'db::', 'emit']);
$emit = isset($opts['emit']);
$db = isset($opts['db']) ? (string) $opts['db'] : 'austwoon_unomember'; // 只有測試時才指定別的庫
if (! preg_match('/^[A-Za-z0-9_]+$/', $db)) {
    fwrite(STDERR, "--db 只能是英數與底線\n"); // 不合規不要安靜退回正式庫名（小布 12/24）
    exit(2);
}
if (empty($opts['cnf']) || empty($opts['in']) || ! is_readable((string) $opts['cnf']) || ! is_readable((string) $opts['in'])) {
    fwrite(STDERR, "用法：php legacy_verify_credentials.php --cnf=<唯讀設定檔> --in=<TSV> [--db=庫]\n");
    exit(2);
}
$cnf = @parse_ini_file((string) $opts['cnf'], true, INI_SCANNER_RAW);
$c = $cnf['client'] ?? null;
if (! is_array($c) || ! isset($c['user'], $c['password'])) {
    fwrite(STDERR, "讀不到設定檔的 [client] user／password\n");
    exit(2);
}
try {
    $pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $c['host'] ?? '127.0.0.1', $c['port'] ?? '3306', $db),
        trim((string) $c['user'], '"'), trim((string) $c['password'], '"'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
} catch (Throwable $e) {
    fwrite(STDERR, "連不上舊站資料庫（代碼 " . $e->getCode() . "）\n");
    exit(1);
}
unset($cnf, $c);

// 讀輸入：編號 → [雜湊, email sha256]
$want = [];
foreach (file((string) $opts['in'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $f = explode("\t", $line);
    if (count($f) !== 3 || ! ctype_digit($f[0])) {
        fwrite(STDERR, "輸入格式不對（要三欄 TAB 分隔）\n");
        exit(2);
    }
    $want[(int) $f[0]] = [$f[1], $f[2]];
}

$norm = fn (string $e): string => mb_strtolower(trim($e));
$out = fopen('php://stdout', 'w');
foreach (array_chunk(array_keys($want), 500) as $ids) {
    $seen = [];
    try {
        $st = $pdo->prepare('SELECT id, email, password, status FROM basic WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        // 逐列處理：明文只活在這一圈
        while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
            $id = (int) $row[0];
            $seen[$id] = true;
            [$hash, $newMailSha] = $want[$id];
            if ($emit) {
                $newHash = (string) $row[2] === '' ? '-' : password_hash((string) $row[2], PASSWORD_BCRYPT, ['cost' => 12]);
                $row[2] = null;
                $old = $norm((string) $row[1]);
                fwrite($out, sprintf("%d\t%s\t%s\t%s\t%s\t%d\n", $id, $hash, $newMailSha, $newHash, $old === '' || preg_match('/[\t\n]/', $old) ? '-' : $old, (int) $row[3]));
                unset($row, $old, $newHash);

                continue;
            }
            if ((string) $row[2] === '') {
                $pw = 'legacy_empty';
            } elseif (! preg_match('/^\$2[aby]\$\d\d\$[.\/A-Za-z0-9]{53}$/', $hash)) {
                $pw = 'bad_hash';
            } else {
                try {
                    $pw = password_verify((string) $row[2], $hash) ? 'same' : 'diff';
                } catch (Throwable $e) {
                    $pw = 'bad_hash';
                }
            }
            $row[2] = null;
            $old = $norm((string) $row[1]);
            if ($old === '') {
                [$mail, $sha] = ['legacy_empty', '-'];
            } elseif (hash('sha256', $old) === $newMailSha) {
                [$mail, $sha] = ['same', '-'];
            } else {
                [$mail, $sha] = ['diff', hash('sha256', $old)];
            }
            unset($row, $old);
            fwrite($out, "{$id}\t{$pw}\t{$mail}\t{$sha}\n");
        }
        $st->closeCursor();
    } catch (Throwable $e) {
        fwrite(STDERR, "查詢失敗\n");
        exit(1);
    }
    foreach ($ids as $id) {
        if (! isset($seen[$id]) && ! $emit) {
            fwrite($out, "{$id}\tlegacy_missing\t-\t-\n");
        }
    }
}
exit(0);
