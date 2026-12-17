<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// 從 beta_audits（只留 60 天）回補「新版刪掉／退件的舊站照片」到 legacy_photo_removals（Asana 1220767329191271）。
// 找 before 裡有 legacy: 路徑、after 裡已經沒有的紀錄（刪除或改掉）。可以重跑：同一個路徑＋同一個來源已經有就跳過。
// 只印筆數與路徑數，不印會員資料。
class BackfillLegacyPhotoRemovals extends Command
{
    protected $signature = 'legacy-photos:backfill-removals {--dry-run : 只算，不寫}';

    protected $description = '從 beta_audits 回補新版刪掉的舊站照片紀錄（legacy_photo_removals）';

    public function handle(): int
    {
        $found = 0;
        $inserted = 0;
        DB::table('beta_audits')->where('before', 'like', '%legacy:%')->orderBy('id')
            ->chunkById(500, function ($rows) use (&$found, &$inserted) {
                foreach ($rows as $r) {
                    $before = json_decode((string) $r->before, true) ?: [];
                    $after = json_decode((string) $r->after, true) ?: [];
                    $gone = array_diff(self::legacyPaths($before), self::legacyPaths($after));
                    if (! $gone) {
                        continue;
                    }
                    $source = 'backfill:' . substr((string) $r->table_name, 0, 30);
                    $owner = $before['user_id'] ?? ($r->table_name === 'profiles' ? $r->record_id : null);
                    foreach ($gone as $path) {
                        $found++;
                        $exists = DB::table('legacy_photo_removals')->where('path', $path)->where('source', $source)->exists();
                        if ($exists || $this->option('dry-run')) {
                            continue;
                        }
                        DB::table('legacy_photo_removals')->insert([
                            'path' => $path,
                            'source' => $source,
                            'owner_id' => is_numeric($owner) ? (int) $owner : null,
                            'actor' => substr((string) $r->actor, 0, 40),
                            'created_at' => $r->created_at,
                        ]);
                        $inserted++;
                    }
                }
            });
        $this->info(sprintf('找到 %d 個被刪掉的舊站照片路徑，寫入 %d 筆%s。', $found, $inserted, $this->option('dry-run') ? '（試算，沒寫）' : ''));

        return self::SUCCESS;
    }

    /** @return list<string> */
    private static function legacyPaths(array $data): array
    {
        $out = [];
        array_walk_recursive($data, function ($v) use (&$out) {
            if (is_string($v) && str_starts_with($v, \App\Support\PhotoStore::LEGACY_PREFIX)) {
                $out[] = $v;
            }
        });

        return array_values(array_unique($out));
    }
}
