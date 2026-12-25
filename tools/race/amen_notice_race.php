<?php

// 日記阿們通知（DiaryNotify::amen）的並發實測：兩個行程在同一瞬間各呼叫一次，數 diary_amen_notices 有沒有少。
// 只在隔離庫跑（會建假會員、假日記，信箱都是 @example.invalid）。PHPUnit 的交易包裝測不到並發，所以另寫這支。
//
// 用法（在 repo 根目錄，.env 指向隔離庫）：
//   php tools/race/amen_notice_race.php <rounds> [prod-like]
//     rounds     ：每種情境跑幾輪（預設 20）
//     prod-like  ：連線設 innodb_snapshot_isolation=OFF（跟正式庫 MariaDB 10.11 一樣的行為）
// 情境 diff：同一人同一瞬間對兩篇「不同作者」的日記按阿們 → 每輪要有 2 筆通知（各作者 1 筆）
// 情境 same：兩個人同一瞬間對同一篇按阿們 → 每輪要剛好 1 筆通知、actor_ids 有 2 人（30 分鐘內併成一則）
// 結束碼：全部對 0；有少／多／例外 1。

use App\Models\Diary;
use App\Models\DiaryAmenNotice;
use App\Models\User;
use App\Support\DiaryNotify;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! function_exists('pcntl_fork')) {
    fwrite(STDERR, "需要 pcntl\n");
    exit(2);
}
$db = DB::connection()->getDatabaseName();
if (! preg_match('/^lu26race_/', $db)) { // 防呆：只准在隔離庫跑
    fwrite(STDERR, "拒絕：DB_DATABASE={$db} 不是 lu26race_ 開頭的隔離庫\n");
    exit(2);
}
$rounds = max(1, (int) ($argv[1] ?? 20));
$prodLike = in_array('prod-like', $argv, true);

$tag = 'race' . date('His') . bin2hex(random_bytes(2));
$mk = fn (string $s) => User::factory()->create(['name' => $s, 'email' => "{$tag}-{$s}@example.invalid", 'notify_email' => false]);

$jobs = []; // 每輪兩個 [actor_id, diary_id]
$expect = [];
for ($r = 0; $r < $rounds; $r++) {
    // diff：同一人 → 兩篇不同作者的日記
    $actor = $mk("d{$r}a");
    $d1 = Diary::factory()->create(['user_id' => $mk("d{$r}x")->id, 'is_prayer' => true]);
    $d2 = Diary::factory()->create(['user_id' => $mk("d{$r}y")->id, 'is_prayer' => false]);
    $jobs[] = ['diff', $r, [[$actor->id, $d1->id], [$actor->id, $d2->id]]];
    $expect['diff'][$r] = [$d1->id, $d2->id];
    // same：兩個人 → 同一篇
    $d3 = Diary::factory()->create(['user_id' => $mk("s{$r}x")->id, 'is_prayer' => true]);
    $jobs[] = ['same', $r, [[$mk("s{$r}a")->id, $d3->id], [$mk("s{$r}b")->id, $d3->id]]];
    $expect['same'][$r] = [$d3->id];
}

$errors = [];
foreach ($jobs as [$kind, $r, $pair]) {
    DB::disconnect();
    $start = microtime(true) + 0.3;
    $pids = [];
    $tmp = [];
    foreach ($pair as $i => [$actorId, $diaryId]) {
        $tmp[$i] = tempnam(sys_get_temp_dir(), 'amenrace');
        $pid = pcntl_fork();
        if ($pid === 0) {
            DB::reconnect();
            if ($prodLike) {
                DB::statement('SET SESSION innodb_snapshot_isolation = OFF');
            }
            $actor = User::findOrFail($actorId);
            $diary = Diary::findOrFail($diaryId);
            while (microtime(true) < $start) {
                usleep(200);
            }
            try {
                DiaryNotify::amen($diary, $actor);
                file_put_contents($tmp[$i], 'ok');
            } catch (Throwable $e) {
                file_put_contents($tmp[$i], get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 160));
            }
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $st);
    }
    foreach ($tmp as $f) {
        $out = file_get_contents($f);
        @unlink($f);
        if ($out !== 'ok') {
            $errors[] = "{$kind}#{$r} {$out}";
        }
    }
}
DB::reconnect();

$bad = 0;
$sum = ['diff' => [0, 0], 'same' => [0, 0]];
foreach ($expect as $kind => $byRound) {
    foreach ($byRound as $r => $diaryIds) {
        $rows = DiaryAmenNotice::whereIn('diary_id', $diaryIds)->get();
        if ($kind === 'diff') {
            $ok = $rows->count() === 2 && $rows->pluck('diary_id')->unique()->count() === 2;
        } else {
            $ok = $rows->count() === 1 && count($rows->first()->actor_ids) === 2;
        }
        $sum[$kind][0] += $ok ? 1 : 0;
        $sum[$kind][1]++;
        if (! $ok) {
            $bad++;
            echo "{$kind}#{$r} 不對：notices={$rows->count()} actors=" . json_encode($rows->pluck('actor_ids')->all()) . "\n";
        }
    }
}
foreach ($errors as $e) {
    echo "例外 {$e}\n";
}
printf("db=%s prod-like=%s diff %d/%d 通過、same %d/%d 通過、例外 %d\n", $db, $prodLike ? 'yes' : 'no',
    $sum['diff'][0], $sum['diff'][1], $sum['same'][0], $sum['same'][1], count($errors));
exit($bad || $errors ? 1 : 0);
